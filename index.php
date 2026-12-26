<?php
declare(strict_types=1);
define('GMZ_CABINET', true);
require __DIR__ . '/lib.php';

gmz_session();

if (isset($_GET['logout'])) {
    gmz_logout();
    header('Location: ./');
    exit;
}

$loginError = null;
if (gmz_user() === null && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    if (!gmz_csrf_check()) {
        $loginError = 'Сессия устарела — обновите страницу и попробуйте ещё раз.';
    } else {
        $nick = trim((string)($_POST['nickname'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        if ($nick === '' || $pass === '') {
            $loginError = 'Введите игровой ник и пароль.';
        } elseif (gmz_login($nick, $pass)) {
            header('Location: ./');
            exit;
        } else {
            $loginError = 'Неверный ник или пароль.';
        }
    }
}

$user   = gmz_user();
$flash  = gmz_take_flash();
$cfg    = gmz_cfg();
$tracks = [];
$dbError = null;
if ($user !== null) {
    try {
        $tracks = gmz_tracks(gmz_db(), $user['id']);
    } catch (Throwable $ex) {
        $dbError = 'Нет связи с базой данных: ' . $ex->getMessage();
    }
}

$csrf = gmz_csrf();
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>GOMAZING — Музыкальный кабинет</title>
<style>
  :root { --bg:#0e1319; --card:#161d26; --line:#26313f; --gold:#e6b64c; --txt:#e8edf3; --mut:#8ea0b3; --ok:#58c47a; --err:#ff6b6b; }
  * { box-sizing:border-box; }
  body { margin:0; background:var(--bg); color:var(--txt); font:15px/1.45 "Segoe UI", Arial, sans-serif; }
  .wrap { max-width:860px; margin:0 auto; padding:28px 16px 60px; }
  h1 { font-size:22px; margin:0 0 4px; letter-spacing:.4px; }
  h1 span { color:var(--gold); }
  .sub { color:var(--mut); font-size:13px; margin-bottom:22px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:18px 18px 20px; margin-bottom:18px; }
  .card h2 { margin:0 0 12px; font-size:16px; font-weight:600; }
  label { display:block; font-size:13px; color:var(--mut); margin:10px 0 4px; }
  input[type=text], input[type=password], input[type=file] { width:100%; background:#0f1620; border:1px solid var(--line); color:var(--txt); border-radius:8px; padding:9px 10px; font:inherit; }
  input[type=file] { padding:7px; }
  .row { display:flex; gap:12px; flex-wrap:wrap; }
  .row > div { flex:1 1 200px; }
  button { background:var(--gold); color:#17120a; border:0; border-radius:8px; padding:10px 18px; font:600 14px "Segoe UI", Arial, sans-serif; cursor:pointer; }
  button:hover { filter:brightness(1.08); }
  button.ghost { background:transparent; color:var(--txt); border:1px solid var(--line); font-weight:400; padding:6px 12px; }
  button.danger { background:transparent; color:var(--err); border:1px solid #5a2b2b; font-weight:400; padding:5px 10px; font-size:13px; }
  .msg { border-radius:8px; padding:10px 12px; margin-bottom:14px; font-size:14px; }
  .msg.ok { background:#12301e; border:1px solid #245c3b; color:#9be3ae; }
  .msg.err { background:#34191b; border:1px solid #6a2c30; color:#ffb3b3; }
  .warn { color:#ffd27a; font-size:13px; margin:0 0 10px; }
  table { width:100%; border-collapse:collapse; font-size:14px; }
  th, td { text-align:left; padding:8px 6px; border-bottom:1px solid var(--line); vertical-align:middle; }
  th { color:var(--mut); font-weight:500; font-size:12px; text-transform:uppercase; letter-spacing:.4px; }
  td.id { color:var(--gold); font-weight:600; width:56px; }
  td.act { width:110px; text-align:right; }
  .muted { color:var(--mut); font-size:13px; }
  .hint { font-size:13px; color:var(--mut); margin-top:10px; }
  code { background:#0f1620; border:1px solid var(--line); border-radius:5px; padding:1px 6px; color:#ffe2a1; }
  .top { display:flex; justify-content:space-between; align-items:center; gap:10px; margin-bottom:18px; flex-wrap:wrap; }
  .who { font-size:14px; color:var(--mut); }
  .who b { color:var(--txt); }
</style>
</head>
<body>
<div class="wrap">
  <h1>GOMAZING <span>Музыкальный кабинет</span></h1>
  <div class="sub">Загрузи свой MP3 — он попадёт в твой личный плейлист и сразу появится в игровом плеере (/audio).</div>

<?php foreach ($flash as $f): ?>
  <div class="msg <?= $f['type'] === 'ok' ? 'ok' : 'err' ?>"><?= e($f['text']) ?></div>
<?php endforeach; ?>
<?php if ($loginError !== null): ?>
  <div class="msg err"><?= e($loginError) ?></div>
<?php endif; ?>

<?php if ($user === null): ?>
  <div class="card">
    <h2>Вход</h2>
    <form method="post" action="">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <label>Игровой ник</label>
      <input type="text" name="nickname" maxlength="24" autocomplete="username" autofocus value="<?= e($_POST['nickname'] ?? '') ?>">
      <label>Пароль от аккаунта</label>
      <input type="password" name="password" maxlength="64" autocomplete="current-password">
      <div style="margin-top:14px"><button type="submit" name="login" value="1">Войти</button></div>
      <p class="hint">Используй тот же ник и пароль, что и для входа в игру.</p>
    </form>
  </div>
<?php else: ?>
  <div class="top">
    <div class="who">Вы вошли как <b><?= e($user['nickname']) ?></b> (аккаунт #<?= (int)$user['id'] ?>)</div>
    <a href="?logout=1" style="color:var(--mut);font-size:13px">Выйти</a>
  </div>

  <?php if ($dbError !== null): ?><div class="msg err"><?= e($dbError) ?></div><?php endif; ?>

  <div class="card">
    <h2>Загрузить MP3</h2>
    <form method="post" action="upload.php" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <label>Файл MP3 (до <?= e((string)round($cfg['max_file_bytes'] / 1048576)) ?> МБ)</label>
      <input type="file" name="mp3" accept=".mp3,audio/mpeg" required>
      <div class="row">
        <div>
          <label>Название</label>
          <input type="text" name="title" maxlength="96" placeholder="Например: Ночной город">
        </div>
        <div>
          <label>Исполнитель (необязательно)</label>
          <input type="text" name="artist" maxlength="96" placeholder="Например: DJ Gomazing">
        </div>
      </div>
      <div style="margin-top:14px"><button type="submit">Загрузить</button></div>
      <p class="hint">Если название не указать — возьмётся имя файла. Трек добавится в твой личный плейлист (виден только твоему аккаунту) и сразу появится в игре.</p>
    </form>
  </div>

  <div class="card">
    <h2>Мои треки (<?= count($tracks) ?> / <?= (int)$cfg['max_tracks_per_account'] ?>)</h2>
    <?php if (!$tracks): ?>
      <p class="muted">Пока ничего не загружено.</p>
    <?php else: ?>
      <table>
        <tr><th>ID</th><th>Трек</th><th>Длит.</th><th>Размер</th><th class="act"></th></tr>
        <?php foreach ($tracks as $t): ?>
        <tr>
          <td class="id"><?= (int)$t['id'] ?></td>
          <td><b><?= e((string)$t['title']) ?></b><?php if ((string)$t['artist'] !== ''): ?><br><span class="muted"><?= e((string)$t['artist']) ?></span><?php endif; ?></td>
          <td><?= e(gmz_fmt_ms((int)$t['duration_ms'])) ?></td>
          <td><?= e(gmz_fmt_bytes((int)$t['bytes'])) ?></td>
          <td class="act">
            <form method="post" action="delete.php" onsubmit="return confirm('Удалить трек из каталога и плейлиста?')">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
              <button type="submit" class="danger">Удалить</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
    <p class="hint">
      Как включить в игре: открой плеер командой <code>/audio</code> (или <code>/boombox</code>, если у тебя есть бумбокс) — загруженный трек уже в списке «Выберите песню из списка».
    </p>
  </div>
<?php endif; ?>
</div>
</body>
</html>
