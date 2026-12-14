<?php

namespace App\Services\Leads;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Models\Lead;
use App\Services\Consent\ConsentLedger;
use Illuminate\Support\Str;

/**
 * Scores a lead from 0 to 100 on what is known when it arrives: how
 * reachable the person is and how complete the enquiry is. Every point is
 * explained by a factor stored with the score. How well the score predicts
 * LMS outcomes is shown in the lead quality report (score bands).
 */
class LeadQualityScorer
{
    /**
     * Factor => [label, points]. Positive factors add up to 100.
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const array Factors = [
        'mobile' => ['Valid mobile number', 25],
        'mobile_verified' => ['Mobile verified by OTP', 10],
        'email' => ['Valid email', 5],
        'name' => ['Customer name given', 10],
        'product' => ['Loan product known', 10],
        'amount' => ['Loan amount given', 10],
        'income' => ['Income or employment given', 10],
        'location' => ['City or pincode given', 10],
        'repeat_interest' => ['Enquired more than once', 5],
        'consent' => ['Agreed to be contacted', 5],
        'test_entry' => ['Looks like a test entry', -40],
    ];

    /**
     * Names that are placeholders, not people.
     *
     * @var list<string>
     */
    private const array PlaceholderNames = ['test', 'testing', 'tester', 'asdf', 'abc', 'abcd', 'xyz', 'dummy', 'sample', 'na', 'none', 'qwerty', 'demo', 'fake', 'unknown'];

    public function __construct(private ConsentLedger $consents) {}

    /**
     * @return array{score: int, factors: list<array{key: string, label: string, points: int}>}
     */
    public function score(Lead $lead): array
    {
        $lead->loadMissing(['contact', 'product']);
        $extra = (array) ($lead->extra ?? []);

        $met = [
            'mobile' => $lead->contact?->mobile_hash !== null,
            'mobile_verified' => (bool) ($extra['mobile_verified'] ?? false),
            'email' => $lead->contact?->email_hash !== null,
            'name' => filled($lead->customer_name) && ! $this->isPlaceholderName($lead->customer_name),
            'product' => $lead->product !== null && $lead->product->code !== 'unspecified',
            'amount' => (float) $lead->requested_amount > 0,
            'income' => (float) $lead->monthly_income > 0 || filled($lead->employment_type),
            'location' => filled($lead->city) || filled($lead->pincode),
            'repeat_interest' => $lead->submissions_count > 1,
            'consent' => $lead->contact_id !== null
                && $this->consents->current($lead->contact_id, ConsentPurpose::LeadContact, ConsentChannel::Call)?->status->allows() === true,
            'test_entry' => $this->isPlaceholderName($lead->customer_name),
        ];

        $factors = [];

        foreach (self::Factors as $key => [$label, $points]) {
            if ($met[$key]) {
                $factors[] = ['key' => $key, 'label' => $label, 'points' => $points];
            }
        }

        $score = max(0, min(100, array_sum(array_column($factors, 'points'))));

        return ['score' => $score, 'factors' => $factors];
    }

    /**
     * Score the lead and store the result (without saving the lead).
     */
    public function apply(Lead $lead): void
    {
        ['score' => $score, 'factors' => $factors] = $this->score($lead);

        $lead->forceFill(['quality_score' => $score, 'quality_factors' => $factors]);
    }

    /**
     * A score band for reports and filters.
     */
    public static function band(?int $score): string
    {
        return match (true) {
            $score === null => 'Not scored',
            $score >= 70 => 'High (70–100)',
            $score >= 40 => 'Medium (40–69)',
            default => 'Low (0–39)',
        };
    }

    private function isPlaceholderName(?string $name): bool
    {
        if (blank($name)) {
            return false;
        }

        $words = preg_split('/\s+/', Str::lower(trim((string) preg_replace('/[^\pL\s]/u', ' ', $name)))) ?: [];
        $words = array_values(array_filter($words, fn (string $word): bool => $word !== ''));

        if ($words === []) {
            return true;
        }

        foreach ($words as $word) {
            if (! in_array($word, self::PlaceholderNames, true) && preg_match('/^(.)\1+$/u', $word) !== 1) {
                return false;
            }
        }

        return true;
    }
}
