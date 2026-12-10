<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('circuits', function (Blueprint $table) {
            if (!Schema::hasColumn('circuits', 'parent_circuit_id')) {
                $table->uuid('parent_circuit_id')->nullable()->after('id');
                $table->index('parent_circuit_id');
            }
            if (!Schema::hasColumn('circuits', 'code')) {
                $table->string('code', 100)->nullable()->after('libelle');
                $table->index('code');
            }
            if (!Schema::hasColumn('circuits', 'type_circuit')) {
                $table->string('type_circuit', 30)->default('PRINCIPAL')->after('actif');
                $table->index('type_circuit');
            }
            if (!Schema::hasColumn('circuits', 'sous_circuit_scope')) {
                $table->string('sous_circuit_scope', 50)->nullable()->after('type_circuit');
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE circuits ADD CONSTRAINT circuits_parent_circuit_id_foreign FOREIGN KEY (parent_circuit_id) REFERENCES circuits(id) ON DELETE SET NULL');
        }

        Schema::table('etapes', function (Blueprint $table) {
            if (!Schema::hasColumn('etapes', 'ordre')) {
                $table->unsignedInteger('ordre')->default(0)->after('libelle');
            }
            if (!Schema::hasColumn('etapes', 'auto_advance')) {
                $table->boolean('auto_advance')->default(false)->after('ordre');
            }
            if (!Schema::hasColumn('etapes', 'est_initiale')) {
                $table->boolean('est_initiale')->default(false)->after('auto_advance');
            }
            if (!Schema::hasColumn('etapes', 'est_finale')) {
                $table->boolean('est_finale')->default(false)->after('est_initiale');
            }
        });

        Schema::table('transitions', function (Blueprint $table) {
            if (!Schema::hasColumn('transitions', 'type')) {
                $table->string('type', 50)->default('STANDARD')->after('libelle');
                $table->index('type');
            }
            if (!Schema::hasColumn('transitions', 'condition')) {
                $table->json('condition')->nullable()->after('type');
            }
            if (!Schema::hasColumn('transitions', 'actions')) {
                $table->json('actions')->nullable()->after('condition');
            }
        });

        Schema::table('journal_transitions', function (Blueprint $table) {
            if (!Schema::hasColumn('journal_transitions', 'model_type')) {
                $table->string('model_type')->nullable()->after('circuit_id');
            }
            if (!Schema::hasColumn('journal_transitions', 'model_id')) {
                $table->uuid('model_id')->nullable()->after('model_type');
            }
            if (!Schema::hasColumn('journal_transitions', 'utilisateur_id')) {
                $table->uuid('utilisateur_id')->nullable()->after('auteur');
            }
            if (!Schema::hasColumn('journal_transitions', 'etape_source_id')) {
                $table->uuid('etape_source_id')->nullable()->after('statut_depart');
            }
            if (!Schema::hasColumn('journal_transitions', 'etape_cible_id')) {
                $table->uuid('etape_cible_id')->nullable()->after('statut_cible');
            }
            if (!Schema::hasColumn('journal_transitions', 'action_type')) {
                $table->string('action_type', 50)->default('STANDARD')->after('resultat');
            }

            $table->index(['model_type', 'model_id', 'date_heure'], 'journal_transitions_model_date_idx');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN circuit_id DROP NOT NULL');
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN circuit_libelle DROP NOT NULL');
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN transition_libelle DROP NOT NULL');
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN transition_code DROP NOT NULL');
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN statut_depart DROP NOT NULL');
            DB::statement('ALTER TABLE journal_transitions ALTER COLUMN statut_cible DROP NOT NULL');
        } else {
            Schema::table('journal_transitions', function (Blueprint $table) {
                $table->uuid('circuit_id')->nullable()->change();
                $table->string('circuit_libelle')->nullable()->change();
                $table->string('transition_libelle')->nullable()->change();
                $table->string('transition_code')->nullable()->change();
                $table->string('statut_depart')->nullable()->change();
                $table->string('statut_cible')->nullable()->change();
            });
        }

        Schema::table('dossiers', function (Blueprint $table) {
            if (!Schema::hasColumn('dossiers', 'circuit_id')) {
                $table->foreignUuid('circuit_id')->nullable()->after('type_demande_id')->constrained('circuits')->nullOnDelete();
            }
            if (!Schema::hasColumn('dossiers', 'etape_courante_id')) {
                $table->foreignUuid('etape_courante_id')->nullable()->after('circuit_id')->constrained('etapes')->nullOnDelete();
            }
            if (!Schema::hasColumn('dossiers', 'workflow_context')) {
                $table->json('workflow_context')->nullable()->after('statut');
            }
        });
    }

    public function down(): void
    {
        Schema::table('dossiers', function (Blueprint $table) {
            if (Schema::hasColumn('dossiers', 'etape_courante_id')) {
                $table->dropForeign(['etape_courante_id']);
                $table->dropColumn('etape_courante_id');
            }
            if (Schema::hasColumn('dossiers', 'circuit_id')) {
                $table->dropForeign(['circuit_id']);
                $table->dropColumn('circuit_id');
            }
            if (Schema::hasColumn('dossiers', 'workflow_context')) {
                $table->dropColumn('workflow_context');
            }
        });

        Schema::table('journal_transitions', function (Blueprint $table) {
            $table->dropIndex('journal_transitions_model_date_idx');
            foreach (['model_type', 'model_id', 'utilisateur_id', 'etape_source_id', 'etape_cible_id', 'action_type'] as $col) {
                if (Schema::hasColumn('journal_transitions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('transitions', function (Blueprint $table) {
            if (Schema::hasColumn('transitions', 'type')) {
                $table->dropIndex(['type']);
                $table->dropColumn('type');
            }
            foreach (['condition', 'actions'] as $col) {
                if (Schema::hasColumn('transitions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('etapes', function (Blueprint $table) {
            foreach (['ordre', 'auto_advance', 'est_initiale', 'est_finale'] as $col) {
                if (Schema::hasColumn('etapes', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE circuits DROP CONSTRAINT IF EXISTS circuits_parent_circuit_id_foreign');
        }

        Schema::table('circuits', function (Blueprint $table) {
            foreach (['parent_circuit_id', 'code', 'type_circuit', 'sous_circuit_scope'] as $col) {
                if (Schema::hasColumn('circuits', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
