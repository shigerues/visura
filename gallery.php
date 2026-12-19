<?php

require_once __DIR__ . '/includes/functions.php';

// Jika membuka mode "Foto saya", pengguna wajib sudah masuk
$mine = isset($_GET['mine']);
if ($mine) {
    require_login();
}

$me      = current_user();
$isAdmin = is_array($me) && ($me['role'] ?? '') === 'admin';

// Pengaturan paginasi
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 24;

// Ruang lingkup data:
// - "Foto saya" = hanya media milik pengguna yang sedang login
// - Galeri publik = hanya kiriman wisatawan (akun admin tidak ikut tampil)
$scope = $mine ? 'm.user_id = ' . (int)$me['id'] : "u.role = 'user'";
$base  = 'FROM media m JOIN users u ON u.id = m.user_id JOIN destinations d ON d.id = m.destination_id';

// Nilai awal default agar tampilan tetap aman jika terjadi error query
$stat        = ['total' => 0, 'videos' => 0, 'people' => 0, 'places' => 0];
$dests       = [];
$slug        = '';
$kind        = '';
$total       = 0;
$rows        = [];
$titles      = [];
$isMod       = $isAdmin && !$mine;
$flags       = [];
$openReports = 0;

try {
    // Ringkasan statistik untuk bagian hero
    $statRow = $pdo->query(
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(m.kind = 'video'), 0) AS videos,
                COUNT(DISTINCT m.user_id) AS people,
                COUNT(DISTINCT m.destination_id) AS places
         $base WHERE $scope"
    )->fetch();
    if (is_array($statRow)) {
        $stat = $statRow;
    }

    // Chip filter per tempat wisata (diurutkan dari jumlah media terbanyak)
    $dests = $pdo->query(
        "SELECT d.slug, d.name, COUNT(*) AS n
         $base WHERE $scope
         GROUP BY d.id, d.slug, d.name
         ORDER BY n DESC, d.name ASC"
    )->fetchAll();

    // Validasi filter dari URL
    $slugInput = is_string($_GET['dest'] ?? null) ? $_GET['dest'] : '';
    $slug      = in_array($slugInput, array_column($dests, 'slug'), true) ? $slugInput : '';
    $kindInput = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '';
    $kind      = in_array($kindInput, ['photo', 'video'], true) ? $kindInput : '';

    // Susun klausa WHERE beserta parameter prepared statement
    $where = $scope;
    $p     = [];
    if ($slug !== '') {
        $where .= ' AND d.slug = :slug';
        $p[':slug'] = $slug;
    }
    if ($kind !== '') {
        $where .= ' AND m.kind = :kind';
        $p[':kind'] = $kind;
    }

    // Hitung total baris untuk paginasi
    $st = $pdo->prepare("SELECT COUNT(*) $base WHERE $where");
    $st->execute($p);
    $total  = (int)$st->fetchColumn();
    $offset = ($page - 1) * $perPage;

    // Ambil daftar media beserta role pengunggah dan rating bintang dari tabel `reviews`.
    // Menggunakan subquery MAX(r.rating) agar tidak menggandakan baris dan tidak bergantung pada kolom reviews.id.
    try {
        $st = $pdo->prepare(
            "SELECT m.*, u.name AS uploader, u.username, u.role AS urole, d.name AS dest, d.slug,
                    (SELECT MAX(r.rating)
                     FROM reviews r
                     WHERE r.destination_id = m.destination_id
                       AND r.user_id = m.user_id) AS user_rating
             $base
             WHERE $where
             ORDER BY m.id DESC
             LIMIT $perPage OFFSET $offset"
        );
        $st->execute($p);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        // Fallback aman bila tabel `reviews` belum tersedia atau terjadi kendala query rating
        error_log('Gagal memuat rating pada galeri (fallback tanpa rating): ' . $e->getMessage());
        $st = $pdo->prepare(
            "SELECT m.*, u.name AS uploader, u.username, u.role AS urole, d.name AS dest, d.slug,
                    NULL AS user_rating
             $base
             WHERE $where
             ORDER BY m.id DESC
             LIMIT $perPage OFFSET $offset"
        );
        $st->execute($p);
        $rows = $st->fetchAll();
    }

    // Muat foto profil dan title/level pengunggah secara batch (fitur aktif Visura)
    if ($rows) {
        $userIds = array_column($rows, 'user_id');
        if (function_exists('avatar_preload')) {
            try {
                avatar_preload($pdo, $userIds);
            } catch (Throwable $e) {
                error_log('Gagal memuat cache avatar: ' . $e->getMessage());
            }
        }
        if (function_exists('user_titles')) {
            try {
                $loadedTitles = user_titles($pdo, $userIds);
                if (is_array($loadedTitles)) {
                    $titles = $loadedTitles;
                }
            } catch (Throwable $e) {
                error_log('Gagal memuat title pengunggah: ' . $e->getMessage());
            }
        }
    }
} catch (PDOException $e) {
    error_log('Kesalahan database di gallery.php: ' . $e->getMessage());
    flash_set('error', 'Sebagian data galeri belum dapat dimuat. Silakan muat ulang halaman.');
}

// Mode moderasi admin: jumlah laporan terbuka + penanda foto yang dilaporkan
if ($isMod) {
    try {
        $openReports = (int)$pdo->query("SELECT COUNT(DISTINCT media_id) FROM reports WHERE status = 'open'")->fetchColumn();
        if ($rows) {
            $idList = array_filter(array_map('intval', array_column($rows, 'id')), fn($v) => $v > 0);
            if ($idList) {
                $ids = implode(',', $idList);
                foreach ($pdo->query("SELECT media_id, COUNT(*) AS n FROM reports WHERE status = 'open' AND media_id IN ($ids) GROUP BY media_id") as $r) {
                    $flags[(int)$r['media_id']] = (int)$r['n'];
                }
            }
        }
    } catch (PDOException $e) {
        // Tabel laporan belum ada: abaikan secara aman
    }
}

// Pembuat tautan filter (mempertahankan mode "Foto saya")
$url = function (array $over) use ($mine, $slug, $kind): string {
    $q = array_filter(
        array_merge(['mine' => $mine ? 1 : null, 'dest' => $slug, 'kind' => $kind], $over),
        fn($v) => $v !== null && $v !== ''
    );
    return BASE_URL . '/gallery.php' . ($q ? '?' . http_build_query($q) : '');
};

$totalCount = (int)($stat['total'] ?? 0);
$videoCount = (int)($stat['videos'] ?? 0);
$photoCount = max(0, $totalCount - $videoCount);

$pageTitle = $mine ? 'Foto saya' : 'Galeri Pengunjung';
include __DIR__ . '/includes/header.php';
?>
<style>
    /* Lencana rating bintang pada kartu galeri */
    .gal-rate {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        width: fit-content;
        margin: 3px 0 6px;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: .8rem;
        font-weight: 600;
        color: #b45309;
        background: #fef3c7;
        border: 1px solid #fde68a;
        line-height: 1.3;
    }
    .gal-rate-stars {
        color: #f59e0b;
        letter-spacing: 1px;
        line-height: 1;
    }

    /* Pemilih rating bintang 1–5 pada form unggah foto & video */
    .visura-rating-wrap {
        display: flex;
        flex-direction: column;
        gap: 6px;
        margin: 4px 0 10px;
    }
    .visura-rating-title {
        font-size: .92rem;
        font-weight: 600;
        color: #1e293b;
    }
    .visura-rating-row {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .visura-rating {
        position: relative;
        display: inline-flex;
        flex-direction: row-reverse;
        justify-content: flex-end;
        gap: 0;
    }
    .form .visura-rating input[type="radio"] {
        position: absolute;
        opacity: 0;
        width: 1px;
        height: 1px;
        margin: 0;
        padding: 0;
        border: 0;
        pointer-events: none;
    }
    .form .visura-rating label {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: 0 0 auto;
        width: auto;
        min-width: 0;
        margin: 0;
        padding: 0 3px;
        border: 0;
        background: transparent;
        box-shadow: none;
        font-size: 1.75rem;
        line-height: 1;
        font-weight: 400;
        color: #cbd5e1;
        cursor: pointer;
        user-select: none;
        transition: color .15s ease, transform .12s ease;
    }
    .form .visura-rating label:hover {
        transform: scale(1.1);
    }
    .form .visura-rating input[type="radio"]:focus-visible + label {
        outline: 2px solid #0f6b82;
        outline-offset: 2px;
        border-radius: 4px;
    }
    .form .visura-rating input[type="radio"]:checked ~ label {
        color: #f59e0b;
    }
    .form .visura-rating:hover input[type="radio"]:checked ~ label {
        color: #cbd5e1;
    }
    .form .visura-rating:hover input[type="radio"] ~ label:hover,
    .form .visura-rating:hover input[type="radio"] ~ label:hover ~ label {
        color: #f59e0b;
    }
    .visura-rating-hint {
        font-size: .82rem;
        color: #64748b;
    }
    .form .visura-rating-reset {
        width: auto;
        min-width: 0;
        margin: 0;
        padding: 2px 6px;
        background: none;
        border: 0;
        box-shadow: none;
        font-size: .8rem;
        color: #64748b;
        cursor: pointer;
        text-decoration: underline;
    }
    .form .visura-rating-reset:hover {
        color: #0f6b82;
    }

    /* Modal konfirmasi hapus media (pengganti confirm() bawaan browser) */
    .del-overlay {
        position: fixed;
        inset: 0;
        background: rgba(15, 30, 40, .6);
        display: none;
        align-items: center;
        justify-content: center;
        padding: 16px;
        z-index: 1200;
        backdrop-filter: blur(2px);
    }
    .del-overlay.open {
        display: flex;
    }
    .del-modal {
        background: #ffffff;
        color: #1e293b;
        border-radius: 14px;
        max-width: 400px;
        width: 100%;
        padding: 24px;
        box-shadow: 0 20px 50px rgba(0, 0, 0, .28);
        text-align: center;
    }
    .del-modal h3 {
        margin: 0 0 8px;
        font-size: 1.12rem;
    }
    .del-modal p {
        margin: 0 0 20px;
        color: #64748b;
        font-size: .92rem;
        line-height: 1.5;
    }
    .del-actions {
        display: flex;
        justify-content: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .del-btn-confirm {
        background: #dc2626;
        color: #ffffff;
        border: 0;
        border-radius: 8px;
        padding: 9px 18px;
        font-weight: 600;
        font-size: .9rem;
        cursor: pointer;
        transition: background .15s ease;
    }
    .del-btn-confirm:hover {
        background: #b91c1c;
    }
    .del-btn-confirm:disabled {
        opacity: .65;
        cursor: not-allowed;
    }

    @media (prefers-color-scheme: dark) {
        .gal-rate {
            color: #fcd34d;
            background: rgba(245, 158, 11, .16);
            border-color: rgba(245, 158, 11, .35);
        }
    }
</style>

<?php if ($isMod): ?>
<section class="gal-hero admin-hero ah-split">
    <div class="ah-main">
        <p class="eyebrow">Panel moderasi</p>
        <h1>Moderasi galeri</h1>
        <p class="lead">Tinjau kiriman wisatawan dan hapus konten yang tidak pantas. Foto admin tidak ditampilkan di sini.</p>
        <div class="hero-actions">
            <a class="btn gold" href="<?= BASE_URL ?>/admin/reports.php">Tinjau laporan<?= $openReports ? ' (' . $openReports . ')' : '' ?></a>
            <a class="btn light" href="<?= BASE_URL ?>/admin/">Kelola tempat wisata</a>
        </div>
    </div>
    <div class="ah-stats">
        <div><strong><?= $photoCount ?></strong><span>foto</span></div>
        <div><strong><?= $videoCount ?></strong><span>video</span></div>
        <div><strong><?= (int)($stat['people'] ?? 0) ?></strong><span>kontributor</span></div>
        <div class="<?= $openReports ? 'warn' : '' ?>"><strong><?= $openReports ?></strong><span>laporan terbuka</span></div>
    </div>
</section>
<?php else: ?>
<section class="gal-hero">
    <p class="eyebrow"><?= $mine ? 'Koleksi pribadi' : 'Dari mata para wisatawan' ?></p>
    <h1><?= $mine ? 'Foto & video kunjungan saya' : 'Galeri pengunjung' ?></h1>
    <p class="lead"><?= $mine
        ? 'Semua momen yang sudah kamu bagikan dari tempat-tempat wisata Jakarta.'
        : 'Potret dan video asli dari wisatawan yang sudah berkunjung ke tempat-tempat wisata Jakarta.' ?></p>
    <div class="gal-stats">
        <div><strong><?= $photoCount ?></strong><span>foto</span></div>
        <div><strong><?= $videoCount ?></strong><span>video</span></div>
        <?php if (!$mine): ?><div><strong><?= (int)($stat['people'] ?? 0) ?></strong><span>kontributor</span></div><?php endif; ?>
        <div><strong><?= (int)($stat['places'] ?? 0) ?></strong><span>tempat wisata</span></div>
    </div>
    <div class="hero-actions">
        <?php if ($me): ?>
            <a class="btn gold" href="#unggah">＋ Bagikan fotomu</a>
            <?php if (!$mine): ?>
                <a class="btn light" href="<?= BASE_URL ?>/gallery.php?mine=1">Foto saya</a>
            <?php else: ?>
                <a class="btn light" href="<?= BASE_URL ?>/gallery.php">Lihat galeri semua</a>
            <?php endif; ?>
        <?php else: ?>
            <a class="btn gold" href="<?= BASE_URL ?>/login.php?next=<?= urlencode('/gallery.php') ?>">Masuk untuk berbagi foto</a>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($dests): ?>
<div class="gal-bar">
    <div class="chips" role="navigation" aria-label="Filter tempat wisata">
        <a class="chip<?= $slug === '' ? ' on' : '' ?>" href="<?= e($url(['dest' => null, 'page' => null])) ?>">Semua <small><?= $totalCount ?></small></a>
        <?php foreach ($dests as $dd): ?>
            <a class="chip<?= $slug === $dd['slug'] ? ' on' : '' ?>" href="<?= e($url(['dest' => $dd['slug'], 'page' => null])) ?>"><?= e($dd['name']) ?> <small><?= (int)$dd['n'] ?></small></a>
        <?php endforeach; ?>
    </div>
    <div class="seg" role="navigation" aria-label="Jenis media">
        <a class="<?= $kind === '' ? 'on' : '' ?>" href="<?= e($url(['kind' => null, 'page' => null])) ?>">Semua</a>
        <a class="<?= $kind === 'photo' ? 'on' : '' ?>" href="<?= e($url(['kind' => 'photo', 'page' => null])) ?>">Foto</a>
        <a class="<?= $kind === 'video' ? 'on' : '' ?>" href="<?= e($url(['kind' => 'video', 'page' => null])) ?>">Video</a>
    </div>
</div>
<?php endif; ?>

<?php if ($rows): ?>
<div class="gal">
    <?php foreach ($rows as $m):
        $isVideo = ($m['kind'] ?? 'photo') === 'video';
        $isOwn   = $me && (int)$me['id'] === (int)$m['user_id'];
        $canDel  = $isOwn || $isAdmin;
        $nFlag   = $flags[(int)$m['id']] ?? 0;
        $stars   = !empty($m['user_rating']) ? max(1, min(5, (int)$m['user_rating'])) : 0; ?>
    <figure class="gal-item<?= $isMod ? ' admin' : '' ?><?= $nFlag ? ' flagged' : '' ?>">
        <div class="gal-media">
            <?php render_media($m, $m['caption'] ?: $m['dest']); ?>
            <?php if ($nFlag): ?>
                <span class="gal-flag">⚠ Dilaporkan <?= $nFlag ?>×</span>
            <?php elseif ($isVideo): ?>
                <span class="gal-badge">▶ Video</span>
            <?php elseif ($isOwn && !$mine): ?>
                <span class="gal-badge mine">Fotomu</span>
            <?php endif; ?>
            <?php if ($canDel && !$isMod): ?>
                <form class="gal-del js-del-form" method="post" action="<?= BASE_URL ?>/delete_photo.php" data-media-type="<?= $isVideo ? 'video' : 'foto' ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                    <button type="submit" aria-label="Hapus media ini">🗑 Hapus</button>
                </form>
            <?php endif; ?>
        </div>
        <figcaption class="gal-cap">
            <a class="gal-dest" href="<?= BASE_URL ?>/detail.php?slug=<?= e($m['slug']) ?>">📍 <?= e($m['dest']) ?></a>
            <?php if ($stars > 0): ?>
                <div class="gal-rate" aria-label="Rating <?= $stars ?> dari 5">
                    <span class="gal-rate-stars" aria-hidden="true"><?= str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) ?></span>
                    <span><?= $stars ?>/5</span>
                </div>
            <?php endif; ?>
            <?php if ($m['caption']): ?><p class="gal-text"><?= e($m['caption']) ?></p><?php endif; ?>
            <div class="gal-meta">
                <?= render_avatar((int)$m['user_id'], $m['uploader']) ?>
                <span class="who"><?= e($m['uploader']) ?></span>
                <?php if (($m['urole'] ?? '') !== 'admin' && function_exists('render_title_badge')): ?>
                    <?= render_title_badge($titles[(int)$m['user_id']] ?? null) ?>
                <?php endif; ?>
                <time datetime="<?= e($m['visited_at']) ?>"><?= e(tgl_id($m['visited_at'])) ?></time>
            </div>
            <?php if ($isMod): ?>
            <div class="gal-adm">
                <span class="info">@<?= e($m['username']) ?> · <?= $isVideo ? 'Video' : 'Foto' ?> · <?= max(1, (int)round(((int)$m['file_size']) / 1024)) ?> KB</span>
                <form class="js-del-form" method="post" action="<?= BASE_URL ?>/delete_photo.php" data-media-type="<?= $isVideo ? 'video' : 'foto' ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                    <button class="adm-del" type="submit">Hapus</button>
                </form>
            </div>
            <?php endif; ?>
        </figcaption>
    </figure>
    <?php endforeach; ?>
</div>
<?php render_pager($total, $page, $perPage); ?>
<?php else: ?>
<p class="empty"><?= ($slug !== '' || $kind !== '')
    ? 'Tidak ada media untuk filter ini. <a href="' . e($url(['dest' => null, 'kind' => null, 'page' => null])) . '">Tampilkan semua</a>.'
    : ($mine ? 'Belum ada foto. Unggah foto pertamamu di bawah.' : 'Belum ada foto dari pengunjung. Jadilah yang pertama membagikan kunjunganmu di bawah.') ?></p>
<?php endif; ?>

<div id="unggah">
    <?php
    render_upload_form($pdo);
    render_video_form($pdo);
    ?>
</div>

<?php if ($me): ?>
<!-- Dialog konfirmasi hapus media (menggantikan confirm() bawaan browser) -->
<div class="del-overlay" id="delOverlay" role="dialog" aria-modal="true" aria-labelledby="delTitle">
    <div class="del-modal">
        <h3 id="delTitle">Hapus media ini?</h3>
        <p id="delDesc">Media yang sudah dihapus tidak dapat dikembalikan.</p>
        <div class="del-actions">
            <button type="button" class="btn ghost" id="delCancel">Batal</button>
            <button type="button" class="del-btn-confirm" id="delConfirm">Ya, hapus</button>
        </div>
    </div>
</div>
<script>
(function () {
    'use strict';

    var overlay     = document.getElementById('delOverlay');
    var titleEl     = document.getElementById('delTitle');
    var descEl      = document.getElementById('delDesc');
    var cancelBtn   = document.getElementById('delCancel');
    var confirmBtn  = document.getElementById('delConfirm');
    var pendingForm = null;

    if (!overlay || !cancelBtn || !confirmBtn) {
        return;
    }

    function closeModal() {
        pendingForm = null;
        confirmBtn.disabled = false;
        overlay.classList.remove('open');
    }

    // Tangkap submit form hapus untuk menampilkan modal konfirmasi kustom
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form || !form.classList || !form.classList.contains('js-del-form')) {
            return;
        }
        ev.preventDefault();
        pendingForm = form;
        var jenis = form.getAttribute('data-media-type') || 'media';
        titleEl.textContent = 'Hapus ' + jenis + ' ini?';
        descEl.textContent = 'File ' + jenis + ' yang sudah dihapus tidak dapat dikembalikan.';
        overlay.classList.add('open');
        confirmBtn.focus();
    });

    cancelBtn.addEventListener('click', closeModal);

    overlay.addEventListener('click', function (ev) {
        if (ev.target === overlay) {
            closeModal();
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && overlay.classList.contains('open')) {
            closeModal();
        }
    });

    confirmBtn.addEventListener('click', function () {
        if (pendingForm) {
            var target = pendingForm;
            closeModal();
            confirmBtn.disabled = true;
            // Gunakan native submit() agar tidak memicu event listener submit lagi
            HTMLFormElement.prototype.submit.call(target);
        }
    });
})();
</script>
<?php if (!$isAdmin): ?>
<script>
(function () {
    'use strict';

    // Pastikan pemilih rating terpasang di form unggah foto & video pada gallery.php
    // (tidak membuat duplikat jika render_rating_picker() sudah ada di includes/functions.php)
    function createRatingPicker(prefix) {
        var wrap = document.createElement('div');
        wrap.className = 'visura-rating-wrap';
        wrap.setAttribute('role', 'group');
        wrap.setAttribute('aria-label', 'Beri rating tempat wisata (opsional)');

        var title = document.createElement('span');
        title.className = 'visura-rating-title';
        title.textContent = 'Rating tempat ini ';

        var opt = document.createElement('small');
        opt.className = 'muted';
        opt.style.fontWeight = '400';
        opt.textContent = '(opsional)';
        title.appendChild(opt);

        var row = document.createElement('div');
        row.className = 'visura-rating-row';

        var stars = document.createElement('div');
        stars.className = 'visura-rating';

        // Urutan DOM 5 → 1 agar efek CSS flex-direction: row-reverse & selector ~ bekerja kiri ke kanan
        for (var i = 5; i >= 1; i--) {
            var rid = 'rate-gal-' + prefix + '-' + i;
            var input = document.createElement('input');
            input.type = 'radio';
            input.name = 'rating';
            input.id = rid;
            input.value = String(i);

            var label = document.createElement('label');
            label.setAttribute('for', rid);
            label.title = i + ' bintang';
            label.setAttribute('aria-label', i + ' bintang');
            label.textContent = '★';

            stars.appendChild(input);
            stars.appendChild(label);
        }

        var hint = document.createElement('span');
        hint.className = 'visura-rating-hint';
        hint.textContent = 'Belum dipilih';

        var reset = document.createElement('button');
        reset.type = 'button';
        reset.className = 'visura-rating-reset';
        reset.hidden = true;
        reset.textContent = 'Reset';

        row.appendChild(stars);
        row.appendChild(hint);
        row.appendChild(reset);
        wrap.appendChild(title);
        wrap.appendChild(row);

        return wrap;
    }

    function mountPickers() {
        var container = document.getElementById('unggah');
        if (!container) {
            return;
        }

        var forms = container.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            // Lewati bila form sudah memiliki pemilih rating dari PHP
            if (form.querySelector('.visura-rating-wrap, input[name="rating"]')) {
                continue;
            }

            var action = form.getAttribute('action') || '';
            var prefix = '';
            if (/\/upload_video\.php(\?|$)/i.test(action)) {
                prefix = 'video-' + i;
            } else if (/\/upload\.php(\?|$)/i.test(action) || form.id === 'upload-form') {
                prefix = 'photo-' + i;
            } else {
                continue;
            }

            var submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
            var picker = createRatingPicker(prefix);
            if (submitBtn && submitBtn.parentNode === form) {
                form.insertBefore(picker, submitBtn);
            } else {
                form.appendChild(picker);
            }
        }
    }

    if (!window.__visuraRatingBound) {
        window.__visuraRatingBound = true;

        document.addEventListener('change', function (ev) {
            if (!ev.target || !ev.target.matches('.visura-rating input[type="radio"]')) {
                return;
            }
            var wrap = ev.target.closest('.visura-rating-wrap');
            if (!wrap) {
                return;
            }
            var hint = wrap.querySelector('.visura-rating-hint');
            var reset = wrap.querySelector('.visura-rating-reset');
            if (hint) {
                hint.textContent = ev.target.value + ' / 5 bintang';
            }
            if (reset) {
                reset.hidden = false;
            }
        });

        document.addEventListener('click', function (ev) {
            if (!ev.target || !ev.target.matches('.visura-rating-reset')) {
                return;
            }
            var wrap = ev.target.closest('.visura-rating-wrap');
            if (!wrap) {
                return;
            }
            var radios = wrap.querySelectorAll('.visura-rating input[type="radio"]');
            for (var j = 0; j < radios.length; j++) {
                radios[j].checked = false;
            }
            var hint = wrap.querySelector('.visura-rating-hint');
            if (hint) {
                hint.textContent = 'Belum dipilih';
            }
            ev.target.hidden = true;
        });

        document.addEventListener('reset', function (ev) {
            if (!ev.target || !ev.target.querySelectorAll) {
                return;
            }
            var wraps = ev.target.querySelectorAll('.visura-rating-wrap');
            for (var k = 0; k < wraps.length; k++) {
                var hint = wraps[k].querySelector('.visura-rating-hint');
                var reset = wraps[k].querySelector('.visura-rating-reset');
                if (hint) {
                    hint.textContent = 'Belum dipilih';
                }
                if (reset) {
                    reset.hidden = true;
                }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mountPickers);
    } else {
        mountPickers();
    }
})();
</script>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>