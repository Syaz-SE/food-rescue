<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->decimal('collected_quantity', 12, 3)->default(0);
            $table->decimal('meal_equivalent', 12, 3)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
        });

        DB::table('foods')->whereNotNull('received_quantity')->where('received_quantity', '>', 0)->update([
            'collected_quantity' => DB::raw('received_quantity'),
        ]);

        Schema::table('requests', function (Blueprint $table) {
            $table->timestamp('donor_confirmed_at')->nullable();
            $table->foreignId('donor_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('volunteer_confirmed_pickup_at')->nullable();
            $table->timestamp('volunteer_confirmed_delivery_at')->nullable();
            $table->timestamp('beneficiary_confirmed_at')->nullable();
            $table->string('conflict_status', 24)->nullable();
            $table->text('conflict_resolution_reason')->nullable();
            $table->foreignId('conflict_resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('conflict_resolved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->boolean('auto_approved')->default(false);
            $table->index('conflict_status');
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->index('request_id', 'deliveries_request_id_idx');
            $table->dropUnique(['request_id']);
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('declined_at')->nullable();
            $table->text('decline_reason')->nullable();
        });

        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        DB::table('platform_settings')->insert([
            ['key' => 'urgent_auto_approve_enabled', 'value' => '0', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'urgent_expiry_threshold_hours', 'value' => '6', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'urgent_admin_wait_minutes', 'value' => '30', 'created_at' => $now, 'updated_at' => $now],
        ]);

        Schema::create('matching_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $table->foreignId('request_id')->nullable()->constrained('requests')->cascadeOnDelete();
            $table->foreignId('beneficiary_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('suggested_volunteer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('score', 6, 2)->default(0);
            $table->unsignedInteger('rank')->default(1);
            $table->boolean('is_top_candidate')->default(false);
            $table->boolean('is_only_candidate')->default(false);
            $table->json('reasons')->nullable();
            $table->string('status', 24)->default('suggested');
            $table->text('decision_reason')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['food_id', 'status']);
            $table->index(['request_id', 'status']);
        });

        Schema::create('dual_confirmation_conflict_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->string('conflict_type', 48);
            $table->string('previous_status', 32);
            $table->string('resolved_status', 32);
            $table->text('reason');
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dual_confirmation_conflict_logs');
        Schema::dropIfExists('matching_recommendations');
        Schema::dropIfExists('platform_settings');

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['assigned_at', 'accepted_at', 'picked_up_at', 'delivered_at', 'declined_at', 'decline_reason']);
            $table->unique('request_id');
            $table->dropIndex('deliveries_request_id_idx');
        });

        Schema::table('requests', function (Blueprint $table) {
            $table->dropIndex(['conflict_status']);
            $table->dropConstrainedForeignId('donor_confirmed_by');
            $table->dropConstrainedForeignId('conflict_resolved_by');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn([
                'donor_confirmed_at',
                'volunteer_confirmed_pickup_at',
                'volunteer_confirmed_delivery_at',
                'beneficiary_confirmed_at',
                'conflict_status',
                'conflict_resolution_reason',
                'conflict_resolved_at',
                'approved_at',
                'auto_approved',
            ]);
        });

        Schema::table('foods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn([
                'collected_quantity',
                'meal_equivalent',
                'cancellation_reason',
                'cancelled_at',
            ]);
        });
    }
};
