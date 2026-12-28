<?php

namespace Tests\Feature;

use App\Models\Beneficiary;
use App\Models\User;
use App\Services\BeneficiaryRegistrationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BeneficiaryRegistrationTest extends TestCase
{
    private const ENDPOINT = '/beneficiary/registration';
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateBeneficiaryDocuments();
    }

    public function test_individual_completes_registration_before_login_and_is_verified_only_by_administration(): void
    {
        $user = $this->registerBeneficiary('individual@example.test');
        $this->login($user->email, 'application-password')->assertForbidden()
            ->assertJsonMissingPath('token')->assertJsonPath('registration.review_status', Beneficiary::INCOMPLETE);
        $this->requested('POST', self::ENDPOINT.'/access', ['email' => $user->email, 'password' => 'wrong'])
            ->assertUnauthorized();
        $this->requested('POST', self::ENDPOINT.'/access', ['email' => $user->email, 'password' => 'application-password'])
            ->assertOk()->assertJsonPath('registration.can_submit', true)->assertJsonPath('profile.full_name', 'Initial name')
            ->assertJsonMissingPath('profile.national_id');
        $individual = [
            'beneficiary_type' => Beneficiary::INDIVIDUAL,
            'full_name' => 'Samira Saleh', 'family_members_count' => 4,
            'address' => 'Home on Main Road', 'phone_number' => '+٩٦٧ (٧١١) 222333', 'national_id' => '١٢٣٤٥٦٧٨٩٠',
        ];
        $this->submit($user, $individual)->assertUnprocessable()
            ->assertJsonValidationErrors(['identity_front', 'identity_back']);
        $this->submit($user, $individual + ['identity_front' => $this->beneficiaryIdentityImages()['identity_front']])
            ->assertUnprocessable()->assertJsonValidationErrors('identity_back');
        $this->submit($user, ['identity_front' => UploadedFile::fake()->createWithContent('front.png', self::PDF)]
            + $individual + $this->beneficiaryIdentityImages())->assertUnprocessable()->assertJsonValidationErrors('identity_front');
        $large = $this->beneficiaryIdentityImages()['identity_back']->size(3073);
        $this->submit($user, ['identity_back' => $large] + $individual + $this->beneficiaryIdentityImages())
            ->assertUnprocessable()->assertJsonValidationErrors('identity_back');
        $this->submit($user, $individual + ['org_name' => 'Irrelevant company'] + $this->beneficiaryIdentityImages())
            ->assertUnprocessable()->assertJsonValidationErrors('profile');

        $this->submit($user, $individual + $this->beneficiaryIdentityImages())->assertCreated()->assertJsonMissingPath('token')
            ->assertJsonPath('registration.review_status', Beneficiary::PENDING)->assertJsonPath('registration.is_active', true);
        $this->submit($user, $individual + $this->beneficiaryIdentityImages())->assertConflict();
        $profile = $user->beneficiary()->firstOrFail();
        $this->assertSame('1234567890', $profile->national_id);
        $this->assertNotSame('1234567890', $profile->getRawOriginal('national_id'));
        $this->assertSame('Samira Saleh', $user->fresh()->full_name);
        $this->assertFalse($profile->is_verified);
        $this->assertNull($profile->registration_document_path);
        $this->assertDatabaseCount('beneficiaries', 1);
        Storage::disk(BeneficiaryRegistrationService::DISK)->assertExists([$profile->identity_front_path, $profile->identity_back_path]);

        $token = $this->login($user->email, 'application-password')->assertOk()->json('token');
        $this->requested('GET', '/requests/mine', [], $token)->assertOk();
        $admin = $this->admin();
        $url = '/admin/beneficiaries/'.$user->id;
        $this->requested('GET', '/admin/beneficiaries?type=individual&status=active&review_status=pending&search=222333', [], $admin)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Samira Saleh')
            ->assertJsonMissingPath('data.0.national_id')->assertJsonMissingPath('data.0.documents');
        $this->requested('GET', $url, [], $admin)->assertOk()->assertJsonPath('profile.full_name', 'Samira Saleh')
            ->assertJsonPath('profile.phone_number', '+967711222333')->assertJsonPath('profile.address', 'Home on Main Road')
            ->assertJsonPath('profile.national_id', '1234567890')->assertJsonPath('profile.family_members_count', 4)
            ->assertJsonPath('documents.identity_front', true)->assertJsonPath('documents.identity_back', true)
            ->assertJsonMissingPath('profile.identity_front_path')->assertJsonMissingPath('documents.registration_document');
        $this->requested('GET', '/admin/users/'.$user->id, [], $admin)->assertOk()->assertJsonMissingPath('profile.national_id');
        foreach (['identity_front', 'identity_back'] as $document) {
            $this->requested('GET', $url.'/documents/'.$document)->assertUnauthorized();
            $this->requested('GET', $url.'/documents/'.$document, [], $token)->assertForbidden();
            $download = $this->requested('GET', $url.'/documents/'.$document, [], $admin)->assertOk()
                ->assertHeader('content-type', 'image/png')->assertHeader('x-content-type-options', 'nosniff');
            $this->assertNotEmpty($download->streamedContent());
        }
        $this->requested('PATCH', $url.'/review', ['decision' => 'approve', 'version' => 1], $admin)
            ->assertOk()->assertJsonPath('profile.is_verified', true)->assertJsonPath('profile.reviewed_by', User::where('role', 'admin')->value('id'));
    }

    public function test_association_requires_documents_and_approval_and_can_correct_a_rejected_application(): void
    {
        $user = $this->registerBeneficiary('association@example.test');
        $admin = $this->admin();
        $url = '/admin/beneficiaries/'.$user->id;
        $association = [
            'beneficiary_type' => Beneficiary::ASSOCIATION,
            'org_name' => 'Neighborhood Association', 'license_number' => 'LIC-034',
            'contact_person' => 'Ahmed Saleh', 'address' => 'Association Road',
            'email' => 'contact@example.test', 'phone_number' => '0551234567',
            'national_id' => '1234567890', 'people_served' => 27,
        ];
        $this->submit($user, $association + $this->beneficiaryIdentityImages())
            ->assertUnprocessable()->assertJsonValidationErrors(['registration_document', 'official_letter']);
        $this->submit($user, array_replace($association, ['license_number' => '']) + $this->beneficiaryIdentityImages() + $this->license())
            ->assertUnprocessable()->assertJsonValidationErrors('license_number');
        $first = $this->submit($user, $association + $this->beneficiaryIdentityImages() + $this->license())
            ->assertCreated()->assertJsonMissingPath('token')->assertJsonPath('registration.review_status', Beneficiary::PENDING)
            ->assertJsonPath('registration.is_active', false);
        $version = $first->json('registration.version');
        $old = $user->beneficiary()->firstOrFail();
        $this->assertNull($old->family_members_count);
        $this->assertSame(27, $old->people_served);
        $this->assertNotNull($old->submitted_at);

        $this->requested('GET', '/admin/beneficiaries?type=association&status=inactive&review_status=pending&search=Neighborhood', [], $admin)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', $association['org_name'])
            ->assertJsonMissingPath('data.0.registration.reason');
        $this->requested('GET', $url, [], $admin)->assertOk()->assertJsonPath('profile.license_number', $association['license_number'])
            ->assertJsonPath('profile.contact_person', $association['contact_person'])->assertJsonPath('profile.email', $association['email'])
            ->assertJsonPath('documents.registration_document', true)
            ->assertJsonPath('documents.official_letter', true);
        $response = $this->requested('GET', $url.'/documents/registration_document?version='.$version, [], $admin)->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertSame(self::PDF, $response->streamedContent());
        $letterResponse = $this->requested('GET', $url.'/documents/official_letter?version='.$version, [], $admin)->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertSame(self::PDF, $letterResponse->streamedContent());

        $this->login($user->email, 'application-password')->assertForbidden()->assertJsonMissingPath('token')
            ->assertJsonPath('registration.review_status', Beneficiary::PENDING);
        $previous = $user->createToken('legacy')->plainTextToken;
        $this->requested('GET', '/requests/mine', [], $previous)->assertForbidden()->assertJsonPath('code', 'BENEFICIARY_INACTIVE');
        $this->actingAs($user, 'web')->getJson('/api/auth/me')->assertForbidden()->assertJsonPath('code', 'BENEFICIARY_INACTIVE');
        $this->requested('PATCH', '/admin/users/'.$user->id.'/activation', ['active' => true], $admin)->assertConflict();
        $this->requested('PATCH', '/admin/users/'.$user->id.'/activation', ['active' => false], $admin)->assertConflict();
        $this->requested('PATCH', '/admin/users/'.$user->id, ['profile' => [
            'beneficiary_type' => 'individual', 'is_verified' => true,
        ]], $admin)->assertUnprocessable();

        $this->requested('PATCH', $url.'/review', ['decision' => 'reject', 'version' => $version], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $rejected = $this->requested('PATCH', $url.'/review', ['decision' => 'reject', 'reason' => 'Update the license', 'version' => $version], $admin)
            ->assertOk()->assertJsonPath('registration.review_status', Beneficiary::REJECTED)->assertJsonPath('registration.is_active', false);
        $this->login($user->email, 'application-password')->assertForbidden()
            ->assertJsonPath('registration.reason', 'Update the license')->assertJsonMissingPath('token');
        $access = $this->requested('POST', self::ENDPOINT.'/access', ['email' => $user->email, 'password' => 'application-password'])
            ->assertOk()->assertJsonPath('registration.can_submit', true)->assertJsonPath('documents.identity_back', true)
            ->assertJsonMissingPath('profile.national_id');
        $this->assertSame($rejected->json('registration.version'), $access->json('registration.version'));
        $this->submit($user, ['beneficiary_type' => 'individual', 'version' => $access->json('registration.version'),
            'full_name' => 'Ahmed Saleh', 'family_members_count' => 3, 'address' => 'Home', 'phone_number' => '0551234567',
            'national_id' => '1234567890'] + $this->beneficiaryIdentityImages())->assertUnprocessable();

        $corrected = $this->submit($user, array_replace($association, ['license_number' => 'LIC-035', 'version' => $access->json('registration.version')])
            + $this->license())->assertCreated()->assertJsonPath('registration.review_status', Beneficiary::PENDING);
        $this->assertDatabaseCount('beneficiaries', 1);
        $this->assertSame($old->identity_back_path, $old->fresh()->identity_back_path);
        $archived = json_decode(Crypt::decryptString(DB::table('beneficiary_registration_revisions')->value('snapshot')), true);
        $this->assertSame('Update the license', $archived['status_reason']);
        $this->assertSame($old->registration_document_path, $archived['registration_document_path']);
        Storage::disk(BeneficiaryRegistrationService::DISK)->assertExists($old->registration_document_path);

        $this->requested('PATCH', $url.'/review', ['decision' => 'approve', 'version' => $version], $admin)->assertConflict();
        $this->requested('PATCH', $url.'/review', ['decision' => 'approve', 'version' => $corrected->json('registration.version')], $admin)
            ->assertOk()->assertJsonPath('registration.review_status', Beneficiary::APPROVED)->assertJsonPath('registration.is_active', true);
        $this->requested('GET', '/requests/mine', [], $previous)->assertUnauthorized();
        $token = $this->login($user->email, 'application-password')->assertOk()->json('token');
        $this->requested('GET', '/requests/mine', [], $token)->assertOk();
        $this->requested('GET', '/notifications', [], $token)->assertOk()->assertJsonFragment(['type' => 'beneficiary_approved']);
        $activation = '/admin/users/'.$user->id.'/activation';
        $this->requested('PATCH', $activation, ['active' => false], $admin)->assertOk()->assertJsonPath('account_status', 'inactive');
        $this->requested('GET', $url, [], $admin)->assertOk()->assertJsonPath('registration.review_status', Beneficiary::APPROVED)
            ->assertJsonPath('registration.is_active', false);
        $this->requested('GET', '/requests/mine', [], $token)->assertUnauthorized();
        $this->login($user->email, 'application-password')->assertForbidden()->assertJsonMissingPath('token');
        $this->requested('PATCH', $activation, ['active' => true], $admin)->assertOk()->assertJsonPath('account_status', 'active');
        $this->login($user->email, 'application-password')->assertOk();
    }

    public function test_existing_association_cannot_bypass_review_with_legacy_verification_or_tokens(): void
    {
        $user = $this->user('beneficiary', 'legacy-association@example.test');
        $profile = $user->beneficiary()->create([
            'beneficiary_type' => 'association', 'org_name' => 'Existing Association', 'is_verified' => true,
        ]);
        $token = $user->createToken('legacy')->plainTextToken;
        $this->login($user->email, 'original-secret')->assertForbidden()->assertJsonPath('registration.review_status', Beneficiary::INCOMPLETE);
        $this->requested('GET', '/requests/mine', [], $token)->assertForbidden();
        $admin = $this->admin();
        $this->requested('GET', '/admin/beneficiaries?review_status=incomplete&search=Existing', [], $admin)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $user->id);
        $this->requested('PATCH', '/admin/users/'.$user->id.'/activation', ['active' => true], $admin)->assertConflict();
        $this->assertSame('Existing Association', $profile->fresh()->org_name);
        $this->assertNull($profile->fresh()->review_status);
    }

    private function registerBeneficiary(string $email): User
    {
        $this->requested('POST', '/auth/register', [
            'name' => 'Initial name', 'email' => $email, 'role' => 'beneficiary',
            'password' => 'application-password', 'password_confirmation' => 'application-password',
        ] + $this->policyConsent())->assertCreated()->assertJsonMissingPath('token');

        return User::where('email', $email)->firstOrFail();
    }

    private function submit(User $user, array $fields)
    {
        return $this->requested('POST', self::ENDPOINT, $fields + [
            'account_email' => $user->email, 'password' => 'application-password', 'version' => 0,
        ]);
    }

    private function license(): array
    {
        return [
            'registration_document' => UploadedFile::fake()->createWithContent('license.pdf', self::PDF),
            'official_letter' => UploadedFile::fake()->createWithContent('official-letter.pdf', self::PDF),
        ];
    }

    private function admin(): string
    {
        return $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
    }
}
