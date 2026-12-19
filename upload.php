<?php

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
    // Proses validasi, resize, kompresi WebP, auto-enhance, dan opsi CLAHE
    $r = save_image($_FILES['photo'] ?? [], !empty($_POST['clahe']));

    // Cek duplikat foto berdasarkan hash SHA-256
    $dup = $pdo->prepare('SELECT 1 FROM media WHERE sha256 = ?');
    $dup->execute([$r['sha']]);
    if ($dup->fetchColumn()) {
        unlink_media_files(['file_path' => $r['file'], 'thumb_path' => $r['thumb']]);
        $r = null;
        throw new RuntimeException('Foto ini sudah pernah diunggah.');
    }

    // Validasi tanggal kunjungan (format YYYY-MM-DD dan tidak melebihi hari ini)
    $visited = is_string($_POST['visited_at'] ?? null) ? $_POST['visited_at'] : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $visited) || $visited > date('Y-m-d')) {
        $visited = $r['taken'] ?? date('Y-m-d');
    }

    // Jika tanggal masih bawaan hari ini dan EXIF memiliki tanggal pengambilan lebih lama, pakai tanggal EXIF
    $usedExifDate = false;
    if ($visited === date('Y-m-d') && !empty($r['taken']) && $r['taken'] < date('Y-m-d')) {
        $visited      = $r['taken'];
        $usedExifDate = true;
    }

    $enh     = is_array($r['enh'] ?? null) ? $r['enh'] : [];
    $gps     = is_array($r['gps'] ?? null) ? $r['gps'] : null;
    $caption = mb_substr(trim(is_string($_POST['caption'] ?? null) ? $_POST['caption'] : ''), 0, 200);
    $userId  = (int)current_user()['id'];

    // Simpan metadata foto ke tabel `media`
    $pdo->prepare(
        'INSERT INTO media (
            destination_id, user_id, file_path, thumb_path, caption,
            width, height, original_size, file_size, sha256, visited_at,
            clahe, contrast_before, contrast_after,
            taken_at, gps_lat, gps_lng, enhanced,
            brightness_before, brightness_after, enh_contrast_before, enh_contrast_after, enh_gamma
         ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?, ?,?,?,?,?,?,?,?,?)'
    )->execute([
        (int)$dest['id'],
        $userId,
        $r['file'],
        $r['thumb'],
        $caption,
        $r['w'],
        $r['h'],
        $r['original_size'],
        $r['file_size'],
        $r['sha'],
        $visited,
        !empty($r['clahe']) ? 1 : 0,
        $r['contrast_before'] ?? null,
        $r['contrast_after'] ?? null,
        $r['taken_at'] ?? null,
        $gps[0] ?? null,
        $gps[1] ?? null,
        !empty($enh['apply']) ? 1 : 0,
        $enh['brightness_before'] ?? null,
        $enh['brightness_after'] ?? null,
        $enh['contrast_before'] ?? null,
        $enh['contrast_after'] ?? null,
        $enh['gamma'] ?? null,
    ]);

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
            error_log('Gagal menyimpan rating saat unggah foto: ' . $ex->getMessage());
            $ratingNote = ' (Catatan: rating belum berhasil disimpan.)';
        }
    }

    // Susun pesan ringkasan hasil kompresi, CLAHE, auto-enhance, EXIF, dan rating
    $saved = ($r['original_size'] ?? 0) > 0
        ? max(0, round((1 - $r['file_size'] / $r['original_size']) * 100))
        : 0;
    $note  = !empty($r['clahe'])
        ? ' Kontras diperbaiki (CLAHE): '
          . number_format((float)$r['contrast_before'], 1, ',', '.')
          . ' → '
          . number_format((float)$r['contrast_after'], 1, ',', '.') . '.'
        : '';
    $extra = ' ' . enhance_note($enh)
           . ($gps ? ' Lokasi foto terbaca dari EXIF.' : '')
           . ($usedExifDate ? ' Tanggal kunjungan diisi dari EXIF (' . tgl_id($visited) . ').' : '')
           . $ratingNote;

    flash_set('success', "Foto berhasil diunggah. Ukuran berkurang {$saved}% setelah dikompresi.$note$extra");
} catch (RuntimeException $ex) {
    flash_set('error', $ex->getMessage());
} catch (PDOException $ex) {
    // Hapus file fisik yang sudah terlanjur tersimpan jika query INSERT gagal
    if (is_array($r) && isset($r['file'], $r['thumb'])) {
        unlink_media_files(['file_path' => $r['file'], 'thumb_path' => $r['thumb']]);
    }
    error_log('Kesalahan database di upload.php: ' . $ex->getMessage());
    flash_set('error', 'Terjadi kesalahan saat menyimpan data foto ke database.');
}

header('Location: ' . $back);
exit;