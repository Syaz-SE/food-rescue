<?php

namespace Tests\Feature;

use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BenefitAndDonationMonitoringTest extends TestCase
{
    public function test_defaults_overrides_audit_and_limits_after_rejection_or_cancellation(): void
    {
        [$admin, $donor, $donorToken] = $this->accounts();
        $beneficiary = $this->user('beneficiary', 'benefit@example.test');
        $token = $this->token($beneficiary);
        foreach (['individual' => 3, 'association' => 8, 'organization' => 12] as $type => $limit) {
            $this->requested('PUT', "/admin/beneficiary-limits/$type", ['daily_limit' => $limit], $admin)
                ->assertOk()->assertJsonPath($type, $limit);
        }
        $this->requested('PUT', '/admin/beneficiary-limits/individual', ['daily_limit' => -1], $admin)->assertUnprocessable();
        $this->requested('PUT', "/admin/beneficiaries/{$beneficiary->id}/daily-limit", ['daily_limit' => 4], $token)->assertForbidden();
        $this->requested('PUT', "/admin/beneficiaries/{$beneficiary->id}/daily-limit", ['daily_limit' => 4], $admin)
            ->assertOk()->assertJsonPath('default_limit', 3)->assertJsonPath('effective_limit', 4);
        $beneficiaryId = $beneficiary->beneficiary()->firstOrFail()->getKey();
        $this->assertDatabaseHas('beneficiary_limit_changes', ['beneficiary_id' => $beneficiaryId, 'previous_limit' => null, 'new_limit' => 4]);
        $this->assertSame(4, DB::table('beneficiary_limit_changes')->whereNotNull('admin_id')->whereNotNull('created_at')->count());

        $first = $this->food($donor, 'First');
        $second = $this->food($donor, 'Second');
        $id = $this->requestMeals($first, 3, $token)->assertCreated()->json('id');
        $this->requestMeals($second, 2, $token)->assertUnprocessable()->assertJsonPath('errors.requested_quantity.0', 'Daily meal limit reached. Remaining eligible meals: 1.');
        $this->requested('PATCH', "/requests/$id/reject", ['reason' => 'Unavailable today'], $donorToken)->assertOk();
        $id = $this->requestMeals($second, 4, $token)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$id/cancel", [], $token)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->requested('PUT', "/admin/beneficiaries/{$beneficiary->id}/daily-limit", ['daily_limit' => null], $admin)
            ->assertOk()->assertJsonPath('effective_limit', 3);
        $this->requestMeals($first, 4, $token)->assertUnprocessable();
        $id = $this->requestMeals($first, 3, $token)->assertCreated()->json('id');
        $this->requested('PUT', '/admin/beneficiary-limits/individual', ['daily_limit' => 0], $admin)->assertOk();
        $this->assertDatabaseHas('requests', ['id' => $id, 'requested_quantity' => 3, 'status' => 'pending']);

        $organization = $this->user('beneficiary', 'org@example.test');
        $organization->beneficiary()->forceCreate(['beneficiary_type' => 'organization', 'review_status' => 'pending']);
        $this->login($organization->email, 'original-secret')->assertForbidden();
        $organization->beneficiary()->first()->forceFill(['review_status' => 'approved', 'org_name' => 'Fixture Org'])->save();
        $this->requestMeals($second, 5, $this->token($organization))->assertCreated()->assertJsonPath('beneficiary_type', 'organization');
        $pantry = $donor->foods()->create(['title' => 'Dry rice', 'description' => 'Bag', 'quantity' => '4 kg', 'location' => 'North gate']);
        $this->requestMeals($pantry, 1, $token)->assertCreated()->assertJsonPath('requested_meals', null)->assertJsonPath('unit', 'kg');
    }

    public function test_admin_monitoring_permissions_partial_and_full_receipt_and_release(): void
    {
        [$admin, $donor, $donorToken] = $this->accounts();
        $first = $this->token($this->user('beneficiary', 'first@example.test'));
        $second = $this->token($this->user('beneficiary', 'second@example.test'));
        $food = $this->food($donor, 'Rice meal');
        $path = "/admin/foods/{$food->id}";

        $reservation = $this->requestMeals($food, 3, $first)->assertCreated()->json('id');
        $other = $this->requestMeals($food, 4, $second)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$reservation/accept", [], $admin)->assertForbidden();
        $this->requested('GET', '/admin/requests/monitor', [], $first)->assertForbidden();
        $this->requested('GET', $path, [], $donorToken)->assertForbidden();
        $this->requested('PATCH', "/requests/$reservation/accept", [], $donorToken)->assertOk();
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('status', 'partially_reserved')
            ->assertJsonPath('reserved_quantity', '3.000')->assertJsonPath('remaining_quantity', '2.000');
        $this->requested('PATCH', "/requests/$other/accept", [], $donorToken)->assertStatus(400);
        $this->requested('PATCH', "/requests/$other/reject", ['reason' => 'Only two meals remain'], $donorToken)->assertOk();
        $other = $this->requestMeals($food, 2, $second)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$other/accept", [], $donorToken)->assertOk();
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('status', 'reserved')->assertJsonPath('remaining_quantity', '0.000');
        $this->requested('PATCH', "/requests/$other/cancel", [], $first)->assertForbidden();
        $this->requested('PATCH', "/requests/$other/cancel", [], $second)->assertOk();
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('remaining_quantity', '2.000');

        $this->requested('PATCH', "/requests/$reservation/receive", ['received_quantity' => 1], $first)->assertConflict();
        $code = $this->receiptCode($reservation, 'donor_handover');
        $partial = ['otp' => $code, 'received_quantity' => 1];
        $this->requested('POST', "/requests/$reservation/confirm-handover-otp", $partial, $donorToken)
            ->assertOk()->assertJsonPath('status', 'accepted')->assertJsonPath('received_quantity', '1.000');
        $this->requested('POST', "/requests/$reservation/confirm-handover-otp", $partial, $donorToken)->assertUnprocessable();
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('status', 'partially_received')
            ->assertJsonPath('received_quantity', '1.000')->assertJsonPath('reserved_quantity', '2.000');
        $code = $this->requested('GET', "/requests/$reservation/handover-otp", [], $first)->assertOk()->json('code');
        $this->requested('POST', "/requests/$reservation/confirm-handover-otp", ['otp' => $code, 'received_quantity' => 2, 'final' => true], $donorToken)
            ->assertOk()->assertJsonPath('status', 'completed');
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('remaining_quantity', '3.000');
        $last = $this->requestMeals($food, 3, $second, 'delivery')->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$last/accept", [], $donorToken)->assertOk();
        $volunteer = $this->token($this->user('volunteer', 'volunteer@example.test'));
        $delivery = $this->requested('POST', "/deliveries/$last/accept", [], $volunteer)->assertCreated()->json('id');
        $this->requested('PATCH', "/deliveries/$delivery/status", ['status' => 'delivered'], $volunteer)->assertConflict();
        $this->verifyDeliveryStage($delivery, $volunteer, 'picked_up')->assertOk();
        $this->verifyDeliveryStage($delivery, $volunteer, 'delivered', ['received_quantity' => 1])
            ->assertOk()->assertJsonPath('status', 'picked_up');
        $this->verifyDeliveryStage($delivery, $volunteer, 'delivered')->assertOk();
        $this->requested('GET', $path, [], $admin)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('received_quantity', '5.000');
        $this->requested('GET', "/admin/requests/$last", [], $admin)->assertOk()->assertJsonPath('requested_meals', '3.000')
            ->assertJsonPath('delivery_id', $delivery)->assertJsonPath('delivery_status', 'delivered')->assertJsonPath('donation.id', $food->id);
        $this->requested('GET', '/admin/requests/monitor?search=Rice&status=rejected&beneficiary_type=individual&category_id='.$food->category_id, [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('statistics.cancelled', 1)->assertJsonPath('data.0.rejection_reason', 'Only two meals remain');
        $this->requested('GET', "/admin/requests/monitor?search=$reservation", [], $admin)->assertOk()->assertJsonPath('data.0.id', $reservation);
        $cancel = $this->food($donor, 'Withdrawn');
        $this->requested('DELETE', "/food/{$cancel->id}", [], $donorToken)->assertOk();
        $this->requested('GET', '/admin/foods/monitor?status=cancelled&search=Regression+bakery', [], $admin)
            ->assertOk()->assertJsonPath('data.0.id', $cancel->id);
    }

    public function test_expiration_filters_automatic_alerts_and_expiration_history(): void
    {
        [$admin, $donor, $donorToken] = $this->accounts();
        $this->travelTo(Carbon::parse('2026-11-12T12:00:00Z'));
        $later = $this->food($donor, 'Later', now()->addHours(24)->addSecond());
        $edge = $this->food($donor, 'Edge', now()->addHours(24));
        $near = $this->food($donor, 'Near', now()->addHour());
        $expired = $this->food($donor, 'Expired', now());
        $this->food($donor, 'Unknown');
        foreach ([$later->id => 'valid', $edge->id => 'near_expiration', $near->id => 'near_expiration', $expired->id => 'expired'] as $id => $condition) {
            $this->requested('GET', "/admin/foods/$id", [], $admin)->assertOk()->assertJsonPath('expiration_condition', $condition);
        }
        $this->requested('GET', '/admin/foods/monitor?search=Edge&expiration=near_expiration&status=available&category_id='.$edge->category_id, [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $edge->id);
        $this->requested('GET', '/admin/foods/monitor?expiration=expired&status=expired', [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $expired->id)->assertJsonPath('data.0.seconds_until_expiry', 0);
        $user = $this->user('beneficiary', 'expiry@example.test');
        $token = $this->token($user);
        $this->requestMeals($expired, 1, $token)->assertStatus(400);
        $benefit = $this->requestMeals($near, 2, $token)->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$benefit/accept", [], $donorToken)->assertOk();

        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->requested('GET', '/notifications', [], $admin)->assertOk()->assertJsonPath('unread_count', 3);
        $this->travel(1)->hours();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $response = $this->requested('GET', '/notifications', [], $admin)->assertOk()->assertJsonPath('unread_count', 5);
        $event = collect($response->json('notifications'))->first(fn ($n) => $n['type'] === 'donation_expired' && $n['data']['food_id'] === $near->id);
        $this->assertSame('5.000', $event['data']['remaining_quantity']);
        $this->assertSame('Regression bakery', $event['data']['donor_name']);
        $this->requested('PATCH', '/notifications/'.$event['id'].'/read', [], $admin)->assertOk();
        $this->requested('GET', '/notifications', [], $admin)->assertJsonPath('unread_count', 4);
        $this->assertDatabaseHas('requests', ['id' => $benefit, 'status' => 'cancelled']);

        // Requirement 2.6: An expired donation cannot be edited directly.
        $this->requested('PUT', "/food/{$near->id}", [
            'title' => $near->title, 'description' => $near->description, 'location' => $near->location,
            'original_quantity' => 5, 'unit' => 'meal', 'expiry_datetime' => now()->addHours(2)->toIso8601String(),
        ], $donorToken)->assertConflict();

        // Editing expiry on an available, unreserved donation records expiration change history and bumps expiry_version.
        $this->requested('PUT', "/food/{$edge->id}", [
            'title' => $edge->title, 'description' => $edge->description, 'location' => $edge->location,
            'original_quantity' => 5, 'unit' => 'meal', 'expiry_datetime' => now()->addHours(2)->toIso8601String(),
        ], $donorToken)->assertOk();
        $this->requested('GET', "/admin/foods/{$edge->id}", [], $admin)->assertOk()
            ->assertJsonPath('expiration_changes.0.previous_expiry', '2026-11-13T12:00:00+00:00');
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->assertDatabaseCount('donation_expiration_events', 6);
        $this->travelBack();
    }

    public function test_partial_cancellation_preserves_original_and_keeps_released_stock_separate(): void
    {
        [$admin, $donor, $donorToken] = $this->accounts();
        $ben = $this->token($this->user());
        $food = $this->food($donor, 'Partial');
        $id = $this->requestMeals($food, 3, $ben)->assertCreated()->json('id');
        $this->requested('POST', "/admin/requests/$id/resolve-conflict", [
            'resolved_status' => 'completed', 'reason' => 'No reservation yet',
        ], $admin)->assertConflict();
        $this->requested('PATCH', "/requests/$id/accept", [], $donorToken)->assertOk();
        $this->requested('POST', "/admin/foods/{$food->id}/cancel", [
            'scope' => 'available_only', 'reason' => 'Unreserved food withdrawn',
        ], $admin)->assertOk()->assertJsonPath('food.original_quantity', '5.000')
            ->assertJsonPath('food.cancelled_quantity', '2.000');
        $this->requested('PATCH', "/requests/$id/cancel", [], $ben)->assertOk();
        $ledger = $food->refresh()->quantityLedger();
        $this->assertSame(2.0, $ledger['cancelled']);
        $this->assertSame(3.0, $ledger['available']);
        $this->assertTrue($ledger['is_balanced']);
    }

    public function test_report_respects_donor_estimates_and_separates_units(): void
    {
        [$admin, $donor] = $this->accounts();
        $this->food($donor, 'Meals');
        $food = $donor->foods()->create([
            'title' => 'Raw', 'description' => 'Rice', 'quantity' => '3 kg', 'location' => 'Gate',
            'meal_equivalent' => 7, 'status' => 'completed',
        ]);
        $this->assertSame(3.5, $food->equivalentMeals(1.5));
        $this->requested('GET', '/admin/stats/comprehensive', [], $admin)
            ->assertOk()->assertJsonPath('quantities.by_unit.kg.original_quantity', 3)
            ->assertJsonPath('quantities.by_unit.meal.original_quantity', 5)
            ->assertJsonMissingPath('quantities.original_quantity')
            ->assertJsonPath('rescued_vs_expired.rescued_meals', 7);
    }

    public function test_delivery_receipt_requires_fresh_code_for_each_partial_delivery(): void
    {
        [, $donor, $donorToken] = $this->accounts();
        $ben = $this->token($this->user());
        $vol = $this->token($this->user('volunteer', 'driver@example.test'));
        $food = $this->food($donor, 'Partial delivery', now()->addHours(2));
        $id = $this->requestMeals($food, 4, $ben, 'delivery')->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$id/accept", [], $donorToken)->assertOk();
        $d = $this->requested('POST', "/deliveries/$id/accept", [], $vol)->assertCreated()->json('id');
        $this->verifyDeliveryStage($d, $vol, 'picked_up')->assertOk();
        $endpoint = "/deliveries/$d/confirm-delivery-otp";
        $otp = $this->receiptCode($id, 'beneficiary_delivery');
        \App\Models\HandoverOtp::where('request_id', $id)->where('stage', 'beneficiary_delivery')
            ->update(['expires_at' => now()]);
        $this->requested('POST', $endpoint, compact('otp'), $vol)->assertUnprocessable();
        $otp = $this->requested('GET', "/requests/$id/handover-otp", [], $ben)->assertOk()->json('code');
        $partial = ['otp' => $otp, 'received_quantity' => 2];
        $this->requested('POST', $endpoint, $partial + ['final' => true], $vol)->assertConflict();
        $this->requested('POST', $endpoint, $partial, $vol)->assertOk()->assertJsonPath('status', 'picked_up');
        $this->requested('POST', $endpoint, $partial, $vol)->assertUnprocessable();
        $this->assertSame(2.0, $food->refresh()->quantityLedger()['picked_up']);
        $this->assertSame('1.000', $food->remaining_quantity);
        $this->verifyDeliveryStage($d, $vol, 'delivered')->assertOk()->assertJsonPath('status', 'delivered');
        $this->assertSame('4.000', $food->refresh()->received_quantity);
        $this->assertSame('4.000', $food->collected_quantity);
        $this->assertSame('1.000', $food->remaining_quantity);
        $this->assertTrue($food->quantityLedger()['is_balanced']);
    }

    public function test_expiry_during_delivery_closes_the_task_without_returning_collected_food_to_stock(): void
    {
        [, $donor, $donorToken] = $this->accounts();
        $ben = $this->token($this->user());
        $vol = $this->token($this->user('volunteer', 'driver@example.test'));
        $food = $this->food($donor, 'Expiry', now()->addHour());
        $id = $this->requestMeals($food, 5, $ben, 'delivery')->assertCreated()->json('id');
        $this->requested('PATCH', "/requests/$id/accept", [], $donorToken)->assertOk();
        $d = $this->requested('POST', "/deliveries/$id/accept", [], $vol)->assertCreated()->json('id');
        $this->requested('PATCH', "/deliveries/$d/status", ['status' => 'picked_up'], $vol)->assertConflict();
        $this->verifyDeliveryStage($d, $vol, 'picked_up')->assertOk();
        $this->requested('PATCH', "/deliveries/$d/status", ['status' => 'delivered'], $vol)->assertConflict();
        $otp = $this->receiptCode($id, 'beneficiary_delivery');
        $this->travel(2)->hours();
        $this->requested('POST', "/deliveries/$d/confirm-delivery-otp", compact('otp'), $vol)->assertConflict();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->artisan('donations:monitor-expiration')->assertSuccessful();
        $this->assertSame('expired', $food->refresh()->currentStatus(now()));
        $this->assertSame('5.000', $food->cancelled_quantity);
        $this->assertSame('0.000', $food->remaining_quantity);
        $this->assertTrue($food->quantityLedger()['is_balanced']);
        $this->assertDatabaseHas('deliveries', ['id' => $d, 'status' => 'cancelled']);
        $this->travelBack();
    }

    private function accounts(): array
    {
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'donor@example.test');
        $this->approvedOrganization($donor);

        return [$admin, $donor, $this->token($donor)];
    }

    private function token(User $user): string
    {
        return $this->login($user->email, 'original-secret')->assertOk()->json('token');
    }

    private function food(User $donor, string $title, ?Carbon $expiry = null): Food
    {
        return $donor->foods()->create([
            'title' => $title, 'description' => 'Five meals', 'quantity' => '5 meal', 'location' => 'North gate',
            'category_id' => FoodCategory::where('meal_based', true)->firstOrFail()->category_id,
            'expiry_datetime' => $expiry,
        ]);
    }

    private function requestMeals(Food $food, int $quantity, string $token, string $type = 'pickup')
    {
        return $this->requested('POST', '/requests', [
            'food_id' => $food->id, 'type' => $type, 'requested_quantity' => $quantity,
            'delivery_address' => $type === 'delivery' ? 'Main Street' : null,
        ], $token);
    }
}
