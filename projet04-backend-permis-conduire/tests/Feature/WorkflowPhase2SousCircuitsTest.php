<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthentikTokenMiddleware;
use App\Models\Candidat;
use App\Models\Circuit;
use App\Models\Document;
use App\Models\Dossier;
use App\Models\Etape;
use App\Models\FormationAutoEcole;
use App\Models\JournalTransition;
use App\Models\Personne;
use App\Models\Referentiel;
use App\Models\Statut;
use App\Models\Transition;
use App\Models\TypeDemande;
use App\Models\Utilisateur;
use App\Services\WorkflowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowPhase2SousCircuitsTest extends TestCase
{
    private TypeDemande $typeDuplicata;
    private Circuit $principal;
    private Etape $etapeSelection;
    private Etape $etapePaiement;
    private Etape $etapeFinale;
    private Circuit $subMiseAJour;
    private Etape $etapeMaj;
    private Circuit $subRenouvellement;
    private Etape $etapeRen;
    private Referentiel $tarifMaj;
    private Referentiel $tarifRen;
    private FormationAutoEcole $formation;
    private Utilisateur $enregistreur;
    private Utilisateur $archivage;
    private Utilisateur $agentCnepc;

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
            'formation_auto_ecoles',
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
            $table->decimal('montant', 12, 2)->nullable();
            $table->uuid('parent_id')->nullable();
            $table->string('statut')->default('ACTIF');
            $table->timestamps();
        });

        Schema::create('utilisateurs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('role')->default('agent');
            $table->string('centre_id')->nullable();
            $table->timestamps();
        });

        Schema::create('personnes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('utilisateur_id')->nullable();
            $table->string('nom');
            $table->string('prenom');
            $table->string('email')->nullable();
            $table->string('contact')->nullable();
            $table->string('adresse')->nullable();
            $table->timestamps();
        });

        Schema::create('candidats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('personne_id');
            $table->string('numero_candidat')->nullable();
            $table->date('date_naissance')->nullable();
            $table->string('lieu_naissance')->nullable();
            $table->string('nationalite')->nullable();
            $table->timestamps();
        });

        Schema::create('formation_auto_ecoles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->decimal('montant', 12, 2)->default(0);
            $table->uuid('type_permis_id')->nullable();
            $table->timestamps();
        });

        Schema::create('circuits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('parent_circuit_id')->nullable();
            $table->string('code')->nullable();
            $table->string('libelle');
            $table->boolean('actif')->default(true);
            $table->string('type_circuit')->default('PRINCIPAL');
            $table->string('sous_circuit_scope')->nullable();
            $table->string('nom_entite');
            $table->string('nationalite')->nullable();
            $table->string('type_permis')->nullable();
            $table->timestamps();
        });

        Schema::create('statuts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->nullable();
            $table->string('libelle');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('etapes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('circuit_id');
            $table->uuid('statut_id')->nullable();
            $table->string('code')->nullable();
            $table->string('libelle');
            $table->string('type_etape', 50)->nullable();
            $table->string('statut_libelle')->nullable();
            $table->integer('ordre')->default(0);
            $table->boolean('auto_advance')->default(false);
            $table->boolean('est_initiale')->default(false);
            $table->boolean('est_finale')->default(false);
            $table->json('roles')->nullable();
            $table->json('pieces')->nullable();
            $table->timestamps();

            $table->unique(['circuit_id', 'code'], 'etapes_circuit_code_unique');
        });

        Schema::create('transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('circuit_id');
            $table->uuid('source_etape_id');
            $table->uuid('cible_etape_id');
            $table->string('code');
            $table->string('libelle');
            $table->string('type')->default('STANDARD');
            $table->json('condition')->nullable();
            $table->json('actions')->nullable();
            $table->timestamps();
        });

        Schema::create('dossiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero')->nullable();
            $table->uuid('candidat_id');
            $table->uuid('auto_ecole_id')->nullable();
            $table->uuid('formation_id')->nullable();
            $table->uuid('type_demande_id')->nullable();
            $table->uuid('referenciel_id')->nullable();
            $table->uuid('province_id')->nullable();
            $table->uuid('centre_id')->nullable();
            $table->uuid('circuit_id')->nullable();
            $table->uuid('etape_courante_id')->nullable();
            $table->string('statut')->default('EN_ATTENTE');
            $table->json('workflow_context')->nullable();
            $table->json('commentaires')->nullable();
            $table->json('data_categorie')->nullable();
            $table->string('code_paiement')->nullable();
            $table->string('numero_permis')->nullable();
            $table->date('date_de_delivrance_du_permis')->nullable();
            $table->date('date_expiration')->nullable();
            $table->date('expiration_date')->nullable();
            $table->boolean('expired')->default(false);
            $table->timestamp('date_creation')->nullable();
            $table->timestamp('date_modification')->nullable();
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('documentable_id')->nullable();
            $table->string('documentable_type')->nullable();
            $table->string('nom_fichier')->nullable();
            $table->string('chemin_fichier')->nullable();
            $table->boolean('valide')->default(false);
            $table->uuid('type_document_id')->nullable();
            $table->uuid('piece_justification_id')->nullable();
            $table->timestamps();
        });

        Schema::create('pieces_justificatives', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('libelle')->nullable();
            $table->uuid('type_document_id')->nullable();
            $table->timestamps();
        });

        Schema::create('paiements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('dossier_id');
            $table->decimal('montant', 12, 2)->default(0);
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
            $table->date('date')->nullable();
            $table->timestamps();
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('role');
            $table->string('permission');
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });

        Schema::create('journal_transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('transition_id')->nullable();
            $table->uuid('circuit_id')->nullable();
            $table->string('circuit_libelle')->nullable();
            $table->string('model_type')->nullable();
            $table->uuid('model_id')->nullable();
            $table->string('transition_code')->nullable();
            $table->string('transition_libelle')->nullable();
            $table->timestamp('date_heure')->nullable();
            $table->string('auteur')->nullable();
            $table->uuid('utilisateur_id')->nullable();
            $table->text('commentaire')->nullable();
            $table->string('resultat')->nullable();
            $table->string('action_type')->nullable();
            $table->string('statut_depart')->nullable();
            $table->uuid('etape_source_id')->nullable();
            $table->string('statut_cible')->nullable();
            $table->uuid('etape_cible_id')->nullable();
            $table->timestamps();
        });

        $this->typeDuplicata = TypeDemande::create(['id' => (string) Str::uuid(), 'name' => 'DUPLICATA']);

        $permisRef = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_permis',
            'code' => 'B',
            'libelle' => 'Permis B',
            'montant' => 50000,
            'statut' => 'ACTIF',
        ]);

        $this->formation = FormationAutoEcole::create([
            'id' => (string) Str::uuid(),
            'type_permis_id' => $permisRef->id,
            'montant' => 150000,
        ]);

        $this->tarifMaj = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'tarif_sous_circuit',
            'code' => 'MISE_A_JOUR',
            'libelle' => 'Tarif Mise à jour identité',
            'montant' => 15000,
            'statut' => 'ACTIF',
        ]);

        $this->tarifRen = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'tarif_sous_circuit',
            'code' => 'RENOUVELLEMENT',
            'libelle' => 'Tarif Renouvellement permis',
            'montant' => 25000,
            'statut' => 'ACTIF',
        ]);

        $this->principal = Circuit::create([
            'id' => (string) Str::uuid(),
            'code' => 'CIRCUIT_DUPLICATA',
            'libelle' => 'Circuit Principal Duplicata',
            'actif' => true,
            'type_circuit' => Circuit::TYPE_PRINCIPAL,
            'nom_entite' => 'DUPLICATA',
        ]);

        $this->etapeSelection = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->principal->id,
            'code' => 'SEL-SC-01',
            'libelle' => 'Sélection des sous-circuits',
            'statut_libelle' => 'SELECTION_SOUS_CIRCUITS',
            'ordre' => 1,
            'est_initiale' => true,
            'roles' => ['ROLE_AGENT', 'ROLE_CNEPC', 'ROLE_ENREGISTREUR'],
        ]);

        $this->etapePaiement = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->principal->id,
            'code' => 'PAY-01',
            'libelle' => 'Paiement des frais',
            'statut_libelle' => 'EN_ATTENTE_PAIEMENT',
            'ordre' => 2,
            'roles' => ['ROLE_AGENT', 'ROLE_CNEPC', 'ROLE_ARCHIVAGE'],
        ]);

        $this->etapeFinale = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->principal->id,
            'code' => 'VAL-FIN',
            'libelle' => 'Validation finale CNEDDT',
            'statut_libelle' => 'PRET_CNEDDT',
            'ordre' => 3,
            'est_finale' => true,
            'roles' => ['ROLE_AGENT', 'ROLE_CNEPC'],
        ]);

        $this->subMiseAJour = Circuit::create([
            'id' => (string) Str::uuid(),
            'parent_circuit_id' => $this->principal->id,
            'code' => 'SC_MAJ',
            'libelle' => 'Sous-circuit Mise à jour',
            'actif' => true,
            'type_circuit' => Circuit::TYPE_SOUS_CIRCUIT,
            'sous_circuit_scope' => 'MISE_A_JOUR',
            'nom_entite' => 'DUPLICATA',
        ]);

        $this->etapeMaj = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->subMiseAJour->id,
            'code' => 'MAJ-IDENTITE',
            'libelle' => 'Mise à jour identité usager',
            'statut_libelle' => 'SOUS_CIRCUIT_MISE_A_JOUR',
            'ordre' => 1,
            'est_initiale' => true,
            'est_finale' => true,
            'roles' => ['ROLE_AGENT'], // délibérément sans ROLE_ENREGISTREUR pour tester la règle d'habilitation sous-circuit
        ]);

        $this->subRenouvellement = Circuit::create([
            'id' => (string) Str::uuid(),
            'parent_circuit_id' => $this->principal->id,
            'code' => 'SC_REN',
            'libelle' => 'Sous-circuit Renouvellement',
            'actif' => true,
            'type_circuit' => Circuit::TYPE_SOUS_CIRCUIT,
            'sous_circuit_scope' => 'RENOUVELLEMENT',
            'nom_entite' => 'DUPLICATA',
        ]);

        $this->etapeRen = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->subRenouvellement->id,
            'code' => 'REN-PERMIS',
            'libelle' => 'Renouvellement catégories permis',
            'statut_libelle' => 'SOUS_CIRCUIT_RENOUVELLEMENT',
            'ordre' => 1,
            'est_initiale' => true,
            'est_finale' => true,
            'roles' => ['ROLE_AGENT'],
        ]);

        $this->enregistreur = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'enregistreur@test.ga',
            'role' => 'ROLE_ENREGISTREUR',
        ]);
        $this->archivage = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'archivage@test.ga',
            'role' => 'ROLE_ARCHIVAGE',
        ]);
        $this->agentCnepc = Utilisateur::create([
            'id' => (string) Str::uuid(),
            'email' => 'cnepc@test.ga',
            'role' => 'ROLE_CNEPC',
        ]);
    }

    private function createDossier(string $dateNaissance, array $dataCategorie): Dossier
    {
        $personne = Personne::create([
            'id' => (string) Str::uuid(),
            'nom' => 'NDONG',
            'prenom' => 'Jean',
        ]);

        $candidat = Candidat::create([
            'id' => (string) Str::uuid(),
            'personne_id' => $personne->id,
            'numero_candidat' => 'CAND-' . rand(1000, 9999),
            'date_naissance' => $dateNaissance,
            'lieu_naissance' => 'Libreville',
            'nationalite' => 'Gabonaise',
        ]);

        $dossier = Dossier::create([
            'id' => (string) Str::uuid(),
            'numero' => 'DOS-' . rand(1000, 9999),
            'candidat_id' => $candidat->id,
            'formation_id' => $this->formation->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'circuit_id' => $this->principal->id,
            'etape_courante_id' => $this->etapeSelection->id,
            'statut' => 'EN_ATTENTE',
            'data_categorie' => $dataCategorie,
        ]);

        app(WorkflowService::class)->initializeForNewDossier($dossier, $this->agentCnepc);

        return $dossier->fresh();
    }

    public function test_integrer_plusieurs_sous_circuits_met_a_jour_timeline_et_facture_cumulee(): void
    {
        $dossier = $this->createDossier('1990-05-10', [['classe' => 'C']]);

        $resp = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subMiseAJour->id, $this->subRenouvellement->id]]
        );

        $resp->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('workflow_state.etape_courante.id', $this->etapeMaj->id)
            ->assertJsonPath('workflow_state.etape_courante.view_key', 'MISE_A_JOUR')
            ->assertJsonPath('workflow_state.facture', null)
            ->assertJsonPath('workflow_state.unlocked_field_groups.identity', true);

        // Sous-circuits sélectionnés (MISE_A_JOUR + RENOUVELLEMENT sur C uniquement, sans catégorie 10 ans) -> frais de base = 0
        $facture = app(WorkflowService::class)->calculerFacture($dossier->fresh());
        $this->assertSame(0.0, (float) $facture['base_montant']);
        $this->assertSame(40000.0, (float) $facture['sous_circuits_montant']);
        $this->assertSame(40000.0, (float) $facture['total_montant']);

        // Simule l'arrivée à l'étape paiement en statut EN_ATTENTE_PAIEMENT -> facture devient visible dans workflow-state
        $dossierFresh = $dossier->fresh();
        $dossierFresh->update([
            'etape_courante_id' => $this->etapePaiement->id,
            'statut' => 'EN_ATTENTE_PAIEMENT',
        ]);
        $statePay = $this->actingAs($this->enregistreur)->getJson("/api/dossiers/{$dossier->id}/workflow-state");
        $statePay->assertStatus(200)
            ->assertJsonPath('data.facture.base_montant', 0)
            ->assertJsonPath('data.facture.sous_circuits_montant', 40000)
            ->assertJsonPath('data.facture.total_montant', 40000);

        // Si le renouvellement concerne aussi une catégorie de 10 ans expirée -> frais de base pris en compte depuis le référentiel choisi
        $permisCRef = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_permis',
            'code' => 'C',
            'libelle' => 'Permis C',
            'montant' => 20000,
            'statut' => 'ACTIF',
        ]);
        $dossierFresh->update([
            'referenciel_id' => $permisCRef->id,
            'data_categorie' => [
                ['classe' => 'C', 'jusqu_au' => '2024-01-01'],
                ['classe' => 'B', 'jusqu_au' => '2020-01-01'],
            ],
        ]);
        $statePayC = $this->actingAs($this->enregistreur)->getJson("/api/dossiers/{$dossier->id}/workflow-state");
        $statePayC->assertStatus(200)
            ->assertJsonPath('data.facture.base_montant', 20000)
            ->assertJsonPath('data.facture.sous_circuits_montant', 40000)
            ->assertJsonPath('data.facture.total_montant', 60000);

        // Vérifie que PaiementHistoriqueService::resolveMontantForDossier (utilisé par Moov) aligne le montant total
        $this->assertSame(
            60000.0,
            app(\App\Services\PaiementHistoriqueService::class)->resolveMontantForDossier($dossierFresh->fresh())
        );

        $effectiveCodes = collect($resp->json('workflow_state.effective_etapes'))->pluck('code')->all();
        $this->assertSame(['SEL-SC-01', 'MAJ-IDENTITE', 'REN-PERMIS', 'PAY-01', 'VAL-FIN'], $effectiveCodes);
    }

    public function test_integrer_aucun_sous_circuit_passe_directement_au_paiement(): void
    {
        $this->etapePaiement->update(['statut_libelle' => 'PAIEMENT DE FRAIS DE DOSSIER']);
        $dossier = $this->createDossier('1990-05-10', [['classe' => 'B']]);

        $resp = $this->actingAs($this->agentCnepc)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => []]
        );

        $resp->assertStatus(200)
            ->assertJsonPath('workflow_state.etape_courante.id', $this->etapePaiement->id)
            ->assertJsonPath('workflow_state.statut', 'EN_ATTENTE_PAIEMENT')
            ->assertJsonPath('workflow_state.facture.base_montant', 50000)
            ->assertJsonPath('workflow_state.facture.sous_circuits_montant', 0)
            ->assertJsonPath('workflow_state.facture.total_montant', 50000);

        $dossierFresh = $dossier->fresh();
        $this->assertSame('EN_ATTENTE_PAIEMENT', $dossierFresh->statut);
        $this->assertNotEmpty($dossierFresh->code_paiement);
        $this->assertArrayNotHasKey('facture', $dossierFresh->workflow_context ?? []);
    }

    public function test_mise_a_jour_exige_piece_justificative_et_trace_par_enregistreur(): void
    {
        $dossier = $this->createDossier('1990-05-10', [['classe' => 'C']]);

        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subMiseAJour->id]]
        )->assertStatus(200);

        // Sans commentaire -> 422
        $fail = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/mise-a-jour",
            ['nom' => 'OBIANG', 'prenom' => 'Paul']
        );
        $fail->assertStatus(422);

        // Avec commentaire obligatoire (sans pièce justificative requise) -> succès, audit avant/après, avance à PAY-01
        $ok = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/mise-a-jour",
            [
                'nom' => 'OBIANG',
                'lieu_naissance' => 'Port-Gentil',
                'commentaire' => 'Correction suite à la vérification de l’acte de naissance',
            ]
        );

        $ok->assertStatus(200)
            ->assertJsonPath('changes.nom.avant', 'NDONG')
            ->assertJsonPath('changes.nom.apres', 'OBIANG')
            ->assertJsonPath('changes.lieu_naissance.avant', 'Libreville')
            ->assertJsonPath('changes.lieu_naissance.apres', 'Port-Gentil')
            ->assertJsonPath('workflow_state.etape_courante.id', $this->etapePaiement->id);

        $dossierFresh = $dossier->fresh(['candidat.personne']);
        $this->assertSame('OBIANG', $dossierFresh->candidat->personne->nom);
        $this->assertSame('Port-Gentil', $dossierFresh->candidat->lieu_naissance);
        $this->assertNotEmpty(data_get($dossierFresh->workflow_context, 'mise_a_jour_audits'));
        $this->assertTrue(
            JournalTransition::where('model_id', $dossier->id)
                ->where('action_type', 'MISE_A_JOUR_IDENTITE')
                ->exists()
        );
    }

    public function test_renouvellement_verifie_categories_et_calcule_durees_selon_age(): void
    {
        // Usager de 35 ans (< 60 ans) avec C, D, B (jusqu_au null = non expiré), A (futur = non expiré) et E (expiré)
        $dossierJeune = $this->createDossier('1991-01-15', [
            ['classe' => 'C', 'jusqu_au' => '2023-04-10'],
            ['classe' => 'D', 'jusqu_au' => '2023-04-10'],
            ['classe' => 'B', 'jusqu_au' => null],
            ['classe' => 'A', 'jusqu_au' => '2030-01-01'],
            ['classe' => 'E', 'jusqu_au' => '2023-04-10'],
        ]);

        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossierJeune->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subRenouvellement->id]]
        )->assertStatus(200);

        // Catégorie 10 ans non expirée (B sans date ou A future) -> rejet 422
        $this->actingAs($this->archivage)->postJson(
            "/api/dossiers/{$dossierJeune->id}/workflow/renouvellement",
            ['categories' => ['B'], 'date_renouvellement' => '2026-06-01']
        )->assertStatus(422);

        $this->actingAs($this->archivage)->postJson(
            "/api/dossiers/{$dossierJeune->id}/workflow/renouvellement",
            ['categories' => ['A'], 'date_renouvellement' => '2026-06-01']
        )->assertStatus(422);

        // Sans categories explicite -> sélectionne C, D (+5 ans même expiration) et E expiré (+10 ans) uniquement
        $okJeune = $this->actingAs($this->archivage)->postJson(
            "/api/dossiers/{$dossierJeune->id}/workflow/renouvellement",
            ['date_renouvellement' => '2026-06-01']
        );
        $okJeune->assertStatus(200)
            ->assertJsonCount(3, 'renewals')
            ->assertJsonPath('renewals.0.categorie', 'C')
            ->assertJsonPath('renewals.0.duree_ans', 5)
            ->assertJsonPath('renewals.0.nouvelle_date_expiration', '2031-06-01')
            ->assertJsonPath('renewals.1.categorie', 'D')
            ->assertJsonPath('renewals.1.duree_ans', 5)
            ->assertJsonPath('renewals.1.nouvelle_date_expiration', '2031-06-01')
            ->assertJsonPath('renewals.2.categorie', 'E')
            ->assertJsonPath('renewals.2.duree_ans', 10)
            ->assertJsonPath('renewals.2.nouvelle_date_expiration', '2036-06-01')
            ->assertJsonPath('workflow_state.etape_courante.id', $this->etapePaiement->id);

        // B et A non expirés ne doivent pas avoir été renouvelés, E doit avoir jusqu_au mis à jour
        $dossierJeuneFresh = $dossierJeune->fresh();
        $bRow = collect($dossierJeuneFresh->data_categorie)->firstWhere('classe', 'B');
        $aRow = collect($dossierJeuneFresh->data_categorie)->firstWhere('classe', 'A');
        $eRow = collect($dossierJeuneFresh->data_categorie)->firstWhere('classe', 'E');
        $this->assertArrayNotHasKey('date_expiration', $bRow);
        $this->assertArrayNotHasKey('date_expiration', $aRow);
        $this->assertSame('2036-06-01', $eRow['jusqu_au'] ?? null);

        // Tarifs par catégorie dans référentiels : RENOUVELLEMENT_C, RENOUVELLEMENT_D, RENOUVELLEMENT_E
        Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'tarif_sous_circuit',
            'code' => 'RENOUVELLEMENT_C',
            'libelle' => 'Tarif Renouvellement C',
            'montant' => 15000,
            'statut' => 'ACTIF',
        ]);
        Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'tarif_sous_circuit',
            'code' => 'RENOUVELLEMENT_D',
            'libelle' => 'Tarif Renouvellement D',
            'montant' => 20000,
            'statut' => 'ACTIF',
        ]);
        Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'tarif_sous_circuit',
            'code' => 'RENOUVELLEMENT_E',
            'libelle' => 'Tarif Renouvellement E',
            'montant' => 12000,
            'statut' => 'ACTIF',
        ]);
        \Illuminate\Support\Facades\Cache::tags(['referentiels'])->flush();

        $factureTroisCats = app(WorkflowService::class)->calculerFacture($dossierJeuneFresh);
        $this->assertSame(50000.0, (float) $factureTroisCats['base_montant']);
        $this->assertSame(35000.0, (float) $factureTroisCats['sous_circuits_montant']);
        $this->assertSame(85000.0, (float) $factureTroisCats['total_montant']);

        // Cas 10 ans expiré seul (sans C/D) + MISE_A_JOUR -> tarif de base (50000) + REN (0) + MAJ (15000) = 65000
        $dossierBExpireSeul = $this->createDossier('1990-01-15', [['classe' => 'B', 'jusqu_au' => '2020-01-01']]);
        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossierBExpireSeul->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subMiseAJour->id, $this->subRenouvellement->id]]
        )->assertStatus(200);
        $factureBSeul = app(WorkflowService::class)->calculerFacture($dossierBExpireSeul->fresh());
        $this->assertSame(50000.0, (float) $factureBSeul['base_montant']);
        $this->assertSame(15000.0, (float) $factureBSeul['sous_circuits_montant']);
        $this->assertSame(65000.0, (float) $factureBSeul['total_montant']);

        // Usager de 62 ans (>= 60 ans) avec D et B expiré -> D = +1 an, B = +10 ans
        $dossierSenior = $this->createDossier('1964-01-15', [
            ['classe' => 'D', 'jusqu_au' => '2025-01-01'],
            ['classe' => 'B', 'jusqu_au' => '2020-01-01'],
        ]);

        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossierSenior->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subRenouvellement->id]]
        )->assertStatus(200);

        $okSenior = $this->actingAs($this->archivage)->postJson(
            "/api/dossiers/{$dossierSenior->id}/workflow/renouvellement",
            ['categories' => ['D', 'B'], 'date_renouvellement' => '2026-06-01']
        );
        $okSenior->assertStatus(200)
            ->assertJsonCount(2, 'renewals')
            ->assertJsonPath('renewals.0.categorie', 'D')
            ->assertJsonPath('renewals.0.duree_ans', 1)
            ->assertJsonPath('renewals.0.nouvelle_date_expiration', '2027-06-01')
            ->assertJsonPath('renewals.1.categorie', 'B')
            ->assertJsonPath('renewals.1.duree_ans', 10)
            ->assertJsonPath('renewals.1.nouvelle_date_expiration', '2036-06-01');

        // Usager avec uniquement B non expiré (sans C/D) -> rejet 422
        $dossierBNonExpire = $this->createDossier('1990-01-15', [['classe' => 'B', 'jusqu_au' => null]]);
        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossierBNonExpire->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subRenouvellement->id]]
        )->assertStatus(200);
        $this->actingAs($this->archivage)->postJson(
            "/api/dossiers/{$dossierBNonExpire->id}/workflow/renouvellement",
            ['date_renouvellement' => '2026-06-01']
        )->assertStatus(422);
    }

    public function test_selection_sous_circuits_comme_etape_intermediaire_insere_les_sous_circuits_apres_elle(): void
    {
        // Réordonne : Etape 1 = Réception/Complétion -> Etape 2 = Sélection sous-circuits -> Etape 3 = Paiement -> Etape 4 = Final
        $etapeReception = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->principal->id,
            'code' => 'CD-001',
            'libelle' => 'Complétion de dossier',
            'statut_libelle' => 'COMPLETION DE DOSSIER',
            'ordre' => 1,
            'est_initiale' => true,
            'roles' => ['ROLE_ENREGISTREUR'],
        ]);
        $this->etapeSelection->update(['ordre' => 2, 'est_initiale' => false]);
        $this->etapePaiement->update(['ordre' => 3]);
        $this->etapeFinale->update(['ordre' => 4]);

        $dossier = $this->createDossier('1990-05-10', [['classe' => 'C']]);
        $dossier->update(['etape_courante_id' => $etapeReception->id]);

        $state1 = $this->actingAs($this->enregistreur)->getJson("/api/dossiers/{$dossier->id}/workflow-state");
        $state1->assertStatus(200)
            ->assertJsonPath('data.etape_courante.code', 'CD-001')
            ->assertJsonPath('data.etape_courante.view_key', 'STANDARD');

        // Passe de CD-001 à l'étape intermédiaire SEL-SC-01
        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/transitions",
            []
        )->assertStatus(200)
            ->assertJsonPath('workflow_state.etape_courante.code', 'SEL-SC-01')
            ->assertJsonPath('workflow_state.etape_courante.view_key', 'SELECTION_SOUS_CIRCUITS');

        // Intègre SC_MAJ à l'étape intermédiaire -> SC_MAJ s'insère entre SEL-SC-01 et PAY-01
        $integ = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subMiseAJour->id]]
        );
        $integ->assertStatus(200)
            ->assertJsonPath('workflow_state.etape_courante.code', 'MAJ-IDENTITE');

        $codes = collect($integ->json('workflow_state.effective_etapes'))->pluck('code')->all();
        $this->assertSame(['CD-001', 'SEL-SC-01', 'MAJ-IDENTITE', 'PAY-01', 'VAL-FIN'], $codes);
    }

    public function test_completion_apres_selection_injecte_pieces_obligatoires_des_sous_circuits(): void
    {
        $ddp = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_document',
            'code' => 'DDP',
            'libelle' => 'DECLARATION DE PERTE',
            'statut' => 'ACTIF',
        ]);
        $jugSupp = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_document',
            'code' => 'JUG_SUPP',
            'libelle' => 'JUGEMENT SUPPLETIF',
            'statut' => 'ACTIF',
        ]);
        $baseCni = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_document',
            'code' => 'CNI',
            'libelle' => 'CNI/PASSEPORT',
            'statut' => 'ACTIF',
        ]);

        // Etape 2 = Complétion de dossier juste après SEL-SC-01 (Etape 1), avec pièce de base qui ne doit PAS s'afficher quand des sous-circuits sont choisis
        $etapeCompletion = Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $this->principal->id,
            'code' => 'CD-001',
            'libelle' => 'COMPLETION DE DOSSIER',
            'statut_libelle' => 'COMPLETION DE DOSSIER',
            'ordre' => 2,
            'est_initiale' => false,
            'roles' => ['ROLE_ENREGISTREUR', 'ROLE_ARCHIVAGE'],
            'pieces' => [
                ['type_document' => $baseCni->id, 'libelle' => 'CNI/PASSEPORT', 'obligatoire' => true],
            ],
        ]);
        $this->etapePaiement->update(['ordre' => 3]);
        $this->etapeFinale->update(['ordre' => 4]);

        $this->etapeMaj->update([
            'pieces' => [
                ['type_document' => $jugSupp->id, 'libelle' => 'JUGEMENT SUPPLETIF', 'obligatoire' => true],
            ],
        ]);

        $subDuplicata = Circuit::create([
            'id' => (string) Str::uuid(),
            'parent_circuit_id' => $this->principal->id,
            'code' => 'SC_DUPLICATA',
            'libelle' => 'Sous-circuit Duplicata',
            'actif' => true,
            'type_circuit' => Circuit::TYPE_SOUS_CIRCUIT,
            'sous_circuit_scope' => 'DUPLICATA',
            'nom_entite' => 'DUPLICATA',
        ]);
        Etape::create([
            'id' => (string) Str::uuid(),
            'circuit_id' => $subDuplicata->id,
            'code' => 'STD-DUP-01',
            'libelle' => 'Traitement Duplicata',
            'statut_libelle' => 'DOCUMENT CONNEXES',
            'ordre' => 1,
            'est_initiale' => true,
            'est_finale' => true,
            'roles' => ['ROLE_ENREGISTREUR'],
            'pieces' => [
                ['type_document' => $ddp->id, 'libelle' => 'DECLARATION DE PERTE', 'obligatoire' => true],
            ],
        ]);

        $dossier = $this->createDossier('1990-05-10', [['classe' => 'C']]);

        // Valider Etape 1 avec SC_MAJ + SC_DUPLICATA -> arrive sur Etape 2 Complétion avec pièces dynamiques obligatoires
        $integ = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => [$this->subMiseAJour->id, $subDuplicata->id]]
        );
        $integ->assertStatus(200)
            ->assertJsonPath('workflow_state.etape_courante.id', $etapeCompletion->id);

        $codes = collect($integ->json('workflow_state.effective_etapes'))->pluck('code')->all();
        $this->assertSame(['SEL-SC-01', 'CD-001', 'MAJ-IDENTITE', 'STD-DUP-01', 'PAY-01', 'VAL-FIN'], $codes);

        $cdPieces = collect($integ->json('workflow_state.effective_etapes'))
            ->firstWhere('code', 'CD-001')['pieces'] ?? [];
        $pieceLabels = collect($cdPieces)->pluck('libelle')->all();
        $this->assertContains('JUGEMENT SUPPLETIF', $pieceLabels);
        $this->assertContains('DECLARATION DE PERTE', $pieceLabels);
        $this->assertNotContains('CNI/PASSEPORT', $pieceLabels);

        // Sans les pièces obligatoires -> bloqué (422)
        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/transitions",
            []
        )->assertStatus(422);

        // Upload & validation des deux pièces -> passe vers MAJ-IDENTITE
        Document::create([
            'id' => (string) Str::uuid(),
            'documentable_id' => $dossier->id,
            'documentable_type' => Dossier::class,
            'type_document_id' => $jugSupp->id,
            'nom_fichier' => 'jugement.pdf',
            'chemin_fichier' => 'uploads/jugement.pdf',
            'valide' => true,
        ]);
        Document::create([
            'id' => (string) Str::uuid(),
            'documentable_id' => $dossier->id,
            'documentable_type' => Dossier::class,
            'type_document_id' => $ddp->id,
            'nom_fichier' => 'perte.pdf',
            'chemin_fichier' => 'uploads/perte.pdf',
            'valide' => true,
        ]);

        $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossier->id}/workflow/transitions",
            []
        )->assertStatus(200)
            ->assertJsonPath('workflow_state.etape_courante.code', 'MAJ-IDENTITE');
    }

    public function test_creation_ui_code_etape_scoppe_type_etape_explicite_et_garde_suppression(): void
    {
        $statutStd = Statut::create([
            'id' => (string) Str::uuid(),
            'code' => 'ST-UI',
            'libelle' => 'ETAPE PERSONNALISEE',
        ]);

        // Deux circuits différents peuvent réutiliser le même code d'étape (ex: STEP-SHARED)
        $autrePrincipal = $this->actingAs($this->agentCnepc)->postJson('/api/workflow/circuits', [
            'libelle' => 'Circuit Permis Spécial UI',
            'nom_entite' => 'AUTRE_ENTITE_UI',
            'type_circuit' => 'PRINCIPAL',
            'actif' => true,
        ])->assertStatus(201)->json();

        $this->actingAs($this->agentCnepc)->postJson('/api/workflow/etapes', [
            'circuit_id' => $autrePrincipal['id'],
            'code' => 'STEP-SHARED',
            'libelle' => 'Phase initiale personnalisée',
            'type_etape' => 'SELECTION_SOUS_CIRCUITS',
            'ordre' => 1,
            'est_initiale' => true,
            'statut_id' => $statutStd->id,
            'roles' => ['ROLE_ENREGISTREUR'],
        ])->assertStatus(201);

        // Doublon dans le MÊME circuit -> 422
        $this->actingAs($this->agentCnepc)->postJson('/api/workflow/etapes', [
            'circuit_id' => $autrePrincipal['id'],
            'code' => 'STEP-SHARED',
            'libelle' => 'Doublon même circuit',
            'ordre' => 2,
            'statut_id' => $statutStd->id,
            'roles' => ['ROLE_ENREGISTREUR'],
        ])->assertStatus(422);

        // Même code dans le circuit principal existant -> autorisé (201) avec type explicite COMPLETION sans mot-clé "COMPLETION"
        $baseDoc = Referentiel::create([
            'id' => (string) Str::uuid(),
            'type_ref' => 'type_document',
            'code' => 'BASE_DOC',
            'libelle' => 'PIECE DE BASE',
            'statut' => 'ACTIF',
        ]);

        $etapeCompletionLibre = $this->actingAs($this->agentCnepc)->postJson('/api/workflow/etapes', [
            'circuit_id' => $this->principal->id,
            'code' => 'STEP-SHARED',
            'libelle' => 'Vérification dossier libre',
            'type_etape' => 'COMPLETION',
            'ordre' => 2,
            'statut_id' => $statutStd->id,
            'roles' => ['ROLE_ENREGISTREUR'],
            'pieces' => [
                ['type_document' => $baseDoc->id, 'libelle' => 'PIECE DE BASE', 'obligatoire' => true],
            ],
        ])->assertStatus(201)->json();

        $this->etapePaiement->update(['ordre' => 3, 'type_etape' => 'PAIEMENT']);
        $this->etapeFinale->update(['ordre' => 4]);

        // Aucun sous-circuit choisi -> les pièces de base de l'étape COMPLETION restent actives
        $dossierSansSc = $this->createDossier('1992-03-15', [['classe' => 'B']]);
        $integ0 = $this->actingAs($this->enregistreur)->postJson(
            "/api/dossiers/{$dossierSansSc->id}/workflow/sous-circuits/integrer",
            ['sous_circuit_ids' => []]
        )->assertStatus(200);

        $compPieces = collect($integ0->json('workflow_state.effective_etapes'))
            ->firstWhere('id', $etapeCompletionLibre['id'])['pieces'] ?? [];
        $this->assertSame(['PIECE DE BASE'], collect($compPieces)->pluck('libelle')->all());

        // Garde 422 lors de la tentative de suppression d'une étape ou d'un circuit utilisé par un dossier
        $this->actingAs($this->agentCnepc)
            ->deleteJson("/api/workflow/etapes/{$etapeCompletionLibre['id']}")
            ->assertStatus(422);

        $this->actingAs($this->agentCnepc)
            ->deleteJson("/api/workflow/circuits/{$this->principal->id}")
            ->assertStatus(422);

        // Circuit et étape sans dossier rattaché -> suppression autorisée (200)
        $this->actingAs($this->agentCnepc)
            ->deleteJson("/api/workflow/circuits/{$autrePrincipal['id']}")
            ->assertStatus(200);
    }
}
