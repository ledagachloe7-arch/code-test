<?php

namespace App\Http\Requests\Transitions;

use App\Models\Etape;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreTransitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => 'required|string|max:50|unique:transitions,code',
            'libelle' => 'required|string|max:255',
            'type' => 'nullable|string|in:STANDARD,RETOUR,SEND_CNEDDT,BRANCH_SUB_CIRCUIT,RETURN_PARENT',
            'condition' => 'nullable|array',
            'actions' => 'nullable|array',
            'source_etape_id' => 'required|uuid|exists:etapes,id',
            'cible_etape_id' => 'required|uuid|exists:etapes,id|different:source_etape_id',
            'circuit_id' => 'required|uuid|exists:circuits,id',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->any()) {
                return;
            }
            $circuitId = $this->input('circuit_id');
            $source = Etape::find($this->input('source_etape_id'));
            $cible = Etape::find($this->input('cible_etape_id'));

            if ($source && $source->circuit_id !== $circuitId) {
                $validator->errors()->add('source_etape_id', "L'étape source n'appartient pas au circuit spécifié.");
            }
            if ($cible && $cible->circuit_id !== $circuitId) {
                $validator->errors()->add('cible_etape_id', "L'étape cible n'appartient pas au circuit spécifié.");
            }
        });
    }

    public function messages(): array
{
    return [
        'code.required' => 'Le code de la transition est obligatoire.',
        'code.string' => 'Le code de la transition doit être une chaîne de caractères.',
        'code.max' => 'Le code de la transition ne peut pas dépasser 50 caractères.',
        'code.unique' => 'Ce code de transition existe déjà.',

        'libelle.required' => 'Le libellé de la transition est obligatoire.',
        'libelle.string' => 'Le libellé doit être une chaîne de caractères.',
        'libelle.max' => 'Le libellé ne peut pas dépasser 255 caractères.',

        'source_etape_id.required' => 'L’étape source est obligatoire.',
        'source_etape_id.uuid' => 'L’identifiant de l’étape source doit être un UUID valide.',
        'source_etape_id.exists' => 'L’étape source spécifiée est introuvable dans la base de données.',

        'cible_etape_id.required' => 'L’étape cible est obligatoire.',
        'cible_etape_id.uuid' => 'L’identifiant de l’étape cible doit être un UUID valide.',
        'cible_etape_id.exists' => 'L’étape cible spécifiée est introuvable dans la base de données.',
        'cible_etape_id.different' => 'L’étape cible doit être différente de l’étape source.',

        'circuit_id.required' => 'Le circuit associé à la transition est obligatoire.',
        'circuit_id.uuid' => 'L’identifiant du circuit doit être un UUID valide.',
        'circuit_id.exists' => 'Le circuit spécifié est introuvable dans la base de données.',
    ];
}

}
