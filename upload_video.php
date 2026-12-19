<?php
/**
 * Handler Unggah Video Kunjungan — Visura
 * Lokasi file aktif: C:\laragon\www\visura\upload_video.php
 * (Pastikan BUKAN disimpan di folder duplikat visura\visura\ maupun uploads\video\video.php)
 *
 * Fitur:
 * - Validasi login, hak akses (bukan admin), metode POST, dan token CSRF.
 * - Kompresi video dengan FFmpeg (batas waktu eksekusi 600 detik).
 * - Validasi tempat wisata dan deteksi duplikat berdasarkan hash SHA-256.
 * - Penyimpanan rating bintang opsional (1–5) ke tabel `reviews`
 *   tanpa menimpa komentar ulasan sebelumnya yang sudah terisi.
 * - Pembersihan otomatis file video & poster jika penyimpanan database gagal.
 */

require_once __DIR__ . '/includes/functions.php';
require_login();

// Akun admin hanya memantau kiriman pengunjung, tidak mengunggah media
if ((current_user()['role'] ?? '') === 'admin') {
    flash_set('error', 'Akun admin tidak dipakai untuk mengunggah. Admin hanya memantau kiriman pengunjung.');
    header('Location: ' . BASE_URL . '/gallery.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . BASE_URL . '/');
    exit;
}

csrf_check();
set_time_limit(600); // kompresi video bisa memakan waktu

// Validasi tempat wisata tujuan
$st = $pdo->prepare('SELECT id, slug FROM destinations WHERE id = ?');
$st->execute([(int)($_POST['destination_id'] ?? 0)]);
$dest = $st->fetch();

if (!$dest) {
    flash_set('error', 'Tempat wisata tidak valid.');
    header('Location: ' . BASE_URL . '/gallery.php');
    exit;
}

$back = BASE_URL . '/detail.php?slug=' . urlencode($dest['slug']);
$r    = null;

try {
    // Proses validasi, kompresi H.264, dan pembuatan poster video
    $r = save_video($_FILES['video'] ?? []);

    // Tolak duplikat berdasarkan hash SHA-256 file asli
    $dup = $pdo->prepare('SELECT 1 FROM media WHERE sha256 = ?');
    $dup->execute([$r['sha']]);
    if ($dup->fetchColumn()) {
        @unlink(UPLOAD_DIR . '/' . $r['file']);
        @unlink(UPLOAD_DIR . '/' . $r['thumb']);
        $r = null;
        throw new RuntimeException('Video ini sudah pernah diunggah.');
    }

    // Validasi tanggal kunjungan (format YYYY-MM-DD dan tidak melebihi hari ini)
    $visited = is_string($_POST['visited_at'] ?? null) ? $_POST['visited_at'] : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visited) || $visited > date('Y-m-d')) {
        $visited = date('Y-m-d');
    }

    $caption = mb_substr(trim(is_string($_POST['caption'] ?? null) ? $_POST['caption'] : ''), 0, 200);
    $userId  = (int)current_user()['id'];

    // Simpan metadata video ke tabel `media` (struktur kolom dipertahankan sama seperti file asli)
    $pdo->prepare(
        'INSERT INTO media (
            destination_id, user_id, kind, file_path, thumb_path,
            caption, width, height, duration, original_size,
            file_size, sha256, visited_at
         ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        (int)$dest['id'],
        $userId,
        'video',
        $r['file'],
        $r['thumb'],
        $caption,
        $r['w'],
        $r['h'],
        $r['duration'],
        $r['original_size'],
        $r['file_size'],
        $r['sha'],
        $visited,
    ]);

    // Simpan rating bintang (opsional, 1–5) ke tabel `reviews` agar sinkron dengan katalog, detail, dan galeri.
    // Jika pengguna sudah pernah menulis komentar ulasan sebelumnya, komentar lama tetap dipertahankan.
    $rating     = (int)($_POST['rating'] ?? 0);
    $ratingNote = '';
    if ($rating >= 1 && $rating <= 5) {
        try {
            $pdo->prepare(
                "INSERT INTO reviews (destination_id, user_id, rating, comment)
                 VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                     rating  = VALUES(rating),
                     comment = IF(comment IS NULL OR comment = '', VALUES(comment), comment)"
            )->execute([(int)$dest['id'], $userId, $rating, $caption]);
            $ratingNote = " Rating {$rating}/5 tersimpan.";
        } catch (PDOException $ex) {
            error_log('Gagal menyimpan rating saat unggah video: ' . $ex->getMessage());
            $ratingNote = ' (Catatan: rating belum berhasil disimpan.)';
        }
    }

    // Hitung penghematan ukuran file secara aman dari pembagian nol
    $origSize = (int)($r['original_size'] ?? 0);
    $fileSize = (int)($r['file_size'] ?? 0);
    $saved    = $origSize > 0 ? max(0, round((1 - $fileSize / $origSize) * 100)) : 0;
    $mb       = fn(int $b) => number_format($b / 1048576, 1, ',', '.');

    flash_set(
        'success',
        "Video berhasil diunggah. Ukuran berkurang {$saved}% ({$mb($origSize)} MB → {$mb($fileSize)} MB).{$ratingNote}"
    );
} catch (RuntimeException $ex) {
    flash_set('error', $ex->getMessage());
} catch (PDOException $ex) {
    // Hapus file fisik video & poster yang sudah terlanjur tersimpan jika query INSERT gagal
    if (is_array($r)) {
        if (!empty($r['file'])) {
            @unlink(UPLOAD_DIR . '/' . $r['file']);
        }
        if (!empty($r['thumb'])) {
            @unlink(UPLOAD_DIR . '/' . $r['thumb']);
        }
    }
    error_log('Kesalahan database di upload_video.php: ' . $ex->getMessage());
    flash_set('error', 'Terjadi kesalahan saat menyimpan data video ke database.');
}

header('Location: ' . $back);
exit;