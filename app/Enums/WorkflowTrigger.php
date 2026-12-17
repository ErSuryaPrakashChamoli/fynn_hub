<?php

namespace App\Enums;

use App\Models\ClientRequest;
use App\Models\ContentItem;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\ReputationItem;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Model;

/**
 * What starts a workflow: an event of a lead, or of the agency's work for
 * the client (content approved, a request or invoice past its due date, a
 * review received). Workflows started by the agency's work only wait and
 * notify the team.
 */
enum WorkflowTrigger: string implements HasLabel
{
    case LeadReceived = 'lead_received';
    case MilestoneReached = 'milestone_reached';
    case OutcomeRecorded = 'outcome_recorded';
    case ContentApproved = 'content_approved';
    case RequestOverdue = 'request_overdue';
    case ReviewReceived = 'review_received';
    case InvoiceOverdue = 'invoice_overdue';

    public function getLabel(): string
    {
        return match ($this) {
            self::LeadReceived => 'A new lead arrives',
            self::MilestoneReached => 'A lead reaches a step',
            self::OutcomeRecorded => 'A lead gets an outcome',
            self::ContentApproved => 'Content is approved',
            self::RequestOverdue => 'A client request passes its due date',
            self::ReviewReceived => 'A review arrives',
            self::InvoiceOverdue => 'An invoice passes its due date',
        };
    }

    public function isLeadEvent(): bool
    {
        return in_array($this, [self::LeadReceived, self::MilestoneReached, self::OutcomeRecorded], true);
    }

    /**
     * Found by the scheduler rather than raised by an event.
     */
    public function isTimed(): bool
    {
        return $this === self::RequestOverdue || $this === self::InvoiceOverdue;
    }

    /**
     * @return class-string<Model>
     */
    public function subjectClass(): string
    {
        return match ($this) {
            self::LeadReceived, self::MilestoneReached, self::OutcomeRecorded => Lead::class,
            self::ContentApproved => ContentItem::class,
            self::RequestOverdue => ClientRequest::class,
            self::ReviewReceived => ReputationItem::class,
            self::InvoiceOverdue => Invoice::class,
        };
    }

    /**
     * What the workflow goes through, in the plural.
     */
    public function subjectNoun(): string
    {
        return match ($this) {
            self::LeadReceived, self::MilestoneReached, self::OutcomeRecorded => 'leads',
            self::ContentApproved => 'content',
            self::RequestOverdue => 'requests',
            self::ReviewReceived => 'reviews',
            self::InvoiceOverdue => 'invoices',
        };
    }

    /**
     * The plan feature the subject belongs to, if any.
     */
    public function feature(): ?Feature
    {
        return match ($this) {
            self::ContentApproved => Feature::ContentStudio,
            self::ReviewReceived => Feature::Reputation,
            self::InvoiceOverdue => Feature::Finance,
            default => null,
        };
    }

    /**
     * What a team member needs to be notified about the subject.
     */
    public function recipientPermission(): Permission
    {
        return match ($this) {
            self::LeadReceived, self::MilestoneReached, self::OutcomeRecorded => Permission::ViewLeads,
            self::ContentApproved => Permission::ViewContent,
            self::RequestOverdue => Permission::ViewClients,
            self::ReviewReceived => Permission::ViewMarketing,
            self::InvoiceOverdue => Permission::ViewFinance,
        };
    }
}
