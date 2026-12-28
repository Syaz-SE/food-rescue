<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('password_reset_otps')) {
            Schema::create('password_reset_otps', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('channel', 16)->default('phone');
                $table->string('target', 255);
                $table->string('code_hash');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamp('verified_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'verified_at']);
            });
        }

        if (!Schema::hasColumn('volunteers', 'vehicle_capacity')) {
            Schema::table('volunteers', function (Blueprint $table) {
                $table->unsignedInteger('vehicle_capacity')->nullable();
            });
        }

        Schema::table('deliveries', function (Blueprint $table) {
            if (!Schema::hasColumn('deliveries', 'acceptance_deadline_at')) {
                $table->timestamp('acceptance_deadline_at')->nullable()->index();
            }
            if (!Schema::hasColumn('deliveries', 'pickup_address')) {
                $table->string('pickup_address', 500)->nullable();
            }
            if (!Schema::hasColumn('deliveries', 'pickup_latitude')) {
                $table->decimal('pickup_latitude', 9, 6)->nullable();
            }
            if (!Schema::hasColumn('deliveries', 'pickup_longitude')) {
                $table->decimal('pickup_longitude', 9, 6)->nullable();
            }
            if (!Schema::hasColumn('deliveries', 'delivery_address')) {
                $table->string('delivery_address', 500)->nullable();
            }
            if (!Schema::hasColumn('deliveries', 'delivery_latitude')) {
                $table->decimal('delivery_latitude', 9, 6)->nullable();
            }
            if (!Schema::hasColumn('deliveries', 'delivery_longitude')) {
                $table->decimal('delivery_longitude', 9, 6)->nullable();
            }
        });

        Schema::table('requests', function (Blueprint $table) {
            if (!Schema::hasColumn('requests', 'admin_reminder_count')) {
                $table->unsignedTinyInteger('admin_reminder_count')->default(0);
            }
            if (!Schema::hasColumn('requests', 'last_admin_reminder_at')) {
                $table->timestamp('last_admin_reminder_at')->nullable();
            }
        });

        if (!Schema::hasTable('request_status_histories')) {
            Schema::create('request_status_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
                $table->string('event_type', 48);
                $table->string('from_status', 32)->nullable();
                $table->string('to_status', 32);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_role', 24)->default('system');
                $table->text('notes')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at');

                $table->index(['request_id', 'created_at']);
            });
        }

        if (Schema::hasTable('platform_settings')) {
            $now = now();
            $defaults = [
                ['key' => 'volunteer_acceptance_deadline_minutes', 'value' => '15', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'dual_confirmation_timeout_minutes', 'value' => '30', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'normal_request_reminder_minutes', 'value' => '60', 'created_at' => $now, 'updated_at' => $now],
                ['key' => 'volunteer_max_active_tasks', 'value' => '3', 'created_at' => $now, 'updated_at' => $now],
            ];
            foreach ($defaults as $row) {
                if (!DB::table('platform_settings')->where('key', $row['key'])->exists()) {
                    DB::table('platform_settings')->insert($row);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('platform_settings')) {
            DB::table('platform_settings')->whereIn('key', [
                'volunteer_acceptance_deadline_minutes',
                'dual_confirmation_timeout_minutes',
                'normal_request_reminder_minutes',
                'volunteer_max_active_tasks',
            ])->delete();
        }

        Schema::dropIfExists('request_status_histories');

        if (Schema::hasColumns('requests', ['admin_reminder_count', 'last_admin_reminder_at'])) {
            Schema::table('requests', function (Blueprint $table) {
                $table->dropColumn(['admin_reminder_count', 'last_admin_reminder_at']);
            });
        }

        $deliveryCols = array_values(array_filter([
            'acceptance_deadline_at',
            'pickup_address',
            'pickup_latitude',
            'pickup_longitude',
            'delivery_address',
            'delivery_latitude',
            'delivery_longitude',
        ], fn ($col) => Schema::hasColumn('deliveries', $col)));
        if (!empty($deliveryCols)) {
            Schema::table('deliveries', function (Blueprint $table) use ($deliveryCols) {
                if (in_array('acceptance_deadline_at', $deliveryCols, true)) {
                    $table->dropIndex(['acceptance_deadline_at']);
                }
                $table->dropColumn($deliveryCols);
            });
        }

        if (Schema::hasColumn('volunteers', 'vehicle_capacity')) {
            Schema::table('volunteers', function (Blueprint $table) {
                $table->dropColumn('vehicle_capacity');
            });
        }

        Schema::dropIfExists('password_reset_otps');
    }
};
