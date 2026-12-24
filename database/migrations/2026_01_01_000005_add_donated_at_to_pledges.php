<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pledges', 'donated_at')) {
            Schema::table('pledges', function (Blueprint $table) {
                $table->timestampTz('donated_at')->nullable();
            });
        }
        // Existing reported donations: their last update is the best
        // record of when the donation was reported.
        DB::table('pledges')
            ->where('status', 'donated')
            ->whereNull('donated_at')
            ->update(['donated_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pledges', 'donated_at')) {
            Schema::table('pledges', function (Blueprint $table) {
                $table->dropColumn('donated_at');
            });
        }
    }
};
