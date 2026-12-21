<?php
$rootDir = dirname(__DIR__);
if (is_file($rootDir . '/config.php')) {
    require_once $rootDir . '/config.php';
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Gunakan koneksi PDO yang sudah ada dari config.php atau env Railway
$visuraPdo = (isset($pdo) && $pdo instanceof PDO) ? $pdo : null;
if (!$visuraPdo) {
    $host   = getenv('MYSQLHOST') ?: 'mysql.railway.internal';
    $port   = getenv('MYSQLPORT') ?: '3306';
    $dbName = getenv('MYSQLDATABASE') ?: 'railway';
    $dbUser = getenv('MYSQLUSER') ?: 'root';
    $dbPass = getenv('MYSQLPASSWORD') ?: '';
    $visuraPdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

// Verifikasi akun admin langsung dari database
$uid = $_SESSION['user']['id']
    ?? $_SESSION['user_id']
    ?? $_SESSION['uid']
    ?? null;

$adminUserId = 0;
if ($uid !== null && is_numeric($uid)) {
    $st = $visuraPdo->prepare('SELECT id, role FROM users WHERE id = ? LIMIT 1');
    $st->execute([(int)$uid]);
    $uRow = $st->fetch(PDO::FETCH_ASSOC);
    if ($uRow && strtolower((string)$uRow['role']) === 'admin') {
        $adminUserId = (int)$uRow['id'];
    }
}
if ($adminUserId === 0) {
    header('Location: ../login.php');
    exit;
}

if (empty($_SESSION['csrf_admin_upload'])) {
    $_SESSION['csrf_admin_upload'] = bin2hex(random_bytes(32));
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function tableCols(PDO $pdo, string $table): array
{
    $cols = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cols[$r['Field']] = $r;
    }
    return $cols;
}

function primaryKeyCol(array $cols): string
{
    foreach ($cols as $f => $info) {
        if (($info['Key'] ?? '') === 'PRI') return $f;
    }
    return array_key_first($cols) ?: 'id';
}

function firstCol(array $cols, array $candidates): ?string
{
    foreach ($candidates as $c) {
        if (isset($cols[$c])) return $c;
    }
    return null;
}

function parseEnumOpts(string $type): array
{
    if (!preg_match('/^enum\((.+)\)$/i', $type, $m)) return [];
    preg_match_all("/'((?:[^']|'')*)'/", $m[1], $vals);
    return array_map(fn($v) => str_replace("''", "'", $v), $vals[1]);
}

function pickEnumOpt(array $options, array $preferred): string
{
    foreach ($preferred as $pref) {
        foreach ($options as $opt) {
            if (strtolower($opt) === strtolower($pref)) return $opt;
        }
    }
    return $options[0] ?? '';
}

function coerceColVal($val, array $info)
{
    $type = strtolower($info['Type']);
    $enumOpts = parseEnumOpts($info['Type']);
    if ($enumOpts) {
        return is_array($val) ? pickEnumOpt($enumOpts, $val) : pickEnumOpt($enumOpts, [(string)$val]);
    }
    if (is_array($val)) {
        $val = $val[0] ?? '';
    }
    if (preg_match('/int|bit/', $type)) {
        if (is_numeric($val)) return (int)$val;
        return in_array(strtolower((string)$val), ['approved', 'published', 'active', 'visible', 'ok'], true) ? 1 : 0;
    }
    if (preg_match('/decimal|float|double/', $type)) {
        return is_numeric($val) ? (float)$val : 0;
    }
    if (str_starts_with($type, 'date') && !str_starts_with($type, 'datetime') && is_string($val)) {
        return substr($val, 0, 10);
    }
    return $val;
}

function defaultRequiredVal(string $field, array $info, array $ctx)
{
    $type = strtolower($info['Type']);
    $f = strtolower($field);
    if (str_starts_with($type, 'enum(')) {
        $opts = parseEnumOpts($info['Type']);
        if (str_contains($f, 'status')) return pickEnumOpt($opts, ['approved', 'published', 'active', 'visible', 'ok']);
        if (str_contains($f, 'type') || str_contains($f, 'kind')) return pickEnumOpt($opts, ['image', 'photo', 'foto']);
        return $opts[0] ?? '';
    }
    if (preg_match('/int|bit/', $type)) {
        if (str_contains($f, 'dest')) return $ctx['destination_id'] ?? 0;
        if (str_contains($f, 'user') || str_contains($f, 'upload') || str_contains($f, 'author') || str_contains($f, 'created_by')) {
            return $ctx['user_id'] ?? 0;
        }
        return 0;
    }
    if (preg_match('/decimal|float|double/', $type)) return 0;
    if (str_starts_with($type, 'date') && !str_starts_with($type, 'datetime')) return date('Y-m-d');
    if (preg_match('/datetime|timestamp/', $type)) return date('Y-m-d H:i:s');
    if (str_starts_with($type, 'time')) return '09:00:00';
    if ($type === 'json') return '[]';
    return $ctx['text'] ?? '';
}

function exifRationalToFloat(string $val): float
{
    if (str_contains($val, '/')) {
        [$num, $den] = array_pad(explode('/', $val, 2), 2, '1');
        return ((float)$den != 0.0) ? ((float)$num / (float)$den) : 0.0;
    }
    return (float)$val;
}

function exifGpsDecimal(array $parts, string $ref): float
{
    $deg = isset($parts[0]) ? exifRationalToFloat((string)$parts[0]) : 0.0;
    $min = isset($parts[1]) ? exifRationalToFloat((string)$parts[1]) : 0.0;
    $sec = isset($parts[2]) ? exifRationalToFloat((string)$parts[2]) : 0.0;
    $dec = $deg + ($min / 60.0) + ($sec / 3600.0);
    return in_array(strtoupper($ref), ['S', 'W'], true) ? -$dec : $dec;
}

function saveResized(string $srcPath, string $mime, string $targetNoExt, int $maxDim, int $quality): ?array
{
    if ($mime === 'image/jpeg') {
        $src = @imagecreatefromjpeg($srcPath);
    } elseif ($mime === 'image/png') {
        $src = @imagecreatefrompng($srcPath);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($srcPath);
    } else {
        return null;
    }
    if (!$src) return null;

    // Perbaiki orientasi kamera HP berdasarkan EXIF
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($srcPath);
        $orient = (int)($exif['Orientation'] ?? 1);
        if ($orient === 3) {
            $rot = imagerotate($src, 180, 0);
            if ($rot) $src = $rot;
        } elseif ($orient === 6) {
            $rot = imagerotate($src, -90, 0);
            if ($rot) $src = $rot;
        } elseif ($orient === 8) {
            $rot = imagerotate($src, 90, 0);
            if ($rot) $src = $rot;
        }
    }

    $w = imagesx($src);
    $h = imagesy($src);
    $scale = (max($w, $h) > $maxDim) ? ($maxDim / max($w, $h)) : 1.0;
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));

    $useWebp = function_exists('imagewebp');
    $dst = imagecreatetruecolor($nw, $nh);
    if ($useWebp) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
    } else {
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

    // watermark VISURA dengan latar gelap semi-transparan
    $wmText = 'VISURA';
    $font = 5;
    $tw = imagefontwidth($font) * strlen($wmText);
    $th = imagefontheight($font);
    $padX = 8;
    $padY = 5;
    $wx = max(8, $nw - $tw - $padX - 10);
    $wy = max(8, $nh - $th - $padY - 10);
    imagealphablending($dst, true);
    $bg = imagecolorallocatealpha($dst, 0, 0, 0, 60);
    $fg = imagecolorallocatealpha($dst, 255, 255, 255, 10);
    imagefilledrectangle($dst, $wx - $padX, $wy - $padY, $wx + $tw + $padX, $wy + $th + $padY, $bg);
    imagestring($dst, $font, $wx, $wy, $wmText, $fg);

    if ($useWebp) {
        $outPath = $targetNoExt . '.webp';
        $ok = imagewebp($dst, $outPath, $quality);
        $outMime = 'image/webp';
    } else {
        $outPath = $targetNoExt . '.jpg';
        $ok = imagejpeg($dst, $outPath, $quality);
        $outMime = 'image/jpeg';
    }

    unset($src, $dst);
    if (!$ok || !is_file($outPath)) return null;

    return [
        'filename' => basename($outPath),
        'width'    => $nw,
        'height'   => $nh,
        'size'     => (int)(filesize($outPath) ?: 0),
        'mime'     => $outMime,
    ];
}

$destCols = tableCols($visuraPdo, 'destinations');
$destPk   = primaryKeyCol($destCols);
$destName = firstCol($destCols, ['name', 'title', 'nama', 'nama_destinasi']) ?? $destPk;
$destCoverCols = array_values(array_filter(
    ['cover_image', 'cover', 'thumbnail', 'thumb', 'image', 'foto_utama', 'photo', 'cover_path'],
    fn($c) => isset($destCols[$c])
));

$mediaCols = tableCols($visuraPdo, 'media');
$mediaPk   = primaryKeyCol($mediaCols);
$mDestCol  = firstCol($mediaCols, ['destination_id', 'dest_id', 'wisata_id', 'place_id']) ?? 'destination_id';
$mCoverFlags = array_values(array_filter(
    ['is_cover', 'is_primary', 'is_featured'],
    fn($c) => isset($mediaCols[$c])
));

$destinations = $visuraPdo->query("SELECT * FROM `destinations` ORDER BY `{$destName}` ASC")->fetchAll(PDO::FETCH_ASSOC);
$destNamesById = [];
foreach ($destinations as $d) {
    $destNamesById[(int)$d[$destPk]] = (string)$d[$destName];
}

$selectedDest = (int)($_POST['dest_id'] ?? $_GET['dest'] ?? 0);
$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['csrf_admin_upload'], $csrf)) {
        $errors[] = 'Sesi form tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (!isset($destNamesById[$selectedDest])) {
        $errors[] = 'Pilih destinasi wisata yang valid.';
    } elseif (empty($_FILES['photos']['name'][0])) {
        $errors[] = 'Pilih minimal satu file foto terlebih dahulu.';
    } else {
        $uploadRoot = $rootDir . '/uploads';
        foreach (['media', 'mid', 'thumb'] as $sub) {
            $dir = "{$uploadRoot}/{$sub}";
            if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
                $errors[] = "Gagal membuat folder uploads/{$sub}.";
            }
        }

        $setCover = !empty($_POST['set_cover']);
        $captionInput = trim((string)($_POST['caption'] ?? ''));
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $maxBytes = 20 * 1024 * 1024; // 20 MB per foto
        $uploadedCount = 0;

        if (!$errors) {
            $fileCount = count($_FILES['photos']['name']);
            for ($i = 0; $i < $fileCount; $i++) {
                $origName = (string)($_FILES['photos']['name'][$i] ?? 'foto');
                $errCode  = (int)($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                $tmpPath  = (string)($_FILES['photos']['tmp_name'][$i] ?? '');
                $size     = (int)($_FILES['photos']['size'][$i] ?? 0);

                if ($errCode === UPLOAD_ERR_NO_FILE) continue;
                if ($errCode !== UPLOAD_ERR_OK) {
                    $errors[] = "Gagal mengunggah {$origName} (kode error {$errCode}).";
                    continue;
                }
                if ($size <= 0 || $size > $maxBytes) {
                    $errors[] = "Ukuran {$origName} melebihi batas 20 MB.";
                    continue;
                }

                $mime = (string)$finfo->file($tmpPath);
                if (!in_array($mime, $allowedMimes, true) || @getimagesize($tmpPath) === false) {
                    $errors[] = "Format {$origName} tidak didukung (gunakan JPG, PNG, atau WebP).";
                    continue;
                }

                // Ekstrak EXIF sebelum di-encode ulang
                $visitDate = date('Y-m-d');
                $capturedAt = date('Y-m-d H:i:s');
                $lat = null;
                $lng = null;
                if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                    $exif = @exif_read_data($tmpPath);
                    if (!empty($exif['DateTimeOriginal'])) {
                        $ts = strtotime(preg_replace('/^(\d{4}):(\d{2}):(\d{2})/', '$1-$2-$3', (string)$exif['DateTimeOriginal']));
                        if ($ts) {
                            $visitDate = date('Y-m-d', $ts);
                            $capturedAt = date('Y-m-d H:i:s', $ts);
                        }
                    }
                    if (!empty($exif['GPSLatitude']) && !empty($exif['GPSLatitudeRef']) && !empty($exif['GPSLongitude']) && !empty($exif['GPSLongitudeRef'])) {
                        $lat = exifGpsDecimal((array)$exif['GPSLatitude'], (string)$exif['GPSLatitudeRef']);
                        $lng = exifGpsDecimal((array)$exif['GPSLongitude'], (string)$exif['GPSLongitudeRef']);
                    }
                }

                $baseId = bin2hex(random_bytes(8));
                $main  = saveResized($tmpPath, $mime, "{$uploadRoot}/media/{$baseId}", 1600, 82);
                $mid   = saveResized($tmpPath, $mime, "{$uploadRoot}/mid/{$baseId}", 900, 80);
                $thumb = saveResized($tmpPath, $mime, "{$uploadRoot}/thumb/{$baseId}", 480, 78);

                if (!$main || !$mid || !$thumb) {
                    $errors[] = "Gagal memproses gambar {$origName}.";
                    continue;
                }

                // Path disimpan tanpa awalan "uploads/" agar tidak dobel /uploads/uploads/
                $relMedia = 'media/' . $main['filename'];
                $relMid   = 'mid/' . $mid['filename'];
                $relThumb = 'thumb/' . $thumb['filename'];
                $isFirstCover = ($setCover && $uploadedCount === 0) ? 1 : 0;
                $destLabel = $destNamesById[$selectedDest];
                $finalCaption = $captionInput !== '' ? $captionInput : ('Foto ' . $destLabel);
                $now = date('Y-m-d H:i:s');

                if ($isFirstCover && $mCoverFlags) {
                    $resetSql = implode(', ', array_map(fn($cf) => "`{$cf}` = 0", $mCoverFlags));
                    $visuraPdo->prepare("UPDATE `media` SET {$resetSql} WHERE `{$mDestCol}` = ?")->execute([$selectedDest]);
                }

                $candidates = [
                    'destination_id' => $selectedDest,
                    'user_id'        => $adminUserId,
                    'uploaded_by'    => $adminUserId,
                    'created_by'     => $adminUserId,
                    'media_type'     => ['image', 'photo', 'foto'],
                    'type'           => ['image', 'photo', 'foto'],
                    'kind'           => ['image', 'photo', 'foto'],
                    'file_type'      => ['image', 'photo', 'foto'],
                    'mime_type'      => $main['mime'],
                    'mime'           => $main['mime'],
                    'filename'       => $main['filename'],
                    'file_name'      => $main['filename'],
                    'stored_name'    => $main['filename'],
                    'original_name'  => substr(basename($origName), 0, 180),
                    'file_path'      => $relMedia,
                    'path'           => $relMedia,
                    'filepath'       => $relMedia,
                    'media_path'     => $relMedia,
                    'url'            => $relMedia,
                    'src'            => $relMedia,
                    'mid_path'       => $relMid,
                    'medium_path'    => $relMid,
                    'thumb_path'     => $relThumb,
                    'thumbnail_path' => $relThumb,
                    'thumbnail'      => $relThumb,
                    'thumb'          => $relThumb,
                    'title'          => $finalCaption,
                    'caption'        => $finalCaption,
                    'alt_text'       => $destLabel,
                    'file_size'      => $main['size'],
                    'size_bytes'     => $main['size'],
                    'size'           => $main['size'],
                    'width'          => $main['width'],
                    'height'         => $main['height'],
                    'is_cover'       => $isFirstCover,
                    'is_primary'     => $isFirstCover,
                    'is_featured'    => $isFirstCover,
                    'status'         => ['approved', 'published', 'active', 'visible', 'ok'],
                    'is_approved'    => 1,
                    'approved'       => 1,
                    'is_published'   => 1,
                    'published'      => 1,
                    'is_active'      => 1,
                    'active'         => 1,
                    'visit_date'     => $visitDate,
                    'taken_at'       => $capturedAt,
                    'captured_at'    => $capturedAt,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ];
                if ($lat !== null && $lng !== null) {
                    $candidates['latitude'] = $lat;
                    $candidates['lat'] = $lat;
                    $candidates['longitude'] = $lng;
                    $candidates['lng'] = $lng;
                }

                $data = [];
                foreach ($mediaCols as $field => $info) {
                    if (str_contains(strtolower($info['Extra'] ?? ''), 'auto_increment')) continue;
                    if (array_key_exists($field, $candidates)) {
                        $data[$field] = coerceColVal($candidates[$field], $info);
                    } elseif ($info['Null'] === 'NO' && $info['Default'] === null) {
                        $data[$field] = defaultRequiredVal($field, $info, [
                            'destination_id' => $selectedDest,
                            'user_id'        => $adminUserId,
                            'text'           => $finalCaption,
                        ]);
                    }
                }

                $colsSql = implode(', ', array_map(fn($c) => "`{$c}`", array_keys($data)));
                $phsSql  = implode(', ', array_fill(0, count($data), '?'));
                $ins = $visuraPdo->prepare("INSERT INTO `media` ({$colsSql}) VALUES ({$phsSql})");
                $ins->execute(array_values($data));

                if ($isFirstCover && $destCoverCols) {
                    $sets = [];
                    $vals = [];
                    foreach ($destCoverCols as $cc) {
                        $sets[] = "`{$cc}` = ?";
                        $vals[] = str_contains(strtolower($cc), 'thumb') ? $relThumb : $relMedia;
                    }
                    $vals[] = $selectedDest;
                    $visuraPdo->prepare('UPDATE `destinations` SET ' . implode(', ', $sets) . " WHERE `{$destPk}` = ?")->execute($vals);
                }

                $uploadedCount++;
            }

            if ($uploadedCount > 0) {
                $success = "{$uploadedCount} foto berhasil diunggah ke {$destNamesById[$selectedDest]}.";
            }
        }
    }
}
?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Upload Foto Admin — Visura</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; margin: 0; background: #f3f6fa; color: #0f172a; }
    .topbar { background: #fff; border-bottom: 1px solid #e2e8f0; padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; }
    .brand { font-weight: 700; font-size: 18px; color: #0f172a; text-decoration: none; }
    .badge { background: #0f172a; color: #fff; font-size: 11px; padding: 2px 7px; border-radius: 4px; margin-left: 6px; letter-spacing: .04em; }
    .back { color: #1d4ed8; text-decoration: none; font-size: 14px; font-weight: 500; }
    .wrap { max-width: 640px; margin: 32px auto; padding: 0 16px; }
    .card { background: #fff; border-radius: 14px; padding: 24px; box-shadow: 0 4px 18px rgba(15, 23, 42, .06); }
    h1 { font-size: 20px; margin: 0 0 6px; }
    .sub { color: #64748b; font-size: 13px; margin: 0 0 20px; }
    label { display: block; font-size: 13px; font-weight: 600; margin: 14px 0 6px; }
    select, input[type="text"], input[type="file"] {
      width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #cbd5e1;
      border-radius: 8px; font-size: 14px; background: #fff;
    }
    .chk { display: flex; align-items: center; gap: 8px; font-weight: 400; margin-top: 14px; cursor: pointer; }
    .btn { margin-top: 22px; width: 100%; padding: 12px; border: 0; border-radius: 8px; background: #0b4f6c; color: #fff; font-size: 14px; font-weight: 700; cursor: pointer; }
    .btn:hover { background: #083d54; }
    .ok { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; }
    .err { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 10px 14px; border-radius: 8px; margin-bottom: 14px; font-size: 13px; }
  </style>
</head>
<body>
  <div class="topbar">
    <a class="brand" href="index.php">Visura <span class="badge">ADMIN</span></a>
    <a class="back" href="index.php">&larr; Kembali ke Kelola Wisata</a>
  </div>

  <div class="wrap">
    <div class="card">
      <h1>Upload Foto Destinasi</h1>
      <p class="sub">Foto otomatis dikompresi, dibuatkan thumbnail, dan langsung ditambahkan ke destinasi yang dipilih.</p>

      <?php if ($success): ?>
        <div class="ok"><?= h($success) ?></div>
      <?php endif; ?>
      <?php foreach ($errors as $e): ?>
        <div class="err"><?= h($e) ?></div>
      <?php endforeach; ?>

      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf_admin_upload']) ?>">

        <label for="dest_id">Destinasi</label>
        <select id="dest_id" name="dest_id" required>
          <option value="">-- Pilih tempat wisata --</option>
          <?php foreach ($destinations as $d):
            $id = (int)$d[$destPk];
          ?>
            <option value="<?= $id ?>" <?= $id === $selectedDest ? 'selected' : '' ?>>
              <?= h($d[$destName]) ?>
            </option>
          <?php endforeach; ?>
        </select>

        <label for="photos">Pilih Foto (bisa lebih dari satu)</label>
        <input id="photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>

        <label for="caption">Keterangan / Judul (opsional)</label>
        <input id="caption" type="text" name="caption" placeholder="Contoh: Area utama pagi hari">

        <label class="chk">
          <input type="checkbox" name="set_cover" value="1">
          Jadikan foto pertama sebagai sampul (cover) destinasi
        </label>

        <button class="btn" type="submit">Upload &amp; Simpan</button>
      </form>
    </div>
  </div>
</body>
</html>