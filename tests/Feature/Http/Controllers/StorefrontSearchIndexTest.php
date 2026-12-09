<?php

use App\Models\Product;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The product page's shell-bar search looks only through what Home shows —
 * StorefrontController::searchIndex() hands it Home's products (slim fields only).
 */
test('product page carries the Home search index, Home products only, slim fields', function () {
    $shown = Product::create(['sku' => 'SRCH-HOME-1', 'type' => 'simple', 'enabled' => true, 'show_on_home' => true, 'status' => 'active']);
    $other = Product::create(['sku' => 'SRCH-HOME-2', 'type' => 'simple', 'enabled' => true, 'show_on_home' => true, 'status' => 'active']);
    $hidden = Product::create(['sku' => 'SRCH-HIDDEN', 'type' => 'simple', 'enabled' => true, 'show_on_home' => false, 'status' => 'active']);

    $this->get('/products/'.$shown->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('products/show')
            ->missing('searchCategories')
            ->where('searchProducts', function ($rows) use ($shown, $other, $hidden) {
                $rows = collect($rows);
                $ids = $rows->pluck('id');

                expect($ids)->toContain($shown->id, $other->id)->not->toContain($hidden->id);
                expect(array_keys($rows->firstWhere('id', $other->id)))->toEqualCanonicalizing(['id', 'sku', 'name', 'brand', 'category']);

                return true;
            })
        );
});
