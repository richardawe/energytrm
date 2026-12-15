<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Models\User;
use App\Support\EmailAddressChecker;
use App\Support\TurnstileVerifier;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Bot protection on the public register, forgot-password and trial forms:
 * Turnstile, one send per address per day, site-wide hourly cap,
 * address check and suppression.
 */
class FormAbuseProtectionTest extends TestCase
{
    use FakesMailDns, RefreshDatabase;

    private int $ip = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeMailDns();
        Notification::fake();

        // Turnstile configured with a dummy secret; Cloudflare's API is faked.
        config(['services.turnstile.secret_key' => 'dummy-test-secret']);
        Http::fake([
            TurnstileVerifier::VERIFY_URL => fn (HttpRequest $request) => Http::response([
                'success' => $request['response'] === 'good-token',
            ]),
        ]);
    }

    /** Each request from a different IP, like a rotating bot network (and clear of per-IP throttles). */
    private function fromNewIp(): static
    {
        $this->ip++;

        return $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.intdiv($this->ip, 250).'.'.($this->ip % 250 + 1)]);
    }

    private function requestReset(string $email, ?string $token = 'good-token')
    {
        $data = ['email' => $email];
        if ($token !== null) {
            $data[TurnstileVerifier::FIELD] = $token;
        }

        return $this->fromNewIp()->from('/forgot-password')->post('/forgot-password', $data);
    }

    private function register(string $email, ?string $token = 'good-token')
    {
        $data = [
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
        if ($token !== null) {
            $data[TurnstileVerifier::FIELD] = $token;
        }

        return $this->fromNewIp()->post('/register', $data);
    }

    // ── Forgot password ──────────────────────────────────────────────────────

    public function test_reset_normal_path_sends_exactly_one_email(): void
    {
        $user = User::factory()->create();

        $this->requestReset($user->email)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === TurnstileVerifier::VERIFY_URL);
    }

    public function test_reset_without_token_sends_nothing(): void
    {
        $user = User::factory()->create();

        $this->requestReset($user->email, null)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertNothingSent();
    }

    public function test_reset_with_bad_token_sends_nothing(): void
    {
        $user = User::factory()->create();

        $this->requestReset($user->email, 'forged-token')
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertNothingSent();
    }

    public function test_reset_repeat_within_a_day_sends_nothing_more(): void
    {
        $user = User::factory()->create();

        $this->requestReset($user->email);
        $this->travel(2)->minutes();
        $this->requestReset($user->email)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);
        $this->travel(23)->hours();
        $this->requestReset(strtoupper($user->email));

        Notification::assertSentToTimes($user, ResetPassword::class, 1);

        // After 24 hours the address may be emailed again.
        $this->travel(2)->hours();
        $this->requestReset($user->email);
        Notification::assertSentToTimes($user, ResetPassword::class, 2);
    }

    public function test_reset_31st_send_in_an_hour_is_blocked(): void
    {
        $users = User::factory()->count(31)->create();

        foreach ($users as $user) {
            $this->requestReset($user->email)
                ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);
        }

        Notification::assertSentTimes(ResetPassword::class, 30);
        Notification::assertNotSentTo($users->last(), ResetPassword::class);

        // The rolling hour frees up again.
        $this->travel(61)->minutes();
        $this->requestReset($users->last()->email);
        Notification::assertSentToTimes($users->last(), ResetPassword::class, 1);
    }

    public function test_reset_hourly_cap_is_configurable(): void
    {
        config(['services.form_guard.hourly_cap' => 2]);
        $users = User::factory()->count(3)->create();

        foreach ($users as $user) {
            $this->requestReset($user->email);
        }

        Notification::assertSentTimes(ResetPassword::class, 2);
    }

    public function test_reset_to_invalid_addresses_sends_nothing(): void
    {
        $disposable = User::factory()->create(['email' => 'someone@mailinator.com']);
        $noMx = User::factory()->create(['email' => 'someone@no-mx.example']);

        $this->requestReset($disposable->email)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);
        $this->requestReset($noMx->email)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertNothingSent();
    }

    public function test_reset_to_suppressed_address_sends_nothing(): void
    {
        $user = User::factory()->create(['email_suppressed_at' => now()]);

        $this->requestReset($user->email)
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertNothingSent();
    }

    public function test_reset_answer_is_the_same_for_unknown_addresses(): void
    {
        $this->requestReset('nobody@example.com')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', PasswordResetLinkController::NEUTRAL_STATUS);

        Notification::assertNothingSent();

        // An unknown address does not use up the hourly cap.
        $this->assertSame(0, app(\App\Support\FormSendGuard::class)->sendsInLastHour(PasswordResetLinkController::FORM));
    }

    // ── Register ─────────────────────────────────────────────────────────────

    public function test_register_normal_path_still_works(): void
    {
        $this->register('new.person@example.com')
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', ['email' => 'new.person@example.com']);
    }

    public function test_register_without_or_with_bad_token_stores_nothing(): void
    {
        $this->register('bot1@example.com', null)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);
        $this->register('bot2@example.com', 'forged-token')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_register_without_token_does_not_reveal_taken_addresses(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->register('taken@example.com', null)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);
    }

    public function test_register_rejects_invalid_addresses(): void
    {
        $this->register('bot@mailinator.com')->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);
        $this->register('bot@no-mx.example')->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_register_repeat_for_same_address_within_a_day_stores_nothing(): void
    {
        $this->register('again@example.com');
        $this->post('/logout');
        User::where('email', 'again@example.com')->delete();

        $this->register('again@example.com')->assertSessionHas('status', RegisteredUserController::NEUTRAL_STATUS);

        $this->assertSame(0, User::count());
    }

    public function test_register_31st_sign_up_in_an_hour_is_blocked(): void
    {
        for ($i = 1; $i <= 31; $i++) {
            $this->register("person{$i}@example.com");
            $this->post('/logout');
        }

        $this->assertSame(30, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'person31@example.com']);
    }

    // ── Trial sign-up ────────────────────────────────────────────────────────

    public function test_trial_without_or_with_bad_token_creates_nothing(): void
    {
        $this->fromNewIp()->post(route('trial.start'))->assertRedirect(route('register'));
        $this->fromNewIp()->post(route('trial.start'), [TurnstileVerifier::FIELD => 'forged-token'])
            ->assertRedirect(route('register'));

        $this->assertGuest();
        $this->assertSame(0, User::whereNotNull('trial_expires_at')->count());
    }

    public function test_trial_with_good_token_still_works(): void
    {
        $this->fromNewIp()->post(route('trial.start'), [TurnstileVerifier::FIELD => 'good-token'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
    }

    public function test_trial_31st_in_an_hour_is_blocked(): void
    {
        for ($i = 1; $i <= 31; $i++) {
            $this->fromNewIp()->post(route('trial.start'), [TurnstileVerifier::FIELD => 'good-token']);
            $this->post('/logout');
        }

        $this->assertSame(30, User::whereNotNull('trial_expires_at')->count());
    }

    // ── Turnstile not yet configured ─────────────────────────────────────────

    public function test_forms_still_work_before_turnstile_keys_are_added(): void
    {
        config(['services.turnstile.secret_key' => '']);
        $user = User::factory()->create();

        $this->requestReset($user->email, null);

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Http::assertNothingSent();
    }

    public function test_widget_renders_only_when_site_key_is_set(): void
    {
        $this->get('/register')->assertDontSee('cf-turnstile', false);

        config(['services.turnstile.site_key' => 'public-site-key']);

        $this->get('/register')->assertSee('cf-turnstile', false)->assertSee('public-site-key', false);
        $this->get('/forgot-password')->assertSee('cf-turnstile', false);
        $this->get('/login')->assertSee('cf-turnstile', false);
    }

    // ── Address checker ──────────────────────────────────────────────────────

    public function test_address_checker(): void
    {
        $checker = new EmailAddressChecker(fn (string $domain): bool => $domain !== 'dead.example');

        $this->assertTrue($checker->isDeliverable('ok@example.com'));
        $this->assertFalse($checker->isDeliverable('not-an-address'));
        $this->assertFalse($checker->isDeliverable('x@yopmail.com'));
        $this->assertFalse($checker->isDeliverable('x@sub.mailinator.com'));
        $this->assertFalse($checker->isDeliverable('x@dead.example'));
        $this->assertFalse($checker->isDeliverable(''));
    }
}
