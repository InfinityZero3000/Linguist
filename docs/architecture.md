# Kiến trúc hệ thống

Cập nhật: 17/12/2026 (MongoDB, Redis, Neo4j, Cassandra; đã bỏ MySQL và Elasticsearch).

```text
Learner Next.js ─┐
                 ├─ same-origin /api rewrite ─ Laravel ─ MongoDB (dữ liệu chính, replica set)
Admin Next.js ───┘                              ├─ Redis session/cache/queue, leaderboard
                                                ├─ Neo4j lộ trình học, giám sát giáo viên
                                                ├─ Cassandra dòng sự kiện học (bản sao từ MongoDB)
                                                └─ LexiLingo backend/AI
```

- Laravel là nguồn dữ liệu và phân quyền duy nhất. Hai frontend không kết nối
  database và không giữ LexiLingo secret.
- Xác thực trình duyệt dùng Laravel session, CSRF cookie và `X-XSRF-TOKEN`;
  không dùng bearer token.
- `routes/spa.php` chứa API cần session. `routes/web.php` giữ callback/tên route
  tương thích và chuyển giao diện cũ sang Next.js.
- Dữ liệu catalog được import vào MongoDB theo `(source_system, external_id)`; request học đọc dữ
  liệu local. AI HTTP được Laravel proxy server-to-server với timeout, giới hạn
  và lỗi đã chuẩn hóa.
- Admin thường quản lý nội dung/tổng hợp. Super admin mới thấy operations,
  quota, alert rule, audit và teacher scope. Backend luôn kiểm tra capability,
  không dựa vào việc ẩn menu.

- Tìm từ vựng chạy trực tiếp trên MongoDB.
- Redis giữ session, cache và queue nên bắt buộc phải chạy. Neo4j hoặc
  Cassandra dừng thì API dùng MongoDB hoặc trả `unavailable`.

Chi tiết lưu trữ đa mô hình: [`erd/README.md`](erd/README.md) và
[`role-stores.md`](role-stores.md); cấu hình production:
[`PRODUCTION_ENV.md`](PRODUCTION_ENV.md).
