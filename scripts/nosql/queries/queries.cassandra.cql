-- ==============================================================================
-- Truy vấn mẫu Apache Cassandra (Column-based / Wide-Column Store) cho đồ án NoSQL
-- Chạy qua cqlsh trong Docker:
--   docker compose exec -T cassandra cqlsh < scripts/nosql/queries/queries.cassandra.cql
-- Hoặc mở shell tương tác:
--   docker compose exec cassandra cqlsh
-- ==============================================================================

USE english_learning;

-- 1. Kiểm tra định nghĩa Keyspace & Bảng Wide-Column (Partition Key + Clustering Key)
DESCRIBE KEYSPACE english_learning;
DESCRIBE TABLE learning_events_by_user;

-- 2. Đếm tổng số sự kiện học đã đồng bộ từ MongoDB
SELECT count(*) AS total_learning_events FROM learning_events_by_user;

-- 3. Truy vấn theo Partition Key ((user_id, event_month)) — tối ưu đọc O(1) theo phân vùng
SELECT user_id, event_month, occurred_at, id, event_type, is_correct, duration_ms
FROM learning_events_by_user
WHERE user_id = 1 AND event_month = '2026-12'
LIMIT 10;

-- 4. Bật TRACING để chứng minh Cassandra chỉ quét đúng 1 Partition (không full scan)
TRACING ON;
SELECT user_id, event_month, occurred_at, event_type, duration_ms
FROM learning_events_by_user
WHERE user_id = 1 AND event_month = '2026-12'
LIMIT 5;
TRACING OFF;

-- 5. Minh họa TTL (Time-To-Live): bản ghi tự hết hạn sau 60 giây
INSERT INTO learning_events_by_user (user_id, event_month, occurred_at, id, event_type, is_correct, duration_ms)
VALUES (9999, '2026-12', toTimestamp(now()), 999999, 'ttl_demo', true, 500)
USING TTL 60;

SELECT user_id, event_type, TTL(event_type) AS remaining_ttl_seconds
FROM learning_events_by_user
WHERE user_id = 9999 AND event_month = '2026-12';
