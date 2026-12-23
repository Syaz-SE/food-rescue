<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use Tests\TestCase;

class PhoneFirstAuthAndAccountTest extends TestCase
{
    public function test_phone_only_registration_and_login_by_phone_or_email(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        // Register beneficiary with phone only (no email)
        $phone = '+967771234567';
        $this->requested('POST', '/auth/register', [
            'name' => 'Phone Only User',
            'phone' => $phone,
            'role' => 'beneficiary',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ] + $this->policyConsent())->assertCreated()->assertJsonMissingPath('token')
            ->assertJsonPath('registration.review_status', 'incomplete');

        // Duplicate phone must be rejected
        $this->requested('POST', '/auth/register', [
            'name' => 'Duplicate Phone',
            'phone' => '+967 (771) 234-567',
            'role' => 'beneficiary',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ] + $this->policyConsent())->assertUnprocessable()->assertJsonValidationErrors('phone');

        // Complete beneficiary application using phone identifier
        $this->isolateBeneficiaryDocuments();
        $submitted = $this->requested('POST', '/beneficiary/registration', [
            'identifier' => $phone,
            'password' => 'secret123',
            'version' => 0,
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Phone Only User',
            'family_members_count' => 3,
            'national_id' => '1122334455',
            'phone_number' => $phone,
            'address' => 'Sanaa Street 1',
            'latitude' => 15.3694,
            'longitude' => 44.1910,
        ] + $this->beneficiaryIdentityImages())->assertCreated();

        $user = User::where('phone', $phone)->firstOrFail();
        $this->assertNull($user->email);

        // Pending account cannot log in yet
        $this->requested('POST', '/auth/login', ['identifier' => $phone, 'password' => 'secret123'])
            ->assertForbidden()->assertJsonPath('registration.review_status', 'pending');

        // Approve via admin
        $this->requested('PATCH', '/admin/beneficiaries/' . $user->id . '/review', [
            'decision' => 'approve',
            'priority_level' => 'high',
            'version' => $submitted->json('registration.version'),
        ], $adminToken)->assertOk()->assertJsonPath('profile.priority_level', 'high');

        // Login with phone succeeds
        $token = $this->requested('POST', '/auth/login', ['identifier' => $phone, 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('user.phone', $phone)
            ->assertJsonPath('user.verification_status', 'approved')
            ->assertJsonPath('user.account_status', 'active')
            ->assertJsonPath('user.profile.priority_level', 'high')
            ->json('token');

        // Self-service address & optional email update
        $this->requested('PATCH', '/auth/me', [
            'address' => 'Updated Home Road 9',
            'email' => 'phoneuser@example.test',
        ], $token)->assertOk()
            ->assertJsonPath('address', 'Updated Home Road 9')
            ->assertJsonPath('email', 'phoneuser@example.test');
        $this->assertSame('Updated Home Road 9', $user->beneficiary()->value('address'));

        // Login with newly added email also works
        $this->requested('POST', '/auth/login', ['identifier' => 'phoneuser@example.test', 'password' => 'secret123'])
            ->assertOk();

        // Direct phone update via PATCH /auth/me is blocked
        $this->requested('PATCH', '/auth/me', ['phone' => '+967779998887'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors('phone');

        // Phone change via OTP succeeds
        $newPhone = '+967779998887';
        $this->requested('POST', '/auth/phone/request-otp', ['new_phone' => $newPhone], $token)
            ->assertOk()->assertJsonPath('new_phone', $newPhone);

        $notification = $user->notifications()->get()->first(
            fn ($n) => ($n->data['type'] ?? null) === 'phone_change_otp'
        );
        $this->assertNotNull($notification);
        preg_match('/:\s*(\d{6})\z/', (string) ($notification->data['message_en'] ?? ''), $matches);
        $code = $matches[1] ?? '';
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // Wrong OTP rejected
        $this->requested('POST', '/auth/phone/verify-otp', ['new_phone' => $newPhone, 'code' => '000000'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        // Correct OTP updates phone
        $this->requested('POST', '/auth/phone/verify-otp', ['new_phone' => $newPhone, 'code' => $code], $token)
            ->assertOk()->assertJsonPath('phone', $newPhone);
        $this->assertSame($newPhone, $user->fresh()->phone);
        $this->assertSame($newPhone, $user->beneficiary()->value('phone_number'));

        // Login with new phone succeeds
        $this->requested('POST', '/auth/login', ['identifier' => $newPhone, 'password' => 'secret123'])->assertOk();

        // Suspend user and verify clear 403 suspended response
        $this->requested('PATCH', '/admin/users/' . $user->id . '/activation', [
            'active' => false,
            'reason' => 'Policy review',
        ], $adminToken)->assertOk();
        $this->requested('POST', '/auth/login', ['identifier' => $newPhone, 'password' => 'secret123'])
            ->assertForbidden()->assertJsonPath('account_status', 'suspended');

        // Confirm password recovery remains explicitly unimplemented (Requirement 3.5 excluded)
        $this->postJson('/api/auth/forgot-password', ['identifier' => $newPhone])->assertNotFound();
    }

    public function test_public_food_endpoints_only_expose_requestable_donations_and_support_filters(): void
    {
        $donor = $this->user('restaurant', 'food-donor@example.test');
        $this->approvedOrganization($donor);
        $catA = FoodCategory::first();
        $catB = FoodCategory::skip(1)->first();

        $available = Food::create([
            'user_id' => $donor->id, 'title' => 'Safe Meals', 'description' => 'Fresh',
            'quantity' => '5 meals', 'location' => 'Center', 'status' => 'available',
            'category_id' => $catA->category_id, 'expiry_datetime' => now()->addHours(48),
        ]);
        $nearExpiry = Food::create([
            'user_id' => $donor->id, 'title' => 'Urgent Bread', 'description' => 'Warm',
            'quantity' => '4 loaves', 'location' => 'North', 'status' => 'available',
            'category_id' => $catB->category_id, 'expiry_datetime' => now()->addHours(4),
        ]);
        $reserved = Food::create([
            'user_id' => $donor->id, 'title' => 'Reserved Soup', 'description' => 'Taken',
            'quantity' => '2 meals', 'location' => 'East', 'status' => 'reserved',
            'category_id' => $catA->category_id, 'expiry_datetime' => now()->addHours(12),
        ]);
        $expired = Food::create([
            'user_id' => $donor->id, 'title' => 'Old Salad', 'description' => 'Expired',
            'quantity' => '3 meals', 'location' => 'West', 'status' => 'available',
            'category_id' => $catA->category_id, 'expiry_datetime' => now()->subHour(),
        ]);
        $cancelled = Food::create([
            'user_id' => $donor->id, 'title' => 'Cancelled Rice', 'description' => 'None',
            'quantity' => '3 meals', 'location' => 'South', 'status' => 'cancelled',
            'category_id' => $catA->category_id, 'expiry_datetime' => now()->addHours(12),
        ]);

        // Unauthenticated GET /api/food returns ONLY available + unexpired
        $publicIds = collect($this->requested('GET', '/food')->assertOk()->json())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$available->id, $nearExpiry->id], $publicIds);

        // Category & expiration filters work
        $this->requested('GET', '/food?category_id=' . $catB->category_id)->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $nearExpiry->id);
        $this->requested('GET', '/food?expiration=near_expiration')->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $nearExpiry->id);
        $this->requested('GET', '/food?expiration=valid')->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.id', $available->id);

        // Unauthenticated GET /api/food/{id} rejects non-requestable items
        $this->requested('GET', '/food/' . $available->id)->assertOk();
        $this->requested('GET', '/food/' . $reserved->id)->assertNotFound();
        $this->requested('GET', '/food/' . $expired->id)->assertNotFound();
        $this->requested('GET', '/food/' . $cancelled->id)->assertNotFound();

        // Admin can still view reserved/expired items
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('GET', '/food/' . $reserved->id, [], $adminToken)->assertOk();
    }
}
