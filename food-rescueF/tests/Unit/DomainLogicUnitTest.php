<?php

namespace Tests\Unit;

use App\Models\Beneficiary;
use App\Models\Delivery;
use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Models\User;
use App\Models\Volunteer;
use App\Notifications\DeliveryAssignedNotification;
use App\Notifications\HandoverOtpNotification;
use App\Support\DonationQuantity;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DomainLogicUnitTest extends TestCase
{
    public function test_donation_quantity_parsing_and_meal_equivalents(): void
    {
        $this->assertSame(['original_quantity' => '5', 'unit' => 'meal'], DonationQuantity::fromText('5 meals'));
        $this->assertSame(['original_quantity' => '12.5', 'unit' => 'kg'], DonationQuantity::fromText('١٢٫٥ كجم'));
        $this->assertSame(['original_quantity' => '250', 'unit' => 'g'], DonationQuantity::fromText('250 grams'));
        $this->assertSame(['original_quantity' => '10', 'unit' => 'loaf'], DonationQuantity::fromText('10 أرغفة'));
        $this->assertNull(DonationQuantity::fromText('0 kg'));
        $this->assertNull(DonationQuantity::fromText('abc unknown'));

        $this->assertSame('10', DonationQuantity::remaining('10', 'available'));
        $this->assertSame('0', DonationQuantity::remaining('10', 'reserved'));
        $this->assertNull(DonationQuantity::remaining(null, 'available'));

        $this->assertSame(8.0, DonationQuantity::mealEquivalent(8.0, 'meal'));
        $this->assertSame(20.0, DonationQuantity::mealEquivalent(10.0, 'kg'));
        $this->assertSame(1.0, DonationQuantity::mealEquivalent(500.0, 'g'));
        $this->assertSame(5.0, DonationQuantity::mealEquivalent(10.0, 'loaf'));
        $this->assertNull(DonationQuantity::mealEquivalent(0.0, 'kg'));
        $this->assertNull(DonationQuantity::mealEquivalent(5.0, null));
    }

    public function test_phone_number_normalization_and_validation(): void
    {
        $this->assertSame('+967771234567', PhoneNumber::normalize(' +٩٦٧ ٧٧١-٢٣٤ (٥٦٧) '));
        $this->assertSame('0501234567', PhoneNumber::normalize('۰۵۰ ۱۲۳ ۴۵۶۷'));
        $this->assertNull(PhoneNumber::normalize('   '));
        $this->assertNull(PhoneNumber::normalize(null));

        $this->assertTrue(PhoneNumber::isValid('+967771234567'));
        $this->assertTrue(PhoneNumber::isValid('050 123 4567'));
        $this->assertFalse(PhoneNumber::isValid('123'));
        $this->assertFalse(PhoneNumber::isValid('not-a-phone'));
        $this->assertFalse(PhoneNumber::isValid('+123456789012345678'));
    }

    public function test_food_expiration_status_and_edit_cancel_rules(): void
    {
        $now = Carbon::parse('2026-12-01T12:00:00Z');
        $donor = $this->user('restaurant', 'unit-donor@example.test');

        $unknown = $donor->foods()->create([
            'title' => 'Unknown', 'description' => 'Desc', 'quantity' => '5 meal', 'location' => 'A', 'status' => 'available',
        ]);
        $valid = $donor->foods()->create([
            'title' => 'Valid', 'description' => 'Desc', 'quantity' => '5 meal', 'location' => 'A',
            'status' => 'available', 'expiry_datetime' => $now->copy()->addHours(25),
        ]);
        $near = $donor->foods()->create([
            'title' => 'Near', 'description' => 'Desc', 'quantity' => '5 meal', 'location' => 'A',
            'status' => 'available', 'expiry_datetime' => $now->copy()->addHours(24),
        ]);
        $expired = $donor->foods()->create([
            'title' => 'Expired', 'description' => 'Desc', 'quantity' => '5 meal', 'location' => 'A',
            'status' => 'available', 'expiry_datetime' => $now->copy(),
        ]);
        $completedPast = $donor->foods()->create([
            'title' => 'Completed', 'description' => 'Desc', 'quantity' => '5 meal', 'location' => 'A',
            'status' => 'completed', 'expiry_datetime' => $now->copy()->subHour(),
        ]);

        $this->assertSame('unknown', $unknown->expirationCondition($now));
        $this->assertSame('valid', $valid->expirationCondition($now));
        $this->assertSame('near_expiration', $near->expirationCondition($now));
        $this->assertSame('expired', $expired->expirationCondition($now));

        $this->assertSame('available', $valid->currentStatus($now));
        $this->assertSame('expired', $expired->currentStatus($now));
        $this->assertSame('completed', $completedPast->currentStatus($now));

        $this->travelTo($now);
        $this->assertTrue($valid->isEditable());
        $this->assertTrue($valid->canDirectCancel());
        $this->assertFalse($expired->isEditable());
        $this->assertTrue($expired->canDirectCancel());
        $this->assertFalse($completedPast->isEditable());
        $this->assertFalse($completedPast->canDirectCancel());
        $this->travelBack();
    }

    public function test_food_request_tracking_stages_and_conflict_detection(): void
    {
        $donor = $this->user('restaurant', 'track-donor@example.test');
        $ben = $this->user('beneficiary', 'track-ben@example.test');
        $vol = $this->user('volunteer', 'track-vol@example.test');
        $food = $donor->foods()->create([
            'title' => 'Meals', 'description' => 'Desc', 'quantity' => '10 meal', 'location' => 'Hub',
            'status' => 'available', 'expiry_datetime' => now()->addHours(10),
        ]);

        $req = $food->requests()->create([
            'beneficiary_id' => $ben->id, 'type' => 'delivery', 'status' => 'pending',
            'requested_quantity' => 4, 'received_quantity' => 1.5, 'unit' => 'meal',
        ]);
        $this->assertSame(2.5, $req->unreceived());
        $this->assertSame('pending', $req->trackingStage());
        $this->assertSame('pending', $req->dualConfirmationStatus());

        $req->update(['status' => 'accepted', 'approved_at' => now()]);
        $this->assertSame('reserved', $req->fresh()->trackingStage());

        $req->update(['donor_confirmed_at' => now()]);
        $this->assertSame('donor_without_volunteer', $req->fresh()->detectConflictType());
        $this->assertSame('conflict', $req->fresh()->dualConfirmationStatus());

        $delivery = $req->deliveries()->create([
            'volunteer_id' => $vol->id, 'status' => 'picked_up', 'picked_up_at' => now(),
        ]);
        $req->update(['status' => 'in_progress', 'volunteer_confirmed_pickup_at' => now()]);
        $this->assertSame('received_from_donor', $req->fresh('delivery')->trackingStage());
        $this->assertNull($req->fresh()->detectConflictType());

        $delivery->update(['status' => 'in_delivery']);
        $this->assertSame('in_delivery', $req->fresh('delivery')->trackingStage());

        $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
        $req->update(['volunteer_confirmed_delivery_at' => now()]);
        $this->assertSame('volunteer_without_beneficiary', $req->fresh()->detectConflictType());
        $this->assertSame('delivered_to_beneficiary', $req->fresh('delivery')->trackingStage());

        $req->update(['status' => 'completed', 'beneficiary_confirmed_at' => now(), 'conflict_status' => 'resolved']);
        $this->assertNull($req->fresh()->detectConflictType());
        $this->assertSame('resolved', $req->fresh()->dualConfirmationStatus());
    }

    public function test_role_profile_models_relationships_and_access_helpers(): void
    {
        $donor = $this->user('restaurant', 'rel-donor@example.test');
        $this->approvedOrganization($donor);
        $org = $donor->donorOrganization()->firstOrFail();
        $this->assertSame($donor->id, $org->user->id);
        $this->assertTrue($org->canDonate());

        $benUser = $this->user('beneficiary', 'rel-ben@example.test');
        $ben = $benUser->beneficiary()->forceCreate([
            'beneficiary_type' => Beneficiary::ASSOCIATION,
            'review_status' => Beneficiary::PENDING,
        ]);
        $this->assertSame($benUser->id, $ben->user->id);
        $this->assertTrue($ben->blocksAccess());
        $this->assertFalse($ben->canSubmit());

        $volUser = $this->user('volunteer', 'rel-vol@example.test');
        $vol = $volUser->volunteer()->forceCreate([
            'full_name' => 'Vol', 'review_status' => Volunteer::REJECTED,
        ]);
        $this->assertSame($volUser->id, $vol->user->id);
        $this->assertTrue($vol->blocksAccess());
        $this->assertTrue($vol->canSubmit());
    }

    public function test_notifications_action_urls_and_otp_non_leakage(): void
    {
        $donor = $this->user('restaurant', 'notif-donor@example.test');
        $ben = $this->user('beneficiary', 'notif-ben@example.test');
        $vol = $this->user('volunteer', 'notif-vol@example.test');
        $food = $donor->foods()->create([
            'title' => 'Soup', 'description' => 'Hot', 'quantity' => '4 meal', 'location' => 'Center',
            'status' => 'available', 'expiry_datetime' => now()->addHours(6),
        ]);
        $req = $food->requests()->create([
            'beneficiary_id' => $ben->id, 'type' => 'delivery', 'status' => 'in_progress', 'requested_quantity' => 2, 'unit' => 'meal',
        ]);
        $delivery = $req->deliveries()->create(['volunteer_id' => $vol->id, 'status' => 'on_the_way']);

        $assigned = (new DeliveryAssignedNotification($delivery->load('request.food'), 'assigned'))->toArray($vol);
        $accepted = (new DeliveryAssignedNotification($delivery->load('request.food'), 'accepted'))->toArray($donor);
        $declined = (new DeliveryAssignedNotification($delivery->load('request.food'), 'declined', 'Busy'))->toArray($donor);

        $this->assertSame('/volunteer/mine', $assigned['action_url']);
        $this->assertSame('/admin/deliveries', $accepted['action_url']);
        $this->assertSame('/admin/deliveries', $declined['action_url']);

        $otpPayload = (new HandoverOtpNotification($req->load('food'), 'volunteer'))->toArray($vol);
        $this->assertArrayNotHasKey('code', $otpPayload);
        $this->assertArrayNotHasKey('otp', $otpPayload);
        $this->assertSame('/volunteer/mine', $otpPayload['action_url']);
    }
}
