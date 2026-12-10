<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthentikTokenMiddleware;
use App\Models\Candidat;
use App\Models\Circuit;
use App\Models\Document;
use App\Models\Dossier;
use App\Models\Etape;
use App\Models\JournalTransition;
use App\Models\Paiement;
use App\Models\Personne;
use App\Models\Referentiel;
use App\Models\RoleHasPermission;
use App\Models\Statut;
use App\Models\Transition;
use App\Models\TypeDemande;
use App\Models\Utilisateur;
use App\Services\WorkflowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowEngineTest extends TestCase
{
    private TypeDemande $typeDuplicata;
    private Circuit $circuit;
    private Etape $etape1;
    private Etape $etape2;
    private Etape $etapeFinale;
    private Transition $trans1To2;
    private Transition $trans2ToFinal;
    private Referentiel $typeDocPiece;
    private Referentiel $typePermisB;
    private Candidat $candidat;
    private Utilisateur $agentCnepc;
    private Utilisateur $agentAutre;
    private Utilisateur $adminUser;
    private Utilisateur $superviseurBypass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(AuthentikTokenMiddleware::class);

        foreach ([
            'journal_transitions',
            'transitions',
            'etapes',
            'statuts',
            'circuits',
            'paiements',
            'resultats',
            'programme_sessions',
            'pieces_justificatives',
            'documents',
            'role_has_permissions',
            'dossiers',
            'candidats',
            'personnes',
            'utilisateurs',
            'referentiels',
            'type_demandes',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('type_demandes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('referentiels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('libelle');
            $table->string('code')->nullable();
            $table->string('type_ref')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->boolean('statut')->default(true);
            $table->timestamps();
        });

        Schema::create('utilisateurs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email')->unique();
            $table->string('telephone')->nullable();
            $table->string('password');
            $table->string('role')->default('ROLE_CANDIDAT');
            $table->uuid('centre_id')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('personnes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('utilisateur_id')->nullable();
            $table->string('nom');
            $table->string('prenom')->nullable();
            $table->string('email')->nullable();
            $table->string('contact')->nullable();
            $table->string('adresse')->nullable();
            $table->timestamps();
        });

        Schema::create('candidats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('personne_id')->nullable();
            $table->string('numero_candidat')->nullable();
            $table->date('date_naissance')->nullable();
            $table->string('lieu_naissance')->nullable();
            $table->string('nip')->nullable();
            $table->string('type_piece')->nullable();
            $table->string('numero_piece')->nullable();
            $table->string('nationalite')->nullable();
            $table->string('genre')->nullable();
            $table->timestamps();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role');
            $table->json('permission')->nullable();
            $table->timestamps();
        });

        Schema::create('circuits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('parent_circuit_id')->nullable();
            $table->string('code', 100)->nullable();
            $table->string('libelle');
            $table->boolean('actif')->default(true);
            $table->string('type_circuit', 30)->default('PRINCIPAL');
            $table->string('sous_circuit_scope', 50)->nullable();
            $table->string('nom_entite')->nullable();
            $table->string('nationalite')->nullable();
            $table->string('type_permis')->nullable();
            $table->timestamps();
        });

        Schema::create('statuts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->nullable();
            $table->string('libelle');
            $table->boolean('final')->default(false);
            $table->boolean('annulable')->default(true);
            $table->timestamps();
        });

        Schema::create('etapes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('circuit_id');
            $table->string('code')->nullable();
            $table->string('libelle');
            $table->string('type_etape', 50)->nullable();
            $table->unsignedInteger('ordre')->default(0);
            $table->boolean('auto_advance')->default(false);
            $table->boolean('est_initiale')->default(false);
            $table->boolean('est_finale')->default(false);
            $table->string('statut_libelle')->nullable();
            $table->uuid('statut_id')->nullable();
            $table->json('roles')->nullable();
            $table->json('pieces')->nullable();
            $table->timestamps();

            $table->unique(['circuit_id', 'code'], 'etapes_circuit_code_unique');
        });

        Schema::create('transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('circuit_id')->nullable();
            $table->string('code')->unique();
            $table->string('libelle');
            $table->string('type', 50)->default('STANDARD');
            $table->json('condition')->nullable();
            $table->json('actions')->nullable();
            $table->uuid('source_etape_id');
            $table->uuid('cible_etape_id');
            $table->timestamps();
        });

        Schema::create('journal_transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('transition_id')->nullable();
            $table->uuid('circuit_id')->nullable();
            $table->string('model_type')->nullable();
            $table->uuid('model_id')->nullable();
            $table->string('circuit_libelle')->nullable();
            $table->timestamp('date_heure');
            $table->string('auteur');
            $table->uuid('utilisateur_id')->nullable();
            $table->string('transition_libelle')->nullable();
            $table->string('commentaire')->nullable();
            $table->string('resultat');
            $table->string('action_type', 50)->default('STANDARD');
            $table->string('statut_depart')->nullable();
            $table->uuid('etape_source_id')->nullable();
            $table->string('statut_cible')->nullable();
            $table->uuid('etape_cible_id')->nullable();
            $table->string('transition_code')->nullable();
            $table->timestamps();
        });

        Schema::create('dossiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('candidat_id')->nullable();
            $table->uuid('auto_ecole_id')->nullable();
            $table->uuid('formation_id')->nullable();
            $table->uuid('type_demande_id')->nullable();
            $table->uuid('circuit_id')->nullable();
            $table->uuid('etape_courante_id')->nullable();
            $table->string('numero')->nullable();
            $table->uuid('utilisateur_id')->nullable();
            $table->string('statut')->default('EN_ATTENTE');
            $table->json('workflow_context')->nullable();
            $table->json('commentaires')->nullable();
            $table->uuid('referenciel_id')->nullable();
            $table->string('numero_permis')->nullable();
            $table->string('numero_origine_permis')->nullable();
            $table->string('lieu_de_dobtention_du_permis')->nullable();
            $table->date('date_de_dobtention_du_permis')->nullable();
            $table->date('date_de_delivrance_du_permis')->nullable();
            $table->date('date_expiration')->nullable();
            $table->date('expiration_date')->nullable();
            $table->string('code_paiement')->nullable();
            $table->boolean('expired')->default(false);
            $table->boolean('suspended')->default(false);
            $table->date('suspended_date')->nullable();
            $table->uuid('province_id')->nullable();
            $table->uuid('centre_id')->nullable();
            $table->json('data_categorie')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->uuid('opened_by')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->dateTime('date_modification')->nullable();
            $table->timestamps();
        });

        Schema::create('pieces_justificatives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('type_document_id')->nullable();
            $table->boolean('obligatoire')->default(false);
            $table->uuid('etape_id')->nullable();
            $table->string('libelle')->nullable();
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('documentable_id');
            $table->string('documentable_type');
            $table->uuid('type_document_id')->nullable();
            $table->uuid('piece_justification_id')->nullable();
            $table->string('nom_fichier')->nullable();
            $table->string('chemin_fichier')->nullable();
            $table->string('type_mime')->nullable();
            $table->integer('taille_fichier')->nullable();
            $table->boolean('valide')->default(false);
            $table->text('commentaires')->nullable();
            $table->string('node_id_alfresco')->nullable();
            $table->timestamps();
        });

        Schema::create('programme_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('dossier_id');
            $table->timestamps();
        });

        Schema::create('resultats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('dossier_id');
            $table->string('typeExamen')->nullable();
            $table->string('statut')->nullable();
            $table->timestamp('date')->nullable();
            $table->text('commentaire')->nullable();
            $table->timestamps();
        });

        Schema::create('paiements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('dossier_id');
            $table->string('code_paiement')->nullable();
            $table->string('reference_paiement')->nullable();
            $table->decimal('montant', 10, 2)->default(0);
            $table->string('nom')->nullable();
            $table->string('prenom')->nullable();
            $table->string('statut', 30)->nullable();
            $table->timestamps();
        });

        $this->seedFixtures();
    }

    private function seedFixtures(): void
    {
        $this->typeDuplicata = TypeDemande::create(['id' => (string) Str::uuid(), 'name' => 'DUPLICATA']);
        $this->typePermisB = Referentiel::create(['id' => (string) Str::uuid(), 'libelle' => 'Catégorie B', 'code' => 'B', 'type_ref' => 'type_permis']);
        $this->typeDocPiece = Referentiel::create(['id' => (string) Str::uuid(), 'libelle' => 'Copie CNI', 'code' => 'CNI', 'type_ref' => 'type_document']);

        $this->agentCnepc = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'cnepc@test.ga',
            'password' => bcrypt('secret'),
            'role' => 'ROLE_CNEPC',
        ]);
        Personne::create([
            'id' => (string) Str::uuid(),
            'utilisateur_id' => $this->agentCnepc->id,
            'nom' => 'Ndong',
            'prenom' => 'Paul',
        ]);

        $this->agentAutre = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'auto@test.ga',
            'password' => bcrypt('secret'),
            'role' => 'ROLE_AUTO_ECOLE',
        ]);

        $this->adminUser = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'admin@test.ga',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]);

        $this->superviseurBypass = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'superviseur@test.ga',
            'password' => bcrypt('secret'),
            'role' => 'ROLE_SUPERVISEUR',
        ]);
        RoleHasPermission::create([
            'id' => (string) Str::uuid(),
            'role' => 'ROLE_SUPERVISEUR',
            'permission' => ['workflow.bypass'],
        ]);

        $p = Personne::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Mba',
            'prenom' => 'Jean',
            'email' => 'jean@test.ga',
            'contact' => '074000001',
            'adresse' => 'Libreville',
        ]);
        $this->candidat = Candidat::create([
            'id' => (string) Str::uuid(),
            'personne_id' => $p->id,
            'numero_candidat' => 'CAND-001',
            'date_naissance' => '1990-05-10',
            'lieu_naissance' => 'Libreville',
            'nationalite' => 'Gabonaise',
            'genre' => 'M',
            'type_piece' => 'CNI',
            'numero_piece' => '123456',
        ]);

        $this->circuit = Circuit::create([
            'id' => (string) Str::uuid(),
            'code' => 'DUPLICATA',
            'libelle' => 'Circuit Duplicata',
            'actif' => true,
            'type_circuit' => Circuit::TYPE_PRINCIPAL,
            'nom_entite' => 'DUPLICATA',
        ]);

        $st1 = Statut::create(['id' => (string) Str::uuid(), 'code' => 'VERIF_PIECES', 'libelle' => 'Vérification des pièces', 'final' => false, 'annulable' => true]);
        $st2 = Statut::create(['id' => (string) Str::uuid(), 'code' => 'PRET_CNEDDT', 'libelle' => 'Prêt pour CNEDDT', 'final' => false, 'annulable' => true]);
        $st3 = Statut::create(['id' => (string) Str::uuid(), 'code' => 'DOSSIER_ENVOYER', 'libelle' => Dossier::STATUT_DOSSIER_ENVOYER, 'final' => true, 'annulable' => false]);

        $this->etape1 = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'ETAPE_VERIF',
            'libelle' => 'Vérification des pièces',
            'ordre' => 1,
            'est_initiale' => true,
            'est_finale' => false,
            'statut_id' => $st1->id,
            'roles' => ['ROLE_CNEPC'],
            'pieces' => [
                ['type_document' => $this->typeDocPiece->id, 'libelle' => 'Copie CNI', 'obligatoire' => true],
            ],
        ]);

        $this->etape2 = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'ETAPE_VALIDATION',
            'libelle' => 'Validation finale avant biométrie',
            'ordre' => 2,
            'est_initiale' => false,
            'est_finale' => false,
            'statut_id' => $st2->id,
            'roles' => ['ROLE_CNEPC'],
            'pieces' => [],
        ]);

        $this->etapeFinale = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'ETAPE_FINALE_CNEDDT',
            'libelle' => 'Envoi CNEDDT édition carte',
            'ordre' => 3,
            'est_initiale' => false,
            'est_finale' => true,
            'statut_id' => $st3->id,
            'roles' => ['ROLE_CNEPC'],
            'pieces' => [],
        ]);

        $this->trans1To2 = Transition::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'T_VERIF_OK',
            'libelle' => 'Valider pièces',
            'type' => Transition::TYPE_STANDARD,
            'condition' => ['require_pieces_validated' => true],
            'source_etape_id' => $this->etape1->id,
            'cible_etape_id' => $this->etape2->id,
        ]);

        $this->trans2ToFinal = Transition::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'T_PRET_CNEDDT',
            'libelle' => 'Préparer envoi CNEDDT',
            'type' => Transition::TYPE_STANDARD,
            'source_etape_id' => $this->etape2->id,
            'cible_etape_id' => $this->etapeFinale->id,
        ]);
    }

    private function createDossier(array $overrides = []): Dossier
    {
        $dossier = Dossier::create(array_merge([
            'id' => (string) Str::uuid(),
            'candidat_id' => $this->candidat->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'referenciel_id' => $this->typePermisB->id,
            'numero_permis' => '20201B00012',
            'lieu_de_dobtention_du_permis' => 'Libreville',
            'date_de_dobtention_du_permis' => '2020-01-15',
            'date_expiration' => '2030-01-15',
            'statut' => Dossier::STATUS_PENDING,
        ], $overrides));

        app(WorkflowService::class)->initializeForNewDossier($dossier, $this->agentCnepc);

        return $dossier->fresh();
    }

    public function test_rbac_and_prerequisite_guards_enforce_server_side_workflow(): void
    {
        $dossier = $this->createDossier();

        $this->assertEquals($this->circuit->id, $dossier->circuit_id);
        $this->assertEquals($this->etape1->id, $dossier->etape_courante_id);

        // 1. Rôle non autorisé sur étape 1 -> 403
        $this->actingAs($this->agentAutre)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/transitions", [
                'transition_id' => $this->trans1To2->id,
            ])
            ->assertStatus(403);

        // 2. Rôle autorisé mais pièce obligatoire manquante -> 422
        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/transitions", [
                'transition_id' => $this->trans1To2->id,
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        // 3. Ajout pièce non validée -> 422
        $doc = Document::create([
            'id' => (string) Str::uuid(),
            'documentable_id' => $dossier->id,
            'documentable_type' => Dossier::class,
            'type_document_id' => $this->typeDocPiece->id,
            'valide' => false,
        ]);

        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/transitions", [
                'transition_id' => $this->trans1To2->id,
            ])
            ->assertStatus(422);

        // 4. Validation de la pièce -> 200 + JournalTransition avec auteur réel
        $doc->update(['valide' => true]);

        $res = $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/transitions", [
                'transition_id' => $this->trans1To2->id,
                'commentaire' => 'Pièces conformes',
            ]);

        $res->assertStatus(200);
        $dossier->refresh();
        $this->assertEquals($this->etape2->id, $dossier->etape_courante_id);
        $this->assertEquals('Validation finale avant biométrie', $res->json('workflow_state.etape_courante.libelle'));

        $this->assertDatabaseHas('journal_transitions', [
            'model_id' => $dossier->id,
            'transition_id' => $this->trans1To2->id,
            'auteur' => 'Ndong Paul',
            'commentaire' => 'Pièces conformes',
        ]);
    }

    public function test_strict_blocking_on_direct_statut_and_protected_permit_fields(): void
    {
        $dossier = $this->createDossier();

        // Agent standard tente de modifier statut directement via PUT /dossiers/{id} -> 422
        $this->actingAs($this->agentCnepc)
            ->putJson("/api/dossiers/{$dossier->id}", [
                'statut' => 'DOSSIER ENVOYER',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['statut']]);

        // Agent tente de modifier la date d'obtention du permis hors sous-circuit RENOUVELLEMENT -> 422
        $this->actingAs($this->agentCnepc)
            ->putJson("/api/dossiers/{$dossier->id}", [
                'date_de_dobtention_du_permis' => '2022-06-01',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['date_de_dobtention_du_permis']]);

        // Modification d'identité candidat hors sous-circuit MISE_A_JOUR -> 422
        $this->actingAs($this->agentCnepc)
            ->putJson("/api/candidats/{$this->candidat->id}", [
                'lieu_naissance' => 'Port-Gentil',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['lieu_naissance']]);
    }

    public function test_bypass_role_can_override_step_and_statut_with_audit_trail(): void
    {
        $dossier = $this->createDossier();

        // Agent standard interdit sur /override -> 403
        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/override", [
                'target_etape_id' => $this->etapeFinale->id,
                'commentaire' => 'Tentative non autorisée',
            ])
            ->assertStatus(403);

        // Rôle avec permission workflow.bypass (ROLE_SUPERVISEUR) -> 200 + trace BYPASS_ADMIN
        $res = $this->actingAs($this->superviseurBypass)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/override", [
                'target_etape_id' => $this->etapeFinale->id,
                'commentaire' => 'Déblocage urgence superviseur',
            ]);

        $res->assertStatus(200);
        $dossier->refresh();
        $this->assertEquals($this->etapeFinale->id, $dossier->etape_courante_id);
        $this->assertEquals(Dossier::STATUT_DOSSIER_ENVOYER, $dossier->statut);

        $this->assertDatabaseHas('journal_transitions', [
            'model_id' => $dossier->id,
            'action_type' => 'BYPASS_ADMIN',
            'transition_code' => 'BYPASS_ADMIN',
            'commentaire' => 'Déblocage urgence superviseur',
        ]);
    }

    public function test_finalisation_cneddt_requires_final_step_and_updates_status_only_on_cneddt_success(): void
    {
        Mail::fake();
        $dossier = $this->createDossier();

        // Config CNEDDT simulée
        config()->set('services.cneddt_api.url', 'https://cneddt.example.test/api/dossiers');
        config()->set('services.cneddt_api.key', 'test-api-key');

        // 1. Impossible de finaliser depuis l'étape 1 -> 422
        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/finaliser-cneddt", [])
            ->assertStatus(422);

        // Avancer le dossier jusqu'à l'étape finale via admin override pour le scénario
        $this->actingAs($this->adminUser)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/override", [
                'target_etape_id' => $this->etapeFinale->id,
                'commentaire' => 'Placement étape finale',
            ])
            ->assertStatus(200);
        // Remettre statut à Prêt pour CNEDDT comme avant transfert CNEDDT effectif
        Dossier::whereKey($dossier->id)->update(['statut' => 'Prêt pour CNEDDT']);

        // 1bis. Sans paiement confirmé -> HTTP 420
        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/finaliser-cneddt", [])
            ->assertStatus(420);

        // Enregistrer un paiement confirmé correspondant au titulaire Mba Jean
        Paiement::create([
            'dossier_id' => $dossier->id,
            'code_paiement' => $dossier->code_paiement ?? 'PAY00001',
            'reference_paiement' => 'MOOV-OK-001',
            'montant' => 25000,
            'nom' => 'Mba',
            'prenom' => 'Jean',
            'statut' => Paiement::STATUT_PAYER,
        ]);

        // 2 & 3. Séquence CNEDDT : échec (500) -> dossier bloqué, puis succès (201) -> DOSSIER ENVOYER + trace
        Http::fake([
            'https://cneddt.example.test/*' => Http::sequence()
                ->push(['success' => false, 'message' => 'CNEDDT indisponible'], 500)
                ->push([
                    'success' => true,
                    'code' => 201,
                    'message' => 'Créé',
                    'data' => ['uuid' => 'cneddt-uuid-1', 'cashier_short_code' => 'XYZ99'],
                ], 201),
        ]);

        $failRes = $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/finaliser-cneddt", []);

        $failRes->assertStatus(422);
        $this->assertNotEquals(Dossier::STATUT_DOSSIER_ENVOYER, $dossier->fresh()->statut);

        $okRes = $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier->id}/workflow/finaliser-cneddt", [
                'commentaire' => 'Envoi validé pour édition',
            ]);

        $okRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.statut', Dossier::STATUT_DOSSIER_ENVOYER);

        $this->assertEquals(Dossier::STATUT_DOSSIER_ENVOYER, $dossier->fresh()->statut);
        $this->assertDatabaseHas('journal_transitions', [
            'model_id' => $dossier->id,
            'action_type' => 'CNEDDT_TRANSFER',
            'statut_cible' => Dossier::STATUT_DOSSIER_ENVOYER,
            'auteur' => 'Ndong Paul',
        ]);
    }

    public function test_paiement_tracking_lifecycle_420_lock_and_admin_bypass_non_payer(): void
    {
        config()->set('services.cneddt_api.url', 'https://cneddt.example.test/api/dossiers');
        config()->set('services.cneddt_api.key', 'test-api-key');

        // Circuit avec étape PAIEMENT marquée EN_ATTENTE_PAIEMENT
        $this->etapeFinale->update(['ordre' => 30]);
        $stPay = Statut::create(['id' => (string) Str::uuid(), 'code' => 'EN_ATTENTE_PAIEMENT', 'libelle' => 'EN_ATTENTE_PAIEMENT', 'final' => false, 'annulable' => true]);
        $etapePay = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'PAIEMENT',
            'libelle' => 'Paiement',
            'type_etape' => Etape::TYPE_PAIEMENT,
            'ordre' => 25,
            'statut_id' => $stPay->id,
            'statut_libelle' => 'EN_ATTENTE_PAIEMENT',
            'roles' => ['ROLE_CNEPC'],
            'pieces' => [],
        ]);
        $transToPay = Transition::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'T_TO_PAY',
            'libelle' => 'Vers paiement',
            'type' => Transition::TYPE_STANDARD,
            'condition' => ['require_pieces_validated' => false],
            'source_etape_id' => $this->etape2->id,
            'cible_etape_id' => $etapePay->id,
        ]);

        // 1. Entrée en EN_ATTENTE_PAIEMENT -> première écriture `non payer` dans paiements
        $dossier1 = $this->createDossier();
        $dossier1->update([
            'etape_courante_id' => $this->etape2->id,
            'statut' => 'Prêt pour paiement',
        ]);
        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossier1->id}/workflow/transitions", [
                'transition_id' => $transToPay->id,
            ])
            ->assertStatus(200);

        $dossier1->refresh();
        $this->assertSame('EN_ATTENTE_PAIEMENT', $dossier1->statut);
        $this->assertNotEmpty($dossier1->code_paiement);

        $this->assertDatabaseHas('paiements', [
            'dossier_id' => $dossier1->id,
            'code_paiement' => $dossier1->code_paiement,
            'reference_paiement' => 'ATTENTE-' . $dossier1->code_paiement,
            'nom' => 'Mba',
            'prenom' => 'Jean',
            'statut' => Paiement::STATUT_NON_PAYER,
        ]);

        // Confirmation paiement -> passe la mention à `payer`
        $historique = app(\App\Services\PaiementHistoriqueService::class);
        $paid = $historique->creerPaiement([
            'dossier_id' => $dossier1->id,
            'code_paiement' => $dossier1->code_paiement,
            'reference_paiement' => 'PAYNALA-CONF-001',
            'montant' => 25000,
            'nom' => 'Mba',
            'prenom' => 'Jean',
        ]);
        $this->assertSame(Paiement::STATUT_PAYER, $paid->statut);
        $this->assertDatabaseHas('paiements', [
            'dossier_id' => $dossier1->id,
            'reference_paiement' => 'PAYNALA-CONF-001',
            'statut' => Paiement::STATUT_PAYER,
        ]);

        // 2. Paiement confirmé sous un autre nom -> bloqué à 420 avant envoi CNEDDT
        $dossierMismatch = $this->createDossier();
        $dossierMismatch->update([
            'etape_courante_id' => $this->etapeFinale->id,
            'statut' => 'Prêt pour CNEDDT',
        ]);
        Paiement::create([
            'dossier_id' => $dossierMismatch->id,
            'code_paiement' => $dossierMismatch->code_paiement ?? 'MIS00001',
            'reference_paiement' => 'REF-OTHER-NAME',
            'montant' => 25000,
            'nom' => 'AUTRE_PERSONNE',
            'prenom' => 'Inconnu',
            'statut' => Paiement::STATUT_PAYER,
        ]);

        $this->actingAs($this->agentCnepc)
            ->postJson("/api/dossiers/{$dossierMismatch->id}/workflow/finaliser-cneddt", [])
            ->assertStatus(420);

        $this->actingAs($this->agentCnepc)
            ->postJson('/api/dossiers/transfert', [
                'dossier_id' => $dossierMismatch->id,
                'type_demande_id' => $this->typeDuplicata->id,
            ])
            ->assertStatus(420);

        // 3. Bypass admin (`bypass_payment: true`) sur étape PAIEMENT -> passe l'étape ET écrit `non payer`
        $transPayToFinal = Transition::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->circuit->id,
            'code' => 'T_PAY_TO_FINAL',
            'libelle' => 'Valider paiement',
            'type' => Transition::TYPE_STANDARD,
            'condition' => ['require_payment' => true, 'require_pieces_validated' => false],
            'source_etape_id' => $etapePay->id,
            'cible_etape_id' => $this->etapeFinale->id,
        ]);

        $dossierStepBypass = $this->createDossier();
        $dossierStepBypass->update([
            'etape_courante_id' => $etapePay->id,
            'statut' => 'EN_ATTENTE_PAIEMENT',
        ]);

        // Sans paiement ni bypass -> 422
        $this->actingAs($this->adminUser)
            ->postJson("/api/dossiers/{$dossierStepBypass->id}/workflow/transitions", [
                'transition_id' => $transPayToFinal->id,
            ])
            ->assertStatus(422);

        // Avec bypass_payment: true par admin -> 200 et ligne `non payer` conservée
        $this->actingAs($this->adminUser)
            ->postJson("/api/dossiers/{$dossierStepBypass->id}/workflow/transitions", [
                'transition_id' => $transPayToFinal->id,
                'bypass_payment' => true,
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('paiements', [
            'dossier_id' => $dossierStepBypass->id,
            'statut' => Paiement::STATUT_NON_PAYER,
        ]);

        // 4. Bypass admin (`force_bypass: true`) sur /finaliser-cneddt -> écrit la ligne `non payer` dans paiements et laisse passer vers CNEDDT
        Http::fake([
            'https://cneddt.example.test/*' => Http::response([
                'success' => true,
                'code' => 201,
                'message' => 'Créé via bypass',
                'data' => ['uuid' => 'cneddt-bypass-1', 'cashier_short_code' => 'BYP99'],
            ], 201),
        ]);

        $dossierBypass = $this->createDossier();
        $this->actingAs($this->adminUser)
            ->postJson("/api/dossiers/{$dossierBypass->id}/workflow/finaliser-cneddt", [
                'force_bypass' => true,
                'commentaire' => 'Exonération admin',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.statut', Dossier::STATUT_DOSSIER_ENVOYER);

        $this->assertDatabaseHas('paiements', [
            'dossier_id' => $dossierBypass->id,
            'statut' => Paiement::STATUT_NON_PAYER,
            'nom' => 'Mba',
            'prenom' => 'Jean',
        ]);
    }
}
