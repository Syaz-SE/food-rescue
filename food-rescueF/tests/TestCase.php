<?php

namespace Tests;

use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
            'session.driver' => 'array',
            'cache.default' => 'array',
            'logging.default' => 'errorlog',
            'queue.default' => 'sync',
            'terms.require_reacceptance' => false,
        ]);

        $this->artisan('migrate')->assertSuccessful();
    }

    protected function user(string $role = 'beneficiary', string $email = 'person@example.test'): User
    {
        return User::create([
            'full_name' => 'Original account',
            'email' => $email,
            'password' => Hash::make('original-secret'),
            'phone' => '123456789',
            'role' => $role,
            'terms_version' => config('terms.current_version'),
        ])->refresh();
    }

    protected function requested(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        // The production application resolves a fresh guard for each HTTP request.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

        return $this->json($method, '/api'.$path, $data, $headers);
    }

    protected function login(string $email, string $password): TestResponse
    {
        return $this->requested('POST', '/auth/login', compact('email', 'password'));
    }
}
