<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Delivery;
use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\FoodRequest;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\AccountStatusNotification;
use App\Notifications\PhoneChangeOtpNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RealTimeNotificationSystemTest extends TestCase
{
    private function makeUser(string $role, string $phone, ?string $email = null, string $name = 'Test User'): User
    {
        return User::create([
            'full_name' => $name,
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make('password123'),
            'role' => $role,
            'is_deleted' => false,
            'terms_accepted_at' => now(),
            'terms_version' => '1.0',
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function approvedDonor(string $phone = '+967700100001', string $email = 'donor-notif@example.test'): array
    {
        $donor = $this->makeUser('restaurant', $phone, $email, 'Al-Khair Kitchen');
        $donor->donorOrganization()->forceCreate([
            'org_name' => 'Al-Khair Kitchen',
            'donor_type' => 'restaurant',
            'commercial_lic' => 'CR-NOTIF-1',
            'address' => 'Sanaa, Hadda St',
            'latitude' => 15.35,
            'longitude' => 44.20,
            'contact_person' => 'Manager',
            'national_id' => '1000000100',
            'phone_number' => $phone,
            'email' => $email,
            'registration_document_path' => 'seed/doc.pdf',
            'identity_front_path' => 'seed/front.png',
            'identity_back_path' => 'seed/back.png',
            'review_status' => DonorOrganization::APPROVED,
            'is_active' => true,
            'workflow_version' => 1,
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);

        return [$donor, $this->token($donor)];
    }

    private function approvedBeneficiary(string $phone = '+967700100002', string $email = 'ben-notif@example.test'): array
    {
        $user = $this->makeUser('beneficiary', $phone, $email, 'Amal Family');
        $user->beneficiary()->forceCreate([
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Amal Family',
            'phone_number' => $phone,
            'address' => 'Sanaa, Zubairi St',
            'latitude' => 15.36,
            'longitude' => 44.21,
            'family_members_count' => 4,
            'priority_level' => 'high',
            'review_status' => Beneficiary::APPROVED,
            'is_verified' => true,
            'workflow_version' => 1,
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);

        return [$user, $this->token($user)];
    }

    private function approvedVolunteer(string $phone = '+967700100003', string $email = 'vol-notif@example.test', string $name = 'Tariq Volunteer'): array
    {
        $user = $this->makeUser('volunteer', $phone, $email, $name);
        $user->volunteer()->forceCreate([
            'full_name' => $name,
            'phone_number' => $phone,
            'address' => 'Sanaa Center',
            'latitude' => 15.355,
            'longitude' => 44.205,
            'vehicle_type' => 'car',
            'has_refrigeration' => true,
            'availability_status' => 'available',
            'review_status' => Volunteer::APPROVED,
            'workflow_version' => 1,
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ]);

        return [$user, $this->token($user)];
    }

    private function createFood(User $donor, array $overrides = []): Food
    {
        $cat = FoodCategory::where('meal_based', true)->first() ?? FoodCategory::first();

        return Food::create(array_merge([
            'user_id' => $donor->id,
            'title' => 'Hot Rice & Chicken',
            'description' => 'Fresh sealed meals',
            'quantity' => '10 meal',
            'original_quantity' => 10,
            'unit' => 'meal',
            'meal_equivalent' => 10,
            'category_id' => $cat?->category_id,
            'location' => 'Sanaa, Hadda St',
            'pickup_latitude' => 15.35,
            'pickup_longitude' => 44.20,
            'expiry_datetime' => now()->addHours(12),
            'status' => 'available',
        ], $overrides));
    }

    public function test_account_verification_approval_rejection_and_suspension_notifications_6_1(): void
    {
        Storage::fake('donor_documents');
        Storage::fake('beneficiary_documents');
        Storage::fake('volunteer_documents');

        $admin = $this->makeUser('admin', '+967700100000', 'admin@example.test', 'Admin');
        $adminToken = $this->token($admin);

        // 1. Donor rejection includes reason
        $donor = $this->makeUser('restaurant', '+967700100011', 'd1@example.test', 'Pending Donor');
        Storage::disk('donor_documents')->put('d/reg.pdf', 'pdf');
        Storage::disk('donor_documents')->put('d/f.png', 'png');
        Storage::disk('donor_documents')->put('d/b.png', 'png');
        $donor->donorOrganization()->forceCreate([
            'org_name' => 'Pending Kitchen',
            'donor_type' => 'restaurant',
            'commercial_lic' => 'CR-99',
            'address' => 'Main Road',
            'contact_person' => 'Owner',
            'national_id' => '99999999',
            'phone_number' => '+967700100011',
            'registration_document_path' => 'd/reg.pdf',
            'identity_front_path' => 'd/f.png',
            'identity_back_path' => 'd/b.png',
            'review_status' => DonorOrganization::PENDING,
            'is_active' => false,
            'workflow_version' => 1,
            'submitted_at' => now(),
        ]);

        $this->requested('PATCH', "/admin/donors/{$donor->id}/review", [
            'decision' => 'reject',
            'reason' => 'License scan is blurry, please upload a clear copy.',
            'version' => 1,
        ], $adminToken)->assertOk();

        $donorNotif = $donor->notifications()->latest()->first();
        $this->assertNotNull($donorNotif);
        $this->assertSame('donor_rejected', $donorNotif->data['type']);
        $this->assertStringContainsString('License scan is blurry', $donorNotif->data['message_en']);
        $this->assertSame('/restaurant/registration', $donorNotif->data['action_url']);

        // 2. Beneficiary rejection includes reason
        $ben = $this->makeUser('beneficiary', '+967700100012', 'b1@example.test', 'Pending Ben');
        Storage::disk('beneficiary_documents')->put('b/f.png', 'png');
        Storage::disk('beneficiary_documents')->put('b/b.png', 'png');
        $ben->beneficiary()->forceCreate([
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Pending Ben',
            'phone_number' => '+967700100012',
            'address' => 'Street 1',
            'family_members_count' => 3,
            'identity_front_path' => 'b/f.png',
            'identity_back_path' => 'b/b.png',
            'review_status' => Beneficiary::PENDING,
            'is_verified' => false,
            'workflow_version' => 1,
            'submitted_at' => now(),
        ]);

        $this->requested('PATCH', "/admin/beneficiaries/{$ben->id}/review", [
            'decision' => 'reject',
            'reason' => 'National ID back side unreadable.',
            'version' => 1,
        ], $adminToken)->assertOk();

        $benReject = $ben->notifications()->latest()->first();
        $this->assertSame('beneficiary_rejected', $benReject->data['type']);
        $this->assertStringContainsString('National ID back side unreadable', $benReject->data['message_en']);
        $this->assertSame('/beneficiary/registration', $benReject->data['action_url']);

        // 3. Volunteer approval notification
        $vol = $this->makeUser('volunteer', '+967700100014', 'v1@example.test', 'Pending Vol');
        Storage::disk('volunteer_documents')->put('v/f.png', 'png');
        Storage::disk('volunteer_documents')->put('v/b.png', 'png');
        $vol->volunteer()->forceCreate([
            'full_name' => 'Pending Vol',
            'phone_number' => '+967700100014',
            'address' => 'Street 2',
            'vehicle_type' => 'bicycle',
            'identity_front_path' => 'v/f.png',
            'identity_back_path' => 'v/b.png',
            'review_status' => Volunteer::PENDING,
            'workflow_version' => 1,
            'submitted_at' => now(),
        ]);

        $this->requested('PATCH', "/admin/volunteers/{$vol->id}/review", [
            'decision' => 'approve',
            'version' => 1,
        ], $adminToken)->assertOk();

        $volApprove = $vol->notifications()->latest()->first();
        $this->assertSame('volunteer_approved', $volApprove->data['type']);
        $this->assertSame('/volunteer', $volApprove->data['action_url']);

        // 4. Account suspension bug fix: suspending a user MUST send account_suspended (NOT account_reactivated)
        [$activeBen] = $this->approvedBeneficiary('+967700100013', 'b2@example.test');
        $this->requested('PATCH', "/admin/users/{$activeBen->id}/activation", [
            'active' => false,
            'reason' => 'Policy violation',
        ], $adminToken)->assertOk();

        $suspendedNotif = $activeBen->notifications()->latest()->first();
        $this->assertNotNull($suspendedNotif);
        $this->assertSame('account_suspended', $suspendedNotif->data['type']);
        $this->assertStringContainsString('Policy violation', $suspendedNotif->data['message_en']);

        $legacySuspended = new AccountStatusNotification('suspended', 'Audit hold');
        $this->assertSame('account_suspended', $legacySuspended->toDatabase($activeBen)['type']);

        // Reactivate beneficiary -> account_reactivated
        $this->requested('PATCH', "/admin/users/{$activeBen->id}/activation", ['active' => true], $adminToken)->assertOk();

        $types = $activeBen->notifications()->get()->pluck('data.type')->all();
        $this->assertContains('account_suspended', $types);
        $this->assertContains('account_reactivated', $types);
    }

    public function test_full_delivery_lifecycle_notifications_and_otp_security_6_2_to_6_5(): void
    {
        Event::fake([BroadcastNotificationCreated::class]);

        $admin = $this->makeUser('admin', '+967700100020', 'admin-life@example.test', 'Admin');
        $adminToken = $this->token($admin);
        [$donor, $donorToken] = $this->approvedDonor('+967700100021', 'donor-life@example.test');
        [$ben, $benToken] = $this->approvedBeneficiary('+967700100022', 'ben-life@example.test');
        [$vol1] = $this->approvedVolunteer('+967700100023', 'vol1-life@example.test', 'Vol One');
        [$vol2, $vol2Token] = $this->approvedVolunteer('+967700100024', 'vol2-life@example.test', 'Vol Two');

        $food = $this->createFood($donor);

        // Step 1: Beneficiary creates delivery request -> receives request_under_review (6.2)
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $food->id,
            'type' => 'delivery',
            'requested_quantity' => 3,
            'delivery_address' => 'Sanaa, Al-Tahrir Sq',
        ], $benToken)->assertCreated()->json('id');

        $this->assertContains('request_under_review', $ben->notifications()->get()->pluck('data.type')->all());

        // Step 2: Admin approves request -> beneficiary gets request_accepted AND donor gets donor_request_approved (6.2, 6.3 #1)
        $this->requested('PATCH', "/admin/requests/{$reqId}/accept", [], $adminToken)->assertOk();

        $this->assertContains('request_accepted', $ben->notifications()->get()->pluck('data.type')->all());
        $donorApproved = $donor->notifications()->get()->firstWhere('data.type', 'donor_request_approved');
        $this->assertNotNull($donorApproved);
        // Donor privacy invariant: no beneficiary name/phone leaked
        $this->assertStringNotContainsString('Amal Family', json_encode($donorApproved->data));
        $this->assertStringNotContainsString('+967700100022', json_encode($donorApproved->data));

        // Step 3: Admin assigns vol1 -> vol1 receives delivery_assigned with locations & deadline; donor & beneficiary notified (6.3 #2, 6.4, 6.5)
        $del1Id = $this->requested('POST', "/admin/requests/{$reqId}/assign-volunteer", [
            'volunteer_id' => $vol1->id,
        ], $adminToken)->assertCreated()->json('id');

        $vol1Assigned = $vol1->notifications()->get()->firstWhere('data.type', 'delivery_assigned');
        $this->assertNotNull($vol1Assigned);
        $this->assertSame($del1Id, $vol1Assigned->data['delivery_id']);
        $this->assertSame('Sanaa, Hadda St', $vol1Assigned->data['pickup_location']);
        $this->assertSame('Sanaa, Al-Tahrir Sq', $vol1Assigned->data['delivery_location']);
        $this->assertNotEmpty($vol1Assigned->data['acceptance_deadline_at']);
        $this->assertSame('/volunteer/mine', $vol1Assigned->data['action_url']);

        $this->assertContains('donor_volunteer_assigned', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('beneficiary_volunteer_assigned', $ben->notifications()->get()->pluck('data.type')->all());

        // Step 4: Admin reassigns to vol2 -> vol1 receives delivery_reassigned, vol2 receives delivery_assigned (6.4)
        $del2Id = $this->requested('POST', "/admin/requests/{$reqId}/assign-volunteer", [
            'volunteer_id' => $vol2->id,
            'reassign' => true,
        ], $adminToken)->assertCreated()->json('id');

        $this->assertContains('delivery_reassigned', $vol1->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_assigned', $vol2->notifications()->get()->pluck('data.type')->all());

        // Step 5: vol2 accepts assignment -> admin, donor, beneficiary notified AND handover OTP issued to vol2 + ready alert to donor (6.3 #3, 6.5)
        $this->requested('POST', "/deliveries/{$del2Id}/accept-assignment", [], $vol2Token)->assertOk();

        $this->assertContains('delivery_accepted', $admin->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_volunteer_accepted', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_volunteer_accepted', $ben->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('handover_otp_ready', $vol2->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('donor_handover_otp_ready', $donor->notifications()->get()->pluck('data.type')->all());

        // Retrieve handover OTP as vol2; verify donor is denied (403)
        $pickupOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $vol2Token)->assertOk()->json('code');
        $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $donorToken)->assertForbidden();

        // Step 6: Donor enters wrong OTP 3 times -> triggers admin security alert (6.6 D) WITHOUT exposing OTP
        $wrongOtp = $pickupOtp === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 3; $i++) {
            $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $wrongOtp], $donorToken)
                ->assertUnprocessable();
        }
        $otpAlert = $admin->notifications()->get()->firstWhere('data.type', 'otp_verification_failures');
        $this->assertNotNull($otpAlert);
        $this->assertSame(3, $otpAlert->data['attempts']);
        $this->assertStringNotContainsString($pickupOtp, json_encode($otpAlert->data));

        // Step 7: Donor verifies real handover OTP -> pickup notifications to donor/ben/vol2 AND final receipt OTP ready for beneficiary (6.2 #5, 6.5)
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $pickupOtp], $donorToken)->assertOk();

        $this->assertContains('delivery_picked_up', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_picked_up', $ben->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_picked_up', $vol2->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_receipt_otp_ready', $ben->notifications()->get()->pluck('data.type')->all());

        // Step 8: Volunteer marks in_delivery -> beneficiary & donor notified (6.5)
        $this->requested('PATCH', "/deliveries/{$del2Id}/status", ['status' => 'in_delivery'], $vol2Token)->assertOk();

        $this->assertContains('delivery_in_progress', $ben->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_in_progress', $donor->notifications()->get()->pluck('data.type')->all());

        // Re-sending identical status MUST NOT duplicate notification
        $inDeliveryCountBefore = $ben->notifications()->get()->where('data.type', 'delivery_in_progress')->count();
        $this->requested('PATCH', "/deliveries/{$del2Id}/status", ['status' => 'in_delivery'], $vol2Token)->assertOk();
        $this->assertSame($inDeliveryCountBefore, $ben->notifications()->get()->where('data.type', 'delivery_in_progress')->count());

        // Step 9: Beneficiary fetches final receipt OTP & volunteer confirms delivery -> completed notifications to all 3 parties (6.5)
        $deliveryOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $benToken)->assertOk()->json('code');
        $this->requested('POST', "/deliveries/{$del2Id}/confirm-delivery-otp", ['otp' => $deliveryOtp], $vol2Token)->assertOk();

        $this->assertContains('delivery_completed', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_completed', $ben->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('delivery_completed', $vol2->notifications()->get()->pluck('data.type')->all());

        // Verify raw OTPs NEVER leaked anywhere in notifications table or broadcast events
        $allNotificationData = DB::table('notifications')->pluck('data')->implode(' ');
        $this->assertStringNotContainsString($pickupOtp, $allNotificationData);
        $this->assertStringNotContainsString($deliveryOtp, $allNotificationData);

        Event::assertDispatched(BroadcastNotificationCreated::class, function (BroadcastNotificationCreated $event) use ($ben, $pickupOtp, $deliveryOtp) {
            $encoded = json_encode($event->data);
            $this->assertStringNotContainsString($pickupOtp, $encoded);
            $this->assertStringNotContainsString($deliveryOtp, $encoded);
            $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());

            return $event->notifiable->id === $ben->id && in_array('private-App.Models.User.'.$ben->id, $channels, true);
        });
    }

    public function test_self_pickup_and_direct_cancellation_notifications_without_volunteer_alerts(): void
    {
        [$donor, $donorToken] = $this->approvedDonor('+967700100031', 'donor-pick@example.test');
        [$ben, $benToken] = $this->approvedBeneficiary('+967700100032', 'ben-pick@example.test');
        [$vol] = $this->approvedVolunteer('+967700100033', 'vol-pick@example.test');

        $food = $this->createFood($donor);
        $reqId = $this->requested('POST', '/requests', ['food_id' => $food->id, 'type' => 'pickup', 'requested_quantity' => 2], $benToken)
            ->assertCreated()->json('id');

        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();
        $otp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $benToken)->assertOk()->json('code');
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $otp], $donorToken)->assertOk();

        $this->assertContains('self_pickup_completed', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('self_pickup_completed', $ben->notifications()->get()->pluck('data.type')->all());
        $this->assertSame(0, $vol->notifications()->count());

        // Direct donor cancellation of unreserved food with pending request notifies pending beneficiary
        $food2 = $this->createFood($donor, ['title' => 'Extra Pastries']);
        $this->requested('POST', '/requests', ['food_id' => $food2->id, 'type' => 'pickup', 'requested_quantity' => 1], $benToken)->assertCreated();
        $this->requested('DELETE', "/food/{$food2->id}", [], $donorToken)->assertOk();

        $this->assertContains('donation_cancelled', $ben->notifications()->get()->pluck('data.type')->all());
    }

    public function test_scheduled_operational_alerts_deduplication_and_expiration_6_3_6_4_6_6(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28T12:00:00Z'));

        $admin = $this->makeUser('admin', '+967700100040', 'admin-ops@example.test', 'Admin');
        [$donor] = $this->approvedDonor('+967700100041', 'donor-ops@example.test');
        [$ben] = $this->approvedBeneficiary('+967700100042', 'ben-ops@example.test');
        [$vol] = $this->approvedVolunteer('+967700100043', 'vol-ops@example.test');

        // A. Overdue urgent request (6.6 B)
        PlatformSetting::setValue('urgent_auto_approve_enabled', '0');
        PlatformSetting::setValue('urgent_expiry_threshold_hours', '6');
        PlatformSetting::setValue('urgent_admin_wait_minutes', '30');

        $urgentFood = $this->createFood($donor, ['title' => 'Urgent Soup', 'expiry_datetime' => now()->addHours(3)]);
        $overdueReq = FoodRequest::create([
            'food_id' => $urgentFood->id,
            'beneficiary_id' => $ben->id,
            'type' => 'pickup',
            'status' => 'pending',
            'requested_quantity' => 2,
            'unit' => 'meal',
        ]);
        DB::table('requests')->where('id', $overdueReq->id)->update(['created_at' => now()->subMinutes(45)]);

        // B. Expired volunteer acceptance deadline (6.4 & Phase 6)
        $delFood = $this->createFood($donor, ['title' => 'Bakery Box', 'expiry_datetime' => now()->addHours(20)]);
        $acceptedReq = FoodRequest::create([
            'food_id' => $delFood->id,
            'beneficiary_id' => $ben->id,
            'type' => 'delivery',
            'delivery_address' => 'Main St 10',
            'status' => 'accepted',
            'requested_quantity' => 2,
            'unit' => 'meal',
        ]);
        $expiredDelivery = Delivery::create([
            'request_id' => $acceptedReq->id,
            'volunteer_id' => $vol->id,
            'status' => 'awaiting_acceptance',
            'assigned_at' => now()->subMinutes(45),
            'acceptance_deadline_at' => now()->subMinutes(15),
        ]);

        // C. Delayed dual confirmation (6.6 D) & Stuck delivery (6.6 D)
        $stuckFood = $this->createFood($donor, ['title' => 'Salad Trays', 'expiry_datetime' => now()->addHours(20)]);
        $delayedReq = FoodRequest::create([
            'food_id' => $stuckFood->id,
            'beneficiary_id' => $ben->id,
            'type' => 'delivery',
            'delivery_address' => 'East Ave 5',
            'status' => 'in_progress',
            'requested_quantity' => 2,
            'unit' => 'meal',
            'donor_confirmed_at' => now()->subMinutes(50),
        ]);
        $stuckDelivery = Delivery::create([
            'request_id' => $delayedReq->id,
            'volunteer_id' => $vol->id,
            'status' => 'on_the_way',
            'assigned_at' => now()->subHours(3),
            'accepted_at' => now()->subHours(2),
        ]);
        DB::table('deliveries')->where('id', $stuckDelivery->id)->update(['updated_at' => now()->subHours(2)]);

        // Run monitor command TWICE to verify strict deduplication!
        $this->artisan('notifications:monitor-operations')->assertSuccessful();
        $this->artisan('notifications:monitor-operations')->assertSuccessful();

        $adminTypes = $admin->notifications()->get()->pluck('data.type')->all();
        $this->assertSame(1, collect($adminTypes)->filter(fn ($t) => $t === 'urgent_request_overdue')->count());
        $this->assertSame(1, collect($adminTypes)->filter(fn ($t) => $t === 'volunteer_acceptance_expired')->count());
        $this->assertSame(1, collect($adminTypes)->filter(fn ($t) => $t === 'dual_confirmation_delayed')->count());
        $this->assertSame(1, collect($adminTypes)->filter(fn ($t) => $t === 'delivery_stuck')->count());

        $this->assertSame('cancelled', $expiredDelivery->fresh()->status);
        $this->assertSame(1, $vol->notifications()->get()->where('data.type', 'delivery_deadline_expired')->count());

        // D. Auto-approval notifies admins + donor + beneficiary (6.6 C)
        PlatformSetting::setValue('urgent_auto_approve_enabled', '1');
        $this->artisan('matching:process-urgent')->assertSuccessful();

        $this->assertContains('urgent_request_auto_approved', $admin->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('donor_request_approved', $donor->notifications()->get()->pluck('data.type')->all());
        $this->assertContains('request_auto_approved', $ben->notifications()->get()->pluck('data.type')->all());

        // E. Expiration monitor notifies admin, donor, AND affected beneficiary on expiration (6.3 #5, 6.6 A)
        $expiringFood = $this->createFood($donor, ['title' => 'Expiring Bread', 'expiry_datetime' => now()->subMinute()]);
        $expReq = FoodRequest::create([
            'food_id' => $expiringFood->id,
            'beneficiary_id' => $ben->id,
            'type' => 'pickup',
            'status' => 'pending',
            'requested_quantity' => 1,
            'unit' => 'meal',
        ]);
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();

        $this->assertSame('cancelled', $expReq->fresh()->status);
        $this->assertSame(1, $donor->notifications()->get()->where('data.type', 'donation_expired')->where('data.food_id', $expiringFood->id)->count());
        $this->assertSame(1, $ben->notifications()->get()->where('data.type', 'donation_expired')->where('data.food_id', $expiringFood->id)->count());
    }

    public function test_rolled_back_operation_does_not_claim_an_event_or_broadcast(): void
    {
        Event::fake([BroadcastNotificationCreated::class]);
        $user = $this->user();
        $dispatcher = app(NotificationDispatcher::class);
        DB::beginTransaction();
        $dispatcher->send($user, new AccountStatusNotification(true), 'transaction-test');
        $this->assertSame(1, $user->notifications()->count());
        Event::assertNotDispatched(BroadcastNotificationCreated::class);
        DB::rollBack();
        $this->assertFalse($dispatcher->hasEvent('transaction-test'));
        $this->assertSame(0, $user->notifications()->count());
        $dispatcher->send($user, new AccountStatusNotification(true), 'transaction-test');
        $id = $user->notifications()->sole()->id;
        Event::assertDispatched(BroadcastNotificationCreated::class, fn ($event) => $event->notification->id === $id);
    }

    public function test_notification_privacy_pagination_offline_persistence_and_private_channel_auth(): void
    {
        [$benA, $tokenA] = $this->approvedBeneficiary('+967700100051', 'bena@example.test');
        [$benB, $tokenB] = $this->approvedBeneficiary('+967700100052', 'benb@example.test');

        $dispatcher = app(NotificationDispatcher::class);
        for ($i = 1; $i <= 5; $i++) {
            $dispatcher->send(
                $benA,
                new AccountStatusNotification(true),
                dedupeKey: "offline_test_notif_{$i}",
                eventType: 'test',
            );
        }
        // Duplicate dedupe key must be ignored
        $this->assertSame(0, $dispatcher->send(
            $benA,
            new AccountStatusNotification(true),
            dedupeKey: 'offline_test_notif_1',
            eventType: 'test',
        ));
        $this->assertSame(5, $benA->notifications()->count());

        // Pagination & filtering
        $page1 = $this->requested('GET', '/notifications?per_page=2&page=1&filter=unread', [], $tokenA)
            ->assertOk()
            ->assertJsonPath('unread_count', 5)
            ->assertJsonPath('total', 5)
            ->assertJsonPath('last_page', 3);

        $firstId = $page1->json('notifications.0.id');

        // User B CANNOT read or mark User A's notification
        $this->requested('GET', "/notifications/{$firstId}", [], $tokenB)->assertNotFound();
        $this->requested('PATCH', "/notifications/{$firstId}/read", [], $tokenB)->assertNotFound();

        // User A reads and marks single notification
        $this->requested('GET', "/notifications/{$firstId}", [], $tokenA)
            ->assertOk()
            ->assertJsonPath('id', $firstId);

        $this->requested('PATCH', "/notifications/{$firstId}/read", [], $tokenA)
            ->assertOk()
            ->assertJsonPath('unread_count', 4);

        $this->requested('GET', '/notifications?filter=read', [], $tokenA)
            ->assertOk()
            ->assertJsonPath('total', 1);

        // Notifications persist across logout and fresh login (offline persistence)
        $this->requested('POST', '/auth/logout', [], $tokenA)->assertOk();
        $freshTokenA = $this->requested('POST', '/auth/login', [
            'identifier' => '+967700100051',
            'password' => 'password123',
        ])->assertOk()->json('token');

        $this->requested('GET', '/notifications', [], $freshTokenA)
            ->assertOk()
            ->assertJsonPath('unread_count', 4)
            ->assertJsonPath('total', 5);

        // Private WebSocket broadcasting channel authorization (/api/broadcasting/auth) using real Reverb/PusherBroadcaster HMAC auth
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-reverb-app',
        ]);
        \Illuminate\Support\Facades\Broadcast::forgetDrivers();
        require base_path('routes/channels.php');

        $this->requested('POST', '/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.'.$benA->id,
            'socket_id' => '1234.5678',
        ])->assertUnauthorized();

        $this->requested('POST', '/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.'.$benA->id,
            'socket_id' => '1234.5678',
        ], $freshTokenA)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->requested('POST', '/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.'.$benB->id,
            'socket_id' => '1234.5678',
        ], $freshTokenA)->assertForbidden();

        // PhoneChangeOtpNotification must redact raw 6-digit code from WebSocket broadcast frames
        $phoneOtpNotif = new PhoneChangeOtpNotification('+967771234567', '987654');
        $broadcastData = $phoneOtpNotif->toBroadcast($benA)->data;
        $this->assertStringNotContainsString('987654', json_encode($broadcastData));
    }
}
