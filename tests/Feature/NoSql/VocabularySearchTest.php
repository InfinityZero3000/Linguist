<?php

namespace Tests\Feature\NoSql;

use App\Models\Bookmark;
use App\Models\Topic;
use App\Models\User;
use App\Models\Vocabulary;
use Tests\TestCase;

class VocabularySearchTest extends TestCase
{
    public function test_search_matches_substring_and_validates_input(): void
    {
        Vocabulary::create(['word' => 'apple', 'meaning' => 'quả táo']);
        Vocabulary::create(['word' => 'car', 'meaning' => 'xe hơi']);

        $this->getJson('/api/v1/vocabulary/search?q=APP&limit=5')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.limit', 5)
            ->assertJsonPath('data.0.word', 'apple');

        $this->getJson('/api/v1/vocabulary/search')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        $this->getJson('/api/v1/vocabulary/search?q=a&limit=999')->assertStatus(422);
    }

    public function test_suggest_matches_word_prefix_only(): void
    {
        foreach (['apple', 'apricot', 'pineapple'] as $word) {
            Vocabulary::create(['word' => $word, 'meaning' => $word]);
        }

        $this->getJson('/api/v1/vocabulary/suggest?q=Ap')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.word', 'apple')
            ->assertJsonPath('data.1.word', 'apricot');
    }

    public function test_search_supports_tags_filter_and_hydrates_bookmark_and_topic_state(): void
    {
        $user = User::factory()->create();
        $topic = Topic::create(['name' => 'Food', 'slug' => 'food']);
        $apple = Vocabulary::create(['word' => 'apple', 'meaning' => 'quả táo', 'topic_id' => $topic->id, 'tags' => ['fruit', 'basic']]);
        Vocabulary::create(['word' => 'apricot', 'meaning' => 'quả mơ', 'topic_id' => $topic->id, 'tags' => ['rare']]);
        Bookmark::create(['user_id' => $user->id, 'vocabulary_id' => $apple->id, 'bookmark_type' => 'vocabulary']);

        $this->actingAs($user)
            ->getJson('/api/v1/vocabulary/search?q=ap&tags=fruit')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $apple->id)
            ->assertJsonPath('data.0.is_bookmarked', true)
            ->assertJsonPath('data.0.topic.name', 'Food');
    }
}
