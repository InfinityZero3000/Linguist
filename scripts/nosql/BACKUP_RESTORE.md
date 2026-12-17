# Import / Export / Backup / Restore

Tất cả script chạy trên host, dùng `docker compose exec` (cần `docker compose up -d mongo redis`). Biến: `MONGODB_DATABASE` (mặc định `english_learning`).

| Việc | Lệnh | Công cụ |
|---|---|---|
| Backup | `scripts/nosql/backup.sh` → `backups/<time>/{mongo-*.archive.gz, redis-dump.rdb, SHA256SUMS}` | `mongodump --archive --gzip`, `BGSAVE` |
| Backup + Neo4j | `WITH_NEO4J=1 scripts/nosql/backup.sh` (dừng Neo4j vài giây) | `neo4j-admin database dump` |
| Restore (an toàn) | `scripts/nosql/restore.sh backups/<time>/mongo-english_learning.archive.gz` → vào DB `english_learning_restore`, tự kiểm checksum + đếm document | `mongorestore --drop --nsFrom/--nsTo` |
| Restore đè DB thật | `TARGET_DB=english_learning scripts/nosql/restore.sh <file>` (hỏi xác nhận gõ tên DB) | |
| Export | `scripts/nosql/export.sh learning_events` (JSONL) hoặc `… csv user_id,event_type,is_correct`; lọc: `QUERY='{"event_type":"answer"}'` | `mongoexport` |
| Import | `scripts/nosql/import.sh exports/learning_events.jsonl learning_events_copy` (upsert, chạy lại không nhân đôi) | `mongoimport --mode=upsert` |

Restore Redis: `docker compose stop redis`, chép `redis-dump.rdb` vào volume `/data/dump.rdb`, `docker compose start redis`.
Ghi chú can thiệp của giáo viên lưu gốc trên Neo4j, nên cần dump Neo4j cùng lúc với MongoDB để đối chiếu được ID. Sau khi phục hồi, chạy `php artisan nosql:sync-graph` và `php artisan nosql:sync-roles` để dựng lại các bản chiếu.

Cassandra không được backup: bảng `learning_events_by_user` là bản sao của `learning_events` trong MongoDB. Dựng lại sau khi phục hồi MongoDB bằng `php artisan nosql:sync-cassandra --fresh`.

Kiểm chứng (2026-11-24, mongo:8 + redis:8 qua compose): backup 50 document → restore vào DB `_restore` đủ 50, checksum OK;
export JSONL/CSV 50 bản ghi; import 50 document vào collection mới.
