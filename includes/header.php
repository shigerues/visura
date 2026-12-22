<?php
require_once __DIR__ . '/functions.php'; $navUser = current_user();
enforce_password_change();   // wajib ganti kata sandi sementara sebelum memakai situs
if (!headers_sent()) {       // [BARU] header keamanan dasar
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}
// penanda halaman aktif
$cur   = basename($_SERVER['SCRIPT_NAME']);
$mine  = isset($_GET['mine']);
$onFavPage = isset($_GET['fav']);
$inAdmin = str_contains($_SERVER['SCRIPT_NAME'], '/admin/');
$act   = fn(bool $on) => $on ? ' class="active"' : '';
$roleClass = $navUser ? ($navUser['role'] === 'admin' ? 'is-admin' : 'is-user') : 'is-guest';
if ($navUser) avatar_preload($pdo, [(int)$navUser['id']]);   // foto profil untuk menu

// Pemberitahuan naik level: bandingkan level sekarang dengan level terakhir yang tersimpan di sesi
if ($navUser && $navUser['role'] !== 'admin') {
    try {
        $myTitle = user_titles($pdo, [(int)$navUser['id']])[(int)$navUser['id']] ?? null;
        if ($myTitle) {
            $prevLvl = $_SESSION['lvl'] ?? null;
            if ($prevLvl !== null && $myTitle['level'] > $prevLvl) {
                $up = '🎉 Naik level! Title barumu: ' . $myTitle['icon'] . ' ' . $myTitle['name'] . ' (Level ' . $myTitle['level'] . ').';
                if (!empty($_SESSION['flash'])) $_SESSION['flash'][1] .= ' ' . $up; else flash_set('success', $up);
            }
            $_SESSION['lvl'] = $myTitle['level'];
        }
    } catch (Throwable $e) { /* abaikan: title tidak boleh merusak halaman */ }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(BASE_URL) ?>">
<title><?= e($pageTitle ?? 'Visura') ?> — Visura</title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/gallery.css?v=<?= filemtime(__DIR__ . '/../assets/css/gallery.css') ?>">
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/title.css?v=<?= filemtime(__DIR__ . '/../assets/css/title.css') ?>">
<link rel="icon" href="<?= BASE_URL ?>/assets/img/logo.png">
</head>
<body class="<?= $roleClass ?>">
<header class="top">
    <div class="brand">
        <a class="logo" href="<?= BASE_URL ?>/">
            <img src="<?= BASE_URL ?>/assets/img/logo.png" alt="" class="logo-img">
            <span class="logo-text">Visura</span>
            <?php if ($roleClass === 'is-admin'): ?><span class="role-pill">Admin</span><?php endif; ?>
        </a>
        <?php if (!empty($myTitle)): ?>
        <a class="brand-title<?= $myTitle['max'] ? ' is-max' : '' ?>" href="<?= BASE_URL ?>/profile.php" style="--tc:<?= e($myTitle['color']) ?>"
           title="<?= (int)$myTitle['points'] ?> poin<?= $myTitle['max'] ? ' · level maksimal' : ' · ' . (int)$myTitle['need'] . ' poin lagi ke level berikutnya' ?>">
            <span class="bt-ic" aria-hidden="true"><?= e($myTitle['icon']) ?></span>
            <span class="bt-name"><?= e($myTitle['name']) ?></span>
            <span class="bt-lv">Lv <?= (int)$myTitle['level'] ?></span>
        </a>
        <?php endif; ?>
    </div>
    <button class="nav-toggle" aria-label="Menu" id="nav-toggle">Menu</button>
     <nav id="nav">
        <a href="<?= BASE_URL ?>/"<?= $act($cur === 'index.php' && !$onFavPage) ?>>Katalog</a>
        <a href="<?= BASE_URL ?>/gallery.php"<?= $act($cur === 'gallery.php' && !$mine) ?>>Galeri</a>
        <?php if ($navUser): ?>
            <?php if ($navUser['role'] === 'admin'): ?>
                <a href="<?= BASE_URL ?>/?fav=1"<?= $act($cur === 'index.php' && $onFavPage) ?>>Favorit wisatawan</a>
                <a href="<?= BASE_URL ?>/admin/"<?= $act($inAdmin) ?>>Kelola</a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/?fav=1"<?= $act($cur === 'index.php' && $onFavPage) ?>>Favorit</a>
                <a href="<?= BASE_URL ?>/gallery.php?mine=1"<?= $act($cur === 'gallery.php' && $mine) ?>>Foto saya</a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>/profile.php"<?= $act($cur === 'profile.php') ?>><?= render_avatar((int)$navUser['id'], $navUser['name'], 'nav-avt') ?>Profil</a>
            <a class="nav-out" href="<?= BASE_URL ?>/logout.php">Keluar (<?= e($navUser['name']) ?>)</a>
        <?php else: ?>
            <a href="<?= BASE_URL ?>/login.php"<?= $act($cur === 'login.php') ?>>Masuk</a>
            <a class="btn small-btn" href="<?= BASE_URL ?>/register.php">Daftar</a>
        <?php endif; ?>
    </nav>
</header>
<main class="wrap">
<?= flash_show() ?>