<?php

namespace Tests\Feature;

use App\Models\Food;
use App\Models\FoodCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DonorAddFoodFormTest extends TestCase
{
    private const TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=';

    private function createApprovedDonor(string $email): array
    {
        $donor = $this->user('restaurant', $email);
        $this->approvedOrganization($donor);
        $token = $this->login($donor->email, 'original-secret')->assertOk()->json('token');

        return [$donor, $token];
    }

    public function test_donor_can_create_donation_with_text_location_and_device_image_without_coords_or_storage_temp(): void
    {
        Storage::fake('public');

        [, $donorToken] = $this->createApprovedDonor('upload-donor@example.test');
        $beneficiary = $this->user('beneficiary', 'upload-ben@example.test');
        $benToken = $this->login($beneficiary->email, 'original-secret')->assertOk()->json('token');

        $bakeryCat = FoodCategory::where('meal_based', false)->firstOrFail()->category_id;
        $locationDesc = 'Al-Noor Building, Al-Zubairi Street, Hadda Neighborhood, next to Al-Fath Mosque';
        $image = UploadedFile::fake()->image('fresh-bread.jpg', 320, 240);

        $response = $this->post('/api/food', [
            'title' => 'Fresh Morning Bread Boxes',
            'description' => 'Warm sourdough and flatbread packed cleanly for families.',
            'category_id' => $bakeryCat,
            'original_quantity' => '12',
            'unit' => 'box',
            'meal_equivalent' => '10',
            'expiry_datetime' => now()->addHours(12)->toIso8601String(),
            'price' => '',
            'location' => $locationDesc,
            'image' => $image,
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ]);

        $response->assertCreated()
            ->assertJsonPath('title', 'Fresh Morning Bread Boxes')
            ->assertJsonPath('location', $locationDesc)
            ->assertJsonPath('storage_temp', null)
            ->assertJsonPath('pickup_latitude', null)
            ->assertJsonPath('pickup_longitude', null)
            ->assertJsonPath('price', 0)
            ->assertJsonPath('meal_equivalent', 10)
            ->assertJsonPath('status', 'available');

        $foodId = $response->json('id');
        $imageUrl = $response->json('image_url');
        $this->assertIsString($imageUrl);
        $this->assertMatchesRegularExpression('#^/storage/foods/[0-9a-f-]+\.jpg$#', $imageUrl);

        $relativePath = substr($imageUrl, strlen('/storage/'));
        Storage::disk('public')->assertExists($relativePath);

        // Uploaded image is served cleanly via the web route
        $this->get($imageUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Visible in donor's listings
        $this->requested('GET', '/food/mine', [], $donorToken)
            ->assertOk()
            ->assertJsonFragment([
                'id' => $foodId,
                'location' => $locationDesc,
                'image_url' => $imageUrl,
            ]);

        // Visible to beneficiaries browsing eligible donations & details
        $this->requested('GET', '/food', [], $benToken)
            ->assertOk()
            ->assertJsonFragment([
                'id' => $foodId,
                'location' => $locationDesc,
                'image_url' => $imageUrl,
            ]);

        $this->requested('GET', "/food/{$foodId}", [], $benToken)
            ->assertOk()
            ->assertJsonPath('location', $locationDesc)
            ->assertJsonPath('image_url', $imageUrl);
    }

    public function test_donor_can_create_donation_without_image_and_beneficiary_can_request_it(): void
    {
        Storage::fake('public');

        [, $donorToken] = $this->createApprovedDonor('noimg-donor@example.test');
        $beneficiary = $this->user('beneficiary', 'noimg-ben@example.test');
        $benToken = $this->login($beneficiary->email, 'original-secret')->assertOk()->json('token');
        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;

        $created = $this->post('/api/food', [
            'title' => 'Warm Lentil Soup Meals',
            'description' => 'Ready-to-serve hot meals.',
            'category_id' => $mealCat,
            'original_quantity' => '6',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(8)->toIso8601String(),
            'location' => 'Building 4, Sixty Street, near City Mall',
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ])->assertCreated()
            ->assertJsonPath('image_url', null)
            ->assertJsonPath('storage_temp', null)
            ->assertJsonPath('pickup_latitude', null)
            ->assertJsonPath('pickup_longitude', null);

        $foodId = $created->json('id');

        // Beneficiary can still browse and submit a pickup request cleanly
        $this->requested('POST', '/requests', [
            'food_id' => $foodId,
            'type' => 'pickup',
            'requested_quantity' => 2,
        ], $benToken)->assertCreated();
    }

    public function test_donor_can_replace_preserve_and_remove_uploaded_food_image_on_edit(): void
    {
        Storage::fake('public');

        [$donor, $donorToken] = $this->createApprovedDonor('editimg-donor@example.test');
        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;

        $firstImg = UploadedFile::fake()->createWithContent('first.png', base64_decode(self::TINY_PNG))->mimeType('image/png');
        $created = $this->post('/api/food', [
            'title' => 'Iftar Packs',
            'description' => 'Packed meals',
            'category_id' => $mealCat,
            'original_quantity' => '5',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Tower A, Main St',
            'image' => $firstImg,
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ])->assertCreated();

        $foodId = $created->json('id');
        $firstUrl = $created->json('image_url');
        $firstPath = substr($firstUrl, strlen('/storage/'));
        Storage::disk('public')->assertExists($firstPath);

        // Preserve existing image & legacy storage_temp/coords when editing text fields only
        Food::whereKey($foodId)->update(['storage_temp' => 4.5, 'pickup_latitude' => 15.35, 'pickup_longitude' => 44.20]);

        $this->post("/api/food/{$foodId}", [
            '_method' => 'PUT',
            'title' => 'Iftar Packs Updated',
            'description' => 'Updated description',
            'category_id' => $mealCat,
            'original_quantity' => '5',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Tower B, Main St, beside Central Pharmacy',
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ])->assertOk()
            ->assertJsonPath('title', 'Iftar Packs Updated')
            ->assertJsonPath('location', 'Tower B, Main St, beside Central Pharmacy')
            ->assertJsonPath('image_url', $firstUrl)
            ->assertJsonPath('storage_temp', '4.50')
            ->assertJsonPath('pickup_latitude', 15.35)
            ->assertJsonPath('pickup_longitude', 44.2);

        Storage::disk('public')->assertExists($firstPath);

        // Replace image with a new JPEG file
        $secondImg = UploadedFile::fake()->image('replacement.jpg', 200, 150);
        $replaced = $this->post("/api/food/{$foodId}", [
            '_method' => 'PUT',
            'title' => 'Iftar Packs Replaced Image',
            'description' => 'Updated description',
            'category_id' => $mealCat,
            'original_quantity' => '5',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Tower B, Main St, beside Central Pharmacy',
            'image' => $secondImg,
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ])->assertOk();

        $secondUrl = $replaced->json('image_url');
        $this->assertNotSame($firstUrl, $secondUrl);
        $secondPath = substr($secondUrl, strlen('/storage/'));
        Storage::disk('public')->assertExists($secondPath);
        Storage::disk('public')->assertMissing($firstPath);

        // Remove image explicitly
        $this->post("/api/food/{$foodId}", [
            '_method' => 'PUT',
            'title' => 'Iftar Packs Without Image',
            'description' => 'Updated description',
            'category_id' => $mealCat,
            'original_quantity' => '5',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(10)->toIso8601String(),
            'location' => 'Tower B, Main St, beside Central Pharmacy',
            'remove_image' => '1',
        ], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ])->assertOk()->assertJsonPath('image_url', null);

        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_invalid_image_types_oversized_images_and_invalid_location_are_rejected(): void
    {
        Storage::fake('public');

        [, $donorToken] = $this->createApprovedDonor('invalid-upload@example.test');
        $mealCat = FoodCategory::where('meal_based', true)->firstOrFail()->category_id;
        $base = [
            'title' => 'Test Meal',
            'description' => 'Test description',
            'category_id' => $mealCat,
            'original_quantity' => '4',
            'unit' => 'meal',
            'expiry_datetime' => now()->addHours(6)->toIso8601String(),
            'location' => 'Street 1, Building 2',
        ];
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $donorToken,
        ];

        // Invalid MIME / non-image file (PDF)
        $pdf = UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\n%%EOF\n")->mimeType('application/pdf');
        $this->post('/api/food', $base + ['image' => $pdf], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        // Fake image extension with text content
        $fakeJpg = UploadedFile::fake()->createWithContent('evil.jpg', '<script>alert(1)</script>')->mimeType('text/plain');
        $this->post('/api/food', $base + ['image' => $fakeJpg], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        // Oversized image (> 5120 KB)
        $oversized = UploadedFile::fake()->create('huge.png', 5200, 'image/png');
        $this->post('/api/food', $base + ['image' => $oversized], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        // Blank/whitespace-only location description
        $this->post('/api/food', array_merge($base, ['location' => '    ']), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

        // Too-long location description (> 255 chars)
        $this->post('/api/food', array_merge($base, ['location' => str_repeat('A', 256)]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('location');

        // Missing image route returns 404 (not SPA HTML)
        $this->get('/storage/foods/does-not-exist.jpg')->assertNotFound();
    }
}
