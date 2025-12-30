<?php
declare(strict_types=1);

require __DIR__ . '/config.php';

session_name($ADMIN_SESSION_NAME);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function respond(int $code, array $data): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function is_admin(): bool {
  return !empty($_SESSION['admin_ok']) && $_SESSION['admin_ok'] === true;
}

if (!is_admin()) {
  respond(401, ['ok' => false, 'error' => 'UNAUTHORIZED']);
}

$raw = file_get_contents('php://input');
$req = json_decode($raw ?: '', true);
if (!is_array($req)) respond(400, ['ok' => false, 'error' => 'BAD_JSON']);

$csrf = (string)($req['csrf'] ?? '');
if (empty($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'], $csrf)) {
  respond(403, ['ok' => false, 'error' => 'BAD_CSRF']);
}

$action = (string)($req['action'] ?? '');

$PLAYERS_DIR = realpath(__DIR__ . '/../players');
if ($PLAYERS_DIR === false) {
  $PLAYERS_DIR = __DIR__ . '/../players';
}
$INDEX_FILE = $PLAYERS_DIR . '/nick_index.json';

function sanitize_player_id($id): ?string {
  if (!is_string($id)) return null;
  if (!preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $id)) return null;
  return $id;
}

function parse_kv(string $txt): array {
  $out = [];
  $lines = preg_split("/\r\n|\n|\r/", $txt);
  foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || substr($line,0,1) === '#') continue;
    $pos = strpos($line, '=');
    if ($pos === false) continue;
    $k = trim(substr($line, 0, $pos));
    $v = trim(substr($line, $pos + 1));
    $out[$k] = $v;
  }
  return $out;
}

function clean_nick($nick): string {
  if (!is_string($nick)) return '';
  $nick = trim($nick);
  $nick = str_replace(["\r", "\n", "\t"], " ", $nick);
  $nick = preg_replace('/\s+/u', ' ', $nick);
  if (function_exists('mb_substr')) $nick = mb_substr($nick, 0, 24, 'UTF-8');
  else $nick = substr($nick, 0, 24);
  return trim($nick);
}

function nick_key(string $nick): string {
  $nick = clean_nick($nick);
  if ($nick === '') return '';
  if (function_exists('mb_strtolower')) return mb_strtolower($nick, 'UTF-8');
  return strtolower($nick);
}

function serialize_profile(array $p): string {
  $best = max(0, (int)($p['best'] ?? 0));
  $bank = max(0, (int)($p['bank'] ?? 0));
  $nick = clean_nick((string)($p['nick'] ?? ''));
  $nickEnc = rawurlencode($nick);

  return
    "playerId={$p['playerId']}\n" .
    "createdAt={$p['createdAt']}\n" .
    "updatedAt={$p['updatedAt']}\n" .
    "best={$best}\n" .
    "bank={$bank}\n" .
    "nick={$nickEnc}\n";
}

function load_index_locked(string $path, &$fh): ?array {
  $fh = @fopen($path, 'c+');
  if (!$fh) return null;
  if (!flock($fh, LOCK_EX)) { fclose($fh); return null; }
  rewind($fh);
  $raw = stream_get_contents($fh);
  $map = [];
  if (is_string($raw) && trim($raw) !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) $map = $decoded;
  }
  if (!is_array($map)) $map = [];
  return $map;
}

function save_index_locked($fh, array $map): void {
  rewind($fh);
  ftruncate($fh, 0);
  fwrite($fh, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  fflush($fh);
}

function unlock_index($fh): void {
  flock($fh, LOCK_UN);
  fclose($fh);
}

function player_path(string $dir, string $playerId): string {
  return rtrim($dir, '/\\') . '/' . $playerId . '.txt';
}

function read_profile(string $dir, string $playerId): ?array {
  $file = player_path($dir, $playerId);
  if (!file_exists($file)) return null;
  $txt = @file_get_contents($file);
  if ($txt === false) return null;
  $kv = parse_kv($txt);
  $now = gmdate('c');

  $nick = '';
  if (isset($kv['nick'])) $nick = clean_nick(rawurldecode($kv['nick']));

  return [
    'playerId' => $playerId,
    'createdAt' => $kv['createdAt'] ?? $now,
    'updatedAt' => $kv['updatedAt'] ?? $now,
    'best' => (int)($kv['best'] ?? 0),
    'bank' => (int)($kv['bank'] ?? 0),
    'nick' => $nick,
  ];
}

function write_profile(string $dir, array $p): bool {
  $file = player_path($dir, (string)$p['playerId']);
  return @file_put_contents($file, serialize_profile($p), LOCK_EX) !== false;
}

function list_players(string $dir): array {
  $out = [];
  $glob = glob(rtrim($dir,'/\\').'/*.txt');
  if (!is_array($glob)) return [];
  foreach ($glob as $file) {
    $base = basename($file);
    $id = substr($base, 0, -4);
    if (!preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $id)) continue;
    $p = read_profile($dir, $id);
    if (!$p) continue;
    $out[] = $p;
  }
  return $out;
}

if ($action === 'list') {
  $players = list_players($PLAYERS_DIR);
  // ensure updatedAt set to now if missing
  respond(200, ['ok' => true, 'players' => $players]);
}

if ($action === 'get') {
  $pid = sanitize_player_id($req['playerId'] ?? null);
  if (!$pid) respond(400, ['ok' => false, 'error' => 'BAD_PLAYER_ID']);
  $p = read_profile($PLAYERS_DIR, $pid);
  if (!$p) respond(404, ['ok' => false, 'error' => 'NOT_FOUND']);
  respond(200, ['ok' => true, 'profile' => $p]);
}

if ($action === 'update') {
  $pid = sanitize_player_id($req['playerId'] ?? null);
  if (!$pid) respond(400, ['ok' => false, 'error' => 'BAD_PLAYER_ID']);

  $cur = read_profile($PLAYERS_DIR, $pid);
  if (!$cur) respond(404, ['ok' => false, 'error' => 'NOT_FOUND']);

  $incoming = $req['profile'] ?? [];
  if (!is_array($incoming)) $incoming = [];

  $newNick = array_key_exists('nick', $incoming) ? clean_nick((string)$incoming['nick']) : (string)$cur['nick'];
  $newBest = array_key_exists('best', $incoming) ? max(0, (int)$incoming['best']) : (int)$cur['best'];
  $newBank = array_key_exists('bank', $incoming) ? max(0, (int)$incoming['bank']) : (int)$cur['bank'];

  $oldKey = nick_key((string)$cur['nick']);
  $newKey = nick_key($newNick);

  // nick uniqueness via index file
  if ($newKey !== $oldKey) {
    $fh = null;
    $map = load_index_locked($INDEX_FILE, $fh);
    if ($map === null) respond(500, ['ok' => false, 'error' => 'CANNOT_OPEN_INDEX']);

    if ($newKey !== '' && isset($map[$newKey]) && $map[$newKey] !== $pid) {
      unlock_index($fh);
      respond(409, ['ok' => false, 'error' => 'NICK_TAKEN']);
    }

    if ($oldKey !== '' && isset($map[$oldKey]) && $map[$oldKey] === $pid) {
      unset($map[$oldKey]);
    }
    if ($newKey !== '') $map[$newKey] = $pid;

    save_index_locked($fh, $map);
    unlock_index($fh);
  }

  $now = gmdate('c');
  $next = [
    'playerId' => $pid,
    'createdAt' => $cur['createdAt'],
    'updatedAt' => $now,
    'best' => $newBest,
    'bank' => $newBank,
    'nick' => $newNick,
  ];

  if (!write_profile($PLAYERS_DIR, $next)) {
    respond(500, ['ok' => false, 'error' => 'WRITE_FAILED']);
  }

  respond(200, ['ok' => true, 'profile' => $next]);
}

if ($action === 'delete') {
  $pid = sanitize_player_id($req['playerId'] ?? null);
  if (!$pid) respond(400, ['ok' => false, 'error' => 'BAD_PLAYER_ID']);

  $cur = read_profile($PLAYERS_DIR, $pid);
  if (!$cur) respond(404, ['ok' => false, 'error' => 'NOT_FOUND']);

  // remove from nick index if present
  $oldKey = nick_key((string)$cur['nick']);
  if ($oldKey !== '') {
    $fh = null;
    $map = load_index_locked($INDEX_FILE, $fh);
    if ($map !== null) {
      if (isset($map[$oldKey]) && $map[$oldKey] === $pid) {
        unset($map[$oldKey]);
        save_index_locked($fh, $map);
      }
      unlock_index($fh);
    }
  }

  $file = player_path($PLAYERS_DIR, $pid);
  @unlink($file);

  respond(200, ['ok' => true]);
}

if ($action === 'reindex') {
  $players = list_players($PLAYERS_DIR);
  $fh = null;
  $map = load_index_locked($INDEX_FILE, $fh);
  if ($map === null) respond(500, ['ok' => false, 'error' => 'CANNOT_OPEN_INDEX']);

  $newMap = [];
  foreach ($players as $p) {
    $k = nick_key((string)($p['nick'] ?? ''));
    if ($k === '') continue;
    // если конфликт — оставляем первого, остальных "сбрасываем" (их nick останется в txt, но индекс не привяжет)
    if (!isset($newMap[$k])) $newMap[$k] = $p['playerId'];
  }

  save_index_locked($fh, $newMap);
  unlock_index($fh);

  respond(200, ['ok' => true, 'count' => count($newMap)]);
}

respond(400, ['ok' => false, 'error' => 'UNKNOWN_ACTION']);