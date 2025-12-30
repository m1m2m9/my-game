<?php
header('Content-Type: application/json; charset=utf-8');

function respond($code, $data){
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
  respond(200, ['ok' => true, 'msg' => 'hello endpoint works (use POST)']);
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

if (!file_exists($file)) {
  $profile = [
    'playerId' => $playerId,
    'createdAt' => $now,
    'updatedAt' => $now,
    'best' => 0,
    'bank' => 0,
    'nick' => '',
  ];
  if (@file_put_contents($file, serialize_profile($profile), LOCK_EX) === false) {
    respond(500, ['ok' => false, 'error' => 'Cannot write player file']);
  }
  respond(200, ['ok' => true, 'playerId' => $playerId, 'profile' => $profile]);
}

$txt = @file_get_contents($file);
if ($txt === false) respond(500, ['ok' => false, 'error' => 'Cannot read player file']);
$kv = parse_kv($txt);

$nick = '';
if (isset($kv['nick'])) $nick = clean_nick(rawurldecode($kv['nick']));

$profile = [
  'playerId' => $playerId,
  'createdAt' => $kv['createdAt'] ?? $now,
  'updatedAt' => $now,
  'best' => (int)($kv['best'] ?? 0),
  'bank' => (int)($kv['bank'] ?? 0),
  'nick' => $nick,
];

// синхронизируем индекс уникальных ников (если конфликт — очищаем ник)
$k = nick_key($profile['nick']);
$fh = null;
$map = load_index_locked($indexFile, $fh);
if ($map === null) {
  // не критично: просто отдаём профиль без индекса
  @file_put_contents($file, serialize_profile($profile), LOCK_EX);
  respond(200, ['ok' => true, 'playerId' => $playerId, 'profile' => $profile]);
}

if ($k !== '') {
  if (isset($map[$k]) && $map[$k] !== $playerId) {
    // конфликт: у другого игрока уже такой ник -> сбрасываем
    $profile['nick'] = '';
    $k = '';
  }
}

if ($k !== '') {
  $map[$k] = $playerId;
}

save_index_locked($fh, $map);
unlock_index($fh);

// обновим файл игрока (updatedAt + нормализация)
@file_put_contents($file, serialize_profile($profile), LOCK_EX);

respond(200, ['ok' => true, 'playerId' => $playerId, 'profile' => $profile]);