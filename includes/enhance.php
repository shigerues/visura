<?php
// =====================================================================
//  Visura — perbaikan kecerahan & kontras otomatis, serta pembacaan
//  metadata (waktu & lokasi) dari EXIF foto dan tag video.
//  Dipakai oleh includes/functions.php (save_image & save_video).
// =====================================================================

// ---------- Utilitas umum ----------
function bin_path(string $p): string { return str_replace('/', DIRECTORY_SEPARATOR, $p); }

// ---------- Histogram luminans ----------
function lum_histogram(GdImage $im, int $maxW = 256): array {
    $s = imagescale($im, min($maxW, imagesx($im)), -1, IMG_BILINEAR_FIXED);
    if (!$s) $s = $im;
    $w = imagesx($s); $h = imagesy($s);
    $hist = array_fill(0, 256, 0);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($s, $x, $y);
            $l = (int)(0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255) + 0.5);
            $hist[$l > 255 ? 255 : $l]++;
        }
    }
    return $hist;
}

function hist_mean_std(array $h): array {
    $n = 0; $s = 0.0; $s2 = 0.0;
    foreach ($h as $v => $c) {
        if ($c <= 0) continue;
        $n += $c; $s += $v * $c; $s2 += $v * $v * $c;
    }
    if ($n === 0) return [0.0, 0.0];
    $m = $s / $n;
    return [$m, sqrt(max(0.0, $s2 / $n - $m * $m))];
}

function hist_percentile(array $h, float $p): int {
    $n = array_sum($h);
    if ($n <= 0) return 0;
    $target = $p * $n; $acc = 0;
    foreach ($h as $v => $c) { $acc += $c; if ($acc >= $target) return (int)$v; }
    return 255;
}

// ---------- Rencana koreksi (dipakai foto DAN video) ----------
// Dua langkah: (1) peregangan level hitam/putih agar kontras memenuhi rentang,
// (2) koreksi gamma agar rata-rata kecerahan mendekati target. Ada "dead-band":
// foto/video yang sudah baik tidak diubah sama sekali.
// $lo/$hi = rentang nominal luminans (foto 0–255, video 16–235).
function exposure_plan(array $h, int $lo = 0, int $hi = 255): array {
    $range = $hi - $lo;
    [$m0, $s0] = hist_mean_std($h);
    $plan = [
        'apply' => false, 'black' => $lo, 'white' => $hi, 'gamma' => 1.0, 'lo' => $lo, 'hi' => $hi,
        'brightness_before' => round($m0, 1), 'brightness_after' => round($m0, 1),
        'contrast_before'   => round($s0, 1), 'contrast_after'   => round($s0, 1),
    ];
    $N = array_sum($h);
    if ($N < 100) return $plan;

    // (1) level hitam & putih dari persentil 0,5% / 99,5%, dibatasi agar tidak berlebihan
    $p0 = hist_percentile($h, 0.005);
    $p1 = hist_percentile($h, 0.995);
    $black = $lo; $white = $hi;
    if ($p0 - $lo > 0.03 * $range) $black = min($p0, $lo + (int)(0.20 * $range));
    if ($hi - $p1 > 0.03 * $range) $white = max($p1, $hi - (int)(0.20 * $range));
    if ($white - $black < 0.5 * $range) { $black = $lo; $white = $hi; }

    // (2) gamma: bawa rata-rata kecerahan (setelah peregangan) ke target 0,46
    $span = max(1, $white - $black);
    $mu = 0.0;
    foreach ($h as $v => $c) {
        if ($c) $mu += $c * min(1.0, max(0.0, ($v - $black) / $span));
    }
    $mu /= $N;
    $gamma = 1.0;
    if ($mu > 0.02 && $mu < 0.98 && abs($mu - 0.46) > 0.07) {
        $g = log(0.46) / log($mu);
        $gamma = max(0.65, min(1.6, 1.0 + ($g - 1.0) * 0.75));   // 75% dari koreksi penuh: hasil tetap natural
    }
    $gamma = round($gamma, 3);

    $plan['black'] = $black; $plan['white'] = $white; $plan['gamma'] = $gamma;
    $plan['apply'] = ($black > $lo) || ($white < $hi) || abs($gamma - 1.0) > 0.005;
    if (!$plan['apply']) return $plan;

    // statistik sesudah koreksi (dihitung dari histogram yang dipetakan)
    $n = 0; $s = 0.0; $s2 = 0.0;
    foreach ($h as $v => $c) {
        if (!$c) continue;
        $o = $lo + $range * pow(min(1.0, max(0.0, ($v - $black) / $span)), $gamma);
        $n += $c; $s += $o * $c; $s2 += $o * $o * $c;
    }
    $m1 = $s / $n;
    $plan['brightness_after'] = round($m1, 1);
    $plan['contrast_after']   = round(sqrt(max(0.0, $s2 / $n - $m1 * $m1)), 1);
    return $plan;
}

function exposure_lut(array $p): array {
    $lut = [];
    $span = max(1, $p['white'] - $p['black']);
    $range = $p['hi'] - $p['lo'];
    for ($v = 0; $v < 256; $v++) {
        $lev = min(1.0, max(0.0, ($v - $p['black']) / $span));
        $o = (int)round($p['lo'] + $range * pow($lev, $p['gamma']));
        $lut[$v] = $o < 0 ? 0 : ($o > 255 ? 255 : $o);
    }
    return $lut;
}

// ---------- Foto: terapkan koreksi otomatis ----------
function auto_enhance(GdImage $im): array {
    $plan = exposure_plan(lum_histogram($im), 0, 255);
    if (!$plan['apply']) return $plan;
    $lut = exposure_lut($plan);
    $w = imagesx($im); $h = imagesy($im);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($im, $x, $y);
            imagesetpixel($im, $x, $y, ($c & 0x7F000000) | ($lut[($c >> 16) & 255] << 16) | ($lut[($c >> 8) & 255] << 8) | $lut[$c & 255]);
        }
    }
    return $plan;
}

// Kalimat ringkas untuk pesan sukses / tooltip
function enhance_note(array $p): string {
    if (empty($p['apply'])) return 'Pencahayaan sudah baik, tidak diubah.';
    return sprintf('Kecerahan & kontras diperbaiki otomatis (kecerahan %s → %s, kontras %s → %s).',
        number_format($p['brightness_before'], 0, ',', '.'), number_format($p['brightness_after'], 0, ',', '.'),
        number_format($p['contrast_before'], 0, ',', '.'),   number_format($p['contrast_after'], 0, ',', '.'));
}

// ---------- EXIF foto: lokasi (GPS) & waktu pengambilan ----------
function exif_rational($v): float {
    if (is_string($v) && str_contains($v, '/')) {
        [$a, $b] = explode('/', $v, 2);
        return (float)$b != 0.0 ? (float)$a / (float)$b : 0.0;
    }
    return (float)$v;
}

function exif_gps(array $ex): ?array {
    foreach (['GPSLatitude', 'GPSLongitude', 'GPSLatitudeRef', 'GPSLongitudeRef'] as $k) {
        if (empty($ex[$k])) return null;
    }
    $conv = function ($p, $ref) {
        if (!is_array($p)) return null;
        $v = exif_rational($p[0] ?? 0) + exif_rational($p[1] ?? 0) / 60 + exif_rational($p[2] ?? 0) / 3600;
        return in_array(strtoupper((string)$ref), ['S', 'W'], true) ? -$v : $v;
    };
    $lat = $conv($ex['GPSLatitude'], $ex['GPSLatitudeRef']);
    $lng = $conv($ex['GPSLongitude'], $ex['GPSLongitudeRef']);
    if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) return null;
    return [round($lat, 6), round($lng, 6)];
}

// Baca metadata dari berkas JPEG: ['taken_at' => 'Y-m-d H:i:s'|null, 'gps' => [lat,lng]|null, 'orientation' => int]
function exif_info(string $path): array {
    $info = ['taken_at' => null, 'gps' => null, 'orientation' => 1];
    if (!function_exists('exif_read_data')) return $info;
    $ex = @exif_read_data($path);
    if (!is_array($ex)) return $info;
    foreach (['DateTimeOriginal', 'DateTimeDigitized', 'DateTime'] as $k) {
        if (!empty($ex[$k])) {
            $dt = DateTime::createFromFormat('Y:m:d H:i:s', $ex[$k]);
            if ($dt) { $info['taken_at'] = $dt->format('Y-m-d H:i:s'); break; }
        }
    }
    $info['gps'] = exif_gps($ex);
    $info['orientation'] = (int)($ex['Orientation'] ?? 1);
    return $info;
}

// ---------- Video: metadata (ffprobe) ----------
function parse_iso6709(string $s): ?array {
    if (!preg_match('/^\s*([+-]\d{1,3}(?:\.\d+)?)([+-]\d{1,3}(?:\.\d+)?)/', $s, $m)) return null;
    $lat = (float)$m[1]; $lng = (float)$m[2];
    if (abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) return null;
    return [round($lat, 6), round($lng, 6)];
}

function video_metadata(string $path): array {
    $meta = ['taken_at' => null, 'gps' => null];
    [$rc, $out] = run_cmd(escapeshellarg(bin_path(FFPROBE_PATH)) . ' -v error -show_entries format_tags -of json ' . escapeshellarg($path));
    if ($rc !== 0) return $meta;
    $a = strpos($out, '{'); $b = strrpos($out, '}');
    if ($a === false || $b === false) return $meta;
    $j = json_decode(substr($out, $a, $b - $a + 1), true);
    $tags = array_change_key_case($j['format']['tags'] ?? [], CASE_LOWER);
    foreach (['creation_time', 'com.apple.quicktime.creationdate'] as $k) {
        if (empty($tags[$k])) continue;
        try {
            $dt = new DateTime((string)$tags[$k]);
            $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
            $meta['taken_at'] = $dt->format('Y-m-d H:i:s');
            break;
        } catch (Exception $e) { /* format tanggal tidak dikenal: lewati */ }
    }
    foreach ($tags as $k => $v) {
        if (str_contains($k, 'location') && is_string($v) && ($g = parse_iso6709($v))) { $meta['gps'] = $g; break; }
    }
    return $meta;
}

// ---------- Video: rencana koreksi dari sampel frame ----------
// Satu koreksi tetap untuk seluruh klip (bukan per frame) sehingga tidak berkedip.
// Luma dibaca dengan extractplanes (tanpa konversi rentang) agar angkanya sama persis dengan yang dilihat filter lutyuv.
function video_enhance_plan(string $path, array $src): array {
    $none = exposure_plan(array_fill(0, 256, 0), 16, 235);
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vsr_' . bin2hex(random_bytes(6)) . '.raw';
    $fps = ($src['duration'] ?? 0) < 5 ? 4 : 1;
    $cmd = escapeshellarg(bin_path(FFMPEG_PATH)) . ' -y -v error -i ' . escapeshellarg($path)
         . ' -an -sn -vf ' . escapeshellarg("fps=$fps,scale=160:90,format=yuv420p,extractplanes=y") . ' -pix_fmt gray -f rawvideo ' . escapeshellarg($tmp);
    [$rc] = run_cmd($cmd);
    $data = ($rc === 0 && is_file($tmp)) ? (string)file_get_contents($tmp) : '';
    @unlink($tmp);
    if (strlen($data) < 14400) return $none;
    $h = array_fill(0, 256, 0);
    foreach (count_chars($data, 1) as $b => $c) $h[$b] = $c;
    return exposure_plan($h, 16, 235);
}

// Filter FFmpeg (lutyuv) yang meniru rumus yang sama dengan foto, pada luma 16–235
function video_lut_filter(array $p): string {
    $span = max(1, $p['white'] - $p['black']);
    $range = $p['hi'] - $p['lo'];
    $g = number_format($p['gamma'], 3, '.', '');
    return "lutyuv=y='clip({$p['lo']}+{$range}*pow(clip((val-{$p['black']})/{$span},0,1),{$g}),{$p['lo']},{$p['hi']})'";
}
