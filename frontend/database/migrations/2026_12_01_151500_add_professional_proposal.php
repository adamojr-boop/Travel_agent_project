<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('conversations', 'professional_proposal')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->json('professional_proposal')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('conversations', 'professional_proposal')) {
            if (DB::table('conversations')->whereNotNull('professional_proposal')->exists()) {
                throw new RuntimeException('Rollback bloccato: perderebbe le proposte professionali.');
            }
            Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('professional_proposal'));
        }
    }
};
