<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/metrics.php';
require_admin();

// Halaman yang diukur: beranda, galeri, dan 3 halaman detail dengan media terbanyak
$targets = [['label' => 'Beranda (katalog)', 'url' => BASE_URL . '/'], ['label' => 'Galeri pengunjung', 'url' => BASE_URL . '/gallery.php']];
foreach ($pdo->query('SELECT d.slug, d.name, COUNT(m.id) AS n FROM destinations d LEFT JOIN media m ON m.destination_id = d.id GROUP BY d.id, d.slug, d.name ORDER BY n DESC, d.name LIMIT 3') as $d) {
    $targets[] = ['label' => 'Detail: ' . $d['name'] . ' (' . $d['n'] . ' media)', 'url' => BASE_URL . '/detail.php?slug=' . urlencode($d['slug'])];
}

// Efektivitas optimasi media dari data yang sudah tersimpan (ukuran asli vs sesudah diolah)
$per = []; $vid = ['n' => 0, 'orig' => 0, 'opt' => 0];
foreach ($pdo->query('SELECT d.name, m.kind, m.original_size, m.file_size, m.thumb_path FROM media m JOIN destinations d ON d.id = m.destination_id ORDER BY d.name') as $m) {
    if ($m['kind'] === 'video') { $vid['n']++; $vid['orig'] += (int)$m['original_size']; $vid['opt'] += (int)$m['file_size']; continue; }
    $k = $m['name'];
    $per[$k] ??= ['n' => 0, 'orig' => 0, 'full' => 0, 'thumb' => 0];
    $per[$k]['n']++; $per[$k]['orig'] += (int)$m['original_size']; $per[$k]['full'] += (int)$m['file_size'];
    $per[$k]['thumb'] += (int)@filesize(UPLOAD_DIR . '/' . $m['thumb_path']);
}
$tot = ['n' => 0, 'orig' => 0, 'full' => 0, 'thumb' => 0];
foreach ($per as $r) foreach ($tot as $k => $_) $tot[$k] += $r[$k];
$kb = fn(int $b) => number_format($b / 1024, 1, ',', '.');
$pct = fn(int $a, int $b) => $a > 0 ? number_format((1 - $b / $a) * 100, 1, ',', '.') . '%' : '-';

$pageTitle = 'Ukuran & Waktu Muat';
include __DIR__ . '/../includes/header.php';
?>
<h1>Kelola</h1>
<?php admin_tabs($pdo, 'eval'); eval_subnav('performa'); ?>
<style>
.eval-table{width:100%;border-collapse:collapse;background:#fff;font-size:.9rem}
.eval-table th,.eval-table td{border:1px solid var(--line);padding:.4rem .6rem;text-align:right;white-space:nowrap}
.eval-table th:first-child,.eval-table td:first-child{text-align:left;white-space:normal}
.eval-table tr.total td{background:#eef6f9;font-weight:700}
.note{background:#eef6f9;border-left:4px solid var(--accent);padding:.7rem 1rem;border-radius:8px;margin:1rem 0;font-size:.93rem}
#run-status{margin-left:.8rem;color:var(--muted)}
</style>

<h2 class="sec-title">1. Waktu muat &amp; ukuran halaman (diukur di browser ini)</h2>
<div class="note">
    <strong>Cara ukur yang disarankan untuk laporan (jaringan seluler):</strong> tekan <kbd>F12</kbd> → tab <em>Network</em> → centang <em>Disable cache</em> → pilih throttling <em>Slow 4G</em> → jalankan pengukuran di bawah.
    Pengaturan itu berlaku juga untuk halaman yang diukur. Tanpa throttling, hasil mewakili jaringan lokal (sangat cepat).
</div>
<p><button class="btn" id="run" type="button">Mulai pengukuran (3× per halaman)</button><span id="run-status"></span></p>
<div style="overflow-x:auto"><table class="eval-table" id="tbl-perf">
    <tr><th>Halaman</th><th>Permintaan</th><th>Muatan total (KB)</th><th>Gambar (KB)</th><th>CSS+JS (KB)</th><th>Video (KB)</th><th>Gambar di HTML</th><th>Gambar dimuat awal</th><th>TTFB (ms)</th><th>DOMContentLoaded (ms)</th><th>Load, median (ms)</th><th>Load, run 1 (ms)</th><th>LCP (ms)</th></tr>
</table></div>
<p><button class="btn ghost" type="button" id="csv">Unduh CSV</button></p>

<h2 class="sec-title">2. Efektivitas optimasi media (dari data tersimpan)</h2>
<p class="muted">Membandingkan foto asli yang diunggah dengan hasil olahan Visura. Halaman memuat <em>thumbnail</em> WebP 480 px, bukan foto asli, sehingga halaman jauh lebih ringan.</p>
<?php if (!$per): ?><p class="empty">Belum ada foto tersimpan.</p><?php else: ?>
<div style="overflow-x:auto"><table class="eval-table" id="tbl-opt">
    <tr><th>Tempat wisata</th><th>Foto</th><th>Ukuran asli (KB)</th><th>Setelah WebP 1280 px (KB)</th><th>Thumbnail yang dimuat halaman (KB)</th><th>Hemat vs asli (berkas penuh)</th><th>Hemat muatan halaman</th></tr>
    <?php foreach ($per as $name => $r): ?>
    <tr><td><?= e($name) ?></td><td><?= $r['n'] ?></td><td><?= $kb($r['orig']) ?></td><td><?= $kb($r['full']) ?></td><td><?= $kb($r['thumb']) ?></td><td><?= $pct($r['orig'], $r['full']) ?></td><td><?= $pct($r['orig'], $r['thumb']) ?></td></tr>
    <?php endforeach; ?>
    <tr class="total"><td>Total</td><td><?= $tot['n'] ?></td><td><?= $kb($tot['orig']) ?></td><td><?= $kb($tot['full']) ?></td><td><?= $kb($tot['thumb']) ?></td><td><?= $pct($tot['orig'], $tot['full']) ?></td><td><?= $pct($tot['orig'], $tot['thumb']) ?></td></tr>
</table></div>
<?php endif; ?>
<?php if ($vid['n']): ?>
<p class="muted" style="margin-top:1rem"><strong>Video:</strong> <?= $vid['n'] ?> berkas, asli <?= $kb($vid['orig']) ?> KB → setelah H.264 <?= $kb($vid['opt']) ?> KB (hemat <?= $pct($vid['orig'], $vid['opt']) ?>).</p>
<?php endif; ?>
<p><button class="btn ghost" type="button" id="csv2">Unduh CSV</button></p>

<script>
const TARGETS = <?= json_encode($targets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
const RUNS = 3;
const sleep = ms => new Promise(r => setTimeout(r, ms));
const med = a => { const s = [...a].sort((x, y) => x - y); return s.length ? s[Math.floor(s.length / 2)] : null; };
const kb = b => (b / 1024).toFixed(1);

// Muat halaman di iframe tersembunyi (satu origin) lalu baca Navigation/Resource Timing
function measure(url) {
  return new Promise(resolve => {
    const f = document.createElement('iframe');
    f.style.cssText = 'position:absolute;left:0;top:0;width:1280px;height:800px;opacity:0;pointer-events:none;border:0';
    f.onload = async () => {
      await sleep(1200);                                   // beri waktu gambar & elemen terbesar
      let out = null;
      try {
        const w = f.contentWindow, p = w.performance;
        const nav = p.getEntriesByType('navigation')[0];
        const res = p.getEntriesByType('resource');
        let lcp = null;
        try { new w.PerformanceObserver(l => { const e = l.getEntries(); lcp = e[e.length - 1].startTime; }).observe({ type: 'largest-contentful-paint', buffered: true }); } catch (e) {}
        await sleep(250);
        const sum = a => a.reduce((s, r) => s + (r.encodedBodySize || 0), 0);
        const imgs = res.filter(r => r.initiatorType === 'img' || /\.(webp|jpe?g|png|gif|avif)(\?|$)/i.test(r.name));
        const vids = res.filter(r => /\.(mp4|webm|mov)(\?|$)/i.test(r.name));
        const code = res.filter(r => r.initiatorType === 'link' || r.initiatorType === 'script');
        out = { req: res.length + 1, total: nav.encodedBodySize + sum(res), img: sum(imgs), code: sum(code), vid: sum(vids),
                imgAll: f.contentDocument.images.length, imgLoaded: imgs.length,
                ttfb: nav.responseStart - nav.requestStart, dcl: nav.domContentLoadedEventEnd, load: nav.loadEventEnd, lcp };
      } catch (e) { /* halaman tidak bisa dibaca (mis. diarahkan keluar) */ }
      f.remove(); resolve(out);
    };
    f.src = url + (url.includes('?') ? '&' : '?') + '_t=' + Date.now();
    document.body.appendChild(f);
  });
}

const tbl = document.getElementById('tbl-perf'), status = document.getElementById('run-status');
document.getElementById('run').addEventListener('click', async ev => {
  const btn = ev.target; btn.disabled = true;
  [...tbl.rows].slice(1).forEach(r => r.remove());
  for (let i = 0; i < TARGETS.length; i++) {
    const t = TARGETS[i], runs = [];
    for (let k = 0; k < RUNS; k++) {
      status.textContent = `Mengukur "${t.label}" (${k + 1}/${RUNS}) …`;
      const m = await measure(t.url); if (m) runs.push(m);
      await sleep(300);
    }
    const row = tbl.insertRow();
    if (!runs.length) { row.insertCell().textContent = t.label; const c = row.insertCell(); c.colSpan = 12; c.textContent = 'Tidak bisa diukur'; continue; }
    const f = runs[0];
    const cells = [t.label, f.req, kb(f.total), kb(f.img), kb(f.code), kb(f.vid), f.imgAll, f.imgLoaded,
                   Math.round(med(runs.map(r => r.ttfb))), Math.round(med(runs.map(r => r.dcl))), Math.round(med(runs.map(r => r.load))),
                   Math.round(f.load), f.lcp == null ? '-' : Math.round(med(runs.map(r => r.lcp).filter(v => v != null)))];
    cells.forEach(v => row.insertCell().textContent = v);
  }
  status.textContent = 'Selesai.'; btn.disabled = false;
});

// idFormat = true untuk tabel yang dirender server (titik ribuan, koma desimal)
function toCsv(id, name, idFormat) {
  const clean = t => { t = t.trim(); return idFormat ? t.replace(/\./g, '').replace(',', '.') : t; };
  const rows = [...document.getElementById(id).rows].map(r => [...r.cells].map(c => '"' + clean(c.textContent) + '"').join(','));
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.join('\n')], { type: 'text/csv;charset=utf-8' }));
  a.download = name; a.click();
}
document.getElementById('csv').addEventListener('click', () => toCsv('tbl-perf', 'performa-halaman.csv', false));
document.getElementById('csv2')?.addEventListener('click', () => document.getElementById('tbl-opt') && toCsv('tbl-opt', 'optimasi-media.csv', true));
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
