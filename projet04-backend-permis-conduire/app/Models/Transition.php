<?php

namespace App\Models;

use App\Models\Concerns\FlushesCacheTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transition extends Model
{
    use FlushesCacheTags, HasFactory, HasUuids;

    /**
     * @return list<string>
     */
    protected static function cacheTagsToFlush(): array
    {
        return ['transitions', 'circuits', 'etapes'];
    }

    public const TYPE_STANDARD = 'STANDARD';
    public const TYPE_RETOUR = 'RETOUR';
    public const TYPE_SEND_CNEDDT = 'SEND_CNEDDT';
    public const TYPE_BRANCH_SUB_CIRCUIT = 'BRANCH_SUB_CIRCUIT';
    public const TYPE_RETURN_PARENT = 'RETURN_PARENT';

    protected $table = 'transitions';
    protected $fillable = [
        'code',
        'libelle',
        'type',
        'condition',
        'actions',
        'source_etape_id',
        'cible_etape_id',
        'circuit_id',
    ];
    protected $casts = [
        'condition' => 'array',
        'actions' => 'array',
    ];

    // Relations
    public function source():BelongsTo
    {
        return $this->belongsTo(Etape::class, 'source_etape_id');
    }

    public function cible():BelongsTo
    {
        return $this->belongsTo(Etape::class, 'cible_etape_id');
    }

    public function journaux():HasMany
    {
        return $this->hasMany(JournalTransition::class);
    }

    public function circuit():BelongsTo{
        return $this->belongsTo(Circuit::class,'circuit_id');
    }

    /**
     * Vérifie avant création ou mise à jour :
     * - que la source et la cible appartiennent au même circuit.
     */
    protected static function booted()
    {
        static::saving(function ($transition) {
            // Charger les étapes
            $source = Etape::find($transition->source_etape_id);
            $cible  = Etape::find($transition->cible_etape_id);

            // Vérifier qu’elles existent
            if (!$source || !$cible) {
                throw new \Exception("Les étapes source et/ou cible sont introuvables.");
            }

            // Vérifier qu’elles appartiennent au même circuit
            if ($source->circuit_id !== $cible->circuit_id) {
                throw new \Exception("Les étapes source et cible doivent appartenir au même circuit.");
            }
        });
    }
}
