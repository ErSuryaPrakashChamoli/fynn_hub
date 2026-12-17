<?php

use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\DistributionStatus;
use App\Enums\ImportRowStatus;
use App\Enums\ImportStatus;
use App\Enums\LeadChannel;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Enums\SourceDriver;
use App\Enums\UserRole;
use App\Filament\Resources\LeadImports\Pages\CreateLeadImport;
use App\Filament\Resources\LeadImports\Pages\ListLeadImports;
use App\Filament\Resources\LeadImports\Pages\ViewLeadImport;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Imports\LeadImportManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

uses(LazilyRefreshDatabase::class);

function spreadsheetSource(array $attributes = []): LeadSource
{
    return LeadSource::factory()->create([
        'code' => 'manual_import',
        'name' => 'Manual import',
        'channel' => LeadChannel::ManualImport,
        'driver' => SourceDriver::CsvImport,
        ...$attributes,
    ]);
}

/**
 * Upload a file through the panel, as a member would.
 */
function uploadSpreadsheet(UploadedFile $file, LeadSource $source): LeadImport
{
    Livewire::test(CreateLeadImport::class)
        ->fillForm(['file_path' => $file, 'lead_source_id' => $source->getKey()])
        ->call('create')
        ->assertHasNoFormErrors();

    return LeadImport::query()->latest('id')->firstOrFail();
}

/**
 * @param  array<string, mixed>  $data
 */
function startImport(LeadImport $import, array $data = []): void
{
    Livewire::test(ViewLeadImport::class, ['record' => $import->getKey()])
        ->callAction('start', ['column_map' => $import->column_map, ...$data])
        ->assertHasNoActionErrors();
}

function csvFile(string $content, string $name = 'leads.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

it('imports every valid row through intake and reports each failed row with its reason', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $source = spreadsheetSource();

    $import = uploadSpreadsheet(csvFile(
        "Customer Name,Mobile Number,Email,City,Loan Amount\n".
        "Asha Verma,+91 98765 43210,asha@example.com,Pune,5 lakh\n".
        "No Phone,,,Delhi,\n".
        "Ravi Kumar,12345,,Mumbai,\n".
        "Asha Verma,9876543210,,Pune,\n",
    ), $source);

    expect($import->status)->toBe(ImportStatus::AwaitingMapping)
        ->and($import->column_map)->toBe(['name' => 'Customer Name', 'mobile' => 'Mobile Number', 'email' => 'Email', 'amount' => 'Loan Amount', 'city' => 'City']);

    startImport($import);

    $import->refresh();
    expect($import)
        ->status->toBe(ImportStatus::Completed)
        ->total_rows->toBe(4)
        ->created_rows->toBe(1)
        ->repeat_rows->toBe(1)
        ->failed_rows->toBe(2)
        ->file_path->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    $lead = Lead::query()->sole();
    expect($lead)
        ->customer_name->toBe('Asha Verma')
        ->city->toBe('Pune')
        ->requested_amount->toBe('500000.00')
        ->submissions_count->toBe(2)
        ->lead_source_id->toBe($source->id)
        ->and($lead->contact->mobile)->toBe('9876543210');

    $rows = $import->rows()->orderBy('row_number')->get();
    expect($rows->pluck('status')->all())->toBe([ImportRowStatus::Created, ImportRowStatus::Failed, ImportRowStatus::Failed, ImportRowStatus::Repeat])
        ->and($rows->pluck('row_number')->all())->toBe([2, 3, 4, 5])
        ->and($rows[1]->errors)->toContain('The Mobile field is required when Email is not present.')
        ->and($rows[2]->errors)->toBe(['Mobile must be a valid 10-digit Indian mobile number.']);
});

it('imports the first sheet of an Excel file', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Name', 'Phone', 'Enquiry date']));
    $writer->addRow(Row::fromValues(['Meera Nair', 9123456789, '05/12/2026']));
    $writer->close();

    $import = uploadSpreadsheet(UploadedFile::fake()->createWithContent('leads.xlsx', (string) file_get_contents($path)), spreadsheetSource());
    unlink($path);
    startImport($import);

    expect($import->refresh()->created_rows)->toBe(1)
        ->and(Lead::query()->sole()->contact->mobile)->toBe('9123456789')
        ->and(Lead::query()->sole()->source_created_at->toDateString())->toBe('2026-12-04');
});

it('refuses a file that was already uploaded to the same source', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $source = spreadsheetSource();
    $content = "Name,Mobile\nAsha Verma,9876543210\n";
    uploadSpreadsheet(csvFile($content), $source);

    Livewire::test(CreateLeadImport::class)
        ->fillForm(['file_path' => csvFile($content, 'copy.csv'), 'lead_source_id' => $source->getKey()])
        ->call('create')
        ->assertNotified('Not saved');

    expect(LeadImport::query()->count())->toBe(1);
});

it('records the uploader\'s consent declaration for every row with its wording', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile\nAsha Verma,9876543210\n"), spreadsheetSource());

    startImport($import, ['consent_declared' => true, 'consent_wording' => 'I agree to be called about my loan enquiry.']);

    expect(ConsentRecord::query()->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Import)
        ->wording->toBe('I agree to be called about my loan enquiry.')
        ->lead_id->toBe(Lead::query()->sole()->id);
});

it('keeps a lead whose row refuses consent out of the LMS and puts it in the review queue', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile,Consent\nAsha Verma,9876543210,No\n"), spreadsheetSource());

    startImport($import);

    expect(Lead::query()->sole())
        ->distribution_status->toBe(DistributionStatus::NotDistributable)
        ->distribution_reason->toBe('no_consent')
        ->review_status->toBe(ReviewStatus::Pending)
        ->review_reason->toBe(ReviewReason::NoConsent)
        ->and(ConsentRecord::query()->sole()->status)->toBe(ConsentStatus::Denied);
});

it('records marketing consent only from its own column, not from the uploader\'s declaration', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile,Marketing consent\nAsha Verma,9876543210,Yes\nRavi Kumar,9876543211,\nMeena Iyer,9876543212,perhaps\n"), spreadsheetSource());

    expect($import->column_map)->toMatchArray(['marketing_consent' => 'Marketing consent']);

    startImport($import, ['consent_declared' => true, 'consent_wording' => 'I agree to be called about my loan enquiry.']);

    $asha = Lead::query()->where('customer_name', 'Asha Verma')->sole();

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::Marketing)->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Import)
        ->lead_id->toBe($asha->id)
        ->and(ConsentRecord::query()->where('purpose', ConsentPurpose::LeadContact)->count())->toBe(2)
        ->and($import->fresh()->failed_rows)->toBe(1);
});

it('records consent to sharing with ad platforms and the Google click ID from their own columns', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile,Ads consent,GCLID\nAsha Verma,9876543210,Yes,Cj0KCQiA_import_0001\nRavi Kumar,9876543211,perhaps,\n"), spreadsheetSource());

    expect($import->column_map)->toMatchArray(['ad_measurement_consent' => 'Ads consent', 'gclid' => 'GCLID']);

    startImport($import, ['consent_declared' => true, 'consent_wording' => 'I agree to be called about my loan enquiry.']);

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::AdMeasurement)->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::Import)
        ->lead_id->toBe(Lead::query()->where('customer_name', 'Asha Verma')->sole()->id)
        ->and(LeadAttribution::query()->sole()->click_ids)->toBe(['gclid' => 'Cj0KCQiA_import_0001'])
        ->and($import->fresh()->failed_rows)->toBe(1);
});

it('refuses to start without a name column or a mobile or email column', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile\nAsha Verma,9876543210\n"), spreadsheetSource());

    Livewire::test(ViewLeadImport::class, ['record' => $import->getKey()])
        ->callAction('start', ['column_map' => ['name' => 'Name', 'mobile' => null]])
        ->assertNotified('Not saved');

    expect($import->refresh()->status)->toBe(ImportStatus::AwaitingMapping)
        ->and(Lead::query()->count())->toBe(0);
});

it('does not import a row twice when an interrupted import is processed again', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $content = "Name,Mobile\nAsha Verma,9876543210\nRavi Kumar,9123456789\n";
    $import = uploadSpreadsheet(csvFile($content), spreadsheetSource());
    startImport($import);

    $import->refresh();
    Storage::disk('local')->put('lead-imports/retry.csv', $content);
    $import->rows()->where('row_number', 3)->delete();
    $import->forceFill(['status' => ImportStatus::Processing, 'file_path' => 'lead-imports/retry.csv'])->save();

    app(LeadImportManager::class)->process($import);

    expect(Lead::query()->count())->toBe(2)
        ->and($import->refresh()->already_imported_rows)->toBe(1)
        ->and($import->created_rows)->toBe(1);
});

it('fails an import with more rows than the limit without importing any', function () {
    Storage::fake('local');
    config(['fynnhub.imports.max_rows' => 1]);
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile\nAsha Verma,9876543210\nRavi Kumar,9123456789\n"), spreadsheetSource());

    startImport($import);

    expect($import->refresh())
        ->status->toBe(ImportStatus::Failed)
        ->error->toContain('at most 1 can be imported')
        ->and(Lead::query()->count())->toBe(0);
});

it('downloads the failed rows as uploaded, with the reason, and audits the download', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->role(UserRole::Operations)->create());
    $import = uploadSpreadsheet(csvFile("Name,Mobile\nRavi Kumar,12345\n"), spreadsheetSource());
    startImport($import);

    $component = Livewire::test(ViewLeadImport::class, ['record' => $import->getKey()])->callAction('downloadFailedRows');

    expect(downloadedCsv($component))
        ->toContain('Row,Name,Mobile,Problem')
        ->toContain('2,"Ravi Kumar",12345,"Mobile must be a valid 10-digit Indian mobile number."')
        ->and(AuditLog::query()->where('action', 'lead_import.failed_rows_downloaded')->exists())->toBeTrue();
});

it('hides imports from members who may not import leads', function () {
    $this->actingAs(User::factory()->role(UserRole::Analyst)->create());

    $this->get(ListLeadImports::getUrl())->assertForbidden();
});
