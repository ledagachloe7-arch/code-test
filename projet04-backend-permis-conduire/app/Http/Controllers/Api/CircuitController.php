<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Circuit\StoreCircuitRequest;
use App\Http\Requests\Circuit\UpdateCircuitRequest;
use App\Models\Circuit;
use App\Models\Dossier;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as ScrambleResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

#[Group('Circuits', description: 'Gestion des circuits (étapes, workflow). Liste paginée des circuits avec leurs étapes.')]
class CircuitController extends Controller
{
    #[Endpoint(title: 'Liste des circuits', description: 'Liste paginée des circuits avec la relation etapes. Réponse au format paginator Laravel (data, links, meta).')]
    #[QueryParameter('per_page', description: 'Nombre d\'éléments par page (1-100, défaut 15)', type: 'integer', required: false)]
    #[QueryParameter('page', description: 'Numéro de page', type: 'integer', required: false)]
    #[QueryParameter('type_circuit', description: 'Filtrer par type (PRINCIPAL ou SOUS_CIRCUIT)', type: 'string', required: false)]
    #[QueryParameter('parent_circuit_id', description: 'Filtrer les sous-circuits rattachés à un circuit principal', type: 'string', format: 'uuid', required: false)]
    #[QueryParameter('actif', description: 'Filtrer par statut actif (true/false)', type: 'boolean', required: false)]
    #[ScrambleResponse(200, 'Paginator Laravel : data (circuits + etapes), links, meta (current_page, per_page, total, last_page).')]
    public function index(Request $request)
    {
        $cacheKey = 'circuits:' . md5(json_encode($request->all()));
        return Cache::tags(['circuits'])->remember($cacheKey, 3600, function () use ($request) {
            $query = Circuit::with('etapes');
            if ($request->filled('type_circuit')) {
                $query->where('type_circuit', $request->query('type_circuit'));
            }
            if ($request->filled('parent_circuit_id')) {
                $query->where('parent_circuit_id', $request->query('parent_circuit_id'));
            }
            if ($request->has('actif') && $request->query('actif') !== '') {
                $query->where('actif', $request->boolean('actif'));
            }
            if ($request->filled('nom_entite')) {
                $norm = strtoupper((string) preg_replace('/[\s_\'-]+/', '', (string) $request->query('nom_entite')));
                $aliases = match ($norm) {
                    'FICHEENREGISTREMENT', 'FICHEENREGISTRMENT' => [$norm, 'DUPLICATAFICHEENREGISTREMENT'],
                    'DUPLICATAFICHEENREGISTREMENT' => [$norm, 'FICHEENREGISTREMENT'],
                    default => [$norm],
                };
                $query->where(function ($q) use ($aliases) {
                    foreach ($aliases as $idx => $alias) {
                        $method = $idx === 0 ? 'whereRaw' : 'orWhereRaw';
                        $q->{$method}("UPPER(REPLACE(REPLACE(REPLACE(nom_entite, ' ', ''), '_', ''), '-', '')) = ?", [$alias]);
                    }
                });
            }
            return $query->paginate($this->perPage($request));
        });
    }

    /** Crée un circuit. Body validé par StoreCircuitRequest (libelle, actif, nom_entite, nationalite, type_permis). Retourne le circuit créé (201). */
    public function store(StoreCircuitRequest $request)
    {
        $circuit = Circuit::create($request->validated());
        $this->flushWorkflowStructureCaches();
        return response()->json($circuit, 201);
    }

    /** Détail d'un circuit par ID (binding) avec ses étapes. */
    public function show(Circuit $circuit)
    {
        return Cache::tags(['circuits'])->remember(
            "circuits:show:{$circuit->id}",
            3600,
            fn () => $circuit->load('etapes')
        );
    }

    /** Met à jour un circuit. Retourne le circuit avec etapes. */
    public function update(UpdateCircuitRequest $request, Circuit $circuit)
    {
        $circuit->update($request->validated());
        $this->flushWorkflowStructureCaches();
        return $circuit->load('etapes');
    }

    /** Supprime un circuit (bloqué 422 si rattaché à des dossiers existants). */
    public function destroy(Circuit $circuit)
    {
        $attachedCount = Dossier::query()
            ->where('circuit_id', $circuit->id)
            ->count();

        if ($attachedCount === 0 && $circuit->type_circuit === Circuit::TYPE_SOUS_CIRCUIT) {
            $idNeedle = '%' . $circuit->id . '%';
            $attachedCount = Dossier::query()
                ->whereNotNull('workflow_context')
                ->whereRaw('CAST(workflow_context AS TEXT) LIKE ?', [$idNeedle])
                ->get(['id', 'workflow_context'])
                ->filter(function (Dossier $d) use ($circuit) {
                    $ctx = is_array($d->workflow_context) ? $d->workflow_context : [];
                    if ((string) ($ctx['active_sub_circuit_id'] ?? '') === (string) $circuit->id) {
                        return true;
                    }

                    return collect($ctx['selected_sous_circuits'] ?? [])
                        ->contains(fn ($row) => is_array($row) && (string) ($row['id'] ?? '') === (string) $circuit->id);
                })
                ->count();
        }

        if ($attachedCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Impossible de supprimer le circuit « {$circuit->libelle} » : {$attachedCount} dossier(s) y sont rattaché(s). Désactivez-le plutôt (actif = false).",
            ], 422);
        }

        $circuit->delete();
        $this->flushWorkflowStructureCaches();
        return response()->json(['message' => 'Circuit supprimé']);
    }

    private function flushWorkflowStructureCaches(): void
    {
        foreach (['circuits', 'etapes', 'transitions', 'dossiers'] as $tag) {
            try {
                Cache::tags([$tag])->flush();
            } catch (\Throwable) {
                // Ignorer si un tag n'est pas supporté
            }
        }
    }
}
