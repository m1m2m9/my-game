<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

if (!headers_sent()) {
  header('Content-Type: text/html; charset=utf-8');
  header('X-Frame-Options: DENY');
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: same-origin');
}

session_name($ADMIN_SESSION_NAME);
session_start();

function is_admin(): bool {
  return !empty($_SESSION['admin_ok']) && $_SESSION['admin_ok'] === true;
}

function ensure_csrf(): string {
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
  }
  return (string)$_SESSION['csrf'];
}

$err = '';

if (isset($_GET['logout'])) {
  $_SESSION = [];
  if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
      $params["path"], $params["domain"], $params["secure"], $params["httponly"]
    );
  }
  session_destroy();
  header('Location: /admin/');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
  $pw = (string)($_POST['password'] ?? '');
  if (password_verify($pw, $ADMIN_PASSWORD_HASH)) {
    session_regenerate_id(true);
    $_SESSION['admin_ok'] = true;
    ensure_csrf();
    header('Location: /admin/');
    exit;
  } else {
    $err = 'Неверный пароль';
  }
}

$csrf = ensure_csrf();
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Админ-панель</title>
  <style>
    :root{ --bg:#0b1020; --panel:#0f172a; --text:#e6edf7; --muted:#93a4c7; --line:rgba(255,255,255,.10); --accent:#59d5ff; --danger:#ff4d6d; --ok:#22c55e; }
    *{ box-sizing:border-box; }
    body{ margin:0; font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial; background: radial-gradient(1100px 700px at 50% 0%, #14214d 0%, var(--bg) 55%, #070a12 100%); color:var(--text); }
    .wrap{ max-width: 1100px; margin: 18px auto; padding: 0 14px; }
    .top{ display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
    .card{ background: rgba(15,23,42,.78); border: 1px solid var(--line); border-radius: 16px; padding: 14px; box-shadow: 0 18px 50px rgba(0,0,0,.45); backdrop-filter: blur(12px); }
    h1{ margin:0; font-size:16px; }
    .muted{ color: var(--muted); font-size: 13px; line-height:1.35; }
    input, button, textarea{ font: inherit; }
    input, textarea{
      width:100%;
      padding:10px 12px;
      border-radius: 12px;
      border: 1px solid var(--line);
      background: rgba(2,6,23,.35);
      color: var(--text);
      outline:none;
    }
    input:focus, textarea:focus{ border-color: rgba(89,213,255,.55); box-shadow: 0 0 0 4px rgba(89,213,255,.12); }
    button{
      padding:10px 12px;
      border-radius: 12px;
      border: 1px solid var(--line);
      background: rgba(15,23,42,.85);
      color: var(--text);
      cursor:pointer;
    }
    button:hover{ border-color: rgba(255,255,255,.18); background: rgba(15,23,42,.95); }
    .primary{ background: linear-gradient(180deg, rgba(89,213,255,.95), rgba(89,213,255,.70)); color:#06101c; font-weight:800; border-color: rgba(255,255,255,.22); }
    .danger{ background: rgba(255,77,109,.14); border-color: rgba(255,77,109,.28); }
    .ok{ color: rgba(34,197,94,.95); }
    .err{ color: rgba(255,77,109,.95); }
    .grid{ display:grid; grid-template-columns: 1.1fr 0.9fr; gap:12px; }
    @media (max-width: 980px){ .grid{ grid-template-columns: 1fr; } }
    table{ width:100%; border-collapse: collapse; font-size: 13px; }
    th,td{ text-align:left; padding:8px 8px; border-bottom: 1px solid rgba(255,255,255,.08); vertical-align:top; }
    th{ color: rgba(230,237,247,.85); font-weight: 700; }
    .row{ display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
    .chip{ font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono","Courier New", monospace; font-size:12px; padding:4px 8px; border-radius:999px; border:1px solid rgba(255,255,255,.10); background: rgba(15,23,42,.55); }
    .toolbar{ display:flex; gap:10px; flex-wrap:wrap; align-items:center; justify-content:space-between; margin-top:10px; }
    .small{ font-size:12px; color: var(--muted); }
    .split{ display:grid; grid-template-columns: 1fr 1fr; gap:10px; }
    @media (max-width: 520px){ .split{ grid-template-columns: 1fr; } }
    .footerbar{ display:flex; gap:10px; justify-content:flex-end; flex-wrap:wrap; margin-top:10px; }
  </style>
</head>
<body>
<div class="wrap">

<?php if (!is_admin()): ?>
  <div class="card" style="max-width:520px;margin:18px auto;">
    <div class="top">
      <h1>Админ-панель</h1>
      <div class="muted">Вход по паролю</div>
    </div>
    <form method="post" style="margin-top:12px;">
      <label class="muted">Пароль</label>
      <input type="password" name="password" autocomplete="current-password" required>
      <?php if ($err): ?><div class="err" style="margin-top:10px;"><?=htmlspecialchars($err, ENT_QUOTES)?></div><?php endif; ?>
      <div class="footerbar">
        <button class="primary" type="submit">Войти</button>
      </div>
      <div class="small">Подсказка: используй HTTPS и сложный пароль.</div>
    </form>
  </div>
<?php else: ?>
  <div class="top" style="margin-bottom:12px;">
    <div class="card" style="flex:1;">
      <h1>Админ-панель</h1>
      <div class="muted">
        Здесь можно смотреть и редактировать игроков из <span class="chip">/players/*.txt</span>
        <br>CSRF: <span class="chip" id="csrfChip"><?=htmlspecialchars($csrf, ENT_QUOTES)?></span>
      </div>
    </div>
    <div class="card">
      <div class="row">
        <a href="/admin/?logout=1" style="color:var(--text);text-decoration:none;">
          <button type="button" class="danger">Выйти</button>
        </a>
      </div>
    </div>
  </div>

  <div class="grid">
    <div class="card">
      <div class="row" style="justify-content:space-between;">
        <div>
          <div class="muted">Список игроков</div>
          <div class="small">Клик по строке — открыть профиль</div>
        </div>
        <div class="row">
          <button type="button" id="btnReload" class="primary">Обновить</button>
          <button type="button" id="btnReindex">Переиндексировать ники</button>
        </div>
      </div>

      <div class="toolbar">
        <input id="q" placeholder="Поиск по ID или нику..." />
        <div class="row">
          <span class="chip">Игроков: <span id="count">0</span></span>
        </div>
      </div>

      <div style="overflow:auto; margin-top:10px;">
        <table>
          <thead>
            <tr>
              <th>ID</th>
              <th>Ник</th>
              <th>Best</th>
              <th>Bank</th>
              <th>Updated</th>
            </tr>
          </thead>
          <tbody id="rows"></tbody>
        </table>
      </div>

      <div id="listMsg" class="small" style="margin-top:10px;"></div>
    </div>

    <div class="card">
      <div class="muted">Профиль игрока</div>
      <div class="small">Редактирование: best/bank/nick. Ник уникален.</div>

      <div style="margin-top:10px;" class="row">
        <span class="chip">ID: <span id="pid">—</span></span>
      </div>

      <div class="split" style="margin-top:10px;">
        <div>
          <label class="muted">Ник</label>
          <input id="nick" placeholder="nick" />
        </div>
        <div>
          <label class="muted">Best</label>
          <input id="best" type="number" min="0" step="1" />
        </div>
      </div>

      <div style="margin-top:10px;">
        <label class="muted">Bank</label>
        <input id="bank" type="number" min="0" step="1" />
      </div>

      <div style="margin-top:10px;">
        <label class="muted">Техническая инфо</label>
        <textarea id="raw" rows="8" readonly></textarea>
      </div>

      <div class="footerbar">
        <button id="btnSave" class="primary" type="button" disabled>Сохранить</button>
        <button id="btnDelete" class="danger" type="button" disabled>Удалить игрока</button>
      </div>

      <div id="msg" class="small" style="margin-top:10px;"></div>
    </div>
  </div>

<script>
(() => {
  const csrf = <?=json_encode($csrf)?>;

  const $ = (id) => document.getElementById(id);
  const rowsEl = $("rows");
  const countEl = $("count");
  const listMsg = $("listMsg");
  const q = $("q");

  const pid = $("pid");
  const nick = $("nick");
  const best = $("best");
  const bank = $("bank");
  const raw = $("raw");
  const msg = $("msg");

  const btnSave = $("btnSave");
  const btnDelete = $("btnDelete");
  const btnReload = $("btnReload");
  const btnReindex = $("btnReindex");

  let all = [];
  let currentId = null;

  function escapeHtml(s){
    return String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }

  async function api(action, payload = {}){
    const r = await fetch("/admin/api.php", {
      method: "POST",
      headers: {"Content-Type":"application/json"},
      body: JSON.stringify({ action, csrf, ...payload })
    });
    const text = await r.text();
    let json = null;
    try{ json = JSON.parse(text); }catch{}
    if(!json) throw new Error("Bad JSON from server: " + text.slice(0, 120));
    if(!json.ok) {
      const err = json.error || "UNKNOWN";
      const e = new Error(err);
      e.code = json.code || null;
      e.http = r.status;
      throw e;
    }
    return json;
  }

  function renderList(){
    const term = (q.value || "").trim().toLowerCase();
    const filtered = term
      ? all.filter(p => (p.playerId || "").toLowerCase().includes(term) || (p.nick || "").toLowerCase().includes(term))
      : all;

    countEl.textContent = String(filtered.length);

    rowsEl.innerHTML = filtered.map(p => `
      <tr data-id="${escapeHtml(p.playerId)}" style="cursor:pointer">
        <td><span class="chip">${escapeHtml((p.playerId||"").slice(0,10))}…</span></td>
        <td>${escapeHtml(p.nick || "—")}</td>
        <td>${escapeHtml(p.best)}</td>
        <td>${escapeHtml(p.bank)}</td>
        <td>${escapeHtml((p.updatedAt||"").replace("T"," ").replace("Z",""))}</td>
      </tr>
    `).join("");

    rowsEl.querySelectorAll("tr").forEach(tr => {
      tr.addEventListener("click", () => openPlayer(tr.getAttribute("data-id")));
    });
  }

  async function reload(){
    listMsg.textContent = "Загрузка...";
    try{
      const j = await api("list");
      all = j.players || [];
      // sort by updated desc
      all.sort((a,b) => (b.updatedAt||"").localeCompare(a.updatedAt||""));
      renderList();
      listMsg.textContent = "Ок";
    }catch(e){
      listMsg.textContent = "Ошибка: " + e.message;
      console.error(e);
    }
  }

  function setEditorEnabled(on){
    btnSave.disabled = !on;
    btnDelete.disabled = !on;
    nick.disabled = !on;
    best.disabled = !on;
    bank.disabled = !on;
  }

  async function openPlayer(id){
    msg.textContent = "Загрузка профиля...";
    try{
      const j = await api("get", { playerId: id });
      const p = j.profile;

      currentId = p.playerId;
      pid.textContent = currentId;

      nick.value = p.nick || "";
      best.value = String(p.best ?? 0);
      bank.value = String(p.bank ?? 0);

      raw.value =
        `playerId=${p.playerId}\n`+
        `createdAt=${p.createdAt}\n`+
        `updatedAt=${p.updatedAt}\n`+
        `best=${p.best}\n`+
        `bank=${p.bank}\n`+
        `nick=${p.nick || ""}\n`;

      setEditorEnabled(true);
      msg.textContent = "Ок";
    }catch(e){
      setEditorEnabled(false);
      msg.textContent = "Ошибка: " + e.message;
      console.error(e);
    }
  }

  async function save(){
    if(!currentId) return;
    msg.textContent = "Сохранение...";
    try{
      const payload = {
        playerId: currentId,
        profile: {
          nick: nick.value,
          best: Number(best.value),
          bank: Number(bank.value),
        }
      };
      const j = await api("update", payload);
      msg.textContent = "Сохранено";
      await reload();
      // reopen to refresh updatedAt
      await openPlayer(currentId);
    }catch(e){
      if(e.message === "NICK_TAKEN"){
        msg.textContent = "Ник занят другим игроком";
      }else{
        msg.textContent = "Ошибка: " + e.message;
      }
      console.error(e);
    }
  }

  async function del(){
    if(!currentId) return;
    if(!confirm("Удалить игрока " + currentId + " ?")) return;
    msg.textContent = "Удаление...";
    try{
      await api("delete", { playerId: currentId });
      msg.textContent = "Удалено";
      currentId = null;
      pid.textContent = "—";
      nick.value = "";
      best.value = "";
      bank.value = "";
      raw.value = "";
      setEditorEnabled(false);
      await reload();
    }catch(e){
      msg.textContent = "Ошибка: " + e.message;
      console.error(e);
    }
  }

  async function reindex(){
    listMsg.textContent = "Переиндексация...";
    try{
      const j = await api("reindex");
      listMsg.textContent = `Ок: ${j.count} ников`;
      await reload();
    }catch(e){
      listMsg.textContent = "Ошибка: " + e.message;
      console.error(e);
    }
  }

  btnReload.addEventListener("click", reload);
  btnSave.addEventListener("click", save);
  btnDelete.addEventListener("click", del);
  btnReindex.addEventListener("click", reindex);

  q.addEventListener("input", renderList);

  setEditorEnabled(false);
  reload();
})();
</script>
<?php endif; ?>

</div>
</body>
</html>