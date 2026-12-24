<?php

namespace Tests\Feature;

use App\Models\DonorOrganization;
use App\Models\Food;
use App\Models\FoodCategory;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminDonorActivityTest extends TestCase
{
    public function test_administrators_can_search_and_filter_registered_donors_and_read_actual_timestamps(): void
    {
        $admin = $this->adminToken();
        $donor = $this->user('restaurant', 'tracked@example.test');
        $this->approvedOrganization($donor);
        $donor->forceFill(['created_at' => '2025-01-02 12:13:14', 'updated_at' => '2025-02-03 13:14:15'])->save();
        $donor->donorOrganization->forceFill([
            'org_name' => 'Bright Bakery', 'contact_person' => 'Dana Saleh', 'phone_number' => '0559876543',
            'address' => 'Sana’a, Hadda Street', 'updated_at' => '2025-03-04 14:15:16',
        ])->save();

        $pending = $this->user('restaurant', 'pending@example.test');
        $this->approvedOrganization($pending);
        $pending->donorOrganization->update(['org_name' => 'Bright Market', 'donor_type' => 'food_store']);
        $pending->donorOrganization->forceFill(['review_status' => DonorOrganization::PENDING, 'is_active' => false])->save();
        $incomplete = $this->user('restaurant', 'incomplete@example.test');
        $volunteer = $this->user('volunteer', 'driver@example.test');

        $this->requested('GET', '/admin/donors', [], $admin)->assertOk()->assertJsonPath('total', 3);
        foreach (['bright+bakery', 'Dana+Saleh', '9876543'] as $term) {
            $this->requested('GET', '/admin/donors?search='.$term, [], $admin)
                ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $donor->id);
        }
        $this->requested('GET', '/admin/donors?search=Bright&donor_type=bakery&review_status=approved&account_status=active', [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.address', $donor->donorOrganization->address);
        $this->requested('GET', '/admin/donors?donor_type=food_store&review_status=pending&account_status=inactive', [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $pending->id);
        $this->requested('GET', '/admin/donors?review_status=incomplete&account_status=inactive', [], $admin)
            ->assertOk()->assertJsonPath('data.0.id', $incomplete->id)->assertJsonPath('data.0.information_updated_at', null);
        $this->requested('GET', '/admin/donors?search=%25', [], $admin)->assertOk()->assertJsonPath('total', 0);

        $this->requested('GET', "/admin/donors/{$donor->id}?include_donations=0", [], $admin)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('organization.commercial_lic', 'REG-100')->assertJsonPath('account_email', $donor->email)
            ->assertJsonPath('created_at', '2025-01-02T12:13:14+00:00')
            ->assertJsonPath('account_updated_at', '2025-02-03T13:14:15+00:00')
            ->assertJsonPath('information_updated_at', '2025-03-04T14:15:16+00:00')
            ->assertJsonPath('donation_statistics.total', 0)->assertJsonMissingPath('donations');

        $this->requested('GET', "/admin/donors/{$volunteer->id}", [], $admin)->assertNotFound();
        $this->requested('GET', '/admin/donors')->assertUnauthorized();
        $token = $this->login($volunteer->email, 'original-secret')->assertOk()->json('token');
        $this->requested('GET', "/admin/donors/{$donor->id}/donations", [], $token)->assertForbidden();
    }

    public function test_donation_history_totals_use_only_actual_records_and_group_compatible_units(): void
    {
        $admin = $this->adminToken();
        $donor = $this->user('restaurant', 'food@example.test');
        $this->approvedOrganization($donor);
        $token = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $this->requested('GET', '/food/categories', [], $token)->assertOk()->assertJsonFragment(['kg']);
        [$bakery, $dairy] = FoodCategory::whereIn('category_name', ['Bakery', 'Dairy'])->orderBy('category_id')->pluck('category_id')->all();
        $base = ['title' => 'Fresh bread', 'description' => 'Available today', 'location' => 'Hadda Street'];
        $first = $this->postDonation($token, '2025-05-10 00:00:00', $base + [
            'original_quantity' => '2.125', 'unit' => 'kg', 'category_id' => $bakery,
            'prep_datetime' => '2025-05-10T06:30:00+03:00', 'expiry_datetime' => '2025-05-11T10:00:00+03:00',
            'storage_temp' => '4.5',
        ]);
        $second = $this->postDonation($token, '2025-05-10 23:59:59', $base + ['quantity' => '3 kg', 'category_id' => $bakery]);
        $third = $this->postDonation($token, '2025-05-11 00:00:00', $base + ['quantity' => '4 liters', 'category_id' => $dairy]);
        $unknown = $this->postDonation($token, '2025-05-11 00:00:01', $base + ['quantity' => 'One tray and two bags']);
        Food::findOrFail($second)->update(['status' => 'reserved']);
        Food::findOrFail($third)->update(['status' => 'completed']);
        $outsider = $this->user('restaurant', 'outside@example.test');
        $outsider->foods()->create($base + ['quantity' => '100 kg']);

        $this->travelTo(Carbon::parse('2025-05-11 01:00:00 UTC'));
        $api = "/admin/donors/{$donor->id}";
        $this->requested('GET', $api, [], $admin)->assertOk()->assertJsonPath('donation_count', 4)
            ->assertJsonPath('donation_statistics', [
                'total' => 4, 'active' => 3, 'available' => 2, 'reserved' => 1, 'completed' => 1, 'unmeasured' => 1,
                'quantities' => [
                    ['unit' => 'kg', 'original_quantity' => '5.125', 'remaining_quantity' => '2.125'],
                    ['unit' => 'l', 'original_quantity' => '4.000', 'remaining_quantity' => '0.000'],
                ],
            ]);
        $this->requested('GET', "$api/donations", [], $admin)->assertOk()->assertJsonPath('total', 4)
            ->assertJsonPath('data.0.id', $unknown)->assertJsonPath('data.0.quantity', 'One tray and two bags')
            ->assertJsonPath('data.0.original_quantity', null)->assertJsonPath('data.1.id', $third)
            ->assertJsonPath('data.1.status', 'completed')->assertJsonPath('data.2.status', 'reserved');
        $dates = "category_id=$bakery&submitted_from=2025-05-10&submitted_to=2025-05-10";
        $this->requested('GET', "$api/donations?$dates&sort=oldest", [], $admin)
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $first)->assertJsonPath('data.1.id', $second)
            ->assertJsonPath('data.0.category.category_name', 'Bakery')->assertJsonPath('data.0.location', 'Hadda Street')
            ->assertJsonPath('data.0.original_quantity', '2.125')->assertJsonPath('data.0.remaining_quantity', '2.125')
            ->assertJsonPath('data.0.created_at', '2025-05-10T00:00:00+00:00')
            ->assertJsonPath('data.0.prep_datetime', '2025-05-10T03:30:00+00:00')
            ->assertJsonPath('data.0.expiry_datetime', '2025-05-11T07:00:00+00:00')->assertJsonPath('data.0.storage_temp', '4.50');
        $this->requested('GET', "$api/donations?$dates&status=reserved", [], $admin)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.0.remaining_quantity', '0.000');
        $this->requested('GET', "$api/donations?category_id=$dairy&submitted_to=2025-05-10", [], $admin)
            ->assertOk()->assertJsonPath('total', 0);
        $this->requested('GET', "$api/donations?status=invalid&sort=invalid&submitted_from=2025-05-11&submitted_to=2025-05-10", [], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'sort', 'submitted_to']);
        $this->requested('POST', '/food', $base + ['original_quantity' => -2, 'unit' => 'unknown', 'category_id' => 1000], $token)
            ->assertUnprocessable()->assertJsonValidationErrors(['original_quantity', 'unit', 'category_id']);
        $this->requested('PUT', "/food/$first", $base + ['quantity' => '2.125 kg', 'expiry_datetime' => '2025-05-10T03:00:00Z'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors('expiry_datetime');
        $this->assertDatabaseHas('foods', ['id' => $first, 'user_id' => $donor->id, 'category_id' => $bakery]);
        $this->assertTrue(Food::findOrFail($first)->donorOrganization->is($donor->donorOrganization));
        $this->travelBack();
    }

    public function test_activation_preserves_review_and_donations_and_blocks_an_existing_web_session(): void
    {
        $admin = $this->adminToken();
        $donor = $this->user('restaurant', 'activation@example.test');
        $this->approvedOrganization($donor);
        $token = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $food = $this->postDonation($token, '2025-08-01 10:00:00', [
            'title' => 'Fruit', 'description' => 'Fresh fruit', 'quantity' => '7 boxes', 'location' => 'Hadda',
        ]);
        $api = "/admin/donors/{$donor->id}";
        $version = $donor->donorOrganization->workflow_version;
        $activation = ['active' => false, 'version' => $version, 'reason' => 'Seasonal closure'];
        $this->travelTo(Carbon::parse('2025-08-02 12:00:00 UTC'), function () use ($api, $admin, $activation) {
            $this->requested('PATCH', "$api/activation", $activation, $admin)->assertOk()
                ->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.is_active', false);
            $this->requested('GET', $api, [], $admin)->assertOk()->assertJsonPath('account_updated_at', '2025-08-02T12:00:00+00:00');
        });
        $this->login($donor->email, 'original-secret')->assertForbidden()->assertJsonMissingPath('token');
        $this->requested('GET', '/food/mine', [], $token)->assertUnauthorized();
        config(['sanctum.stateful' => ['localhost']]);
        $this->actingAs($donor->fresh(), 'web')->getJson('/api/food/mine', ['Referer' => 'http://localhost/restaurant'])
            ->assertForbidden()->assertJsonPath('code', 'DONOR_INACTIVE');
        $this->assertGuest('web');

        $this->requested('PATCH', "$api/activation", ['active' => true, 'version' => $version + 1], $admin)
            ->assertOk()->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.is_active', true);
        $newToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $this->requested('GET', '/food/mine', [], $newToken)->assertOk()->assertJsonPath('0.id', $food);
        $this->requested('GET', "$api/donations", [], $admin)->assertOk()->assertJsonPath('data.0.id', $food);
        $this->assertDatabaseHas('foods', ['id' => $food, 'user_id' => $donor->id, 'quantity' => '7 boxes']);

        foreach ([DonorOrganization::PENDING, DonorOrganization::REJECTED] as $status) {
            $applicant = $this->user('restaurant', "$status@example.test");
            $this->approvedOrganization($applicant);
            $applicant->donorOrganization->forceFill(['review_status' => $status, 'is_active' => false])->save();
            $this->requested('PATCH', "/admin/donors/{$applicant->id}/activation", [
                'active' => true, 'version' => $applicant->donorOrganization->workflow_version,
            ], $admin)->assertConflict();
            $this->assertFalse($applicant->donorOrganization->fresh()->is_active);
        }
    }

    private function adminToken(): string
    {
        return $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
    }

    private function postDonation(string $token, string $time, array $data): int
    {
        $payload = array_merge([
            'expiry_datetime' => Carbon::parse($time, 'UTC')->addHours(12)->toIso8601String(),
        ], $data);

        return $this->travelTo(Carbon::parse($time, 'UTC'), fn () => $this->requested('POST', '/food', $payload, $token)->assertCreated()->json('id'));
    }
}
