<?php

namespace Tests\Feature\Api\V1;

use App\Models\Course;
use App\Models\LearningSession;
use App\Models\Lesson;
use App\Models\User;
use App\Models\Vocabulary;
use App\Support\PronunciationScore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GroqAiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.ai', true);
        config()->set('features.voice', true);
        config()->set('services.groq.api_key', 'gsk_test');
        config()->set('services.lexilingo.ai_url', null); // proves LexiLingo is not touched
    }

    private function chatReply(string|array $content): array
    {
        return ['choices' => [['message' => ['content' => is_array($content) ? json_encode($content) : $content]]]];
    }

    public function test_translate_uses_groq_chat(): void
    {
        Http::fake(['api.groq.com/*' => Http::response($this->chatReply(' Xin chào '))]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/ai/translate', ['text' => 'Hello', 'target_lang' => 'vi'])
            ->assertOk()->assertJsonPath('data.translated_text', 'Xin chào')->assertJsonPath('data.target_lang', 'vi');

        Http::assertSent(fn ($r) => $r->url() === 'https://api.groq.com/openai/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer gsk_test')
            && $r['model'] === config('services.groq.chat_model'));
    }

    public function test_speech_to_text_and_pronunciation_use_groq_whisper(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['text' => 'hello mold', 'language' => 'en'])]);
        $user = User::factory()->create();
        $audio = fn () => UploadedFile::fake()->create('a.wav', 10, 'audio/wav');

        $this->actingAs($user)->postJson('/api/v1/ai/speech-to-text', ['audio' => $audio()])
            ->assertOk()->assertJsonPath('data.transcript', 'hello mold');

        $this->postJson('/api/v1/ai/pronunciation', ['audio' => $audio(), 'reference_text' => 'Hello world'])
            ->assertOk()->assertJsonPath('data.score', 50)->assertJsonPath('data.feedback', 'Practise these words: world.');
    }

    public function test_pronunciation_score_is_fuzzy_per_word(): void
    {
        $this->assertSame(100.0, PronunciationScore::assess('Good morning, Anna!', 'good morning anna')['score']);
        $this->assertSame(0.0, PronunciationScore::assess('hello', '')['score']);
    }

    public function test_text_to_speech_returns_wav_and_enforces_groq_limits(): void
    {
        Http::fake(['api.groq.com/*' => Http::response('RIFFwav', 200)]);
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/v1/ai/text-to-speech', ['text' => 'Hello'])
            ->assertOk()->assertHeader('Content-Type', 'audio/wav');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/audio/speech') && $r['voice'] === 'autumn' && $r['response_format'] === 'wav');

        $this->postJson('/api/v1/ai/text-to-speech', ['text' => str_repeat('a', 201)])->assertUnprocessable();
        $this->postJson('/api/v1/ai/text-to-speech', ['text' => 'Xin chào', 'language' => 'vi'])->assertUnprocessable();
    }

    public function test_groq_failures_map_to_the_shared_error_envelope(): void
    {
        Http::fake(['api.groq.com/*' => Http::response(['error' => 'rate'], 429)]);

        $this->actingAs(User::factory()->create())
            ->postJson('/api/v1/ai/translate', ['text' => 'Hello', 'target_lang' => 'vi'])
            ->assertStatus(429)->assertJsonPath('code', 'UPSTREAM_RATE_LIMITED');
    }

    public function test_trace_cag_runs_on_groq_without_sending_a_learner_identifier(): void
    {
        [$user, $session, $word] = $this->context();
        Http::fake(['api.groq.com/*' => Http::response($this->chatReply([
            'diagnosis' => ['codes' => ['correct'], 'summary' => 'Right'],
            'hints' => [['level' => 1, 'text' => 'Think greeting.']],
            'feedback' => 'Good answer.',
            'recommended_action' => 'bogus',
            'message' => 'Nice.',
        ]))]);

        $this->actingAs($user)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/ai/trace-cag', [
                'session_id' => $session->id, 'activity_id' => "vocabulary:{$word->id}",
                'input_type' => 'answer', 'text' => 'xin chào',
            ])
            ->assertOk()
            ->assertJsonPath('data.assistance.degraded', false)
            ->assertJsonPath('data.assistance.feedback', 'Good answer.')
            ->assertJsonPath('data.assistance.recommended_action', 'continue');

        Http::assertSent(fn ($r) => ! str_contains($r->body(), (string) $user->email) && ! str_contains($r->body(), 'user_id'));
        $this->assertDatabaseHas('learning_assistance_results', ['source' => 'groq', 'status' => 'completed'], 'mongodb');
    }

    public function test_trace_cag_degrades_to_local_fallback_when_groq_is_down(): void
    {
        [$user, $session, $word] = $this->context();
        Http::fake(['api.groq.com/*' => Http::response([], 503)]);

        $this->actingAs($user)->withHeader('X-Request-ID', (string) Str::uuid())
            ->postJson('/api/v1/ai/trace-cag', [
                'session_id' => $session->id, 'activity_id' => "vocabulary:{$word->id}",
                'input_type' => 'answer', 'text' => 'hi',
            ])->assertOk()->assertJsonPath('data.assistance.degraded', true);
    }

    private function context(): array
    {
        $user = User::factory()->create();
        $course = Course::create(['title' => 'English A1', 'slug' => 'english-'.Str::random(6), 'status' => 'published']);
        $lesson = Lesson::create(['course_id' => $course->id, 'title' => 'Greetings', 'slug' => 'greetings-'.Str::random(6), 'status' => 'published']);
        $word = Vocabulary::create(['lesson_id' => $lesson->id, 'word' => 'hello', 'meaning' => 'xin chào']);
        $session = LearningSession::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id, 'status' => 'active', 'started_at' => now(),
        ]);

        return [$user, $session, $word];
    }
}
