<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\Volunteer;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BeneficiaryRequirementsTest extends TestCase
{
    public function test_beneficiary_can_browse_search_and_filter_donations_by_category_status_and_attributes(): void
    {
        $donor = $this->user('restaurant', 'donor-browse@example.test');
        $this->approvedOrganization($donor);

        $categories = FoodCategory::orderBy('category_id')->get();
        $mealCategory = $categories->firstWhere('meal_based', true);
        $otherCategory = $categories->firstWhere('meal_based', false) ?? $mealCategory;

        $availFood = $donor->foods()->create([
            'title' => 'Fresh Chicken Rice',
            'description' => 'Warm meal boxes',
            'original_quantity' => 10,
            'unit' => 'meal',
            'quantity' => '10 meal',
            'category_id' => $mealCategory->category_id,
            'expiry_datetime' => now()->addHours(10),
            'location' => 'Sanaa - Hadda',
            'price' => 0,
            'status' => 'available',
        ]);

        $reservedFood = $donor->foods()->create([
            'title' => 'Reserved Bakery Box',
            'description' => 'Loaves and rolls',
            'original_quantity' => 5,
            'unit' => 'loaf',
            'quantity' => '5 loaf',
            'category_id' => $otherCategory->category_id,
            'expiry_datetime' => now()->addDays(2),
            'location' => 'Sanaa - Tahrir',
            'price' => 2.5,
            'status' => 'reserved',
        ]);

        $completedFood = $donor->foods()->create([
            'title' => 'Completed Dinner',
            'description' => 'Already distributed',
            'original_quantity' => 4,
            'unit' => 'meal',
            'quantity' => '4 meal',
            'category_id' => $mealCategory->category_id,
            'expiry_datetime' => now()->addDays(2),
            'location' => 'Sanaa - Sixty St',
            'price' => 0,
            'status' => 'completed',
        ]);

        $expiredFood = $donor->foods()->create([
            'title' => 'Expired Soup',
            'description' => 'Past expiry time',
            'original_quantity' => 3,
            'unit' => 'meal',
            'quantity' => '3 meal',
            'category_id' => $mealCategory->category_id,
            'expiry_datetime' => now()->subHours(2),
            'location' => 'Sanaa - Hadda',
            'price' => 0,
            'status' => 'available',
        ]);

        // Public categories endpoint works for beneficiaries and guests (1.3).
        $this->requested('GET', '/food/categories')
            ->assertOk()
            ->assertJsonStructure(['categories', 'units']);

        // Default browse returns available only (1.1).
        $this->requested('GET', '/food')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $availFood->id);

        // Search by title / location (1.2).
        $this->requested('GET', '/food?q=Chicken')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $availFood->id);

        // Filter by status: reserved, completed, expired, all (1.3).
        $this->requested('GET', '/food?status=reserved')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $reservedFood->id);

        $this->requested('GET', '/food?status=completed')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $completedFood->id);

        $this->requested('GET', '/food?status=expired')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $expiredFood->id);

        // Filter by category, expiration, and free_only across all statuses (1.3).
        $this->requested('GET', "/food?status=all&category_id={$otherCategory->category_id}")
            ->assertOk()
            ->assertJsonPath('0.id', $reservedFood->id);

        $this->requested('GET', '/food?status=all&expiration=near_expiration&free_only=1')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $availFood->id);
    }

    public function test_beneficiary_daily_limit_tracking_history_and_service_rating_after_delivery(): void
    {
        $donor = $this->user('restaurant', 'donor-rate@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $individual = $this->user('beneficiary', 'ind-rate@example.test');
        $individual->beneficiary()->forceCreate([
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Ali Ahmed',
            'review_status' => Beneficiary::APPROVED,
        ]);
        $indToken = $this->login($individual->email, 'original-secret')->assertOk()->json('token');

        $volunteer = $this->user('volunteer', 'vol-rate@example.test');
        $volunteer->volunteer()->forceCreate([]);
        $volToken = $this->login($volunteer->email, 'original-secret')->assertOk()->json('token');

        // Configure daily limits by beneficiary type (individual=3, organization=15).
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('PUT', '/admin/beneficiary-limits/individual', ['daily_limit' => 3], $adminToken)->assertOk();
        $this->requested('PUT', '/admin/beneficiary-limits/organization', ['daily_limit' => 15], $adminToken)->assertOk();

        // 2.4: Beneficiary checks their daily limit summary.
        $this->requested('GET', '/beneficiary/daily-limit', [], $indToken)
            ->assertOk()
            ->assertJsonPath('beneficiary_type', 'individual')
            ->assertJsonPath('effective_limit', 3)
            ->assertJsonPath('used_today', 0)
            ->assertJsonPath('remaining_today', 3);

        $mealCategory = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $food = $donor->foods()->create([
            'title' => 'Grilled Meals',
            'description' => 'Fresh meals',
            'original_quantity' => 10,
            'unit' => 'meal',
            'quantity' => '10 meal',
            'category_id' => $mealCategory,
            'expiry_datetime' => now()->addHours(12),
            'location' => 'Sanaa',
            'price' => 0,
            'status' => 'available',
        ]);

        // Exceeding daily limit is rejected (2.4).
        $this->requested('POST', '/requests', [
            'food_id' => $food->id,
            'requested_quantity' => 4,
            'type' => 'delivery',
            'delivery_address' => 'Sanaa - Ring Rd',
        ], $indToken)->assertUnprocessable()->assertJsonValidationErrors('requested_quantity');

        // Valid request within limit (2.1, 2.2, 2.3).
        $reqId = $this->requested('POST', '/requests', [
            'food_id' => $food->id,
            'requested_quantity' => 2,
            'type' => 'delivery',
            'delivery_address' => 'Sanaa - Ring Rd',
        ], $indToken)->assertCreated()->json('id');

        // Daily limit reflects used=2, remaining=1.
        $this->requested('GET', '/beneficiary/daily-limit', [], $indToken)
            ->assertOk()
            ->assertJsonPath('used_today', 2)
            ->assertJsonPath('remaining_today', 1);

        // Request appears under active scope, not history (2.5, 2.6).
        $this->requested('GET', '/requests/mine?scope=active', [], $indToken)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $reqId)
            ->assertJsonPath('0.can_rate', false);

        $this->requested('GET', '/requests/mine?scope=history', [], $indToken)
            ->assertOk()
            ->assertJsonCount(0);

        // Rating BEFORE completion is blocked (3.1).
        $this->requested('POST', "/requests/{$reqId}/rating", [
            'rating' => 5,
            'feedback' => 'Too early',
        ], $indToken)->assertConflict();

        // Complete the delivery lifecycle.
        $this->requested('PATCH', "/requests/{$reqId}/accept", [], $donorToken)->assertOk();
        $deliveryId = $this->requested('POST', "/deliveries/{$reqId}/accept", [], $volToken)->assertCreated()->json('id');
        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'picked_up'], $volToken)->assertOk();
        $this->requested('PATCH', "/deliveries/{$deliveryId}/status", ['status' => 'delivered', 'received_quantity' => 2], $volToken)->assertOk();

        // Now appears in history with can_rate = true (2.6, 3.1).
        $this->requested('GET', '/requests/mine?scope=history', [], $indToken)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $reqId)
            ->assertJsonPath('0.can_rate', true);

        // Submit rating and feedback (3.1, 3.2).
        $this->requested('POST', "/requests/{$reqId}/rating", [
            'rating' => 5,
            'feedback' => 'Fast delivery and great food quality!',
        ], $indToken)
            ->assertCreated()
            ->assertJsonPath('rating.rating', 5)
            ->assertJsonPath('rating.feedback', 'Fast delivery and great food quality!')
            ->assertJsonPath('can_rate', false);

        // Duplicate rating is rejected.
        $this->requested('POST', "/requests/{$reqId}/rating", [
            'rating' => 4,
            'feedback' => 'Duplicate',
        ], $indToken)->assertConflict();

        // Volunteer's rating_avg is automatically updated.
        $this->assertEquals(5.00, (float) Volunteer::where('user_id', $volunteer->id)->value('rating_avg'));
    }
}
