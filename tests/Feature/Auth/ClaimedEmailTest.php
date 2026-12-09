<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailChangeMail;
use App\Mail\MagicLinkMail;
use App\Models\LoginToken;
use App\Models\Project;
use App\Models\User;
use App\Support\EmailClaims;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Spatie\LaravelPasskeys\Database\Factories\PasskeyFactory;
use Tests\TestCase;

/**
 * Accounts that changed email before a change had to be confirmed hold an
 * unverified address. One someone has used counts as a claim on it: email
 * sign-in no longer reaches it, and its holder confirms the address again.
 */
class ClaimedEmailTest extends TestCase
{
    use RefreshDatabase;

    /** An unverified account nobody has signed in to, as an admin makes one. */
    private function unused(string $email): User
    {
        return User::factory()->unverified()->create(['email' => $email, 'password' => null, 'remember_token' => null]);
    }

    private function backfill(): void
    {
        (require database_path('migrations/2026_12_09_130000_release_claimed_unverified_emails.php'))->up();
    }

    public function test_the_backfill_releases_addresses_on_used_unverified_accounts(): void
    {
        $token = $this->unused('token@example.org');
        $token->createToken('cli');
        $passkey = $this->unused('passkey@example.org');
        PasskeyFactory::new()->create(['authenticatable_id' => $passkey->id]);
        $project = $this->unused('project@example.org');
        Project::factory()->for($project)->create();
        $password = User::factory()->unverified()->create(['email' => 'password@example.org', 'remember_token' => null]);
        $remembered = User::factory()->unverified()->create(['email' => 'remembered@example.org', 'password' => null]);
        $link = LoginToken::issue($token);

        $unused = $this->unused('unused@example.org');
        $verified = User::factory()->create(['email' => 'verified@example.org']);

        $this->backfill();

        foreach ([$token, $passkey, $project, $password, $remembered] as $user) {
            $old = $user->email;
            $user->refresh();
            $this->assertTrue(EmailClaims::isPlaceholder($user->email), $old);
            $this->assertSame($old, $user->pending_email);
            $this->assertNull($user->email_verified_at);
        }
        $this->assertNull(LoginToken::consume($link));

        $this->assertSame('unused@example.org', $unused->fresh()->email);
        $this->assertNull($unused->fresh()->pending_email);
        $this->assertSame('verified@example.org', $verified->fresh()->email);
    }

    public function test_an_address_another_request_released_signs_in_to_nobody(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'raced@example.org']);
        // Another request releases the address just after this one reads the account
        $raced = false;
        User::retrieved(function (User $retrieved) use ($user, &$raced) {
            if (! $raced && $retrieved->is($user)) {
                $raced = true;
                EmailClaims::release(DB::table('users')->where('id', $user->id));
            }
        });

        $this->assertNull(EmailClaims::signInUser('raced@example.org'));
        $this->assertTrue($raced);
        $this->assertSame('raced@example.org', $user->fresh()->pending_email);
    }

    public function test_releasing_leaves_an_address_verified_meanwhile(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'verified-meanwhile@example.org']);
        $token = LoginToken::issue($user);
        // The holder confirms the address just after the release reads it
        $raced = false;
        DB::listen(function ($query) use ($user, &$raced) {
            if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'email_verified_at')) {
                $raced = true;
                DB::table('users')->where('id', $user->id)->update(['email_verified_at' => now()]);
            }
        });

        $this->assertSame(0, EmailClaims::release(DB::table('users')->where('id', $user->id)));
        $this->assertTrue($raced);
        $this->assertSame('verified-meanwhile@example.org', $user->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);
        $this->assertNotNull(LoginToken::consume($token));
    }

    public function test_an_unused_unverified_account_still_signs_in_by_link(): void
    {
        Mail::fake();
        $user = $this->unused('admin-made@example.org');

        $this->post('/auth/magic-link', ['email' => 'admin-made@example.org'])->assertRedirect(route('magic-link.sent'));

        $url = null;
        Mail::assertSent(MagicLinkMail::class, function (MagicLinkMail $mail) use (&$url) {
            $url = $mail->url;

            return $mail->hasTo('admin-made@example.org');
        });
        $this->post($url);
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame('admin-made@example.org', $user->fresh()->email);
    }

    public function test_a_claimed_address_signs_its_owner_up_with_a_link(): void
    {
        Mail::fake();
        $holder = User::factory()->unverified()->create(['email' => 'owner@example.org']);
        $holder->createToken('cli');

        $this->post('/auth/magic-link', ['email' => 'owner@example.org', 'name' => 'Owner'])->assertRedirect(route('magic-link.sent'));

        $owner = User::where('email', 'owner@example.org')->sole();
        $this->assertNotSame($holder->id, $owner->id);
        Mail::assertSent(MagicLinkMail::class, fn (MagicLinkMail $mail) => $mail->hasTo('owner@example.org') && $mail->isNewAccount);
        Mail::assertSentCount(1);
        $this->assertSame('owner@example.org', $holder->fresh()->pending_email);
    }

    public function test_a_claimed_address_does_not_sign_in_with_github(): void
    {
        config([
            'services.github_login' => ['client_id' => 'Ov23.login', 'client_secret' => 'login-secret', 'redirect' => 'http://localhost/auth/github/login/callback'],
            'framework.github_login' => true,
        ]);
        $holder = User::factory()->unverified()->create(['email' => 'owner@example.org']);

        $github = (new SocialiteUser)->map(['id' => 7, 'nickname' => 'owner', 'name' => 'Owner', 'email' => 'owner@example.org']);
        $github->setToken('gho_login');
        $provider = Mockery::mock(GithubProvider::class);
        $provider->shouldReceive('user')->andReturn($github);
        Socialite::shouldReceive('driver')->with('github-login')->andReturn($provider);

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');
        $this->assertNotSame($holder->id, auth()->id());
        $this->assertSame('owner@example.org', auth()->user()->email);
        $this->assertNull($holder->fresh()->email_verified_at);
    }

    public function test_a_claimed_address_gets_no_password_reset(): void
    {
        Notification::fake();
        $holder = User::factory()->unverified()->create(['email' => 'owner@example.org']);

        $this->post('/forgot-password', ['email' => 'owner@example.org'])->assertSessionHas('status', 'reset-link-sent');

        Notification::assertNothingSent();
        $this->assertSame('owner@example.org', $holder->fresh()->pending_email);
    }

    public function test_a_password_reset_confirms_an_unused_account(): void
    {
        Notification::fake();
        $user = $this->unused('admin-made@example.org');

        $this->post('/forgot-password', ['email' => 'admin-made@example.org']);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) {
            $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => 'admin-made@example.org',
                'password' => 'a brand new password',
                'password_confirmation' => 'a brand new password',
            ])->assertRedirect('/login');

            return true;
        });
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_the_holder_signs_in_with_a_password_and_confirms_the_address_again(): void
    {
        config(['framework.passwords' => true]);
        Mail::fake();
        $holder = User::factory()->unverified()->create(['email' => 'mine@example.org', 'password' => 'correct horse battery']);
        $this->backfill();

        $this->post('/login/password', ['email' => 'mine@example.org', 'password' => 'correct horse battery']);
        $this->assertAuthenticatedAs($holder);

        $this->get('/dashboard')->assertRedirect(route('verification.notice'));
        $this->post('/verify-email/send')->assertSessionHas('status', 'verification-link-sent');

        $url = null;
        Mail::assertSent(EmailChangeMail::class, function (EmailChangeMail $mail) use (&$url) {
            $url = $mail->url;

            return $mail->hasTo('mine@example.org');
        });
        $this->get($url)->assertRedirect(route('account.account'));

        $holder->refresh();
        $this->assertSame('mine@example.org', $holder->email);
        $this->assertNull($holder->pending_email);
        $this->assertNotNull($holder->email_verified_at);
    }

    public function test_the_admin_password_command_confirms_the_address(): void
    {
        $user = $this->unused('lab@example.org');

        $this->artisan('fw:password', ['email' => 'lab@example.org'])
            ->expectsQuestion('New password (at least 10 characters)', 'a long password')
            ->expectsQuestion('Repeat the password', 'a long password')
            ->assertSuccessful();

        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
