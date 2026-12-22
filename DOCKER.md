# Panduan Menjalankan Aplikasi dengan Docker

Setup Docker ini mencakup **6 layanan terintegrasi**:
- **`frontend`** (`Nginx` + build production **Vue 3 / Vite**): berjalan di **`http://localhost:8084`** (`FRONTEND_PORT=8084`).
- **`backend-web`** (`Nginx` HTTP proxy untuk Laravel): berjalan di **`http://localhost:8083`** (`BACKEND_PORT=8083`), melayani `/api/*`, `/up`, dan `/storage/*`.
- **`backend`** (`PHP 8.4-FPM` + Laravel 12): dilengkapi ekstensi PHP lengkap (`gd`, `zip`, `intl`, `pdo_mysql`, `mbstring`, `exif`, `pcntl`, `bcmath`, `xml`, `opcache`, `sockets`) serta `mariadb-client`.
- **`queue`**: menjalankan `php artisan queue:work` untuk antrean job.
- **`scheduler`**: menjalankan `php artisan schedule:work` untuk penjadwalan job mingguan/harian.
- **`db`** (`MySQL 8.0`): database **`digits`** persisten (`utf8mb4_unicode_ci`) di volume `mysql_data`.

---

## 1. Menjalankan Pertama Kali

```bash
# Jika belum ada .env root (sudah disediakan default dari .env.docker.example):
# cp .env.docker.example .env

# Build & jalankan seluruh container
docker compose up -d --build
```

- **Frontend**: `http://localhost:8084`
- **Backend API & Health**: `http://localhost:8083/api` & `http://localhost:8083/up`
- **Database MySQL**: host `127.0.0.1`, port `3307`, database `digits`, user `digits`, password `digits_123`

*(Untuk DB kosong pertama kali yang butuh user & role awal, jalankan `docker compose exec backend php artisan db:seed --force` atau set `RUN_SEED=true` sebelum boot pertama lalu kembalikan ke `false`.)*

---

## 2. Perintah Harian yang Berguna

- **Cek status & health container**:
  ```bash
  docker compose ps
  ```
- **Lihat log**:
  ```bash
  docker compose logs -f backend backend-web frontend
  ```
- **Jalankan artisan / seeder manual**:
  ```bash
  docker compose exec backend php artisan migrate --force
  docker compose exec backend php artisan db:seed --force
  ```
- **Import dump SQL ke DB `digits`**:
  ```bash
  docker compose exec -T db mysql -udigits -pdigits_123 digits < backup.sql
  docker compose exec backend php artisan migrate --force
  ```
- **Backup SQL dari DB `digits`**:
  ```bash
  docker compose exec db mysqldump -udigits -pdigits_123 digits > backup_digits.sql
  ```
- **Matikan container** (data MySQL & storage upload tetap aman di volume):
  ```bash
  docker compose down
  ```

---

## 3. Mode Development (Hot Reload Vite + PHPUnit)

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```
- Vite dev server aktif di **`http://localhost:5173`** mengarah ke backend **`http://localhost:8083/api`**.
- Menjalankan test backend di container dev:
  ```bash
  docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend php artisan test
  ```

---

## 4. Deployment Production (VPS + Domain HTTPS)

1. Pada `.env` root, sesuaikan:
   - `APP_URL=https://apits.gentz.me` (domain backend)
   - `VITE_API_URL=https://apits.gentz.me/api`
   - `APP_KEY=` isi key permanen (`docker compose run --rm backend php artisan key:generate --show`)
   - Gunakan password `DB_PASSWORD` dan `DB_ROOT_PASSWORD` yang kuat.
2. Arahkan reverse proxy domain **frontend** ke `http://127.0.0.1:8084` dan domain **backend** ke `http://127.0.0.1:8083` (dengan upload limit >= `64M`).
