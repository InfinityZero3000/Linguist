#!/usr/bin/env bash
# ==============================================================================
# Kịch bản khởi tạo & kiểm chứng End-to-End (E2E) cho cả 4 CSDL NoSQL:
#   1. MongoDB 8 (replica set rs0)  + mongo-express (:8082)
#   2. Redis 8                      + redis-commander (:8083)
#   3. Neo4j 5 Community            + Neo4j Browser (:7474 / Bolt :7687)
#   4. Elasticsearch 8.15           + REST API (:9200)
#
# Cách dùng:
#   scripts/nosql/demo-e2e.sh                          # cổng mặc định (Mongo 27017)
#   FORWARD_MONGO_PORT=27018 scripts/nosql/demo-e2e.sh # nếu 27017 đã có mongod chạy sẵn trên máy
#
# Yêu cầu trên máy host: docker compose, php 8.3+ (ext-mongodb), composer install đã chạy, curl, lsof.
# Lưu ý: bước [6/6] chạy PolyglotLiveE2ETest — bài test này XOÁ/dựng lại key Redis tuần, đồ thị
# Neo4j và index Elasticsearch. Chạy lại bước [3/6]-[4/6] (seed + sync) nếu cần khôi phục dữ liệu demo.
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/../.."

DC="${DC:-docker compose}"
DB="${MONGODB_DATABASE:-english_learning}"
MONGO_PORT="${FORWARD_MONGO_PORT:-27017}"
REDIS_PORT="${FORWARD_REDIS_PORT:-6379}"
ES_PORT="${FORWARD_ES_PORT:-9200}"
NEO4J_HTTP_PORT="${FORWARD_NEO4J_HTTP_PORT:-7474}"
NEO4J_BOLT_PORT="${FORWARD_NEO4J_BOLT_PORT:-7687}"
NEO4J_USER="${NEO4J_USERNAME:-neo4j}"
NEO4J_PASS="${NEO4J_PASSWORD:-secretpass}"
CASSANDRA_PORT="${FORWARD_CASSANDRA_PORT:-9042}"

for bin in docker php curl lsof; do
  command -v "$bin" >/dev/null 2>&1 || { echo "Thiếu '$bin' trên máy host." >&2; exit 1; }
done
[ -f vendor/autoload.php ] || { echo "Chưa có vendor/ — chạy 'composer install' trước." >&2; exit 1; }
php -r 'exit(extension_loaded("mongodb") ? 0 : 1);' || { echo "PHP trên host thiếu extension mongodb (pecl install mongodb)." >&2; exit 1; }
[ -f .env ] || { cp .env.example .env && php artisan key:generate --force >/dev/null && echo "Đã tạo .env từ .env.example."; }

# Chờ một điều kiện tối đa $2 lần x 2 giây; hết hạn thì dừng kịch bản thay vì chạy tiếp trên DB chưa sẵn sàng.
wait_for() {
  local label="$1" tries="$2"; shift 2
  for _ in $(seq 1 "$tries"); do
    if "$@" >/dev/null 2>&1; then echo "  ✓ $label sẵn sàng"; return 0; fi
    sleep 2
  done
  echo "  ✗ $label KHÔNG sẵn sàng sau $((tries * 2))s — xem 'docker compose logs' và thử lại." >&2
  exit 1
}

echo "=== [1/6] Khởi động các container NoSQL (MongoDB, Redis, Neo4j, Elasticsearch + GUI) ==="
# Nếu cổng 6379 trên host đã có Redis chạy sẵn thì không cần bind lại redis container; ngược lại khởi động cả redis.
if lsof -nP -iTCP:"$MONGO_PORT" -sTCP:LISTEN >/dev/null 2>&1 && ! $DC ps --status running --services 2>/dev/null | grep -qx mongo; then
  echo "Cổng $MONGO_PORT đang bị tiến trình khác chiếm (mongod cài sẵn?). Chạy lại: FORWARD_MONGO_PORT=27018 $0" >&2
  exit 1
fi
if lsof -nP -iTCP:"$REDIS_PORT" -sTCP:LISTEN >/dev/null 2>&1 && ! $DC ps --status running --services 2>/dev/null | grep -qx redis; then
  echo "Cổng $REDIS_PORT đã có Redis khác chạy trên host: dùng luôn Redis đó, bỏ qua container redis/redis-commander."
  FORWARD_MONGO_PORT="$MONGO_PORT" $DC up -d mongo elasticsearch neo4j cassandra mongo-express
else
  FORWARD_MONGO_PORT="$MONGO_PORT" $DC up -d mongo redis elasticsearch neo4j cassandra mongo-express redis-commander
fi

echo "=== [2/6] Chờ cả 4 CSDL sẵn sàng (Healthcheck) ==="
mongo_ready() { $DC exec -T mongo mongosh --quiet --eval "try{rs.status().ok}catch(e){rs.initiate({_id:'rs0',members:[{_id:0,host:'mongo:27017'}]}).ok}" | grep -q 1; }
redis_ready() { $DC exec -T redis redis-cli ping | grep -q PONG; }
es_ready() { curl -fs "http://127.0.0.1:${ES_PORT}/_cluster/health"; }
neo4j_ready() { $DC exec -T neo4j cypher-shell -u "$NEO4J_USER" -p "$NEO4J_PASS" "RETURN 1;"; }
cassandra_ready() { $DC exec -T cassandra cqlsh -e "DESCRIBE CLUSTER"; }

wait_for "MongoDB (replica set rs0)" 30 mongo_ready
# Redis ngoài container (đã có sẵn trên host) không có service 'redis' để exec: kiểm tra qua cổng.
if $DC ps --status running --services 2>/dev/null | grep -qx redis; then
  wait_for "Redis" 15 redis_ready
else
  wait_for "Redis (host)" 5 bash -c "exec 3<>/dev/tcp/127.0.0.1/${REDIS_PORT}"
fi
wait_for "Elasticsearch" 40 es_ready
wait_for "Neo4j" 40 neo4j_ready
wait_for "Cassandra" 45 cassandra_ready

export MONGODB_URI="mongodb://127.0.0.1:${MONGO_PORT}/?directConnection=true"
export MONGODB_DATABASE="$DB"
export REDIS_HOST="127.0.0.1"
export REDIS_PORT="$REDIS_PORT"
export ELASTICSEARCH_HOST="http://127.0.0.1:${ES_PORT}"
export NEO4J_URI="bolt://127.0.0.1:${NEO4J_BOLT_PORT}"
export NEO4J_USERNAME="$NEO4J_USER"
export NEO4J_PASSWORD="$NEO4J_PASS"
export CASSANDRA_HOST="127.0.0.1"
export CASSANDRA_PORT="$CASSANDRA_PORT"
export CASSANDRA_KEYSPACE="$DB"

echo "=== [3/6] Chạy Migration (MongoIndexes) & Seed dữ liệu mẫu cho cả 4 CSDL ==="
php artisan migrate --force
php artisan db:seed --force
php artisan db:seed --class=TestUserSeeder --force
php artisan db:seed --class=MongoSeeder --force

echo "=== [4/6] Đồng bộ dữ liệu từ nguồn sự thật MongoDB sang Neo4j, Elasticsearch & Cassandra ==="
php artisan nosql:sync-graph
php artisan nosql:index-search --fresh
php artisan nosql:sync-cassandra --fresh

echo "=== [5/6] Chạy kiểm chứng các bộ truy vấn mẫu trên 4 CSDL ==="
echo "--- 5.1. MongoDB (queries.mongodb.js) ---"
$DC exec -T mongo mongosh --quiet "mongodb://localhost:27017/${DB}" < scripts/nosql/queries/queries.mongodb.js | grep -E "^===|stage:|E11000"

echo "--- 5.2. Neo4j Cypher (đếm số node theo nhãn) ---"
$DC exec -T neo4j cypher-shell -u "$NEO4J_USER" -p "$NEO4J_PASS" \
  "MATCH (n) RETURN labels(n) AS label, count(*) AS total ORDER BY total DESC;"

echo "--- 5.3. Elasticsearch REST (count & fuzzy search 'aple') ---"
curl -fs "http://127.0.0.1:${ES_PORT}/vocabularies/_count" && echo ""

echo "--- 5.4. Redis (Weekly Leaderboard ZSET & HyperLogLog DAU) ---"
php -r '
require "vendor/autoload.php";
$app = require_once "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$lb = app(App\Services\LeaderboardService::class);
echo "Week key: " . $lb->weekKey() . " | Top entries: " . count($lb->top(5)) . " | DAU: " . $lb->dailyActiveUsers() . PHP_EOL;
'

echo "--- 5.5. Cassandra CQL (tổng sự kiện học trong learning_events_by_user) ---"
$DC exec -T cassandra cqlsh -k "$DB" -e "SELECT count(*) AS total_learning_events FROM learning_events_by_user;"

echo "=== [6/6] Chạy bộ kiểm thử End-to-End (PolyglotLiveE2ETest) trên 4 CSDL thật ==="
NOSQL_LIVE_E2E=1 MONGODB_DATABASE="${DB}_test" php artisan test tests/Feature/NoSql/PolyglotLiveE2ETest.php

echo ""
echo "=============================================================================="
echo " HOÀN TẤT KIỂM CHỨNG E2E 4 CSDL NOSQL — SẴN SÀNG DEMO"
echo " - MongoDB (mongo-express):   http://localhost:${MONGO_EXPRESS_PORT:-8082} (DB: ${DB})"
echo " - Redis (Redis Commander):   http://localhost:${REDIS_COMMANDER_PORT:-8083}"
echo " - Neo4j (Neo4j Browser):     http://localhost:${NEO4J_HTTP_PORT} (user: ${NEO4J_USER} / pass: ${NEO4J_PASS})"
echo " - Elasticsearch REST:        http://localhost:${ES_PORT}/vocabularies/_search?q=apple&pretty"
echo " - Tài khoản demo:            learner@example.com / teacher@example.com / admin@example.com (password123)"
echo "=============================================================================="
