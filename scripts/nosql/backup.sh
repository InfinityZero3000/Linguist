#!/usr/bin/env bash
# Backup MongoDB (+Redis, Neo4j) ra thư mục backups/<timestamp>/ — chạy trên host, dùng docker compose.
# Dùng: scripts/nosql/backup.sh            (chỉ Mongo + Redis, không dừng service)
#       WITH_NEO4J=1 scripts/nosql/backup.sh (Neo4j Community phải dừng khi dump → downtime vài giây)
set -euo pipefail
cd "$(dirname "$0")/../.."
DC="${DC:-docker compose}"
DB="${MONGODB_DATABASE:-english_learning}"
OUT="backups/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$OUT"

# 1) MongoDB: archive nén gzip, đúng 1 database. --oplog không dùng vì chỉ backup 1 DB.
$DC exec -T mongo mongodump --db "$DB" --archive --gzip > "$OUT/mongo-$DB.archive.gz"

# 2) Redis: BGSAVE rồi chờ LASTSAVE đổi, sau đó copy dump.rdb.
LAST=$($DC exec -T redis redis-cli LASTSAVE | tr -d '\r')
$DC exec -T redis redis-cli BGSAVE >/dev/null
for _ in $(seq 1 30); do
  [ "$($DC exec -T redis redis-cli LASTSAVE | tr -d '\r')" != "$LAST" ] && break
  sleep 1
done
$DC exec -T redis cat /data/dump.rdb > "$OUT/redis-dump.rdb"

# 3) Neo4j (tuỳ chọn): neo4j-admin dump cần DB offline.
if [ "${WITH_NEO4J:-0}" = "1" ]; then
  $DC stop neo4j
  $DC run --rm --no-deps -T -v "$PWD/$OUT:/backup" --entrypoint neo4j-admin neo4j database dump neo4j --to-path=/backup
  $DC start neo4j
fi
echo 'Cần sao lưu riêng Elasticsearch (preferences, reads) và Neo4j (ghi chú) nếu chưa dump.' >&2

( cd "$OUT" && shasum -a 256 * > SHA256SUMS )
echo "Backup xong: $OUT"; ls -lh "$OUT"
