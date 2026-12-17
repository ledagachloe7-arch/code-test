<?php

namespace App\Http\Requests\Referentiel;

use App\Http\Requests\Referentiel\Concerns\NormalizesReferentielInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateReferentielRequest extends FormRequest
{
    use NormalizesReferentielInput;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $referentielId = $this->route('referentiel');
        $id = $referentielId instanceof \App\Models\Referentiel ? $referentielId->id : $referentielId;

        $parentIdRules = ['nullable', 'uuid', 'exists:referentiels,id'];
        $codeRules = ['sometimes', 'required', 'string'];
        if ($id !== null) {
            $parentIdRules[] = Rule::notIn([$id]);
            $codeRules[] = Rule::unique('referentiels', 'code')->ignore($id);
        } else {
            $codeRules[] = Rule::unique('referentiels', 'code');
        }

        return [
            // Libellé affiché. Optionnel en mise à jour, max 255 caractères.
            'libelle' => ['sometimes', 'required', 'string', 'max:255'],
            // Code court. Optionnel en mise à jour, unique hors enregistrement courant.
            'code' => $codeRules,
            // Description détaillée. Optionnel.
            'description' => ['nullable', 'string'],
            // Statut actif (true) ou inactif (false). Optionnel.
            'statut' => ['sometimes', 'boolean'],
            // Type de référentiel. Optionnel en mise à jour.
            'type_ref' => ['sometimes', 'required', 'string'],
            // Montant. Optionnel, format décimal 2 décimales max.
            'montant' => [
                'nullable',
                'numeric',
                'min:0',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            // UUID référentiel type de demande. Optionnel.
            'type_demande' => ['nullable'],
            // UUID référentiel type de permis. Optionnel.
            'type_permis' => ['nullable'],
            // UUID du référentiel parent. Optionnel ; ne peut pas être l’id du référentiel lui-même.
            'parent_id' => $parentIdRules,
        ];
    }
}

