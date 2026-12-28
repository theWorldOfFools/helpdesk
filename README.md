# Helpdesk Sistem Tiket IT

Sistem tiket online untuk mencatat dan memantau operasional divisi IT dengan sistem RBAC (Role-Based Access Control).

## Fitur

- Pencatatan tiket operasional IT
- Monitoring status tiket (Open, In Progress, Resolved, Closed)
- Kategorisasi tiket (Jaringan, Hardware, Software, Lainnya)
- Prioritas tiket (Low, Medium, High, Critical)
- Dashboard monitoring real-time
- Drive & Dokumen internal (folder hierarkis + sharing privat/divisi/publik, ala Google Drive)
- Undangan rapat digital: QR share, form peserta publik, absensi, dan notulensi kolaboratif
- Sistem RBAC dengan 3 role: Administrator, Teknisi, Pelapor
- Autentikasi login dengan session management
- Filter dan pencarian tiket

## Role & Akses

| Fitur | Administrator | Teknisi | Pelapor |
|---|---|---|---|
| Buat Tiket | ✅ | ✅ | ✅ |
| Lihat Semua Tiket | ✅ | ✅ | ❌ (Own only) |
| Edit Tiket | ✅ | ✅ | ❌ |
| Hapus Tiket | ✅ | ❌ | ❌ |
| Buat CR | ✅ | ✅ | ✅ |
| Lihat Semua CR | ✅ | ✅ | ❌ (Own only) |
| Edit/Hapus CR | ✅ | ❌ | ❌ |
| Tindak Lanjut CR | ✅ | ✅ | 💬 (Komentar own only) |
| Transfer Tiket ↔ CR | ✅ | ✅ | ❌ |
| Kelola Basis Solusi | ✅ | ✅ | ❌ |
| Basis Solusi: Artikel Tim Divisi | ✅ (semua) | ✅ (sesuai divisi) | ✅ (sesuai divisi) |
| Dashboard Penuh | ✅ | ✅ | ✅ (Own only) |
| Kelola User | ✅ | ❌ | ❌ |
| Drive: Buat Folder/File | ✅ | ✅ | ✅ (Private/divisi own) |
| Drive: Folder Publik (SOP) | ✅ | ✅ | ❌ (Lihat saja) |
| Drive: Share ke User | ✅ | ✅ (view; edit perlu owner) | ✅ (folder own) |
| Buat/Kelola Rapat | ✅ (semua rapat) | ✅ (rapat yang dibuatnya) | ❌ |
| Notulensi Rapat | ✅ (semua rapat) | ✅ (host) | ✅ (peserta terdaftar via token) |

## Arsitektur

```
┌─────────┐     ┌──────────┐     ┌──────────┐     ┌──────────────┐
│  User   │────▶│  PHP     │────▶│PostgreSQL│────▶│  Dashboard   │
│(Browser)│     │  Backend │     │  DB      │     │  Monitoring  │
└─────────┘     └──────────┘     └──────────┘     └──────────────┘
      ▲              │
      │              ▼
      │        ┌──────────┐
      └────────│   View   │
               │  (HTML)  │
               └──────────┘
```

**Flow Request:**
1. User mengakses halaman melalui browser (login required)
2. Request diterima oleh PHP Controller
3. Middleware autentikasi (auth.php) memeriksa role
4. Controller berinteraksi dengan PostgreSQL melalui config.php
5. Response ditampilkan di View (HTML + CSS + JS)

## Prasyarat

- PHP 8.0 ke atas (teruji 8.2)
- PostgreSQL 12 ke atas
- Web server (Apache/Nginx) atau `php -S`
- Ekstensi PHP: `pgsql`, `mbstring`

## Instalasi

### 1. Clone Repository

```bash
cd /var/www/html
git clone <repository-url> helpdesk
cd helpdesk
```

### 2. Konfigurasi Env

```bash
cp .env.example .env
# sesuaikan DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS
# opsional SIMRS: SIMRS_DB_NAME/SIMRS_SECKEY/SIMRS_AUTH_ENABLED (lihat "Login via SIMRS")
```

### 3. Konfigurasi Database

Buat database PostgreSQL dan import schema:

```bash
sudo -u postgres psql
CREATE DATABASE helpdesk_db;
\c helpdesk_db
\i db/schema.sql
```

Atau import dump full siap pakai (skema + data master, tanpa data tiket/log):

```bash
psql -U postgres -d helpdesk_db -f db/helpdesk_full.sql
```

Atau import migrasi (berurutan):

```bash
psql -U postgres -d helpdesk_db -f db/schema.sql
psql -U postgres -d helpdesk_db -f migrations/001_initial_schema.sql
psql -U postgres -d helpdesk_db -f migrations/002_rbac_schema.sql
psql -U postgres -d helpdesk_db -f migrations/003_ticket_attachments.sql
psql -U postgres -d helpdesk_db -f migrations/004_assignment_sla.sql
psql -U postgres -d helpdesk_db -f migrations/005_comments_history.sql
psql -U postgres -d helpdesk_db -f migrations/006_login_attempts.sql
psql -U postgres -d helpdesk_db -f migrations/007_sla_working_hours.sql
psql -U postgres -d helpdesk_db -f migrations/008_account.sql
psql -U postgres -d helpdesk_db -f migrations/009_kb.sql
psql -U postgres -d helpdesk_db -f migrations/010_settings_notifications.sql
psql -U postgres -d helpdesk_db -f migrations/011_change_requests.sql
psql -U postgres -d helpdesk_db -f migrations/012_change_request_comments.sql
psql -U postgres -d helpdesk_db -f migrations/013_simrs_auth.sql
psql -U postgres -d helpdesk_db -f migrations/014_divisions.sql
psql -U postgres -d helpdesk_db -f migrations/015_oncall_schedules.sql
psql -U postgres -d helpdesk_db -f migrations/016_change_request_pics.sql
psql -U postgres -d helpdesk_db -f migrations/017_dev_tasks.sql
psql -U postgres -d helpdesk_db -f migrations/018_dev_task_assignees.sql
psql -U postgres -d helpdesk_db -f migrations/019_dev_task_attachments.sql
psql -U postgres -d helpdesk_db -f migrations/020_drive.sql
psql -U postgres -d helpdesk_db -f migrations/021_telegram.sql
psql -U postgres -d helpdesk_db -f migrations/022_kb_shares.sql
psql -U postgres -d helpdesk_db -f migrations/023_meetings.sql
psql -U postgres -d helpdesk_db -f migrations/024_announcements.sql
psql -U postgres -d helpdesk_db -f migrations/025_user_division_override.sql
psql -U postgres -d helpdesk_db -f migrations/026_ticket_cr_transfers.sql
psql -U postgres -d helpdesk_db -f migrations/027_kb_visibility.sql
```

> Catatan: migrasi wajib dijalankan berurutan 001→027 dari schema kosong.
> `011`, `012`, `013`, `014`, `015`, `016`, `017`, `018`, `019`, `020`, `021`, `022`, `023`, `024`, `025`, `026`, `027` idempoten (`IF NOT EXISTS`) sehingga aman
> dijalankan ulang di database lama. Setelah migrasi, buka form di
> `create_cr.php` (login dulu) dan pastikan folder
> `uploads/change_requests/` writable.

### 3b. Install Dependensi PHP (untuk export XLSX/PDF)

```bash
composer install
```

### 4. Login Default

Setelah instalasi, login dengan akun default:

| Username | Password | Role |
|---|---|---|
| admin | admin123 | Administrator |
| teknisi1 | admin123 | Teknisi |
| pelapor1 | admin123 | Pelapor |

> Keamanan: kredensial demo hanya didokumentasikan di sini dan **tidak ditampilkan**
> di halaman login. Segera ganti password default setelah instalasi
> (via menu Profil, atau reset oleh admin) dan nonaktifkan akun demo
> yang tidak dipakai via menu Kelola Pengguna.

### 5. Jalankan Aplikasi

Jika menggunakan PHP built-in server:

```bash
cd /var/www/html/helpdesk
php -S localhost:8080
```

Buka browser ke `http://localhost:8080` dan login terlebih dahulu.

Atau konfigurasi virtual host di Apache/Nginx dengan document root ke `/var/www/html/helpdesk`.

## Struktur Project

```
helpdesk/
├── README.md
├── config.php              # Koneksi database PostgreSQL & auth functions
├── login.php               # Halaman login (lokal + via SIMRS bila SIMRS_AUTH_ENABLED=true)
├── logout.php              # Logout
├── index.php               # Daftar tiket (DataTables server-side + fallback PHP)
├── create_ticket.php       # Form tambah tiket
├── create_cr.php           # Form Change Request (header + tabel dinamis Jenis Perubahan)
├── cr_list.php             # Daftar CR terpisah (filter + kartu status + DataTables + fallback PHP)
├── view_cr.php             # Detail CR + Tindak Lanjut (tombol aksi) + diskusi/riwayat
├── edit_cr.php             # Edit CR (admin only, termasuk rincian item)
├── delete_cr.php           # Hapus CR via POST+CSRF (admin only)
├── cr_action.php           # Backend tindak lanjut CR (fleksibel + wajib catatan)
├── view_ticket.php         # Detail + Tindak Lanjut (tombol aksi) + diskusi/riwayat
├── transfers.php           # Pusat transfer tiket <-> CR (daftar record yang bisa ditransfer)
├── transfer_ticket.php     # Transfer tiket -> CR (form prefilled, tutup tiket asal)
├── transfer_cr.php         # Transfer CR -> tiket (form prefilled, tutup CR asal)
├── edit_ticket.php         # Edit data (admin only)
├── delete_ticket.php       # Hapus tiket via POST+CSRF (admin only)
├── ticket_action.php       # Backend tindak lanjut (fleksibel + wajib catatan)
├── dashboard.php           # Dashboard per-role + Chart.js + leaderboard bulanan
├── user_management.php     # Kelola pengguna + reset PW + log aktivitas (admin)
├── edit_user.php           # Edit nama/divisi/role + hapus pengguna (admin, guard data tertaut)
├── divisi.php              # Master Divisi: tambah/rename/nonaktif/hapus + hitungan pakai (admin)
├── announcements.php       # Kelola pengumuman global + dialog setelah login (admin)
├── announcement_dismiss.php # Simpan dismissal pengumuman 24 jam per user (POST+CSRF)
├── oncall.php              # Jadwal Oncall bulanan + import XLS/PNG (preview) + rotasi otomatis (kelola: admin, lihat: semua)
├── oncall_action.php       # Backend oncall: tambah/ubah/hapus/import/rotasi (admin, POST+CSRF)
├── oncall_template.php     # Download template XLS import oncall (Nama | Nomor tanggal)
├── meetings.php            # Daftar rapat internal + filter (admin/teknisi)
├── create_meeting.php      # Buat undangan rapat + QR otomatis
├── edit_meeting.php        # Edit rapat + hapus permanen (admin)
├── view_meeting.php        # Detail rapat: QR, absensi, notulensi, kontrol host
├── meeting_action.php      # Backend aksi rapat (status/link/absensi/notulensi, POST+CSRF)
├── meeting_print.php       # Undangan siap cetak / simpan PDF (A5)
├── meeting_export.php      # Export CSV absensi peserta
├── meeting_invite.php      # Halaman undangan publik + form peserta (tanpa login)
├── meeting_room.php        # Ruang notulensi peserta via token pribadi (tanpa login)
├── profile.php             # Profil (nama/divisi) + ganti password (semua role)
├── kb.php                  # Basis solusi (semua role)
├── kb_manage.php           # Kelola artikel + template jawaban (admin/teknisi)
├── drive.php               # Drive & Dokumen: browser folder + upload + share (semua role)
├── drive_action.php        # Backend Drive: CRUD folder/file + share (POST+CSRF)
├── drive_download.php      # Download/preview file Drive dengan cek hak akses
├── notifications.php         # Pusat notifikasi in-app (semua role)
├── manifest.json + sw.js     # PWA dasar (instalable, cache aset statis)
├── api/
│   ├── tickets.php         # DataSource DataTables tiket (server paging/sort/filter)
│   ├── crs.php             # DataSource DataTables CR (server paging/sort/filter)
│   ├── users.php           # DataSource Grid users (admin)
│   ├── dashboard.php       # JSON chart + leaderboard (trend/status/workload)
│   └── reports.php         # JSON laporan (kpi/trend/sla_response/sla_resolution/breach)
├── export.php              # Export csv/xlsx/pdf sesuai filter + scope role
├── db/
│   └── schema.sql          # Schema database (users + tickets)
├── migrations/
│   ├── 001_initial_schema.sql
│   ├── 002_rbac_schema.sql
│   ├── 003_ticket_attachments.sql
│   ├── 004_assignment_sla.sql   # assigned_to, sla_due_at, resolved_at, closed_at
│   ├── 005_comments_history.sql # ticket_comments + ticket_history
│   ├── 006_login_attempts.sql   # rate-limit login
│   ├── 007_sla_working_hours.sql # holidays + working_minutes()/next_working_start()
│   ├── 008_account.sql          # remember_token, must_change_password, activity_log
│   ├── 009_kb.sql               # kb_articles + kb_templates (seed)
│   ├── 010_settings_notifications.sql # settings target SLA + notifications
│   ├── 011_change_requests.sql  # change_requests + items + history (header + rincian CR)
│   ├── 012_change_request_comments.sql # change_request_comments (diskusi CR)
│   ├── 013_simrs_auth.sql       # auth_source/external_id/jabatan/unit_kerja (login SIMRS)
│   ├── 014_divisions.sql        # master divisi + seed dari daftar lama & data existing
│   ├── 015_oncall_schedules.sql # jadwal oncall: tanggal + user (Minggu/libur boleh 2 orang)
│   ├── 016_change_request_pics.sql # multi-PIC CR (many-to-many, sinkron assigned_to)
│   ├── 017_dev_tasks.sql        # mini-todo SDLC internal + comments + history
│   ├── 018_dev_task_assignees.sql # assignee multi-person todo
│   ├── 019_dev_task_attachments.sql # multi-lampiran todo (10 file, 20MB)
│   ├── 020_drive.sql            # drive_folders + drive_files + drive_shares (IDEMPOTEN)
│   ├── 021_telegram.sql         # integrasi notifikasi Telegram
│   ├── 022_kb_shares.sql        # share artikel KB publik via token
│   ├── 023_meetings.sql         # meetings + meeting_attendees + meeting_notes (IDEMPOTEN)
│   ├── 024_announcements.sql    # pengumuman global + dismissal 24 jam (IDEMPOTEN)
│   ├── 025_user_division_override.sql # divisi helpdesk akun SIMRS bisa diubah via Profil (IDEMPOTEN)
│   ├── 026_ticket_cr_transfers.sql # tautan transfer tiket <-> CR + unique index (IDEMPOTEN)
│   └── 027_kb_visibility.sql     # visibilitas artikel Basis Solusi: semua user / tim divisi (IDEMPOTEN)
├── includes/
│   ├── auth.php            # Auth middleware & permission functions
│   ├── kb_auth.php         # Helper visibilitas artikel Basis Solusi
│   ├── drive_auth.php      # Helper Drive: canView/canEdit warisan + kuota + multi-upload
│   ├── simrs_auth.php      # Helper SIMRS: koneksi read-only, verify HMAC+bcrypt, profil pegawai
│   ├── cr_auth.php         # Helper CR: generateCrNumber/canViewCr/canActOnCr/upload
│   ├── transfer.php        # Helper transfer tiket <-> CR: permission, tautan, salin lampiran, tutup asal
│   ├── meeting_auth.php    # Helper rapat: token/URL, status, hak host/admin, query peserta & notulensi
│   ├── announcement.php    # Helper pengumuman: query aktif per user + render isi
│   ├── csrf.php            # CSRF token/verify
│   ├── env.php             # Loader .env minimal
│   ├── header.php          # Template + DataTables/Chart.js CDN
│   └── footer.php          # Template + datatables-grids.js/dashboard-charts.js/reports.js
├── assets/
│   ├── css/style.css
│   ├── vendor/qrcodejs/qrcode.min.js # Library QR lokal (tanpa CDN)
│   └── js/
│       ├── script.js
│       ├── announcement-modal.js # Tampilkan dialog pengumuman + dismissal 24 jam
│       ├── meeting-qr.js         # Render QR + salin link + share + download PNG
│       ├── datatables-grids.js   # DataTables tiket/users/divisi/workload
│       ├── dashboard-charts.js  # Chart.js + leaderboard fetch
│       └── reports.js           # Menu laporan fetch + analisa
└── docs/
    ├── drive-share-view-only-fix.md  # Laporan perbaikan bug share view Drive (end-to-end)
    └── img/                          # Screenshot tiap halaman (sebelum & sesudah perbaikan)
```

## Konfigurasi RBAC

Sistem menggunakan 3 role:

- **Administrator**: Akses penuh + Edit data + semua aksi + manajemen pengguna + hapus tiket/CR
- **Teknisi**: Tindak lanjut tiket/CR via tombol aksi (fleksibel open↔in_progress↔resolved↔closed, wajib catatan), tanpa Edit data
- **Pelapor**: Buat tiket/CR + lihat/komentar tiket/CR sendiri saja

## Login via SIMRS (opsional)

Helpdesk bisa memverifikasi user langsung ke database SIMRS (PostgreSQL, read-only):

1. Migrasi `013_simrs_auth.sql`, lalu isi `.env`:
   `SIMRS_DB_NAME` (cth `db_rswb_dummy`), `SIMRS_SECKEY` (Yii seckey SIMRS, wajib, jangan di-commit),
   opsional `SIMRS_DB_HOST/PORT/USER/PASS` (kosong = ikut `DB_*`).
2. Set `SIMRS_AUTH_ENABLED=true` setelah uji login 1 akun berhasil.
3. Perilaku: username yang ada di `loginpemakai_k` diverifikasi live (HMAC-SHA256 + bcrypt);
   sukses = dibuatkan baris `users` lokal otomatis sebagai **pelapor** (nama/divisi dari
   pegawai+ruangan, refresh tiap login, role tidak pernah ditimpa). Promosi admin/teknisi
   manual via Manajemen Pengguna (aksi Set Role). Nama & password user SIMRS ikut SIMRS,
   tetapi divisi helpdesk bisa disesuaikan sendiri lewat menu Profil (override lokal,
   tidak ditimpa saat login berikutnya). Akun lokal (mis. admin darurat) tetap bisa login seperti biasa.

## Fitur Baru

- Tindak lanjut terpisah dari Edit (`ticket_action.php`), audit `ticket_history` + `ticket_comments`
- Assignment teknisi + SLA jam kerja Senin–Sabtu 08:00–17:00 (`sla_due_at`, badge overdue, MTTR jam kerja)
- SLA respons ≤ 60 menit kerja (numerator/denominator, target 100%) + widget peringatan teknisi
- Menu Laporan eksekutif: KPI, analisa otomatis, tren, SLA respons/resolusi, breach list, kelola hari libur, export CSV/XLSX/PDF
- Modul akun: profil + ganti password, remember-me fungsional, wajib ganti password default, reset oleh admin, log aktivitas
- Basis Solusi: artikel solusi dengan rich-text editor (gambar/video) + visibilitas **Semua User** (default) atau **Tim Divisi** (hanya divisi tujuan + admin), template jawaban sekali klik di modal tindak lanjut (migrasi `027_kb_visibility.sql`)
- Komentar & catatan tindak lanjut tiket/CR/todo mendukung markdown + gambar (tempel atau unggah lewat toolbar; gambar tersimpan di `uploads/editor/`)
- Basis Solusi — Bagikan publik: admin/teknisi bisa membuat link token per artikel **Semua User** (`kb_share.php?token=…`) yang bisa dibaca tanpa login (hanya-lihat, `noindex`, permanen sampai dicabut; migrasi `022_kb_shares.sql`)
- Target SLA & respons jadi setting DB (diubah admin via menu Laporan, tanpa coding)
- Notifikasi in-app: bell + halaman, terpicu saat tiket dibuat/diubah
- PWA dasar: manifest + ikon + service worker (cache aset statis)
- DataTables server-side di semua tabel (fallback PHP bila CDN offline)
- Dashboard Chart.js per-role + leaderboard teknisi (skor cepat+banyak) & pelapor (bulanan)
- Change Request end-to-end (terpisah dari tiket): buat + tabel dinamis Jenis Perubahan (Penambahan/Perubahan/Design, 1–20 baris), daftar + API server-side, detail + tindak lanjut + diskusi/riwayat, edit/hapus admin, nomor CR-YYYYMM-XXXX anti-race, SLA jam kerja, notifikasi, widget dashboard + laporan + export
- Transfer dua arah tiket ↔ CR (`transfers.php` + `transfer_ticket.php` + `transfer_cr.php`, migrasi `026_ticket_cr_transfers.sql`): menu sidebar untuk admin/teknisi, daftar record yang bisa ditransfer + pencarian, form prefilled yang tetap bisa diedit, lampiran disalin (bukan dipindah), record asal otomatis closed + catatan history + status/PIC terkunci dari Edit/aksi, tautan silang di halaman detail, unique index mencegah transfer ganda
- Login via SIMRS (opsional, PostgreSQL): verifikasi live HMAC-SHA256+bcrypt replika SIMRS (read-only), JIT provisioning sebagai pelapor, divisi dari ruangan, promosi admin/teknisi manual, nama/password ikut SIMRS, divisi helpdesk bisa diubah via Profil (override lokal)
- Drive & Dokumen internal (`drive.php` + `drive_action.php` + `drive_download.php`, migrasi `020_drive.sql`): folder hierarkis maks 5 level + subfolder, upload multi-file (10 file/request, 50MB/file, 500MB/user), preview gambar/PDF, pencarian global, sharing privat/divisi/publik + share per-user (view/edit, menurun ke subfolder), download aman via cek hak, notifikasi saat di-share, audit `activity_log`
- Undangan Rapat Digital (`meetings.php` + `meeting_invite.php` + `meeting_room.php`, migrasi `023_meetings.sql`): buat rapat (admin/teknisi, host = pembuat), QR + link undangan yang bisa diacak/dinonaktifkan, form peserta publik tanpa login (nama/instalasi/bagian/ruangan wajib), absensi + export CSV, notulensi feed kolaboratif host + peserta via token pribadi, kunci registrasi/notulensi terpisah, undangan cetak/PDF A5, library QR lokal tanpa CDN
- Pengumuman Global (`announcements.php`, migrasi `024_announcements.sql`): admin membuat pengumuman rich-text (opsional berlaku sampai tanggal tertentu), pengumuman aktif tampil sebagai dialog ke seluruh user setelah login; user menutup dialog dan pengumuman tidak tampil lagi selama 24 jam per user (bisa aktif/nonaktif/hapus dari halaman admin)
- **Perbaikan bug (18 Okt 2026):** share Drive `view` kini benar-benar read-only — hak share paling spesifik menang (share `view` di folder mengalahkan `edit` warisan) dan share `view` eksplisit mengikat semua penerima, termasuk admin. Detail + screenshot: [`docs/drive-share-view-only-fix.md`](docs/drive-share-view-only-fix.md)
- Security: `.env`, CSRF semua POST, delete via POST, rate-limit login, session regenerate, ticket number anti-race

### Undangan Rapat Digital (QR + Absensi + Notulensi)

**Membuat rapat (admin/teknisi):** buka menu **Rapat → Buat Rapat**. Isi judul, agenda, tanggal/jam mulai, estimasi durasi, lokasi, dan link online opsional. Sistem membuat kode `MTG-YYYYMM-XXXX`, QR, dan link undangan. Host (pembuat rapat) atau admin dapat mengedit, mencetak undangan, mengunduh QR, menyalin/membagikan link, serta mengelola absensi dan notulensi. Teknisi non-host hanya dapat melihat detail dasar.

**Peserta (tanpa login):** scan QR atau buka `meeting_invite.php?t=…`, lalu isi **nama, instalasi, bagian, dan ruangan** (jabatan & no. HP opsional). Setelah terdaftar, peserta diarahkan ke `meeting_room.php?p=…`, yaitu link pribadi untuk membaca dan menulis notulensi. Link ini bersifat rahasia dan tidak dapat dipulihkan dari halaman publik, jadi minta peserta menyimpannya.

**Kontrol host/admin di halaman detail rapat:**

- **QR & link undangan** — salin, bagikan, unduh PNG, cetak/PDF A5, nonaktifkan/aktifkan kembali, atau acak token (QR/link lama langsung tidak berlaku).
- **Registrasi peserta** — buka/tutup form pendaftaran tanpa mengubah jadwal rapat.
- **Absensi** — ubah status peserta (Terdaftar/Hadir/Tidak Hadir), hapus peserta, cari berdasarkan nama/instalasi/bagian/ruangan, dan export CSV.
- **Notulensi** — feed catatan dari host/admin dan peserta terdaftar; host bisa menambah/menghapus catatan, mengunci notulensi peserta, dan menandai rapat selesai/dibatalkan/dibuka kembali.
- **Hapus permanen** — hanya admin, menghapus rapat beserta peserta dan notulensinya.

Halaman publik memakai `noindex, nofollow`, CSRF + honeypot pada form, dan notulensi peserta tidak dapat mengimpor gambar remote. QR dirender oleh library lokal `assets/vendor/qrcodejs/` sehingga tetap berfungsi tanpa akses CDN.

Migrasi:

```bash
psql -U postgres -d helpdesk_db -f migrations/023_meetings.sql
```

### Pengumuman Global (Dialog Setelah Login)

**Membuat pengumuman (admin):** buka menu **Mastering → Pengumuman**. Isi judul dan isi pengumuman (mendukung bold, list, link, dan gambar), tentukan tanggal **Berlaku Sampai** bila perlu, lalu simpan. Pengumuman yang aktif akan tampil sebagai dialog ke seluruh pengguna pada halaman berikutnya yang mereka buka setelah login.

**Perilaku dialog:** dialog dapat ditutup lewat tombol X atau **Mengerti**. Saat ditutup, sistem menyimpan dismissal 24 jam per pengguna per pengumuman (`announcement_dismissals`), sehingga pengumuman tidak muncul lagi selama 24 jam. Setelah 24 jam, bila pengumuman masih aktif dan belum kedaluwarsa, dialog akan tampil kembali. Admin dapat menonaktifkan atau menghapus pengumuman kapan saja; pengumuman yang kedaluwarsa otomatis tidak ditampilkan.

Migrasi:

```bash
psql -U postgres -d helpdesk_db -f migrations/024_announcements.sql
```

### Basis Solusi — Visibilitas Artikel

**Akses kelola:** admin dan teknisi. Pada form **Kelola Basis Solusi**, pilih **Akses Artikel**:

- **Semua User** (default): tampil untuk semua user yang login.
- **Tim Divisi**: pilih **Divisi Tujuan**; artikel hanya tampil untuk user dengan divisi tersebut (admin tetap melihat semua).

Daftar, kategori, pencarian, dan detail di `kb.php` otomatis memfilter artikel sesuai akses user. Artikel **Tim Divisi** tidak dapat dibagikan lewat link publik; mengubah artikel menjadi Tim Divisi otomatis mencabut link bagikan yang masih aktif.

Migrasi:

```bash
psql -U postgres -d helpdesk_db -f migrations/027_kb_visibility.sql
```

### Transfer Tiket ↔ Change Request

**Akses:** admin dan teknisi (pelapor tidak dapat melakukan transfer). Buka menu **Change Request → Transfer Tiket ↔ CR** (`transfers.php`), lalu pilih record dari daftar **Tiket → Change Request** atau **Change Request → Tiket**. Pencarian mencakup nomor, judul, aplikasi, modul, fitur, dan divisi/unit.

**Alur transfer:**

1. Form tujuan terisi otomatis dari record asal dan tetap bisa diedit sebelum disimpan.
2. Bila record asal punya lampiran, lampiran dapat disalin ke record tujuan (file asli tetap utuh, bukan dipindahkan).
3. Setelah disimpan, record baru dibuat di sisi tujuan dan record asal otomatis berstatus **closed** beserta catatan riwayat transfer.
4. Kedua record saling tertaut di halaman detail. Record asal bersifat arsip: aksi status/PIC dikunci dan hanya komentar yang diizinkan; status di halaman Edit juga dikunci `closed`.
5. Satu record asal hanya dapat menghasilkan satu record tujuan (dijaga unique partial index), sehingga double-submit/race condition tidak membuat transfer ganda.

Migrasi:

```bash
psql -U postgres -d helpdesk_db -f migrations/026_ticket_cr_transfers.sql
```

### Menambah Pengguna Baru

Masuk sebagai administrator, lalu jalankan query SQL:

```sql
INSERT INTO users (username, password, name, role, division)
VALUES ('newuser', 'hashed_password', 'Nama Lengkap', 'teknisi', 'IT Support');
```

Gunakan `password_hash('password', PASSWORD_BCRYPT)` untuk generate hash password.

## Perbaikan Bug — Share `view` pada Drive (18 Oktober 2026)

**Masalah:** penerima share `view` masih bisa menghapus file di folder yang dibagikan.

**Akar masalah:**
1. `getDriveShareForUser()` memakai aturan "hak tertinggi menang" — share `edit` di folder
   induk mengalahkan share `view` yang diberikan langsung di folder anak.
2. `canEditDrive()` selalu memberi role admin hak kelola tanpa memedulikan share eksplisit.
   Bukti audit: folder **"SOP"** dibagikan `view` ke Administrator, lalu Administrator
   berhasil menghapus file di dalamnya (`activity_log` 2026-10-10 12:06:25).

**Perbaikan (commit `9eec9c0`, `includes/drive_auth.php`):** hak paling spesifik menang
(share `view` langsung mengalahkan `edit` warisan; `edit` terdekat tetap bisa mengelola),
dan share `view` eksplisit mengikat semua penerima termasuk admin. Admin tetap superuser
default pada folder yang tidak di-share eksplisit ke dirinya. Laporan lengkap:
[`docs/drive-share-view-only-fix.md`](docs/drive-share-view-only-fix.md).

### Sebelum perbaikan (reproduksi bug)

1. Owner (teknisi) membuat folder **"Demo Bugfix Sharing"**, upload `Contoh-Panduan-SOP.txt`,
   lalu membagikan ke Administrator dengan permission **`view (baca)`** — flash
   "Folder dibagikan ke Administrator (view)." dan badge `view` tampil di daftar share.
2. Administrator membuka folder tersebut. **Tombol hapus (ikon tempat sampah), rename, panel
   upload, dan kontrol share tetap muncul** padahal permission-nya hanya `view`:

   <img src="docs/img/11-before-delete-button-visible.png" alt="Sebelum perbaikan: tombol hapus tetap muncul untuk penerima view" width="780">

3. Administrator klik tombol hapus → file **berhasil dihapus** oleh penerima `view`:

   <img src="docs/img/12-before-delete-success.png" alt="Sebelum perbaikan: file berhasil dihapus padahal share view" width="780">

### Setelah perbaikan (verifikasi end-to-end per halaman)

1. **Login** semua aktor (`login.php`):

   <img src="docs/img/01-login.png" alt="Halaman login" width="780">

2. **Drive root owner** (`drive.php`) — panel "Folder baru di Root":

   <img src="docs/img/02-drive-root-owner.png" alt="Drive root owner" width="780">

3. **Folder dibuat** — flash "Folder ... dibuat.":

   <img src="docs/img/03-folder-created.png" alt="Folder berhasil dibuat" width="780">

4. **Folder owner + file** — panel upload dan tombol Lihat/Unduh/rename/hapus untuk owner:

   <img src="docs/img/04-owner-folder-with-file.png" alt="Folder owner dengan file" width="780">

5. **Bagikan `view`** — owner membagikan ke Administrator dengan permission `view (baca)`:

   <img src="docs/img/05-share-view-admin.png" alt="Share view ke admin" width="780">

6. **Drive root penerima** — folder tampil di daftar penerima:

   <img src="docs/img/06-recipient-drive-root.png" alt="Drive root penerima" width="780">

7. **Folder penerima (view-only)** — tanpa tombol hapus/rename/upload; panel share read-only;
   badge `view` konsisten dengan hak yang berlaku:

   <img src="docs/img/07-recipient-view-only-folder.png" alt="Folder view-only tanpa tombol kelola" width="780">

8. **Percobaan hapus via POST (bypass UI)** — server menolak dengan flash
   **"Anda tidak boleh menghapus file ini."** dan file tetap ada:

   <img src="docs/img/08-delete-blocked-flash.png" alt="Hapus ditolak server" width="780">

9. **Lihat/unduh tetap boleh** — hak `view` = baca (`drive_download.php`):

   <img src="docs/img/09-recipient-preview.png" alt="Preview file tetap boleh" width="780">

10. **Kasus live folder "SOP" #5** — Administrator yang di-share `view` pada folder milik
    user lain hanya melihat aksi baca:

    <img src="docs/img/10-live-sop-view-only.png" alt="Kasus live SOP view-only" width="780">

11. **Regresi owner/admin tanpa share** — owner (dan admin tanpa share eksplisit) tetap bisa
    upload/rename/hapus file miliknya; **pembersihan** folder demo dilakukan oleh owner:

    <img src="docs/img/13-cleanup-folder-deleted.png" alt="Folder demo dibersihkan" width="780">

### Matriks hasil pengujian

| # | Skenario | canView | canEdit | Hasil |
|---|---|---|---|---|
| 1 | Share `view` langsung di folder | true | false | ✅ PASS |
| 2 | Share `edit` di ancestor + `view` langsung di folder | true | false | ✅ PASS |
| 3 | Share `edit` di ancestor, tanpa share lebih dekat | true | true | ✅ PASS |
| 4 | Share `view` di ancestor + `edit` langsung di folder | true | true | ✅ PASS |
| 5 | Share `view` di ancestor, folder anak tanpa share | true | false | ✅ PASS |
| 6 | Admin tanpa share (folder milik orang lain) | true | true | ✅ PASS |
| 7 | Admin + share `view` langsung | true | false | ✅ PASS |
| 8 | Admin + share `view` warisan | true | false | ✅ PASS |
| 9 | Owner folder | true | true | ✅ PASS |
| 10 | Live: admin + share `view` pada folder "SOP" #5 | true | false | ✅ PASS |
| 11 | E2E HTTP: POST `file_delete` oleh penerima `view` | — | ditolak (flash error, file tetap ada) | ✅ PASS |
| 12 | E2E HTTP: owner/admin tanpa share hapus file sendiri | — | berhasil | ✅ PASS |

## Kontribusi

Silakan fork dan kirim pull request. Semua kontribusi sangat diapresiasi!

## Lisensi

MIT License
