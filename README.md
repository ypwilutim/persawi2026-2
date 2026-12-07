# Persawi 2026 - Media Center

Aplikasi dokumentasi Photos & Video untuk Persawi 2026 (YPWI Luwu Timur).

## Stack

- Frontend statis: HTML + Tailwind CSS, di-deploy ke shared hosting (Apache/cPanel).
- Backend: Google Apps Script Web App + Google Spreadsheet + Google Drive.
- Penyimpanan file besar: Cloudflare R2 (upload langsung dari browser, backup ke server via rclone).

## Struktur

- `public.html` - galeri publik (tanpa login).
- `login.html` - halaman login.
- `register.html` - registrasi akun media (nama, asal sekolah, nomor telepon).
- `media.html` - panel upload dan daftar tugas untuk PJ Media tiap unit.
- `admin.html` - dashboard koordinator: kelola rundown, rekap file, tambah akun, pengaturan.
- `config.js` - URL API dan helper frontend.
- `code.gs` - backend Apps Script.
- `index.html` - redirect root ke `public.html` untuk shared hosting.
- `manifest.json`, `sw.js`, `icon.svg` - PWA (install, cache shell).
- `share.php` - halaman share dengan Open Graph/Twitter Card agar link menampilkan thumbnail.
- `og-cover.jpg` - gambar default saat item tidak punya thumbnail.
- `og-register.jpg` - thumbnail Open Graph untuk halaman registrasi media.

## Registrasi Media

Media dapat mendaftar melalui tautan `register.html` yang dikirim koordinator di grup resmi (tidak ditautkan dari halaman login publik). Pendaftaran mengisi nama, asal sekolah, nomor telepon, dan email opsional. Asal sekolah berupa dropdown yang diambil dari key `SEKOLAH` di sheet `Config` (format dipisah koma). Username dibuat dari nama depan + ID unik (contoh: `AKBAR_6`), password default `persawi2026`, dan password dapat diganti dari halaman `media.html`. Satu akun hanya untuk satu unit sekolah.

## Alur Tugas Media

1. Admin menambahkan rundown di `admin.html` (tanggal, jam, judul, kategori, lokasi, keterangan, unit yang ditugaskan).
2. Rundown menjadi tugas untuk semua unit, atau hanya unit yang dipilih bila `assigned_units` diisi.
3. Media membuka `media.html`, memilih tugas, lalu mengunggah dokumentasi. Beberapa file dapat dipilih sekaligus dan setiap file menampilkan progres persentase.
4. Upload dengan tugas terpilih otomatis menandai tugas selesai untuk unit tersebut (setelah status `published`).
5. Admin melihat persentase penyelesaian per tugas dan total; media melihat persentase tugas unitnya.

Sheet `Rundown` menyimpan daftar acara. Sheet `TaskProgress` menyimpan status per unit. Kolom `task_id` di sheet `Media` menghubungkan file dengan tugas.

## Fitur Fase 1–3

- **Galeri publik**: tampilan social media dengan Feed (post per album, carousel, like/comment/view), Reels (video R2 native + video Drive preview, autoplay, mute, snap scroll), Stories album terbaru, filter unit/kategori/search, tab per hari, lightbox, slideshow, unduh file/album, thumbnail Drive dengan fallback, dan share ke WhatsApp/Facebook/Instagram/TikTok/X/Telegram/email.
- **Media**: upload multi-file (Drive/R2), kompres video client-side (ffmpeg.wasm, default untuk video > 15 MB), loading upload dalam modal, edit metadata, hapus ke Trash, riwayat dengan pagination, ganti password, poster video otomatis.
- **Interaksi publik**: like, komentar, dan tracking views per album. Visitor anonim memakai ID di localStorage; like bersifat satu per album per visitor, views unik per album per visitor. Admin dapat menghapus komentar.
- **Admin**: edit rundown, penugasan unit, moderasi (approve/reject), Trash + restore + purge, edit/reset/nonaktifkan akun, ekspor CSV, cetak, statistik, log aktivitas, konfigurasi sistem.
- **Keamanan**: PBKDF2-HMAC-SHA256 + salt untuk password, lockout login, invalidasi token saat ganti/reset password, audit log.
- **Operasional**: `LockService` untuk semua aksi tulis, reminder email opsional, kuota per unit, PWA shell.

## Share & Preview Thumbnail

Tombol **Bagikan** di `public.html` membuka modal berisi WhatsApp (individual/group), WhatsApp Story, Facebook, Instagram, TikTok, X, Telegram, email, salin link, dan Web Share API. Link yang dibagikan berbentuk `share.php?album=...&file=...&title=...&img=...`; `share.php` mengeluarkan Open Graph/Twitter Card lalu mengarahkan pengunjung ke `public.html`.

- Thumbnail album/file memakai `og:image` (R2 langsung, Drive thumbnail, atau `og-cover.jpg` sebagai fallback).
- WhatsApp/Facebook/X/Telegram akan menampilkan preview thumbnail; Instagram/TikTok tidak mendukung preview link otomatis, jadi caption disalin lalu aplikasi dibuka.
- WhatsApp Story memakai Web Share API dengan file di HP yang mendukung; di desktop jatuh ke link WhatsApp biasa.
- Pastikan `share.php`, `og-cover.jpg`, dan `og-register.jpg` sudah diupload serta SSL domain valid.
- `register.html` memakai Open Graph statis dengan `og-register.jpg`; upload file tersebut agar link registrasi menampilkan thumbnail saat dibagikan.

## Setup Apps Script

1. Buat Google Spreadsheet baru.
2. Extensions -> Apps Script, lalu tempel isi `code.gs`.
3. Jalankan fungsi `setupDatabaseSheets` sekali.
4. Di sheet `Config`, isi `FOLDER_ID` dengan ID folder Google Drive tujuan.
5. Jalankan fungsi `setupR2Config` sekali, lalu buka Project Settings -> Script Properties dan isi:
   - `R2_ACCOUNT_ID`
   - `R2_ACCESS_KEY_ID`
   - `R2_SECRET_ACCESS_KEY`
   - `R2_BUCKET`
   - `R2_PUBLIC_BASE` (contoh: `https://pub-xxxx.r2.dev`)
6. Deploy -> New deployment -> Web app.
   - Execute as: Me.
   - Who has access: Anyone.
7. Salin URL deployment (`.../exec`) ke `config.js` pada `API_URL`.
8. Setelah mengubah `code.gs`, deploy ulang dengan **New version** agar perubahan aktif.

Akun awal:

- Admin: `admin` / `admin2026`
- Media: `malili1` / `media2026`

## Deploy ke Shared Hosting

Tidak ada build step. Unggah file berikut ke `public_html` (atau folder web root shared hosting):

```text
public.html
login.html
register.html
media.html
admin.html
index.html
config.js
manifest.json
sw.js
icon.svg
share.php
og-cover.jpg
og-register.jpg
```

`index.html` mengarahkan root `/` ke `public.html`. Jika shared hosting memakai `DirectoryIndex`, cukup pastikan `index.html` atau `public.html` menjadi default. Tidak perlu PHP, Node.js, atau environment variable di shared hosting. Naikkan `config.js?v=YYYYMMDD` di semua HTML setiap kali `config.js` berubah.

## Upload File Besar (Cloudflare R2)

File sampai `MAX_FILE_MB` (default 25 MB) memakai jalur base64 + Google Drive **hanya jika `FORCE_R2_ALL=false`**. Saat `FORCE_R2_ALL=true` (default), semua file langsung ke Cloudflare R2. File di atas batas tersebut hingga `MAX_R2_MB` (default 2048 MB, maksimal 5120 MB) diunggah langsung dari browser ke R2 memakai presigned PUT URL. File tidak melewati shared hosting; Apps Script hanya membuat dan memverifikasi URL.

### Setup R2

1. Buat bucket R2 dan aktifkan akses publik (r2.dev atau custom domain) untuk pemutaran galeri.
2. Atur CORS bucket:
   - Allowed origin: domain shared hosting Anda, contoh `https://domain-anda.com`
   - Methods: `PUT`, `GET`, `HEAD`, `DELETE`
   - Allowed headers: `*`
3. Buat API token R2 dengan izin read/write objek.
4. Isi Script Properties Apps Script:
   - `R2_ACCOUNT_ID`
   - `R2_ACCESS_KEY_ID`
   - `R2_SECRET_ACCESS_KEY`
   - `R2_BUCKET`
   - `R2_PUBLIC_BASE` (contoh: `https://pub-xxxx.r2.dev`)
5. Deploy ulang Apps Script dengan **New version**.

Key objek berbentuk `<slug-unit>/YYYY/MM/DD/<timestamp>-<random>-<filename>`. Apps Script memverifikasi prefix unit, ukuran file, dan keberadaan objek lewat HEAD request sebelum menyimpan metadata. Kredensial R2 tidak pernah dikirim ke browser.

### Backup Server

```bash
rclone sync r2:persawi /backup/persawi/current \
  --backup-dir /backup/persawi/deleted \
  --checksum --fast-list --transfers 4 \
  --retries 10 --low-level-retries 20 --timeout 5m \
  --log-file /var/log/persawi-rclone.log --log-level INFO
```

Jalankan lewat systemd service + timer (`OnUnitActiveSec=1h`, `Persistent=true`). Objek yang dihapus dari R2 tetap tersimpan di direktori `deleted`.

## Jika Penyimpanan Penuh

- **Kuota per unit** (`STORAGE_QUOTA_MB_PER_UNIT`) diperiksa sebelum upload. Jika terlampaui, upload ditolak dengan pesan jelas.
- **R2 penuh (HTTP 507)**: upload video/file besar gagal. Video <= `MAX_FILE_MB` otomatis fallback ke Drive; video > `MAX_FILE_MB` harus dikecilkan atau admin menambah kuota R2.
- **Drive penuh**: `handleUpload` gagal membuat file; media melihat pesan error. Hapus file Drive yang tidak diperlukan atau upgrade penyimpanan.
- **Soft delete tidak membebaskan R2/Drive**: file di Trash masih memakai kuota sampai admin melakukan **Purge**. Hapus permanen file lama melalui tab Trash.
- **Verifikasi R2**: `completeR2Upload` memakai GET `Range: bytes=0-0` dan hanya menerima HTTP 200/206; upload yang gagal tidak akan disimpan sebagai metadata.

## Catatan

- `MAX_FILE_MB` dibatasi maksimal 25 MB karena upload Drive dikirim sebagai base64 JSON. `MAX_R2_MB` (1-5120 MB) adalah batas upload langsung ke R2. `FORCE_R2_ALL=true` (default) membuat semua file langsung ke R2; set `false` untuk kembali hybrid Drive/R2.
- Kolom `storage_type` di sheet `Media` bernilai `drive` atau `r2` (baris lama dianggap `drive`). Kolom `status` bernilai `published`, `pending`, `rejected`, atau `draft`. `deleted_at` menandai soft delete.
- Token sesi dibuat otomatis dan disimpan di Script Properties (`AUTH_SECRET`). Token memakai `token_version` agar ganti/reset password membatalkan sesi lama.
- Aksi tulis: `registerMedia`, `addRundown`, `deleteRundown`, `updateRundown`, `addUser`, `updateUser`, `resetUserPassword`, `setUserActive`, `deleteMedia`, `purgeMedia`, `softDeleteMedia`, `restoreMedia`, `updateMedia`, `updateConfig`, `setMediaStatus` memakai `LockService`. `upload` dan `completeR2Upload` memakai lock hanya untuk metadata/progress. `login`/`changePassword` melakukan hashing di luar lock.
- Aksi admin: `addRundown`, `updateRundown`, `deleteRundown`, `addUser`, `updateUser`, `resetUserPassword`, `setUserActive`, `deleteMedia`, `purgeMedia`, `restoreMedia`, `setMediaStatus`, `deleteComment`, `updateConfig`, `getUsers`, `getStats`, `getAuditLog`, `backfillMediaSizes`, `runReminders`.
- Aksi media/admin: `upload`, `completeR2Upload`, `getUploadUrl`, `updateMedia`, `softDeleteMedia`, `changePassword`. `deleteR2Object` hanya admin.
- `getMedia` mendukung `status`, `include_deleted`, `q`, `unit`, `kategori`, `task_id`, `date_from`, `date_to`, `limit`, `offset`. `public.html` memakai `status=published`; `media.html`/`admin.html` memakai `status=all`.
- Jangan pernah menaruh kredensial R2 di `config.js`, HTML, atau Git. Kredensial hanya di Script Properties Apps Script dan konfigurasi rclone server.
- Ganti password default `admin`/`admin2026` dan `malili1`/`media2026` sebelum dipakai. Setelah migrasi PBKDF2, login lama tetap berfungsi lalu hash dibuat otomatis.
- Tugas dianggap selesai jika ada file `published` dengan `task_id` terkait dan tidak berada di Trash. Menghapus file terakhir akan mengembalikan status menjadi belum selesai.
- Reminder email memerlukan kolom `email` pada `Users` dan `MailApp`; aktifkan `REMINDER_ENABLED=true` lalu jalankan `installReminderTrigger()` sekali.
- PWA: `manifest.json` + `sw.js` + IndexedDB queue. Saat offline, foto <= 20 MB dapat masuk antrean dan otomatis diunggah saat online. Video/file besar tetap diminta diunggah saat sinyal stabil.
- Reels menampilkan video R2 sebagai video native (autoplay, mute, snap scroll) dan video Drive via iframe preview Google Drive. Upload video baru otomatis ke R2 agar pengalaman Reels native.
- Kompres video memakai ffmpeg.wasm dari CDN unpkg (`@ffmpeg/ffmpeg@0.11.6`, core `@ffmpeg/core@0.11.0`), hanya untuk video > 15 MB dan <= 500 MB. Kompresor dimuat sekali; jika gagal, upload file asli. Kompresi berjalan di browser, bukan di server.
- Like/comment/views memakai sheet `AlbumStats` (counter), `Likes`, `Comments`, dan `Views`. Visitor ID dibuat di `localStorage` (`persawi_visitor_id`). Like satu per album per visitor; views unik per album per visitor; komentar dibatasi 30 detik per visitor.
- Aksi publik: `getAlbumStats`, `likeAlbum`, `unlikeAlbum`, `addComment`, `getComments`, `trackView`. Aksi admin: `deleteComment`. Semua aksi tulis memakai `LockService`.
- Setiap perubahan `code.gs` wajib deploy **New version** Apps Script; sheet baru dibuat otomatis oleh `ensureDatabase_`.