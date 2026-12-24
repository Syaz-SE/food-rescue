<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->decimal('pickup_latitude', 9, 6)->nullable();
            $table->decimal('pickup_longitude', 9, 6)->nullable();
        });

        Schema::table('requests', function (Blueprint $table) {
            $table->timestamp('expected_collection_time')->nullable();
            $table->timestamp('handover_verified_at')->nullable();
            $table->foreignId('handover_verified_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('donation_cancellation_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('food_id')->constrained('foods')->cascadeOnDelete();
            $table->foreignId('donor_id')->constrained('users')->cascadeOnDelete();
            $table->text('reason');
            $table->string('status', 32)->default('pending');
            $table->text('admin_decision_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['food_id', 'status']);
            $table->index(['donor_id', 'status']);
        });

        Schema::create('handover_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('requests')->cascadeOnDelete();
            $table->string('stage', 32)->default('donor_handover');
            $table->string('recipient_role', 24);
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash');
            $table->text('code_encrypted');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['request_id', 'recipient_user_id']);
            $table->index(['request_id', 'verified_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('handover_otps');
        Schema::dropIfExists('donation_cancellation_requests');

        Schema::table('requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handover_verified_by');
            $table->dropColumn(['expected_collection_time', 'handover_verified_at']);
        });

        Schema::table('foods', function (Blueprint $table) {
            $table->dropColumn(['pickup_latitude', 'pickup_longitude']);
        });
    }
};
