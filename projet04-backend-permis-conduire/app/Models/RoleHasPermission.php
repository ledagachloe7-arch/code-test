<?php

namespace App\Models;

use App\Models\Concerns\FlushesCacheTags;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RoleHasPermission extends Model
{
    use FlushesCacheTags, HasUuids;

    /**
     * @return list<string>
     */
    protected static function cacheTagsToFlush(): array
    {
        return ['role_has_permissions'];
    }

    protected $table = 'role_has_permissions';

    protected $fillable = [
        'role',
        'permission',
    ];

    protected function casts(): array
    {
        return [
            'permission' => 'array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
