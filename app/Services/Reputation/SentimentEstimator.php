<?php

namespace App\Services\Reputation;

use App\Enums\Sentiment;

/**
 * Sentiment for text without a star rating, estimated from the words used:
 * English and common Hinglish words of praise and complaint, with "not",
 * "no", "never" and "nahi" just before a word turning it around. It is an
 * estimate, shown as one, and members can correct it; star ratings are
 * used instead whenever there is one.
 */
class SentimentEstimator
{
    /**
     * @var list<string>
     */
    private const array Positive = [
        'good', 'great', 'excellent', 'amazing', 'awesome', 'best', 'fantastic', 'wonderful', 'helpful', 'quick', 'fast',
        'easy', 'smooth', 'happy', 'satisfied', 'recommend', 'recommended', 'thanks', 'thank', 'love', 'loved', 'nice',
        'professional', 'friendly', 'polite', 'transparent', 'reliable', 'trustworthy', 'supportive', 'hassle-free', 'superb',
        'accha', 'achha', 'badhiya', 'shandaar', 'mast', 'zabardast', 'dhanyavad', 'shukriya',
    ];

    /**
     * @var list<string>
     */
    private const array Negative = [
        'bad', 'worst', 'poor', 'terrible', 'horrible', 'awful', 'slow', 'delay', 'delayed', 'rude', 'fraud', 'scam',
        'cheat', 'cheated', 'cheating', 'hidden', 'harass', 'harassed', 'harassment', 'unprofessional', 'disappointed',
        'disappointing', 'useless', 'pathetic', 'waste', 'complaint', 'complaints', 'problem', 'problems', 'issue', 'issues', 'delays', 'unhappy', 'angry',
        'misleading', 'lied', 'lying', 'irresponsive', 'unresponsive', 'avoid', 'frustrating', 'frustrated',
        'bekar', 'bakwas', 'ghatiya', 'dhokha', 'pareshan', 'faltu',
    ];

    /**
     * @var list<string>
     */
    private const array Negations = ['not', 'no', 'never', "don't", 'dont', "didn't", 'didnt', "isn't", 'isnt', "wasn't", 'wasnt', 'nahi', 'nahin'];

    /**
     * @return array{sentiment: Sentiment, positive: list<string>, negative: list<string>}
     */
    public function estimate(string $text): array
    {
        preg_match_all("/[a-z][a-z'\-]*/", mb_strtolower($text), $matches);
        $words = $matches[0];
        $positive = [];
        $negative = [];

        foreach ($words as $index => $word) {
            $isPositive = in_array($word, self::Positive, true);
            $isNegative = in_array($word, self::Negative, true);

            if (! $isPositive && ! $isNegative) {
                continue;
            }

            $negated = collect(array_slice($words, max(0, $index - 2), min(2, $index)))
                ->contains(fn (string $previous): bool => in_array($previous, self::Negations, true));

            if ($isPositive xor $negated) {
                $positive[] = $negated ? "not {$word}" : $word;
            } else {
                $negative[] = $negated ? "not {$word}" : $word;
            }
        }

        $sentiment = match (true) {
            count($negative) > count($positive) => Sentiment::Negative,
            count($positive) > count($negative) => Sentiment::Positive,
            default => Sentiment::Neutral,
        };

        return ['sentiment' => $sentiment, 'positive' => $positive, 'negative' => $negative];
    }

    /**
     * The sentiment of a star rating out of five.
     */
    public static function fromRating(int $rating): Sentiment
    {
        return match (true) {
            $rating >= 4 => Sentiment::Positive,
            $rating === 3 => Sentiment::Neutral,
            default => Sentiment::Negative,
        };
    }
}
