<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/metrics.php';
require_admin();

$foto = null; $video = null; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    @set_time_limit(600);
    try {
        if (($_POST['jenis'] ?? '') === 'foto') {
            $f = $_FILES['img'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Pilih foto uji terlebih dahulu.');
            if ($f['size'] > 10 * 1024 * 1024) throw new RuntimeException('Foto uji maksimal 10 MB.');
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) throw new RuntimeException('Pakai JPG, PNG, atau WebP.');
            $foto = evaluate_image($f['tmp_name']);
            $foto['name'] = mb_substr(basename($f['name']), 0, 80);
        } elseif (($_POST['jenis'] ?? '') === 'video') {
            if (!ffmpeg_ready()) throw new RuntimeException('FFmpeg belum siap. Cek FFMPEG_PATH di config.php.');
            $f = $_FILES['vid'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Pilih video uji terlebih dahulu (pastikan batas upload PHP cukup).');
            if ($f['size'] > 40 * 1024 * 1024) throw new RuntimeException('Video uji maksimal 40 MB.');
            $video = evaluate_video($f['tmp_name']);
            $video['name'] = mb_substr(basename($f['name']), 0, 80);
        }
    } catch (RuntimeException $e) { $err = $e->getMessage(); }
}

$fmtKb = fn(int $b) => number_format($b / 1024, 1, ',', '.');
$pageTitle = 'Evaluasi Kompresi';
include __DIR__ . '/../includes/header.php';
?>
<h1>Kelola</h1>
<?php admin_tabs($pdo, 'eval'); eval_subnav('kompresi'); ?>
<style>
.ev-forms{display:grid;grid-template-columns:1fr 1fr;gap:1.2rem}@media(max-width:800px){.ev-forms{grid-template-columns:1fr}}
.ev-forms .box{margin:0;background:#fff}
.eval-table{width:100%;border-collapse:collapse;background:#fff;font-size:.92rem}
.eval-table th,.eval-table td{border:1px solid var(--line);padding:.4rem .6rem;text-align:right}
.eval-table th:first-child,.eval-table td:first-child,.eval-table th:nth-child(2),.eval-table td:nth-child(2){text-align:left}
.eval-table tr.prod td{background:#fff8e6;font-weight:600}
.charts{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:1rem;margin:1rem 0}
.note{background:#eef6f9;border-left:4px solid var(--accent);padding:.7rem 1rem;border-radius:8px;margin:1rem 0;font-size:.93rem}
</style>
<p class="muted">Ukur seberapa kecil file dan seberapa mirip hasilnya dengan aslinya. <strong>PSNR</strong> (dB, makin tinggi makin baik) dan <strong>SSIM</strong> (0–1, makin dekat 1 makin mirip).</p>

<?php if ($err): ?><div class="alert error"><?= e($err) ?></div><?php endif; ?>

<div class="ev-forms">
    <form class="form box" method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="jenis" value="foto">
        <h3>Uji foto</h3>
        <label>Foto uji (JPG/PNG/WebP, maks. 10 MB) <input type="file" name="img" accept="image/jpeg,image/png,image/webp" required></label>
        <button class="btn" type="submit">Jalankan uji foto</button>
        <p class="muted" style="font-size:.85rem">Prosesnya sekitar 10–30 detik. Pakai foto asli dari kamera atau PNG. Foto yang sebelumnya sudah dikompres JPEG membuat JPEG tampak sangat bagus pada kualitas yang sama dengan kompresi sebelumnya.</p>
    </form>
    <form class="form box" method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="jenis" value="video">
        <h3>Uji video</h3>
        <label>Video uji (MP4/MOV/WebM, maks. 20 detik &amp; 40 MB) <input type="file" name="vid" accept="video/mp4,video/quicktime,video/webm" required></label>
        <button class="btn" type="submit">Jalankan uji video</button>
        <p class="muted" style="font-size:.85rem">Mengompres klip pada CRF <?= implode(', ', EVAL_CRFS) ?> lalu membandingkannya dengan aslinya. Butuh FFmpeg; bisa memakan waktu satu sampai beberapa menit.</p>
    </form>
</div>

<?php if ($foto): $rows = $foto['rows'];
    $series = fn(string $key) => ['JPEG' => ['color' => '#c0392b', 'points' => array_column(array_filter($rows, fn($r) => $r['format'] === 'jpeg'), $key, 'quality')],
                                  'WebP' => ['color' => '#0b6e8a', 'points' => array_column(array_filter($rows, fn($r) => $r['format'] === 'webp'), $key, 'quality')]];
    $j = eval_pick($rows, 'jpeg', 0.95); $w = eval_pick($rows, 'webp', 0.95); ?>
    <h2 class="sec-title">Hasil foto: <?= e($foto['name']) ?></h2>
    <p class="muted">Ukuran asli <?= $fmtKb($foto['original_bytes']) ?> KB · dievaluasi pada <?= $foto['width'] ?>×<?= $foto['height'] ?> px (ukuran yang dipakai di situs). Produksi memakai <strong>WebP kualitas <?= PROD_WEBP_Q ?></strong> (baris kuning).</p>
    <div style="overflow-x:auto"><table class="eval-table" id="tbl-foto">
        <tr><th>Format</th><th>Kualitas</th><th>Ukuran (KB)</th><th>Rasio kompresi</th><th>Hemat (%)</th><th>bpp</th><th>PSNR (dB)</th><th>SSIM</th></tr>
        <?php foreach ($rows as $r): ?>
        <tr class="<?= $r['format'] === 'webp' && $r['quality'] === PROD_WEBP_Q ? 'prod' : '' ?>">
            <td><?= $r['format'] === 'jpeg' ? 'JPEG baseline' : 'WebP' ?></td><td><?= $r['quality'] ?></td><td><?= $fmtKb($r['bytes']) ?></td>
            <td><?= number_format($r['ratio'], 2, ',', '.') ?>×</td><td><?= number_format($r['saving'], 1, ',', '.') ?></td>
            <td><?= number_format($r['bpp'], 3, ',', '.') ?></td><td><?= number_format($r['psnr'], 2, ',', '.') ?></td><td><?= number_format($r['ssim'], 4, ',', '.') ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <p><button class="btn ghost" type="button" data-csv="tbl-foto" data-name="evaluasi-foto.csv">Unduh CSV</button></p>
    <div class="charts">
        <?= svg_line_chart('PSNR vs kualitas', $series('psnr'), 'Kualitas', 'PSNR (dB)') ?>
        <?= svg_line_chart('SSIM vs kualitas', $series('ssim'), 'Kualitas', 'SSIM', null, 1.0) ?>
        <?= svg_line_chart('Ukuran file vs kualitas', array_map(fn($s) => ['color' => $s['color'], 'points' => array_map(fn($b) => round($b / 1024, 1), $s['points'])], $series('bytes')), 'Kualitas', 'Ukuran (KB)') ?>
    </div>
    <div class="note"><strong>Kesimpulan otomatis.</strong>
        <?php if ($j && $w): ?>
            Pada SSIM ≥ 0,95, WebP cukup di kualitas <?= $w['quality'] ?> (<?= $fmtKb($w['bytes']) ?> KB), sedangkan JPEG baseline butuh kualitas <?= $j['quality'] ?> (<?= $fmtKb($j['bytes']) ?> KB):
            WebP <?= $w['bytes'] <= $j['bytes'] ? 'lebih kecil ' . number_format((1 - $w['bytes'] / $j['bytes']) * 100, 1, ',', '.') . '%' : 'lebih besar ' . number_format(($w['bytes'] / $j['bytes'] - 1) * 100, 1, ',', '.') . '%' ?> pada kemiripan yang sama.
        <?php else: ?>Tidak ada pengaturan yang mencapai SSIM ≥ 0,95 pada rentang yang diuji.<?php endif; ?>
        Bila PSNR naik tajam pada satu kualitas JPEG tertentu, biasanya itu karena foto sumber sudah pernah dikompres JPEG di kualitas yang sama.</div>
<?php endif; ?>

<?php if ($video): $rows = $video['rows'];
    $series = fn(string $key) => ['H.264' => ['color' => '#0b6e8a', 'points' => array_column($rows, $key, 'crf')]]; ?>
    <h2 class="sec-title">Hasil video: <?= e($video['name']) ?></h2>
    <p class="muted">Durasi <?= number_format($video['duration'], 1, ',', '.') ?> dtk · asli <?= $fmtKb($video['original_bytes']) ?> KB · dievaluasi maks. 960 px. Produksi memakai <strong>CRF <?= PROD_CRF ?></strong> (baris kuning; di produksi lebar maks. 1280 px).</p>
    <div style="overflow-x:auto"><table class="eval-table" id="tbl-video">
        <tr><th>Codec</th><th>CRF</th><th>Ukuran (KB)</th><th>Rasio kompresi</th><th>Hemat (%)</th><th>Bitrate (kbps)</th><th>PSNR (dB)</th><th>SSIM</th></tr>
        <?php foreach ($rows as $r): ?>
        <tr class="<?= $r['crf'] === PROD_CRF ? 'prod' : '' ?>">
            <td>H.264</td><td><?= $r['crf'] ?></td><td><?= $fmtKb($r['bytes']) ?></td><td><?= number_format($r['ratio'], 2, ',', '.') ?>×</td>
            <td><?= number_format($r['saving'], 1, ',', '.') ?></td><td><?= $r['kbps'] ?></td>
            <td><?= $r['psnr'] === null ? '-' : number_format($r['psnr'], 2, ',', '.') ?></td><td><?= $r['ssim'] === null ? '-' : number_format($r['ssim'], 4, ',', '.') ?></td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <p><button class="btn ghost" type="button" data-csv="tbl-video" data-name="evaluasi-video.csv">Unduh CSV</button></p>
    <div class="charts">
        <?= svg_line_chart('PSNR vs CRF', $series('psnr'), 'CRF (makin besar makin kecil/berkualitas rendah)', 'PSNR (dB)') ?>
        <?= svg_line_chart('SSIM vs CRF', $series('ssim'), 'CRF', 'SSIM', null, 1.0) ?>
        <?= svg_line_chart('Ukuran vs CRF', ['H.264' => ['color' => '#0b6e8a', 'points' => array_map(fn($b) => round($b / 1024, 1), array_column($rows, 'bytes', 'crf'))]], 'CRF', 'Ukuran (KB)') ?>
    </div>
<?php endif; ?>

<script>
// Unduh tabel sebagai CSV (koma desimal diubah ke titik agar terbaca di spreadsheet)
document.querySelectorAll('[data-csv]').forEach(btn => btn.addEventListener('click', () => {
  const rows = [...document.getElementById(btn.dataset.csv).rows].map(r => [...r.cells].map(c => '"' + c.textContent.trim().replace(/×$/, '').replace(/\./g, '').replace(',', '.') + '"').join(','));
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.join('\n')], { type: 'text/csv;charset=utf-8' }));
  a.download = btn.dataset.name; a.click();
}));
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
