<?php
declare(strict_types=1);
define('GMZ_CABINET', true);
require __DIR__ . '/lib.php';

gmz_session();
$user = gmz_user();
if ($user === null) {
    header('Location: ./');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !gmz_csrf_check()) {
    gmz_flash('err', 'Некорректный запрос.');
    header('Location: ./');
    exit;
}

function gmz_upload_fail(string $msg): void
{
    gmz_flash('err', $msg);
    header('Location: ./');
    exit;
}

$f = $_FILES['mp3'] ?? null;
if (!$f || !isset($f['error'])) {
    gmz_upload_fail('Файл не выбран.');
}
if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
    gmz_upload_fail('Файл больше лимита сервера (upload_max_filesize / post_max_size).');
}
if ($f['error'] === UPLOAD_ERR_NO_FILE) {
    gmz_upload_fail('Файл не выбран.');
}
if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    gmz_upload_fail('Ошибка загрузки файла (код ' . (int)$f['error'] . ').');
}

$cfg  = gmz_cfg();
$size = (int)$f['size'];
if ($size <= 0) {
    gmz_upload_fail('Пустой файл.');
}
if ($size > (int)$cfg['max_file_bytes']) {
    gmz_upload_fail('Файл больше ' . round($cfg['max_file_bytes'] / 1048576) . ' МБ.');
}

$origName = (string)$f['name'];
if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'mp3') {
    gmz_upload_fail('Нужен файл с расширением .mp3.');
}

$data = file_get_contents($f['tmp_name']);
if ($data === false) {
    gmz_upload_fail('Не удалось прочитать загруженный файл.');
}

$isMp3Head = (substr($data, 0, 3) === 'ID3')
    || (strlen($data) > 1 && ord($data[0]) === 0xFF && (ord($data[1]) & 0xE0) === 0xE0);
if (!$isMp3Head) {
    gmz_upload_fail('Файл не похож на MP3.');
}

$durationMs = gmz_mp3_duration_ms($data);
if ($durationMs === null || $durationMs < 1000) {
    gmz_upload_fail('Не удалось определить длительность MP3 — файл повреждён или это не MP3.');
}
if ($durationMs > 30 * 60 * 1000) {
    gmz_upload_fail('Слишком длинный трек (больше 30 минут).');
}

function gmz_clean_text(string $s, int $max): string
{
    $s = trim($s);
    $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? $s;
    if (function_exists('mb_substr')) {
        $s = mb_substr($s, 0, $max, 'UTF-8');
    } else {
        $s = substr($s, 0, $max);
    }
    return trim($s);
}

$title = gmz_clean_text((string)($_POST['title'] ?? ''), 96);
if ($title === '') {
    $title = gmz_clean_text(pathinfo($origName, PATHINFO_FILENAME), 96);
}
if ($title === '') {
    gmz_upload_fail('Укажите название трека.');
}
$artist = gmz_clean_text((string)($_POST['artist'] ?? ''), 96);

$fileHash = hash('sha256', $data);
$pdo = gmz_db();

$st = $pdo->prepare('SELECT id FROM gomazing_audio_tracks WHERE account_id = ? AND file_hash = ? LIMIT 1');
$st->execute([$user['id'], $fileHash]);
if ($dup = $st->fetch()) {
    gmz_upload_fail('Этот файл уже загружен (ID ' . (int)$dup['id'] . ').');
}

$st = $pdo->prepare('SELECT COUNT(*) FROM gomazing_audio_tracks WHERE account_id = ? AND active = 1');
$st->execute([$user['id']]);
if ((int)$st->fetchColumn() >= (int)$cfg['max_tracks_per_account']) {
    gmz_upload_fail('Достигнут лимит: ' . (int)$cfg['max_tracks_per_account'] . ' треков на аккаунт.');
}

set_time_limit(300);
try {
    [$url, $hostLabel] = gmz_upload_to_host($data, 'track.mp3');
} catch (Throwable $ex) {
    gmz_upload_fail('Не удалось залить файл на хостинг: ' . $ex->getMessage());
}

try {
    $pdo->beginTransaction();
    // id в gomazing_audio_tracks не AUTO_INCREMENT — берём следующий под блокировкой.
    $last = $pdo->query('SELECT id FROM gomazing_audio_tracks ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
    $newId = ((int)$last) + 1;
    $ins = $pdo->prepare('INSERT INTO gomazing_audio_tracks (id, account_id, title, artist, duration_ms, url, media_token, file_hash, bytes, active) VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, 1)');
    $ins->execute([$newId, $user['id'], $title, $artist, $durationMs, $url, $fileHash, $size]);
    $lib = gmz_library_add($pdo, (int)$user['id'], $newId);
    gmz_bump_catalog($pdo);
    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    gmz_upload_fail('Ошибка базы данных: ' . $ex->getMessage());
}

$msg = 'Трек «' . $title . '» загружен (ID ' . $newId . ') и добавлен в твой плейлист. ';
$msg .= 'В игре: открой плеер командой /audio (или /boombox) — он уже в списке.';
if ($lib === 'full') {
    $msg = 'Трек «' . $title . '» загружен (ID ' . $newId . '), но плейлист заполнен (20 треков) — освободи место в игре и добавь его вручную: /portable add ' . $newId . '.';
}
if (strpos($hostLabel, 'litterbox') !== false) {
    $msg .= ' Внимание: основное хранилище не ответило, ссылка временная (72 часа).';
}
gmz_flash('ok', $msg);
header('Location: ./');
exit;
