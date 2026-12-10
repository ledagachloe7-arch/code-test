<?php

namespace App\Http\Requests\Circuit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCircuitRequest extends FormRequest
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
        $typeCircuit = $this->input('type_circuit', 'PRINCIPAL') ?: 'PRINCIPAL';
        $parentCircuitId = $this->input('parent_circuit_id');

        return [
            'libelle' => [
                'required',
                'string',
                'max:255',
                Rule::unique('circuits', 'libelle')->where(function ($query) use ($typeCircuit, $parentCircuitId) {
                    $query->where('nom_entite', $this->input('nom_entite'))
                        ->where('type_circuit', $typeCircuit);
                    $parentCircuitId !== null && $parentCircuitId !== ''
                        ? $query->where('parent_circuit_id', $parentCircuitId)
                        : $query->whereNull('parent_circuit_id');
                    $this->filled('type_permis')
                        ? $query->where('type_permis', $this->input('type_permis'))
                        : $query->whereNull('type_permis');
                    $this->filled('nationalite')
                        ? $query->where('nationalite', $this->input('nationalite'))
                        : $query->whereNull('nationalite');
                }),
            ],
            'actif' => 'nullable|boolean',
            'parent_circuit_id' => 'nullable|uuid|exists:circuits,id',
            'code' => 'nullable|string|max:100',
            'type_circuit' => 'nullable|string|in:PRINCIPAL,SOUS_CIRCUIT',
            'sous_circuit_scope' => 'nullable|string|max:100',
            'nom_entite' => 'required|string|max:255',
            'nationalite' => 'nullable|string|max:255',
            'type_permis' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'libelle.required' => 'Le nom du circuit est obligatoire.',
            'libelle.unique' => 'Un circuit avec ce nom existe déjà pour cette entité, ce type de permis et cette nationalité.',
            'nom_entite.required' => 'Le nom de l’entité est obligatoire.',
        ];
    }
}
