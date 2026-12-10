<?php

namespace App\Http\Requests\Circuit;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCircuitRequest extends FormRequest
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
        $circuit = $this->route('circuit');
        $circuitId = is_object($circuit) ? $circuit->id : $circuit;
        $nomEntite = $this->input('nom_entite', is_object($circuit) ? $circuit->nom_entite : null);
        $typePermis = $this->has('type_permis')
            ? $this->input('type_permis')
            : (is_object($circuit) ? $circuit->type_permis : null);
        $nationalite = $this->has('nationalite')
            ? $this->input('nationalite')
            : (is_object($circuit) ? $circuit->nationalite : null);
        $typeCircuit = $this->input('type_circuit', is_object($circuit) ? ($circuit->type_circuit ?: 'PRINCIPAL') : 'PRINCIPAL');
        $parentCircuitId = $this->has('parent_circuit_id')
            ? $this->input('parent_circuit_id')
            : (is_object($circuit) ? $circuit->parent_circuit_id : null);

        return [
            'libelle' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('circuits', 'libelle')
                    ->ignore($circuitId)
                    ->where(function ($query) use ($nomEntite, $typePermis, $nationalite, $typeCircuit, $parentCircuitId) {
                        $query->where('nom_entite', $nomEntite)
                            ->where('type_circuit', $typeCircuit);
                        $parentCircuitId !== null && $parentCircuitId !== ''
                            ? $query->where('parent_circuit_id', $parentCircuitId)
                            : $query->whereNull('parent_circuit_id');
                        $typePermis !== null && $typePermis !== ''
                            ? $query->where('type_permis', $typePermis)
                            : $query->whereNull('type_permis');
                        $nationalite !== null && $nationalite !== ''
                            ? $query->where('nationalite', $nationalite)
                            : $query->whereNull('nationalite');
                    }),
            ],
            'actif' => 'sometimes|boolean',
            'parent_circuit_id' => 'nullable|uuid|exists:circuits,id',
            'code' => 'nullable|string|max:100',
            'type_circuit' => 'sometimes|string|in:PRINCIPAL,SOUS_CIRCUIT',
            'sous_circuit_scope' => 'nullable|string|max:100',
            'nom_entite' => 'sometimes|string|max:255',
            'nationalite' => 'nullable|string|max:255',
            'type_permis' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'libelle.unique' => 'Un autre circuit avec ce nom existe déjà pour cette entité, ce type de permis et cette nationalité.',
        ];
    }
}
