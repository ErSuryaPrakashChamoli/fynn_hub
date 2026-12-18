<?php

use App\Enums\OperatingMode;
use App\Enums\Plan;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Filament\Pages\Auth\CompleteSignup;
use App\Filament\Pages\Auth\RequestSignup;
use App\Filament\Pages\GettingStarted;
use App\Models\Alert;
use App\Models\ApiClient;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Models\Signup;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ConfirmSignup;
use App\Services\Platform\OnboardingSteps;
use App\Services\Platform\OrganizationProvisioner;
use App\Services\Platform\SelfSignup;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    TenantContext::forget();
    Filament::setCurrentPanel('admin');
    config(['fynnhub.signup' => [
        ...config('fynnhub.signup'),
        'enabled' => true,
        'terms_url' => 'https://example.test/terms',
        'privacy_url' => 'https://example.test/privacy',
    ]]);
});

/**
 * Fills in the signup page and sends it.
 *
 * @param  array<string, mixed>  $details
 */
function signUpAs(array $details = []): Testable
{
    return Livewire::test(RequestSignup::class)
        ->fillForm(['name' => 'Meera Nair', 'email' => 'Meera@Example.com', 'organization_name' => 'Nair Media', 'operating_mode' => OperatingMode::Agency->value, 'timezone' => 'Asia/Dubai', 'terms' => true, ...$details])
        ->call('signUp');
}

/**
 * The emails answering signups, newest last.
 *
 * @return list<ConfirmSignup>
 */
function signupEmails(string $address = 'meera@example.com'): array
{
    return Notification::sent(new AnonymousNotifiable, ConfirmSignup::class, fn (ConfirmSignup $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $address)->values()->all();
}

/**
 * Opens the link of an email and chooses a password.
 */
function completeSignup(ConfirmSignup $mail): Testable
{
    return Livewire::test(CompleteSignup::class, ['token' => basename((string) $mail->confirmUrl)])
        ->fillForm(['password' => 'A-strong-passphrase-2026', 'passwordConfirmation' => 'A-strong-passphrase-2026'])
        ->call('complete');
}

it('makes nothing until the emailed link is used, then an owner with an organization on a trial', function () {
    signUpAs()->assertHasNoFormErrors()->assertSee('We sent you an email')->assertDontSee('Work email');

    expect(User::query()->where('email', 'meera@example.com')->exists())->toBeFalse()
        ->and(Organization::query()->where('name', 'Nair Media')->exists())->toBeFalse();

    completeSignup(signupEmails()[0])->assertHasNoFormErrors();

    $organization = Organization::query()->where('name', 'Nair Media')->sole();
    $meera = User::query()->where('email', 'meera@example.com')->sole();

    expect($organization)
        ->plan->toBe(Plan::Trial)
        ->operating_mode->toBe(OperatingMode::Agency)
        ->timezone->toBe('Asia/Dubai')
        ->subscription->status->toBe(SubscriptionStatus::Trialing)
        ->and($meera)
        ->email_verified_at->not->toBeNull()
        ->isPlatformAdmin()->toBeFalse()
        ->and($meera->membershipIn($organization)?->role)->toBe(UserRole::Owner)
        ->and(Auth::id())->toBe($meera->id)
        ->and(Signup::query()->sole())
        ->organization_id->toBe($organization->id)
        ->ip_address->toBe('127.0.0.1')
        ->completed_at->not->toBeNull()
        ->isPending()->toBeFalse()
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'organization.signed_up')->sole())
        ->organization_id->toBe($organization->id)
        ->properties->terms_url->toBe('https://example.test/terms')
        ->and(Alert::query()->withoutGlobalScopes()->where('key', 'signup.completed.'.$organization->id)->sole()->organization_id)->toBeNull();
});

it('answers on the page the same for an address with an account, and tells only that address', function () {
    User::factory()->create(['email' => 'meera@example.com']);

    signUpAs()->assertSee('We sent you an email');

    expect(signupEmails()[0])
        ->confirmUrl->toBeNull()
        ->toMail(new AnonymousNotifiable)->subject->toStartWith('You already have an account')
        ->and(Signup::query()->exists())->toBeFalse();
});

it('takes a link once, only in time, and only the latest one', function () {
    signUpAs();
    signUpAs(['organization_name' => 'Nair Media House']);
    [$first, $second] = signupEmails();

    completeSignup($first);
    expect(Organization::query()->where('name', 'like', 'Nair%')->exists())->toBeFalse();

    completeSignup($second);
    Auth::logout();
    completeSignup($second);
    expect(Organization::query()->where('name', 'like', 'Nair%')->count())->toBe(1);

    signUpAs(['email' => 'late@example.com', 'organization_name' => 'Late']);
    $this->travel(25)->hours();
    completeSignup(signupEmails('late@example.com')[0]);
    expect(Organization::query()->where('name', 'Late')->exists())->toBeFalse();
});

it('refuses a link that was used or ran out, also when its page was already open', function () {
    $signups = app(SelfSignup::class);
    signUpAs();
    $token = basename((string) signupEmails()[0]->confirmUrl);
    $open = $signups->findPending($token);
    completeSignup(signupEmails()[0]);

    expect($signups->findPending($token))->toBeNull()
        ->and(fn () => $signups->complete($open, 'Another-passphrase-2026'))->toThrow(ValidationException::class, 'no longer valid');
});

it('takes nothing more once signup is closed, also from pages and links that are still open', function () {
    $signups = app(SelfSignup::class);
    signUpAs();
    $token = basename((string) signupEmails()[0]->confirmUrl);
    $open = $signups->findPending($token);
    $page = Livewire::test(RequestSignup::class);
    config(['fynnhub.signup.enabled' => false]);

    $page->fillForm(['name' => 'Ravi', 'email' => 'ravi@example.com', 'organization_name' => 'Ravi', 'terms' => true])->call('signUp')->assertNotified('Signup is not open. Contact us to get started.');

    expect(signupEmails('ravi@example.com'))->toBe([])
        ->and($signups->findPending($token))->toBeNull()
        ->and(fn () => $signups->complete($open, 'A-strong-passphrase-2026'))->toThrow(ValidationException::class, 'not open');
});

it('emails a link that only the recipient can read, not whoever reads the queue', function () {
    signUpAs();

    expect(signupEmails()[0])->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and(signupEmails()[0]->toMail(new AnonymousNotifiable)->actionUrl)->toBe(signupEmails()[0]->confirmUrl)
        ->and(Signup::query()->sole()->token_hash)->not->toBe(basename((string) signupEmails()[0]->confirmUrl));
});

it('does not touch an account made for the address in the meantime', function () {
    signUpAs();
    $existing = User::factory()->create(['email' => 'meera@example.com']);
    $password = $existing->password;

    completeSignup(signupEmails()[0])->assertNotified('This email address has an account by now. Sign in instead.');

    expect($existing->fresh()->password)->toBe($password)
        ->and(Auth::check())->toBeFalse();
});

it('needs the terms accepted and a strong password, typed twice the same', function () {
    signUpAs(['terms' => false])->assertHasFormErrors(['terms']);
    expect(Signup::query()->exists())->toBeFalse();

    signUpAs();
    Livewire::test(CompleteSignup::class, ['token' => basename((string) signupEmails()[0]->confirmUrl)])
        ->fillForm(['password' => 'short', 'passwordConfirmation' => 'short'])
        ->call('complete')
        ->assertHasFormErrors(['password'])
        ->fillForm(['password' => 'A-strong-passphrase-2026', 'passwordConfirmation' => 'A-strong-passphrase-2027'])
        ->call('complete')
        ->assertHasFormErrors(['password']);
    expect(User::query()->where('email', 'meera@example.com')->exists())->toBeFalse();
});

it('sends one address at most three emails a day, and answers the same', function () {
    foreach (range(1, 4) as $ignored) {
        signUpAs()->assertSee('We sent you an email');
        $this->travel(2)->hours();
    }

    expect(signupEmails())->toHaveCount(3);

    $this->travel(17)->hours();
    signUpAs();

    expect(signupEmails())->toHaveCount(4);
});

it('takes five signups an hour from one visitor', function () {
    foreach (range(1, 6) as $number) {
        $page = signUpAs(['email' => "person{$number}@example.com"]);
        $this->travel(2)->minutes();
    }

    $page->assertDontSee('We sent you an email');
    expect(Signup::query()->count())->toBe(5);

    $this->travel(1)->hours();
    signUpAs(['email' => 'person7@example.com'])->assertSee('We sent you an email');
});

it('takes five passwords a minute from one visitor', function () {
    signUpAs();
    $page = Livewire::test(CompleteSignup::class, ['token' => basename((string) signupEmails()[0]->confirmUrl)]);

    foreach (range(1, 5) as $ignored) {
        $page->fillForm(['password' => 'short', 'passwordConfirmation' => 'short'])->call('complete');
    }

    $page->fillForm(['password' => 'A-strong-passphrase-2026', 'passwordConfirmation' => 'A-strong-passphrase-2026'])->call('complete');

    expect(User::query()->where('email', 'meera@example.com')->exists())->toBeFalse();
});

it('stops at the platform\'s daily limit and tells the platform', function () {
    config(['fynnhub.signup.max_per_day' => 1]);
    signUpAs();

    signUpAs(['email' => 'next@example.com'])->assertNotified('We cannot take new signups right now. Please try again tomorrow.');

    expect(signupEmails('next@example.com'))->toBe([])
        ->and(Alert::query()->withoutGlobalScopes()->where('key', 'signup.daily_limit')->exists())->toBeTrue();

    $this->travel(25)->hours();
    signUpAs(['email' => 'next@example.com']);

    expect(signupEmails('next@example.com'))->toHaveCount(1);
});

it('is closed unless switched on with the terms and the privacy notice published', function (array $settings) {
    config($settings);

    $this->get(route('filament.admin.signup.show'))->assertNotFound();
    $this->get(route('filament.admin.auth.login'))->assertOk()->assertDontSee('New here?');
})->with([
    'switched off' => [['fynnhub.signup.enabled' => false]],
    'no terms' => [['fynnhub.signup.terms_url' => null]],
    'no privacy notice' => [['fynnhub.signup.privacy_url' => '']],
]);

it('is offered on the sign-in page while open', function () {
    $this->get(route('filament.admin.auth.login'))->assertSee('New here?');
    $this->get(route('filament.admin.signup.show'))->assertOk()->assertSee('30-day trial');
});

it('lands the new owner on the first steps, which go once they are hidden', function () {
    signUpAs();
    completeSignup(signupEmails()[0])->assertRedirect(GettingStarted::getUrl(tenant: Organization::query()->where('name', 'Nair Media')->sole()));

    $organization = Organization::query()->where('name', 'Nair Media')->sole();
    $this->get(GettingStarted::getUrl(tenant: $organization))->assertOk()->assertSeeInOrder(['Protect your account', 'Add your first client', 'Invite your team', 'Choose a plan']);

    TenantContext::set($organization);
    Filament::setTenant($organization, isQuiet: true);
    expect(GettingStarted::shouldRegisterNavigation())->toBeTrue();

    $organization->update(['settings' => ['holidays' => ['2027-01-26']]]);
    Livewire::test(GettingStarted::class)->callAction('hide');

    expect(GettingStarted::shouldRegisterNavigation())->toBeFalse()
        ->and($organization->fresh()->settings['holidays'])->toBe(['2027-01-26']);
});

it('counts a first step as done once it exists, wherever it was done', function () {
    signUpAs();
    completeSignup(signupEmails()[0]);
    $organization = Organization::query()->where('name', 'Nair Media')->sole();
    $meera = Auth::user();
    TenantContext::set($organization);
    Filament::setTenant($organization, isQuiet: true);
    $done = fn (): array => collect(app(OnboardingSteps::class)->for($organization->fresh(), $meera->fresh()))->where('done', true)->pluck('title')->all();

    expect($done())->toBe([]);

    $organization->update(['settings' => ['alert_email' => 'ops@example.test'], 'plan' => Plan::Business]);
    $meera->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    $organization->defaultWorkspace->update(['name' => 'First client']);
    User::factory()->role(UserRole::Admin, $organization)->create();
    Lead::factory()->create();

    expect($done())->toBe(['Say where alerts go', 'Protect your account', 'Add your first client', 'Invite your team', 'Connect where leads come from', 'Choose a plan']);

    $organization->update(['operating_mode' => OperatingMode::Business]);

    expect($done())->not->toContain('Add your first client')
        ->and(GettingStarted::shouldRegisterNavigation())->toBeFalse();
});

it('counts any lead source and a second client as that step done', function (Closure $make, string $step) {
    $this->organization->update(['operating_mode' => OperatingMode::Agency]);
    $owner = User::factory()->role(UserRole::Owner, $this->organization)->create();
    $steps = fn (): array => TenantContext::run($this->organization, fn (): array => collect(app(OnboardingSteps::class)->for($this->organization, $owner))->where('done', true)->pluck('title')->all());

    expect($steps())->not->toContain($step);

    TenantContext::run($this->organization, $make);

    expect($steps())->toContain($step);
})->with([
    'an API key' => [fn () => ApiClient::factory()->create(), 'Connect where leads come from'],
    'a Meta connection' => [fn () => MetaConnection::factory()->create(), 'Connect where leads come from'],
    'a second client' => [fn () => Workspace::factory()->create(), 'Add your first client'],
]);

it('forgets signups nobody confirmed a week after their link ran out, and keeps the others', function () {
    signUpAs(['email' => 'forgotten@example.com']);
    signUpAs();
    completeSignup(signupEmails()[0]);
    Auth::logout();
    $this->travel(1)->days();
    signUpAs(['email' => 'recent@example.com']);
    $this->travel(7)->days();
    $this->travel(1)->hours();

    $this->artisan('fynnhub:prune')->expectsOutputToContain('1 unconfirmed signup(s)')->assertSuccessful();

    expect(Signup::query()->orderBy('id')->pluck('email')->all())->toBe(['meera@example.com', 'recent@example.com']);
});

it('gives no organization the address of the signup page', function () {
    $organization = app(OrganizationProvisioner::class)->provision(['name' => 'Signup', 'operating_mode' => OperatingMode::Business]);

    expect($organization->slug)->not->toBe('signup');
});
