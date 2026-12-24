<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use App\Services\DonorOrganizationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DonorFunctionalRequirementsTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'donor-req-docs-' . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        Storage::set(
            DonorOrganizationService::DISK,
            Storage::build(array_replace(config('filesystems.disks.' . DonorOrganizationService::DISK), ['root' => $root]))
        );
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($root));
    }

    public function test_workflow_1_and_2_registration_with_geo_and_donation_creation_rules(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        // Workflow 1 (Reqs 1.1–1.4): Donor registration with geographic location, CR doc, national ID & front/back images
        $donorPhone = '+967774100100';
        $this->requested('POST', '/auth/register', [
            'name' => 'Al-Barakah Bakery',
            'phone' => $donorPhone,
            'role' => 'restaurant',
            'password' => 'donor-secret-1',
            'password_confirmation' => 'donor-secret-1',
        ] + $this->policyConsent())->assertCreated();

        $donor = User::where('phone', $donorPhone)->firstOrFail();
        $png = base64_decode(self::PNG);
        $sub = $this->post('/api/donor/registration', [
            'identifier' => $donorPhone,
            'password' => 'donor-secret-1',
            'version' => 0,
            'org_name' => 'Al-Barakah Bakery',
            'donor_type' => 'bakery',
            'commercial_lic' => 'CR-551100',
            'address' => 'Sanaa - Al-Zubairi St',
            'latitude' => '15.354722',
            'longitude' => '44.206667',
            'location_confirmed' => '1',
            'contact_person' => 'Omar Nasser',
            'national_id' => '9988776655',
            'phone_number' => $donorPhone,
            'registration_document' => UploadedFile::fake()->createWithContent('cr.pdf', self::PDF)->mimeType('application/pdf'),
            'identity_front' => UploadedFile::fake()->createWithContent('front.png', $png)->mimeType('image/png'),
            'identity_back' => UploadedFile::fake()->createWithContent('back.png', $png)->mimeType('image/png'),
        ], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('organization.latitude', '15.354722')
            ->assertJsonPath('organization.longitude', '44.206667')
            ->assertJsonPath('organization.national_id', '9988776655')
            ->assertJsonPath('organization.documents.registration_document', true)
            ->assertJsonPath('organization.documents.identity_front', true)
            ->assertJsonPath('organization.documents.identity_back', true);

        $this->requested('PATCH', '/admin/donors/' . $donor->id . '/review', [
            'decision' => 'approve',
            'version' => $sub->json('registration.version'),
        ], $adminToken)->assertOk();

        $donorToken = $this->requested('POST', '/auth/login', [
            'identifier' => $donorPhone,
            'password' => 'donor-secret-1',
        ])->assertOk()->json('token');

        $mealCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $dryCategory = FoodCategory::where('meal_based', false)->firstOrFail()->category_id;

        // Req 2.4: Missing, invalid, and past expiration datetimes MUST be rejected on creation
        $this->requested('POST', '/food', [
            'title' => 'No Expiry Meal', 'description' => 'Missing expiry',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCategory, 'location' => 'Zubairi St',
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('expiry_datetime');

        $this->requested('POST', '/food', [
            'title' => 'Bad Date Meal', 'description' => 'Invalid expiry',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => 'not-a-date', 'location' => 'Zubairi St',
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('expiry_datetime');

        $this->requested('POST', '/food', [
            'title' => 'Past Meal', 'description' => 'Past expiry',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->subMinutes(5)->toIso8601String(), 'location' => 'Zubairi St',
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('expiry_datetime');

        // Req 2.3: Ready-made meals enforce whole meals
        $this->requested('POST', '/food', [
            'title' => 'Ready Meals Wrong Unit', 'description' => 'Invalid unit',
            'original_quantity' => 4, 'unit' => 'kg', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(8)->toIso8601String(), 'location' => 'Zubairi St',
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('original_quantity');

        // Req 2.2, 2.3, 2.5: Valid ready-made meal donation with map coordinates
        $mealFoodId = $this->requested('POST', '/food', [
            'title' => 'Hot Chicken Rice', 'description' => 'Ready meals for 2 persons each',
            'original_quantity' => 8, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Sanaa - Al-Zubairi St',
            'pickup_latitude' => 15.354722, 'pickup_longitude' => 44.206667,
        ], $donorToken)->assertCreated()
            ->assertJsonPath('meal_equivalent', 8)
            ->assertJsonPath('pickup_latitude', 15.354722)
            ->assertJsonPath('pickup_longitude', 44.206667)
            ->json('id');

        // Req 2.3: Valid uncooked food donation with explicit donor-entered equivalent meals
        $uncookedId = $this->requested('POST', '/food', [
            'title' => 'Uncooked Basmati Rice', 'description' => 'Dry sealed bags',
            'original_quantity' => 10, 'unit' => 'kg', 'meal_equivalent' => 25,
            'category_id' => $dryCategory,
            'expiry_datetime' => now()->addDays(5)->toIso8601String(),
            'location' => 'Warehouse 2',
        ], $donorToken)->assertCreated()
            ->assertJsonPath('original_quantity', '10.000')
            ->assertJsonPath('unit', 'kg')
            ->assertJsonPath('meal_equivalent', 25)
            ->json('id');

        // Req 2.1: Dashboard exposes all 5 quantity indicators accurately
        $this->requested('GET', '/food/mine', [], $donorToken)->assertOk()
            ->assertJsonFragment([
                'id' => $mealFoodId,
                'original_quantity' => '8.000',
                'remaining_quantity' => '8.000',
                'reserved_quantity' => '0.000',
                'collected_quantity' => '0.000',
                'received_quantity' => '0.000',
                'delivered_quantity' => '0.000',
                'can_edit' => true,
                'can_direct_cancel' => true,
            ])
            ->assertJsonFragment(['id' => $uncookedId, 'meal_equivalent' => 25]);
    }

    public function test_workflow_3_strict_edit_and_cancellation_request_for_reserved_donations(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'cancel-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $ben = $this->user('beneficiary', 'cancel-ben@example.test');
        $benToken = $this->login($ben->email, 'original-secret')->assertOk()->json('token');
        $mealCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;

        // Case 1: Unreserved donation -> can edit AND can cancel directly
        $unreservedId = $this->requested('POST', '/food', [
            'title' => 'Editable Meals', 'description' => 'Fresh',
            'original_quantity' => 6, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Main St',
        ], $donorToken)->assertCreated()->json('id');

        $this->requested('PUT', "/food/{$unreservedId}", [
            'title' => 'Edited Meals', 'description' => 'Still unreserved',
            'original_quantity' => 8, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Main St',
        ], $donorToken)->assertOk()->assertJsonPath('title', 'Edited Meals')->assertJsonPath('original_quantity', '8.000');

        $this->requested('DELETE', "/food/{$unreservedId}", [], $donorToken)->assertOk();
        $this->assertSame('cancelled', Food::findOrFail($unreservedId)->status);

        // Case 2: Partially reserved donation -> direct edit BLOCKED (Req 2.6) & direct cancel BLOCKED (Req 2.7)
        $reservedFoodId = $this->requested('POST', '/food', [
            'title' => 'Reserved Catering', 'description' => '10 meals',
            'original_quantity' => 10, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Main St',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $reservedFoodId, 'type' => 'pickup', 'requested_quantity' => 4,
        ], $benToken)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        // Direct edit rejected by backend even if frontend bypassed (409)
        $this->requested('PUT', "/food/{$reservedFoodId}", [
            'title' => 'Hacked Title', 'description' => 'Should fail',
            'original_quantity' => 10, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(12)->toIso8601String(), 'location' => 'Main St',
        ], $donorToken)->assertConflict();

        // Direct cancellation rejected by backend (409)
        $this->requested('DELETE', "/food/{$reservedFoodId}", [], $donorToken)->assertConflict();

        // Donor submits cancellation request to administrator
        $crId = $this->requested('POST', "/food/{$reservedFoodId}/cancellation-request", [
            'reason' => 'Kitchen power outage, only 4 reserved meals remain safe',
        ], $donorToken)->assertCreated()->assertJsonPath('status', 'pending')->json('id');

        // Duplicate pending cancellation request is rejected
        $this->requested('POST', "/food/{$reservedFoodId}/cancellation-request", [
            'reason' => 'Duplicate',
        ], $donorToken)->assertConflict();

        // Admin receives notification & sees pending cancellation request
        $this->requested('GET', '/notifications', [], $adminToken)->assertOk()
            ->assertJsonFragment(['type' => 'donation_cancellation_requested']);
        $this->requested('GET', '/admin/cancellation-requests?status=pending', [], $adminToken)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $crId);

        // Admin approves cancelling only the unreserved portion (preserving the 4 reserved meals!)
        $this->requested('PATCH', "/admin/cancellation-requests/{$crId}/review", [
            'decision' => 'approve_available_only',
            'reason' => 'Preserving existing 4-meal reservation',
        ], $adminToken)->assertOk()
            ->assertJsonPath('cancellation_request.status', 'approved_available_only')
            ->assertJsonPath('food.remaining_quantity', '0.000')
            ->assertJsonPath('food.reserved_quantity', '4.000');

        // Donor receives admin decision notification
        $this->requested('GET', '/notifications', [], $donorToken)->assertOk()
            ->assertJsonFragment(['type' => 'donation_cancellation_approved_available_only']);
    }

    public function test_workflows_4_5_6_handover_otp_both_scenarios_4_stage_tracking_and_privacy(): void
    {
        $donor = $this->user('restaurant', 'otp-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $otherDonor = $this->user('restaurant', 'other-donor@example.test');
        $this->approvedOrganization($otherDonor);
        $otherDonorToken = $this->login($otherDonor->email, 'original-secret')->assertOk()->json('token');

        $ben1 = $this->user('beneficiary', 'otp-ben1@example.test');
        $ben1->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'high',
            'national_id' => '1234567890', 'phone_number' => '+967777000111',
            'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);
        $ben1Token = $this->login($ben1->email, 'original-secret')->assertOk()->json('token');

        $ben2 = $this->user('beneficiary', 'otp-ben2@example.test');
        $ben2Token = $this->login($ben2->email, 'original-secret')->assertOk()->json('token');

        $vol = $this->user('volunteer', 'otp-vol@example.test');
        $volToken = $this->login($vol->email, 'original-secret')->assertOk()->json('token');

        $mealCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Iftar Meal Boxes', 'description' => '10 meals',
            'original_quantity' => 10, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(12)->toIso8601String(), 'location' => 'Main Square',
        ], $donorToken)->assertCreated()->json('id');

        $expectedTime = now()->addHours(3)->toIso8601String();
        // Request A: Volunteer delivery (4 meals)
        $delReqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Private Home St 99',
            'notes' => 'Sensitive medical family note', 'requested_quantity' => 4,
            'expected_collection_time' => $expectedTime,
        ], $ben1Token)->assertCreated()->json('id');

        // Request B: Self-collection pickup (3 meals)
        $pickupReqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'pickup', 'requested_quantity' => 3,
            'expected_collection_time' => $expectedTime,
        ], $ben2Token)->assertCreated()->json('id');

        // Donor accepts both
        $this->requested('PATCH', "/requests/{$delReqId}/accept", [], $donorToken)->assertOk();
        $this->requested('PATCH', "/requests/{$pickupReqId}/accept", [], $donorToken)->assertOk();

        // Req 3.1 PRIVACY CHECK: Donor approved requests summary exposes ONLY non-sensitive fields
        $donorSummary = $this->requested('GET', "/requests/restaurant?food_id={$foodId}", [], $donorToken)->assertOk();
        $donorSummary
            ->assertJsonCount(2)
            ->assertJsonMissingPath('0.beneficiary_phone')
            ->assertJsonMissingPath('0.beneficiary_name')
            ->assertJsonMissingPath('0.beneficiary_need_level')
            ->assertJsonMissingPath('0.beneficiary_id')
            ->assertJsonMissingPath('0.delivery_address')
            ->assertJsonMissingPath('0.notes')
            ->assertJsonMissingPath('1.beneficiary_phone')
            ->assertJsonMissingPath('1.beneficiary_need_level');
        $this->assertNotNull($donorSummary->json('0.expected_collection_time'));
        $this->assertNotNull($donorSummary->json('0.reserved_quantity'));
        $this->assertNotNull($donorSummary->json('0.collection_method'));

        // SCENARIO B (Self-collection OTP): Beneficiary sees OTP, donor & volunteer cannot
        $this->requested('GET', "/requests/{$pickupReqId}/handover-otp", [], $donorToken)->assertForbidden();
        $this->requested('GET', "/requests/{$pickupReqId}/handover-otp", [], $volToken)->assertForbidden();
        $this->requested('GET', "/requests/{$pickupReqId}/handover-otp", [], $ben1Token)->assertForbidden();
        $pickupOtp = $this->requested('GET', "/requests/{$pickupReqId}/handover-otp", [], $ben2Token)
            ->assertOk()->assertJsonPath('recipient_role', 'beneficiary')->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $pickupOtp);

        // SCENARIO A (Volunteer delivery OTP): Volunteer accepts delivery -> volunteer sees OTP, beneficiary & donor cannot
        $deliveryId = $this->requested('POST', "/deliveries/{$delReqId}/accept", [], $volToken)
            ->assertCreated()->json('id');
        $this->requested('GET', "/requests/{$delReqId}/handover-otp", [], $ben1Token)->assertForbidden();
        $this->requested('GET', "/requests/{$delReqId}/handover-otp", [], $donorToken)->assertForbidden();
        $deliveryOtp = $this->requested('GET', "/requests/{$delReqId}/handover-otp", [], $volToken)
            ->assertOk()->assertJsonPath('recipient_role', 'volunteer')->json('code');

        // Security checks:
        // 1. OTP belonging to Request B MUST NOT work on Request A!
        if ($pickupOtp !== $deliveryOtp) {
            $this->requested('POST', "/requests/{$delReqId}/confirm-handover-otp", ['otp' => $pickupOtp], $donorToken)
                ->assertUnprocessable()->assertJsonValidationErrors('otp');
        }
        // 2. Another donor CANNOT confirm handover on this donor's request!
        $this->requested('POST', "/requests/{$delReqId}/confirm-handover-otp", ['otp' => $deliveryOtp], $otherDonorToken)
            ->assertForbidden();
        // 3. Invalid OTP fails
        $wrongOtp = $deliveryOtp === '123456' ? '654321' : '123456';
        $this->requested('POST', "/requests/{$delReqId}/confirm-handover-otp", ['otp' => $wrongOtp], $donorToken)
            ->assertUnprocessable()->assertJsonValidationErrors('otp');

        // Confirm Scenario A (Volunteer Delivery) with valid OTP -> stage becomes received_from_donor & delivery becomes picked_up
        $this->requested('POST', "/requests/{$delReqId}/confirm-handover-otp", ['otp' => $deliveryOtp], $donorToken)
            ->assertOk()
            ->assertJsonPath('delivery_status', 'picked_up')
            ->assertJsonPath('tracking_stage', 'received_from_donor');

        // Duplicate OTP confirmation rejected (409)
        $this->requested('POST', "/requests/{$delReqId}/confirm-handover-otp", ['otp' => $deliveryOtp], $donorToken)
            ->assertConflict();

        // Verify collected_quantity updated to 4 while received_quantity is still 0
        $food = Food::findOrFail($foodId);
        $this->assertSame('10.000', $food->original_quantity);
        $this->assertSame('3.000', $food->remaining_quantity);
        $this->assertSame('7.000', $food->reserved_quantity);
        $this->assertSame('4.000', $food->collected_quantity);
        $this->assertSame('0.000', $food->received_quantity);

        // Volunteer transitions to Stage 3: in_delivery -> Stage 4: delivered_to_beneficiary
        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'in_delivery'], $volToken)->assertOk();
        $this->requested('GET', "/requests/restaurant?food_id={$foodId}&type=delivery", [], $donorToken)
            ->assertOk()->assertJsonPath('0.tracking_stage', 'in_delivery');

        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'delivered'], $volToken)->assertOk();
        $this->requested('GET', "/requests/restaurant?food_id={$foodId}&type=delivery", [], $donorToken)
            ->assertOk()->assertJsonPath('0.tracking_stage', 'delivered_to_beneficiary');

        // Confirm Scenario B (Self-Collection) with valid OTP -> completed & delivered_to_beneficiary
        $this->requested('POST', "/requests/{$pickupReqId}/confirm-handover-otp", ['otp' => $pickupOtp], $donorToken)
            ->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('tracking_stage', 'delivered_to_beneficiary');

        // Duplicate confirmation rejected (409)
        $this->requested('POST', "/requests/{$pickupReqId}/confirm-handover-otp", ['otp' => $pickupOtp], $donorToken)
            ->assertConflict();

        // Final 5-indicator quantity ledger check: original 10, remaining 3, reserved 0, collected 7, received/delivered 7
        $food->refresh();
        $this->assertSame('10.000', $food->original_quantity);
        $this->assertSame('3.000', $food->remaining_quantity);
        $this->assertSame('0.000', $food->reserved_quantity);
        $this->assertSame('7.000', $food->collected_quantity);
        $this->assertSame('7.000', $food->received_quantity);
        $this->assertSame('partially_received', $food->status);
    }
}
