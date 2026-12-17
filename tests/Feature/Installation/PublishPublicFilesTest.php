<?php

declare(strict_types=1);

use App\Models\Setting;
use App\Support\Installation\BuildManifest;
use App\Support\Installation\PublicDirectory;
use App\Support\Installation\PublicFiles;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TemporaryInstallation;

/**
 * Publicar en una carpeta que está fuera del proyecto.
 */
beforeEach(function (): void {
    $this->installation = new TemporaryInstallation;
    $this->root = $this->installation->root;
    $this->build = $this->installation->build();
    $this->publish = fn (array $options = []) => $this->artisan(
        'panel:publicar',
        $options + ['--compilacion' => $this->build],
    );
});

afterEach(function (): void {
    $this->installation->remove();
});

/**
 * Fecha de cada archivo publicado, para saber si se ha vuelto a escribir.
 *
 * @return array<string, int>
 */
function publishedTimes(): array
{
    clearstatcache();
    $times = [];

    foreach (File::allFiles(public_path(), true) as $file) {
        $times[$file->getRelativePathname()] = $file->getMTime();
    }

    return $times;
}

it('publica todo lo que necesita la carpeta del dominio', function (): void {
    ($this->publish)()->assertSuccessful()->run();

    expect(public_path('.htaccess'))->toBeFile()
        ->and(public_path('images/logo.png'))->toBeFile()
        ->and(public_path('images/auth/auth-img.png'))->toBeFile()
        ->and(public_path('robots.txt'))->toBeFile()
        ->and((new BuildManifest(public_path('build')))->problem())->toBeNull()
        ->and(public_path('hot'))->not->toBeFile();

    // Lo que se guarde en la biblioteca tiene que verse desde la carpeta pública.
    Storage::disk('public')->put('foto.txt', 'contenido');

    expect(file_get_contents(public_path('storage/foto.txt')))->toBe('contenido');
});

it('genera un index.php que encuentra el proyecto', function (): void {
    ($this->publish)()->assertSuccessful()->run();

    $index = (string) file_get_contents(public_path('index.php'));

    expect($index)->toContain(str_replace('\\', '/', base_path()))
        ->and($index)->not->toContain('{{')
        ->and(Process::run([PHP_BINARY, '-l', public_path('index.php')])->successful())->toBeTrue();
});

it('repetirlo no cambia nada', function (): void {
    ($this->publish)()->run();

    foreach (array_keys(publishedTimes()) as $file) {
        touch(public_path($file), 1_700_000_000);
    }

    ($this->publish)()->assertSuccessful()->run();

    expect(array_unique(array_values(publishedTimes())))->toBe([1_700_000_000]);
});

it('respeta lo que hay en la carpeta y no es suyo', function (): void {
    File::put(public_path('google1234.html'), 'verificación');
    File::put(public_path('robots.txt'), 'el del cliente');
    File::put(public_path('index.php'), '<?php // hecho a mano');

    ($this->publish)()
        ->expectsOutputToContain('robots.txt está cambiado a mano')
        ->expectsOutputToContain('index.php no lo ha generado')
        ->assertSuccessful()
        ->run();

    expect(file_get_contents(public_path('google1234.html')))->toBe('verificación')
        ->and(file_get_contents(public_path('robots.txt')))->toBe('el del cliente')
        ->and(file_get_contents(public_path('index.php')))->toBe('<?php // hecho a mano');
});

it('con --forzar los sustituye y guarda una copia', function (): void {
    File::put(public_path('robots.txt'), 'el del cliente');
    File::put(public_path('index.php'), '<?php // hecho a mano');

    ($this->publish)(['--forzar' => true])->assertSuccessful()->run();

    $copies = [];

    foreach (File::allFiles(storage_path('app/private/publicacion')) as $file) {
        $copies[$file->getFilename()] = $file->getContents();
    }

    expect(file_get_contents(public_path('index.php')))->toBe(PublicFiles::indexContents())
        ->and($copies['robots.txt'])->toBe('el del cliente')
        ->and($copies['index.php'])->toBe('<?php // hecho a mano');
});

it('actualiza lo que publicó él, pero no lo que se cambió después', function (): void {
    ($this->publish)()->run();

    // Como si la versión anterior trajera otro logotipo.
    $record = storage_path('app/private/publicacion/registro.json');
    $data = json_decode((string) file_get_contents($record), true);
    $data['files']['images/logo.png'] = hash('sha256', 'versión anterior');

    File::put($record, (string) json_encode($data));
    File::put(public_path('images/logo.png'), 'versión anterior');
    File::put(public_path('.htaccess'), '# retocado por el cliente');

    ($this->publish)()->expectsOutputToContain('.htaccess está cambiado a mano')->run();

    expect(hash_file('sha256', public_path('images/logo.png')))->toBe(hash_file('sha256', base_path('public/images/logo.png')))
        ->and(file_get_contents(public_path('.htaccess')))->toBe('# retocado por el cliente');
});

it('actualiza un archivo antiguo que se copió a mano sin cambiarlo', function (): void {
    // Como quedaba al seguir la guía de antes, sin registro de lo publicado.
    $old = Process::path(base_path())->run(['git', 'show', 'bd6b768~1:public/.htaccess'])->output();

    if ($old === '') {
        $this->markTestSkipped('Necesita el historial de Git.');
    }

    File::put(public_path('.htaccess'), $old);

    ($this->publish)()->doesntExpectOutputToContain('.htaccess está cambiado')->run();

    expect(file_get_contents(public_path('.htaccess')))->toBe(file_get_contents(base_path('public/.htaccess')));
});

/*
|--------------------------------------------------------------------------
| La compilación
|--------------------------------------------------------------------------
*/

it('conserva la compilación anterior y retira la de antes', function (): void {
    foreach (['a1', 'b2', 'c3'] as $version) {
        ($this->publish)(['--compilacion' => $this->installation->build($version)])->assertSuccessful()->run();
        File::put(public_path('build/assets/ajeno.js'), 'no es nuestro');
    }

    expect(public_path('build/assets/app-c3.js'))->toBeFile()
        ->and(public_path('build/assets/app-b2.js'))->toBeFile()
        ->and(public_path('build/assets/app-a1.js'))->not->toBeFile()
        ->and(public_path('build/assets/ajeno.js'))->toBeFile()
        ->and(file_get_contents(public_path('build/manifest.json')))->toContain('app-c3.js');
});

it('una compilación incompleta no sustituye a la que funciona', function (Closure $break, string $reason): void {
    ($this->publish)()->run();

    $broken = $this->installation->build('b2');
    $break($broken);

    ($this->publish)(['--compilacion' => $broken])->expectsOutputToContain($reason)->assertFailed()->run();

    expect(file_get_contents(public_path('build/manifest.json')))->toContain('app-a1.js')
        ->and((new BuildManifest(public_path('build')))->problem())->toBeNull();
})->with([
    'sin manifest' => [fn (string $path) => unlink($path.'/manifest.json'), 'No hay compilación'],
    'manifest cortado' => [fn (string $path) => file_put_contents($path.'/manifest.json', '{"resources/js'), 'JSON'],
    'sin un punto de entrada' => [
        fn (string $path) => file_put_contents(
            $path.'/manifest.json',
            '{"resources/js/app.tsx":{"file":"assets/app-b2.js"}}',
        ),
        'app.scss',
    ],
    'falta un archivo' => [fn (string $path) => unlink($path.'/assets/app-b2.css'), 'app-b2.css'],
    'un archivo vacío' => [fn (string $path) => file_put_contents($path.'/assets/app-b2.js', ''), 'app-b2.js'],
]);

it('no sigue rutas del manifest que salgan de la carpeta', function (): void {
    File::put($this->build.'/manifest.json', (string) json_encode([
        'resources/js/app.tsx' => ['file' => 'assets/app-a1.js', 'assets' => ['../../.env', '/etc/passwd']],
        'resources/scss/app.scss' => ['file' => 'assets/app-a1.css'],
    ]));

    expect((new BuildManifest($this->build))->files())->toBe(['assets/app-a1.js', 'assets/app-a1.css']);
});

it('en una instalación convencional solo cambia la compilación', function (): void {
    // Simulado, para no tocar la `public/` de quien prueba.
    app()->usePublicPath(base_path('public'));

    ($this->publish)(['--simular' => true])
        ->expectsOutputToContain('la del proyecto')
        ->expectsOutputToContain('no se ha escrito nada')
        ->doesntExpectOutputToContain('estáticos')
        ->doesntExpectOutputToContain('index.php')
        ->assertSuccessful()
        ->run();
});

it('simular no escribe nada', function (): void {
    ($this->publish)(['--simular' => true])->assertSuccessful()->run();

    expect(File::allFiles(public_path(), true))->toBe([])
        ->and(File::allFiles(storage_path()))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Que el proyecto no quede a la vista
|--------------------------------------------------------------------------
*/

it('se niega si la carpeta pública contiene el proyecto', function (string $path): void {
    // Simulado también: si algún día dejara de negarse, no escribiría nada.
    app()->usePublicPath($path);

    ($this->publish)(['--simular' => true])
        ->expectsOutputToContain('contiene el proyecto')
        ->assertFailed()
        ->run();
})->with([
    'la raíz del proyecto' => [fn () => base_path()],
    'la carpeta de encima' => [fn () => dirname(base_path())],
]);

/*
|--------------------------------------------------------------------------
| Enlace de las imágenes
|--------------------------------------------------------------------------
*/

it('repara un enlace que ya no lleva a ninguna parte', function (): void {
    File::ensureDirectoryExists($this->root.'/antigua');
    File::link($this->root.'/antigua', public_path('storage'));
    rmdir($this->root.'/antigua');

    ($this->publish)()->expectsOutputToContain('Creado el enlace')->run();

    Storage::disk('public')->put('foto.txt', 'ok');

    expect(public_path('storage/foto.txt'))->toBeFile();
});

it('no toca un enlace que lleva a otra carpeta', function (): void {
    File::ensureDirectoryExists($this->root.'/otra');
    File::put($this->root.'/otra/suyo.txt', 'x');
    File::link($this->root.'/otra', public_path('storage'));

    ($this->publish)()->assertSuccessful()->run();

    expect(public_path('storage/suyo.txt'))->toBeFile();
});

it('sin enlaces simbólicos guarda directamente en la carpeta pública', function (): void {
    config()->set('media.disk', 'public_directo');
    config()->set('filesystems.disks.public_directo.root', public_path('storage'));

    ($this->publish)()->expectsOutputToContain('Creada la carpeta')->assertSuccessful()->run();

    Storage::disk('public_directo')->put('settings/logo.png', 'x');

    expect(public_path('storage/settings/logo.png'))->toBeFile()
        ->and((new Setting)->imageUrl('settings/logo.png'))->toEndWith('/storage/settings/logo.png');
});

it('busca el logotipo en el mismo disco en el que lo guarda', function (): void {
    config()->set('filesystems.disks.otro', ['driver' => 'local', 'root' => $this->root, 'url' => 'https://cdn.test']);
    config()->set('media.disk', 'otro');

    expect((new Setting)->imageUrl('settings/logo.png'))->toBe('https://cdn.test/settings/logo.png');
});

/*
|--------------------------------------------------------------------------
| APP_PUBLIC_PATH
|--------------------------------------------------------------------------
*/

it('entiende rutas absolutas y relativas al proyecto', function (string $path, string $expected): void {
    expect(str_replace('\\', '/', PublicDirectory::resolve($path, '/home/u/web/d/private/panel')))->toBe($expected);
})->with([
    ['../../public_html', '/home/u/web/d/public_html'],
    ['./public', '/home/u/web/d/private/panel/public'],
    ['/var/www/publico/', '/var/www/publico'],
    ['/var/www/../publico', '/var/publico'],
    ['C:\\www\\publico', 'C:/www/publico'],
]);

it('se aplica en Artisan, también con la configuración cacheada', function (): void {
    $cache = $this->root.'/config-cacheada.php';
    $artisan = fn (array $arguments, string $publicPath) => Process::path(base_path())
        // Sin la letra de la unidad: Laravel no la reconoce como ruta absoluta.
        ->env(['APP_PUBLIC_PATH' => $publicPath, 'APP_CONFIG_CACHE' => preg_replace('/^[A-Z]:/i', '', $cache)])
        ->run([PHP_BINARY, 'artisan', ...$arguments]);

    // La carpeta que ve la aplicación y la que ve `config/filesystems.php`.
    $show = ['tinker', '--execute=echo public_path("storage"), "|", array_key_first(config("filesystems.links"));'];
    $expected = public_path('storage').'|'.public_path('storage');

    expect($artisan($show, public_path())->output())->toContain($expected)
        ->and($artisan(['config:cache'], public_path())->successful())->toBeTrue()
        ->and($cache)->toBeFile()
        // Ya sin la variable: lo único que queda es la configuración guardada.
        ->and($artisan($show, '')->output())->toContain($expected);
});

it('sin APP_PUBLIC_PATH todo sigue en la carpeta del proyecto', function (): void {
    $result = Process::path(base_path())
        ->env(['APP_PUBLIC_PATH' => ''])
        ->run([PHP_BINARY, 'artisan', 'tinker', '--execute=echo public_path();']);

    expect(trim($result->output()))->toBe(base_path('public'));
});
