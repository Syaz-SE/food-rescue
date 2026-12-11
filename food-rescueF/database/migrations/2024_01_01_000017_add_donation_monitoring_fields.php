<?php

use App\Support\DonationQuantity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('food_categories', function (Blueprint $table) {
            $table->id('category_id');
            $table->string('category_name')->unique();
            $table->string('category_name_ar');
            $table->string('storage_type', 64)->nullable();
            $table->unsignedSmallInteger('expiry_warning_hrs')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        DB::table('food_categories')->insert([
            ['category_name' => 'Prepared meals', 'category_name_ar' => 'وجبات جاهزة'],
            ['category_name' => 'Bakery', 'category_name_ar' => 'مخبوزات'],
            ['category_name' => 'Fruit and vegetables', 'category_name_ar' => 'فواكه وخضروات'],
            ['category_name' => 'Dairy', 'category_name_ar' => 'ألبان'],
            ['category_name' => 'Packaged food', 'category_name_ar' => 'أغذية معبأة'],
            ['category_name' => 'Other food', 'category_name_ar' => 'أغذية أخرى'],
        ]);

        Schema::table('foods', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->constrained('food_categories', 'category_id')->nullOnDelete();
            $table->decimal('original_quantity', 12, 3)->nullable();
            $table->decimal('remaining_quantity', 12, 3)->nullable();
            $table->string('unit', 16)->nullable();
            $table->dateTime('prep_datetime')->nullable();
            $table->dateTime('expiry_datetime')->nullable();
            $table->decimal('storage_temp', 5, 2)->nullable();
            $table->index(['user_id', 'created_at', 'id'], 'foods_donor_submission_index');
        });

        DB::table('foods')->select('id', 'quantity', 'status')->chunkById(500, function (Collection $foods) {
            foreach ($foods as $food) {
                $quantity = DonationQuantity::fromText($food->quantity);
                if ($quantity !== null) {
                    DB::table('foods')->where('id', $food->id)->update($quantity + [
                        'remaining_quantity' => DonationQuantity::remaining($quantity['original_quantity'], $food->status),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropIndex('foods_donor_submission_index');
            $table->dropColumn(['original_quantity', 'remaining_quantity', 'unit', 'prep_datetime', 'expiry_datetime', 'storage_temp']);
        });
        Schema::dropIfExists('food_categories');
    }
};
