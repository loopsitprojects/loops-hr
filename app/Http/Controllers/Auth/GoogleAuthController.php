<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MaintenanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    /**
     * Configure Google OAuth credentials dynamically if not set in config
     * but available in storage/app/google-oauth-credentials.json.
     */
    protected function configureGoogleClient(): bool
    {
        $clientId = config('services.google.client_id');
        $clientSecret = config('services.google.client_secret');

        if (!empty($clientId) && !empty($clientSecret) && $clientId !== 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com') {
            return true;
        }

        $jsonPath = storage_path('app/google-oauth-credentials.json');
        if (file_exists($jsonPath)) {
            $json = json_decode(file_get_contents($jsonPath), true);
            $web = $json['web'] ?? $json['installed'] ?? null;
            if (!empty($web['client_id']) && $web['client_id'] !== 'YOUR_GOOGLE_CLIENT_ID.apps.googleusercontent.com') {
                config([
                    'services.google.client_id' => $web['client_id'],
                    'services.google.client_secret' => $web['client_secret'] ?? '',
                ]);
                return true;
            }
        }

        return !empty(config('services.google.client_id'));
    }

    /**
     * Redirect the user to the Google authentication page.
     */
    public function redirect(): RedirectResponse
    {
        if (!$this->configureGoogleClient()) {
            return redirect()->route('login')->with(
                'error',
                'Google Sign-In is not configured yet. Please configure GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in your .env file.'
            );
        }

        try {
            return Socialite::driver('google')->redirect();
        } catch (\Exception $e) {
            Log::error('Google Auth Redirect Error: ' . $e->getMessage());
            return redirect()->route('login')->with(
                'error',
                'Unable to initiate Google Sign-In: ' . $e->getMessage()
            );
        }
    }

    /**
     * Obtain the user information from Google and authenticate.
     */
    public function callback(Request $request): RedirectResponse
    {
        if ($request->has('error')) {
            $errorDescription = $request->get('error_description') ?? $request->get('error');
            Log::warning('Google Auth cancelled or failed: ' . $errorDescription);
            return redirect()->route('login')->with('error', 'Google sign-in was cancelled or access denied.');
        }

        if (!$request->has('code')) {
            return redirect()->route('login')->with('error', 'Authorization failed: No authorization code received from Google.');
        }

        $this->configureGoogleClient();

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Exception $e) {
            // Attempt stateless fallback in case session state cookie was lost or mismatch
            try {
                $googleUser = Socialite::driver('google')->stateless()->user();
            } catch (\Exception $fallbackException) {
                Log::error('Google Auth Callback Error: ' . $fallbackException->getMessage());
                return redirect()->route('login')->with(
                    'error',
                    'Failed to authenticate with Google: ' . $fallbackException->getMessage()
                );
            }
        }

        $email = $googleUser->getEmail();
        $googleId = $googleUser->getId();

        if (empty($email)) {
            return redirect()->route('login')->with('error', 'Unable to retrieve email address from your Google account.');
        }

        // Domain restriction check if configured
        $allowedDomains = config('services.google.allowed_domains');
        if (!empty($allowedDomains)) {
            $domains = array_map('trim', explode(',', strtolower($allowedDomains)));
            $emailParts = explode('@', strtolower($email));
            $emailDomain = end($emailParts);

            if (!in_array($emailDomain, $domains, true)) {
                return redirect()->route('login')->with(
                    'error',
                    "Access restricted. Accounts from the domain '@{$emailDomain}' are not permitted to log in."
                );
            }
        }

        // Handle already authenticated user linking their Google account
        if (Auth::check()) {
            $currentUser = Auth::user();
            $existing = User::where('google_id', $googleId)->where('id', '!=', $currentUser->id)->first();
            if ($existing) {
                return redirect()->route('profile.edit')->with('error', 'This Google account is already linked to another user.');
            }

            $currentUser->update([
                'google_id' => $googleId,
                'avatar' => $currentUser->avatar ?: $googleUser->getAvatar(),
            ]);

            return redirect()->route('profile.edit')->with('status', 'google-linked');
        }

        // Find existing user by google_id or email
        $user = User::where('google_id', $googleId)
            ->orWhere('email', $email)
            ->first();

        if ($user) {
            $updates = [];
            if ($user->google_id !== $googleId) {
                $updates['google_id'] = $googleId;
            }
            if (empty($user->avatar) && $googleUser->getAvatar()) {
                $updates['avatar'] = $googleUser->getAvatar();
            }
            if (is_null($user->email_verified_at)) {
                $updates['email_verified_at'] = now();
            }
            if (!empty($updates)) {
                $user->update($updates);
            }
        } else {
            // Check if auto-registration is allowed
            if (!config('services.google.auto_register', true)) {
                return redirect()->route('login')->with(
                    'error',
                    "No LoopsHR account found for '{$email}'. Please contact an administrator to get access."
                );
            }

            $user = User::create([
                'name' => $googleUser->getName() ?: explode('@', $email)[0],
                'email' => $email,
                'google_id' => $googleId,
                'avatar' => $googleUser->getAvatar(),
                'password' => Hash::make(Str::random(32)),
                'email_verified_at' => now(),
                'role' => config('services.google.default_role', null),
                'is_super_admin' => false,
            ]);
        }

        // Maintenance mode check
        if (MaintenanceService::isEnabled() && !$user->isSuperAdmin()) {
            return redirect()->route('login')->with(
                'error',
                'The system is currently undergoing maintenance. Only Super Admins can log in at this time.'
            );
        }

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }
}

