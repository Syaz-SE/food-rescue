<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use App\Services\DonorOrganizationService;
use App\Services\VolunteerRegistrationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ComprehensiveQaWorkflowsTest extends TestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateBeneficiaryDocuments();
        foreach ([DonorOrganizationService::DISK, VolunteerRegistrationService::DISK] as $disk) {
            $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $disk . '-' . bin2hex(random_bytes(8));
            mkdir($root, 0700, true);
            Storage::set($disk, Storage::build(array_replace(config('filesystems.disks.' . $disk), ['root' => $root])));
            $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($root));
        }
    }

    public function test_all_five_end_to_end_workflows_and_in_delivery_lock_invariants(): void
    {
        // Regression check for Bug #1: public user registers with default admin phone BEFORE first admin login.
        $this->requested('POST', '/auth/register', [
            'name' => 'Early Donor',
            'phone' => '+967700000001',
            'role' => 'restaurant',
            'password' => 'donor-pass-1',
            'password_confirmation' => 'donor-pass-1',
        ] + $this->policyConsent())->assertCreated();

        // Admin bootstrap login still succeeds cleanly without unique phone collision!
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        // WORKFLOW 1: Donor registration -> docs -> admin approval -> create donation -> cancel zeroes remaining
        $donor = User::where('phone', '+967700000001')->firstOrFail();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=');
        $donorSub = $this->post('/api/donor/registration', [
            'identifier' => '+967700000001',
            'password' => 'donor-pass-1',
            'version' => 0,
            'org_name' => 'Al-Karam Kitchen',
            'donor_type' => 'restaurant',
            'commercial_lic' => 'CR-2026-01',
            'address' => 'Hadda Street',
            'contact_person' => 'Khaled Ali',
            'national_id' => '2233445566',
            'phone_number' => '+967700000001',
            'registration_document' => UploadedFile::fake()->createWithContent('cr.pdf', self::PDF)->mimeType('application/pdf'),
            'identity_front' => UploadedFile::fake()->createWithContent('f.png', $png)->mimeType('image/png'),
            'identity_back' => UploadedFile::fake()->createWithContent('b.png', $png)->mimeType('image/png'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->requested('PATCH', '/admin/donors/' . $donor->id . '/review', [
            'decision' => 'approve',
            'version' => $donorSub->json('registration.version'),
        ], $adminToken)->assertOk();

        $donorToken = $this->requested('POST', '/auth/login', [
            'identifier' => '+967700000001', 'password' => 'donor-pass-1',
        ])->assertOk()
            ->assertJsonPath('user.profile.org_name', 'Al-Karam Kitchen')
            ->assertJsonPath('user.profile.commercial_lic', 'CR-2026-01')
            ->json('token');

        $mealCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $cancelledFoodId = $this->requested('POST', '/food', [
            'title' => 'Temp Surplus', 'description' => 'To be cancelled',
            'original_quantity' => 5, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(12)->toIso8601String(), 'location' => 'Hadda',
        ], $donorToken)->assertCreated()->json('id');
        $this->requested('DELETE', '/food/' . $cancelledFoodId, [], $donorToken)->assertOk();
        // Verify Bug #8 / #11 fix: cancelled food zeroes remaining_quantity and does not leak into comprehensive stats.
        $this->assertSame('0.000', Food::findOrFail($cancelledFoodId)->remaining_quantity);
        $this->requested('GET', '/admin/stats/comprehensive', [], $adminToken)
            ->assertOk()->assertJsonPath('quantities.remaining_quantity', 0);

        // Create active donation (10 meals)
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Family Lunch Meals', 'description' => 'Fresh cooked meals',
            'original_quantity' => 10, 'unit' => 'meal', 'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(), 'location' => 'Hadda Street',
        ], $donorToken)->assertCreated()->json('id');

        // Verify public /api/food/categories returns expected { categories, units } shape
        $this->requested('GET', '/food/categories')->assertOk()
            ->assertJsonStructure(['categories' => [['category_id', 'category_name', 'category_name_ar']], 'units']);

        // WORKFLOW 2 & 3: Organization Beneficiary with official_letter + daily limit & consumption tracking
        $orgPhone = '+967772000111';
        $this->requested('POST', '/auth/register', [
            'name' => 'Charity Org', 'phone' => $orgPhone, 'role' => 'beneficiary',
            'password' => 'org-pass-1', 'password_confirmation' => 'org-pass-1',
        ] + $this->policyConsent())->assertCreated();
        $orgUser = User::where('phone', $orgPhone)->firstOrFail();

        $orgSub = $this->requested('POST', '/beneficiary/registration', [
            'identifier' => $orgPhone, 'password' => 'org-pass-1', 'version' => 0,
            'beneficiary_type' => Beneficiary::ORGANIZATION,
            'org_name' => 'Mercy Foundation', 'license_number' => 'ORG-99',
            'contact_person' => 'Nadia Hassan', 'people_served' => 120,
            'national_id' => '3344556677', 'phone_number' => $orgPhone,
            'address' => 'Tahrir Rd', 'latitude' => 15.35, 'longitude' => 44.20,
            'registration_document' => UploadedFile::fake()->createWithContent('lic.pdf', self::PDF)->mimeType('application/pdf'),
            'official_letter' => UploadedFile::fake()->createWithContent('letter.pdf', self::PDF)->mimeType('application/pdf'),
        ] + $this->beneficiaryIdentityImages())->assertCreated();

        $this->requested('PATCH', '/admin/beneficiaries/' . $orgUser->id . '/review', [
            'decision' => 'approve', 'priority_level' => 'high',
            'version' => $orgSub->json('registration.version'),
        ], $adminToken)->assertOk()
            ->assertJsonPath('documents.official_letter', true)
            ->assertJsonPath('profile.priority_level', 'high');

        // Set daily limit of 6 meals for organization beneficiary
        $this->requested('PUT', '/admin/beneficiaries/' . $orgUser->id . '/daily-limit', [
            'daily_limit' => 6,
        ], $adminToken)->assertOk();

        $orgToken = $this->requested('POST', '/auth/login', [
            'identifier' => $orgPhone, 'password' => 'org-pass-1',
        ])->assertOk()->json('token');

        // Exceeding daily limit (7 > 6) is rejected and quantities remain untouched
        $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Mercy Center', 'requested_quantity' => 7,
        ], $orgToken)->assertUnprocessable()->assertJsonValidationErrors('requested_quantity');

        // Fractional meals & negative quantities are rejected
        $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Mercy Center', 'requested_quantity' => 2.5,
        ], $orgToken)->assertUnprocessable();
        $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Mercy Center', 'requested_quantity' => -1,
        ], $orgToken)->assertUnprocessable();

        // Valid request for 5 meals succeeds
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Mercy Center', 'requested_quantity' => 5,
        ], $orgToken)->assertCreated()->json('id');

        // Beneficiary searches & filters /requests/mine
        $this->requested('GET', '/requests/mine?status=pending&q=Lunch', [], $orgToken)
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $reqId);

        // Donor accepts request -> beneficiary gets RequestDecisionNotification (Bug #12 fix)
        $this->requested('PATCH', '/requests/' . $reqId . '/accept', [], $donorToken)->assertOk();
        $this->requested('GET', '/notifications', [], $orgToken)->assertOk()
            ->assertJsonFragment(['type' => 'request_accepted']);

        // Admin checks organization beneficiary's daily consumed meals & request history
        $this->requested('GET', '/admin/beneficiaries/' . $orgUser->id, [], $adminToken)->assertOk()
            ->assertJsonPath('daily_consumed_meals', 5)
            ->assertJsonPath('requests_history.0.food_title', 'Family Lunch Meals');

        // WORKFLOW 4: Volunteer E2E + in_delivery lock check (Bug #7 fix)
        $volPhone = '+967773000222';
        $this->requested('POST', '/auth/register', [
            'name' => 'Sami Volunteer', 'phone' => $volPhone, 'role' => 'volunteer',
            'password' => 'vol-pass-1', 'password_confirmation' => 'vol-pass-1',
        ] + $this->policyConsent())->assertCreated();
        $volUser = User::where('phone', $volPhone)->firstOrFail();

        $volSub = $this->requested('POST', '/volunteer/registration', [
            'identifier' => $volPhone, 'password' => 'vol-pass-1', 'version' => 0,
            'full_name' => 'Sami Volunteer', 'national_id' => '4455667788',
            'phone_number' => $volPhone, 'address' => 'City Center',
            'vehicle_type' => 'Motorcycle', 'license_number' => 'MC-12',
            'driving_license' => UploadedFile::fake()->createWithContent('dl.png', $png)->mimeType('image/png'),
        ] + $this->beneficiaryIdentityImages())->assertCreated();

        $this->requested('PATCH', '/admin/volunteers/' . $volUser->id . '/review', [
            'decision' => 'approve', 'version' => $volSub->json('registration.version'),
        ], $adminToken)->assertOk();

        $volToken = $this->requested('POST', '/auth/login', [
            'identifier' => $volPhone, 'password' => 'vol-pass-1',
        ])->assertOk()->json('token');

        // Admin assigns volunteer -> accept -> picked_up -> in_delivery -> verify cancellations blocked during in_delivery!
        $deliveryId = $this->requested('POST', '/admin/requests/' . $reqId . '/assign-volunteer', [
            'volunteer_id' => $volUser->id,
        ], $adminToken)->assertCreated()->json('id');

        $this->requested('POST', '/deliveries/' . $deliveryId . '/accept-assignment', [], $volToken)->assertOk();
        $this->requested('PATCH', '/deliveries/' . $deliveryId . '/status', ['status' => 'picked_up'], $volToken)->assertOk();
        $this->requested('PATCH', '/deliveries/' . $deliveryId . '/status', ['status' => 'in_delivery'], $volToken)->assertOk();

        // While in_delivery: donor cannot cancel donation or request, beneficiary cannot cancel request, admin overview counts active delivery
        $this->requested('DELETE', '/food/' . $foodId, [], $donorToken)->assertConflict();
        $this->requested('PATCH', '/requests/' . $reqId . '/donor-cancel', [], $donorToken)->assertConflict();
        $this->requested('PATCH', '/requests/' . $reqId . '/cancel', [], $orgToken)->assertConflict();
        $this->requested('GET', '/admin/stats/overview', [], $adminToken)->assertOk()
            ->assertJsonPath('active_deliveries', 1);

        // Complete delivery -> verify all 5 quantity indicators are non-negative and exact
        $this->requested('PATCH', '/deliveries/' . $deliveryId . '/status', ['status' => 'delivered'], $volToken)->assertOk();
        $food = Food::findOrFail($foodId);
        $this->assertSame('10.000', $food->original_quantity);
        $this->assertSame('5.000', $food->remaining_quantity);
        $this->assertSame('0.000', $food->reserved_quantity);
        $this->assertSame('5.000', $food->collected_quantity);
        $this->assertSame('5.000', $food->received_quantity);
        $this->assertSame('partially_received', $food->status);
    }

    public function test_non_admin_authorization_boundaries_and_otp_lockout(): void
    {
        $donor = $this->user('restaurant', 'authz-donor@example.test');
        $this->approvedOrganization($donor);
        $beneficiary = $this->user('beneficiary', 'authz-ben@example.test');
        $volunteer = $this->user('volunteer', 'authz-vol@example.test');

        $tokens = [
            $this->login($donor->email, 'original-secret')->assertOk()->json('token'),
            $this->login($beneficiary->email, 'original-secret')->assertOk()->json('token'),
            $this->login($volunteer->email, 'original-secret')->assertOk()->json('token'),
        ];

        $adminEndpoints = [
            ['GET', '/admin/volunteers'],
            ['GET', '/admin/matching/foods/1'],
            ['GET', '/admin/settings/urgent-matching'],
            ['PUT', '/admin/settings/urgent-matching'],
            ['GET', '/admin/conflicts'],
            ['GET', '/admin/deliveries/manage'],
            ['GET', '/admin/stats/comprehensive'],
            ['GET', '/admin/foods/expiring'],
            ['GET', '/admin/reports/donations'],
            ['POST', '/admin/foods/1/cancel'],
            ['PATCH', '/admin/beneficiaries/1/need-level'],
        ];

        foreach ($adminEndpoints as [$method, $path]) {
            // Unauthenticated guest -> 401
            $this->requested($method, $path)->assertUnauthorized();
            // Every non-admin role -> 403
            foreach ($tokens as $tok) {
                $this->requested($method, $path, [], $tok)->assertForbidden();
            }
        }

        // OTP lockout after 5 wrong attempts even when submitting the real code on attempt #6
        $benToken = $tokens[1];
        $newPhone = '+967778889900';
        $this->requested('POST', '/auth/phone/request-otp', ['new_phone' => $newPhone], $benToken)->assertOk();
        $notif = $beneficiary->notifications()->get()->first(fn ($n) => ($n->data['type'] ?? null) === 'phone_change_otp');
        preg_match('/:\s*(\d{6})\z/', (string) ($notif->data['message_en'] ?? ''), $m);
        $realCode = $m[1];
        $wrongCode = $realCode === '111111' ? '222222' : '111111';

        for ($i = 0; $i < 5; $i++) {
            $this->requested('POST', '/auth/phone/verify-otp', ['new_phone' => $newPhone, 'code' => $wrongCode], $benToken)
                ->assertUnprocessable()->assertJsonValidationErrors('code');
        }

        // Attempt #6 with the REAL code must now fail due to lockout
        $this->requested('POST', '/auth/phone/verify-otp', ['new_phone' => $newPhone, 'code' => $realCode], $benToken)
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertNotSame($newPhone, $beneficiary->fresh()->phone);
    }

    public function test_new_migrations_rollback_and_reapply_cleanly(): void
    {
        $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
    }
}
