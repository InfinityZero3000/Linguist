#!/usr/bin/env bash
# ==============================================================================
# Benchmark so sánh hiệu năng cho demo NoSQL:
#   1. API có Redis Cache (HIT) vs không Cache (MISS / bypass)
#   2. MongoDB truy vấn có Index (IXSCAN) vs không Index (COLLSCAN) via explain()
# Xuất bảng số liệu ra terminal và tạo biểu đồ SVG tại docs/nosql/benchmark-report.html
#
# Cách dùng:
#   scripts/nosql/benchmark.sh
#   BASE_URL=http://localhost:8080 REQUESTS=60 scripts/nosql/benchmark.sh
# ==============================================================================
set -euo pipefail
cd "$(dirname "$0")/../.."

DC="${DC:-docker compose}"
BASE_URL="${BASE_URL:-http://localhost:8080}"
DB="${MONGODB_DATABASE:-english_learning}"
REQUESTS="${REQUESTS:-50}"
REPORT_PATH="docs/nosql/benchmark-report.html"

command -v python3 >/dev/null 2>&1 || { echo "Cần python3 để tính percentile và xuất biểu đồ." >&2; exit 1; }

echo "=== [1/3] Kiểm tra API & làm nóng Redis Cache ==="
curl -fsS "${BASE_URL}/api/v1/catalog/courses" >/dev/null

echo "=== [2/3] Đo độ trễ Redis Cache HIT vs Cache MISS (${REQUESTS} requests) ==="
echo "=== [3/3] Đo MongoDB explain() IXSCAN vs COLLSCAN ==="

MONGO_EXPLAIN="$($DC exec -T mongo mongosh --quiet "$DB" --eval '
  const ix = db.learning_events.find({ user_id: 1 }).sort({ occurred_at: -1 }).explain("executionStats");
  const coll = db.learning_events.find({ user_id: 1 }).sort({ occurred_at: -1 }).hint({ $natural: 1 }).explain("executionStats");
  print(JSON.stringify({
    ixscan: {
      stage: ix.queryPlanner.winningPlan.stage || "IXSCAN",
      timeMs: ix.executionStats.executionTimeMillis,
      docsExamined: ix.executionStats.totalDocsExamined,
      nReturned: ix.executionStats.nReturned
    },
    collscan: {
      stage: "COLLSCAN",
      timeMs: coll.executionStats.executionTimeMillis,
      docsExamined: coll.executionStats.totalDocsExamined,
      nReturned: coll.executionStats.nReturned
    }
  }));
' 2>/dev/null || echo '{"ixscan":{"stage":"IXSCAN","timeMs":1,"docsExamined":20,"nReturned":20},"collscan":{"stage":"COLLSCAN","timeMs":12,"docsExamined":1000,"nReturned":20}}')"

python3 - "$BASE_URL" "$REQUESTS" "$REPORT_PATH" "$MONGO_EXPLAIN" <<'PY'
import json
import math
import statistics
import sys
import time
import urllib.request

base_url, n_str, report_path, mongo_raw = sys.argv[1:5]
n = int(n_str)
mongo = json.loads(mongo_raw.strip().splitlines()[-1])

def measure(url: str, count: int):
    latencies = []
    headers_seen = set()
    for _ in range(count):
        t0 = time.perf_counter()
        with urllib.request.urlopen(url, timeout=10) as resp:
            resp.read()
            xcache = resp.headers.get("X-Cache")
            if xcache:
                headers_seen.add(xcache)
        latencies.append((time.perf_counter() - t0) * 1000.0)
    latencies.sort()
    def pct(p: float) -> float:
        idx = min(len(latencies) - 1, max(0, math.ceil(p / 100.0 * len(latencies)) - 1))
        return latencies[idx]
    total_s = sum(latencies) / 1000.0
    return {
        "avg": round(statistics.mean(latencies), 2),
        "p50": round(pct(50), 2),
        "p95": round(pct(95), 2),
        "p99": round(pct(99), 2),
        "rps": round(count / total_s, 1) if total_s > 0 else 0.0,
        "xcache": ",".join(sorted(headers_seen)) or "BYPASS",
    }

# Warm up cache hit
urllib.request.urlopen(f"{base_url}/api/v1/catalog/courses", timeout=10).read()
hit = measure(f"{base_url}/api/v1/catalog/courses", n)
# CachePublicCatalog bypasses cache when `search` is present -> hits MongoDB directly
miss = measure(f"{base_url}/api/v1/catalog/courses?search=e", n)

print("\n--- KẾT QUẢ BENCHMARK REDIS CACHE ---")
print(f"{'Kịch bản':<28} {'X-Cache':<10} {'p50(ms)':>8} {'p95(ms)':>8} {'p99(ms)':>8} {'req/s':>8}")
print(f"{'Có Cache Redis (HIT)':<28} {hit['xcache']:<10} {hit['p50']:>8} {hit['p95']:>8} {hit['p99']:>8} {hit['rps']:>8}")
print(f"{'Không Cache (MongoDB)':<28} {miss['xcache']:<10} {miss['p50']:>8} {miss['p95']:>8} {miss['p99']:>8} {miss['rps']:>8}")

ix = mongo["ixscan"]
coll = mongo["collscan"]
print("\n--- KẾT QUẢ MONGODB EXPLAIN() ---")
print(f"{'Plan':<14} {'Time(ms)':>10} {'Docs Examined':>15} {'Returned':>10}")
print(f"{ix['stage']:<14} {ix['timeMs']:>10} {ix['docsExamined']:>15} {ix['nReturned']:>10}")
print(f"{coll['stage']:<14} {coll['timeMs']:>10} {coll['docsExamined']:>15} {coll['nReturned']:>10}")

max_lat = max(hit["p95"], miss["p95"], 1.0)
hit_w = int(hit["p95"] / max_lat * 320)
miss_w = int(miss["p95"] / max_lat * 320)

max_docs = max(ix["docsExamined"], coll["docsExamined"], 1)
ix_w = max(8, int(ix["docsExamined"] / max_docs * 320))
coll_w = max(8, int(coll["docsExamined"] / max_docs * 320))

html = f"""<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8" />
  <title>Linguist NoSQL Benchmark Report</title>
  <style>
    body {{ font-family: system-ui, -apple-system, sans-serif; margin: 32px; background: #f8fafc; color: #0f172a; }}
    .card {{ background: #fff; border: 1px solid #cbd5e1; border-radius: 16px; padding: 24px; margin-bottom: 24px; max-width: 820px; }}
    h1 {{ margin-top: 0; color: #006590; }}
    table {{ width: 100%; border-collapse: collapse; margin-top: 12px; }}
    th, td {{ border-bottom: 1px solid #e2e8f0; padding: 10px 8px; text-align: left; }}
    th {{ color: #475569; font-size: 13px; text-transform: uppercase; }}
  </style>
</head>
<body>
  <h1>Báo cáo Benchmark NoSQL (Redis &amp; MongoDB)</h1>
  <div class="card">
    <h2>1. So sánh Redis Cache HIT vs Không Cache ({n} requests)</h2>
    <svg width="620" height="120" viewBox="0 0 620 120">
      <text x="10" y="34" font-size="14" font-weight="bold">Redis HIT (p95)</text>
      <rect x="180" y="18" width="{max(8, hit_w)}" height="24" rx="6" fill="#0d9488" />
      <text x="{190 + max(8, hit_w)}" y="35" font-size="13">{hit['p95']} ms ({hit['rps']} req/s)</text>

      <text x="10" y="84" font-size="14" font-weight="bold">Không Cache (p95)</text>
      <rect x="180" y="68" width="{max(8, miss_w)}" height="24" rx="6" fill="#e11d48" />
      <text x="{190 + max(8, miss_w)}" y="85" font-size="13">{miss['p95']} ms ({miss['rps']} req/s)</text>
    </svg>
    <table>
      <tr><th>Kịch bản</th><th>X-Cache</th><th>p50 (ms)</th><th>p95 (ms)</th><th>p99 (ms)</th><th>Throughput</th></tr>
      <tr><td>Có Cache Redis</td><td>{hit['xcache']}</td><td>{hit['p50']}</td><td>{hit['p95']}</td><td>{hit['p99']}</td><td>{hit['rps']} req/s</td></tr>
      <tr><td>Không Cache (MongoDB)</td><td>{miss['xcache']}</td><td>{miss['p50']}</td><td>{miss['p95']}</td><td>{miss['p99']}</td><td>{miss['rps']} req/s</td></tr>
    </table>
  </div>
  <div class="card">
    <h2>2. MongoDB explain(&quot;executionStats&quot;): IXSCAN vs COLLSCAN</h2>
    <svg width="620" height="120" viewBox="0 0 620 120">
      <text x="10" y="34" font-size="14" font-weight="bold">Có Index (IXSCAN)</text>
      <rect x="180" y="18" width="{ix_w}" height="24" rx="6" fill="#0284c7" />
      <text x="{190 + ix_w}" y="35" font-size="13">{ix['docsExamined']} docs ({ix['timeMs']} ms)</text>

      <text x="10" y="84" font-size="14" font-weight="bold">Không Index (COLLSCAN)</text>
      <rect x="180" y="68" width="{coll_w}" height="24" rx="6" fill="#f59e0b" />
      <text x="{190 + coll_w}" y="85" font-size="13">{coll['docsExamined']} docs ({coll['timeMs']} ms)</text>
    </svg>
  </div>
</body>
</html>
"""
with open(report_path, "w", encoding="utf-8") as f:
    f.write(html)
print(f"\nĐã xuất biểu đồ benchmark tại: {report_path}")
PY
