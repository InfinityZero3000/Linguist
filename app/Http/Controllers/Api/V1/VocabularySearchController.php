<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\VocabularySearchService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class VocabularySearchController extends Controller
{
    public function search(Request $request, VocabularySearchService $search): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'q' => ['required', 'string', 'min:1', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'topic_id' => ['nullable', 'integer'],
            'lesson_id' => ['nullable', 'integer'],
            'part_of_speech' => ['nullable', 'string', 'max:30'],
            'difficulty_level' => ['nullable', 'string', 'max:30'],
            'tags' => ['nullable', 'string', 'max:50'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'The given data was invalid.', 422, ['errors' => $validator->errors()]);
        }

        $limit = $request->integer('limit', 20);
        $filters = array_filter([
            'topic_id' => $request->filled('topic_id') ? $request->integer('topic_id') : null,
            'lesson_id' => $request->filled('lesson_id') ? $request->integer('lesson_id') : null,
            'part_of_speech' => $request->query('part_of_speech'),
            'difficulty_level' => $request->query('difficulty_level'),
            'tags' => $request->query('tags'),
        ], fn ($v) => $v !== null && $v !== '');
        $result = $search->search(
            $request->query('q'),
            $filters,
            $request->integer('page', 1),
            $limit,
            $request->user()?->id,
        );

        return ApiResponse::success($result['hits'], meta: [
            'total' => $result['total'], 'page' => $request->integer('page', 1), 'limit' => $limit,
        ]);
    }

    public function suggest(Request $request, VocabularySearchService $search): JsonResponse
    {
        $validator = Validator::make($request->query(), ['q' => ['required', 'string', 'min:1', 'max:50']]);
        if ($validator->fails()) {
            return ApiResponse::error('VALIDATION_ERROR', 'The given data was invalid.', 422, ['errors' => $validator->errors()]);
        }

        return ApiResponse::success($search->suggest($request->query('q')));
    }
}
