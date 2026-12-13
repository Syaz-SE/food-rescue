<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const COLUMNS = [
        'id' => 'donor_id',
        'organization_name' => 'org_name',
        'business_activity' => 'donor_type',
        'registration_number' => 'commercial_lic',
        'organization_address' => 'address',
        'responsible_name' => 'contact_person',
        'responsible_phone' => 'phone_number',
        'responsible_email' => 'email',
    ];

    public function up(): void
    {
        $this->rename(self::COLUMNS);
        Schema::table('donor_organizations', fn (Blueprint $table) => $table->text('pickup_notes')->nullable());
    }

    public function down(): void
    {
        Schema::table('donor_organizations', fn (Blueprint $table) => $table->dropColumn('pickup_notes'));
        $this->rename(array_flip(self::COLUMNS));
    }

    private function rename(array $columns): void
    {
        foreach ($columns as $previous => $current) {
            Schema::table('donor_organizations', fn (Blueprint $table) => $table->renameColumn($previous, $current));
        }
    }
};
