<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DossierHttpException;
use App\Exceptions\WorkflowAuthorizationException;
use App\Exceptions\WorkflowValidationException;
use App\Http\Controllers\Controller;
use App\Http\Helpers\CentreScopeHelper;
use App\Http\Resources\DossierResource;
use App\Models\Dossier;
use App\Models\Utilisateur;
use App\Services\WorkflowService;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ScrambleResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Workflow Dossier', description: 'Moteur de workflow serveur : état, transitions, bypass administrateur et finalisation CNEDDT.')]
class DossierWorkflowController extends Controller
{
    public function __construct(
        private readonly WorkflowService $workflowService
    ) {
    }

    #[Endpoint(
        title: 'État du workflow d’un dossier',
        description: 'Retourne le circuit actif, l’étape courante, les prérequis (pièces, paiement, épreuves), les transitions autorisées, les capacités de bypass et l’historique.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    #[ScrambleResponse(200, 'État complet du workflow.')]
    public function state(string $id): JsonResponse
    {
        $dossier = Dossier::with(['typeDemande', 'candidat.personne', 'referentiel', 'formation.typePermis', 'circuit'])
            ->find($id);

        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        /** @var Utilisateur|null $user */
        $user = auth()->user();

        return response()->json([
            'success' => true,
            'data' => $this->workflowService->getWorkflowState($dossier, $user),
        ]);
    }

    #[Endpoint(
        title: 'Exécuter une transition sur un dossier',
        description: 'Avance le dossier vers la prochaine étape ou via transition_id après contrôle RBAC et prérequis côté serveur.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function transition(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'transition_id' => ['nullable', 'uuid', 'exists:transitions,id'],
            'target_etape_id' => ['nullable', 'uuid', 'exists:etapes,id'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'bypass_payment' => ['nullable', 'boolean'],
            'force_bypass' => ['nullable', 'boolean'],
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $result = $this->workflowService->executeTransition(
                $dossier,
                $validated['transition_id'] ?? null,
                $actor,
                $validated['commentaire'] ?? null,
                [
                    'target_etape_id' => $validated['target_etape_id'] ?? null,
                    'bypass_payment' => (bool) ($validated['bypass_payment'] ?? false),
                    'force_bypass' => (bool) ($validated['force_bypass'] ?? false),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Transition effectuée avec succès.',
                'data' => new DossierResource($result['dossier']->load(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])),
                'transition' => $result['transition'],
                'workflow_state' => $result['workflow_state'],
            ]);
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    #[Endpoint(
        title: 'Contournement administrateur (bypass étape / statut)',
        description: 'Réservé aux rôles administrateurs ou ayant la permission workflow.bypass. Permet de changer le statut ou de sauter vers une étape cible avec traçabilité dans journal_transitions.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function override(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'target_etape_id' => ['nullable', 'uuid', 'exists:etapes,id'],
            'statut_id' => ['nullable', 'uuid', 'exists:statuts,id'],
            'statut' => ['nullable', 'string', 'max:255'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $result = $this->workflowService->overrideWorkflow($dossier, $actor, $validated);

            return response()->json([
                'success' => true,
                'message' => 'Statut/étape mis à jour par contournement autorisé.',
                'data' => new DossierResource($result['dossier']->load(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])),
                'journal' => $result['journal'],
                'workflow_state' => $result['workflow_state'],
            ]);
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    #[Endpoint(
        title: 'Finaliser et envoyer le dossier à la CNEDDT pour édition de carte',
        description: 'Vérifie le rôle et les prérequis de l’étape finale, transfère le dossier vers l’API CNEDDT, et passe atomiquement le dossier au statut DOSSIER ENVOYER uniquement en cas de succès CNEDDT.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function finaliserCneddt(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'type_demande_id' => ['nullable', 'uuid', 'exists:type_demandes,id'],
            'email' => ['nullable', 'email'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'bypass_payment' => ['nullable', 'boolean'],
            'force_bypass' => ['nullable', 'boolean'],
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $this->workflowService->assertCanFinalizeToCneddt(
                $dossier,
                $actor,
                (bool) ($validated['force_bypass'] ?? false),
                (bool) ($validated['bypass_payment'] ?? false)
            );
        } catch (DossierHttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], $e->statusCode());
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        $typeDemandeId = $validated['type_demande_id'] ?? $dossier->type_demande_id;
        if (! $typeDemandeId) {
            return response()->json([
                'success' => false,
                'message' => 'type_demande_id manquant sur le dossier pour le transfert CNEDDT.',
            ], 422);
        }

        /** @var DossierController $dossierController */
        $dossierController = app(DossierController::class);
        $batch = $dossierController->processCneddtBatch(
            [['dossier_id' => $dossier->id, 'type_demande_id' => $typeDemandeId]],
            $validated['email'] ?? null,
            $actor,
            $validated['commentaire'] ?? null,
            (bool) ($validated['bypass_payment'] ?? false),
            (bool) ($validated['force_bypass'] ?? false)
        );

        if (! ($batch['success'] ?? false)) {
            $firstResult = $batch['results'][0]['result'] ?? null;
            $firstSkipped = $batch['skipped'][0]['reason'] ?? null;
            $errorDetail = $firstSkipped
                ?? $firstResult['message']
                ?? $firstResult['body']
                ?? $batch['message']
                ?? 'Échec du transfert vers la CNEDDT.';

            return response()->json([
                'success' => false,
                'message' => $errorDetail,
                'cneddt' => $batch,
                'workflow_state' => $this->workflowService->getWorkflowState($dossier->fresh(), $actor),
            ], 422);
        }

        $updatedDossier = Dossier::with(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])
            ->findOrFail($dossier->id);

        return response()->json([
            'success' => true,
            'message' => 'Dossier finalisé et transmis à la CNEDDT pour édition de la carte (DOSSIER ENVOYER).',
            'data' => new DossierResource($updatedDossier),
            'cneddt' => $batch,
            'workflow_state' => $this->workflowService->getWorkflowState($updatedDossier, $actor),
        ]);
    }

    #[Endpoint(
        title: 'Intégrer les sous-circuits sélectionnés à l’étape 1',
        description: 'Valide la sélection de 0, 1 ou plusieurs sous-circuits pour le dossier, calcule la facture cumulée (base + référentiels) et fait avancer le dossier sans modifier la structure en base.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function integrerSousCircuits(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'sous_circuit_ids' => ['present', 'array'],
            'sous_circuit_ids.*' => ['uuid', 'exists:circuits,id'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $result = $this->workflowService->integrerSousCircuits(
                $dossier,
                $validated['sous_circuit_ids'],
                $actor,
                $validated['commentaire'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Sous-circuits intégrés avec succès.',
                'data' => new DossierResource($result['dossier']->load(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])),
                'journal' => $result['journal'],
                'workflow_state' => $result['workflow_state'],
            ]);
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    #[Endpoint(
        title: 'Exécuter la mise à jour d’identité (sous-circuit MISE_A_JOUR)',
        description: 'Met à jour les champs d’identité modifiables avec commentaire obligatoire et traçabilité complète avant/après.'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function miseAJour(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'nom' => ['nullable', 'string', 'max:255'],
            'prenom' => ['nullable', 'string', 'max:255'],
            'date_naissance' => ['nullable', 'date', 'before:today'],
            'lieu_naissance' => ['nullable', 'string', 'max:255'],
            'nationalite' => ['nullable', 'string', 'max:100'],
            'piece_justificative_document_id' => ['nullable', 'uuid', 'exists:documents,id'],
            'commentaire' => ['required', 'string', 'min:1', 'max:1000'],
            'advance' => ['nullable', 'boolean'],
        ], [
            'commentaire.required' => 'Un motif / commentaire est obligatoire pour valider la mise à jour.',
            'commentaire.min' => 'Un motif / commentaire est obligatoire pour valider la mise à jour.',
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $result = $this->workflowService->executerMiseAJour($dossier, $validated, $actor);

            return response()->json([
                'success' => true,
                'message' => 'Mise à jour d’identité enregistrée et tracée avec succès.',
                'data' => new DossierResource($result['dossier']->load(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])),
                'changes' => $result['changes'],
                'journal' => $result['journal'],
                'workflow_state' => $result['workflow_state'],
            ]);
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }

    #[Endpoint(
        title: 'Exécuter le renouvellement de permis (sous-circuit RENOUVELLEMENT)',
        description: 'Vérifie la détention effective des catégories et calcule automatiquement les nouvelles dates de validité selon l’âge et les catégories (C/D vs autres).'
    )]
    #[PathParameter('dossier', description: 'UUID du dossier', type: 'string', format: 'uuid')]
    public function renouvellement(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:30'],
            'date_renouvellement' => ['nullable', 'date'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'advance' => ['nullable', 'boolean'],
        ]);

        $dossier = Dossier::find($id);
        if (! $dossier) {
            return response()->json([
                'success' => false,
                'message' => 'Dossier non trouvé.',
            ], 404);
        }

        $forbidden = CentreScopeHelper::ensureAgentCanAccessDossier($dossier);
        if ($forbidden) {
            return $forbidden;
        }

        $actor = auth()->user();
        if (! $actor instanceof Utilisateur) {
            return response()->json([
                'success' => false,
                'message' => 'Authentification requise.',
            ], 401);
        }

        try {
            $result = $this->workflowService->executerRenouvellement($dossier, $validated, $actor);

            return response()->json([
                'success' => true,
                'message' => 'Renouvellement enregistré avec calcul automatique des échéances.',
                'data' => new DossierResource($result['dossier']->load(['candidat.personne', 'autoEcole', 'formation', 'typeDemande', 'referentiel', 'province', 'centre'])),
                'renewals' => $result['renewals'],
                'journal' => $result['journal'],
                'workflow_state' => $result['workflow_state'],
            ]);
        } catch (WorkflowAuthorizationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 403);
        } catch (WorkflowValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }
    }
}
