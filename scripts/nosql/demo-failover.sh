#!/usr/bin/env bash
# ==============================================================================
# Demo chịu lỗi (Failover) MongoDB 3-node Replica Set:
#   1. Khởi động cụm 3 node (mongo, mongo2, mongo3) và cấu hình rs0
#   2. Kiểm tra API đọc dữ liệu bình thường
#   3. Tắt node Primary (mongo)
#   4. Chờ mongo2 hoặc mongo3 tự bầu làm Primary mới
#   5. Gọi lại API chứng minh hệ thống vẫn chạy liên tục không gián đoạn
#
# Cách dùng: scripts/nosql/demo-failover.sh
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/../.."

DC="docker compose -f compose.yaml -f compose.ha.yaml"
BASE_URL="${BASE_URL:-http://localhost:8080}"

echo "=== [1/5] Khởi động cụm HA (MongoDB 3 node + app + nginx) ==="
$DC up -d mongo mongo2 mongo3 redis elasticsearch neo4j app nginx

echo "=== [2/5] Chờ 3 node MongoDB sẵn sàng & cấu hình Replica Set rs0 ==="
for svc in mongo mongo2 mongo3; do
  until $DC exec -T "$svc" mongosh --quiet --eval "db.runCommand({ ping: 1 }).ok" 2>/dev/null | grep -q 1; do
    sleep 2
  done
  echo "  ✓ $svc sẵn sàng"
done

$DC exec -T mongo mongosh --quiet --eval '
  try {
    const status = rs.status();
    if (status.members.length < 3) {
      rs.reconfig({
        _id: "rs0",
        members: [
          { _id: 0, host: "mongo:27017", priority: 2 },
          { _id: 1, host: "mongo2:27017", priority: 1 },
          { _id: 2, host: "mongo3:27017", priority: 1 }
        ]
      }, { force: true });
    }
  } catch (e) {
    rs.initiate({
      _id: "rs0",
      members: [
        { _id: 0, host: "mongo:27017", priority: 2 },
        { _id: 1, host: "mongo2:27017", priority: 1 },
        { _id: 2, host: "mongo3:27017", priority: 1 }
      ]
    });
  }
' >/dev/null

sleep 4
echo "Trạng thái Replica Set ban đầu:"
$DC exec -T mongo mongosh --quiet --eval 'rs.status().members.map(m => ({ name: m.name, stateStr: m.stateStr }))'

echo "=== [3/5] Gọi API trước khi tắt node ==="
curl -fsS -o /dev/null -w "HTTP %{http_code} · %{time_total}s\n" "${BASE_URL}/api/v1/catalog/courses"

echo "=== [4/5] TẮT node Primary (mongo) để giả lập sự cố ==="
$DC stop mongo

echo "Chờ cụm tự bầu Primary mới (tối đa 20s)..."
for _ in $(seq 1 10); do
  if $DC exec -T mongo2 mongosh --quiet --eval 'rs.status().members.some(m => m.stateStr === "PRIMARY")' 2>/dev/null | grep -q true; then
    break
  fi
  sleep 2
done

echo "Trạng thái Replica Set sau khi tắt node Primary:"
$DC exec -T mongo2 mongosh --quiet --eval 'rs.status().members.map(m => ({ name: m.name, stateStr: m.stateStr }))'

echo "=== [5/5] Gọi lại API sau khi mất 1 node ==="
curl -fsS -o /dev/null -w "HTTP %{http_code} · %{time_total}s\n" "${BASE_URL}/api/v1/catalog/courses"
echo "✓ Hệ thống vẫn hoạt động bình thường khi 1 node MongoDB bị tắt!"
echo "(Chạy '$DC start mongo' để bật lại node mongo khi kết thúc demo.)"
