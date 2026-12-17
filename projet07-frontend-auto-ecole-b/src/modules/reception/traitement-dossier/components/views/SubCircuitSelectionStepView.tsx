import React, { useEffect, useMemo, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  CircularProgress,
  Stack,
  Tooltip,
  Typography,
} from '@mui/material';
import { CheckCircleIcon } from '@heroicons/react/24/outline';
import toast from 'react-hot-toast';
import {
  AvailableSousCircuit,
  DossierWorkflowState,
  EtapeCircuit,
  circuitSuiviService,
} from '../../services/circuit-suivi.api';

interface SubCircuitSelectionStepViewProps {
  dossierId: string;
  etape: EtapeCircuit;
  workflowState: DossierWorkflowState | null;
  isEtapeCompleted: boolean;
  authorized: boolean;
  onWorkflowUpdated: (nextState?: DossierWorkflowState) => void | Promise<void>;
}

export const SubCircuitSelectionStepView: React.FC<SubCircuitSelectionStepViewProps> = ({
  dossierId,
  etape,
  workflowState,
  isEtapeCompleted,
  authorized,
  onWorkflowUpdated,
}) => {
  const availableSousCircuits: AvailableSousCircuit[] = workflowState?.available_sous_circuits ?? [];
  const savedSelectedIds: string[] = useMemo(() => {
    const raw = workflowState?.workflow_context?.selected_sous_circuits;
    if (!Array.isArray(raw)) return [];
    return raw.map((item: any) => String(item?.id ?? '')).filter(Boolean);
  }, [workflowState]);

  const [selectedIds, setSelectedIds] = useState<string[]>(savedSelectedIds);
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    setSelectedIds(savedSelectedIds);
  }, [savedSelectedIds]);

  const alreadyIntegrated = Boolean(workflowState?.workflow_context?.sous_circuits_selection_validee);

  const toggleId = (id: string) => {
    setSelectedIds((prev) =>
      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]
    );
  };

  const handleSubmit = async () => {
    if (!dossierId) return;
    setSubmitting(true);
    try {
      const resp = await circuitSuiviService.integrerSousCircuits(dossierId, {
        sous_circuit_ids: selectedIds,
      });
      toast.success(
        selectedIds.length === 0
          ? 'Circuit principal poursuivi sans sous-circuit.'
          : `${selectedIds.length} sous-circuit(s) intégré(s) au workflow.`
      );
      await onWorkflowUpdated(resp?.workflow_state);
    } catch (err: any) {
      const message =
        err?.response?.data?.message ||
        err?.message ||
        'Erreur lors de l’intégration des sous-circuits.';
      toast.error(message);
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Card variant="outlined" sx={{ borderRadius: 2 }}>
      <CardContent>
        <Stack spacing={2.5}>
          <Box sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 1 }}>
            <Box>
              <Typography variant="h6" fontWeight={700} className="font-display">
                {etape.libelle}
              </Typography>
              <Typography variant="body2" color="text.secondary">
                Sélectionnez un ou plusieurs sous-circuits à intégrer dynamiquement, ou laissez vide pour suivre uniquement le circuit principal.
              </Typography>
            </Box>
            {isEtapeCompleted && (
              <Chip
                icon={<CheckCircleIcon className="w-4 h-4" />}
                label="Sélection validée"
                color="success"
                size="small"
              />
            )}
          </Box>

          {availableSousCircuits.length === 0 ? (
            <Alert severity="info">
              Aucun sous-circuit actif n’est rattaché à ce circuit principal pour le moment. Vous pouvez valider pour poursuivre directement les étapes communes.
            </Alert>
          ) : (
            <Stack direction="row" spacing={1.5} flexWrap="wrap" useFlexGap>
              {availableSousCircuits.map((sc) => {
                const selected = selectedIds.includes(sc.id);
                const canToggle = !alreadyIntegrated && authorized && !submitting;
                const tooltipText = [
                  sc.sous_circuit_scope ? `Scope : ${sc.sous_circuit_scope}` : '',
                  `${sc.etapes_count} étape(s) configurée(s)`,
                ]
                  .filter(Boolean)
                  .join(' · ');

                return (
                  <Tooltip key={sc.id} title={tooltipText} arrow>
                    <Chip
                      label={sc.libelle}
                      color={selected ? 'primary' : 'default'}
                      variant={selected ? 'filled' : 'outlined'}
                      clickable={canToggle}
                      onClick={canToggle ? () => toggleId(sc.id) : undefined}
                      sx={{
                        px: 1.5,
                        py: 2.25,
                        fontSize: '0.875rem',
                        fontWeight: 500,
                        borderRadius: '9999px',
                        cursor: canToggle ? 'pointer' : 'default',
                        opacity: !canToggle && !selected ? 0.65 : 1,
                        transition: 'all 0.15s ease-in-out',
                        ...(canToggle && {
                          '&:hover': {
                            bgcolor: selected ? 'primary.dark' : 'action.hover',
                            borderColor: 'primary.main',
                            transform: 'translateY(-1px)',
                          },
                        }),
                      }}
                    />
                  </Tooltip>
                );
              })}
            </Stack>
          )}

          {!alreadyIntegrated && (
            <>
              {!authorized && (
                <Alert severity="warning">
                  Votre rôle ne vous autorise pas à valider cette étape.
                </Alert>
              )}

              <Box sx={{ display: 'flex', justifyContent: 'flex-end' }}>
                <Button
                  variant="contained"
                  color="primary"
                  disabled={!authorized || submitting}
                  onClick={handleSubmit}
                  startIcon={submitting ? <CircularProgress size={16} color="inherit" /> : undefined}
                  sx={{ textTransform: 'none' }}
                >
                  {submitting
                    ? 'Intégration en cours...'
                    : selectedIds.length === 0
                      ? 'Poursuivre sans sous-circuit'
                      : `Valider et intégrer (${selectedIds.length}) sous-circuit(s)`}
                </Button>
              </Box>
            </>
          )}
        </Stack>
      </CardContent>
    </Card>
  );
};
