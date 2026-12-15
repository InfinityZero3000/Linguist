<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin wrapper over Groq's OpenAI-compatible API. Every method throws
 * RequestException/ConnectionException on failure, like the LexiLingo client,
 * so callers share one error-mapping path.
 */
class GroqClient
{
    public function enabled(): bool
    {
        return is_string(config('services.groq.api_key')) && config('services.groq.api_key') !== '';
    }

    /** @param  array<int, array{role: string, content: string}>  $messages */
    public function chat(array $messages, bool $json = false, float $temperature = 0.2): string
    {
        $body = [
            'model' => config('services.groq.chat_model'),
            'messages' => $messages,
            'temperature' => $temperature,
        ];
        if ($json) {
            $body['response_format'] = ['type' => 'json_object'];
        }

        return (string) $this->http()->post('/chat/completions', $body)->throw()->json('choices.0.message.content', '');
    }

    /** @return array{text: string, language: ?string} */
    public function transcribe(UploadedFile $audio, ?string $language = null): array
    {
        $json = $this->http()
            ->attach('file', $audio->get(), $audio->getClientOriginalName(), ['Content-Type' => $audio->getMimeType()])
            ->post('/audio/transcriptions', array_filter([
                'model' => config('services.groq.stt_model'),
                'language' => $language,
                'response_format' => 'verbose_json',
                'temperature' => 0,
            ], fn ($v) => $v !== null))
            ->throw()->json();

        return ['text' => trim((string) data_get($json, 'text', '')), 'language' => data_get($json, 'language')];
    }

    /** Returns WAV bytes (Orpheus output is WAV-only, input capped at 200 chars). */
    public function speech(string $text, ?string $voice = null): string
    {
        return $this->http()->post('/audio/speech', [
            'model' => config('services.groq.tts_model'),
            'input' => $text,
            'voice' => $voice ?: config('services.groq.tts_voice'),
            'response_format' => 'wav',
        ])->throw()->body();
    }

    private function http(): PendingRequest
    {
        if (! $this->enabled()) {
            throw new RuntimeException('GROQ_API_KEY is not configured.');
        }

        return Http::baseUrl(rtrim((string) config('services.groq.base_url'), '/'))
            ->withToken(config('services.groq.api_key'))
            ->connectTimeout(5)
            ->timeout(min(60, max(1, (int) config('services.groq.timeout', 30))))
            ->retry(2, 200, fn ($e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->serverError()));
    }
}
