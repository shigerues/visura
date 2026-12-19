<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/metrics.php';
require_admin();

$pageTitle = 'Evaluasi';
include __DIR__ . '/../includes/header.php';
?>
<h1>Kelola</h1>
<?php admin_tabs($pdo, 'eval'); eval_subnav('hub'); ?>
<style>
.eval-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.2rem;margin:1.2rem 0}
.eval-card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:1.3rem;display:flex;flex-direction:column;gap:.5rem;box-shadow:0 2px 12px rgba(16,40,56,.06)}
.eval-card h3{margin:0}.eval-card p{margin:0;color:var(--muted);font-size:.95rem;flex:1}
</style>
<p class="muted">Halaman ini mengukur janji teknis di proposal agar ada data nyata untuk laporan dan presentasi. Setiap halaman bisa diekspor (CSV atau Markdown).</p>
<div class="eval-cards">
    <article class="eval-card">
        <h3>Kompresi: rasio, PSNR, SSIM</h3>
        <p>Bandingkan JPEG baseline dan WebP pada berbagai kualitas, serta H.264 pada beberapa nilai CRF, lengkap dengan grafik.</p>
        <a class="btn" href="<?= BASE_URL ?>/admin/evaluasi_kompresi.php">Buka</a>
    </article>
    <article class="eval-card">
        <h3>Ukuran halaman &amp; waktu muat</h3>
        <p>Ukur jumlah permintaan, ukuran muatan, TTFB, DOMContentLoaded, load, dan LCP halaman utama, galeri, dan detail. Ditambah perbandingan sebelum dan sesudah optimasi media.</p>
        <a class="btn" href="<?= BASE_URL ?>/admin/performa.php">Buka</a>
    </article>
    <article class="eval-card">
        <h3>Uji keamanan dasar</h3>
        <p>Uji otomatis (hash sandi, CSRF, injeksi SQL, validasi unggahan, folder uploads, akses admin, pembatasan login, header) dan unduh catatannya untuk laporan.</p>
        <a class="btn" href="<?= BASE_URL ?>/admin/uji_keamanan.php">Buka</a>
    </article>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
