<?php

namespace Database\Seeders\Demo;

use App\Enums\CampaignStatus;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\MarketingChannelKind;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\Sentiment;
use App\Enums\SmsCategory;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use App\Enums\WorkflowStatus;
use App\Enums\WorkflowStepType;
use App\Enums\WorkflowTrigger;
use App\Models\AudienceSegment;
use App\Models\Campaign;
use App\Models\ContentItem;
use App\Models\CreatorCampaign;
use App\Models\DltEntity;
use App\Models\MarketingCampaign;
use App\Models\MessageTemplate;
use App\Models\SmsHeader;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Marketing\AudienceResolver;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\CrossChannelCampaigns;
use App\Services\Marketing\EmailSuppressions;
use App\Services\Marketing\Workflows\WorkflowDefinition;
use App\Services\Marketing\Workflows\WorkflowManager;
use Illuminate\Support\Str;

/**
 * Marketing automation: templates, audiences, an email campaign that was
 * sent, workflows, and campaigns that bring every channel together.
 * Nothing here sends by itself later: other campaigns and email workflows
 * stay drafts.
 */
class MessagingSeeder extends DemoModuleSeeder
{
    public function guide(): array
    {
        return [
            'Marketing → Message templates, Audiences, Campaigns' => 'Email, SMS and WhatsApp templates; three audiences; one email campaign sent and one draft',
            'Marketing → Workflows' => 'Two switched on that only tell the team, an email follow-up as a draft, one paused',
            'Marketing → Cross-channel campaigns' => 'Ads, links, emails and creators of one campaign added up together',
            'Marketing → Email suppressions, SMS registration (DLT)' => 'An address never to email again, and a sample DLT entity and headers',
        ];
    }

    public function run(): void
    {
        $lending = $this->client(self::LendingClient);
        $retail = $this->client(self::RetailClient);

        $templates = $this->templates($lending);
        $segments = $this->segments($lending);
        $sent = $this->campaigns($lending, $templates, $segments);

        $this->workflows($lending, $retail, $templates);
        $this->marketingCampaigns($lending, $retail, $sent);

        app(EmailSuppressions::class)->suppress(self::email('do.not.mail'), 'Asked us on the phone not to email again.', $this->member('marketing'));
    }

    /**
     * @return array<string, MessageTemplate>
     */
    private function templates(Workspace $client): array
    {
        $entity = DltEntity::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => 'Sunrise Housing Finance (sample)',
            'entity_id' => '1101000000000000001',
            'registered_links' => ['https://www.sunrise.example/'],
            'registered_numbers' => ['18000000000'],
            'created_by_user_id' => $this->member('integrations')->getKey(),
        ]);
        $promotional = SmsHeader::query()->create(['workspace_id' => $client->getKey(), 'dlt_entity_id' => $entity->getKey(), 'header' => '600001', 'category' => SmsCategory::Promotional, 'is_active' => true]);
        $service = SmsHeader::query()->create(['workspace_id' => $client->getKey(), 'dlt_entity_id' => $entity->getKey(), 'header' => 'SNRISE', 'category' => SmsCategory::Service, 'is_active' => true]);
        $templates = [];

        foreach ([
            'offer' => ['Year-end rate offer', MessageChannel::Email, MessagePurpose::Marketing, [
                'subject' => '{{first_name}}, home loans from 8.35% until 31 December',
                'body' => "Hello {{first_name}},\n\nUntil 31 December our home loans start at 8.35%, with no processing fee.\n\nReply to this email or call your relationship manager to lock the rate.\n\n{{organization}}",
            ]],
            'welcome' => ['Thank you for your enquiry', MessageChannel::Email, MessagePurpose::Service, [
                'subject' => 'We have your {{product}} enquiry ({{reference}})',
                'body' => "Hello {{first_name}},\n\nThank you for asking about a {{product}}. Your reference is {{reference}}.\n\nA relationship manager will call you within one working day. Please keep your last three salary slips ready.",
            ]],
            'documents' => ['Documents reminder', MessageChannel::Email, MessagePurpose::Service, [
                'subject' => 'Your {{product}}: three papers we need',
                'body' => "Hello {{first_name}},\n\nTo go on with {{reference}} we need your PAN, an address proof and three salary slips.\n\nReply with photos of them, or bring them along.",
            ]],
            'sms' => ['Enquiry received (SMS)', MessageChannel::Sms, MessagePurpose::Service, [
                'body' => 'Dear {{first_name}}, we have your enquiry {{reference}}. We will call you within one working day. Sunrise',
                'dlt_text' => 'Dear {#alphanumeric#}, we have your enquiry {#alphanumeric#}. We will call you within one working day. Sunrise',
                'provider_template' => '1107000000000000001',
                'sms_header_id' => $service->getKey(),
            ]],
            'sms_offer' => ['Year-end offer (SMS)', MessageChannel::Sms, MessagePurpose::Marketing, [
                'body' => 'Home loans from 8.35% until 31 Dec. Details: https://www.sunrise.example/ Sunrise',
                'dlt_text' => 'Home loans from 8.35% until 31 Dec. Details: https://www.sunrise.example/ Sunrise',
                'provider_template' => '1107000000000000002',
                'sms_header_id' => $promotional->getKey(),
            ]],
            'whatsapp' => ['Enquiry received (WhatsApp)', MessageChannel::WhatsApp, MessagePurpose::Service, [
                'body' => 'Hello {{first_name}}, we have your {{product}} enquiry. Your reference is {{reference}}.',
                'provider_template' => 'enquiry_received',
                'whatsapp_language' => 'en',
                'whatsapp_category' => WhatsAppCategory::Utility,
                'whatsapp_parameters' => WhatsAppParameters::Positional,
            ]],
        ] as $key => [$name, $channel, $purpose, $content]) {
            $templates[$key] = MessageTemplate::query()->create([
                'workspace_id' => $client->getKey(),
                'name' => $name,
                'channel' => $channel,
                'purpose' => $purpose,
                'is_active' => true,
                'created_by_user_id' => $this->member('marketing')->getKey(),
                ...$content,
            ]);
        }

        return $templates;
    }

    /**
     * @return array<string, AudienceSegment>
     */
    private function segments(Workspace $client): array
    {
        $segments = [];

        foreach ([
            'open' => ['Open enquiries, last 60 days', 'Everyone we are still talking to.', ['open_only' => true, 'received_within_days' => 60]],
            'qualified' => ['Qualified, not yet decided', 'Eligible people who have not said yes.', ['min_milestone' => LmsMilestone::Qualified->value, 'open_only' => true]],
            'social' => ['From Facebook and Instagram, Mumbai', 'For a local event.', ['channels' => [LeadChannel::Facebook->value, LeadChannel::Instagram->value], 'cities' => ['mumbai', 'thane', 'navi mumbai']]],
        ] as $key => [$name, $description, $rules]) {
            $segments[$key] = AudienceSegment::query()->create([
                'workspace_id' => $client->getKey(),
                'name' => $name,
                'description' => $description,
                'rules' => AudienceResolver::check($rules),
                'created_by_user_id' => $this->member('marketing')->getKey(),
            ]);
        }

        return $segments;
    }

    /**
     * @param  array<string, MessageTemplate>  $templates
     * @param  array<string, AudienceSegment>  $segments
     */
    private function campaigns(Workspace $client, array $templates, array $segments): Campaign
    {
        $by = $this->member('marketing');
        $draft = fn (string $name, MessageTemplate $template, AudienceSegment $segment): Campaign => Campaign::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => $name,
            'channel' => $template->channel,
            'purpose' => $template->purpose,
            'message_template_id' => $template->getKey(),
            'audience_segment_id' => $segment->getKey(),
            'status' => CampaignStatus::Draft,
            'created_by_user_id' => $by->getKey(),
        ]);

        $sent = $this->at($this->daysAgo(10, '11:00'), function () use ($draft, $templates, $segments, $by): Campaign {
            $campaign = $draft('Year-end rate offer', $templates['offer'], $segments['open']);
            app(CampaignManager::class)->schedule($campaign, null, $by);

            return $campaign->refresh();
        });

        $draft('Year-end offer: last call (draft)', $templates['offer'], $segments['qualified']);
        $draft('SMS to Mumbai (draft, needs an SMS provider)', $templates['sms_offer'], $segments['social']);

        return $sent;
    }

    /**
     * @param  array<string, MessageTemplate>  $templates
     */
    private function workflows(Workspace $lending, Workspace $retail, array $templates): void
    {
        $manager = app(WorkflowManager::class);
        $by = $this->member('marketing');
        $notify = fn (string $member, string $message): array => ['type' => WorkflowStepType::Notify->value, 'user_ids' => [$this->member($member)->getKey()], 'message' => $message];
        $wait = fn (int $amount, string $unit): array => ['type' => WorkflowStepType::Wait->value, 'amount' => $amount, 'unit' => $unit];

        $this->at($this->daysAgo(57), function () use ($manager, $by, $notify, $retail): void {
            $manager->activate($this->workflow($retail, 'Bad review: tell the marketing manager', 'Runs for every one- or two-star review.', [
                'trigger' => WorkflowTrigger::ReviewReceived,
                'trigger_value' => Sentiment::Negative->value,
                'steps' => [$notify('marketing', 'A bad review came in. Write a reply today.')],
            ]), $by);
        });

        $manager->activate($this->workflow($lending, 'New lead: remind us after a day', 'If nobody has reached the person a day after the enquiry, operations is told.', [
            'trigger' => WorkflowTrigger::LeadReceived,
            'entry_rules' => ['min_quality_score' => 50],
            'steps' => [
                $wait(1, 'days'),
                ['type' => WorkflowStepType::Condition->value, 'rules' => ['min_milestone' => LmsMilestone::Contacted->value], 'then' => 'stop', 'else' => 'next'],
                $notify('operations', 'This lead has waited a day without a call.'),
            ],
        ]), $by);

        $this->workflow($lending, 'Email follow-up for new leads', 'A draft: check the texts, connect a mail server, then switch it on.', [
            'trigger' => WorkflowTrigger::LeadReceived,
            'exit_rules' => ['min_milestone' => LmsMilestone::Application->value],
            'steps' => [
                ['type' => WorkflowStepType::Send->value, 'message_template_id' => $templates['welcome']->getKey()],
                $wait(3, 'days'),
                ['type' => WorkflowStepType::Send->value, 'message_template_id' => $templates['documents']->getKey()],
            ],
        ]);

        $paused = $this->workflow($lending, 'Invoice overdue: tell the owner', 'Paused, to show how a workflow is stopped and resumed.', [
            'trigger' => WorkflowTrigger::InvoiceOverdue,
            'steps' => [$notify('owner', 'An invoice is overdue. Call the client.')],
        ]);
        $manager->activate($paused, $by);
        $manager->pause($paused->refresh(), $by);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function workflow(Workspace $client, string $name, string $description, array $definition): Workflow
    {
        return Workflow::query()->create([
            'workspace_id' => $client->getKey(),
            'name' => $name,
            'description' => $description,
            ...WorkflowDefinition::check($definition, $client->getKey()),
            'status' => WorkflowStatus::Draft,
            'created_by_user_id' => $this->member('marketing')->getKey(),
        ]);
    }

    private function marketingCampaigns(Workspace $lending, Workspace $retail, Campaign $email): void
    {
        $channels = app(CrossChannelCampaigns::class);
        $by = $this->member('marketing');

        $festive = MarketingCampaign::query()->create([
            'workspace_id' => $lending->getKey(),
            'name' => 'Festive home loans',
            'objective' => 'Sixty qualified home loan leads before the year ends.',
            'starts_on' => $this->date(60),
            'ends_on' => $this->date(-12),
            'currency' => 'INR',
            'budget' => 350000,
            'outcome_value_percent' => 0.5,
            'created_by_user_id' => $by->getKey(),
        ]);

        foreach ($channels->adOptions($lending->getKey(), MarketingChannelKind::AdCampaign) as $option => $label) {
            $channels->link($festive, MarketingChannelKind::AdCampaign, ['ad' => $option, 'budget' => Str::contains($label, 'Festive') ? 80000 : 130000], $by);
        }

        $channels->link($festive, MarketingChannelKind::Utm, ['utm_campaign' => 'december-offer'], $by);
        $channels->link($festive, MarketingChannelKind::MessageCampaign, ['campaign_id' => $email->getKey()], $by);

        $millets = MarketingCampaign::query()->create([
            'workspace_id' => $retail->getKey(),
            'name' => 'Millet month',
            'objective' => 'Creators and our own posts, one message.',
            'starts_on' => $this->date(28),
            'ends_on' => $this->date(-14),
            'currency' => 'INR',
            'budget' => 120000,
            'created_by_user_id' => $by->getKey(),
        ]);
        $channels->link($millets, MarketingChannelKind::CreatorCampaign, ['creator_campaign_id' => CreatorCampaign::query()->where('name', CreatorSeeder::CampaignName)->firstOrFail()->getKey()], $by);
        $channels->link($millets, MarketingChannelKind::Content, ['content_item_id' => ContentItem::query()->where('title', 'Three ways with ragi')->firstOrFail()->getKey()], $by);
    }
}
