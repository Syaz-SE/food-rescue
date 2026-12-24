<?php

namespace Tests\Feature;

use App\Models\DonorOrganization;
use App\Models\User;
use App\Services\DonorOrganizationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DonorOrganizationTest extends TestCase
{
    private const ENDPOINT = '/donor/organization';
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=';
    private const JPEG = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgMCAgMDAwMEAwMEBQgFBQQEBQoHBwYIDAoMDAsKCwsNDhIQDQ4RDgsLEBYQERMUFRUVDA8XGBYUGBIUFRT/2wBDAQMEBAUEBQkFBQkUDQsNFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBT/wAARCAACAAIDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwD8rZ55LmaSaaRpZZGLvI7EszE5JJPUmiiis6fwL0OvF/7xU/xP8z//2Q==';

    private string $storageRoot;
    private array $temporaryUploads = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->storageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'donor-documents-'.bin2hex(random_bytes(12));
        mkdir($this->storageRoot, 0700);
        $config = config('filesystems.disks.'.DonorOrganizationService::DISK);
        Storage::set(DonorOrganizationService::DISK, Storage::build(array_replace($config, [
            'root' => $this->storageRoot,
        ])));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryUploads as $path) {
            if (is_string($path) && file_exists($path)) {
                @unlink($path);
            }
        }
        if (isset($this->storageRoot)) {
            (new Filesystem)->deleteDirectory($this->storageRoot);
        }
        parent::tearDown();
    }

    public function test_donor_can_save_retrieve_and_download_private_organization_information(): void
    {
        $donor = $this->user('restaurant');
        $this->requested('POST', '/donor/registration/access', $this->credentials($donor))->assertOk()->assertJsonPath('organization', null)
            ->assertJsonPath('registration.review_status', 'incomplete');

        $details = array_replace($this->details(), [
            'national_id' => '٠١٢٣٤٥٦٧٨٩',
            'responsible_phone' => '+٩٦٦ (٥٥) ١٢٣-٤٥٦٧',
        ]);
        $response = $this->apply($donor, $details + $this->documents())->assertOk()
            ->assertJsonPath('registration.review_status', 'pending')
            ->assertJsonPath('registration.is_active', false)
            ->assertJsonPath('organization.organization_name', 'Community bakery')
            ->assertJsonPath('organization.responsible_name', 'أحمد سالم')
            ->assertJsonPath('organization.responsible_phone', '+966551234567')
            ->assertJsonPath('organization.responsible_email', null)
            ->assertJsonPath('organization.national_id', '0123456789')
            ->assertJsonPath('organization.documents', [
                'registration_document' => true, 'identity_front' => true, 'identity_back' => true,
            ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertJsonMissingPath('organization.registration_document_path');
        $response->assertJsonMissingPath('organization.identity_front_path');
        $response->assertJsonMissingPath('organization.user_id');

        $row = $donor->donorOrganization()->firstOrFail();
        $this->assertSame($donor->id, $row->user_id);
        $this->assertSame('0123456789', $row->national_id);
        $this->assertNotSame('0123456789', DB::table('donor_organizations')->value('national_id'));
        $disk = Storage::disk(DonorOrganizationService::DISK);
        $this->assertMatchesRegularExpression('~^'.$donor->id.'/[a-f0-9-]+\.pdf$~', $row->registration_document_path);
        $this->assertCount(3, $disk->allFiles());
        $this->assertSame(self::PDF, $disk->get($row->registration_document_path));
        $this->assertSame(base64_decode(self::PNG), $disk->get($row->identity_front_path));
        $this->assertSame(base64_decode(self::JPEG), $disk->get($row->identity_back_path));

        $this->login($donor->email, 'original-secret')->assertForbidden()->assertJsonMissingPath('token');
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('PATCH', '/admin/donors/'.$donor->id.'/review', [
            'version' => $row->workflow_version, 'decision' => 'approve',
        ], $admin)->assertOk();
        $token = $this->login($donor->email, 'original-secret')->assertOk()->json('token');
        $this->requested('GET', self::ENDPOINT, [], $token)->assertOk()
            ->assertJsonPath('organization', array_replace($response->json('organization'), ['is_verified' => true]));
        $this->requested('GET', '/auth/me', [], $token)->assertOk()
            ->assertJsonPath('name', $donor->full_name)->assertJsonPath('email', $donor->email)
            ->assertJsonMissingPath('national_id')->assertJsonMissingPath('organization');
        $this->login($donor->email, 'original-secret')->assertOk()->assertJsonMissingPath('user.organization');

        $files = [
            'registration_document' => ['pdf', 'application/pdf', self::PDF],
            'identity_front' => ['png', 'image/png', base64_decode(self::PNG)],
            'identity_back' => ['jpg', 'image/jpeg', base64_decode(self::JPEG)],
        ];
        foreach ($files as $document => [$extension, $mime, $contents]) {
            $download = $this->requested('GET', self::ENDPOINT.'/documents/'.$document, [], $token)
                ->assertOk()->assertDownload($document.'.'.$extension)
                ->assertHeader('Content-Type', $mime)->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
            $this->assertSame($contents, $download->streamedContent());
        }
    }

    public function test_required_fields_and_invalid_form_data_are_rejected(): void
    {
        $donor = $this->user('restaurant');
        $this->apply($donor, [])->assertUnprocessable()->assertJsonValidationErrors(array_keys($this->details()));
        $this->apply($donor, array_replace($this->details(), [
            'business_activity' => 'invalid',
            'registration_number' => '<invalid>',
            'responsible_name' => '123',
            'national_id' => 'ID1234',
            'responsible_phone' => '+12invalid',
            'responsible_email' => 'not-an-email',
            'organization_address' => str_repeat('a', 501),
            'latitude' => '90.000001', 'longitude' => '180.000001', 'location_confirmed' => '0',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'business_activity', 'registration_number', 'responsible_name', 'national_id',
            'responsible_phone', 'responsible_email', 'organization_address',
            'latitude', 'longitude', 'location_confirmed',
        ]);

        $this->apply($donor, $this->details())->assertUnprocessable()
            ->assertJsonValidationErrors(DonorOrganizationService::DOCUMENTS);
        $this->apply($donor, $this->details() + [
            'registration_document' => $this->file('license.pdf', self::PDF),
            'identity_front' => $this->file('front.png', base64_decode(self::PNG)),
        ])->assertUnprocessable()->assertJsonValidationErrors('identity_back');
        $this->assertDatabaseCount('donor_organizations', 0);
        $this->assertSame([], Storage::disk(DonorOrganizationService::DISK)->allFiles());
    }

    public function test_disallowed_content_and_oversized_files_are_rejected_before_storage(): void
    {
        $donor = $this->user('restaurant');

        $this->apply($donor, $this->details() + [
            'registration_document' => $this->file('fake.pdf', '<html>text in disguise</html>'),
            'identity_front' => $this->file('fake.png', self::PDF),
            'identity_back' => $this->file('photo.gif', base64_decode('R0lGODlhAQABAAAAACw=')),
        ])->assertUnprocessable()->assertJsonValidationErrors(DonorOrganizationService::DOCUMENTS);
        $this->apply($donor, $this->details() + [
            'registration_document' => $this->file('large.pdf', self::PDF.str_repeat(' ', 5120 * 1024)),
            'identity_front' => $this->file('large.png', base64_decode(self::PNG).str_repeat(' ', 3072 * 1024)),
            'identity_back' => $this->file('front.jpg', base64_decode(self::JPEG)),
        ])->assertUnprocessable()->assertJsonValidationErrors(['registration_document', 'identity_front']);
        $this->assertDatabaseCount('donor_organizations', 0);
        $this->assertSame([], Storage::disk(DonorOrganizationService::DISK)->allFiles());
    }

    public function test_only_the_owning_donor_can_read_or_change_an_organization(): void
    {
        $donor = $this->user('restaurant');
        $this->apply($donor, $this->details() + $this->documents())->assertOk();

        $other = $this->user('restaurant', 'other@example.test');
        $otherToken = $other->createToken('test')->plainTextToken;
        $this->requested('POST', '/donor/registration/access', $this->credentials($other) + ['user_id' => $donor->id])
            ->assertOk()->assertJsonPath('organization', null);
        $this->approvedOrganization($other);
        $this->requested('GET', self::ENDPOINT.'?user_id='.$donor->id, [], $otherToken)->assertOk()
            ->assertJsonPath('organization.organization_name', 'Regression bakery');
        foreach (DonorOrganizationService::DOCUMENTS as $document) {
            $this->requested('GET', self::ENDPOINT.'/documents/'.$document.'?user_id='.$donor->id, [], $otherToken)->assertNotFound();
            $this->requested('GET', self::ENDPOINT.'/documents/'.$donor->id.'/'.$document, [], $otherToken)->assertNotFound();
        }
        $this->submit($otherToken, $this->details() + ['user_id' => $donor->id])
            ->assertUnprocessable()->assertJsonValidationErrors('organization');
        $this->assertDatabaseCount('donor_organizations', 2);
        $this->assertSame('Regression bakery', $other->donorOrganization()->value('org_name'));
        $this->assertSame('Community bakery', $donor->donorOrganization()->value('org_name'));

        foreach (['beneficiary', 'volunteer', 'admin'] as $role) {
            $roleToken = $this->user($role, $role.'@example.test')->createToken('test')->plainTextToken;
            $this->requested('GET', self::ENDPOINT, [], $roleToken)->assertForbidden();
            $this->submit($roleToken, $this->details())->assertForbidden();
            $this->requested('GET', self::ENDPOINT.'/documents/identity_front', [], $roleToken)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get('/api'.self::ENDPOINT)->assertUnauthorized();
        $this->post('/api'.self::ENDPOINT)->assertUnauthorized();
        $this->get('/api'.self::ENDPOINT.'/documents/registration_document')->assertUnauthorized();
        $token = $donor->createToken('legacy')->plainTextToken;
        $donor->update(['is_deleted' => true]);
        $this->requested('GET', self::ENDPOINT, [], $token)->assertForbidden();
        $this->requested('GET', self::ENDPOINT.'/documents/identity_back', [], $token)->assertForbidden();
    }

    public function test_files_can_be_replaced_without_creating_duplicate_records(): void
    {
        $donor = $this->user('restaurant');
        $this->apply($donor, $this->details() + $this->documents() + [
            'latitude' => '24.7136', 'longitude' => '46.6753', 'location_confirmed' => '1',
        ])->assertOk();
        $original = $donor->donorOrganization()->firstOrFail();
        $disk = Storage::disk(DonorOrganizationService::DISK);
        $this->markRejected($donor);

        $this->apply($donor, $this->details() + [
            'responsible_email' => 'contact@example.test',
            'registration_document' => $this->file('license.jpeg', base64_decode(self::JPEG)),
            'identity_back' => $this->file('back-replacement.png', base64_decode(self::PNG)),
        ])->assertOk()->assertJsonPath('organization.responsible_email', 'contact@example.test');
        $updated = $original->fresh();
        $this->assertSame('123 Main Street', $updated->address);
        $this->assertSame('24.713600', $updated->latitude);
        $this->assertSame('46.675300', $updated->longitude);
        $disk->assertExists([$original->registration_document_path, $original->identity_back_path]);
        $this->assertSame($original->identity_front_path, $updated->identity_front_path);
        $this->assertSame(base64_decode(self::JPEG), $disk->get($updated->registration_document_path));
        $this->assertSame(base64_decode(self::PNG), $disk->get($updated->identity_back_path));

        $this->markRejected($donor);
        $this->apply($donor, array_replace($this->details(), ['organization_name' => 'Revised name'])
            + ['identity_front' => $this->file('front-replacement.jpg', base64_decode(self::JPEG))])
            ->assertOk()->assertJsonPath('organization.organization_name', 'Revised name');
        $disk->assertExists($original->identity_front_path);
        $this->assertSame(base64_decode(self::JPEG), $disk->get($original->fresh()->identity_front_path));

        $this->markRejected($donor);
        $this->apply($donor, $this->details() + [
            'registration_document' => $this->file('license.png', base64_decode(self::PNG)),
        ])->assertOk()->assertJsonPath('organization.responsible_email', 'contact@example.test');
        $disk->assertExists($updated->registration_document_path);
        $this->assertSame(base64_decode(self::PNG), $disk->get($original->fresh()->registration_document_path));
        $this->assertCount(7, $disk->allFiles());
        $this->assertDatabaseCount('donor_organizations', 1);
        $this->assertDatabaseCount('donor_organization_revisions', 3);
    }

    public function test_database_failure_during_replacement_preserves_existing_files_and_cleans_new_uploads(): void
    {
        $donor = $this->user('restaurant');
        $this->apply($donor, $this->details() + $this->documents())->assertOk();
        $original = $donor->donorOrganization()->firstOrFail();
        $this->markRejected($donor);
        $disk = Storage::disk(DonorOrganizationService::DISK);
        $paths = $disk->allFiles();

        DonorOrganization::saving(fn () => throw new RuntimeException('Simulated database save failure.'));
        $this->apply($donor, array_replace($this->details(), ['organization_name' => 'Should not persist'])
            + ['identity_front' => $this->file('replacement.png', base64_decode(self::PNG))])
            ->assertStatus(503)->assertJsonMissingPath('exception');
        $this->assertSame('Community bakery', $original->fresh()->org_name);
        $this->assertSame($original->identity_front_path, $original->fresh()->identity_front_path);
        $this->assertSame($paths, $disk->allFiles());
        $this->assertDatabaseCount('donor_organization_revisions', 0);
        $this->assertSame('rejected', $original->fresh()->review_status);
    }

    public function test_partial_storage_failure_does_not_save_an_incomplete_organization(): void
    {
        $donor = $this->user('restaurant');
        $disk = Storage::disk(DonorOrganizationService::DISK);
        $faulty = Mockery::mock($disk);
        $faulty->shouldReceive('putFileAs')->withArgs(fn ($directory, $file) =>
            $file->getClientOriginalName() === 'license.pdf'
        )->once()->andReturnUsing(fn (...$arguments) => $disk->putFileAs(...$arguments));
        $faulty->shouldReceive('putFileAs')->withArgs(fn ($directory, $file) =>
            $file->getClientOriginalName() === 'front.png'
        )->once()->andReturn(false);
        Storage::set(DonorOrganizationService::DISK, $faulty);

        $this->apply($donor, $this->details() + $this->documents())->assertStatus(503);
        $this->assertDatabaseCount('donor_organizations', 0);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_admin_review_and_activation_control_real_donor_operations(): void
    {
        $email = 'reviewed-donor@example.test';
        $password = 'registration-secret';
        $signedUp = $this->requested('POST', '/auth/register', [
            'name' => 'Account name', 'email' => $email, 'phone' => '+967790001122', 'role' => 'restaurant',
            'password' => $password, 'password_confirmation' => $password,
        ] + $this->policyConsent())->assertCreated();
        $signedUp->assertJsonMissingPath('token')->assertJsonMissingPath('user')->assertJsonPath('registration.review_status', 'incomplete');
        $donor = User::where('email', $email)->firstOrFail();
        $id = $donor->id;
        $this->login($email, $password)->assertForbidden()->assertJsonPath('registration.can_submit', true)->assertJsonMissingPath('token');
        $this->assertGuest('web');
        $this->assertSame(0, $donor->tokens()->count());
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $url = '/admin/donors/'.$id;
        $status = self::ENDPOINT.'/status';
        $food = [
            'title' => 'Fresh bread', 'description' => 'Bakery donation', 'quantity' => '7 loaves',
            'location' => 'Main St', 'expiry_datetime' => now()->addHours(12)->toIso8601String(),
        ];

        $this->requested('GET', $status)->assertUnauthorized();
        $this->requested('POST', '/food', $food)->assertUnauthorized();
        $this->requested('GET', '/admin/donors?review_status=incomplete', [], $admin)->assertOk()->assertJsonPath('data.0.id', $id);
        $first = $this->apply($donor, $this->details() + $this->documents() + ['version' => 0], $password)->assertOk();
        $version = $first->json('registration.version');
        $this->login($email, $password)->assertForbidden()->assertJsonMissingPath('token')
            ->assertJsonPath('registration.review_status', 'pending')->assertJsonPath('registration.is_active', false)
            ->assertJsonPath('registration.can_submit', false);
        $this->assertSame(0, $donor->tokens()->count());
        $this->apply($donor, $this->details(), $password)->assertConflict();
        $this->apply($donor, $this->details() + ['review_status' => 'approved', 'is_active' => true], $password)->assertUnprocessable();
        // Simulate a token issued before the approval-before-login policy.
        $token = $donor->createToken('legacy')->plainTextToken;

        foreach ([['GET', '/auth/me'], ['PATCH', '/auth/me'], ['PUT', '/auth/password'], ['GET', '/notifications'],
            ['GET', '/terms/history'], ['GET', $status], ['GET', self::ENDPOINT.'/documents/identity_back'], ['GET', '/food/mine'], ['POST', '/food'], ['PUT', '/food/1'], ['DELETE', '/food/1'],
            ['GET', '/stats/restaurant'], ['GET', '/requests/restaurant'], ['PATCH', '/requests/1/accept'],
            ['PATCH', '/requests/1/reject']] as [$method, $path]) {
            $this->requested($method, $path, [], $token)->assertForbidden()->assertJsonPath('code', 'DONOR_INACTIVE');
        }
        $this->requested('GET', $url, [], $token)->assertForbidden();
        $this->requested('GET', $url.'/documents/identity_front', [], $token)->assertForbidden();
        $this->requested('PATCH', $url.'/review', ['decision' => 'approve', 'version' => $version], $token)->assertForbidden();
        $this->requested('PATCH', $url.'/activation', ['active' => true, 'version' => $version], $token)->assertForbidden();
        $this->requested('GET', $url.'/documents/identity_back')->assertUnauthorized();
        $this->requested('GET', '/admin/donors?review_status=pending&account_status=inactive', [], $admin)->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.responsible_name', 'أحمد سالم')
            ->assertJsonMissingPath('data.0.national_id')->assertJsonMissingPath('data.0.organization');
        $this->requested('GET', $url, [], $admin)->assertOk()
            ->assertJsonPath('organization.address', '123 Main Street')
            ->assertJsonPath('organization.latitude', null)->assertJsonPath('organization.longitude', null)
            ->assertJsonPath('organization.national_id', '0123456789')->assertJsonPath('donation_count', 0)
            ->assertJsonPath('created_at', $donor->created_at->toIso8601String())
            ->assertJsonPath('information_updated_at', $first->json('registration.submitted_at'))
            ->assertJsonMissingPath('organization.identity_front_path');
        foreach (['registration_document' => self::PDF, 'identity_front' => base64_decode(self::PNG),
            'identity_back' => base64_decode(self::JPEG)] as $document => $contents) {
            $download = $this->requested('GET', $url.'/documents/'.$document.'?version='.$version, [], $admin)->assertOk();
            $this->assertSame($contents, $download->streamedContent());
        }

        $this->requested('PATCH', $url.'/activation', ['active' => true, 'version' => $version], $admin)->assertConflict();
        $this->requested('PATCH', $url.'/review', ['decision' => 'reject', 'version' => $version], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $reject = $this->requested('PATCH', $url.'/review', [
            'decision' => 'reject', 'version' => $version, 'reason' => 'Replace the front image.',
        ], $admin)->assertOk()->assertJsonPath('registration.review_status', 'rejected');
        $this->login($email, 'wrong-password')->assertUnauthorized()->assertJsonMissingPath('registration');
        $this->login($email, $password)->assertForbidden()->assertJsonPath('registration.reason', 'Replace the front image.')
            ->assertJsonPath('registration.can_submit', true)->assertJsonMissingPath('token');
        $this->requested('POST', '/food', $food, $token)->assertUnauthorized();

        $this->travel(1)->minutes();
        $resubmission = $this->apply($donor, $this->details() + [
            'version' => $reject->json('registration.version'),
            'identity_front' => $this->file('revised-front.jpg', base64_decode(self::JPEG)),
        ], $password)->assertOk()->assertJsonPath('registration.review_status', 'pending')->assertJsonPath('registration.is_active', false);
        $this->login($email, $password)->assertForbidden()->assertJsonPath('registration.review_status', 'pending');
        $snapshot = json_decode(Crypt::decryptString(DB::table('donor_organization_revisions')->value('snapshot')), true);
        $this->assertSame('Replace the front image.', $snapshot['status_reason']);
        $this->assertSame(base64_decode(self::PNG), Storage::disk(DonorOrganizationService::DISK)->get($snapshot['identity_front_path']));
        $this->assertNotSame($first->json('registration.submitted_at'), $resubmission->json('registration.submitted_at'));
        $this->requested('GET', $url.'/documents/identity_front?version='.$version, [], $admin)->assertConflict();
        $this->requested('PATCH', $url.'/review', ['decision' => 'approve', 'version' => $version], $admin)->assertConflict();
        $approval = $this->requested('PATCH', $url.'/review', [
            'decision' => 'approve', 'version' => $resubmission->json('registration.version'),
        ], $admin)->assertOk()->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.is_active', true);
        $this->requested('GET', $status, [], $token)->assertUnauthorized();
        $token = $this->login($email, $password)->assertOk()->json('token');
        $this->apply($donor, $this->details(), $password)->assertForbidden();
        $this->requested('GET', $status, [], $token)->assertOk()->assertJsonPath('review_status', 'approved');
        $foodId = $this->requested('POST', '/food', $food, $token)->assertCreated()->json('id');
        $this->requested('GET', $url, [], $admin)->assertOk()->assertJsonPath('donation_count', 1)
            ->assertJsonPath('donations.0.id', $foodId)->assertJsonPath('donations.0.quantity', '7 loaves')
            ->assertJsonPath('donations.0.status', 'available');

        $version = $approval->json('registration.version');
        $this->requested('PATCH', $url.'/activation', ['active' => false, 'version' => $version], $admin)
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $pause = $this->requested('PATCH', $url.'/activation', [
            'active' => false, 'version' => $version, 'reason' => 'Temporary suspension.',
        ], $admin)->assertOk()->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.is_active', false);
        $this->requested('GET', $status, [], $token)->assertUnauthorized();
        $this->requested('POST', '/food', $food, $token)->assertUnauthorized();
        $this->requested('DELETE', '/food/'.$foodId, [], $token)->assertUnauthorized();
        $this->login($email, $password)->assertForbidden()->assertJsonPath('registration.reason', 'Temporary suspension.')
            ->assertJsonMissingPath('token');
        $this->apply($donor, $this->details(), $password)->assertForbidden();
        $this->assertDatabaseHas('foods', ['id' => $foodId, 'user_id' => $id]);

        $this->requested('PATCH', $url.'/activation', ['active' => true, 'version' => $pause->json('registration.version')], $admin)
            ->assertOk()->assertJsonPath('registration.review_status', 'approved')->assertJsonPath('registration.is_active', true);
        $this->requested('GET', '/admin/donors?review_status=approved&account_status=active', [], $admin)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->requested('GET', '/auth/me', [], $token)->assertUnauthorized();
        $token = $this->login($email, $password)->assertOk()->json('token');
        $this->requested('PUT', '/food/'.$foodId, array_replace($food, ['quantity' => '8 loaves']), $token)->assertOk();
        $notifications = $this->requested('GET', '/notifications', [], $token)->assertOk()->json('notifications');
        $this->assertEqualsCanonicalizing(['donor_approved', 'donor_rejected', 'donor_deactivated', 'donor_reactivated'], array_column($notifications, 'type'));
        $this->submit($token, $this->details())->assertOk()->assertJsonPath('registration.is_active', true);
        $this->submit($token, array_replace($this->details(), ['organization_name' => 'Changed bakery']))->assertOk()
            ->assertJsonPath('registration.review_status', 'pending')->assertJsonPath('registration.is_active', false);
        $this->requested('GET', '/food/mine', [], $token)->assertUnauthorized();
        $this->assertDatabaseHas('foods', ['id' => $foodId, 'quantity' => '8 loaves']);
    }

    public function test_registration_credentials_are_limited_to_the_owners_application(): void
    {
        $donor = $this->user('restaurant');
        $other = $this->user('restaurant', 'other@example.test');
        $beneficiary = $this->user('beneficiary', 'beneficiary@example.test');
        $this->apply($donor, $this->details() + $this->documents())->assertOk();
        $this->markRejected($donor);
        $access = '/donor/registration/access';
        foreach ([$this->credentials($donor, 'wrong-password'), $this->credentials($beneficiary)] as $credentials) {
            $this->requested('POST', $access, $credentials)->assertUnauthorized()->assertJsonMissingPath('organization');
            $this->requested('POST', '/donor/registration', $credentials)->assertUnauthorized();
        }
        $this->requested('POST', $access, $this->credentials($donor))->assertOk()
            ->assertJsonPath('organization.organization_name', 'Community bakery')
            ->assertJsonPath('registration.review_status', 'rejected')->assertJsonMissingPath('token');
        $this->apply($other, $this->details() + ['user_id' => $donor->id])->assertUnprocessable();
        $this->requested('POST', $access, $this->credentials($other))->assertOk()->assertJsonPath('organization', null);
        $this->assertDatabaseCount('donor_organizations', 1);
        $this->assertSame(0, $donor->tokens()->count());
        $this->assertGuest('web');

        // A pre-existing stateful session is subject to the same status check as a bearer token.
        $this->actingAs($donor, 'web')->getJson('/api/auth/me')->assertForbidden()->assertJsonPath('code', 'DONOR_INACTIVE');
    }

    public function test_applicant_credential_checks_are_rate_limited(): void
    {
        $donor = $this->user('restaurant');
        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $this->requested('POST', '/donor/registration/access', $this->credentials($donor, 'incorrect'))->assertUnauthorized();
        }
        $this->requested('POST', '/donor/registration/access', $this->credentials($donor))->assertTooManyRequests();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_completion_accepts_updated_donor_fields_and_keeps_contact_email_separate(): void
    {
        $donor = $this->user('restaurant');
        $fields = [
            'account_email' => $donor->email,
            'password' => 'original-secret',
            'org_name' => 'Neighborhood grocery',
            'donor_type' => 'food_store',
            'commercial_lic' => 'LIC-3421',
            'address' => 'صنعاء، شارع حدة، بجوار مركز المدينة',
            'pickup_notes' => 'Use the loading dock on Main Street.',
            'contact_person' => 'Test Contact',
            'phone_number' => '+966551234567',
            'email' => 'contact@example.test',
            'national_id' => '1234567890',
        ];
        $this->requested('POST', '/donor/registration', $fields)->assertUnprocessable()
            ->assertJsonValidationErrors(DonorOrganizationService::DOCUMENTS);
        $this->requested('POST', '/donor/registration', array_replace($fields, ['pickup_notes' => str_repeat('x', 1001)]))
            ->assertUnprocessable()->assertJsonValidationErrors('pickup_notes');
        $created = $this->post('/api/donor/registration', $fields + $this->documents(), ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('registration.review_status', 'pending')
            ->assertJsonPath('organization.org_name', $fields['org_name'])
            ->assertJsonPath('organization.email', $fields['email'])
            ->assertJsonPath('organization.is_verified', false)
            ->assertJsonMissingPath('token');
        $this->assertDatabaseHas('donor_organizations', [
            'donor_id' => $created->json('organization.donor_id'), 'user_id' => $donor->id,
            'org_name' => $fields['org_name'], 'phone_number' => $fields['phone_number'],
            'pickup_notes' => $fields['pickup_notes'], 'email' => $fields['email'],
            'address' => $fields['address'], 'latitude' => null, 'longitude' => null,
        ]);
        $this->assertSame($fields['account_email'], $donor->fresh()->email);
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('GET', '/admin/donors/'.$donor->id, [], $admin)->assertOk()
            ->assertJsonPath('organization.pickup_notes', $fields['pickup_notes'])
            ->assertJsonPath('organization.address', $fields['address']);
        $this->login($donor->email, 'original-secret')->assertForbidden()->assertJsonMissingPath('token');
        $this->assertSame(0, $donor->tokens()->count());
    }

    private function credentials(User $donor, string $password = 'original-secret'): array
    {
        return ['email' => $donor->email, 'password' => $password];
    }

    private function apply(User $donor, array $fields, string $password = 'original-secret'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->post('/api/donor/registration', $this->credentials($donor, $password) + $fields, ['Accept' => 'application/json']);
    }

    private function submit(string $token, array $fields): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this->post('/api'.self::ENDPOINT, $fields, [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ]);
    }

    private function markRejected(User $donor): void
    {
        $admin = $this->login('admin@example.test', 'initial-admin-secret')->assertOk()->json('token');
        $this->requested('PATCH', '/admin/donors/'.$donor->id.'/review', [
            'decision' => 'reject', 'version' => $donor->donorOrganization()->firstOrFail()->workflow_version,
            'reason' => 'The document needs to be replaced.',
        ], $admin)->assertOk();
    }

    private function details(): array
    {
        return [
            'organization_name' => 'Community bakery',
            'business_activity' => 'bakery',
            'registration_number' => 'REG-00451',
            'organization_address' => '123 Main Street',
            'responsible_name' => 'أحمد سالم',
            'national_id' => '0123456789',
            'responsible_phone' => '+966551234567',
        ];
    }

    private function documents(): array
    {
        return [
            'registration_document' => $this->file('license.pdf', self::PDF),
            'identity_front' => $this->file('front.png', base64_decode(self::PNG)),
            'identity_back' => $this->file('back.jpeg', base64_decode(self::JPEG)),
        ];
    }

    private function file(string $name, string $contents): UploadedFile
    {
        // Sniff the actual file bytes via finfo so disguised MIME types are still caught on Windows and Linux.
        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';

        return UploadedFile::fake()->createWithContent($name, $contents)->mimeType($mime);
    }
}
