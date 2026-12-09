<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Controllers\Controller;
use App\Mail\EmailChangeMail;
use App\Models\User;
use App\Support\AccountDeletion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AccountController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('Account/Account', [
            'profile' => [
                'name' => $request->user()->name,
                'email' => $request->user()->email,
                'pending_email' => $request->user()->pending_email,
                'handle' => $request->user()->handle,
                'profile_public' => (bool) $request->user()->profile_public,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'lowercase', 'email', 'max:255',
                Rule::unique(User::class)->ignore($user->id),
            ],
            'handle' => [
                'nullable', 'string', 'lowercase', 'min:2', 'max:30',
                'regex:/^[a-z0-9][a-z0-9-]*$/',
                Rule::notIn(config('framework.reserved_handles')),
                Rule::unique(User::class)->ignore($user->id),
            ],
            'profile_public' => ['boolean'],
        ], [
            'handle.lowercase' => 'Handles are lowercase letters, numbers, and hyphens.',
            'handle.regex' => 'Handles are lowercase letters, numbers, and hyphens.',
            'handle.not_in' => 'That handle is reserved.',
        ]);

        // A new email takes effect once the link sent to it is opened. Until
        // then the account keeps its old address, so nobody can claim an
        // address they don't hold and wait for its owner to sign in.
        $changing = $validated['email'] !== $user->email;
        if ($changing && MagicLinkController::mailUnavailable()) {
            throw ValidationException::withMessages(['email' => 'This server can’t send email yet, so your sign-in email can’t change.']);
        }

        // The handle and profile change only when sent
        if (array_key_exists('handle', $validated)) {
            $user->forceFill(['handle' => $validated['handle'] ?: null]);
        }
        if (array_key_exists('profile_public', $validated)) {
            $user->forceFill(['profile_public' => (bool) $validated['profile_public']]);
        }
        // A profile can only be public once it has a handle to be public at
        if (blank($user->handle)) {
            $user->forceFill(['profile_public' => false]);
        }
        $user->forceFill([
            'name' => $validated['name'],
            'pending_email' => $changing ? $validated['email'] : null,
        ]);

        $user->save();

        if ($changing) {
            self::sendConfirmation($user);

            return back()->with('status', 'email-change-sent');
        }

        return back()->with('status', 'profile-updated');
    }

    /** Email the link that makes the pending email the sign-in email. */
    public static function sendConfirmation(User $user): void
    {
        $url = URL::temporarySignedRoute('account.email.confirm', now()->addMinutes(EmailChangeMail::LIFETIME_MINUTES), [
            'user' => $user->id,
            'email' => $user->pending_email,
        ]);
        Mail::to($user->pending_email)->send(new EmailChangeMail($url));
    }

    /** Make the new email the sign-in email, from the signed link sent to it. */
    public function confirmEmail(Request $request): RedirectResponse
    {
        $user = $request->user();
        $email = (string) $request->query('email');

        // The link is for this account and its latest request only
        abort_unless((int) $request->query('user') === $user->id && $user->pending_email !== null && $user->pending_email === $email, 403);

        if (User::where('email', $email)->whereKeyNot($user->id)->exists()) {
            $user->forceFill(['pending_email' => null])->save();

            return to_route('account.account')->withErrors(['email' => 'Another account uses that email now.']);
        }

        $user->forceFill(['email' => $email, 'email_verified_at' => now(), 'pending_email' => null])->save();

        return to_route('account.account')->with('status', 'email-changed');
    }

    /**
     * Passwordless account deletion: confirmed by typing the account email.
     */
    public function destroy(Request $request, AccountDeletion $deletion): SymfonyResponse
    {
        $request->validate([
            'confirm_email' => ['required', 'string', 'in:'.$request->user()->email],
        ], [
            'confirm_email.in' => 'That does not match your account email.',
        ]);

        $user = $request->user();

        Auth::logout();
        $deletion->delete($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The home page isn't an Inertia page, so the browser loads it in full
        return Inertia::location(url('/'));
    }
}
