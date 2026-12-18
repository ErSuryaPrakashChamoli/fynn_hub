<?php

namespace App\Filament\Pages\Auth;

use App\Enums\OperatingMode;
use App\Services\Platform\SelfSignup;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Where a new business signs itself up. Nothing is made here: the emailed
 * link does that (CompleteSignup). The answer is the same for an address
 * that already has an account.
 */
class RequestSignup extends SimplePage
{
    use WithRateLimiting;

    #[Locked]
    public bool $isSent = false;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    #[Unexposed]
    public function mount(): void
    {
        abort_unless(app(SelfSignup::class)->isOpen(), 404);

        $this->form->fill();
    }

    public function signUp(): void
    {
        try {
            $this->rateLimit(5, 3600);
        } catch (TooManyRequestsException $exception) {
            Notification::make()->title('Too many attempts. Try again in '.$exception->minutesUntilAvailable.' minutes.')->danger()->send();

            return;
        }

        $data = $this->form->getState();

        try {
            app(SelfSignup::class)->request($data, request()->ip());
        } catch (ValidationException $exception) {
            Notification::make()->title(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        $this->isSent = true;
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->label('Your name')->required()->maxLength(255)->autofocus(),
                TextInput::make('email')->label('Work email')->email()->required()->maxLength(255)->autocomplete('email'),
                TextInput::make('organization_name')->label('Organization')->required()->maxLength(120),
                Radio::make('operating_mode')->label('How will you use it?')->options(OperatingMode::class)->default(OperatingMode::Business)->required(),
                Select::make('timezone')
                    ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->searchable()
                    ->default('Asia/Kolkata')
                    ->required(),
                Checkbox::make('terms')
                    ->label(fn (): HtmlString => new HtmlString('I accept the <a class="underline" target="_blank" rel="noopener" href="'.e(config('fynnhub.signup.terms_url')).'">terms</a> and have read the <a class="underline" target="_blank" rel="noopener" href="'.e(config('fynnhub.signup.privacy_url')).'">privacy notice</a>.'))
                    ->accepted()
                    ->dehydrated(false),
            ])
            ->statePath('data');
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('We sent you an email. Open the link in it within '.config('fynnhub.signup.expire_after_hours').' hours to choose a password and start.')
                ->visible(fn (): bool => $this->isSent),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('signUp')
                ->hidden(fn (): bool => $this->isSent)
                ->footer([
                    Actions::make([Action::make('signUp')->label('Sign up')->submit('signUp')])->fullWidth(),
                ]),
        ]);
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return 'Sign up';
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return $this->isSent ? 'Check your email' : 'Start your '.config('fynnhub.subscriptions.trial_days').'-day trial';
    }
}
