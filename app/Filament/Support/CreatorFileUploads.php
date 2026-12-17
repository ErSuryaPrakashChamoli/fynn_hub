<?php

namespace App\Filament\Support;

use App\Enums\AssetScanStatus;
use App\Enums\CreatorFileKind;
use App\Models\CreatorFile;
use App\Models\User;
use App\Services\Creators\CreatorFiles;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The upload field and the download action shared by creator files:
 * private disk, accepted types and size, and downloads that are
 * authorized, audited and refused until the malware scan passes.
 */
class CreatorFileUploads
{
    /**
     * @param  list<string>  $types
     */
    public static function field(string $name, CreatorFileKind $kind, array $types): FileUpload
    {
        return FileUpload::make($name)
            ->disk(fn (): string => CreatorFiles::disk())
            ->directory(fn (): string => CreatorFiles::directory($kind))
            ->visibility('private')
            ->acceptedFileTypes($types)
            ->maxSize(fn (): int => (int) config('fynnhub.creators.max_file_kilobytes'))
            ->storeFileNamesIn($name.'_name')
            ->preventFilePathTampering();
    }

    /**
     * Download the file a record leads to, once it is clean.
     *
     * @param  Closure(Model): ?CreatorFile  $file
     */
    public static function downloadAction(string $name, string $label, Closure $file): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(function (Model $record) use ($file): bool {
                $target = $file($record);

                return $target !== null && $target->scanStatus() !== AssetScanStatus::Infected && Gate::allows('view', $target);
            })
            ->action(function (Model $record) use ($file): ?StreamedResponse {
                $target = $file($record);
                $user = Filament::auth()->user();
                assert($user instanceof User);

                return $target === null ? null : DomainRules::attempt(fn (): StreamedResponse => app(CreatorFiles::class)->download($target, $user), 'Not available');
            });
    }
}
