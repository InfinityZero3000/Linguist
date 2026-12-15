<?php

namespace App\Support;

/**
 * Scores a speech-to-text transcript against the reference text (no phoneme model:
 * Groq has none, so this measures intelligibility, not accent).
 */
class PronunciationScore
{
    /** @return array{score: float, feedback: string} */
    public static function assess(string $reference, string $transcript): array
    {
        $ref = self::words($reference);
        $heard = self::words($transcript);
        if ($ref === []) {
            return ['score' => 0.0, 'feedback' => 'No reference text.'];
        }

        $missed = [];
        foreach ($ref as $word) {
            $best = null;
            $bestSim = 0.0;
            foreach ($heard as $i => $candidate) {
                $sim = 1 - levenshtein($word, $candidate) / max(strlen($word), strlen($candidate));
                if ($sim > $bestSim) {
                    [$best, $bestSim] = [$i, $sim];
                }
            }
            if ($best !== null && $bestSim >= 0.75) {
                unset($heard[$best]);
            } else {
                $missed[] = $word;
            }
        }

        $score = round((count($ref) - count($missed)) / count($ref) * 100, 1);
        $feedback = $missed === []
            ? 'Clear pronunciation: every word was recognised.'
            : 'Practise these words: '.implode(', ', array_unique($missed)).'.';

        return ['score' => $score, 'feedback' => $feedback];
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $clean = preg_replace('/[^\p{L}\p{N}\s\']+/u', ' ', mb_strtolower($text));

        return array_values(array_filter(preg_split('/\s+/u', trim((string) $clean))));
    }
}
