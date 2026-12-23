<?php

namespace Tests\Feature;

use App\Models\DonorOrganization;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    public function test_administrator_can_list_search_and_filter_registered_users(): void
    {
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $donor = $this->user('restaurant', 'donor@example.test');
        $this->approvedOrganization($donor);
        $pending = $this->user('restaurant', 'pending@example.test');
        $requester = $this->user('beneficiary');
        $requester->update(['full_name' => 'Samira Saleh', 'phone' => '+967711222333']);
        $volunteer = $this->user('volunteer', 'volunteer@example.test');
        $volunteer->update(['is_deleted' => true, 'full_name' => 'Volunteer 100%']);
        $archived = $this->user('beneficiary', 'archived@example.test');
        $archived->delete();

        $list = '/admin/users/manage';
        $this->requested('GET', $list, [], $admin)->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonPath('statistics', [
                'total' => 6, 'donors' => 2, 'beneficiaries' => 2, 'volunteers' => 1, 'active' => 3, 'inactive' => 3,
            ]);

        foreach (['samira', $requester->email, '711222333'] as $search) {
            $this->requested('GET', $list.'?'.http_build_query(['search' => $search]), [], $admin)
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $requester->id);
        }
        $this->requested('GET', $list.'?search=%25', [], $admin)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $volunteer->id);
        foreach (['restaurant' => 2, 'beneficiary' => 2, 'volunteer' => 1] as $role => $count) {
            $this->requested('GET', $list.'?role='.$role, [], $admin)->assertOk()
                ->assertJsonCount($count, 'data')->assertJsonPath('data.0.user_type', $role);
        }
        foreach (['active', 'inactive'] as $status) {
            $this->requested('GET', $list.'?status='.$status, [], $admin)
                ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.account_status', $status);
        }
        $this->requested('GET', $list.'?role=restaurant&status=inactive&search=pending', [], $admin)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pending->id)
            ->assertJsonPath('statistics.total', 6);
        $this->requested('GET', $list.'?role=volunteer&status=active&search=volunteer', [], $admin)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->requested('GET', '/admin/users/'.$archived->id, [], $admin)->assertOk()
            ->assertJsonPath('account_status', 'inactive')->assertJsonPath('can_edit', false)
            ->assertJsonPath('can_change_status', false);
        $this->requested('GET', $list.'?role=invalid', [], $admin)->assertUnprocessable()->assertJsonValidationErrors('role');
    }

    public function test_administrator_can_edit_common_and_role_specific_profiles(): void
    {
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $recipient = $this->user('beneficiary');
        $volunteer = $this->user('volunteer', 'volunteer@example.test');
        $donor = $this->user('restaurant', 'donor@example.test');
        $this->approvedOrganization($donor);

        $profiles = [
            $recipient->id => [
                'org_name' => 'Neighborhood Association', 'beneficiary_type' => 'association',
                'priority_level' => 'high', 'daily_limit' => 15, 'license_number' => 'BEN-18',
                'contact_person' => 'Samira', 'phone_number' => '0112345678', 'address' => 'Main Road',
            ],
            $volunteer->id => [
                'vehicle_type' => 'Van', 'has_refrigeration' => false, 'license_number' => 'VOL-16',
                'phone_number' => '0551234567', 'availability_status' => 'available',
            ],
        ];
        foreach ($profiles as $id => $profile) {
            $url = '/admin/users/'.$id;
            $this->requested('GET', $url, [], $admin)->assertOk()->assertJsonPath('profile', null);
            $this->requested('PATCH', $url, [
                'full_name' => 'Updated '.$id, 'email' => 'UPDATED'.$id.'@example.test',
                'phone_number' => '07123456'.$id, 'profile' => $profile,
            ], $admin)->assertOk()->assertJsonPath('full_name', 'Updated '.$id)
                ->assertJsonPath('email', 'updated'.$id.'@example.test')
                ->assertJsonPath('phone_number', '07123456'.$id)
                ->assertJsonMissingPath('password')->assertJsonMissingPath('password_hash')
                ->assertJsonMissingPath('remember_token')->assertJsonStructure(['created_at', 'updated_at']);
            $result = $this->requested('GET', $url, [], $admin)->assertOk();
            foreach ($profile as $field => $value) {
                $result->assertJsonPath('profile.'.$field, $value);
            }
            $result->assertJsonMissingPath('profile.user_id');
            $this->assertDatabaseHas('users', ['id' => $id, 'email' => 'updated'.$id.'@example.test']);
        }
        $this->assertDatabaseHas('beneficiaries', ['user_id' => $recipient->id, 'daily_limit' => 15]);
        $this->assertDatabaseHas('volunteers', ['user_id' => $volunteer->id, 'vehicle_type' => 'Van']);

        $url = '/admin/users/'.$donor->id;
        $this->requested('GET', $url, [], $admin)->assertOk()
            ->assertJsonPath('profile.org_name', 'Regression bakery')->assertJsonPath('profile.address', 'Main Street')
            ->assertJsonPath('registration.review_status', 'approved')
            ->assertJsonMissingPath('profile.registration_document_path');
        $this->requested('PATCH', $url, ['profile' => ['pickup_notes' => 'Call on arrival']], $admin)->assertOk()
            ->assertJsonPath('profile.pickup_notes', 'Call on arrival')->assertJsonPath('account_status', 'active')
            ->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.version', 2);
        $this->assertDatabaseHas('donor_organization_revisions', ['workflow_version' => 1]);
        $this->requested('PATCH', $url, ['role' => 'admin'], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->requested('PATCH', $url, ['profile' => ['is_active' => true, 'donor_id' => 5]], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('profile');
        $this->requested('PATCH', '/admin/users/'.$volunteer->id, ['profile' => ['rating_avg' => 5]], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('profile');
        $this->requested('PATCH', '/admin/users/'.$recipient->id, ['profile' => ['daily_limit' => -1]], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('profile.daily_limit');
        $this->requested('PATCH', '/admin/users/'.$recipient->id, ['email' => $donor->email], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_deactivation_revokes_tokens_and_blocks_authenticated_account_operations(): void
    {
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        foreach (['beneficiary', 'volunteer'] as $role) {
            $user = $this->user($role, $role.'@example.test');
            $token = $this->login($user->email, 'original-secret')->assertOk()->json('token');
            $url = '/admin/users/'.$user->id.'/activation';
            $this->requested('PATCH', $url, ['active' => false], $admin)->assertOk()->assertJsonPath('account_status', 'inactive');
            $this->assertDatabaseHas('users', ['id' => $user->id, 'is_deleted' => true, 'deleted_at' => null]);
            $this->login($user->email, 'original-secret')->assertForbidden()->assertJsonMissingPath('token');
            $this->requested('GET', '/notifications', [], $token)->assertUnauthorized();
            $this->actingAs($user->fresh(), 'web')->getJson('/api/terms/history')->assertForbidden()
                ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
            $this->requested('PATCH', $url, ['active' => true], $admin)->assertOk()->assertJsonPath('account_status', 'active');
            $this->requested('GET', '/auth/me', [], $token)->assertUnauthorized();
            $this->login($user->email, 'original-secret')->assertOk()->assertJsonPath('user.role', $role);
        }
    }

    public function test_only_administrators_can_manage_users_and_donors_require_approval(): void
    {
        $adminResponse = $this->login('admin@example.test', 'initial-admin-secret')->assertOk();
        $admin = $adminResponse->json('token');
        $user = $this->user();
        $token = $this->login($user->email, 'original-secret')->assertOk()->json('token');
        foreach ([
            ['GET', '/admin/users/manage', []],
            ['GET', '/admin/users/'.$user->id, []],
            ['PATCH', '/admin/users/'.$user->id, ['full_name' => 'Untrusted change']],
            ['PATCH', '/admin/users/'.$user->id.'/activation', ['active' => false]],
        ] as [$method, $path, $data]) {
            $this->requested($method, $path, $data)->assertUnauthorized();
            $this->requested($method, $path, $data, $token)->assertForbidden();
        }
        $this->requested('PATCH', '/admin/users/'.$adminResponse->json('user.id').'/activation', ['active' => false], $admin)
            ->assertForbidden();

        $donor = $this->user('restaurant', 'donor@example.test');
        $this->approvedOrganization($donor);
        $profile = $donor->donorOrganization()->firstOrFail();
        $url = '/admin/donors/'.$donor->id.'/activation';
        foreach ([DonorOrganization::PENDING, DonorOrganization::REJECTED] as $status) {
            $profile->forceFill(['review_status' => $status, 'is_active' => false])->save();
            $this->requested('GET', '/admin/users/'.$donor->id, [], $admin)->assertOk()
                ->assertJsonPath('account_status', 'inactive')->assertJsonPath('can_change_status', false);
            $this->requested('PATCH', '/admin/users/'.$donor->id.'/activation', ['active' => true], $admin)->assertConflict();
            $this->requested('PATCH', $url, ['active' => true, 'version' => 1], $admin)->assertConflict();
        }
        $profile->forceFill(['review_status' => DonorOrganization::APPROVED, 'is_active' => true])->save();
        $donorToken = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $this->requested('PATCH', $url, ['active' => false, 'version' => 1, 'reason' => 'Suspended for review'], $admin)
            ->assertOk()->assertJsonPath('registration.review_status', 'approved');
        $this->requested('GET', '/auth/me', [], $donorToken)->assertUnauthorized();
        $this->requested('PATCH', $url, ['active' => true, 'version' => 2], $admin)->assertOk()
            ->assertJsonPath('registration.review_status', 'approved');
        $this->login($donor->email, 'original-secret')->assertOk();
    }
}
