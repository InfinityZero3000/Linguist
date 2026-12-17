# Neo4j — đồ thị catalog, lộ trình và giám sát

Nguồn: [GraphSyncService](../../app/Services/GraphSyncService.php), [TeacherGraph](../../app/Services/TeacherGraph.php), [truy vấn Cypher](../../scripts/nosql/queries/queries.cypher).

```mermaid
flowchart LR
    C["Course\nid: unique\ntitle\nstatus"] -->|HAS_UNIT| U["Unit\nid: unique\ntitle\nstatus"]
    U -->|HAS_LESSON| L["Lesson\nid: unique\ntitle\nstatus"]
    C -->|"HAS_LESSON: bài không thuộc unit"| L
    L -->|REQUIRES| PRE["Lesson tiên quyết\ncùng label Lesson"]
    L -->|TEACHES| V["Vocabulary\nid: unique\nword\nmeaning"]
    V -->|IN_TOPIC| T["Topic\nid: unique\nname"]
    TE["Teacher\nspace, id"] -->|SUPERVISES| LE["Learner\nspace, id"]
    TE -->|ASSIGNED| LE
    TE -->|WROTE| NOTE["InterventionNote\nspace, id, payload"]
    NOTE -->|ABOUT| LE
```

| Relationship | Hướng | Nguồn MongoDB |
|---|---|---|
| `HAS_UNIT` | Course → Unit | `units.course_id` |
| `HAS_LESSON` | Unit → Lesson | `lessons.unit_id` có giá trị |
| `HAS_LESSON` | Course → Lesson | `lessons.course_id` khi không có `unit_id` |
| `REQUIRES` | Lesson → Lesson tiên quyết | `lesson_prerequisites(lesson_id, prerequisite_lesson_id)` |
| `TEACHES` | Lesson → Vocabulary | `vocabularies.lesson_id` |
| `IN_TOPIC` | Vocabulary → Topic | `vocabularies.topic_id` |
| `SUPERVISES` | Teacher → Learner | `teacher_assignments` |
| `ASSIGNED` | Teacher → Learner, một cạnh mỗi bài giao | `assignments` |
| `WROTE` | Teacher → InterventionNote | dữ liệu gốc trên Neo4j |
| `ABOUT` | InterventionNote → Learner | dữ liệu gốc trên Neo4j |

`id` của node bằng `_id` document nguồn MongoDB, không phải ID nội bộ của Neo4j. Mỗi label có constraint unique trên `id`. Sơ đồ biểu diễn loại node, không phải chỉ có một node mỗi loại; hai ô Lesson là cùng một label, tách ra để thể hiện chiều tiên quyết.

Chạy `php artisan nosql:sync-graph` để dựng lại catalog trong một transaction Neo4j. Node/relationship bị xóa khỏi nguồn sẽ được loại khỏi đồ thị khi đồng bộ. Các trường `course_id`, `lesson_id`, `topic_id` được chuyển thành cạnh; không được lưu thành thuộc tính node trong dịch vụ hiện tại.

`Teacher`, `Learner`, `InterventionNote` phân biệt bằng cặp `(space, id)`, có constraint unique. `php artisan nosql:sync-roles` dựng lại `SUPERVISES` và `ASSIGNED`, giữ nguyên ghi chú. Chi tiết: [role-stores](../role-stores.md).

Không vẽ cạnh Course → Topic: collection nối `course_topic` tồn tại trong MongoDB nhưng hiện không được `GraphSyncService` đồng bộ. Truy vấn `REQUIRES` đi từ bài đang xét tới bài cần học trước. Kết quả đường học được ứng dụng đối chiếu trạng thái publish trong MongoDB.
