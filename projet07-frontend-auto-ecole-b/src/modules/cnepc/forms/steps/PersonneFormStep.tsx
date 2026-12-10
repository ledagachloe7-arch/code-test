import React, { useEffect } from 'react';
import { Grid, Typography, TextField, Divider, Button, Box } from '@mui/material';
import { ArrowBack, ArrowForward } from '@mui/icons-material';
import { PersonneData } from '../types';

const generatePassword = (): string => {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789@#!';
  return Array.from({ length: 10 }, () => chars[Math.floor(Math.random() * chars.length)]).join('');
};

interface PersonneFormStepProps {
  personneData: PersonneData;
  loading: boolean;
  onPersonneDataChange: (data: PersonneData) => void;
  onRegister: () => Promise<void>;
  onBack?: () => void;
  error?: string | null;
  readOnlyIdentity?: boolean;
}

export const PersonneFormStep: React.FC<PersonneFormStepProps> = ({
  personneData,
  loading,
  onPersonneDataChange,
  onRegister,
  onBack,
  error,
  readOnlyIdentity = false,
}) => {
  useEffect(() => {
    if (!personneData.password) {
      const pwd = generatePassword();
      onPersonneDataChange({ ...personneData, password: pwd, password_confirmation: pwd });
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return (
    <Grid container spacing={2}>
      <Grid item xs={12}>
        <Typography variant="subtitle2" color="primary" gutterBottom>
          Informations d'identité
        </Typography>
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Nom"
          value={personneData.nom}
          onChange={(e) => { if (!readOnlyIdentity) onPersonneDataChange({ ...personneData, nom: e.target.value.toUpperCase() }); }}
          InputProps={{ readOnly: readOnlyIdentity }}
          helperText={readOnlyIdentity ? 'Lecture seule depuis h_permis (sous-circuit Mise à jour requis)' : undefined}
          fullWidth
          required
          disabled={loading}
        />
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Prénom"
          value={personneData.prenom}
          onChange={(e) => { if (!readOnlyIdentity) onPersonneDataChange({ ...personneData, prenom: e.target.value.toUpperCase() }); }}
          InputProps={{ readOnly: readOnlyIdentity }}
          helperText={readOnlyIdentity ? 'Lecture seule depuis h_permis (sous-circuit Mise à jour requis)' : undefined}
          fullWidth
          disabled={loading}
        />
      </Grid>
      <Grid item xs={12}>
        <Divider sx={{ my: 1 }} />
        <Typography variant="subtitle2" color="primary" gutterBottom>
          Coordonnées
        </Typography>
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Email"
          type="email"
          value={personneData.email}
          onChange={(e) => onPersonneDataChange({ ...personneData, email: e.target.value })}
          fullWidth
          disabled={loading}
        />
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Téléphone"
          value={personneData.telephone}
          onChange={(e) => onPersonneDataChange({ ...personneData, telephone: e.target.value })}
          fullWidth
          disabled={loading}
          placeholder="Ex: 0612345678"
        />
      </Grid>
      <Grid item xs={12}>
        <TextField
          label="Adresse"
          value={personneData.adresse}
          onChange={(e) => onPersonneDataChange({ ...personneData, adresse: e.target.value })}
          fullWidth
          required
          multiline
          rows={2}
          disabled={loading}
        />
      </Grid>
      <Grid item xs={12}>
        <Divider sx={{ my: 1 }} />
        <Typography variant="subtitle2" color="primary" gutterBottom>
          Sécurité
        </Typography>
      </Grid>
      <Grid item xs={12}>
        <TextField
          label="Mot de passe"
          type="password"
          value={personneData.password}
          onChange={(e) => onPersonneDataChange({ ...personneData, password: e.target.value })}
          fullWidth
          required
          disabled={loading}
          helperText="Minimum 8 caractères"
        />
      </Grid>
      <Grid item xs={12}>
        <TextField
          label="Confirmer le mot de passe"
          type="password"
          value={personneData.password_confirmation}
          onChange={(e) => onPersonneDataChange({ ...personneData, password_confirmation: e.target.value })}
          fullWidth
          required
          disabled={loading}
        />
      </Grid>
      {error && (
        <Grid item xs={12}>
          <Typography variant="body2" color="error" sx={{ mt: 1 }}>
            {error}
          </Typography>
        </Grid>
      )}
      <Grid item xs={12}>
        <Box sx={{ display: 'flex', justifyContent: 'space-between', mt: 3, pt: 2, borderTop: 1, borderColor: 'divider' }}>
          {onBack && (
            <Button variant="outlined" startIcon={<ArrowBack />} onClick={onBack} disabled={loading} sx={{ borderColor: '#9e9e9e', color: '#616161' }}>
              Retour
            </Button>
          )}
          <Button
            variant="contained"
            endIcon={<ArrowForward />}
            onClick={onRegister}
            disabled={loading}
            size="large"
            sx={{ ml: onBack ? 'auto' : 0, bgcolor: '#1976d2', '&:hover': { bgcolor: '#1565c0' } }}
          >
            {loading ? 'Enregistrement...' : 'Enregistrer & Suivant'}
          </Button>
        </Box>
      </Grid>
    </Grid>
  );
};

