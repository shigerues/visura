<?php
require_once __DIR__ . '/includes/functions.php';

// Pengunjung yang belum login & belum melihat sambutan -> arahkan ke halaman sambutan
if (isset($_GET['lihat'])) $_SESSION['seen_welcome'] = 1;
if (!current_user() && empty($_SESSION['seen_welcome']) && !isset($_GET['partial'])) {
    header('Location: ' . BASE_URL . '/welcome.php'); exit;
}

$favMode = isset($_GET['fav']);          // halaman Favorit: hanya tempat yang di-♥ pengguna
if ($favMode) require_login();

// Admin: Favorit menampilkan tempat yang disukai WISATAWAN beserta siapa saja yang menyukainya
if ($favMode && current_user()['role'] === 'admin' && !isset($_GET['partial'])) {
    include __DIR__ . '/includes/admin_favorites.php';
    exit;
}

$filters = ['q' => trim($_GET['q'] ?? ''), 'category' => (int)($_GET['category'] ?? 0), 'region' => $_GET['region'] ?? '', 'fav' => $favMode];
if (!in_array($filters['region'], REGIONS, true)) $filters['region'] = '';
$page = max(1, (int)($_GET['page'] ?? 1)); $perPage = 9;
[$rows, $total] = fetch_destinations($pdo, $filters, $page, $perPage);

// Mode partial: hanya kirim grid (dipakai pencarian langsung via JS)
if (isset($_GET['partial'])) {
    echo $rows ? '<div class="grid">' : '<p class="empty">Tidak ada tempat yang cocok. Ubah kata kunci atau filter.</p>';
    foreach ($rows as $d) render_card($d);
    echo $rows ? '</div>' : '';
    render_pager($total, $page, $perPage);
    exit;
}

// Tampilan khusus Favorit: tanpa hero, tanpa pencarian, tanpa foto terbaru
if ($favMode) {
    $pageTitle = 'Favorit saya';
    include __DIR__ . '/includes/header.php';
    ?>
    <section class="gal-hero fav-user">
        <p class="eyebrow">Koleksi pribadi</p>
        <h1>Favorit saya</h1>
        <p class="lead">Tempat-tempat yang kamu simpan untuk dikunjungi nanti. Tekan ♥ untuk melepasnya.</p>
        <div class="gal-stats"><div><strong><?= (int)$total ?></strong><span>tempat disimpan</span></div></div>
    </section>
    <?php if ($rows): ?>
        <div class="grid"><?php foreach ($rows as $d) render_card($d); ?></div>
        <?php render_pager($total, $page, $perPage); ?>
    <?php else: ?>
        <p class="empty">Belum ada tempat favorit. Tekan ♥ pada tempat wisata di katalog untuk menyimpannya di sini.</p>
        <p><a class="btn" href="<?= BASE_URL ?>/">Jelajahi katalog</a></p>
    <?php endif;
    include __DIR__ . '/includes/footer.php';
    exit;
}

$pageTitle = 'Katalog Wisata Jakarta';
$cats = $pdo->query('SELECT * FROM categories ORDER BY name')->fetchAll();

// Angka ringkasan untuk hero (sudah menghitung foto & video dari wisatawan)
$stat = $pdo->query("SELECT (SELECT COUNT(*) FROM destinations) AS places,
                            (SELECT COUNT(*) FROM media m JOIN users u ON u.id = m.user_id WHERE u.role = 'user') AS photos,
                            (SELECT COUNT(DISTINCT region) FROM destinations) AS regions")->fetch();

// Foto & video terbaru dari pengunjung (wisatawan saja)
$recent = $pdo->query("SELECT m.file_path, m.thumb_path, m.caption, d.name AS dest, d.slug
                       FROM media m
                       JOIN destinations d ON d.id = m.destination_id
                       JOIN users u ON u.id = m.user_id
                       WHERE u.role = 'user'
                       ORDER BY m.id DESC LIMIT 10")->fetchAll();

include __DIR__ . '/includes/header.php';
?>
<section class="hero hero-photo">
    <h1>Temukan tempat wisata Jakarta, lengkap dengan foto dan video dari pengunjung.</h1>
    <p class="muted">Alamat, jam buka, dan harga tiket dalam satu halaman.</p>
    <div class="stats">
        <div><strong><?= (int)$stat['places'] ?></strong><span>tempat wisata</span></div>
        <div><strong><?= (int)$stat['photos'] ?></strong><span>foto &amp; video pengunjung</span></div>
        <div><strong><?= (int)$stat['regions'] ?></strong><span>wilayah Jakarta</span></div>
    </div>
</section>

<form class="filters" id="filters" method="get">
    <input type="search" name="q" placeholder="Cari museum, taman, kuliner…" value="<?= e($filters['q']) ?>">
    <select name="category">
        <option value="0">Semua kategori</option>
        <?php foreach ($cats as $c): ?>
            <option value="<?= $c['id'] ?>" <?= $filters['category'] == $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="region">
        <option value="">Semua wilayah</option>
        <?php foreach (REGIONS as $r): ?>
            <option <?= $filters['region'] === $r ? 'selected' : '' ?>><?= e($r) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn" type="submit">Cari</button>
</form>

<h2 class="sec-title">Tempat wisata</h2>
<div id="catalog">
    <?php if ($rows): ?><div class="grid"><?php foreach ($rows as $d) render_card($d); ?></div>
    <?php else: ?><p class="empty">Tidak ada tempat yang cocok. Ubah kata kunci atau filter.</p><?php endif; ?>
    <?php render_pager($total, $page, $perPage); ?>
</div>

<?php if ($recent): ?>
<?php
$videoExts = ['mp4', 'webm', 'mov', 'm4v'];
$cleanUploadRel = function (?string $p): string {
    return ltrim(preg_replace('#^/?uploads/#', '', trim((string)$p)), '/');
};
$buildUploadUrl = function (string $rel): string {
    if ($rel === '') return '';
    return BASE_URL . '/uploads/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
};
?>
<style>
    .strip-item {
        position: relative;
        overflow: hidden;
    }
    .strip-item video.strip-video {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }
    .strip-item em.strip-badge {
        position: absolute;
        top: 8px;
        right: 8px;
        z-index: 2;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 8px;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.72);
        color: #fff;
        font-style: normal;
        font-size: 11px;
        font-weight: 600;
        line-height: 1.2;
        backdrop-filter: blur(4px);
        pointer-events: none;
    }
</style>
<section class="strip">
    <h2 class="sec-title">Foto dan video terbaru dari pengunjung <a class="sec-more" href="<?= BASE_URL ?>/gallery.php">Lihat semua →</a></h2>
    <div class="strip-row">
        <?php foreach ($recent as $r):
            $fileRel   = $cleanUploadRel($r['file_path'] ?? '');
            $thumbRel  = $cleanUploadRel($r['thumb_path'] ?? '');
            $fileExt   = strtolower(pathinfo($fileRel, PATHINFO_EXTENSION));
            $thumbExt  = strtolower(pathinfo($thumbRel, PATHINFO_EXTENSION));
            $isVideo   = in_array($fileExt, $videoExts, true);
            $fileUrl   = $buildUploadUrl($fileRel);
            $thumbUrl  = $buildUploadUrl($thumbRel);
            $hasPoster = $thumbUrl !== '' && !in_array($thumbExt, $videoExts, true);
            $label     = $r['caption'] ?: $r['dest'];
        ?>
        <a class="strip-item" href="<?= BASE_URL ?>/detail.php?slug=<?= e($r['slug']) ?>">
            <?php if ($isVideo && $fileUrl !== ''): ?>
                <video
                    class="strip-video"
                    src="<?= e($fileUrl) ?>#t=0.5"
                    <?= $hasPoster ? 'poster="' . e($thumbUrl) . '"' : '' ?>
                    aria-label="<?= e($label) ?>"
                    muted
                    loop
                    playsinline
                    preload="metadata"
                ></video>
                <em class="strip-badge">&#9654; Video</em>
            <?php else: ?>
                <img src="<?= e($thumbUrl !== '' ? $thumbUrl : $fileUrl) ?>" alt="<?= e($label) ?>" loading="lazy">
            <?php endif; ?>
            <span><?= e($r['dest']) ?></span>
        </a>
        <?php endforeach; ?>
    </div>
</section>
<script>
document.querySelectorAll('.strip-item').forEach(function (card) {
    var vid = card.querySelector('video.strip-video');
    if (!vid) return;
    card.addEventListener('mouseenter', function () {
        vid.play().catch(function () {});
    });
    card.addEventListener('mouseleave', function () {
        vid.pause();
        vid.currentTime = 0.5;
    });
});
</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>