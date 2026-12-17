# Cassandra — bảng wide-column

Nguồn: [CassandraService](../../app/Services/CassandraService.php), [truy vấn CQL](../../scripts/nosql/queries/queries.cassandra.cql).

```mermaid
erDiagram
    learning_events_by_user {
        bigint user_id PK "partition key"
        text event_month PK "partition key, YYYY-MM"
        timestamp occurred_at PK "clustering, DESC"
        bigint id PK "clustering, DESC"
        bigint learning_session_id
        text event_type
        boolean is_correct
        int hint_level
        float pronunciation_score
        int duration_ms
    }
```

`PRIMARY KEY ((user_id, event_month), occurred_at, id)`: mỗi người dùng trong một tháng là một partition, sự kiện mới nhất đứng trước. Truy vấn phải có đủ `user_id` và `event_month`. Đây là một bảng duy nhất, không có khóa ngoại.

MongoDB `learning_events` là dữ liệu gốc. Sự kiện mới được ghi sang khi tạo (`LearningEventObserver`); `php artisan nosql:sync-cassandra` đồng bộ lại, thêm `--fresh` để xóa bảng trước. Ghi và đọc chỉ bật khi `NOSQL_ROLE_STORES=true`. Nếu Cassandra dừng, timeline của giáo viên đọc từ MongoDB.

Keyspace dùng `SimpleStrategy`, `replication_factor = 1` cho môi trường một node.
