<?php

namespace App\Http\Requests\Etape;

use App\Models\Etape;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEtapeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }
    
    public function rules(): array
    {
        return [
            'circuit_id' => ['required', 'uuid', 'exists:circuits,id'],
            'code' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('etapes', 'code')->where(
                    fn ($query) => $query->where('circuit_id', $this->input('circuit_id'))
                ),
            ],
            'libelle' => ['required', 'string', 'max:255'],
            'type_etape' => ['nullable', 'string', Rule::in(Etape::ALLOWED_TYPES)],
            'ordre' => ['nullable', 'integer', 'min:0'],
            'auto_advance' => ['nullable', 'boolean'],
            'est_initiale' => ['nullable', 'boolean'],
            'est_finale' => ['nullable', 'boolean'],
            // Statut lié
            'statut_id' => ['required', 'uuid', 'exists:statuts,id'],
            'pieces'=>['array','nullable'],
            'pieces.*.type_document' => ['required', 'uuid'],
            'pieces.*.libelle' => ['required'],
            'pieces.*.obligatoire' => ['required', 'boolean'],
            'roles'=>['array']
        ];
    }

    public function messages(): array
    {
        return [
            'circuit_id.exists' => 'Le circuit spécifié n’existe pas.',
            'statut_id.exists' => 'Le statut spécifié est invalide.',
        ];
    }
}
