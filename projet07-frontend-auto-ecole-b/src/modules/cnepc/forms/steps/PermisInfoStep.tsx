import React from 'react';
import { Grid, Typography, TextField, Alert } from '@mui/material';
import { PermisData } from '../types';

interface PermisInfoStepProps {
  permisData: PermisData;
  numeroPermis: string;
  loading: boolean;
  onPermisDataChange: (data: PermisData) => void;
  readOnly?: boolean;
  isFicheEnregistre?: boolean;
}

export const PermisInfoStep: React.FC<PermisInfoStepProps> = ({
  permisData,
  numeroPermis,
  loading,
  onPermisDataChange,
  readOnly = false,
  isFicheEnregistre = false,
}) => {
  return (
    <Grid container spacing={2}>
      <Grid item xs={12}>
        <Typography variant="subtitle2" color="primary" gutterBottom>
          Informations du permis
        </Typography>
        {readOnly ? (
          <Alert severity="info" sx={{ mb: 1.5 }}>
            Les informations historiques du permis (numéro, lieu d&apos;obtention, date d&apos;obtention et date d&apos;expiration) sont récupérées en lecture seule depuis <strong>h_permis / h_e_permis</strong> (modifiables uniquement via le sous-circuit Renouvellement).
          </Alert>
        ) : (
          <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
            Veuillez remplir les informations concernant le permis du candidat.
          </Typography>
        )}
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Numéro de permis"
          value={permisData.numero_permis || numeroPermis}
          onChange={(e) => {
            if (!readOnly) onPermisDataChange({ ...permisData, numero_permis: e.target.value });
          }}
          fullWidth
          required
          disabled={loading}
          InputProps={{ readOnly }}
          helperText={readOnly ? 'Numéro conservé intact depuis h_permis' : undefined}
        />
      </Grid>
      {isFicheEnregistre && (
        <Grid item xs={12} sm={6}>
          <TextField
            label="N° du permis d'origine"
            value={permisData.numero_origine_permis || ''}
            onChange={(e) =>
              onPermisDataChange({
                ...permisData,
                numero_origine_permis: e.target.value.toUpperCase(),
              })
            }
            fullWidth
            required
            disabled={loading}
            placeholder="Ex: FR-12345 ou 20051B00014"
            helperText="Obligatoire pour DUPLICATA FICHE D’ENREGISTREMENT (format libre selon le pays d’obtention)"
          />
        </Grid>
      )}
      <Grid item xs={12}>
        <TextField
          label="Lieu d'obtention du permis"
          value={permisData.lieu_de_dobtention_du_permis || ''}
          onChange={(e) => {
            if (!readOnly) onPermisDataChange({ ...permisData, lieu_de_dobtention_du_permis: e.target.value });
          }}
          fullWidth
          required={!readOnly}
          disabled={loading}
          InputProps={{ readOnly }}
          placeholder={readOnly ? 'Non renseigné dans h_permis' : 'Ex: Libreville'}
        />
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Date d'obtention du permis"
          type="date"
          value={permisData.date_de_dobtention_du_permis || ''}
          onChange={(e) => {
            if (!readOnly) onPermisDataChange({ ...permisData, date_de_dobtention_du_permis: e.target.value });
          }}
          fullWidth
          required={!readOnly}
          disabled={loading}
          InputProps={{ readOnly }}
          InputLabelProps={{ shrink: true }}
        />
      </Grid>
      <Grid item xs={12} sm={6}>
        <TextField
          label="Date d'expiration / délivrance du permis"
          type="date"
          value={permisData.date_de_delivrance_du_permis || ''}
          onChange={(e) => {
            if (!readOnly) onPermisDataChange({ ...permisData, date_de_delivrance_du_permis: e.target.value });
          }}
          fullWidth
          required={!readOnly}
          disabled={loading}
          InputProps={{ readOnly }}
          InputLabelProps={{ shrink: true }}
        />
      </Grid>
    </Grid>
  );
};
