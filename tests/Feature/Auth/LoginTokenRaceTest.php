<?php

namespace Tests\Feature\Auth;

use App\Models\LoginToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two requests can read the same unused token at once. Only one may sign in.
 * Each test lets a "parallel request" use the token right after this one
 * reads it.
 */
class LoginTokenRaceTest extends TestCase
{
    use RefreshDatabase;

    private function meanwhile(array $columns): void
    {
        LoginToken::retrieved(function (LoginToken $token) use ($columns) {
            LoginToken::whereKey($token->id)->toBase()->update($columns);
        });
    }

    protected function tearDown(): void
    {
        LoginToken::flushEventListeners();
        parent::tearDown();
    }

    public function test_a_link_used_by_a_parallel_request_does_not_sign_in_again(): void
    {
        $plain = LoginToken::issue(User::factory()->create());
        $this->meanwhile(['used_at' => now()]);

        $this->assertNull(LoginToken::consume($plain));
    }

    public function test_a_code_used_by_a_parallel_request_does_not_sign_in_again(): void
    {
        $issued = LoginToken::issueWithCode(User::factory()->create());
        $this->meanwhile(['used_at' => now()]);

        $this->assertNull(LoginToken::consumeCode($issued['id'], $issued['code']));
    }

    public function test_parallel_guesses_never_exceed_the_attempt_limit(): void
    {
        $issued = LoginToken::issueWithCode(User::factory()->create());
        // Every other guess finished while this one was checked
        $this->meanwhile(['attempts' => LoginToken::MAX_CODE_ATTEMPTS]);

        $this->assertNull(LoginToken::consumeCode($issued['id'], $issued['code']));
        $this->assertSame(LoginToken::MAX_CODE_ATTEMPTS, LoginToken::find($issued['id'])->attempts);
    }

    public function test_a_link_and_a_code_each_still_sign_in_once(): void
    {
        $user = User::factory()->create();
        $plain = LoginToken::issue($user);
        $this->assertTrue(LoginToken::consume($plain)->is($user));
        $this->assertNull(LoginToken::consume($plain));

        $issued = LoginToken::issueWithCode($user);
        $this->assertNull(LoginToken::consumeCode($issued['id'], $issued['code'] === '000000' ? '111111' : '000000'));
        $this->assertSame(1, LoginToken::find($issued['id'])->attempts);
        $this->assertTrue(LoginToken::consumeCode($issued['id'], $issued['code'])->is($user));
        $this->assertNull(LoginToken::consumeCode($issued['id'], $issued['code']));
    }
}
