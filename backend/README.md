# Backend PHP + MariaDB - PERSAWI 2026

Backend baru untuk Media Center PERSAWI 2026, menggantikan Google Apps Script + Spreadsheet.

## Struktur

```
backend/
├── api.php                  # Router utama (entry point)
├── db.php                   # Koneksi PDO MariaDB
├── auth.php                 # Password hash/verify, HMAC token
├── r2.php                   # Cloudflare R2 presign (AWS4)
├── acl.php                  # Role-based access control
├── handlers/
│   ├── media.php            # Galeri, upload, R2
│   ├── rundown.php          # CRUD tugas
│   ├── users.php            # Login, register, CRUD user
│   ├── progress.php         # Progress tugas
│   ├── stats.php            # Statistik, album stats, comments
│   ├── social.php           # Like, comment, view
│   ├── admin.php            # Moderasi, trash, config, cron
│   └── cron.php             # CLI cron jobs
├── migrations/
│   └── 001_init.sql         # DDL MariaDB
├── migrate/
│   └── import_from_gs.php   # Import dari Google Sheets JSON export
└── tests/
    └── test_api.sh          # Smoke test
```

## Setup Server (VPS Nginx + MariaDB)

### 1. Database

```bash
# Buat database
mysql -u root -p <<'EOF'
CREATE DATABASE IF NOT EXISTS persawi_db CHARACTER SET utf8mb4mb4 COLLATE utf8mb4mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'persawi'@'localhost' IDENTIFIED BY 'ganti_dengan_password_kuat';
GRANT ALL PRIVILEGES ON persawi_db.* TO 'persawi'@'localhost';
FLUSH PRIVILEGES;
EOF

# Import schema
mysql -u persawi -p persawi_db < migrations/001_init.sql
```

### 2. Environment

Buat file `/etc/persawi/backend.env`:

```bash
DB_HOST=localhost
DB_NAME=persawi_db
DB_USER=persawi
DB_PASS=ganti_dengan_password_kuat
DB_PORT=3306

R2_ACCOUNT_ID=...
R2_ACCESS_KEY_ID=...
R2_SECRET_ACCESS_KEY=...
R2_BUCKET=...
R2_PUBLIC_BASE=https://pub-xxxx.r2.dev

AUTH_SECRET=<generate: openssl rand -hex 64>
```

Set permissions:

```bash
sudo chmod 600 /etc/persawi/backend.env
sudo chown www-data:www-data /etc/persawi/backend.env
```

### 3. Nginx Config

```nginx
server {
    listen 80;
    server_name persawi.ypwilutim.com;
    root /var/www/persawi;
    index index.html;

    # API backend
    location /api.php {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
    }

    # Static files
    location / {
        try_files $uri $uri/ /index.html;
    }
}
```

### 4. Cron Jobs

```bash
# Reminder tiap jam
0 * * * * php /var/www/persawi/backend/handlers/cron.php reminders >> /var/log/persawi-cron.log 2>&1

# Purge trash tiap hari (jam 3 pagi)
0 3 * * * php /var/www/persawi/backend/handlers/cron.php purge >> /var/log/persawi-cron.log 2>&1
```

## Migrasi dari Google Sheets

1. **Export data dari Apps Script**:
   - Buka editor Apps Script
   - Jalankan fungsi `exportAllSheets()`
   - Salin output JSON ke file `export.json`

2. **Import ke MariaDB**:
   ```bash
   php migrate/import_from_gs.php /path/to/export.json
   ```

3. **Verifikasi**:
   ```bash
   mysql -u persawi -p persawi_db -e "
     SELECT 'Config', COUNT(*) FROM config
     UNION ALL SELECT 'Users', COUNT(*) FROM users
     UNION ALL SELECT 'Media', COUNT(*) FROM media
     UNION ALL SELECT 'Rundown', COUNT(*) FROM rundown;
   "
   ```

## Testing

```bash
# Jalankan di server staging
bash tests/test_api.sh https://staging.ypwilutim.com

# Atau lokal (pastikan PHP built-in server jalan)
php -S localhost:8080
bash tests/test_api.sh http://localhost:8080
```

## API Reference

Semua endpoint menggunakan format yang sama dengan Apps Script:

| Action | Method | Auth | Deskripsi |
|--------|--------|------|-----------|
| `ping` | GET | - | Health check |
| `getConfig` | GET | - | Ambil konfigurasi |
| `getMedia` | GET | - | Galeri (filter: status, unit, kategori, task_id, q, date_from, date_to, limit, offset) |
| `getRundown` | GET | - | Daftar tugas |
| `getAlbumStats` | GET | - | Statistik album |
| `getComments` | GET | - | Komentar album |
| `likeAlbum` | POST | - | Like album |
| `unlikeAlbum` | POST | - | Unlike album |
| `addComment` | POST | - | Tambah komentar |
| `trackView` | POST | - | Track view |
| `login` | POST | - | Login (username, password) |
| `verifySession` | GET | token | Verifikasi sesi |
| `getMyProgress` | GET | media | Progress unit sendiri |
| `getTaskProgress` | GET | admin | Progress semua tugas |
| `getStats` | GET | admin | Statistik media |
| `getUsers` | GET | admin | Daftar user |
| `getAuditLog` | GET | admin | Audit log |
| `getUploadUrl` | POST | media | Generate presigned R2 URL |
| `completeR2Upload` | POST | media | Verifikasi & simpan metadata |
| `addRundown` | POST | admin | Tambah tugas |
| `updateRundown` | POST | admin | Edit tugas |
| `deleteRundown` | POST | admin | Hapus tugas |
| `addUser` | POST | admin | Tambah user |
| `updateUser` | POST | admin | Edit user |
| `resetUserPassword` | POST | admin | Reset password |
| `setUserActive` | POST | admin | Aktif/nonaktif user |
| `registerMedia` | POST | - | Registrasi media |
| `changePassword` | POST | media | Ganti password sendiri |
| `softDeleteMedia` | POST | media | Pindah ke trash |
| `restoreMedia` | POST | admin | Pulihkan dari trash |
| `purgeMedia` | POST | admin | Hapus permanen |
| `updateMedia` | POST | media | Edit metadata |
| `setMediaStatus` | POST | admin | Moderasi status |
| `updateConfig` | POST | admin | Update konfigurasi |
| `deleteComment` | POST | admin | Hapus komentar |
| `runReminders` | POST | admin | Trigger reminder manual |
| `backfillMediaSizes` | POST | admin | Backfill ukuran file |

## Perbedaan dari Apps Script

| Aspek | Apps Script | PHP + MariaDB |
|-------|-------------|---------------|
| Database | Google Sheets | MariaDB (relasional, indexed) |
| File storage | Drive + R2 | R2 only (Drive dihapus) |
| Auth | PBKDF2 manual | PBKDF2 via `hash_pbkdf2()` PHP native |
| Session | HMAC token + LockService | HMAC token + MySQL transaction |
| Email | MailApp | `mail()` / SMTP |
| Cron | ScriptApp time-based trigger | systemd timer / crontab |
| Deploy | Apps Script editor | FTP/SCP + Nginx reload |

## Keamanan

- **Password**: PBKDF2-HMAC-SHA256 dengan random salt, iterations dari config (default 5000)
- **Token**: HMAC-SHA256 stateless, expiry 12 jam, invalidation via `token_version`
- **Rate limiting**: Lockout setelah 5 failed attempts (15 menit), comment cooldown 30 detik
- **SQL Injection**: Prepared statements (PDO) di semua query
- **R2 Credentials**: Hanya di `/etc/persawi/backend.env`, tidak pernah di frontend
- **CORS**: `Access-Control-Allow-Origin: *` (bisa dibatasi ke domain spesifik)
- **File upload**: Validasi MIME type, ukuran max 25MB (base64) / 2048MB (R2), unit prefix check

## Troubleshooting

### Database connection failed
- Cek `/etc/persawi/backend.env` ada dan readable oleh `www-data`
- Cek kredensial MariaDB benar
- Cek service MariaDB jalan: `systemctl status mariadb`

### R2 presign gagal (403)
- Cek `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET`, `R2_PUBLIC_BASE` benar
- Cek bucket R2 punya CORS config untuk domain Anda
- Cek `R2_ACCOUNT_ID` benar

### Login gagal setelah migrasi
- Password plaintext dari Apps Script akan auto-hash saat login pertama via PHP
- Jika masih gagal, cek `users.password_hash` dan `users.password_salt` tidak kosong
- Cek `users.is_active = 1` dan `users.token_version` cocok dengan token

### Token expired/invalid
- User harus login ulang (token 12 jam expired)
- Jika `token_version` berubah (reset password), semua token lama invalid
- Cek `AUTH_SECRET` di `.env` tidak berubah (jika berubah, semua token invalid)