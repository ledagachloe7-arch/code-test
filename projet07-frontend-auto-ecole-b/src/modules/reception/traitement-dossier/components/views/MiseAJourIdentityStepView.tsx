import React, { useEffect, useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  CircularProgress,
  Divider,
  Grid,
  Paper,
  Stack,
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

interface MiseAJourIdentityStepViewProps {
  dossierId: string;
  etape: EtapeCircuit;
  dossierComplet: any;
  documentsForCurrentDossier?: any[];
  workflowState: DossierWorkflowState | null;
  isEtapeCompleted: boolean;
  authorized: boolean;
  onDocumentUploaded?: () => void;
  onWorkflowUpdated: (nextState?: DossierWorkflowState) => void | Promise<void>;
}

const toDateInput = (val: unknown): string => {
  if (!val) return '';
  const str = String(val).trim();
  if (/^\d{4}-\d{2}-\d{2}/.test(str)) return str.slice(0, 10);
  const parsed = new Date(str);
  return Number.isNaN(parsed.getTime()) ? '' : parsed.toISOString().slice(0, 10);
};

export const MiseAJourIdentityStepView: React.FC<MiseAJourIdentityStepViewProps> = ({
  dossierId,
  etape,
  dossierComplet,
  workflowState,
  isEtapeCompleted,
  authorized,
  onDocumentUploaded,
  onWorkflowUpdated,
}) => {
  const candidat = dossierComplet?.candidat ?? dossierComplet?.data?.candidat ?? {};
  const personne = candidat?.personne ?? {};

  const [nom, setNom] = useState(String(personne?.nom ?? ''));
  const [prenom, setPrenom] = useState(String(personne?.prenom ?? ''));
  const [dateNaissance, setDateNaissance] = useState(toDateInput(candidat?.date_naissance));
  const [lieuNaissance, setLieuNaissance] = useState(String(candidat?.lieu_naissance ?? ''));
  const [nationalite, setNationalite] = useState(String(candidat?.nationalite ?? ''));
  const [commentaire, setCommentaire] = useState('');
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => {
    setNom(String(personne?.nom ?? ''));
    setPrenom(String(personne?.prenom ?? ''));
    setDateNaissance(toDateInput(candidat?.date_naissance));
    setLieuNaissance(String(candidat?.lieu_naissance ?? ''));
    setNationalite(String(candidat?.nationalite ?? ''));
  }, [personne?.nom, personne?.prenom, candidat?.date_naissance, candidat?.lieu_naissance, candidat?.nationalite]);

  const audits: any[] = Array.isArray(workflowState?.workflow_context?.mise_a_jour_audits)
    ? workflowState!.workflow_context.mise_a_jour_audits
    : [];

  const handleSubmit = async () => {
    const trimmedComment = commentaire.trim();
    if (!trimmedComment) {
      toast.error('Le commentaire / motif est obligatoire pour valider la mise à jour.');
      return;
    }

    setSubmitting(true);
    try {
      const resp = await circuitSuiviService.executerMiseAJour(dossierId, {
        nom: nom.trim(),
        prenom: prenom.trim(),
        date_naissance: dateNaissance || undefined,
        lieu_naissance: lieuNaissance.trim(),
        nationalite: nationalite.trim(),
        commentaire: trimmedComment,
        advance: true,
      });
      toast.success('Mise à jour d’identité enregistrée et tracée.');
      setCommentaire('');
      await onWorkflowUpdated(resp?.workflow_state);
      onDocumentUploaded?.();
    } catch (err: any) {
      const msg =
        err?.response?.data?.message ||
        err?.message ||
        'Erreur lors de l’enregistrement de la mise à jour.';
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
                Sous-circuit MISE À JOUR : seuls les champs d’identité autorisés sont modifiables. Un commentaire est obligatoire et chaque modification est tracée.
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

          <Grid container spacing={2}>
            <Grid item xs={12} sm={6}>
              <TextField
                label="Nom"
                fullWidth
                size="small"
                value={nom}
                onChange={(e) => setNom(e.target.value)}
                disabled={!authorized || submitting || isEtapeCompleted}
              />
            </Grid>
            <Grid item xs={12} sm={6}>
              <TextField
                label="Prénom"
                fullWidth
                size="small"
                value={prenom}
                onChange={(e) => setPrenom(e.target.value)}
                disabled={!authorized || submitting || isEtapeCompleted}
              />
            </Grid>
            <Grid item xs={12} sm={4}>
              <TextField
                label="Date de naissance"
                type="date"
                fullWidth
                size="small"
                InputLabelProps={{ shrink: true }}
                value={dateNaissance}
                onChange={(e) => setDateNaissance(e.target.value)}
                disabled={!authorized || submitting || isEtapeCompleted}
              />
            </Grid>
            <Grid item xs={12} sm={4}>
              <TextField
                label="Lieu de naissance"
                fullWidth
                size="small"
                value={lieuNaissance}
                onChange={(e) => setLieuNaissance(e.target.value)}
                disabled={!authorized || submitting || isEtapeCompleted}
              />
            </Grid>
            <Grid item xs={12} sm={4}>
              <TextField
                label="Nationalité"
                fullWidth
                size="small"
                value={nationalite}
                onChange={(e) => setNationalite(e.target.value)}
                disabled={!authorized || submitting || isEtapeCompleted}
              />
            </Grid>
          </Grid>

          <Divider />

          {!isEtapeCompleted && (
            <>
              <TextField
                label="Motif / Commentaire de traçabilité *"
                required
                fullWidth
                multiline
                minRows={2}
                size="small"
                placeholder="Saisissez le motif de la modification d'identité..."
                value={commentaire}
                onChange={(e) => setCommentaire(e.target.value)}
                disabled={!authorized || submitting}
                helperText={!commentaire.trim() ? 'Champ obligatoire' : undefined}
              />

              {!authorized && (
                <Alert severity="warning">
                  Votre rôle ne vous autorise pas à traiter cette étape de mise à jour.
                </Alert>
              )}

              <Box sx={{ display: 'flex', justifyContent: 'flex-end' }}>
                <Button
                  variant="contained"
                  color="primary"
                  disabled={!authorized || submitting || !commentaire.trim()}
                  onClick={handleSubmit}
                  startIcon={submitting ? <CircularProgress size={16} color="inherit" /> : undefined}
                  sx={{ textTransform: 'none' }}
                >
                  {submitting ? 'Enregistrement...' : 'Valider la mise à jour et continuer'}
                </Button>
              </Box>
            </>
          )}

          {audits.length > 0 && (
            <Paper variant="outlined" sx={{ p: 2, bgcolor: 'background.default' }}>
              <Typography variant="subtitle2" fontWeight={700} gutterBottom>
                Historique tracé des mises à jour ({audits.length})
              </Typography>
              <Stack spacing={1}>
                {audits.map((audit, idx) => (
                  <Box key={idx} sx={{ fontSize: '0.82rem' }}>
                    <Typography variant="caption" fontWeight={600} display="block">
                      {audit.auteur} — {audit.date_heure ? new Date(audit.date_heure).toLocaleString('fr-FR') : ''}
                      {audit.commentaire ? ` · Motif : ${audit.commentaire}` : ''}
                      {audit.piece_nom ? ` · Pièce : ${audit.piece_nom}` : ''}
                    </Typography>
                    {audit.changes &&
                      Object.entries(audit.changes).map(([champ, diff]: [string, any]) => (
                        <Typography key={champ} variant="caption" color="text.secondary" display="block">
                          • {champ} : « {diff?.avant ?? '—'} » → « {diff?.apres ?? '—'} »
                        </Typography>
                      ))}
                  </Box>
                ))}
              </Stack>
            </Paper>
          )}
        </Stack>
      </CardContent>
    </Card>
  );
};
