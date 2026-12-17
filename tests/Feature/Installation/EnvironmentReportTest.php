<?php

declare(strict_types=1);

use App\Enums\UserStatus;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\Installation\Check;
use App\Support\Installation\EnvironmentReport;
use App\Support\Installation\PublicFiles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TemporaryInstallation;

/**
 * Deja el entorno como si fuera una instalación bien hecha.
 */
function productionEnvironment(): void
{
    config()->set('app.env', 'production');
    config()->set('app.debug', false);
    config()->set('app.url', 'https://blog.tucliente.com');
    config()->set('mail.default', 'smtp');
    config()->set('mail.from.address', 'blog@tucliente.com');
    config()->set('api.require_key', true);
    config()->set('queue.default', 'sync');
    config()->set('security.hsts.enabled', true);
    config()->set('session.driver', 'database');
    config()->set('session.secure', true);
    config()->set('session.encrypt', true);
    config()->set('cache.default', 'database');
    config()->set('logging.channels.single.level', 'warning');

    // Con los archivos públicos en su sitio, en una carpeta temporal.
    $installation = test()->installation ??= new TemporaryInstallation;
    app(PublicFiles::class)->publish($installation->build());
}

afterEach(function (): void {
    $this->installation?->remove();
});

beforeEach(function (): void {
    $this->installation = null;
    $this->seed(RolesAndPermissionsSeeder::class);
    User::factory()->superAdmin()->create();
});

/*
|--------------------------------------------------------------------------
| Lo que impide abrir al público
|--------------------------------------------------------------------------
*/

it('da por buena una instalación bien configurada', function (): void {
    productionEnvironment();

    $checks = app(EnvironmentReport::class)->run();
    $errors = array_filter($checks, fn (Check $check): bool => $check->isError());

    expect($errors)->toBe([]);
});

it('avisa de que la depuración está activa', function (): void {
    productionEnvironment();
    config()->set('app.debug', true);

    expect(check(app(EnvironmentReport::class)->run(), 'Depuración')->isError())->toBeTrue();
});

it('avisa de que el entorno no es producción', function (): void {
    productionEnvironment();
    config()->set('app.env', 'local');

    expect(check(app(EnvironmentReport::class)->run(), 'Entorno')->isError())->toBeTrue();
});

it('avisa de que la dirección todavía es local', function (string $url): void {
    productionEnvironment();
    config()->set('app.url', $url);

    $check = check(app(EnvironmentReport::class)->run(), 'Dirección');

    expect($check->isError())->toBeTrue()
        ->and($check->fix)->toContain('subdominio real');
})->with([
    'localhost' => 'http://localhost:8000',
    'dominio .test' => 'http://blog.test',
]);

it('avisa si la dirección no usa HTTPS', function (): void {
    productionEnvironment();
    config()->set('app.url', 'http://blog.tucliente.com');

    expect(check(app(EnvironmentReport::class)->run(), 'Dirección')->isWarning())->toBeTrue();
});

it('avisa de que el correo no se envía', function (string $mailer): void {
    productionEnvironment();
    config()->set('mail.default', $mailer);

    $check = check(app(EnvironmentReport::class)->run(), 'Correo');

    expect($check->isError())->toBeTrue()
        ->and($check->fix)->toContain('recuperarla');
})->with(['log', 'array', 'null']);

it('avisa de un remitente que no parece real', function (): void {
    productionEnvironment();
    config()->set('mail.from.address', 'no-reply@panel-blogs.local');

    expect(check(app(EnvironmentReport::class)->run(), 'Correo')->isWarning())->toBeTrue();
});

it('avisa de que no hay ningún superadministrador activo', function (): void {
    productionEnvironment();

    User::query()->update(['status' => UserStatus::Suspended->value]);

    $check = check(app(EnvironmentReport::class)->run(), 'Superadministrador');

    expect($check->isError())->toBeTrue()
        ->and($check->fix)->toContain('panel:crear-superadmin');
});

/*
|--------------------------------------------------------------------------
| Avisos
|--------------------------------------------------------------------------
*/

it('avisa de que la API está abierta sin clave', function (): void {
    productionEnvironment();
    config()->set('api.require_key', false);

    expect(check(app(EnvironmentReport::class)->run(), 'API')->isWarning())->toBeTrue();
});

it('avisa de que las colas necesitarían un worker', function (): void {
    productionEnvironment();
    config()->set('queue.default', 'database');

    $check = check(app(EnvironmentReport::class)->run(), 'Colas');

    expect($check->isWarning())->toBeTrue()
        ->and($check->fix)->toContain('sync');
});

it('avisa de contraseñas provisionales sin cambiar', function (): void {
    productionEnvironment();

    User::factory()->editor()->create(['must_change_password' => true]);

    expect(check(app(EnvironmentReport::class)->run(), 'Contraseñas')->isWarning())->toBeTrue();
});

it('no avisa de HSTS si el sitio no va por HTTPS', function (): void {
    productionEnvironment();
    config()->set('app.url', 'http://blog.tucliente.com');
    config()->set('security.hsts.enabled', false);

    $names = array_map(fn (Check $check): string => $check->name, app(EnvironmentReport::class)->run());

    expect($names)->not->toContain('HSTS');
});

/*
|--------------------------------------------------------------------------
| Comprobaciones que siempre se hacen
|--------------------------------------------------------------------------
*/

it('comprueba la base de datos, la hora y las migraciones', function (): void {
    productionEnvironment();

    $checks = app(EnvironmentReport::class)->run();

    expect(check($checks, 'Base de datos')->isError())->toBeFalse()
        ->and(check($checks, 'Hora')->isError())->toBeFalse()
        ->and(check($checks, 'Migraciones')->isError())->toBeFalse();
});

it('comprueba que se puede escribir donde hace falta', function (): void {
    productionEnvironment();

    $checks = app(EnvironmentReport::class)->run();

    expect(check($checks, 'Permisos storage')->isError())->toBeFalse()
        ->and(check($checks, 'Biblioteca')->isError())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| El comando
|--------------------------------------------------------------------------
*/

it('el comando falla mientras quede algo por resolver', function (): void {
    config()->set('app.debug', true);

    $this->artisan('panel:comprobar')->assertFailed();
});

it('el comando pasa cuando todo está en orden', function (): void {
    productionEnvironment();

    $this->artisan('panel:comprobar')->assertSuccessful();
});

it('el comando explica cómo resolver cada problema', function (): void {
    config()->set('mail.default', 'log');

    $this->artisan('panel:comprobar')
        ->expectsOutputToContain('Configura el SMTP')
        ->assertFailed();
});

/*
|--------------------------------------------------------------------------
| Tipos polimórficos
|--------------------------------------------------------------------------
*/

it('da por buenos los tipos polimórficos cuando todos son alias', function (): void {
    productionEnvironment();

    expect(check(app(EnvironmentReport::class)->run(), 'Tipos polimórficos')->isError())->toBeFalse();
});

it('avisa de una columna polimórfica que guarda el nombre de una clase', function (): void {
    productionEnvironment();

    // Así quedaban las filas antes de pasar a alias. Una de estas no da ningún
    // error: simplemente deja de encontrarse, y el rol de una cuenta se
    // evapora en silencio.
    DB::table('activity_logs')->insert([
        'user_id' => null,
        'subject_type' => 'App\Models\Article',
        'subject_id' => 1,
        'event' => 'updated',
        'description' => 'Con el tipo antiguo',
        'ip_address' => '10.0.0.1',
        'created_at' => now(),
    ]);

    $check = check(app(EnvironmentReport::class)->run(), 'Tipos polimórficos');

    expect($check->isError())->toBeTrue()
        ->and($check->message)->toContain('App\Models\Article');
});

it('avisa también de las tablas de roles y permisos', function (): void {
    productionEnvironment();

    DB::table('model_has_roles')
        ->where('model_type', (new User)->getMorphClass())
        ->update(['model_type' => 'App\Models\User']);

    expect(check(app(EnvironmentReport::class)->run(), 'Tipos polimórficos')->isError())->toBeTrue();
});

it('no confunde el contenido de un módulo desactivado con un error', function (string $module, string $alias): void {
    requiresModule($module);
    productionEnvironment();

    DB::table('activity_logs')->insert([
        'user_id' => null,
        'subject_type' => $alias,
        'subject_id' => 1,
        'event' => 'updated',
        'description' => 'De cuando estaba encendido',
        'ip_address' => '10.0.0.1',
        'created_at' => now(),
    ]);

    onlyModules([]);

    expect(check(app(EnvironmentReport::class)->run(), 'Tipos polimórficos')->isError())->toBeFalse();

    $this->artisan('panel:comprobar')->assertSuccessful();

    // Un alias que no es de nadie sigue siendo un error, con módulos o sin ellos.
    DB::table('activity_logs')->update(['subject_type' => 'modulo_borrado']);

    expect(check(app(EnvironmentReport::class)->run(), 'Tipos polimórficos')->message)->toContain('modulo_borrado');
})->with([
    'blog' => ['blog', 'blog.article'],
    'catálogo' => ['catalogo', 'catalogo.product'],
    'tienda' => ['tienda', 'tienda.promotion'],
]);

/*
|--------------------------------------------------------------------------
| Migraciones pendientes
|--------------------------------------------------------------------------
|
| Antes se contaban: filas de la tabla contra archivos del núcleo. Con módulos
| activos sobraban filas y la comprobación salía bien aunque faltaran.
|
*/

/**
 * Finge que unas migraciones todavía no se han aplicado.
 */
function forgetMigrations(string $pattern): void
{
    expect(DB::table('migrations')->where('migration', 'like', $pattern)->delete())->toBeGreaterThan(0);
}

/**
 * Deja solo los módulos indicados, como si los demás estuvieran apagados desde
 * el arranque: ni el registro ni el migrador saben de ellos.
 *
 * @param  list<string>  $keys
 */
function onlyModules(array $keys): void
{
    config()->set('modules.enabled', $keys);
    app()->forgetInstance(ModuleRegistry::class);

    $migrator = new Migrator(app('migration.repository'), app('db'), app('files'), app('events'));

    foreach ($keys as $key) {
        $migrator->path(app(ModuleRegistry::class)->path($key, 'Database/Migrations'));
    }

    app()->instance('migrator', $migrator);
}

it('detecta una migración del núcleo sin aplicar aunque haya módulos activos', function (): void {
    forgetMigrations('%create_module_settings_table');

    $check = check(app(EnvironmentReport::class)->run(), 'Migraciones');

    expect($check->isError())->toBeTrue()
        ->and($check->message)->toContain('1 sin aplicar')
        ->and($check->message)->toContain('create_module_settings_table');
});

it('detecta las migraciones sin aplicar de cada módulo activo', function (string $module, string $migration): void {
    requiresModule($module);
    forgetMigrations('%'.$migration);

    $check = check(app(EnvironmentReport::class)->run(), 'Migraciones');

    expect($check->isError())->toBeTrue()
        ->and($check->message)->toContain($migration);

    $this->artisan('panel:comprobar')->assertFailed();
})->with([
    'blog' => ['blog', 'create_article_related_table'],
    'catálogo' => ['catalogo', 'add_availability_and_sale_price_to_products'],
    'tienda' => ['tienda', 'create_shop_promotions_table'],
]);

it('avisa, sin dar error, de un módulo apagado que se quedó a medias', function (): void {
    requiresModule('tienda');
    forgetMigrations('%create_shop_promotions_table');
    onlyModules(['blog']);

    $checks = app(EnvironmentReport::class)->run();
    $module = check($checks, 'Módulo tienda');

    expect(check($checks, 'Migraciones')->isError())->toBeFalse()
        ->and($module->isWarning())->toBeTrue()
        ->and($module->message)->toContain('create_shop_promotions_table')
        ->and($module->fix)->toContain('modules/Tienda/Database/Migrations');
});

it('no menciona un módulo que nunca se ha instalado', function (): void {
    requiresModule('tienda');
    forgetMigrations('%_create_shop_%');
    onlyModules(['blog']);

    $checks = app(EnvironmentReport::class)->run();

    expect(check($checks, 'Migraciones')->isError())->toBeFalse()
        ->and(array_filter($checks, fn (Check $check): bool => $check->name === 'Módulo tienda'))->toBe([]);
});

it('con todas aplicadas no hay avisos de ningún módulo, activo o no', function (): void {
    onlyModules([]);

    $checks = app(EnvironmentReport::class)->run();

    expect(check($checks, 'Migraciones')->isError())->toBeFalse()
        ->and(array_filter($checks, fn (Check $check): bool => str_starts_with($check->name, 'Módulo ')))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Carpeta pública y frontend
|--------------------------------------------------------------------------
*/

it('da error si la carpeta pública contiene el proyecto', function (): void {
    productionEnvironment();
    app()->usePublicPath(base_path());

    expect(check(app(EnvironmentReport::class)->run(), 'Carpeta pública')->isError())->toBeTrue();
});

it('comprueba que el index.php lleva a este proyecto', function (?string $contents, string $level): void {
    productionEnvironment();

    $contents === null
        ? unlink(public_path('index.php'))
        : file_put_contents(public_path('index.php'), $contents);

    expect(check(app(EnvironmentReport::class)->run(), 'Carpeta pública')->level)->toBe($level);
})->with([
    'no está' => [null, 'error'],
    'lleva a otro proyecto' => ['<?php // '.PublicFiles::INDEX_MARK.' /otro/sitio', 'error'],
    'hecho a mano' => ['<?php require "/ruta/bootstrap/app.php";', 'warning'],
    'el generado' => [fn () => PublicFiles::indexContents(), 'ok'],
]);

it('da error si falta la compilación del frontend o está a medias', function (string $file): void {
    productionEnvironment();
    unlink(public_path('build/'.$file));

    $check = check(app(EnvironmentReport::class)->run(), 'Frontend');

    expect($check->isError())->toBeTrue()
        ->and($check->fix)->toContain('npm run build');
})->with(['manifest.json', 'assets/app-a1.js']);

it('da error si quedó el archivo del servidor de desarrollo', function (): void {
    productionEnvironment();
    File::put(public_path('hot'), 'http://localhost:5173');

    expect(check(app(EnvironmentReport::class)->run(), 'Frontend')->message)->toContain('servidor de desarrollo');
});

it('da error si las imágenes se guardan donde la web no las ve', function (): void {
    productionEnvironment();

    $elsewhere = $this->installation->root.'/otra-carpeta';
    File::ensureDirectoryExists($elsewhere);
    config()->set('filesystems.disks.public.root', $elsewhere);
    Storage::forgetDisk('public');

    expect(check(app(EnvironmentReport::class)->run(), 'Biblioteca')->isError())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Seguridad
|--------------------------------------------------------------------------
*/

it('avisa, sin impedir el despliegue, de un ajuste que protege poco', function (string $setting, mixed $value, string $name): void {
    productionEnvironment();
    config()->set($setting, $value);

    expect(check(app(EnvironmentReport::class)->run(), $name)->isWarning())->toBeTrue();
})->with([
    'cookie sin cifrar' => ['session.secure', false, 'Cookie de sesión'],
    'cookie al alcance de scripts' => ['session.http_only', false, 'Cookie de sesión'],
    'cookie para otras webs' => ['session.same_site', 'none', 'Cookie de sesión'],
    'sesiones sin cifrar' => ['session.encrypt', false, 'Sesiones'],
    'sin política de contenido' => ['security.csp.mode', 'off', 'Política de contenido'],
    'política mal escrita' => ['security.csp.mode', 'enforced', 'SECURITY_CSP'],
    'registro de depuración' => ['logging.channels.single.level', 'debug', 'Registro'],
    'comodín en la API' => ['api.allowed_origins', ['*'], 'Orígenes de la API'],
    'origen sin cifrar' => ['api.allowed_origins', ['http://www.cliente.com'], 'Orígenes de la API'],
    'caché que no guarda' => ['cache.default', 'array', 'Caché'],
]);

it('da error si las sesiones no se guardan en ningún sitio', function (): void {
    productionEnvironment();
    config()->set('session.driver', 'array');

    expect(check(app(EnvironmentReport::class)->run(), 'Sesiones')->isError())->toBeTrue();
});

it('la política de contenido vale activa y en observación', function (string $mode): void {
    productionEnvironment();
    config()->set('security.csp.mode', $mode);

    expect(check(app(EnvironmentReport::class)->run(), 'Política de contenido')->level)->toBe('ok');
})->with(['report-only', 'enforce']);

it('avisa si no cabe la imagen más grande que admite el panel', function (): void {
    productionEnvironment();
    config()->set('media.images.library.max_kilobytes', 1024 * 1024 * 50);

    $check = check(app(EnvironmentReport::class)->run(), 'Subidas');

    expect($check->isWarning())->toBeTrue()
        ->and($check->message)->toContain('upload_max_filesize');
});

it('en un despliegue solo mira lo imprescindible', function (): void {
    productionEnvironment();

    // Cosas por configurar que no impiden que la actualización funcione.
    config()->set('mail.default', 'log');
    config()->set('app.env', 'local');
    config()->set('session.secure', false);

    $this->artisan('panel:comprobar')->assertFailed();
    $this->artisan('panel:comprobar --despliegue')->assertSuccessful();

    // Y cosas que sí.
    unlink(public_path('build/manifest.json'));

    $this->artisan('panel:comprobar --despliegue')->assertFailed();
});
