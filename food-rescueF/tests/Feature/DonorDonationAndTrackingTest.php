<?php

namespace Tests\Feature;

use App\Models\FoodCategory;
use App\Models\User;
use Tests\TestCase;

class DonorDonationAndTrackingTest extends TestCase
{
    public function test_donor_can_manage_donations_track_remaining_quantities_and_is_blocked_from_editing_after_receipt(): void
    {
        $donor = $this->user('restaurant', 'donor-req@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $beneficiary = $this->user('beneficiary', 'ben-req@example.test');
        $benToken = $this->login($beneficiary->email, 'original-secret')->assertOk()->json('token');

        $readyCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;

        // 1.4: Past expiry date is rejected when adding a new donation.
        $this->requested('POST', '/food', [
            'title' => 'Expired Soup',
            'description' => 'Should fail',
            'original_quantity' => 5,
            'unit' => 'meal',
            'category_id' => $readyCategory,
            'expiry_datetime' => now()->subHour()->toIso8601String(),
            'location' => 'Sanaa - Hadda',
        ], $donorToken)->assertUnprocessable()->assertJsonValidationErrors('expiry_datetime');

        // 1.2 - 1.5: Valid donation with future expiry and pickup location.
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Hot Mandi Meals',
            'description' => 'Fresh surplus meals',
            'original_quantity' => 10,
            'unit' => 'meal',
            'category_id' => $readyCategory,
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Sanaa - Zubairi St',
            'price' => 0,
        ], $donorToken)->assertCreated()->json('id');

        // 1.1, 1.7, 1.8: Donor lists and filters own donations with quantities, expiry, and action flags.
        $this->requested('GET', "/food/mine?category_id={$readyCategory}&expiration=near_expiration&status=available", [], $donorToken)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $foodId)
            ->assertJsonPath('0.original_quantity', '10.000')
            ->assertJsonPath('0.remaining_quantity', '10.000')
            ->assertJsonPath('0.reserved_quantity', '0.000')
            ->assertJsonPath('0.received_quantity', '0.000')
            ->assertJsonPath('0.expiration_condition', 'near_expiration')
            ->assertJsonPath('0.can_edit', true)
            ->assertJsonPath('0.can_cancel', true);

        // 1.6: Editing is allowed BEFORE receipt starts.
        $this->requested('PUT', "/food/{$foodId}", [
            'title' => 'Hot Mandi Meals Updated',
            'description' => 'Updated before receipt',
            'original_quantity' => 10,
            'unit' => 'meal',
            'category_id' => $readyCategory,
            'expiry_datetime' => now()->addHours(12)->toIso8601String(),
            'location' => 'Sanaa - Hadda Gate 2',
        ], $donorToken)->assertOk()->assertJsonPath('title', 'Hot Mandi Meals Updated');

        // Beneficiary requests 4 meals (pickup), donor accepts -> partially_reserved (remaining 6, reserved 4).
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'requested_quantity' => 4,
            'type' => 'pickup',
            'notes' => 'Arriving at 7pm',
        ], $benToken)->assertCreated()->json('id');

        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        $this->requested('GET', '/food/mine?status=partially_reserved', [], $donorToken)
            ->assertOk()
            ->assertJsonPath('0.remaining_quantity', '6.000')
            ->assertJsonPath('0.reserved_quantity', '4.000')
            ->assertJsonPath('0.received_quantity', '0.000')
            ->assertJsonPath('0.can_edit', false)
            ->assertJsonPath('0.can_direct_cancel', false);

        // Beneficiary confirms partial receipt (2 of 4 meals) -> receipt has started!
        $this->requested('PATCH', "/requests/{$reqId}/receive", ['received_quantity' => 2], $benToken)->assertOk();

        // 1.6: Editing is NOW BLOCKED because receipt has started, and can_edit is false.
        $this->requested('GET', '/food/mine', [], $donorToken)->assertOk()
            ->assertJsonPath('0.status', 'partially_received')
            ->assertJsonPath('0.received_quantity', '2.000')
            ->assertJsonPath('0.reserved_quantity', '2.000')
            ->assertJsonPath('0.remaining_quantity', '6.000')
            ->assertJsonPath('0.can_edit', false);

        $this->requested('PUT', "/food/{$foodId}", [
            'title' => 'Should Be Blocked',
            'description' => 'Cannot edit after receipt',
            'original_quantity' => 10,
            'unit' => 'meal',
            'location' => 'Hadda',
        ], $donorToken)->assertConflict();
    }

    public function test_donor_can_track_requests_receipt_and_volunteer_delivery_progress(): void
    {
        $donor = $this->user('restaurant', 'donor-track@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $beneficiary = $this->user('beneficiary', 'ben-track@example.test');
        $beneficiary->update(['phone' => '777555111']);
        $benToken = $this->login($beneficiary->email, 'original-secret')->assertOk()->json('token');

        $volunteer = $this->user('volunteer', 'vol-track@example.test');
        $volunteer->update(['full_name' => 'Salem Driver']);
        $volToken = $this->login($volunteer->email, 'original-secret')->assertOk()->json('token');

        $readyCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $foodId = $this->requested('POST', '/food', [
            'title' => 'Dinner Boxes',
            'description' => 'Packed hot boxes',
            'original_quantity' => 8,
            'unit' => 'meal',
            'category_id' => $readyCategory,
            'expiry_datetime' => now()->addHours(8)->toIso8601String(),
            'location' => 'Sanaa - Sixty St',
        ], $donorToken)->assertCreated()->json('id');

        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'requested_quantity' => 3,
            'type' => 'delivery',
            'delivery_address' => 'Sanaa - Tahrir Square',
        ], $benToken)->assertCreated()->json('id');

        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();

        // Stats reflect active delivery and near expiration.
        $this->requested('GET', '/stats/restaurant', [], $donorToken)->assertOk()
            ->assertJsonPath('active_deliveries', 1)
            ->assertJsonPath('near_expiration', 1);

        // Volunteer accepts delivery and progresses through on_the_way -> picked_up -> delivered.
        $deliveryId = $this->requested('POST', "/deliveries/{$reqId}/accept", [], $volToken)
            ->assertCreated()->json('id');

        // 3.1 Privacy & 3.3 Tracking: Donor tracks request, reserved qty, volunteer name, and delivery status without beneficiary PII.
        $this->requested('GET', "/requests/restaurant?food_id={$foodId}&type=delivery&status=in_progress", [], $donorToken)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $reqId)
            ->assertJsonMissingPath('0.beneficiary_phone')
            ->assertJsonMissingPath('0.beneficiary_need_level')
            ->assertJsonMissingPath('0.beneficiary_name')
            ->assertJsonPath('0.reserved_quantity', '3.000')
            ->assertJsonPath('0.volunteer_name', 'Salem Driver')
            ->assertJsonPath('0.delivery_status', 'on_the_way')
            ->assertJsonPath('0.tracking_stage', 'reserved');

        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'picked_up'], $volToken)->assertOk();
        $this->requested('GET', "/requests/restaurant?food_id={$foodId}", [], $donorToken)
            ->assertOk()->assertJsonPath('0.delivery_status', 'picked_up');

        // Picked up delivery also prevents donor editing the food.
        $this->requested('PUT', "/food/{$foodId}", [
            'title' => 'Blocked after pickup',
            'description' => 'Blocked',
            'original_quantity' => 8,
            'unit' => 'meal',
            'location' => 'Sanaa',
        ], $donorToken)->assertConflict();

        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'delivered'], $volToken)->assertOk();
        $this->requested('GET', "/requests/restaurant?food_id={$foodId}&status=completed", [], $donorToken)
            ->assertOk()
            ->assertJsonPath('0.status', 'completed')
            ->assertJsonPath('0.delivery_status', 'delivered')
            ->assertJsonPath('0.received_quantity', '3.000');
    }
}
