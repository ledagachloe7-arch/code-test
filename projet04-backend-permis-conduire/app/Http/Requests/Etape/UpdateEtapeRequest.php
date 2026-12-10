<?php

namespace App\Http\Requests\Etape;

use App\Models\Etape;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEtapeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $etape = $this->route('etape');
        $etapeId = is_object($etape) ? $etape->id : $etape;
        $circuitId = $this->input('circuit_id', is_object($etape) ? $etape->circuit_id : null);

        return [
            'circuit_id' => ['sometimes', 'uuid', 'exists:circuits,id'],
            'code' => [
                'nullable',
                'sometimes',
                'string',
                'max:100',
                Rule::unique('etapes', 'code')
                    ->ignore($etapeId)
                    ->where(fn ($query) => $circuitId ? $query->where('circuit_id', $circuitId) : $query),
            ],
            'libelle' => ['sometimes', 'string', 'max:255'],
            'type_etape' => ['nullable', 'sometimes', 'string', Rule::in(Etape::ALLOWED_TYPES)],
            'ordre' => ['sometimes', 'integer', 'min:0'],
            'auto_advance' => ['sometimes', 'boolean'],
            'est_initiale' => ['sometimes', 'boolean'],
            'est_finale' => ['sometimes', 'boolean'],

            'statut_id' => ['sometimes', 'uuid', 'exists:statuts,id'],
            'pieces'=>['array','nullable'],
            'pieces.*.type_document' => ['required', 'uuid'],
            'pieces.*.libelle' => ['required'],
            'pieces.*.obligatoire' => ['required', 'boolean'],
            'roles'=>['array']
        ];
    }
}
