# MongoDB — ERD logic

Database mặc định: `english_learning`. Nguồn: [models](../../app/Models), [MongoDocument](../../app/Models/MongoDocument.php), [MongoIndexes](../../app/Support/MongoIndexes.php).

Đây là quan hệ logic giữa các collection, **không phải khóa ngoại MongoDB**. `_id` của model là số nguyên tự tăng; API xuất thành `id`. Các trường tham chiếu không gắn ký hiệu `FK` để tránh hiểu nhầm có ràng buộc ở CSDL.

Sơ đồ chia theo nghiệp vụ để dễ đọc; cùng tên ở các sơ đồ là cùng một collection. Chỉ liệt kê các thuộc tính chính, lược bớt timestamps và metadata đồng bộ catalog. `value` nghĩa là kiểu chưa xác định bằng cast của model, không phải BSON type. `array` gồm dữ liệu BSON lồng nhau. Không coi đây là JSON Schema bắt buộc.

Ký hiệu `o|..o{` biểu diễn tham chiếu mềm: một document con có thể trỏ tới tối đa một document cha; một cha có thể được nhiều con tham chiếu. Ký hiệu này cho phép thiếu tham chiếu và không thay thế quy tắc bắt buộc của API. Nét đứt không biểu diễn cơ chế cascade. Trường `_id` được đánh dấu `PK` để nhận diện document.

## 1. Catalog và nội dung học

```mermaid
erDiagram
    levels {
        int _id PK
        value name
        value slug
        value sort_order
    }
    topics {
        int _id PK
        value external_id
        value name
        value slug
    }
    course_categories {
        int _id PK
        value external_id
        value name
        value slug
        value description
        value icon
        value color
        value sort_order
        bool is_active
    }
    courses {
        int _id PK
        int level_id
        int category_id
        value external_id
        value title
        value slug
        value description
        value status
        value language
        value thumbnail_url
        value estimated_duration
    }
    units {
        int _id PK
        int course_id
        value external_id
        value title
        value description
        value sort_order
        value icon_url
        value background_color
        value status
    }
    lessons {
        int _id PK
        int course_id
        int unit_id
        value external_id
        value title
        value slug
        value content
        value sort_order
        value status
        value lesson_type
        value estimated_minutes
    }
    vocabularies {
        int _id PK
        int lesson_id
        int topic_id
        value external_id
        value word
        value meaning
        value definition
        array translation
        value pronunciation
        value part_of_speech
        value difficulty_level
    }
    vocabulary_decks {
        int _id PK
        value name
        value slug
        value description
        bool is_public
    }
    quizzes {
        int _id PK
        int lesson_id
        value external_id
        value title
        value passing_score
        value status
    }
    questions {
        int _id PK
        int quiz_id
        value external_id
        value content
        value explanation
        value sort_order
    }
    answers {
        int _id PK
        int question_id
        value external_id
        value content
        bool is_correct
    }
    course_topic {
        int _id PK
        int course_id
        int topic_id
    }
    lesson_prerequisites {
        int _id PK
        int lesson_id
        int prerequisite_lesson_id
    }
    vocabulary_deck_vocabulary {
        int _id PK
        int vocabulary_deck_id
        int vocabulary_id
        int sort_order
    }
    levels o|..o{ courses : "level_id"
    course_categories o|..o{ courses : "category_id"
    courses o|..o{ units : "course_id"
    courses o|..o{ lessons : "course_id"
    units o|..o{ lessons : "unit_id"
    lessons o|..o{ vocabularies : "lesson_id"
    topics o|..o{ vocabularies : "topic_id"
    lessons o|..o{ quizzes : "lesson_id"
    quizzes o|..o{ questions : "quiz_id"
    questions o|..o{ answers : "question_id"
    courses o|..o{ course_topic : "course_id"
    topics o|..o{ course_topic : "topic_id"
    lessons o|..o{ lesson_prerequisites : "lesson_id"
    lessons o|..o{ lesson_prerequisites : "prerequisite_lesson_id"
    vocabulary_decks o|..o{ vocabulary_deck_vocabulary : "vocabulary_deck_id"
    vocabularies o|..o{ vocabulary_deck_vocabulary : "vocabulary_id"
```

## 2. Người học, tiến độ và ôn tập

```mermaid
erDiagram
    roles {
        int _id PK
        value name
        value slug
    }
    users {
        int _id PK
        int role_id
        value google_id
        value name
        value email
        value auth_provider
        value password
    }
    enrollments {
        int _id PK
        int user_id
        int course_id
        value status
        date enrolled_at
        date completed_at
    }
    learning_sessions {
        int _id PK
        int enrollment_id
        int user_id
        int course_id
        int lesson_id
        value status
        date started_at
        date completed_at
        value summary
    }
    progress {
        int _id PK
        int user_id
        int lesson_id
        value status
        int best_score
        date started_at
        date vocabulary_completed_at
        date quiz_completed_at
        date completed_at
    }
    attempts {
        int _id PK
        int user_id
        int quiz_id
        int active_quiz_id
        float score
        value status
        value correct_answers
        value total_questions
        date started_at
        date completed_at
    }
    attempt_answers {
        int _id PK
        int attempt_id
        int question_id
        int answer_id
        value answer_content_snapshot
        bool is_correct
        value explanation_snapshot
    }
    bookmarks {
        int _id PK
        int user_id
        int vocabulary_id
        int lesson_id
        value bookmark_type
    }
    user_vocabularies {
        int _id PK
        int user_id
        int vocabulary_id
        date due_at
        value state
        float stability
        float difficulty
        value scheduled_days
        value elapsed_days
        value repetitions
    }
    vocabulary_reviews {
        int _id PK
        int user_vocabulary_id
        value request_id
        value rating
        value response_time_ms
        value stability
        value difficulty
        value scheduled_days
        value elapsed_days
        date reviewed_at
    }
    vocabulary_quiz_sessions {
        int _id PK
        int user_id
        value quiz_type
        value word_ids
        value answers
        value correct_count
        value incorrect_count
        value status
        date completed_at
    }
    learning_events {
        int _id PK
        int learning_session_id
        int user_id
        int attempt_id
        int vocabulary_review_id
        value request_id
        value event_type
        value response
        bool is_correct
        value hint_level
        float pronunciation_score
        value duration_ms
        date occurred_at
    }
    learning_assistance_results {
        int _id PK
        int learning_event_id
        value request_id
        value source
        value status
        value schema_version
        value diagnosis
        value feedback
        value hints
        value degraded_reason
    }
    media_listening_sessions {
        int _id PK
        int user_id
        value external_id
        value source
        value title
        value channel
        value thumbnail_url
        value position_seconds
        value duration_seconds
        value watched_percentage
    }
    roles o|..o{ users : "role_id"
    users o|..o{ enrollments : "user_id"
    courses o|..o{ enrollments : "course_id"
    enrollments o|..o{ learning_sessions : "enrollment_id"
    users o|..o{ learning_sessions : "user_id"
    courses o|..o{ learning_sessions : "course_id"
    lessons o|..o{ learning_sessions : "lesson_id"
    users o|..o{ progress : "user_id"
    lessons o|..o{ progress : "lesson_id"
    users o|..o{ attempts : "user_id"
    quizzes o|..o{ attempts : "quiz_id"
    attempts o|..o{ attempt_answers : "attempt_id"
    questions o|..o{ attempt_answers : "question_id"
    answers o|..o{ attempt_answers : "answer_id"
    users o|..o{ bookmarks : "user_id"
    vocabularies o|..o{ bookmarks : "vocabulary_id"
    lessons o|..o{ bookmarks : "lesson_id"
    users o|..o{ user_vocabularies : "user_id"
    vocabularies o|..o{ user_vocabularies : "vocabulary_id"
    user_vocabularies o|..o{ vocabulary_reviews : "user_vocabulary_id"
    users o|..o{ vocabulary_quiz_sessions : "user_id"
    learning_sessions o|..o{ learning_events : "learning_session_id"
    users o|..o{ learning_events : "user_id"
    attempts o|..o{ learning_events : "attempt_id"
    vocabulary_reviews o|..o{ learning_events : "vocabulary_review_id"
    learning_events o|..o{ learning_assistance_results : "learning_event_id"
    users o|..o{ media_listening_sessions : "user_id"
```

## 3. Giám sát và hỗ trợ học tập

```mermaid
erDiagram
    teacher_assignments {
        int _id PK
        int teacher_id
        int learner_id
        date assigned_at
    }
    alert_rules {
        int _id PK
        int created_by
        value rule_key
        value version
        bool enabled
        value parameters
        date activated_at
    }
    supervision_alerts {
        int _id PK
        int learner_id
        int alert_rule_id
        int assignee_id
        int resolved_by
        value rule_key
        value rule_version
        value fingerprint
        value active_fingerprint
        value severity
        value evidence
        value state
    }
    assignments {
        int _id PK
        int supervision_alert_id
        int teacher_id
        int learner_id
        int lesson_id
        int vocabulary_id
        value status
        value instructions
        date due_at
        date completed_at
    }
    intervention_notes {
        int _id PK
        int supervision_alert_id
        int assignment_id
        int teacher_id
        int learner_id
        value note
        value metadata
    }
    users o|..o{ teacher_assignments : "teacher_id"
    users o|..o{ teacher_assignments : "learner_id"
    users o|..o{ alert_rules : "created_by"
    users o|..o{ supervision_alerts : "learner_id"
    alert_rules o|..o{ supervision_alerts : "alert_rule_id"
    users o|..o{ supervision_alerts : "assignee_id"
    users o|..o{ supervision_alerts : "resolved_by"
    supervision_alerts o|..o{ assignments : "supervision_alert_id"
    users o|..o{ assignments : "teacher_id"
    users o|..o{ assignments : "learner_id"
    lessons o|..o{ assignments : "lesson_id"
    vocabularies o|..o{ assignments : "vocabulary_id"
    supervision_alerts o|..o{ intervention_notes : "supervision_alert_id"
    assignments o|..o{ intervention_notes : "assignment_id"
    users o|..o{ intervention_notes : "teacher_id"
    users o|..o{ intervention_notes : "learner_id"
```

## 4. Quản trị và nhập dữ liệu

```mermaid
erDiagram
    admin_preferences {
        int _id PK
        int user_id
        array notifications
        array ui
    }
    quota_policies {
        int _id PK
        int created_by
        value version
        array limits
        bool is_active
        date activated_at
    }
    admin_import_runs {
        int _id PK
        value request_id
        int actor_id
        value entity
        value payload_fingerprint
        value status
        value requested_limit
        bool reset
        value starting_cursor
        value processed
    }
    staged_items {
        int _id PK
        int admin_import_run_id
        value external_id
        value entity
        value classification
        array incoming_snapshot
        array existing_snapshot
        value base_revision
        value base_fingerprint
        array errors
    }
    operations_audits {
        int _id PK
        int actor_id
        int target_id
        value request_id
        value action
        value target_type
        value context
        value before_state
        value after_state
        date occurred_at
    }
    audit_logs {
        int _id PK
        int actor_id
        value actor_email
        value actor_role
        value action
        value resource
        value detail
        value ip
        value status
    }
    users o|..o{ admin_preferences : "user_id"
    users o|..o{ quota_policies : "created_by"
    users o|..o{ admin_import_runs : "actor_id"
    admin_import_runs o|..o{ staged_items : "admin_import_run_id"
    users o|..o{ operations_audits : "actor_id"
    users o|..o{ audit_logs : "actor_id"
```

## 5. Collections hỗ trợ ngoài model

```mermaid
erDiagram
    users o|..o{ learner_notification_reads : user_id
    users o|..o{ admin_notification_reads : user_id
    supervision_alerts o|..o{ admin_notification_reads : supervision_alert_id
    learner_notification_reads {
        int _id PK
        int user_id
        string notification_key
        date read_at
    }
    admin_notification_reads {
        int _id PK
        int user_id
        int supervision_alert_id
        date read_at
    }
    counters {
        string _id PK "Ten collection"
        int seq
    }
```

`counters._id` là tên collection, không phải số nguyên như `_id` của model. Các collection hạ tầng/import như `migrations`, `failed_jobs`, `admin_import_locks`, `lexilingo_import_checkpoints`, `lexilingo_import_failures` phụ thuộc luồng chạy/cấu hình, không đưa vào ERD nghiệp vụ. Session, cache và queue mặc định ở Redis.

## Ràng buộc cần đọc cùng ERD

- Quan hệ nhiều–nhiều lưu bằng `course_topic`, `lesson_prerequisites`, `vocabulary_deck_vocabulary`; các cặp ID có partial unique index.
- `progress(user_id, lesson_id)`, `enrollments(user_id, course_id)`, `user_vocabularies(user_id, vocabulary_id)` có partial unique index.
- `teacher_assignments(teacher_id, learner_id)` và `attempt_answers(attempt_id, question_id)` có partial unique index.
- Catalog có partial unique index `(source_system, external_id)`; các ràng buộc đầy đủ nằm tại `MongoIndexes::UNIQUE`.
- `AdminPreference` khai báo quan hệ `hasOne` trên User nhưng hiện không có unique index `user_id`; ERD không khẳng định CSDL đảm bảo 1–1. Tương tự, không suy ra unique từ tên phương thức quan hệ.
- `word_ids`/`answers` trong `vocabulary_quiz_sessions` là dữ liệu lồng nhau; không phải collection nối riêng.
- Các tham chiếu trong snapshot, `metadata`, `evidence`, `summary`, `before_state`, `after_state` không được vẽ thành FK.
- Xóa liên quan được xử lý bằng `deleteRules()`/`CascadesDeletes` của ứng dụng. Thao tác xóa trực tiếp tại MongoDB không tự áp dụng các quy tắc này.
