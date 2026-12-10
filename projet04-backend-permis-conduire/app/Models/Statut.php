<?php

namespace App\Models;

use App\Models\Concerns\FlushesCacheTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

class Statut extends Model
{
    use FlushesCacheTags, HasFactory, HasUuids;

    /**
     * @return list<string>
     */
    protected static function cacheTagsToFlush(): array
    {
        return ['statuts', 'circuits', 'etapes'];
    }

    protected $table = 'statuts';

    protected $fillable = [
        'code',
        'libelle',
        'final',
        'annulable'
    ];
    protected $casts = [
        'final' => 'boolean',
        'annulable' => 'boolean'
    ];

    public function etapes():HasMany
    {
        return $this->hasMany(Etape::class);
    }
}
