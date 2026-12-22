# Panduan Menjalankan Aplikasi dengan Docker

Setup Docker ini mencakup **5 layanan terintegrasi**:
- **`web`** (`Nginx` + build production **Vue 3 / Vite**): melayani frontend sekaligus meneruskan `/api/*`, `/up`, dan `/storage/*` pada satu port (`http://localhost:8080`).
- **`backend`** (`PHP 8.4-FPM` + Laravel 12): dilengkapi seluruh ekstensi PHP yang dibutuhkan (`gd`, `zip`, `intl`, `pdo_mysql`, `mbstring`, `exif`, `pcntl`, `bcmath`, `xml`, `opcache`, `sockets`) serta `mariadb-client`.
- **`queue`**: menjalankan `php artisan queue:work` untuk antrean job.
- **`scheduler`**: menjalankan `php artisan schedule:work` untuk penjadwalan job mingguan/harian.
- **`db`** (`MySQL 8.0`): database persisten (`utf8mb4_unicode_ci`) di volume `mysql_data`.

---

## 1. Menjalankan Pertama Kali

```bash
# 1. Salin konfigurasi environment Docker
cp .env.docker.example .env

# 2. (Opsional untuk DB baru) Aktifkan seed user & role bawaan hanya pada run pertama:
#    Ubah RUN_SEED=true di .env, lalu kembalikan ke false setelah selesai.

# 3. Build & jalankan seluruh container
docker compose up -d --build
```

Akses aplikasi di **`http://localhost:8080`** (port host dapat diubah lewat `APP_PORT` di `.env`).

---

## 2. Perintah Harian yang Berguna

- **Cek status & health container**:
  ```bash
  docker compose ps
  ```
- **Lihat log backend / web / database**:
  ```bash
  docker compose logs -f backend web
  ```
- **Jalankan seeder / artisan command secara manual**:
  ```bash
  docker compose exec backend php artisan db:seed --force
  docker compose exec backend php artisan migrate --force
  ```
- **Import dump SQL lama ke MySQL Docker** (misal dari database server lama):
  ```bash
  docker compose exec -T db mysql -u"$DB_USERNAME" -p"$DB_PASSWORD" "$DB_DATABASE" < backup.sql
  docker compose exec backend php artisan migrate --force
  ```
- **Backup SQL dari MySQL Docker**:
  ```bash
  docker compose exec db mysqldump -uworkhub -pworkhub_secret ts_db > backup_ts_db.sql
  ```
- **Matikan container** (data MySQL & upload storage tetap aman di named volume):
  ```bash
  docker compose down
  ```

---

## 3. Menjalankan Mode Development (Hot Reload Vite + PHPUnit)

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```
- Vite dev server aktif di **`http://localhost:5173`** dengan API tetap mengarah ke backend container melalui port `8080`.
- Untuk menjalankan test backend di container dev:
  ```bash
  docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend php artisan test
  ```

---

## 4. Deployment Production (VPS + Domain HTTPS)

1. Pada `.env` root, sesuaikan:
   - `APP_URL=https://app.genzdev.web.id`
   - `APP_KEY=` isi key permanen (`docker compose run --rm backend php artisan key:generate --show`)
   - Gunakan password `DB_PASSWORD` dan `DB_ROOT_PASSWORD` yang kuat.
   - `VITE_API_URL=/api` tetap memakai path relatif sehingga tidak terkendala CORS.
2. Arahkan reverse proxy host (Nginx / Caddy / Cloudflare Tunnel) ke `http://127.0.0.1:8080` (`APP_PORT`) dan pastikan upload limit proxy >= `64M`.
