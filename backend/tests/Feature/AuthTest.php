<?php

use App\Models\User;
use Illuminate\Contracts\Auth\Factory;

it('registers a new user and returns a usable token', function () {
    $response = $this->postJson('/backend/api/auth/register', [
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'password123',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.user.email', 'ada@example.com');

    expect($response->json('data.token'))->not->toBeEmpty();
    expect(User::where('email', 'ada@example.com')->exists())->toBeTrue();
});

it('logs in with correct credentials and rejects incorrect ones', function () {
    $user = User::factory()->create(['password' => bcrypt('correct-password')]);

    $this->postJson('/backend/api/auth/login', [
        'email' => $user->email,
        'password' => 'correct-password',
    ])->assertOk()->assertJsonStructure(['data' => ['token']]);

    $this->postJson('/backend/api/auth/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ])->assertStatus(422);
});

it('rejects protected endpoints without a valid token', function () {
    $this->getJson('/backend/api/sessions')->assertStatus(401);
    $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])
        ->getJson('/backend/api/sessions')
        ->assertStatus(401);
});

it('revokes the current token on logout', function () {
    $user = User::factory()->create();
    $token = $user->createToken('api')->plainTextToken;

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->postJson('/backend/api/auth/logout')
        ->assertOk();

    // The "sanctum" guard caches its resolved user on the guard instance for
    // the lifetime of the container; without this, the next assertion would
    // reuse the first request's cached auth result instead of re-validating
    // the (now-deleted) token, even though a real second HTTP request would not.
    $this->app->make(Factory::class)->forgetGuards();

    $this->withHeaders(['Authorization' => "Bearer {$token}"])
        ->getJson('/backend/api/sessions')
        ->assertStatus(401);
});
