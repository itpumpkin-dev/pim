<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A "ตารางงานแผนก" grid view: its attribute columns, and the custom roles of Advanced
 * permissions that reach it. See WorkGridService.
 *
 * An E-Commerce grid (is_ecommerce, set when it is made) lists marketplace listings instead of
 * products: the ones whose binding to PIM is complete. See WorkGridService::listingRows().
 */
class WorkGridView extends Model
{
    public const STATUSES = ['not_started', 'in_progress', 'done'];

    /** the grid of every attribute (WorkGridAllSeeder): it also shows each other grid's status */
    public const ALL_NAME = 'ALL';

    public const ACCESS = ['manage', 'edit', 'view', 'none'];

    protected $fillable = ['name', 'is_ecommerce', 'columns', 'position', 'created_by', 'updated_by'];

    protected $casts = [
        'columns' => 'array',
        'is_ecommerce' => 'boolean',
        'position' => 'integer',
    ];

    /** @return list<int> */
    /** the "ALL" grid: a product grid by that name (WorkGridAllSeeder) */
    public function isAll(): bool
    {
        return ! $this->is_ecommerce && $this->name === self::ALL_NAME;
    }

    public function columnIds(): array
    {
        return array_values(array_map('intval', $this->columns ?? []));
    }
}
