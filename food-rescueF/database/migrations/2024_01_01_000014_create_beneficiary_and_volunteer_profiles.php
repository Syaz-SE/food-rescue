<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('beneficiaries', function (Blueprint $table) {
            $table->id('beneficiary_id');
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('org_name')->nullable();
            $table->string('beneficiary_type', 32)->nullable();
            $table->unsignedSmallInteger('family_members_count')->nullable();
            $table->string('priority_level', 32)->nullable();
            $table->unsignedInteger('daily_limit')->nullable();
            $table->string('license_number', 64)->nullable();
            $table->string('contact_person')->nullable();
            $table->string('phone_number', 50)->nullable();
            $table->string('address', 500)->nullable();
            $table->boolean('is_verified')->nullable();
            $table->timestamps();
        });

        Schema::create('volunteers', function (Blueprint $table) {
            $table->id('volunteer_id');
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('vehicle_type', 64)->nullable();
            $table->boolean('has_refrigeration')->nullable();
            $table->string('license_number', 64)->nullable();
            $table->string('phone_number', 50)->nullable();
            $table->string('availability_status', 32)->nullable();
            $table->decimal('rating_avg', 3, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('volunteers');
        Schema::dropIfExists('beneficiaries');
    }
};
