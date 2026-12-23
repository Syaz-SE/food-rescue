<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\Food;
use App\Models\FoodRequest;
use App\Services\AdminReportController;
use Tests\TestCase;

class AdminMatchingConflictsAndReportsTest extends TestCase
{
    public function test_matching_reject_next_candidate_urgent_auto_approve_conflicts_cancel_and_reports(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');

        $donor = $this->user('restaurant', 'match-donor@example.test');
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        $benHigh = $this->user('beneficiary', 'high@example.test');
        $benHigh->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'high',
            'latitude' => 24.01, 'longitude' => 46.01, 'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);
        $benNormal = $this->user('beneficiary', 'normal@example.test');
        $benNormal->beneficiary()->create([
            'beneficiary_type' => Beneficiary::INDIVIDUAL, 'priority_level' => 'normal',
            'latitude' => 24.50, 'longitude' => 46.50, 'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);
        $benMedium = $this->user('beneficiary', 'medium@example.test');
        $benMedium->beneficiary()->create([
            'beneficiary_type' => Beneficiary::ASSOCIATION, 'org_name' => 'Hope Assoc', 'priority_level' => 'normal',
            'review_status' => Beneficiary::APPROVED, 'is_verified' => true,
        ]);

        // Update beneficiary need level directly (Req 3.4)
        $this->requested('PATCH', '/admin/beneficiaries/' . $benMedium->id . '/need-level', [
            'priority_level' => 'medium',
        ], $adminToken)->assertOk()->assertJsonPath('profile.priority_level', 'medium');

        // Create urgent food (uncooked kg -> checks meal_equivalent = 2 * 10 = 20)
        $food = Food::create([
            'user_id' => $donor->id, 'title' => 'Fresh Rice Sack', 'description' => 'Dry rice',
            'quantity' => '10 kg', 'location' => 'Main Market', 'status' => 'available',
            'expiry_datetime' => now()->addHours(4),
        ]);
        $this->assertEquals(20.0, (float) $food->fresh()->meal_equivalent);

        $reqHigh = FoodRequest::create([
            'food_id' => $food->id, 'beneficiary_id' => $benHigh->id, 'type' => 'pickup',
            'status' => 'pending', 'requested_quantity' => 4, 'unit' => 'kg', 'beneficiary_type' => 'individual',
        ]);
        $reqNormal = FoodRequest::create([
            'food_id' => $food->id, 'beneficiary_id' => $benNormal->id, 'type' => 'delivery',
            'delivery_address' => 'Road 5', 'status' => 'pending', 'requested_quantity' => 4, 'unit' => 'kg',
            'beneficiary_type' => 'individual',
        ]);

        // Intelligent matching ranks high-need candidate #1
        $recs = $this->requested('GET', '/admin/matching/foods/' . $food->id, [], $adminToken)
            ->assertOk()->assertJsonCount(2, 'recommendations')->json('recommendations');
        $this->assertSame($reqHigh->id, $recs[0]['request_id']);
        $this->assertTrue($recs[0]['is_top_candidate']);
        $this->assertFalse($recs[0]['is_only_candidate']);

        // Rejecting top candidate records reason and automatically returns next candidate (Req 5.6)
        $rejected = $this->requested('POST', '/admin/matching/' . $recs[0]['id'] . '/reject', [
            'reason' => 'Distance preference',
        ], $adminToken)->assertOk();
        $this->assertSame($reqNormal->id, $rejected->json('next_candidate.request_id'));
        $this->assertTrue($rejected->json('next_candidate.is_only_candidate'));
        $this->assertSame('rejected', $reqHigh->fresh()->status);

        // Conditional urgent auto-approval settings (Req 5.7)
        // Disabled by default -> approves 0
        $this->requested('POST', '/admin/matching/process-urgent', [], $adminToken)
            ->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('approved_count', 0);

        // Enable urgent auto-approval (threshold 6h, wait 30m) and backdate $reqNormal by 45 minutes
        $this->requested('PUT', '/admin/settings/urgent-matching', [
            'urgent_auto_approve_enabled' => true,
            'urgent_expiry_threshold_hours' => 6,
            'urgent_admin_wait_minutes' => 30,
        ], $adminToken)->assertOk()->assertJsonPath('urgent_auto_approve_enabled', true);

        FoodRequest::whereKey($reqNormal->id)->update(['created_at' => now()->subMinutes(45)]);
        $this->requested('POST', '/admin/matching/process-urgent', [], $adminToken)
            ->assertOk()->assertJsonPath('approved_count', 1);
        $this->assertSame('accepted', $reqNormal->fresh()->status);
        $this->assertTrue((bool) $reqNormal->fresh()->auto_approved);

        // Admin cancels ONLY the remaining unreserved 6 kg portion (Req 4.5)
        $this->requested('POST', '/admin/foods/' . $food->id . '/cancel', [
            'scope' => 'available_only',
            'reason' => 'Remaining unreserved portion spoiled',
        ], $adminToken)->assertOk()->assertJsonPath('food.remaining_quantity', '0.000')
            ->assertJsonPath('food.reserved_quantity', '4.000');

        // Dual-confirmation conflict: donor confirms handoff without volunteer pickup (Req 5.8)
        $this->requested('PATCH', '/requests/' . $reqNormal->id . '/donor-confirm-handoff', [], $donorToken)
            ->assertOk()->assertJsonPath('conflict_status', 'open');
        $this->requested('GET', '/admin/conflicts', [], $adminToken)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $reqNormal->id);

        // Admin resolves conflict with audit reason
        $this->requested('POST', '/admin/requests/' . $reqNormal->id . '/resolve-conflict', [
            'resolved_status' => 'completed',
            'reason' => 'Verified handoff via phone call with beneficiary',
        ], $adminToken)->assertOk()->assertJsonPath('request.status', 'completed')
            ->assertJsonPath('request.conflict_status', 'resolved');
        $this->assertDatabaseHas('dual_confirmation_conflict_logs', [
            'request_id' => $reqNormal->id,
            'resolved_status' => 'completed',
        ]);

        // Comprehensive stats & expiring foods list (Reqs 7.1, 7.2)
        $this->requested('GET', '/admin/stats/comprehensive', [], $adminToken)
            ->assertOk()->assertJsonPath('requests.auto_approved', 1);
        $this->requested('GET', '/admin/foods/expiring', [], $adminToken)
            ->assertOk();

        // All 8 periodic reports work in BOTH JSON and CSV formats (Req 7.3)
        foreach (['donations', 'requests', 'matching', 'users', 'pickups', 'deliveries', 'conflicts', 'volunteer_performance'] as $type) {
            $this->requested('GET', '/admin/reports/' . $type . '?format=json', [], $adminToken)
                ->assertOk()->assertJsonPath('report_type', $type);
            $csv = $this->requested('GET', '/admin/reports/' . $type . '?format=csv', [], $adminToken)
                ->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
            $this->assertNotEmpty($csv->streamedContent());
        }
    }
}
