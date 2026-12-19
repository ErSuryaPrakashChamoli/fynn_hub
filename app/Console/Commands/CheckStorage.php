<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Run after the storage settings change and after the first deployment. It
 * uses the disks exactly as the panel does, with one small file of its own.
 */
#[Signature('fynnhub:storage-check')]
#[Description('Check every disk uploaded files are kept on: store a small file, read it, open it through a short-lived link but not without one, and delete it')]
class CheckStorage extends Command
{
    /**
     * What is kept where: the setting that names each disk.
     */
    private const array Uses = [
        'client documents' => 'fynnhub.clients.documents_disk',
        'expense receipts' => 'fynnhub.finance.receipts_disk',
        'the asset library' => 'fynnhub.assets.disk',
        'creator files' => 'fynnhub.creators.files_disk',
        'spreadsheets to import' => 'fynnhub.imports.disk',
    ];

    public function handle(): int
    {
        $isFine = true;

        foreach (collect(self::Uses)->map(fn (string $setting): string => (string) config($setting))->groupBy(fn (string $disk): string => $disk, preserveKeys: true) as $disk => $uses) {
            $name = "Disk \"{$disk}\" (".$uses->keys()->implode(', ').')';
            $problem = $this->problem((string) $disk);

            if ($problem === null) {
                $this->components->info("{$name}: works.".($this->isLocal((string) $disk) ? ' Files stay on this server.' : ' Files open only through a short-lived link.'));

                continue;
            }

            $isFine = false;
            $this->components->error("{$name}: {$problem}");
        }

        return $isFine ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What is wrong with a disk, or null when all of it works.
     */
    private function problem(string $disk): ?string
    {
        $path = 'storage-check/'.Str::ulid().'.txt';
        $content = Str::random(64);

        try {
            $storage = Storage::disk($disk);

            if ($storage->put($path, $content) === false) {
                return 'a file could not be stored.';
            }

            $problem = $storage->get($path) === $content ? null : 'the stored file came back different.';
            $problem ??= $this->isLocal($disk) ? null : $this->linkProblem($storage->temporaryUrl($path, now()->addMinute()), $content);

            $storage->delete($path);

            return $problem ?? ($storage->exists($path) ? 'the file is still there after it was deleted.' : null);
        } catch (Throwable $exception) {
            return Str::limit(self::withoutQueries($exception->getMessage()), 400);
        }
    }

    private function linkProblem(string $link, string $content): ?string
    {
        $signed = Http::timeout(15)->get($link);

        if (! $signed->successful() || $signed->body() !== $content) {
            return "the file could not be opened through a short-lived link (HTTP {$signed->status()}). Platforms fetch the media of posts this way.";
        }

        return Http::timeout(15)->get(Str::before($link, '?'))->successful()
            ? 'anyone can open the file without a signed link. Make the bucket private before any file is kept there.'
            : null;
    }

    private function isLocal(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") === 'local';
    }

    /**
     * A signed link in an error message would open the file it names.
     */
    private static function withoutQueries(string $message): string
    {
        return (string) preg_replace('/\?[^\s"\'<>]+/', '', $message);
    }
}
