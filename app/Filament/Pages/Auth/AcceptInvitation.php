<?php

namespace App\Filament\Pages\Auth;

use App\Models\Invitation;
use App\Models\User;
use App\Services\Platform\MembershipManager;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Where an emailed invitation link lands. A person without an account
 * chooses a name and password here; a person with an account signs in
 * through the normal login (so two-factor authentication still applies)
 * and comes back to accept. The invitation is only ever accepted for the
 * email address it was sent to.
 */
class AcceptInvitation extends SimplePage
{
    use WithRateLimiting;

    #[Locked]
    public string $token = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    private Invitation|false|null $resolvedInvitation = null;

    #[Unexposed]
    public function mount(string $token): void
    {
        $this->token = $token;

        $this->form->fill();
    }

    #[Unexposed]
    public function invitation(): ?Invitation
    {
        if ($this->resolvedInvitation === null) {
            $this->resolvedInvitation = app(MembershipManager::class)->findPending($this->token) ?? false;
        }

        return $this->resolvedInvitation ?: null;
    }

    /**
     * What the visitor can do with the invitation: it is invalid, they must
     * create an account, sign in, switch accounts, or simply accept.
     */
    #[Unexposed]
    public function stage(): string
    {
        $invitation = $this->invitation();

        if ($invitation === null) {
            return 'invalid';
        }

        $user = Filament::auth()->user();

        if ($user instanceof User) {
            return Str::lower($user->email) === Str::lower($invitation->email) ? 'accept' : 'wrong-account';
        }

        return User::query()->where('email', $invitation->email)->exists() ? 'sign-in' : 'register';
    }

    public function accept(): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $exception) {
            Notification::make()->title('Too many attempts. Try again in '.$exception->secondsUntilAvailable.' seconds.')->danger()->send();

            return;
        }

        $invitation = $this->invitation();
        $stage = $this->stage();

        if ($invitation === null || ! in_array($stage, ['accept', 'register'], true)) {
            return;
        }

        $manager = app(MembershipManager::class);

        try {
            if ($stage === 'register') {
                $data = $this->form->getState();

                $user = DB::transaction(function () use ($invitation, $data, $manager): User {
                    $user = User::query()->create([
                        'name' => $data['name'],
                        'email' => Str::lower($invitation->email),
                        'password' => $data['password'],
                        'is_active' => true,
                    ]);
                    $user->forceFill(['email_verified_at' => now()])->save();

                    $manager->accept($invitation, $user);

                    return $user;
                });

                Filament::auth()->login($user);
                session()->regenerate();
            } else {
                /** @var User $user */
                $user = Filament::auth()->user();
                $manager->accept($invitation, $user);
            }
        } catch (ValidationException $exception) {
            if (array_key_exists('data.name', $exception->errors()) || array_key_exists('data.password', $exception->errors())) {
                throw $exception;
            }

            Notification::make()->title(collect($exception->errors())->flatten()->first() ?? 'The invitation could not be accepted.')->danger()->send();

            return;
        }

        Notification::make()->title('Welcome to '.$invitation->organization->name)->success()->send();

        $this->redirect(Filament::getUrl($invitation->organization));
    }

    public function signIn(): void
    {
        session()->put('url.intended', route('filament.admin.invitations.show', ['token' => $this->token]));

        $this->redirect(Filament::getLoginUrl());
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Your name')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->required()
                    ->rule(Password::defaults())
                    ->same('passwordConfirmation'),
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
        $invitation = $this->invitation();

        return $schema->components(match ($this->stage()) {
            'invalid' => [
                Text::make('This invitation has expired, was revoked or was already used. Ask the person who invited you to send a new one.'),
            ],
            'register' => [
                Text::make('Create your account for '.$invitation?->email.' to join.'),
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('accept')
                    ->footer([
                        Actions::make([Action::make('accept')->label('Create account and join')->submit('accept')])->fullWidth(),
                    ]),
            ],
            'sign-in' => [
                Text::make('You already have an account for '.$invitation?->email.'. Sign in, then accept the invitation.'),
                Actions::make([Action::make('signIn')->label('Sign in to accept')->action('signIn')])->fullWidth(),
            ],
            'wrong-account' => [
                Text::make('You are signed in as '.Filament::auth()->user()?->email.', but this invitation is for '.$invitation?->email.'. Sign out, then open the link again.'),
            ],
            default => [
                Actions::make([Action::make('accept')->label('Accept invitation')->action('accept')])->fullWidth(),
            ],
        });
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return 'Accept invitation';
    }

    #[Unexposed]
    public function getHeading(): string|Htmlable|null
    {
        $invitation = $this->invitation();

        return $invitation === null ? 'Invitation not valid' : 'Join '.$invitation->organization->name;
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        $invitation = $this->invitation();

        if ($invitation === null) {
            return null;
        }

        return ($invitation->inviter?->name ?? 'An administrator').' invited you as '.$invitation->role->getLabel().'.';
    }
}
