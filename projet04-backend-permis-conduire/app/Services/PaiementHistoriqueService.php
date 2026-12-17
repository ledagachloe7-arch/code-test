<?php

namespace App\Services;

use App\Models\Dossier;
use App\Models\Paiement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class PaiementHistoriqueService
{
    /** @var array<string, bool> */
    private static array $schemaCache = [];
    /**
     * Crée ou met à jour un enregistrement de paiement confirmé (mention `payer` par défaut).
     */
    public function creerPaiement(array $data): Paiement
    {
        $unique = [
            'code_paiement' => $data['code_paiement'] ?? null,
            'reference_paiement' => $data['reference_paiement'] ?? null,
        ];
        if (empty($unique['code_paiement']) || empty($unique['reference_paiement'])) {
            throw new \Exception('code_paiement et reference_paiement sont requis pour créer un paiement.');
        }

        $hasStatut = $this->hasPaiementColumn('statut');
        $attributes = [
            'dossier_id' => $data['dossier_id'] ?? null,
            'montant' => $data['montant'] ?? 0,
            'nom' => $data['nom'] ?? '',
            'prenom' => $data['prenom'] ?? '',
        ];
        if ($hasStatut) {
            $attributes['statut'] = $data['statut'] ?? Paiement::STATUT_PAYER;
        }

        // Si une ligne d'attente / bypass existe déjà pour ce dossier et ce code_paiement, la convertir proprement.
        if (! empty($data['dossier_id'])) {
            $pending = Paiement::query()
                ->where('dossier_id', $data['dossier_id'])
                ->where('code_paiement', $unique['code_paiement'])
                ->where(function ($q) {
                    $q->where('reference_paiement', 'LIKE', 'ATTENTE-%')
                        ->orWhere('reference_paiement', 'LIKE', 'BYPASS-%');
                })
                ->first();

            if ($pending) {
                $pending->fill(array_merge($attributes, [
                    'reference_paiement' => $unique['reference_paiement'],
                ]));
                $pending->save();

                return $pending;
            }
        }

        return Paiement::updateOrCreate($unique, $attributes);
    }

    /**
     * Résout le montant total dû pour un dossier via le calculateur de facture workflow
     * (frais de base conditionnels + sous-circuits), avec repli sur le référentiel de base.
     */
    public function resolveMontantForDossier(Dossier $dossier): float
    {
        try {
            $facture = app(WorkflowService::class)->calculerFacture($dossier);

            return (float) ($facture['total_montant'] ?? 0);
        } catch (\Throwable) {
            return $dossier->resolveBaseMontant();
        }
    }

    /**
     * Première écriture lors du passage d'un dossier en `EN_ATTENTE_PAIEMENT`.
     */
    public function initialiserPaiementEnAttente(Dossier $dossier, ?float $montant = null): ?Paiement
    {
        if (! $this->hasMinimumPaiementColumns() || empty($dossier->code_paiement)) {
            return null;
        }

        $dossier->loadMissing(['candidat.personne', 'referentiel', 'formation.typePermis']);

        $existing = Paiement::query()
            ->where('dossier_id', $dossier->id)
            ->orderByDesc('created_at')
            ->first();

        $hasStatut = $this->hasPaiementColumn('statut');
        if ($existing && $existing->isPayer()) {
            return $existing;
        }

        $resolvedMontant = $montant ?? $this->resolveMontantForDossier($dossier);
        $nom = (string) ($dossier->candidat?->personne?->nom ?? '');
        $prenom = (string) ($dossier->candidat?->personne?->prenom ?? '');

        if ($existing) {
            $updates = [
                'code_paiement' => $dossier->code_paiement,
                'montant' => $resolvedMontant,
                'nom' => $nom,
                'prenom' => $prenom,
            ];
            if ($hasStatut && ($existing->statut === null || $existing->statut === '')) {
                $updates['statut'] = Paiement::STATUT_NON_PAYER;
            }
            $existing->update($updates);

            return $existing;
        }

        $payload = [
            'dossier_id' => $dossier->id,
            'code_paiement' => $dossier->code_paiement,
            'reference_paiement' => 'ATTENTE-' . $dossier->code_paiement,
            'montant' => $resolvedMontant,
            'nom' => $nom,
            'prenom' => $prenom,
        ];
        if ($hasStatut) {
            $payload['statut'] = Paiement::STATUT_NON_PAYER;
        }

        return Paiement::create($payload);
    }

    /**
     * Trace un bypass admin de paiement : écrit une ligne `non payer` faisant foi en base.
     */
    public function enregistrerBypassPaiement(Dossier $dossier, ?float $montant = null): ?Paiement
    {
        if (! $this->hasMinimumPaiementColumns()) {
            return null;
        }

        $dossier->loadMissing(['candidat.personne', 'referentiel', 'formation.typePermis']);

        $existing = Paiement::query()
            ->where('dossier_id', $dossier->id)
            ->orderByDesc('created_at')
            ->first();

        if ($existing && $existing->isPayer()) {
            return $existing;
        }

        $hasStatut = $this->hasPaiementColumn('statut');
        $resolvedMontant = $montant ?? $this->resolveMontantForDossier($dossier);
        $nom = (string) ($dossier->candidat?->personne?->nom ?? '');
        $prenom = (string) ($dossier->candidat?->personne?->prenom ?? '');
        $code = ! empty($dossier->code_paiement) ? $dossier->code_paiement : ('BYPASS-' . $dossier->id);

        if ($existing) {
            $updates = [
                'code_paiement' => $code,
                'reference_paiement' => str_starts_with((string) $existing->reference_paiement, 'ATTENTE-')
                    ? 'BYPASS-' . $code
                    : ($existing->reference_paiement ?: ('BYPASS-' . $code)),
                'montant' => $resolvedMontant > 0 ? $resolvedMontant : $existing->montant,
                'nom' => $nom,
                'prenom' => $prenom,
            ];
            if ($hasStatut) {
                $updates['statut'] = Paiement::STATUT_NON_PAYER;
            }
            $existing->update($updates);

            return $existing;
        }

        $payload = [
            'dossier_id' => $dossier->id,
            'code_paiement' => $code,
            'reference_paiement' => 'BYPASS-' . $code,
            'montant' => $resolvedMontant,
            'nom' => $nom,
            'prenom' => $prenom,
        ];
        if ($hasStatut) {
            $payload['statut'] = Paiement::STATUT_NON_PAYER;
        }

        return Paiement::create($payload);
    }

    /**
     * Indique si le dossier possède au moins un paiement confirmé (`payer`, ou legacy sans statut hors ATTENTE/BYPASS).
     */
    public function isDossierPaid(Dossier $dossier): bool
    {
        if (! $this->hasPaiementsTable()) {
            return false;
        }

        $query = Paiement::query()->where('dossier_id', $dossier->id);

        if ($this->hasPaiementColumn('statut')) {
            $query->where(function ($q) {
                $q->where('statut', Paiement::STATUT_PAYER)
                    ->orWhere(function ($legacy) {
                        $legacy->whereNull('statut')
                            ->where(function ($ref) {
                                $ref->whereNull('reference_paiement')
                                    ->orWhere(function ($r2) {
                                        $r2->where('reference_paiement', 'NOT LIKE', 'ATTENTE-%')
                                            ->where('reference_paiement', 'NOT LIKE', 'BYPASS-%');
                                    });
                            });
                    });
            });
        }

        return $query->exists();
    }

    /**
     * Vérifie avant envoi CNEDDT qu'un paiement confirmé correspond au nom figurant sur le dossier.
     *
     * @return array{valid: bool, reason: ?string, paiement: ?Paiement}
     */
    public function verifierPaiementPourEnvoiCneddt(Dossier $dossier): array
    {
        if (! $this->hasPaiementsTable()) {
            return [
                'valid' => false,
                'reason' => 'Aucun paiement confirmé enregistré pour ce dossier.',
                'paiement' => null,
            ];
        }

        $dossier->loadMissing(['candidat.personne']);
        $personne = $dossier->candidat?->personne;
        $dossierNom = $this->normalizeIdentity($personne?->nom);
        $dossierPrenom = $this->normalizeIdentity($personne?->prenom);

        if ($dossierNom === '') {
            return [
                'valid' => false,
                'reason' => 'Nom du titulaire manquant sur le dossier pour vérifier le paiement.',
                'paiement' => null,
            ];
        }

        // Accepter également les anciens nom/prénom avant une éventuelle MISE_A_JOUR tracée sur ce dossier.
        $acceptedNoms = [$dossierNom];
        $acceptedPrenoms = $dossierPrenom !== '' ? [$dossierPrenom] : [];
        $audits = data_get($dossier->workflow_context, 'mise_a_jour_audits', []);
        if (is_array($audits)) {
            foreach ($audits as $audit) {
                $avantNom = $this->normalizeIdentity(data_get($audit, 'changes.nom.avant'));
                if ($avantNom !== '' && ! in_array($avantNom, $acceptedNoms, true)) {
                    $acceptedNoms[] = $avantNom;
                }
                $avantPrenom = $this->normalizeIdentity(data_get($audit, 'changes.prenom.avant'));
                if ($avantPrenom !== '' && ! in_array($avantPrenom, $acceptedPrenoms, true)) {
                    $acceptedPrenoms[] = $avantPrenom;
                }
            }
        }

        $hasStatut = $this->hasPaiementColumn('statut');
        $hasNom = $this->hasPaiementColumn('nom');

        $rows = Paiement::query()
            ->where('dossier_id', $dossier->id)
            ->orderByDesc('created_at')
            ->get();

        if ($rows->isEmpty()) {
            return [
                'valid' => false,
                'reason' => "Aucun paiement confirmé n'est enregistré pour ce dossier ({$personne->nom}).",
                'paiement' => null,
            ];
        }

        foreach ($rows as $row) {
            $statutVal = $hasStatut ? strtolower(trim((string) ($row->statut ?? ''))) : '';
            $ref = (string) ($row->getAttribute('reference_paiement') ?? '');

            $isPaidRow = $hasStatut
                ? ($statutVal === Paiement::STATUT_PAYER || ($statutVal === '' && ! str_starts_with($ref, 'ATTENTE-') && ! str_starts_with($ref, 'BYPASS-')))
                : true;

            if (! $isPaidRow) {
                continue;
            }

            if (! $hasNom) {
                return ['valid' => true, 'reason' => null, 'paiement' => $row];
            }

            $payNom = $this->normalizeIdentity($row->nom);
            $payPrenom = $this->normalizeIdentity($row->prenom);

            if ($payNom !== '' && in_array($payNom, $acceptedNoms, true)) {
                if ($payPrenom === '' || empty($acceptedPrenoms) || in_array($payPrenom, $acceptedPrenoms, true)) {
                    return ['valid' => true, 'reason' => null, 'paiement' => $row];
                }
            }
        }

        $hasOnlyNonPayer = $hasStatut && $rows->every(
            fn (Paiement $p) => strtolower(trim((string) ($p->statut ?? ''))) === Paiement::STATUT_NON_PAYER
        );

        $reason = $hasOnlyNonPayer
            ? "Le paiement de ce dossier est marqué « non payer » et aucun paiement confirmé au nom de « {$personne->nom} » n'a été trouvé."
            : "Le paiement enregistré ne correspond pas au nom figurant sur le dossier ({$personne->nom} {$personne->prenom}).";

        return [
            'valid' => false,
            'reason' => $reason,
            'paiement' => null,
        ];
    }

    public function historiquePaiement()
    {
        return Paiement::all();
    }

    private function hasMinimumPaiementColumns(): bool
    {
        return $this->hasPaiementsTable()
            && $this->hasPaiementColumn('code_paiement')
            && $this->hasPaiementColumn('reference_paiement')
            && $this->hasPaiementColumn('nom');
    }

    private function hasPaiementsTable(): bool
    {
        return $this->checkSchemaCached('table:paiements', fn () => Schema::hasTable('paiements'));
    }

    private function hasPaiementColumn(string $column): bool
    {
        if (! $this->hasPaiementsTable()) {
            return false;
        }

        return $this->checkSchemaCached("col:paiements:{$column}", fn () => Schema::hasColumn('paiements', $column));
    }

    private function checkSchemaCached(string $key, callable $probe): bool
    {
        $conn = Schema::getConnection();
        if ($conn->getDriverName() === 'sqlite') {
            return (bool) $probe();
        }

        $cfg = $conn->getConfig();
        $scope = ($cfg['driver'] ?? 'db') . '|' . ($cfg['host'] ?? '') . '|' . ($cfg['database'] ?? '') . '|' . $key;
        if (array_key_exists($scope, self::$schemaCache)) {
            return self::$schemaCache[$scope];
        }

        try {
            $val = (bool) Cache::remember('schema_probe:' . md5($scope), 3600, fn () => (bool) $probe());
        } catch (\Throwable) {
            $val = (bool) $probe();
        }

        self::$schemaCache[$scope] = $val;

        return $val;
    }

    private function normalizeIdentity(?string $val): string
    {
        $clean = preg_replace('/\s+/', ' ', trim((string) $val)) ?? '';

        return mb_strtolower($clean, 'UTF-8');
    }
}
