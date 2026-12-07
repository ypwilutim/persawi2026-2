# Rencana: Registrasi Peserta + Penilaian Lomba (PERSAWI 2026)

## Konteks

Backend sudah migrasi ke PHP + MariaDB di VPS (`100.66.29.102`, Nginx + PHP-FPM 8.5 + MariaDB 11.8, domain `persawi.ypwilutim.com` via Cloudflare Tunnel). Tabel yang ada: `config`, `users`, `media`, `rundown`, `task_progress`, `audit_log`, `reminder_log`, `album_stats`, `likes`, `comments`, `views`, `sessions`.

Fitur baru: **registrasi peserta secara kolektif oleh pendamping**, dengan akun pendamping otomatis, plus **jadwal lomba** dan **penilaian lomba** (role `juri`).

## Keputusan yang sudah dikunci

1. **Alur 2 tahap.** Tahap 1: pendamping isi sekolah + nama pendamping + no WA → sistem buat akun `pendamping` → auto-login. Tahap 2: pendamping isi data siswa (bisa banyak) → submit → peserta masuk DB → kredensial login ditampilkan.
2. **Dokumen siswa disimpan di server VPS**, bukan R2. Upload multipart/form-data langsung ke PHP.
3. **Lomba = daftar tetap dari database** (tabel `competitions`), dikelola admin.
4. **Penyimpanan file: di dalam webroot** (`/var/www/persawi/uploads/`) + deny rule Nginx + **endpoint download via PHP** (wajib, untuk cek auth + nama file). *Catatan: ini pilihan user (Option B) yang kurang aman dibanding di luar webroot — deny rule Nginx harus diverifikasi setelah deploy.*
5. **Pendamping = Option C**: full CRUD peserta + edit profil kontingen. Tidak bisa hapus kontingen.
6. **Role baru `juri`**: juri di-assign admin ke lomba tertentu, hanya bisa menilai lomba yang di-assign.
7. **Penilaian 3 level**: `scope` ENUM('siswa','team','kontingen').
8. **Team dikelola pendamping** di dashboard (buat team, assign siswa). Admin bisa lihat & override.
9. **Penilaian = rubrik per kriteria.** Admin mendefinisikan kriteria per lomba; juri menilai tiap kriteria; total = jumlah.

## Model Data

### Tabel baru

| Tabel | Kolom kunci | Keterangan |
|-------|-------------|------------|
| `competitions` | id, nama, kategori, criteria (JSON), is_active, created_at | Daftar lomba + rubrik kriteria |
| `registrations` | id, sekolah, pendamping_nama, pendamping_telepon, user_id (FK users), status, created_at, updated_at | Kontingen (1 user pendamping : 1 kontingen) |
| `participants` | id, registration_id (FK), nama, kelas, ukuran_baju, foto_url, surat_izin_url, kartu_keluarga_url, created_at | Data siswa |
| `participant_lomba` | participant_id (FK), competition_id (FK) | M:N siswa ↔ lomba (PK gabungan) |
| `teams` | id, registration_id (FK), competition_id (FK), nama, created_at | Regu/team per lomba |
| `team_members` | team_id (FK), participant_id (FK) | Anggota team (PK gabungan) |
| `competition_schedule` | id, competition_id (FK), tanggal, jam, lokasi, keterangan | Jadwal lomba |
| `scores` | id, competition_id (FK), scope ENUM('siswa','team','kontingen'), participant_id, team_id, registration_id, juri_id (FK users), criteria_scores (JSON), total, is_published, created_at, updated_at | Nilai per kriteria |

### Perubahan tabel existing

- `users.role` → `ENUM('admin','media','pendamping','juri')` (ALTER TABLE)
- Tambah kolom `users.assigned_competitions` (TEXT, comma-separated competition_id) untuk role `juri` — atau tabel `juri_assignments` (juri_id, competition_id). **Gunakan tabel `juri_assignments`** agar relasional dan mudah query.

### Config baru (tabel `config`)

| Key | Default | Keterangan |
|-----|---------|------------|
| `PENDAFTARAN_ENABLED` | `true` | Buka/tutup registrasi |
| `PENDAFTARAN_DEADLINE` | `2026-12-10` | Batas akhir registrasi |
| `MAX_SISWA_PER_KONTINGEN` | `50` | Batas siswa per kontingen |
| `MAX_FILE_MB_PENDAFTARAN` | `5` | Batas ukuran per dokumen |
| `UPLOAD_DIR` | `/var/www/persawi/uploads` | (opsional, bisa hardcode di PHP) |

## Backend PHP

### File baru

| File | Isi |
|------|-----|
| `backend/handlers/registration.php` | `register_kontingen`, `get_my_registration`, `update_registration` |
| `backend/handlers/participants.php` | `add_participants` (bulk), `get_my_participants`, `add_participant`, `update_participant`, `delete_participant` |
| `backend/handlers/competitions.php` | `get_competitions`, `add_competition`, `update_competition`, `delete_competition`, `get_competition_schedule`, `add_competition_schedule` |
| `backend/handlers/teams.php` | `get_teams`, `add_team`, `update_team`, `delete_team`, `add_team_member`, `remove_team_member` |
| `backend/handlers/scores.php` | `add_score`, `update_score`, `get_scores`, `publish_scores` |
| `backend/handlers/files.php` | `upload_pendaftaran_file`, `download_pendaftaran_file` (auth + stream) |

### Perubahan file existing

| File | Perubahan |
|------|-----------|
| `backend/acl.php` | Tambah actions baru ke `$PROTECTED_ACTIONS`; role `pendamping` & `juri` |
| `backend/api.php` | Tambah `registerKontingen` ke `$publicActions`; dispatch cases baru; handle multipart (jangan parse JSON untuk upload) |
| `backend/auth.php` | `verify_token` terima role `pendamping`/`juri`; `create_token` dukung role baru |
| `backend/handlers/users.php` | `handle_login` sudah generik (cek role dari DB) — tidak perlu ubah |

### Endpoint baru (ringkas)

| Action | Method | Role | Keterangan |
|--------|--------|------|------------|
| `registerKontingen` | POST | publik | Tahap 1: buat kontingen + akun pendamping, return token |
| `getMyRegistration` | GET | pendamping | Data kontingen sendiri |
| `updateRegistration` | POST | pendamping | Edit sekolah/pendamping/WA |
| `addParticipants` | POST | pendamping | Bulk tambah siswa + lomba |
| `getMyParticipants` | GET | pendamping | Daftar siswa sendiri |
| `updateParticipant` | POST | pendamping | Edit siswa |
| `deleteParticipant` | POST | pendamping | Hapus siswa (jika belum dinilai) |
| `getCompetitions` | GET | publik | Daftar lomba (untuk form) |
| `addCompetition` / `updateCompetition` / `deleteCompetition` | POST | admin | CRUD lomba + rubrik |
| `getCompetitionSchedule` | GET | publik | Jadwal lomba |
| `getTeams` | GET | pendamping/admin | Team per kontingen |
| `addTeam` / `updateTeam` / `deleteTeam` | POST | pendamping | CRUD team |
| `addTeamMember` / `removeTeamMember` | POST | pendamping | Assign siswa ke team |
| `addScore` / `updateScore` | POST | juri | Input nilai per kriteria |
| `getScores` | GET | juri/admin/pendamping | Lihat nilai (pendamping hanya jika `is_published=1`) |
| `publishScores` | POST | admin | Publish nilai agar pendamping bisa lihat |
| `uploadPendaftaranFile` | POST | pendamping | Upload dokumen (multipart) |
| `downloadPendaftaranFile` | GET | admin/pendamping | Download dokumen (stream + auth) |
| `getRegistrations` | GET | admin | Semua kontingen |
| `getParticipants` | GET | admin | Semua peserta (filter kontingen/lomba) |

## Frontend

### Halaman baru

| File | Keterangan |
|------|------------|
| `pendaftaran.html` | Form 2 tahap. Tahap 1: sekolah + pendamping + WA. Tahap 2: tabel siswa (nama, kelas, lomba multi-select, ukuran baju, 3 file upload). Progress indicator. Setelah submit → tampilkan username/password. |
| `pendamping.html` | Dashboard pendamping: profil kontingen (editable), daftar siswa (CRUD), kelola team, lihat jadwal lomba, lihat nilai (jika published). |
| `penilaian.html` | Halaman juri: pilih lomba (hanya yang di-assign), pilih scope (siswa/team/kontingen), isi nilai per kriteria, simpan. |

### Perubahan halaman existing

| File | Perubahan |
|------|-----------|
| `login.html` | Tidak perlu ubah (sudah generik, redirect berdasar role). Tambah redirect: `pendamping` → `pendamping.html`, `juri` → `penilaian.html` |
| `admin.html` | Tambah tab: **Peserta** (tabel kontingen + siswa + dokumen), **Lomba** (CRUD lomba + rubrik + jadwal), **Penilaian** (input/hapus nilai + assign juri), **Publish** (publish nilai) |
| `index.html` | Tambah link ke `pendaftaran.html` |
| `config.js` | Bump `?v=`; tidak ada perubahan API_URL |

## Konfigurasi Server

### Nginx (`/etc/nginx/sites-available/persawi`)

```nginx
# Blokir akses langsung ke folder uploads (dokumen siswa)
location ~ ^/uploads/ {
    deny all;
    return 403;
}

# Naikkan batas upload untuk dokumen
client_max_body_size 20M;
```

### PHP (`/etc/php/8.5/fpm/php.ini` atau `.user.ini`)

```ini
upload_max_filesize = 5M
post_max_size = 50M
max_file_uploads = 20
max_execution_time = 120
memory_limit = 256M
```

### MariaDB

```sql
ALTER TABLE users MODIFY COLUMN role ENUM('admin','media','pendamping','juri') NOT NULL DEFAULT 'media';

CREATE TABLE juri_assignments (
  juri_id INT UNSIGNED NOT NULL,
  competition_id VARCHAR(64) NOT NULL,
  assigned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (juri_id, competition_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4;
```

## Urutan Implementasi

### Fase 1 — Skema & migrasi DB
1. Buat `backend/migrations/002_pendaftaran_penilaian.sql` (8 tabel baru + `juri_assignments` + ALTER role ENUM + seed competitions).
2. Seed `competitions` awal dari kategori rundown yang ada (LKBB, Pionering, MHQ, CCI, Adzan, Memasak, Pentas Seni, dll).
3. Jalankan migrasi di server produksi.

### Fase 2 — Backend
4. Buat `backend/handlers/registration.php` (`registerKontingen` tahap 1 + `getMyRegistration`/`updateRegistration`).
5. Buat `backend/handlers/participants.php` (bulk add + CRUD).
6. Buat `backend/handlers/competitions.php` (CRUD lomba + rubrik + jadwal).
7. Buat `backend/handlers/teams.php` (CRUD team + member).
8. Buat `backend/handlers/scores.php` (input nilai + publish).
9. Buat `backend/handlers/files.php` (upload multipart + download auth).
10. Update `backend/acl.php` + `backend/api.php` (dispatch + multipart handling).
11. Test tiap action via `curl` (login pendamping/juri, upload file, dll).

### Fase 3 — Frontend
12. Buat `pendaftaran.html` (2 tahap + upload 3 file/siswa).
13. Buat `pendamping.html` (dashboard CRUD).
14. Buat `penilaian.html` (juri input nilai).
15. Update `admin.html` (tab Peserta, Lomba, Penilaian).
16. Update `login.html` (redirect per role).

### Fase 4 — Server config
17. Update Nginx (deny `/uploads/`, `client_max_body_size`).
18. Update PHP ini (`upload_max_filesize`, `post_max_size`, `max_file_uploads`).
19. Buat direktori `uploads/` dengan permission `www-data:www-data 755`.
20. Deploy semua file ke VPS.

### Fase 5 — Validasi
21. Test end-to-end: registrasi kontingen → auto-login → tambah siswa + upload dokumen → buat team → admin buat lomba & rubrik → assign juri → juri input nilai → publish → pendamping lihat nilai.
22. Verifikasi deny rule: `curl https://persawi.ypwilutim.com/uploads/...` harus 403.
23. Verifikasi dokumen hanya bisa diakses via `api.php` dengan token.

## Risiko & Mitigasi

| Risiko | Mitigasi |
|--------|----------|
| Dokumen siswa bocor karena deny rule Nginx salah | Setelah deploy, test `curl -I https://persawi.ypwilutim.com/uploads/` harus 403. Download hanya via `api.php`. |
| Upload file > batas PHP → silent fail | Set `post_max_size` cukup besar + validasi di JS + error message jelas di UI |
| User upload file berbahaya (PHP/HTML) | Validasi MIME via `finfo`, whitelist (jpg/png/pdf), randomisasi nama file, simpan dengan ekstensi asli |
| Pendamping upload data ganda / kontingen duplikat | Cek `registrations.sekolah` unik; jika sudah ada, tolak atau minta login |
| Nilai diubah juri setelah publish | `scores.is_published` → jika sudah publish, juri tidak bisa edit (harus minta admin) |
| Race condition saat bulk upload siswa | Transaction + validasi `MAX_SISWA_PER_KONTINGEN` di dalam transaction |
| Role `pendamping` bisa akses data kontingen lain | `verify_token` + filter `registration_id` berdasar `user_id` di setiap query |

## Validasi (Definition of Done)

- [ ] Registrasi tahap 1 → akun `pendamping` dibuat, auto-login, token valid
- [ ] Registrasi tahap 2 → siswa + lomba + 3 dokumen tersimpan; kredensial tampil
- [ ] Pendamping bisa CRUD siswa, buat team, lihat jadwal lomba
- [ ] Admin bisa CRUD lomba + rubrik, lihat semua kontingen/peserta, assign juri
- [ ] Juri hanya bisa input nilai untuk lomba yang di-assign
- [ ] Admin publish nilai → pendamping bisa lihat
- [ ] `curl https://persawi.ypwilutim.com/uploads/` → 403
- [ ] Semua aksi tulis tercatat di `audit_log`

## Catatan

- Implementasi kode (edit file source, buat file baru, deploy) **tidak bisa dilakukan di plan mode** — perlu switch ke agent implementasi (code agent).
- Setelah plan di-exit, client akan menawarkan "implement" atau "keep refining".