<?php

use App\Enums\ImportStatus;
use App\Enums\LmsMilestone;
use App\Enums\UserRole;
use App\Filament\Resources\OutcomeImports\OutcomeImportResource;
use App\Filament\Resources\OutcomeImports\Pages\CreateOutcomeImport;
use App\Filament\Resources\OutcomeImports\Pages\ListOutcomeImports;
use App\Filament\Resources\OutcomeImports\Pages\ViewOutcomeImport;
use App\Models\Lead;
use App\Models\OutcomeImport;
use App\Models\User;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

it('imports sales outcomes from the panel and shows the rows it could not record', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $lead = Lead::factory()->create(['received_at' => now()->subDays(5)]);

    $create = Livewire::test(CreateOutcomeImport::class)
        ->fillForm(['file_path' => UploadedFile::fake()->createWithContent('sales.csv', "Lead reference,Mobile no,Stage,Remarks\n{$lead->reference},9876543210,Qualified,Docs collected\nFH-00-000000,,Contacted,\n")])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified('File uploaded. Check the columns and start the import.');

    $import = OutcomeImport::query()->sole();
    $create->assertRedirect(OutcomeImportResource::getUrl('view', ['record' => $import]));

    expect($import)
        ->status->toBe(ImportStatus::AwaitingMapping)
        ->file_name->toBe('sales.csv')
        ->column_map->toBe(['reference' => 'Lead reference', 'mobile' => 'Mobile no', 'milestone' => 'Stage', 'note' => 'Remarks', 'date_order' => 'dmy']);

    Livewire::test(ViewOutcomeImport::class, ['record' => $import->getKey()])
        ->assertActionVisible('start')
        ->mountAction('start')
        ->assertSchemaStateSet(['column_map.mobile' => 'Mobile no'])
        ->assertFormFieldExists('column_map.mobile', fn (Select $field): bool => $field->getOptions()['Mobile no'] === 'Mobile no (e.g. 98******10)')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Import started');

    expect($lead->refresh()->lms_milestone)->toBe(LmsMilestone::Qualified);

    Livewire::test(ViewOutcomeImport::class, ['record' => $import->getKey()])
        ->assertActionHidden('start')
        ->assertSee(['Rows not recorded', 'No lead has the reference FH-00-000000.']);

    Livewire::test(ListOutcomeImports::class)->assertCanSeeTableRecords([$import]);
});

it('deletes an import from its page and keeps the progress it recorded', function () {
    $this->actingAs(User::factory()->role(UserRole::Admin)->create());
    $import = OutcomeImport::factory()->create();

    Livewire::test(ViewOutcomeImport::class, ['record' => $import->getKey()])
        ->callAction('delete')
        ->assertNotified('Import deleted')
        ->assertRedirect(OutcomeImportResource::getUrl('index'));

    expect(OutcomeImport::query()->exists())->toBeFalse();
});

it('lists the first problems of a long import and keeps a running import', function () {
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $finished = OutcomeImport::factory()->create(['failed_rows' => 5]);
    $finished->forceFill(['errors' => [['row' => 2, 'message' => 'No step reached or outcome.']]])->save();
    $running = OutcomeImport::factory()->create(['status' => ImportStatus::Processing]);

    Livewire::test(ViewOutcomeImport::class, ['record' => $finished->getKey()])
        ->assertSee(['The first 1 are listed.', 'No step reached or outcome.'])
        ->assertActionVisible('delete');
    Livewire::test(ViewOutcomeImport::class, ['record' => $running->getKey()])->assertActionHidden('delete');
});

it('keeps outcome imports from members who may not change leads', function () {
    $import = OutcomeImport::factory()->awaitingMapping()->create();
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(OutcomeImportResource::getUrl('index'))->assertForbidden();
    $this->get(OutcomeImportResource::getUrl('view', ['record' => $import]))->assertForbidden();
});
