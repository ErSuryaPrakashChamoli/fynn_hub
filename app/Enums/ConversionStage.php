<?php

namespace App\Enums;

use App\Models\LeadStatusChange;
use Filament\Support\Contracts\HasLabel;

/**
 * The points in a lead's progress that can be reported as conversions:
 * its arrival, and the sales milestones that matter to an advertiser.
 */
enum ConversionStage: string implements HasLabel
{
    case Received = 'received';
    case Qualified = 'qualified';
    case Application = 'application';
    case Approved = 'approved';
    case Disbursed = 'disbursed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Received => 'Lead received',
            self::Qualified => 'Qualified',
            self::Application => 'Application',
            self::Approved => 'Approved',
            self::Disbursed => 'Disbursed',
        };
    }

    /**
     * The sales milestone this stage stands for; a lead's arrival has none.
     */
    public function milestone(): ?LmsMilestone
    {
        return $this === self::Received ? null : LmsMilestone::from($this->value);
    }

    /**
     * The stage a change of a lead's status reaches, if any.
     */
    public static function fromChange(LeadStatusChange $change): ?self
    {
        return match ($change->kind) {
            StatusHistoryKind::Intake => $change->to_value === self::Received->value ? self::Received : null,
            StatusHistoryKind::Lms => self::fromMilestone(LmsMilestone::tryFrom((string) $change->to_value)),
            default => null,
        };
    }

    /**
     * This stage and every sales stage before it, in order: a lead that
     * reaches Approved has also qualified, even when no one recorded it.
     *
     * @return list<self>
     */
    public function withEarlierStages(): array
    {
        $milestone = $this->milestone();

        if ($milestone === null) {
            return [$this];
        }

        return array_values(array_filter(
            self::cases(),
            fn (self $stage): bool => $stage->milestone() !== null && $stage->milestone()->rank() <= $milestone->rank(),
        ));
    }

    private static function fromMilestone(?LmsMilestone $milestone): ?self
    {
        return $milestone === null ? null : self::tryFrom($milestone->value);
    }
}
