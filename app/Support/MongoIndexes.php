<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for MongoDB indexes — these replace the SQL UNIQUE/FK constraints of the old schema.
 * Called from the migration and from the test bootstrap (tests wipe documents, not indexes).
 * createIndexes() is idempotent.
 *
 * Every UNIQUE index is *partial*: it only covers documents where all of its fields are non-null, which is how SQL
 * UNIQUE treats NULL (many NULLs allowed). Without the filter Mongo would index null and reject the second NULL row.
 */
class MongoIndexes
{
    /** collection => list of unique field sets (a string = one field). */
    public const UNIQUE = [
        'users' => ['email', 'google_id'],
        'roles' => ['name', 'slug'],
        'levels' => ['slug'],
        'topics' => ['slug', ['source_system', 'external_id']],
        'courses' => ['slug', ['source_system', 'external_id']],
        'course_categories' => ['slug', ['source_system', 'external_id']],
        'units' => [['source_system', 'external_id'], ['course_id', 'sort_order']],
        'lessons' => [['source_system', 'external_id'], ['course_id', 'slug']],
        'vocabularies' => [['source_system', 'external_id'], 'import_fingerprint'],
        'quizzes' => ['external_id'],
        'questions' => ['external_id'],
        'answers' => ['external_id'],
        'progress' => [['user_id', 'lesson_id']],
        'bookmarks' => [['user_id', 'vocabulary_id', 'bookmark_type'], ['user_id', 'lesson_id', 'bookmark_type']],
        'user_vocabularies' => [['user_id', 'vocabulary_id']],
        'vocabulary_reviews' => ['request_id'],
        'enrollments' => [['user_id', 'course_id']],
        'teacher_assignments' => [['teacher_id', 'learner_id']],
        'assignments' => [['teacher_id', 'learner_id', 'active_lesson_id'], ['teacher_id', 'learner_id', 'active_vocabulary_id']],
        'alert_rules' => [['rule_key', 'version']],
        'supervision_alerts' => ['active_fingerprint'],
        'quota_policies' => ['version'],
        'vocabulary_decks' => ['slug'],
        'course_topic' => [['course_id', 'topic_id']],
        'lesson_prerequisites' => [['lesson_id', 'prerequisite_lesson_id']],
        'vocabulary_deck_vocabulary' => [['vocabulary_deck_id', 'vocabulary_id']],
        'admin_import_runs' => ['request_id'],
        'admin_notification_reads' => [['user_id', 'supervision_alert_id']],
        'attempts' => [['user_id', 'active_quiz_id']],
        'attempt_answers' => [['attempt_id', 'question_id']],
        'learner_notification_reads' => [['user_id', 'notification_key']],
        'learning_events' => ['request_id'],
        'learning_assistance_results' => ['request_id'],
        'operations_audits' => ['request_id'],
        'media_listening_sessions' => [['user_id', 'source', 'external_id']],
        'failed_jobs' => ['uuid'],
    ];

    /** Non-unique query indexes: collection => list of key specs. */
    public const QUERY = [
        'learning_events' => [['user_id' => 1, 'occurred_at' => -1], ['event_type' => 1, 'occurred_at' => -1], ['learning_session_id' => 1], ['occurred_at' => -1]],
        'learning_assistance_results' => [['learning_event_id' => 1]],
        'operations_audits' => [['actor_id' => 1, 'occurred_at' => -1], ['action' => 1, 'occurred_at' => -1]],
        'audit_logs' => [['created_at' => -1], ['actor_id' => 1, 'created_at' => -1]],
        'lessons' => [['course_id' => 1], ['unit_id' => 1], ['status' => 1]],
        'vocabularies' => [['lesson_id' => 1], ['topic_id' => 1], ['word' => 1]],
        'quizzes' => [['lesson_id' => 1]],
        'questions' => [['quiz_id' => 1]],
        'answers' => [['question_id' => 1]],
        'attempts' => [['user_id' => 1, 'quiz_id' => 1]],
        'learning_sessions' => [['user_id' => 1, 'status' => 1], ['enrollment_id' => 1]],
        'vocabulary_reviews' => [['user_vocabulary_id' => 1, 'reviewed_at' => -1]],
        'user_vocabularies' => [['user_id' => 1, 'due_at' => 1]],
        'supervision_alerts' => [['learner_id' => 1, 'state' => 1]],
        'teacher_assignments' => [['learner_id' => 1]],
        'assignments' => [['teacher_id' => 1, 'learner_id' => 1], ['learner_id' => 1, 'status' => 1]],
        'sessions' => [['user_id' => 1], ['last_activity' => 1]],
    ];

    /** Index đã thay thế, ensure() xoá nếu còn: catalog từng unique theo external_id, và legacy_id từ lệnh migrate cũ. */
    private const OBSOLETE = [
        'topics' => ['external_id_unique'],
        'courses' => ['external_id_unique'],
        'course_categories' => ['external_id_unique'],
        'units' => ['external_id_unique'],
        'lessons' => ['external_id_unique'],
        'vocabularies' => ['external_id_unique'],
        'learning_events' => ['legacy_id'],
        'learning_assistance_results' => ['legacy_id'],
        'operations_audits' => ['legacy_id'],
        'media_listening_sessions' => ['legacy_id'],
    ];

    private const NON_NULL = ['string', 'int', 'long', 'double', 'decimal', 'bool', 'date', 'objectId'];

    public static function ensure(): void
    {
        $db = DB::connection('mongodb');

        foreach (self::OBSOLETE as $collection => $indexes) {
            $existingNames = array_map(
                fn ($existing) => $existing->getName(),
                iterator_to_array($db->getCollection($collection)->listIndexes()),
            );
            foreach ($indexes as $index) {
                if (in_array($index, $existingNames, true)) {
                    $db->getCollection($collection)->dropIndex($index);
                }
            }
        }

        foreach (self::UNIQUE as $collection => $sets) {
            $specs = [];
            foreach ($sets as $fields) {
                $fields = (array) $fields;
                $specs[] = [
                    'key' => array_fill_keys($fields, 1),
                    'name' => implode('_', $fields).'_unique',
                    'unique' => true,
                    'partialFilterExpression' => array_map(fn () => ['$type' => self::NON_NULL], array_flip($fields)),
                ];
            }
            $db->getCollection($collection)->createIndexes($specs);
        }

        foreach (self::QUERY as $collection => $keys) {
            $db->getCollection($collection)->createIndexes(array_map(
                fn (array $key) => ['key' => $key, 'name' => implode('_', array_keys($key))],
                $keys,
            ));
        }
    }
}
