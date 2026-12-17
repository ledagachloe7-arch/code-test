<?php

namespace App\Services;

use App\Exceptions\DossierHttpException;
use App\Exceptions\WorkflowAuthorizationException;
use App\Exceptions\WorkflowValidationException;
use App\Models\Circuit;
use App\Models\Document;
use App\Models\Dossier;
use App\Models\Etape;
use App\Models\JournalTransition;
use App\Models\Paiement;
use App\Models\Referentiel;
use App\Models\ResultatTransition;
use App\Models\Statut;
use App\Models\Transition;
use App\Models\Utilisateur;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WorkflowService
{
    private const SENT_TO_CNEDDT_STATUTS = [
        Dossier::STATUT_DOSSIER_ENVOYER,
        'CARTE_DISPONIBLE_AU_CENTRE',
        'CARTE_REMIS_AU_CANDIDAT',
    ];

    /**
     * Mémo par requête/opération pour éviter les requêtes répétées dans evaluateStepChecks.
     *
     * @var array<string, mixed>
     */
    private array $requestEvalMemo = [];

    /**
     * Point d'entrée hérité (POST /api/workflow/etapes/transitions).
     * Délègue au moteur strict lorsque le modèle est un Dossier.
     */
    public function moveModel(
        string $circuitId,
        string $transitionId,
        Model $model,
        ?string $commentaire = null,
        ?Utilisateur $actor = null
    ): JsonResponse {
        $actor ??= auth()->user();

        if ($model instanceof Dossier) {
            if (! $actor instanceof Utilisateur) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authentification requise pour exécuter une transition workflow.',
                ], 401);
            }

            try {
                $result = $this->executeTransition($model, $transitionId, $actor, $commentaire, [
                    'circuit_id' => $circuitId,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Transition effectuée avec succès.',
                    'model' => $result['dossier'],
                    'transition' => $result['transition'],
                    'workflow_state' => $result['workflow_state'],
                ], 200);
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

        return response()->json([
            'success' => false,
            'message' => 'Seuls les dossiers sont pris en charge par ce moteur de workflow.',
        ], 422);
    }

    /**
     * Résout (et optionnellement persiste) le circuit principal associé à un dossier.
     */
    public function resolveCircuitForDossier(Dossier $dossier, bool $persist = true): ?Circuit
    {
        if ($dossier->circuit_id) {
            $loaded = $this->loadCircuitFull((string) $dossier->circuit_id);
            if ($loaded) {
                return $loaded;
            }
        }

        $dossier->loadMissing(['typeDemande', 'candidat', 'referentiel', 'formation.typePermis']);
        $typeDemandeName = trim((string) ($dossier->typeDemande?->name ?? ''));
        if ($typeDemandeName === '') {
            return null;
        }

        $normalizedTarget = strtoupper((string) preg_replace('/[\s_\'-]+/', '', $typeDemandeName));
        $aliases = match ($normalizedTarget) {
            'FICHEENREGISTREMENT', 'FICHEENREGISTRMENT' => [$normalizedTarget, 'DUPLICATAFICHEENREGISTREMENT'],
            'DUPLICATAFICHEENREGISTREMENT' => [$normalizedTarget, 'FICHEENREGISTREMENT'],
            default => [$normalizedTarget],
        };

        $candidates = $this->rememberTaggedCache(
            ['circuits'],
            'workflow:circuits_principal:' . md5(implode('|', $aliases)),
            3600,
            function () use ($aliases) {
                $matchByNomEntite = function ($query) use ($aliases) {
                    $query->where(function ($sub) use ($aliases) {
                        foreach ($aliases as $idx => $alias) {
                            $method = $idx === 0 ? 'whereRaw' : 'orWhereRaw';
                            $sub->{$method}("UPPER(REPLACE(REPLACE(REPLACE(nom_entite, ' ', ''), '_', ''), '-', '')) = ?", [$alias]);
                        }
                    });
                };

                $found = Circuit::with(['etapes.statut', 'transitions.source', 'transitions.cible'])
                    ->where('actif', true)
                    ->where(function ($q) {
                        $q->where('type_circuit', Circuit::TYPE_PRINCIPAL)
                            ->orWhereNull('type_circuit');
                    });
                $matchByNomEntite($found);
                $result = $found->get();

                if ($result->isEmpty()) {
                    $fallback = Circuit::with(['etapes.statut', 'transitions.source', 'transitions.cible']);
                    $matchByNomEntite($fallback);
                    $result = $fallback->get();
                }

                return $result;
            }
        );

        if ($candidates->isEmpty()) {
            return null;
        }

        $typePermisCode = strtolower((string) (
            $dossier->referentiel?->code
            ?? $dossier->referentiel?->libelle
            ?? $dossier->formation?->typePermis?->code
            ?? ''
        ));
        $nationalite = strtolower((string) ($dossier->candidat?->nationalite ?? ''));

        $best = $candidates->sortByDesc(function (Circuit $c) use ($typePermisCode, $nationalite, $normalizedTarget) {
            $score = $c->actif ? 10 : 0;
            $cNorm = strtoupper((string) preg_replace('/[\s_\'-]+/', '', (string) $c->nom_entite));
            if ($cNorm === $normalizedTarget) {
                $score += 8;
            }
            if ($typePermisCode !== '' && strtolower((string) $c->type_permis) === $typePermisCode) {
                $score += 4;
            } elseif (empty($c->type_permis)) {
                $score += 1;
            }
            if ($nationalite !== '' && strtolower((string) $c->nationalite) === $nationalite) {
                $score += 2;
            } elseif (empty($c->nationalite)) {
                $score += 1;
            }

            return $score;
        })->first();

        if ($best && $persist && $dossier->exists) {
            $updates = ['circuit_id' => $best->id];
            if (! $dossier->etape_courante_id) {
                $currentEtape = $this->resolveCurrentEtape($dossier, $best);
                if ($currentEtape) {
                    $updates['etape_courante_id'] = $currentEtape->id;
                }
            }
            Dossier::whereKey($dossier->id)->update($updates);
            $dossier->forceFill($updates);
        }

        return $best;
    }

    /**
     * Détermine l'étape courante d'un dossier dans la timeline effective (circuit principal + sous-circuits).
     */
    public function resolveCurrentEtape(Dossier $dossier, ?Circuit $circuit = null): ?Etape
    {
        $circuit ??= $this->resolveCircuitForDossier($dossier, false);
        if (! $circuit) {
            return null;
        }

        $timeline = $this->buildEffectiveTimeline($dossier, $circuit);
        if ($timeline->isEmpty()) {
            return null;
        }

        if ($dossier->etape_courante_id) {
            $byId = $timeline->first(fn (array $item) => $item['etape']->id === $dossier->etape_courante_id);
            if ($byId) {
                return $byId['etape'];
            }
        }

        $etapes = $timeline->pluck('etape');
        $statut = trim((string) ($dossier->statut ?? ''));
        if ($statut !== '') {
            $norm = $this->normalizeLabel($statut);
            $matched = $etapes->first(function (Etape $e) use ($norm) {
                return $this->normalizeLabel($e->statut_libelle) === $norm
                    || $this->normalizeLabel($e->code) === $norm
                    || $this->normalizeLabel($e->libelle) === $norm;
            });
            if ($matched) {
                return $matched;
            }
        }

        if ($this->isSentToCneddtStatut($statut)) {
            $finale = $etapes->firstWhere('est_finale', true) ?? $etapes->last();
            if ($finale) {
                return $finale;
            }
        }

        $initial = $etapes->firstWhere('est_initiale', true);

        return $initial ?? $etapes->first();
    }

    /**
     * Initialise le workflow d'un dossier nouvellement créé et journalise l'entrée initiale.
     */
    public function initializeForNewDossier(Dossier $dossier, ?Utilisateur $actor = null): void
    {
        $circuit = $this->resolveCircuitForDossier($dossier, false);
        $initialEtape = $circuit ? $this->resolveCurrentEtape($dossier, $circuit) : null;

        if ($circuit || $initialEtape) {
            $updates = [];
            if ($circuit) {
                $updates['circuit_id'] = $circuit->id;
            }
            if ($initialEtape) {
                $updates['etape_courante_id'] = $initialEtape->id;
            }
            if (! empty($updates)) {
                Dossier::whereKey($dossier->id)->update($updates);
                $dossier->forceFill($updates);
            }
        }

        $this->recordSystemTransition(
            $dossier,
            $actor,
            null,
            $dossier->statut ?: Dossier::STATUS_PENDING,
            'CREATION_DOSSIER',
            'Initialisation du dossier dans le workflow.',
            $circuit,
            null,
            $initialEtape
        );
    }

    /**
     * Calcule l'état complet du workflow d'un dossier (capacités, blocages, transitions, historique).
     *
     * @return array<string, mixed>
     */
    public function getWorkflowState(Dossier $dossier, ?Utilisateur $user = null): array
    {
        $this->requestEvalMemo = [];
        $user ??= auth()->user();
        $circuit = $this->resolveCircuitForDossier($dossier, false);
        $timeline = $this->buildEffectiveTimeline($dossier, $circuit);
        $etapes = $timeline->pluck('etape');
        $currentEtape = $circuit ? $this->resolveCurrentEtape($dossier, $circuit) : null;
        $currentItem = $currentEtape
            ? $timeline->first(fn (array $item) => $item['etape']->id === $currentEtape->id)
            : null;
        $currentCircuit = $currentItem['circuit'] ?? $circuit;

        $transitions = $circuit
            ? ($circuit->relationLoaded('transitions') ? $circuit->transitions : $circuit->transitions()->with(['source', 'cible'])->get())
            : collect();

        $history = JournalTransition::query()
            ->where('model_type', Dossier::class)
            ->where('model_id', $dossier->id)
            ->orderByDesc('date_heure')
            ->get();

        $isSentToCneddt = $this->isSentToCneddtStatut($dossier->statut);
        $completedEtapeIds = $this->computeCompletedEtapeIds($dossier, $etapes, $currentEtape, $history, $isSentToCneddt);

        $canBypass = $user instanceof Utilisateur && $user->canBypassWorkflow();
        $canBypassPayment = $user instanceof Utilisateur && $this->userCanBypassPayment($user);

        $currentCheck = $currentEtape
            ? $this->evaluateStepChecks($dossier, $currentEtape, null, $user, false, $currentCircuit, $currentItem['effective_pieces'] ?? null)
            : [
                'authorized' => $canBypass,
                'pieces' => ['total' => 0, 'mandatory_total' => 0, 'mandatory_uploaded' => true, 'mandatory_validated' => true, 'missing_mandatory' => [], 'unvalidated_mandatory' => []],
                'payment' => ['required' => false, 'paid' => false, 'bypassed' => false],
                'exam' => ['required' => false, 'has_session' => false, 'epreuves_status' => null, 'passed' => true],
                'blocking_reasons' => [],
            ];

        $outgoing = $this->resolveOutgoingTransitions($circuit, $timeline, $transitions, $currentEtape);

        $availableTransitions = $outgoing->map(function (array $item) use ($dossier, $currentEtape, $currentCircuit, $currentItem, $user) {
            /** @var Transition|null $transition */
            $transition = $item['transition'];
            /** @var Etape $target */
            $target = $item['cible'];

            $check = $currentEtape
                ? $this->evaluateStepChecks($dossier, $currentEtape, $transition, $user, false, $currentCircuit, $currentItem['effective_pieces'] ?? null)
                : ['authorized' => true, 'blocking_reasons' => []];

            $allowed = ($check['authorized'] ?? false) && empty($check['blocking_reasons']);

            return [
                'id' => $transition?->id,
                'code' => $transition?->code ?? ('STEP_' . $target->id),
                'libelle' => $transition?->libelle ?? ('Passer à : ' . $target->libelle),
                'type' => $transition?->type ?? Transition::TYPE_STANDARD,
                'source_etape_id' => $currentEtape?->id,
                'cible_etape_id' => $target->id,
                'cible' => [
                    'id' => $target->id,
                    'code' => $target->code,
                    'libelle' => $target->libelle,
                    'statut_libelle' => $target->statut_libelle,
                    'ordre' => $target->ordre ?? 0,
                    'est_finale' => (bool) $target->est_finale,
                ],
                'allowed' => $allowed,
                'blocking_reasons' => $check['blocking_reasons'] ?? [],
                'synthetic' => $transition === null,
            ];
        })->values()->all();

        $isFinalStep = $currentEtape
            ? ($outgoing->isEmpty() && (! $currentCircuit || $currentCircuit->id === $circuit?->id) && ((bool) $currentEtape->est_finale || $outgoing->isEmpty()))
            : false;

        $readyForCneddt = $isFinalStep
            && ! $isSentToCneddt
            && ($currentCheck['authorized'] ?? false)
            && empty($currentCheck['blocking_reasons']);

        $activeScope = strtoupper((string) (
            ($currentCircuit && $currentCircuit->type_circuit === Circuit::TYPE_SOUS_CIRCUIT ? $currentCircuit->sous_circuit_scope : null)
            ?? data_get($dossier->workflow_context, 'active_scope')
            ?? $circuit?->sous_circuit_scope
            ?? ''
        ));

        $isEnAttentePaiement = strtoupper(trim((string) ($dossier->statut ?? ''))) === 'EN_ATTENTE_PAIEMENT';
        $isCurrentPaiement = $currentEtape !== null && $this->isEtapePaiement($currentEtape);
        $factureVisible = $isEnAttentePaiement && $isCurrentPaiement;
        $facture = $factureVisible ? $this->calculerFacture($dossier) : null;
        $availableSousCircuits = $circuit
            ? $this->listAvailableSousCircuits($circuit)
            : [];

        return [
            'dossier_id' => $dossier->id,
            'statut' => $dossier->statut,
            'circuit' => $circuit ? [
                'id' => $circuit->id,
                'code' => $circuit->code,
                'libelle' => $circuit->libelle,
                'nom_entite' => $circuit->nom_entite,
                'type_circuit' => $circuit->type_circuit ?? Circuit::TYPE_PRINCIPAL,
                'sous_circuit_scope' => $circuit->sous_circuit_scope,
            ] : null,
            'etape_courante' => $currentEtape ? [
                'id' => $currentEtape->id,
                'code' => $currentEtape->code,
                'libelle' => $currentEtape->libelle,
                'type_etape' => $currentEtape->type_etape,
                'statut_libelle' => $currentEtape->statut_libelle,
                'ordre' => $currentEtape->ordre ?? 0,
                'roles' => $currentEtape->roles ?? [],
                'est_initiale' => (bool) $currentEtape->est_initiale,
                'est_finale' => (bool) $currentEtape->est_finale,
                'view_key' => $currentItem['view_key'] ?? 'STANDARD',
                'is_sous_circuit' => (bool) ($currentItem['is_sous_circuit'] ?? false),
                'sous_circuit_scope' => $currentItem['sous_circuit_scope'] ?? null,
                'circuit_id' => $currentCircuit?->id,
                'circuit_libelle' => $currentCircuit?->libelle,
            ] : null,
            'effective_etapes' => $timeline->map(function (array $item, int $index) {
                /** @var Etape $e */
                $e = $item['etape'];
                /** @var Circuit $c */
                $c = $item['circuit'];

                return [
                    'id' => $e->id,
                    'circuit_id' => $c->id,
                    'circuit_libelle' => $c->libelle,
                    'is_sous_circuit' => (bool) $item['is_sous_circuit'],
                    'sous_circuit_scope' => $item['sous_circuit_scope'],
                    'code' => $e->code,
                    'libelle' => $e->libelle,
                    'type_etape' => $e->type_etape,
                    'statut_libelle' => $e->statut_libelle,
                    'statut_id' => $e->statut_id,
                    'ordre' => $index + 1,
                    'roles' => $e->roles ?? [],
                    'pieces' => $item['effective_pieces'] ?? ($e->pieces ?? []),
                    'est_initiale' => (bool) $e->est_initiale,
                    'est_finale' => (bool) $e->est_finale,
                    'auto_advance' => (bool) $e->auto_advance,
                    'view_key' => $item['view_key'],
                ];
            })->values()->all(),
            'available_sous_circuits' => $availableSousCircuits,
            'facture' => $factureVisible ? [
                'base_montant' => $facture['base_montant'],
                'sous_circuits_montant' => $facture['sous_circuits_montant'],
                'total_montant' => $facture['total_montant'],
                'sous_circuits' => $facture['sous_circuits'],
            ] : null,
            'completed_etape_ids' => $completedEtapeIds,
            'is_final_step' => $isFinalStep,
            'is_sent_to_cneddt' => $isSentToCneddt,
            'ready_for_cneddt' => $readyForCneddt,
            'workflow_context' => $dossier->workflow_context,
            'unlocked_field_groups' => [
                'identity' => $activeScope === 'MISE_A_JOUR',
                'permit_dates' => $activeScope === 'RENOUVELLEMENT',
            ],
            'capabilities' => [
                'can_bypass' => $canBypass,
                'can_bypass_payment' => $canBypassPayment,
                'can_execute_current_step' => ($currentCheck['authorized'] ?? false) && empty($currentCheck['blocking_reasons']),
            ],
            'current_step_checks' => $currentCheck,
            'available_transitions' => $availableTransitions,
            'history' => $history->map(fn (JournalTransition $j) => [
                'id' => $j->id,
                'transition_id' => $j->transition_id,
                'transition_code' => $j->transition_code,
                'transition_libelle' => $j->transition_libelle,
                'action_type' => $j->action_type ?? 'STANDARD',
                'resultat' => $j->resultat?->value ?? (string) $j->resultat,
                'statut_depart' => $j->statut_depart,
                'statut_cible' => $j->statut_cible,
                'auteur' => $j->auteur,
                'commentaire' => $j->commentaire,
                'date_heure' => $j->date_heure?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Exécute une transition standard dans le circuit du dossier.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function executeTransition(
        Dossier $dossier,
        ?string $transitionId,
        Utilisateur $actor,
        ?string $commentaire = null,
        array $options = []
    ): array {
        $this->requestEvalMemo = [];
        $bypassPayment = (bool) ($options['bypass_payment'] ?? false);
        $forceBypass = (bool) ($options['force_bypass'] ?? false);
        $targetEtapeId = $options['target_etape_id'] ?? null;

        if ($forceBypass && ! $actor->canBypassWorkflow()) {
            throw new WorkflowAuthorizationException("Votre rôle n'est pas autorisé à contourner les règles du workflow.");
        }

        if ($bypassPayment && ! $this->userCanBypassPayment($actor)) {
            throw new WorkflowAuthorizationException("Votre rôle n'est pas autorisé à contourner la vérification de paiement.");
        }

        return DB::transaction(function () use ($dossier, $transitionId, $actor, $commentaire, $bypassPayment, $forceBypass, $targetEtapeId, $options) {
            /** @var Dossier $locked */
            $locked = Dossier::lockForUpdate()->findOrFail($dossier->id);
            $circuit = $this->resolveCircuitForDossier($locked, true);

            if (! $circuit) {
                throw new WorkflowValidationException('Aucun circuit actif n’est associé à ce dossier.', [
                    'circuit' => ['Aucun circuit configuré pour ce type de demande.'],
                ]);
            }

            if (! empty($options['circuit_id']) && $circuit->id !== $options['circuit_id']) {
                throw new WorkflowValidationException('Le circuit indiqué ne correspond pas au circuit actif du dossier.');
            }

            $timeline = $this->buildEffectiveTimeline($locked, $circuit);
            $etapes = $timeline->pluck('etape');
            $currentEtape = $this->resolveCurrentEtape($locked, $circuit);

            if (! $currentEtape) {
                throw new WorkflowValidationException("Impossible de déterminer l'étape courante du dossier.");
            }

            $currentItem = $timeline->first(fn (array $item) => $item['etape']->id === $currentEtape->id);
            $currentCircuit = $currentItem['circuit'] ?? $circuit;

            $transition = null;
            $targetEtape = null;
            $targetCircuit = $currentCircuit;

            if ($transitionId) {
                $transition = Transition::with(['source.statut', 'cible.statut'])
                    ->where('circuit_id', $currentCircuit->id)
                    ->find($transitionId);

                if (! $transition) {
                    throw new WorkflowValidationException('La transition demandée est introuvable dans ce circuit.');
                }

                if ($transition->source_etape_id !== $currentEtape->id && ! $forceBypass) {
                    throw new WorkflowValidationException(
                        "Cette transition ne part pas de l'étape courante (« {$currentEtape->libelle} »).",
                        ['transition_id' => ['Étape source invalide pour l’état actuel du dossier.']]
                    );
                }

                $targetEtape = $transition->cible;
                $targetCircuit = $currentCircuit;
            } elseif ($targetEtapeId) {
                $targetItem = $timeline->first(fn (array $item) => $item['etape']->id === $targetEtapeId);
                if (! $targetItem) {
                    throw new WorkflowValidationException("L'étape cible demandée n'appartient pas au circuit du dossier.");
                }
                $targetEtape = $targetItem['etape'];
                $targetCircuit = $targetItem['circuit'];

                if ($targetCircuit->id === $currentCircuit->id) {
                    $transition = Transition::query()
                        ->where('circuit_id', $currentCircuit->id)
                        ->where('source_etape_id', $currentEtape->id)
                        ->where('cible_etape_id', $targetEtape->id)
                        ->first();

                    if (! $transition && $currentCircuit->transitions()->exists() && ! $forceBypass) {
                        throw new WorkflowValidationException('Aucune transition configurée ne mène à cette étape.');
                    }
                }
            } else {
                // Avance vers la prochaine étape configurée dans la timeline effective (principal + sous-circuits intégrés)
                $outgoing = $this->resolveOutgoingTransitions($circuit, $timeline, $circuit->transitions()->get(), $currentEtape);
                if ($outgoing->isEmpty()) {
                    throw new WorkflowValidationException(
                        "Le dossier est déjà à la dernière étape (« {$currentEtape->libelle} »). Utilisez l'envoi CNEDDT pour finaliser.",
                        ['etape' => ['Dernière étape atteinte : envoi CNEDDT requis pour le statut final.']]
                    );
                }
                if ($outgoing->count() > 1) {
                    throw new WorkflowValidationException(
                        'Plusieurs transitions sont possibles depuis cette étape : précisez transition_id.',
                        ['transition_id' => ['transition_id requis lorsqu’il existe plusieurs branches.']]
                    );
                }
                $first = $outgoing->first();
                $transition = $first['transition'];
                $targetEtape = $first['cible'];
                $targetItem = $timeline->first(fn (array $item) => $item['etape']->id === $targetEtape?->id);
                $targetCircuit = $targetItem['circuit'] ?? $currentCircuit;
            }

            if (! $targetEtape) {
                throw new WorkflowValidationException("L'étape cible de la transition est introuvable.");
            }

            if ($transition && $transition->type === Transition::TYPE_SEND_CNEDDT) {
                throw new WorkflowValidationException(
                    "Cette transition finale déclenche l'envoi CNEDDT. Utilisez l'endpoint /workflow/finaliser-cneddt.",
                    ['cneddt' => ['Transition finale liée au transfert CNEDDT.']]
                );
            }

            $paiementHistorique = app(PaiementHistoriqueService::class);

            if (! $forceBypass) {
                $check = $this->evaluateStepChecks($locked, $currentEtape, $transition, $actor, $bypassPayment, $currentCircuit, $currentItem['effective_pieces'] ?? null);
                if (! ($check['authorized'] ?? false)) {
                    throw new WorkflowAuthorizationException(
                        "Votre rôle ({$actor->role}) n'est pas habilité à traiter l'étape « {$currentEtape->libelle} »."
                    );
                }
                if (! empty($check['blocking_reasons'])) {
                    throw new WorkflowValidationException(
                        implode(' ', $check['blocking_reasons']),
                        ['prerequisites' => $check['blocking_reasons']]
                    );
                }
                if (! empty($check['payment']['bypassed'])) {
                    $facture = $this->calculerFacture($locked);
                    $paiementHistorique->enregistrerBypassPaiement($locked, (float) ($facture['total_montant'] ?? 0));
                }
            } elseif (($bypassPayment || $this->isEtapePaiement($currentEtape))
                && $actor->canBypassWorkflow()
                && ! $paiementHistorique->isDossierPaid($locked)
            ) {
                $facture = $this->calculerFacture($locked);
                $paiementHistorique->enregistrerBypassPaiement($locked, (float) ($facture['total_montant'] ?? 0));
            }

            $statutDepart = $locked->statut;
            $newStatut = $this->resolveEntryStatutForEtape($targetEtape);

            $locked->circuit_id = $circuit->id;
            $locked->etape_courante_id = $targetEtape->id;
            $locked->statut = $newStatut;
            $locked->workflow_context = $this->updateContextForStepEntry(
                $locked->workflow_context ?? [],
                $currentEtape,
                $targetEtape,
                $targetCircuit
            );
            $locked->save();

            if ($newStatut === Dossier::STATUT_EN_ATTENTE_PAIEMENT) {
                $facture = $this->calculerFacture($locked);
                $paiementHistorique->initialiserPaiementEnAttente($locked, (float) ($facture['total_montant'] ?? 0));
            }

            $journal = JournalTransition::create([
                'transition_id' => $transition?->id,
                'circuit_id' => $targetCircuit->id,
                'circuit_libelle' => $targetCircuit->libelle,
                'model_type' => Dossier::class,
                'model_id' => $locked->id,
                'transition_code' => $transition?->code ?? 'STEP_ADVANCE',
                'transition_libelle' => $transition?->libelle ?? ($currentEtape->libelle . ' -> ' . $targetEtape->libelle),
                'date_heure' => now(),
                'auteur' => $actor->workflowDisplayName(),
                'utilisateur_id' => $actor->id,
                'commentaire' => $commentaire,
                'resultat' => ResultatTransition::SUCCESS,
                'action_type' => $forceBypass ? 'BYPASS_ADMIN' : ($transition?->type ?? 'STANDARD'),
                'statut_depart' => $statutDepart,
                'etape_source_id' => $currentEtape->id,
                'statut_cible' => $newStatut,
                'etape_cible_id' => $targetEtape->id,
            ]);

            $this->flushWorkflowCaches();

            return [
                'dossier' => $locked->fresh(),
                'transition' => $journal,
                'workflow_state' => $this->getWorkflowState($locked->fresh(), $actor),
            ];
        });
    }

    /**
     * Permet au rôle habilité (admin / permission workflow.bypass) de changer directement
     * le statut d'un dossier ou de sauter vers une étape cible, avec audit obligatoire.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function overrideWorkflow(Dossier $dossier, Utilisateur $actor, array $payload): array
    {
        if (! $actor->canBypassWorkflow()) {
            throw new WorkflowAuthorizationException(
                "Votre rôle ({$actor->role}) n'a pas le droit de bypasser les étapes ou de changer directement le statut."
            );
        }

        $targetEtapeId = $payload['target_etape_id'] ?? null;
        $statutId = $payload['statut_id'] ?? null;
        $statutLibelle = isset($payload['statut']) ? trim((string) $payload['statut']) : null;
        $commentaire = trim((string) ($payload['commentaire'] ?? ''));

        if (! $targetEtapeId && ! $statutId && ($statutLibelle === null || $statutLibelle === '')) {
            throw new WorkflowValidationException(
                'Spécifiez target_etape_id, statut_id ou statut pour effectuer un changement direct.',
                ['target' => ['Cible manquante.']]
            );
        }

        if ($commentaire === '') {
            $commentaire = 'Contournement administrateur (bypass workflow).';
        }

        return DB::transaction(function () use ($dossier, $actor, $targetEtapeId, $statutId, $statutLibelle, $commentaire) {
            /** @var Dossier $locked */
            $locked = Dossier::lockForUpdate()->findOrFail($dossier->id);
            $circuit = $this->resolveCircuitForDossier($locked, true);
            $sourceEtape = $circuit ? $this->resolveCurrentEtape($locked, $circuit) : null;
            $statutDepart = $locked->statut;

            $targetEtape = null;
            $newStatut = $statutLibelle;

            if ($targetEtapeId) {
                $targetEtape = Etape::with('statut')->find($targetEtapeId);
                if (! $targetEtape) {
                    throw new WorkflowValidationException('Étape cible introuvable.', [
                        'target_etape_id' => ['Étape introuvable.'],
                    ]);
                }
                if ($circuit && $targetEtape->circuit_id !== $circuit->id) {
                    $targetCircuit = Circuit::find($targetEtape->circuit_id);
                    if ($targetCircuit && $targetCircuit->type_circuit === Circuit::TYPE_SOUS_CIRCUIT) {
                        $locked->workflow_context = $this->updateContextForStepEntry(
                            $locked->workflow_context ?? [],
                            $sourceEtape,
                            $targetEtape,
                            $targetCircuit
                        );
                    } elseif ($targetCircuit) {
                        $circuit = $targetCircuit;
                        $locked->circuit_id = $circuit->id;
                    }
                } else {
                    $locked->workflow_context = $this->updateContextForStepEntry(
                        $locked->workflow_context ?? [],
                        $sourceEtape,
                        $targetEtape,
                        $circuit ?? new Circuit()
                    );
                }
                $newStatut = $targetEtape->statut_libelle
                    ?: $targetEtape->statut?->libelle
                    ?: $targetEtape->libelle;
                $locked->etape_courante_id = $targetEtape->id;
            } else {
                if ($statutId) {
                    $statutModel = Statut::find($statutId);
                    if (! $statutModel) {
                        throw new WorkflowValidationException('Statut cible introuvable.', [
                            'statut_id' => ['Statut introuvable.'],
                        ]);
                    }
                    $newStatut = $statutModel->libelle;
                }

                if ($circuit && $newStatut) {
                    $norm = $this->normalizeLabel($newStatut);
                    $matched = $circuit->etapes()->get()->first(
                        fn (Etape $e) => $this->normalizeLabel($e->statut_libelle) === $norm
                            || $this->normalizeLabel($e->code) === $norm
                            || $this->normalizeLabel($e->libelle) === $norm
                    );
                    if ($matched) {
                        $targetEtape = $matched;
                        $locked->etape_courante_id = $matched->id;
                    }
                }
            }

            $locked->statut = $newStatut;
            $locked->save();

            $journal = JournalTransition::create([
                'transition_id' => null,
                'circuit_id' => $circuit?->id,
                'circuit_libelle' => $circuit?->libelle,
                'model_type' => Dossier::class,
                'model_id' => $locked->id,
                'transition_code' => 'BYPASS_ADMIN',
                'transition_libelle' => $targetEtape
                    ? "Bypass vers l'étape : {$targetEtape->libelle}"
                    : "Changement direct de statut -> {$newStatut}",
                'date_heure' => now(),
                'auteur' => $actor->workflowDisplayName(),
                'utilisateur_id' => $actor->id,
                'commentaire' => $commentaire,
                'resultat' => ResultatTransition::SUCCESS,
                'action_type' => 'BYPASS_ADMIN',
                'statut_depart' => $statutDepart,
                'etape_source_id' => $sourceEtape?->id,
                'statut_cible' => $newStatut,
                'etape_cible_id' => $targetEtape?->id,
            ]);

            $this->flushWorkflowCaches();

            return [
                'dossier' => $locked->fresh(),
                'journal' => $journal,
                'workflow_state' => $this->getWorkflowState($locked->fresh(), $actor),
            ];
        });
    }

    /**
     * Vérifie que le dossier est éligible à la finalisation + envoi CNEDDT pour édition de la carte.
     */
    public function assertCanFinalizeToCneddt(
        Dossier $dossier,
        Utilisateur $actor,
        bool $forceBypass = false,
        bool $bypassPayment = false
    ): void {
        $this->requestEvalMemo = [];
        if ($this->isSentToCneddtStatut($dossier->statut) && ! $forceBypass) {
            throw new WorkflowValidationException('Ce dossier a déjà été transmis à la CNEDDT.', [
                'cneddt' => ['Dossier déjà au statut ' . $dossier->statut . '.'],
            ]);
        }

        if ($forceBypass) {
            if (! $actor->canBypassWorkflow()) {
                throw new WorkflowAuthorizationException("Votre rôle n'est pas autorisé à bypasser la finalisation CNEDDT.");
            }

            $paiementHistorique = app(PaiementHistoriqueService::class);
            if (! $paiementHistorique->isDossierPaid($dossier)) {
                $facture = $this->calculerFacture($dossier);
                $paiementHistorique->enregistrerBypassPaiement($dossier, (float) ($facture['total_montant'] ?? 0));
            }

            return;
        }

        $enforcePaymentForCneddt = function () use ($dossier, $actor, $bypassPayment): void {
            $paiementHistorique = app(PaiementHistoriqueService::class);
            $paymentBypassed = $bypassPayment && $this->userCanBypassPayment($actor);
            if ($paymentBypassed) {
                if (! $paiementHistorique->isDossierPaid($dossier)) {
                    $facture = $this->calculerFacture($dossier);
                    $paiementHistorique->enregistrerBypassPaiement($dossier, (float) ($facture['total_montant'] ?? 0));
                }

                return;
            }

            $verif = $paiementHistorique->verifierPaiementPourEnvoiCneddt($dossier);
            if (! ($verif['valid'] ?? false)) {
                throw new DossierHttpException(
                    (string) ($verif['reason'] ?? 'Paiement non vérifié pour ce dossier avant envoi CNEDDT.'),
                    420,
                    ['paiement' => [(string) ($verif['reason'] ?? 'Paiement requis avant envoi CNEDDT.')]]
                );
            }
        };

        $circuit = $this->resolveCircuitForDossier($dossier, true);
        if (! $circuit) {
            $enforcePaymentForCneddt();
            return; // Circuit non encore paramétré en base pour ce type de demande : contrôle paiement CNEDDT seul
        }

        $timeline = $this->buildEffectiveTimeline($dossier, $circuit);
        if ($timeline->isEmpty()) {
            $enforcePaymentForCneddt();
            return;
        }

        $currentEtape = $this->resolveCurrentEtape($dossier, $circuit);
        if (! $currentEtape) {
            $enforcePaymentForCneddt();
            return;
        }

        $currentItem = $timeline->first(fn (array $item) => $item['etape']->id === $currentEtape->id);
        $currentCircuit = $currentItem['circuit'] ?? $circuit;

        $outgoing = $this->resolveOutgoingTransitions($circuit, $timeline, $circuit->transitions()->get(), $currentEtape);
        $isFinalStep = $outgoing->isEmpty()
            && $currentCircuit->id === $circuit->id
            && ((bool) $currentEtape->est_finale || $outgoing->isEmpty());

        if (! $isFinalStep) {
            throw new WorkflowValidationException(
                "Le dossier doit atteindre l'étape finale avant l'envoi à la CNEDDT (étape actuelle : « {$currentEtape->libelle} »).",
                ['etape' => ["Étape courante non finale : {$currentEtape->libelle}."]]
            );
        }

        $enforcePaymentForCneddt();

        $check = $this->evaluateStepChecks($dossier, $currentEtape, null, $actor, $bypassPayment, $currentCircuit, $currentItem['effective_pieces'] ?? null);
        if (! ($check['authorized'] ?? false)) {
            throw new WorkflowAuthorizationException(
                "Votre rôle ({$actor->role}) n'est pas habilité à finaliser l'étape « {$currentEtape->libelle} »."
            );
        }

        if (! empty($check['blocking_reasons'])) {
            throw new WorkflowValidationException(
                implode(' ', $check['blocking_reasons']),
                ['prerequisites' => $check['blocking_reasons']]
            );
        }
    }

    /**
     * Marque atomiquement un dossier comme envoyé à la CNEDDT (`DOSSIER ENVOYER`)
     * et trace la transition finale dans `journal_transitions`.
     */
    public function markSentToCneddt(
        Dossier $dossier,
        ?Utilisateur $actor = null,
        ?string $commentaire = null,
        ?string $actionType = 'CNEDDT_TRANSFER'
    ): Dossier {
        $actor ??= auth()->user();

        return DB::transaction(function () use ($dossier, $actor, $commentaire, $actionType) {
            /** @var Dossier $locked */
            $locked = Dossier::lockForUpdate()->findOrFail($dossier->id);
            $circuit = $this->resolveCircuitForDossier($locked, false);
            $etapes = $circuit ? $circuit->etapes()->get() : collect();
            $sourceEtape = $circuit ? $this->resolveCurrentEtape($locked, $circuit) : null;
            $finalEtape = $etapes->firstWhere('est_finale', true) ?? $etapes->last() ?? $sourceEtape;
            $statutDepart = $locked->statut;

            $locked->statut = Dossier::STATUT_DOSSIER_ENVOYER;
            if ($circuit) {
                $locked->circuit_id = $circuit->id;
            }
            if ($finalEtape) {
                $locked->etape_courante_id = $finalEtape->id;
            }
            $locked->save();

            $this->recordSystemTransition(
                $locked,
                $actor,
                $statutDepart,
                Dossier::STATUT_DOSSIER_ENVOYER,
                $actionType ?: 'CNEDDT_TRANSFER',
                $commentaire ?: 'Envoi confirmé vers la CNEDDT pour édition de la carte.',
                $circuit,
                $sourceEtape,
                $finalEtape
            );

            $this->flushWorkflowCaches();

            return $locked->fresh();
        });
    }

    /**
     * Journalise tout changement d'état métier effectué hors transition utilisateur directe
     * (création, validation auto-école, transfert CNEDDT, disponibilité carte, remise candidat).
     */
    public function recordSystemTransition(
        Dossier $dossier,
        ?Utilisateur $actor,
        ?string $statutDepart,
        string $statutCible,
        string $actionType,
        ?string $commentaire = null,
        ?Circuit $circuit = null,
        ?Etape $sourceEtape = null,
        ?Etape $cibleEtape = null
    ): JournalTransition {
        $circuit ??= $this->resolveCircuitForDossier($dossier, false);

        $journal = JournalTransition::create([
            'transition_id' => null,
            'circuit_id' => $circuit?->id,
            'circuit_libelle' => $circuit?->libelle,
            'model_type' => Dossier::class,
            'model_id' => $dossier->id,
            'transition_code' => $actionType,
            'transition_libelle' => $commentaire ?: $actionType,
            'date_heure' => now(),
            'auteur' => $actor instanceof Utilisateur ? $actor->workflowDisplayName() : 'Système',
            'utilisateur_id' => $actor instanceof Utilisateur ? $actor->id : null,
            'commentaire' => $commentaire,
            'resultat' => ResultatTransition::SUCCESS,
            'action_type' => $actionType,
            'statut_depart' => $statutDepart,
            'etape_source_id' => $sourceEtape?->id,
            'statut_cible' => $statutCible,
            'etape_cible_id' => $cibleEtape?->id,
        ]);

        $this->flushWorkflowCaches();

        return $journal;
    }

    public function userCanExecuteEtape(?Utilisateur $user, Etape $etape, ?Circuit $circuit = null): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->canBypassWorkflow()) {
            return true;
        }

        $userRole = $this->normalizeRole($user->role);
        $resolvedCircuit = $circuit ?? ($etape->relationLoaded('circuit') ? $etape->circuit : $etape->circuit()->first());
        $isSubCircuitStep = $resolvedCircuit?->type_circuit === Circuit::TYPE_SOUS_CIRCUIT;

        // Les rôles enregistreur et archivage sont explicitement habilités sur les étapes internes des sous-circuits.
        if ($isSubCircuitStep && in_array($userRole, ['enregistreur', 'archivage'], true)) {
            return true;
        }

        $etapeRoles = is_array($etape->roles) ? $etape->roles : [];

        if (empty($etapeRoles)) {
            return $userRole !== 'candidat';
        }

        foreach ($etapeRoles as $allowedRole) {
            if ($this->normalizeRole((string) $allowedRole) === $userRole) {
                return true;
            }
        }

        return false;
    }

    public function userCanBypassPayment(?Utilisateur $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->canBypassWorkflow()) {
            return true;
        }

        return $this->normalizeRole($user->role) === 'archivage';
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateStepChecks(
        Dossier $dossier,
        Etape $etape,
        ?Transition $transition,
        ?Utilisateur $user,
        bool $bypassPayment,
        ?Circuit $circuit = null,
        ?array $effectivePieces = null
    ): array {
        $authorized = $this->userCanExecuteEtape($user, $etape, $circuit);
        $blocking = [];

        $condition = is_array($transition?->condition) ? $transition->condition : [];

        // 1. Vérification des pièces justificatives obligatoires (incluant celles injectées des sous-circuits)
        $piecesCheck = $this->evaluatePieces($dossier, $etape, (bool) ($condition['require_pieces_validated'] ?? true), $effectivePieces);
        if (! $piecesCheck['mandatory_uploaded']) {
            $blocking[] = 'Pièces obligatoires manquantes : ' . implode(', ', $piecesCheck['missing_mandatory']) . '.';
        } elseif (! $piecesCheck['mandatory_validated']) {
            $blocking[] = 'Pièces obligatoires non validées : ' . implode(', ', $piecesCheck['unvalidated_mandatory']) . '.';
        }

        // 2. Vérification du paiement si l'étape ou la transition l'exige
        $paymentRequired = (bool) ($condition['require_payment'] ?? $this->isEtapePaiement($etape));
        $paid = false;
        if ($paymentRequired) {
            $paidMemoKey = 'paid:' . $dossier->id;
            if (! array_key_exists($paidMemoKey, $this->requestEvalMemo)) {
                $this->requestEvalMemo[$paidMemoKey] = app(PaiementHistoriqueService::class)->isDossierPaid($dossier);
            }
            $paid = (bool) $this->requestEvalMemo[$paidMemoKey];
        }
        $paymentBypassed = $paymentRequired && ! $paid && $bypassPayment && $this->userCanBypassPayment($user);

        if ($paymentRequired && ! $paid && ! $paymentBypassed) {
            $blocking[] = 'Le paiement du dossier est requis pour valider cette étape.';
        }

        // 3. Vérification session & épreuves d'examen si applicable
        $examRequired = (bool) ($condition['require_epreuves_reussies'] ?? $this->isEtapeExamen($etape));
        $examCheck = $this->evaluateExamStatus($dossier, $examRequired);
        if ($examRequired) {
            if (! $examCheck['has_session']) {
                $blocking[] = "Aucune programmation d'examen n'est enregistrée pour ce dossier.";
            } elseif (! $examCheck['passed']) {
                $blocking[] = "Les épreuves d'examen ne sont pas toutes réussies (statut actuel : {$examCheck['epreuves_status']}).";
            }
        }

        // 4. Champs dossier obligatoires configurés sur la transition (si définis)
        $requiredFields = is_array($condition['require_fields'] ?? null) ? $condition['require_fields'] : [];
        foreach ($requiredFields as $field) {
            $val = $dossier->getAttribute((string) $field);
            if ($val === null || (is_string($val) && trim($val) === '')) {
                $blocking[] = "Le champ « {$field} » du dossier est requis.";
            }
        }

        return [
            'authorized' => $authorized,
            'pieces' => $piecesCheck,
            'payment' => [
                'required' => $paymentRequired,
                'paid' => $paid,
                'bypassed' => $paymentBypassed,
            ],
            'exam' => $examCheck,
            'blocking_reasons' => $blocking,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluatePieces(Dossier $dossier, Etape $etape, bool $requireValidated, ?array $effectivePieces = null): array
    {
        $pieces = is_array($effectivePieces) ? $effectivePieces : (is_array($etape->pieces) ? $etape->pieces : []);
        $mandatory = array_values(array_filter($pieces, fn ($p) => is_array($p) && ! empty($p['obligatoire'])));

        if (empty($mandatory)) {
            return [
                'total' => count($pieces),
                'mandatory_total' => 0,
                'mandatory_uploaded' => true,
                'mandatory_validated' => true,
                'missing_mandatory' => [],
                'unvalidated_mandatory' => [],
            ];
        }

        $docsMemoKey = 'docs:' . $dossier->id;
        if (! array_key_exists($docsMemoKey, $this->requestEvalMemo)) {
            $this->requestEvalMemo[$docsMemoKey] = $dossier->documents()->with(['pieceJustificatif', 'typeDocument'])->get();
        }
        /** @var Collection $documents */
        $documents = $this->requestEvalMemo[$docsMemoKey];

        $typeDocIds = array_values(array_filter(array_map(fn ($p) => $p['type_document'] ?? null, $mandatory)));
        sort($typeDocIds);
        $refLabels = $typeDocIds !== []
            ? $this->rememberTaggedCache(
                ['referentiels'],
                'workflow:ref_labels:' . md5(implode('|', $typeDocIds)),
                3600,
                fn () => Referentiel::whereIn('id', $typeDocIds)->pluck('libelle', 'id')->all()
            )
            : [];

        $missing = [];
        $unvalidated = [];

        foreach ($mandatory as $piece) {
            $typeDocId = (string) ($piece['type_document'] ?? '');
            $pieceLabel = (string) ($piece['libelle'] ?? ($refLabels[$typeDocId] ?? $typeDocId));
            $expectedRefLabel = isset($refLabels[$typeDocId]) ? $this->normalizeLabel($refLabels[$typeDocId]) : null;

            $matching = $documents->filter(function ($doc) use ($typeDocId, $expectedRefLabel) {
                if ((string) ($doc->type_document_id ?? '') === $typeDocId) {
                    return true;
                }
                if ((string) ($doc->piece_justification_id ?? '') === $typeDocId) {
                    return true;
                }
                if ((string) ($doc->pieceJustificatif?->type_document_id ?? '') === $typeDocId) {
                    return true;
                }
                if ($expectedRefLabel !== null && $doc->pieceJustificatif?->libelle) {
                    return $this->normalizeLabel($doc->pieceJustificatif->libelle) === $expectedRefLabel;
                }

                return false;
            });

            if ($matching->isEmpty()) {
                $missing[] = $pieceLabel;
                continue;
            }

            if ($requireValidated && ! $matching->contains(fn ($doc) => (bool) $doc->valide === true)) {
                $unvalidated[] = $pieceLabel;
            }
        }

        return [
            'total' => count($pieces),
            'mandatory_total' => count($mandatory),
            'mandatory_uploaded' => empty($missing),
            'mandatory_validated' => empty($missing) && empty($unvalidated),
            'missing_mandatory' => $missing,
            'unvalidated_mandatory' => $unvalidated,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateExamStatus(Dossier $dossier, bool $required): array
    {
        if (! $required) {
            return [
                'required' => false,
                'has_session' => false,
                'epreuves_status' => null,
                'passed' => true,
            ];
        }

        $examMemoKey = 'exam:' . $dossier->id;
        if (! array_key_exists($examMemoKey, $this->requestEvalMemo)) {
            $this->requestEvalMemo[$examMemoKey] = [
                'has_session' => $dossier->programmeSessions()->exists(),
                'resultats' => $dossier->resultats()->orderBy('date')->orderBy('created_at')->get(),
            ];
        }
        $hasSession = (bool) $this->requestEvalMemo[$examMemoKey]['has_session'];
        $resultats = $this->requestEvalMemo[$examMemoKey]['resultats'];

        if ($resultats->isEmpty()) {
            return [
                'required' => true,
                'has_session' => $hasSession,
                'epreuves_status' => 'non_saisi',
                'passed' => false,
            ];
        }

        $groups = ['creneaux' => [], 'code_conduite' => [], 'tour_ville' => []];
        foreach ($resultats as $r) {
            $type = strtolower(trim((string) ($r->typeExamen ?? '')));
            $res = strtolower(trim((string) ($r->statut ?? 'non_saisi')));
            if (str_contains($type, 'creneau')) {
                $groups['creneaux'][] = $res;
            } elseif (str_contains($type, 'code')) {
                $groups['code_conduite'][] = $res;
            } elseif (str_contains($type, 'ville')) {
                $groups['tour_ville'][] = $res;
            }
        }

        $overallByType = [];
        foreach ($groups as $k => $attempts) {
            if (empty($attempts)) {
                $overallByType[$k] = 'non_saisi';
            } elseif (in_array('reussi', $attempts, true)) {
                $overallByType[$k] = 'reussi';
            } elseif (count($attempts) >= 3) {
                $overallByType[$k] = 'echoue';
            } else {
                $overallByType[$k] = end($attempts) ?: 'non_saisi';
            }
        }

        if (count(array_unique($overallByType)) === 1 && $overallByType['creneaux'] === 'reussi') {
            $general = 'reussi';
        } elseif (in_array('echoue', $overallByType, true)) {
            $general = 'echoue';
        } elseif (in_array('absent', $overallByType, true)) {
            $general = 'absent';
        } else {
            $general = 'non_saisi';
        }

        return [
            'required' => true,
            'has_session' => $hasSession,
            'epreuves_status' => $general,
            'passed' => $hasSession && $general === 'reussi',
        ];
    }

    /**
     * Résout les transitions sortantes depuis $currentEtape sur la timeline effective
     * (gère les transitions DB intra-circuit et le passage dynamique entre principal et sous-circuits).
     *
     * @param  Collection<int, array<string, mixed>>  $timeline
     */
    private function resolveOutgoingTransitions(
        ?Circuit $circuit,
        Collection $timeline,
        Collection $transitions,
        ?Etape $currentEtape
    ): Collection {
        if (! $circuit || ! $currentEtape || $timeline->isEmpty()) {
            return collect();
        }

        $ordered = $timeline->values();
        $idx = $ordered->search(fn (array $item) => $item['etape']->id === $currentEtape->id);
        $currentItem = $idx !== false ? $ordered->get($idx) : null;
        $currentCircuit = $currentItem['circuit'] ?? $circuit;
        $nextItem = ($idx !== false && $idx + 1 < $ordered->count()) ? $ordered->get($idx + 1) : null;

        // Si des transitions explicites existent pour le circuit courant ET que l'on reste dans le même circuit
        // (et sans sous-circuit inséré juste après l'étape actuelle), on suit le graphe explicite.
        $currentTransitions = $currentCircuit->id === $circuit->id
            ? $transitions
            : ($currentCircuit->relationLoaded('transitions')
                ? $currentCircuit->transitions
                : $currentCircuit->transitions()->with(['source', 'cible'])->get());

        if ($currentTransitions->isNotEmpty() && (! $nextItem || $nextItem['circuit']->id === $currentCircuit->id)) {
            $explicit = $currentTransitions
                ->where('source_etape_id', $currentEtape->id)
                ->filter(fn (Transition $t) => $t->cible !== null)
                ->map(fn (Transition $t) => ['transition' => $t, 'cible' => $t->cible])
                ->values();

            if ($explicit->isNotEmpty()) {
                return $explicit;
            }
        }

        if (! $nextItem) {
            return collect();
        }

        return collect([
            ['transition' => null, 'cible' => $nextItem['etape']],
        ]);
    }

    /**
     * @return list<string>
     */
    private function computeCompletedEtapeIds(
        Dossier $dossier,
        Collection $etapes,
        ?Etape $currentEtape,
        Collection $history,
        bool $isSentToCneddt
    ): array {
        if ($etapes->isEmpty()) {
            return [];
        }

        if ($isSentToCneddt) {
            return $etapes->pluck('id')->all();
        }

        $completed = [];
        foreach (data_get($dossier->workflow_context, 'completed_etape_ids', []) as $doneId) {
            if (is_string($doneId) && $doneId !== '') {
                $completed[$doneId] = true;
            }
        }

        foreach ($history as $entry) {
            if (($entry->resultat?->value ?? $entry->resultat) === ResultatTransition::SUCCESS->value && $entry->etape_source_id) {
                $completed[$entry->etape_source_id] = true;
            }
        }

        if ($currentEtape) {
            $ordered = $etapes->values();
            $currentIndex = $ordered->search(fn (Etape $e) => $e->id === $currentEtape->id);
            if ($currentIndex !== false && $currentIndex > 0) {
                for ($i = 0; $i < $currentIndex; $i++) {
                    $completed[$ordered[$i]->id] = true;
                }
            }
        }

        return array_keys($completed);
    }

    /**
     * Construit dynamiquement la timeline effective d'un dossier :
     * Étapes initiales jusqu'à l'étape de sélection (incluse) -> Étapes des sous-circuits sélectionnés -> Étapes communes restantes.
     * L'étape de sélection des sous-circuits peut ainsi être initiale (ordre 1) ou intermédiaire (ex: ordre 2 après complétion).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function buildEffectiveTimeline(Dossier $dossier, ?Circuit $principalCircuit): Collection
    {
        if (! $principalCircuit) {
            return collect();
        }

        $principalEtapes = ($principalCircuit->relationLoaded('etapes')
            ? $principalCircuit->etapes
            : $principalCircuit->etapes()->with('statut')->get())->values();

        if ($principalEtapes->isEmpty()) {
            return collect();
        }

        $selectedIds = collect(data_get($dossier->workflow_context, 'selected_sous_circuits', []))
            ->pluck('id')
            ->filter()
            ->values()
            ->all();

        $subCircuitsById = ! empty($selectedIds)
            ? $this->loadSousCircuitsMap()
            : collect();

        $selectionIdx = $principalEtapes->search(
            fn (Etape $e) => $this->resolveViewKey($e, $principalCircuit, false) === 'SELECTION_SOUS_CIRCUITS'
        );
        if ($selectionIdx === false) {
            $selectionIdx = 0;
        }

        // Si l'étape juste après la sélection est « COMPLETION DE DOSSIER », les sous-circuits s'insèrent après elle
        // pour que l'agent complète d'abord toutes les pièces requises (base + pièces dynamiques des sous-circuits choisis).
        $afterSelection = $principalEtapes->get($selectionIdx + 1);
        $insertionIdx = ($afterSelection && $this->isEtapeCompletion($afterSelection))
            ? $selectionIdx + 1
            : $selectionIdx;

        // Agréger les pièces justificatives configurées sur les sous-circuits sélectionnés
        $dynamicCompletionPieces = [];
        foreach ($selectedIds as $scId) {
            /** @var Circuit|null $sub */
            $sub = $subCircuitsById->get($scId);
            if (! $sub) {
                continue;
            }
            $subEtapes = $sub->relationLoaded('etapes') ? $sub->etapes : $sub->etapes()->with('statut')->get();
            foreach ($subEtapes as $subEtape) {
                foreach ((is_array($subEtape->pieces) ? $subEtape->pieces : []) as $piece) {
                    if (! is_array($piece) || empty($piece['type_document'])) {
                        continue;
                    }
                    $piece['source_sous_circuit'] = $sub->libelle;
                    $piece['source_sous_circuit_id'] = $sub->id;
                    $dynamicCompletionPieces[] = $piece;
                }
            }
        }

        $items = collect();

        $hasSubCircuitSelection = ! empty($selectedIds);

        // 1. Étapes du circuit principal avant et jusqu'au point d'insertion (Sélection -> Complétion si présente)
        foreach ($principalEtapes->slice(0, $insertionIdx + 1) as $preEtape) {
            $basePieces = is_array($preEtape->pieces) ? $preEtape->pieces : [];
            $effectivePieces = ($this->isEtapeCompletion($preEtape) && $hasSubCircuitSelection)
                ? $this->mergeEtapePieces([], $dynamicCompletionPieces)
                : $basePieces;

            $items->push([
                'etape' => $preEtape,
                'circuit' => $principalCircuit,
                'is_sous_circuit' => false,
                'sous_circuit_scope' => $principalCircuit->sous_circuit_scope,
                'view_key' => $this->resolveViewKey($preEtape, $principalCircuit, false),
                'effective_pieces' => $effectivePieces,
            ]);
        }

        // 2. Étapes de chaque sous-circuit sélectionné (insérées juste après Complétion / Sélection)
        // Lorsque la complétion précède les sous-circuits, les pièces ont déjà été collectées/validées en Complétion :
        // on ne les redemande pas une seconde fois sur l'étape interne du sous-circuit.
        $completionHandledBeforeSubCircuits = $afterSelection && $this->isEtapeCompletion($afterSelection);
        foreach ($selectedIds as $scId) {
            /** @var Circuit|null $sub */
            $sub = $subCircuitsById->get($scId);
            if (! $sub) {
                continue;
            }
            $subEtapes = $sub->relationLoaded('etapes') ? $sub->etapes : $sub->etapes()->with('statut')->get();
            foreach ($subEtapes as $subEtape) {
                $items->push([
                    'etape' => $subEtape,
                    'circuit' => $sub,
                    'is_sous_circuit' => true,
                    'sous_circuit_scope' => $sub->sous_circuit_scope,
                    'view_key' => $this->resolveViewKey($subEtape, $sub, false),
                    'effective_pieces' => $completionHandledBeforeSubCircuits
                        ? []
                        : (is_array($subEtape->pieces) ? $subEtape->pieces : []),
                ]);
            }
        }

        // 3. Étapes communes restantes du circuit principal (ex: paiement, validation, envoi CNEDDT)
        foreach ($principalEtapes->slice($insertionIdx + 1) as $remainingEtape) {
            $items->push([
                'etape' => $remainingEtape,
                'circuit' => $principalCircuit,
                'is_sous_circuit' => false,
                'sous_circuit_scope' => $principalCircuit->sous_circuit_scope,
                'view_key' => $this->resolveViewKey($remainingEtape, $principalCircuit, false),
                'effective_pieces' => is_array($remainingEtape->pieces) ? $remainingEtape->pieces : [],
            ]);
        }

        return $items->values();
    }

    private function isEtapeCompletion(Etape $etape): bool
    {
        $explicitType = strtoupper(trim((string) ($etape->type_etape ?? '')));
        if ($explicitType !== '') {
            return $explicitType === Etape::TYPE_COMPLETION;
        }

        $haystack = strtoupper(($etape->libelle ?? '') . ' ' . ($etape->statut_libelle ?? '') . ' ' . ($etape->code ?? ''));

        return str_contains($haystack, 'COMPLETION');
    }

    /**
     * Fusionne les pièces de base de l'étape de complétion avec celles requises par les sous-circuits choisis.
     *
     * @param  list<array<string, mixed>>  $basePieces
     * @param  list<array<string, mixed>>  $extraPieces
     * @return list<array<string, mixed>>
     */
    private function mergeEtapePieces(array $basePieces, array $extraPieces): array
    {
        $merged = [];
        $byKey = [];

        foreach (array_merge($basePieces, $extraPieces) as $piece) {
            if (! is_array($piece)) {
                continue;
            }
            $typeDoc = (string) ($piece['type_document'] ?? '');
            $normLabel = $this->normalizeLabel((string) ($piece['libelle'] ?? ''));
            $key = $typeDoc !== '' ? 'id:' . $typeDoc : 'lbl:' . $normLabel;

            if ($key === 'id:' || $key === 'lbl:') {
                continue;
            }

            if (isset($byKey[$key])) {
                $existingIdx = $byKey[$key];
                if (! empty($piece['obligatoire'])) {
                    $merged[$existingIdx]['obligatoire'] = true;
                }
                if (! empty($piece['source_sous_circuit']) && empty($merged[$existingIdx]['source_sous_circuit'])) {
                    $merged[$existingIdx]['source_sous_circuit'] = $piece['source_sous_circuit'];
                }
            } else {
                $byKey[$key] = count($merged);
                $merged[] = $piece;
            }
        }

        return $merged;
    }

    /**
     * Résout la clé de vue UI associée à une étape selon son type explicite, son code, son libellé ou son sous-circuit.
     */
    public function resolveViewKey(Etape $etape, Circuit $circuit, bool $isFirstPrincipalStep = false): string
    {
        $explicitType = strtoupper(trim((string) ($etape->type_etape ?? '')));
        if ($explicitType !== '') {
            if (in_array($explicitType, [
                Etape::TYPE_SELECTION_SOUS_CIRCUITS,
                Etape::TYPE_MISE_A_JOUR,
                Etape::TYPE_RENOUVELLEMENT,
                Etape::TYPE_PAIEMENT,
            ], true)) {
                return $explicitType;
            }

            return 'STANDARD';
        }

        $code = strtoupper(trim((string) ($etape->code ?? '')));
        $text = strtoupper(trim(($etape->libelle ?? '') . ' ' . ($etape->statut_libelle ?? '')));

        if (str_starts_with($code, 'STD-') || $code === 'STANDARD') {
            return 'STANDARD';
        }
        if (
            str_starts_with($code, 'SEL-SC')
            || str_contains($code, 'SELECTION_SOUS_CIRCUIT')
            || (str_contains($text, 'SELECTION') && (str_contains($text, 'SOUS-CIRCUIT') || str_contains($text, 'SOUS CIRCUIT') || str_contains($text, 'DE CIRCUIT')))
        ) {
            return 'SELECTION_SOUS_CIRCUITS';
        }
        if (str_starts_with($code, 'MAJ-') || str_contains($code, 'MISE_A_JOUR')) {
            return 'MISE_A_JOUR';
        }
        if (str_starts_with($code, 'REN-') || str_contains($code, 'RENOUVELLEMENT')) {
            return 'RENOUVELLEMENT';
        }
        if ($this->isEtapePaiement($etape)) {
            return 'PAIEMENT';
        }
        if ($circuit->type_circuit === Circuit::TYPE_SOUS_CIRCUIT) {
            $scope = strtoupper(trim((string) ($circuit->sous_circuit_scope ?? '')));
            if ($scope === 'MISE_A_JOUR') {
                return 'MISE_A_JOUR';
            }
            if ($scope === 'RENOUVELLEMENT') {
                return 'RENOUVELLEMENT';
            }

            return 'STANDARD';
        }

        return 'STANDARD';
    }

    /**
     * Liste les sous-circuits actifs compatibles avec le circuit principal + leurs tarifs référentiels.
     *
     * @param  array<string, array<string, mixed>>  $tarifsByCode
     * @return list<array<string, mixed>>
     */
    public function listAvailableSousCircuits(Circuit $principalCircuit, array $tarifsByCode = []): array
    {
        if ($tarifsByCode === []) {
            $tarifsByCode = $this->loadSousCircuitTariffs();
        }

        $sousCircuits = $this->loadSousCircuitsMap()
            ->filter(function (Circuit $sc) use ($principalCircuit) {
                return (bool) $sc->actif
                    && ($sc->parent_circuit_id === $principalCircuit->id || $sc->parent_circuit_id === null);
            })
            ->values();

        return $sousCircuits->map(function (Circuit $sc) use ($tarifsByCode) {
            $tarif = $this->matchTariffForSousCircuit($sc, $tarifsByCode);

            return [
                'id' => $sc->id,
                'code' => $sc->code,
                'libelle' => $sc->libelle,
                'parent_circuit_id' => $sc->parent_circuit_id,
                'sous_circuit_scope' => $sc->sous_circuit_scope,
                'montant' => $tarif['montant'],
                'referentiel_id' => $tarif['referentiel_id'],
                'referentiel_code' => $tarif['referentiel_code'],
                'etapes_count' => $sc->etapes->count(),
                'etapes' => $sc->etapes->map(fn (Etape $e) => [
                    'id' => $e->id,
                    'code' => $e->code,
                    'libelle' => $e->libelle,
                    'type_etape' => $e->type_etape,
                    'ordre' => $e->ordre ?? 0,
                    'roles' => $e->roles ?? [],
                    'pieces' => $e->pieces ?? [],
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Calcule la facture cumulée d'un dossier : montant de base + somme des sous-circuits sélectionnés (depuis referentiels).
     *
     * @param  list<string>|null  $overrideSousCircuitIds
     * @return array<string, mixed>
     */
    public function calculerFacture(Dossier $dossier, ?array $overrideSousCircuitIds = null): array
    {
        $tarifsByCode = $this->loadSousCircuitTariffs();

        $selectedRows = [];
        $sousCircuitsMap = $this->loadSousCircuitsMap();
        if ($overrideSousCircuitIds !== null) {
            foreach ($overrideSousCircuitIds as $scId) {
                /** @var Circuit|null $sc */
                $sc = $sousCircuitsMap->get($scId);
                if (! $sc) {
                    continue;
                }
                $selectedRows[] = $this->buildSousCircuitBillLine($sc, [], $tarifsByCode, $dossier);
            }
        } else {
            $stored = data_get($dossier->workflow_context, 'selected_sous_circuits', []);
            if (is_array($stored) && $stored !== []) {
                foreach ($stored as $row) {
                    if (! is_array($row) || empty($row['id'])) {
                        continue;
                    }
                    $sc = $sousCircuitsMap->get($row['id']);
                    $selectedRows[] = $this->buildSousCircuitBillLine($sc, $row, $tarifsByCode, $dossier);
                }
            }
        }

        // Les frais de base ne s'appliquent que sans sous-circuit sélectionné
        // ou lorsque le sous-circuit RENOUVELLEMENT concerne au moins une catégorie de 10 ans.
        $includeBaseMontant = $selectedRows === [] || $this->hasRenouvellementTenYearCategory($selectedRows, $dossier);
        $baseMontant = $includeBaseMontant ? $dossier->resolveBaseMontant() : 0.0;

        $sousCircuitsMontant = array_reduce(
            $selectedRows,
            fn (float $carry, array $item) => $carry + (float) ($item['montant'] ?? 0),
            0.0
        );

        return [
            'base_montant' => $baseMontant,
            'sous_circuits' => $selectedRows,
            'sous_circuits_montant' => $sousCircuitsMontant,
            'total_montant' => $baseMontant + $sousCircuitsMontant,
            'tarifs_by_code' => $tarifsByCode,
        ];
    }

    /**
     * Valide l'étape 1 : intègre 0, 1 ou plusieurs sous-circuits sélectionnés dans le workflow du dossier
     * sans modifier la structure en base, calcule la facture cumulée et avance à l'étape suivante.
     *
     * @param  list<string>  $sousCircuitIds
     * @return array<string, mixed>
     */
    public function integrerSousCircuits(
        Dossier $dossier,
        array $sousCircuitIds,
        Utilisateur $actor,
        ?string $commentaire = null
    ): array {
        $uniqueIds = array_values(array_unique(array_filter(array_map('strval', $sousCircuitIds))));

        return DB::transaction(function () use ($dossier, $uniqueIds, $actor, $commentaire) {
            /** @var Dossier $locked */
            $locked = Dossier::lockForUpdate()->findOrFail($dossier->id);
            $principal = $this->resolveCircuitForDossier($locked, true);

            if (! $principal) {
                throw new WorkflowValidationException('Aucun circuit principal actif n’est associé à ce dossier.', [
                    'circuit' => ['Aucun circuit configuré pour ce type de demande.'],
                ]);
            }

            $currentEtape = $this->resolveCurrentEtape($locked, $principal);
            if (! $currentEtape) {
                throw new WorkflowValidationException("Impossible de déterminer l'étape courante du dossier.");
            }

            $principalEtapes = $principal->etapes()->with('statut')->get()->values();
            $firstPrincipal = $principalEtapes->first();
            $currentViewKey = $this->resolveViewKey($currentEtape, $principal, $firstPrincipal && $currentEtape->id === $firstPrincipal->id);

            if ($currentViewKey !== 'SELECTION_SOUS_CIRCUITS' && ! $actor->canBypassWorkflow()) {
                throw new WorkflowValidationException(
                    "L'intégration des sous-circuits doit s'effectuer à l'étape de sélection initiale (étape actuelle : « {$currentEtape->libelle} »).",
                    ['etape' => ['Cette étape ne correspond pas à la sélection des sous-circuits.']]
                );
            }

            if (! $this->userCanExecuteEtape($actor, $currentEtape, $principal)) {
                throw new WorkflowAuthorizationException(
                    "Votre rôle ({$actor->role}) n'est pas habilité à valider l'étape « {$currentEtape->libelle} »."
                );
            }

            $selectedCircuits = collect();
            if (! empty($uniqueIds)) {
                $found = Circuit::with(['etapes.statut'])
                    ->whereIn('id', $uniqueIds)
                    ->where('type_circuit', Circuit::TYPE_SOUS_CIRCUIT)
                    ->where('actif', true)
                    ->get()
                    ->keyBy('id');

                foreach ($uniqueIds as $scId) {
                    /** @var Circuit|null $sc */
                    $sc = $found->get($scId);
                    if (! $sc) {
                        throw new WorkflowValidationException("Sous-circuit introuvable ou inactif ({$scId}).", [
                            'sous_circuit_ids' => ["Le sous-circuit {$scId} est invalide ou inactif."],
                        ]);
                    }
                    if ($sc->parent_circuit_id && $sc->parent_circuit_id !== $principal->id) {
                        throw new WorkflowValidationException(
                            "Le sous-circuit « {$sc->libelle} » n'est pas rattaché au circuit principal « {$principal->libelle} ».",
                            ['sous_circuit_ids' => ["Sous-circuit incompatible : {$sc->libelle}."]]
                        );
                    }
                    if ($sc->etapes->isEmpty()) {
                        throw new WorkflowValidationException(
                            "Le sous-circuit « {$sc->libelle} » ne contient aucune étape configurée.",
                            ['sous_circuit_ids' => ["Aucune étape dans le sous-circuit « {$sc->libelle} »."]]
                        );
                    }
                    $selectedCircuits->push($sc);
                }
            }

            $context = is_array($locked->workflow_context) ? $locked->workflow_context : [];
            $context['sous_circuits_selection_validee'] = true;
            $context['selected_sous_circuits'] = $selectedCircuits->map(fn (Circuit $sc) => [
                'id' => $sc->id,
                'code' => $sc->code,
                'libelle' => $sc->libelle,
                'sous_circuit_scope' => $sc->sous_circuit_scope,
            ])->values()->all();
            unset($context['facture']);
            $completedIds = is_array($context['completed_etape_ids'] ?? null) ? $context['completed_etape_ids'] : [];
            if (! in_array($currentEtape->id, $completedIds, true)) {
                $completedIds[] = $currentEtape->id;
            }
            $context['completed_etape_ids'] = $completedIds;
            $locked->workflow_context = $context;

            $timeline = $this->buildEffectiveTimeline($locked, $principal);
            $selectionIdx = $timeline->search(fn (array $item) => $item['etape']->id === $currentEtape->id);
            $nextItem = ($selectionIdx !== false && $selectionIdx + 1 < $timeline->count())
                ? $timeline->get($selectionIdx + 1)
                : null;
            $targetEtape = $nextItem ? $nextItem['etape'] : $currentEtape;
            $targetCircuit = $nextItem ? $nextItem['circuit'] : $principal;

            $statutDepart = $locked->statut;
            $newStatut = $targetEtape->id !== $currentEtape->id
                ? $this->resolveEntryStatutForEtape($targetEtape, $statutDepart)
                : $statutDepart;

            $locked->circuit_id = $principal->id;
            $locked->etape_courante_id = $targetEtape->id;
            $locked->statut = $newStatut;
            $locked->workflow_context = $this->updateContextForStepEntry(
                $locked->workflow_context ?? [],
                $currentEtape,
                $targetEtape,
                $targetCircuit
            );
            $locked->save();

            if ($newStatut === Dossier::STATUT_EN_ATTENTE_PAIEMENT) {
                $facture = $this->calculerFacture($locked);
                app(PaiementHistoriqueService::class)->initialiserPaiementEnAttente(
                    $locked,
                    (float) ($facture['total_montant'] ?? 0)
                );
            }

            $labels = $selectedCircuits->pluck('libelle')->all();
            $defaultComment = empty($labels)
                ? 'Aucun sous-circuit sélectionné (poursuite du circuit principal).'
                : 'Sous-circuits intégrés : ' . implode(', ', $labels) . '.';

            $journal = JournalTransition::create([
                'transition_id' => null,
                'circuit_id' => $principal->id,
                'circuit_libelle' => $principal->libelle,
                'model_type' => Dossier::class,
                'model_id' => $locked->id,
                'transition_code' => 'INTEGRATION_SOUS_CIRCUITS',
                'transition_libelle' => empty($labels) ? 'Sélection : aucun sous-circuit' : 'Intégration sous-circuits (' . count($labels) . ')',
                'date_heure' => now(),
                'auteur' => $actor->workflowDisplayName(),
                'utilisateur_id' => $actor->id,
                'commentaire' => $commentaire ?: $defaultComment,
                'resultat' => ResultatTransition::SUCCESS,
                'action_type' => 'INTEGRATION_SOUS_CIRCUITS',
                'statut_depart' => $statutDepart,
                'etape_source_id' => $currentEtape->id,
                'statut_cible' => $newStatut,
                'etape_cible_id' => $targetEtape->id,
            ]);

            $this->flushWorkflowCaches();

            return [
                'dossier' => $locked->fresh(),
                'journal' => $journal,
                'workflow_state' => $this->getWorkflowState($locked->fresh(), $actor),
            ];
        });
    }

    /**
     * Exécute le sous-circuit MISE_A_JOUR : vérifie la pièce justificative obligatoire,
     * met à jour uniquement les champs d'identité modifiables, trace avant/après et avance.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function executerMiseAJour(Dossier $dossier, array $payload, Utilisateur $actor): array
    {
        return DB::transaction(function () use ($dossier, $payload, $actor) {
            /** @var Dossier $locked */
            $locked = Dossier::with(['candidat.personne', 'documents'])->lockForUpdate()->findOrFail($dossier->id);
            $principal = $this->resolveCircuitForDossier($locked, true);
            $timeline = $this->buildEffectiveTimeline($locked, $principal);
            $currentEtape = $principal ? $this->resolveCurrentEtape($locked, $principal) : null;
            $currentItem = $currentEtape
                ? $timeline->first(fn (array $item) => $item['etape']->id === $currentEtape->id)
                : null;
            $currentCircuit = $currentItem['circuit'] ?? $principal;

            if (! $currentEtape || ! $currentCircuit) {
                throw new WorkflowValidationException("Impossible de déterminer l'étape courante du dossier.");
            }

            if (($currentItem['view_key'] ?? '') !== 'MISE_A_JOUR' && ! $actor->canBypassWorkflow()) {
                throw new WorkflowValidationException(
                    "Cette action n'est autorisée qu'à l'étape de mise à jour d'identité (étape actuelle : « {$currentEtape->libelle} »).",
                    ['scope' => ['Le dossier n’est pas sur une étape MISE_A_JOUR.']]
                );
            }

            if (! $this->userCanExecuteEtape($actor, $currentEtape, $currentCircuit)) {
                throw new WorkflowAuthorizationException(
                    "Votre rôle ({$actor->role}) n'est pas habilité à traiter l'étape « {$currentEtape->libelle} »."
                );
            }

            $commentaire = trim((string) ($payload['commentaire'] ?? ''));
            if ($commentaire === '') {
                throw new WorkflowValidationException(
                    'Un motif / commentaire est obligatoire pour toute mise à jour d’identité.',
                    ['commentaire' => ['Veuillez saisir un motif / commentaire avant de valider la mise à jour.']]
                );
            }

            $pieceId = $payload['piece_justificative_document_id'] ?? null;
            $pieceDoc = null;
            if ($pieceId) {
                $pieceDoc = $locked->documents->firstWhere('id', $pieceId);
                if (! $pieceDoc) {
                    throw new WorkflowValidationException(
                        'La pièce justificative fournie n’appartient pas à ce dossier.',
                        ['piece_justificative_document_id' => ['Document justificatif introuvable sur ce dossier.']]
                    );
                }
            }

            $candidat = $locked->candidat;
            $personne = $candidat?->personne;
            if (! $candidat || ! $personne) {
                throw new WorkflowValidationException('Candidat ou profil personne introuvable sur ce dossier.');
            }

            $changes = [];
            $personneFields = ['nom', 'prenom'];
            foreach ($personneFields as $field) {
                if (array_key_exists($field, $payload) && $payload[$field] !== null && trim((string) $payload[$field]) !== '') {
                    $before = $personne->getAttribute($field);
                    $after = trim((string) $payload[$field]);
                    if ((string) $before !== $after) {
                        $changes[$field] = ['avant' => $before, 'apres' => $after];
                        $personne->setAttribute($field, $after);
                    }
                }
            }

            $candidatStringFields = ['lieu_naissance', 'nationalite'];
            foreach ($candidatStringFields as $field) {
                if (array_key_exists($field, $payload) && $payload[$field] !== null && trim((string) $payload[$field]) !== '') {
                    $before = $candidat->getAttribute($field);
                    $after = trim((string) $payload[$field]);
                    if ((string) $before !== $after) {
                        $changes[$field] = ['avant' => $before, 'apres' => $after];
                        $candidat->setAttribute($field, $after);
                    }
                }
            }

            if (array_key_exists('date_naissance', $payload) && $payload['date_naissance'] !== null && $payload['date_naissance'] !== '') {
                $rawBefore = $candidat->date_naissance;
                $before = $rawBefore instanceof Carbon
                    ? $rawBefore->format('Y-m-d')
                    : ($rawBefore ? Carbon::parse((string) $rawBefore)->format('Y-m-d') : null);
                $after = Carbon::parse((string) $payload['date_naissance'])->format('Y-m-d');
                if ($before !== $after) {
                    $changes['date_naissance'] = ['avant' => $before, 'apres' => $after];
                    $candidat->date_naissance = $after;
                }
            }

            if ($changes === []) {
                throw new WorkflowValidationException(
                    'Aucune modification d’identité détectée.',
                    ['changes' => ['Modifiez au moins un champ d’identité ou vérifiez les valeurs saisies.']]
                );
            }

            $personne->save();
            $candidat->save();

            $context = is_array($locked->workflow_context) ? $locked->workflow_context : [];
            $audits = is_array($context['mise_a_jour_audits'] ?? null) ? $context['mise_a_jour_audits'] : [];
            $audits[] = [
                'date_heure' => now()->toIso8601String(),
                'utilisateur_id' => $actor->id,
                'auteur' => $actor->workflowDisplayName(),
                'commentaire' => $commentaire,
                'piece_justificative_document_id' => $pieceDoc?->id,
                'piece_nom' => $pieceDoc ? ($pieceDoc->nom_fichier ?? $pieceDoc->chemin_fichier ?? $pieceDoc->id) : null,
                'changes' => $changes,
            ];
            $context['mise_a_jour_audits'] = $audits;
            $locked->workflow_context = $context;

            $advance = (bool) ($payload['advance'] ?? true);
            $statutDepart = $locked->statut;
            $targetEtape = $currentEtape;
            $targetCircuit = $currentCircuit;
            $newStatut = $statutDepart;

            if ($advance) {
                $idx = $timeline->search(fn (array $item) => $item['etape']->id === $currentEtape->id);
                $nextItem = ($idx !== false && $idx + 1 < $timeline->count()) ? $timeline->get($idx + 1) : null;
                if ($nextItem) {
                    $targetEtape = $nextItem['etape'];
                    $targetCircuit = $nextItem['circuit'];
                    $newStatut = $this->resolveEntryStatutForEtape($targetEtape, $statutDepart);
                }
            }

            $locked->etape_courante_id = $targetEtape->id;
            $locked->statut = $newStatut;
            $locked->workflow_context = $this->updateContextForStepEntry(
                $locked->workflow_context ?? [],
                $currentEtape,
                $targetEtape,
                $targetCircuit
            );
            $locked->save();

            $summaryParts = [];
            foreach ($changes as $field => $diff) {
                $summaryParts[] = "{$field}: « {$diff['avant']} » → « {$diff['apres']} »";
            }
            $auditComment = 'Mise à jour identité (' . implode('; ', $summaryParts) . ') | Motif : ' . $commentaire;
            if ($pieceDoc) {
                $auditComment .= ' | Pièce : ' . ($pieceDoc->nom_fichier ?? $pieceDoc->id);
            }

            $journal = JournalTransition::create([
                'transition_id' => null,
                'circuit_id' => $currentCircuit->id,
                'circuit_libelle' => $currentCircuit->libelle,
                'model_type' => Dossier::class,
                'model_id' => $locked->id,
                'transition_code' => 'MISE_A_JOUR_IDENTITE',
                'transition_libelle' => 'Mise à jour identité (traçée)',
                'date_heure' => now(),
                'auteur' => $actor->workflowDisplayName(),
                'utilisateur_id' => $actor->id,
                'commentaire' => $auditComment,
                'resultat' => ResultatTransition::SUCCESS,
                'action_type' => 'MISE_A_JOUR_IDENTITE',
                'statut_depart' => $statutDepart,
                'etape_source_id' => $currentEtape->id,
                'statut_cible' => $newStatut,
                'etape_cible_id' => $targetEtape->id,
            ]);

            $this->flushWorkflowCaches();

            return [
                'dossier' => $locked->fresh(),
                'journal' => $journal,
                'changes' => $changes,
                'workflow_state' => $this->getWorkflowState($locked->fresh(), $actor),
            ];
        });
    }

    /**
     * Exécute le sous-circuit RENOUVELLEMENT :
     * - Vérifie que l'usager possède effectivement les catégories concernées.
     * - Calcule automatiquement la nouvelle date de validité sans saisie manuelle :
     *   - Âge < 60 (0-59 ans) : +5 ans pour C / D, +10 ans pour les autres catégories.
     *   - Âge >= 60 : +1 an pour C / D, +10 ans pour les autres catégories.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function executerRenouvellement(Dossier $dossier, array $payload, Utilisateur $actor): array
    {
        return DB::transaction(function () use ($dossier, $payload, $actor) {
            /** @var Dossier $locked */
            $locked = Dossier::with(['candidat.personne', 'referentiel', 'formation.typePermis'])
                ->lockForUpdate()
                ->findOrFail($dossier->id);
            $principal = $this->resolveCircuitForDossier($locked, true);
            $timeline = $this->buildEffectiveTimeline($locked, $principal);
            $currentEtape = $principal ? $this->resolveCurrentEtape($locked, $principal) : null;
            $currentItem = $currentEtape
                ? $timeline->first(fn (array $item) => $item['etape']->id === $currentEtape->id)
                : null;
            $currentCircuit = $currentItem['circuit'] ?? $principal;

            if (! $currentEtape || ! $currentCircuit) {
                throw new WorkflowValidationException("Impossible de déterminer l'étape courante du dossier.");
            }

            if (($currentItem['view_key'] ?? '') !== 'RENOUVELLEMENT' && ! $actor->canBypassWorkflow()) {
                throw new WorkflowValidationException(
                    "Cette action n'est autorisée qu'à l'étape de renouvellement (étape actuelle : « {$currentEtape->libelle} »).",
                    ['scope' => ['Le dossier n’est pas sur une étape RENOUVELLEMENT.']]
                );
            }

            if (! $this->userCanExecuteEtape($actor, $currentEtape, $currentCircuit)) {
                throw new WorkflowAuthorizationException(
                    "Votre rôle ({$actor->role}) n'est pas habilité à traiter l'étape « {$currentEtape->libelle} »."
                );
            }

            $candidat = $locked->candidat;
            if (! $candidat || ! $candidat->date_naissance) {
                throw new WorkflowValidationException(
                    "La date de naissance du candidat est requise pour calculer la durée de renouvellement.",
                    ['date_naissance' => ['Date de naissance manquante sur le candidat.']]
                );
            }

            $renewalDate = ! empty($payload['date_renouvellement'])
                ? Carbon::parse((string) $payload['date_renouvellement'])->startOfDay()
                : Carbon::today();
            $birthDate = Carbon::parse((string) $candidat->date_naissance)->startOfDay();
            $age = (int) $birthDate->diffInYears($renewalDate);

            // Extraction des catégories détenues : C / D + catégories de 10 ans expirées uniquement
            [$rawDataCat, $heldMap] = $this->extractHeldCategoriesMap($locked);

            if ($heldMap === []) {
                throw new WorkflowValidationException(
                    "Aucune catégorie de permis détenue n'est enregistrée sur ce dossier.",
                    ['categories' => ['L’usager ne possède aucune catégorie vérifiable sur ce dossier.']]
                );
            }

            $eligibleMap = $this->extractEligibleRenewalCategoriesMap($rawDataCat, $heldMap, $renewalDate);

            if ($eligibleMap === []) {
                throw new WorkflowValidationException(
                    "Aucune catégorie éligible au renouvellement (catégories C / D ou catégories de 10 ans expirées) n'est présente sur ce dossier.",
                    ['categories' => ['Aucune catégorie C/D ou catégorie de 10 ans expirée à renouveler.']]
                );
            }

            $requestedCats = is_array($payload['categories'] ?? null) && $payload['categories'] !== []
                ? array_values(array_unique(array_map(fn ($c) => strtoupper(trim((string) $c)), $payload['categories'])))
                : array_keys($eligibleMap);

            $missingCats = array_values(array_filter($requestedCats, fn (string $c) => ! array_key_exists($c, $heldMap)));
            if (! empty($missingCats)) {
                throw new WorkflowValidationException(
                    "L'usager ne possède pas les catégories demandées : " . implode(', ', $missingCats) . '.',
                    ['categories' => ['Catégorie(s) non détenue(s) : ' . implode(', ', $missingCats) . '.']]
                );
            }

            $nonExpiredCats = array_values(array_filter(
                $requestedCats,
                fn (string $c) => ! $this->isCdCategory($c) && ! $this->isCategoryRowExpired($rawDataCat[$heldMap[$c]] ?? [], $renewalDate)
            ));
            if ($nonExpiredCats !== []) {
                throw new WorkflowValidationException(
                    'Les catégories de 10 ans ne peuvent être renouvelées que si elles sont expirées (non expirée(s) : ' . implode(', ', $nonExpiredCats) . ').',
                    ['categories' => ['Catégorie(s) non expirée(s) : ' . implode(', ', $nonExpiredCats) . '.']]
                );
            }

            // C / D : +5 ans (< 60 ans) ou +1 an (>= 60 ans), même expiration ; autres catégories expirées : +10 ans
            $cdYears = $age < 60 ? 5 : 1;
            $renewalStr = $renewalDate->format('Y-m-d');

            $renewals = [];
            $earliestExpiration = null;

            foreach ($requestedCats as $catCode) {
                $isCategoryCD = $this->isCdCategory($catCode);
                $years = $isCategoryCD ? $cdYears : 10;
                $newExpiration = $renewalDate->copy()->addYears($years);
                $expirationStr = $newExpiration->format('Y-m-d');

                $rowIndex = $heldMap[$catCode];
                $rawDataCat[$rowIndex]['date_renouvellement'] = $renewalStr;
                $rawDataCat[$rowIndex]['date_expiration'] = $expirationStr;
                $rawDataCat[$rowIndex]['jusqu_au'] = $expirationStr;
                $rawDataCat[$rowIndex]['duree_ans'] = $years;

                if ($earliestExpiration === null || $newExpiration->lt($earliestExpiration)) {
                    $earliestExpiration = $newExpiration->copy();
                }

                $renewals[] = [
                    'categorie' => $catCode,
                    'is_cd' => $isCategoryCD,
                    'age_a_renouvellement' => $age,
                    'duree_ans' => $years,
                    'date_renouvellement' => $renewalStr,
                    'nouvelle_date_expiration' => $expirationStr,
                ];
            }

            $locked->data_categorie = $rawDataCat;
            $locked->date_de_delivrance_du_permis = $renewalDate->format('Y-m-d');
            if ($earliestExpiration) {
                $locked->date_expiration = $earliestExpiration->format('Y-m-d');
                $locked->expiration_date = $earliestExpiration->format('Y-m-d');
            }
            $locked->expired = false;

            $context = is_array($locked->workflow_context) ? $locked->workflow_context : [];
            $audits = is_array($context['renouvellement_audits'] ?? null) ? $context['renouvellement_audits'] : [];
            $audits[] = [
                'date_heure' => now()->toIso8601String(),
                'utilisateur_id' => $actor->id,
                'auteur' => $actor->workflowDisplayName(),
                'age' => $age,
                'date_renouvellement' => $renewalDate->format('Y-m-d'),
                'categories' => $renewals,
            ];
            $context['renouvellement_audits'] = $audits;
            $locked->workflow_context = $context;

            $advance = (bool) ($payload['advance'] ?? true);
            $statutDepart = $locked->statut;
            $targetEtape = $currentEtape;
            $targetCircuit = $currentCircuit;
            $newStatut = $statutDepart;

            if ($advance) {
                $idx = $timeline->search(fn (array $item) => $item['etape']->id === $currentEtape->id);
                $nextItem = ($idx !== false && $idx + 1 < $timeline->count()) ? $timeline->get($idx + 1) : null;
                if ($nextItem) {
                    $targetEtape = $nextItem['etape'];
                    $targetCircuit = $nextItem['circuit'];
                    $newStatut = $this->resolveEntryStatutForEtape($targetEtape, $statutDepart);
                }
            }

            $locked->etape_courante_id = $targetEtape->id;
            $locked->statut = $newStatut;
            $locked->workflow_context = $this->updateContextForStepEntry(
                $locked->workflow_context ?? [],
                $currentEtape,
                $targetEtape,
                $targetCircuit
            );
            $locked->save();

            $summary = array_map(
                fn (array $r) => "{$r['categorie']} (+{$r['duree_ans']} an(s) → {$r['nouvelle_date_expiration']})",
                $renewals
            );
            $auditComment = "Renouvellement (âge : {$age} ans) : " . implode(', ', $summary);
            if (! empty($payload['commentaire'])) {
                $auditComment .= ' | Note : ' . trim((string) $payload['commentaire']);
            }

            $journal = JournalTransition::create([
                'transition_id' => null,
                'circuit_id' => $currentCircuit->id,
                'circuit_libelle' => $currentCircuit->libelle,
                'model_type' => Dossier::class,
                'model_id' => $locked->id,
                'transition_code' => 'RENOUVELLEMENT_PERMIS',
                'transition_libelle' => 'Renouvellement permis (calcul automatique)',
                'date_heure' => now(),
                'auteur' => $actor->workflowDisplayName(),
                'utilisateur_id' => $actor->id,
                'commentaire' => $auditComment,
                'resultat' => ResultatTransition::SUCCESS,
                'action_type' => 'RENOUVELLEMENT_PERMIS',
                'statut_depart' => $statutDepart,
                'etape_source_id' => $currentEtape->id,
                'statut_cible' => $newStatut,
                'etape_cible_id' => $targetEtape->id,
            ]);

            $this->flushWorkflowCaches();

            return [
                'dossier' => $locked->fresh(),
                'journal' => $journal,
                'renewals' => $renewals,
                'workflow_state' => $this->getWorkflowState($locked->fresh(), $actor),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function updateContextForStepEntry(
        array $context,
        ?Etape $sourceEtape,
        Etape $targetEtape,
        Circuit $targetCircuit
    ): array {
        $completed = is_array($context['completed_etape_ids'] ?? null) ? $context['completed_etape_ids'] : [];
        if ($sourceEtape && $sourceEtape->id !== $targetEtape->id && ! in_array($sourceEtape->id, $completed, true)) {
            $completed[] = $sourceEtape->id;
        }
        $context['completed_etape_ids'] = $completed;

        if ($targetCircuit->type_circuit === Circuit::TYPE_SOUS_CIRCUIT) {
            $context['active_sub_circuit_id'] = $targetCircuit->id;
            $context['active_scope'] = strtoupper(trim((string) ($targetCircuit->sous_circuit_scope ?? '')));
        } else {
            $context['active_sub_circuit_id'] = null;
            $context['active_scope'] = null;
        }

        return $context;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadSousCircuitTariffs(): array
    {
        return $this->rememberTaggedCache(['referentiels'], 'workflow:tarifs_sous_circuits', 3600, function () {
            $refs = Referentiel::query()
                ->whereRaw('LOWER(type_ref) = ?', ['tarif_sous_circuit'])
                ->get();

            $map = [];
            foreach ($refs as $ref) {
                $codeKey = strtoupper(trim((string) ($ref->code ?? '')));
                if ($codeKey === '') {
                    continue;
                }
                $isActive = is_bool($ref->statut)
                    ? $ref->statut
                    : ! in_array(strtoupper(trim((string) ($ref->statut ?? '1'))), ['0', 'FALSE', 'INACTIF'], true);
                if (! isset($map[$codeKey]) || $isActive) {
                    $map[$codeKey] = [
                        'referentiel_id' => $ref->id,
                        'referentiel_code' => $ref->code,
                        'libelle' => $ref->libelle,
                        'montant' => (float) ($ref->montant ?? 0),
                    ];
                }
            }

            return $map;
        });
    }

    private function loadCircuitFull(string $circuitId): ?Circuit
    {
        return $this->rememberTaggedCache(
            ['circuits'],
            "workflow:circuit_full:{$circuitId}",
            3600,
            fn () => Circuit::with(['etapes.statut', 'transitions.source', 'transitions.cible'])->find($circuitId)
        );
    }

    private function loadSousCircuitsMap(): Collection
    {
        return $this->rememberTaggedCache(
            ['circuits'],
            'workflow:all_sous_circuits',
            3600,
            fn () => Circuit::with(['etapes.statut', 'transitions'])
                ->where('type_circuit', Circuit::TYPE_SOUS_CIRCUIT)
                ->orderBy('libelle')
                ->get()
                ->keyBy('id')
        );
    }

    /**
     * @param  list<string>  $tags
     */
    private function rememberTaggedCache(array $tags, string $key, int $ttl, callable $resolver): mixed
    {
        try {
            return Cache::tags($tags)->remember($key, $ttl, $resolver);
        } catch (\Throwable) {
            return $resolver();
        }
    }

    private function isCdCategory(string $catCode): bool
    {
        $upper = strtoupper(trim($catCode));

        return str_starts_with($upper, 'C') || str_starts_with($upper, 'D');
    }

    /**
     * @param  list<array<string, mixed>>  $selectedRows
     */
    private function hasRenouvellementTenYearCategory(array $selectedRows, Dossier $dossier): bool
    {
        foreach ($selectedRows as $row) {
            $scope = strtoupper(trim((string) ($row['sous_circuit_scope'] ?? '')));
            if ($scope !== 'RENOUVELLEMENT') {
                continue;
            }
            $cats = ! empty($row['categories_tarifs']) && is_array($row['categories_tarifs'])
                ? array_column($row['categories_tarifs'], 'categorie')
                : $this->resolveRenouvellementCategoriesForBilling($dossier);

            foreach ($cats as $catCode) {
                if (! $this->isCdCategory((string) $catCode)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isCategoryRowExpired(array $row, ?Carbon $referenceDate = null): bool
    {
        $rawExp = $row['jusqu_au'] ?? $row['date_expiration'] ?? $row['date_validite'] ?? null;
        if (empty($rawExp)) {
            return false;
        }

        try {
            $ref = ($referenceDate ?? Carbon::today())->copy()->startOfDay();

            return Carbon::parse((string) $rawExp)->startOfDay()->lt($ref);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{0: array<int, mixed>, 1: array<string, int>}
     */
    private function extractHeldCategoriesMap(Dossier $dossier): array
    {
        $rawDataCat = is_array($dossier->data_categorie) ? $dossier->data_categorie : [];
        $heldMap = [];
        foreach ($rawDataCat as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }
            $catCode = strtoupper(trim((string) ($row['classe'] ?? $row['categorie'] ?? $row['code'] ?? '')));
            if ($catCode !== '' && ! array_key_exists($catCode, $heldMap)) {
                $heldMap[$catCode] = $idx;
            }
        }

        if ($heldMap === []) {
            $dossier->loadMissing(['referentiel', 'formation.typePermis']);
            $fallbackCode = strtoupper(trim((string) ($dossier->referentiel?->code ?? $dossier->formation?->typePermis?->code ?? '')));
            if ($fallbackCode !== '') {
                $fallbackExp = $dossier->date_expiration ?? $dossier->expiration_date;
                $rawDataCat[] = [
                    'classe' => $fallbackCode,
                    'jusqu_au' => $fallbackExp ? Carbon::parse((string) $fallbackExp)->format('Y-m-d') : null,
                ];
                $heldMap[$fallbackCode] = count($rawDataCat) - 1;
            }
        }

        return [$rawDataCat, $heldMap];
    }

    /**
     * Retourne les catégories éligibles au renouvellement : C / D + catégories de 10 ans expirées uniquement.
     *
     * @param  array<int, mixed>  $rawDataCat
     * @param  array<string, int>  $heldMap
     * @return array<string, int>
     */
    private function extractEligibleRenewalCategoriesMap(
        array $rawDataCat,
        array $heldMap,
        ?Carbon $referenceDate = null
    ): array {
        return array_filter(
            $heldMap,
            fn (int $idx, string $catCode) => $this->isCdCategory($catCode)
                || $this->isCategoryRowExpired(is_array($rawDataCat[$idx] ?? null) ? $rawDataCat[$idx] : [], $referenceDate),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Résout les catégories à facturer pour le sous-circuit RENOUVELLEMENT :
     * catégories déjà renouvelées en priorité, sinon catégories éligibles (C/D + 10 ans expirées).
     *
     * @return list<string>
     */
    private function resolveRenouvellementCategoriesForBilling(Dossier $dossier): array
    {
        $audits = data_get($dossier->workflow_context, 'renouvellement_audits', []);
        if (is_array($audits) && $audits !== []) {
            $lastAudit = end($audits);
            $auditedCats = is_array($lastAudit['categories'] ?? null) ? $lastAudit['categories'] : [];
            $codes = [];
            foreach ($auditedCats as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($row['categorie'] ?? '')));
                if ($code !== '' && ! in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
            if ($codes !== []) {
                return $codes;
            }
        }

        [$rawDataCat, $heldMap] = $this->extractHeldCategoriesMap($dossier);

        return array_keys($this->extractEligibleRenewalCategoriesMap($rawDataCat, $heldMap));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array<string, mixed>>  $tarifsByCode
     * @return array<string, mixed>
     */
    private function buildSousCircuitBillLine(?Circuit $sc, array $row, array $tarifsByCode, Dossier $dossier): array
    {
        $id = $sc ? $sc->id : (string) ($row['id'] ?? '');
        $code = $sc?->code ?? ($row['code'] ?? null);
        $baseLibelle = $sc?->libelle ?? ($row['libelle'] ?? 'Sous-circuit');
        $scope = strtoupper(trim((string) ($sc?->sous_circuit_scope ?? ($row['sous_circuit_scope'] ?? ''))));

        if ($sc && $scope === 'RENOUVELLEMENT') {
            $cats = $this->resolveRenouvellementCategoriesForBilling($dossier);
            if ($cats !== []) {
                $sum = 0.0;
                $refIds = [];
                $refCodes = [];
                $details = [];

                foreach ($cats as $catCode) {
                    // Seules les catégories C et D s'ajoutent en tarif sous-circuit ;
                    // les catégories de 10 ans expirées sont couvertes par les frais de base.
                    if ($this->isCdCategory($catCode)) {
                        $tarifCat = $this->matchTariffForSousCircuitCategory($sc, $catCode, $tarifsByCode);
                        $montantCat = (float) ($tarifCat['montant'] ?? 0);
                        $sum += $montantCat;
                        if (! empty($tarifCat['referentiel_id'])) {
                            $refIds[] = $tarifCat['referentiel_id'];
                        }
                        if (! empty($tarifCat['referentiel_code'])) {
                            $refCodes[] = $tarifCat['referentiel_code'];
                        }
                        $details[] = [
                            'categorie' => $catCode,
                            'montant' => $montantCat,
                            'referentiel_id' => $tarifCat['referentiel_id'] ?? null,
                            'referentiel_code' => $tarifCat['referentiel_code'] ?? null,
                        ];
                    } else {
                        $details[] = [
                            'categorie' => $catCode,
                            'montant' => 0.0,
                            'referentiel_id' => null,
                            'referentiel_code' => null,
                        ];
                    }
                }

                return [
                    'id' => $id,
                    'code' => $code,
                    'libelle' => $baseLibelle . ' (' . implode(', ', $cats) . ')',
                    'sous_circuit_scope' => $sc->sous_circuit_scope,
                    'montant' => $sum,
                    'referentiel_id' => $refIds[0] ?? null,
                    'referentiel_code' => $refCodes !== [] ? implode(', ', array_unique($refCodes)) : null,
                    'categories_tarifs' => $details,
                ];
            }
        }

        $tarif = $sc ? $this->matchTariffForSousCircuit($sc, $tarifsByCode) : [
            'montant' => (float) ($row['montant'] ?? 0),
            'referentiel_id' => $row['referentiel_id'] ?? null,
            'referentiel_code' => $row['referentiel_code'] ?? null,
        ];

        return [
            'id' => $id,
            'code' => $code,
            'libelle' => $baseLibelle,
            'sous_circuit_scope' => $sc?->sous_circuit_scope ?? ($row['sous_circuit_scope'] ?? null),
            'montant' => $sc ? (float) ($tarif['montant'] ?: ($row['montant'] ?? 0)) : (float) ($row['montant'] ?? 0),
            'referentiel_id' => $tarif['referentiel_id'],
            'referentiel_code' => $tarif['referentiel_code'],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $tarifsByCode
     * @return array{montant: float, referentiel_id: ?string, referentiel_code: ?string}
     */
    private function matchTariffForSousCircuitCategory(Circuit $sc, string $catCode, array $tarifsByCode): array
    {
        $catUpper = strtoupper(trim($catCode));
        $scCode = strtoupper(trim((string) ($sc->code ?? '')));
        $scope = strtoupper(trim((string) ($sc->sous_circuit_scope ?? '')));

        $candidates = array_filter([
            $scCode !== '' ? "{$scCode}_{$catUpper}" : '',
            $scope !== '' ? "{$scope}_{$catUpper}" : '',
        ]);

        foreach ($candidates as $key) {
            if (isset($tarifsByCode[$key])) {
                return [
                    'montant' => (float) ($tarifsByCode[$key]['montant'] ?? 0),
                    'referentiel_id' => $tarifsByCode[$key]['referentiel_id'] ?? null,
                    'referentiel_code' => $tarifCode = $tarifsByCode[$key]['referentiel_code'] ?? null,
                ];
            }
        }

        return $this->matchTariffForSousCircuit($sc, $tarifsByCode);
    }

    /**
     * @param  array<string, array<string, mixed>>  $tarifsByCode
     * @return array{montant: float, referentiel_id: ?string, referentiel_code: ?string}
     */
    private function matchTariffForSousCircuit(Circuit $sc, array $tarifsByCode): array
    {
        $candidates = array_filter([
            strtoupper(trim((string) ($sc->code ?? ''))),
            strtoupper(trim((string) ($sc->sous_circuit_scope ?? ''))),
        ]);

        foreach ($candidates as $key) {
            if (isset($tarifsByCode[$key])) {
                return [
                    'montant' => (float) ($tarifsByCode[$key]['montant'] ?? 0),
                    'referentiel_id' => $tarifsByCode[$key]['referentiel_id'] ?? null,
                    'referentiel_code' => $tarifsByCode[$key]['referentiel_code'] ?? null,
                ];
            }
        }

        return [
            'montant' => 0.0,
            'referentiel_id' => null,
            'referentiel_code' => null,
        ];
    }

    private function resolveEntryStatutForEtape(Etape $targetEtape, ?string $fallback = null): string
    {
        if ($this->isEtapePaiement($targetEtape)) {
            return 'EN_ATTENTE_PAIEMENT';
        }

        return $targetEtape->statut_libelle
            ?: $targetEtape->statut?->libelle
            ?: ($fallback ?: $targetEtape->libelle);
    }

    private function isEtapePaiement(Etape $etape): bool
    {
        $explicitType = strtoupper(trim((string) ($etape->type_etape ?? '')));
        if ($explicitType !== '') {
            return $explicitType === Etape::TYPE_PAIEMENT;
        }

        $haystack = strtoupper(($etape->libelle ?? '') . ' ' . ($etape->statut_libelle ?? '') . ' ' . ($etape->code ?? ''));

        return str_contains($haystack, 'PAIEMENT');
    }

    private function isEtapeExamen(Etape $etape): bool
    {
        $haystack = strtoupper(($etape->libelle ?? '') . ' ' . ($etape->code ?? ''));

        return str_contains($haystack, 'ENVOI DU DOSSIER POUR EXAMEN')
            || str_contains($haystack, 'ENVOI DE DOSSIER POUR EXAMEN')
            || str_contains($haystack, 'ENVOI_DOSSIER_EXAMEN')
            || str_contains($haystack, 'DOSSIER_EXAMEN');
    }

    private function isSentToCneddtStatut(?string $statut): bool
    {
        if (! $statut) {
            return false;
        }

        $upper = strtoupper(trim($statut));

        return in_array($upper, self::SENT_TO_CNEDDT_STATUTS, true)
            || str_contains($upper, 'DOSSIER ENVOYER');
    }

    private function normalizeLabel(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return strtolower(trim(preg_replace('/\s+/', ' ', $value)));
    }

    private function normalizeRole(?string $role): string
    {
        if ($role === null) {
            return '';
        }

        $clean = preg_replace('/^ROLE_/i', '', trim($role));

        return strtolower(preg_replace('/\s+/', '_', (string) $clean));
    }

    private function flushWorkflowCaches(): void
    {
        try {
            Cache::tags(['dossiers'])->flush();
            Cache::tags(['journal_transitions'])->flush();
        } catch (\Throwable) {
            // Certains drivers de cache (ex. array/file en tests) peuvent différer
        }
    }
}
