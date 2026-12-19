<?php

use App\Http\Controllers\ImportExport\ExportConfigController;
use App\Http\Controllers\ImportExport\ImportConfigController;
use App\Http\Controllers\ImportExport\ImportReferenceController;
use App\Http\Controllers\ImportExport\JobTrackerController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->prefix('import-export')->name('importExport.')->group(function () {
    Route::get('imports', [ImportConfigController::class, 'index'])->name('imports.index')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/create', [ImportConfigController::class, 'create'])->name('imports.create')->middleware('permission:import_configs,create_import_configs');
    Route::post('imports', [ImportConfigController::class, 'store'])->name('imports.store')->middleware('permission:import_configs,create_import_configs');
    Route::post('imports/sample-data', [ImportConfigController::class, 'queueSampleData'])->name('imports.sampleData')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/sample-data/{jobTracker}/download', [ImportConfigController::class, 'downloadSampleData'])->name('imports.sampleData.download')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/sample/{type}', [ImportConfigController::class, 'sample'])->name('imports.sample')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/schema/{type}', [ImportConfigController::class, 'schema'])->name('imports.schema')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/category-tree', [ImportConfigController::class, 'categoryTree'])->name('imports.categoryTree')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/attribute-families', [ImportConfigController::class, 'attributeFamilies'])->name('imports.attributeFamilies')->middleware('permission:import_configs,list_import_configs');
    Route::post('imports/category-families', [ImportConfigController::class, 'categoryAttributeFamiliesBulk'])->name('imports.categoryFamiliesBulk')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/category-families/{category}', [ImportConfigController::class, 'categoryAttributeFamilies'])->name('imports.categoryFamilies')->middleware('permission:import_configs,list_import_configs');
    // the product import's tips: the codes a product file is filled with
    Route::get('imports/reference/categories', [ImportReferenceController::class, 'categories'])->name('imports.reference.categories')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/reference/brands', [ImportReferenceController::class, 'brands'])->name('imports.reference.brands')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/reference/options', [ImportReferenceController::class, 'options'])->name('imports.reference.options')->middleware('permission:import_configs,list_import_configs');
    Route::get('imports/{importConfig}/edit', [ImportConfigController::class, 'edit'])->name('imports.edit')->middleware('permission:import_configs,edit_import_configs');
    Route::put('imports/{importConfig}', [ImportConfigController::class, 'update'])->name('imports.update')->middleware('permission:import_configs,edit_import_configs');
    Route::put('imports/{importConfig}/edit', [ImportConfigController::class, 'update'])->middleware('permission:import_configs,edit_import_configs');
    Route::delete('imports/{importConfig}', [ImportConfigController::class, 'destroy'])->name('imports.destroy')->middleware('permission:import_configs,delete_import_configs');
    Route::post('imports/{importConfig}/run', [ImportConfigController::class, 'run'])->name('imports.run')->middleware('permission:import_configs,edit_import_configs');

    Route::get('exports', [ExportConfigController::class, 'index'])->name('exports.index')->middleware('permission:export_configs,list_export_configs');
    Route::get('exports/create', [ExportConfigController::class, 'create'])->name('exports.create')->middleware('permission:export_configs,create_export_configs');
    Route::post('exports', [ExportConfigController::class, 'store'])->name('exports.store')->middleware('permission:export_configs,create_export_configs');
    Route::get('exports/{exportConfig}/edit', [ExportConfigController::class, 'edit'])->name('exports.edit')->middleware('permission:export_configs,edit_export_configs');
    Route::put('exports/{exportConfig}', [ExportConfigController::class, 'update'])->name('exports.update')->middleware('permission:export_configs,edit_export_configs');
    Route::put('exports/{exportConfig}/edit', [ExportConfigController::class, 'update'])->middleware('permission:export_configs,edit_export_configs');
    Route::delete('exports/{exportConfig}', [ExportConfigController::class, 'destroy'])->name('exports.destroy')->middleware('permission:export_configs,delete_export_configs');
    Route::post('exports/{exportConfig}/run', [ExportConfigController::class, 'run'])->name('exports.run')->middleware('permission:export_configs,edit_export_configs');

    Route::get('jobs', [JobTrackerController::class, 'index'])->name('jobs.index')->middleware('permission:job_trackers,list_job_trackers');
    Route::get('jobs/{jobTracker}', [JobTrackerController::class, 'show'])->name('jobs.show')->middleware('permission:job_trackers,list_job_trackers');
    Route::get('jobs/{jobTracker}/status', [JobTrackerController::class, 'status'])->name('jobs.status')->middleware('permission:job_trackers,list_job_trackers');
    Route::post('jobs/{jobTracker}/cancel', [JobTrackerController::class, 'cancel'])->name('jobs.cancel')->middleware('permission:job_trackers,list_job_trackers');
    Route::get('my-files/{jobTracker}/status', [JobTrackerController::class, 'ownFileStatus'])->name('jobs.ownFileStatus');
    Route::get('jobs/{jobTracker}/download', [JobTrackerController::class, 'download'])->name('jobs.download')->middleware('permission:job_trackers,list_job_trackers');
});
