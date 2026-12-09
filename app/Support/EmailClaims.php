<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides whether an email may sign in to the account that holds it.
 *
 * Changing an email used to swap the new address in unverified, keeping
 * the account's credentials. Email sign-in verifies an address, so its real
 * owner would sign in to that account. There is no record of which accounts
 * did this, so an unverified account someone has used (a password, passkey,
 * token, AI app, GitHub, a session, or owned content) counts as a claim on
 * its address. The address moves to pending_email and the account gets a
 * placeholder until its holder confirms the address again. An unverified
 * account nobody has used, such as one an admin created, still signs in by
 * email, which verifies it.
 */
final class EmailClaims
{
    /** Reserved TLD, so mail to a placeholder can never arrive. */
    public const PLACEHOLDER_DOMAIN = 'unconfirmed.invalid';

    /** The account an email may sign in to, or null. A claimed address is released. */
    public static function signInUser(?string $email): ?User
    {
        if (blank($email)) {
            return null;
        }

        $user = User::where('email', strtolower($email))->first();
        if (! $user || $user->email_verified_at !== null) {
            return $user;
        }

        if (self::release(DB::table('users')->where('id', $user->id)) > 0) {
            return null;
        }

        // Nothing moved: the account is unused, or another request released
        // or verified it meanwhile. Only an account still holding the address counts.
        return User::whereKey($user->id)->where('email', $user->email)->first();
    }

    /** Move each claimed address in $users to pending_email. Returns how many moved. */
    public static function release(Builder $users): int
    {
        $released = 0;

        foreach (self::claimed($users)->get(['users.id', 'users.email']) as $row) {
            $released += DB::transaction(function () use ($row) {
                // Only while the account still holds the address unverified:
                // another request may have released or verified it meanwhile
                $moved = DB::table('users')->where('id', $row->id)->where('email', $row->email)->whereNull('email_verified_at')->update([
                    'pending_email' => DB::raw('coalesce(pending_email, email)'),
                    'email' => 'unconfirmed-'.$row->id.'-'.Str::lower(Str::random(12)).'@'.self::PLACEHOLDER_DOMAIN,
                    'updated_at' => now(),
                ]);
                if ($moved) {
                    // Links already mailed to the address would sign in here
                    DB::table('login_tokens')->where('user_id', $row->id)->whereNull('used_at')->delete();
                    DB::table('password_reset_tokens')->where('email', $row->email)->delete();
                }

                return $moved;
            });
        }

        return $released;
    }

    public static function isPlaceholder(?string $email): bool
    {
        return str_ends_with((string) $email, '@'.self::PLACEHOLDER_DOMAIN);
    }

    /**
     * Unverified accounts in $users that someone has used. The 2026_12_09
     * backfill runs this, so it may only read tables that exist by then.
     */
    private static function claimed(Builder $users): Builder
    {
        $owns = fn (string $table, string $column = 'user_id') => fn (Builder $q) => $q
            ->select(DB::raw(1))->from($table)->whereColumn("{$table}.{$column}", 'users.id');

        return $users
            ->whereNull('users.email_verified_at')
            ->where('users.email', 'not like', '%@'.self::PLACEHOLDER_DOMAIN)
            ->where(fn (Builder $q) => $q
                ->whereNotNull('users.password')
                ->orWhereNotNull('users.remember_token')
                ->orWhereExists($owns('passkeys', 'authenticatable_id'))
                ->orWhereExists(fn (Builder $q) => $q->select(DB::raw(1))->from('personal_access_tokens')
                    ->where('tokenable_type', (new User)->getMorphClass())->whereColumn('tokenable_id', 'users.id'))
                ->orWhereExists($owns('mcp_connections'))
                ->orWhereExists($owns('oauth_access_tokens'))
                ->orWhereExists($owns('github_accounts'))
                ->orWhereExists($owns('sessions'))
                ->orWhereExists($owns('projects'))
                ->orWhereExists($owns('blueprints'))
                ->orWhereExists($owns('skills')));
    }
}
