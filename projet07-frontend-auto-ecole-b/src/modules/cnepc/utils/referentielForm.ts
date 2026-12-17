export interface ReferentielTypeOption {
  value: string;
  label: string;
}

export const REFERENTIEL_TYPE_OPTIONS: ReferentielTypeOption[] = [
  { value: 'type_permis', label: 'Types de Permis' },
  { value: 'type_document', label: 'Types de Documents' },
  { value: 'session', label: 'Sessions' },
  { value: 'statut', label: 'Statuts' },
  { value: 'tarif_sous_circuit', label: 'Tarifs sous-circuit' },
  { value: 'province', label: 'Provinces' },
  { value: 'centre', label: 'Centres' },
  { value: 'role', label: 'Rôles' },
];

/**
 * Retourne les options de type de référentiel en incluant la valeur courante si elle est personnalisée.
 */
export function getReferentielTypeOptions(currentTypeRef?: string): ReferentielTypeOption[] {
  if (!currentTypeRef) {
    return REFERENTIEL_TYPE_OPTIONS;
  }
  const exists = REFERENTIEL_TYPE_OPTIONS.some((opt) => opt.value === currentTypeRef);
  return exists
    ? REFERENTIEL_TYPE_OPTIONS
    : [...REFERENTIEL_TYPE_OPTIONS, { value: currentTypeRef, label: currentTypeRef }];
}

/**
 * Normalise la saisie d'un montant (supprime les espaces séparateurs, remplace ',' par '.').
 * Retourne null si la saisie est vide.
 */
export function normalizeMontantInput(raw: string | number | null | undefined): string | null {
  if (raw == null) return null;
  const trimmed = String(raw).trim();
  if (!trimmed) return null;
  const cleaned = trimmed.replace(/[\s\u00A0\u202F]+/g, '').replace(',', '.');
  if (!cleaned) return null;
  return cleaned.startsWith('.') ? `0${cleaned}` : cleaned;
}

/**
 * Vérifie qu'un montant normalisé est un nombre positif à 2 décimales maximum.
 * Retourne un message d'erreur en français ou null si valide.
 */
export function validateMontantInput(normalized: string | null): string | null {
  if (normalized === null) return null;
  if (!/^\d+(\.\d{1,2})?$/.test(normalized)) {
    return 'Le montant doit être un nombre positif avec au maximum 2 décimales (ex: 15000 ou 15000.50).';
  }
  return null;
}

/**
 * Formate un montant pour l'affichage dans les tableaux.
 */
export function formatReferentielMontant(montant?: string | number | null): string {
  if (montant == null || montant === '') return '-';
  const num = Number(montant);
  if (Number.isNaN(num)) return String(montant);
  return `${num.toLocaleString('fr-FR', { maximumFractionDigits: 2 })} FCFA`;
}

/**
 * Extrait un message d'erreur lisible depuis une réponse Laravel (y compris les erreurs 422 par champ).
 */
export function extractReferentielApiError(err: any, fallback: string): string {
  const errors = err?.response?.data?.errors;
  if (errors && typeof errors === 'object') {
    const details = Object.values(errors)
      .flat()
      .filter((msg): msg is string => typeof msg === 'string' && msg.trim().length > 0);
    if (details.length > 0) {
      return details.join(' — ');
    }
  }
  return err?.response?.data?.message || err?.message || fallback;
}
