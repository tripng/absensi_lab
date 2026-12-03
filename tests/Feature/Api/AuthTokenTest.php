<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config()->set('services.absensi_api.username', 'test-api');
    config()->set('services.absensi_api.password', 'test-secret');

    $this->credentials = [
        'username' => 'test-api',
        'password' => 'test-secret',
    ];
});

it('issues a token with valid credentials and the token works on a sanctum endpoint', function () {
    $response = $this->postJson('/api/auth/token', $this->credentials)
        ->assertOk()
        ->assertJson(['token_type' => 'Bearer'])
        ->assertJsonStructure(['token', 'token_type']);

    $token = $response->json('token');

    expect($token)->toBeString()->not->toBeEmpty();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/data/kelas')
        ->assertOk()
        ->assertJsonStructure(['data']);
});

it('rejects a wrong password', function () {
    $this->postJson('/api/auth/token', [
        'username' => $this->credentials['username'],
        'password' => 'wrong-password',
    ])
        ->assertStatus(401)
        ->assertJson(['message' => 'Invalid credentials.']);
});

it('rejects a wrong username', function () {
    $this->postJson('/api/auth/token', [
        'username' => 'wrong-username',
        'password' => $this->credentials['password'],
    ])
        ->assertStatus(401)
        ->assertJson(['message' => 'Invalid credentials.']);
});

it('rejects an empty payload', function () {
    $this->postJson('/api/auth/token', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['username', 'password']);
});

it('throttles requests after five attempts per minute', function () {
    Cache::flush();

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $this->postJson('/api/auth/token', [
            'username' => $this->credentials['username'],
            'password' => 'wrong-password',
        ])->assertStatus(401);
    }

    $this->postJson('/api/auth/token', [
        'username' => $this->credentials['username'],
        'password' => 'wrong-password',
    ])->assertStatus(429);
});

it('creates the API service user only once', function () {
    $this->postJson('/api/auth/token', $this->credentials)->assertOk();
    $this->postJson('/api/auth/token', $this->credentials)->assertOk();

    $serviceUsers = User::where('email', 'api@absensi_lab.test')->get();

    expect($serviceUsers)->toHaveCount(1)
        ->and($serviceUsers->first()->name)->toBe('API Service')
        ->and($serviceUsers->first()->tokens()->count())->toBe(2);
});
