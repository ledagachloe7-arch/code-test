export interface Circuit { 
    'id': string,
    'code'?: string,
    'libelle': string,
    'actif': boolean,
    'type_circuit'?: 'PRINCIPAL' | 'SOUS_CIRCUIT' | string,
    'sous_circuit_scope'?: string | null,
    'parent_circuit_id'?: string | null,
    'nom_entite': string,
    'description'?: string,
    'type_permis'?: string,
    'etranger'?: string,
    'nationalite'?: string
    // 'entite_cle_nom': string, 
}

export interface CircuitFormData { 
    'nom': string,
    'code'?: string,
    'actif': boolean,
    'type_circuit'?: 'PRINCIPAL' | 'SOUS_CIRCUIT' | string,
    'sous_circuit_scope'?: string | null,
    'parent_circuit_id'?: string | null,
    'nom_entite': string,
    'description'?: string,
    'type_permis'?: string,
    'etranger'?: string,
    'nationalite'?: string
    // 'entite_cle_nom': string, 
}