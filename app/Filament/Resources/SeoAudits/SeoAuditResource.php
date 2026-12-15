<?php

namespace App\Filament\Resources\SeoAudits;

use App\Enums\Feature;
use App\Filament\Resources\SeoAudits\Pages\ViewSeoAudit;
use App\Filament\Resources\SeoAudits\RelationManagers\PagesRelationManager;
use App\Models\SeoAudit;
use App\Services\Platform\Entitlements;
use App\Services\Seo\SiteAuditor;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

/**
 * One site audit: its score, the issues found and the pages checked.
 * Opened from its SEO project.
 */
class SeoAuditResource extends Resource
{
    protected static ?string $model = SeoAudit::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'site audit';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::Seo) && parent::canAccess();
    }

    /**
     * Audits of projects the member can see.
     *
     * @return Builder<SeoAudit>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('project');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('project.domain')->label('Site'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('score')->suffix(' / 100')->placeholder('—'),
                        TextEntry::make('pages_checked')->label('Pages checked'),
                        TextEntry::make('issues_count')->label('Issues'),
                        TextEntry::make('finished_at')->label('Finished')->dateTime('d M Y, H:i')->placeholder('—'),
                        TextEntry::make('error')->color('danger')->columnSpanFull()->visible(fn (SeoAudit $record): bool => filled($record->error)),
                    ])
                    ->columns(3),
                Section::make('Issues found')
                    ->description('Errors first, then warnings, then notices.')
                    ->visible(fn (SeoAudit $record): bool => filled($record->summary))
                    ->schema([
                        TextEntry::make('summary')
                            ->hiddenLabel()
                            ->listWithLineBreaks()
                            ->state(fn (SeoAudit $record): array => collect((array) $record->summary)
                                ->sortBy(fn (int $pages, string $code): string => sprintf('%d-%09d', array_search(SiteAuditor::Issues[$code][0] ?? 'notice', ['error', 'warning', 'notice'], true), 999_999_999 - $pages))
                                ->map(fn (int $pages, string $code): string => ucfirst(SiteAuditor::Issues[$code][0] ?? 'notice').': '.self::issueLabel($code)." — {$pages} ".str('page')->plural($pages))
                                ->values()
                                ->all()),
                    ]),
            ]);
    }

    public static function issueLabel(string $code): string
    {
        return str($code)->replace('_', ' ')->ucfirst()->toString();
    }

    public static function getRelations(): array
    {
        return [
            'pages' => PagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'view' => ViewSeoAudit::route('/{record}'),
        ];
    }
}
