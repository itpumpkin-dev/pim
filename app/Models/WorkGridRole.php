<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A custom role of the work grids' Advanced permissions (Lark Base style): its members, user by
 * user, one table level (access), its field permissions (field_mode, work_grid_role_fields) and
 * the grids it sees (view_mode, visibleViews). See WorkGridService.
 */
class WorkGridRole extends Model
{
    protected $fillable = ['name', 'position', 'created_by', 'view_mode', 'access', 'field_mode', 'can_add_records', 'can_delete_records'];

    protected $casts = ['position' => 'integer', 'can_add_records' => 'boolean', 'can_delete_records' => 'boolean'];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'work_grid_role_user');
    }

    /** View permissions › Specific views: the grids (views) the role sees; unused with view_mode 'all' */
    public function visibleViews(): BelongsToMany
    {
        return $this->belongsToMany(WorkGridView::class, 'work_grid_role_visible_views');
    }
}
