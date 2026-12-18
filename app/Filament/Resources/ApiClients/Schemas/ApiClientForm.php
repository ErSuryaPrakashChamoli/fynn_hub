<?php

namespace App\Filament\Resources\ApiClients\Schemas;

use App\Enums\ApiClientKind;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\ApiClient;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class ApiClientForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components(self::fields(includeKind: false))
            ->columns(2);
    }

    /**
     * @return list<Field>
     */
    public static function fields(bool $includeKind): array
    {
        return array_values(array_filter([
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->helperText('For example "FynnEdge website (production)".'),
            $includeKind
                ? Select::make('kind')
                    ->options(ApiClientKind::class)
                    ->required()
                    ->live()
                    ->helperText('Website: sends website leads. LMS: sends LMS events. Partner: sends leads in FynnHub\'s format. Google Ads: lead form webhook.')
                : null,
            $includeKind
                ? Select::make('workspace_id')
                    ->label('LMS of')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->placeholder('The organization')
                    ->visible(fn (Get $get): bool => self::kind($get, null) === ApiClientKind::Lms)
                    ->helperText('Choose a client when this is the client\'s own LMS: the key can then only report on and claim that client\'s leads. It cannot be changed later.')
                : null,
            Select::make('lead_source_id')
                ->label('Lead source')
                ->relationship('source', 'name')
                ->preload()
                ->helperText('The source its leads are recorded under. Required for partners and Google Ads.')
                ->required(fn (Get $get, ?ApiClient $record): bool => self::kind($get, $record)?->needsSource() === true),
            Toggle::make('require_signature')
                ->label('Require HMAC request signatures')
                ->default(true)
                ->visible(fn (Get $get, ?ApiClient $record): bool => self::kind($get, $record)?->signsRequests() !== false)
                ->helperText('Turn off only for a client that cannot sign requests; the API key alone then authenticates it.'),
            TagsInput::make('allowed_ips')
                ->label('Allowed IP addresses')
                ->placeholder('203.0.113.10 or 203.0.113.0/24')
                ->helperText('Leave empty to allow any address.')
                ->nestedRecursiveRules([fn (): Closure => self::ipOrCidrRule()])
                ->columnSpanFull(),
        ]));
    }

    private static function kind(Get $get, ?ApiClient $record): ?ApiClientKind
    {
        $kind = $get('kind') ?? $record?->kind;

        return $kind instanceof ApiClientKind ? $kind : ApiClientKind::tryFrom((string) $kind);
    }

    public static function ipOrCidrRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = (string) $value;
            [$address, $prefix] = array_pad(explode('/', $value, 2), 2, null);
            $isIpv6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

            $valid = filter_var($address, FILTER_VALIDATE_IP) !== false
                && ($prefix === null || (ctype_digit($prefix) && (int) $prefix <= ($isIpv6 ? 128 : 32)));

            if (! $valid) {
                $fail("\"{$value}\" is not an IP address or CIDR range.");
            }
        };
    }
}
