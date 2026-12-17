<?php

namespace App\Http\Requests\Referentiel\Concerns;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

trait NormalizesReferentielInput
{
    /**
     * Normalise les saisies UI avant validation (montant avec espaces/virgule,
     * chaînes vides converties en null sur les champs nullable).
     */
    protected function prepareForValidation(): void
    {
        $normalized = [];

        if ($this->exists('montant')) {
            $normalized['montant'] = $this->normalizeMontant($this->input('montant'));
        }

        foreach (['description', 'parent_id', 'type_demande', 'type_permis'] as $nullableField) {
            if ($this->exists($nullableField) && $this->input($nullableField) === '') {
                $normalized[$nullableField] = null;
            }
        }

        foreach (['libelle', 'code', 'type_ref'] as $stringField) {
            if ($this->exists($stringField) && is_string($this->input($stringField))) {
                $normalized[$stringField] = trim($this->input($stringField));
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    private function normalizeMontant(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_array($value)) {
            return $value;
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        // Supprimer les espaces séparateurs de milliers (espace, NBSP, espace fine) et convertir la virgule décimale.
        $cleaned = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $str) ?? $str;
        $cleaned = str_replace(',', '.', $cleaned);

        if (preg_match('/^\.\d+$/', $cleaned) === 1) {
            $cleaned = '0' . $cleaned;
        }

        return $cleaned;
    }

    public function messages(): array
    {
        return [
            'libelle.required' => 'Le libellé est obligatoire.',
            'libelle.string' => 'Le libellé doit être un texte valide.',
            'libelle.max' => 'Le libellé ne doit pas dépasser 255 caractères.',
            'code.required' => 'Le code est obligatoire.',
            'code.string' => 'Le code doit être un texte valide.',
            'code.max' => 'Le code ne doit pas dépasser 50 caractères.',
            'code.unique' => 'Ce code existe déjà.',
            'type_ref.required' => 'Le type de référentiel est obligatoire.',
            'type_ref.string' => 'Le type de référentiel doit être un texte valide.',
            'type_ref.max' => 'Le type de référentiel ne doit pas dépasser 100 caractères.',
            'statut.boolean' => 'Le statut doit être actif ou inactif.',
            'montant.numeric' => 'Le montant doit être une valeur numérique valide.',
            'montant.min' => 'Le montant doit être supérieur ou égal à 0.',
            'montant.regex' => 'Le montant doit être un nombre positif avec au maximum 2 décimales (ex: 15000 ou 15000.50).',
            'parent_id.uuid' => 'Le référentiel parent doit être un identifiant UUID valide.',
            'parent_id.exists' => 'Le référentiel parent sélectionné est introuvable.',
            'parent_id.not_in' => 'Un référentiel ne peut pas être son propre parent.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Les données fournies ne sont pas valides.',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
