<?php

namespace App\Filament\Resources\ContentItems\Pages;

use App\Enums\ContentFormat;
use App\Enums\ContentPlatform;
use App\Filament\Pages\ContentCalendar;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Filament\Support\DomainRules;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiAssistant;
use App\Services\Content\ContentIdeas;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ListContentItems extends ListRecords
{
    protected static string $resource = ContentItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('calendar')
                ->label('Calendar')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->url(fn (): string => ContentCalendar::getUrl())
                ->visible(fn (): bool => ContentCalendar::canAccess()),
            $this->suggestIdeasAction(),
            CreateAction::make(),
        ];
    }

    /**
     * Ideas from the AI, opened in a list to change, drop or keep. Nothing
     * is saved until the member keeps them.
     */
    protected function suggestIdeasAction(): Action
    {
        return Action::make('suggestIdeas')
            ->label('Suggest ideas')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->authorize(fn (): bool => ContentItemResource::canCreate())
            ->visible(fn (): bool => app(AiAssistant::class)->isAvailableFor(ContentIdeas::Purpose))
            ->modalDescription('The AI is sent the client\'s name, the brand\'s description, voice and rules, and the titles of its recent content, with anything you add here. Nothing about leads or contacts is sent. You choose which ideas to keep.')
            ->fillForm(fn (): array => [
                'workspace_id' => count(ClientRequestResource::workspaceOptions()) === 1 ? array_key_first(ClientRequestResource::workspaceOptions()) : null,
                'count' => 5,
            ])
            ->schema([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (callable $set): mixed => $set('brand_id', null)),
                Select::make('brand_id')
                    ->label('Brand')
                    ->options(fn (Get $get): array => Brand::query()->where('workspace_id', (int) $get('workspace_id'))->orderBy('name')->pluck('name', 'id')->all())
                    ->visible(fn (Get $get): bool => Brand::query()->where('workspace_id', (int) $get('workspace_id'))->exists()),
                Select::make('platforms')->options(ContentPlatform::class)->multiple(),
                TextInput::make('count')->label('How many')->numeric()->integer()->minValue(1)->maxValue(ContentIdeas::Most)->required(),
                Textarea::make('guidance')
                    ->label('What should they be about?')
                    ->placeholder('Optional: first-time home buyers; the festive season')
                    ->rows(3)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Suggest')
            ->action(function (array $data): void {
                [$workspace, $brand] = $this->clientAndBrand($data['workspace_id'] ?? null, $data['brand_id'] ?? null);
                $platforms = array_map(fn (mixed $platform): string => $platform instanceof ContentPlatform ? $platform->value : (string) $platform, (array) ($data['platforms'] ?? []));
                $ideas = DomainRules::attempt(fn (): array => app(ContentIdeas::class)->suggest($workspace, $brand, $platforms, (int) $data['count'], $this->user(), $data['guidance'] ?? null), 'No ideas');

                $this->replaceMountedAction('keepIdeas', ['workspace' => $workspace->getKey(), 'brand' => $brand?->getKey(), 'ideas' => $ideas]);
            });
    }

    /**
     * Reached only from the suggestions, so it has no button of its own.
     */
    public function keepIdeasAction(): Action
    {
        return Action::make('keepIdeas')
            ->authorize(fn (): bool => ContentItemResource::canCreate())
            ->modalHeading('Suggested ideas')
            ->modalDescription('Suggested by AI. Change what you like, remove the rest, and keep what is worth making: those are saved as ideas, to be briefed like any other.')
            ->modalWidth('4xl')
            ->fillForm(fn (array $arguments): array => ['ideas' => $arguments['ideas'] ?? []])
            ->schema([
                Repeater::make('ideas')
                    ->hiddenLabel()
                    ->schema([
                        TextInput::make('title')->required()->maxLength(200)->columnSpan(2),
                        Select::make('format')->options(ContentFormat::class)->required(),
                        Textarea::make('objective')->label('What it says and why')->rows(2)->maxLength(255)->columnSpan(2),
                        Select::make('platforms')->options(ContentPlatform::class)->multiple(),
                    ])
                    ->columns(3)
                    ->addable(false)
                    ->reorderable(false),
            ])
            ->modalSubmitActionLabel('Keep these ideas')
            ->action(function (array $data, array $arguments): void {
                [$workspace, $brand] = $this->clientAndBrand($arguments['workspace'] ?? null, $arguments['brand'] ?? null);
                /** @var Collection<int, ContentItem> $kept */
                $kept = DomainRules::attempt(fn (): Collection => app(ContentIdeas::class)->keep($workspace, $brand, array_values((array) ($data['ideas'] ?? [])), $this->user()));

                Notification::make()->title($kept->count() === 1 ? 'One idea kept' : "{$kept->count()} ideas kept")->success()->send();
            });
    }

    /**
     * The client, which must be one the member works with, and its brand.
     *
     * @return array{0: Workspace, 1: ?Brand}
     */
    private function clientAndBrand(mixed $workspaceId, mixed $brandId): array
    {
        return DomainRules::attempt(fn (): array => [
            array_key_exists((int) $workspaceId, ClientRequestResource::workspaceOptions())
                ? Workspace::query()->findOrFail((int) $workspaceId)
                : throw ValidationException::withMessages(['workspace_id' => 'Choose one of your clients.']),
            filled($brandId)
                ? Brand::query()->where('workspace_id', (int) $workspaceId)->find((int) $brandId) ?? throw ValidationException::withMessages(['brand_id' => 'Choose a brand of this client.'])
                : null,
        ]);
    }

    private function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }
}
