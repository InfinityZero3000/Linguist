<?php

namespace App\Services;

use App\Http\Resources\VocabularyResource;
use App\Models\Vocabulary;

/** Tìm từ vựng trên MongoDB (khớp chuỗi con, không phân biệt hoa thường; không sửa lỗi chính tả). */
class VocabularySearchService
{
    private const FILTERS = ['topic_id', 'lesson_id', 'part_of_speech', 'difficulty_level', 'tags'];

    /**
     * @param  array<string,mixed>  $filters  topic_id|lesson_id|part_of_speech|difficulty_level|tags
     * @return array{hits:list<array<string,mixed>>,total:int}
     */
    public function search(string $q, array $filters = [], int $page = 1, int $limit = 20, ?int $userId = null): array
    {
        $like = '%'.addcslashes($q, '%_\\').'%';
        $query = Vocabulary::query()
            ->with(['topic', 'lesson'])
            ->where(fn ($w) => $w->where('word', 'like', $like)->orWhere('meaning', 'like', $like)->orWhere('definition', 'like', $like));
        if ($userId !== null) {
            $query->withExists(['bookmarks as is_bookmarked' => fn ($b) => $b->where('user_id', $userId)]);
        }
        foreach (self::FILTERS as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $query->where($field, $filters[$field]);
            }
        }
        $total = (clone $query)->count();
        $hits = $query->orderBy('word')->forPage(max(1, $page), $limit)->get()->map(fn (Vocabulary $v) => [
            ...(new VocabularyResource($v))->resolve(),
            'lesson_id' => $v->lesson_id,
            'topic_id' => $v->topic_id,
        ])->all();

        return ['hits' => $hits, 'total' => $total];
    }

    /** Gợi ý khi gõ dở: các từ bắt đầu bằng chuỗi đã gõ. */
    public function suggest(string $q, int $limit = 8): array
    {
        return Vocabulary::query()->where('word', 'like', addcslashes($q, '%_\\').'%')
            ->orderBy('word')->limit($limit)->get()
            ->map(fn (Vocabulary $v) => ['id' => $v->id, 'word' => $v->word, 'meaning' => $v->meaning])->all();
    }
}
