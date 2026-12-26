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

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    gmz_flash('err', 'Не указан трек.');
    header('Location: ./');
    exit;
}

$pdo = gmz_db();
$st = $pdo->prepare('SELECT id, title, media_token FROM gomazing_audio_tracks WHERE id = ? AND account_id = ? AND active = 1 LIMIT 1');
$st->execute([$id, $user['id']]);
$track = $st->fetch();
if (!$track) {
    gmz_flash('err', 'Трек не найден или уже удалён.');
    header('Location: ./');
    exit;
}

try {
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE gomazing_audio_tracks SET active = 0 WHERE id = ? AND account_id = ?')->execute([$id, $user['id']]);
    $pdo->prepare('DELETE FROM gomazing_audio_library WHERE account_id = ? AND track_id = ?')->execute([$user['id'], $id]);
    gmz_bump_catalog($pdo);
    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    gmz_flash('err', 'Ошибка базы данных: ' . $ex->getMessage());
    header('Location: ./');
    exit;
}

$token = preg_replace('/[^a-f0-9]/', '', (string)$track['media_token']);
if ($token !== '') {
    $file = __DIR__ . '/music/' . $token . '.mp3';
    if (is_file($file)) {
        @unlink($file);
    }
}

gmz_flash('ok', 'Трек «' . $track['title'] . '» удалён из каталога и плейлиста.');
header('Location: ./');
exit;
