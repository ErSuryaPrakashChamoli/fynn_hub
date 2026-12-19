<?php

namespace Database\Seeders\Demo;

use App\Enums\AssetScanStatus;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One module of the demo organization. DemoSeeder runs these in order,
 * inside the demo organization, with nothing leaving the server.
 *
 * Records with rules of their own are made by the services the panel uses,
 * at the time they would have happened, so statuses, histories and totals
 * agree with each other.
 */
abstract class DemoModuleSeeder extends Seeder
{
    /**
     * Reserved for examples (RFC 2606): no message can reach anybody.
     */
    public const string EmailDomain = 'demo.fynnhub.test';

    public const string LendingClient = 'sunrise-home-loans';

    public const string RetailClient = 'greenleaf-organics';

    public const string NewClient = 'urbannest-interiors';

    /**
     * What the module shows and where to find it in the panel, for the list
     * printed after seeding.
     *
     * @return array<string, string> menu path => what is there
     */
    abstract public function guide(): array;

    abstract public function run(): void;

    protected function member(string $key): User
    {
        return User::query()->where('email', self::email($key))->firstOrFail();
    }

    public static function email(string $key): string
    {
        return $key.'@'.self::EmailDomain;
    }

    protected function client(string $slug): Workspace
    {
        return Workspace::query()->where('slug', $slug)->firstOrFail();
    }

    /**
     * Do the work as if it were that moment, then return to the present.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    protected function at(CarbonInterface $moment, Closure $work): mixed
    {
        $previous = Carbon::getTestNow();
        Carbon::setTestNow($moment);

        try {
            return $work();
        } finally {
            Carbon::setTestNow($previous);
        }
    }

    /**
     * A time of day, in the organization's timezone, some days ago (or
     * ahead, when negative).
     */
    protected function daysAgo(int $days, string $time = '11:00'): CarbonImmutable
    {
        return CarbonImmutable::now(TenantContext::timezone())
            ->subDays($days)
            ->setTimeFromTimeString($time)
            ->setTimezone((string) config('app.timezone'));
    }

    /**
     * Date of a day some days ago (or ahead, when negative).
     */
    protected function date(int $daysAgo): string
    {
        return CarbonImmutable::now(TenantContext::timezone())->subDays($daysAgo)->toDateString();
    }

    /**
     * Files made here need no malware scan; say so where a scan would.
     */
    protected function markAsSampleFile(Model $file, string $prefix = 'scan'): void
    {
        $file->forceFill([
            $prefix.'_status' => AssetScanStatus::Clean,
            $prefix.'_detail' => 'Sample file made by the demo seeder',
            $prefix.'ned_at' => now(),
        ])->save();
    }

    /**
     * A plain banner of two colours, stored on the disk.
     *
     * @param  array{int, int, int}  $top
     * @param  array{int, int, int}  $bottom
     */
    protected function storeImage(string $disk, string $path, array $top, array $bottom, int $width = 1080, int $height = 1080): void
    {
        $rows = '';

        for ($y = 0; $y < $height; $y++) {
            $rows .= "\0".str_repeat(pack('C3', ...($y < intdiv($height * 2, 3) ? $top : $bottom)), $width);
        }

        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        Storage::disk($disk)->put($path, "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($rows, 9))
            .$chunk('IEND', ''));
    }

    /**
     * A one-page PDF with a few lines of text, stored on the disk.
     *
     * @param  list<string>  $lines
     * @return array{size: int, sha256: string}
     */
    protected function storePdf(string $disk, string $path, array $lines): array
    {
        $text = 'BT /F1 14 Tf 60 760 Td 22 TL';

        foreach ($lines as $line) {
            $text .= ' ('.addcslashes($line, '\\()').") Tj T*\n";
        }

        $text .= ' ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text).' >>'."\nstream\n".$text."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $start = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n"
            .implode('', array_map(fn (int $offset): string => sprintf("%010d 00000 n \n", $offset), $offsets))
            .'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$start}\n%%EOF\n";

        Storage::disk($disk)->put($path, $pdf);

        return ['size' => strlen($pdf), 'sha256' => hash('sha256', $pdf)];
    }
}
