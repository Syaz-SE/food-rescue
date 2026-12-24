<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumns('requests', ['delivery_latitude', 'delivery_longitude'])) {
            Schema::table('requests', function (Blueprint $table) {
                if (!Schema::hasColumn('requests', 'delivery_latitude')) {
                    $table->decimal('delivery_latitude', 9, 6)->nullable()->after('delivery_address');
                }
                if (!Schema::hasColumn('requests', 'delivery_longitude')) {
                    $table->decimal('delivery_longitude', 9, 6)->nullable()->after('delivery_latitude');
                }
            });
        }

        if (!Schema::hasTable('benefit_ratings')) {
            Schema::create('benefit_ratings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('request_id')->unique()->constrained('requests')->cascadeOnDelete();
                $table->foreignId('beneficiary_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('donor_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('volunteer_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedTinyInteger('rating');
                $table->text('comment')->nullable();
                $table->timestamps();

                $table->index(['beneficiary_id', 'created_at']);
                $table->index(['donor_id', 'created_at']);
                $table->index(['volunteer_id', 'created_at']);
            });
        }

        if (!Schema::hasTable('beneficiary_feedback')) {
            Schema::create('beneficiary_feedback', function (Blueprint $table) {
                $table->id();
                $table->foreignId('beneficiary_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('request_id')->nullable()->constrained('requests')->nullOnDelete();
                $table->string('subject', 255);
                $table->text('message');
                $table->string('status', 24)->default('open');
                $table->text('admin_response')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['beneficiary_id', 'created_at']);
                $table->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('beneficiary_feedback');
        Schema::dropIfExists('benefit_ratings');

        if (Schema::hasColumns('requests', ['delivery_latitude', 'delivery_longitude'])) {
            Schema::table('requests', function (Blueprint $table) {
                $table->dropColumn(['delivery_latitude', 'delivery_longitude']);
            });
        }
    }
};
