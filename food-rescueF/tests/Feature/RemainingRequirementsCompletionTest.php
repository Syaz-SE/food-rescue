<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Delivery;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\VolunteerRegistrationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RemainingRequirementsCompletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rem-vol-docs-' . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        Storage::set(
            VolunteerRegistrationService::DISK,
            Storage::build(array_replace(config('filesystems.disks.' . VolunteerRegistrationService::DISK), ['root' => $root]))
        );
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($root));
    }

    public function test_password_recovery_via_otp_with_lockout_and_token_revocation(): void
    {
        $user = $this->user('beneficiary', 'recover@example.test');
        $oldToken = $this->login($user->phone, 'original-secret')->assertOk()->json('token');

        $this->requested('POST', '/auth/password/request-otp', ['identifier' => $user->phone])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonMissingPath('code');

        $notif = $user->notifications()->get()->first(fn ($n) => ($n->data['type'] ?? null) === 'password_reset_otp');
        $this->assertNotNull($notif);
        preg_match('/:\s*(\d{6})\z/', (string) $notif->data['message_en'], $m);
        $realCode = $m[1];
        $wrongCode = $realCode === '111111' ? '222222' : '111111';

        for ($i = 0; $i < 5; $i++) {
            $this->requested('POST', '/auth/password/reset', [
                'identifier' => $user->phone,
                'code' => $wrongCode,
                'password' => 'new-secret-123',
                'password_confirmation' => 'new-secret-123',
            ])->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->requested('POST', '/auth/password/reset', [
            'identifier' => $user->phone,
            'code' => $realCode,
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->requested('POST', '/auth/password/request-otp', ['identifier' => $user->email])->assertOk();
        $freshNotif = $user->notifications()->get()->first(fn ($n) => ($n->data['channel'] ?? null) === 'email');
        preg_match('/:\s*(\d{6})\z/', (string) $freshNotif->data['message_en'], $m2);
        $freshCode = $m2[1];

        $this->requested('POST', '/auth/password/reset', [
            'identifier' => $user->email,
            'code' => $freshCode,
            'password' => 'new-secret-456',
            'password_confirmation' => 'new-secret-456',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->login($user->phone, 'original-secret')->assertUnauthorized();
        $this->requested('GET', '/auth/me', [], $oldToken)->assertUnauthorized();
        $this->login($user->phone, 'new-secret-456')->assertOk();
    }

    public function test_donor_pickup_otp_volunteer_details_route_snapshot_history_and_audit_trail(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        $donor = $this->user('restaurant', 'pickup-otp-donor@example.test');
        $this->approvedOrganization($donor);
        $donor->donorOrganization()->update(['latitude' => 15.3547, 'longitude' => 44.2066, 'phone_number' => '+967771112233']);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'pickup-otp-ben@example.test');
        $ben->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'priority_level' => 'high',
            'phone_number' => '+967772223344',
            'address' => 'Al-Zubairi St',
            'latitude' => 15.3694,
            'longitude' => 44.1910,
            'review_status' => Beneficiary::APPROVED,
            'is_verified' => true,
        ]);
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');

        $volPhone = '+967773334455';
        $this->requested('POST', '/auth/register', [
            'name' => 'Cap Volunteer',
            'phone' => $volPhone,
            'role' => 'volunteer',
            'password' => 'vol-cap-pass',
            'password_confirmation' => 'vol-cap-pass',
        ] + $this->policyConsent())->assertCreated();
        $vol = User::where('phone', $volPhone)->firstOrFail();

        $sub = $this->requested('POST', '/volunteer/registration', [
            'identifier' => $volPhone,
            'password' => 'vol-cap-pass',
            'version' => 0,
            'full_name' => 'Cap Volunteer',
            'national_id' => '9988776655',
            'phone_number' => $volPhone,
            'address' => 'Sanaa Center',
            'latitude' => 15.36,
            'longitude' => 44.20,
            'vehicle_type' => 'Van',
            'vehicle_capacity' => 40,
            'has_refrigeration' => true,
            'license_number' => 'DL-40',
            'driving_license' => $this->beneficiaryIdentityImages()['identity_front'],
        ] + $this->beneficiaryIdentityImages())->assertCreated();

        $this->requested('PATCH', "/admin/volunteers/{$vol->id}/review", [
            'decision' => 'approve',
            'version' => $sub->json('registration.version'),
        ], $adminToken)->assertOk()->assertJsonPath('profile.vehicle_capacity', 40);

        $volToken = $this->requested('POST', '/auth/login', [
            'identifier' => $volPhone,
            'password' => 'vol-cap-pass',
        ])->assertOk()->assertJsonPath('user.profile.vehicle_capacity', 40)->json('token');

        $foodRes = $this->requested('POST', '/food', [
            'title' => 'Cooked Rice Trays',
            'description' => 'Fresh meals',
            'original_quantity' => 10,
            'unit' => 'meal',
            'location' => 'Main Kitchen',
            'pickup_latitude' => 15.3547,
            'pickup_longitude' => 44.2066,
            'expiry_datetime' => now()->addHours(12)->toIso8601String(),
        ], $donorToken)->assertCreated();
        $foodId = $foodRes->json('id');
        $this->assertTrue($foodRes->json('quantity_ledger.is_balanced'));
        $this->assertSame('available', $foodRes->json('unified_status'));

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'type' => 'delivery',
            'delivery_address' => 'Al-Zubairi St',
            'delivery_latitude' => 15.3694,
            'delivery_longitude' => 44.1910,
            'requested_quantity' => 4,
        ], $benToken)->assertCreated()->json('id');

        $this->requested('PATCH', "/admin/requests/{$reqId}/accept", [], $adminToken)->assertOk();
        $this->assertTrue($donor->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'donor_request_approved'));

        $assigned = $this->requested('POST', "/admin/requests/{$reqId}/assign-volunteer", [
            'volunteer_id' => $vol->id,
        ], $adminToken)->assertCreated();
        $deliveryId = $assigned->json('id');
        $this->assertNotNull($assigned->json('acceptance_deadline_at'));
        $this->assertEquals(15.3547, $assigned->json('pickup_latitude'));
        $this->assertEquals(15.3694, $assigned->json('delivery_latitude'));
        $this->assertNotNull($assigned->json('route_distance_km'));
        $this->assertTrue($donor->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'donor_volunteer_assigned'));

        $preAccept = $this->requested('GET', '/deliveries/mine', [], $volToken)->assertOk()->json('0');
        $this->assertNull($preAccept['donor_phone']);
        $this->assertNull($preAccept['beneficiary_phone']);
        $this->assertNull($preAccept['request']['beneficiary_phone']);
        $this->assertNull($preAccept['request']['delivery_address']);
        $this->assertNull($preAccept['delivery_latitude']);

        $acceptedDel = $this->requested('POST', "/deliveries/{$deliveryId}/accept-assignment", [], $volToken)->assertOk();
        $this->assertSame('+967771112233', $acceptedDel->json('donor_phone'));
        $this->assertSame('+967772223344', $acceptedDel->json('beneficiary_phone'));
        $this->assertTrue($acceptedDel->json('can_verify_pickup_otp'));

        $this->requested('GET', "/requests/{$reqId}/donor-pickup-otp", [], $volToken)->assertForbidden();
        $this->requested('GET', "/requests/{$reqId}/donor-pickup-otp", [], $benToken)->assertForbidden();
        $pickupOtp = $this->requested('GET', "/requests/{$reqId}/donor-pickup-otp", [], $donorToken)
            ->assertOk()
            ->assertJsonPath('stage', 'donor_pickup')
            ->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pickupOtp);

        $wrong = $pickupOtp === '111111' ? '222222' : '111111';
        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-pickup-otp", ['otp' => $wrong], $volToken)
            ->assertUnprocessable()->assertJsonValidationErrors('otp');

        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-pickup-otp", ['otp' => $pickupOtp], $volToken)
            ->assertOk()->assertJsonPath('status', 'picked_up');
        $food = Food::findOrFail($foodId);
        $this->assertSame('4.000', $food->collected_quantity);
        $this->assertTrue($food->quantityLedger()['is_balanced']);
        $this->assertSame(4.0, $food->quantityLedger()['picked_up']);
        $this->assertSame(0.0, $food->quantityLedger()['reserved']);
        $this->assertTrue($ben->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'delivery_picked_up'));

        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'in_delivery'], $volToken)->assertOk();
        $this->assertTrue($ben->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'delivery_in_progress'));
        $this->assertTrue($donor->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'delivery_in_progress'));

        $deliveryOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $benToken)->assertOk()->json('code');
        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-delivery-otp", ['otp' => $deliveryOtp], $volToken)
            ->assertOk()->assertJsonPath('status', 'delivered');

        $this->requested('GET', '/deliveries/mine?history=1', [], $volToken)
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.status', 'delivered');

        $history = $this->requested('GET', "/requests/{$reqId}/history", [], $adminToken)->assertOk()->json('history');
        $events = collect($history)->pluck('event_type')->all();
        $this->assertContains('created', $events);
        $this->assertContains('accepted', $events);
        $this->assertContains('volunteer_assigned', $events);
        $this->assertContains('volunteer_accepted', $events);
        $this->assertContains('pickup_otp_verified', $events);
        $this->assertContains('in_delivery', $events);
        $this->assertContains('delivery_otp_verified', $events);

        $this->requested('GET', "/admin/requests/{$reqId}", [], $adminToken)
            ->assertOk()->assertJsonStructure(['status_history' => [['event_type', 'to_status', 'actor_role', 'created_at']]]);
    }

    public function test_matching_weights_partial_rematch_reminders_deadline_guard_and_rescued_stats(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $adminUser = User::where('role', 'admin')->firstOrFail();

        $donor = $this->user('restaurant', 'auto-donor@example.test');
        $this->approvedOrganization($donor);

        $ben1 = $this->user('beneficiary', 'auto-ben1@example.test');
        $ben1->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'high',
            'latitude' => 24.01, 'longitude' => 46.01, 'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);
        $ben2 = $this->user('beneficiary', 'auto-ben2@example.test');
        $ben2->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'medium',
            'latitude' => 24.02, 'longitude' => 46.02, 'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);

        $normalFood = Food::create([
            'user_id' => $donor->id, 'title' => 'Normal Pantry Box', 'description' => 'Meals',
            'quantity' => '10 meal', 'original_quantity' => 10, 'unit' => 'meal', 'location' => 'Center', 'status' => 'available',
            'expiry_datetime' => now()->addHours(48),
        ]);
        $req1 = FoodRequest::create([
            'food_id' => $normalFood->id, 'beneficiary_id' => $ben1->id, 'type' => 'pickup',
            'status' => 'pending', 'requested_quantity' => 4, 'unit' => 'meal', 'beneficiary_type' => 'individual',
        ]);
        $req2 = FoodRequest::create([
            'food_id' => $normalFood->id, 'beneficiary_id' => $ben2->id, 'type' => 'pickup',
            'status' => 'pending', 'requested_quantity' => 4, 'unit' => 'meal', 'beneficiary_type' => 'individual',
        ]);
        FoodRequest::whereKey($req1->id)->update(['created_at' => now()->subMinutes(90)]);

        $recs = $this->requested('GET', "/admin/matching/foods/{$normalFood->id}", [], $adminToken)
            ->assertOk()->json('recommendations');
        $this->assertSame(35, $recs[0]['reasons']['expiration_urgency']['weight_pct']);
        $this->assertSame(30, $recs[0]['reasons']['need_level']['weight_pct']);
        $this->assertSame(25, $recs[0]['reasons']['distance']['weight_pct']);
        $this->assertSame(10, $recs[0]['reasons']['quantity_and_seniority']['weight_pct']);

        $this->artisan('matching:process-reminders')->assertSuccessful();
        $this->assertSame('pending', $req1->fresh()->status);
        $this->assertSame(1, $req1->fresh()->admin_reminder_count);
        $this->assertTrue($adminUser->notifications()->get()->contains(fn ($n) => ($n->data['type'] ?? null) === 'delayed_request_reminder'));

        $acceptRes = $this->requested('POST', "/admin/matching/{$recs[0]['id']}/accept", [], $adminToken)->assertOk();
        $this->assertCount(1, $acceptRes->json('remaining_recommendations'));
        $this->assertSame($req2->id, $acceptRes->json('remaining_recommendations.0.request_id'));

        // Volunteer acceptance deadline guard + operational monitor expiry
        $vol1 = $this->user('volunteer', 'timeout-vol1@example.test');
        $vol1Token = $this->login($vol1->email, 'original-secret')->assertOk()->json('token');

        $delReq = FoodRequest::create([
            'food_id' => $normalFood->id, 'beneficiary_id' => $ben2->id, 'type' => 'delivery',
            'delivery_address' => 'Road 9', 'status' => 'accepted', 'requested_quantity' => 2,
            'unit' => 'meal', 'beneficiary_type' => 'individual',
        ]);
        $delId = $this->requested('POST', "/admin/requests/{$delReq->id}/assign-volunteer", [
            'volunteer_id' => $vol1->id,
        ], $adminToken)->assertCreated()->json('id');

        Delivery::whereKey($delId)->update(['acceptance_deadline_at' => now()->subMinute()]);
        $this->requested('POST', "/deliveries/{$delId}/accept-assignment", [], $vol1Token)->assertConflict();
        $this->artisan('notifications:monitor-operations')->assertSuccessful();
        $this->assertSame('cancelled', Delivery::findOrFail($delId)->status);

        // Rescued vs Expired stats
        Food::create([
            'user_id' => $donor->id, 'title' => 'Expired Bread', 'description' => 'Old',
            'quantity' => '6 meal', 'original_quantity' => 6, 'unit' => 'meal', 'location' => 'Center', 'status' => 'available',
            'expiry_datetime' => now()->subMinute(),
        ]);
        $stats = $this->requested('GET', '/admin/stats/comprehensive', [], $adminToken)->assertOk();
        $this->assertEquals(6.0, $stats->json('rescued_vs_expired.expired_meals'));
        $this->assertSame(1, $stats->json('rescued_vs_expired.expired_donations'));
    }
}
