<?php

namespace Tests\Feature;

use App\Exceptions\DossierHttpException;
use App\Http\Controllers\Api\DossierController;
use App\Models\AutoEcole;
use App\Models\Candidat;
use App\Models\Dossier;
use App\Models\FormationAutoEcole;
use App\Models\HEPermis;
use App\Models\HPermis;
use App\Models\Personne;
use App\Models\Referentiel;
use App\Models\TypeDemande;
use App\Services\DossierCreationService;
use App\Services\HPermisService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class DossierCreationRulesTest extends TestCase
{
    private TypeDemande $typeDuplicata;
    private TypeDemande $typeDuplicataFiche;
    private Referentiel $refB;
    private Referentiel $refC;
    private Referentiel $refD;
    private Referentiel $refF;
    private Referentiel $refA1;
    private Referentiel $refA;
    private Candidat $candidat;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'change_permis', 'dossiers', 'h_e_permis', 'h_permis',
            'formation_auto_ecoles', 'auto_ecoles', 'candidats',
            'personnes', 'referentiels', 'type_demandes',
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
            $table->text('description')->nullable();
            $table->boolean('statut')->default(true);
            $table->timestamps();
        });

        Schema::create('personnes', function (Blueprint $table) {
            $table->uuid('id')->primary();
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

        Schema::create('auto_ecoles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('nom_auto_ecole');
            $table->string('adresse')->nullable();
            $table->string('email')->nullable();
            $table->uuid('responsable_id')->nullable();
            $table->string('contact')->nullable();
            $table->boolean('statut')->default(true);
            $table->uuid('province_id')->nullable();
            $table->timestamps();
        });

        Schema::create('formation_auto_ecoles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('auto_ecole_id');
            $table->uuid('type_permis_id');
            $table->decimal('montant', 10, 2)->default(0);
            $table->string('description')->nullable();
            $table->uuid('session_id')->nullable();
            $table->boolean('statut')->default(true);
            $table->timestamps();
        });

        Schema::create('h_permis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero_identite')->nullable();
            $table->string('nom');
            $table->string('prenom')->nullable();
            $table->string('sexe')->nullable();
            $table->string('nationalite')->nullable();
            $table->date('date_naissance')->nullable();
            $table->string('lieu_naissance')->nullable();
            $table->string('numero_permis')->nullable();
            $table->string('type_permis')->nullable();
            $table->string('categorie')->nullable();
            $table->date('date_obtention')->nullable();
            $table->string('lieu_obtention')->nullable();
            $table->date('date_validite')->nullable();
            $table->string('numero_origine_permis')->nullable();
            $table->string('lieu_origine')->nullable();
            $table->date('date_renou1')->nullable();
            $table->date('date_renou2')->nullable();
            $table->date('date_renou3')->nullable();
            $table->timestamps();
        });

        Schema::create('h_e_permis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('numero_identite')->nullable();
            $table->string('nom');
            $table->string('prenom')->nullable();
            $table->string('sexe')->nullable();
            $table->string('nationalite')->nullable();
            $table->string('date_naissance')->nullable();
            $table->string('lieu_naissance')->nullable();
            $table->string('numero_permis')->nullable();
            $table->string('type_permis')->nullable();
            $table->string('categorie')->nullable();
            $table->string('date_obtention')->nullable();
            $table->string('lieu_obtention')->nullable();
            $table->string('date_validite')->nullable();
            $table->string('numero_origine_permis')->nullable();
            $table->string('lieu_origine')->nullable();
            $table->string('date_renou1')->nullable();
            $table->string('date_renou2')->nullable();
            $table->string('date_renou3')->nullable();
            $table->timestamps();
        });

        Schema::create('dossiers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('candidat_id')->nullable();
            $table->uuid('auto_ecole_id')->nullable();
            $table->uuid('formation_id')->nullable();
            $table->uuid('utilisateur_id')->nullable();
            $table->uuid('type_demande_id')->nullable();
            $table->uuid('referenciel_id')->nullable();
            $table->uuid('province_id')->nullable();
            $table->uuid('centre_id')->nullable();
            $table->string('statut');
            $table->string('numero')->nullable();
            $table->string('numero_permis')->nullable();
            $table->string('numero_origine_permis')->nullable();
            $table->string('lieu_de_dobtention_du_permis')->nullable();
            $table->date('date_de_dobtention_du_permis')->nullable();
            $table->date('date_de_delivrance_du_permis')->nullable();
            $table->date('date_expiration')->nullable();
            $table->string('code_paiement')->nullable();
            $table->json('commentaires')->nullable();
            $table->json('data_categorie')->nullable();
            $table->json('workflow_context')->nullable();
            $table->boolean('expired')->default(false);
            $table->boolean('suspended')->default(false);
            $table->boolean('is_locked')->default(false);
            $table->timestamps();
        });

        $this->typeDuplicata = TypeDemande::create(['name' => 'DUPLICATA']);
        $this->typeDuplicataFiche = TypeDemande::create(['name' => 'DUPLICATAFICHEENREGISTREMENT']);

        $this->refB = Referentiel::create(['libelle' => 'Permis B', 'code' => 'B', 'type_ref' => 'type_permis']);
        $this->refC = Referentiel::create(['libelle' => 'Permis C', 'code' => 'C', 'type_ref' => 'type_permis']);
        $this->refD = Referentiel::create(['libelle' => 'Permis D', 'code' => 'D', 'type_ref' => 'type_permis']);
        $this->refF = Referentiel::create(['libelle' => 'Permis F', 'code' => 'F', 'type_ref' => 'type_permis']);
        $this->refA1 = Referentiel::create(['libelle' => 'Permis A1', 'code' => 'A1', 'type_ref' => 'type_permis']);
        $this->refA = Referentiel::create(['libelle' => 'Permis A', 'code' => 'A', 'type_ref' => 'type_permis']);

        $cnepc = AutoEcole::create(['nom_auto_ecole' => 'CNEPC', 'statut' => true]);
        foreach ([$this->refB, $this->refC, $this->refD, $this->refF, $this->refA1, $this->refA] as $ref) {
            FormationAutoEcole::create([
                'auto_ecole_id' => $cnepc->id,
                'type_permis_id' => $ref->id,
                'montant' => 10000,
                'statut' => true,
            ]);
        }

        $this->candidat = $this->createCandidatWithIdentity('NDONG', 'Jean', '1988-05-10', 'Libreville', 'CAN-TEST-001');
    }

    private function createCandidatWithIdentity(
        string $nom,
        string $prenom,
        string $dateNaissance = '1988-05-10',
        string $lieuNaissance = 'Libreville',
        ?string $numeroCandidat = null
    ): Candidat {
        $personne = Personne::create([
            'nom' => $nom,
            'prenom' => $prenom,
            'email' => strtolower($nom . '.' . $prenom . '.' . uniqid()) . '@example.com',
            'contact' => '077' . rand(100000, 999999),
            'adresse' => $lieuNaissance,
        ]);

        return Candidat::create([
            'personne_id' => $personne->id,
            'numero_candidat' => $numeroCandidat ?? ('CAN-' . uniqid()),
            'date_naissance' => $dateNaissance,
            'lieu_naissance' => $lieuNaissance,
            'type_piece' => 'CNI',
            'numero_piece' => (string) rand(1000000000, 9999999999),
            'nationalite' => 'Gabonaise',
            'genre' => 'M',
        ]);
    }

    public function test_hpermis_service_searches_both_h_permis_and_h_e_permis(): void
    {
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '20201B00001',
            'categorie' => 'B',
            'date_obtention' => '2020-01-10',
            'lieu_obtention' => 'Libreville',
            'date_validite' => '2030-01-10',
        ]);

        HEPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '19991X00004',
            'categorie' => 'D',
            'numero_origine_permis' => 'FR-998877',
            'date_obtention' => null,
            'lieu_obtention' => null,
            'date_validite' => null,
        ]);

        $service = app(HPermisService::class);
        $results = $service->search(['numero_permis' => '19991X00004']);

        $this->assertCount(2, $results);
        $sources = $results->pluck('source')->all();
        $this->assertContains('h_permis', $sources);
        $this->assertContains('h_e_permis', $sources);
    }

    public function test_duplicata_fiche_preserves_x_intact_to_cneddt_and_rejects_non_x_or_missing_origine(): void
    {
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '19991X00004',
            'categorie' => 'B, C',
            'date_obtention' => '2008-03-15',
            'lieu_obtention' => 'Libreville',
            'date_validite' => null,
        ]);

        $creationService = app(DossierCreationService::class);

        // 1. Refuse un numéro sans format 5 chiffres X 5 chiffres
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $this->candidat->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '20201B00001',
                'numero_origine_permis' => 'ORIG-01',
                'derniere_categorie' => 'C',
            ]);
            $this->fail('ValidationException attendue pour numéro sans X.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('numero_permis', $e->errors());
        }

        // 2. Refuse si numero_origine_permis manquant
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $this->candidat->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '19991X00004',
                'derniere_categorie' => 'C',
            ]);
            $this->fail('ValidationException attendue pour numero_origine_permis manquant.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('numero_origine_permis', $e->errors());
        }

        // 3. Refuse si derniere_categorie absente de h_permis
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $this->candidat->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '19991X00004',
                'numero_origine_permis' => 'FR-ORIG-99',
                'derniere_categorie' => 'E',
            ]);
            $this->fail('ValidationException attendue pour catégorie hors historique.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('derniere_categorie', $e->errors());
        }

        // 4. Succès : 19991X00004 conservé intact, dates/lieu verrouillés depuis h_permis (null toléré), et payload CNEDDT intact
        $prepared = $creationService->validateAndPreparePayload([
            'candidat_id' => $this->candidat->id,
            'type_demande_id' => $this->typeDuplicataFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '19991X00004',
            'numero_origine_permis' => 'FR-ORIG-99',
            'derniere_categorie' => 'C',
            // Tentative de falsification client ignorée par le serveur :
            'lieu_de_dobtention_du_permis' => 'FAUSSE_VILLE',
        ]);

        $this->assertSame('19991X00004', $prepared['numero_permis']);
        $this->assertSame('FR-ORIG-99', $prepared['numero_origine_permis']);
        $this->assertSame($this->refC->id, $prepared['referenciel_id']);
        $this->assertSame('Libreville', $prepared['lieu_de_dobtention_du_permis']);
        $this->assertNull($prepared['date_de_delivrance_du_permis']);
        $this->assertSame('19991X00004', $prepared['data_categorie'][0]['codification_code']);

        $dossier = Dossier::create($prepared);
        $dossier->load(['candidat.personne', 'referentiel', 'formation.typePermis', 'autoEcole.province']);

        $controller = app(DossierController::class);
        $method = new ReflectionMethod(DossierController::class, 'buildPayloadForTransfert');
        $method->setAccessible(true);
        $cneddtPayload = $method->invoke($controller, $dossier, $this->typeDuplicataFiche->id);

        $this->assertSame('19991X00004', $cneddtPayload['numero_driving_license']);
        $this->assertSame('FR-ORIG-99', $cneddtPayload['numero_driving_license_origine']);
        $this->assertSame('19991X00004', $cneddtPayload['data']['categorie_vehicule'][0]['codification_code']);
    }

    public function test_duplicata_blocks_x_and_cde_without_b_but_allows_f_a1_a_without_b(): void
    {
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '19991X00004',
            'categorie' => 'B',
        ]);
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '20211C00009',
            'categorie' => 'C',
            'date_obtention' => '2021-02-01',
            'lieu_obtention' => 'Port-Gentil',
            'date_validite' => '2026-02-01',
        ]);
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '20221F00010',
            'categorie' => 'F',
            'date_obtention' => '2022-04-01',
            'lieu_obtention' => 'Libreville',
            'date_validite' => '2027-04-01',
        ]);
        HPermis::create([
            'nom' => 'NDONG',
            'prenom' => 'Jean',
            'numero_permis' => '20231A00011',
            'categorie' => 'A1',
            'date_obtention' => '2023-05-01',
            'lieu_obtention' => 'Oyem',
            'date_validite' => '2028-05-01',
        ]);

        $creationService = app(DossierCreationService::class);

        // 1. Bloque X dans DUPLICATA
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $this->candidat->id,
                'type_demande_id' => $this->typeDuplicata->id,
                'statut' => 'en_attente',
                'numero_permis' => '19991X00004',
                'derniere_categorie' => 'C',
            ]);
            $this->fail('ValidationException attendue pour X en DUPLICATA.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('numero_permis', $e->errors());
        }

        // 2. Bloque C sans B dans la sélection
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $this->candidat->id,
                'type_demande_id' => $this->typeDuplicata->id,
                'statut' => 'en_attente',
                'numero_permis' => '20211C00009',
                'selected_permis_numeros' => ['20211C00009'],
                'derniere_categorie' => 'C',
            ]);
            $this->fail('ValidationException attendue pour C sans B.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('selected_permis_numeros', $e->errors());
        }

        // 3. Autorise F seul sans B
        $preparedF = $creationService->validateAndPreparePayload([
            'candidat_id' => $this->candidat->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20221F00010',
            'selected_permis_numeros' => ['20221F00010'],
            'derniere_categorie' => 'F',
        ]);
        $this->assertSame('20221F00010', $preparedF['numero_permis']);
        $this->assertSame($this->refF->id, $preparedF['referenciel_id']);

        // 4. Autorise A1 seul sans B
        $preparedA1 = $creationService->validateAndPreparePayload([
            'candidat_id' => $this->candidat->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20231A00011',
            'selected_permis_numeros' => ['20231A00011'],
            'derniere_categorie' => 'A1',
        ]);
        $this->assertSame('20231A00011', $preparedA1['numero_permis']);
        $this->assertSame($this->refA1->id, $preparedA1['referenciel_id']);
    }

    public function test_duplicata_fiche_also_blocks_cde_without_b_and_allows_f_without_b(): void
    {
        HPermis::create([
            'nom' => 'OBIANG',
            'prenom' => 'Paul',
            'numero_permis' => '19981X00007',
            'categorie' => 'C',
            'numero_origine_permis' => 'ORG-CM-007',
            'date_obtention' => '2000-01-15',
        ]);
        HPermis::create([
            'nom' => 'MVE',
            'prenom' => 'Luc',
            'numero_permis' => '19971X00008',
            'categorie' => 'F',
            'numero_origine_permis' => 'ORG-FR-008',
            'date_obtention' => '2000-01-15',
        ]);

        $candidatObiang = $this->createCandidatWithIdentity('OBIANG', 'Paul', '1980-01-01');
        $candidatMve = $this->createCandidatWithIdentity('MVE', 'Luc', '1980-01-01');

        $creationService = app(DossierCreationService::class);

        // verifyForCreation doit bloquer 19981X00007 (C sans B)
        $verifyC = $creationService->verifyForCreation($this->typeDuplicataFiche->id, [
            'numero_permis' => '19981X00007',
        ]);
        $this->assertFalse($verifyC['eligible']);
        $this->assertNotEmpty($verifyC['blocking_reasons']);

        // validateAndPreparePayload doit bloquer C sans B en DUPLICATAFICHEENREGISTREMENT
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $candidatObiang->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '19981X00007',
                'numero_origine_permis' => 'ORG-CM-007',
                'derniere_categorie' => 'C',
            ]);
            $this->fail('ValidationException attendue pour C sans B sur DUPLICATAFICHEENREGISTREMENT.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('selected_permis_numeros', $e->errors());
        }

        // validateAndPreparePayload autorise F sans B sur DUPLICATAFICHEENREGISTREMENT tout en conservant X
        $preparedF = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatMve->id,
            'type_demande_id' => $this->typeDuplicataFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '19971X00008',
            'numero_origine_permis' => 'ORG-FR-008',
            'derniere_categorie' => 'F',
        ]);
        $this->assertSame('19971X00008', $preparedF['numero_permis']);
        $this->assertSame($this->refF->id, $preparedF['referenciel_id']);
    }

    public function test_same_identity_matching_excludes_homonym_by_lieu_and_keeps_all_categories(): void
    {
        HPermis::create([
            'nom' => 'BONGO',
            'prenom' => 'Marc',
            'date_naissance' => '1988-06-15',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20181B00001',
            'categorie' => 'B',
            'date_obtention' => '2018-06-15',
        ]);
        HPermis::create([
            'nom' => 'BONGO',
            'prenom' => 'Marc',
            'date_naissance' => '1988-06-15',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20201C00005',
            'categorie' => 'C',
            'date_obtention' => '2020-06-15',
        ]);
        // Homonyme même nom/prénom/date mais lieu_naissance différent -> doit être exclu
        HPermis::create([
            'nom' => 'BONGO',
            'prenom' => 'Marc',
            'date_naissance' => '1988-06-15',
            'lieu_naissance' => 'Franceville',
            'numero_permis' => '20191D00099',
            'categorie' => 'D',
            'date_obtention' => '2019-06-15',
        ]);

        $candidatBongo = $this->createCandidatWithIdentity('BONGO', 'Marc', '1988-06-15', 'Libreville');

        $hPermisService = app(HPermisService::class);
        $found = $hPermisService->search(['numero_permis' => '20181B00001']);
        $this->assertCount(2, $found);
        $this->assertEqualsCanonicalizing(['20181B00001', '20201C00005'], $found->pluck('numero_permis')->all());

        $creationService = app(DossierCreationService::class);
        $prepared = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatBongo->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20181B00001',
            'selected_permis_numeros' => ['20181B00001', '20201C00005'],
            'derniere_categorie' => 'C',
        ]);

        $this->assertSame($this->refC->id, $prepared['referenciel_id']);
        $this->assertNotEmpty($prepared['auto_ecole_id']);
        $this->assertArrayNotHasKey('formation_id', $prepared);
        $classes = array_column($prepared['data_categorie'], 'classe');
        $this->assertEqualsCanonicalizing(['B', 'C'], $classes);
    }

    public function test_fiche_enregistrement_requires_x_format_and_preserves_x(): void
    {
        $typeFiche = TypeDemande::create(['name' => 'FICHEENREGISTREMENT']);

        HEPermis::create([
            'nom' => 'MBA',
            'prenom' => 'Paul',
            'numero_permis' => '19991X00004',
            'categorie' => 'B',
            'numero_origine_permis' => 'GA-ORIG-11',
            'date_obtention' => '2005-03-15',
        ]);

        $candidatMba = $this->createCandidatWithIdentity('MBA', 'Paul', '1982-01-10');

        HPermis::create([
            'nom' => 'MBA',
            'prenom' => 'Paul',
            'numero_permis' => '20211B00009',
            'categorie' => 'B',
            'date_obtention' => '2021-01-10',
        ]);

        $creationService = app(DossierCreationService::class);

        // FICHEENREGISTREMENT : refuse un permis rose sans X
        $verifyRoseForFiche = $creationService->verifyForCreation($typeFiche->id, [
            'numero_permis' => '20211B00009',
        ]);
        $this->assertFalse($verifyRoseForFiche['eligible']);
        $this->assertTrue($verifyRoseForFiche['rules']['requires_x_format']);
        $this->assertFalse($verifyRoseForFiche['rules']['forbids_x']);

        // DUPLICATA : refuse un numéro contenant X
        $verifyXForDuplicata = $creationService->verifyForCreation($this->typeDuplicata->id, [
            'numero_permis' => '19991X00004',
        ]);
        $this->assertFalse($verifyXForDuplicata['eligible']);
        $this->assertTrue($verifyXForDuplicata['rules']['forbids_x']);

        // FICHEENREGISTREMENT : accepte 19991X00004 et conserve X intact
        $prepared = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatMba->id,
            'type_demande_id' => $typeFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '19991X00004',
            'numero_origine_permis' => 'GA-ORIG-11',
            'derniere_categorie' => 'B',
        ]);

        $this->assertSame('19991X00004', $prepared['numero_permis']);
        $this->assertSame('GA-ORIG-11', $prepared['numero_origine_permis']);
        $this->assertSame($this->refB->id, $prepared['referenciel_id']);
    }

    public function test_multi_category_duplicata_preserves_all_categories_even_without_selected_permis_numeros(): void
    {
        HPermis::create([
            'nom' => 'MAKAYA',
            'prenom' => 'Jean',
            'date_naissance' => '1990-02-02',
            'lieu_naissance' => 'Lambaréné',
            'numero_permis' => '20152B99001',
            'categorie' => 'B',
            'date_obtention' => '2015-06-01',
            'lieu_obtention' => 'Lambaréné',
            'date_validite' => '2025-06-01',
        ]);
        HPermis::create([
            'nom' => 'MAKAYA',
            'prenom' => 'Jean',
            'date_naissance' => '1990-02-02',
            'lieu_naissance' => 'Lambaréné',
            'numero_permis' => '20154D99001',
            'categorie' => 'D',
            'date_obtention' => '2015-06-01',
            'lieu_obtention' => 'Lambaréné',
            'date_validite' => '2025-06-01',
        ]);

        $candidatMakaya = $this->createCandidatWithIdentity('MAKAYA', 'Jean', '1990-02-02', 'Lambaréné');
        $creationService = app(DossierCreationService::class);

        // Cas 1 : data_categorie fourni sans selected_permis_numeros, avec referenciel_id = D
        $preparedWithDataCategorie = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatMakaya->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20152B99001',
            'referenciel_id' => $this->refD->id,
            'data_categorie' => [
                ['classe' => 'B', 'codification_code' => '20152B99001'],
                ['classe' => 'D', 'codification_code' => '20154D99001'],
            ],
        ]);

        $this->assertSame($this->refD->id, $preparedWithDataCategorie['referenciel_id']);
        $this->assertSame('20152B99001', $preparedWithDataCategorie['numero_permis']);
        $this->assertEqualsCanonicalizing(
            ['B', 'D'],
            array_column($preparedWithDataCategorie['data_categorie'], 'classe')
        );

        // Cas 2 : ni selected_permis_numeros ni data_categorie fourni -> conserve toutes les catégories éligibles et B reste le numéro principal
        $preparedFromHistory = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatMakaya->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20154D99001',
            'referenciel_id' => $this->refD->id,
            'derniere_categorie' => 'D',
        ]);

        $this->assertSame($this->refD->id, $preparedFromHistory['referenciel_id']);
        $this->assertSame('20152B99001', $preparedFromHistory['numero_permis']);
        $this->assertEqualsCanonicalizing(
            ['B', 'D'],
            array_column($preparedFromHistory['data_categorie'], 'classe')
        );
    }

    public function test_fiche_enregistrement_preserves_custom_codifications_per_category_without_modifying_he_permis(): void
    {
        $refE = Referentiel::create(['libelle' => 'Permis E', 'code' => 'E', 'type_ref' => 'type_permis']);

        $heRecord = HEPermis::create([
            'nom' => 'MAKAYA',
            'prenom' => 'Guy',
            'date_naissance' => '1985-03-12',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20251X00025',
            'categorie' => 'A, B, C, E',
            'date_obtention' => '2020-01-10',
            'lieu_obtention' => null,
            'date_validite' => null,
        ]);

        $candidatMakayaGuy = $this->createCandidatWithIdentity('MAKAYA', 'Guy', '1985-03-12', 'Libreville');
        $creationService = app(DossierCreationService::class);

        // 1. Refuse si data_categorie fourni mais une codification manque
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $candidatMakayaGuy->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '20251X00025',
                'numero_origine_permis' => 'izjcneincer',
                'lieu_de_dobtention_du_permis' => 'cameroun',
                'referenciel_id' => $refE->id,
                'selected_permis_numeros' => ['20251X00025'],
                'data_categorie' => [
                    ['classe' => 'A', 'codification_code' => 'CM-A-001'],
                    ['classe' => 'B', 'codification_code' => 'CM-B-002'],
                    ['classe' => 'C', 'codification_code' => ''],
                    ['classe' => 'E', 'codification_code' => 'CM-E-004'],
                ],
            ]);
            $this->fail('ValidationException attendue lorsque la codification d’une catégorie manque.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('data_categorie', $e->errors());
        }

        // 2. Succès : conserve chaque codification saisie dans le dossier sans toucher à h_e_permis
        $prepared = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatMakayaGuy->id,
            'type_demande_id' => $this->typeDuplicataFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '20251X00025',
            'numero_origine_permis' => 'izjcneincer',
            'lieu_de_dobtention_du_permis' => 'cameroun',
            'referenciel_id' => $refE->id,
            'selected_permis_numeros' => ['20251X00025'],
            'data_categorie' => [
                ['classe' => 'A', 'codification_code' => 'CM-A-001'],
                ['classe' => 'B', 'codification_code' => 'CM-B-002'],
                ['classe' => 'C', 'codification_code' => 'CM-C-003'],
                ['classe' => 'E', 'codification_code' => 'CM-E-004'],
            ],
        ]);

        $this->assertSame('20251X00025', $prepared['numero_permis']);
        $this->assertSame('izjcneincer', $prepared['numero_origine_permis']);
        $this->assertSame('cameroun', $prepared['lieu_de_dobtention_du_permis']);
        $this->assertSame($refE->id, $prepared['referenciel_id']);

        $byClasse = collect($prepared['data_categorie'])->keyBy('classe');
        $this->assertSame('CM-A-001', $byClasse['A']['codification_code']);
        $this->assertSame('CM-B-002', $byClasse['B']['codification_code']);
        $this->assertSame('CM-C-003', $byClasse['C']['codification_code']);
        $this->assertSame('CM-E-004', $byClasse['E']['codification_code']);

        $heRecord->refresh();
        $this->assertSame('20251X00025', $heRecord->numero_permis);
        $this->assertNull($heRecord->numero_origine_permis);

        // 3. Multi-lignes partageant le même numéro FE (B, C, D, E), usager sélectionne uniquement B, C, E (sans D)
        foreach (['B', 'C', 'D', 'E'] as $cat) {
            HPermis::create([
                'nom' => 'SAWADOGO',
                'prenom' => 'ISSOUF SALIF',
                'date_naissance' => '1964-11-11',
                'lieu_naissance' => 'BURKINA FASO',
                'numero_permis' => '20121X04192',
                'categorie' => $cat,
                'date_obtention' => '2012-04-02',
                'lieu_obtention' => 'LIBREVILLE',
            ]);
        }

        $candidatSawadogo = $this->createCandidatWithIdentity('SAWADOGO', 'ISSOUF SALIF', '1964-11-11', 'BURKINA FASO');

        $preparedPartial = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatSawadogo->id,
            'type_demande_id' => $this->typeDuplicataFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '20121X04192',
            'numero_origine_permis' => 'FOU63709DE',
            'lieu_de_dobtention_du_permis' => 'OUAGADOUGOU',
            'referenciel_id' => $refE->id,
            'selected_permis_numeros' => ['20121X04192'],
            'data_categorie' => [
                ['classe' => 'B', 'codification_code' => 'BF-B-01'],
                ['classe' => 'C', 'codification_code' => 'BF-C-02'],
                ['classe' => 'E', 'codification_code' => 'BF-E-03'],
            ],
        ]);

        $this->assertEqualsCanonicalizing(
            ['B', 'C', 'E'],
            array_column($preparedPartial['data_categorie'], 'classe')
        );
    }

    public function test_creation_blocks_with_410_when_age_under_17_or_obtention_date_missing_across_categories(): void
    {
        $candidat = $this->createCandidatWithIdentity('MBADINGA', 'Eric', '2000-06-15', 'Libreville');
        $creationService = app(DossierCreationService::class);

        // Permis B obtenu à 20 ans (>= 17) + Permis C obtenu à 16 ans (< 17)
        HPermis::create([
            'nom' => 'MBADINGA',
            'prenom' => 'Eric',
            'date_naissance' => '2000-06-15',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20201B00077',
            'categorie' => 'B',
            'date_obtention' => '2020-07-01',
            'lieu_obtention' => 'Libreville',
        ]);
        HPermis::create([
            'nom' => 'MBADINGA',
            'prenom' => 'Eric',
            'date_naissance' => '2000-06-15',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20161C00078',
            'categorie' => 'C',
            'date_obtention' => '2017-06-14', // Veille des 17 ans (16 ans) -> doit bloquer en 410
            'lieu_obtention' => 'Libreville',
        ]);

        // 1. Multi-catégorie dont une < 17 ans -> erreur 410
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $candidat->id,
                'type_demande_id' => $this->typeDuplicata->id,
                'statut' => 'en_attente',
                'numero_permis' => '20201B00077',
                'selected_permis_numeros' => ['20201B00077', '20161C00078'],
                'derniere_categorie' => 'C',
            ]);
            $this->fail('DossierHttpException 410 attendue lorsque une catégorie est obtenue avant 17 ans.');
        } catch (DossierHttpException $e) {
            $this->assertSame(410, $e->statusCode());
        }

        // 2. Date d'obtention null en historique ET absente du payload -> 410
        $candidatOndo = $this->createCandidatWithIdentity('ONDO', 'Paul', '2000-06-15', 'Libreville');
        HEPermis::create([
            'nom' => 'ONDO',
            'prenom' => 'Paul',
            'date_naissance' => '2000-06-15',
            'lieu_naissance' => 'Libreville',
            'numero_permis' => '20191X00079',
            'categorie' => 'B',
            'date_obtention' => null,
        ]);

        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $candidatOndo->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '20191X00079',
                'numero_origine_permis' => 'ORIG-079',
                'derniere_categorie' => 'B',
            ]);
            $this->fail('DossierHttpException 410 attendue lorsque date_obtention est null partout.');
        } catch (DossierHttpException $e) {
            $this->assertSame(410, $e->statusCode());
        }

        // 3. Date d'obtention null en historique mais renseignée sur le dossier (< 17 ans) -> 410
        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $candidatOndo->id,
                'type_demande_id' => $this->typeDuplicataFiche->id,
                'statut' => 'en_attente',
                'numero_permis' => '20191X00079',
                'numero_origine_permis' => 'ORIG-079',
                'date_de_dobtention_du_permis' => '2015-01-10',
                'derniere_categorie' => 'B',
            ]);
            $this->fail('DossierHttpException 410 attendue avec date_de_dobtention_du_permis < 17 ans.');
        } catch (DossierHttpException $e) {
            $this->assertSame(410, $e->statusCode());
        }

        // 4. Fallback date_de_dobtention_du_permis >= 17 ans -> autorisé
        $preparedFallback = $creationService->validateAndPreparePayload([
            'candidat_id' => $candidatOndo->id,
            'type_demande_id' => $this->typeDuplicataFiche->id,
            'statut' => 'en_attente',
            'numero_permis' => '20191X00079',
            'numero_origine_permis' => 'ORIG-079',
            'date_de_dobtention_du_permis' => '2019-06-15',
            'derniere_categorie' => 'B',
        ]);
        $this->assertSame('2019-06-15', $preparedFallback['date_de_dobtention_du_permis']);
    }

    public function test_creation_blocks_with_421_on_hpermis_mismatch_and_honors_mise_a_jour_audit(): void
    {
        HPermis::create([
            'nom' => 'MOUNGUENGUI',
            'prenom' => 'Alain',
            'date_naissance' => '1987-04-20',
            'lieu_naissance' => 'Mouila',
            'numero_permis' => '20151B00111',
            'categorie' => 'B',
            'date_obtention' => '2015-05-01',
            'lieu_obtention' => 'Mouila',
        ]);

        // 1. Candidat avec nom différent -> HTTP 421
        $wrongCandidat = $this->createCandidatWithIdentity('AUTRE', 'Alain', '1987-04-20', 'Mouila');
        $creationService = app(DossierCreationService::class);

        try {
            $creationService->validateAndPreparePayload([
                'candidat_id' => $wrongCandidat->id,
                'type_demande_id' => $this->typeDuplicata->id,
                'statut' => 'en_attente',
                'numero_permis' => '20151B00111',
                'derniere_categorie' => 'B',
            ]);
            $this->fail('DossierHttpException 421 attendue pour discordance nom/h_permis.');
        } catch (DossierHttpException $e) {
            $this->assertSame(421, $e->statusCode());
            $this->assertArrayHasKey('nom', $e->errors());
        }

        // 2. Si le candidat a bénéficié d'une MISE_A_JOUR tracée (ex: correction nom MOUNGUENGUI -> MOUNGUENGUI-BIS), création autorisée
        $correctedCandidat = $this->createCandidatWithIdentity('MOUNGUENGUI-BIS', 'Alain', '1987-04-20', 'Mouila');
        Dossier::create([
            'candidat_id' => $correctedCandidat->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'EN_COURS',
            'numero' => 'DOS-OLD-MAJ',
            'workflow_context' => [
                'mise_a_jour_audits' => [[
                    'date_heure' => '2026-12-01T10:00:00Z',
                    'changes' => [
                        'nom' => ['avant' => 'MOUNGUENGUI', 'apres' => 'MOUNGUENGUI-BIS'],
                    ],
                ]],
            ],
        ]);

        $preparedAfterMaj = $creationService->validateAndPreparePayload([
            'candidat_id' => $correctedCandidat->id,
            'type_demande_id' => $this->typeDuplicata->id,
            'statut' => 'en_attente',
            'numero_permis' => '20151B00111',
            'derniere_categorie' => 'B',
        ]);
        $this->assertSame('20151B00111', $preparedAfterMaj['numero_permis']);
    }
}
