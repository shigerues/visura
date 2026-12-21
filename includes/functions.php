<?php
require_once __DIR__ . '/../config.php';

// Muat modul avatar bawaan jika tersedia di folder includes
if (is_file(__DIR__ . '/avatar.php')) {
    require_once __DIR__ . '/avatar.php';
}

require_once __DIR__ . '/enhance.php';   // [BARU] koreksi kecerahan/kontras otomatis + metadata EXIF/video

const REPORT_REASONS = ['Tidak pantas', 'Bukan foto tempat ini', 'Spam atau iklan', 'Melanggar hak cipta'];

// ---------- Helper umum ----------
function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function rupiah(int $n): string { return $n === 0 ? 'Gratis' : 'Rp ' . number_format($n, 0, ',', '.'); }
function slugify(string $s): string { return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-'); }

// Sapaan sesuai jam (WIB)
function greeting(): string {
    $h = (int)(new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('G');
    return $h < 11 ? 'Selamat pagi' : ($h < 15 ? 'Selamat siang' : ($h < 18 ? 'Selamat sore' : 'Selamat malam'));
}

// ---------- Sesi, login, CSRF ----------
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function require_login(): void {
    if (!current_user()) { header('Location: ' . BASE_URL . '/login.php?next=' . urlencode($_SERVER['REQUEST_URI'])); exit; }
}
function require_admin(): void {
    require_login();
    if (current_user()['role'] !== 'admin') { http_response_code(403); exit('Akses ditolak.'); }
}
function enforce_password_change(?PDO $pdo = null): void {
    $u = current_user();
    if (!$u) return;
    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (in_array($cur, ['change_password.php', 'logout.php'], true)) return;

    $mustChange = !empty($u['must_change_password']);
    if (!$mustChange && $pdo instanceof PDO) {
        try {
            $st = $pdo->prepare('SELECT must_change_password FROM users WHERE id = ?');
            $st->execute([(int)$u['id']]);
            $mustChange = (bool)$st->fetchColumn();
            if ($mustChange) {
                $_SESSION['user']['must_change_password'] = 1;
            }
        } catch (Throwable $e) {
            // Abaikan jika kolom belum ada di skema database
        }
    }
    if ($mustChange) {
        header('Location: ' . BASE_URL . '/change_password.php');
        exit;
    }
}
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf_token() . '">'; }
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(419); exit('Token tidak valid. Muat ulang halaman.'); }
}
function flash_set(string $type, string $msg): void { $_SESSION['flash'] = [$type, $msg]; }
function flash_show(): string {
    if (empty($_SESSION['flash'])) return '';
    [$t, $m] = $_SESSION['flash']; unset($_SESSION['flash']);
    return '<div class="alert ' . e($t) . '">' . e($m) . '</div>';
}

// ---------- Sistem Level & Gelar Pengunjung ----------
const TITLE_POINTS = [
    'photos'  => 10,
    'videos'  => 20,
    'reviews' => 15,
    'places'  => 15,
    'favs'    => 2,
];

const TITLE_LEVELS = [
    1 => ['name' => 'Tunas Ibu Kota',   'min' => 0,   'icon' => '🌱', 'color' => '#16a34a'],
    2 => ['name' => 'Penjelajah Kota',  'min' => 30,  'icon' => '🧭', 'color' => '#0284c7'],
    3 => ['name' => 'Pemburu Sudut',    'min' => 80,  'icon' => '📸', 'color' => '#7c3aed'],
    4 => ['name' => 'Kurator Jakarta',  'min' => 160, 'icon' => '🏛️', 'color' => '#d97706'],
    5 => ['name' => 'Legenda Ibu Kota', 'min' => 300, 'icon' => '👑', 'color' => '#dc2626'],
];

function user_stats_map(PDO $pdo, array $userIds): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    $map = [];
    foreach ($ids as $id) {
        $map[$id] = ['photos' => 0, 'videos' => 0, 'reviews' => 0, 'favs' => 0, 'places' => 0];
    }
    if (!$ids) return $map;

    $in = implode(',', $ids);

    // Hitung foto & video per pengguna
    try {
        $st = $pdo->query("SELECT user_id, COALESCE(kind, 'photo') AS kind, COUNT(*) AS c FROM media WHERE user_id IN ($in) GROUP BY user_id, COALESCE(kind, 'photo')");
        foreach ($st as $r) {
            $uid = (int)$r['user_id'];
            if (!isset($map[$uid])) continue;
            if ($r['kind'] === 'video') {
                $map[$uid]['videos'] += (int)$r['c'];
            } else {
                $map[$uid]['photos'] += (int)$r['c'];
            }
        }
    } catch (Throwable $e) {
        $st = $pdo->query("SELECT user_id, COUNT(*) AS c FROM media WHERE user_id IN ($in) GROUP BY user_id");
        foreach ($st as $r) {
            $uid = (int)$r['user_id'];
            if (isset($map[$uid])) $map[$uid]['photos'] = (int)$r['c'];
        }
    }

    // Hitung ulasan per pengguna
    $st = $pdo->query("SELECT user_id, COUNT(*) AS c FROM reviews WHERE user_id IN ($in) GROUP BY user_id");
    foreach ($st as $r) {
        $uid = (int)$r['user_id'];
        if (isset($map[$uid])) $map[$uid]['reviews'] = (int)$r['c'];
    }

    // Hitung favorit per pengguna
    $st = $pdo->query("SELECT user_id, COUNT(*) AS c FROM favorites WHERE user_id IN ($in) GROUP BY user_id");
    foreach ($st as $r) {
        $uid = (int)$r['user_id'];
        if (isset($map[$uid])) $map[$uid]['favs'] = (int)$r['c'];
    }

    // Hitung jumlah tempat unik yang pernah dikunjungi (media atau ulasan)
    $st = $pdo->query("SELECT user_id, COUNT(DISTINCT destination_id) AS c FROM (
        SELECT user_id, destination_id FROM media WHERE user_id IN ($in)
        UNION
        SELECT user_id, destination_id FROM reviews WHERE user_id IN ($in)
    ) t GROUP BY user_id");
    foreach ($st as $r) {
        $uid = (int)$r['user_id'];
        if (isset($map[$uid])) $map[$uid]['places'] = (int)$r['c'];
    }

    return $map;
}

function title_for(array $stats): array {
    $pts = (int)($stats['photos'] ?? 0) * TITLE_POINTS['photos']
         + (int)($stats['videos'] ?? 0) * TITLE_POINTS['videos']
         + (int)($stats['reviews'] ?? 0) * TITLE_POINTS['reviews']
         + (int)($stats['places'] ?? 0) * TITLE_POINTS['places']
         + (int)($stats['favs'] ?? 0) * TITLE_POINTS['favs'];

    $lvlNum = 1;
    $cur = TITLE_LEVELS[1];
    foreach (TITLE_LEVELS as $num => $lv) {
        if ($pts >= $lv['min']) {
            $lvlNum = $num;
            $cur = $lv;
        }
    }

    $totalLevels = count(TITLE_LEVELS);
    $next = TITLE_LEVELS[$lvlNum + 1] ?? null;
    $isMax = $next === null;
    $need = $isMax ? 0 : max(0, $next['min'] - $pts);
    $span = $isMax ? 1 : max(1, $next['min'] - $cur['min']);
    $pct = $isMax ? 100 : (int)min(100, max(0, round((($pts - $cur['min']) / $span) * 100)));

    return [
        'level'  => $lvlNum,
        'levels' => $totalLevels,
        'name'   => $cur['name'],
        'icon'   => $cur['icon'],
        'color'  => $cur['color'],
        'points' => $pts,
        'pct'    => $pct,
        'max'    => $isMax,
        'need'   => $need,
        'next'   => $next,
    ];
}

function user_titles(PDO $pdo, array $userIds): array {
    $statsMap = user_stats_map($pdo, $userIds);
    $out = [];
    foreach ($statsMap as $uid => $st) {
        $out[$uid] = title_for($st);
    }
    return $out;
}

function render_title_badge(?array $t): string {
    if (!$t) return '';
    $color = e($t['color'] ?? '#16a34a');
    $icon  = e($t['icon'] ?? '🌱');
    $name  = e($t['name'] ?? 'Tunas Ibu Kota');
    $lvl   = (int)($t['level'] ?? 1);
    return '<span class="title-pill" style="--tc:' . $color . ';display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;font-size:.78rem;font-weight:600;background:color-mix(in srgb,' . $color . ' 12%,transparent);color:' . $color . '">'
         . $icon . ' ' . $name . ' <small style="opacity:.8">LV ' . $lvl . '</small></span>';
}

// ---------- Avatar Profil ----------
if (!function_exists('avatar_preload')) {
    function avatar_preload(PDO $pdo, array $userIds): void {
        if (!isset($GLOBALS['_visura_avatars'])) $GLOBALS['_visura_avatars'] = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $missing = array_filter($ids, fn($id) => !array_key_exists($id, $GLOBALS['_visura_avatars']));
        if (!$missing) return;

        foreach ($missing as $id) {
            $GLOBALS['_visura_avatars'][$id] = null;
        }
        try {
            $in = implode(',', $missing);
            $st = $pdo->query("SELECT id, avatar FROM users WHERE id IN ($in)");
            foreach ($st as $r) {
                $GLOBALS['_visura_avatars'][(int)$r['id']] = $r['avatar'] ?: null;
            }
        } catch (Throwable $e) {
            // Kolom avatar belum ada; gunakan inisial default
        }
    }
}

if (!function_exists('avatar_path')) {
    function avatar_path(int $userId): ?string {
        return $GLOBALS['_visura_avatars'][$userId] ?? null;
    }
}

if (!function_exists('avatar_url')) {
    function avatar_url(?string $path): string {
        return $path ? BASE_URL . '/uploads/' . ltrim($path, '/') : '';
    }
}

if (!function_exists('avatar_save')) {
    function avatar_save(array $file, int $userId): string {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Unggahan foto profil gagal. Silakan coba lagi.');
        }
        if (($file['size'] ?? 0) > 3 * 1024 * 1024) {
            throw new RuntimeException('Ukuran foto profil maksimal 3 MB.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
            'image/png'  => @imagecreatefrompng($file['tmp_name']),
            'image/webp' => @imagecreatefromwebp($file['tmp_name']),
            default      => false,
        };
        if (!$img) throw new RuntimeException('Format foto harus JPG, PNG, atau WebP yang valid.');

        imagepalettetotruecolor($img);
        $w = imagesx($img);
        $h = imagesy($img);
        $side = min($w, $h);
        $srcX = (int)floor(($w - $side) / 2);
        $srcY = (int)floor(($h - $side) / 2);

        $dst = imagecreatetruecolor(256, 256);
        imagecopyresampled($dst, $img, 0, 0, $srcX, $srcY, 256, 256, $side, $side);

        $dir = UPLOAD_DIR . '/avatar';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $rel = 'avatar/' . $userId . '_' . bin2hex(random_bytes(10)) . '.webp';
        imagewebp($dst, UPLOAD_DIR . '/' . $rel, 82);
        return $rel;
    }
}

if (!function_exists('avatar_set')) {
    function avatar_set(PDO $pdo, int $userId, ?string $path): void {
        avatar_preload($pdo, [$userId]);
        $old = avatar_path($userId);
        if ($old && $old !== $path) {
            @unlink(UPLOAD_DIR . '/' . $old);
        }
        $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$path, $userId]);
        $GLOBALS['_visura_avatars'][$userId] = $path;
    }
}

// ---------- Query katalog (dipakai halaman & API) ----------
function fetch_destinations(PDO $pdo, array $f, int $page, int $perPage): array {
    $uid = (int)(current_user()['id'] ?? 0);
    $rating = '(SELECT ROUND(AVG(r.rating),1) FROM reviews r WHERE r.destination_id = d.id)';

    $where = []; $p = [];
    if (($f['q'] ?? '') !== '') {
        $where[] = '(d.name LIKE :q1 OR d.address LIKE :q2 OR d.description LIKE :q3)';
        $p[':q1'] = $p[':q2'] = $p[':q3'] = '%' . $f['q'] . '%';
    }
    if (!empty($f['category'])) { $where[] = 'd.category_id = :cat'; $p[':cat'] = (int)$f['category']; }
    if (($f['region'] ?? '') !== '') { $where[] = 'd.region = :reg'; $p[':reg'] = $f['region']; }
    if (!empty($f['fav']) && $uid) {
        $where[] = "EXISTS (SELECT 1 FROM favorites fv WHERE fv.destination_id = d.id AND fv.user_id = $uid)";
    }
    $from = 'FROM destinations d JOIN categories c ON c.id = d.category_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

    $orders = [
        'nama'     => 'd.name ASC',
        'rating'   => "($rating) IS NULL, ($rating) DESC, d.name ASC",
        'termurah' => 'd.ticket_price ASC, d.name ASC',
        'termahal' => 'd.ticket_price DESC, d.name ASC',
        'terbaru'  => 'd.id DESC',
    ];
    $order = $orders[$f['sort'] ?? 'nama'] ?? $orders['nama'];

    $st = $pdo->prepare("SELECT COUNT(*) $from"); $st->execute($p);
    $total = (int)$st->fetchColumn();

    $offset = ($page - 1) * $perPage;
    $st = $pdo->prepare("SELECT d.*, c.name AS category,
        $rating AS rating,
        COALESCE(
            (SELECT m.thumb_path FROM media m WHERE m.id = d.cover_media_id),
            (SELECT m.thumb_path FROM media m WHERE m.destination_id = d.id ORDER BY m.id DESC LIMIT 1)
        ) AS thumb,
        (SELECT COUNT(*) FROM favorites fv WHERE fv.destination_id = d.id AND fv.user_id = $uid) AS is_fav
        $from ORDER BY $order LIMIT $perPage OFFSET $offset");
    $st->execute($p);
    return [$st->fetchAll(), $total];
}

function render_card(array $d): void {
    $u = current_user(); ?>
    <article class="card">
        <?php if ($u): ?>
            <button type="button" class="fav-btn<?= $d['is_fav'] ? ' on' : '' ?>" data-id="<?= (int)$d['id'] ?>"
                    aria-label="Simpan ke favorit" aria-pressed="<?= $d['is_fav'] ? 'true' : 'false' ?>">♥</button>
        <?php else: ?>
            <a class="fav-btn" href="<?= BASE_URL ?>/login.php" title="Masuk untuk menyimpan favorit" aria-label="Masuk untuk menyimpan favorit">♥</a>
        <?php endif; ?>
        <a class="card-media" href="<?= BASE_URL ?>/detail.php?slug=<?= e($d['slug']) ?>">
            <?php if ($d['thumb']): ?>
                <img src="<?= BASE_URL ?>/uploads/<?= e($d['thumb']) ?>" alt="<?= e($d['name']) ?>" loading="lazy">
            <?php else: ?>
                <div class="ph">Belum ada foto</div>
            <?php endif; ?>
            <span class="badge"><?= e($d['category']) ?></span>
        </a>
        <div class="card-body">
            <h3><?= e($d['name']) ?></h3>
            <p class="muted"><?= $d['rating'] ? '★ ' . e($d['rating']) : 'Belum ada rating' ?> · <?= e($d['region']) ?></p>
            <p class="small"><?= e($d['open_hours']) ?></p>
            <p class="small"><?= e($d['facilities']) ?></p>
            <div class="card-foot">
                <span><small>Mulai dari</small><br><strong><?= rupiah((int)$d['ticket_price']) ?></strong></span>
                <a class="btn" href="<?= BASE_URL ?>/detail.php?slug=<?= e($d['slug']) ?>">Lihat Detail</a>
            </div>
        </div>
    </article>
<?php }

function render_pager(int $total, int $page, int $perPage): void {
    $pages = (int)ceil($total / $perPage);
    if ($pages <= 1) return;
    echo '<nav class="pager">';
    for ($i = 1; $i <= $pages; $i++) {
        $q = array_merge($_GET, ['page' => $i]); unset($q['partial']);
        echo '<a href="?' . e(http_build_query($q)) . '" class="' . ($i === $page ? 'on' : '') . '">' . $i . '</a>';
    }
    echo '</nav>';
}

// ---------- Avatar inisial & tanggal Indonesia ----------
function render_avatar(int $id, string $name, string $cls = ''): string {
    $av = avatar_path($id);
    if ($av) {
        return '<img class="avt ' . e($cls) . '" src="' . e(avatar_url($av)) . '" alt="" loading="lazy">';
    }
    $n = trim($name);
    $ch = $n === '' ? '?' : mb_strtoupper(mb_substr($n, 0, 1));
    $hue = ($id * 47) % 360;
    return '<span class="avt ' . e($cls) . '" style="background:hsl(' . $hue . ',52%,40%)" aria-hidden="true">' . e($ch) . '</span>';
}
function tgl_id(?string $date): string {
    if (!$date) return '';
    $bln = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $t = strtotime($date);
    return date('j', $t) . ' ' . $bln[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
}

// ---------- Atribut gambar responsif ----------
function img_attrs(?string $thumbPath, ?string $filePath, int $width = 0, string $sizes = '100vw', bool $eager = false): string {
    $u = BASE_URL . '/uploads/';
    $full = $filePath ?: $thumbPath ?: '';
    $thumb = $thumbPath ?: $full;
    $src = $u . e($full);

    $srcset = [];
    if ($thumb && $thumb !== $full) {
        $srcset[] = $u . e($thumb) . ' 480w';
    }
    if ($full) {
        $w = $width > 0 ? $width : 1280;
        $srcset[] = $u . e($full) . ' ' . $w . 'w';
    }

    $attrs = 'src="' . $src . '"';
    if ($srcset) {
        $attrs .= ' srcset="' . implode(', ', $srcset) . '" sizes="' . e($sizes) . '"';
    }
    $attrs .= $eager ? ' fetchpriority="high"' : ' loading="lazy"';
    return $attrs;
}

// ---------- Pengolahan gambar: validasi, resize, watermark, kompresi WebP, hash ----------
function shrink(GdImage $im, int $maxW): GdImage {
    return imagescale($im, min($maxW, imagesx($im)), -1, IMG_BICUBIC);
}
function watermark(GdImage $im, string $text = 'VISURA'): void {
    $font = 5; // font bawaan GD terbesar
    $w = imagefontwidth($font) * strlen($text);
    $h = imagefontheight($font);
    $padX = 10; $padY = 6;
    $x = imagesx($im) - $w - $padX - 12;
    $y = imagesy($im) - $h - $padY - 12;
    // Latar gelap semi-transparan agar selalu terbaca di foto terang maupun gelap
    $bg = imagecolorallocatealpha($im, 0, 0, 0, 60);
    imagefilledrectangle($im, $x - $padX, $y - $padY, $x + $w + $padX, $y + $h + $padY, $bg);
    imagestring($im, $font, $x, $y, $text, imagecolorallocatealpha($im, 255, 255, 255, 10));
}

function apply_clahe(GdImage $im, int $tilesX = 8, int $tilesY = 8, float $clipFactor = 2.5): array {
    $w = imagesx($im);
    $h = imagesy($im);
    $n = $w * $h;
    if ($n === 0) return [0.0, 0.0];

    $lum = [];
    $sumBefore = 0.0;
    for ($y = 0; $y < $h; $y++) {
        $row = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($im, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $l = (int)round(0.299 * $r + 0.587 * $g + 0.114 * $b);
            $row[] = $l;
            $sumBefore += $l;
        }
        $lum[] = $row;
    }

    $meanBefore = $sumBefore / $n;
    $varBefore = 0.0;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $d = $lum[$y][$x] - $meanBefore;
            $varBefore += $d * $d;
        }
    }
    $contrastBefore = round(sqrt($varBefore / $n), 1);

    $cdfs = [];
    for ($ty = 0; $ty < $tilesY; $ty++) {
        $y0 = (int)floor($ty * $h / $tilesY);
        $y1 = (int)floor(($ty + 1) * $h / $tilesY);
        $cdfs[$ty] = [];
        for ($tx = 0; $tx < $tilesX; $tx++) {
            $x0 = (int)floor($tx * $w / $tilesX);
            $x1 = (int)floor(($tx + 1) * $w / $tilesX);
            $hist = array_fill(0, 256, 0);
            $tileCount = 0;
            for ($y = $y0; $y < $y1; $y++) {
                for ($x = $x0; $x < $x1; $x++) {
                    $hist[$lum[$y][$x]]++;
                    $tileCount++;
                }
            }
            if ($tileCount === 0) {
                $cdfs[$ty][$tx] = range(0, 255);
                continue;
            }
            $clipLimit = max(1, (int)round(($tileCount / 256) * $clipFactor));
            $excess = 0;
            for ($i = 0; $i < 256; $i++) {
                if ($hist[$i] > $clipLimit) {
                    $excess += $hist[$i] - $clipLimit;
                    $hist[$i] = $clipLimit;
                }
            }
            $bonus = intdiv($excess, 256);
            $rem = $excess % 256;
            for ($i = 0; $i < 256; $i++) {
                $hist[$i] += $bonus + ($i < $rem ? 1 : 0);
            }
            $cdf = [];
            $cum = 0;
            for ($i = 0; $i < 256; $i++) {
                $cum += $hist[$i];
                $cdf[$i] = (int)round(($cum / $tileCount) * 255);
            }
            $cdfs[$ty][$tx] = $cdf;
        }
    }

    $newLum = [];
    $sumAfter = 0.0;
    for ($y = 0; $y < $h; $y++) {
        $gy = (($y + 0.5) * $tilesY / $h) - 0.5;
        $ty0 = max(0, min($tilesY - 1, (int)floor($gy)));
        $ty1 = max(0, min($tilesY - 1, $ty0 + 1));
        $fy = max(0.0, min(1.0, $gy - $ty0));
        $rowAfter = [];

        for ($x = 0; $x < $w; $x++) {
            $gx = (($x + 0.5) * $tilesX / $w) - 0.5;
            $tx0 = max(0, min($tilesX - 1, (int)floor($gx)));
            $tx1 = max(0, min($tilesX - 1, $tx0 + 1));
            $fx = max(0.0, min(1.0, $gx - $tx0));

            $yv = $lum[$y][$x];
            $v00 = $cdfs[$ty0][$tx0][$yv];
            $v10 = $cdfs[$ty0][$tx1][$yv];
            $v01 = $cdfs[$ty1][$tx0][$yv];
            $v11 = $cdfs[$ty1][$tx1][$yv];
            $ny = (1.0 - $fy) * ((1.0 - $fx) * $v00 + $fx * $v10) + $fy * ((1.0 - $fx) * $v01 + $fx * $v11);

            $rowAfter[] = $ny;
            $sumAfter += $ny;

            $rgb = imagecolorat($im, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            if ($yv > 0) {
                $scale = $ny / $yv;
                $nr = max(0, min(255, (int)round($r * $scale)));
                $ng = max(0, min(255, (int)round($g * $scale)));
                $nb = max(0, min(255, (int)round($b * $scale)));
            } else {
                $nr = $ng = $nb = max(0, min(255, (int)round($ny)));
            }
            imagesetpixel($im, $x, $y, imagecolorallocate($im, $nr, $ng, $nb));
        }
        $newLum[] = $rowAfter;
    }

    $meanAfter = $sumAfter / $n;
    $varAfter = 0.0;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $d = $newLum[$y][$x] - $meanAfter;
            $varAfter += $d * $d;
        }
    }
    $contrastAfter = round(sqrt($varAfter / $n), 1);

    return [$contrastBefore, $contrastAfter];
}

function save_image(array $file, bool $useClahe = false): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Unggahan gagal. Pilih file lalu coba lagi.');
    if ($file['size'] > MAX_UPLOAD) throw new RuntimeException('Ukuran file maksimal 5 MB.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $head = file_get_contents($file['tmp_name'], false, null, 0, 12);
    $magicOk = match ($mime) {
        'image/jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
        'image/png'  => str_starts_with($head, "\x89PNG"),
        'image/webp' => substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP',
        default      => false,
    };
    if (!$magicOk) throw new RuntimeException('Hanya file JPG, PNG, atau WebP yang valid.');

    $sha = hash_file('sha256', $file['tmp_name']);
    $img = match ($mime) {
        'image/jpeg' => imagecreatefromjpeg($file['tmp_name']),
        'image/png'  => imagecreatefrompng($file['tmp_name']),
        'image/webp' => imagecreatefromwebp($file['tmp_name']),
    };
    if (!$img) throw new RuntimeException('File gambar rusak.');

    $takenAt = null; $gps = null;   // [BARU] metadata EXIF: waktu & lokasi pengambilan
    if ($mime === 'image/jpeg') {
        $info = exif_info($file['tmp_name']);
        $takenAt = $info['taken_at']; $gps = $info['gps'];
        $deg = [3 => 180, 6 => -90, 8 => 90][$info['orientation']] ?? 0;
        if ($deg) $img = imagerotate($img, $deg, 0);
    }
    $taken = $takenAt ? substr($takenAt, 0, 10) : null;
    imagepalettetotruecolor($img);

    $name = bin2hex(random_bytes(10));
    $full = shrink($img, 1280);
    $enh = auto_enhance($full);   // [BARU] kecerahan & kontras otomatis (hanya bila perlu)
    $claheApplied = 0;
    $cBefore = null;
    $cAfter = null;

    if ($useClahe) {
        [$cBefore, $cAfter] = apply_clahe($full);
        $claheApplied = 1;
    }
    watermark($full);
    $thumb = shrink($full, 480);
    imagewebp($full,  UPLOAD_DIR . "/media/$name.webp", 80);
    imagewebp($thumb, UPLOAD_DIR . "/thumb/$name.webp", 75);

    return [
        'file' => "media/$name.webp", 'thumb' => "thumb/$name.webp", 'sha' => $sha,
        'w' => imagesx($full), 'h' => imagesy($full),
        'original_size' => (int)$file['size'], 'file_size' => filesize(UPLOAD_DIR . "/media/$name.webp"),
        'taken' => $taken, 'taken_at' => $takenAt, 'gps' => $gps, 'enh' => $enh,   // [BARU]
        'clahe' => $claheApplied, 'contrast_before' => $cBefore, 'contrast_after' => $cAfter,
    ];
}

// Formulir unggah foto kunjungan
function render_upload_form(PDO $pdo, ?int $fixedDest = null): void {
    if (!current_user()) { echo '<p class="muted"><a href="' . BASE_URL . '/login.php">Masuk</a> untuk membagikan foto kunjunganmu.</p>'; return; }
    if (current_user()['role'] === 'admin') return; ?>
    <form class="form box" action="<?= BASE_URL ?>/upload.php" method="post" enctype="multipart/form-data" id="upload-form">
        <?= csrf_field() ?>
        <h3>Bagikan foto kunjunganmu</h3>
        <?php if ($fixedDest): ?>
            <input type="hidden" name="destination_id" value="<?= $fixedDest ?>">
        <?php else: ?>
            <label>Tempat wisata
                <select name="destination_id" required>
                    <?php foreach ($pdo->query('SELECT id, name FROM destinations ORDER BY name') as $o): ?>
                        <option value="<?= $o['id'] ?>"><?= e($o['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Foto (JPG/PNG/WebP, maks. 5 MB)
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required id="photo-input">
        </label>
        <img id="photo-preview" class="preview" alt="" hidden>
        <p class="muted" style="font-size:.85rem;margin:.2rem 0 .6rem">☀ Kecerahan &amp; kontras diperbaiki <strong>otomatis</strong> bila foto terlalu gelap, terlalu terang, atau pucat; foto yang sudah baik tidak diubah. Waktu dan lokasi pengambilan dibaca dari data EXIF (khusus JPG).</p>
        <label class="check"><input type="checkbox" name="clahe" value="1"> Tambah kontras lokal (CLAHE), opsional untuk foto yang masih terlihat datar</label>
        <label>Tanggal kunjungan <input type="date" name="visited_at" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
        <label>Keterangan <input type="text" name="caption" maxlength="200" placeholder="Ceritakan singkat kunjunganmu"></label>
        <button class="btn" type="submit">Unggah foto</button>
    </form>
<?php }

// ---------- Video: validasi, kompresi H.264 (FFmpeg), poster ----------
$defaultFfmpeg  = is_file('C:\\ffmpeg\\bin\\ffmpeg.exe')  ? 'C:\\ffmpeg\\bin\\ffmpeg.exe'  : 'ffmpeg';
$defaultFfprobe = is_file('C:\\ffmpeg\\bin\\ffprobe.exe') ? 'C:\\ffmpeg\\bin\\ffprobe.exe' : 'ffprobe';

if (!defined('FFMPEG_PATH') || FFMPEG_PATH === '')   define('FFMPEG_PATH', $defaultFfmpeg);
if (!defined('FFPROBE_PATH') || FFPROBE_PATH === '') define('FFPROBE_PATH', $defaultFfprobe);
if (!defined('MAX_VIDEO'))          define('MAX_VIDEO', 100 * 1024 * 1024);   // batas unggah 100 MB
if (!defined('MAX_VIDEO_SECONDS'))  define('MAX_VIDEO_SECONDS', 180);         // durasi maksimal 3 menit

function run_cmd(string $cmd): array {
    exec($cmd . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
}

function ffmpeg_ready(): bool {
    if (!function_exists('exec')) return false;
    $bin = str_replace('/', '\\', FFMPEG_PATH);
    [$rc] = run_cmd(escapeshellarg($bin) . ' -version');
    return $rc === 0;
}

function probe_video(string $path): ?array {
    $fp = str_replace('/', '\\', FFPROBE_PATH);
    [$rc, $out] = run_cmd(escapeshellarg($fp) . ' -v error -select_streams v:0 -show_entries stream=width,height -show_entries format=duration -of json ' . escapeshellarg($path));
    if ($rc !== 0) return null;
    $j = json_decode($out, true);
    $w = (int)($j['streams'][0]['width'] ?? 0); $h = (int)($j['streams'][0]['height'] ?? 0);
    $d = (float)($j['format']['duration'] ?? 0);
    return ($w > 0 && $h > 0 && $d > 0) ? ['w' => $w, 'h' => $h, 'duration' => $d] : null;
}

function save_video(array $file): array {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE)
        throw new RuntimeException('File melebihi batas server. Naikkan upload_max_filesize dan post_max_size di php.ini.');
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('Unggahan gagal. Pilih file lalu coba lagi.');
    if ($file['size'] > MAX_VIDEO) throw new RuntimeException('Ukuran video maksimal ' . (int)(MAX_VIDEO / 1048576) . ' MB.');

    $ff = str_replace('/', '\\', FFMPEG_PATH);
    if (!ffmpeg_ready()) {
        [$rc, $out] = run_cmd(escapeshellarg($ff) . ' -version');
        throw new RuntimeException('FFmpeg gagal dijalankan (' . $ff . ', kode ' . $rc . '): ' . $out);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $head = (string)file_get_contents($file['tmp_name'], false, null, 0, 12);
    $isoOk  = in_array($mime, ['video/mp4', 'video/quicktime'], true) && substr($head, 4, 4) === 'ftyp';
    $webmOk = $mime === 'video/webm' && str_starts_with($head, "\x1A\x45\xDF\xA3");
    if (!$isoOk && !$webmOk) throw new RuntimeException('Hanya video MP4, MOV, atau WebM yang valid.');

    $src = probe_video($file['tmp_name']);
    if (!$src) throw new RuntimeException('File video rusak atau tidak bisa dibaca.');
    if ($src['duration'] > MAX_VIDEO_SECONDS) throw new RuntimeException('Durasi video maksimal ' . (int)(MAX_VIDEO_SECONDS / 60) . ' menit.');

    $meta = video_metadata($file['tmp_name']);                  // [BARU] waktu & lokasi dari tag video
    $plan = video_enhance_plan($file['tmp_name'], $src);        // [BARU] kecerahan & kontras otomatis

    $sha = hash_file('sha256', $file['tmp_name']);
    $name = bin2hex(random_bytes(10));
    foreach (['video', 'thumb'] as $dir) {
        if (!is_dir(UPLOAD_DIR . "/$dir")) mkdir(UPLOAD_DIR . "/$dir", 0775, true);
    }
    $outFile = UPLOAD_DIR . "/video/$name.mp4";

    $cmd = escapeshellarg($ff) . ' -y -i ' . escapeshellarg($file['tmp_name'])
         . ' -map 0:v:0 -map ' . escapeshellarg('0:a:0?')
         . ' -vf ' . escapeshellarg("scale='min(1280,iw)':-2,format=yuv420p" . ($plan['apply'] ? ',' . video_lut_filter($plan) : ''))
         . ' -c:v libx264 -preset fast -crf 28 -c:a aac -b:a 96k -movflags +faststart -map_metadata -1 '
         . escapeshellarg($outFile);
    [$rc] = run_cmd($cmd);
    if ($rc !== 0 || !is_file($outFile) || filesize($outFile) === 0) {
        @unlink($outFile);
        throw new RuntimeException('Kompresi video gagal. Coba file video lain.');
    }

    $tmpJpg = UPLOAD_DIR . "/thumb/$name.jpg";
    $at = number_format(min(1.0, $src['duration'] / 2), 2, '.', '');
    run_cmd(escapeshellarg($ff) . " -y -ss $at -i " . escapeshellarg($outFile) . ' -frames:v 1 -vf scale=480:-2 ' . escapeshellarg($tmpJpg));
    $thumbRel = "thumb/$name.webp";
    $im = is_file($tmpJpg) ? @imagecreatefromjpeg($tmpJpg) : false;
    if ($im) { imagewebp($im, UPLOAD_DIR . "/$thumbRel", 75); }
    @unlink($tmpJpg);
    if (!is_file(UPLOAD_DIR . "/$thumbRel")) { @unlink($outFile); throw new RuntimeException('Gagal membuat poster video.'); }

    $res = probe_video($outFile) ?? $src;
    return [
        'file' => "video/$name.mp4", 'thumb' => $thumbRel, 'sha' => $sha,
        'w' => $res['w'], 'h' => $res['h'], 'duration' => round($res['duration'], 2),
        'original_size' => (int)$file['size'], 'file_size' => filesize($outFile),
        'taken_at' => $meta['taken_at'], 'gps' => $meta['gps'], 'enh' => $plan,   // [BARU]
    ];
}

// Tampilkan satu media di galeri: <video> untuk video, <img> untuk foto
function render_media(array $m, string $alt): void {
    $u = BASE_URL . '/uploads/';
    if (($m['kind'] ?? 'photo') === 'video') { ?>
        <video controls preload="metadata" playsinline poster="<?= $u . e($m['thumb_path']) ?>" aria-label="<?= e($alt) ?>"
               style="width:100%;aspect-ratio:3/2;object-fit:contain;border-radius:10px;background:#000">
            <source src="<?= $u . e($m['file_path']) ?>" type="video/mp4">
            Browser tidak mendukung pemutar video.
        </video>
    <?php } else { ?>
        <img src="<?= $u . e($m['thumb_path']) ?>" data-full="<?= $u . e($m['file_path']) ?>" alt="<?= e($alt) ?>" loading="lazy" class="zoom">
    <?php }
}

// Formulir unggah video (dipakai di detail & galeri)
function render_video_form(PDO $pdo, ?int $fixedDest = null): void {
    if (!current_user() || current_user()['role'] === 'admin') return; ?>
    <form class="form box" action="<?= BASE_URL ?>/upload_video.php" method="post" enctype="multipart/form-data"
          onsubmit="var b=this.querySelector('button[type=submit]');b.disabled=true;b.textContent='Mengompres video… jangan tutup halaman'">
        <?= csrf_field() ?>
        <h3>Bagikan video kunjunganmu</h3>
        <?php if ($fixedDest): ?>
            <input type="hidden" name="destination_id" value="<?= $fixedDest ?>">
        <?php else: ?>
            <label>Tempat wisata
                <select name="destination_id" required>
                    <?php foreach ($pdo->query('SELECT id, name FROM destinations ORDER BY name') as $o): ?>
                        <option value="<?= $o['id'] ?>"><?= e($o['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Video (MP4/MOV/WebM, maks. <?= (int)(MAX_VIDEO / 1048576) ?> MB, <?= (int)(MAX_VIDEO_SECONDS / 60) ?> menit)
            <input type="file" name="video" accept="video/mp4,video/quicktime,video/webm" required>
        </label>
        <p class="muted" style="font-size:.85rem;margin:.2rem 0 .6rem">☀ Kecerahan &amp; kontras video diperbaiki <strong>otomatis</strong> bila perlu. Video dikompres ke H.264.</p>
        <label>Tanggal kunjungan <input type="date" name="visited_at" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
        <label>Keterangan <input type="text" name="caption" maxlength="200" placeholder="Ceritakan singkat kunjunganmu"></label>
        <button class="btn" type="submit">Unggah video</button>
    </form>
<?php }

// ---------- Moderasi & admin ----------
function unlink_media_files(array $m): void {
    @unlink(UPLOAD_DIR . '/' . $m['file_path']);
    @unlink(UPLOAD_DIR . '/' . $m['thumb_path']);
}

function remove_media(PDO $pdo, array $m): void {
    unlink_media_files($m);
    $pdo->prepare('DELETE FROM media WHERE id = ?')->execute([$m['id']]);
}

function admin_tabs(PDO $pdo, string $active): void {
    $n = (int)$pdo->query("SELECT COUNT(DISTINCT media_id) FROM reports WHERE status = 'open'")->fetchColumn();
    echo '<div class="tabs">'
       . '<a href="' . BASE_URL . '/admin/" class="' . ($active === 'places' ? 'on' : '') . '">Tempat wisata</a>'
       . '<a href="' . BASE_URL . '/admin/reports.php" class="' . ($active === 'reports' ? 'on' : '') . '">Laporan foto'
       . ($n ? ' <span class="count">' . $n . '</span>' : '') . '</a>'
       . '<a href="' . BASE_URL . '/admin/users.php" class="' . ($active === 'users' ? 'on' : '') . '">Pengguna</a>'
       . '<a href="' . BASE_URL . '/admin/evaluasi.php" class="' . ($active === 'eval' ? 'on' : '') . '">Evaluasi</a>'
       . '</div>';
}

function destination_input(PDO $pdo): array {
    $d = [
        'name'         => mb_substr(trim($_POST['name'] ?? ''), 0, 150),
        'category_id'  => (int)($_POST['category_id'] ?? 0),
        'region'       => $_POST['region'] ?? '',
        'address'      => mb_substr(trim($_POST['address'] ?? ''), 0, 255),
        'description'  => trim($_POST['description'] ?? ''),
        'open_hours'   => mb_substr(trim($_POST['open_hours'] ?? ''), 0, 100),
        'ticket_price' => max(0, (int)($_POST['ticket_price'] ?? 0)),
        'facilities'   => mb_substr(trim($_POST['facilities'] ?? ''), 0, 255),
    ];
    $c = $pdo->prepare('SELECT 1 FROM categories WHERE id = ?'); $c->execute([$d['category_id']]);
    $err = '';
    if ($d['name'] === '' || $d['address'] === '') $err = 'Nama dan alamat wajib diisi.';
    elseif (!in_array($d['region'], REGIONS, true)) $err = 'Pilih wilayah yang valid.';
    elseif (!$c->fetchColumn()) $err = 'Pilih kategori yang valid.';
    return [$d, $err];
}

// ---------- Pembatasan percobaan login ----------
const THROTTLE_MAX    = 5;
const THROTTLE_MAX_IP = 20;
const THROTTLE_WINDOW = 900;

function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45); }

function throttle_wait(PDO $pdo, string $kind, string $username): int {
    $w = THROTTLE_WINDOW;
    $sql = "SELECT COUNT(*) AS n, GREATEST(0, $w - TIMESTAMPDIFF(SECOND, MIN(created_at), NOW())) AS wait
            FROM login_attempts WHERE kind = ? AND ip = ? AND created_at > (NOW() - INTERVAL $w SECOND)";
    $byUser = $pdo->prepare($sql . ' AND username = ?');
    $byUser->execute([$kind, client_ip(), $username]);
    $a = $byUser->fetch();
    $byIp = $pdo->prepare($sql);
    $byIp->execute([$kind, client_ip()]);
    $b = $byIp->fetch();

    $wait = 0;
    if ((int)$a['n'] >= THROTTLE_MAX)    $wait = max($wait, (int)$a['wait']);
    if ((int)$b['n'] >= THROTTLE_MAX_IP) $wait = max($wait, (int)$b['wait']);
    return $wait;
}

function throttle_fail(PDO $pdo, string $kind, string $username): int {
    $pdo->prepare('INSERT INTO login_attempts (kind, username, ip) VALUES (?, ?, ?)')->execute([$kind, $username, client_ip()]);
    $pdo->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    $w = THROTTLE_WINDOW;
    $c = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND username = ? AND ip = ? AND created_at > (NOW() - INTERVAL $w SECOND)");
    $c->execute([$kind, $username, client_ip()]);
    return max(0, THROTTLE_MAX - (int)$c->fetchColumn());
}

function throttle_clear(PDO $pdo, string $kind, string $username): void {
    $pdo->prepare('DELETE FROM login_attempts WHERE kind = ? AND username = ? AND ip = ?')->execute([$kind, $username, client_ip()]);
}

// ---------- Kode pemulihan ----------
function new_recovery_code(): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $c = '';
    for ($i = 0; $i < 12; $i++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
    return implode('-', str_split($c, 4));
}
function norm_code(string $c): string { return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)); }

function app_key(): string {
    if (defined('APP_KEY') && APP_KEY !== '') return hash('sha256', APP_KEY, true);
    $f = __DIR__ . '/app_key.php';
    if (!is_file($f) && @file_put_contents($f, "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n", LOCK_EX) === false)
        throw new RuntimeException('Kunci enkripsi tidak bisa dibuat. Isi APP_KEY di config.php.');
    return hash('sha256', (string)require $f, true);
}
function encrypt_code(string $plain): string {
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Enkripsi gagal.');
    return base64_encode($iv . $tag . $ct);
}
function decrypt_code(?string $blob): ?string {
    if (!$blob) return null;
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) return null;
    try {
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    } catch (Throwable $e) { return null; }
    return $pt === false ? null : $pt;
}

function set_recovery_code(PDO $pdo, int $userId): string {
    $code = new_recovery_code();
    try { $enc = encrypt_code($code); } catch (Throwable $e) { $enc = null; }
    $pdo->prepare('UPDATE users SET recovery_hash = ?, recovery_enc = ? WHERE id = ?')
        ->execute([password_hash(norm_code($code), PASSWORD_BCRYPT), $enc, $userId]);
    return $code;
}

// ---------- Halaman 404 ----------
function show_404(): void {
    http_response_code(404);
    include __DIR__ . '/../404.php';
    exit;
}