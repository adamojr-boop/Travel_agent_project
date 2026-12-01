<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('conversations', 'return_stop_index')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->unsignedInteger('return_stop_index')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('conversations', 'return_stop_index')) {
            if (DB::table('conversations')->whereNotNull('return_stop_index')->exists()) {
                throw new RuntimeException('Rollback bloccato: perderebbe i punti di ritorno salvati.');
            }
            Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('return_stop_index'));
        }
    }
};
