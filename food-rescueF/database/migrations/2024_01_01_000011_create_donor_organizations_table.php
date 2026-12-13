<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('donor_organizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('organization_name');
            $table->string('business_activity', 32);
            $table->string('registration_number', 64);
            $table->string('organization_address', 500);
            $table->string('responsible_name');
            $table->text('national_id');
            $table->string('responsible_phone', 16);
            $table->string('responsible_email')->nullable();
            $table->string('registration_document_path');
            $table->string('identity_front_path');
            $table->string('identity_back_path');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_organizations');
    }
};
