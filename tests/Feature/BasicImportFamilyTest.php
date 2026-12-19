<?php

use App\Models\AttributeFamily;
use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\Locale;
use App\Models\Role;
use App\Models\User;
use App\Services\ImportExport\BasicImportFamily;
use Illuminate\Support\Facades\DB;

/**
 * The products import's "แบบง่าย" (simple) mode family: the one marked on its edit page, else the
 * family most product groups are bound to — and a saved simple import follows it when it runs.
 */
function basicFamilyUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();

    return $user->fresh();
}

beforeEach(function () {
    $this->wide = AttributeFamily::create(['code' => 'bf_wide', 'name' => 'Wide']);
    $this->other = AttributeFamily::create(['code' => 'bf_other', 'name' => 'Other']);
    $root = Category::create(['code' => 'bfr', 'name' => 'Root']);
    foreach (['bfr01', 'bfr02'] as $code) {
        $leaf = Category::create(['code' => $code, 'name' => $code, 'parent_id' => $root->id]);
        DB::table('category_attribute_family')->insert(['category_id' => $leaf->id, 'family_id' => $this->wide->id]);
    }
});

it('uses the marked family, else the one most product groups are bound to', function () {
    expect(BasicImportFamily::current()->id)->toBe($this->wide->id);

    BasicImportFamily::mark($this->other);
    expect(BasicImportFamily::current()->id)->toBe($this->other->id)
        ->and(BasicImportFamily::summary()['marked'])->toBeTrue();

    // one marked family at a time
    BasicImportFamily::mark($this->wide);
    expect(AttributeFamily::where('is_import_basic', true)->pluck('id')->all())->toBe([$this->wide->id]);

    BasicImportFamily::unmark($this->wide);
    expect(BasicImportFamily::current()->id)->toBe($this->wide->id)
        ->and(BasicImportFamily::summary()['marked'])->toBeFalse();
});

it('lets a saved simple import follow the basic family when it runs, a detailed one keeps its families', function () {
    Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true])->forceFill(['enabled' => true])->save();
    $user = basicFamilyUser([['import_configs', 'create_import_configs']]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $base = ['type' => 'products', 'file_format' => 'xlsx', 'field_separator' => ',', 'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'source_locale' => 'th', 'allowed_errors' => 10];

    $this->post('/import-export/imports', $base + ['use_basic_family' => true, 'family_code' => 'bf_wide'])->assertSessionHasNoErrors();
    $this->post('/import-export/imports', $base + ['use_basic_family' => false, 'family_code' => 'bf_wide'])->assertSessionHasNoErrors();
    [$simple, $detailed] = ImportConfig::orderBy('id')->get()->all();
    expect($simple->use_basic_family)->toBeTrue()->and($detailed->use_basic_family)->toBeFalse();

    BasicImportFamily::mark($this->other);

    expect(BasicImportFamily::familyCodeFor($simple->fresh()))->toBe('bf_other')
        ->and(BasicImportFamily::familyCodeFor($detailed->fresh()))->toBe('bf_wide');
});

it('marks and unmarks the basic family from the family page, with the default-family permission', function () {
    $user = basicFamilyUser([['attribute_families', 'assign_default_family']]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->post("/catalog/attributeFamilies/{$this->other->id}/import-basic")->assertRedirect();
    expect($this->other->fresh()->is_import_basic)->toBeTruthy();

    $this->delete("/catalog/attributeFamilies/{$this->other->id}/import-basic")->assertRedirect();
    expect($this->other->fresh()->is_import_basic)->toBeFalsy();

    $nobody = basicFamilyUser([['attribute_families', 'list_attribute_families']]);
    $this->actingAs($nobody)->withSession(['permissions_version' => $nobody->permissions_version]);
    $this->post("/catalog/attributeFamilies/{$this->other->id}/import-basic")->assertForbidden();
});

it('tells the family list which family the simple import uses', function () {
    $user = basicFamilyUser([['attribute_families', 'list_attribute_families']]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->get('/catalog/attributeFamilies')->assertOk()
        ->assertInertia(fn ($page) => $page->where('importBasic', ['id' => $this->wide->id, 'marked' => false]));

    BasicImportFamily::mark($this->other);
    $this->get('/catalog/attributeFamilies')->assertOk()
        ->assertInertia(fn ($page) => $page->where('importBasic', ['id' => $this->other->id, 'marked' => true]));
});

it('lists the picked product groups not bound to the basic family, which block the detailed import', function () {
    $user = basicFamilyUser([['import_configs', 'list_import_configs']]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $root = Category::where('code', 'bfr')->first();
    $loose = Category::create(['code' => 'bfr03', 'name' => 'Loose', 'parent_id' => $root->id]);
    DB::table('category_attribute_family')->insert(['category_id' => $loose->id, 'family_id' => $this->other->id]);
    $bound = Category::where('code', 'bfr01')->first();

    $this->postJson('/import-export/imports/category-families', ['ids' => [$bound->id, $loose->id]])->assertOk()
        ->assertJsonPath('basic.code', 'bf_wide')
        ->assertJsonPath('missing_basic', [['id' => $loose->id, 'code' => 'bfr03', 'name' => 'Loose']])
        ->assertJsonCount(2, 'families');

    $this->postJson('/import-export/imports/category-families', ['ids' => [$bound->id]])->assertOk()
        ->assertJsonPath('missing_basic', []);
});
