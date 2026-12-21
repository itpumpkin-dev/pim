<?php

namespace App\Services;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class PermissionCatalog
{
    public function getCatalog(): array
    {
        $modules = [];
        $routes = Route::getRoutes();

        foreach ($routes as $route) {
            $middlewares = $route->gatherMiddleware();
            foreach ($middlewares as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $parts = explode(':', $middleware);
                    if (isset($parts[1])) {
                        $args = explode(',', $parts[1]);
                        if (count($args) === 2) {
                            $resource = $args[0];
                            $action = $args[1];

                            $module = 'System'; // Default
                            $uriParts = explode('/', ltrim($route->uri(), '/'));
                            if (count($uriParts) > 0 && ! empty($uriParts[0])) {
                                $module = $uriParts[0];
                            }

                            if (! isset($modules[$module])) {
                                $modules[$module] = [
                                    'label' => Str::headline($module),
                                    'resources' => [],
                                ];
                            }

                            if (! isset($modules[$module]['resources'][$resource])) {
                                $modules[$module]['resources'][$resource] = [
                                    'label' => Str::headline($resource),
                                    'actions' => [],
                                ];
                            }

                            if (! isset($modules[$module]['resources'][$resource]['actions'][$action])) {
                                $modules[$module]['resources'][$resource]['actions'][$action] = [
                                    'label' => Str::headline($action),
                                ];
                            }
                        }
                    }
                }
            }
        }

        $this->addControllerEnforcedPermissions($modules);
        $this->applyLabelOverrides($modules);

        return $modules;
    }

    /**
     * Readable names where the headline of the resource key doesn't say what
     * the user sees — e.g. marketplace_connections is the "Shopee Access
     * Token" menu page, so the Roles picker must be findable by that name.
     */
    private const LABEL_OVERRIDES = [
        'marketplace_connections' => [
            'label' => 'Marketplace Connections (Shopee / Lazada / TikTok Access Token, WooCommerce Connection)',
            'actions' => [
                'list_marketplace_connections' => 'View Shopee / Lazada / TikTok Access Token and WooCommerce Connection pages',
                'manage_marketplace_connections' => 'Manage app keys & connect / refresh / disconnect shops, WooCommerce API key',
            ],
        ],
        // split off products.list_products (2026_12_21_000001_split_marketplace_and_management_permissions)
        'marketplace' => [
            'label' => 'Marketplace (menu: Product Master, Product Matching, Category Mapping, Listing Sync, Push History, Export)',
            'actions' => [
                'list_marketplace' => 'View the Marketplace menu and its pages (changes there still need products: edit)',
            ],
        ],
        'management' => [
            'label' => 'Management (Catalog › Management hub page)',
            'actions' => [
                'view_management' => 'View the Management hub page (each tile keeps its own permission)',
            ],
        ],
    ];

    private function applyLabelOverrides(array &$modules): void
    {
        foreach ($modules as &$module) {
            foreach (self::LABEL_OVERRIDES as $resourceKey => $override) {
                if (! isset($module['resources'][$resourceKey])) {
                    continue;
                }
                $module['resources'][$resourceKey]['label'] = $override['label'];
                foreach ($override['actions'] as $actionKey => $label) {
                    if (isset($module['resources'][$resourceKey]['actions'][$actionKey])) {
                        $module['resources'][$resourceKey]['actions'][$actionKey]['label'] = $label;
                    }
                }
            }
        }
        unset($module);
    }

    /**
     * Permissions that are enforced inside a controller rather than by route
     * `permission:` middleware, so the route scan above can't discover them.
     *
     * `users.edit_users`: the user edit routes deliberately carry no
     * middleware so a user can always reach their own account (Settings);
     * UserController gates editing *someone else's* account on this
     * permission. Declared here so it still appears in the Roles picker and
     * gets granted to Administrator by `permissions:sync`.
     *
     * `work_grids.manage_work_grids` / `edit_work_status` / `edit_work_data`: Can
     * manage on every work grid, and the default Can edit (status / field values) on
     * a grid without Advanced permissions — checked by WorkGridService, not a route.
     *
     * `{resource}.edit_code`: renaming a record's code rides on that
     * resource's regular update route; the controller only accepts a changed
     * code from users holding this permission (see CodeRenameGuard).
     */
    private function addControllerEnforcedPermissions(array &$modules): void
    {
        $extra = [
            'system' => [
                'users' => ['edit_users'],
                'user_groups' => ['edit_code'],
                'roles' => ['edit_code'],
            ],
            'catalog' => [
                'attribute_families' => ['edit_code'],
                'attribute_groups' => ['edit_code'],
                'attributes' => ['edit_code'],
                'categories' => ['edit_code'],
                'subcategories' => ['edit_code'],
                'product_groups' => ['edit_code'],
                'category_fields' => ['edit_code'],
                'channels' => ['edit_code'],
                'sales_platforms' => ['edit_code'],
                'vendor_payment_types' => ['edit_code'],
                'vendor_business_types' => ['edit_code'],
                // the routes only need list_work_grids; WorkGridService checks these
                'work_grids' => ['manage_work_grids', 'edit_work_status', 'edit_work_data'],
            ],
            'import-export' => [
                'import_configs' => ['edit_code'],
                'export_configs' => ['edit_code'],
            ],
        ];

        foreach ($extra as $module => $resources) {
            $modules[$module]['label'] ??= Str::headline($module);
            $modules[$module]['resources'] ??= [];

            foreach ($resources as $resource => $actions) {
                $modules[$module]['resources'][$resource]['label'] ??= Str::headline($resource);
                $modules[$module]['resources'][$resource]['actions'] ??= [];

                foreach ($actions as $action) {
                    $modules[$module]['resources'][$resource]['actions'][$action] ??= [
                        'label' => Str::headline($action),
                    ];
                }
            }
        }
    }
}
