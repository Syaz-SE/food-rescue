<?php

namespace Tests\Feature;

use App\Models\TermsVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PolicyAcceptanceTest extends TestCase
{
    public function test_registration_requires_explicit_acceptance_of_both_current_documents(): void
    {
        $current = $this->requested('GET', '/terms/current')->assertOk()
            ->assertJsonStructure(['version', 'documents' => [
                'terms' => [['title', 'clauses']], 'privacy' => [['title', 'clauses']],
            ]])->json('version');
        $this->travelTo(Carbon::parse('2026-01-12 09:21:37 UTC'));
        $payload = $this->registration('beneficiary', 'alice@example.test');
        $this->requested('POST', '/auth/register', $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['terms_accepted', 'privacy_policy_accepted', 'policy_version']);
        $this->requested('POST', '/auth/register', $payload + array_replace($this->policyConsent($current), [
            'privacy_policy_accepted' => false,
        ]))->assertUnprocessable()->assertJsonValidationErrors('privacy_policy_accepted');
        $this->requested('POST', '/auth/register', $payload + $this->policyConsent('stale-version'))
            ->assertUnprocessable()->assertJsonValidationErrors('policy_version');
        $this->requested('POST', '/auth/register', $payload + $this->policyConsent($current) + [
            'accepted_at' => '2000-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('accepted_at');
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('terms_acceptances', 0);

        foreach (['beneficiary', 'volunteer', 'restaurant'] as $role) {
            $email = $role.'@example.test';
            $response = $this->requested('POST', '/auth/register', $this->registration($role, $email) + $this->policyConsent($current))
                ->assertCreated();
            $user = User::where('email', $email)->firstOrFail();
            $this->assertDatabaseHas('terms_acceptances', [
                'user_id' => $user->id, 'terms_version' => $current, 'terms_accepted' => true,
                'privacy_policy_accepted' => true, 'accepted_at' => '2026-01-12 09:21:37',
            ]);
            if (in_array($role, ['restaurant', 'beneficiary'], true)) {
                $response->assertJsonMissingPath('token')->assertJsonPath('registration.review_status', 'incomplete');
            } else {
                $response->assertJsonPath('user.terms_version', $current)->assertJsonPath('user.has_outdated_terms', false);
            }
        }
        $this->assertDatabaseCount('terms_acceptances', 3);
    }

    public function test_an_explicit_acceptance_cannot_be_fabricated_or_repeated_for_the_same_version(): void
    {
        $user = $this->user();
        $token = $this->login($user->email, 'original-secret')->assertOk()->json('token');
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $details = '/admin/users/'.$user->id;
        $this->requested('GET', $details, [], $admin)->assertOk()->assertJsonPath('policy_acceptance', null);
        $this->requested('GET', $details, [], $token)->assertForbidden();
        $this->requested('PATCH', $details, ['policy_acceptance' => ['accepted_at' => '2001-01-01']], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('user');
        $this->requested('POST', '/terms/accept', ['accepted' => true], $token)->assertUnprocessable()
            ->assertJsonValidationErrors(['terms_accepted', 'privacy_policy_accepted', 'policy_version']);
        $this->requested('POST', '/terms/accept', $this->policyConsent() + ['user_id' => 999, 'accepted_at' => '2001-01-01'], $token)
            ->assertUnprocessable()->assertJsonValidationErrors(['user_id', 'accepted_at']);
        $this->assertDatabaseCount('terms_acceptances', 0);

        $this->travelTo(Carbon::parse('2026-02-05 15:34:09 UTC'));
        $first = $this->requested('POST', '/terms/accept', $this->policyConsent(), $token)->assertOk()
            ->assertJsonPath('acceptance.terms_accepted', true)
            ->assertJsonPath('acceptance.privacy_policy_accepted', true)
            ->assertJsonPath('acceptance.accepted_at', '2026-02-05T15:34:09+00:00')->json('acceptance');
        $this->travel(1)->hours();
        $this->requested('POST', '/terms/accept', $this->policyConsent(), $token)->assertOk()->assertJsonPath('acceptance', $first);
        $this->requested('GET', '/terms/history', [], $token)->assertOk()->assertJsonCount(1)->assertJsonPath('0', $first);
        $this->requested('GET', $details, [], $admin)->assertOk()->assertJsonPath('policy_acceptance', $first);
        $this->assertSame('2026-02-05 15:34:09', $user->fresh()->terms_accepted_at->format('Y-m-d H:i:s'));
    }

    public function test_new_policy_documents_require_acceptance_and_preserve_existing_history(): void
    {
        $this->travelTo(Carbon::parse('2026-03-13 12:00:00 UTC'));
        $user = $this->user();
        $original = config('terms.current_version');
        $user->termsAcceptances()->create(['terms_version' => $original, 'accepted_at' => now()->subYear()]);
        $token = $this->login($user->email, 'original-secret')->assertOk()->json('token');
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $details = '/admin/users/'.$user->id;
        $this->requested('GET', $details, [], $admin)->assertOk()->assertJsonPath('policy_acceptance.privacy_policy_accepted', null)
            ->assertJsonPath('policy_acceptance.terms_accepted', null);
        $this->requested('GET', '/requests/mine', [], $token)->assertOk();
        $first = $this->requested('POST', '/terms/accept', $this->policyConsent(), $token)->assertOk()->json('acceptance');

        $missing = $this->user('volunteer', 'missing@example.test');
        $missingToken = $this->login($missing->email, 'original-secret')->assertOk()->json('token');
        $documents = $this->requested('GET', '/terms/current')->assertOk()->json('documents');
        $documents['privacy'][0]['clauses'][] = 'Updated privacy provision for the test.';
        $payload = ['version' => '2026-privacy-update', 'documents' => $documents, 'requires_acceptance' => false];
        $this->requested('POST', '/admin/terms/publish', $payload, $token)->assertForbidden();
        $this->requested('POST', '/admin/terms/publish', array_replace($payload, ['documents' => ['terms' => $documents['terms']]]), $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('documents.privacy');
        $this->requested('POST', '/admin/terms/publish', $payload, $admin)->assertCreated()
            ->assertJsonPath('version.requires_acceptance', true);
        $this->requested('GET', '/terms/current')->assertOk()->assertJsonPath('version', $payload['version'])
            ->assertJsonPath('documents', $documents);
        $this->requested('POST', '/admin/terms/publish', $payload, $admin)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(1, TermsVersion::where('version', $payload['version'])->count());
        $this->requested('GET', '/requests/mine', [], $token)->assertForbidden()->assertJsonPath('code', 'TERMS_ACCEPTANCE_REQUIRED');
        $this->requested('GET', '/deliveries/mine', [], $missingToken)->assertForbidden()->assertJsonPath('code', 'TERMS_ACCEPTANCE_REQUIRED');
        $this->requested('GET', '/admin/terms/outdated-users', [], $admin)->assertOk()->assertJsonPath('outdated_count', 2);
        $this->requested('POST', '/terms/accept', $this->policyConsent($original), $token)
            ->assertUnprocessable()->assertJsonValidationErrors('policy_version');

        $this->travel(1)->hours();
        $current = $this->requested('POST', '/terms/accept', $this->policyConsent($payload['version']), $token)
            ->assertOk()->assertJsonPath('user.needs_terms_acceptance', false)
            ->assertJsonPath('acceptance.accepted_at', '2026-03-13T13:00:00+00:00')->json('acceptance');
        $this->requested('GET', '/requests/mine', [], $token)->assertOk();
        $this->requested('GET', '/terms/history', [], $token)->assertOk()->assertJsonCount(3)
            ->assertJsonPath('0', $current)->assertJsonPath('1', $first)
            ->assertJsonPath('2.privacy_policy_accepted', null);
    }

    public function test_seeded_accounts_do_not_receive_fabricated_acceptance(): void
    {
        $existing = $this->user('beneficiary', 'beneficiary@rescue.com');
        $this->seed();

        $this->assertDatabaseHas('users', ['id' => $existing->id, 'terms_accepted_at' => null]);
        $this->assertDatabaseCount('terms_acceptances', 0);
        $this->assertDatabaseHas('users', ['email' => 'volunteer@rescue.com', 'terms_accepted_at' => null]);
    }

    private function registration(string $role, string $email): array
    {
        return [
            'name' => 'Policy test account', 'email' => $email, 'role' => $role,
            'password' => 'policy-test-password', 'password_confirmation' => 'policy-test-password',
        ];
    }
}
