✨ Tentang Visura

Visura hadir sebagai panduan visual untuk menjelajahi sudut-sudut terbaik Jakarta—mulai dari Monas, Kota Tua, Bundaran HI, Ancol, Dufan, TMII, Ragunan, Blok M, Petak Enam, Galeri Nasional, Museum MACAN, hingga Pelabuhan Sunda Kelapa.

Tidak hanya menampilkan informasi destinasi, Visura mengajak wisatawan untuk ikut berkontribusi lewat galeri foto & video asli, ulasan, rating bintang, daftar favorit, serta sistem title/level kontributor.

🚀 Fitur Utama

Katalog Destinasi — Cari tempat wisata berdasarkan nama, kategori, atau wilayah, lengkap dengan filter urutan, halaman detail, dan daftar favorit.

Galeri Komunitas & Koleksi Pribadi — Jelajahi foto dan video dari pengunjung lain, filter per destinasi atau jenis media, serta kelola unggahan sendiri di menu Foto saya.

Rating Bintang & Ulasan — Beri nilai 1–5 bintang langsung saat mengunggah foto maupun video (opsional) tanpa menimpa ulasan lama yang sudah ditulis.

Level & Profil Wisatawan — Setiap akun memiliki foto profil, koleksi kunjungan, dan lencana title/level kontributor seperti Penjelajah Kota dan Pemburu Sudut.

Otomasi Media — Pemrosesan foto dan video otomatis di server agar tetap ringan, rapi, dan cepat dimuat.

Akun Aman & Pemulihan — Dilengkapi pembatasan percobaan login (throttling), kode pemulihan terenkripsi, permintaan reset admin, serta alur ganti kata sandi sementara.

Panel Admin & Moderasi — Kelola data tempat wisata, pengguna, laporan konten, serta tinjau performa dan keamanan aplikasi.

🛠️ Teknologi

Backend: PHP 8.1+ (PDO, GD, EXIF, OpenSSL)

Database: MySQL / MariaDB

Frontend: HTML5, CSS3, Vanilla JavaScript

Media: WebP & FFmpeg (H.264/AAC)

Deployment: Docker & Railway

⚡ Menjalankan Secara Lokal

Pastikan Laragon (PHP 8.1+ & MySQL) sudah terpasang.

Letakkan folder proyek di C:\laragon\www\visura\.

Buat database visura, lalu impor database.sql dan jalankan migration1.sql – migration7.sql secara berurutan.

Salin config.example.php menjadi config.php dan sesuaikan pengaturan database lokalmu.

Akses aplikasi di browser melalui http://localhost/visura.

☁️ Deploy ke Railway

Proyek ini sudah dilengkapi Dockerfile dan config.example.php yang mendukung environment variables (MYSQLHOST, MYSQLPORT, MYSQLDATABASE, MYSQLUSER, MYSQLPASSWORD, BASE_URL, dan APP_KEY), sehingga siap langsung dihubungkan dari GitHub ke Railway.
