# Sơ đồ dữ liệu của 4 CSDL

Các sơ đồ mô tả implementation hiện tại: MongoDB là dữ liệu chính; Redis phục vụ dữ liệu tạm và thống kê; Neo4j giữ đồ thị catalog (bản chiếu từ MongoDB), quan hệ giám sát và ghi chú của giáo viên; Cassandra giữ bản sao sự kiện học theo người dùng và tháng. Không sử dụng schema SQL cũ để mô tả CSDL đang chạy.

| CSDL | Sơ đồ | Nội dung |
|---|---|---|
| MongoDB | [ERD logic](mongodb.md) | 36 model nghiệp vụ, 3 collection nối và collection hỗ trợ; chia theo nhóm để dễ đọc |
| Redis | [Mô hình key và kiểu dữ liệu](redis.md) | ZSET, HyperLogLog, session, cache, queue, thông báo |
| Neo4j | [Đồ thị node và relationship](neo4j.md) | Catalog, bài tiên quyết, giám sát giáo viên |
| Cassandra | [Bảng wide-column](cassandra.md) | Dòng sự kiện học theo `(user_id, event_month)` |

Với NoSQL, ERD thể hiện quan hệ logic. Redis không có bảng/khóa ngoại; sơ đồ của nó thể hiện cấu trúc lưu trữ thực tế.

```mermaid
flowchart TB
    UI["Learner / Admin Next.js"] --> API["Laravel API"]
    API --> M[("MongoDB: english_learning")]
    API --> R[("Redis: session, cache, queue, leaderboard, DAU")]
    API --> N[("Neo4j: catalog, giám sát giáo viên")]
    API --> C[("Cassandra: learning_events_by_user")]
    M -->|"nosql:sync-graph"| N
    M -->|"nosql:sync-cassandra"| C
    N -.->|"Laravel lọc lại bài học được publish"| M
    R -.->|"Leaderboard member = users._id; Laravel lấy tên"| M
```

Mũi tên nét đứt mô tả đối chiếu do Laravel thực hiện, không phải kết nối trực tiếp hay khóa ngoại giữa các CSDL. Đồng bộ Neo4j theo lệnh hoặc scheduler, không phải transaction xuyên CSDL.

Ảnh đã xuất tại [bộ ảnh PNG và SVG](images/README.md). MongoDB có 5 ảnh theo nhóm; toàn bộ bộ sơ đồ gồm 10 ảnh. PNG dùng để chèn báo cáo, SVG dùng khi cần phóng to hoặc in.

Nguồn Mermaid nằm tại [`mermaid/`](mermaid/). Để dựng lại ảnh với Mermaid CLI 12, chạy `python3 scripts/render-erd.py` từ thư mục gốc (cần `mmdc` trong PATH). Có thể truyền `--mmdc /path/to/mmdc` và `--puppeteer-config /path/to/browser.json` để chọn CLI và Chrome đã cài. Script lấy sơ đồ từ Markdown, cập nhật file `.mmd`, rồi xuất PNG/SVG. Mở Markdown trong GitHub hoặc trình xem hỗ trợ Mermaid để xem nguồn.

Nguồn đối chiếu: [kiến trúc](../architecture.md), [models](../../app/Models), [indexes MongoDB](../../app/Support/MongoIndexes.php), [dịch vụ](../../app/Services), [truy vấn mẫu](../../scripts/nosql/queries).
