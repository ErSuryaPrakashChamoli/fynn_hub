<?php

namespace App\Filament\Resources\InboundMessages\Pages;

use App\Filament\Resources\InboundMessages\InboundMessageResource;
use App\Filament\Resources\InboundMessages\Tables\InboundMessagesTable;
use App\Models\InboundMessage;
use App\Services\Audit\AuditLogger;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * @property InboundMessage $record
 */
class ViewInboundMessage extends ViewRecord
{
    protected static string $resource = InboundMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            InboundMessagesTable::replayAction(),
            Action::make('viewBody')
                ->label('View body')
                ->icon(Heroicon::OutlinedCodeBracket)
                ->color('gray')
                ->visible(fn (): bool => $this->record->body_pruned_at === null && Gate::allows('viewBody', $this->record))
                ->modalHeading('Request body')
                ->modalDescription('The body may contain customer personal data. Viewing it is recorded in the audit log.')
                ->mountUsing(function (): void {
                    abort_unless(Gate::allows('viewBody', $this->record), 403);

                    app(AuditLogger::class)->log('inbound.body_viewed', "Body of inbound message {$this->record->uuid} viewed", $this->record);
                })
                ->schema([
                    TextEntry::make('body')
                        ->hiddenLabel()
                        ->state(fn (): HtmlString => new HtmlString('<pre class="text-xs whitespace-pre-wrap break-all">'.e($this->prettyBody()).'</pre>')),
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->modalWidth('4xl'),
        ];
    }

    private function prettyBody(): string
    {
        $body = (string) $this->record->body;
        $decoded = json_decode($body, true);

        return is_array($decoded) ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $body;
    }
}
