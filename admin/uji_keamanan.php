<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/metrics.php';
require_admin();

const ST_OK = 'LULUS', ST_FAIL = 'GAGAL', ST_WARN = 'PERINGATAN', ST_INFO = 'INFO', ST_SKIP = 'DILEWATI';

// ---------- Alat bantu ----------
function http_probe(string $url, int $timeout = 6): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_USERAGENT => 'Visura-UjiKeamanan']);
        $resp = curl_exec($ch);
        if ($resp === false) { $e = curl_error($ch); curl_close($ch); return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $e]; }
        $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return ['status' => $code, 'headers' => substr($resp, 0, $hs), 'body' => substr($resp, $hs), 'error' => ''];
    }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "User-Agent: Visura-UjiKeamanan\r\n"],
                                  'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $body = @file_get_contents($url, false, $ctx);
    $h = $http_response_header ?? [];
    if ($body === false && !$h) return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'tidak bisa terhubung'];
    $code = 0; if (isset($h[0]) && preg_match('#\s(\d{3})\s#', $h[0], $m)) $code = (int)$m[1];
    return ['status' => $code, 'headers' => implode("\n", $h), 'body' => (string)$body, 'error' => ''];
}

function scan_php_files(string $root): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = str_replace('\\', '/', $f->getPathname());
        if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') continue;
        if (preg_match('#/(uploads|node_modules|\.git|vendor)/#', $p)) continue;
        $out[] = $p;
    }
    return $out;
}

function tmp_file(string $content): string {
    $p = tempnam(sys_get_temp_dir(), 'vsr_uji_');
    file_put_contents($p, $content);
    return $p;
}

function upload_attempt(callable $fn, string $content, ?int $fakeSize = null): array {
    $p = tmp_file($content);
    $arr = ['name' => 'uji.jpg', 'tmp_name' => $p, 'size' => $fakeSize ?? strlen($content), 'error' => UPLOAD_ERR_OK, 'type' => 'image/jpeg'];
    try { $res = $fn($arr); return ['ok' => true, 'res' => $res, 'msg' => '']; }
    catch (Throwable $e) { return ['ok' => false, 'res' => null, 'msg' => $e->getMessage()]; }
    finally { @unlink($p); }
}

// ---------- Rangkaian uji ----------
function run_security_tests(PDO $pdo): array {
    $R = [];
    $add = function (string $id, string $title, string $how, string $expect, string $status, string $detail) use (&$R) {
        $R[] = compact('id', 'title', 'how', 'expect', 'status', 'detail');
    };
    $root = dirname(__DIR__);
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') == 443;
    $base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;

    // K-01 hash kata sandi
    $row = $pdo->query("SELECT COUNT(*) AS n, SUM(password_hash LIKE '\$2y\$%') AS bcrypt FROM users")->fetch();
    $add('K-01', 'Kata sandi disimpan sebagai hash bcrypt', 'Memeriksa kolom password_hash seluruh akun di database.', 'Semua akun berawalan $2y$ (bcrypt), tidak ada kata sandi polos.',
        ((int)$row['n'] > 0 && (int)$row['n'] === (int)$row['bcrypt']) ? ST_OK : ST_FAIL, (int)$row['bcrypt'] . ' dari ' . (int)$row['n'] . ' akun memakai bcrypt.');

    // K-02 injeksi SQL (dinamis)
    $payloads = ["' OR '1'='1", "%' UNION SELECT 1,2,3 -- ", "\"; DROP TABLE users; --", "x' OR 1=1 #"];
    $bad = []; $lines = [];
    foreach ($payloads as $pl) {
        try {
            [$rows, $total] = fetch_destinations($pdo, ['q' => $pl, 'region' => $pl, 'sort' => $pl], 1, 5);
            $lines[] = '`' . $pl . '` → ' . $total . ' hasil';
            if ($total > 0) $bad[] = $pl;
        } catch (Throwable $e) { $bad[] = $pl . ' (error: ' . $e->getMessage() . ')'; }
    }
    try { $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(); $still = true; } catch (Throwable $e) { $still = false; }
    $add('K-02', 'Injeksi SQL pada pencarian katalog', 'Memasukkan 4 payload klasik (OR 1=1, UNION SELECT, DROP TABLE) ke parameter q, region, dan sort.', 'Semua payload diperlakukan sebagai teks biasa: 0 hasil, tanpa error, tabel tetap utuh.',
        (!$bad && $still) ? ST_OK : ST_FAIL, implode('; ', $lines) . ($still ? '. Tabel users tetap ada.' : '. TABEL USERS HILANG.') . ($bad ? ' Bermasalah: ' . implode(', ', $bad) : ''));

    // K-03 pemindaian statis
    $files = array_filter(scan_php_files($root), fn($f) => basename($f) !== 'uji_keamanan.php');
    $sqlHits = []; $xssHits = []; $csrfMiss = [];
    foreach ($files as $f) {
        $src = (string)file_get_contents($f); $rel = ltrim(str_replace(str_replace('\\', '/', $root), '', $f), '/');
        if (preg_match('/\$pdo->(query|exec)\s*\([^;]*\$_(GET|POST|REQUEST|COOKIE)\b/s', $src)) $sqlHits[] = $rel;
        if (preg_match('/<\?=\s*\$_(GET|POST|REQUEST|COOKIE)\b|echo\s+\$_(GET|POST|REQUEST|COOKIE)\b/', $src)) $xssHits[] = $rel;
        if (!str_contains($rel, 'includes/') && preg_match('/\$_SERVER\[[\'"]REQUEST_METHOD[\'"]\]\s*===?\s*[\'"]POST[\'"]/', $src) && !str_contains($src, 'csrf_check(')) $csrfMiss[] = $rel;
    }
    $add('K-03', 'Tidak ada query SQL yang menyambung input pengguna', 'Memindai ' . count($files) . ' berkas PHP: $pdo->query()/exec() yang memuat $_GET/$_POST/$_REQUEST/$_COOKIE dalam satu pernyataan.', 'Tidak ada temuan; semua input lewat prepared statement.',
        $sqlHits ? ST_FAIL : ST_OK, $sqlHits ? 'Temuan: ' . implode(', ', $sqlHits) : 'Tidak ada temuan.');
    $add('K-04', 'Semua formulir POST dilindungi token CSRF', 'Memindai berkas PHP yang menangani POST: wajib memanggil csrf_check().', 'Tidak ada berkas POST tanpa csrf_check().',
        $csrfMiss ? ST_FAIL : ST_OK, $csrfMiss ? 'Tanpa csrf_check(): ' . implode(', ', $csrfMiss) : 'Semua penangan POST memanggil csrf_check().');
    $esc = e('<script>alert(1)</script>"\'&');
    $add('K-05', 'Keluaran dienkode (pencegahan XSS)', 'Menguji fungsi e() dengan <script>, tanda kutip, dan &; memindai output langsung $_GET/$_POST di templat.', 'Tag script tidak lolos; tidak ada echo langsung dari input pengguna.',
        (!str_contains($esc, '<script') && !$xssHits) ? ST_OK : ST_FAIL, 'e() menghasilkan: ' . $esc . ($xssHits ? '. Echo langsung ditemukan di: ' . implode(', ', $xssHits) : '. Tidak ada echo langsung.'));

    // K-06..K-10 validasi unggah foto
    $tests = [
        ['K-06', 'Unggah ditolak: berkas teks menyamar sebagai .jpg', "ini bukan gambar, hanya teks biasa\n"],
        ['K-07', 'Unggah ditolak: skrip PHP menyamar sebagai gambar', "<?php system(\$_GET['c']); ?>"],
        ['K-09', 'Unggah ditolak: SVG berisi skrip', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    ];
    foreach ($tests as [$id, $title, $content]) {
        $a = upload_attempt('save_image', $content);
        $add($id, $title, 'Mengirim berkas palsu ke save_image() yang dipakai formulir unggah foto.', 'Ditolak dengan pesan kesalahan (MIME dan magic bytes diperiksa).',
            $a['ok'] ? ST_FAIL : ST_OK, $a['ok'] ? 'BERKAS DITERIMA (berbahaya).' : 'Ditolak: ' . $a['msg']);
        if ($a['ok']) { @unlink(UPLOAD_DIR . '/' . $a['res']['file']); @unlink(UPLOAD_DIR . '/' . $a['res']['thumb']); }
    }
    $a = upload_attempt('save_image', str_repeat('A', 64), MAX_UPLOAD + 1);
    $add('K-08', 'Unggah ditolak: ukuran melebihi batas', 'Mengirim berkas dengan ukuran tercatat ' . (int)((MAX_UPLOAD + 1) / 1048576) . ' MB (batas ' . (int)(MAX_UPLOAD / 1048576) . ' MB).', 'Ditolak karena melebihi batas ukuran.',
        $a['ok'] ? ST_FAIL : ST_OK, $a['ok'] ? 'DITERIMA.' : 'Ditolak: ' . $a['msg']);
    $png = imagecreatetruecolor(320, 200); imagefill($png, 0, 0, imagecolorallocate($png, 80, 120, 160));
    ob_start(); imagepng($png); $pngBin = (string)ob_get_clean();
    $a = upload_attempt('save_image', $pngBin);
    if ($a['ok']) { @unlink(UPLOAD_DIR . '/' . $a['res']['file']); @unlink(UPLOAD_DIR . '/' . $a['res']['thumb']); }
    $add('K-10', 'Unggah diterima: gambar PNG yang sah', 'Mengirim PNG 320×200 buatan sendiri (kontrol positif, agar validasi tidak berlebihan). Hasilnya langsung dihapus.', 'Diterima dan diproses menjadi WebP.',
        $a['ok'] ? ST_OK : ST_FAIL, $a['ok'] ? 'Diterima: ' . $a['res']['file'] . ' (' . $a['res']['file_size'] . ' byte). File uji dihapus.' : 'Ditolak: ' . $a['msg']);

    if (ffmpeg_ready()) {
        $a = upload_attempt('save_video', "ini bukan video\n");
        $add('K-11', 'Unggah ditolak: berkas teks menyamar sebagai video', 'Mengirim teks biasa ke save_video().', 'Ditolak (MIME dan penanda ftyp/EBML diperiksa).',
            $a['ok'] ? ST_FAIL : ST_OK, $a['ok'] ? 'DITERIMA.' : 'Ditolak: ' . $a['msg']);
    } else {
        $add('K-11', 'Unggah ditolak: berkas teks menyamar sebagai video', 'Mengirim teks biasa ke save_video().', 'Ditolak.', ST_SKIP, 'FFmpeg belum siap, jadi uji ini dilewati.');
    }

    // K-12..K-14 folder uploads & berkas teknis
    $htOk = is_file(UPLOAD_DIR . '/.htaccess') && preg_match('/Require\s+all\s+denied|Deny\s+from\s+all/i', (string)file_get_contents(UPLOAD_DIR . '/.htaccess'));
    $probeName = '__uji_' . bin2hex(random_bytes(4)) . '.php';
    $probePath = UPLOAD_DIR . '/media/' . $probeName;
    @file_put_contents($probePath, "<?php echo 'EKSEKUSI_TERJADI'; ?>");
    $pr = http_probe($base . '/uploads/media/' . $probeName);
    @unlink($probePath);
    if ($pr['error']) $st = ST_SKIP; elseif (str_contains($pr['body'], 'EKSEKUSI_TERJADI')) $st = ST_FAIL; else $st = ST_OK;
    $add('K-12', 'Skrip PHP di folder uploads tidak dieksekusi', 'Menaruh berkas PHP uji di uploads/media lalu memintanya lewat HTTP (dihapus setelah uji). .htaccess uploads ' . ($htOk ? 'berisi aturan tolak' : 'TIDAK berisi aturan tolak') . '.', 'Server menjawab 403/404 dan kodenya tidak berjalan.',
        $st, $pr['error'] ? 'Tidak bisa menghubungi server sendiri: ' . $pr['error'] : 'HTTP ' . $pr['status'] . ($st === ST_FAIL ? '. KODE BERJALAN: folder uploads tidak aman.' : '. Kode tidak dieksekusi.'));

    $stray = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_DIR, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->isFile() && preg_match('/\.(php\d?|phtml|phar)$/i', $f->getFilename())) $stray[] = ltrim(str_replace(str_replace('\\', '/', UPLOAD_DIR), '', str_replace('\\', '/', $f->getPathname())), '/');
    $add('K-13', 'Tidak ada skrip PHP tersimpan di folder uploads', 'Memindai seluruh isi folder uploads untuk berkas .php/.phtml/.phar.', 'Folder uploads hanya berisi media (webp, mp4, jpg).',
        $stray ? ST_FAIL : ST_OK, $stray ? 'Ditemukan: ' . implode(', ', $stray) . '. Hapus berkas itu secara manual.' : 'Tidak ada skrip.');

    $listing = [];
    foreach (['/uploads/', '/uploads/media/', '/uploads/thumb/'] as $d) {
        $r = http_probe($base . $d);
        if (!$r['error'] && ($r['status'] === 200 && preg_match('/Index of|<title>Index/i', $r['body']))) $listing[] = $d;
    }
    $add('K-14', 'Daftar isi folder uploads tertutup', 'Meminta /uploads/, /uploads/media/, dan /uploads/thumb/ lewat HTTP.', 'Tidak menampilkan "Index of" (ada index.html kosong atau 403).',
        $listing ? ST_FAIL : ST_OK, $listing ? 'Daftar berkas terbuka di: ' . implode(', ', $listing) : 'Daftar isi folder tidak tampil.');

    $exposed = []; $checked = [];
    foreach (glob($root . '/*.{sql,md,log,zip}', GLOB_BRACE) ?: [] as $f) {
        $n = basename($f); $r = http_probe($base . '/' . rawurlencode($n)); $checked[] = $n;
        if (!$r['error'] && $r['status'] === 200 && strlen($r['body']) > 0) $exposed[] = $n;
    }
    $add('K-15', 'Berkas teknis (.sql, .md, .log, .zip) tidak bisa diunduh', 'Meminta berkas-berkas itu di folder utama lewat HTTP: ' . ($checked ? implode(', ', $checked) : '(tidak ada berkas)') . '.', 'Server menjawab 403/404.',
        $exposed ? ST_FAIL : ST_OK, $exposed ? 'Bisa diunduh publik: ' . implode(', ', $exposed) . '. Periksa .htaccess di folder utama.' : 'Semua ditolak atau tidak ada.');

    // K-16 akses admin tanpa login
    $open = []; $codes = [];
    foreach (['/admin/', '/admin/users.php', '/admin/reports.php', '/admin/evaluasi.php', '/admin/uji_keamanan.php'] as $pth) {
        $r = http_probe($base . $pth);
        $codes[] = $pth . ' → ' . ($r['error'] ?: $r['status']);
        if (!$r['error'] && $r['status'] === 200) $open[] = $pth;
    }
    $add('K-16', 'Halaman admin menolak pengunjung tanpa login', 'Meminta 5 halaman admin tanpa cookie sesi.', 'Dialihkan ke login (302) atau ditolak (403), bukan 200.',
        $open ? ST_FAIL : ST_OK, implode('; ', $codes));

    // K-17 pembatasan percobaan login
    $u = 'uji_keamanan_' . bin2hex(random_bytes(3));
    $w0 = throttle_wait($pdo, 'login', $u);
    for ($i = 0; $i < THROTTLE_MAX; $i++) throttle_fail($pdo, 'login', $u);
    $w1 = throttle_wait($pdo, 'login', $u);
    throttle_clear($pdo, 'login', $u);
    $w2 = throttle_wait($pdo, 'login', $u);
    $add('K-17', 'Login dibatasi setelah percobaan gagal berulang', 'Mensimulasikan ' . THROTTLE_MAX . ' kegagalan untuk username uji lalu memeriksa kunci; data uji dihapus setelahnya.', 'Terkunci setelah ' . THROTTLE_MAX . ' kegagalan (' . (int)(THROTTLE_WINDOW / 60) . ' menit), terbuka lagi setelah dibersihkan.',
        ($w0 === 0 && $w1 > 0 && $w2 === 0) ? ST_OK : ST_FAIL, "Sebelum: {$w0} dtk; sesudah " . THROTTLE_MAX . " gagal: {$w1} dtk; setelah dibersihkan: {$w2} dtk.");

    // K-18..K-19 cookie & header
    $r = http_probe($base . '/login.php');
    $cookieLine = ''; foreach (preg_split('/\r?\n/', $r['headers']) as $h) if (stripos($h, 'Set-Cookie:') === 0 && stripos($h, 'PHPSESSID') !== false) $cookieLine = $h;
    $httpOnly = stripos($cookieLine, 'httponly') !== false; $same = stripos($cookieLine, 'samesite') !== false;
    $add('K-18', 'Cookie sesi memakai HttpOnly dan SameSite', 'Membaca header Set-Cookie dari halaman login.', 'Cookie PHPSESSID memuat HttpOnly dan SameSite.',
        $r['error'] ? ST_SKIP : (($httpOnly && $same) ? ST_OK : ST_FAIL), $r['error'] ?: ($cookieLine ?: 'Cookie sesi tidak terdeteksi.'));
    $hdr = []; foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy'] as $h) $hdr[$h] = stripos($r['headers'], $h . ':') !== false;
    $miss = array_keys(array_filter($hdr, fn($v) => !$v));
    $add('K-19', 'Header keamanan dasar tersedia', 'Membaca header respons halaman login.', 'Ada X-Content-Type-Options, X-Frame-Options, dan Referrer-Policy.',
        $r['error'] ? ST_SKIP : ($miss ? ST_WARN : ST_OK), $r['error'] ?: ($miss ? 'Belum ada: ' . implode(', ', $miss) : 'Ketiganya ada.') . ' (Content-Security-Policy belum dipakai; lihat saran.)');

    // K-20..K-22 konfigurasi
    $add('K-20', 'Transport HTTPS', 'Memeriksa apakah permintaan ini lewat HTTPS.', 'Produksi wajib HTTPS/TLS.',
        $https ? ST_OK : ST_INFO, $https ? 'Halaman ini diakses lewat HTTPS.' : 'Diakses lewat HTTP (wajar di localhost). Uji HTTPS dilakukan manual di server dengan sertifikat (lihat catatan uji manual).');
    $de = strtolower((string)ini_get('display_errors'));
    $add('K-21', 'Pesan error tidak ditampilkan ke pengunjung', 'Membaca pengaturan display_errors di php.ini.', 'Off di produksi (error ditulis ke log).',
        in_array($de, ['1', 'on', 'true', 'yes', 'stdout'], true) ? ST_WARN : ST_OK, 'display_errors = ' . ($de === '' ? 'Off' : $de) . '. Bila On, pesan error membocorkan lokasi folder server.');
    $ep = strtolower((string)ini_get('expose_php'));
    $add('K-22', 'Versi PHP tidak diumumkan', 'Membaca pengaturan expose_php.', 'Off di produksi.',
        in_array($ep, ['1', 'on', 'true'], true) ? ST_WARN : ST_OK, 'expose_php = ' . ($ep === '' ? 'Off' : $ep) . '; PHP ' . PHP_VERSION . '.');
    return $R;
}

function manual_checklist(): array {
    return [
        ['XSS tersimpan', 'Isi keterangan foto dan ulasan dengan <script>alert(1)</script> lalu buka halaman detail.', 'Teks tampil apa adanya, tidak ada kotak peringatan.'],
        ['IDOR hapus foto', 'Login sebagai user B, kirim POST ke delete_photo.php dengan id foto milik user A.', 'Ditolak: hanya pemilik atau admin yang boleh menghapus.'],
        ['Fiksasi sesi', 'Catat PHPSESSID sebelum login, lalu bandingkan setelah login.', 'ID sesi berganti setelah login (session_regenerate_id).'],
        ['HTTPS', 'Aktifkan SSL di Laragon (Menu → Apache → SSL) atau pasang sertifikat di server, lalu buka https://…', 'Halaman terbuka lewat HTTPS; cookie sesi bertanda Secure.'],
        ['Pembatasan di HP/jaringan lain', 'Gagal login 5× dari perangkat A, coba dari perangkat B dengan username yang sama.', 'Perangkat B tidak ikut terkunci (kunci per username + IP).'],
        ['Brute force kode pemulihan', 'Coba kode pemulihan salah berulang pada halaman lupa kata sandi.', 'Terkunci sementara setelah beberapa kali gagal.'],
    ];
}

function report_markdown(array $data): string {
    $R = $data['results'];
    $cnt = array_count_values(array_column($R, 'status'));
    $md  = "# Catatan Uji Keamanan Dasar — Visura\n\n";
    $md .= "- Tanggal uji: " . $data['at'] . "\n- Lingkungan: PHP " . PHP_VERSION . ", " . ($_SERVER['SERVER_SOFTWARE'] ?? 'server tidak dikenal') . "\n- Penguji: " . ($data['by'] ?? '-') . "\n";
    $md .= "- Ringkasan: " . ($cnt[ST_OK] ?? 0) . " lulus, " . ($cnt[ST_FAIL] ?? 0) . " gagal, " . ($cnt[ST_WARN] ?? 0) . " peringatan, " . ($cnt[ST_INFO] ?? 0) . " info, " . ($cnt[ST_SKIP] ?? 0) . " dilewati\n\n";
    $md .= "## A. Uji otomatis\n\n| ID | Pengujian | Cara uji | Hasil diharapkan | Hasil | Status |\n|---|---|---|---|---|---|\n";
    $cell = fn($t) => str_replace(['|', "\n"], ['\\|', ' '], $t);
    foreach ($R as $r) $md .= '| ' . $r['id'] . ' | ' . $cell($r['title']) . ' | ' . $cell($r['how']) . ' | ' . $cell($r['expect']) . ' | ' . $cell($r['detail']) . ' | **' . $r['status'] . "** |\n";
    $md .= "\n## B. Uji manual (isi hasilnya)\n\n| Pengujian | Langkah | Hasil diharapkan | Hasil | Status |\n|---|---|---|---|---|\n";
    foreach (manual_checklist() as [$t, $s, $x]) $md .= '| ' . $cell($t) . ' | ' . $cell($s) . ' | ' . $cell($x) . " |  | ☐ |\n";
    $md .= "\n## C. Kontrol keamanan yang diterapkan\n\n- Kata sandi di-hash bcrypt; kode pemulihan disimpan sebagai hash.\n- Seluruh query memakai prepared statement (PDO).\n- Token CSRF pada setiap formulir POST; keluaran dienkode dengan htmlspecialchars.\n- Unggahan: validasi MIME + magic bytes, batas ukuran, nama berkas acak, hash SHA-256 untuk integritas dan deteksi duplikat; media diproses ulang (metadata EXIF tidak ikut tersimpan di berkas hasil).\n- Pembatasan percobaan login per username + IP dan per IP; sesi HttpOnly + SameSite; ID sesi diganti saat login.\n- Folder uploads menolak eksekusi skrip; berkas teknis (.sql/.md/.log) ditolak lewat .htaccess.\n- Header X-Content-Type-Options, X-Frame-Options, Referrer-Policy.\n\n## D. Saran perbaikan lanjutan\n\n- Aktifkan HTTPS dan flag Secure di server produksi.\n- Matikan display_errors dan expose_php di produksi.\n- Tambahkan Content-Security-Policy setelah skrip inline dipindahkan ke berkas terpisah.\n- Terapkan autentikasi dua langkah untuk akun admin.\n";
    return $md;
}

// ---------- Aksi ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    @set_time_limit(180);
    $_SESSION['uji_keamanan'] = ['at' => date('d-m-Y H:i') . ' WIB', 'by' => current_user()['name'], 'results' => run_security_tests($pdo)];
    header('Location: ' . BASE_URL . '/admin/uji_keamanan.php'); exit;
}
$data = $_SESSION['uji_keamanan'] ?? null;
if (isset($_GET['unduh']) && $data) {
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="catatan-uji-keamanan-visura.md"');
    echo report_markdown($data); exit;
}

$badge = [ST_OK => '#1b6e3c', ST_FAIL => '#b3261e', ST_WARN => '#b26a00', ST_INFO => '#0b6e8a', ST_SKIP => '#5f6f7c'];
$pageTitle = 'Uji Keamanan';
include __DIR__ . '/../includes/header.php';
?>
<h1>Kelola</h1>
<?php admin_tabs($pdo, 'eval'); eval_subnav('keamanan'); ?>
<style>
.eval-table{width:100%;border-collapse:collapse;background:#fff;font-size:.9rem}
.eval-table th,.eval-table td{border:1px solid var(--line);padding:.45rem .6rem;text-align:left;vertical-align:top}
.st{display:inline-block;padding:.1rem .6rem;border-radius:999px;color:#fff;font-weight:700;font-size:.78rem;white-space:nowrap}
.sum{display:flex;gap:.6rem;flex-wrap:wrap;margin:1rem 0}.sum span{padding:.3rem .9rem;border-radius:999px;color:#fff;font-weight:700}
</style>
<p class="muted">Menjalankan uji keamanan dasar terhadap situs ini sendiri. Uji bersifat aman: berkas dan data uji dihapus setelah selesai. Hasilnya bisa diunduh sebagai catatan Markdown untuk laporan.</p>
<form method="post" style="margin:1rem 0"><?= csrf_field() ?><button class="btn" type="submit">Jalankan semua uji</button>
    <?php if ($data): ?> <a class="btn ghost" href="?unduh=1">Unduh catatan (.md)</a><?php endif; ?></form>

<?php if ($data): $cnt = array_count_values(array_column($data['results'], 'status')); ?>
    <p class="muted">Hasil terakhir: <?= e($data['at']) ?> oleh <?= e($data['by']) ?></p>
    <div class="sum"><?php foreach ($badge as $s => $col) if (!empty($cnt[$s])): ?><span style="background:<?= $col ?>"><?= $s ?>: <?= $cnt[$s] ?></span><?php endif; ?></div>
    <div style="overflow-x:auto"><table class="eval-table">
        <tr><th>ID</th><th>Pengujian</th><th>Cara uji</th><th>Hasil diharapkan</th><th>Hasil</th><th>Status</th></tr>
        <?php foreach ($data['results'] as $r): ?>
        <tr><td><?= e($r['id']) ?></td><td><strong><?= e($r['title']) ?></strong></td><td><?= e($r['how']) ?></td><td><?= e($r['expect']) ?></td><td><?= e($r['detail']) ?></td>
            <td><span class="st" style="background:<?= $badge[$r['status']] ?>"><?= e($r['status']) ?></span></td></tr>
        <?php endforeach; ?>
    </table></div>
    <h2 class="sec-title">Uji manual</h2>
    <p class="muted">Tidak bisa diotomatisasi. Lakukan sendiri dan catat hasilnya (templat sudah ada di berkas yang diunduh).</p>
    <div style="overflow-x:auto"><table class="eval-table"><tr><th>Pengujian</th><th>Langkah</th><th>Hasil diharapkan</th></tr>
        <?php foreach (manual_checklist() as [$t, $s, $x]): ?><tr><td><strong><?= e($t) ?></strong></td><td><?= e($s) ?></td><td><?= e($x) ?></td></tr><?php endforeach; ?>
    </table></div>
<?php else: ?>
    <p class="empty">Belum ada hasil. Klik <strong>Jalankan semua uji</strong>.</p>
<?php endif; ?>
<?php include __DIR__ . '/../includes/footer.php'; ?>
