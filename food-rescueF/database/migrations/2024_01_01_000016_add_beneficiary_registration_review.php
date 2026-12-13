<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->string('full_name')->nullable();
            $table->text('national_id')->nullable();
            $table->string('email')->nullable();
            $table->unsignedInteger('people_served')->nullable();
            $table->string('identity_front_path')->nullable();
            $table->string('identity_back_path')->nullable();
            $table->string('registration_document_path')->nullable();
            $table->string('review_status', 16)->nullable()->index();
            $table->text('status_reason')->nullable();
            $table->unsignedInteger('workflow_version')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('beneficiary_registration_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('beneficiary_id')->constrained('beneficiaries', 'beneficiary_id')->cascadeOnDelete();
            $table->unsignedInteger('workflow_version');
            $table->longText('snapshot');
            $table->timestamp('archived_at');
            $table->unique(['beneficiary_id', 'workflow_version'], 'beneficiary_revision_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('beneficiary_registration_revisions');
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropIndex(['review_status']);
            $table->dropColumn([
                'full_name', 'national_id', 'email', 'people_served', 'identity_front_path',
                'identity_back_path', 'registration_document_path', 'review_status', 'status_reason',
                'workflow_version', 'submitted_at', 'reviewed_at',
            ]);
        });
    }
};
