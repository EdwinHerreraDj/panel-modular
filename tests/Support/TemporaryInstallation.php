<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Carpeta pública y de archivos de mentira, fuera del proyecto.
 *
 * Nada de lo que hagan estas pruebas debe llegar a `public/` ni a `storage/` de
 * quien las ejecuta, y tampoco deben depender de que haya compilado.
 *
 * La ruta se guarda al crearla y la limpieza usa solo esa: nunca se calcula a
 * partir de `public_path()`, que las propias pruebas cambian.
 */
final class TemporaryInstallation
{
    private const PREFIX = 'panel-prueba-';

    public readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.self::PREFIX.bin2hex(random_bytes(8));

        if (! mkdir($this->root)) {
            throw new RuntimeException('No se ha podido crear '.$this->root);
        }

        File::ensureDirectoryExists($this->root.'/public_html');
        File::ensureDirectoryExists($this->root.'/storage/app/public');

        app()->usePublicPath($this->root.DIRECTORY_SEPARATOR.'public_html');
        app()->useStoragePath($this->root.DIRECTORY_SEPARATOR.'storage');
        config()->set('filesystems.disks.public.root', storage_path('app/public'));
        Storage::forgetDisk('public');
    }

    /**
     * Compilación del frontend mínima, con todo lo que pide la plantilla.
     *
     * @param  string  $version  Cambia los nombres de archivo, como hace Vite
     */
    public function build(string $version = 'a1'): string
    {
        $directory = $this->root.DIRECTORY_SEPARATOR.'compilado-'.$version;

        File::ensureDirectoryExists($directory.'/assets');
        File::put("{$directory}/assets/app-{$version}.js", "console.log('{$version}')");
        File::put("{$directory}/assets/app-{$version}.css", "body{--v:'{$version}'}");
        File::put($directory.'/manifest.json', (string) json_encode([
            'resources/js/app.tsx' => ['file' => "assets/app-{$version}.js", 'isEntry' => true],
            'resources/scss/app.scss' => ['file' => "assets/app-{$version}.css", 'isEntry' => true],
        ]));

        return $directory;
    }

    /**
     * Borra la carpeta temporal, y solo esa.
     *
     * Los enlaces se quitan antes y sin recorrerlos: en Windows son uniones de
     * directorio y un borrado recursivo podría seguirlas.
     */
    public function remove(): void
    {
        // PHP recuerda a dónde llevaba cada ruta, también antes de ser un enlace.
        clearstatcache(true);

        $temporary = realpath(sys_get_temp_dir());
        $root = realpath($this->root);

        if ($root === false) {
            return;
        }

        if (dirname($root) !== $temporary || ! str_starts_with(basename($root), self::PREFIX)) {
            throw new RuntimeException('Esa carpeta no la ha creado la prueba: '.$root);
        }

        $link = $root.DIRECTORY_SEPARATOR.'public_html'.DIRECTORY_SEPARATOR.'storage';

        // En Windows el `rmdir` de PHP borra la carpeta enlazada y deja el enlace.
        // El del sistema, sin /S, quita el enlace y nada más; si en su lugar hay
        // una carpeta con contenido, no hace nada.
        if (DIRECTORY_SEPARATOR === '\\') {
            exec('rmdir '.escapeshellarg($link).' 2>nul');
        } elseif (is_link($link)) {
            unlink($link);
        }

        clearstatcache(true);

        if (is_dir($link) && realpath($link) !== $link) {
            throw new RuntimeException('No se ha podido quitar el enlace '.$link.'; la carpeta se deja sin borrar.');
        }

        File::deleteDirectory($root);
    }
}
