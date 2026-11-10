<?php

use App\Models\User;

test('registration screen can be rendered by admin', function () {
    $admin = User::factory()->create([
        'is_super_admin' => true,
        'role' => User::ROLE_SUPER_ADMIN,
    ]);

    $response = $this->actingAs($admin)->get('/register');

    $response->assertStatus(200);
});

test('admins can register new users', function () {
    $admin = User::factory()->create([
        'is_super_admin' => true,
        'role' => User::ROLE_SUPER_ADMIN,
    ]);

    $response = $this->actingAs($admin)->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'role' => User::ROLE_HOD,
    ]);

    $response->assertRedirect(route('users.index', absolute: false));
    expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
});

