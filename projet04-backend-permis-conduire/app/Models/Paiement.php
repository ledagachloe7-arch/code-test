<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
class Paiement extends Model
{
    use HasUuids;

    public const STATUT_PAYER = 'payer';
    public const STATUT_NON_PAYER = 'non payer';

    protected $table = 'paiements';

    public $incrementing = false;  // important pour UUID
    protected $keyType = 'string';

    protected $fillable = [
        'dossier_id',
        'code_paiement',
        'reference_paiement',
        'montant',
        'nom',
        'prenom',
        'statut',
    ];

    public function isPayer(): bool
    {
        return strtolower(trim((string) $this->statut)) === self::STATUT_PAYER;
    }

    /**
     * Relation : Un paiment est lié à un dossier
     */
    public function dossier()
    {
        return $this->belongsTo(Dossier::class, 'dossier_id');
    }
}
