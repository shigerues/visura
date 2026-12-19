<?php


define('DB_HOST', getenv('MYSQLHOST') ?: 'localhost');
define('DB_PORT', getenv('MYSQLPORT') ?: '3306');
define('DB_NAME', getenv('MYSQLDATABASE') ?: 'visura');
define('DB_USER', getenv('MYSQLUSER') ?: 'root');

$dbPass = getenv('MYSQLPASSWORD');
define('DB_PASS', $dbPass !== false ? $dbPass : '');

// Di lokal default '/visura'; di Railway otomatis '' (root domain) kecuali BASE_URL diisi manual
$baseUrl = getenv('BASE_URL');
define('BASE_URL', $baseUrl !== false ? rtrim($baseUrl, '/') : (getenv('RAILWAY_ENVIRONMENT') ? '' : '/visura'));

define('UPLOAD_DIR', __DIR__ . '/uploads');
define('MAX_UPLOAD', 5 * 1024 * 1024); // batas 5 MB

// Opsional: isi APP_KEY di Variables Railway agar kode pemulihan tetap bisa didekripsi saat redeploy
define('APP_KEY', getenv('APP_KEY') ?: '');

// Path FFmpeg & FFprobe (otomatis mendeteksi instalasi Windows atau Linux/PATH)
$defaultFfmpeg  = is_file('C:\\ffmpeg\\bin\\ffmpeg.exe') ? 'C:\\ffmpeg\\bin\\ffmpeg.exe' : 'ffmpeg';
$defaultFfprobe = is_file('C:\\ffmpeg\\bin\\ffprobe.exe') ? 'C:\\ffmpeg\\bin\\ffprobe.exe' : 'ffprobe';
define('FFMPEG_PATH', getenv('FFMPEG_PATH') ?: $defaultFfmpeg);
define('FFPROBE_PATH', getenv('FFPROBE_PATH') ?: $defaultFfprobe);

const REGIONS = ['Jakarta Pusat', 'Jakarta Utara', 'Jakarta Barat', 'Jakarta Selatan', 'Jakarta Timur'];

// Cookie sesi: flag "secure" otomatis aktif lewat HTTPS (termasuk di balik reverse proxy Railway)
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || ($_SERVER['SERVER_PORT'] ?? '') == 443
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
}

try {
    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    exit('Koneksi database gagal. Periksa config.php.');
}