<?php

namespace App\Http\Requests\Dossier;

use App\Models\Dossier;
use App\Models\Utilisateur;
use App\Support\DossierDataCategorieInput;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class UpdateDossierRequest extends FormRequest
{
    private const PERMIT_PROTECTED_FIELDS = [
        'numero_permis',
        'numero_origine_permis',
        'lieu_de_dobtention_du_permis',
        'date_de_dobtention_du_permis',
        'date_de_delivrance_du_permis',
        'expiration_date',
        'date_expiration',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @see StoreDossierRequest::prepareForValidation()
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('data_categorie')) {
            return;
        }

        $this->merge([
            'data_categorie' => DossierDataCategorieInput::normalize($this->input('data_categorie')),
        ]);
    }

    public function rules(): array
    {
        return [
            'auto_ecole_id' => ['nullable', 'uuid', 'exists:auto_ecoles,id'],
            'type_demande_id' => ['nullable', 'uuid', 'exists:type_demandes,id'],
            'formation_id' => ['nullable', 'uuid', 'exists:formation_auto_ecoles,id'],
            'statut' => ['sometimes', 'string'],
            'circuit_id' => ['prohibited'],
            'etape_courante_id' => ['prohibited'],
            'workflow_context' => ['prohibited'],
            'date_modification' => ['nullable', 'date'],
            'commentaires' => ['nullable', 'string'],
            'referenciel_id' => ['nullable', 'uuid', 'exists:referentiels,id'],
            'numero_permis' => ['nullable', 'string'],
            'numero_origine_permis' => ['nullable', 'string'],
            'lieu_de_dobtention_du_permis' => ['nullable', 'string'],
            'date_de_dobtention_du_permis' => ['nullable', 'date'],
            'date_de_delivrance_du_permis' => ['nullable', 'date'],
            'expired' => ['nullable', 'boolean'],
            'expiration_date' => ['nullable', 'date'],
            'date_expiration' => ['nullable', 'date'],
            'suspended' => ['nullable', 'boolean'],
            'suspended_date' => ['nullable', 'date'],
            'province_id' => ['nullable', 'uuid', 'exists:referentiels,id'],
            'centre_id' => ['nullable', 'uuid', 'exists:referentiels,id'],
            'data_categorie' => ['nullable', 'array'],
            'code_paiement' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $dossier = $this->resolveTargetDossier();
            $user = auth()->user();
            $canBypass = $user instanceof Utilisateur && $user->canBypassWorkflow();

            // 1. Blocage strict du champ statut sauf rôle explicitement habilité au bypass
            if ($this->has('statut') && !$canBypass) {
                $incomingStatut = trim((string) $this->input('statut'));
                $currentStatut = $dossier ? trim((string) $dossier->statut) : null;
                if ($currentStatut === null || $incomingStatut !== $currentStatut) {
                    $validator->errors()->add(
                        'statut',
                        "La modification directe du statut est interdite. Utilisez les transitions du workflow."
                    );
                }
            }

            // 2. Blocage strict des informations permis/dates hors sous-circuit dédié RENOUVELLEMENT
            if ($dossier) {
                $activeScope = strtoupper((string) (
                    data_get($dossier->workflow_context, 'active_scope')
                    ?? $dossier->circuit?->sous_circuit_scope
                    ?? ''
                ));

                if ($activeScope !== 'RENOUVELLEMENT') {
                    foreach (self::PERMIT_PROTECTED_FIELDS as $field) {
                        if (!$this->has($field)) {
                            continue;
                        }
                        if ($this->fieldValueDiffers($dossier, $field, $this->input($field))) {
                            $validator->errors()->add(
                                $field,
                                "La modification du champ « {$field} » est refusée hors du sous-circuit RENOUVELLEMENT."
                            );
                        }
                    }
                }
            }
        });
    }

    private function resolveTargetDossier(): ?Dossier
    {
        $param = $this->route('dossier') ?? $this->route('id');
        if ($param instanceof Dossier) {
            return $param->loadMissing('circuit');
        }
        if (is_string($param) && $param !== '') {
            return Dossier::with('circuit')->find($param);
        }

        return null;
    }

    private function fieldValueDiffers(Dossier $dossier, string $field, mixed $incoming): bool
    {
        $current = $dossier->getAttribute($field);

        $isDate = in_array($field, [
            'date_de_dobtention_du_permis',
            'date_de_delivrance_du_permis',
            'expiration_date',
            'date_expiration',
        ], true);

        if ($isDate) {
            $normCurrent = $current instanceof Carbon
                ? $current->format('Y-m-d')
                : ($current ? date('Y-m-d', strtotime((string) $current)) : null);
            $normIncoming = ($incoming !== null && $incoming !== '')
                ? date('Y-m-d', strtotime((string) $incoming))
                : null;

            return $normCurrent !== $normIncoming;
        }

        $normCurrent = $current === null ? '' : trim((string) $current);
        $normIncoming = $incoming === null ? '' : trim((string) $incoming);

        return $normCurrent !== $normIncoming;
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Les données fournies ne sont pas valides.',
                'errors' => $validator->errors()
            ], 422)
        );
    }
}
