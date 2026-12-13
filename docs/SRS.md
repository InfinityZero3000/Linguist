# TÀI LIỆU ĐẶC TẢ YÊU CẦU PHẦN MỀM (SRS)
## HỆ THỐNG HỌC TIẾNG ANH TRỰC TUYẾN ĐA MÔ HÌNH CƠ SỞ DỮ LIỆU NOSQL (POLYGLOT PERSISTENCE)

---

### THÔNG TIN KIỂM SOÁT TÀI LIỆU

| Phiên bản | Ngày | Người soạn | Mô tả thay đổi |
|---|---|---|---|
| **1.0** | 2026-10-16 | Nhóm phát triển | Khởi tạo tài liệu SRS từ rà soát mã nguồn hệ thống ban đầu. |
| **2.0** | 2026-11-29 | Nhóm phát triển | Chuyển đổi sang kiến trúc Polyglot Persistence (MongoDB 8, Redis 8, Neo4j 5, Elasticsearch 8). |
| **3.0** | 2026-12-13 | Nhóm phát triển | Cập nhật toàn diện theo hệ thống hiện hành: bổ sung **Apache Cassandra 5.0** (Wide-Column lưu `learning_events_by_user`), phân kho theo vai trò (`TeacherGraph` trên Neo4j, `AdminStore` trên Elasticsearch), thông báo thời gian thực SSE qua Redis (`RealtimeNotificationService`), chuẩn hóa theo khung IEEE 830 / ISO/IEC/IEEE 29148 & mẫu đồ án NoSQL (3V, Access Patterns, Ma trận truy vết). |

---

## 1. GIỚI THIỆU

### 1.1. Mục đích tài liệu
Tài liệu Đặc tả Yêu cầu Phần mềm (**Software Requirements Specification — SRS**) phiên bản **3.0** định nghĩa đầy đủ các yêu cầu nghiệp vụ, yêu cầu chức năng, mô hình hóa quy trình/chức năng, yêu cầu phi chức năng, đặc tính dữ liệu NoSQL (3V), mẫu truy cập dữ liệu (**Access Patterns**), giao diện tích hợp và ma trận truy vết của **Hệ thống Học tiếng Anh Trực tuyến (PHP Learning English Web / LexiLingo Platform)**.

### 1.2. Đối tượng đọc
- **Nhóm phát triển (Backend, Frontend, Data/NoSQL)**: Căn cứ thiết kế API, cấu trúc dữ liệu đa mô hình và đồng bộ giữa các CSDL.
- **Nhóm kiểm thử (QA/Tester)**: Căn cứ xây dựng kịch bản kiểm thử đơn vị, tích hợp, E2E đa CSDL và benchmark hiệu năng.
- **Giảng viên hướng dẫn / Hội đồng đánh giá**: Đối chiếu yêu cầu nghiệp vụ với thiết kế và triển khai thực tế trên 5 hệ quản trị CSDL NoSQL.

### 1.3. Phạm vi sản phẩm
Hệ thống cung cấp nền tảng học tiếng Anh trực tuyến có giám sát (**Supervised English Learning**), gồm 3 thành phần ứng dụng và 5 hệ quản trị CSDL NoSQL chuyên biệt:

1. **Learner Web App (`frontend/` — Next.js 16, React 19, TypeScript, Tailwind CSS 4)**:
   - Duyệt danh mục khóa học, chủ đề, lộ trình bài học tiên quyết; tra cứu từ vựng mờ & gợi ý tức thì; học theo phiên, ôn tập lặp lại ngắt quãng **FSRS-6**, làm **Lesson Quiz** & **Vocabulary Quiz**, luyện nghe YouTube Shadowing & chấm phát âm AI, giải thích lỗi **TraceCAG**, xem bảng xếp hạng tuần và nhận thông báo thời gian thực (SSE).
2. **Admin & Teacher Control Center (`admin-frontend/` — Next.js 16, React 19, TypeScript, Tailwind CSS 4)**:
   - **Giáo viên (`teacher`)**: Theo dõi học viên thuộc phạm vi phụ trách, xem bằng chứng học tập, xử lý cảnh báo giám sát (`supervision_alerts`), giao bài tập hỗ trợ (`assignments`) và ghi chú can thiệp (`intervention_notes`).
   - **Quản trị viên (`admin`) & Siêu quản trị (`super_admin`)**: Quản trị danh mục (Level, Category, Course, Unit, Lesson, Topic, Vocabulary, Deck, Quiz), nhập liệu catalog từ file (XLSX/PDF) theo quy trình 2 pha (Stage → Review → Apply), quản lý người dùng & phân công giáo viên, cấu hình hạn ngạch AI (`quota_policies`), luật cảnh báo (`alert_rules`), sao lưu/khôi phục và tra cứu nhật ký kiểm toán hợp nhất.
3. **Core API & Polyglot Data Layer (`app/` — Laravel 13 / PHP 8.5)**:
   - **MongoDB 8 (`replicaSet=rs0`)**: CSDL **chính (Single Source of Truth)** lưu trữ dữ liệu người dùng, catalog, học tập, giao dịch ACID và nhật ký gốc.
   - **Redis 8**: Key-Value In-Memory cho Session, Cache, Queue, bảng xếp hạng tuần (`ZSET`), đếm người dùng hoạt động theo ngày (`HyperLogLog`) và kênh thông báo thời gian thực (`List` + `Pub/Sub` cho SSE).
   - **Neo4j 5 Community**: Property Graph lưu đồ thị lộ trình bài học tiên quyết (`Course → Unit → Lesson → Vocabulary → Topic`) và mạng lưới giám sát giáo viên – học viên – ghi chú can thiệp (`Teacher → Learner`, `InterventionNote`).
   - **Apache Cassandra 5.0**: Wide-Column Store lưu chuỗi sự kiện học tập phân vùng theo `(user_id, event_month)` qua giao thức nhị phân CQL v4 (TCP 9042).
   - **Elasticsearch 8.15**: Search Engine & Analytics phục vụ tìm kiếm từ vựng mờ/gợi ý tiền tố (`vocabularies`) và kho dữ liệu quản trị (`english_learning_admin_preferences`, `english_learning_admin_reads`, `english_learning_admin_audits`).

### 1.4. Định nghĩa & Từ viết tắt

| Thuật ngữ / Viết tắt | Giải nghĩa |
|---|---|
| **Polyglot Persistence** | Kiến trúc lưu trữ đa mô hình: phối hợp nhiều CSDL NoSQL khác nhau trong cùng hệ thống, mỗi CSDL giải quyết nhóm bài toán phù hợp nhất. |
| **Single Source of Truth** | Nguồn sự thật duy nhất — thuộc về **MongoDB 8**, nơi giữ bản ghi gốc và cấp phát `_id` số nguyên qua collection `counters`. |
| **Graceful Degradation** | Cơ chế suy giảm duyên dáng: khi store phụ (Elasticsearch, Neo4j, Redis, Cassandra) gián đoạn, hệ thống chuyển về MongoDB hoặc trả trạng thái rỗng có kiểm soát thay vì sập toàn bộ API. |
| **FSRS-6** | Free Spaced Repetition Scheduler v6 — thuật toán lập lịch ôn tập thẻ từ vựng theo mô hình trí nhớ DSR (Difficulty, Stability, Retrievability). |
| **TraceCAG** | Dịch vụ AI bên ngoài (LexiLingo) phân tích lỗi trả lời của người học và sinh gợi ý sư phạm theo ngữ cảnh. |
| **ZSET / HyperLogLog** | Cấu trúc Redis Sorted Set (bảng xếp hạng tuần $O(\log N)$) và cấu trúc xác suất HyperLogLog (đếm DAU với ~12 KB bộ nhớ, sai số ~0.81%). |
| **Edge N-Gram** | Bộ phân tách tiền tố (2..15 ký tự) trong Elasticsearch giúp gợi ý từ vựng ngay khi người dùng gõ. |
| **CQL v4** | Cassandra Query Language phiên bản 4 (giao thức nhị phân qua TCP 9042). |
| **AP (Access Pattern)** | Mẫu truy cập dữ liệu mô tả câu hỏi nghiệp vụ đặt lên tầng lưu trữ trước khi thiết kế schema vật lý. |

### 1.5. Tài liệu tham chiếu
- [README.md](file:///Users/nguyenhuuthang/Documents/RepoGitHub/PHP_Learning-English-Web/README.md) — Hướng dẫn cài đặt, Docker Compose và các lệnh đồng bộ NoSQL.
- [docs/architecture.md](file:///Users/nguyenhuuthang/Documents/RepoGitHub/PHP_Learning-English-Web/docs/architecture.md) — Kiến trúc tổng thể Laravel + Next.js + Polyglot.
- [docs/role-stores.md](file:///Users/nguyenhuuthang/Documents/RepoGitHub/PHP_Learning-English-Web/docs/role-stores.md) — Phân kho dữ liệu theo vai trò (MongoDB, Neo4j, Elasticsearch, Redis).
- [docs/nosql/SCHEMA.md](file:///Users/nguyenhuuthang/Documents/RepoGitHub/PHP_Learning-English-Web/docs/nosql/SCHEMA.md) — Quy ước `_id`, Partial Unique Index, `CascadesDeletes` và đánh đổi NoSQL.
- [routes/spa.php](file:///Users/nguyenhuuthang/Documents/RepoGitHub/PHP_Learning-English-Web/routes/spa.php) — Danh sách API v1 sử dụng session/CSRF.

---

## 2. MÔ TẢ TỔNG QUAN

### 2.1. Bối cảnh sản phẩm (Context Diagram)

```mermaid
flowchart TB
    Guest["Khách (Guest)"]
    Learner["Học viên (Learner)"]
    Teacher["Giáo viên (Teacher)"]
    Admin["Quản trị viên (Admin / Super Admin)"]

    subgraph Apps["Tầng Giao diện (Next.js 16)"]
        LFE["Learner Web App\n(frontend/ :3000)"]
        AFE["Admin & Teacher Control Center\n(admin-frontend/ :3001)"]
    end

    API["Core Backend API\n(Laravel 13 · PHP 8.5 · :8080)"]

    subgraph NoSQL["Tầng Lưu trữ Đa mô hình NoSQL"]
        MDB[("MongoDB 8\nReplica Set rs0\n(Single Source of Truth)")]
        RDS[("Redis 8\nSession · Cache · Queue\nZSET · HLL · SSE")]
        N4J[("Neo4j 5\nLesson Path Graph\nTeacher Supervision Graph")]
        CAS[("Apache Cassandra 5.0\nlearning_events_by_user\n(Wide-Column)")]
        ES[("Elasticsearch 8.15\nvocabularies & Admin Indexes")]
    end

    EXT["Dịch vụ Ngoài\nGoogle/Facebook OAuth · LexiLingo AI · YouTube"]

    Guest & Learner -->|Same-origin /api/v1| LFE
    Teacher & Admin -->|Same-origin /api/v1| AFE
    LFE & AFE -->|Session + X-XSRF-TOKEN| API

    API <-->|ACID Tx / CRUD / Aggregation| MDB
    API <-->|Session / Cache / ZSET / HLL / PubSub| RDS
    API <-->|Bolt Cypher| N4J
    API <-->|CQL v4 TCP 9042| CAS
    API <-->|HTTP REST _search / _bulk| ES
    API <-->|Server-to-Server HTTPS| EXT
```

### 2.2. Các tác nhân và phân quyền hệ thống
Hệ thống áp dụng mô hình **4 vai trò cố định** (`roles.slug`) kết hợp kiểm soát **Gate/Policy** ở backend (không dựa vào việc ẩn menu ở frontend):

| Tác nhân | Vai trò (`slug`) | Đặc điểm & Quyền hạn chính |
|---|---|---|
| **Khách** | *(Chưa đăng nhập)* | Xem danh mục khóa học/chủ đề/bài học đã `published`, tìm kiếm & gợi ý từ vựng, đăng ký, xác thực email, đăng nhập Email hoặc OAuth (Google/Facebook). |
| **Học viên** | `learner` | Ghi danh khóa học, học theo lộ trình cá nhân, làm Lesson/Vocabulary Quiz, ôn thẻ từ vựng **FSRS-6**, luyện nghe YouTube & chấm phát âm AI, dùng TraceCAG, xem bảng xếp hạng tuần, nhận thông báo SSE, nhập từ vựng cá nhân. |
| **Giáo viên** | `teacher` | Chỉ truy cập học viên được phân công (`teacher_assignments`): xem tiến độ, bằng chứng học tập (`learning_events`), xử lý cảnh báo giám sát (`supervision_alerts`), giao bài tập hỗ trợ (`assignments`), viết ghi chú can thiệp (`intervention_notes` lưu gốc trên Neo4j). |
| **Quản trị viên** | `admin` | Đăng nhập bắt buộc qua **Google OAuth nội bộ** (`google.admin`); quản trị danh mục học liệu, tải lên & chạy import file catalog, quản lý người dùng (tạo, khóa/mở khóa, xóa có kiểm tra ràng buộc `RESTRICT`), xem thống kê học tập & xuất CSV. |
| **Siêu quản trị** | `super_admin` | Kế thừa toàn bộ quyền `admin`; có thêm quyền duyệt & áp dụng import catalog (`apply`), phân công Giáo viên – Học viên, đổi vai trò người dùng, cấu hình `quota_policies` & `alert_rules`, kiểm tra sức khỏe dịch vụ (`service-probes`), sao lưu/khôi phục MongoDB và tra cứu audit hợp nhất. |

### 2.3. Ràng buộc hệ thống
- **Ràng buộc bảo mật**: Hai ứng dụng Next.js giao tiếp qua proxy `/api/v1` cùng origin, sử dụng Laravel Session cookie + CSRF (`X-XSRF-TOKEN`), **không dùng Bearer token** trên trình duyệt và không giữ secret của LexiLingo ở frontend.
- **Ràng buộc triển khai NoSQL**:
  - MongoDB bắt buộc chạy chế độ **Replica Set (`rs0`)** để hỗ trợ Multi-Document ACID Transactions và cơ chế khóa `lockForUpdate` (write-touch).
  - Môi trường Docker local giới hạn bộ nhớ các container (MongoDB 768 MB, Elasticsearch 1536 MB, Kibana 1024 MB, Neo4j 1024 MB, Cassandra 1280 MB, Redis 256 MB).
  - Trên môi trường Production (Fly.io), khi không chạy Neo4j/Elasticsearch/Cassandra, hệ thống phải tự động fallback an toàn về MongoDB hoặc trả `unavailable`.

### 2.4. Giả định & Phụ thuộc
- Dịch vụ **LexiLingo AI** (dịch, TTS, STT, chấm phát âm, TraceCAG) hoạt động qua HTTP server-to-server với timeout và rate-limit (`throttle:20,1`).
- Service `queue` (`php artisan queue:work redis`) và `scheduler` (`php artisan schedule:work`) phải chạy nền để xử lý import bất đồng bộ, đánh giá luật cảnh báo (`supervision:evaluate`) và đồng bộ định kỳ sang Neo4j/Elasticsearch.

---

## 3. YÊU CẦU CHỨC NĂNG

### 3.1. Bảng tổng hợp yêu cầu chức năng (FR)

| Mã | Tên yêu cầu | Tác nhân | Mô tả ngắn gọn | Ưu tiên | Truy vết AP |
|---|---|---|---|---|---|
| **FR-01** | Đăng ký & Xác thực tài khoản | Guest, All | Đăng ký email/mật khẩu, gửi link xác thực có chữ ký, đăng nhập/đăng xuất Session + CSRF, quên/đặt lại mật khẩu. | Cao | AP-01 |
| **FR-02** | Đăng nhập OAuth & Cổng Admin Google | Guest, Admin | OAuth Google/Facebook cho học viên; cổng `google.admin` bắt buộc email thuộc whitelist cho Admin/Super Admin. | Cao | AP-01 |
| **FR-03** | Quản lý hồ sơ & Ẩn danh hóa tài khoản | Learner | Cập nhật thông tin cá nhân, đổi mật khẩu, tự xóa/ẩn danh hóa tài khoản (`AnonymizeAccount`). | Trung bình | AP-01 |
| **FR-04** | Duyệt danh mục khóa học đã xuất bản | Guest, Learner | Xem danh sách chủ đề, danh mục, khóa học, chương (unit), bài học (lesson) ở trạng thái `published` (cache Redis). | Cao | AP-02 |
| **FR-05** | Tìm kiếm từ vựng mờ & Gợi ý tiền tố | Guest, Learner | Tìm từ vựng chịu lỗi chính tả (`fuzziness: AUTO`), highlight từ khóa và autocomplete `edge_ngram` qua Elasticsearch (fallback MongoDB). | Cao | AP-03 |
| **FR-06** | Xem đồ thị lộ trình bài học tiên quyết | Learner | Truy vấn chuỗi bài học tiên quyết đệ quy (`REQUIRES*`) và từ vựng đồng chủ đề (`TEACHES` / `IN_TOPIC`) từ Neo4j, đối chiếu trạng thái `published` trên MongoDB. | Trung bình | AP-04 |
| **FR-07** | Ghi danh khóa học & Lập kế hoạch học | Learner | Ghi danh khóa học (`enrollments`), nhận lộ trình học đề xuất (`learning/plan`) và danh sách bài tập được giao. | Cao | AP-05 |
| **FR-08** | Phiên học tương tác & Ghi nhận sự kiện | Learner | Tạo/tiếp tục phiên học (`learning_sessions`), ghi nhận sự kiện trả lời/gợi ý (`learning_events` với idempotency `request_id`) vào MongoDB và đồng bộ Cassandra. | Cao | AP-06, AP-07 |
| **FR-09** | Đánh dấu & Theo dõi tiến độ bài học | Learner | Cập nhật tiến độ bài học (`progress`), tính phần trăm hoàn thành khóa học và dashboard tổng quan. | Cao | AP-05 |
| **FR-10** | Làm bài kiểm tra bài học (Lesson Quiz) | Learner | Bắt đầu lượt làm bài (`attempts`), lưu từng câu trả lời (`attempt_answers`), nộp bài chấm điểm và xem lịch sử. | Cao | AP-08 |
| **FR-11** | Làm bài kiểm tra từ vựng (Vocabulary Quiz) | Learner | Tạo phiên quiz từ vựng (`vocabulary_quiz_sessions`), trả lời và hoàn thành phiên. | Trung bình | AP-08 |
| **FR-12** | Ôn tập lặp lại ngắt quãng FSRS-6 | Learner | Lấy danh sách thẻ đến hạn (`due`), xem trước khoảng thời gian (`preview`), chấm mức độ nhớ (`review`) và cập nhật trạng thái DSR vào `user_vocabularies` + `vocabulary_reviews`. | Cao | AP-09 |
| **FR-13** | Đánh dấu (Bookmark) & Gợi ý Flashcard | Learner | Lưu/bỏ lưu từ vựng và bài học yêu thích; xem gợi ý flashcard và lưu vào bộ ôn tập cá nhân. | Trung bình | AP-09 |
| **FR-14** | Luyện nghe YouTube & Chấm phát âm AI | Learner | Tìm video/phụ đề YouTube, lưu phiên luyện nghe (`media_listening_sessions`), gửi audio chấm phát âm qua AI proxy. | Trung bình | AP-10 |
| **FR-15** | Trợ lý AI (Dịch, STT, TTS, TraceCAG) | Learner | Gọi các endpoint AI qua Laravel proxy có giới hạn tần suất (`20 req/phút`) và lưu kết quả hỗ trợ (`learning_assistance_results`). | Trung bình | AP-10 |
| **FR-16** | Bảng xếp hạng tuần & Thống kê DAU | Learner, Admin | Cộng điểm tuần tức thì vào Redis `ZSET` khi trả lời đúng (`AttemptObserver`/`LearningEventObserver`), ghi nhận DAU bằng `HyperLogLog` và hiển thị Top leaderboard. | Cao | AP-11 |
| **FR-17** | Thông báo thời gian thực (SSE) | Learner | Lưu thông báo vào `learner_notifications`, đẩy qua Redis `List`/`PubSub` để stream SSE (`/notifications/stream`) và đánh dấu đã đọc. | Trung bình | AP-12 |
| **FR-18** | Nhập từ vựng cá nhân | Learner | Học viên tự tải lên danh sách từ vựng cá nhân và theo dõi lịch sử `learner-imports`. | Thấp | AP-03 |
| **FR-19** | Giám sát học viên theo phạm vi phân công | Teacher | Xem danh sách học viên thuộc `teacher_assignments` (kết hợp số liệu từ Neo4j `TeacherGraph`), xem tiến độ và bằng chứng sự kiện học tập (`evidence`). | Cao | AP-13, AP-07 |
| **FR-20** | Xử lý cảnh báo giám sát học tập | Teacher | Xem danh sách `supervision_alerts` thuộc phạm vi phụ trách và đánh dấu đã xử lý (`resolve`). | Cao | AP-13 |
| **FR-21** | Giao bài tập hỗ trợ & Ghi chú can thiệp | Teacher | Tạo/cập nhật bài tập (`assignments` trên MongoDB) và viết ghi chú can thiệp (`InterventionNote` lưu gốc trên Neo4j). | Cao | AP-14 |
| **FR-22** | Quản trị danh mục học liệu (CRUD & Publish) | Admin | Tạo, sửa, sắp xếp unit, publish/archive/xóa (có kiểm tra `RESTRICT`) các đối tượng Level, Topic, Category, Course, Unit, Lesson, Vocabulary, Deck, Quiz, Media. | Cao | AP-15 |
| **FR-23** | Nhập liệu Catalog từ File theo quy trình 2 pha | Admin, Super Admin | Admin tải file XLSX/PDF tạo `admin_import_runs` (Queue Redis xử lý thành `staged_items`); Super Admin xem xét và bấm `apply` để ghi vào catalog chính. | Cao | AP-16 |
| **FR-24** | Quản lý người dùng & Phân công giáo viên | Admin, Super Admin | Tạo, khóa/mở khóa, xóa người dùng (`RESTRICT`); Super Admin đổi vai trò và gán/hủy phân công Giáo viên – Học viên (đồng bộ `TeacherGraph`). | Cao | AP-17 |
| **FR-25** | Thống kê học tập & Xuất báo cáo CSV | Admin | Xem tổng quan học tập, quiz, FSRS, tiến độ qua Aggregation Pipeline và xuất báo cáo `reports.csv`. | Trung bình | AP-18 |
| **FR-26** | Tùy chọn & Thông báo quản trị (Elasticsearch) | Admin | Lưu/đọc tùy chọn giao diện (`english_learning_admin_preferences`) và trạng thái đọc cảnh báo (`english_learning_admin_reads`) trên Elasticsearch. | Thấp | AP-19 |
| **FR-27** | Cấu hình vận hành, Quota & Alert Rules | Super Admin | Kiểm tra sức khỏe 5 CSDL + dịch vụ ngoài (`service-probes`), quản lý `quota_policies`, cập nhật `alert_rules`. | Cao | AP-20 |
| **FR-28** | Tra cứu Audit Events hợp nhất & Sao lưu/Khôi phục | Super Admin | Tìm kiếm/thống kê `audit-events` qua Elasticsearch `english_learning_admin_audits` (fallback MongoDB); tạo và khôi phục bản sao lưu MongoDB (`backups`). | Cao | AP-19, AP-20 |

---

### 3.2. Mô hình hóa nghiệp vụ (Business Process Modeling)

#### Quy trình nghiệp vụ cốt lõi: Học tập, Đánh giá & Giám sát can thiệp

```mermaid
flowchart LR
    subgraph L["Học viên (Learner)"]
        L1["1. Duyệt khóa học & tìm từ vựng"] --> L2["2. Ghi danh & học bài theo lộ trình"]
        L2 --> L3["3. Trả lời câu hỏi / Ôn FSRS / Làm Quiz"]
        L3 --> L4["4. Xem điểm tuần & nhận phản hồi AI"]
    end

    subgraph S["Hệ thống Đa mô hình (Laravel + 5 NoSQL)"]
        S1["Đọc Catalog (MongoDB/Redis)\nTìm từ vựng (Elasticsearch)\nLộ trình (Neo4j)"]
        S2["Ghi phiên & tiến độ (MongoDB Tx)"]
        S3["Ghi LearningEvent (MongoDB + Cassandra)\nCộng ZSET & PFADD (Redis)\nCập nhật FSRS-6"]
        S4["Đánh giá AlertRule định kỳ\nSinh SupervisionAlert + SSE"]
    end

    subgraph T["Giáo viên (Teacher)"]
        T1["5. Nhận cảnh báo học viên gặp khó khăn"]
        T2["6. Xem bằng chứng sự kiện & tiến độ"]
        T3["7. Viết ghi chú can thiệp & giao bài tập bổ trợ"]
    end

    L1 -.-> S1
    L2 -.-> S2
    L3 -.-> S3
    S3 --> S4
    S4 -.-> T1
    T1 --> T2 --> T3
    T3 -.->|"Ghi Neo4j (Note) + MongoDB (Assignment)"| L2
```

**Dữ liệu sinh ra / đọc tại từng bước nghiệp vụ:**
- **Bước 1**: Đọc `courses`, `lessons`, `topics` (MongoDB + Redis cache), tìm kiếm `vocabularies` (Elasticsearch), duyệt đồ thị `REQUIRES` (Neo4j).
- **Bước 2**: Ghi `enrollments`, `learning_sessions`, cập nhật `progress` (MongoDB).
- **Bước 3**: Ghi `learning_events`, `attempts`, `attempt_answers`, `vocabulary_reviews` (MongoDB); ghi bản sao phân vùng theo tháng `learning_events_by_user` (Cassandra); tăng điểm `leaderboard:{YYYY-Www}` và đánh dấu `dau:{YYYY-MM-DD}` (Redis).
- **Bước 4–5**: Scheduler chạy `supervision:evaluate` đọc `learning_events` & `alert_rules`, tạo `supervision_alerts` (MongoDB) và đẩy thông báo SSE (Redis).
- **Bước 6–7**: Giáo viên đọc bằng chứng từ `learning_events` / Cassandra, ghi `InterventionNote` vào Neo4j và `assignments` vào MongoDB.

---

### 3.3. Mô hình hóa chức năng (Functional Modeling)

#### 3.3.1. Sơ đồ Use Case tổng quát

```mermaid
flowchart LR
    Guest(["Khách"])
    Learner(["Học viên"])
    Teacher(["Giáo viên"])
    Admin(["Quản trị viên"])
    SuperAdmin(["Siêu quản trị"])

    Guest --> UC1["UC-01: Đăng ký / Đăng nhập / OAuth"]
    Guest --> UC2["UC-02: Duyệt khóa học & Tìm từ vựng (ES)"]

    Learner --> UC2
    Learner --> UC3["UC-03: Xem lộ trình bài học tiên quyết (Neo4j)"]
    Learner --> UC4["UC-04: Học phiên tương tác & Ghi sự kiện (Mongo + Cassandra)"]
    Learner --> UC5["UC-05: Ôn tập FSRS-6 & Làm Quiz"]
    Learner --> UC6["UC-06: Luyện nghe AI & Bảng xếp hạng tuần (Redis)"]

    Teacher --> UC7["UC-07: Giám sát học viên, Xử lý cảnh báo & Ghi chú (Neo4j)"]

    Admin --> UC8["UC-08: Quản trị Catalog & Khởi tạo Import 2 pha"]
    Admin --> UC9["UC-09: Quản lý tài khoản & Báo cáo (ES)"]

    SuperAdmin --> UC8
    SuperAdmin --> UC9
    SuperAdmin --> UC10["UC-10: Duyệt Apply Import, Phân công GV & Cấu hình vận hành"]
```

#### 3.3.2. Đặc tả các Use Case trọng tâm

##### UC-04: Học phiên tương tác & Ghi nhận sự kiện học tập
- **Tác nhân**: Học viên (`learner`).
- **Tiền điều kiện**: Học viên đã đăng nhập, có session hợp lệ và đã ghi danh khóa học (nếu học theo khóa).
- **Luồng chính**:
  1. Học viên mở bài học và gửi yêu cầu tạo phiên học `POST /api/v1/learning/sessions`.
  2. Học viên gọi `GET /api/v1/learning/sessions/{session}/next` để nhận câu hỏi/từ vựng tiếp theo.
  3. Học viên gửi câu trả lời kèm `request_id` duy nhất qua `POST /api/v1/learning/sessions/{session}/attempts`.
  4. Backend kiểm tra idempotency theo `request_id` (Partial Unique Index trên `learning_events`), ghi nhận sự kiện vào **MongoDB** trong transaction và cập nhật `progress`.
  5. `LearningEventObserver` tự động cộng +1 điểm vào Redis `ZSET leaderboard:{YYYY-Www}` (nếu `is_correct = true`) và ghi nhận DAU vào `HyperLogLog dau:{YYYY-MM-DD}`.
  6. Sự kiện được đồng bộ sang **Apache Cassandra** (`learning_events_by_user`) theo khóa phân vùng `(user_id, event_month)`.
  7. Học viên kết thúc phiên qua `POST /api/v1/learning/sessions/{session}/complete`.
- **Luồng thay thế**:
  - `request_id` bị gửi trùng (retry mạng): Backend trả về kết quả đã xử lý trước đó, không cộng điểm lần 2.
  - Redis/Cassandra tạm thời gián đoạn: Hệ thống ghi log cảnh báo, vẫn hoàn tất ghi MongoDB và trả HTTP 200 cho học viên.
- **Hậu điều kiện**: `learning_events`, `learning_sessions`, `progress` được cập nhật nhất quán; bảng xếp hạng tuần tăng điểm.
- **Dữ liệu đọc/ghi**: Đọc `lessons`, `vocabularies`; Ghi `learning_sessions`, `learning_events`, `progress` (MongoDB), `ZSET`/`HLL` (Redis), `learning_events_by_user` (Cassandra).

##### UC-05: Ôn tập lặp lại ngắt quãng FSRS-6
- **Tác nhân**: Học viên (`learner`).
- **Tiền điều kiện**: Học viên đã đăng nhập và có từ vựng trong `user_vocabularies`.
- **Luồng chính**:
  1. Học viên gọi `GET /api/v1/fsrs/due` để lấy danh sách thẻ đến hạn ôn tập (`due_at <= now()`).
  2. Học viên gọi `POST /api/v1/fsrs/preview` để xem trước các mốc thời gian ôn tiếp theo cho 4 mức đánh giá (Again, Hard, Good, Easy).
  3. Học viên gửi đánh giá qua `POST /api/v1/fsrs/review` kèm `request_id`.
  4. `VocabularyReviewService` chạy thuật toán FSRS-6 tính `stability`, `difficulty`, `elapsed_days`, `scheduled_days`, `due_at` mới; ghi `vocabulary_reviews` và cập nhật `user_vocabularies` trong MongoDB transaction.
- **Luồng thay thế**: Thẻ chưa từng học sẽ được khởi tạo trạng thái FSRS mặc định trước khi tính toán.
- **Hậu điều kiện**: Trạng thái trí nhớ FSRS của thẻ được cập nhật, lịch sử ôn tập lưu bền vững.

##### UC-07: Giám sát học viên, Xử lý cảnh báo & Ghi chú can thiệp
- **Tác nhân**: Giáo viên (`teacher`).
- **Tiền điều kiện**: Giáo viên đã đăng nhập và được `super_admin` phân công học viên trong `teacher_assignments`.
- **Luồng chính**:
  1. Giáo viên gọi `GET /api/v1/teacher/learners` — hệ thống kiểm tra phạm vi phân công trên MongoDB và lấy thống kê số bài/ghi chú từ **Neo4j** (`TeacherGraph`).
  2. Giáo viên xem cảnh báo `GET /api/v1/teacher/alerts` và bằng chứng học tập `GET /api/v1/teacher/learners/{learner}/evidence`.
  3. Giáo viên gửi ghi chú can thiệp `POST /api/v1/teacher/intervention-notes` — dữ liệu được ghi trực tiếp thành node `InterventionNote` nối `(:Teacher)-[:WROTE]->(:InterventionNote)-[:ABOUT]->(:Learner)` trên **Neo4j**.
  4. Giáo viên giao bài tập bổ trợ `POST /api/v1/teacher/assignments` (lưu MongoDB) và xử lý cảnh báo `POST /api/v1/teacher/alerts/{alert}/resolve`.
- **Luồng thay thế**: Học viên không nằm trong `teacher_assignments` của giáo viên → Backend trả `403 Forbidden`. Nếu Neo4j lỗi khi ghi chú → trả `503 Service Unavailable` để tránh lệch dữ liệu.
- **Hậu điều kiện**: Cảnh báo chuyển `resolved`, bài tập và ghi chú can thiệp được lưu trữ.

##### UC-08 & UC-10: Nhập liệu Catalog 2 pha (Stage → Apply)
- **Tác nhân**: Admin (`admin` tải lên) và Super Admin (`super_admin` duyệt áp dụng).
- **Tiền điều kiện**: Đăng nhập qua `google.admin`.
- **Luồng chính**:
  1. Admin tải file XLSX/PDF qua `POST /api/v1/admin/imports/file`.
  2. Backend tạo `admin_import_runs` (`status = queued`), đẩy job `RunAdminImport` vào **Redis Queue**.
  3. Queue Worker phân tích file, ghi các bản ghi tạm vào `staged_items` (MongoDB) và cập nhật `status = staged`.
  4. Super Admin kiểm tra `staged_items` và gọi `POST /api/v1/admin/imports/file/runs/{id}/apply`.
  5. Backend mở MongoDB transaction, áp dụng các mục hợp lệ vào catalog (`courses`, `units`, `lessons`, `vocabularies`), ghi `operations_audits` và cập nhật trạng thái `applied`.
- **Luồng thay thế**: File sai định dạng hoặc lock đang giữ bởi tiến trình khác (`admin_import_locks`) → trả lỗi xung đột hoặc đánh dấu `failed`.
- **Hậu điều kiện**: Catalog được cập nhật an toàn; sẵn sàng đồng bộ sang Neo4j (`nosql:sync-graph`) và Elasticsearch (`nosql:index-search`).

---

#### 3.3.3. Sơ đồ Hoạt động (Activity Diagram)

**Luồng 1: Tìm kiếm từ vựng đa tầng (Elasticsearch + Fallback MongoDB)**

```mermaid
flowchart TD
    Start(["Bắt đầu: Người dùng nhập từ khóa q"]) --> CheckCache{"Redis Cache\ncó kết quả?"}
    CheckCache -- Có --> ReturnCache["Trả kết quả từ Cache"] --> End(["Kết thúc"])
    CheckCache -- Không --> TryES["Truy vấn Elasticsearch\nIndex: vocabularies (fuzzy / edge_ngram)"]
    TryES --> ESOK{"ES phản hồi\nthành công?"}
    ESOK -- Có --> Reconcile["Đối chiếu ID với MongoDB\n(lọc bản ghi hợp lệ, lấy nội dung mới nhất)"]
    Reconcile --> SetSourceES["Gán meta.source = elasticsearch"] --> End
    ESOK -- Không / Timeout --> LogWarn["Ghi log cảnh báo ES"]
    LogWarn --> FallbackMongo["Truy vấn Regex trực tiếp trên MongoDB\ncollection: vocabularies"]
    FallbackMongo --> SetSourceMongo["Gán meta.source = mongodb"] --> End
```

**Luồng 2: Nhập liệu Catalog 2 pha (Queue + Transaction)**

```mermaid
flowchart TD
    S(["Admin upload file XLSX/PDF"]) --> CreateRun["Tạo admin_import_runs (MongoDB)\nstatus = queued"]
    CreateRun --> PushQueue["Đẩy job vào Redis Queue"]
    PushQueue --> Worker["Queue Worker nhận job\nChiếm lock admin_import_locks"]
    Worker --> Parse["Trích xuất & chuẩn hóa dòng dữ liệu"]
    Parse --> Valid{"Dữ liệu hợp lệ?"}
    Valid -- Có --> Stage["Ghi staged_items (MongoDB)\nstatus = staged"]
    Valid -- Không --> Fail["Ghi lỗi & status = failed"]
    Stage --> Review["Super Admin kiểm tra staged_items"]
    Review --> Apply["Bấm Apply trong MongoDB Transaction"]
    Apply --> Upsert["Upsert vào courses/units/lessons/vocabularies\nGhi operations_audits"]
    Upsert --> Done(["Hoàn tất: status = applied"])
```

---

#### 3.3.4. Sơ đồ Tuần tự (Sequence Diagram)

**Tuần tự 1: Ghi nhận câu trả lời học tập & Cập nhật đa CSDL (MongoDB + Redis + Cassandra)**

```mermaid
sequenceDiagram
    actor L as Learner (Next.js)
    participant API as Laravel API
    participant MDB as MongoDB (rs0)
    participant RDS as Redis (ZSET/HLL)
    participant CAS as Cassandra 5

    L->>API: POST /api/v1/learning/sessions/{id}/attempts (request_id)
    API->>MDB: Kiểm tra idempotency (request_id)
    alt request_id đã tồn tại
        MDB-->>API: Trả bản ghi cũ
        API-->>L: 200 OK (idempotent replay)
    else request_id mới
        API->>MDB: Begin Transaction -> Insert learning_events & Update progress
        MDB-->>API: Commit OK
        par Cập nhật store phụ (Observer / Sync)
            API->>RDS: ZINCRBY leaderboard:{YYYY-Www} 1 user_id (nếu đúng)
            API->>RDS: PFADD dau:{YYYY-MM-DD} user_id
            API->>CAS: INSERT INTO learning_events_by_user (user_id, event_month, ...)
        end
        API-->>L: 201 Created (event + progress)
    end
```

**Tuần tự 2: Xem lộ trình bài học tiên quyết (Neo4j + MongoDB)**

```mermaid
sequenceDiagram
    actor L as Learner (Next.js)
    participant API as Laravel API
    participant N4J as Neo4j 5
    participant MDB as MongoDB (rs0)

    L->>API: GET /api/v1/lessons/{lesson}/path
    API->>N4J: Cypher MATCH (l:Lesson {id})-[:REQUIRES*1..]->(pre:Lesson)
    alt Neo4j khả dụng
        N4J-->>API: Danh sách ID bài tiên quyết & từ vựng liên quan
        API->>MDB: Lọc các bài có status = published & tiến độ user
        MDB-->>API: Dữ liệu bài học hợp lệ
        API-->>L: 200 OK (meta.source = neo4j)
    else Neo4j không phản hồi
        N4J--xAPI: Connection error
        API-->>L: 200 OK (prerequisites = [], meta.source = unavailable)
    end
```

---

#### 3.3.5. Sơ đồ Trạng thái (State Machine)

**Đối tượng 1: Vòng đời Cảnh báo Giám sát (`supervision_alerts` trên MongoDB)**

```mermaid
stateDiagram-v2
    [*] --> open: Scheduler chạy supervision:evaluate\nvi phạm AlertRule (active_fingerprint unique)
    open --> resolved: Giáo viên gọi POST /teacher/alerts/{id}/resolve\n(cập nhật resolved_at, resolved_by)
    resolved --> [*]
```
- *Tính nhất quán*: Lưu trên **MongoDB** với Partial Unique Index `active_fingerprint` để tránh tạo trùng cảnh báo đang mở (`open`). Chuyển trạng thái cần **nhất quán mạnh (Strong)** trong transaction.

**Đối tượng 2: Vòng đời Tiến trình Nhập liệu (`admin_import_runs` trên MongoDB)**

```mermaid
stateDiagram-v2
    [*] --> queued: Admin upload file (tạo run)
    queued --> processing: Queue Worker (Redis) nhận job
    processing --> staged: Trích xuất thành công staged_items
    processing --> failed: Lỗi file / vượt ngưỡng lỗi
    staged --> applied: Super Admin gọi Apply (MongoDB Tx)
    applied --> [*]
    failed --> [*]
```

---

#### 3.3.6. Sơ đồ Luồng dữ liệu (DFD Mức 0 & Mức 1)

**DFD Mức 0 (Context):**

```mermaid
flowchart LR
    U["Học viên / Khách"] -->|Yêu cầu học, tìm kiếm, quiz| P0(("0. Hệ thống\nHọc tiếng Anh\nNoSQL"))
    T["Giáo viên"] -->|Yêu cầu giám sát, ghi chú, giao bài| P0
    A["Admin / Super Admin"] -->|Quản trị catalog, import, vận hành| P0
    P0 -->|Bài học, kết quả tìm kiếm, bảng xếp hạng, thông báo| U
    P0 -->|Cảnh báo, bằng chứng học tập| T
    P0 -->|Báo cáo, audit logs, trạng thái hệ thống| A
```

**DFD Mức 1 (Phân rã tiến trình chính & Kho dữ liệu NoSQL):**

```mermaid
flowchart TB
    U(["Học viên"]) --> P1(("1.0 Xác thực\n& Catalog"))
    U --> P2(("2.0 Học tập\n& FSRS/Quiz"))
    T(["Giáo viên"]) --> P3(("3.0 Giám sát\n& Can thiệp"))
    A(["Admin"]) --> P4(("4.0 Quản trị\n& Import 2 pha"))

    D1[("D1: MongoDB\nusers, courses, lessons,\nprogress, attempts, alerts")]
    D2[("D2: Redis\nsessions, cache,\nleaderboard ZSET, dau HLL")]
    D3[("D3: Neo4j\nCourse/Lesson graph,\nTeacher-Note graph")]
    D4[("D4: Elasticsearch\nvocabularies,\nadmin_audits/prefs/reads")]
    D5[("D5: Cassandra\nlearning_events_by_user")]

    P1 <--> D1
    P1 <--> D2
    P1 <-- "Lộ trình" --> D3
    P1 <-- "Tìm từ vựng" --> D4

    P2 <--> D1
    P2 -->|"ZINCRBY / PFADD / SSE"| D2
    P2 -->|"Ghi sự kiện theo tháng"| D5

    P3 <-- "Đọc tiến độ / bằng chứng" --> D1
    P3 <-->|"Đọc/Ghi Teacher-Note"| D3
    P3 <-- "Truy vấn lịch sử sự kiện" --> D5

    P4 <--> D1
    P4 -->|"Queue job"| D2
    P4 <-->|"Audit / Prefs / Reads"| D4
    P4 -. "nosql:sync-graph" .-> D3
```

---

## 4. YÊU CẦU PHI CHỨC NĂNG (NFR)

| Mã | Nhóm | Yêu cầu (Đo được) | Cách kiểm chứng |
|---|---|---|---|
| **NFR-01** | Hiệu năng (Tìm kiếm) | Truy vấn tìm kiếm & gợi ý từ vựng trên Elasticsearch đạt độ trễ **p95 < 80 ms** với tập 10.000+ từ vựng. | Benchmark HTTP API `/api/v1/vocabulary/search` & `/suggest` (k6 / curl). |
| **NFR-02** | Hiệu năng (In-Memory) | Đọc bảng xếp hạng tuần (`ZREVRANGE`) và ghi nhận điểm/DAU (`ZINCRBY`/`PFADD`) trên Redis đạt **p95 < 15 ms**. | `scripts/nosql/benchmark.sh` & Redis latency check. |
| **NFR-03** | Khả năng sẵn sàng & Suy giảm duyên dáng | Khi tắt 1 trong các store phụ (Elasticsearch, Neo4j, Redis leaderboard hoặc Cassandra), API học tập và catalog chính **không trả lỗi 500**, tự động fallback về MongoDB hoặc trả trạng thái `unavailable`. | Tắt từng container (`docker compose stop elasticsearch neo4j`) và chạy test/API check. |
| **NFR-04** | Nhất quán dữ liệu (Consistency) | Giao dịch nghiệp vụ (đăng ký, quiz attempt, FSRS review, apply import) đảm bảo **Strong Consistency** qua MongoDB Replica Set `rs0` ACID Transaction + `lockForUpdate`. Bảng xếp hạng, DAU, đồ thị Neo4j, index ES chấp nhận **Eventual Consistency** (đồng bộ tức thì qua Observer hoặc định kỳ mỗi giờ). | Kiểm thử `tests/Feature/NoSql/MongoIntegrityTest.php` & `PolyglotLiveE2ETest`. |
| **NFR-05** | Bảo mật & Phân quyền | 100% API trình duyệt bảo vệ bằng Laravel Session + CSRF (`X-XSRF-TOKEN`); Admin bắt buộc qua Google OAuth (`google.admin`); mật khẩu băm bằng Bcrypt/Argon2; giới hạn tần suất AI `20 req/phút` và Auth `3–10 req/phút`. | PHPUnit `SecurityAndObservabilityTest`, `AdminMiddlewareTest`, `RoleCapabilityTest`. |
| **NFR-06** | Tính toàn vẹn & Chống trùng lặp | 100% sự kiện học tập (`learning_events`), đánh giá FSRS (`vocabulary_reviews`), import (`admin_import_runs`) và kiểm toán (`operations_audits`) chống ghi trùng qua Partial Unique Index trên `request_id`. | Kiểm thử idempotency trong PHPUnit suite. |
| **NFR-07** | Sao lưu & Khôi phục | Sao lưu và khôi phục toàn bộ dữ liệu MongoDB (`MongoBackupService` / `scripts/nosql/backup.sh`, `restore.sh`) hoàn thành trong **< 15 phút** cho dữ liệu đồ án, không mất collection/index. | Chạy kịch bản xóa dữ liệu → restore → đếm lại số bản ghi (`BACKUP_RESTORE.md`). |
| **NFR-08** | Khả năng kiểm thử & Bảo trì | Mã nguồn đạt chuẩn Laravel Pint, vượt qua toàn bộ bộ test PHPUnit (backend) và Vitest (frontend/admin-frontend). | `./vendor/bin/pint --test`, `php artisan test`, `vitest run`. |

---

## 5. YÊU CẦU DỮ LIỆU (ĐẶC THÙ NOSQL)

### 5.1. Đặc tính dữ liệu (3V & Vòng đời / TTL)

| Nhóm dữ liệu | Volume (Quy mô ước tính) | Velocity (Tần suất đọc/ghi) | Variety (Cấu trúc dữ liệu) | Vòng đời / TTL |
|---|---|---|---|---|
| **Danh mục học liệu (Catalog)** | ~5.000–50.000 bản ghi (~50–200 MB) | Đọc cao (~300 req/s), Ghi thấp (admin import/sửa) | Bán cấu trúc: `metadata`, `hints`, `tags`, `media` lồng nhau (BSON) + quan hệ đồ thị (`REQUIRES`, `TEACHES`) | Vĩnh viễn (soft archive `archived`) |
| **Người dùng, Tiến độ & FSRS** | ~10.000–100.000 học viên; ~1 triệu bản ghi `progress`/`user_vocabularies` | Đọc/Ghi trung bình–cao (~100–200 req/s) | Bán cấu trúc: trạng thái FSRS-6 (`stability`, `difficulty`, `due_at`), hồ sơ, phân quyền | Vĩnh viễn (hoặc ẩn danh hóa khi user xóa tài khoản) |
| **Phiên, Cache, Bảng xếp hạng & Thông báo SSE** | ~10.000–50.000 phiên đồng thời; ~50 MB RAM | Đọc/Ghi rất cao (>1.000 ops/s) | Key-Value, Sorted Set (`ZSET`), HyperLogLog (`HLL`), List/PubSub | Session theo cấu hình; `leaderboard:*` & `dau:*` TTL **14 ngày**; `notifications:stream:*` TTL **300 giây** |
| **Sự kiện học tập & Nhật ký (Time-Series)** | ~1–10 triệu sự kiện/tháng (~1–5 GB) | Ghi rất cao (append-only), Đọc theo `user_id` + khoảng thời gian | Wide-Column (`user_id, event_month` partition, `occurred_at DESC, id DESC` clustering) + BSON `metadata` | Lưu trữ dài hạn trên Cassandra/MongoDB (có thể áp chính sách lưu trữ theo tháng) |
| **Đồ thị Lộ trình & Giám sát Giáo viên** | ~100.000–1.000.000 đỉnh & cạnh | Đọc trung bình (~50–100 req/s), Ghi theo sự kiện phân công/ghi chú/sync | Property Graph: Đỉnh (`Course`, `Unit`, `Lesson`, `Vocabulary`, `Topic`, `Teacher`, `Learner`, `InterventionNote`) & Cạnh có hướng | Vĩnh viễn (đồ thị catalog dựng lại nguyên tử từ MongoDB; ghi chú lưu gốc trên Neo4j) |

### 5.2. Mô hình khái niệm & Từ điển dữ liệu cốt lõi

```mermaid
erDiagram
    ROLE ||--o{ USER : "has"
    USER ||--o{ ENROLLMENT : "enrolls"
    COURSE ||--o{ ENROLLMENT : "contains"
    LEVEL ||--o{ COURSE : "classifies"
    CATEGORY ||--o{ COURSE : "groups"
    COURSE ||--o{ UNIT : "has"
    UNIT ||--o{ LESSON : "contains"
    LESSON ||--o{ LESSON : "requires (prerequisite)"
    LESSON ||--o{ VOCABULARY : "teaches"
    TOPIC ||--o{ VOCABULARY : "categorizes"
    USER ||--o{ LEARNING_SESSION : "starts"
    LEARNING_SESSION ||--o{ LEARNING_EVENT : "emits"
    USER ||--o{ PROGRESS : "tracks"
    LESSON ||--o{ PROGRESS : "measured_by"
    LESSON ||--o{ QUIZ : "has"
    QUIZ ||--o{ ATTEMPT : "attempted_in"
    USER ||--o{ USER_VOCABULARY : "studies"
    USER_VOCABULARY ||--o{ VOCABULARY_REVIEW : "reviewed_by (FSRS-6)"
    USER ||--o{ TEACHER_ASSIGNMENT : "supervises / assigned_to"
    USER ||--o{ SUPERVISION_ALERT : "triggers"
    USER ||--o{ INTERVENTION_NOTE : "writes / about"
```

**Từ điển dữ liệu các thực thể chính (mức khái niệm):**

| Thực thể | Thuộc tính chính | Kiểu | Bắt buộc | Ví dụ |
|---|---|---|---|---|
| **User** | `id`, `name`, `email`, `password`, `google_id`, `role_id`, `locked_at` | Int, String, DateTime | `id`, `email`, `role_id` | `id: 7, email: "learner@example.com"` |
| **Course** | `id`, `title`, `slug`, `level_id`, `category_id`, `status`, `source_system`, `external_id` | Int, String | `id`, `title`, `slug`, `status` | `slug: "english-a1-basics", status: "published"` |
| **Lesson** | `id`, `course_id`, `unit_id`, `title`, `slug`, `sort_order`, `status` | Int, String | `id`, `course_id`, `title`, `slug` | `id: 12, slug: "greetings-1"` |
| **Vocabulary** | `id`, `lesson_id`, `topic_id`, `word`, `phonetic`, `meaning`, `definition`, `tags`, `audio_url` | Int, String, Array | `id`, `word`, `meaning` | `word: "resilient", meaning: "kiên cường"` |
| **LearningEvent** | `id`, `user_id`, `learning_session_id`, `event_type`, `request_id`, `is_correct`, `hint_level`, `pronunciation_score`, `duration_ms`, `occurred_at`, `metadata` | Int, String, Bool, Float, DateTime, Object | `id`, `user_id`, `event_type`, `request_id`, `occurred_at` | `event_type: "answer", is_correct: true` |
| **UserVocabulary** | `id`, `user_id`, `vocabulary_id`, `stability`, `difficulty`, `reps`, `lapses`, `state`, `due_at` | Int, Float, DateTime | `id`, `user_id`, `vocabulary_id` | `stability: 4.52, state: "review"` |
| **SupervisionAlert** | `id`, `learner_id`, `alert_rule_id`, `severity`, `status`, `active_fingerprint`, `evidence`, `resolved_at` | Int, String, Object, DateTime | `id`, `learner_id`, `status` | `status: "open", severity: "high"` |

---

## 6. MẪU TRUY CẬP DỮ LIỆU (ACCESS PATTERNS)

| Mã | Mẫu truy cập (Access Pattern) | Loại | Tham số đầu vào | Tần suất | Độ trễ mục tiêu | Nhất quán | Store phục vụ |
|---|---|---|---|---|---|---|---|
| **AP-01** | Đọc/ghi phiên đăng nhập & xác thực người dùng | Đọc/Ghi | `session_id`, `email`, `google_id` | Rất cao | < 15 ms | Strong | Redis (Session) + MongoDB (`users`, `roles`) |
| **AP-02** | Lấy danh sách khóa học, chủ đề, bài học đã `published` | Đọc | `category_id`, `level_id`, `course_id` | Rất cao | < 30 ms | Eventual | Redis (Cache) + MongoDB (`courses`, `units`, `lessons`) |
| **AP-03** | Tìm kiếm từ vựng mờ & gợi ý tiền tố khi gõ | Đọc | `q`, `topic_id`, `limit` | Cao | < 80 ms | Eventual | Elasticsearch (`vocabularies`) → Fallback MongoDB |
| **AP-04** | Truy vấn chuỗi bài học tiên quyết & từ vựng đồng chủ đề | Đọc | `lesson_id`, `course_id` | Trung bình | < 100 ms | Eventual | Neo4j (`REQUIRES*`, `TEACHES`, `IN_TOPIC`) + MongoDB |
| **AP-05** | Đọc/cập nhật ghi danh & tiến độ học tập theo khóa | Đọc/Ghi | `user_id`, `course_id`, `lesson_id` | Cao | < 40 ms | Strong | MongoDB (`enrollments`, `progress`) |
| **AP-06** | Ghi nhận sự kiện học tập có chống trùng lặp (`request_id`) | Ghi | `user_id`, `session_id`, `request_id` | Rất cao | < 40 ms | Strong | MongoDB (`learning_events`) + Cassandra (`learning_events_by_user`) |
| **AP-07** | Đọc lịch sử sự kiện học tập của học viên theo tháng | Đọc | `user_id`, `event_month`, `limit` | Trung bình | < 50 ms | Eventual | Cassandra (`learning_events_by_user`) / MongoDB |
| **AP-08** | Bắt đầu, trả lời câu hỏi và chấm điểm Quiz | Đọc/Ghi | `user_id`, `quiz_id`, `attempt_id` | Cao | < 50 ms | Strong | MongoDB (`quizzes`, `attempts`, `attempt_answers`) |
| **AP-09** | Lấy thẻ từ vựng đến hạn & cập nhật trạng thái FSRS-6 | Đọc/Ghi | `user_id`, `vocabulary_id`, `rating` | Cao | < 50 ms | Strong | MongoDB (`user_vocabularies`, `vocabulary_reviews`, `bookmarks`) |
| **AP-10** | Lưu phiên luyện nghe YouTube & kết quả trợ lý AI | Đọc/Ghi | `user_id`, `external_id`, `learning_event_id` | Trung bình | < 100 ms | Strong | MongoDB (`media_listening_sessions`, `learning_assistance_results`) |
| **AP-11** | Cộng điểm bảng xếp hạng tuần & đọc Top N + DAU | Đọc/Ghi | `week_key`, `date_key`, `user_id` | Rất cao | < 15 ms | Eventual | Redis (`ZSET leaderboard:*`, `HLL dau:*`) |
| **AP-12** | Đẩy và stream thông báo thời gian thực (SSE) cho học viên | Đọc/Ghi | `user_id`, `notification_key` | Trung bình | < 20 ms | Eventual | MongoDB (`learner_notifications`) + Redis (`List`/`PubSub`) |
| **AP-13** | Lấy danh sách học viên, số liệu giám sát & cảnh báo theo GV | Đọc/Ghi | `teacher_id`, `learner_id`, `alert_id` | Trung bình | < 80 ms | Strong | MongoDB (`teacher_assignments`, `supervision_alerts`) + Neo4j (`TeacherGraph`) |
| **AP-14** | Ghi/đọc ghi chú can thiệp của giáo viên & giao bài tập | Đọc/Ghi | `teacher_id`, `learner_id` | Trung bình | < 60 ms | Strong | Neo4j (`InterventionNote`) + MongoDB (`assignments`) |
| **AP-15** | Quản trị CRUD & Publish/Archive/Delete (kiểm tra `RESTRICT`) | Đọc/Ghi | `entity_id`, `status` | Thấp | < 80 ms | Strong | MongoDB (Transaction + `CascadesDeletes`) |
| **AP-16** | Nhập liệu Catalog 2 pha (Stage Queue → Apply Transaction) | Ghi | `admin_import_run_id`, `file` | Thấp | < 200 ms (enqueue) | Strong | Redis (Queue) + MongoDB (`admin_import_runs`, `staged_items`) |
| **AP-17** | Quản lý tài khoản, vai trò & phân công giáo viên | Đọc/Ghi | `user_id`, `teacher_id`, `learner_id` | Thấp | < 60 ms | Strong | MongoDB (`users`, `roles`, `teacher_assignments`) + Neo4j |
| **AP-18** | Tổng hợp báo cáo học tập, quiz, FSRS & xuất CSV | Đọc | `date_range`, `course_id` | Thấp | < 500 ms | Eventual | MongoDB Aggregation Pipeline |
| **AP-19** | Lọc/thống kê audit logs, lưu tùy chọn & trạng thái đọc Admin | Đọc/Ghi | `user_id`, `action`, `occurred_at` | Thấp | < 100 ms | Eventual | Elasticsearch (`english_learning_admin_*`) → Fallback MongoDB |
| **AP-20** | Kiểm tra sức khỏe 5 CSDL, cấu hình Quota/AlertRule & Backup | Đọc/Ghi | `service`, `version`, `backup_id` | Thấp | < 300 ms | Strong | All 5 NoSQL Stores + MongoDB (`quota_policies`, `alert_rules`) |

---

## 7. YÊU CẦU GIAO DIỆN

### 7.1. Giao diện người dùng (UI)
1. **Learner Web App (`frontend/` — cổng `3000`)**:
   - Trang chủ & Danh mục khóa học (`/`, `/courses`, `/courses/[id]`), Tra cứu từ vựng (`/vocabulary`), Phiên học tương tác (`/session/[id]`), Ôn tập FSRS (`/review`, `/flashcards`), Làm bài kiểm tra (`/quiz`), Luyện nghe YouTube (`/listening`, `/listening/[video]`), Bài tập được giao (`/assignments`), Tiến độ & Bảng xếp hạng (`/progress`), Nhập từ vựng cá nhân (`/import`), Hồ sơ cá nhân (`/profile`), Cổng giáo viên (`/teacher`) và Xác thực (`/login`, `/register`, `/forgot-password`, `/reset-password`, `/verify-email`).
2. **Admin & Teacher Control Center (`admin-frontend/` — cổng `3001`)**:
   - Đăng nhập Google Admin (`/login`), Tổng quan (`/dashboard`), Quản trị Catalog (`/courses`, `/lessons`, `/levels`, `/topics`, `/vocabulary`, `/vocabulary-sets`, `/decks`, `/flashcards`, `/quizzes`, `/quiz-management`), Nhập liệu file (`/import-file`), Quản lý người dùng & vai trò (`/users`, `/users/[id]`, `/roles`), Tiến độ & Phân tích (`/progress`, `/user-progress`, `/analytics`, `/reports`, `/spaced-repetition`), Thông báo & Cài đặt (`/notifications`, `/settings`), Vận hành & Super Admin (`/operations`, `/super-admin`, `/audit-logs`).

### 7.2. Giao diện API (REST API `/api/v1/*`)
- Toàn bộ endpoint trình duyệt nằm trong `routes/spa.php` (tiền tố `/api/v1`), chuẩn hóa phản hồi JSON (`ApiResponse` envelope: `data`, `meta`, `errors`).
- Xác thực dựa trên Cookie Session + `/api/v1/csrf-cookie` (`X-XSRF-TOKEN`).
- Endpoint giám sát sức khỏe hệ thống: `GET /health` và `GET /api/v1/health` kiểm tra đồng thời kết nối MongoDB và Redis; `POST /api/v1/admin/operations/service-probes` kiểm tra toàn bộ các CSDL và dịch vụ liên kết.

### 7.3. Giao diện phần cứng & phần mềm (Docker Compose Local/Demo)

| Dịch vụ / Thành phần | Image / Phiên bản | Cổng | Vai trò |
|---|---|---|---|
| **App & Queue & Scheduler** | PHP 8.5 / Laravel 13.8 | `8080` (qua Nginx 1.28) | Core API, Queue Worker (`redis`), Scheduler (`schedule:work`) |
| **MongoDB** | `mongo:8` (`--replSet rs0`) | `27017` | CSDL chính (Document Store, ACID Transactions) |
| **Redis** | `redis:8-alpine` | `6379` | Session, Cache, Queue, ZSET Leaderboard, HyperLogLog DAU, SSE |
| **Neo4j** | `neo4j:5-community` | `7474` (HTTP), `7687` (Bolt) | Đồ thị lộ trình bài học & mạng lưới giám sát giáo viên |
| **Apache Cassandra** | `cassandra:5.0` | `9042` (CQL v4) | Wide-Column Store lưu `learning_events_by_user` |
| **Elasticsearch** | `elasticsearch:8.15.0` | `9200` | Tìm kiếm từ vựng mờ/autocomplete & kho phân tích admin |
| **GUI Tools (Dev/Demo)** | `mongo-express:1`, `redis-commander`, `kibana:8.15.0`, Neo4j Browser, `cqlsh` | `8082`, `8083`, `5601`, `7474` | Trực quan hóa và kiểm chứng truy vấn NoSQL |

---

## 8. MA TRẬN TRUY VẾT YÊU CẦU (RTM)

| Mã FR | Mã AP | CSDL NoSQL & Cấu trúc lưu trữ chính | Cách kiểm chứng (Test / Script) |
|---|---|---|---|
| **FR-01, FR-02, FR-03** | AP-01 | **Redis** (Session) + **MongoDB** (`users`, `roles`) | `LoginTest`, `RegistrationTest`, `SocialLoginTest`, `AdminGoogleLoginTest`, `AccountAnonymizationTest` |
| **FR-04** | AP-02 | **Redis** (Cache) + **MongoDB** (`courses`, `units`, `lessons`, `topics`) | `CatalogSeederTest`, `CatalogMongoRelationsTest` |
| **FR-05, FR-18** | AP-03 | **Elasticsearch** (`vocabularies` index) + **MongoDB** (Fallback) | `PolyglotLiveE2ETest`, `scripts/nosql/queries/queries.es.http` |
| **FR-06** | AP-04 | **Neo4j** (`Course`, `Unit`, `Lesson`, `Vocabulary`, `Topic` + `REQUIRES`) + **MongoDB** | `PolyglotLiveE2ETest`, `scripts/nosql/queries/queries.cypher` |
| **FR-07, FR-09** | AP-05 | **MongoDB** (`enrollments`, `progress`, `learning_sessions`) | Feature tests trong `tests/Feature/Api/` |
| **FR-08** | AP-06, AP-07 | **MongoDB** (`learning_events`) + **Cassandra** (`learning_events_by_user`) + **Redis** | `MongoIntegrityTest`, `SyncCassandra`, `CassandraService` |
| **FR-10, FR-11** | AP-08 | **MongoDB** (`quizzes`, `attempts`, `attempt_answers`, `vocabulary_quiz_sessions`) | `ApiContractParityTest`, `LegacyControllerApiParityTest` |
| **FR-12, FR-13** | AP-09 | **MongoDB** (`user_vocabularies`, `vocabulary_reviews`, `bookmarks`) | `FsrsSchedulerTest`, `BackfillFsrsStateTest` |
| **FR-14, FR-15** | AP-10 | **MongoDB** (`media_listening_sessions`, `learning_assistance_results`) | `LexiLingoClientTest` |
| **FR-16** | AP-11 | **Redis** (`ZSET leaderboard:{YYYY-Www}`, `HLL dau:{YYYY-MM-DD}`) | `PolyglotLiveE2ETest`, `scripts/nosql/queries/queries.redis.txt` |
| **FR-17** | AP-12 | **MongoDB** (`learner_notifications`) + **Redis** (`notifications:stream:*`, Pub/Sub) | `RealtimeNotificationService` / `DemoNotification` |
| **FR-19, FR-20, FR-21** | AP-13, AP-14 | **Neo4j** (`Teacher`, `Learner`, `InterventionNote`) + **MongoDB** (`teacher_assignments`, `supervision_alerts`, `assignments`) | `SupervisionAlertServiceTest`, `RoleCapabilityTest` |
| **FR-22, FR-23** | AP-15, AP-16 | **MongoDB** (Catalog + `admin_import_runs`, `staged_items`) + **Redis** (Queue) | `FileCatalogRowExtractorTest`, `FileCatalogTreeBuilderTest`, `tests/Feature/Admin/` |
| **FR-24, FR-25** | AP-17, AP-18 | **MongoDB** (`users`, `teacher_assignments`, Aggregation) + **Neo4j** | `PromoteSuperAdminTest`, `RoleCapabilityTest` |
| **FR-26, FR-28** | AP-19 | **Elasticsearch** (`english_learning_admin_preferences/reads/audits`) + **MongoDB** | `SecurityAndObservabilityTest`, `scripts/nosql/BACKUP_RESTORE.md` |
| **FR-27** | AP-20 | **All 5 NoSQL** (`nosql:status`, `service-probes`) + **MongoDB** (`quota_policies`, `alert_rules`) | `NosqlStatus`, `scripts/nosql/demo-e2e.sh` |
