<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A custom role of the work grids' Advanced permissions (Lark Base style): its members, user by
 * user, and per grid a table level and field permissions. See WorkGridService.
 */
class WorkGridRole extends Model
{
    protected $fillable = ['name', 'position', 'created_by'];

    protected $casts = ['position' => 'integer'];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'work_grid_role_user');
    }

    public function views(): BelongsToMany
    {
        return $this->belongsToMany(WorkGridView::class, 'work_grid_role_view')->withPivot('access', 'field_mode');
    }
}
