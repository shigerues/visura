<?php

define('ALLOW_PENDING_PW_CHANGE', true);

require_once __DIR__ . '/includes/functions.php';

if (!function_exists('must_change_password')) {
         function must_change_password($pdo, ?int $userId = null): bool
    {
        if (!($pdo instanceof PDO)) {
            return false;
        }

        try {
            // Ambil ID pengguna yang sedang login jika argumen $userId tidak dikirim
            if ($userId === null) {
                $user = function_exists('current_user') ? current_user() : null;
                if (!is_array($user) || empty($user['id'])) {
                    return false;
                }
                $userId = (int)$user['id'];
            }

            $st = $pdo->prepare('SELECT must_change_password FROM users WHERE id = ? LIMIT 1');
            $st->execute([$userId]);
            $flag = $st->fetchColumn();

            return $flag !== false && (int)$flag === 1;
        } catch (Throwable $e) {
           
            error_log('Kesalahan must_change_password(): ' . $e->getMessage());
            return false;
        }
    }
}

// ----------------------------------------------------------------------------
// Validasi sesi login dan status wajib ganti kata sandi
// ----------------------------------------------------------------------------
require_login();

$user = current_user();
if (!is_array($user) || empty($user['id'])) {
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}
$id = (int)$user['id'];

// Jika pengguna tidak berstatus wajib ganti kata sandi, alihkan ke halaman Profil
if (!isset($pdo) || !must_change_password($pdo, $id)) {
    header('Location: ' . BASE_URL . '/profile.php');
    exit;
}

// ----------------------------------------------------------------------------
// Proses penyimpanan kata sandi baru (HTTP POST)
// ----------------------------------------------------------------------------
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // Pastikan input berupa string agar aman pada PHP 8+
    $new = is_string($_POST['new'] ?? null) ? $_POST['new'] : '';
    $confirm = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';

    try {
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $hash = (string)$st->fetchColumn();

        if (strlen($new) < 8) {
            $err = 'Kata sandi baru minimal 8 karakter.';
        } elseif ($new !== $confirm) {
            $err = 'Konfirmasi kata sandi tidak sama.';
        } elseif ($hash !== '' && password_verify($new, $hash)) {
            $err = 'Kata sandi baru tidak boleh sama dengan kata sandi sementara.';
        } else {
            // Simpan hash kata sandi baru dan matikan flag must_change_password
            $update = $pdo->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?');
            $update->execute([password_hash($new, PASSWORD_BCRYPT), $id]);

            // Regenerasi ID sesi untuk mencegah session fixation setelah ganti kata sandi
            session_regenerate_id(true);

            // Kode pemulihan baru, tampil sekali sebagai pop up di halaman Profil
            $_SESSION['popup_code'] = set_recovery_code($pdo, $id);
            flash_set('success', 'Kata sandi berhasil diganti. Simpan kode pemulihan barumu.');

            header('Location: ' . BASE_URL . '/profile.php');
            exit;
        }
    } catch (PDOException $e) {
        error_log('Kesalahan ganti kata sandi (user_id=' . $id . '): ' . $e->getMessage());
        $err = 'Gagal menyimpan kata sandi baru. Pastikan kolom must_change_password sudah tersedia pada tabel users.';
    }
}

$pageTitle = 'Buat kata sandi baru';
include __DIR__ . '/includes/header.php';
?>
<section class="auth">
    <div class="auth-side">
        <h2>Satu langkah lagi</h2>
        <p>Kamu masuk dengan kata sandi sementara dari admin. Buat kata sandi barumu sendiri supaya akunmu aman.</p>
        <ul class="auth-points">
            <li>Gunakan minimal 8 karakter</li>
            <li>Setelah ini kamu mendapat kode pemulihan baru</li>
            <li>Simpan kode itu di tempat yang aman</li>
        </ul>
    </div>
    <form class="auth-form" method="post">
        <h1>Buat kata sandi baru</h1>
        <p class="sub">Kata sandi sementara tidak berlaku lagi setelah ini.</p>
        <?php if ($err): ?><div class="alert error"><?= e($err) ?></div><?php endif; ?>
        <?= csrf_field() ?>
        <label>Kata sandi baru (min. 8 karakter) <input class="pw" type="password" name="new" required minlength="8" autocomplete="new-password" autofocus></label>
        <label>Ulangi kata sandi baru <input class="pw" type="password" name="confirm" required minlength="8" autocomplete="new-password"></label>
        <label class="check">
            <input type="checkbox" onchange="this.form.querySelectorAll('.pw').forEach(i => i.type = this.checked ? 'text' : 'password')">
            Tampilkan kata sandi
        </label>
        <button class="btn" type="submit">Simpan kata sandi baru</button>
        <p class="alt"><a href="<?= BASE_URL ?>/logout.php">Keluar</a></p>
    </form>
</section>
<?php include __DIR__ . '/includes/footer.php'; ?>