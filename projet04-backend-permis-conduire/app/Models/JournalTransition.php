<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalTransition extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'journal_transitions';
    protected $fillable = [
        'transition_id',
        'circuit_id',
        'model_type',
        'model_id',
        'transition_code',
        'circuit_libelle',
        'date_heure',
        'auteur',
        'utilisateur_id',
        'transition_libelle',
        'commentaire',
        'resultat',
        'action_type',
        'statut_depart',
        'etape_source_id',
        'statut_cible',
        'etape_cible_id',
    ];

    protected $casts = [
        'date_heure' => 'datetime',
        'resultat' => ResultatTransition::class,
    ];

    public function transition(): BelongsTo
    {
        return $this->belongsTo(Transition::class);
    }

    public function circuit(): BelongsTo
    {
        return $this->belongsTo(Circuit::class);
    }

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }

    /*
    *   Récupère le libelle du Circuit et des Étapes associées si fournis.
    */
    protected static function booted()
    {
        static::saving(function ($journalTransition) {
            if ($journalTransition->circuit_id && empty($journalTransition->circuit_libelle)) {
                $circuit = Circuit::find($journalTransition->circuit_id);
                $journalTransition->circuit_libelle = $circuit?->libelle;
            }

            if ($journalTransition->transition_id) {
                $transition = Transition::find($journalTransition->transition_id);
                if ($transition) {
                    $etapeSource = Etape::find($transition->source_etape_id);
                    $etapeCible = Etape::find($transition->cible_etape_id);
                    $journalTransition->transition_libelle ??= $transition->libelle;
                    $journalTransition->transition_code ??= $transition->code;
                    $journalTransition->statut_depart ??= $etapeSource?->statut_libelle;
                    $journalTransition->statut_cible ??= $etapeCible?->statut_libelle;
                    $journalTransition->etape_source_id ??= $transition->source_etape_id;
                    $journalTransition->etape_cible_id ??= $transition->cible_etape_id;
                }
            }
        });
    }

}

enum ResultatTransition :string{
    case SUCCESS = 'success';
    case ECHEC = 'echec';
}
