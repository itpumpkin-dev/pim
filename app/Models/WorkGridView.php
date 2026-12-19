<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A "ตารางงานแผนก" grid view: its attribute columns, and the roles it is shared with
 * (none = everyone who can open the page). See WorkGridService.
 */
class WorkGridView extends Model
{
    public const STATUSES = ['not_started', 'in_progress', 'done'];

    protected $fillable = ['name', 'columns', 'position', 'created_by', 'updated_by'];

    protected $casts = [
        'columns' => 'array',
        'position' => 'integer',
    ];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'work_grid_view_role');
    }

    /** @return list<int> */
    public function columnIds(): array
    {
        return array_values(array_map('intval', $this->columns ?? []));
    }
}
