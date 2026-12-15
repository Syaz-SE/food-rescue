<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class PlatformRegressionTest extends TestCase
{
    public function test_role_workflow_and_account_updates_preserve_existing_relationships(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('POST', '/auth/register', $this->registration('restaurant'))->assertCreated()->assertJsonMissingPath('token');
        $donor = User::where('email', 'restaurant@registration.example.test')->firstOrFail();
        $this->approvedOrganization($donor);
        $donorToken = $this->login($donor->email, 'registration-secret')->assertOk()->json('token');
        $beneficiaryToken = $this->registerRole('beneficiary');
        $volunteerToken = $this->registerRole('volunteer');

        $this->requested('POST', '/auth/register', $this->registration('admin'))
            ->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->requested('GET', '/admin/users', [], $beneficiaryToken)->assertForbidden();
        $this->requested('GET', '/deliveries/available', [], $donorToken)->assertForbidden();
        $this->requested('GET', '/food/mine', [], $volunteerToken)->assertForbidden();
        $this->requested('GET', '/requests/mine', [], $donorToken)->assertForbidden();

        $listing = [
            'title' => 'Fresh bread', 'description' => 'Unsold bread', 'price' => 0,
            'quantity' => '5 loaves', 'location' => 'Main Street',
        ];
        $foodId = $this->requested('POST', '/food', $listing, $donorToken)->assertCreated()->json('id');
        $listing['title'] = 'Fresh rolls';
        $this->requested('PUT', '/food/'.$foodId, $listing, $donorToken)
            ->assertOk()->assertJsonPath('title', 'Fresh rolls');
        $this->requested('GET', '/food?q=rolls')->assertOk()->assertJsonPath('0.id', $foodId);
        $this->requested('GET', '/food/'.$foodId)->assertOk()->assertJsonPath('status', 'available')
            ->assertJsonPath('remaining_quantity', '5.000');
        $this->requested('GET', '/food/mine', [], $donorToken)->assertOk()->assertJsonPath('0.id', $foodId);
        $this->requested('GET', '/stats/restaurant', [], $donorToken)->assertOk()->assertJsonPath('available', 1);

        $requestId = $this->requested('POST', '/requests', [
            'food_id' => $foodId, 'type' => 'delivery', 'delivery_address' => 'Main Street 10',
        ], $beneficiaryToken)->assertCreated()->json('id');
        $this->requested('GET', '/requests/restaurant', [], $donorToken)->assertOk()->assertJsonPath('0.id', $requestId);
        $this->requested('PATCH', '/requests/'.$requestId.'/accept', [], $donorToken)
            ->assertOk()->assertJsonPath('status', 'accepted');
        $this->requested('GET', '/food/'.$foodId)->assertOk()->assertJsonPath('status', 'reserved')
            ->assertJsonPath('remaining_quantity', '0.000');
        $this->requested('GET', '/deliveries/available', [], $volunteerToken)->assertOk()->assertJsonPath('0.id', $requestId);
        $deliveryId = $this->requested('POST', '/deliveries/'.$requestId.'/accept', [], $volunteerToken)
            ->assertCreated()->json('id');
        $this->requested('PATCH', '/deliveries/'.$deliveryId.'/status', ['status' => 'picked_up'], $volunteerToken)
            ->assertOk()->assertJsonPath('status', 'picked_up');

        $this->requested('PATCH', '/auth/me', ['name' => 'Updated bakery'], $donorToken)->assertOk();
        $this->requested('PATCH', '/auth/me', ['name' => 'Updated recipient'], $beneficiaryToken)->assertOk();
        $this->requested('PATCH', '/auth/me', ['name' => 'Updated driver'], $volunteerToken)->assertOk();
        $this->requested('GET', '/deliveries/mine', [], $volunteerToken)->assertOk()->assertJsonPath('0.id', $deliveryId);
        $this->requested('PATCH', '/deliveries/'.$deliveryId.'/status', ['status' => 'delivered'], $volunteerToken)
            ->assertOk()->assertJsonPath('status', 'delivered');
        $this->requested('GET', '/requests/mine', [], $beneficiaryToken)->assertOk()
            ->assertJsonPath('0.id', $requestId)
            ->assertJsonPath('0.restaurant_name', 'Updated bakery')
            ->assertJsonPath('0.beneficiary_name', 'Updated recipient')
            ->assertJsonPath('0.volunteer_name', 'Updated driver')
            ->assertJsonPath('0.status', 'completed');

        $secondFood = $this->requested('POST', '/food', $listing, $donorToken)->assertCreated()->json('id');
        $pickup = $this->requested('POST', '/requests', ['food_id' => $secondFood, 'type' => 'pickup'], $beneficiaryToken)
            ->assertCreated()->json('id');
        $this->requested('PATCH', '/requests/'.$pickup.'/reject', [], $donorToken)
            ->assertOk()->assertJsonPath('status', 'rejected');
        $this->requested('DELETE', '/food/'.$secondFood, [], $donorToken)->assertOk();
        $this->requested('GET', '/food/'.$secondFood)->assertNotFound();

        $this->requested('GET', '/admin/stats/overview', [], $adminToken)->assertOk()->assertJsonPath('meals_saved', 0);
        $this->requested('GET', '/admin/foods', [], $adminToken)->assertOk()->assertJsonFragment([
            'id' => $foodId, 'status' => 'completed', 'original_quantity' => '5.000', 'remaining_quantity' => '0.000',
        ]);
        $this->requested('GET', '/admin/requests', [], $adminToken)->assertOk()->assertJsonPath('0.id', $requestId);
        $this->requested('GET', '/admin/deliveries', [], $adminToken)->assertOk()->assertJsonPath('0.id', $deliveryId);
        $this->requested('GET', '/admin/analytics', [], $adminToken)->assertOk()->assertJsonCount(7);
        $this->requested('GET', '/admin/users', [], $adminToken)->assertOk()->assertJsonCount(3);

        $this->requested('POST', '/auth/logout', [], $beneficiaryToken)->assertOk();
        $this->requested('GET', '/requests/mine', [], $beneficiaryToken)->assertUnauthorized();
    }

    public function test_terms_and_notifications_still_work_and_account_remains_accessible(): void
    {
        $adminToken = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $token = $this->registerRole('beneficiary');
        $otherToken = $this->registerRole('volunteer');

        $this->requested('POST', '/admin/terms/publish', [
            'version' => 'new-version', 'requires_acceptance' => true,
        ], $adminToken)->assertCreated()->assertJsonPath('notified_count', 2);
        $this->requested('GET', '/terms/current')->assertOk()->assertJsonPath('version', 'new-version');
        $this->requested('GET', '/requests/mine', [], $token)->assertForbidden()
            ->assertJsonPath('code', 'TERMS_ACCEPTANCE_REQUIRED');
        $this->requested('GET', '/auth/me', [], $token)->assertOk()->assertJsonPath('needs_terms_acceptance', true);
        $this->requested('PATCH', '/auth/me', ['name' => 'New name'], $token)->assertOk()
            ->assertJsonPath('needs_terms_acceptance', true);
        $this->requested('PUT', '/auth/password', [
            'current_password' => 'registration-secret', 'password' => 'changed-secret',
            'password_confirmation' => 'changed-secret',
        ], $token)->assertNoContent();

        $notification = $this->requested('GET', '/notifications', [], $token)->assertOk()
            ->assertJsonPath('unread_count', 1)->json('notifications.0.id');
        $this->requested('PATCH', '/notifications/'.$notification.'/read', [], $otherToken)->assertNotFound();
        $this->requested('PATCH', '/notifications/'.$notification.'/read', [], $token)->assertOk();
        $this->requested('GET', '/notifications', [], $token)->assertOk()->assertJsonPath('unread_count', 0);
        $this->requested('POST', '/notifications/read-all', [], $otherToken)->assertOk();

        $this->requested('POST', '/terms/accept', $this->policyConsent('new-version'), $token)->assertOk();
        $this->requested('GET', '/terms/history', [], $token)->assertOk()->assertJsonCount(2);
        $this->requested('GET', '/requests/mine', [], $token)->assertOk();
        $this->requested('GET', '/admin/terms/outdated-users', [], $adminToken)->assertOk()
            ->assertJsonPath('outdated_count', 1);
    }

    public function test_legacy_individual_beneficiary_can_still_sign_in(): void
    {
        $user = $this->user('beneficiary', 'legacy@example.test');
        $user->beneficiary()->create(['beneficiary_type' => 'individual', 'family_members_count' => 4]);
        $token = $this->login($user->email, 'original-secret')->assertOk()->assertJsonPath('user.role', 'beneficiary')->json('token');
        $this->requested('GET', '/auth/me', [], $token)->assertOk()->assertJsonPath('email', $user->email);
    }

    private function registerRole(string $role): string
    {
        $registration = $this->registration($role);
        $response = $this->requested('POST', '/auth/register', $registration)->assertCreated();
        if ($role === 'beneficiary') {
            $response->assertJsonMissingPath('token');
            $this->isolateBeneficiaryDocuments();
            $this->requested('POST', '/beneficiary/registration', [
                'account_email' => $registration['email'], 'password' => $registration['password'],
                'version' => 0, 'beneficiary_type' => 'individual', 'full_name' => 'Beneficiary',
                'address' => 'Main Road', 'phone_number' => '0551234567', 'family_members_count' => 4,
                'national_id' => '1234567890',
            ] + $this->beneficiaryIdentityImages())->assertCreated();

            return $this->login($registration['email'], $registration['password'])->assertOk()->json('token');
        }
        $response->assertJsonPath('user.role', $role);
        $this->login(strtolower($registration['email']), $registration['password'])->assertOk();

        return $response->json('token');
    }

    private function registration(string $role): array
    {
        return [
            'name' => ucfirst($role), 'email' => strtoupper($role).'@registration.example.test', 'role' => $role,
            'password' => 'registration-secret', 'password_confirmation' => 'registration-secret',
        ] + $this->policyConsent();
    }
}
