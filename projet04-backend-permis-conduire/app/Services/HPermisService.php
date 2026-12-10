<?php

namespace App\Services;

use App\Models\HEPermis;
use App\Models\HPermis;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class HPermisService
{
    /**
     * Sources Eloquent consultées par la recherche unifiée (extensible).
     *
     * @return array<string, class-string<\Illuminate\Database\Eloquent\Model>>
     */
    protected function permitModelSources(): array
    {
        return [
            'h_permis' => HPermis::class,
            'h_e_permis' => HEPermis::class,
        ];
    }

    public function createPermis(array $data)
    {
        // Liste des champs qui sont des dates
        $dateFields = ['date_naissance', 'date_obtention', 'date_validite', 'date_renou1', 'date_renou2', 'date_renou3'];

        foreach ($dateFields as $field) {
            if (!empty($data[$field])) {
                // Transforme le format ISO en format Y-m-d (1990-05-15)
                $data[$field] = Carbon::parse($data[$field])->format('Y-m-d');
            }
        }

        return HPermis::create($data);
    }

    public function getAll()
    {
        return HPermis::all();
    }

    /**
     * Recherche unifiée dans toutes les sources d'historique permis
     * (h_permis, h_e_permis, registre_permis et futures sources configurées).
     *
     * Si une personne est identifiée (nom+prénom, numero_permis ou nomNumeroPermis),
     * retourne l'ensemble de ses enregistrements / catégories sur toutes les sources.
     */
    public function search(array $criteria): Collection
    {
        $nom = $this->normalizeString($criteria['nom'] ?? null);
        $prenom = $this->normalizeString($criteria['prenom'] ?? null);
        $dateNaissance = $this->normalizeDate($criteria['date_naissance'] ?? null);
        $lieuNaissance = $this->normalizeString($criteria['lieu_naissance'] ?? null);
        $numeroPermis = $this->normalizeString($criteria['numero_permis'] ?? null);
        $nomNumeroPermis = $this->normalizeString($criteria['nomNumeroPermis'] ?? null);

        if ($nom === '' && $prenom === '' && $dateNaissance === null && $lieuNaissance === '' && $numeroPermis === '' && $nomNumeroPermis === '') {
            return collect([]);
        }

        $premiersResultats = $this->queryAllSources($nom, $prenom, $dateNaissance, $numeroPermis, $nomNumeroPermis);

        if ($lieuNaissance !== '') {
            $lieuLower = mb_strtolower($lieuNaissance, 'UTF-8');
            $premiersResultats = $premiersResultats->filter(function (array $row) use ($lieuLower) {
                $rowLieu = mb_strtolower(trim((string) ($row['lieu_naissance'] ?? '')), 'UTF-8');
                return $rowLieu === '' || $rowLieu === $lieuLower;
            })->values();
        }

        if ($premiersResultats->isEmpty()) {
            return collect([]);
        }

        // Personne identifiée → 2e recherche pour ramener toutes ses catégories sur toutes les sources (même identité stricte)
        $personneIdentifiee = ($nom !== '' && $prenom !== '') || $numeroPermis !== '' || $nomNumeroPermis !== '';
        if (!$personneIdentifiee) {
            return $this->deduplicateNormalizedRows($premiersResultats);
        }

        $premier = $premiersResultats->first();
        $nomExact = trim((string) ($premier['nom'] ?? ''));
        $prenomExact = trim((string) ($premier['prenom'] ?? ''));

        if ($nomExact === '' && $prenomExact === '') {
            return $this->deduplicateNormalizedRows($premiersResultats);
        }

        $tousLesEnregistrementsPersonne = $this->queryAllSourcesByExactPerson($nomExact, $prenomExact)
            ->filter(fn (array $row) => $this->matchesSamePersonIdentity($premier, $row))
            ->values();

        return $this->deduplicateNormalizedRows(
            $premiersResultats->concat($tousLesEnregistrementsPersonne)
        );
    }

    /**
     * Recherche exacte dans le registre secondaire des permis.
     * Ne modifie pas les données du registre.
     */
    public function searchRegistre(string $numero): array
    {
        $numero = strtoupper(trim(str_replace('-', '', $numero)));
        if ($numero === '') {
            return [];
        }

        try {
            $permisRows = DB::connection('registre')
                ->table('registre_permis')
                ->where(function ($query) use ($numero) {
                    $query->whereRaw('UPPER(REPLACE(numero_permis, ?, ?)) = ?', ['-', '', $numero])
                        ->orWhereRaw('UPPER(REPLACE(numero_origine, ?, ?)) = ?', ['-', '', $numero]);
                })
                ->get();

            return $permisRows->map(fn ($row) => $this->normalizeRegistreRow($row))->values()->all();
        } catch (\Throwable $e) {
            Log::warning('HPermisService::searchRegistre indisponible : ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Interroge toutes les tables modèles configurées + registre_permis.
     */
    private function queryAllSources(
        string $nom,
        string $prenom,
        ?string $dateNaissance,
        string $numeroPermis,
        string $nomNumeroPermis
    ): Collection {
        $rows = collect([]);

        foreach ($this->permitModelSources() as $sourceName => $modelClass) {
            try {
                /** @var \Illuminate\Database\Eloquent\Model $instance */
                $instance = new $modelClass();
                if (!Schema::connection($instance->getConnectionName())->hasTable($instance->getTable())) {
                    continue;
                }

                $query = $modelClass::query();
                $likeOp = $this->likeOperator($query->getConnection()->getDriverName());

                if ($nomNumeroPermis !== '') {
                    $term = '%' . $this->escapeLikeWildcards($nomNumeroPermis) . '%';
                    $compact = strtoupper(str_replace('-', '', $nomNumeroPermis));
                    $query->where(function (Builder $q) use ($term, $compact, $likeOp) {
                        $q->where('nom', $likeOp, $term)
                            ->orWhere('numero_permis', $likeOp, $term)
                            ->orWhereRaw("UPPER(REPLACE(COALESCE(numero_permis, ''), '-', '')) LIKE ?", ['%' . $this->escapeLikeWildcards($compact) . '%']);
                    });
                }

                if ($nom !== '') {
                    $query->where('nom', $likeOp, '%' . $this->escapeLikeWildcards($nom) . '%');
                }
                if ($prenom !== '') {
                    $query->where('prenom', $likeOp, '%' . $this->escapeLikeWildcards($prenom) . '%');
                }
                if ($dateNaissance !== null) {
                    $query->where('date_naissance', $dateNaissance);
                }
                if ($numeroPermis !== '') {
                    $compact = strtoupper(str_replace('-', '', $numeroPermis));
                    $query->where(function (Builder $q) use ($numeroPermis, $compact, $likeOp) {
                        $q->where('numero_permis', $likeOp, '%' . $this->escapeLikeWildcards($numeroPermis) . '%')
                            ->orWhereRaw("UPPER(REPLACE(COALESCE(numero_permis, ''), '-', '')) = ?", [$compact]);
                    });
                }

                $found = $query->get()->map(fn ($model) => $this->normalizeModelRow($model, $sourceName));
                $rows = $rows->concat($found);
            } catch (\Throwable $e) {
                Log::warning("HPermisService::queryAllSources ($sourceName) : " . $e->getMessage());
            }
        }

        // Source secondaire : registre_permis
        $rows = $rows->concat($this->queryRegistreByCriteria($nom, $prenom, $dateNaissance, $numeroPermis, $nomNumeroPermis));

        return $rows;
    }

    /**
     * 2e passe : récupère tous les enregistrements d'une personne (nom + prénom) sur toutes les sources.
     */
    private function queryAllSourcesByExactPerson(string $nomExact, string $prenomExact): Collection
    {
        $rows = collect([]);
        $nomLower = mb_strtolower($nomExact, 'UTF-8');
        $prenomLower = mb_strtolower($prenomExact, 'UTF-8');

        foreach ($this->permitModelSources() as $sourceName => $modelClass) {
            try {
                $instance = new $modelClass();
                if (!Schema::connection($instance->getConnectionName())->hasTable($instance->getTable())) {
                    continue;
                }

                $q = $modelClass::query()->whereRaw('LOWER(TRIM(nom)) = ?', [$nomLower]);
                if ($prenomLower !== '') {
                    $q->whereRaw('LOWER(TRIM(COALESCE(prenom, ?))) = ?', ['', $prenomLower]);
                } else {
                    $q->where(function (Builder $sub) {
                        $sub->whereNull('prenom')->orWhere('prenom', '');
                    });
                }

                $rows = $rows->concat($q->get()->map(fn ($m) => $this->normalizeModelRow($m, $sourceName)));
            } catch (\Throwable $e) {
                Log::warning("HPermisService::queryAllSourcesByExactPerson ($sourceName) : " . $e->getMessage());
            }
        }

        try {
            $regQuery = DB::connection('registre')->table('registre_permis')
                ->whereRaw('LOWER(TRIM(nom)) = ?', [$nomLower]);
            if ($prenomLower !== '') {
                $regQuery->whereRaw('LOWER(TRIM(COALESCE(prenom, ?))) = ?', ['', $prenomLower]);
            }
            $rows = $rows->concat($regQuery->get()->map(fn ($r) => $this->normalizeRegistreRow($r)));
        } catch (\Throwable $e) {
            // Registre distant optionnel / non configuré en environnement de test
        }

        return $rows;
    }

    private function queryRegistreByCriteria(
        string $nom,
        string $prenom,
        ?string $dateNaissance,
        string $numeroPermis,
        string $nomNumeroPermis
    ): Collection {
        try {
            $query = DB::connection('registre')->table('registre_permis');
            $driver = DB::connection('registre')->getDriverName();
            $likeOp = $this->likeOperator($driver);

            if ($nomNumeroPermis !== '') {
                $compact = strtoupper(str_replace('-', '', $nomNumeroPermis));
                $query->where(function ($q) use ($nomNumeroPermis, $compact, $likeOp) {
                    $q->where('nom', $likeOp, '%' . $this->escapeLikeWildcards($nomNumeroPermis) . '%')
                        ->orWhereRaw("UPPER(REPLACE(COALESCE(numero_permis, ''), '-', '')) = ?", [$compact])
                        ->orWhereRaw("UPPER(REPLACE(COALESCE(numero_origine, ''), '-', '')) = ?", [$compact]);
                });
            }
            if ($nom !== '') {
                $query->where('nom', $likeOp, '%' . $this->escapeLikeWildcards($nom) . '%');
            }
            if ($prenom !== '') {
                $query->where('prenom', $likeOp, '%' . $this->escapeLikeWildcards($prenom) . '%');
            }
            if ($dateNaissance !== null) {
                $query->where('date_naissance', $dateNaissance);
            }
            if ($numeroPermis !== '') {
                $compact = strtoupper(str_replace('-', '', $numeroPermis));
                $query->where(function ($q) use ($compact) {
                    $q->whereRaw("UPPER(REPLACE(COALESCE(numero_permis, ''), '-', '')) = ?", [$compact])
                        ->orWhereRaw("UPPER(REPLACE(COALESCE(numero_origine, ''), '-', '')) = ?", [$compact]);
                });
            }

            return $query->get()->map(fn ($row) => $this->normalizeRegistreRow($row));
        } catch (\Throwable $e) {
            return collect([]);
        }
    }

    private function normalizeModelRow(object $model, string $source): array
    {
        $arr = method_exists($model, 'toArray') ? $model->toArray() : (array) $model;
        return [
            'id' => $arr['id'] ?? null,
            'source' => $source,
            'numero_identite' => $arr['numero_identite'] ?? null,
            'nom' => $arr['nom'] ?? null,
            'prenom' => $arr['prenom'] ?? null,
            'sexe' => $arr['sexe'] ?? null,
            'nationalite' => $arr['nationalite'] ?? null,
            'date_naissance' => $this->normalizeDate($arr['date_naissance'] ?? null),
            'lieu_naissance' => $arr['lieu_naissance'] ?? null,
            'numero_permis' => isset($arr['numero_permis']) ? trim((string) $arr['numero_permis']) : null,
            'type_permis' => $arr['type_permis'] ?? null,
            'categorie' => isset($arr['categorie']) ? strtoupper(trim((string) $arr['categorie'])) : null,
            'date_obtention' => $this->normalizeDate($arr['date_obtention'] ?? null),
            'lieu_obtention' => $arr['lieu_obtention'] ?? null,
            'date_validite' => $this->normalizeDate($arr['date_validite'] ?? null),
            'numero_origine_permis' => $arr['numero_origine_permis'] ?? null,
            'lieu_origine' => $arr['lieu_origine'] ?? null,
            'date_renou1' => $this->normalizeDate($arr['date_renou1'] ?? null),
            'date_renou2' => $this->normalizeDate($arr['date_renou2'] ?? null),
            'date_renou3' => $this->normalizeDate($arr['date_renou3'] ?? null),
        ];
    }

    private function normalizeRegistreRow(object $permis): array
    {
        return [
            'id' => $permis->id ?? null,
            'source' => 'registre_permis',
            'numero_identite' => $permis->numero_id ?? null,
            'numero_permis' => isset($permis->numero_permis) ? trim((string) $permis->numero_permis) : null,
            'nom' => $permis->nom ?? null,
            'prenom' => $permis->prenom ?? null,
            'date_naissance' => $this->normalizeDate($permis->date_naissance ?? null),
            'lieu_naissance' => $permis->lieu_naissance ?? null,
            'nationalite' => $permis->nationalite ?? null,
            'sexe' => null,
            'categorie' => isset($permis->categorie) ? strtoupper(trim((string) $permis->categorie)) : null,
            'type_permis' => $permis->type_permis ?? null,
            'date_obtention' => $this->normalizeDate($permis->date_obtention ?? null),
            'lieu_obtention' => $permis->lieu_obtention ?? null,
            'date_validite' => $this->normalizeDate($permis->date_validite ?? null),
            'numero_origine_permis' => $permis->numero_origine ?? null,
            'lieu_origine' => $permis->lieu_origine ?? null,
            'date_renou1' => $this->normalizeDate($permis->date_renouvellement_1 ?? null),
            'date_renou2' => $this->normalizeDate($permis->date_renouvellement_2 ?? null),
            'date_renou3' => $this->normalizeDate($permis->date_renouvellement_3 ?? null),
        ];
    }

    private function deduplicateNormalizedRows(Collection $rows): Collection
    {
        $seen = [];
        $result = [];

        foreach ($rows as $row) {
            $numKey = strtoupper(str_replace('-', '', trim((string) ($row['numero_permis'] ?? ''))));
            $catKey = strtoupper(trim((string) ($row['categorie'] ?? $row['type_permis'] ?? '')));
            $key = $numKey . '|' . $catKey;

            if ($numKey === '' && $catKey === '') {
                $result[] = $row;
                continue;
            }

            if (!isset($seen[$key])) {
                $seen[$key] = count($result);
                $result[] = $row;
            } else {
                // Fusionner les champs manquants si une autre source complète une donnée nulle
                $idx = $seen[$key];
                foreach ($row as $field => $val) {
                    if (($result[$idx][$field] === null || $result[$idx][$field] === '') && $val !== null && $val !== '') {
                        $result[$idx][$field] = $val;
                    }
                }
            }
        }

        return collect($result);
    }

    public function matchesSamePersonIdentity(array $reference, array $candidate): bool
    {
        $normText = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) ($v ?? ''))) ?? '', 'UTF-8');

        $refNom = $normText($reference['nom'] ?? '');
        $candNom = $normText($candidate['nom'] ?? '');
        if ($refNom !== '' && $candNom !== '' && $refNom !== $candNom) {
            return false;
        }

        $refPrenom = $normText($reference['prenom'] ?? '');
        $candPrenom = $normText($candidate['prenom'] ?? '');
        if ($refPrenom !== '' && $candPrenom !== '' && $refPrenom !== $candPrenom) {
            return false;
        }

        $refDate = $this->normalizeDate($reference['date_naissance'] ?? null);
        $candDate = $this->normalizeDate($candidate['date_naissance'] ?? null);
        if ($refDate !== null && $candDate !== null && $refDate !== $candDate) {
            return false;
        }

        $refLieu = $normText($reference['lieu_naissance'] ?? '');
        $candLieu = $normText($candidate['lieu_naissance'] ?? '');
        if ($refLieu !== '' && $candLieu !== '' && $refLieu !== $candLieu) {
            return false;
        }

        return true;
    }

    private function likeOperator(string $driver): string
    {
        return $driver === 'pgsql' ? 'ILIKE' : 'LIKE';
    }

    private function normalizeString($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return trim((string) $value);
    }

    private function normalizeDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Recherche souple paginée sur h_permis : nom, prénom, date de naissance, numéro de permis.
     * Contrat API : au moins un de ces quatre champs non vide (validé dans HPermisController::searchLike).
     * Chaque critère non vide est appliqué en ET. Correspondance partielle, insensible à la casse (ILIKE).
     * Les caractères spéciaux LIKE (%, _) dans la saisie sont traités littéralement.
     *
     * @param array $criteria ['nom' => ?, 'prenom' => ?, 'date_naissance' => ?, 'numero_permis' => ?]
     */
    public function searchOptionalLike(array $criteria, int $page = 1, int $perPage = 25): LengthAwarePaginator
    {
        $nom = $this->normalizeString($criteria['nom'] ?? null);
        $prenom = $this->normalizeString($criteria['prenom'] ?? null);
        $dateNaissance = $this->normalizeString($criteria['date_naissance'] ?? null);
        $numeroPermis = $this->normalizeString($criteria['numero_permis'] ?? null);

        if ($nom === '' && $prenom === '' && $dateNaissance === '' && $numeroPermis === '') {
            throw new \InvalidArgumentException('Au moins un critère parmi nom, prenom, date_naissance, numero_permis est requis.');
        }

        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $query = HPermis::query();

        if ($nom !== '') {
            $query->where('nom', 'ILIKE', '%' . $this->escapeLikeWildcards($nom) . '%');
        }
        if ($prenom !== '') {
            $query->where('prenom', 'ILIKE', '%' . $this->escapeLikeWildcards($prenom) . '%');
        }
        if ($dateNaissance !== '') {
            $term = '%' . $this->escapeLikeWildcards($dateNaissance) . '%';
            $query->whereRaw(
                "to_char(date_naissance, 'YYYY-MM-DD') ILIKE ?",
                [$term]
            );
        }
        if ($numeroPermis !== '') {
            $query->where('numero_permis', 'ILIKE', '%' . $this->escapeLikeWildcards($numeroPermis) . '%');
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Échappe \ % _ pour les motifs ILIKE PostgreSQL (caractère d'échappement par défaut \).
     */
    private function escapeLikeWildcards(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * @deprecated Utiliser search() avec les critères nom, prenom, date_naissance, numero_permis
     */
    public function searchByName(?string $nomOrNumeroPermis)
    {
        return $this->search(['nomNumeroPermis' => $nomOrNumeroPermis ?? '']);
    }
}