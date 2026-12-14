<?php

use App\Enums\UserRole;
use App\Filament\Pages\Attribution;
use App\Filament\Pages\LeadQuality;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

it('shows the credit of each source under the chosen model and exports it', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    $source = LeadSource::factory()->create(['name' => 'Spring campaign partner']);
    $lead = Lead::factory()->for($source, 'source')->create();
    $lead->submissions()->create(['lead_source_id' => $source->id, 'external_id' => 'x-1', 'received_at' => now()]);

    $component = Livewire::test(Attribution::class)
        ->fillForm(['model' => 'linear', 'dimension' => 'source'])
        ->assertSee('Linear (equal shares) · by lead source')
        ->assertSee('Spring campaign partner')
        ->callAction('export');

    expect(downloadedCsv($component))->toContain('"Spring campaign partner",1,0,0,0,0')
        ->and(AuditLog::query()->where('action', 'report.exported')->sole()->properties)->toMatchArray(['report' => 'attribution', 'model' => 'linear']);
});

it('shows lead quality by source and score band', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());
    Lead::factory()->for(LeadSource::factory()->create(['name' => 'Spring campaign partner']), 'source')->create(['quality_score' => 85]);

    Livewire::test(LeadQuality::class)
        ->assertSee('Spring campaign partner')
        ->assertSee('High (70–100)')
        ->assertSee('85.0');
});
