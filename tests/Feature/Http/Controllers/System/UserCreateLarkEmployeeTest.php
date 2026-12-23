<?php

use App\Http\Controllers\System\UserController;
use App\Http\Requests\System\StoreUserRequest;
use App\Models\Department;
use App\Models\JobPosition;
use App\Models\User;
use App\Services\Lark\LarkEmployeeDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Create-user dialog: "ดึงข้อมูล" looks the employee up in the Lark Base HR
 * table by PRS_NO (UserController::larkEmployee()), and Department / Job
 * position are now free text resolved to the master tables by name on store().
 */
function uclController(): UserController
{
    return app(UserController::class);
}

function uclLookup(string $employeeId): JsonResponse
{
    return uclController()->larkEmployee(
        Request::create('/system/user/lark-employee', 'GET', ['employee_id' => $employeeId]),
        app(LarkEmployeeDirectory::class),
    );
}

function uclFakeLark(array $items, ?array $authResponse = null): void
{
    config()->set('services.lark', [
        'base_url' => 'https://lark.test/open-apis',
        'app_id' => 'cli_test',
        'app_secret' => 'secret',
        'employee_app_token' => 'app_token',
        'employee_table_id' => 'tbl_test',
    ]);
    Cache::forget('lark.tenant_access_token');

    Http::fake([
        'lark.test/open-apis/auth/*' => Http::response($authResponse ?? ['code' => 0, 'tenant_access_token' => 't-abc', 'expire' => 7200]),
        'lark.test/open-apis/bitable/*' => Http::response(['code' => 0, 'data' => ['items' => $items, 'total' => count($items)]]),
    ]);
}

test('lark-employee maps the HR record (search API rich-text cells included) onto the form fields', function () {
    uclFakeLark([[
        'fields' => [
            'PRS_NO' => [['type' => 'text', 'text' => '36005']],
            'EMP_NAME' => [['type' => 'text', 'text' => 'ภิญโย']],
            'EMP_SURNME' => 'พลเยี่ยม',
            'EMP_EMAIL' => 'pinyo@example.com',
            'PRO_DEPT' => 'แผนกขาย  กทม.',
            'JBT_THAIDESC' => 'พนักงานขาย (กทม.)',
        ],
    ]]);

    $response = uclLookup('36005');

    expect($response->status())->toBe(200);
    expect($response->getData(true))->toBe(['employee' => [
        'employee_id' => '36005',
        'first_name' => 'ภิญโย',
        'last_name' => 'พลเยี่ยม',
        'email' => 'pinyo@example.com',
        'department' => 'แผนกขาย กทม.',
        'job_position' => 'พนักงานขาย (กทม.)',
        'has_photo' => false,
        'lark_employee_id' => null,
        'lark_enterprise_email' => null,
        'lark_lookup' => 'not_configured',
    ]]);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/records/search')
        && $request->hasHeader('Authorization', 'Bearer t-abc')
        && ($request['filter']['conditions'][0] ?? null) === ['field_name' => 'PRS_NO', 'operator' => 'is', 'value' => ['36005']]);
});

test('lark-employee returns 404 when no employee has that PRS_NO', function () {
    uclFakeLark([]);

    expect(uclLookup('99999')->status())->toBe(404);
});

test('lark-employee returns 502 with Lark\'s message when authentication is rejected', function () {
    uclFakeLark([], ['code' => 10003, 'msg' => 'invalid param']);

    $response = uclLookup('36005');

    expect($response->status())->toBe(502);
    expect($response->getData(true)['message'])->toContain('invalid param');
});

test('store() links department / job position by name, reusing an existing one and creating a missing one', function () {
    $existing = Department::create(['name' => 'แผนกขาย กทม.', 'enabled' => true]);

    $request = StoreUserRequest::create('/system/user', 'POST', [
        'username' => 'ucl_'.uniqid(),
        'employee_id' => 'UCL'.uniqid(),
        'password' => 'Str0ng!Passw0rd#2026',
        'password_confirmation' => 'Str0ng!Passw0rd#2026',
        'first_name' => 'ภิญโย',
        'last_name' => 'พลเยี่ยม',
        'email' => 'ucl'.uniqid().'@example.com',
        'department_name' => '  แผนกขาย   กทม. ',
        'job_position_name' => 'พนักงานขาย (กทม.) UCL',
    ]);
    $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

    uclController()->store($request, app(LarkEmployeeDirectory::class));

    $created = User::where('first_name', 'ภิญโย')->latest('id')->first();
    expect($created->department_id)->toBe($existing->id);
    expect(Department::where('name', 'แผนกขาย กทม.')->count())->toBe(1);
    expect(JobPosition::find($created->job_position_id)?->name)->toBe('พนักงานขาย (กทม.) UCL');
});

function uclStoreRequest(array $overrides = []): StoreUserRequest
{
    $request = StoreUserRequest::create('/system/user', 'POST', array_merge([
        'username' => 'ucl_'.uniqid(),
        'employee_id' => '36001',
        'password' => 'Str0ng!Passw0rd#2026',
        'password_confirmation' => 'Str0ng!Passw0rd#2026',
        'first_name' => 'UclPhoto',
        'last_name' => 'Test',
        'email' => 'ucl'.uniqid().'@example.com',
    ], $overrides));
    $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

    return $request;
}

function uclFakeLarkWithPhoto(int $photoStatus = 200): void
{
    $image = imagecreatetruecolor(1200, 800);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();

    uclFakeLark([[
        'fields' => [
            'PRS_NO' => '36001',
            'EMP_NAME' => 'สมชาย',
            'EMP_PHOTO' => [[
                'file_token' => 'tok123',
                'name' => '36001.jpg',
                'type' => 'image/jpeg',
                'url' => 'https://lark.test/open-apis/drive/v1/medias/tok123/download?extra=perm',
            ]],
        ],
    ]]);
    Http::fake(['lark.test/open-apis/drive/*' => Http::response($photoStatus === 200 ? $jpeg : 'nope', $photoStatus, ['Content-Type' => 'image/jpeg'])]);
}

test('store() saves the HR photo, downscaled, as the avatar when use_lark_photo is ticked', function () {
    Storage::fake('public');
    uclFakeLarkWithPhoto();

    expect(uclLookup('36001')->getData(true)['employee']['has_photo'])->toBeTrue();

    uclController()->store(uclStoreRequest(['use_lark_photo' => true]), app(LarkEmployeeDirectory::class));

    $user = User::where('first_name', 'UclPhoto')->latest('id')->first();
    expect($user->avatar_path)->toStartWith('avatars/');
    Storage::disk('public')->assertExists($user->avatar_path);

    [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($user->avatar_path));
    expect([$width, $height])->toBe([512, 341]);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/drive/v1/medias/tok123/download?extra=perm')
        && $request->hasHeader('Authorization', 'Bearer t-abc'));
});

test('store() skips the photo when use_lark_photo is not ticked', function () {
    Storage::fake('public');
    uclFakeLarkWithPhoto();

    uclController()->store(uclStoreRequest(), app(LarkEmployeeDirectory::class));

    expect(User::where('first_name', 'UclPhoto')->latest('id')->first()->avatar_path)->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/drive/'));
});

test('store() still creates the user when the photo download fails', function () {
    Storage::fake('public');
    uclFakeLarkWithPhoto(500);

    $response = uclController()->store(uclStoreRequest(['use_lark_photo' => true]), app(LarkEmployeeDirectory::class));

    $user = User::where('first_name', 'UclPhoto')->latest('id')->first();
    expect($user)->not->toBeNull();
    expect($user->avatar_path)->toBeNull();
    expect($response->getSession()?->get('warning') ?? session('warning'))->toContain('photo');
});

function uclStoreRequestWithFile(array $overrides, \Illuminate\Http\UploadedFile $file): StoreUserRequest
{
    $request = StoreUserRequest::create('/system/user', 'POST', array_merge([
        'username' => 'ucl_'.uniqid(),
        'employee_id' => '36001',
        'password' => 'Str0ng!Passw0rd#2026',
        'password_confirmation' => 'Str0ng!Passw0rd#2026',
        'first_name' => 'UclPhoto',
        'last_name' => 'Test',
        'email' => 'ucl'.uniqid().'@example.com',
    ], $overrides), [], ['avatar' => $file]);
    $request->setContainer(app())->setRedirector(app('redirect'))->validateResolved();

    return $request;
}

test('store() saves an uploaded avatar, and it wins over the HR photo', function () {
    Storage::fake('public');
    uclFakeLarkWithPhoto();

    $request = uclStoreRequestWithFile(['use_lark_photo' => true], \Illuminate\Http\UploadedFile::fake()->image('me.png', 300, 300));
    uclController()->store($request, app(LarkEmployeeDirectory::class));

    $user = User::where('first_name', 'UclPhoto')->latest('id')->first();
    expect($user->avatar_path)->toStartWith('avatars/')->toEndWith('.png');
    Storage::disk('public')->assertExists($user->avatar_path);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/drive/'));
});

test('store() rejects an uploaded avatar over 2MB', function () {
    Storage::fake('public');

    uclStoreRequestWithFile([], \Illuminate\Http\UploadedFile::fake()->image('big.jpg')->size(3000));
})->throws(\Illuminate\Validation\ValidationException::class);

/**
 * The second Lark app (LARK_APP_ID_EMP) finds the employee in Lark's directory by name:
 * the first name and the last name are each searched, and the one open_id in both is kept.
 *
 * @param  array<string, list<string>|int>  $byQuery  query => open_ids found, or an error code
 * @param  array<string, string>  $emails  open_id => its enterprise email (else "<id>@lark.test")
 */
function uclFakeLarkDirectory(array $byQuery, array $emails = [], string $hrEmail = 'p@example.com', string $hrFirstName = 'ปริญญา'): void
{
    config()->set('services.lark', [
        'base_url' => 'https://lark.test/open-apis',
        'app_id' => 'cli_test',
        'app_secret' => 'secret',
        'employee_app_token' => 'app_token',
        'employee_table_id' => 'tbl_test',
        'directory_app_id' => 'cli_emp',
        'directory_app_secret' => 'emp_secret',
    ]);
    Cache::forget('lark.tenant_access_token');
    Cache::forget('lark.directory_tenant_access_token');

    Http::fake([
        // one auth URL, two apps: each gets its own token
        'lark.test/open-apis/auth/*' => fn ($request) => Http::response([
            'code' => 0,
            'tenant_access_token' => $request['app_id'] === 'cli_emp' ? 't-emp' : 't-abc',
            'expire' => 7200,
        ]),
        'lark.test/open-apis/bitable/*' => Http::response(['code' => 0, 'data' => ['items' => [[
            'fields' => ['PRS_NO' => '68263', 'EMP_NAME' => $hrFirstName, 'EMP_SURNME' => 'น้ำแก้ว', 'EMP_EMAIL' => $hrEmail],
        ]], 'total' => 1]]),
        'lark.test/open-apis/directory/*' => function ($request) use ($byQuery, $emails) {
            $found = $byQuery[$request['query']] ?? [];
            if (is_int($found)) {
                return Http::response(['code' => $found, 'msg' => 'no permission']);
            }

            return Http::response(['code' => 0, 'data' => [
                'employees' => array_map(fn ($id) => ['base_info' => [
                    'employee_id' => $id,
                    'email' => 'personal.'.$id.'@example.com',
                    'enterprise_email' => $emails[$id] ?? "{$id}@lark.test",
                ]], $found),
                'page_response' => ['has_more' => false],
            ]]);
        },
    ]);
}

test('lark-employee finds the Lark id: the one open_id both the first and the last name find', function () {
    uclFakeLarkDirectory([
        'ปริญญา' => ['ou_aaa', 'ou_target'],
        'น้ำแก้ว' => ['ou_target', 'ou_bbb'],
    ]);

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBe('ou_target');
    expect($employee['lark_enterprise_email'])->toBe('ou_target@lark.test');
    expect($employee['lark_lookup'])->toBe('found');
    expect($employee['first_name'])->toBe('ปริญญา');

    // searched with the directory app's own token, never the Base app's
    Http::assertSent(fn ($r) => str_contains($r->url(), '/directory/v1/employees/search')
        && $r->hasHeader('Authorization', 'Bearer t-emp')
        && in_array('base_info.enterprise_email', $r['required_fields'], true));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/directory/') && $r->hasHeader('Authorization', 'Bearer t-abc'));
});

test('lark-employee keeps no Lark id when two people share the name, or nobody has it', function (array $byQuery) {
    uclFakeLarkDirectory($byQuery);

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBeNull();
    expect($employee['lark_lookup'])->toBe('not_found');
})->with([
    'two of that name' => [['ปริญญา' => ['ou_a', 'ou_b'], 'น้ำแก้ว' => ['ou_a', 'ou_b']]],
    'no one' => [['ปริญญา' => [], 'น้ำแก้ว' => ['ou_a']]],
]);

test('lark-employee still returns the HR data when the directory search fails', function () {
    uclFakeLarkDirectory(['ปริญญา' => 99991672]);

    $response = uclLookup('68263');

    expect($response->status())->toBe(200);
    $employee = $response->getData(true)['employee'];
    expect($employee['email'])->toBe('p@example.com');
    expect($employee['lark_employee_id'])->toBeNull();
    expect($employee['lark_lookup'])->toBe('failed');
});

test('store() saves the Lark id the lookup found', function () {
    uclController()->store(uclStoreRequest(['lark_employee_id' => 'ou_e4f5e08ed3cfa5b4']), app(LarkEmployeeDirectory::class));

    expect(User::where('first_name', 'UclPhoto')->latest('id')->first()->lark_employee_id)->toBe('ou_e4f5e08ed3cfa5b4');
});

test('store() rejects a Lark id that is not an open_id', function () {
    uclStoreRequest(['lark_employee_id' => '68263']);
})->throws(\Illuminate\Validation\ValidationException::class);

test('lark-employee finds the employee by the HR email first, among two of that name too', function () {
    uclFakeLarkDirectory(
        // the HR email finds both namesakes (a search is fuzzy): the one with that email is kept
        ['p@example.com' => ['ou_a', 'ou_b'], 'ปริญญา' => ['ou_a', 'ou_b'], 'น้ำแก้ว' => ['ou_a', 'ou_b']],
        ['ou_a' => 'other@lark.test', 'ou_b' => 'P@Example.com'],
    );

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBe('ou_b');
    expect($employee['lark_enterprise_email'])->toBe('P@Example.com');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/directory/') && $r['query'] === 'ปริญญา');
});

test('lark-employee falls back to the name when the HR email is not in Lark', function () {
    uclFakeLarkDirectory(['ปริญญา' => ['ou_target'], 'น้ำแก้ว' => ['ou_target']], [], 'personal@gmail.test');

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBe('ou_target');
    expect($employee['lark_enterprise_email'])->toBe('ou_target@lark.test');
});

test('store() saves the Lark enterprise email, and rejects one that is not an email', function () {
    uclController()->store(uclStoreRequest(['lark_employee_id' => 'ou_abc', 'lark_enterprise_email' => 'p@lark.test']), app(LarkEmployeeDirectory::class));

    expect(User::where('first_name', 'UclPhoto')->latest('id')->first()->lark_enterprise_email)->toBe('p@lark.test');
    expect(fn () => uclStoreRequest(['lark_enterprise_email' => 'not-an-email']))->toThrow(\Illuminate\Validation\ValidationException::class);
});

test('lark-employee falls back to the name when Lark refuses the email search', function () {
    uclFakeLarkDirectory(['p@example.com' => 2220001, 'ปริญญา' => ['ou_target'], 'น้ำแก้ว' => ['ou_target']]);

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBe('ou_target');
    expect($employee['lark_lookup'])->toBe('found');
});

test('lark-employee searches each word of a name with spaces (a query with a space is refused)', function () {
    uclFakeLarkDirectory(
        ['ปริญญา' => ['ou_target', 'ou_x'], 'น้ำแก้ว' => ['ou_target', 'ou_x'], 'วิว' => ['ou_target']],
        hrEmail: 'personal@gmail.test',
        hrFirstName: 'วิว  ปริญญา',
    );

    $employee = uclLookup('68263')->getData(true)['employee'];

    expect($employee['lark_employee_id'])->toBe('ou_target');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/directory/') && str_contains((string) $r['query'], ' '));
});

test('lark-employee still returns the HR data when Lark\'s directory cannot be reached', function () {
    uclFakeLarkDirectory(['p@example.com' => -1]);
    // after the fake's stubs: replace the directory stub with one that can't connect
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'lark.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 't-abc', 'expire' => 7200]),
        'lark.test/open-apis/bitable/*' => Http::response(['code' => 0, 'data' => ['items' => [['fields' => ['PRS_NO' => '68263', 'EMP_NAME' => 'ปริญญา']]], 'total' => 1]]),
        'lark.test/open-apis/directory/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'),
    ]);

    $response = uclLookup('68263');

    expect($response->status())->toBe(200);
    expect($response->getData(true)['employee']['lark_lookup'])->toBe('failed');
});
