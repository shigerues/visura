<?php
// Foto profil (avatar) pengguna & admin.
// Disimpan sebagai WebP persegi (maks. 256 px) di uploads/avatar/, nama file acak agar cache browser ikut berganti.
// Kolom database: users.avatar (VARCHAR 80, boleh kosong) — dibuat oleh upgrade_database.sql / database.sql.

const AVATAR_MAX_BYTES = 3 * 1024 * 1024;   // 3 MB
const AVATAR_OUT_PX    = 256;
const AVATAR_MIN_PX    = 64;
const AVATAR_MAX_PIXELS = 25_000_000;        // cegah gambar raksasa menghabiskan memori

// Cache id => path avatar (null = tidak punya). Diisi oleh avatar_preload().
function &avatar_store(): array { static $s = []; return $s; }

// Muat avatar beberapa pengguna sekaligus (1 query). Aman jika kolom belum ada: diam saja -> tampil inisial.
function avatar_preload(PDO $pdo, array $ids): void {
    $s = &avatar_store();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0 && !array_key_exists($i, $s))));
    if (!$ids) return;
    foreach ($ids as $i) $s[$i] = null;
    try {
        foreach ($pdo->query('SELECT id, avatar FROM users WHERE avatar IS NOT NULL AND id IN (' . implode(',', $ids) . ')') as $r) {
            $s[(int)$r['id']] = avatar_valid_path($r['avatar']) ? $r['avatar'] : null;
        }
    } catch (Throwable $e) { /* kolom avatar belum ada: abaikan */ }
}
function avatar_path(int $id): ?string { return avatar_store()[$id] ?? null; }
function avatar_valid_path(?string $p): bool { return $p !== null && (bool)preg_match('~^avatar/[0-9]+_[a-f0-9]{20}\.webp$~', $p); }
function avatar_url(?string $p): string { return BASE_URL . '/uploads/' . $p; }

// Hapus berkas avatar lama dari disk (hanya jika nama berkasnya sesuai pola avatar kita)
function avatar_unlink(?string $p): void {
    if (avatar_valid_path($p)) @unlink(UPLOAD_DIR . '/' . $p);
}

// Validasi + olah unggahan menjadi avatar WebP persegi. Mengembalikan path relatif (mis. "avatar/5_ab12....webp").
function avatar_save(array $file, int $userId): string {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new RuntimeException('Ukuran foto maksimal 3 MB.');
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('Pilih foto terlebih dahulu.');
    if ($file['size'] > AVATAR_MAX_BYTES) throw new RuntimeException('Ukuran foto maksimal 3 MB.');
    if (!is_uploaded_file($file['tmp_name']) && !defined('AVATAR_ALLOW_CLI')) throw new RuntimeException('Unggahan tidak valid.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $head = (string)file_get_contents($file['tmp_name'], false, null, 0, 12);
    $magicOk = match ($mime) {
        'image/jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
        'image/png'  => str_starts_with($head, "\x89PNG"),
        'image/webp' => substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP',
        default      => false,
    };
    if (!$magicOk) throw new RuntimeException('Hanya file JPG, PNG, atau WebP yang valid.');

    $info = @getimagesize($file['tmp_name']);
    if (!$info) throw new RuntimeException('File gambar rusak.');
    [$w, $h] = $info;
    if ($w * $h > AVATAR_MAX_PIXELS) throw new RuntimeException('Resolusi foto terlalu besar. Perkecil dulu fotonya.');
    if (min($w, $h) < AVATAR_MIN_PX) throw new RuntimeException('Foto terlalu kecil (minimal ' . AVATAR_MIN_PX . ' piksel).');

    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
        'image/png'  => @imagecreatefrompng($file['tmp_name']),
        'image/webp' => @imagecreatefromwebp($file['tmp_name']),
    };
    if (!$src) throw new RuntimeException('File gambar rusak.');
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {      // luruskan orientasi dari kamera ponsel
        $ex = @exif_read_data($file['tmp_name']);
        $deg = [3 => 180, 6 => -90, 8 => 90][$ex['Orientation'] ?? 1] ?? 0;
        if ($deg) { $rot = imagerotate($src, $deg, 0); if ($rot) { $src = $rot; } }
    }
    imagepalettetotruecolor($src);
    $sw = imagesx($src); $sh = imagesy($src);
    $side = min($sw, $sh);                                                  // potong persegi dari tengah
    $out  = min(AVATAR_OUT_PX, $side);
    $dst  = imagecreatetruecolor($out, $out);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));         // latar putih untuk PNG transparan
    imagecopyresampled($dst, $src, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), $out, $out, $side, $side);

    $dir = UPLOAD_DIR . '/avatar';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) throw new RuntimeException('Folder penyimpanan foto profil tidak bisa dibuat.');
    $rel = 'avatar/' . $userId . '_' . bin2hex(random_bytes(10)) . '.webp';
    if (!imagewebp($dst, UPLOAD_DIR . '/' . $rel, 82)) throw new RuntimeException('Gagal menyimpan foto profil.');
    return $rel;                                                            // metadata (EXIF/GPS) otomatis hilang karena di-encode ulang
}

// Simpan avatar baru untuk pengguna dan hapus berkas lamanya.
function avatar_set(PDO $pdo, int $userId, ?string $newPath): void {
    try {
        $st = $pdo->prepare('SELECT avatar FROM users WHERE id = ?'); $st->execute([$userId]);
        $old = $st->fetchColumn();
        $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$newPath, $userId]);
    } catch (PDOException $e) {
        avatar_unlink($newPath);
        throw new RuntimeException('Database belum diperbarui. Jalankan upgrade_database.sql dulu.');
    }
    avatar_unlink(is_string($old) ? $old : null);
}
