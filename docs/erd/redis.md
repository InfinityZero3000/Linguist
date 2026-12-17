# Redis — mô hình key và kiểu dữ liệu

Nguồn: [LeaderboardService](../../app/Services/LeaderboardService.php), [session](../../config/session.php), [cache](../../config/cache.php), [queue](../../config/queue.php), [Redis connections](../../config/database.php).

Đây là mô hình key–value, không phải bảng quan hệ. Tên key nghiệp vụ bên dưới là tên trước khi Redis client thêm prefix cấu hình.

```mermaid
flowchart LR
    APP["Laravel"] --> LB["leaderboard:{YYYY-Www}\nZSET\nmember = user_id\nscore = số câu đúng"]
    APP --> DAU["dau:{YYYY-MM-DD}\nHyperLogLog\nPFADD user_id / PFCOUNT"]
    APP --> SESSION["Session\nSTRING: payload phiên đăng nhập"]
    APP --> CACHE["Cache / lock\nKey theo Laravel và cấu hình"]
    APP --> QUEUE["Queue\nLIST: job chờ\nZSET: delayed / reserved"]
    APP --> NOTIF["notifications:stream:{space}:{user_id}\nLIST + Pub/Sub cho SSE"]
    WORKER["Queue worker"] --> QUEUE
    LB -.->|"Tra tên bằng member ID"| USER["MongoDB users._id"]
```

| Key / nhóm key | Kiểu | Nội dung | Thời hạn |
|---|---|---|---|
| `leaderboard:{YYYY-Www}` | Sorted Set | Member là chuỗi `user_id`, score tăng 1 khi trả lời đúng | 14 ngày, đặt lại sau mỗi lần tăng điểm |
| `dau:{YYYY-MM-DD}` | HyperLogLog | Đếm xấp xỉ số user hoạt động; không dùng để lấy danh sách user | 14 ngày, đặt lại sau mỗi lần ghi hoạt động |
| `notifications:stream:{space}:{user_id}` | List, kèm kênh Pub/Sub `learner:{space}:{user_id}:notifications` | Thông báo đẩy tới người học qua SSE; bản gốc lưu ở MongoDB `learner_notifications` | 300 giây |
| Session | String qua Redis cache store | Payload phiên, gồm trạng thái xác thực | `SESSION_LIFETIME`, mặc định 120 phút |
| Cache / lock | Theo Laravel cache store | Giá trị cache, khóa phối hợp | Theo lời gọi/cấu hình |
| `queues:{queue}` và các key phụ | List / Sorted Set, các key thông báo nội bộ | Job chờ, job trì hoãn và job đã được worker giữ | Theo trạng thái job và `retry_after`, không gán chung TTL 14 ngày |

Tên queue mặc định là `default`, có thể đổi bằng `REDIS_QUEUE`. Prefix thực tế phụ thuộc `REDIS_PREFIX`, `CACHE_PREFIX` và Redis connection. Không giả định mọi key ở cùng logical database: xem `config/database.php` và connection của từng driver.

Không vẽ quan hệ 1–N cho HyperLogLog: cấu trúc này không lưu danh sách member có thể đọc lại. Chỉ ZSET leaderboard được dùng để tra hồ sơ người dùng ở MongoDB.
