<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('donor_organizations', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('review_status', 16)->default('pending');
            $table->boolean('is_active')->default(false);
            $table->text('status_reason')->nullable();
            $table->unsignedInteger('workflow_version')->default(1);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::table('donor_organizations')->update(['submitted_at' => DB::raw('updated_at')]);

        Schema::create('donor_organization_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donor_organization_id')->constrained('donor_organizations')->cascadeOnDelete();
            $table->unsignedInteger('workflow_version');
            $table->longText('snapshot');
            $table->timestamp('archived_at');
            $table->unique(['donor_organization_id', 'workflow_version'], 'donor_org_revision_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_organization_revisions');
        Schema::table('donor_organizations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn([
                'latitude', 'longitude', 'review_status', 'is_active', 'status_reason',
                'workflow_version', 'submitted_at', 'reviewed_at',
            ]);
        });
    }
};
