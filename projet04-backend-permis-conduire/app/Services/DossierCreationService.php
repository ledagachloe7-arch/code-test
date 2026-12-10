<?php

namespace App\Services;

use App\Exceptions\DossierHttpException;
use App\Models\AutoEcole;
use App\Models\Candidat;
use App\Models\Dossier;
use App\Models\FormationAutoEcole;
use App\Models\Referentiel;
use App\Models\TypeDemande;
use App\Models\Utilisateur;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class DossierCreationService
{
    public const REGEX_FICHE_ENREGISTREMENT = '/^\d{5}X\d{5}$/i';

    public const OP_DUPLICATA = 'DUPLICATA';
    public const OP_FICHE_ENREGISTREMENT = 'FICHEENREGISTREMENT';
    public const OP_DUPLICATA_FICHE = 'DUPLICATAFICHEENREGISTREMENT';

    protected HPermisService $hPermisService;

    public function __construct(HPermisService $hPermisService)
    {
        $this->hPermisService = $hPermisService;
    }

    /**
     * Normalise un code type de demande (sans accents, espaces, tirets ni underscores).
     */
    public function normalizeOperationType(?string $name): string
    {
        $raw = strtoupper(trim((string) $name));
        return preg_replace('/[\s_-]+/', '', $raw) ?? '';
    }

    public function isFicheEnregistrementOperation(string $operationType): bool
    {
        return in_array($operationType, [self::OP_FICHE_ENREGISTREMENT, self::OP_DUPLICATA_FICHE], true);
    }

    /**
     * Indique si le type de demande est géré par le moteur strict DUPLICATA / FICHEENREGISTREMENT / DUPLICATAFICHEENREGISTREMENT.
     */
    public function isManagedDuplicataOperation(string $operationType): bool
    {
        return $operationType === self::OP_DUPLICATA || $this->isFicheEnregistrementOperation($operationType);
    }

    /**
     * Normalise un numéro de permis en conservant toutes les lettres intactes (y compris X).
     */
    public function normalizePermisNumber(?string $numero): string
    {
        return strtoupper(str_replace('-', '', trim((string) $numero)));
    }

    public function isFicheEnregistrementFormat(?string $numero): bool
    {
        $norm = $this->normalizePermisNumber($numero);
        return $norm !== '' && (bool) preg_match(self::REGEX_FICHE_ENREGISTREMENT, $norm);
    }

    public function containsLetterX(?string $numero): bool
    {
        return str_contains($this->normalizePermisNumber($numero), 'X');
    }

    /**
     * Extrait les codes de catégorie normalisés d'une chaîne (ex. "B, C" -> ["B", "C"]).
     *
     * @return string[]
     */
    public function extractCategoriesFromRow(array $row): array
    {
        $raw = (string) ($row['categorie'] ?? $row['type_permis'] ?? '');
        if (trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[,;\/]+/', strtoupper($raw)) ?: [];
        $categories = [];
        foreach ($parts as $part) {
            $clean = trim($part);
            if ($clean !== '' && !in_array($clean, $categories, true)) {
                $categories[] = $clean;
            }
        }

        return $categories;
    }

    /**
     * Retourne toutes les catégories uniques présentes dans une collection de lignes historiques.
     *
     * @return string[]
     */
    public function collectAllCategories(Collection $rows): array
    {
        $categories = [];
        foreach ($rows as $row) {
            foreach ($this->extractCategoriesFromRow($row) as $cat) {
                if (!in_array($cat, $categories, true)) {
                    $categories[] = $cat;
                }
            }
        }
        return $categories;
    }

    /**
     * Règle DUPLICATA : C, D, E interdits sans B ; F, A1, A autorisés sans B.
     *
     * @param  string[]  $categories
     */
    public function validateDuplicataCategoryDependency(array $categories): ?string
    {
        if (empty($categories)) {
            return null;
        }

        $hasB = false;
        $needsB = false;

        foreach ($categories as $cat) {
            $token = strtoupper(trim($cat));
            if ($token === 'B' || str_starts_with($token, 'BE')) {
                $hasB = true;
            }
            $firstLetter = substr($token, 0, 1);
            if (in_array($firstLetter, ['C', 'D', 'E'], true)) {
                $needsB = true;
            }
        }

        if ($needsB && !$hasB) {
            return "Les catégories C, D et E ne peuvent pas être présentes sans permis B dans l'historique (seules F, A1 et A sont autorisées sans B).";
        }

        return null;
    }

    /**
     * Étape 2 serveur : recherche dans h_permis + h_e_permis + registre_permis
     * et renvoie les enregistrements, l'état civil en lecture seule, les catégories disponibles
     * et les règles applicables selon le type de circuit choisi.
     */
    public function verifyForCreation(string $typeDemandeId, array $criteria): array
    {
        $typeDemande = TypeDemande::find($typeDemandeId);
        if (!$typeDemande) {
            throw ValidationException::withMessages([
                'type_demande_id' => ['Le type de demande sélectionné est introuvable.'],
            ]);
        }

        $operationType = $this->normalizeOperationType($typeDemande->name);
        $numeroSaisi = $this->normalizePermisNumber($criteria['numero_permis'] ?? null);

        $blockingReasons = [];

        if ($this->isFicheEnregistrementOperation($operationType) && $numeroSaisi !== '' && !$this->isFicheEnregistrementFormat($numeroSaisi)) {
            $blockingReasons[] = "Le numéro saisi [{$numeroSaisi}] ne respecte pas le format obligatoire de fiche d'enregistrement (5 chiffres + X + 5 chiffres, ex: 19991X00004).";
        }

        if ($operationType === self::OP_DUPLICATA && $numeroSaisi !== '' && $this->containsLetterX($numeroSaisi)) {
            $blockingReasons[] = "Le numéro saisi [{$numeroSaisi}] contient la lettre X, ce qui est interdit pour un DUPLICATA (Permis rose).";
        }

        $rows = $this->hPermisService->search([
            'numero_permis' => $numeroSaisi !== '' ? $numeroSaisi : null,
            'nom' => $criteria['nom'] ?? null,
            'prenom' => $criteria['prenom'] ?? null,
            'date_naissance' => $criteria['date_naissance'] ?? null,
        ]);

        if ($rows->isEmpty()) {
            return [
                'success' => false,
                'eligible' => false,
                'operation_type' => $operationType,
                'blocking_reasons' => !empty($blockingReasons)
                    ? $blockingReasons
                    : ["Aucun permis trouvé dans l'historique (h_permis / h_e_permis / registre)."],
                'permis' => [],
                'identite' => null,
                'categories_disponibles' => [],
                'rules' => $this->rulesPayloadForOperation($operationType),
                'cnepc' => $this->resolveCnepcContext(),
            ];
        }

        // Filtrage des lignes éligibles au circuit tout en conservant toutes les catégories de la personne
        $allPersonCategories = $this->collectAllCategories($rows);
        $eligibleRows = $rows->filter(function (array $row) use ($operationType) {
            $num = $this->normalizePermisNumber($row['numero_permis'] ?? '');
            if ($this->isFicheEnregistrementOperation($operationType)) {
                return $this->isFicheEnregistrementFormat($num);
            }
            if ($operationType === self::OP_DUPLICATA) {
                return $num !== '' && !$this->containsLetterX($num);
            }
            return true;
        })->values();

        if ($this->isFicheEnregistrementOperation($operationType)) {
            if ($eligibleRows->isEmpty()) {
                $blockingReasons[] = "Aucune fiche d'enregistrement au format 5 chiffres + X + 5 chiffres (ex: 19991X00004) n'a été trouvée pour cet usager.";
            } else {
                $catError = $this->validateDuplicataCategoryDependency($allPersonCategories);
                if ($catError !== null) {
                    $blockingReasons[] = $catError;
                }
            }
        }

        if ($operationType === self::OP_DUPLICATA) {
            if ($eligibleRows->isEmpty()) {
                $blockingReasons[] = "Aucun permis rose valide (sans la lettre X) n'a été trouvé pour cet usager.";
            } else {
                $eligibleCategories = $this->collectAllCategories($eligibleRows);
                $catError = $this->validateDuplicataCategoryDependency($eligibleCategories);
                if ($catError !== null) {
                    $blockingReasons[] = $catError;
                }
            }
        }

        $sourceForIdentity = $eligibleRows->first() ?? $rows->first();
        $identite = $sourceForIdentity ? [
            'nom' => $sourceForIdentity['nom'] ?? null,
            'prenom' => $sourceForIdentity['prenom'] ?? null,
            'sexe' => $sourceForIdentity['sexe'] ?? null,
            'date_naissance' => $sourceForIdentity['date_naissance'] ?? null,
            'lieu_naissance' => $sourceForIdentity['lieu_naissance'] ?? null,
            'nationalite' => $sourceForIdentity['nationalite'] ?? null,
            'numero_identite' => $sourceForIdentity['numero_identite'] ?? null,
        ] : null;

        $categoriesForSelection = $operationType === self::OP_DUPLICATA
            ? $this->collectAllCategories($eligibleRows)
            : $allPersonCategories;

        $categoriesOptions = $this->mapCategoriesToReferentiels($categoriesForSelection);

        return [
            'success' => empty($blockingReasons),
            'eligible' => empty($blockingReasons),
            'operation_type' => $operationType,
            'blocking_reasons' => array_values(array_unique($blockingReasons)),
            'permis' => ($eligibleRows->isNotEmpty() ? $eligibleRows : $rows)->values()->all(),
            'all_person_permis' => $rows->values()->all(),
            'identite' => $identite,
            'categories_disponibles' => $categoriesOptions,
            'rules' => $this->rulesPayloadForOperation($operationType),
            'cnepc' => $this->resolveCnepcContext(),
        ];
    }

    /**
     * Validation finale et préparation des champs serveur avant Dossier::create().
     */
    public function validateAndPreparePayload(array $data, ?Utilisateur $user = null): array
    {
        $typeDemandeId = $data['type_demande_id'] ?? null;
        if (empty($typeDemandeId)) {
            return $data;
        }

        $typeDemande = TypeDemande::find($typeDemandeId);
        if (!$typeDemande) {
            return $data;
        }

        $operationType = $this->normalizeOperationType($typeDemande->name);
        $candidat = !empty($data['candidat_id']) ? Candidat::with('personne')->find($data['candidat_id']) : null;

        if (!$this->isManagedDuplicataOperation($operationType)) {
            if ($operationType === 'NOUVEAUPERMIS') {
                if (!empty($data['date_de_dobtention_du_permis']) && $candidat?->date_naissance) {
                    $this->assertDateObtentionAtLeast17(
                        $candidat->date_naissance,
                        $data['date_de_dobtention_du_permis'],
                        (string) ($data['numero_permis'] ?? ''),
                        'permis B d\'origine'
                    );
                }
            } else {
                $this->assertNonManagedExistingPermitChecks($data, $candidat);
            }

            unset($data['derniere_categorie'], $data['selected_permis_numeros']);
            return $data;
        }

        $selectedNumeros = array_values(array_unique(array_filter(array_map(
            fn ($n) => $this->normalizePermisNumber((string) $n),
            is_array($data['selected_permis_numeros'] ?? null) ? $data['selected_permis_numeros'] : []
        ))));
        if (empty($selectedNumeros) && !empty($data['data_categorie']) && is_array($data['data_categorie'])) {
            $isFicheOp = $this->isFicheEnregistrementOperation($operationType);
            foreach ($data['data_categorie'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $rawSource = $item['numero_permis'] ?? (!$isFicheOp ? ($item['codification_code'] ?? '') : '');
                $code = $this->normalizePermisNumber((string) $rawSource);
                if ($code !== '') {
                    $selectedNumeros[] = $code;
                }
            }
            $selectedNumeros = array_values(array_unique($selectedNumeros));
        }
        $requestedNumero = $this->normalizePermisNumber($data['numero_permis'] ?? ($selectedNumeros[0] ?? ''));

        // Recherche côté serveur dans h_permis + h_e_permis + registre_permis
        $historyRows = $this->resolveAuthoritativeHistory($requestedNumero, $selectedNumeros, $data['candidat_id'] ?? null);

        if ($historyRows->isEmpty()) {
            throw ValidationException::withMessages([
                'numero_permis' => ["Aucun permis trouvé dans l'historique (h_permis / h_e_permis / registre) pour cet usager."],
            ]);
        }

        if ($this->isFicheEnregistrementOperation($operationType)) {
            return $this->prepareDuplicataFicheEnregistrement($data, $historyRows, $requestedNumero, $selectedNumeros, $candidat);
        }

        return $this->prepareDuplicataRose($data, $historyRows, $requestedNumero, $selectedNumeros, $candidat);
    }

    private function prepareDuplicataFicheEnregistrement(
        array $data,
        Collection $historyRows,
        string $requestedNumero,
        array $selectedNumeros,
        ?Candidat $candidat = null
    ): array {
        // 1. Le numéro principal doit impérativement respecter 5 chiffres + X + 5 chiffres
        $ficheRow = null;
        if ($requestedNumero !== '') {
            if (!$this->isFicheEnregistrementFormat($requestedNumero)) {
                throw ValidationException::withMessages([
                    'numero_permis' => ["Pour une fiche d'enregistrement, le numéro de permis doit impérativement respecter le format 5 chiffres + X + 5 chiffres (ex: 19991X00004)."],
                ]);
            }
            $ficheRow = $historyRows->first(
                fn (array $r) => $this->normalizePermisNumber($r['numero_permis'] ?? '') === $requestedNumero
            );
        }

        if (!$ficheRow) {
            $ficheRow = $historyRows->first(
                fn (array $r) => $this->isFicheEnregistrementFormat($r['numero_permis'] ?? '')
            );
        }

        if (!$ficheRow) {
            throw ValidationException::withMessages([
                'numero_permis' => ["Aucune fiche d'enregistrement valide au format 5 chiffres + X + 5 chiffres (ex: 19991X00004) trouvée dans l'historique."],
            ]);
        }

        $numeroIntact = $this->normalizePermisNumber($ficheRow['numero_permis']);

        // 2. numero_origine_permis est impérativement présent (format libre selon le pays)
        $numeroOrigine = trim((string) ($data['numero_origine_permis'] ?? $ficheRow['numero_origine_permis'] ?? ''));
        if ($numeroOrigine === '') {
            throw ValidationException::withMessages([
                'numero_origine_permis' => ["Le numéro de permis d'origine est obligatoire pour une fiche d'enregistrement."],
            ]);
        }

        // 3. Étape 5 : validation de la dépendance B pour C/D/E (F, A1, A autorisées sans B) + dernière catégorie
        $allowedCategories = $this->collectAllCategories($historyRows);
        $selectedRows = $this->filterRowsForSelection($historyRows, $selectedNumeros, $ficheRow);
        if (!$selectedRows->contains(fn ($r) => $this->normalizePermisNumber($r['numero_permis'] ?? '') === $numeroIntact)) {
            $selectedRows->prepend($ficheRow);
        }

        $categoriesForDependencyCheck = !empty($selectedNumeros)
            ? array_values(array_unique(array_merge($this->collectAllCategories($selectedRows), $allowedCategories)))
            : $allowedCategories;
        $catError = $this->validateDuplicataCategoryDependency($categoriesForDependencyCheck);
        if ($catError !== null) {
            throw ValidationException::withMessages([
                'selected_permis_numeros' => [$catError],
            ]);
        }

        [$derniereCategorie, $referentiel] = $this->resolveAndValidateDerniereCategorie(
            $data,
            $allowedCategories
        );

        $submittedCodifications = [];
        $submittedClasses = [];
        $submittedHasDataCategorie = !empty($data['data_categorie']) && is_array($data['data_categorie']);
        if ($submittedHasDataCategorie) {
            foreach ($data['data_categorie'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $rawClasse = strtoupper(trim((string) ($item['classe'] ?? '')));
                $codif = trim((string) ($item['codification_code'] ?? ''));
                if ($rawClasse === '') {
                    continue;
                }
                foreach (preg_split('/[,;\/]+/', $rawClasse) ?: [] as $part) {
                    $cleanCat = strtoupper(trim($part));
                    if ($cleanCat !== '' && $cleanCat !== 'X') {
                        $submittedClasses[$cleanCat] = true;
                        if ($codif !== '') {
                            $submittedCodifications[$cleanCat] = $codif;
                        }
                    }
                }
            }

            if (!empty($submittedClasses)) {
                $filteredByClass = $selectedRows->filter(function (array $row) use ($submittedClasses) {
                    foreach ($this->extractCategoriesFromRow($row) as $c) {
                        if (isset($submittedClasses[strtoupper(trim((string) $c))])) {
                            return true;
                        }
                    }
                    return false;
                })->values();
                if ($filteredByClass->isNotEmpty()) {
                    $selectedRows = $filteredByClass;
                }
            }

            $requiredCodifCategories = !empty($submittedClasses)
                ? array_keys($submittedClasses)
                : $this->collectAllCategories($selectedRows);

            foreach ($requiredCodifCategories as $cat) {
                $catKey = strtoupper(trim((string) $cat));
                if ($catKey !== '' && $catKey !== 'X' && empty($submittedCodifications[$catKey])) {
                    throw ValidationException::withMessages([
                        'data_categorie' => ["La codification de la catégorie [{$catKey}] est obligatoire pour une fiche d'enregistrement."],
                    ]);
                }
            }
        }

        if (!$candidat && !empty($data['candidat_id'])) {
            $candidat = Candidat::with('personne')->find($data['candidat_id']);
        }

        $this->assertDossierMatchesAuthoritativeHistory($data, $ficheRow, $selectedRows, $candidat);
        $this->assertMinimumObtentionAge17($data, $selectedRows, $ficheRow, $candidat);

        return $this->finalizePreparedDossierData(
            $data,
            $ficheRow,
            $selectedRows,
            $numeroIntact,
            $numeroOrigine,
            $derniereCategorie,
            $referentiel,
            $submittedCodifications,
            array_keys($submittedClasses)
        );
    }

    private function prepareDuplicataRose(
        array $data,
        Collection $historyRows,
        string $requestedNumero,
        array $selectedNumeros,
        ?Candidat $candidat = null
    ): array {
        // 1. Bloquer tout numéro contenant X
        if ($requestedNumero !== '' && $this->containsLetterX($requestedNumero)) {
            throw ValidationException::withMessages([
                'numero_permis' => ["Le numéro [{$requestedNumero}] contient la lettre X et ne peut pas être utilisé dans le circuit DUPLICATA (Permis rose)."],
            ]);
        }

        foreach ($selectedNumeros as $num) {
            if ($this->containsLetterX($num)) {
                throw ValidationException::withMessages([
                    'selected_permis_numeros' => ["Le numéro [{$num}] contient la lettre X et est interdit pour un DUPLICATA (Permis rose)."],
                ]);
            }
        }

        // Filtrer les lignes historiques sans X
        $roseRows = $historyRows->filter(function (array $row) {
            $num = $this->normalizePermisNumber($row['numero_permis'] ?? '');
            return $num !== '' && !$this->containsLetterX($num);
        })->values();

        if ($roseRows->isEmpty()) {
            throw ValidationException::withMessages([
                'numero_permis' => ["Aucun permis rose valide (sans X) trouvé dans l'historique pour cet usager."],
            ]);
        }

        $principalRow = $requestedNumero !== ''
            ? $roseRows->first(fn (array $r) => $this->normalizePermisNumber($r['numero_permis'] ?? '') === $requestedNumero)
            : null;

        if ($requestedNumero !== '' && !$principalRow) {
            throw ValidationException::withMessages([
                'numero_permis' => ["Le numéro de permis [{$requestedNumero}] est introuvable dans l'historique de l'usager."],
            ]);
        }

        if (!$principalRow) {
            $principalRow = $roseRows->first();
        }

        $selectedRows = $this->filterRowsForSelection($roseRows, $selectedNumeros, $principalRow);

        // 2. Contrôle C, D, E => B obligatoire ; F, A1, A autorisés sans B
        $selectedCategories = $this->collectAllCategories($selectedRows);
        $catError = $this->validateDuplicataCategoryDependency($selectedCategories);
        if ($catError !== null) {
            throw ValidationException::withMessages([
                'selected_permis_numeros' => [$catError],
            ]);
        }

        // 3. Étape 5 : validation de la dernière catégorie contre l'historique
        $allowedCategories = $this->collectAllCategories($roseRows);
        [$derniereCategorie, $referentiel] = $this->resolveAndValidateDerniereCategorie(
            $data,
            $allowedCategories
        );

        // Le numéro principal du dossier est toujours celui de la catégorie B lorsque l'usager la détient ;
        // la dernière catégorie sélectionnée sert uniquement à résoudre le référentiel (referenciel_id).
        $rowCategorieB = $selectedRows->first(
            fn (array $r) => in_array('B', $this->extractCategoriesFromRow($r), true)
        );
        if ($rowCategorieB) {
            $principalRow = $rowCategorieB;
        }

        $numeroIntact = $this->normalizePermisNumber($principalRow['numero_permis']);
        $numeroOrigine = $data['numero_origine_permis'] ?? $principalRow['numero_origine_permis'] ?? null;

        if (!$candidat && !empty($data['candidat_id'])) {
            $candidat = Candidat::with('personne')->find($data['candidat_id']);
        }

        $this->assertDossierMatchesAuthoritativeHistory($data, $principalRow, $selectedRows, $candidat);
        $this->assertMinimumObtentionAge17($data, $selectedRows, $principalRow, $candidat);

        return $this->finalizePreparedDossierData(
            $data,
            $principalRow,
            $selectedRows,
            $numeroIntact,
            $numeroOrigine,
            $derniereCategorie,
            $referentiel
        );
    }

    private function resolveAuthoritativeHistory(?string $requestedNumero, array $selectedNumeros, ?string $candidatId): Collection
    {
        $rows = collect([]);
        $numerosToSearch = array_values(array_unique(array_filter(array_merge(
            $requestedNumero ? [$requestedNumero] : [],
            $selectedNumeros
        ))));

        foreach ($numerosToSearch as $num) {
            $found = $this->hPermisService->search(['numero_permis' => $num]);
            $rows = $rows->concat($found);
        }

        if ($rows->isEmpty() && !empty($candidatId)) {
            $candidat = Candidat::with('personne')->find($candidatId);
            if ($candidat && $candidat->personne) {
                $rows = $this->hPermisService->search([
                    'nom' => $candidat->personne->nom,
                    'prenom' => $candidat->personne->prenom,
                    'date_naissance' => $candidat->date_naissance?->format('Y-m-d'),
                    'lieu_naissance' => $candidat->lieu_naissance,
                ]);
            }
        }

        if ($rows->isEmpty()) {
            return $rows;
        }

        $reference = $rows->first();
        if (!empty($reference['nom'])) {
            $byIdentity = $this->hPermisService->search([
                'nom' => $reference['nom'] ?? null,
                'prenom' => $reference['prenom'] ?? null,
                'date_naissance' => $reference['date_naissance'] ?? null,
                'lieu_naissance' => $reference['lieu_naissance'] ?? null,
            ]);
            $rows = $rows->concat($byIdentity);
        }

        // Déduplication par (numero_permis|categorie) + filtrage strict même identité (nom, prénom, date et lieu de naissance)
        $seen = [];
        $unique = collect([]);
        foreach ($rows as $row) {
            if (!$this->hPermisService->matchesSamePersonIdentity($reference, $row)) {
                continue;
            }
            $key = $this->normalizePermisNumber($row['numero_permis'] ?? '') . '|' . strtoupper(trim((string) ($row['categorie'] ?? '')));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $unique->push($row);
            }
        }

        return $unique;
    }

    private function filterRowsForSelection(Collection $pool, array $selectedNumeros, array $fallbackRow): Collection
    {
        if (empty($selectedNumeros)) {
            return $pool->isNotEmpty() ? $pool->values() : collect([$fallbackRow]);
        }

        $selected = $pool->filter(function (array $row) use ($selectedNumeros) {
            $num = $this->normalizePermisNumber($row['numero_permis'] ?? '');
            return in_array($num, $selectedNumeros, true);
        })->values();

        if ($selected->isNotEmpty()) {
            return $selected;
        }

        return $pool->isNotEmpty() ? $pool->values() : collect([$fallbackRow]);
    }

    /**
     * Valide que la dernière catégorie sélectionnée appartient bien à l'historique h_permis/h_e_permis/registre.
     *
     * @return array{0: string, 1: Referentiel|null}
     */
    private function resolveAndValidateDerniereCategorie(array $data, array $allowedCategories): array
    {
        $derniereCategorie = strtoupper(trim((string) ($data['derniere_categorie'] ?? '')));

        $referentiel = null;
        if ($derniereCategorie === '' && !empty($data['referenciel_id'])) {
            $referentiel = Referentiel::find($data['referenciel_id']);
            if ($referentiel && !empty($referentiel->code)) {
                $derniereCategorie = strtoupper(trim((string) $referentiel->code));
            }
        }

        if ($derniereCategorie === '') {
            throw ValidationException::withMessages([
                'derniere_categorie' => ['La sélection de la dernière catégorie est obligatoire.'],
            ]);
        }

        $allowedUpper = array_map(fn ($c) => strtoupper(trim((string) $c)), $allowedCategories);
        if (!in_array($derniereCategorie, $allowedUpper, true)) {
            $liste = !empty($allowedUpper) ? implode(', ', $allowedUpper) : 'aucune';
            throw ValidationException::withMessages([
                'derniere_categorie' => ["La catégorie sélectionnée [{$derniereCategorie}] ne correspond à aucune catégorie présente dans l'historique permis de l'usager (trouvées : {$liste})."],
            ]);
        }

        if (!$referentiel) {
            $referentiel = $this->findReferentielByCategoryCode($derniereCategorie);
        }

        return [$derniereCategorie, $referentiel];
    }

    private function finalizePreparedDossierData(
        array $data,
        array $principalRow,
        Collection $selectedRows,
        string $numeroIntact,
        ?string $numeroOrigine,
        string $derniereCategorie,
        ?Referentiel $referentiel,
        array $submittedCodifications = [],
        array $restrictToClasses = []
    ): array {
        // Verrouillage des métadonnées depuis l'historique (tolère null si absent en base)
        $data['numero_permis'] = $numeroIntact;
        $data['numero_origine_permis'] = $numeroOrigine !== null && trim($numeroOrigine) !== '' ? trim($numeroOrigine) : null;
        $fallbackLieu = !empty($data['lieu_de_dobtention_du_permis']) ? trim((string) $data['lieu_de_dobtention_du_permis']) : null;
        $fallbackDateObtention = !empty($data['date_de_dobtention_du_permis'])
            ? Carbon::parse((string) $data['date_de_dobtention_du_permis'])->format('Y-m-d')
            : null;
        $data['lieu_de_dobtention_du_permis'] = !empty($principalRow['lieu_obtention']) ? $principalRow['lieu_obtention'] : $fallbackLieu;
        $data['date_de_dobtention_du_permis'] = !empty($principalRow['date_obtention']) ? $principalRow['date_obtention'] : $fallbackDateObtention;
        $data['date_de_delivrance_du_permis'] = !empty($principalRow['date_validite']) ? $principalRow['date_validite'] : null;
        $data['date_expiration'] = !empty($principalRow['date_validite']) ? $principalRow['date_validite'] : null;

        if ($referentiel) {
            $data['referenciel_id'] = $referentiel->id;
        }

        $allowedClasseSet = array_flip(array_map(fn ($c) => strtoupper(trim((string) $c)), $restrictToClasses));

        // Construction de data_categorie directement depuis les enregistrements historiques (sans modifier X)
        $dataCategorie = [];
        $seenCategories = [];
        foreach ($selectedRows as $row) {
            $num = $this->normalizePermisNumber($row['numero_permis'] ?? '');
            $cats = $this->extractCategoriesFromRow($row);
            if (empty($cats)) {
                $cats = [$derniereCategorie];
            }
            foreach ($cats as $cat) {
                $catKey = strtoupper(trim((string) $cat));
                if (!empty($allowedClasseSet) && !isset($allowedClasseSet[$catKey])) {
                    continue;
                }
                $defaultCode = $num !== '' ? $num : $numeroIntact;
                $code = ($catKey !== '' && isset($submittedCodifications[$catKey]))
                    ? $submittedCodifications[$catKey]
                    : $defaultCode;
                $dedupKey = $catKey . '|' . $code;
                if (isset($seenCategories[$dedupKey])) {
                    continue;
                }
                $seenCategories[$dedupKey] = true;
                $dataCategorie[] = [
                    'classe' => $cat,
                    'ville' => !empty($row['lieu_obtention']) ? $row['lieu_obtention'] : $fallbackLieu,
                    'codification_code' => $code,
                    'valable_du' => !empty($row['date_obtention']) ? $row['date_obtention'] : $fallbackDateObtention,
                    'jusqu_au' => !empty($row['date_validite']) ? $row['date_validite'] : null,
                ];
            }
        }
        $data['data_categorie'] = $dataCategorie;

        // Conservation / résolution serveur de auto_ecole_id (formation_id conservé si fourni)
        if (empty($data['auto_ecole_id'])) {
            $cnepc = $this->resolveCnepcContext($referentiel?->id, $derniereCategorie);
            if (!empty($cnepc['auto_ecole_id'])) {
                $data['auto_ecole_id'] = $cnepc['auto_ecole_id'];
            }
        }

        unset($data['derniere_categorie'], $data['selected_permis_numeros']);

        return $data;
    }

    /**
     * Vérifie que l'usager avait au moins 17 ans à la date d'obtention de chaque catégorie/permis (sinon HTTP 410).
     */
    private function assertMinimumObtentionAge17(
        array $data,
        Collection $selectedRows,
        array $principalRow,
        ?Candidat $candidat
    ): void {
        $rawBirth = $candidat?->date_naissance ?? ($principalRow['date_naissance'] ?? null);
        if (empty($rawBirth)) {
            throw new DossierHttpException(
                "Impossible de vérifier l'âge à l'obtention : date de naissance manquante.",
                410,
                ['date_naissance' => ["Date de naissance requise pour vérifier l'âge minimum (17 ans)."]]
            );
        }

        $fallbackDateObtention = $data['date_de_dobtention_du_permis'] ?? null;

        foreach ($selectedRows as $row) {
            $rawObtention = !empty($row['date_obtention']) ? $row['date_obtention'] : $fallbackDateObtention;
            $num = $this->normalizePermisNumber($row['numero_permis'] ?? ($principalRow['numero_permis'] ?? ''));
            $cats = implode(', ', $this->extractCategoriesFromRow($row));

            if (empty($rawObtention)) {
                throw new DossierHttpException(
                    "La date d'obtention du permis ne peut pas être vide (permis {$num}" . ($cats !== '' ? " — cat. {$cats}" : '') . ').',
                    410,
                    ['date_de_dobtention_du_permis' => ["Date d'obtention manquante en base et dans le dossier."]]
                );
            }

            $this->assertDateObtentionAtLeast17($rawBirth, $rawObtention, $num, $cats);
        }
    }

    private function assertDateObtentionAtLeast17(
        mixed $rawBirth,
        mixed $rawObtention,
        string $numeroPermis = '',
        string $categorieLabel = ''
    ): void {
        try {
            $birth = Carbon::parse($rawBirth)->startOfDay();
            $obtention = Carbon::parse($rawObtention)->startOfDay();
        } catch (\Throwable) {
            throw new DossierHttpException(
                "Format de date invalide pour la vérification d'âge à l'obtention du permis.",
                410,
                ['date_de_dobtention_du_permis' => ["Format de date invalide."]]
            );
        }

        if ($obtention->lt($birth->copy()->addYears(17))) {
            $age = max(0, (int) $birth->diffInYears($obtention, false));
            $detail = trim(($numeroPermis !== '' ? "permis {$numeroPermis}" : '') . ($categorieLabel !== '' ? " ({$categorieLabel})" : ''));

            throw new DossierHttpException(
                "Création refusée : l'usager avait moins de 17 ans ({$age} ans) à la date d'obtention ({$obtention->format('Y-m-d')})" . ($detail !== '' ? " pour {$detail}" : '') . '.',
                410,
                ['date_de_dobtention_du_permis' => ["L'usager doit avoir au moins 17 ans à la date d'obtention du permis (âge calculé : {$age} ans)."]]
            );
        }
    }

    /**
     * Vérifie que le numéro de permis, le nom, le prénom et la date de naissance du dossier correspondent à h_permis/h_e_permis
     * (en tenant compte des corrections validées par une MISE_A_JOUR antérieure sur ce candidat) — sinon HTTP 421.
     */
    private function assertDossierMatchesAuthoritativeHistory(
        array $data,
        array $principalRow,
        Collection $selectedRows,
        ?Candidat $candidat
    ): void {
        $requestedNumero = $this->normalizePermisNumber($data['numero_permis'] ?? '');
        $rowNums = $selectedRows->map(fn (array $r) => $this->normalizePermisNumber($r['numero_permis'] ?? ''))->filter()->all();
        $principalNum = $this->normalizePermisNumber($principalRow['numero_permis'] ?? '');

        if ($requestedNumero !== '' && $requestedNumero !== $principalNum && !in_array($requestedNumero, $rowNums, true)) {
            throw new DossierHttpException(
                "Le numéro de permis du dossier [{$requestedNumero}] ne correspond à aucun permis dans l'historique h_permis.",
                421,
                ['numero_permis' => ["Numéro de permis non concordant avec h_permis ({$principalNum})."]]
            );
        }

        if (!$candidat || !$candidat->personne) {
            return;
        }

        $normText = static fn ($v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) ($v ?? ''))) ?? '', 'UTF-8');
        $normDate = static function ($v): ?string {
            if ($v === null || $v === '') {
                return null;
            }
            try {
                return Carbon::parse($v)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        };

        // Récupérer les corrections antérieures issues de MISE_A_JOUR sur d'éventuels dossiers existants du candidat.
        $auditedCorrections = $this->loadPreviousMiseAJourCorrectionsForCandidat($candidat->id);

        $dossierNom = $normText($candidat->personne->nom);
        $dossierPrenom = $normText($candidat->personne->prenom);
        $dossierBirth = $normDate($candidat->date_naissance);

        $histNom = $normText($principalRow['nom'] ?? '');
        $histPrenom = $normText($principalRow['prenom'] ?? '');
        $histBirth = $normDate($principalRow['date_naissance'] ?? null);

        $mismatches = [];

        if ($histNom !== '' && $dossierNom !== $histNom) {
            if (!$this->matchesAuditedUpdate($auditedCorrections['nom'] ?? [], $histNom, $dossierNom)) {
                $mismatches['nom'] = "Nom du dossier (« {$candidat->personne->nom} ») différent de h_permis (« " . ($principalRow['nom'] ?? '') . ' »).';
            }
        }

        if ($histPrenom !== '' && $dossierPrenom !== $histPrenom) {
            if (!$this->matchesAuditedUpdate($auditedCorrections['prenom'] ?? [], $histPrenom, $dossierPrenom)) {
                $mismatches['prenom'] = "Prénom du dossier (« {$candidat->personne->prenom} ») différent de h_permis (« " . ($principalRow['prenom'] ?? '') . ' »).';
            }
        }

        if ($histBirth !== null) {
            if ($dossierBirth === null || $dossierBirth !== $histBirth) {
                if (!$dossierBirth || !$this->matchesAuditedUpdate($auditedCorrections['date_naissance'] ?? [], $histBirth, $dossierBirth)) {
                    $mismatches['date_naissance'] = "Date de naissance du dossier (« " . ($dossierBirth ?? 'vide') . " ») différente de h_permis (« {$histBirth} »).";
                }
            }
        }

        if (!empty($mismatches)) {
            throw new DossierHttpException(
                'Les informations du dossier ne correspondent pas à h_permis : ' . implode(' ', array_values($mismatches)),
                421,
                $mismatches
            );
        }
    }

    /**
     * Contrôles d'âge (410) et de concordance h_permis (421) pour les types hors DUPLICATA/FE (ex: RENOUVELLEMENT, CONVERSION).
     */
    private function assertNonManagedExistingPermitChecks(array $data, ?Candidat $candidat): void
    {
        $requestedNumero = $this->normalizePermisNumber($data['numero_permis'] ?? '');
        $historyRows = $requestedNumero !== ''
            ? $this->hPermisService->search(['numero_permis' => $requestedNumero])
            : collect([]);

        $principalRow = $historyRows->first();
        if ($principalRow) {
            $this->assertDossierMatchesAuthoritativeHistory($data, $principalRow, $historyRows, $candidat);
        }

        $rawDateObtention = !empty($principalRow['date_obtention'])
            ? $principalRow['date_obtention']
            : ($data['date_de_dobtention_du_permis'] ?? null);

        if (!empty($rawDateObtention) && $candidat?->date_naissance) {
            $this->assertDateObtentionAtLeast17(
                $candidat->date_naissance,
                $rawDateObtention,
                $requestedNumero
            );
        } elseif ($requestedNumero !== '' && empty($rawDateObtention)) {
            throw new DossierHttpException(
                "La date d'obtention du permis est obligatoire pour vérifier l'âge minimum (17 ans).",
                410,
                ['date_de_dobtention_du_permis' => ["Date d'obtention manquante."]]
            );
        }
    }

    private function hasWorkflowContextColumn(): bool
    {
        $conn = Schema::getConnection();
        if ($conn->getDriverName() === 'sqlite') {
            return Schema::hasTable('dossiers') && Schema::hasColumn('dossiers', 'workflow_context');
        }

        $cfg = $conn->getConfig();
        $scope = ($cfg['driver'] ?? 'db') . '|' . ($cfg['host'] ?? '') . '|' . ($cfg['database'] ?? '') . '|dossiers.workflow_context';

        try {
            return (bool) Cache::remember('schema_probe:' . md5($scope), 3600, function () {
                return Schema::hasTable('dossiers') && Schema::hasColumn('dossiers', 'workflow_context');
            });
        } catch (\Throwable) {
            return Schema::hasTable('dossiers') && Schema::hasColumn('dossiers', 'workflow_context');
        }
    }

    /**
     * @return array<string, list<array{avant: string, apres: string}>>
     */
    private function loadPreviousMiseAJourCorrectionsForCandidat(string $candidatId): array
    {
        if (!$this->hasWorkflowContextColumn()) {
            return [];
        }

        $normText = static fn ($v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) ($v ?? ''))) ?? '', 'UTF-8');
        $out = [];

        $previous = Dossier::query()
            ->where('candidat_id', $candidatId)
            ->whereNotNull('workflow_context')
            ->get(['workflow_context']);

        foreach ($previous as $d) {
            $audits = data_get($d->workflow_context, 'mise_a_jour_audits', []);
            if (!is_array($audits)) {
                continue;
            }
            foreach ($audits as $audit) {
                $changes = is_array($audit['changes'] ?? null) ? $audit['changes'] : [];
                foreach (['nom', 'prenom', 'date_naissance'] as $field) {
                    if (!isset($changes[$field]) || !is_array($changes[$field])) {
                        continue;
                    }
                    $avant = $normText($changes[$field]['avant'] ?? '');
                    $apres = $normText($changes[$field]['apres'] ?? '');
                    if ($avant !== '' && $apres !== '') {
                        $out[$field][] = ['avant' => $avant, 'apres' => $apres];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array{avant: string, apres: string}>  $pairs
     */
    private function matchesAuditedUpdate(array $pairs, string $expectedHistoryValue, string $actualValue): bool
    {
        foreach ($pairs as $pair) {
            if ($pair['avant'] === $expectedHistoryValue && $pair['apres'] === $actualValue) {
                return true;
            }
        }

        // Chaînage si plusieurs MISE_A_JOUR successives ont modifié le même champ
        $reachable = [$expectedHistoryValue];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($pairs as $pair) {
                if (in_array($pair['avant'], $reachable, true) && !in_array($pair['apres'], $reachable, true)) {
                    $reachable[] = $pair['apres'];
                    $changed = true;
                }
            }
        }

        return in_array($actualValue, $reachable, true);
    }

    private function findReferentielByCategoryCode(string $category): ?Referentiel
    {
        $cat = strtoupper(trim($category));
        if ($cat === '') {
            return null;
        }

        $refs = Referentiel::where('type_ref', 'type_permis')->get();

        $exact = $refs->first(fn ($r) => strtoupper(trim((string) $r->code)) === $cat);
        if ($exact) {
            return $exact;
        }

        return $refs->first(function ($r) use ($cat) {
            $lib = strtoupper(trim((string) $r->libelle));
            return str_contains($lib, 'PERMIS ' . $cat) || str_contains($lib, 'CATEGORIE ' . $cat);
        });
    }

    /**
     * @param  string[]  $categories
     */
    private function mapCategoriesToReferentiels(array $categories): array
    {
        $refs = Referentiel::where('type_ref', 'type_permis')->get();

        return array_values(array_map(function (string $cat) use ($refs) {
            $catUpper = strtoupper(trim($cat));
            $ref = $refs->first(fn ($r) => strtoupper(trim((string) $r->code)) === $catUpper)
                ?? $refs->first(fn ($r) => str_contains(strtoupper((string) $r->libelle), 'PERMIS ' . $catUpper));

            return [
                'code' => $catUpper,
                'libelle' => $ref?->libelle ?? ('Permis ' . $catUpper),
                'referenciel_id' => $ref?->id,
            ];
        }, $categories));
    }

    private function resolveCnepcContext(?string $referencielId = null, ?string $categoryCode = null): array
    {
        $cnepc = AutoEcole::whereRaw('UPPER(TRIM(nom_auto_ecole)) = ?', ['CNEPC'])->first()
            ?? AutoEcole::where('nom_auto_ecole', 'LIKE', '%CNEPC%')->first();

        if (!$cnepc) {
            return [
                'auto_ecole_id' => null,
                'nom_auto_ecole' => null,
                'formations' => [],
                'recommended_formation_id' => null,
            ];
        }

        $formations = FormationAutoEcole::with('typePermis')
            ->where('auto_ecole_id', $cnepc->id)
            ->get();

        $recommended = null;
        if ($referencielId) {
            $recommended = $formations->first(fn ($f) => $f->type_permis_id === $referencielId);
        }
        if (!$recommended && $categoryCode) {
            $catUpper = strtoupper(trim($categoryCode));
            $recommended = $formations->first(
                fn ($f) => strtoupper(trim((string) ($f->typePermis?->code ?? ''))) === $catUpper
            );
        }

        return [
            'auto_ecole_id' => $cnepc->id,
            'nom_auto_ecole' => $cnepc->nom_auto_ecole,
            'formations' => $formations->map(fn ($f) => [
                'id' => $f->id,
                'type_permis_id' => $f->type_permis_id,
                'type_permis' => $f->typePermis ? [
                    'id' => $f->typePermis->id,
                    'code' => $f->typePermis->code,
                    'libelle' => $f->typePermis->libelle,
                ] : null,
                'montant' => $f->montant,
            ])->values()->all(),
            'recommended_formation_id' => $recommended?->id,
        ];
    }

    private function rulesPayloadForOperation(string $operationType): array
    {
        $isFiche = $this->isFicheEnregistrementOperation($operationType);

        return [
            'dgdi_blocking' => false,
            'fields_readonly' => $this->isManagedDuplicataOperation($operationType),
            'requires_x_format' => $isFiche,
            'forbids_x' => $operationType === self::OP_DUPLICATA,
            'requires_numero_origine_permis' => $isFiche,
            'requires_b_for_cde' => $this->isManagedDuplicataOperation($operationType),
            'allowed_without_b' => ['F', 'A1', 'A'],
            'requires_derniere_categorie' => $this->isManagedDuplicataOperation($operationType),
        ];
    }
}
