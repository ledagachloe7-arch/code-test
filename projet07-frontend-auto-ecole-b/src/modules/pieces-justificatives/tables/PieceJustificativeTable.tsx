import React, { useState, useEffect, useMemo } from 'react';
import {
  Box,
  Paper,
  Typography,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TablePagination,
  Button,
  TextField,
  InputAdornment,
  Alert,
  CircularProgress,
  Dialog,
  DialogTitle,
  DialogContent,
  DialogActions,
  MenuItem,
  Chip,
  FormControl,
  InputLabel,
  Select,
} from '@mui/material';
import {
  Search,
  Add,
  Edit,
  Delete,
} from '@mui/icons-material';
import { referentielService } from '../../cnepc/services/referentiel.service';
import type { Referentiel } from '../../cnepc/types';

interface PieceJustificativeTableProps {
  refreshTrigger?: number;
}

const PieceJustificativeTable: React.FC<PieceJustificativeTableProps> = ({ refreshTrigger }) => {
  const [typeDocuments, setTypeDocuments] = useState<Referentiel[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(15);
  const [searchTerm, setSearchTerm] = useState('');

  // États pour les modales
  const [formOpen, setFormOpen] = useState(false);
  const [editingItem, setEditingItem] = useState<Referentiel | null>(null);
  const [saving, setSaving] = useState(false);
  const [formData, setFormData] = useState({
    code: '',
    libelle: '',
    description: '',
    statut: true,
  });

  const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
  const [itemToDelete, setItemToDelete] = useState<Referentiel | null>(null);

  // Charger les types de documents (referentiels avec type_ref = 'type_document')
  const loadTypeDocuments = async () => {
    setLoading(true);
    setError(null);

    try {
      const response = await referentielService.getReferentiels(1, 200, {
        type_ref: 'type_document',
      });
      const list = Array.isArray(response?.data)
        ? response.data
        : (response as any)?.data?.data ?? [];
      setTypeDocuments(Array.isArray(list) ? list : []);
    } catch (err: any) {
      console.error('Erreur lors du chargement des types de documents:', err);
      setError(
        err?.response?.data?.message ||
          err?.message ||
          'Erreur lors du chargement des pièces justificatives (type_document)'
      );
      setTypeDocuments([]);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadTypeDocuments();
  }, [refreshTrigger]);

  const filteredItems = useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    if (!q) return typeDocuments;
    return typeDocuments.filter(
      (item) =>
        String(item.code || '').toLowerCase().includes(q) ||
        String(item.libelle || '').toLowerCase().includes(q) ||
        String(item.description || '').toLowerCase().includes(q)
    );
  }, [typeDocuments, searchTerm]);

  const paginatedItems = useMemo(() => {
    const start = page * rowsPerPage;
    return filteredItems.slice(start, start + rowsPerPage);
  }, [filteredItems, page, rowsPerPage]);

  const handleChangePage = (_event: unknown, newPage: number) => {
    setPage(newPage);
  };

  const handleChangeRowsPerPage = (event: React.ChangeEvent<HTMLInputElement>) => {
    setRowsPerPage(parseInt(event.target.value, 10));
    setPage(0);
  };

  const handleSearchChange = (event: React.ChangeEvent<HTMLInputElement>) => {
    setSearchTerm(event.target.value);
    setPage(0);
  };

  const handleAddNew = () => {
    setEditingItem(null);
    setFormData({
      code: '',
      libelle: '',
      description: '',
      statut: true,
    });
    setFormOpen(true);
  };

  const handleEditItem = (target: Referentiel) => {
    setEditingItem(target);
    setFormData({
      code: target.code || '',
      libelle: target.libelle || '',
      description: target.description || '',
      statut: target.statut ?? true,
    });
    setFormOpen(true);
  };

  const handleDeleteItem = (target: Referentiel) => {
    setItemToDelete(target);
    setDeleteDialogOpen(true);
  };

  const handleFormSave = async () => {
    if (!formData.code.trim() || !formData.libelle.trim()) {
      setError('Le code et le libellé sont obligatoires.');
      return;
    }
    setSaving(true);
    setError(null);
    try {
      if (editingItem) {
        await referentielService.updateReferentiel(String(editingItem.id), {
          code: formData.code.trim(),
          libelle: formData.libelle.trim(),
          type_ref: 'type_document',
          description: formData.description.trim() || undefined,
          statut: formData.statut,
        });
      } else {
        await referentielService.createReferentiel({
          code: formData.code.trim(),
          libelle: formData.libelle.trim(),
          type_ref: 'type_document',
          description: formData.description.trim() || undefined,
          statut: formData.statut,
        });
      }
      setFormOpen(false);
      setEditingItem(null);
      await loadTypeDocuments();
    } catch (err: any) {
      console.error('Erreur lors de la sauvegarde:', err);
      setError(
        err?.response?.data?.message ||
          err?.message ||
          'Erreur lors de l’enregistrement de la pièce justificative'
      );
    } finally {
      setSaving(false);
    }
  };

  const confirmDelete = async () => {
    if (!itemToDelete) return;
    try {
      await referentielService.deleteReferentiel(String(itemToDelete.id));
      setDeleteDialogOpen(false);
      setItemToDelete(null);
      setError(null);
      await loadTypeDocuments();
    } catch (err: any) {
      console.error('Erreur lors de la suppression:', err);
      setError(err?.response?.data?.message || err?.message || 'Erreur lors de la suppression');
    }
  };

  return (
    <Box>
      <Paper sx={{ p: 2, mb: 2 }}>
        <Box sx={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', mb: 2 }}>
          <Typography variant="h6">Pièces justificatives (Types de documents)</Typography>
          <Button variant="contained" startIcon={<Add />} onClick={handleAddNew}>
            Ajouter
          </Button>
        </Box>

        <TextField
          fullWidth
          variant="outlined"
          placeholder="Rechercher un type de document..."
          value={searchTerm}
          onChange={handleSearchChange}
          InputProps={{
            startAdornment: (
              <InputAdornment position="start">
                <Search />
              </InputAdornment>
            ),
          }}
          sx={{ mb: 2 }}
        />

        {error && (
          <Alert severity="error" sx={{ mb: 2 }} onClose={() => setError(null)}>
            {error}
          </Alert>
        )}

        <TableContainer>
          <Table>
            <TableHead>
              <TableRow>
                <TableCell>Libellé</TableCell>
                <TableCell>Codes</TableCell>
                <TableCell>Type</TableCell>
                <TableCell>Description</TableCell>
                <TableCell>Statut</TableCell>
                <TableCell align="right">Actions</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {loading ? (
                <TableRow>
                  <TableCell colSpan={6} align="center">
                    <CircularProgress />
                  </TableCell>
                </TableRow>
              ) : paginatedItems.length === 0 ? (
                <TableRow>
                  <TableCell colSpan={6} align="center">
                    <Typography variant="body2" color="text.secondary">
                      Aucune pièce justificative trouvée
                    </Typography>
                  </TableCell>
                </TableRow>
              ) : (
                paginatedItems.map((item) => (
                  <TableRow key={item.id} hover>
                    <TableCell>
                      <Typography variant="body2" fontWeight="medium">
                        {item.libelle}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Chip label={item.code} size="small" variant="outlined" />
                    </TableCell>
                    <TableCell>
                      <Typography variant="body2" color="text.secondary">
                        {item.type_ref}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Typography variant="body2" color="text.secondary">
                        {item.description || '-'}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Chip
                        label={item.statut_libelle || (item.statut ? 'Actif' : 'Inactif')}
                        color={item.statut ? 'success' : 'default'}
                        size="small"
                      />
                    </TableCell>
                    <TableCell align="right">
                      <Button
                        size="small"
                        variant="outlined"
                        startIcon={<Edit />}
                        onClick={() => handleEditItem(item)}
                        sx={{ mr: 1 }}
                      >
                        Modifier
                      </Button>
                      <Button
                        size="small"
                        variant="outlined"
                        color="error"
                        startIcon={<Delete />}
                        onClick={() => handleDeleteItem(item)}
                      >
                        Supprimer
                      </Button>
                    </TableCell>
                  </TableRow>
                ))
              )}
            </TableBody>
          </Table>
        </TableContainer>

        <TablePagination
          component="div"
          count={filteredItems.length}
          page={page}
          onPageChange={handleChangePage}
          rowsPerPage={rowsPerPage}
          onRowsPerPageChange={handleChangeRowsPerPage}
          rowsPerPageOptions={[5, 10, 15, 25, 50]}
          labelRowsPerPage="Lignes par page:"
        />
      </Paper>

      {/* Formulaire création / modification type_document */}
      <Dialog open={formOpen} onClose={() => setFormOpen(false)} maxWidth="sm" fullWidth>
        <DialogTitle>
          {editingItem ? 'Modifier la pièce justificative' : 'Ajouter une pièce justificative'}
        </DialogTitle>
        <DialogContent>
          <Box sx={{ display: 'flex', flexDirection: 'column', gap: 2, mt: 1 }}>
            <TextField
              label="Code"
              value={formData.code}
              onChange={(e) => setFormData({ ...formData, code: e.target.value })}
              fullWidth
              required
            />
            <TextField
              label="Libellé"
              value={formData.libelle}
              onChange={(e) => setFormData({ ...formData, libelle: e.target.value })}
              fullWidth
              required
            />
            <TextField
              label="Description"
              value={formData.description}
              onChange={(e) => setFormData({ ...formData, description: e.target.value })}
              fullWidth
              multiline
              rows={2}
            />
            <FormControl fullWidth>
              <InputLabel>Statut</InputLabel>
              <Select
                value={formData.statut ? 'true' : 'false'}
                label="Statut"
                onChange={(e) => setFormData({ ...formData, statut: e.target.value === 'true' })}
              >
                <MenuItem value="true">Actif</MenuItem>
                <MenuItem value="false">Inactif</MenuItem>
              </Select>
            </FormControl>
          </Box>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setFormOpen(false)} disabled={saving}>
            Annuler
          </Button>
          <Button onClick={handleFormSave} variant="contained" disabled={saving}>
            {saving ? 'Enregistrement...' : editingItem ? 'Modifier' : 'Créer'}
          </Button>
        </DialogActions>
      </Dialog>

      {/* Dialogue de confirmation de suppression */}
      <Dialog open={deleteDialogOpen} onClose={() => setDeleteDialogOpen(false)}>
        <DialogTitle>Confirmer la suppression</DialogTitle>
        <DialogContent>
          <Typography>
            Êtes-vous sûr de vouloir supprimer la pièce justificative &quot;{itemToDelete?.libelle}&quot; ?
            Cette action est irréversible.
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setDeleteDialogOpen(false)}>Annuler</Button>
          <Button onClick={confirmDelete} color="error" variant="contained">
            Supprimer
          </Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
};

export default PieceJustificativeTable;
