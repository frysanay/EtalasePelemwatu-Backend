# EtalasePelemwatu — Backend API

Repository backend REST API terpisah untuk **EtalasePelemwatu** berbasis **Laravel 13 (PHP 8.3)** dan **Laravel Sanctum**, mendukung database **PostgreSQL**, **MySQL/MariaDB**, maupun **SQLite**, serta siap di-deploy melalui **Docker** ke **Render** atau **Railway**.

---

## Struktur Utama Backend

- `app/Http/Controllers/API/` — Controller REST API (Auth Admin, Auth & Profil Warga, Potensi, Review, Kategori, Galeri, Perangkat Desa, Profil Desa, Statistik, Upload, Export CSV, Maintenance).
- `app/Services/` — Layanan optimasi gambar (`ImageOptimizer`), penyimpanan media (`MediaStorage`), OTP sandi (`WargaPasswordOtpService`), backup (`MysqlDumpRunner`).
- `config/cors.php` — Konfigurasi CORS untuk akses dari domain frontend terpisah.
- `database/migrations/` & `database/schema.sql` — Migrasi skema database dan ekspor DDL SQL (`schema.sql`).
- `Dockerfile`, `docker/entrypoint.sh`, `render.yaml` — Konfigurasi container produksi siap deploy.

---

## Endpoint Utama

### Publik & Health
- `GET /` — Informasi ringkas status backend API.
- `GET /up` — Health check aplikasi.
- `GET /api/status` — Status API JSON (`{"status": "success", ...}`).
- `GET /api/profil-desa` — Informasi profil desa publik.
- `GET /api/potensi` & `GET /api/potensi/{id}` — Katalog dan detail potensi terverifikasi (`approved`).
- `POST /api/potensi` — Pendaftaran potensi baru (`pending`).
- `GET /api/categories` — Daftar kategori potensi.
- `GET /api/galeri` — Foto galeri kegiatan desa.
- `GET /api/perangkat-desa` — Daftar perangkat desa.
- `GET /api/stats/public` — Statistik jumlah UMKM aktif publik.
- `GET /api/settings/logo` — URL logo resmi desa.

### Autentikasi & Warga (`auth:sanctum`)
- `POST /api/login` — Login admin (rate limit: 5x/menit).
- `POST /api/warga/register`, `POST /api/warga/login` — Registrasi & login warga.
- `POST /api/warga/forgot-password`, `POST /api/warga/forgot-password/verify-otp`, `POST /api/warga/reset-password` — Pemulihan kata sandi warga via OTP email.
- `GET /api/warga/profile`, `POST /api/warga/profile`, `PUT /api/warga/password` — Pengelolaan profil & sandi warga.
- `GET /api/warga/potensi`, `POST /api/warga/potensi/{id}`, `POST /api/warga/potensi/{id}/request-deletion` — Pengelolaan potensi milik warga.
- `GET /api/warga/notifikasi`, `POST /api/warga/notifikasi/baca` — Notifikasi hasil peninjauan admin.

### Administrator (`auth:sanctum`, `role:admin`)
- `POST /api/potensi/{id}/review` — Setujui / tolak pendaftaran potensi.
- `GET /api/admin/deletion-requests`, `POST /api/admin/deletion-requests/{id}/approve|reject` — Permohonan hapus potensi.
- `GET|PUT /api/admin/profil-desa` — Pengelolaan profil & informasi desa.
- `POST|PUT|DELETE /api/galeri` & `POST|DELETE /api/perangkat-desa` — Pengelolaan galeri dan perangkat desa.
- `GET /api/admin/warga` — Daftar akun warga.
- `GET /api/admin/export/potensi` — Ekspor data potensi ke CSV.
- `GET|PUT /api/admin/maintenance` — Pengaturan mode pemeliharaan.

---

## Menjalankan Secara Lokal

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan serve
```

Menjalankan automated tests & code style check:
```bash
php artisan test
vendor/bin/pint --test
```

---

## Deploy ke Render (Docker + PostgreSQL Gratis)

Repository sudah menyertakan `Dockerfile`, `docker/entrypoint.sh`, dan `render.yaml`:
1. Push repository ini ke GitHub (visibilitas **Public**).
2. Buka [dashboard.render.com](https://dashboard.render.com) -> **New +** -> **Blueprint** -> pilih repo ini -> **Apply**.
3. Atur atau periksa environment variable di Render (terutama `ADMIN_EMAIL`, `ADMIN_PASSWORD`, dan `CORS_ALLOWED_ORIGINS` sesuai domain frontend Anda).
4. Setelah deploy selesai, uji `GET /up`, `GET /api/status`, dan `GET /api/potensi`.
