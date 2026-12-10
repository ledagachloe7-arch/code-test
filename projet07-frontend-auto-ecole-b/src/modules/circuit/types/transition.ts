import { Etape } from "./etape"

export type TransitionType =
  | 'STANDARD'
  | 'RETOUR'
  | 'SEND_CNEDDT'
  | 'BRANCH_SUB_CIRCUIT'
  | 'RETURN_PARENT';

export interface Transition {
    id?: string,
    circuit_id: string,
    code: string,
    libelle: string,
    type?: TransitionType,
    condition?: Record<string, unknown> | null,
    actions?: Record<string, unknown> | null,
    source_etape_id: string,
    cible_etape_id: string
    source?: Etape,
    cible?: Etape
}