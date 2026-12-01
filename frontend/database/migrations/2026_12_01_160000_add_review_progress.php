<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('conversations', 'review_progress')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->json('review_progress')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('conversations', 'review_progress')) {
            if (DB::table('conversations')->whereNotNull('review_progress')->exists()) {
                throw new RuntimeException('Rollback bloccato: perderebbe le modifiche in revisione.');
            }
            Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('review_progress'));
        }
    }
};
