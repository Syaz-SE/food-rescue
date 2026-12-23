<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 1. Preserve existing user records: normalize phones and ensure every existing user has a unique non-null phone.
        $usedPhones = [];
        $users = DB::table('users')->orderBy('id')->get(['id', 'phone']);
        foreach ($users as $user) {
            $phone = PhoneNumber::normalize($user->phone);
            if ($phone === null || isset($usedPhones[$phone])) {
                $candidate = '000000' . str_pad((string) $user->id, 4, '0', STR_PAD_LEFT);
                while (isset($usedPhones[$candidate])) {
                    $candidate .= '1';
                }
                $phone = $candidate;
            }
            $usedPhones[$phone] = true;
            if ($user->phone !== $phone) {
                DB::table('users')->where('id', $user->id)->update(['phone' => $phone]);
            }
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('phone', 50)->nullable(false)->change();
            $table->unique('phone', 'users_phone_unique');
            $table->string('address', 500)->nullable()->after('phone');
        });

        // 2. Phone change OTP table (strictly for authenticated phone updates, NOT password recovery).
        Schema::create('phone_change_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('new_phone', 50);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'new_phone']);
        });

        // 3. Extend beneficiaries with geographic coordinates and official organization letter document.
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('official_letter_path')->nullable();
        });

        // 4. Extend volunteers with complete registration & admin verification workflow.
        Schema::table('volunteers', function (Blueprint $table) {
            $table->string('full_name')->nullable();
            $table->text('national_id')->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->string('identity_front_path')->nullable();
            $table->string('identity_back_path')->nullable();
            $table->string('driving_license_path')->nullable();
            $table->string('review_status', 16)->nullable()->index();
            $table->text('status_reason')->nullable();
            $table->unsignedInteger('workflow_version')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('volunteer_registration_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('volunteer_id')->constrained('volunteers', 'volunteer_id')->cascadeOnDelete();
            $table->unsignedInteger('workflow_version');
            $table->longText('snapshot');
            $table->timestamp('archived_at');
            $table->unique(['volunteer_id', 'workflow_version'], 'volunteer_revision_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('volunteer_registration_revisions');
        Schema::table('volunteers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropIndex(['review_status']);
            $table->dropColumn([
                'full_name', 'national_id', 'address', 'latitude', 'longitude',
                'identity_front_path', 'identity_back_path', 'driving_license_path',
                'review_status', 'status_reason', 'workflow_version', 'submitted_at', 'reviewed_at',
            ]);
        });
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude', 'official_letter_path']);
        });
        Schema::dropIfExists('phone_change_otps');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_phone_unique');
            $table->dropColumn('address');
            $table->string('phone', 50)->nullable()->change();
        });
    }
};
