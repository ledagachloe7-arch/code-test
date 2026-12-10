<?php

namespace App\Http\Requests\Candidat;

use App\Models\Candidat;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class UpdateCandidatRequest extends FormRequest
{
    private const IDENTITY_PROTECTED_FIELDS = [
        'date_naissance',
        'lieu_naissance',
        'nationalite',
    ];
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $candidatId = $this->route('candidat');

        return [
            'numero_candidat' => ['sometimes', 'string', 'max:50', Rule::unique('candidats', 'numero_candidat')->ignore($candidatId)],
            'date_naissance' => ['sometimes', 'date', 'before:today'],
            'lieu_naissance' => ['sometimes', 'string', 'max:255'],
            'nip' => ['nullable', 'sometimes', 'string', 'max:50', Rule::unique('candidats', 'nip')->ignore($candidatId)],
            'type_piece' => ['sometimes', 'string', 'max:50'],
            'numero_piece' => ['sometimes', 'string', 'max:50', Rule::unique('candidats', 'numero_piece')->ignore($candidatId)],
            'nationalite' => ['sometimes', 'string', 'max:100'],
            'genre' => ['sometimes', 'in:M,F'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $candidatParam = $this->route('candidat');
            $candidat = $candidatParam instanceof Candidat
                ? $candidatParam
                : (is_string($candidatParam) ? Candidat::find($candidatParam) : null);

            if (! $candidat) {
                return;
            }

            $dossiers = $candidat->dossiers()->with('circuit')->get();
            if ($dossiers->isEmpty()) {
                return;
            }

            $inMiseAJourSubCircuit = $dossiers->contains(function ($dossier) {
                $scope = strtoupper((string) (
                    data_get($dossier->workflow_context, 'active_scope')
                    ?? $dossier->circuit?->sous_circuit_scope
                    ?? ''
                ));

                return $scope === 'MISE_A_JOUR';
            });

            if ($inMiseAJourSubCircuit) {
                return;
            }

            foreach (self::IDENTITY_PROTECTED_FIELDS as $field) {
                if (! $this->has($field)) {
                    continue;
                }

                $current = $candidat->getAttribute($field);
                $incoming = $this->input($field);

                if ($field === 'date_naissance') {
                    $normCurrent = $current instanceof Carbon
                        ? $current->format('Y-m-d')
                        : ($current ? date('Y-m-d', strtotime((string) $current)) : null);
                    $normIncoming = ($incoming !== null && $incoming !== '')
                        ? date('Y-m-d', strtotime((string) $incoming))
                        : null;
                    $differs = $normCurrent !== $normIncoming;
                } else {
                    $differs = trim((string) ($current ?? '')) !== trim((string) ($incoming ?? ''));
                }

                if ($differs) {
                    $validator->errors()->add(
                        $field,
                        "La modification du champ d'identité « {$field} » est refusée hors du sous-circuit MISE_A_JOUR."
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'numero_candidat.unique' => 'Ce numéro de candidat existe déjà.',
            'date_naissance.before' => 'La date de naissance doit être antérieure à aujourd\'hui.',
            'nip.unique' => 'Ce NIP existe déjà.',
            'numero_piece.unique' => 'Ce numéro de pièce existe déjà.',
            'genre.in' => 'Le genre doit être M ou F.',
        ];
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

