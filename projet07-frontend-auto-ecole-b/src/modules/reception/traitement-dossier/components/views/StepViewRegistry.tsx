import React from 'react';
import { Box, Divider, Paper, Stack, Typography } from '@mui/material';
import type { DossierWorkflowState, EtapeCircuit } from '../../services/circuit-suivi.api';
import { TraitementEtapeContenu } from '../TraitementEtapeContenu';
import { SubCircuitSelectionStepView } from './SubCircuitSelectionStepView';
import { MiseAJourIdentityStepView } from './MiseAJourIdentityStepView';
import { RenouvellementPermisStepView } from './RenouvellementPermisStepView';

export type StepViewKey =
  | 'SELECTION_SOUS_CIRCUITS'
  | 'MISE_A_JOUR'
  | 'RENOUVELLEMENT'
  | 'PAIEMENT'
  | 'STANDARD';

export const resolveStepViewKey = (etape: EtapeCircuit, isFirstEtape: boolean): StepViewKey => {
  const explicit = String(etape.view_key ?? '').toUpperCase().trim();
  if (
    explicit === 'SELECTION_SOUS_CIRCUITS' ||
    explicit === 'MISE_A_JOUR' ||
    explicit === 'RENOUVELLEMENT' ||
    explicit === 'PAIEMENT' ||
    explicit === 'STANDARD'
  ) {
    return explicit as StepViewKey;
  }

  const code = String(etape.code ?? '').toUpperCase().trim();
  if (code.startsWith('STD-') || code === 'STANDARD') return 'STANDARD';
  if (code.startsWith('SEL-SC') || code.includes('SELECTION_SOUS_CIRCUIT')) return 'SELECTION_SOUS_CIRCUITS';
  if (code.startsWith('MAJ-') || code.includes('MISE_A_JOUR')) return 'MISE_A_JOUR';
  if (code.startsWith('REN-') || code.includes('RENOUVELLEMENT')) return 'RENOUVELLEMENT';
  if (etape.sous_circuit_scope?.toUpperCase() === 'MISE_A_JOUR') return 'MISE_A_JOUR';
  if (etape.sous_circuit_scope?.toUpperCase() === 'RENOUVELLEMENT') return 'RENOUVELLEMENT';
  if (
    `${etape.libelle ?? ''} ${etape.statut_libelle ?? ''} ${etape.code ?? ''}`
      .toUpperCase()
      .includes('PAIEMENT')
  ) {
    return 'PAIEMENT';
  }
  if (isFirstEtape) return 'SELECTION_SOUS_CIRCUITS';
  return 'STANDARD';
};

const formatMoney = (value: number) =>
  `${new Intl.NumberFormat('fr-FR').format(Math.round(value || 0))} XAF`;

export interface StepViewRegistryProps {
  etape: EtapeCircuit;
  isFirstEtape: boolean;
  isEtapeCompleted: boolean;
  authorized: boolean;
  workflowState: DossierWorkflowState | null;
  dossierCompletenessProps: {
    dossierComplet: any;
    documentsForCurrentDossier: any[];
    onDocumentUploaded?: () => void;
  };
  onWorkflowUpdated: (nextState?: DossierWorkflowState) => void | Promise<void>;
  standardProps: React.ComponentProps<typeof TraitementEtapeContenu>;
}

export const StepViewRegistry: React.FC<StepViewRegistryProps> = ({
  etape,
  isFirstEtape,
  isEtapeCompleted,
  authorized,
  workflowState,
  dossierCompletenessProps,
  onWorkflowUpdated,
  standardProps,
}) => {
  const viewKey = resolveStepViewKey(etape, isFirstEtape);
  const dossierId = standardProps.dossierId || workflowState?.dossier_id || '';

  if (viewKey === 'SELECTION_SOUS_CIRCUITS' && dossierId) {
    return (
      <Stack spacing={2}>
        <SubCircuitSelectionStepView
          dossierId={dossierId}
          etape={etape}
          workflowState={workflowState}
          isEtapeCompleted={isEtapeCompleted}
          authorized={authorized}
          onWorkflowUpdated={onWorkflowUpdated}
        />
        {etape.pieces && etape.pieces.length > 0 && (
          <TraitementEtapeContenu {...standardProps} shouldShowButton={false} />
        )}
      </Stack>
    );
  }

  if (viewKey === 'MISE_A_JOUR' && dossierId) {
    return (
      <MiseAJourIdentityStepView
        dossierId={dossierId}
        etape={etape}
        dossierComplet={dossierCompletenessProps.dossierComplet}
        documentsForCurrentDossier={dossierCompletenessProps.documentsForCurrentDossier}
        workflowState={workflowState}
        isEtapeCompleted={isEtapeCompleted}
        authorized={authorized}
        onDocumentUploaded={dossierCompletenessProps.onDocumentUploaded}
        onWorkflowUpdated={onWorkflowUpdated}
      />
    );
  }

  if (viewKey === 'RENOUVELLEMENT' && dossierId) {
    return (
      <RenouvellementPermisStepView
        dossierId={dossierId}
        etape={etape}
        dossierComplet={dossierCompletenessProps.dossierComplet}
        workflowState={workflowState}
        isEtapeCompleted={isEtapeCompleted}
        authorized={authorized}
        onWorkflowUpdated={onWorkflowUpdated}
      />
    );
  }

  const facture = workflowState?.facture;
  const isEnAttentePaiement =
    String(standardProps.dossierStatut ?? workflowState?.statut ?? '')
      .toUpperCase()
      .trim() === 'EN_ATTENTE_PAIEMENT';
  const showInvoiceSummary = viewKey === 'PAIEMENT' && isEnAttentePaiement && Boolean(facture);

  return (
    <Stack spacing={2}>
      {showInvoiceSummary && facture && (
        <Paper variant="outlined" sx={{ p: 2, bgcolor: 'background.paper', borderRadius: 2 }}>
          <Typography variant="subtitle2" fontWeight={700} gutterBottom>
            Détail de la facture à régler
          </Typography>
          <Stack spacing={0.5}>
            <Box sx={{ display: 'flex', justifyContent: 'space-between' }}>
              <Typography variant="body2" color="text.secondary">
                Frais de base du dossier
              </Typography>
              <Typography variant="body2" fontWeight={600}>
                {formatMoney(facture.base_montant)}
              </Typography>
            </Box>
            {(facture.sous_circuits ?? []).map((sc) => (
              <Box key={sc.id} sx={{ display: 'flex', justifyContent: 'space-between' }}>
                <Typography variant="body2" color="text.secondary">
                  Sous-circuit : {sc.libelle}
                </Typography>
                <Typography variant="body2" fontWeight={600}>
                  + {formatMoney(sc.montant)}
                </Typography>
              </Box>
            ))}
            <Divider sx={{ my: 0.5 }} />
            <Box sx={{ display: 'flex', justifyContent: 'space-between' }}>
              <Typography variant="subtitle2" fontWeight={700}>
                Montant total de la facture
              </Typography>
              <Typography variant="subtitle2" fontWeight={700} color="primary">
                {formatMoney(facture.total_montant)}
              </Typography>
            </Box>
          </Stack>
        </Paper>
      )}
      <TraitementEtapeContenu {...standardProps} />
    </Stack>
  );
};
