# Panduan: Update dari GitHub → Test → Jalankan di Docker

Alur kerja harian untuk menarik perubahan terbaru, memastikan semuanya aman lewat test,
lalu menjalankan aplikasi di Docker. Semua perintah dijalankan dari folder project
(`C:\laragon\www\dx_aiss_central_dashboard`) memakai **Git Bash**.

```
cek pembaruan ─► simpan kerja lokal ─► tarik / merge ─► selesaikan konflik
      ─► test (DB terpisah) ─► commit ─► build ulang Docker ─► migrate ─► verifikasi
```

---

## 1. Cek apakah ada pembaruan di GitHub

`git fetch` hanya **mengunduh** info commit terbaru dari GitHub tanpa mengubah file kamu.
Aman dijalankan kapan saja.

```bash
git fetch --all --prune
```

Lalu bandingkan:

```bash
# Posisi branch saat ini terhadap remote-nya ([ahead N] / [behind N])
git status -sb

# Commit di remote yang BELUM ada di lokal (branch yang sama)
git log --oneline HEAD..@{u}

# Commit di branch lain yang belum ada di branch kamu
git log --oneline HEAD..origin/main
git log --oneline HEAD..origin/fix/per-line-production-sync

# Branch remote yang paling baru di-update
git for-each-ref --sort=-committerdate refs/remotes \
  --format='%(committerdate:short) %(refname:short) %(subject)' | head
```

Cara membaca:
- `ahead 9` → ada 9 commit lokal yang belum di-push.
- `behind 3` → ada 3 commit di remote yang belum kamu tarik.
- Output `git log HEAD..X` kosong → tidak ada yang baru dari X.

Melihat file apa saja yang akan berubah sebelum menarik:

```bash
git diff --stat HEAD...origin/fix/per-line-production-sync
```

---

## 2. Simpan pekerjaan lokal yang belum di-commit

Kalau `git status` menunjukkan file berstatus `M` (modified), simpan dulu supaya
merge tidak tercampur dengan pekerjaan setengah jadi:

```bash
git stash push -m "wip sebelum merge"
git stash list            # pastikan tersimpan
```

> `git stash` hanya menyimpan file yang **sudah di-track**. File baru (`??`, untracked)
> tetap di folder dan tidak ikut. Pakai `git stash push -u` kalau mau ikut disimpan.

---

## 3. Tarik / merge perubahan

**Branch yang sama** (rekan push ke branch yang sedang kamu pakai):

```bash
git pull --no-rebase
```

**Branch lain** (mis. menggabungkan fitur dari `fix/per-line-production-sync`):

```bash
git merge --no-edit origin/fix/per-line-production-sync
```

Kalau keluar `Automatic merge failed; fix conflicts`, lanjut ke langkah 4.
Kalau tidak, langsung ke langkah 5.

---

## 4. Menyelesaikan konflik

Lihat file yang konflik (status `UU`):

```bash
git diff --name-only --diff-filter=U
git diff <file>           # tampilkan bagian yang bentrok
```

Di dalam file, bagian konflik ditandai seperti ini:

```
<<<<<<< HEAD
   versi branch kamu
=======
   versi yang masuk (incoming)
>>>>>>> origin/fix/per-line-production-sync
```

Pilihan penyelesaian:

| Situasi | Perintah |
|---|---|
| Pakai versi incoming seluruhnya | `git checkout --theirs <file>` |
| Pakai versi kamu seluruhnya | `git checkout --ours <file>` |
| Gabungkan manual | Edit file, hapus penanda `<<<<<<<`, `=======`, `>>>>>>>` |

Setelah itu tandai sudah selesai, lalu pastikan tidak ada penanda yang tertinggal:

```bash
git add <file>
git grep -n -E "^(<<<<<<<|>>>>>>>)"     # harus kosong
php -l <file.php>                        # cek syntax PHP
```

> **Tips memilih:** baca kedua versi dulu. Contoh di merge 22 Des 2026: kedua sisi sama-sama
> menambahkan dukungan shift malam, tapi versi incoming lebih lengkap (`run(?Carbon $now)`
> bisa dites, `workHourAt()` public). Jadi `--theirs` adalah pilihan yang tepat.
> Jangan menebak. Kalau ragu, gabungkan manual.

Jangan commit dulu. Jalankan test (langkah 5).

---

## 5. Menjalankan test dengan aman (database terpisah)

### Kenapa harus database terpisah?

`phpunit.xml` **tidak** mengganti database, jadi `php artisan test` tanpa pengaturan
akan memakai database dari `.env` (`db_aiss` di Laragon). Test saat ini memakai
`DatabaseTransactions` (perubahan di-rollback), tapi kalau suatu saat ada test yang memakai
`RefreshDatabase`, **seluruh tabel `db_aiss` akan dihapus**. Selalu arahkan test ke
`db_aiss_test`.

Test juga **tidak bisa** memakai SQLite karena query memakai fungsi khusus MySQL
(mis. `FIELD()`). Jadi kita pakai MySQL di container Docker (`aiss_db`, port **3307**).

### Persiapan (sekali saja)

Container `aiss_db` harus jalan (`docker compose up -d db`), lalu:

```bash
# Buat database test
docker exec aiss_db mysql -uroot -proot -e \
  "CREATE DATABASE IF NOT EXISTS db_aiss_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# Isi struktur + data seeder (test butuh line, shift, jam kerja, pattern, dll)
DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=db_aiss_test DB_USERNAME=root DB_PASSWORD=root \
  php artisan migrate:fresh --seed --force
```

> Ulangi `migrate:fresh --seed` kalau ada migration atau seeder baru dari hasil merge.

### Jalankan test

```bash
DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=db_aiss_test DB_USERNAME=root DB_PASSWORD=root \
  php artisan test
```

Hasil yang diharapkan:

```
Tests:    46 passed (182 assertions)
```

Menjalankan satu file test saja:

```bash
DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=db_aiss_test DB_USERNAME=root DB_PASSWORD=root \
  php artisan test --filter=NightShiftProcessingTest
```

| Gejala | Penyebab |
|---|---|
| Test diam lama tanpa output | MySQL tujuan mati, test menunggu koneksi. Cek `docker compose ps` |
| `Table 'db_aiss_test.xxx' doesn't exist` | Belum `migrate:fresh --seed` |
| Banyak test `skipped` | Seeder belum dijalankan (data line / shift kosong) |

---

## 6. Commit merge, lalu kembalikan pekerjaan lokal

```bash
git commit --no-edit        # commit hasil merge
git stash pop               # kembalikan pekerjaan dari langkah 2
```

Kalau `stash pop` konflik, selesaikan seperti langkah 4. Setelah beres:

```bash
git reset                   # keluarkan file dari staging (perubahan tetap ada)
git stash drop              # stash tidak otomatis terhapus saat pop konflik
```

---

## 7. Docker: gambaran setup

| Service | Container | Fungsi | Port |
|---|---|---|---|
| `app` | `aiss_app` | Laravel + Apache (PHP 8.4) | http://localhost:8000 |
| `scheduler` | `aiss_scheduler` | `php artisan schedule:work`: sync produksi & sensor tiap menit | - |
| `db` | `aiss_db` | MySQL 8.0 | `localhost:3307` (3307 supaya tidak bentrok dengan MySQL Laragon) |

File penting:

| File | Isi |
|---|---|
| `Dockerfile` | Stage 1 build aset Vite (Node 20), stage 2 PHP 8.4 + Apache + composer |
| `docker-compose.yml` | Definisi 3 service, volume DB, dan mount share SMB |
| `.dockerignore` | File yang tidak masuk image (`.env`, `vendor`, `node_modules`, `tests`, ...) |
| `docker/apache-vhost.conf` | DocumentRoot ke `public/` |
| `docker/php.ini` | Timezone, memory, upload, opcache |
| `docker/mysql-init/*.sql` | Dump DB, otomatis di-import saat volume DB **pertama kali** dibuat (tidak di-commit) |
| `config/network_paths.php` | Membaca `NETWORK_PATH_MAP` |
| `app/Support/NetworkPath.php` | `resolve()` menerjemahkan path Windows ke folder mount Linux |

### Bagaimana scheduler membaca file dari PC pokayoke / kanban?

Tabel `lines` menyimpan path Windows, mis. `\\192.168.250.5\Users\...`. Linux di dalam
container tidak mengenal path itu, jadi:

1. `docker-compose.yml` me-mount share SMB tiap PC sebagai volume `cifs` (read-only):
   `//192.168.250.5/Users` → `/mnt/smb-5`.
2. Env `NETWORK_PATH_MAP` di service `scheduler` berisi peta
   `\\192.168.250.5\Users=/mnt/smb-5;...`.
3. `NetworkPath::resolve()` mengubah `\\192.168.250.5\Users\2026\12\22\...` menjadi
   `/mnt/smb-5/2026/12/22/...`.
4. Di Laragon (Windows) `NETWORK_PATH_MAP` kosong, jadi path dipakai apa adanya. Perilaku lama tidak berubah.

> Menambah PC / line baru: tambahkan volume `smb_xxx` + mount di service `scheduler`,
> tambahkan pasangan di `NETWORK_PATH_MAP`, isi `SMB_xxx_USER/PASS` di `.env`.

---

## 8. Setup Docker dari nol (PC baru)

1. **Install** Docker Desktop (WSL2 backend), pastikan `docker version` dan
   `docker compose version` jalan.
2. **Clone & siapkan `.env`**
   ```bash
   git clone git@github.com:nahdnob/dx_aiss_central_dashboard.git
   cd dx_aiss_central_dashboard
   cp .env.example .env
   ```
   Isi `APP_KEY` (lihat langkah 5 di bawah) dan bagian `# ── Docker` (`SMB_*_USER/PASS`).
   `DB_HOST/DB_DATABASE/...` **tidak perlu diubah**: `docker-compose.yml` menimpanya
   (`DB_HOST=db`, user `aiss`).
3. **Siapkan data awal (opsional)**: taruh dump di `docker/mysql-init/db_aiss.sql`.
   Tanpa dump, DB kosong dan diisi lewat migrate + seed (langkah 6).
4. **Build & jalankan**
   ```bash
   docker compose up -d --build
   docker compose ps          # db harus (healthy), app & scheduler Up
   ```
5. **APP_KEY** (kalau `.env` belum punya):
   ```bash
   docker exec aiss_app php artisan key:generate --show
   ```
   Salin hasilnya ke `APP_KEY=` di `.env`, lalu `docker compose restart app scheduler`.
   (`.env` di-mount read-only, jadi `key:generate` tidak bisa menulis langsung.)
6. **Migrasi DB**
   ```bash
   docker exec aiss_app php artisan migrate --force
   # DB kosong tanpa dump? tambahkan seeder:
   docker exec aiss_app php artisan db:seed --force
   ```
7. Buka http://localhost:8000.

---

## 9. Update Docker setelah menarik kode baru

Container **tidak** otomatis memakai kode baru. Kode di-copy ke image saat build, jadi:

```bash
docker compose up -d --build                    # build ulang image & restart container
docker exec aiss_app php artisan migrate --force   # jalankan migration baru (kalau ada)
docker exec aiss_app php artisan optimize:clear    # bersihkan cache config/route/view
```

Cek dulu apakah ada migration yang belum jalan:

```bash
docker exec aiss_app php artisan migrate:status | grep -i pending
```

> Migration index pada tabel besar butuh waktu. Contoh: index `sensor_histories` (±360 ribu baris)
> butuh ±22 detik.

---

## 10. Verifikasi

```bash
# Web merespons?
curl -s -o /dev/null -w "HTTP %{http_code}\n" http://localhost:8000/      # HTTP 200

# Semua container sehat?
docker compose ps

# Share SMB ter-mount? (MSYS_NO_PATHCONV wajib di Git Bash, lihat troubleshooting)
MSYS_NO_PATHCONV=1 docker exec aiss_scheduler sh -c \
  'for d in /mnt/smb-5 /mnt/smb-82 /mnt/smb-105 /mnt/smb-182; do printf "%s: " $d; ls $d | head -1; done'

# Scheduler berjalan?
docker logs --since 5m aiss_scheduler

# Log Laravel
docker exec aiss_app tail -50 storage/logs/laravel.log
```

---

## 11. Perintah Docker sehari-hari

| Kebutuhan | Perintah |
|---|---|
| Start semua | `docker compose up -d` |
| Stop semua (data DB tetap) | `docker compose down` |
| Restart satu service | `docker compose restart scheduler` |
| Lihat log live | `docker compose logs -f app` |
| Masuk ke shell container | `docker exec -it aiss_app bash` |
| Jalankan artisan | `docker exec aiss_app php artisan <perintah>` |
| Masuk MySQL | `docker exec -it aiss_db mysql -uroot -proot db_aiss` |
| Backup DB | `docker exec aiss_db mysqldump -uroot -proot db_aiss > backup.sql` |
| Koneksi dari HeidiSQL/DBeaver | host `127.0.0.1`, port `3307`, user `root` / `root` |

> ⚠️ `docker compose down -v` **menghapus volume DB** (semua data hilang, dump di
> `mysql-init` akan di-import ulang saat start berikutnya). Jangan pakai `-v` kecuali memang mau reset.

---

## 12. Memindahkan data dari Docker ke PC lain (Laragon)

### a. Export di PC yang menjalankan Docker

```bash
bash docker/export-db.sh
# → backups/db_aiss_20261222_1547.sql  (±44 MB)
```

Isi dump:
- Struktur **semua** tabel, plus data master, produksi (`product_ins/outs/summaries`),
  sensor (`sensor_histories/summaries`, termasuk pembacaan NG), user, SOP, mesin, dll.
- Tabel teknis **tanpa data**: `cache`, `cache_locks`, `sessions`, `jobs`, `job_batches`,
  `failed_jobs`, `password_reset_tokens`, `activity_logs`. Isinya tidak berguna di PC lain,
  dan sesi/lock dari Docker justru bisa mengganggu.
- `--single-transaction` membuat snapshot konsisten tanpa mengunci tabel, jadi scheduler
  tetap jalan selama export.

Folder `backups/` ada di `.gitignore`, jadi dump tidak ikut ter-commit. Pindahkan file ke PC lain
lewat flashdisk atau share folder.

**File upload juga perlu dibawa.** SOP, DASG, risk assessment, foto mesin dan user tidak ada
di database, tapi di folder `storage/app/public/` (±130 MB). Salin seluruh folder itu ke
folder yang sama di PC tujuan.

### b. Import di PC tujuan (Laragon)

1. Clone project dan `composer install`, `npm install && npm run build`, `cp .env.example .env`,
   `php artisan key:generate` (atau salin `APP_KEY` dari PC asal).
2. Start Laragon (Apache + MySQL).
3. Buat database dan import (Git Bash, di folder project):
   ```bash
   MYSQL=$(ls /c/laragon/bin/mysql/*/bin/mysql.exe | head -1)
   "$MYSQL" -uroot -e "CREATE DATABASE db_aiss CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   "$MYSQL" -uroot db_aiss < backups/db_aiss_20261222_1547.sql
   ```
   Atau lewat HeidiSQL: buat database `db_aiss`, lalu *File → Run SQL file...* pilih file dump.
   > Kalau `db_aiss` sudah ada dan mau ditimpa: dump berisi `DROP TABLE IF EXISTS`, jadi tabel
   > lama terganti. Backup dulu kalau isinya penting.
4. Atur `.env` ke MySQL Laragon:
   ```
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=db_aiss
   DB_USERNAME=root
   DB_PASSWORD=
   ```
   Biarkan bagian `SMB_*` kosong (Laragon membaca share Windows langsung).
5. Salin `storage/app/public/` dari PC asal, lalu:
   ```bash
   php artisan storage:link
   php artisan migrate --force     # harusnya "Nothing to migrate"
   php artisan optimize:clear
   ```
6. Buka aplikasi lewat URL Laragon. Login memakai user yang sama dengan di Docker.

### c. Cek hasil import

```bash
"$MYSQL" -uroot db_aiss -e 'SELECT (SELECT COUNT(*) FROM `lines`) line_, (SELECT COUNT(*) FROM users) user_, (SELECT COUNT(*) FROM sensor_histories) sensor, (SELECT COUNT(*) FROM product_ins) prod_in;'
```

Bandingkan dengan sumber (`docker exec aiss_db mysql -uroot -proot db_aiss -e '...'`). Selisih
kecil di tabel sensor/produksi wajar karena scheduler terus menambah data setelah export.

> ⚠️ Kalau PC tujuan juga menjalankan **scheduler** (`php artisan schedule:work`) dan bisa
> mengakses PC pokayoke/kanban, data akan terus bertambah di sana secara terpisah. Kedua
> database tidak saling sinkron; dump hanyalah salinan pada satu titik waktu.

---

## 13. Troubleshooting

| Masalah | Penyebab & solusi |
|---|---|
| `ls: cannot access 'C:/Program Files/Git/mnt/...'` | Git Bash mengubah path `/mnt/...` jadi path Windows. Awali perintah dengan `MSYS_NO_PATHCONV=1` |
| Halaman masih tampilan lama setelah pull | Lupa `docker compose up -d --build` |
| Error `Table ... doesn't exist` / kolom hilang | Lupa `php artisan migrate --force` di container |
| Volume SMB gagal mount | Cek `SMB_*_USER/PASS` di `.env`, PC tujuan menyala, dan ping ke IP-nya. Setelah ubah `.env`: `docker compose down && docker compose up -d` (volume cifs dibuat ulang) |
| Port 3306/8000 sudah dipakai | Ubah sisi kiri mapping `ports` di `docker-compose.yml` (mis. `"8080:80"`) |
| Perubahan `.env` tidak terbaca | `docker compose restart app scheduler`, lalu `php artisan optimize:clear` |
| Test menggantung | Lihat tabel di langkah 5 |
