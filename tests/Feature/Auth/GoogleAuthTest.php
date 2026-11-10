<?php

use App\Models\User;
use App\Services\MaintenanceService;
use Illuminate\Support\Facades\Config;
use Laravel\Socialite\Facades\Socialite;

test('login screen displays google sign in button', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
    $response->assertSee(route('auth.google'));
    $response->assertSee('Sign in with Google');
});

test('redirect to google fails gracefully when credentials are not configured', function () {
    Config::set('services.google.client_id', null);
    Config::set('services.google.client_secret', null);

    $response = $this->get(route('auth.google'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
});

test('redirect to google redirects to provider when configured', function () {
    Config::set('services.google.client_id', 'test-client-id.apps.googleusercontent.com');
    Config::set('services.google.client_secret', 'test-client-secret');

    $response = $this->get(route('auth.google'));

    $response->assertRedirect();
    $this->assertStringContainsString('accounts.google.com', $response->headers->get('Location'));
});

test('callback handles cancellation or error from google', function () {
    $response = $this->get(route('auth.google.callback', ['error' => 'access_denied']));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error', 'Google sign-in was cancelled or access denied.');
    $this->assertGuest();
});

test('callback handles missing code', function () {
    $response = $this->get(route('auth.google.callback'));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback logs in existing user and links google id and avatar', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');

    $existingUser = User::factory()->create([
        'email' => 'jane@loopsintegrated.com',
        'google_id' => null,
        'avatar' => null,
    ]);

    $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
    $socialiteUser->shouldReceive('getId')->andReturn('google-id-12345');
    $socialiteUser->shouldReceive('getName')->andReturn('Jane Doe');
    $socialiteUser->shouldReceive('getEmail')->andReturn('jane@loopsintegrated.com');
    $socialiteUser->shouldReceive('getAvatar')->andReturn('https://lh3.googleusercontent.com/avatar.jpg');

    $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
    $provider->shouldReceive('user')->andReturn($socialiteUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $response = $this->get(route('auth.google.callback', ['code' => 'dummy-code']));

    $this->assertAuthenticatedAs($existingUser);
    $response->assertRedirect(route('dashboard'));

    $existingUser->refresh();
    expect($existingUser->google_id)->toBe('google-id-12345');
    expect($existingUser->avatar)->toBe('https://lh3.googleusercontent.com/avatar.jpg');
});

test('callback registers and logs in a new user when auto registration is enabled', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');
    Config::set('services.google.auto_register', true);

    $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
    $socialiteUser->shouldReceive('getId')->andReturn('google-new-999');
    $socialiteUser->shouldReceive('getName')->andReturn('New Google User');
    $socialiteUser->shouldReceive('getEmail')->andReturn('newuser@loopsintegrated.com');
    $socialiteUser->shouldReceive('getAvatar')->andReturn('https://lh3.googleusercontent.com/new.jpg');

    $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
    $provider->shouldReceive('user')->andReturn($socialiteUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $response = $this->get(route('auth.google.callback', ['code' => 'dummy-code']));

    $this->assertAuthenticated();
    $newUser = User::where('email', 'newuser@loopsintegrated.com')->first();
    expect($newUser)->not->toBeNull();
    expect($newUser->google_id)->toBe('google-new-999');
    expect($newUser->name)->toBe('New Google User');
    $response->assertRedirect(route('dashboard'));
});

test('callback rejects unlisted domains when domain restriction is enabled', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');
    Config::set('services.google.allowed_domains', 'loopsintegrated.com');

    $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
    $socialiteUser->shouldReceive('getId')->andReturn('google-outside-123');
    $socialiteUser->shouldReceive('getName')->andReturn('External User');
    $socialiteUser->shouldReceive('getEmail')->andReturn('external@gmail.com');
    $socialiteUser->shouldReceive('getAvatar')->andReturn(null);

    $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
    $provider->shouldReceive('user')->andReturn($socialiteUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $response = $this->get(route('auth.google.callback', ['code' => 'dummy-code']));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error');
    $this->assertGuest();
});

test('callback links google account to currently authenticated user', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');

    $user = User::factory()->create(['google_id' => null]);

    $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
    $socialiteUser->shouldReceive('getId')->andReturn('google-linked-id-555');
    $socialiteUser->shouldReceive('getName')->andReturn($user->name);
    $socialiteUser->shouldReceive('getEmail')->andReturn($user->email);
    $socialiteUser->shouldReceive('getAvatar')->andReturn('https://avatar.url/pic.jpg');

    $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
    $provider->shouldReceive('user')->andReturn($socialiteUser);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $response = $this->actingAs($user)->get(route('auth.google.callback', ['code' => 'dummy-code']));

    $response->assertRedirect(route('profile.edit'));
    $response->assertSessionHas('status', 'google-linked');

    $user->refresh();
    expect($user->google_id)->toBe('google-linked-id-555');
});

test('callback respects maintenance mode for non-super-admins', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');

    MaintenanceService::enable();

    try {
        $user = User::factory()->create([
            'is_super_admin' => false,
            'role' => User::ROLE_HOD,
        ]);

        $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
        $socialiteUser->shouldReceive('getId')->andReturn('google-hod-123');
        $socialiteUser->shouldReceive('getName')->andReturn($user->name);
        $socialiteUser->shouldReceive('getEmail')->andReturn($user->email);
        $socialiteUser->shouldReceive('getAvatar')->andReturn(null);

        $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $provider->shouldReceive('user')->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $response = $this->get(route('auth.google.callback', ['code' => 'dummy-code']));

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('error');
        $this->assertGuest();
    } finally {
        MaintenanceService::disable();
    }
});

test('callback permits super admin during maintenance mode', function () {
    Config::set('services.google.client_id', 'valid-client-id');
    Config::set('services.google.client_secret', 'valid-secret');

    MaintenanceService::enable();

    try {
        $superAdmin = User::factory()->create([
            'is_super_admin' => true,
            'role' => User::ROLE_SUPER_ADMIN,
        ]);

        $socialiteUser = Mockery::mock('Laravel\Socialite\Two\User');
        $socialiteUser->shouldReceive('getId')->andReturn('google-admin-123');
        $socialiteUser->shouldReceive('getName')->andReturn($superAdmin->name);
        $socialiteUser->shouldReceive('getEmail')->andReturn($superAdmin->email);
        $socialiteUser->shouldReceive('getAvatar')->andReturn(null);

        $provider = Mockery::mock('Laravel\Socialite\Two\GoogleProvider');
        $provider->shouldReceive('user')->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $response = $this->get(route('auth.google.callback', ['code' => 'dummy-code']));

        $this->assertAuthenticatedAs($superAdmin);
        $response->assertRedirect(route('dashboard'));
    } finally {
        MaintenanceService::disable();
    }
});

