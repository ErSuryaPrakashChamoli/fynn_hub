<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Pages\GettingStarted;
use App\Models\Organization;
use App\Models\Signup;
use App\Models\User;
use App\Services\Platform\SelfSignup;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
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
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Where the emailed signup link lands: the address is confirmed, the person
 * chooses a password, and the account and organization are made.
 */
class CompleteSignup extends SimplePage
{
    use WithRateLimiting;

    #[Locked]
    public string $token = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    private Signup|false|null $resolvedSignup = null;

    #[Unexposed]
    public function mount(string $token): void
    {
        $this->token = $token;

        $this->form->fill();
    }

    #[Unexposed]
    public function signup(): ?Signup
    {
        $this->resolvedSignup ??= app(SelfSignup::class)->findPending($this->token) ?? false;

        return $this->resolvedSignup ?: null;
    }

    public function complete(): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            Notification::make()->title('Too many attempts. Try again in '.$exception->secondsUntilAvailable.' seconds.')->danger()->send();

            return;
        }

        $signup = $this->signup();

        if ($signup === null) {
            return;
        }

        $data = $this->form->getState();

        try {
            $user = app(SelfSignup::class)->complete($signup, $data['password']);
        } catch (ValidationException $exception) {
            Notification::make()->title(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }

        Filament::auth()->login($user);
        session()->regenerate();

        $this->redirect(GettingStarted::getUrl(tenant: $this->organizationOf($user)));
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->required()
                    ->rule(Password::defaults())
                    ->same('passwordConfirmation')
                    ->autofocus(),
                TextInput::make('passwordConfirmation')
                    ->label('Confirm password')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->required()
                    ->dehydrated(false),
            ])
            ->statePath('data');
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        $signup = $this->signup();

        return $schema->components($signup === null ? [
            Text::make('This link has expired or was already used. Sign in, or sign up again.'),
            Actions::make([Action::make('signIn')->label('Sign in')->url(Filament::getLoginUrl())])->fullWidth(),
        ] : [
            Text::make("Choose a password for {$signup->email}."),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('complete')
                ->footer([
                    Actions::make([Action::make('complete')->label('Create account')->submit('complete')])->fullWidth(),
                ]),
        ]);
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return 'Finish signing up';
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        return $this->signup() === null ? 'Link not valid' : 'Set up '.$this->signup()->organization_name;
    }

    private function organizationOf(User $user): Organization
    {
        return $user->organizations()->sole();
    }
}
