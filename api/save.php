<?php
header('Content-Type: application/json; charset=utf-8');

function respond($code, $data){
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
  respond(200, ['ok' => true, 'msg' => 'save endpoint works (use POST)']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  respond(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) respond(400, ['ok' => false, 'error' => 'Invalid JSON']);

$playerId = $data['playerId'] ?? '';
if (!is_string($playerId) || !preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $playerId)) {
  respond(400, ['ok' => false, 'error' => 'Invalid playerId']);
}

$incoming = $data['profile'] ?? [];
if (!is_array($incoming)) $incoming = [];

$dir = __DIR__ . '/../players';
if (!is_dir($dir)) @mkdir($dir, 0755, true);
if (!is_dir($dir)) respond(500, ['ok' => false, 'error' => 'Cannot create players directory']);

$file = $dir . '/' . $playerId . '.txt';
$indexFile = $dir . '/nick_index.json';
$now = gmdate('c');

function parse_kv($txt){
  $out = [];
  $lines = preg_split("/\r\n|\n|\r/", $txt);
  foreach($lines as $line){
    $line = trim($line);
    if ($line === '' || substr($line, 0, 1) === '#') continue;
    $pos = strpos($line, '=');
    if ($pos === false) continue;
    $k = trim(substr($line, 0, $pos));
    $v = trim(substr($line, $pos + 1));
    $out[$k] = $v;
  }
  return $out;
}

function clean_nick($nick){
  if (!is_string($nick)) return '';
  $nick = trim($nick);
  $nick = str_replace(["\r", "\n", "\t"], " ", $nick);
  $nick = preg_replace('/\s+/u', ' ', $nick);
  if (function_exists('mb_substr')) $nick = mb_substr($nick, 0, 24, 'UTF-8');
  else $nick = substr($nick, 0, 24);
  return trim($nick);
}

function nick_key($nick){
  $nick = clean_nick($nick);
  if ($nick === '') return '';
  if (function_exists('mb_strtolower')) return mb_strtolower($nick, 'UTF-8');
  return strtolower($nick);
}

function serialize_profile($p){
  $best = max(0, (int)($p['best'] ?? 0));
  $bank = max(0, (int)($p['bank'] ?? 0));
  $nick = clean_nick($p['nick'] ?? '');
  $nickEnc = rawurlencode($nick);
  return
    "playerId={$p['playerId']}\n" .
    "createdAt={$p['createdAt']}\n" .
    "updatedAt={$p['updatedAt']}\n" .
    "best={$best}\n" .
    "bank={$bank}\n" .
    "nick={$nickEnc}\n";
}

function load_index_locked($path, &$fh){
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

function save_index_locked($fh, $map){
  rewind($fh);
  ftruncate($fh, 0);
  fwrite($fh, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  fflush($fh);
}

function unlock_index($fh){
  flock($fh, LOCK_UN);
  fclose($fh);
}

// прочитать текущий профиль
$createdAt = $now;
$currentBest = 0;
$currentBank = 0;
$currentNick = '';

if (file_exists($file)) {
  $txt = @file_get_contents($file);
  if ($txt !== false) {
    $kv = parse_kv($txt);
    $createdAt = $kv['createdAt'] ?? $createdAt;
    $currentBest = (int)($kv['best'] ?? 0);
    $currentBank = (int)($kv['bank'] ?? 0);
    if (isset($kv['nick'])) $currentNick = clean_nick(rawurldecode($kv['nick']));
  }
}

// входящие данные
$bestIn = (int)($incoming['best'] ?? 0);
$bankIn = (int)($incoming['bank'] ?? $currentBank);

// nick можно прислать или не прислать
$hasNick = array_key_exists('nick', $incoming);
$nickIn = $hasNick ? clean_nick($incoming['nick']) : $currentNick;

// best не уменьшаем, bank не отрицательный
$best = max($currentBest, max(0, $bestIn));
$bank = max(0, $bankIn);

// уникальность ника
$oldKey = nick_key($currentNick);
$newKey = nick_key($nickIn);

if ($newKey !== $oldKey) {
  $fh = null;
  $map = load_index_locked($indexFile, $fh);
  if ($map === null) respond(500, ['ok' => false, 'error' => 'Cannot open nick index']);

  // если новый ник не пустой и занят другим игроком -> отказ
  if ($newKey !== '' && isset($map[$newKey]) && $map[$newKey] !== $playerId) {
    unlock_index($fh);
    respond(409, ['ok' => false, 'error' => 'NICK_TAKEN']);
  }

  // убрать старый ник, если он был за этим playerId
  if ($oldKey !== '' && isset($map[$oldKey]) && $map[$oldKey] === $playerId) {
    unset($map[$oldKey]);
  }

  // поставить новый ник
  if ($newKey !== '') $map[$newKey] = $playerId;

  save_index_locked($fh, $map);
  unlock_index($fh);
}

$profile = [
  'playerId' => $playerId,
  'createdAt' => $createdAt,
  'updatedAt' => $now,
  'best' => $best,
  'bank' => $bank,
  'nick' => $nickIn,
];

if (@file_put_contents($file, serialize_profile($profile), LOCK_EX) === false) {
  respond(500, ['ok' => false, 'error' => 'Cannot write player file']);
}

respond(200, ['ok' => true, 'playerId' => $playerId, 'profile' => $profile]);