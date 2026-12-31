<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('foods', function (Blueprint $table) {
            $table->decimal('cancelled_quantity', 12, 3)->default(0);
        });

        // Only full cancellations have a recoverable historical balance.
        DB::table('foods')->where('status', 'cancelled')
            ->whereNotNull('original_quantity')
            ->whereRaw('original_quantity > COALESCE(received_quantity, 0)')
            ->update(['cancelled_quantity' => DB::raw('original_quantity - COALESCE(received_quantity, 0)')]);
    }

    public function down(): void
    {
        if (DB::table('foods')->where('cancelled_quantity', '>', 0)->exists()) {
            throw new RuntimeException('Cancellation history exists. Refusing to discard it.');
        }

        Schema::table('foods', fn (Blueprint $table) => $table->dropColumn('cancelled_quantity'));
    }
};
