<?php

namespace Tests\Feature;

use App\Models\Referentiel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReferentielUpdateTest extends TestCase
{
    private Referentiel $tarifRef;
    private Referentiel $otherRef;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('referentiels');
        Schema::create('referentiels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('libelle');
            $table->string('code')->unique();
            $table->string('type_ref');
            $table->text('description')->nullable();
            $table->boolean('statut')->default(true);
            $table->decimal('montant', 15, 2)->nullable();
            $table->uuid('type_demande')->nullable();
            $table->uuid('type_permis')->nullable();
            $table->uuid('parent_id')->nullable();
            $table->timestamps();
        });

        $this->tarifRef = Referentiel::create([
            'libelle' => 'Mise à jour',
            'code' => 'MISE_A_JOUR',
            'type_ref' => 'tarif_sous_circuit',
            'description' => 'Tarif sous-circuit test',
            'statut' => true,
            'montant' => '15000.00',
        ]);

        $this->otherRef = Referentiel::create([
            'libelle' => 'Renouvellement',
            'code' => 'RENOUVELLEMENT',
            'type_ref' => 'tarif_sous_circuit',
            'statut' => true,
            'montant' => '25000.00',
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('referentiels');
        parent::tearDown();
    }

    public function test_update_referentiel_montant_accepts_ui_formats_and_unchanged_code(): void
    {
        $cases = [
            '20000' => '20000',
            '25 000' => '25000',
            "30\u{00A0}000,50" => '30000.50',
            '12345.67' => '12345.67',
            '.50' => '0.50',
            '0' => '0',
        ];

        foreach ($cases as $input => $expected) {
            $response = $this->withoutMiddleware()->putJson("/api/referentiels/{$this->tarifRef->id}", [
                'libelle' => 'Mise à jour',
                'code' => 'MISE_A_JOUR',
                'type_ref' => 'tarif_sous_circuit',
                'description' => '',
                'statut' => true,
                'montant' => $input,
                'parent_id' => null,
            ]);

            $response->assertOk()
                ->assertJsonPath('success', true);

            $this->tarifRef->refresh();
            $this->assertEquals((float) $expected, (float) $this->tarifRef->montant, "Échec pour l'entrée montant '{$input}'");
        }
    }

    public function test_update_referentiel_can_clear_montant_to_null(): void
    {
        $response = $this->withoutMiddleware()->putJson("/api/referentiels/{$this->tarifRef->id}", [
            'libelle' => 'Mise à jour',
            'code' => 'MISE_A_JOUR',
            'type_ref' => 'tarif_sous_circuit',
            'statut' => true,
            'montant' => '',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.montant', null);

        $this->tarifRef->refresh();
        $this->assertNull($this->tarifRef->montant);
    }

    public function test_update_referentiel_rejects_invalid_montant_and_duplicate_code_with_422(): void
    {
        foreach (['-500', 'abc', '100.123'] as $invalidMontant) {
            $response = $this->withoutMiddleware()->putJson("/api/referentiels/{$this->tarifRef->id}", [
                'libelle' => 'Mise à jour',
                'code' => 'MISE_A_JOUR',
                'type_ref' => 'tarif_sous_circuit',
                'statut' => true,
                'montant' => $invalidMontant,
            ]);

            $response->assertStatus(422)
                ->assertJsonPath('success', false)
                ->assertJsonStructure(['errors' => ['montant']]);
        }

        $dupCodeResponse = $this->withoutMiddleware()->putJson("/api/referentiels/{$this->tarifRef->id}", [
            'code' => 'RENOUVELLEMENT',
            'montant' => '18000',
        ]);

        $dupCodeResponse->assertStatus(422)
            ->assertJsonStructure(['errors' => ['code']]);
    }

    public function test_store_referentiel_normalizes_montant(): void
    {
        $response = $this->withoutMiddleware()->postJson('/api/referentiels', [
            'libelle' => 'Duplicata spécial',
            'code' => 'DUPLICATA_SPECIAL',
            'type_ref' => 'tarif_sous_circuit',
            'statut' => true,
            'montant' => '45 000,75',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true);

        $created = Referentiel::where('code', 'DUPLICATA_SPECIAL')->first();
        $this->assertNotNull($created);
        $this->assertEquals(45000.75, (float) $created->montant);
    }
}
