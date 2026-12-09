<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Client;

/**
 * A web AI app (Claude, ChatGPT) a person approved once. When the same app,
 * by name and redirect host, connects again, it gets the saved access without
 * the consent screen. Apps on a computer (loopback) always ask: they name
 * themselves, so any local program could claim to be Claude Code.
 *
 * This is the only way an authorization skips the consent screen
 * (McpAuthorizationController). Hosts are compared in lower case.
 */
class McpApprovedApp extends Model
{
    protected $guarded = [];

    public const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * The host an authorization's code goes to, in lower case: the redirect
     * the app asked for, else the client's only registered one, which is
     * where the OAuth server sends it.
     */
    public static function redirectHost(?string $redirectUri, ?Client $client = null): ?string
    {
        $uris = array_values((array) ($client?->redirect_uris ?? []));
        $uri = filled($redirectUri) ? $redirectUri : (count($uris) === 1 ? $uris[0] : null);
        $host = $uri !== null ? parse_url($uri, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    public static function isLoopback(?string $redirectHost): bool
    {
        return $redirectHost !== null && in_array(strtolower($redirectHost), self::LOOPBACK, true);
    }

    public static function rememberable(?string $redirectHost): bool
    {
        return $redirectHost !== null && $redirectHost !== '' && ! self::isLoopback($redirectHost);
    }

    public static function for(int $userId, string $clientName, ?string $redirectHost): ?self
    {
        $redirectHost = $redirectHost !== null ? strtolower($redirectHost) : null;

        return self::rememberable($redirectHost)
            ? self::query()->where('user_id', $userId)->where('client_name', $clientName)->where('redirect_host', $redirectHost)->first()
            : null;
    }
}
