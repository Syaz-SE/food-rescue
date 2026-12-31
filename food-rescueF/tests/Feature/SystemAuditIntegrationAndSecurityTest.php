<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\HandoverOtp;
use App\Models\PhoneChangeOtp;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Tests\TestCase;

class SystemAuditIntegrationAndSecurityTest extends TestCase
{
    public function test_closed_donation_listing_respects_donor_ownership(): void
    {
        $first = $this->user('restaurant', 'first-donor@example.test');
        $second = $this->user('restaurant', 'second-donor@example.test');
        $volunteer = $this->user('volunteer', 'unassigned-volunteer@example.test');
        $this->approvedOrganization($first);
        $this->approvedOrganization($second);
        $firstToken = $this->login($first->email, 'original-secret')->assertOk()->json('token');
        $secondToken = $this->login($second->email, 'original-secret')->assertOk()->json('token');
        $volunteerToken = $this->login($volunteer->email, 'original-secret')->assertOk()->json('token');
        $food = $first->foods()->create([
            'title' => 'Private cancelled donation', 'description' => 'Test', 'quantity' => '5 meal',
            'location' => 'Gate', 'expiry_datetime' => now()->addDay(),
        ]);
        $this->requested('DELETE', "/food/{$food->id}", [], $firstToken)->assertOk();

        $this->requested('GET', '/food?status=cancelled', [], $firstToken)
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $food->id);
        foreach ([$secondToken, $volunteerToken] as $token) {
            $this->requested('GET', '/food?status=cancelled', [], $token)->assertOk()->assertJsonCount(0);
            $this->requested('GET', "/food/{$food->id}", [], $token)->assertNotFound();
        }
    }

    public function test_donor_otp_lockout_persists_across_ensure_donor_is_active_transaction(): void
    {
        $donor = $this->user('restaurant', 'lockout-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'lockout-ben@example.test');
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Lockout Meals', 'description' => 'Test',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCat,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Main',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'pickup', 'requested_quantity' => 2,
        ], $benToken)->assertCreated()->json('id');

        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();
        $realOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $benToken)->assertOk()->json('code');
        $wrongOtp = $realOtp === '000000' ? '111111' : '000000';

        // 5 invalid donor attempts MUST persist in DB despite EnsureDonorIsActive's outer DB::transaction!
        for ($i = 1; $i <= 5; $i++) {
            $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $wrongOtp], $donorToken)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('otp');
            $this->assertSame($i, HandoverOtp::where('request_id', $reqId)->latest('id')->value('attempts'));
        }

        // 6th attempt MUST reject even the REAL OTP because lockout is reached!
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $realOtp], $donorToken)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('otp');

        // Also test donor phone-change OTP 5-attempt lockout persistence!
        $newPhone = '+967779876543';
        $this->requested('POST', '/auth/phone/request-otp', ['new_phone' => $newPhone], $donorToken)->assertOk();
        $notif = $donor->notifications()->get()->first(fn ($n) => ($n->data['type'] ?? null) === 'phone_change_otp');
        $this->assertNotNull($notif);
        preg_match('/(\d{6})/', $notif->data['message_en'], $m);
        $realPhoneOtp = $m[1];
        $wrongPhoneOtp = $realPhoneOtp === '000000' ? '111111' : '000000';

        for ($i = 1; $i <= 5; $i++) {
            $this->requested('POST', '/auth/phone/verify-otp', [
                'new_phone' => $newPhone, 'code' => $wrongPhoneOtp,
            ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('code');
            $this->assertSame($i, PhoneChangeOtp::where('user_id', $donor->id)->latest('id')->value('attempts'));
        }

        $this->requested('POST', '/auth/phone/verify-otp', [
            'new_phone' => $newPhone, 'code' => $realPhoneOtp,
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_donor_actions_never_leak_beneficiary_pii(): void
    {
        $donor = $this->user('restaurant', 'priv-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'priv-ben@example.test');
        $ben->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'high',
            'national_id' => '9876543210', 'phone_number' => '+967770001234',
            'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Privacy Check Food', 'description' => 'Desc',
            'original_quantity' => 6, 'unit' => 'meal', 'category_id' => $mealCat,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Market',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Secret Home 42',
            'notes' => 'Confidential medical condition', 'requested_quantity' => 2,
        ], $benToken)->assertCreated()->json('id');

        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        foreach ([
            ['PATCH', "/requests/{$reqId}/donor-confirm-handoff", []],
            ['POST', "/requests/{$reqId}/report-conflict", ['reason' => 'No show']],
            ['PATCH', "/requests/{$reqId}/donor-cancel", []],
        ] as [$method, $uri, $payload]) {
            $res = $this->requested($method, $uri, $payload, $donorToken)->assertOk();
            foreach (['beneficiary_name', 'beneficiary_phone', 'beneficiary_id', 'beneficiary_need_level', 'delivery_address', 'notes'] as $secretKey) {
                $res->assertJsonMissingPath($secretKey);
            }
        }
    }

    public function test_dual_confirmation_delivery_prevents_post_delivery_cancel_and_allows_beneficiary_confirm(): void
    {
        $donor = $this->user('restaurant', 'dual-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'dual-ben@example.test');
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');

        $vol = $this->user('volunteer', 'dual-vol@example.test');
        $volToken = $this->login($vol->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Dual Confirm Box', 'description' => 'Fresh',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCat,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Street 1',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Apt 3', 'requested_quantity' => 3,
        ], $benToken)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        $delId = $this->requested('POST', "/deliveries/{$reqId}/accept", [], $volToken)->assertCreated()->json('id');
        $this->verifyDeliveryStage($delId, $volToken, 'picked_up')->assertOk();
        $this->requested('PATCH', "/deliveries/{$delId}/status", ['status' => 'in_delivery'], $volToken)->assertOk();

        // Volunteer marks delivered awaiting beneficiary confirmation -> open conflict
        $this->requested('PATCH', "/deliveries/{$delId}/status", [
            'status' => 'delivered',
            'await_beneficiary_confirmation' => true,
        ], $volToken)->assertOk()->assertJsonPath('status', 'in_delivery');

        // Neither beneficiary NOR donor may cancel an already-delivered order (409)!
        $this->requested('PATCH', "/requests/{$reqId}/cancel", [], $benToken)->assertConflict();
        $this->requested('PATCH', "/requests/{$reqId}/donor-cancel", [], $donorToken)->assertConflict();

        // Beneficiary confirms receipt -> closes request & resolves conflict & updates food ledger!
        $this->requested('PATCH', "/requests/{$reqId}/receive", [
            'otp' => $this->receiptCode($reqId, 'beneficiary_delivery'),
            'received_quantity' => 3, 'final' => true,
        ], $benToken)->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('conflict_status', 'resolved');

        $food = Food::findOrFail($foodId);
        $this->assertSame('5.000', $food->original_quantity);
        $this->assertSame('2.000', $food->remaining_quantity);
        $this->assertSame('0.000', $food->reserved_quantity);
        $this->assertSame('3.000', $food->collected_quantity);
        $this->assertSame('3.000', $food->received_quantity);

        // Terminal conflict resolution guard: admin cannot revert completed request back to cancelled!
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('POST', "/admin/requests/{$reqId}/resolve-conflict", [
            'resolved_status' => 'cancelled',
            'reason' => 'Attempting to corrupt completed ledger',
        ], $adminToken)->assertConflict();
    }

    public function test_volunteer_reassignment_resets_request_status_and_purges_old_otp(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'reas-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'reas-ben@example.test');
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');
        $volA = $this->user('volunteer', 'reas-vol-a@example.test');
        $volAToken = $this->login($volA->email, 'original-secret')->assertOk()->json('token');
        $volB = $this->user('volunteer', 'reas-vol-b@example.test');
        $volBToken = $this->login($volB->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Reassign Meal', 'description' => 'Fresh',
            'original_quantity' => 4, 'unit' => 'meal', 'category_id' => $mealCat,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Zone 1',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'House 7', 'requested_quantity' => 2,
        ], $benToken)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        // Volunteer A claims delivery -> status in_progress & OTP issued for Volunteer A
        $this->requested('POST', "/deliveries/{$reqId}/accept", [], $volAToken)->assertCreated();
        $otpA = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $volAToken)->assertOk()->json('code');
        $this->assertDatabaseHas('handover_otps', ['request_id' => $reqId, 'recipient_user_id' => $volA->id]);

        // Admin reassigns to Volunteer B -> request reverts to accepted & Vol A's unverified OTP is deleted!
        $delBId = $this->requested('POST', "/admin/requests/{$reqId}/assign-volunteer", [
            'volunteer_id' => $volB->id, 'reassign' => true,
        ], $adminToken)->assertCreated()->json('id');

        $this->assertDatabaseHas('requests', ['id' => $reqId, 'status' => 'accepted']);
        $this->assertDatabaseMissing('handover_otps', ['request_id' => $reqId, 'recipient_user_id' => $volA->id]);
        $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $volAToken)->assertForbidden();

        // Volunteer B accepts -> gets fresh OTP; Vol A's old OTP cannot be verified
        $this->requested('POST', "/deliveries/{$delBId}/accept-assignment", [], $volBToken)->assertOk();
        $otpB = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $volBToken)->assertOk()->json('code');
        if ($otpA !== $otpB) {
            $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $otpA], $donorToken)
                ->assertUnprocessable();
        }
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $otpB], $donorToken)->assertOk();
    }

    public function test_security_image_url_xss_like_wildcards_csv_injection_collection_time_and_seeder_logins(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'sec-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $ben = $this->user('beneficiary', 'sec-ben@example.test');
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;

        // 1. Reject unsafe image_url schemes (XSS)
        foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', '//evil.test/x.png'] as $badUrl) {
            $this->requested('POST', '/food', [
                'title' => 'Unsafe Img', 'description' => 'Test', 'original_quantity' => 2, 'unit' => 'meal',
                'category_id' => $mealCat, 'expiry_datetime' => now()->addHours(5)->toIso8601String(),
                'location' => 'Center', 'image_url' => $badUrl,
            ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('image_url');
        }

        // 2. Accept safe https URL and create formula-prefixed title to test CSV neutralization
        $expiry = now()->addHours(4);
        $foodId = $this->requested('POST', '/food', [
            'title' => '=CMD|calc', 'description' => 'Safe description', 'original_quantity' => 4, 'unit' => 'meal',
            'category_id' => $mealCat, 'expiry_datetime' => $expiry->toIso8601String(),
            'location' => 'Center', 'image_url' => 'https://example.test/meal.jpg',
        ], $donorToken)->assertCreated()->json('id');

        // 3. LIKE wildcard `%` in search MUST NOT match unrelated records
        $this->requested('GET', '/food?q=%25', [], $benToken)->assertOk()->assertJsonCount(0);

        // 4. expected_collection_time after donation expiry MUST be rejected (422)
        $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'pickup', 'requested_quantity' => 2,
            'expected_collection_time' => $expiry->copy()->addHours(2)->toIso8601String(),
        ], $benToken)->assertUnprocessable()->assertJsonValidationErrors('expected_collection_time');

        // 5. CSV export MUST neutralize leading `=` formula while keeping valid phone numbers intact
        $csvRes = $this->requested('GET', '/admin/reports/donations?format=csv', [], $adminToken)->assertOk();
        $csvBody = $csvRes->streamedContent();
        $this->assertStringContainsString("'=CMD|calc", $csvBody);

        // 6. RBAC isolation: non-admin cannot access admin endpoints
        $this->requested('GET', '/admin/stats/overview', [], $donorToken)->assertForbidden();
        $this->requested('GET', '/admin/users/manage', [], $benToken)->assertForbidden();

        // 7. DatabaseSeeder demo accounts ALL log in cleanly (including restaurant@rescue.com!)
        $this->seed(DatabaseSeeder::class);
        foreach ([
            ['restaurant@rescue.com', 'password123', 'restaurant'],
            ['+967700000002', 'password123', 'restaurant'],
            ['beneficiary@rescue.com', 'password123', 'beneficiary'],
            ['volunteer@rescue.com', 'password123', 'volunteer'],
        ] as [$identifier, $password, $expectedRole]) {
            $loginRes = $this->requested('POST', '/auth/login', [
                'identifier' => $identifier,
                'password' => $password,
            ])->assertOk()->assertJsonPath('user.role', $expectedRole);

            if ($expectedRole === 'restaurant') {
                $this->requested('GET', '/food/mine', [], $loginRes->json('token'))->assertOk();
            }
        }
    }
}
