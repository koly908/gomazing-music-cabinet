<?php
declare(strict_types=1);
if (!defined('GMZ_CABINET')) {
    http_response_code(403);
    exit;
}

function gmz_cfg(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/config.php';
    }
    return $cfg;
}

function gmz_db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = gmz_cfg()['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    }
    return $pdo;
}

function gmz_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_name('gmzmusic');
        session_start();
    }
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function gmz_csrf(): string
{
    gmz_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function gmz_csrf_check(): bool
{
    gmz_session();
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals((string)$_SESSION['csrf'], (string)$_POST['csrf']);
}

function gmz_flash(string $type, string $text): void
{
    gmz_session();
    $_SESSION['flash'][] = ['type' => $type, 'text' => $text];
}

function gmz_take_flash(): array
{
    gmz_session();
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($f) ? $f : [];
}

function gmz_user(): ?array
{
    gmz_session();
    if (empty($_SESSION['acc_id'])) {
        return null;
    }
    return ['id' => (int)$_SESSION['acc_id'], 'nickname' => (string)($_SESSION['acc_nick'] ?? '')];
}

function gmz_login(string $nickname, string $password): bool
{
    $stmt = gmz_db()->prepare('SELECT id, nickname, password_hash FROM gomazing_accounts WHERE nickname = ? LIMIT 1');
    $stmt->execute([$nickname]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }
    $hash = (string)$row['password_hash'];
    // Мод хранит bcrypt-хеш с префиксом $2b$ (samp_bcrypt), password_verify ждёт $2y$.
    if (strncmp($hash, '$2b$', 4) === 0) {
        $hash = '$2y$' . substr($hash, 4);
    }
    if (!password_verify($password, $hash)) {
        return false;
    }
    gmz_session();
    session_regenerate_id(true);
    $_SESSION['acc_id'] = (int)$row['id'];
    $_SESSION['acc_nick'] = (string)$row['nickname'];
    return true;
}

function gmz_logout(): void
{
    gmz_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
}

function gmz_bump_catalog(PDO $pdo): void
{
    // Сервер мода следит за revision и сам перечитывает каталог gomazing_audio_tracks.
    $pdo->exec('UPDATE gomazing_audio_catalog_state SET revision = revision + 1 WHERE id = 1');
}

function gmz_tracks(PDO $pdo, int $accountId): array
{
    $stmt = $pdo->prepare('SELECT id, title, artist, duration_ms, bytes, created_at FROM gomazing_audio_tracks WHERE account_id = ? AND active = 1 ORDER BY id DESC');
    $stmt->execute([$accountId]);
    return $stmt->fetchAll();
}

/**
 * Кладёт трек в личный плейлист аккаунта (таблица gomazing_audio_library), чтобы он сразу
 * появился в игровом плеере (/audio, /boombox). Возвращает: added | already | full.
 */
function gmz_library_add(PDO $pdo, int $accountId, int $trackId): string
{
    $st = $pdo->prepare('SELECT 1 FROM gomazing_audio_library WHERE account_id = ? AND track_id = ? LIMIT 1');
    $st->execute([$accountId, $trackId]);
    if ($st->fetch()) {
        return 'already';
    }
    $st = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(MAX(position) + 1, 0) AS nextpos FROM gomazing_audio_library WHERE account_id = ?');
    $st->execute([$accountId]);
    $row = $st->fetch();
    $limit = (int)(gmz_cfg()['max_playlist'] ?? 20);
    if ((int)$row['n'] >= $limit) {
        return 'full';
    }
    $pdo->prepare('INSERT INTO gomazing_audio_library (account_id, track_id, position) VALUES (?, ?, ?)')
        ->execute([$accountId, $trackId, (int)$row['nextpos']]);
    return 'added';
}

/**
 * Заливает mp3 на анонимный хостинг и возвращает [https-ссылка, подпись хостинга].
 * Основной — pomf2.lain.la (постоянное хранение), резервный — litterbox.catbox.moe (ссылка на 72 часа).
 */
function gmz_upload_to_host(string $data, string $filename): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('На этом PHP не включено расширение curl — без него файл не залить на хостинг.');
    }
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) GomazingMusicCabinet/1.0';
    $tmp = tempnam(sys_get_temp_dir(), 'gmzmp3');
    if ($tmp === false || file_put_contents($tmp, $data) === false) {
        throw new RuntimeException('Не удалось создать временный файл на сервере.');
    }
    $errors = [];
    $probe = static function (string $url) use ($ua): void {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_RANGE => '0-2047',
            CURLOPT_TIMEOUT => 40,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => $ua,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!in_array($code, [200, 206], true) || strlen($body) < 1) {
            throw new RuntimeException('ссылка не отвечает: HTTP ' . $code);
        }
    };
    try {
        // 1) pomf2.lain.la — постоянное хранение
        try {
            $ch = curl_init('https://pomf2.lain.la/upload.php');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => ['files[]' => new CURLFile($tmp, 'audio/mpeg', $filename !== '' ? $filename : 'track.mp3')],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 240,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_USERAGENT => $ua,
            ]);
            $txt = (string)curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($errno !== 0) {
                throw new RuntimeException('curl: ' . $err);
            }
            $j = json_decode($txt, true);
            if (!is_array($j) || empty($j['success']) || empty($j['files'][0]['url'])) {
                throw new RuntimeException('ответ: ' . substr($txt, 0, 200));
            }
            $url = (string)$j['files'][0]['url'];
            if (!gmz_audio_safe_url($url)) {
                throw new RuntimeException('ссылка не подходит: ' . $url);
            }
            $probe($url);
            return [$url, 'pomf2.lain.la'];
        } catch (Throwable $e) {
            $errors[] = 'pomf2.lain.la: ' . $e->getMessage();
        }

        // 2) litterbox.catbox.moe — резерв (ссылка живёт 72 часа)
        try {
            $ch = curl_init('https://litterbox.catbox.moe/resources/internals/api.php');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => [
                    'reqtype' => 'fileupload',
                    'time' => '72h',
                    'fileToUpload' => new CURLFile($tmp, 'audio/mpeg', $filename !== '' ? $filename : 'track.mp3'),
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 240,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_USERAGENT => $ua,
            ]);
            $txt = (string)curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($errno !== 0) {
                throw new RuntimeException('curl: ' . $err);
            }
            $url = trim($txt);
            if (strpos($url, 'https://') !== 0 || !gmz_audio_safe_url($url)) {
                throw new RuntimeException('ответ: ' . substr($txt, 0, 200));
            }
            $probe($url);
            return [$url, 'litterbox.catbox.moe (72 часа)'];
        } catch (Throwable $e) {
            $errors[] = 'litterbox: ' . $e->getMessage();
        }
    } finally {
        @unlink($tmp);
    }

    throw new RuntimeException('Хостинг не принял файл: ' . implode('; ', $errors));
}

function gmz_fmt_ms(int $ms): string
{
    $s = intdiv($ms, 1000);
    return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

function gmz_fmt_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.1f МБ', $bytes / 1048576);
    }
    return sprintf('%d КБ', (int)ceil($bytes / 1024));
}

/**
 * Совпадает с AudioSafeURL() из gomazing_audio.inc:
 * только https://, длина 15..384, без пробелов/кавычек/обратного слэша/пайпа.
 */
function gmz_audio_safe_url(string $url): bool
{
    $n = strlen($url);
    if ($n < 15 || $n > 384 || strncmp($url, 'https://', 8) !== 0) {
        return false;
    }
    for ($i = 0; $i < $n; $i++) {
        $ch = $url[$i];
        $c = ord($ch);
        if ($c <= 32 || $c >= 127 || $ch === '|' || $ch === '\\' || $ch === '"' || $ch === "'") {
            return false;
        }
    }
    return true;
}

/**
 * Длительность MP3 в миллисекундах: идём по кадрам MPEG-аудио (MPEG 1/2/2.5, Layer I-III, CBR/VBR).
 * Возвращает null, если ни одного кадра не найдено.
 */
function gmz_mp3_duration_ms(string $data): ?int
{
    $len = strlen($data);
    if ($len < 4) {
        return null;
    }
    $off = 0;
    // ID3v2-тег в начале файла
    if ($len >= 10 && substr($data, 0, 3) === 'ID3') {
        $sz = ((ord($data[6]) & 0x7F) << 21) | ((ord($data[7]) & 0x7F) << 14) | ((ord($data[8]) & 0x7F) << 7) | (ord($data[9]) & 0x7F);
        $off = 10 + $sz + ((ord($data[5]) & 0x10) ? 10 : 0);
        if ($off >= $len - 4) {
            return null;
        }
    }
    static $sr = [3 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 0 => [11025, 12000, 8000]];
    static $br1 = [
        1 => [0, 32, 64, 96, 128, 160, 192, 224, 256, 288, 320, 352, 384, 416, 448, 0],
        2 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 384, 0],
        3 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0],
    ];
    static $br2 = [
        1 => [0, 32, 48, 56, 64, 80, 96, 112, 128, 144, 160, 176, 192, 224, 256, 0],
        2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0],
        3 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0],
    ];
    $frames = 0;
    $ms = 0.0;
    $bad = 0;
    while ($off + 4 <= $len) {
        if (substr($data, $off, 3) === 'TAG') {
            break; // ID3v1 в конце файла
        }
        $b0 = ord($data[$off]);
        $b1 = ord($data[$off + 1]);
        $b2 = ord($data[$off + 2]);
        $ok = ($b0 === 0xFF && ($b1 & 0xE0) === 0xE0);
        if ($ok) {
            $ver = ($b1 >> 3) & 3;
            $layerBits = ($b1 >> 1) & 3;
            $brIdx = ($b2 >> 4) & 0xF;
            $srIdx = ($b2 >> 2) & 3;
            if ($ver === 1 || $layerBits === 0 || $brIdx === 0 || $brIdx === 15 || $srIdx === 3) {
                $ok = false;
            }
        }
        if (!$ok) {
            $pos = strpos($data, "\xFF", $off + 1);
            if ($pos === false) {
                break;
            }
            $off = $pos;
            if (++$bad > 20000) {
                break;
            }
            continue;
        }
        $pad = ($b2 >> 1) & 1;
        $layer = 4 - $layerBits; // 1, 2, 3
        $sampling = $sr[$ver][$srIdx];
        if ($ver === 3) {
            $bitrate = $br1[$layer][$brIdx];
            $spf = $layer === 1 ? 384 : 1152;
            $flen = $layer === 1
                ? (int)floor((12 * $bitrate * 1000 / $sampling + $pad) * 4)
                : (int)floor(144 * $bitrate * 1000 / $sampling + $pad);
        } else {
            $bitrate = $br2[$layer][$brIdx];
            $spf = $layer === 1 ? 384 : ($layer === 3 ? 576 : 1152);
            $flen = $layer === 1
                ? (int)floor((12 * $bitrate * 1000 / $sampling + $pad) * 4)
                : (int)floor(72 * $bitrate * 1000 / $sampling + $pad);
        }
        if ($flen < 24 || $off + $flen > $len) {
            break;
        }
        $ms += $spf * 1000.0 / $sampling;
        $frames++;
        $off += $flen;
    }
    if ($frames < 1) {
        return null;
    }
    return (int)round($ms);
}
