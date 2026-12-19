<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A "ตารางงานแผนก" grid view: its attribute columns, and the custom roles of Advanced
 * permissions that reach it. See WorkGridService.
 */
class WorkGridView extends Model
{
    public const STATUSES = ['not_started', 'in_progress', 'done'];

    public const ACCESS = ['manage', 'edit', 'view', 'none'];

    protected $fillable = ['name', 'columns', 'position', 'created_by', 'updated_by'];

    protected $casts = [
        'columns' => 'array',
        'position' => 'integer',
    ];

    public function customRoles(): BelongsToMany
    {
        return $this->belongsToMany(WorkGridRole::class, 'work_grid_role_view')->withPivot('access', 'field_mode');
    }

    /** @return list<int> */
    public function columnIds(): array
    {
        return array_values(array_map('intval', $this->columns ?? []));
    }
}
