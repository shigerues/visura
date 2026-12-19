Tentang VisuraVisura adalah aplikasi web berbasis PHP & MySQL untuk mendokumentasikan dan mengeksplorasi tempat wisata di Jakarta—mulai dari Monas, Kota Tua, Bundaran HI, Ancol, Dufan, TMII, Ragunan, Blok M, Petak Enam / Chinatown, Galeri Nasional, Museum MACAN, National Museum of Indonesia, Jakarta Aquarium & Safari, Pasar Santa, hingga Pelabuhan Sunda Kelapa.Bukan sekadar katalog statis, Visura menggabungkan pengalaman komunitas (galeri foto & video, ulasan, rating bintang, favorit, dan sistem title/level kontributor) dengan mesin pemrosesan media & evaluasi performa di sisi server.Fitur UnggulanModulDeskripsiKatalog DestinasiPencarian, filter kategori & wilayah, pengurutan (nama, rating, termurah, termahal, terbaru), halaman detail (detail.php), daftar favorit (favorite.php), serta endpoint JSON (api/destinations.php).Galeri Pengunjung & Koleksi PribadiFilter per destinasi dan jenis media (Foto/Video), mode Foto saya (?mine=1), paginasi, foto profil & lencana level wisatawan (seperti Penjelajah Kota, Pemburu Sudut), serta modal konfirmasi hapus kustom.Rating Bintang TerintegrasiPemilih rating bintang 1 sampai 5 (opsional, lengkap dengan tombol Reset) di form unggah foto & video pada gallery.php. Rating tersinkron ke tabel reviews tanpa menimpa komentar ulasan lama dan langsung tampil sebagai lencana bintang pada kartu galeri.Otomasi Foto & VideoKompresi foto WebP, resize bikubik, watermark VISURA, perbaikan kecerahan/kontras otomatis (auto-enhance), opsi kontras lokal CLAHE, ekstraksi metadata EXIF (tanggal ambil & GPS), serta kompresi video H.264/AAC + poster WebP via FFmpeg.Sistem Akun & PemulihanRegistrasi, login dengan pembatasan percobaan (throttling), kode pemulihan sekali pakai terenkripsi AES-256-GCM, permintaan bantuan/reset admin, dan alur wajib ganti kata sandi sementara (change_password.php).Panel Admin, Moderasi & EvaluasiKelola destinasi, pengguna, laporan konten, dan permintaan reset. Dilengkapi mode moderasi galeri serta halaman evaluasi sistem: kompresi, performa, dan uji keamanan.Alur Pengolahan MediaUnggah Foto (upload.php)[File JPG / PNG / WebP (maks. 5 MB)]
        |
        v
Validasi MIME + Magic Bytes + Cek Duplikat (SHA-256)
        |
        v
Baca EXIF (orientasi, tanggal ambil, koordinat GPS khusus JPG)
        |
        v
Auto-Enhance (kecerahan & kontras) + Opsi CLAHE
        |
        v
Resize (full 1280px + thumbnail 480px) + Watermark "VISURA"
        |
        v
Simpan WebP (uploads/media & uploads/thumb) + Simpan metadata & rating (opsional)
Unggah Video (upload_video.php)[File MP4 / MOV / WebM (maks. 100 MB, durasi maks. 3 menit)]
        |
        v
Validasi MIME + Magic Bytes + Probe FFprobe + Cek Duplikat (SHA-256)
        |
        v
Kompresi H.264 + AAC (faststart, maks. lebar 1280px) via FFmpeg
        |
        v
Ekstrak Frame Poster -> WebP 480px (uploads/thumb)
        |
        v
Simpan metadata video (uploads/video) + Simpan rating (opsional)
Teknologi yang DigunakanBackend: PHP 8.1+ (PDO, GD Extension, EXIF, Fileinfo, OpenSSL)Database: MySQL / MariaDBFrontend: HTML5, CSS3 modular (style.css, gallery.css, profile.css, title.css), Vanilla JavaScript (app.js)Pemrosesan Video: FFmpeg & FFprobeServer Lokal: Laragon (C:\laragon\www\visura)Struktur Proyekvisura/
|-- admin/                      # Panel admin, moderasi, & evaluasi sistem
|   |-- index.php               # Kelola tempat wisata
|   |-- edit.php                # Tambah / ubah destinasi
|   |-- reports.php             # Moderasi laporan media
|   |-- requests.php            # Permintaan bantuan & reset sandi
|   |-- users.php               # Kelola pengguna
|   |-- evaluasi.php            # Ringkasan evaluasi
|   |-- evaluasi_kompresi.php   # Evaluasi rasio kompresi media
|   |-- performa.php            # Uji & pemantauan performa
|   `-- uji_keamanan.php        # Pemeriksaan keamanan aplikasi
|-- api/
|   `-- destinations.php        # API JSON daftar tempat wisata
|-- assets/
|   |-- css/                    # style.css, gallery.css, profile.css, title.css
|   |-- img/                    # Logo & aset foto destinasi Jakarta
|   `-- js/app.js               # Interaksi sisi klien
|-- includes/
|   |-- functions.php           # Fungsi inti (auth, CSRF, query, media, form)
|   |-- enhance.php             # Auto-enhance & pengolahan citra
|   |-- avatar.php              # Foto profil & helper avatar
|   |-- metrics.php             # Perhitungan metrik & evaluasi
|   |-- admin_favorites.php     # Helper favorit admin
|   |-- destination_form.php    # Komponen form destinasi
|   |-- header.php & footer.php # Template tata letak utama
|   `-- app_key.php             # Kunci enkripsi kode pemulihan (JANGAN DIHAPUS)
|-- uploads/                    # Direktori media unggahan (dilindungi .htaccess)
|   |-- avatar/
|   |-- media/
|   |-- mid/
|   |-- thumb/
|   `-- video/
|-- index.php & welcome.php     # Halaman katalog & beranda sambutan
|-- detail.php                  # Detail destinasi, media, & ulasan
|-- gallery.php                 # Galeri pengunjung, rating bintang, & form unggah
|-- upload.php                  # Handler unggah foto + rating opsional
|-- upload_video.php            # Handler unggah video + rating opsional
|-- review.php                  # Simpan/perbarui ulasan & rating
|-- favorite.php                # Toggle favorit destinasi
|-- delete_photo.php            # Hapus media milik sendiri / moderasi admin
|-- set_cover.php               # Atur foto sampul destinasi
|-- report.php                  # Laporkan media tidak pantas
|-- login.php / register.php    # Autentikasi & pendaftaran pengguna
|-- logout.php                  # Akhiri sesi
|-- profile.php                 # Profil, avatar, title/level, & kode pemulihan
|-- forgot_password.php         # Atur ulang sandi via kode pemulihan
|-- recovery_code.php           # Pengelolaan kode pemulihan
|-- request_reset.php           # Ajukan reset sandi ke admin
|-- change_password.php         # Wajib ganti kata sandi sementara
|-- help_request.php            # Kirim permintaan bantuan
|-- buat_admin.php              # Skrip bantu pembuatan akun admin
|-- backfill_mid.php            # Skrip bantu pembuatan ukuran gambar menengah
|-- config.php                  # Konfigurasi database, BASE_URL, & FFmpeg
|-- database.sql                # Skema database utama
|-- migration1.sql..7.sql       # File migrasi tambahan
|-- panduan_setup_database_visura.md
|-- 404.php & .htaccess
`-- README.md
Instalasi di Laragon1. PrasyaratLaragon dengan PHP 8.1+ dan MySQL/MariaDBEkstensi PHP aktif: pdo_mysql, gd (dukungan WebP), exif, fileinfo, openssl, mbstringFFmpeg & FFprobe (opsional namun wajib jika ingin mengaktifkan unggah video), misalnya di C:\ffmpeg\bin\2. Penempatan FolderLetakkan seluruh isi proyek tepat di:C:\laragon\www\visura\
Pastikan URL aksesnya adalah http://localhost/visura/ (bukan bersarang di visura/visura/).3. Impor Database & MigrasiBuka phpMyAdmin (atau HeidiSQL dari Laragon), buat database visura.Impor database.sql.Jalankan file migration1.sql sampai migration7.sql secara berurutan jika ada kolom/tabel baru yang belum tersedia (lihat juga panduan_setup_database_visura.md).Pastikan kolom must_change_password sudah tersedia di tabel users untuk mendukung alur ganti kata sandi sementara.4. Konfigurasi config.php & php.iniSesuaikan kredensial database dan BASE_URL di config.php.Pastikan FFMPEG_PATH dan FFPROBE_PATH mengarah ke lokasi instalasi FFmpeg (jika tidak ada di PATH Windows).Untuk mendukung unggah video sampai 100 MB, naikkan batas berikut di php.ini Laragon lalu restart Apache/Nginx:upload_max_filesize = 120M
post_max_size = 128M
max_execution_time = 600
5. Buat Akun Admin (Opsional)Jalankan http://localhost/visura/buat_admin.php sesuai petunjuk di dalamnya, lalu hapus atau amankan file tersebut setelah akun admin selesai dibuat.6. Akses AplikasiBeranda / Katalog: http://localhost/visura/Galeri Pengunjung: http://localhost/visura/gallery.phpPanel Admin: http://localhost/visura/admin/KeamananLapisanImplementasiCSRF ProtectionToken unik per sesi melalui csrf_field() & csrf_check() pada seluruh form aksi POST.Autentikasi & PasswordPassword di-hash menggunakan PASSWORD_BCRYPT; regenerasi ID sesi saat ganti kata sandi; proteksi brute-force berbasis username + IP (login_attempts).Kode PemulihanDisimpan dalam bentuk hash (untuk verifikasi) dan versi terenkripsi AES-256-GCM (untuk ditampilkan di profil).Validasi UnggahanPemeriksaan MIME via finfo + magic bytes, deteksi duplikat SHA-256, nama file acak (random_bytes), serta pembatasan eksekusi skrip lewat uploads/.htaccess.Query DatabaseSeluruh input pengguna menggunakan prepared statements PDO.XSS PreventionSemua output dinamis disaring melalui helper e() (htmlspecialchars).Pembaruan TerbaruPerbaikan change_password.php: Menambahkan definisi pengaman must_change_password() dengan try/catch serta validasi input agar tidak lagi memicu Fatal Error apabila fungsi belum dimuat dari includes/functions.php atau kolom migrasi belum dijalankan.Pemulihan Rating Bintang pada gallery.php:Menampilkan lencana rating bintang pengunggah (MAX(r.rating)) pada kartu galeri dengan fallback query aman.Menyisipkan pemilih bintang 1 sampai 5 (opsional + tombol Reset) pada form unggah foto & video di area #unggah tanpa membuat duplikat jika render_rating_picker() sudah tersedia di includes/functions.php.Mempertahankan penuh fitur aktif (avatar_preload, user_titles, render_title_badge, dan filter role).Mengganti dialog confirm() bawaan browser dengan modal konfirmasi hapus kustom.Sinkronisasi Rating pada upload.php & upload_video.php: Menyimpan rating bintang opsional ke tabel reviews menggunakan ON DUPLICATE KEY UPDATE tanpa menimpa komentar ulasan lama yang sudah terisi, serta membersihkan file fisik secara otomatis jika penyimpanan database gagal.Catatan PemeliharaanAwas Folder Duplikat (visura/visura/): Pastikan semua pengeditan dan pembaruan hanya dilakukan pada folder aktif C:\laragon\www\visura\, bukan pada subfolder duplikat C:\laragon\www\visura\visura\ yang masih berisi versi lama. Sebaiknya pindahkan atau hapus folder duplikat tersebut setelah dibackup.Lindungi includes/app_key.php: Jangan menghapus atau mengganti app_key.php (atau APP_KEY di config.php) setelah aplikasi dipakai, karena kode pemulihan lama tidak akan dapat didekripsi tanpa kunci yang sama.Alat Bantu Sementara: Jika sebelumnya sempat menambahkan fix_must_change_password.php, patch_must_change_password.php, atau buat_admin.php, hapus file-file tersebut dari folder publik setelah selesai digunakan.Pembaruan Password Sementara: Jika setelah mengganti kata sandi di change_password.php masih diarahkan kembali ke halaman yang sama, pastikan kolom must_change_password sudah ada di tabel users dan sinkronkan nilai sesi bila login menyimpannya.Lisensi & PengembanganDikembangkan untuk proyek Visura (Dokumentasi & Galeri Wisata Jakarta). Silakan sesuaikan nama pengembang, tautan repositori, dan pilihan lisensi (misalnya MIT License) sebelum dipublikasikan secara terbuka.