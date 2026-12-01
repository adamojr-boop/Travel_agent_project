<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('conversations', 'chat_mode')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->string('chat_mode', 20)->default('privato'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('conversations', 'chat_mode')) {
            if (DB::table('conversations')->where('chat_mode', '<>', 'privato')->exists()) {
                throw new RuntimeException('Rollback bloccato: perderebbe le modalità salvate.');
            }
            Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('chat_mode'));
        }
    }
};
