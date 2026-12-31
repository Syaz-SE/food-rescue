<?php

namespace Tests;

use App\Models\User;
use App\Services\BeneficiaryRegistrationService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    private static int $phoneCounter = 1000000;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
            'session.driver' => 'array',
            'cache.default' => 'array',
            'cache.limiter' => 'array',
            'logging.default' => 'errorlog',
            'queue.default' => 'sync',
            'terms.require_reacceptance' => false,
        ]);

        $this->artisan('migrate')->assertSuccessful();
    }

    protected function user(string $role = 'beneficiary', string $email = 'person@example.test', ?string $phone = null): User
    {
        return User::create([
            'full_name' => 'Original account',
            'email' => $email,
            'password' => Hash::make('original-secret'),
            'phone' => $phone ?? ('+9677' . str_pad((string) (++self::$phoneCounter), 8, '0', STR_PAD_LEFT)),
            'role' => $role,
            'terms_version' => config('terms.current_version'),
        ])->refresh();
    }

    protected function approvedOrganization(User $donor): void
    {
        $donor->donorOrganization()->forceCreate([
            'org_name' => 'Regression bakery', 'donor_type' => 'bakery',
            'commercial_lic' => 'REG-100', 'address' => 'Main Street',
            'latitude' => 24, 'longitude' => 46,
            'contact_person' => 'Test Contact', 'national_id' => '1234567890', 'phone_number' => '123456789',
            'registration_document_path' => 'test/registration.pdf',
            'identity_front_path' => 'test/front.png', 'identity_back_path' => 'test/back.png',
            'review_status' => 'approved', 'is_active' => true,
        ]);
    }

    protected function requested(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        // The production application resolves a fresh guard for each HTTP request.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

        return $this->json($method, '/api'.$path, $data, $headers);
    }

    protected function receiptCode(int $requestId, string $stage): string
    {
        $otp = \App\Models\HandoverOtp::where('request_id', $requestId)->where('stage', $stage)
            ->whereNull('verified_at')->latest('id')->firstOrFail();

        return \Illuminate\Support\Facades\Crypt::decryptString($otp->code_encrypted);
    }

    protected function verifyDeliveryStage(int $deliveryId, string $token, string $status, array $payload = []): TestResponse
    {
        $requestId = \App\Models\Delivery::findOrFail($deliveryId)->request_id;
        if ($status === 'picked_up') {
            $donor = \App\Models\FoodRequest::findOrFail($requestId)->food->restaurant;
            $otp = $this->requested('GET', "/requests/$requestId/donor-pickup-otp", [], $donor->createToken('test')->plainTextToken)->assertOk()->json('code');

            return $this->requested('POST', "/deliveries/$deliveryId/confirm-pickup-otp", compact('otp'), $token);
        }

        $recipient = \App\Models\FoodRequest::findOrFail($requestId)->beneficiary;
        $otp = $this->requested('GET', "/requests/$requestId/handover-otp", [], $recipient->createToken('test')->plainTextToken)->assertOk()->json('code');

        return $this->requested('POST', "/deliveries/$deliveryId/confirm-delivery-otp", $payload + compact('otp'), $token);
    }

    protected function login(string $email, string $password): TestResponse
    {
        return $this->requested('POST', '/auth/login', compact('email', 'password'));
    }

    protected function policyConsent(?string $version = null): array
    {
        return [
            'terms_accepted' => true,
            'privacy_policy_accepted' => true,
            'policy_version' => $version ?? config('terms.current_version'),
        ];
    }

    protected function isolateBeneficiaryDocuments(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'beneficiary-documents-'.bin2hex(random_bytes(12));
        mkdir($root, 0700);
        $disk = BeneficiaryRegistrationService::DISK;
        Storage::set($disk, Storage::build(array_replace(config('filesystems.disks.'.$disk), ['root' => $root])));
        $this->beforeApplicationDestroyed(fn () => (new Filesystem)->deleteDirectory($root));
    }

    protected function beneficiaryIdentityImages(): array
    {
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=');

        return [
            'identity_front' => UploadedFile::fake()->createWithContent('front.png', $image),
            'identity_back' => UploadedFile::fake()->createWithContent('back.png', $image),
        ];
    }
}
