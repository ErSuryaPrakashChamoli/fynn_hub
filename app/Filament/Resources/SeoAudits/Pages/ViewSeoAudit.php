<?php

namespace App\Filament\Resources\SeoAudits\Pages;

use App\Enums\SeoAuditStatus;
use App\Filament\Resources\SeoAudits\SeoAuditResource;
use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Models\SeoAudit;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property SeoAudit $record
 */
class ViewSeoAudit extends ViewRecord
{
    protected static string $resource = SeoAuditResource::class;

    public function getPollingInterval(): ?string
    {
        return in_array($this->record->status, [SeoAuditStatus::Queued, SeoAuditStatus::Running], true) ? '5s' : null;
    }

    /**
     * The audit sits under its project: SEO › project › audit.
     *
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            SeoProjectResource::getUrl('index') => SeoProjectResource::getNavigationLabel(),
            SeoProjectResource::getUrl('view', ['record' => $this->record->seo_project_id]) => $this->record->project->name,
            'Site audit of '.$this->record->created_at?->format('d M Y'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('project')
                ->label('Back to the project')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->url(fn (): string => SeoProjectResource::getUrl('view', ['record' => $this->record->seo_project_id])),
        ];
    }
}
