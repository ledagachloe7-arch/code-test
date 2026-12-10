import React, { useEffect, useRef, useState } from 'react';
import { Grid, Typography, TextField, Box, Button, Dialog, DialogTitle, DialogContent, DialogActions, List, ListItem, ListItemButton, ListItemText, ListItemIcon, Chip, Radio } from '@mui/material';
import { CheckCircle, Info, Warning, Assignment } from '@mui/icons-material';
import toast from 'react-hot-toast';
import { NumeroPermisParts, PermisFormatType } from '../types';
import { buildNumeroOriginePermis } from '../utils';
import { PermisFromApi } from './NumeroPermisStep';

interface PermisOrigineStepProps {
  numeroOriginePermisParts: NumeroPermisParts;
  loading: boolean;
  permisOrigineFormat?: PermisFormatType;
  /** Lieu d'origine (lieu_origine de l'API) */
  lieuOrigine?: string;
  /** Numéro de permis d'origine renvoyé par l'API (NumeroPermisStep) */
  numeroOriginePermis?: string;
  verifyingPermis?: boolean;
  permisVerified?: boolean;
  verificationError?: string | null;
  candidatNonTrouve?: boolean;
  /** Liste des permis de l'usager (issus de NumeroPermisStep) pour pré-sélection du permis d'origine */
  permisListForSelection?: PermisFromApi[] | null;
  onNumeroOriginePermisPartsChange: (parts: NumeroPermisParts) => void;
  onPermisOrigineFormatChange?: (format: PermisFormatType) => void;
  onNumeroOrigineChange?: (numero: string) => void;
  onLieuOrigineChange?: (lieu: string) => void;
  onVerifyPermis?: () => void;
  /** Cas Fiche d'Enregistrement : catégories détenues par l'usager (A, B, C, E...) et leurs codifications */
  isFicheEnregistre?: boolean;
  categoriesForCodification?: string[];
  codificationsByCategorie?: Record<string, string>;
  onCodificationChange?: (categorie: string, code: string) => void;
}

export const PermisOrigineStep: React.FC<PermisOrigineStepProps> = ({
  numeroOriginePermisParts,
  loading,
  permisOrigineFormat = 'op',
  lieuOrigine = '',
  numeroOriginePermis,
  verifyingPermis: _verifyingPermis = false,
  permisVerified = false,
  verificationError = null,
  candidatNonTrouve = false,
  permisListForSelection = null,
  onNumeroOriginePermisPartsChange,
  onPermisOrigineFormatChange,
  onNumeroOrigineChange,
  onLieuOrigineChange,
  onVerifyPermis: _onVerifyPermis,
  isFicheEnregistre = false,
  categoriesForCodification = [],
  codificationsByCategorie = {},
  onCodificationChange,
}) => {
  const numPermisOrigineComplet =
    numeroOriginePermisParts.numero ||
    buildNumeroOriginePermis(numeroOriginePermisParts, permisOrigineFormat) ||
    numeroOriginePermis ||
    '';

  // Modal de sélection du permis d'origine depuis la liste de l'usager
  const [openPickerModal, setOpenPickerModal] = useState(false);
  const [pickerSelectedId, setPickerSelectedId] = useState<string>('');

  const handleNumeroLibreChange = (val: string) => {
    onPermisOrigineFormatChange?.('op');
    onNumeroOriginePermisPartsChange({
      annee: '',
      province: '',
      categorie: '',
      numero: val,
    });
    onNumeroOrigineChange?.(val);
  };

  const handlePermisPickerConfirm = () => {
    if (!permisListForSelection || !pickerSelectedId) return;
    const selected = permisListForSelection.find(
      (p) => (p.id ?? p.numero_permis ?? '').toString() === pickerSelectedId
    );
    if (!selected) return;
    const rawNum = String(selected.numero_permis || '').trim();
    onPermisOrigineFormatChange?.('op');
    onNumeroOriginePermisPartsChange({ annee: '', province: '', categorie: '', numero: rawNum });
    onNumeroOrigineChange?.(rawNum);
    if (selected.lieu_obtention) {
      onLieuOrigineChange?.(selected.lieu_obtention);
    }
    setOpenPickerModal(false);
    setPickerSelectedId('');
  };

  // Log des données reçues à l'ouverture de l'étape
  useEffect(() => {
    if (permisOrigineFormat !== 'op') {
      onPermisOrigineFormatChange?.('op');
    }
    console.log('[PermisOrigineStep] Données reçues à l\'ouverture de l\'étape:', {
      numeroOriginePermisParts,
      permisOrigineFormat,
      lieuOrigine,
      numeroOriginePermis,
      numPermisOrigineComplet,
      isFicheEnregistre,
      categoriesForCodification,
      loading,
      permisVerified,
      verificationError,
      candidatNonTrouve,
    });
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // Pré-remplir le texte libre si numero_origine_permis vient de l'API
  useEffect(() => {
    const fromApi = (numeroOriginePermis ?? '').trim();
    if (!fromApi) return;
    const currentNorm = (numeroOriginePermisParts.numero || '').trim();
    if (fromApi === currentNorm) return;
    onPermisOrigineFormatChange?.('op');
    onNumeroOriginePermisPartsChange({
      annee: '',
      province: '',
      categorie: '',
      numero: fromApi,
    });
  }, [numeroOriginePermis]); // eslint-disable-line react-hooks/exhaustive-deps

  // Refs pour éviter les déclenchements multiples
  const permisVerifiedRef = useRef(false);
  const verificationErrorRef = useRef<string | null>(null);
  const candidatNonTrouveRef = useRef(false);
  

  // Afficher des toasts pour les résultats de vérification
  useEffect(() => {
    if (permisVerified && !permisVerifiedRef.current) {
      permisVerifiedRef.current = true;
      toast.custom(
        (t) => (
          <Box
            onClick={() => toast.dismiss(t.id)}
            sx={{
              p: 3,
              borderRadius: 0,
              background: '#ffffff',
              border: '1px solid',
              borderColor: 'divider',
              boxShadow: '0 2px 8px rgba(0, 0, 0, 0.1)',
              position: 'relative',
              cursor: 'pointer',
              minWidth: '300px',
              maxWidth: '500px',
              animation: t.visible
                ? 'slideInRight 0.3s ease-out forwards'
                : 'slideOutRight 0.3s ease-in forwards',
              '@keyframes slideInRight': {
                '0%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
                '100%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
              },
              '@keyframes slideOutRight': {
                '0%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
                '100%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
              },
              '&::before': {
                content: '""',
                position: 'absolute',
                top: 0,
                left: 0,
                width: 3,
                height: '100%',
                background: '#4caf50',
              },
            }}
          >
            <Box sx={{ display: 'flex', alignItems: 'flex-start', gap: 2 }}>
              <CheckCircle
                sx={{
                  color: '#4caf50',
                  fontSize: 24,
                  mt: 0.5,
                }}
              />
              <Box sx={{ flex: 1 }}>
                <Typography
                  variant="body1"
                  sx={{
                    color: 'text.primary',
                    fontWeight: 400,
                    lineHeight: 1.6,
                  }}
                >
                  Le permis d'origine a été vérifié avec succès.
                </Typography>
              </Box>
            </Box>
          </Box>
        ),
        {
          position: 'bottom-right',
          duration: 5000,
        }
      );
    } else if (!permisVerified) {
      permisVerifiedRef.current = false;
    }
  }, [permisVerified]);

  useEffect(() => {
    if (verificationError && verificationError !== verificationErrorRef.current) {
      verificationErrorRef.current = verificationError;
      toast.custom(
        (t) => (
          <Box
            onClick={() => toast.dismiss(t.id)}
            sx={{
              p: 3,
              borderRadius: 0,
              background: '#ffffff',
              border: '1px solid',
              borderColor: 'divider',
              boxShadow: '0 2px 8px rgba(0, 0, 0, 0.1)',
              position: 'relative',
              cursor: 'pointer',
              minWidth: '300px',
              maxWidth: '500px',
              animation: t.visible
                ? 'slideInRight 0.3s ease-out forwards'
                : 'slideOutRight 0.3s ease-in forwards',
              '@keyframes slideInRight': {
                '0%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
                '100%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
              },
              '@keyframes slideOutRight': {
                '0%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
                '100%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
              },
              '&::before': {
                content: '""',
                position: 'absolute',
                top: 0,
                left: 0,
                width: 3,
                height: '100%',
                background: '#d32f2f',
              },
            }}
          >
            <Box sx={{ display: 'flex', alignItems: 'flex-start', gap: 2 }}>
              <Info
                sx={{
                  color: 'text.secondary',
                  fontSize: 24,
                  mt: 0.5,
                }}
              />
              <Box sx={{ flex: 1 }}>
                <Typography
                  variant="body1"
                  sx={{
                    color: 'text.primary',
                    fontWeight: 400,
                    lineHeight: 1.6,
                  }}
                >
                  {verificationError}
                </Typography>
              </Box>
            </Box>
          </Box>
        ),
        {
          position: 'bottom-right',
          duration: 5000,
        }
      );
    } else if (!verificationError) {
      verificationErrorRef.current = null;
    }
  }, [verificationError]);

  useEffect(() => {
    if (candidatNonTrouve && permisVerified && !candidatNonTrouveRef.current) {
      candidatNonTrouveRef.current = true;
      toast.custom(
        (t) => (
          <Box
            onClick={() => toast.dismiss(t.id)}
            sx={{
              p: 3,
              borderRadius: 0,
              background: '#ffffff',
              border: '1px solid',
              borderColor: 'divider',
              boxShadow: '0 2px 8px rgba(0, 0, 0, 0.1)',
              position: 'relative',
              cursor: 'pointer',
              minWidth: '300px',
              maxWidth: '500px',
              animation: t.visible
                ? 'slideInRight 0.3s ease-out forwards'
                : 'slideOutRight 0.3s ease-in forwards',
              '@keyframes slideInRight': {
                '0%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
                '100%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
              },
              '@keyframes slideOutRight': {
                '0%': {
                  transform: 'translateX(0)',
                  opacity: 1,
                },
                '100%': {
                  transform: 'translateX(100%)',
                  opacity: 0,
                },
              },
              '&::before': {
                content: '""',
                position: 'absolute',
                top: 0,
                left: 0,
                width: 3,
                height: '100%',
                background: '#ff9800',
              },
            }}
          >
            <Box sx={{ display: 'flex', alignItems: 'flex-start', gap: 2 }}>
              <Warning
                sx={{
                  color: '#ff9800',
                  fontSize: 24,
                  mt: 0.5,
                }}
              />
              <Box sx={{ flex: 1 }}>
                <Typography
                  variant="body1"
                  sx={{
                    color: 'text.primary',
                    fontWeight: 600,
                    lineHeight: 1.6,
                    mb: 1,
                  }}
                >
                  Usager non enregistré
                </Typography>
                <Typography
                  variant="body2"
                  sx={{
                    color: 'text.secondary',
                    fontWeight: 400,
                    lineHeight: 1.6,
                  }}
                >
                  Cet usager n'est pas enregistré dans le système. Vous devrez créer un compte pour cet usager. Les prochaines étapes vous permettront de saisir ses informations personnelles et de candidat.
                </Typography>
              </Box>
            </Box>
          </Box>
        ),
        {
          position: 'bottom-right',
          duration: 6000,
        }
      );
    } else if (!candidatNonTrouve || !permisVerified) {
      candidatNonTrouveRef.current = false;
    }
  }, [candidatNonTrouve, permisVerified]);

  return (
    <Grid container spacing={2}>
      <Grid item xs={12}>
        <Typography variant="subtitle2" color="primary" gutterBottom>
          Permis d&apos;origine (obligatoire)
        </Typography>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>
          {isFicheEnregistre
            ? 'Renseignez le numéro de permis d’origine (texte libre), son lieu d’obtention et la codification de chaque catégorie détenue par l’usager.'
            : 'Renseignez le numéro de permis d’origine et son lieu d’obtention.'}
        </Typography>
      </Grid>

      {/* Bouton de sélection rapide depuis la liste de permis de l'usager */}
      {permisListForSelection && permisListForSelection.length > 0 && (
        <Grid item xs={12}>
          <Button
            variant="outlined"
            startIcon={<Assignment />}
            onClick={() => setOpenPickerModal(true)}
            disabled={loading}
          >
            Sélectionner depuis les permis de l&apos;usager ({permisListForSelection.length})
          </Button>
        </Grid>
      )}

      {/* Modal de sélection simplifié : numéro permis + nom/prénom */}
      <Dialog open={openPickerModal} onClose={() => { setOpenPickerModal(false); setPickerSelectedId(''); }} maxWidth="sm" fullWidth>
        <DialogTitle>Sélectionner le permis d&apos;origine</DialogTitle>
        <DialogContent dividers>
          <List disablePadding>
            {permisListForSelection?.map((p) => {
              const id = (p.id ?? p.numero_permis ?? '').toString();
              const nomComplet = [p.nom, p.prenom].filter(Boolean).join(' ') || '—';
              return (
                <ListItem key={id} disablePadding divider>
                  <ListItemButton onClick={() => setPickerSelectedId(id)} selected={pickerSelectedId === id}>
                    <ListItemIcon sx={{ minWidth: 36 }}>
                      <Radio checked={pickerSelectedId === id} size="small" />
                    </ListItemIcon>
                    <ListItemText
                      primary={<Typography fontWeight={600}>{p.numero_permis}</Typography>}
                      secondary={nomComplet}
                    />
                    {p.categorie && <Chip label={`Cat. ${p.categorie}`} size="small" sx={{ ml: 1 }} />}
                  </ListItemButton>
                </ListItem>
              );
            })}
          </List>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => { setOpenPickerModal(false); setPickerSelectedId(''); }} color="inherit">
            Annuler
          </Button>
          <Button onClick={handlePermisPickerConfirm} variant="contained" disabled={!pickerSelectedId}>
            Confirmer la sélection
          </Button>
        </DialogActions>
      </Dialog>

      <Grid item xs={12} sm={6}>
        <TextField
          label="Permis d'origine"
          value={numPermisOrigineComplet}
          onChange={(e) => handleNumeroLibreChange(e.target.value)}
          fullWidth
          required
          disabled={loading}
          placeholder="Ex: izjcneincer ou FR-12345"
          helperText="Saisie libre du numéro de permis d'origine"
        />
      </Grid>

      <Grid item xs={12} sm={6}>
        <TextField
          label="Lieu d'obtention"
          value={lieuOrigine}
          onChange={(e) => onLieuOrigineChange?.(e.target.value)}
          fullWidth
          required
          disabled={loading}
          placeholder="Ex: Cameroun"
          helperText="Lieu d'obtention du permis d'origine"
        />
      </Grid>

      {isFicheEnregistre && categoriesForCodification.length > 0 && (
        <>
          <Grid item xs={12} sx={{ mt: 1 }}>
            <Typography variant="subtitle2" color="primary" gutterBottom>
              Codification des catégories ({categoriesForCodification.join(', ')})
            </Typography>
            <Typography variant="caption" color="text.secondary" display="block">
              Saisissez obligatoirement la codification correspondant à chacune des catégories de l&apos;usager.
            </Typography>
          </Grid>
          {categoriesForCodification.map((cat) => (
            <Grid item xs={12} sm={6} key={cat}>
              <TextField
                label={`Codification ${cat}`}
                value={codificationsByCategorie?.[cat] ?? ''}
                onChange={(e) => onCodificationChange?.(cat, e.target.value)}
                fullWidth
                required
                disabled={loading}
                placeholder={`Code de la catégorie ${cat}`}
              />
            </Grid>
          ))}
        </>
      )}
    </Grid>
  );
};

