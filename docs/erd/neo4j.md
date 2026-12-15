# Neo4j — đồ thị catalog và lộ trình

Nguồn: [GraphSyncService](../../app/Services/GraphSyncService.php), [truy vấn Cypher](../../scripts/nosql/queries/queries.cypher).

```mermaid
flowchart LR
    C["Course\nid: unique\ntitle\nstatus"] -->|HAS_UNIT| U["Unit\nid: unique\ntitle\nstatus"]
    U -->|HAS_LESSON| L["Lesson\nid: unique\ntitle\nstatus"]
    C -->|"HAS_LESSON: bài không thuộc unit"| L
    L -->|REQUIRES| PRE["Lesson tiên quyết\ncùng label Lesson"]
    L -->|TEACHES| V["Vocabulary\nid: unique\nword\nmeaning"]
    V -->|IN_TOPIC| T["Topic\nid: unique\nname"]
```

| Relationship | Hướng | Nguồn MongoDB |
|---|---|---|
| `HAS_UNIT` | Course → Unit | `units.course_id` |
| `HAS_LESSON` | Unit → Lesson | `lessons.unit_id` có giá trị |
| `HAS_LESSON` | Course → Lesson | `lessons.course_id` khi không có `unit_id` |
| `REQUIRES` | Lesson → Lesson tiên quyết | `lesson_prerequisites(lesson_id, prerequisite_lesson_id)` |
| `TEACHES` | Lesson → Vocabulary | `vocabularies.lesson_id` |
| `IN_TOPIC` | Vocabulary → Topic | `vocabularies.topic_id` |

`id` của node bằng `_id` document nguồn MongoDB, không phải ID nội bộ của Neo4j. Mỗi label có constraint unique trên `id`. Sơ đồ biểu diễn loại node, không phải chỉ có một node mỗi loại; hai ô Lesson là cùng một label, tách ra để thể hiện chiều tiên quyết.

Chạy `php artisan nosql:sync-graph` để dựng lại catalog trong một transaction Neo4j. Node/relationship bị xóa khỏi nguồn sẽ được loại khỏi đồ thị khi đồng bộ. Các trường `course_id`, `lesson_id`, `topic_id` được chuyển thành cạnh; không được lưu thành thuộc tính node trong dịch vụ hiện tại.

Không vẽ cạnh Course → Topic: collection nối `course_topic` tồn tại trong MongoDB nhưng hiện không được `GraphSyncService` đồng bộ. Truy vấn `REQUIRES` đi từ bài đang xét tới bài cần học trước. Kết quả đường học được ứng dụng đối chiếu trạng thái publish trong MongoDB.
