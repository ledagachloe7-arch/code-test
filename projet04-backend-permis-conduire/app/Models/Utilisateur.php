<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\HasApiTokens;

class Utilisateur extends Authenticatable
{
    use HasApiTokens, HasUuids, Notifiable;

    protected $table = 'utilisateurs';

    protected $fillable = [
        'email',
        'telephone',
        'password',
        'role',
        'centre_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Les valeurs par défaut pour les attributs
     */
    protected $attributes = [
        'role' => 'ROLE_CANDIDAT',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'verified_at' => 'datetime',
            'password' => 'hashed',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Relation : Un utilisateur a une personne
     */
    public function personne(): HasOne
    {
        return $this->hasOne(Personne::class, 'utilisateur_id');
    }

    /**
     * Relation : Un agent peut appartenir à un seul centre (référentiel).
     */
    public function centre(): BelongsTo
    {
        return $this->belongsTo(Referentiel::class, 'centre_id');
    }

    /**
     * Vérifie si l'utilisateur est un agent (non candidat) rattaché à un centre.
     * Ces agents ne peuvent voir et traiter que les dossiers de leur centre.
     */
    public function isAgentWithCentre(): bool
    {
        return $this->role !== 'ROLE_CANDIDAT' && $this->centre_id !== null;
    }

    /**
     * Administrateurs : pas de restriction par centre sur les dossiers (listes et accès unitaire).
     * Aligné avec les rôles existants (admin en base, ROLE_ADMIN, super-admin éventuels).
     */
    public function bypassesDossierCentreScope(): bool
    {
        $r = strtolower((string) ($this->role ?? ''));

        return in_array($r, [
            'admin',
            'role_admin',
            'role_super_admin',
            'super_admin',
            'superadmin',
        ], true);
    }

    /**
     * Vérifie si l'utilisateur peut contourner les étapes du workflow et modifier directement le statut d'un dossier.
     * Accordé aux administrateurs par défaut ou à tout rôle disposant de la permission `workflow.bypass` / `workflow.override_statut`.
     */
    public function canBypassWorkflow(): bool
    {
        if ($this->bypassesDossierCentreScope()) {
            return true;
        }

        $roleCode = trim((string) ($this->role ?? ''));
        if ($roleCode === '') {
            return false;
        }

        $normalized = strtolower(preg_replace('/^ROLE_/i', '', $roleCode));
        $candidates = array_values(array_unique([
            $roleCode,
            strtoupper($roleCode),
            strtolower($roleCode),
            $normalized,
            'ROLE_' . strtoupper($normalized),
        ]));

        $cacheKey = 'rbac:can_bypass:' . md5($roleCode);

        try {
            return (bool) Cache::tags(['role_has_permissions'])->remember(
                $cacheKey,
                600,
                fn () => $this->checkBypassPermissionInDb($candidates)
            );
        } catch (\Throwable) {
            return $this->checkBypassPermissionInDb($candidates);
        }
    }

    /**
     * @param  list<string>  $candidates
     */
    private function checkBypassPermissionInDb(array $candidates): bool
    {
        $records = RoleHasPermission::whereIn('role', $candidates)->get();
        foreach ($records as $record) {
            $perms = is_array($record->permission) ? $record->permission : [];
            foreach ($perms as $perm) {
                $p = strtolower(trim((string) $perm));
                if (in_array($p, ['workflow.bypass', 'workflow.override_statut', 'workflow.*'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Libellé auteur lisible pour les journaux de transition.
     */
    public function workflowDisplayName(): string
    {
        $this->loadMissing('personne');
        if ($this->personne) {
            $full = trim(($this->personne->nom ?? '') . ' ' . ($this->personne->prenom ?? ''));
            if ($full !== '') {
                return $full;
            }
        }

        return (string) ($this->email ?: 'Utilisateur #' . $this->id);
    }

    /**
     * Relation : Un utilisateur peut avoir plusieurs souscriptions push
     */
    public function pushSubscriptions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PushSubscription::class, 'utilisateur_id');
    }
}
