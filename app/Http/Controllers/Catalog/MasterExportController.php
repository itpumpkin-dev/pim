<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Services\ImportExport\SampleTemplateBuilder;
use App\Services\ImportExport\SpreadsheetWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Download" on a master page — the same file as the import wizard's
 * "sample with existing data" for that type (same columns, importable back),
 * so หมวดหมู่ / หมวดหมู่ย่อย / กลุ่มสินค้า each get only their own level in
 * the ERP layout. Allowed to whoever may open that master's list page.
 */
class MasterExportController extends Controller
{
    /** import type => permission resource of its master page (action list_{resource}) */
    public const TYPES = [
        'main_categories' => 'categories',
        'subcategories' => 'subcategories',
        'product_groups' => 'product_groups',
        'brands' => 'brands',
        'base_units' => 'base_units',
        'points' => 'points',
        'commission_groups' => 'commission_groups',
        'business_types' => 'business_types',
        'vendors' => 'vendors',
        'currencies' => 'currencies',
        'product_grades' => 'product_grades',
        'product_types' => 'product_types',
    ];

    public function __invoke(Request $request, string $type): BinaryFileResponse
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        $resource = self::TYPES[$type];
        abort_unless($request->user()?->hasPermission($resource, "list_{$resource}"), 403);

        $format = $request->validate(['format' => ['nullable', Rule::in(['csv', 'xlsx'])]])['format'] ?? 'xlsx';

        $table = SampleTemplateBuilder::build($type, $request->user(), null, null, true);

        $tempPath = sys_get_temp_dir().'/master_export_'.Str::uuid().'.'.$format;
        SpreadsheetWriter::write($tempPath, $format, $table['columns'], $table['rows']);

        return response()
            ->download($tempPath, "{$type}_".now()->format('Ymd_His').".{$format}")
            ->deleteFileAfterSend(true);
    }
}
