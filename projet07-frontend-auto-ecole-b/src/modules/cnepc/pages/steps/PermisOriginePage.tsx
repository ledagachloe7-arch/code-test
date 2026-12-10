import React, { useMemo } from 'react';
import { Box, Button, Typography, Alert } from '@mui/material';
import { ArrowBack, ArrowForward } from '@mui/icons-material';
import { useCreateDossier } from '../../contexts/CreateDossierContext';
import { PermisOrigineStep, type DataCategorieItem } from '../../forms/steps';
import { buildNumeroOriginePermis } from '../../forms/utils';

interface PermisOriginePageProps {
  onNext: () => void;
  onBack: () => void;
}

const PermisOriginePage: React.FC<PermisOriginePageProps> = ({ onNext, onBack }) => {
  const {
    numeroOriginePermisParts,
    permisOrigineFormat,
    permisData,
    numeroPermis,
    isFicheEnregistre,
    dataCategorie,
    setDataCategorie,
    codificationsOrigine,
    setCodificationsOrigine,
    setNumeroOriginePermisParts,
    setPermisOrigineFormat,
    setPermisData,
    error,
    setError,
    verifyingPermisOrigine,
    permisOrigineVerified,
    verificationErrorOrigine,
    candidatNonTrouveOrigine,
    handleVerifyPermisOrigine,
  } = useCreateDossier();

  const categoriesForCodification = useMemo(() => {
    const out: string[] = [];
    const seen = new Set<string>();
    for (const item of dataCategorie) {
      const raw = String(item.classe ?? '').trim();
      for (const part of raw.split(/[,;/]+/)) {
        const cat = part.trim().toUpperCase();
        if (!cat || cat === 'X' || seen.has(cat)) continue;
        seen.add(cat);
        out.push(cat);
      }
    }
    return out;
  }, [dataCategorie]);

  const numPermisOrigineComplet = (
    numeroOriginePermisParts.numero ||
    buildNumeroOriginePermis(numeroOriginePermisParts, permisOrigineFormat) ||
    permisData.numero_origine_permis ||
    ''
  ).trim();
  const hasNumero = !!numPermisOrigineComplet;
  const hasLieu = !!permisData.lieu_de_dobtention_du_permis?.trim();
  const missingCodifications = isFicheEnregistre
    ? categoriesForCodification.filter((cat) => !String(codificationsOrigine[cat] ?? '').trim())
    : [];
  const hasAllCodifications = missingCodifications.length === 0;
  const canGoNext = hasNumero && hasLieu && hasAllCodifications;

  const handleCodificationChange = (categorie: string, code: string) => {
    setCodificationsOrigine((prev) => ({
      ...prev,
      [categorie]: code,
    }));
  };

  const handleNext = () => {
    if (!hasNumero || !hasLieu) {
      setError('Les informations du permis d\'origine (numéro et lieu d\'obtention) sont requises.');
      return;
    }
    if (!hasAllCodifications) {
      setError(
        `Veuillez saisir la codification obligatoire pour chaque catégorie (${missingCodifications.join(', ')}).`
      );
      return;
    }

    setPermisOrigineFormat('op');
    setPermisData((prev) => ({
      ...prev,
      numero_origine_permis: numPermisOrigineComplet,
    }));

    if (isFicheEnregistre && categoriesForCodification.length > 0) {
      const lieuFallback = permisData.lieu_de_dobtention_du_permis?.trim() || '';
      const defaultNum = (permisData.numero_permis || numeroPermis || '').trim();
      const rebuilt: DataCategorieItem[] = categoriesForCodification.map((cat) => {
        const sourceRow = dataCategorie.find((item) =>
          String(item.classe ?? '')
            .split(/[,;/]+/)
            .some((token) => token.trim().toUpperCase() === cat)
        );
        return {
          classe: cat,
          ville: sourceRow?.ville || lieuFallback,
          codification_code: String(codificationsOrigine[cat] ?? '').trim(),
          valable_du: sourceRow?.valable_du || '',
          jusqu_au: sourceRow?.jusqu_au || '',
          numero_permis: sourceRow?.numero_permis || defaultNum || undefined,
        };
      });
      setDataCategorie(rebuilt);
    }

    setError(null);
    onNext();
  };

  return (
    <Box>
      <Typography variant="h6" gutterBottom>
        Permis d'origine
      </Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 3 }}>
        {isFicheEnregistre
          ? 'Saisissez le permis d\'origine, son lieu d\'obtention et les codifications de chaque catégorie.'
          : 'Saisissez les informations du permis d\'origine (catégorie C, D ou E)'}
      </Typography>

      {error && (
        <Alert severity="error" sx={{ mb: 2 }} onClose={() => setError(null)}>
          {error}
        </Alert>
      )}

      <Box sx={{ mb: 3 }}>
        <PermisOrigineStep
          numeroOriginePermisParts={numeroOriginePermisParts}
          loading={false}
          permisOrigineFormat={permisOrigineFormat}
          lieuOrigine={permisData.lieu_de_dobtention_du_permis}
          numeroOriginePermis={permisData.numero_origine_permis}
          verifyingPermis={verifyingPermisOrigine}
          permisVerified={permisOrigineVerified}
          verificationError={verificationErrorOrigine}
          candidatNonTrouve={candidatNonTrouveOrigine}
          onNumeroOriginePermisPartsChange={setNumeroOriginePermisParts}
          onPermisOrigineFormatChange={setPermisOrigineFormat}
          onNumeroOrigineChange={(num) =>
            setPermisData((prev) => ({ ...prev, numero_origine_permis: num }))
          }
          onLieuOrigineChange={(lieu) => setPermisData(prev => ({ ...prev, lieu_de_dobtention_du_permis: lieu }))}
          onVerifyPermis={handleVerifyPermisOrigine}
          isFicheEnregistre={isFicheEnregistre}
          categoriesForCodification={categoriesForCodification}
          codificationsByCategorie={codificationsOrigine}
          onCodificationChange={handleCodificationChange}
        />
      </Box>

      <Box sx={{ display: 'flex', justifyContent: 'space-between', mt: 4 }}>
        <Button
          startIcon={<ArrowBack />}
          onClick={onBack}
        >
          Retour
        </Button>
        <Button
          variant="contained"
          endIcon={<ArrowForward />}
          onClick={handleNext}
          disabled={!canGoNext}
        >
          Suivant
        </Button>
      </Box>
    </Box>
  );
};

export default PermisOriginePage;

