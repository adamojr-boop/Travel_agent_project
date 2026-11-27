<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('initial_data_owner', 'claimed')) {
            Schema::table('initial_data_owner', function (Blueprint $table) {
                $table->boolean('claimed')->default(false);
            });
        }

        DB::table('initial_data_owner')->whereNotNull('user_id')->update(['claimed' => true]);
    }

    public function down(): void
    {
        if (DB::table('initial_data_owner')->where('claimed', true)->whereNull('user_id')->exists()) {
            throw new RuntimeException('Rollback bloccato: perderebbe lo stato di assegnazione dei dati iniziali.');
        }

        Schema::table('initial_data_owner', function (Blueprint $table) {
            $table->dropColumn('claimed');
        });
    }
};
