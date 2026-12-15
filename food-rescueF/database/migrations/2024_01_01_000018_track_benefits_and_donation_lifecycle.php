<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('beneficiary_daily_limits', function (Blueprint $table) {
            $table->string('beneficiary_type', 32)->primary();
            $table->unsignedInteger('daily_limit')->nullable();
        });
        DB::table('beneficiary_daily_limits')->insert(array_map(
            fn ($type) => ['beneficiary_type' => $type], ['individual', 'association', 'organization']
        ));
        Schema::create('beneficiary_limit_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('beneficiary_id')->nullable()->constrained('beneficiaries', 'beneficiary_id')->nullOnDelete();
            $table->string('beneficiary_type', 32);
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('previous_limit')->nullable();
            $table->unsignedInteger('new_limit')->nullable();
            $table->timestamp('created_at');
        });
        Schema::table('food_categories', fn (Blueprint $table) => $table->boolean('meal_based')->default(false));
        DB::table('food_categories')->where('category_name', 'Prepared meals')->update(['meal_based' => true]);
        DB::table('food_categories')->insert([
            ['category_name' => 'Dry food products', 'category_name_ar' => 'أغذية جافة'],
            ['category_name' => 'Meat, poultry and fish', 'category_name_ar' => 'لحوم ودواجن وأسماك'],
        ]);
        Schema::table('foods', function (Blueprint $table) {
            $table->string('status', 32)->default('available')->change();
            $table->decimal('reserved_quantity', 12, 3)->nullable();
            $table->decimal('received_quantity', 12, 3)->nullable();
            $table->unsignedInteger('expiry_version')->default(1);
            $table->index('expiry_datetime');
        });
        Schema::table('requests', function (Blueprint $table) {
            $table->string('status', 32)->default('pending')->change();
            $table->decimal('requested_quantity', 12, 3)->nullable();
            $table->decimal('received_quantity', 12, 3)->nullable();
            $table->string('unit', 16)->nullable();
            $table->string('beneficiary_type', 32)->default('individual');
            $table->text('rejection_reason')->nullable();
            $table->index(['food_id', 'status']);
            $table->index(['beneficiary_id', 'created_at']);
        });
        Schema::table('requests', fn (Blueprint $table) => $table->dropUnique(['food_id']));
        Schema::table('deliveries', fn (Blueprint $table) => $table->string('status', 32)->default('on_the_way')->change());

        DB::table('foods')->whereNotNull('original_quantity')->update([
            'reserved_quantity' => DB::raw("CASE WHEN status = 'reserved' THEN original_quantity ELSE 0 END"),
            'received_quantity' => DB::raw("CASE WHEN status = 'completed' THEN original_quantity ELSE 0 END"),
        ]);
        DB::table('requests as r')->join('foods as f', 'f.id', '=', 'r.food_id')
            ->leftJoin('beneficiaries as b', 'b.user_id', '=', 'r.beneficiary_id')
            ->select('r.id', 'r.status', 'f.original_quantity', 'f.unit', 'b.beneficiary_type')
            ->chunkById(500, function ($requests) {
                foreach ($requests as $request) {
                    DB::table('requests')->where('id', $request->id)->update([
                        'requested_quantity' => $request->original_quantity,
                        'received_quantity' => $request->status === 'completed' ? $request->original_quantity : null,
                        'unit' => $request->unit,
                        'beneficiary_type' => in_array($request->beneficiary_type, ['association', 'organization'], true)
                            ? $request->beneficiary_type : 'individual',
                    ]);
                }
            }, 'r.id', 'id');

        Schema::create('donation_expiration_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('previous_expiry')->nullable();
            $table->dateTime('new_expiry')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('donation_expiration_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $table->unsignedInteger('expiry_version');
            $table->string('condition', 24);
            $table->timestamp('created_at');
            $table->unique(['food_id', 'expiry_version', 'condition'], 'donation_expiration_once');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rolling back this migration would discard allocations and audit history.');
    }
};
