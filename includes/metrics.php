<?php
// =====================================================================
//  Visura — evaluasi kompresi: rasio kompresi, PSNR, dan SSIM
//  (foto: JPEG baseline vs WebP; video: H.264 pada beberapa nilai CRF)
// =====================================================================

const EVAL_QUALITIES = [20, 30, 40, 50, 60, 70, 80, 90, 95];
const EVAL_CRFS      = [18, 23, 28, 32, 36];
const PROD_WEBP_Q    = 80;   // pengaturan yang dipakai save_image()
const PROD_CRF       = 28;   // pengaturan yang dipakai save_video()

// Sub-menu halaman evaluasi
function eval_subnav(string $active): void {
    $items = ['hub' => ['/admin/evaluasi.php', 'Ringkasan'], 'kompresi' => ['/admin/evaluasi_kompresi.php', 'Kompresi (PSNR/SSIM)'],
              'performa' => ['/admin/performa.php', 'Ukuran & waktu muat'], 'keamanan' => ['/admin/uji_keamanan.php', 'Uji keamanan']];
    echo '<div class="tabs sub">';
    foreach ($items as $k => [$url, $label]) {
        echo '<a href="' . BASE_URL . $url . '" class="' . ($k === $active ? 'on' : '') . '">' . htmlspecialchars($label) . '</a>';
    }
    echo '</div>';
}

// ---------- PSNR & SSIM untuk dua gambar berukuran sama ----------
// PSNR dihitung dari MSE rata-rata kanal R, G, B. SSIM dihitung pada luminans
// dengan jendela 8×8 yang digeser 4 piksel (rata-rata seluruh jendela).
function compare_images(GdImage $ref, GdImage $dist): array {
    $w = imagesx($ref); $h = imagesy($ref);
    $a = []; $b = []; $se = 0.0;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $p = imagecolorat($ref, $x, $y); $q = imagecolorat($dist, $x, $y);
            $r1 = ($p >> 16) & 255; $g1 = ($p >> 8) & 255; $b1 = $p & 255;
            $r2 = ($q >> 16) & 255; $g2 = ($q >> 8) & 255; $b2 = $q & 255;
            $se += ($r1 - $r2) ** 2 + ($g1 - $g2) ** 2 + ($b1 - $b2) ** 2;
            $a[] = 0.299 * $r1 + 0.587 * $g1 + 0.114 * $b1;
            $b[] = 0.299 * $r2 + 0.587 * $g2 + 0.114 * $b2;
        }
    }
    $mse = $se / ($w * $h * 3);
    $psnr = $mse <= 0.0 ? 99.0 : 10 * log10(65025 / $mse);
    return ['psnr' => round(min($psnr, 99.0), 2), 'ssim' => round(ssim_luma($a, $b, $w, $h), 4)];
}

function ssim_luma(array $a, array $b, int $w, int $h, int $win = 8, int $step = 4): float {
    $c1 = (0.01 * 255) ** 2; $c2 = (0.03 * 255) ** 2;
    $n = $win * $win; $sum = 0.0; $cnt = 0;
    for ($y = 0; $y + $win <= $h; $y += $step) {
        for ($x = 0; $x + $win <= $w; $x += $step) {
            $sa = $sb = $saa = $sbb = $sab = 0.0;
            for ($j = 0; $j < $win; $j++) {
                $o = ($y + $j) * $w + $x;
                for ($i = 0; $i < $win; $i++) {
                    $p = $a[$o + $i]; $q = $b[$o + $i];
                    $sa += $p; $sb += $q; $saa += $p * $p; $sbb += $q * $q; $sab += $p * $q;
                }
            }
            $ma = $sa / $n; $mb = $sb / $n;
            $va = $saa / $n - $ma * $ma; $vb = $sbb / $n - $mb * $mb; $cov = $sab / $n - $ma * $mb;
            $sum += ((2 * $ma * $mb + $c1) * (2 * $cov + $c2)) / (($ma * $ma + $mb * $mb + $c1) * ($va + $vb + $c2));
            $cnt++;
        }
    }
    return $cnt ? $sum / $cnt : 1.0;
}

// Perkecil dengan interpolasi bikubik; kalau build GD tidak mendukungnya, pakai bilinear
function eval_scale(GdImage $im, int $w): GdImage {
    $s = @imagescale($im, $w, -1, IMG_BICUBIC);
    if (!$s) $s = imagescale($im, $w, -1, IMG_BILINEAR_FIXED);
    return $s;
}

// ---------- Foto: JPEG baseline vs WebP pada berbagai kualitas ----------
// Ukuran berkas dihitung pada gambar penuh (maks. 1280 px, sama seperti produksi);
// PSNR/SSIM dihitung pada potongan tengah maks. 640×480 agar prosesnya cepat.
function evaluate_image(string $path, array $qualities = EVAL_QUALITIES): array {
    $raw = (string)file_get_contents($path);
    $img = @imagecreatefromstring($raw);
    if (!$img) throw new RuntimeException('Gambar tidak bisa dibaca. Pakai JPG, PNG, atau WebP.');
    $origBytes = strlen($raw);
    $ref = eval_scale($img, min(1280, imagesx($img)));
    imagepalettetotruecolor($ref);
    $W = imagesx($ref); $H = imagesy($ref);
    $crop = ['x' => (int)(($W - min(640, $W)) / 2), 'y' => (int)(($H - min(480, $H)) / 2), 'width' => min(640, $W), 'height' => min(480, $H)];
    $refCrop = imagecrop($ref, $crop);
    imageinterlace($ref, false);   // JPEG baseline (bukan progresif)

    $rows = [];
    foreach (['jpeg', 'webp'] as $fmt) {
        foreach ($qualities as $q) {
            ob_start();
            if ($fmt === 'jpeg') imagejpeg($ref, null, $q); else imagewebp($ref, null, $q);
            $bin = (string)ob_get_clean();
            $dec = imagecreatefromstring($bin);
            $m = compare_images($refCrop, imagecrop($dec, $crop));
            $bytes = strlen($bin);
            $rows[] = ['format' => $fmt, 'quality' => $q, 'bytes' => $bytes,
                       'ratio' => round($origBytes / $bytes, 2), 'saving' => round((1 - $bytes / $origBytes) * 100, 1),
                       'bpp' => round($bytes * 8 / ($W * $H), 3), 'psnr' => $m['psnr'], 'ssim' => $m['ssim']];
        }
    }
    return ['original_bytes' => $origBytes, 'width' => $W, 'height' => $H, 'rows' => $rows];
}

// Pilihan kualitas terkecil per format yang masih memenuhi ambang SSIM
function eval_pick(array $rows, string $fmt, float $minSsim): ?array {
    $best = null;
    foreach ($rows as $r) {
        if ($r['format'] === $fmt && $r['ssim'] >= $minSsim && ($best === null || $r['bytes'] < $best['bytes'])) $best = $r;
    }
    return $best;
}

// ---------- Video: H.264 pada beberapa nilai CRF ----------
function parse_psnr_ssim(string $log): array {
    $psnr = null; $ssim = null;
    if (preg_match('/PSNR[^\n]*average:([0-9.]+|inf)/', $log, $m)) $psnr = $m[1] === 'inf' ? 99.0 : (float)$m[1];
    if (preg_match('/SSIM[^\n]*All:([0-9.]+)/', $log, $m)) $ssim = (float)$m[1];
    return ['psnr' => $psnr, 'ssim' => $ssim];
}

function evaluate_video(string $src, array $crfs = EVAL_CRFS): array {
    $info = probe_video($src);
    if (!$info) throw new RuntimeException('Video tidak bisa dibaca.');
    if ($info['duration'] > 20) throw new RuntimeException('Pakai klip maksimal 20 detik agar pengujian cepat.');
    $ff = escapeshellarg(bin_path(FFMPEG_PATH));
    $scale = "scale='min(960,iw)':-2,format=yuv420p";
    $origBytes = filesize($src);
    $rows = [];
    foreach ($crfs as $crf) {
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vsr_eval_' . bin2hex(random_bytes(5)) . '.mp4';
        [$rc] = run_cmd("$ff -y -v error -i " . escapeshellarg($src) . ' -an -vf ' . escapeshellarg($scale)
                      . " -c:v libx264 -preset fast -crf " . (int)$crf . ' -movflags +faststart ' . escapeshellarg($out));
        if ($rc !== 0 || !is_file($out)) { @unlink($out); throw new RuntimeException('Kompresi uji gagal pada CRF ' . $crf . '.'); }
        $bytes = filesize($out);

        $ref = "[1:v]$scale" . '[r];[0:v]format=yuv420p[d];';
        [, $logP] = run_cmd("$ff -hide_banner -nostats -i " . escapeshellarg($out) . ' -i ' . escapeshellarg($src)
                          . ' -lavfi ' . escapeshellarg($ref . '[d][r]psnr') . ' -f null -');
        [, $logS] = run_cmd("$ff -hide_banner -nostats -i " . escapeshellarg($out) . ' -i ' . escapeshellarg($src)
                          . ' -lavfi ' . escapeshellarg($ref . '[d][r]ssim') . ' -f null -');
        @unlink($out);
        $m = array_merge(parse_psnr_ssim($logP), array_filter(parse_psnr_ssim($logS), fn($v) => $v !== null));
        $rows[] = ['crf' => $crf, 'bytes' => $bytes, 'ratio' => round($origBytes / $bytes, 2),
                   'saving' => round((1 - $bytes / $origBytes) * 100, 1),
                   'kbps' => (int)round($bytes * 8 / max(0.1, $info['duration']) / 1000),
                   'psnr' => $m['psnr'], 'ssim' => $m['ssim']];
    }
    return ['original_bytes' => $origBytes, 'duration' => $info['duration'], 'width' => $info['w'], 'height' => $info['h'], 'rows' => $rows];
}

// ---------- Grafik garis SVG sederhana (tanpa pustaka luar) ----------
// $series: [nama => ['color' => '#hex', 'points' => [x => y, ...]]]
function svg_line_chart(string $title, array $series, string $xLabel, string $yLabel, ?float $yMin = null, ?float $yMax = null): string {
    $W = 460; $H = 270; $L = 52; $R = 14; $T = 34; $B = 46;
    $xs = []; $ys = [];
    foreach ($series as $s) foreach ($s['points'] as $x => $y) { if ($y !== null) { $xs[] = $x; $ys[] = $y; } }
    if (!$xs) return '';
    $x0 = min($xs); $x1 = max($xs);
    $y0 = $yMin ?? min($ys); $y1 = $yMax ?? max($ys);
    if ($y1 <= $y0) $y1 = $y0 + 1;
    $pad = ($y1 - $y0) * 0.06; if ($yMin === null) $y0 -= $pad; if ($yMax === null) $y1 += $pad;
    $px = fn($x) => $L + ($x1 == $x0 ? 0 : ($x - $x0) / ($x1 - $x0)) * ($W - $L - $R);
    $py = fn($y) => $T + (1 - ($y - $y0) / ($y1 - $y0)) * ($H - $T - $B);
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . htmlspecialchars($title) . '" style="width:100%;height:auto;background:#fff;border:1px solid #dde4ea;border-radius:10px">';
    $svg .= '<text x="' . $W / 2 . '" y="20" text-anchor="middle" font-size="13" font-weight="700" fill="#16212b">' . htmlspecialchars($title) . '</text>';
    for ($i = 0; $i <= 4; $i++) {
        $v = $y0 + ($y1 - $y0) * $i / 4; $y = $py($v);
        $svg .= '<line x1="' . $L . '" y1="' . round($y, 1) . '" x2="' . ($W - $R) . '" y2="' . round($y, 1) . '" stroke="#e8edf1"/>';
        $svg .= '<text x="' . ($L - 6) . '" y="' . round($y + 4, 1) . '" text-anchor="end" font-size="10" fill="#5f6f7c">' . rtrim(rtrim(number_format($v, abs($y1 - $y0) < 2 ? 3 : 1, '.', ''), '0'), '.') . '</text>';
    }
    foreach (array_unique($xs) as $x) {
        $svg .= '<text x="' . round($px($x), 1) . '" y="' . ($H - $B + 16) . '" text-anchor="middle" font-size="10" fill="#5f6f7c">' . $x . '</text>';
    }
    $svg .= '<text x="' . ($L + ($W - $L - $R) / 2) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="11" fill="#5f6f7c">' . htmlspecialchars($xLabel) . '</text>';
    $svg .= '<text transform="translate(12 ' . ($T + ($H - $T - $B) / 2) . ') rotate(-90)" text-anchor="middle" font-size="11" fill="#5f6f7c">' . htmlspecialchars($yLabel) . '</text>';
    $lx = $L + 6;
    foreach ($series as $name => $s) {
        $pts = [];
        foreach ($s['points'] as $x => $y) if ($y !== null) $pts[] = round($px($x), 1) . ',' . round($py($y), 1);
        $svg .= '<polyline fill="none" stroke="' . $s['color'] . '" stroke-width="2" points="' . implode(' ', $pts) . '"/>';
        foreach ($pts as $pt) { [$cx, $cy] = explode(',', $pt); $svg .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="3" fill="' . $s['color'] . '"/>'; }
        $svg .= '<rect x="' . $lx . '" y="' . ($T - 12) . '" width="10" height="10" fill="' . $s['color'] . '"/><text x="' . ($lx + 14) . '" y="' . ($T - 3) . '" font-size="10" fill="#16212b">' . htmlspecialchars($name) . '</text>';
        $lx += 80;
    }
    return $svg . '</svg>';
}
