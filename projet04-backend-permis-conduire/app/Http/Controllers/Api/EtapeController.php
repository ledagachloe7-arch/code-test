<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Etape\StoreEtapeRequest;
use App\Http\Requests\Etape\UpdateEtapeRequest;
use App\Models\Dossier;
use App\Models\Etape;
use App\Services\WorkflowService;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Dedoc\Scramble\Attributes\Response as ScrambleResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

#[Group('Étapes', description: 'Gestion des étapes de workflow (circuit_id, code, libelle, type_etape, statut, roles).')]
class EtapeController extends Controller
{
    protected WorkflowService $workflowService;

    public function __construct(WorkflowService $workflowService)
    {
        $this->workflowService = $workflowService;
    }

    #[Endpoint(title: 'Liste des étapes', description: 'Liste paginée des étapes avec circuit. Filtre optionnel circuit_id. Réponse paginator Laravel.')]
    #[QueryParameter('circuit_id', description: 'Filtrer par identifiant du circuit', type: 'string', format: 'uuid', required: false)]
    #[QueryParameter('per_page', description: 'Nombre d\'éléments par page (1-100, défaut 15)', type: 'integer', required: false)]
    #[QueryParameter('page', description: 'Numéro de page', type: 'integer', required: false)]
    #[ScrambleResponse(200, 'Paginator Laravel : data (étapes + circuit), links, meta.')]
    public function index(Request $request)
    {
        $cacheKey = 'etapes:' . md5(json_encode($request->all()));
        $data = Cache::tags(['etapes'])->remember($cacheKey, 3600, function () use ($request) {
            $query = Etape::with('circuit');

            if ($request->filled('circuit_id')) {
                $query->where('circuit_id', $request->query('circuit_id'));
            }

            return $query->orderBy('ordre')->orderBy('created_at')->paginate($this->perPage($request));
        });

        return response()->json($data, 200);
    }

    /** Crée une étape. Body validé par StoreEtapeRequest. Retourne l\'étape créée (201). */
    public function store(StoreEtapeRequest $request)
    {
        $etape = Etape::create($request->validated());
        $this->flushWorkflowStructureCaches();
        return response()->json($etape, 201);
    }

    /** Détail d'une étape avec relation statut. */
    public function show(Etape $etape)
    {
        return $etape->load('statut');
    }

    /** Met à jour une étape. Retourne l\'étape avec statut. */
    public function update(UpdateEtapeRequest $request, Etape $etape)
    {
        $etape->update($request->validated());
        $this->flushWorkflowStructureCaches();
        return $etape->load('statut');
    }

    /** Supprime une étape (bloqué 422 si des dossiers sont positionnés dessus). */
    public function destroy(Etape $etape)
    {
        $attachedCount = Dossier::where('etape_courante_id', $etape->id)->count();
        if ($attachedCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Impossible de supprimer l'étape « {$etape->libelle} » : {$attachedCount} dossier(s) y sont actuellement positionné(s).",
            ], 422);
        }

        $etape->delete();
        $this->flushWorkflowStructureCaches();
        return response()->json(['message' => 'Etape supprimée']);
    }

    private function flushWorkflowStructureCaches(): void
    {
        foreach (['etapes', 'circuits', 'transitions', 'dossiers'] as $tag) {
            try {
                Cache::tags([$tag])->flush();
            } catch (\Throwable) {
                // Ignorer si un tag n'est pas supporté
            }
        }
    }

    public function moveModel(Request $request)
    {
        // ✅ Validation
        $validated = $request->validate([
            'model_type' => [
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    $modelClass = "\\App\\Models\\" . ucfirst($value);
                    if (!class_exists($modelClass)) {
                        $fail("Le modèle spécifié n’existe pas : {$value}");
                    }
                },
            ],
            'model_id' => ['required', 'uuid'],
            'transition_id' => ['required', 'uuid', 'exists:transitions,id'],
            'circuit_id' => ['required', 'uuid', 'exists:circuits,id'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
        ]);

        // ✅ Résolution dynamique du modèle
        $modelClass = "\\App\\Models\\" . ucfirst($validated['model_type']);
        $model = $modelClass::find($validated['model_id']);

        if (!$model) {
            return response()->json([
                'message' => "Aucun enregistrement trouvé pour le modèle « {$validated['model_type']} » avec l’ID fourni."
            ], 404);
        }

        // ✅ Appel du service
        return $this->workflowService->moveModel(
            $validated['circuit_id'],
            $validated['transition_id'],
            $model,
            $validated['commentaire'] ?? null
        );
    }
}
