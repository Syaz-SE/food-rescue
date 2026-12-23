<?php

namespace Tests\Feature;

use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Models\Volunteer;
use App\Services\VolunteerRegistrationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VolunteerVerificationAndDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vol-docs-' . bin2hex(random_bytes(8));
        mkdir($root, 0700, true);
        Storage::set(
            VolunteerRegistrationService::DISK,
            Storage::build(array_replace(config('filesystems.disks.' . VolunteerRegistrationService::DISK), ['root' => $root]))
        );
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($root));
    }

    public function test_volunteer_verification_rejection_resubmission_approval_and_assignment_workflow(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        // 1. Register Volunteer #1
        $phone1 = '+967733111001';
        $this->requested('POST', '/auth/register', [
            'name' => 'Vol One', 'phone' => $phone1, 'role' => 'volunteer',
            'password' => 'vol-secret', 'password_confirmation' => 'vol-secret',
        ] + $this->policyConsent())->assertCreated()->assertJsonMissingPath('token')
            ->assertJsonPath('registration.review_status', Volunteer::INCOMPLETE);

        $vol1 = User::where('phone', $phone1)->firstOrFail();

        // Incomplete cannot login
        $this->requested('POST', '/auth/login', ['identifier' => $phone1, 'password' => 'vol-secret'])
            ->assertForbidden()->assertJsonPath('registration.review_status', Volunteer::INCOMPLETE);

        // Submit volunteer documents (includes driving_license since vehicle_type is specified)
        $licenseImg = $this->beneficiaryIdentityImages()['identity_front'];
        $submitted = $this->requested('POST', '/volunteer/registration', [
            'identifier' => $phone1, 'password' => 'vol-secret', 'version' => 0,
            'full_name' => 'Tariq Driver', 'national_id' => '5544332211',
            'phone_number' => $phone1, 'address' => 'Airport Rd',
            'latitude' => 15.37, 'longitude' => 44.19,
            'vehicle_type' => 'Van', 'has_refrigeration' => true, 'license_number' => 'DL-998',
            'driving_license' => $licenseImg,
        ] + $this->beneficiaryIdentityImages())->assertCreated()
            ->assertJsonPath('registration.review_status', Volunteer::PENDING);

        // Admin filters pending volunteers & inspects documents
        $this->requested('GET', '/admin/users/manage?role=volunteer&status=pending', [], $adminToken)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.detailed_status', 'pending');
        $this->requested('GET', '/admin/volunteers/' . $vol1->id, [], $adminToken)
            ->assertOk()->assertJsonPath('profile.national_id', '5544332211')
            ->assertJsonPath('documents.identity_front', true);
        $this->requested('GET', '/admin/volunteers/' . $vol1->id . '/documents/identity_front', [], $adminToken)
            ->assertOk()->assertHeader('content-type', 'image/png');

        // Admin rejects -> Volunteer resubmits -> Admin approves
        $rejected = $this->requested('PATCH', '/admin/volunteers/' . $vol1->id . '/review', [
            'decision' => 'reject', 'reason' => 'Unclear ID back',
            'version' => $submitted->json('registration.version'),
        ], $adminToken)->assertOk()->assertJsonPath('registration.review_status', Volunteer::REJECTED);

        $resub = $this->requested('POST', '/volunteer/registration', [
            'identifier' => $phone1, 'password' => 'vol-secret', 'version' => $rejected->json('registration.version'),
            'full_name' => 'Tariq Driver', 'national_id' => '5544332211',
            'phone_number' => $phone1, 'address' => 'Airport Rd',
            'vehicle_type' => 'Van', 'has_refrigeration' => true, 'license_number' => 'DL-998',
        ] + $this->beneficiaryIdentityImages())->assertCreated()
            ->assertJsonPath('registration.review_status', Volunteer::PENDING);

        $this->requested('PATCH', '/admin/volunteers/' . $vol1->id . '/review', [
            'decision' => 'approve', 'version' => $resub->json('registration.version'),
        ], $adminToken)->assertOk()->assertJsonPath('registration.review_status', Volunteer::APPROVED);

        $vol1Token = $this->requested('POST', '/auth/login', ['identifier' => $phone1, 'password' => 'vol-secret'])
            ->assertOk()->json('token');

        // Availability toggle
        $this->requested('PATCH', '/volunteer/availability', ['availability_status' => 'unavailable'], $vol1Token)
            ->assertOk()->assertJsonPath('profile.availability_status', 'unavailable');
        $this->requested('PATCH', '/volunteer/availability', ['availability_status' => 'available'], $vol1Token)
            ->assertOk()->assertJsonPath('profile.availability_status', 'available');

        // 2. Prepare Donor, Beneficiary, Donation, Accepted Delivery Request, and Volunteer #2
        $donor = $this->user('restaurant', 'del-donor@example.test');
        $this->approvedOrganization($donor);
        $beneficiary = $this->user('beneficiary', 'del-ben@example.test');
        $vol2 = $this->user('volunteer', 'vol2@example.test');
        $vol2Token = $this->login($vol2->email, 'original-secret')->assertOk()->json('token');

        $food = Food::create([
            'user_id' => $donor->id, 'title' => 'Hot Meals Box', 'description' => 'Ready meals',
            'quantity' => '10 meals', 'location' => 'Central Kitchen', 'status' => 'available',
            'expiry_datetime' => now()->addHours(10), 'storage_temp' => 5,
        ]);
        $req = FoodRequest::create([
            'food_id' => $food->id, 'beneficiary_id' => $beneficiary->id, 'type' => 'delivery',
            'delivery_address' => 'Family House 12', 'status' => 'accepted',
            'requested_quantity' => 4, 'unit' => 'meal', 'beneficiary_type' => 'individual',
        ]);
        $food->forceFill(['remaining_quantity' => 6, 'reserved_quantity' => 4, 'status' => 'partially_reserved'])->save();

        // Admin views suggested volunteers (Vol1 has refrigeration -> top ranked)
        $suggested = $this->requested('GET', '/admin/requests/' . $req->id . '/suggested-volunteers', [], $adminToken)
            ->assertOk()->json('volunteers');
        $this->assertGreaterThanOrEqual(2, count($suggested));
        $this->assertSame($vol1->id, $suggested[0]['volunteer_id']);

        // Admin assigns Vol1 -> Vol1 declines with reason
        $del1Id = $this->requested('POST', '/admin/requests/' . $req->id . '/assign-volunteer', [
            'volunteer_id' => $vol1->id,
        ], $adminToken)->assertCreated()->assertJsonPath('status', 'awaiting_acceptance')->json('id');

        $this->requested('POST', '/deliveries/' . $del1Id . '/decline-assignment', [
            'reason' => 'Flat tire',
        ], $vol1Token)->assertOk()->assertJsonPath('status', 'declined');

        // Admin reassigns to Vol2 -> Vol2 accepts -> picked_up -> in_delivery -> delivered
        $del2Id = $this->requested('POST', '/admin/requests/' . $req->id . '/assign-volunteer', [
            'volunteer_id' => $vol2->id,
        ], $adminToken)->assertCreated()->assertJsonPath('status', 'awaiting_acceptance')->json('id');

        $this->requested('POST', '/deliveries/' . $del2Id . '/accept-assignment', [], $vol2Token)
            ->assertOk()->assertJsonPath('status', 'on_the_way');
        $this->requested('PATCH', '/deliveries/' . $del2Id . '/status', ['status' => 'picked_up'], $vol2Token)
            ->assertOk()->assertJsonPath('status', 'picked_up');
        $this->assertSame('4.000', $food->fresh()->collected_quantity);

        $this->requested('PATCH', '/deliveries/' . $del2Id . '/status', ['status' => 'in_delivery'], $vol2Token)
            ->assertOk()->assertJsonPath('status', 'in_delivery');
        $this->requested('PATCH', '/deliveries/' . $del2Id . '/status', ['status' => 'delivered'], $vol2Token)
            ->assertOk()->assertJsonPath('status', 'delivered');
        $this->assertSame('4.000', $food->fresh()->received_quantity);

        // Volunteer search & status filter work
        $this->requested('GET', '/deliveries/mine?status=delivered&q=Hot', [], $vol2Token)
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $del2Id);

        // Performance indicators reflect completed vs declined
        $this->requested('GET', '/admin/volunteers/' . $vol1->id, [], $adminToken)
            ->assertOk()->assertJsonPath('performance.declined_tasks', 1)->assertJsonPath('performance.acceptance_rate', 0);
        $this->requested('GET', '/admin/volunteers/' . $vol2->id, [], $adminToken)
            ->assertOk()->assertJsonPath('performance.completed_tasks', 1)->assertJsonPath('performance.acceptance_rate', 100);
    }
}
