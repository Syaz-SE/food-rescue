<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $documents = file_get_contents(resource_path('policies/default.json'));
        json_decode($documents, true, 512, JSON_THROW_ON_ERROR);

        Schema::table('terms_versions', function (Blueprint $table) {
            $table->json('documents')->nullable();
        });
        // Before versioned documents, every version used the same policy text.
        DB::table('terms_versions')->whereNull('documents')->update(['documents' => $documents]);

        Schema::table('terms_acceptances', function (Blueprint $table) {
            // Legacy rows have no independent evidence of explicit acceptance of both documents.
            $table->boolean('terms_accepted')->nullable();
            $table->boolean('privacy_policy_accepted')->nullable();
            $table->unique(['user_id', 'terms_version', 'privacy_policy_accepted'], 'terms_explicit_acceptance_unique');
        });
    }

    public function down(): void
    {
        Schema::table('terms_acceptances', function (Blueprint $table) {
            $table->dropUnique('terms_explicit_acceptance_unique');
            $table->dropColumn(['terms_accepted', 'privacy_policy_accepted']);
        });
        Schema::table('terms_versions', fn (Blueprint $table) => $table->dropColumn('documents'));
    }
};
