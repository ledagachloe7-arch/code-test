import React, { useEffect, useMemo, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Checkbox,
  Chip,
  CircularProgress,
  Paper,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableRow,
  TextField,
  Typography,
} from '@mui/material';
import { CheckCircleIcon } from '@heroicons/react/24/outline';
import toast from 'react-hot-toast';
import {
  DossierWorkflowState,
  EtapeCircuit,
  circuitSuiviService,
} from '../../services/circuit-suivi.api';

interface RenouvellementPermisStepViewProps {
  dossierId: string;
  etape: EtapeCircuit;
  dossierComplet: any;
  workflowState: DossierWorkflowState | null;
  isEtapeCompleted: boolean;
  authorized: boolean;
  onWorkflowUpdated: (nextState?: DossierWorkflowState) => void | Promise<void>;
}

const computeAgeYears = (dateNaissance?: string | null): number | null => {
  if (!dateNaissance) return null;
  const birth = new Date(dateNaissance);
  if (Number.isNaN(birth.getTime())) return null;
  const today = new Date();
  let age = today.getFullYear() - birth.getFullYear();
  const monthDiff = today.getMonth() - birth.getMonth();
  if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birth.getDate())) {
    age -= 1;
  }
  return age;
};

const addYearsIso = (baseDate: string, years: number): string => {
  const parts = baseDate.split('-').map(Number);
  if (parts.length !== 3 || parts.some(Number.isNaN)) return '';
  const dt = new Date(Date.UTC(parts[0] + years, parts[1] - 1, parts[2]));
  return dt.toISOString().slice(0, 10);
};

export const RenouvellementPermisStepView: React.FC<RenouvellementPermisStepViewProps> = ({
  dossierId,
  etape,
  dossierComplet,
  workflowState,
  isEtapeCompleted,
  authorized,
  onWorkflowUpdated,
}) => {
  const candidat = dossierComplet?.candidat ?? dossierComplet?.data?.candidat ?? {};
  const todayIso = useMemo(() => new Date().toISOString().slice(0, 10), []);
  const age = useMemo(() => computeAgeYears(candidat?.date_naissance), [candidat?.date_naissance]);

  const heldCategories: string[] = useMemo(() => {
    const rawCats = dossierComplet?.data_categorie ?? dossierComplet?.data?.data_categorie ?? [];
    const list: string[] = [];
    if (Array.isArray(rawCats)) {
      rawCats.forEach((row: any) => {
        const code = String(row?.classe ?? row?.categorie ?? row?.code ?? '').trim().toUpperCase();
        if (code && !list.includes(code)) list.push(code);
      });
    }
    if (list.length === 0) {
      const fallback = String(
        dossierComplet?.referentiel?.code ??
          dossierComplet?.formation?.type_permis?.code ??
          dossierComplet?.formation?.typePermis?.code ??
          ''
      )
        .trim()
        .toUpperCase();
      if (fallback) list.push(fallback);
    }
    return list;
  }, [dossierComplet]);

  const [selectedCategories, setSelectedCategories] = useState<string[]>(heldCategories);
  const [commentaire, setCommentaire] = useState('');
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    setSelectedCategories(heldCategories);
  }, [heldCategories]);

  const previewRows = useMemo(() => {
    if (age === null) return [];
    return selectedCategories.map((cat) => {
      const isCD = cat.startsWith('C') || cat.startsWith('D');
      const years = isCD ? (age < 60 ? 5 : 1) : 10;
      return {
        categorie: cat,
        isCD,
        years,
        nouvelleExpiration: addYearsIso(todayIso, years),
      };
    });
  }, [selectedCategories, age, todayIso]);

  const audits: any[] = Array.isArray(workflowState?.workflow_context?.renouvellement_audits)
    ? workflowState!.workflow_context.renouvellement_audits
    : [];

  const toggleCategory = (cat: string) => {
    setSelectedCategories((prev) =>
      prev.includes(cat) ? prev.filter((c) => c !== cat) : [...prev, cat]
    );
  };

  const handleSubmit = async () => {
    if (selectedCategories.length === 0) {
      toast.error('Sélectionnez au moins une catégorie détenue à renouveler.');
      return;
    }

    setSubmitting(true);
    try {
      const resp = await circuitSuiviService.executerRenouvellement(dossierId, {
        categories: selectedCategories,
        date_renouvellement: todayIso,
        commentaire: commentaire.trim() || undefined,
        advance: true,
      });
      toast.success('Renouvellement validé et échéances calculées automatiquement.');
      await onWorkflowUpdated(resp?.workflow_state);
    } catch (err: any) {
      const msg =
        err?.response?.data?.message ||
        err?.message ||
        'Erreur lors de l’exécution du renouvellement.';
      toast.error(msg);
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
                Sous-circuit RENOUVELLEMENT : vérification des catégories détenues et calcul automatique de validité selon l’âge (sans saisie manuelle).
              </Typography>
            </Box>
            {isEtapeCompleted && (
              <Chip
                icon={<CheckCircleIcon className="w-4 h-4" />}
                label="Étape traitée"
                color="success"
                size="small"
              />
            )}
          </Box>

          <Alert severity={age === null ? 'error' : 'info'}>
            {age === null ? (
              'Date de naissance du candidat manquante : impossible de calculer les règles d’âge.'
            ) : (
              <>
                Âge calculé à la date du renouvellement ({todayIso}) : <strong>{age} ans</strong> —{' '}
                {age < 60
                  ? 'Moins de 60 ans : +5 ans pour C / D, +10 ans pour les autres catégories.'
                  : '60 ans ou plus : +1 an uniquement pour C / D, +10 ans pour les autres catégories.'}
              </>
            )}
          </Alert>

          <Box>
            <Typography variant="subtitle2" fontWeight={700} gutterBottom>
              Catégories détenues sur le permis
            </Typography>
            {heldCategories.length === 0 ? (
              <Alert severity="warning">
                Aucune catégorie de permis détenue trouvée sur ce dossier.
              </Alert>
            ) : (
              <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                {heldCategories.map((cat) => {
                  const checked = selectedCategories.includes(cat);
                  return (
                    <Chip
                      key={cat}
                      label={`Catégorie ${cat}`}
                      color={checked ? 'primary' : 'default'}
                      variant={checked ? 'filled' : 'outlined'}
                      icon={
                        <Checkbox
                          size="small"
                          checked={checked}
                          sx={{ p: 0, ml: 0.5, color: 'inherit' }}
                        />
                      }
                      onClick={() => !isEtapeCompleted && authorized && toggleCategory(cat)}
                    />
                  );
                })}
              </Stack>
            )}
          </Box>

          {previewRows.length > 0 && (
            <Paper variant="outlined" sx={{ overflow: 'hidden' }}>
              <Table size="small">
                <TableHead>
                  <TableRow>
                    <TableCell>Catégorie</TableCell>
                    <TableCell>Règle appliquée</TableCell>
                    <TableCell>Durée accordée</TableCell>
                    <TableCell>Nouvelle expiration</TableCell>
                  </TableRow>
                </TableHead>
                <TableBody>
                  {previewRows.map((row) => (
                    <TableRow key={row.categorie}>
                      <TableCell>
                        <strong>{row.categorie}</strong>
                      </TableCell>
                      <TableCell>
                        {row.isCD
                          ? age !== null && age < 60
                            ? 'C/D (< 60 ans)'
                            : 'C/D (≥ 60 ans)'
                          : 'Autre catégorie'}
                      </TableCell>
                      <TableCell>+ {row.years} an(s)</TableCell>
                      <TableCell>
                        <strong>{row.nouvelleExpiration}</strong>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </Paper>
          )}

          {!isEtapeCompleted && (
            <>
              <TextField
                label="Commentaire (optionnel)"
                size="small"
                fullWidth
                value={commentaire}
                onChange={(e) => setCommentaire(e.target.value)}
                disabled={!authorized || submitting}
              />

              {!authorized && (
                <Alert severity="warning">
                  Votre rôle ne vous autorise pas à traiter cette étape de renouvellement.
                </Alert>
              )}

              <Box sx={{ display: 'flex', justifyContent: 'flex-end' }}>
                <Button
                  variant="contained"
                  color="primary"
                  disabled={!authorized || submitting || age === null || selectedCategories.length === 0}
                  onClick={handleSubmit}
                  startIcon={submitting ? <CircularProgress size={16} color="inherit" /> : undefined}
                  sx={{ textTransform: 'none' }}
                >
                  {submitting ? 'Calcul & enregistrement...' : 'Valider le renouvellement et continuer'}
                </Button>
              </Box>
            </>
          )}

          {audits.length > 0 && (
            <Paper variant="outlined" sx={{ p: 2, bgcolor: 'background.default' }}>
              <Typography variant="subtitle2" fontWeight={700} gutterBottom>
                Historique des renouvellements appliqués ({audits.length})
              </Typography>
              <Stack spacing={0.5}>
                {audits.map((audit, idx) => (
                  <Typography key={idx} variant="caption" color="text.secondary">
                    • {audit.date_renouvellement} (âge {audit.age} ans) par {audit.auteur} —{' '}
                    {(audit.categories || [])
                      .map((c: any) => `${c.categorie}: +${c.duree_ans} an(s) → ${c.nouvelle_date_expiration}`)
                      .join(', ')}
                  </Typography>
                ))}
              </Stack>
            </Paper>
          )}
        </Stack>
      </CardContent>
    </Card>
  );
};
