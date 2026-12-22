#!/usr/bin/env bash
# Export database dari container Docker (aiss_db) untuk dipakai di PC lain (Laragon / Docker).
#
# Isi dump:
#   - Struktur SEMUA tabel
#   - Data semua tabel, KECUALI tabel teknis yang tidak berguna di PC lain
#     (cache, session, antrian job, log aktivitas): hanya strukturnya.
#
# Pakai (dari folder project, Git Bash):
#   bash docker/export-db.sh
# Hasil:
#   backups/db_aiss_<tanggal-jam>.sql
set -euo pipefail

CONTAINER=aiss_db
DB=db_aiss
OUT_DIR=backups
OUT="$OUT_DIR/${DB}_$(date +%Y%m%d_%H%M).sql"

# Tabel yang datanya tidak dibawa (strukturnya tetap)
SKIP_DATA=(cache cache_locks sessions jobs job_batches failed_jobs password_reset_tokens activity_logs)

mkdir -p "$OUT_DIR"

IGNORE=()
for t in "${SKIP_DATA[@]}"; do IGNORE+=("--ignore-table=$DB.$t"); done

# --single-transaction: snapshot konsisten tanpa mengunci tabel (scheduler tetap jalan)
OPTS=(--single-transaction --no-tablespaces --set-gtid-purged=OFF --default-character-set=utf8mb4)

echo "1/2 Struktur + data ..."
docker exec "$CONTAINER" mysqldump -uroot -proot "${OPTS[@]}" --routines --triggers \
    "${IGNORE[@]}" "$DB" 2>/dev/null > "$OUT"

echo "2/2 Struktur tabel teknis (tanpa data) ..."
docker exec "$CONTAINER" mysqldump -uroot -proot "${OPTS[@]}" --no-data \
    "$DB" "${SKIP_DATA[@]}" 2>/dev/null >> "$OUT"

# Dump yang terpotong tidak punya baris penutup ini
tail -1 "$OUT" | grep -q "Dump completed" || { echo "GAGAL: dump tidak lengkap ($OUT)"; exit 1; }

echo "Selesai: $OUT ($(du -h "$OUT" | cut -f1))"
