<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('etapes', function (Blueprint $table) {
            if (! Schema::hasColumn('etapes', 'type_etape')) {
                $table->string('type_etape', 50)->nullable()->after('libelle');
                $table->index('type_etape', 'etapes_type_etape_index');
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE etapes DROP CONSTRAINT IF EXISTS etapes_code_unique');
            DB::statement('DROP INDEX IF EXISTS etapes_code_unique');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS etapes_circuit_code_unique ON etapes (circuit_id, code)');
        } else {
            Schema::table('etapes', function (Blueprint $table) {
                try {
                    $table->dropUnique('etapes_code_unique');
                } catch (\Throwable) {
                    // Index déjà absent en environnement SQLite de test
                }
                $table->unique(['circuit_id', 'code'], 'etapes_circuit_code_unique');
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS etapes_circuit_code_unique');
            DB::statement('ALTER TABLE etapes ADD CONSTRAINT etapes_code_unique UNIQUE (code)');
        } else {
            Schema::table('etapes', function (Blueprint $table) {
                try {
                    $table->dropUnique('etapes_circuit_code_unique');
                } catch (\Throwable) {
                    // Ignore
                }
            });
        }

        Schema::table('etapes', function (Blueprint $table) {
            if (Schema::hasColumn('etapes', 'type_etape')) {
                $table->dropIndex('etapes_type_etape_index');
                $table->dropColumn('type_etape');
            }
        });
    }
};
