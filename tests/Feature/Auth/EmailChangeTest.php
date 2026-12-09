<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailChangeMail;
use App\Mail\MagicLinkMail;
use App\Http\Controllers\Settings\AccountController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * A new sign-in email takes effect only once its owner opens the link sent
 * to it. Until then the account keeps its old address, so nobody can claim
 * an address they don't hold and wait for its owner to sign in.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private function changeEmail(User $user, string $email)
    {
        return $this->actingAs($user)->patch('/account/account', [
            'name' => $user->name,
            'email' => $email,
            'handle' => '',
            'profile_public' => false,
        ]);
    }

    public function test_a_new_email_waits_for_its_owner_to_confirm_it(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org']);
        $verified = $user->email_verified_at;

        $this->changeEmail($user, 'new@example.org')->assertRedirect()->assertSessionHas('status', 'email-change-sent');

        $user->refresh();
        $this->assertSame('old@example.org', $user->email);
        $this->assertEquals($verified, $user->email_verified_at);
        $this->assertSame('new@example.org', $user->pending_email);
        Mail::assertSent(EmailChangeMail::class, fn (EmailChangeMail $mail) => $mail->hasTo('new@example.org'));
    }

    public function test_the_link_sent_to_the_new_address_changes_it(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org']);
        $this->changeEmail($user, 'new@example.org');

        $url = null;
        Mail::assertSent(EmailChangeMail::class, function (EmailChangeMail $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });

        // Only the account that asked can use it
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->assertSame('old@example.org', $user->fresh()->email);

        $this->actingAs($user)->get($url)->assertRedirect(route('account.account'))->assertSessionHas('status', 'email-changed');
        $user->refresh();
        $this->assertSame('new@example.org', $user->email);
        $this->assertNull($user->pending_email);
        $this->assertNotNull($user->email_verified_at);

        // It works once
        $this->get($url)->assertForbidden();
    }

    public function test_a_link_for_an_address_since_replaced_or_taken_changes_nothing(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org']);
        $this->changeEmail($user, 'first@example.org');
        $this->changeEmail($user, 'second@example.org');
        $urls = [];
        Mail::assertSent(EmailChangeMail::class, function (EmailChangeMail $mail) use (&$urls) {
            $urls[] = $mail->url;

            return true;
        });

        // The first request was replaced
        $this->actingAs($user)->get($urls[0])->assertForbidden();
        $this->assertSame('old@example.org', $user->fresh()->email);

        // Someone else signed up with the address in the meantime
        User::factory()->create(['email' => 'second@example.org']);
        $this->actingAs($user)->get($urls[1])->assertRedirect(route('account.account'))->assertSessionHasErrors('email');
        $this->assertSame('old@example.org', $user->fresh()->email);

        // A tampered link is refused
        $this->actingAs($user)->get(str_replace('second%40', 'third%40', $urls[1]))->assertForbidden();
    }

    public function test_saving_other_details_keeps_a_pending_email(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org', 'pending_email' => 'new@example.org']);

        // The form sends the pending email back with a new name
        $this->changeEmail($user, 'new@example.org')->assertSessionHas('status', 'profile-updated');
        Mail::assertNothingSent();
        $this->assertSame('new@example.org', $user->fresh()->pending_email);

        // Sending the current email cancels the change
        $this->changeEmail($user->fresh(), 'old@example.org')->assertSessionHas('status', 'profile-updated');
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_confirmation_emails_are_limited_each_hour(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org']);
        foreach (range(1, AccountController::CONFIRMATIONS_PER_HOUR) as $n) {
            $this->changeEmail($user->fresh(), "new{$n}@example.org")->assertSessionHas('status', 'email-change-sent');
        }

        $this->changeEmail($user->fresh(), 'one-more@example.org')->assertSessionHasErrors('email');
        $this->assertSame('new'.AccountController::CONFIRMATIONS_PER_HOUR.'@example.org', $user->fresh()->pending_email);
        $this->actingAs($user->fresh())->post('/verify-email/send')->assertSessionHasErrors('email');
        Mail::assertSentCount(AccountController::CONFIRMATIONS_PER_HOUR);
    }

    public function test_a_released_account_enters_another_email_when_its_own_is_taken(): void
    {
        Mail::fake();
        $user = User::factory()->unverified()->create(['email' => 'unconfirmed-1-abc@unconfirmed.invalid', 'pending_email' => 'taken@example.org']);
        User::factory()->create(['email' => 'taken@example.org']);

        // No link goes to an address someone else holds
        $this->actingAs($user)->post('/verify-email/send')->assertSessionHasErrors('email');
        Mail::assertNothingSent();

        $this->get('/verify-email')->assertInertia(fn (Assert $page) => $page->where('pendingEmail', 'taken@example.org')->where('placeholder', true));
        $this->patch('/verify-email/email', ['email' => 'taken@example.org'])->assertSessionHasErrors('email');
        $this->patch('/verify-email/email', ['email' => 'mine@example.org'])->assertSessionHas('status', 'verification-link-sent');
        $this->assertSame('mine@example.org', $user->fresh()->pending_email);

        $url = null;
        Mail::assertSent(EmailChangeMail::class, function (EmailChangeMail $mail) use (&$url) {
            $url = $mail->url;

            return $mail->hasTo('mine@example.org');
        });
        $this->get($url)->assertRedirect(route('account.account'));
        $this->assertSame('mine@example.org', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // A verified account changes its email in account settings
        $this->patch('/verify-email/email', ['email' => 'other@example.org'])->assertForbidden();
    }

    public function test_keeping_the_same_email_sends_nothing(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'old@example.org']);
        $this->changeEmail($user, 'old@example.org')->assertSessionHas('status', 'profile-updated');
        Mail::assertNothingSent();
        $this->assertNull($user->fresh()->pending_email);
    }

    public function test_an_address_someone_else_asked_for_still_signs_its_owner_up_with_a_link(): void
    {
        Mail::fake();
        $attacker = User::factory()->create(['email' => 'attacker@example.org']);
        $this->changeEmail($attacker, 'owner@example.org');
        app('auth')->forgetGuards();
        $this->post('/logout');

        $this->post('/auth/magic-link', ['email' => 'owner@example.org', 'name' => 'Owner'])->assertRedirect();

        $owner = User::where('email', 'owner@example.org')->sole();
        $this->assertNotSame($attacker->id, $owner->id);
        Mail::assertSent(MagicLinkMail::class, fn (MagicLinkMail $mail) => $mail->hasTo('owner@example.org') && $mail->isNewAccount);
    }

    public function test_an_address_someone_else_asked_for_does_not_sign_in_with_github(): void
    {
        Mail::fake();
        config([
            'services.github_login' => ['client_id' => 'Ov23.login', 'client_secret' => 'login-secret', 'redirect' => 'http://localhost/auth/github/login/callback'],
            'framework.github_login' => true,
        ]);
        $attacker = User::factory()->create(['email' => 'attacker@example.org']);
        $this->changeEmail($attacker, 'owner@example.org');
        $this->post('/logout');

        $github = (new SocialiteUser)->map(['id' => 7, 'nickname' => 'owner', 'name' => 'Owner', 'email' => 'owner@example.org']);
        $github->setToken('gho_login');
        $provider = Mockery::mock(GithubProvider::class);
        $provider->shouldReceive('user')->andReturn($github);
        Socialite::shouldReceive('driver')->with('github-login')->andReturn($provider);

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');
        $this->assertNotSame($attacker->id, auth()->id());
        $this->assertSame('attacker@example.org', $attacker->fresh()->email);
    }

    public function test_an_unverified_account_cant_approve_an_ai_app(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/oauth/authorize?client_id=1&response_type=code')->assertRedirect(route('verification.notice'));
        $this->actingAs($user)->post('/oauth/authorize', ['auth_token' => 'x', 'access' => 'full'])->assertRedirect(route('verification.notice'));
    }

    public function test_the_confirm_link_is_signed(): void
    {
        $user = User::factory()->create(['email' => 'old@example.org']);
        $user->forceFill(['pending_email' => 'new@example.org'])->save();

        $this->actingAs($user)->get(route('account.email.confirm', ['user' => $user->id, 'email' => 'new@example.org']))->assertForbidden();
        $this->actingAs($user)->get(URL::temporarySignedRoute('account.email.confirm', now()->addHour(), ['user' => $user->id, 'email' => 'new@example.org']))->assertRedirect();
        $this->assertSame('new@example.org', $user->fresh()->email);
    }
}
