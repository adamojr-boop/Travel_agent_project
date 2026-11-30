<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('conversations', 'confirmed_stops')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->json('confirmed_stops')->nullable());
        }
        if (!Schema::hasColumn('conversations', 'stop_proposal')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->json('stop_proposal')->nullable());
        }
        if (!Schema::hasColumn('conversations', 'stop_revision')) {
            Schema::table('conversations', fn (Blueprint $table) => $table->unsignedInteger('stop_revision')->default(0));
        }
    }

    public function down(): void
    {
        foreach (['confirmed_stops', 'stop_proposal'] as $column) {
            if (Schema::hasColumn('conversations', $column)
                && DB::table('conversations')->whereNotNull($column)->exists()) {
                throw new RuntimeException('Rollback bloccato: perderebbe tappe o proposte salvate.');
            }
        }

        foreach (['confirmed_stops', 'stop_proposal', 'stop_revision'] as $column) {
            if (Schema::hasColumn('conversations', $column)) {
                Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
