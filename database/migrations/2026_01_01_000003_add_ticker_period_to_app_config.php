<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('app_config', 'ticker_period')) {
            Schema::table('app_config', function (Blueprint $table) {
                $table->string('ticker_period', 20)->default('all');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_config', 'ticker_period')) {
            Schema::table('app_config', function (Blueprint $table) {
                $table->dropColumn('ticker_period');
            });
        }
    }
};
