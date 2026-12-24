<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\HandoverOtp;
use App\Models\User;
use App\Models\Volunteer;
use App\Services\BeneficiaryRegistrationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BeneficiaryFunctionalRequirementsTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateBeneficiaryDocuments();
    }

    public function test_individual_beneficiary_full_end_to_end_journey(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'ben-ind-donor@example.test');
        $this->approvedOrganization($donor);
        $donor->donorOrganization()->update(['latitude' => 15.369445, 'longitude' => 44.191006]);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        // 1.1 - 1.3 Register individual beneficiary with geographic coordinates & front/back ID images
        $this->requested('POST', '/auth/register', [
            'name' => 'Amina Ali',
            'phone' => '+967771100101',
            'role' => 'beneficiary',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ] + $this->policyConsent())->assertCreated()->assertJsonMissingPath('token');

        $beneficiaryUser = User::where('phone', '+967771100101')->firstOrFail();

        $this->requested('POST', '/beneficiary/registration', [
            'identifier' => '+967771100101',
            'password' => 'Secret123!',
            'version' => 0,
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Amina Ali',
            'family_members_count' => 5,
            'national_id' => '9988776655',
            'phone_number' => '+967771100101',
            'address' => 'Al-Tahrir St, Sanaa',
            'latitude' => 15.370000,
            'longitude' => 44.192000,
        ] + $this->beneficiaryIdentityImages())->assertCreated()
            ->assertJsonPath('registration.review_status', Beneficiary::PENDING);

        $profile = $beneficiaryUser->beneficiary()->firstOrFail();
        $this->assertEquals(15.37, (float) $profile->latitude);
        $this->assertEquals(44.192, (float) $profile->longitude);
        $frontPath = $profile->identity_front_path;
        $backPath = $profile->identity_back_path;

        // Pending account cannot log in
        $this->login('+967771100101', 'Secret123!')->assertForbidden();

        // Admin reviews and approves
        $this->requested('PATCH', "/admin/beneficiaries/{$beneficiaryUser->id}/review", [
            'decision' => 'approve',
            'version' => 1,
        ], $adminToken)->assertOk()->assertJsonPath('registration.review_status', Beneficiary::APPROVED);

        $benToken = $this->login('+967771100101', 'Secret123!')->assertOk()->json('token');

        // Updating self-service address does NOT overwrite or delete identity documents
        $this->requested('PATCH', '/auth/me', ['address' => 'Updated Home Address'], $benToken)->assertOk();
        $profile->refresh();
        $this->assertSame('Updated Home Address', $profile->address);
        $this->assertSame($frontPath, $profile->identity_front_path);
        $this->assertSame($backPath, $profile->identity_back_path);
        Storage::disk(BeneficiaryRegistrationService::DISK)->assertExists([$frontPath, $backPath]);

        // Set daily limit for individual = 4 meals
        $this->requested('PUT', '/admin/beneficiary-limits/individual', ['daily_limit' => 4], $adminToken)->assertOk();

        // Check daily benefit summary via /auth/me and /beneficiary/summary
        $this->requested('GET', '/auth/me', [], $benToken)->assertOk()
            ->assertJsonPath('daily_benefit_summary.effective_limit', 4)
            ->assertJsonPath('daily_benefit_summary.consumed_today', 0)
            ->assertJsonPath('daily_benefit_summary.remaining_today', 4);

        // Create available meal donation near beneficiary
        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail();
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Warm Chicken Mandi',
            'description' => 'Freshly cooked meals',
            'original_quantity' => 6,
            'unit' => 'meal',
            'category_id' => $mealCat->category_id,
            'expiry_datetime' => now()->addHours(8)->toIso8601String(),
            'location' => 'Central Kitchen',
            'pickup_latitude' => 15.369445,
            'pickup_longitude' => 44.191006,
        ], $donorToken)->assertCreated()->json('id');

        // Browse with distance filter using registered beneficiary location
        $this->requested('GET', '/food?q=mandi&max_distance_km=5', [], $benToken)->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $foodId);

        // Cannot exceed daily limit (4 meals) even though 6 meals are available
        $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'type' => 'pickup',
            'requested_quantity' => 5,
        ], $benToken)->assertUnprocessable()->assertJsonValidationErrors('requested_quantity');

        // Submit valid self-collection request for 3 meals with notes
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'type' => 'pickup',
            'requested_quantity' => 3,
            'notes' => 'Will arrive in 20 minutes',
        ], $benToken)->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('notes', 'Will arrive in 20 minutes')
            ->assertJsonPath('can_cancel', true)
            ->json('id');

        // Remaining daily balance dropped to 1
        $this->requested('GET', '/beneficiary/summary', [], $benToken)->assertOk()
            ->assertJsonPath('daily_benefit_summary.consumed_today', 3)
            ->assertJsonPath('daily_benefit_summary.remaining_today', 1);

        // Donor approves -> OTP ready for self-collection
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        // Rating is rejected BEFORE completion
        $this->requested('POST', "/requests/{$reqId}/rate", ['rating' => 5], $benToken)->assertConflict();

        // Beneficiary reveals handover OTP, donor verifies it -> request completes
        $otp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $benToken)
            ->assertOk()->assertJsonPath('stage', 'donor_handover')->json('code');
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $otp], $donorToken)
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('tracking_stage', 'delivered_to_beneficiary');

        // Cancellation after completion is blocked
        $this->requested('PATCH', "/requests/{$reqId}/cancel", [], $benToken)->assertConflict();

        // Beneficiary submits 5-star rating (duplicate rejected)
        $this->requested('POST', "/requests/{$reqId}/rate", [
            'rating' => 5,
            'comment' => 'Warm and cleanly packaged!',
        ], $benToken)->assertCreated()->assertJsonPath('rating', 5);
        $this->requested('POST', "/requests/{$reqId}/rate", ['rating' => 4], $benToken)->assertConflict();

        // Beneficiary submits feedback to administrator
        $fbId = $this->requested('POST', '/beneficiary/feedback', [
            'subject' => 'Great pickup experience',
            'message' => 'Everything was smooth and well organized.',
            'request_id' => $reqId,
        ], $benToken)->assertCreated()->assertJsonPath('status', 'open')->json('id');

        // Admin sees rating, sees feedback, responds & resolves it
        $this->requested('GET', '/admin/ratings', [], $adminToken)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('average_rating', 5);
        $this->requested('GET', '/admin/feedback?status=open', [], $adminToken)->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $fbId);
        $this->requested('PATCH', "/admin/feedback/{$fbId}", [
            'status' => 'resolved',
            'admin_response' => 'Thank you for sharing your feedback!',
        ], $adminToken)->assertOk()->assertJsonPath('status', 'resolved');

        // Beneficiary sees admin response in their feedback history
        $this->requested('GET', '/beneficiary/feedback', [], $benToken)->assertOk()
            ->assertJsonPath('data.0.status', 'resolved')
            ->assertJsonPath('data.0.admin_response', 'Thank you for sharing your feedback!');
    }

    public function test_organization_beneficiary_delivery_otp_and_volunteer_rating_update(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'ben-org-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $volunteer = $this->user('volunteer', 'ben-org-vol@example.test');
        $volunteer->volunteer()->create([
            'vehicle_type' => 'car',
            'has_refrigeration' => true,
            'availability_status' => 'available',
            'review_status' => Volunteer::APPROVED,
        ]);
        $volToken = $this->login($volunteer->email, 'original-secret')->assertOk()->json('token');

        // Register organization beneficiary with registration_document + official_letter + responsible person IDs
        $this->requested('POST', '/auth/register', [
            'name' => 'Hope Relief Org',
            'phone' => '+967771100202',
            'role' => 'beneficiary',
            'password' => 'Secret123!',
            'password_confirmation' => 'Secret123!',
        ] + $this->policyConsent())->assertCreated();

        $orgUser = User::where('phone', '+967771100202')->firstOrFail();

        $this->requested('POST', '/beneficiary/registration', [
            'identifier' => '+967771100202',
            'password' => 'Secret123!',
            'version' => 0,
            'beneficiary_type' => Beneficiary::ORGANIZATION,
            'org_name' => 'Hope Relief Foundation',
            'license_number' => 'ORG-2026-88',
            'contact_person' => 'Khaled Mansour',
            'people_served' => 150,
            'national_id' => '5544332211',
            'phone_number' => '+967771100202',
            'address' => 'Haddah Rd, Building 9',
            'latitude' => 15.340000,
            'longitude' => 44.180000,
            'registration_document' => UploadedFile::fake()->createWithContent('license.pdf', self::PDF),
            'official_letter' => UploadedFile::fake()->createWithContent('letter.pdf', self::PDF),
        ] + $this->beneficiaryIdentityImages())->assertCreated()
            ->assertJsonPath('registration.review_status', Beneficiary::PENDING);

        // Admin inspects and downloads BOTH registration_document and official_letter; unauthorized gets 401/403
        $this->requested('GET', "/admin/beneficiaries/{$orgUser->id}", [], $adminToken)->assertOk()
            ->assertJsonPath('profile.org_name', 'Hope Relief Foundation')
            ->assertJsonPath('profile.people_served', 150)
            ->assertJsonPath('documents.registration_document', true)
            ->assertJsonPath('documents.official_letter', true);
        $this->requested('GET', "/admin/beneficiaries/{$orgUser->id}/documents/official_letter", [], $adminToken)
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->requested('GET', "/admin/beneficiaries/{$orgUser->id}/documents/official_letter", [], $donorToken)
            ->assertForbidden();

        // Admin approves organization
        $this->requested('PATCH', "/admin/beneficiaries/{$orgUser->id}/review", [
            'decision' => 'approve',
            'version' => 1,
        ], $adminToken)->assertOk();
        $orgToken = $this->login('+967771100202', 'Secret123!')->assertOk()->json('token');

        // Donor posts food
        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail();
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Community Rice Trays',
            'description' => 'Bulk meals for shelters',
            'original_quantity' => 20,
            'unit' => 'meal',
            'category_id' => $mealCat->category_id,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'East Kitchen',
        ], $donorToken)->assertCreated()->json('id');

        // Organization requests delivery with explicit delivery coordinates
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'type' => 'delivery',
            'requested_quantity' => 10,
            'delivery_address' => 'Shelter Gate 2, Haddah',
            'delivery_latitude' => 15.341111,
            'delivery_longitude' => 44.182222,
        ], $orgToken)->assertCreated()
            ->assertJsonPath('beneficiary_type', 'organization')
            ->assertJsonPath('delivery_latitude', 15.341111)
            ->assertJsonPath('delivery_longitude', 44.182222)
            ->json('id');

        // Donor request listing MUST NOT leak beneficiary delivery address or delivery coordinates!
        $donorList = $this->requested('GET', '/requests/restaurant', [], $donorToken)->assertOk();
        $donorList->assertJsonMissingPath('0.delivery_address')
            ->assertJsonMissingPath('0.delivery_latitude')
            ->assertJsonMissingPath('0.delivery_longitude')
            ->assertJsonMissingPath('0.beneficiary_phone');

        // Donor accepts request -> Volunteer accepts delivery -> Donor verifies volunteer pickup OTP
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();
        $deliveryId = $this->requested('POST', "/deliveries/{$reqId}/accept", [], $volToken)
            ->assertCreated()
            ->assertJsonPath('delivery_latitude', 15.341111)
            ->json('id');

        // Before pickup, beneficiary CANNOT view delivery receipt OTP yet (active stage belongs strictly to volunteer)
        $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $orgToken)->assertForbidden();

        // Volunteer views donor_handover OTP, donor confirms handover -> delivery becomes picked_up & beneficiary_delivery OTP auto-issued!
        $pickupOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $volToken)
            ->assertOk()->assertJsonPath('stage', 'donor_handover')->json('code');
        $this->requested('POST', "/requests/{$reqId}/confirm-handover-otp", ['otp' => $pickupOtp], $donorToken)->assertOk();

        // After donor handover confirmation, beneficiary cancellation MUST be rejected (409)!
        $this->requested('PATCH', "/requests/{$reqId}/cancel", [], $orgToken)->assertConflict();

        // Volunteer transitions to in_delivery
        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'in_delivery'], $volToken)
            ->assertOk()->assertJsonPath('status', 'in_delivery');

        // Beneficiary fetches their delivery-receipt OTP (donor & other users get 403)
        $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $donorToken)->assertForbidden();
        $deliveryOtp = $this->requested('GET', "/requests/{$reqId}/handover-otp", [], $orgToken)
            ->assertOk()
            ->assertJsonPath('stage', 'beneficiary_delivery')
            ->assertJsonPath('recipient_role', 'beneficiary')
            ->json('code');

        // Verify raw OTP is NOT leaked in notifications table
        $notificationsRaw = DB::table('notifications')->pluck('data')->implode(' ');
        $this->assertStringNotContainsString($deliveryOtp, $notificationsRaw);

        // Wrong OTP fails with 422 and persists attempt increment
        $wrongCode = $deliveryOtp === '111111' ? '222222' : '111111';
        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-delivery-otp", ['otp' => $wrongCode], $volToken)
            ->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->assertSame(1, HandoverOtp::where('request_id', $reqId)->where('stage', 'beneficiary_delivery')->value('attempts'));

        // Correct OTP completes delivery and request atomically!
        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-delivery-otp", ['otp' => $deliveryOtp], $volToken)
            ->assertOk()
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('request.status', 'completed')
            ->assertJsonPath('request.tracking_stage', 'delivered_to_beneficiary');

        // Reusing already-verified OTP fails with 409
        $this->requested('POST', "/deliveries/{$deliveryId}/confirm-delivery-otp", ['otp' => $deliveryOtp], $volToken)
            ->assertConflict();

        // Organization rates experience (4 stars) -> updates volunteer rating_avg to 4.00
        $this->requested('POST', "/requests/{$reqId}/rate", ['rating' => 4, 'comment' => 'Fast delivery'], $orgToken)
            ->assertCreated();
        $this->assertEquals(4.0, (float) $volunteer->volunteer()->first()->rating_avg);
    }

    public function test_distance_filtering_valid_donations_only_cancellation_guards_and_security(): void
    {
        $donor = $this->user('restaurant', 'dist-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben1 = $this->user('beneficiary', 'dist-ben1@example.test');
        $ben2 = $this->user('beneficiary', 'dist-ben2@example.test');
        $ben1Token = $this->login($ben1->email, 'original-secret')->assertOk()->json('token');
        $ben2Token = $this->login($ben2->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail();

        // Near food (~0.1 km from 15.3694, 44.1910)
        $nearFood = Food::create([
            'user_id' => $donor->id,
            'title' => 'Near Bakery Box',
            'description' => 'Warm bread nearby',
            'quantity' => '5 meal',
            'category_id' => $mealCat->category_id,
            'location' => 'Sanaa Center',
            'pickup_latitude' => 15.370000,
            'pickup_longitude' => 44.191500,
            'expiry_datetime' => now()->addHours(12),
            'status' => 'available',
        ]);

        // Far food (~200 km away in Taiz)
        $farFood = Food::create([
            'user_id' => $donor->id,
            'title' => 'Far City Meals',
            'description' => 'Distant location',
            'quantity' => '5 meal',
            'category_id' => $mealCat->category_id,
            'location' => 'Taiz',
            'pickup_latitude' => 13.578900,
            'pickup_longitude' => 44.021900,
            'expiry_datetime' => now()->addHours(12),
            'status' => 'available',
        ]);

        // Food with missing coordinates (must be excluded cleanly when max_distance_km is set)
        $noCoordsFood = Food::create([
            'user_id' => $donor->id,
            'title' => 'No Coords Donation',
            'description' => 'Missing map pin',
            'quantity' => '5 meal',
            'category_id' => $mealCat->category_id,
            'location' => 'Unknown',
            'expiry_datetime' => now()->addHours(12),
            'status' => 'available',
        ]);

        // Expired food (must NEVER appear on browse or be requestable!)
        $expiredFood = Food::create([
            'user_id' => $donor->id,
            'title' => 'Expired Stew',
            'description' => 'Already past expiry',
            'quantity' => '5 meal',
            'category_id' => $mealCat->category_id,
            'location' => 'Sanaa Center',
            'pickup_latitude' => 15.370000,
            'pickup_longitude' => 44.191500,
            'expiry_datetime' => now()->subMinute(),
            'status' => 'available',
        ]);

        // Distance filter within 10 km returns ONLY $nearFood
        $this->requested('GET', '/food?latitude=15.3694&longitude=44.1910&max_distance_km=10', [], $ben1Token)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $nearFood->id);

        // Distance filter within 300 km returns near first, then far (sorted nearest first), excludes no-coords & expired
        $this->requested('GET', '/food?latitude=15.3694&longitude=44.1910&max_distance_km=300', [], $ben1Token)
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $nearFood->id)
            ->assertJsonPath('1.id', $farFood->id);

        // Invalid coordinates return 422 cleanly
        $this->requested('GET', '/food?latitude=999&longitude=44&max_distance_km=10', [], $ben1Token)
            ->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->requested('GET', '/food?max_distance_km=10', [], $ben1Token)
            ->assertUnprocessable()->assertJsonValidationErrors('latitude');

        // Expired food is hidden from direct GET /food/{id} and rejected on POST /requests
        $this->requested('GET', "/food/{$expiredFood->id}", [], $ben1Token)->assertNotFound();
        $this->requested('POST', '/requests', [
            'food_id' => $expiredFood->id,
            'type' => 'pickup',
            'requested_quantity' => 1,
        ], $ben1Token)->assertStatus(400);

        // Cancellation guard: allowed before donor handoff, notifies donor, releases reserved qty
        $req1 = $this->requested('POST', '/requests', [
            'food_id' => $nearFood->id,
            'type' => 'pickup',
            'requested_quantity' => 2,
        ], $ben1Token)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$req1}/accept", [], $donorToken)->assertOk();
        $this->assertEquals(3.0, (float) $nearFood->fresh()->remaining_quantity);

        $this->requested('PATCH', "/requests/{$req1}/cancel", [], $ben1Token)
            ->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertEquals(5.0, (float) $nearFood->fresh()->remaining_quantity);
        $this->requested('GET', '/notifications', [], $donorToken)->assertOk()
            ->assertJsonFragment(['type' => 'request_cancelled']);

        // Cancellation BLOCKED after donor confirms handoff (even before completion!)
        $req2 = $this->requested('POST', '/requests', [
            'food_id' => $nearFood->id,
            'type' => 'pickup',
            'requested_quantity' => 2,
        ], $ben1Token)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$req2}/accept", [], $donorToken)->assertOk();
        $this->requested('PATCH', "/requests/{$req2}/donor-confirm-handoff", [], $donorToken)->assertOk();
        $this->requested('PATCH', "/requests/{$req2}/cancel", [], $ben1Token)->assertConflict();

        // Paginated /requests/mine returns metadata & daily_benefit_summary
        $this->requested('GET', '/requests/mine?paginate=1&per_page=1&page=1', [], $ben1Token)
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure(['data', 'current_page', 'last_page', 'total', 'daily_benefit_summary']);

        // IDOR & RBAC checks: ben2 cannot rate or link feedback to ben1's request, non-admin cannot access /admin/feedback or /admin/ratings
        $this->requested('POST', "/requests/{$req2}/rate", ['rating' => 5], $ben2Token)->assertForbidden();
        $this->requested('POST', '/beneficiary/feedback', [
            'subject' => 'IDOR attempt',
            'message' => 'Trying to reference another user request.',
            'request_id' => $req2,
        ], $ben2Token)->assertForbidden();
        $this->requested('GET', '/admin/feedback', [], $ben1Token)->assertForbidden();
        $this->requested('GET', '/admin/ratings', [], $donorToken)->assertForbidden();
    }

    public function test_delivery_otp_cross_request_isolation_lockout_and_validation_boundaries(): void
    {
        $donor = $this->user('restaurant', 'sec-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $vol = $this->user('volunteer', 'sec-vol@example.test');
        $vol->volunteer()->create(['vehicle_type' => 'car', 'availability_status' => 'available', 'review_status' => Volunteer::APPROVED]);
        $volToken = $this->login($vol->email, 'original-secret')->assertOk()->json('token');

        $ben1 = $this->user('beneficiary', 'sec-ben1@example.test');
        $ben2 = $this->user('beneficiary', 'sec-ben2@example.test');
        $ben1Token = $this->login($ben1->email, 'original-secret')->assertOk()->json('token');
        $ben2Token = $this->login($ben2->email, 'original-secret')->assertOk()->json('token');

        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail();
        $food = Food::create([
            'user_id' => $donor->id,
            'title' => 'Security Meals',
            'description' => 'Fresh meals',
            'quantity' => '10 meal',
            'category_id' => $mealCat->category_id,
            'location' => 'Center',
            'expiry_datetime' => now()->addHours(10),
            'status' => 'available',
        ]);

        // Two separate delivery requests
        $reqA = $this->requested('POST', '/requests', ['food_id' => $food->id, 'type' => 'delivery', 'requested_quantity' => 2, 'delivery_address' => 'Addr A'], $ben1Token)->assertCreated()->json('id');
        $reqB = $this->requested('POST', '/requests', ['food_id' => $food->id, 'type' => 'delivery', 'requested_quantity' => 2, 'delivery_address' => 'Addr B'], $ben2Token)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$reqA}/accept", [], $donorToken)->assertOk();
        $this->requested('PATCH', "/requests/{$reqB}/accept", [], $donorToken)->assertOk();

        $delA = $this->requested('POST', "/deliveries/{$reqA}/accept", [], $volToken)->assertCreated()->json('id');
        $delB = $this->requested('POST', "/deliveries/{$reqB}/accept", [], $volToken)->assertCreated()->json('id');
        $this->requested('PATCH', "/deliveries/{$delA}/status", ['status' => 'picked_up'], $volToken)->assertOk();
        $this->requested('PATCH', "/deliveries/{$delB}/status", ['status' => 'picked_up'], $volToken)->assertOk();

        $otpA = $this->requested('GET', "/requests/{$reqA}/handover-otp", [], $ben1Token)->assertOk()->json('code');
        $otpB = $this->requested('GET', "/requests/{$reqB}/handover-otp", [], $ben2Token)->assertOk()->json('code');

        // Cross-request OTP MUST fail!
        if ($otpA !== $otpB) {
            $this->requested('POST', "/deliveries/{$delB}/confirm-delivery-otp", ['otp' => $otpA], $volToken)
                ->assertUnprocessable()->assertJsonValidationErrors('otp');
        }

        // 5 invalid attempts on Delivery A trigger lockout!
        $wrong = $otpA === '000000' ? '999999' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->requested('POST', "/deliveries/{$delA}/confirm-delivery-otp", ['otp' => $wrong], $volToken)
                ->assertUnprocessable()->assertJsonValidationErrors('otp');
        }
        // Even the real OTP is now rejected because attempts >= 5!
        $this->requested('POST', "/deliveries/{$delA}/confirm-delivery-otp", ['otp' => $otpA], $volToken)
            ->assertUnprocessable()
            ->assertJsonPath('errors.otp.0', 'Too many invalid OTP attempts. Ask the beneficiary to refresh the code.');

        // Complete Delivery B with valid OTP, then verify rating & feedback validation boundaries
        $this->requested('POST', "/deliveries/{$delB}/confirm-delivery-otp", ['otp' => $otpB], $volToken)->assertOk();
        $this->requested('POST', "/requests/{$reqB}/rate", ['rating' => 0], $ben2Token)->assertUnprocessable();
        $this->requested('POST', "/requests/{$reqB}/rate", ['rating' => 6], $ben2Token)->assertUnprocessable();
        $this->requested('POST', '/beneficiary/feedback', ['subject' => 'ab', 'message' => 'ok'], $ben2Token)
            ->assertUnprocessable()->assertJsonValidationErrors(['subject', 'message']);
    }
}
