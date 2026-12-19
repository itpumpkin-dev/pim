<?php

namespace App\Services\ImportExport;

use App\Models\AttributeFamily;
use App\Models\ImportConfig;
use Illuminate\Support\Facades\DB;

/**
 * The Attribute Family of the products import's "แบบง่าย" (simple) mode — the basic data every
 * product has, with no category to pick: the family marked on its edit page (is_import_basic),
 * or, when none is, the family most product groups are bound to. Read fresh each time, so a
 * changed family (its fields, or another family marked) shows in the next template and import.
 */
class BasicImportFamily
{
    public static function current(): ?AttributeFamily
    {
        $marked = AttributeFamily::where('is_import_basic', true)->orderBy('id')->first();
        if ($marked) {
            return $marked;
        }

        $row = DB::table('category_attribute_family')
            ->select('family_id', DB::raw('count(*) as groups'))
            ->groupBy('family_id')
            ->orderByDesc('groups')
            ->orderBy('family_id')
            ->first();

        return $row ? AttributeFamily::find($row->family_id) : null;
    }

    /** @return array{code: string, name: string, attributes: int, marked: bool}|null */
    public static function summary(): ?array
    {
        $family = self::current();
        if (! $family) {
            return null;
        }

        return [
            'code' => $family->code,
            'name' => $family->name ?: $family->code,
            'attributes' => DB::table('family_attributes')->where('family_id', $family->id)->distinct()->count('attribute_id'),
            'marked' => (bool) $family->is_import_basic,
        ];
    }

    /** Makes $family the simple mode's family — the only one marked. */
    public static function mark(AttributeFamily $family): void
    {
        DB::transaction(function () use ($family) {
            AttributeFamily::where('is_import_basic', true)->where('id', '!=', $family->id)->update(['is_import_basic' => false]);
            AttributeFamily::whereKey($family->id)->update(['is_import_basic' => true]);
        });
    }

    public static function unmark(AttributeFamily $family): void
    {
        AttributeFamily::whereKey($family->id)->update(['is_import_basic' => false]);
    }

    /** The families a saved import narrows its columns to: a simple import follows the current basic family. */
    public static function familyCodeFor(ImportConfig $config): ?string
    {
        if ($config->type === 'products' && $config->use_basic_family) {
            return self::current()?->code ?? $config->family_code;
        }

        return $config->family_code;
    }
}
