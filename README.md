# Website học tiếng Anh

Hệ thống học tiếng Anh gồm Laravel API, learner Next.js và admin Next.js của
Nhóm 8. Xem [sơ đồ dữ liệu và hướng dẫn cho nhánh phân vai](docs/role-stores.md).
Tài liệu đồ án (SRS, báo cáo, PLAN, SCHEMA) lưu cục bộ trong `docs/nosql/`, **không đưa lên Git**;
các script/truy vấn chạy được nằm ở [`scripts/nosql/`](scripts/nosql/).

## Công nghệ

- Laravel 13, PHP 8.5
- Nginx 1.28, Redis 8 (session/cache/queue/bảng xếp hạng)
- **MongoDB 8** (Document — CSDL chính, replica set), **Redis 8** (Key-Value — session/cache/queue/bảng xếp hạng), **Neo4j 5** (Graph — giáo viên và lộ trình), **Apache Cassandra 5** (Column-based / Wide-Column — sự kiện học tập theo phân vùng), **Elasticsearch 8** (Search Engine — quản trị và tìm kiếm từ vựng) — truy vấn mẫu tại [`scripts/nosql/queries/`](scripts/nosql/queries/)
- Bootstrap 5.3 qua CDN
- PHPUnit và Laravel Pint

## Cài đặt cho thành viên nhóm

Yêu cầu:

- Docker Desktop hoặc Docker Engine có Compose, tối thiểu ~5 GB RAM trống (Elasticsearch 1.5 GB + Neo4j 1 GB + MongoDB).
- Chỉ khi chạy `scripts/nosql/demo-e2e.sh` hoặc test trực tiếp trên máy host: PHP 8.3+ có extension `mongodb`, Composer, `curl`, `lsof`.
- Chỉ khi chạy giao diện Next.js: Node 22+, `pnpm` (learner) và `npm` (admin).

### 1. Clone repository

```bash
git clone https://github.com/InfinityZero3000/php-learning-english-web.git
cd php-learning-english-web
```

Trong bản cục bộ đã có nhánh, chạy `git switch feat/role-based-nosql`. Nếu dùng máy khác, cần nhận nhánh này từ người giữ mã nguồn.

### 2. Khởi tạo môi trường

Tạo `.env` cá nhân từ file mẫu. Không gửi file này cho thành viên khác và không commit lên Git.

```bash
cp .env.example .env
```

Các biến development quan trọng:

| Biến | Giá trị mặc định | Mục đích |
|---|---|---|
| `APP_KEY` | Để trống ban đầu | Khóa mã hóa của Laravel; tạo ở bước tiếp theo |
| `APP_URL` | `http://localhost:8080` | URL chạy local |
| `APP_PORT` | `8080` | Port website trên máy host |
| `MONGODB_URI` | `mongodb://mongo:27017/?replicaSet=rs0` | Kết nối MongoDB (replica set rs0 để dùng transaction) |
| `MONGODB_DATABASE` | `english_learning` | Database local |
| `REDIS_HOST` | `redis` | Tên service Redis trong Docker |

Các giá trị này chỉ dành cho development. Production/Fly.io phải dùng secrets
riêng theo [Production Environment Variables](docs/PRODUCTION_ENV.md) và
[Development Workflow](docs/DEVELOPMENT_WORKFLOW.md).

### 3. Build và cài dependency

```bash
docker compose build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
```

Lệnh `key:generate` tự ghi `APP_KEY` vào `.env`. Mỗi thành viên dùng key local riêng; không copy key production vào máy cá nhân.

### 4. Khởi động và tạo database

```bash
docker compose up -d
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan nosql:sync-roles --import-legacy
```

Kiểm tra trạng thái container:

```bash
docker compose ps
```

`mongo`, `redis`, `elasticsearch` và `neo4j` phải ở trạng thái healthy. Sau đó mở
<http://localhost:8080>. Các công cụ GUI chỉ có trong `compose.yaml` cho local/dev:

| Công cụ | URL | Dùng cho |
|---|---|---|
| mongo-express | <http://localhost:8082> | Xem/sửa document MongoDB |
| Redis Commander | <http://localhost:8083> | Xem key, ZSET, HyperLogLog |
| Kibana | <http://localhost:5601> | Xem index/document Elasticsearch và chạy truy vấn trong Dev Tools; local không cần đăng nhập |
| Neo4j Browser | <http://localhost:7474> | Truy vấn Cypher (user `neo4j`) |
| Cassandra (`cqlsh`) | `docker compose exec cassandra cqlsh` | Truy vấn CQL trên bảng `english_learning.learning_events_by_user` |

Trong Kibana, mở **Discover** và tạo data view `vocabularies` (chọn không dùng trường thời gian) để xem từ vựng. Tạo thêm data view `english_learning_admin_*` để xem dữ liệu quản trị. **Dev Tools → Console** cho phép chạy truy vấn như `GET vocabularies/_search`. Khi chỉ cần khởi động UI Elasticsearch, chạy `docker compose up -d kibana`.

Dữ liệu mẫu cho demo (chạy theo thứ tự, lặp lại an toàn):

```bash
docker compose exec app php artisan db:seed --class=TestUserSeeder   # learner/teacher/admin/superadmin@example.com, mật khẩu password123
docker compose exec app php artisan db:seed --class=MongoSeeder      # 5.000 sự kiện học, bảng xếp hạng Redis, catalog
docker compose exec app php artisan db:seed --class=RoleDemoSeeder  # phân công, bài tập và ghi chú mẫu
docker compose exec app php artisan nosql:sync-roles                 # đồ thị giáo viên và báo cáo admin
docker compose exec app php artisan nosql:sync-graph                 # Mongo -> Neo4j
docker compose exec app php artisan nosql:index-search --fresh       # Mongo -> Elasticsearch
docker compose exec app php artisan nosql:sync-cassandra --fresh     # Mongo -> Cassandra (Wide-Column)
docker compose exec app php artisan nosql:status                     # OK/DOWN cho các CSDL, thoát mã 1 nếu có CSDL không phản hồi
```

Các cổng CSDL/GUI chỉ mở trên `127.0.0.1` (không ra mạng LAN) vì Mongo/Redis/Elasticsearch không bật xác thực ở môi trường dev.

| Dịch vụ | Cổng host | Ghi chú |
|---|---|---|
| App (nginx) | 8080 | `APP_PORT` |
| MongoDB | 27017 | `FORWARD_MONGO_PORT` |
| Redis | 6379 | `FORWARD_REDIS_PORT` |
| Elasticsearch | 9200 | `FORWARD_ES_PORT` |
| Kibana | 5601 | `KIBANA_PORT`; giao diện Elasticsearch |
| Neo4j HTTP / Bolt | 7474 / 7687 | `FORWARD_NEO4J_*`; user `neo4j`, mật khẩu `secretpass` (`NEO4J_PASSWORD`) |
| Cassandra CQL | 9042 | `FORWARD_CASSANDRA_PORT`; chạy `docker compose exec cassandra cqlsh` |
| mongo-express / Redis Commander | 8082 / 8083 | `MONGO_EXPRESS_PORT` / `REDIS_COMMANDER_PORT` |

### Giao diện Next.js

Backend chuyển `/` sang learner (`FRONTEND_URL`, mặc định 3000) và `/admin` sang admin (`ADMIN_FRONTEND_URL`, mặc định 3001); hai app này **không** nằm trong Compose:

```bash
cd frontend && pnpm install && pnpm dev          # http://localhost:3000
cd admin-frontend && npm ci && npm run dev       # http://localhost:3001
```

Đăng nhập admin yêu cầu Google OAuth và email nằm trong `ADMIN_GOOGLE_EMAILS` / `SUPER_ADMIN_GOOGLE_EMAILS`; tài khoản `admin@example.com` chỉ dùng cho API/test, không qua được cổng admin web. Learner/teacher đăng nhập bằng email + mật khẩu ở trên.

### Demo 4 CSDL một lệnh

```bash
scripts/nosql/demo-e2e.sh                            # cổng mặc định
FORWARD_MONGO_PORT=27018 scripts/nosql/demo-e2e.sh   # nếu máy đã có mongod chiếm cổng 27017
```

Script khởi động 4 CSDL, migrate, seed, đồng bộ Neo4j/Elasticsearch, chạy truy vấn mẫu và test E2E; dừng với thông báo rõ nếu thiếu công cụ hoặc một CSDL không lên trong thời hạn chờ.
Script chạy PHP **trên máy host**, đọc cổng/mật khẩu từ biến môi trường của shell (không đọc `.env`), nên khi đổi cổng hãy truyền biến như ví dụ trên.
Bước cuối (`PolyglotLiveE2ETest`) xoá và dựng lại key Redis tuần, đồ thị Neo4j và index Elasticsearch; chạy lại seed + sync (hai dòng trên) để có lại dữ liệu demo đầy đủ.

Lưu ý khi demo:

- **MongoDB bắt buộc là replica set** (app dùng transaction/`lockForUpdate`); `mongod` standalone sẽ làm hàng trăm test lỗi `Transaction numbers are only allowed on a replica set member`. Test trong container dùng `mongo:27017`; test trên host dùng `MONGODB_URI=mongodb://127.0.0.1:<cổng>/?directConnection=true`.
- Service `scheduler` chạy `schedule:work` và đồng bộ Elasticsearch + Neo4j từ MongoDB **mỗi giờ** (`NOSQL_SYNC_SCHEDULE=true`; mỗi lần dựng lại toàn bộ nên không chạy dày). Từ vựng/bài học vừa thêm xuất hiện ở tìm kiếm/đồ thị sau tối đa 1 giờ; cần ngay thì chạy `nosql:index-search` và `nosql:sync-graph`. Từ vựng đã xoá chỉ biến mất khỏi index khi chạy `nosql:index-search --fresh`.
- Service `queue` chạy job Redis (vd. admin bấm import); thiếu nó, job nằm im trong hàng đợi.
- Production (Fly.io) chỉ có MongoDB Atlas + Redis; Elasticsearch và Neo4j chỉ có ở môi trường dev/demo, khi đó tìm kiếm tự rơi về Mongo và đường đi bài học trả `unavailable`.
- Backup/restore/import/export: [`scripts/nosql/BACKUP_RESTORE.md`](scripts/nosql/BACKUP_RESTORE.md).

### 5. Làm việc hằng ngày

```bash
docker compose up -d
docker compose exec app php artisan migrate   # tạo index MongoDB + role hệ thống
docker compose exec app php artisan test
```

Dừng project mà vẫn giữ database:

```bash
docker compose down
```

Không dùng `docker compose down -v` trừ khi muốn xóa toàn bộ dữ liệu MongoDB/Redis/Neo4j/Elasticsearch local.

Các điểm kiểm tra:

- `GET /`: chuyển sang learner frontend đã cấu hình.
- `GET /health`: readiness check cho ứng dụng, MongoDB và Redis đang sử dụng.
- `GET /admin`: chuyển sang admin Next.js; admin dùng xác thực session.
- `GET /api/status`: `{"status":"ok","version":"v1"}`.

## Lệnh kiểm tra

```bash
docker compose config
docker compose exec app ./vendor/bin/pint --test
docker compose exec app php artisan test
docker compose exec app php artisan migrate:rollback
docker compose exec app php artisan migrate
docker compose exec redis redis-cli ping
curl http://localhost:8080/health
```

Redis phải trả `PONG`; health endpoint phải trả HTTP 200.

## Tài khoản demo

`database/seeders` chỉ tạo role, level, topic và course mẫu — **không tạo
user nào**. Không có tài khoản đăng nhập sẵn sau `migrate --seed`.

- **Learner**: tạo bằng cách gọi `POST /api/v1/auth/register`, sau đó xác
  minh email — local mặc định `MAIL_MAILER=smtp` nên email không tự đến; xác
  minh nhanh bằng tinker:
  ```bash
  docker compose exec app php artisan tinker --execute="
  \$u = App\Models\User::updateOrCreate(['email' => 'user@example.com'], [
    'name' => 'Demo Learner',
    'password' => Illuminate\Support\Facades\Hash::make('user123'),
    'role_id' => App\Models\Role::where('slug', 'learner')->value('id'),
  ]);
  \$u->markEmailAsVerified();
  "
  ```
  Sau bước này, `user@example.com` / `user123` đăng nhập được qua
  `POST /api/v1/auth/login` như bình thường (khớp `learner_email`/
  `learner_password` trong `postman/local.postman_environment.json`).
- **Admin / Super Admin**: mọi route `/api/v1/admin/catalog/*`, `/admin/users`,
  `/admin/operations/*` và `/admin/imports/*` nằm sau middleware `google.admin`
  — bắt buộc đăng nhập Google thật với email nằm trong `ADMIN_GOOGLE_EMAILS`/
  `SUPER_ADMIN_GOOGLE_EMAILS` (xem
  [Production Environment Variables](docs/PRODUCTION_ENV.md)). Không có cách
  giả lập hợp lệ bằng email/password hay Postman/curl thuần; phải cấu hình
  Google OAuth app thật + hai biến whitelist trên rồi đăng nhập qua trình
  duyệt tại admin frontend. Vì vậy các request admin trong Postman collection
  (folder `0b`, `5`, `6` và phần admin của `8`) chỉ chạy được thủ công sau khi
  đã có session Google-admin thật, không chạy được qua `newman run` một lượt.

## Postman

Bộ Postman collection + environment tại `postman/` là nguồn xác minh API
dùng chung cho toàn bộ `/api/v1` và `/api/admin` — issue tài liệu API (#26)
chỉ liên kết tới đây, không tạo bản sao khác.

```bash
docker compose exec app php artisan migrate:fresh --seed
# Tạo tài khoản learner demo theo mục "Tài khoản demo" ở trên trước khi chạy
# bất kỳ folder nào cần đăng nhập.
# Import postman/php-learning-english-web.postman_collection.json
# và postman/local.postman_environment.json vào Postman, hoặc chạy CLI:
npx newman run postman/php-learning-english-web.postman_collection.json \
  -e postman/local.postman_environment.json --folder "0a - Login as Learner" \
  --folder "2 - Catalog" --folder "3 - Learning"
```

Ứng dụng xác thực bằng session + CSRF cookie (không dùng bearer token), nên
collection cần chạy đúng thứ tự đăng nhập/đăng xuất — xem mô tả trong
collection (`postman/php-learning-english-web.postman_collection.json`) để
biết chi tiết từng folder.

## Cấu trúc phát triển

- `app/Models`: model và quan hệ Eloquent nền.
- `database/migrations`: schema cho nội dung học, quiz và tiến độ.
- `database/seeders`: role, level và topic mẫu; không tạo user.
- `frontend/`: giao diện learner Next.js.
- `admin-frontend/`: giao diện admin và super admin Next.js.
- `routes`: điểm vào web và API.
- `scripts/nosql/`: demo E2E, backup/restore/import/export và truy vấn mẫu cho 4 CSDL.
- `docs/nosql/` (chỉ có trên máy, bị `.gitignore`): tài liệu đồ án — PLAN, SCHEMA, SRS, báo cáo.
- `docs/USER_GUIDE.md`: hướng dẫn learner, teacher, admin và super admin.
- `docs/architecture.md`: ranh giới hệ thống và luồng dữ liệu.
- [`docs/erd/`](docs/erd/): ERD logic MongoDB và sơ đồ dữ liệu Redis, Neo4j, Elasticsearch.
- `docs/DEVELOPMENT_WORKFLOW.md`: branch, push, Pull Request, PHPUnit và CI/CD Fly.io.
- `postman/`: Postman collection + environment dùng chung cho kiểm thử API thủ công.

Controller, Form Request, Policy, Resource và Service chỉ được tạo khi module nghiệp vụ tương ứng bắt đầu.

## Xử lý lỗi thường gặp

- **Cổng bị chiếm (8080, 27017, 6379, 9200, 7474, 7687, 8082, 8083):** đổi `APP_PORT`, `FORWARD_MONGO_PORT`, `FORWARD_REDIS_PORT`, `FORWARD_ES_PORT`, `FORWARD_NEO4J_HTTP_PORT`, `FORWARD_NEO4J_BOLT_PORT`, `MONGO_EXPRESS_PORT` hoặc `REDIS_COMMANDER_PORT` trong `.env`, rồi chạy lại Compose.
- **Elasticsearch/Neo4j chưa healthy:** hai dịch vụ này khởi động chậm (30-60 giây) và cần RAM; chờ rồi chạy `docker compose exec app php artisan nosql:status`.
- **Thiếu application key:** chạy `docker compose exec app php artisan key:generate`.
- **Không kết nối MongoDB:** kiểm tra `docker compose ps`; `mongo` phải healthy và `MONGODB_URI` trỏ `mongo` (replica set `rs0`).
- **Không ghi được storage:** chạy `docker compose exec app chmod -R ug+rw storage bootstrap/cache`.
- **Thay đổi env chưa có hiệu lực:** chạy `docker compose exec app php artisan config:clear`.
- **Muốn làm sạch database dev:** chạy `docker compose exec app php artisan migrate:fresh --seed` (lệnh này xóa mọi collection hiện có).

## Trạng thái triển khai

Auth/profile, catalog, quiz, progress, FSRS, learning session, teacher,
admin/super-admin, tích hợp đa mô hình NoSQL (MongoDB, Redis, Neo4j, Elasticsearch)
và hai giao diện Next.js đã có implementation và test.
OpenAPI đã đồng bộ với runtime (parity hai chiều được `ApiContractParityTest`
khoá). Các việc còn lại trước release là smoke test theo
vai trò trên staging và diễn tập backup/rollback; xem
[`docs/CURRENT_STATUS.md`](docs/CURRENT_STATUS.md), [`docs/PRODUCTION_ENV.md`](docs/PRODUCTION_ENV.md)
và [`docs/architecture.md`](docs/architecture.md).

Quy trình cộng tác và tự động deploy được mô tả tại [Development Workflow](docs/DEVELOPMENT_WORKFLOW.md).
