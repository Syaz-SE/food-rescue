<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountTest extends TestCase
{
    public static function roles(): array
    {
        return [
            'admin' => ['admin', 'admin@example.test'],
            'donor' => ['restaurant', 'bakery@example.test'],
            'individual beneficiary' => ['beneficiary', 'personal@example.test'],
            'association beneficiary' => ['beneficiary', 'shelter@example.test'],
            'volunteer' => ['volunteer', 'volunteer@example.test'],
        ];
    }

    #[DataProvider('roles')]
    public function test_each_account_can_view_and_update_its_own_permitted_fields(string $role, string $email): void
    {
        $user = $this->user($role, $email);
        if ($role === 'restaurant') {
            $this->approvedOrganization($user);
        }
        $other = $this->user('beneficiary', 'other@example.test');
        $token = $this->login($email, 'original-secret')->assertOk()->json('token');

        $this->requested('GET', '/auth/me?id='.$other->id, [], $token)->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('name', $user->full_name)
            ->assertJsonPath('email', $email)
            ->assertJsonPath('phone', $user->phone)
            ->assertJsonPath('role', $role)
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('remember_token')
            ->assertJsonMissingPath('token');
        $this->requested('GET', '/auth/me/'.$other->id, [], $token)->assertNotFound();

        $profile = ['name' => '  Updated account  ', 'address' => 'Main Street 42'];
        $loginEmail = $email;
        if ($role !== 'admin') {
            $profile['email'] = 'NEW@example.test';
            $loginEmail = 'new@example.test';
        }

        $this->requested('PATCH', '/auth/me', $profile, $token)->assertOk()
            ->assertJsonPath('name', 'Updated account')
            ->assertJsonPath('email', $loginEmail)
            ->assertJsonPath('address', 'Main Street 42')
            ->assertJsonPath('phone', $user->phone)
            ->assertJsonPath('role', $role);
        $this->assertDatabaseHas('users', [
            'id' => $user->id, 'full_name' => 'Updated account', 'email' => $loginEmail,
            'address' => 'Main Street 42', 'phone' => $user->phone, 'role' => $role, 'terms_version' => $user->terms_version,
        ]);
        $this->requested('GET', '/auth/me', [], $token)->assertOk()->assertJsonPath('name', 'Updated account');
        $this->login($loginEmail, 'original-secret')->assertOk()->assertJsonPath('user.name', 'Updated account');
        $this->assertSame($other->getAttributes(), $other->fresh()->getAttributes());
    }

    #[DataProvider('roles')]
    public function test_each_account_can_change_its_password_and_continue_using_its_token(string $role, string $email): void
    {
        $user = $this->user($role, $email);
        if ($role === 'restaurant') {
            $this->approvedOrganization($user);
        }
        $token = $this->login($email, 'original-secret')->assertOk()->json('token');
        $data = [
            'current_password' => 'original-secret',
            'password' => '  next strong secret  ',
            'password_confirmation' => '  next strong secret  ',
        ];
        $this->requested('PUT', '/auth/password', $data, $token)->assertNoContent();
        $newHash = $user->fresh()->password;
        $this->assertNotSame($data['password'], $newHash);
        $this->assertTrue(Hash::check($data['password'], $newHash));
        $this->assertFalse(Hash::check($data['current_password'], $newHash));
        $this->requested('GET', '/auth/me', [], $token)->assertOk();
        $this->login($email, $data['password'])->assertOk();
        $this->login($email, $data['current_password'])->assertUnauthorized();
        $this->requested('POST', '/auth/logout', [], $token)->assertOk();
        $this->requested('GET', '/auth/me', [], $token)->assertUnauthorized();
    }

    public function test_guests_and_disabled_accounts_cannot_access_account_operations(): void
    {
        $this->get('/api/auth/me')->assertUnauthorized();
        $this->patch('/api/auth/me')->assertUnauthorized();
        $this->put('/api/auth/password')->assertUnauthorized();

        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;
        $user->update(['is_deleted' => true]);
        $this->requested('GET', '/auth/me', [], $token)->assertForbidden();
        $this->requested('PATCH', '/auth/me', ['name' => 'New name'], $token)->assertForbidden();
        $this->requested('PUT', '/auth/password', [], $token)->assertForbidden();
    }

    public function test_invalid_profile_data_and_protected_fields_are_rejected(): void
    {
        $user = $this->user();
        $other = $this->user('restaurant', 'other@example.test');
        $token = $user->createToken('test')->plainTextToken;

        $this->requested('PATCH', '/auth/me', [
            'name' => '', 'email' => 'not-an-email',
        ], $token)->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);
        $this->requested('PATCH', '/auth/me', [
            'phone' => '+967799999999',
        ], $token)->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->requested('PATCH', '/auth/me', ['email' => 'OTHER@example.test'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->requested('PATCH', '/auth/me', ['email' => 'ADMIN@example.test'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->requested('PATCH', '/auth/me', [
            'id' => $other->id, 'role' => 'admin', 'is_deleted' => true, 'password' => 'injected-password',
            'terms_version' => 'injected', 'name' => 'Should not be saved',
        ], $token)->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->requested('PATCH', '/auth/me/'.$other->id, ['name' => 'Hijacked'], $token)->assertNotFound();
        $this->assertSame($user->getAttributes(), $user->fresh()->getAttributes());
        $this->assertSame($other->getAttributes(), $other->fresh()->getAttributes());

        $admin = $this->user('admin', 'admin@example.test');
        $this->requested('PATCH', '/auth/me', ['email' => 'new@example.test'], $admin->createToken('test')->plainTextToken)
            ->assertUnprocessable()->assertJsonValidationErrors('account');
        $this->assertSame($admin->email, $admin->fresh()->email);
    }

    public function test_invalid_password_requests_leave_the_stored_hash_unchanged(): void
    {
        $user = $this->user();
        $token = $user->createToken('test')->plainTextToken;
        $data = [
            'current_password' => 'original-secret',
            'password' => 'next-secret',
            'password_confirmation' => 'next-secret',
        ];
        foreach ([
            ['current_password', ['current_password' => 'wrong-password']],
            ['password', ['password_confirmation' => 'does-not-match']],
            ['password', ['password' => 'short', 'password_confirmation' => 'short']],
            ['password', ['password' => 'original-secret', 'password_confirmation' => 'original-secret']],
            ['password', ['password' => str_repeat('أ', 37), 'password_confirmation' => str_repeat('أ', 37)]],
            ['password', ['password' => "pass\0word", 'password_confirmation' => "pass\0word"]],
            ['account', ['id' => 999]],
        ] as [$error, $override]) {
            $this->requested('PUT', '/auth/password', array_replace($data, $override), $token)
                ->assertUnprocessable()->assertJsonValidationErrors($error);
            $this->assertSame($user->password, $user->fresh()->password);
        }
    }

    public function test_bootstrap_admin_password_stops_working_after_a_password_change(): void
    {
        $email = 'admin@example.test';
        $initial = 'initial-admin-secret';
        $new = 'changed-admin-secret';
        $this->requested('POST', '/auth/register', [
            'name' => 'Public account', 'email' => strtoupper($email), 'phone' => '+967711223344', 'role' => 'beneficiary',
            'password' => $initial, 'password_confirmation' => $initial,
        ] + $this->policyConsent())->assertUnprocessable()->assertJsonValidationErrors('email');
        $token = $this->login($email, $initial)->assertOk()->assertJsonPath('user.role', 'admin')->json('token');
        $this->requested('PUT', '/auth/password', [
            'current_password' => $initial, 'password' => $new, 'password_confirmation' => $new,
        ], $token)->assertNoContent();
        $this->login($email, $initial)->assertUnauthorized();
        $this->login($email, $new)->assertOk()->assertJsonPath('user.role', 'admin');
        $this->assertSame(1, User::where('email', $email)->count());
    }

    public function test_bootstrap_does_not_promote_or_recreate_existing_accounts(): void
    {
        $email = 'admin@example.test';
        $user = $this->user('beneficiary', $email);
        $this->login($email, 'initial-admin-secret')->assertUnauthorized();
        $this->login($email, 'original-secret')->assertOk()->assertJsonPath('user.role', 'beneficiary');
        $user->delete();
        $this->login($email, 'initial-admin-secret')->assertUnauthorized();
        $this->assertSame(1, User::withTrashed()->where('email', $email)->count());
    }
}
