<?php
// Diagnosa "tidak bisa login" lewat terminal. Menunjukkan penyebab pastinya, lalu menawarkan perbaikan.
//
//   Laragon : buka Terminal Laragon di folder proyek, lalu:   php cek_login.php
//
// Hanya bisa dijalankan dari terminal (lewat browser hasilnya 404).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/includes/functions.php';

function baca(string $label): string { echo $label . ': '; return rtrim((string)fgets(STDIN), "\r\n"); }
function ya(string $q): bool { return in_array(strtolower(trim(baca($q . ' (y/n)'))), ['y', 'ya'], true); }
function ok(string $m)   { echo "  [OK]       $m\n"; }
function bad(string $m)  { echo "  [MASALAH]  $m\n"; }
function info(string $m) { echo "  [info]     $m\n"; }

echo "== Diagnosa login Visura ==\n";
$ketik = trim(baca('Username yang Anda ketik di halaman login'));
$pw    = baca('Kata sandi yang Anda yakini benar (terlihat saat diketik)');
echo "\n";

// 1) Akun
$cari = substr(strtolower(trim($ketik)), 0, 30);          // persis seperti login.php
echo "1. Akun\n";
if ($cari !== $ketik) info("Aplikasi mencari username \"$cari\" (huruf kecil, spasi pinggir dibuang).");
$st = $pdo->prepare('SELECT * FROM users WHERE username = ?'); $st->execute([$cari]);
$u = $st->fetch();
if (!$u) {
    bad("Username \"$cari\" TIDAK ADA di database. Login memakai USERNAME, bukan nama lengkap atau email.");
    $like = '%' . addcslashes($cari, '%_\\') . '%';
    $sg = $pdo->prepare('SELECT username, name, role FROM users WHERE username LIKE ? OR name LIKE ? ORDER BY username LIMIT 8');
    $sg->execute([$like, $like]);
    $rows = $sg->fetchAll();
    if ($rows) { echo "     Mungkin yang Anda maksud:\n"; foreach ($rows as $r) echo "       - username: {$r['username']}   (nama: {$r['name']}, {$r['role']})\n"; }
    else info('Tidak ada akun yang mirip. Daftar semua username: SELECT username, name, role FROM users;');
    exit("\nSelesai. Pakai username yang benar lalu jalankan lagi.\n");
}
ok("Ditemukan: id={$u['id']}, nama=\"{$u['name']}\", peran={$u['role']}.");

// 2) Format hash kata sandi
echo "2. Penyimpanan kata sandi\n";
$h = (string)$u['password_hash'];
$bcrypt = password_get_info($h)['algoName'] === 'bcrypt';
if ($bcrypt) ok('Format hash benar (bcrypt).');
else {
    $jenis = strlen($h) === 32 && ctype_xdigit($h) ? 'MD5' : (strlen($h) < 30 ? 'teks biasa' : 'format tidak dikenal');
    bad("Kolom password_hash BUKAN bcrypt (terlihat seperti $jenis, panjang " . strlen($h) . "). Biasanya terjadi kalau kata sandi diubah langsung di phpMyAdmin. Login pasti gagal.");
}

// 3) Kecocokan kata sandi
echo "3. Kecocokan kata sandi\n";
$cocok = $bcrypt && password_verify($pw, $h);
if ($cocok) ok('Kata sandi yang Anda ketik COCOK dengan akun ini.');
else {
    if ($bcrypt) {
        bad('Kata sandi tidak cocok dengan yang tersimpan.');
        if ($pw !== trim($pw) && password_verify(trim($pw), $h)) bad('Cocok kalau spasi di awal/akhir dibuang. Pastikan tidak ada spasi tersisa saat mengetik/menempel.');
        info('Panjang yang Anda ketik: ' . strlen($pw) . ' karakter. Periksa huruf besar/kecil dan Caps Lock.');
    }
}

// 4) Pembatas percobaan gagal
echo "4. Blokir percobaan gagal (batas " . THROTTLE_MAX . "x per username, " . THROTTLE_MAX_IP . "x per IP, dalam " . (int)(THROTTLE_WINDOW / 60) . " menit)\n";
$diblokir = false;
try {
    $w = (int)THROTTLE_WINDOW;
    $a = $pdo->prepare("SELECT ip, COUNT(*) n, GREATEST(0, $w - TIMESTAMPDIFF(SECOND, MIN(created_at), NOW())) AS sisa
                        FROM login_attempts WHERE kind = 'login' AND username = ? AND created_at > (NOW() - INTERVAL $w SECOND) GROUP BY ip");
    $a->execute([$cari]);
    $per = $a->fetchAll();
    foreach ($per as $r) {
        if ((int)$r['n'] >= THROTTLE_MAX) { $diblokir = true; bad("IP {$r['ip']} DIBLOKIR untuk username ini ({$r['n']} gagal). Sisa sekitar " . (int)ceil($r['sisa'] / 60) . " menit. Selama diblokir, kata sandi yang BENAR pun ditolak."); }
        else info("IP {$r['ip']}: {$r['n']} percobaan gagal (belum diblokir).");
    }
    $b = $pdo->query("SELECT ip, COUNT(*) n FROM login_attempts WHERE kind = 'login' AND created_at > (NOW() - INTERVAL $w SECOND) GROUP BY ip HAVING n >= " . (int)THROTTLE_MAX_IP)->fetchAll();
    foreach ($b as $r) { $diblokir = true; bad("IP {$r['ip']} diblokir karena {$r['n']} kegagalan dari semua username."); }
    if (!$diblokir && !$per) ok('Tidak ada catatan gagal. Tidak sedang diblokir.');
    elseif (!$diblokir) ok('Tidak sedang diblokir.');
} catch (Throwable $e) { info('Tabel login_attempts tidak bisa dibaca: ' . $e->getMessage()); }

// 5) Status lain
echo "5. Status lain\n";
if (!empty($u['must_change_password'])) info('Akun ini memakai kata sandi SEMENTARA: setelah login Anda akan diminta membuat kata sandi baru (normal).');
else ok('Tidak ada kewajiban ganti kata sandi.');

// Ringkasan + perbaikan
echo "\n== Ringkasan ==\n";
if ($cocok && !$diblokir) echo "Akun, hash, dan kata sandi BENAR dan tidak diblokir. Jika di browser tetap gagal: pastikan mengetik username (bukan nama), matikan isian otomatis browser yang mungkin\nmemasukkan kata sandi LAMA (centang \"Tampilkan kata sandi\" untuk melihat isi kolomnya), dan coba jendela penyamaran.\n";
if ($diblokir && ya("\nBuka blokir sekarang (hapus semua catatan gagal login)?")) {
    $pdo->exec("DELETE FROM login_attempts WHERE kind = 'login'"); echo "Blokir dibuka. Coba login lagi.\n";
}
if (!$cocok && ya("\nAtur ulang kata sandi akun \"{$u['username']}\" sekarang?")) {
    $min = $u['role'] === 'admin' ? 12 : 8;
    $n1 = baca("Kata sandi baru (minimal $min karakter)"); $n2 = baca('Ulangi kata sandi baru');
    if (strlen($n1) < $min) exit("Kata sandi minimal $min karakter. Tidak ada yang diubah.\n");
    if ($n1 !== $n2)        exit("Kedua kata sandi tidak sama. Tidak ada yang diubah.\n");
    $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')->execute([password_hash($n1, PASSWORD_BCRYPT), $u['id']]);
    try { $pdo->exec("DELETE FROM login_attempts WHERE kind = 'login'"); } catch (Throwable $e) {}
    echo "Kata sandi diperbarui dan blokir dibersihkan. Silakan login dengan username \"{$u['username']}\".\n";
}
