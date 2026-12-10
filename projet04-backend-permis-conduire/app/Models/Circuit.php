<?php

namespace App\Models;

use App\Models\Concerns\FlushesCacheTags;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Circuit extends Model
{
    use FlushesCacheTags, HasFactory, HasUuids;

    /**
     * @return list<string>
     */
    protected static function cacheTagsToFlush(): array
    {
        return ['circuits', 'etapes', 'transitions'];
    }

    public const TYPE_PRINCIPAL = 'PRINCIPAL';
    public const TYPE_SOUS_CIRCUIT = 'SOUS_CIRCUIT';

    protected $table = 'circuits';
    protected $fillable = [
        'parent_circuit_id',
        'code',
        'libelle',
        'actif',
        'type_circuit',
        'sous_circuit_scope',
        'nom_entite',
        'nationalite', //string
        'type_permis' //string
    ];
    protected $casts = [
        'actif' => 'boolean',
    ];

    // Relations
    public function parentCircuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class, 'parent_circuit_id');
    }

    public function sousCircuits(): HasMany
    {
        return $this->hasMany(Circuit::class, 'parent_circuit_id');
    }

    public function etapes(): HasMany
    {
        return $this->hasMany(Etape::class)->orderBy('ordre')->orderBy('created_at');
    }

    // Relations
    public function transitions():HasMany
    {
        return $this->hasMany(Transition::class);
    }

    public function journauxTransitions():HasMany
    {
        return $this->hasMany(JournalTransition::class);
    }
}