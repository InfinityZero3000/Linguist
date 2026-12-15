# Elasticsearch — index từ vựng

Nguồn: [VocabularySearchService](../../app/Services/VocabularySearchService.php), [truy vấn Elasticsearch](../../scripts/nosql/queries/queries.es.http).

```mermaid
flowchart LR
    M["MongoDB: vocabularies\n_id, lesson_id, topic_id\nNội dung từ vựng đầy đủ"] -->|"nosql:index-search / bulk"| E["Index: vocabularies\nDocument _id = MongoDB _id\nword, meaning, definition, translation\ntags, part_of_speech, difficulty_level\nlesson_id, topic_id"]
    E --> W["word.autocomplete\nSubfield của word\nedge_ngram 2..15"]
    E -.->|"lesson_id: tham chiếu logic"| L["MongoDB: lessons"]
    E -.->|"topic_id: tham chiếu logic"| T["MongoDB: topics"]
    E -->|"Search hits: _id, score, highlight"| API["Laravel đối chiếu MongoDB\nBỏ từ đã xóa\nLấy nội dung hiện tại"]
```

| Field | Mapping | Mục đích |
|---|---|---|
| `_id` | Metadata document, được gán từ ID MongoDB | Đối chiếu document nguồn; không nằm trong `properties` |
| `word` | `text`, analyzer `standard` | Tìm từ vựng |
| `word.autocomplete` | Subfield `text` | Analyzer `autocomplete`: standard tokenizer, lowercase, edge-ngram 2–15; search analyzer dùng standard + lowercase |
| `meaning` | `text` | Tìm nghĩa |
| `definition` | `text` | Tìm định nghĩa |
| `translation` | `text` | Mảng chuỗi đã làm phẳng từ bản dịch nguồn |
| `tags` | `keyword` | Mảng nhãn, lọc chính xác |
| `part_of_speech` | `keyword` | Lọc từ loại |
| `difficulty_level` | `keyword` | Lọc độ khó |
| `lesson_id` | `long` | Lọc theo bài học |
| `topic_id` | `long` | Lọc theo chủ đề |

Chỉ có một index nghiệp vụ được dịch vụ này khai báo: `vocabularies`. `word.autocomplete` là subfield, không phải index hay document riêng. Elasticsearch không có FK tới lessons/topics và không thực hiện JOIN với MongoDB.

Chạy `php artisan nosql:index-search` để tạo index nếu chưa có và ghi dữ liệu theo lô. Thêm `--fresh` sẽ xóa index cũ rồi dựng lại; thao tác này loại cả document đã bị xóa khỏi MongoDB. Đồng bộ thường không tự xóa document cũ. Khi trả kết quả, Laravel luôn đối chiếu ID với MongoDB; Elasticsearch không khả dụng thì tìm kiếm chính chuyển về MongoDB, gợi ý trả mảng rỗng.
