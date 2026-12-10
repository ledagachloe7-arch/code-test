import { Circuit } from './circuit'
import { Statut } from '../../statut/types/statut';
import { PieceJustificative } from './piece-justificative';

export type TypeEtapeWorkflow =
  | 'STANDARD'
  | 'SELECTION_SOUS_CIRCUITS'
  | 'COMPLETION'
  | 'MISE_A_JOUR'
  | 'RENOUVELLEMENT'
  | 'DUPLICATA'
  | 'PAIEMENT';

export interface Etape {
  id: string
  code: string
  libelle: string
  type_etape?: TypeEtapeWorkflow | string | null
  ordre: number
  auto_advance: boolean
  est_initiale?: boolean
  est_finale?: boolean
  created_at?: string
  updated_at?: string
  circuit_id: string
  statut_id?: string
  roles?: string[]

  // Relations
  circuit?: Circuit
  statut?: Statut
  pieces?: PieceJustificative[],
  statut_libelle?: string
}
