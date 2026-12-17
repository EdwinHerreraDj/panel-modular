<?php

declare(strict_types=1);

namespace App\Support\Installation;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Lleva a la carpeta pública lo que el servidor web tiene que servir.
 *
 * Tres reglas, porque esa carpeta puede tener cosas que no son nuestras:
 *
 * - Nunca se borra nada que no hayamos publicado nosotros.
 * - Un archivo cambiado a mano se respeta, y se avisa.
 * - La compilación se cambia de golpe: primero los archivos nuevos, que llevan
 *   su huella en el nombre y no pisan a los anteriores, y al final el manifest.
 *   En ningún momento hay un manifest que apunte a algo que no está.
 *
 * @phpstan-type PublicationRecord array{files: array<string, string>, build: list<string>, previous_build: list<string>}
 */
class PublicFiles
{
    /** Marca del `index.php` generado, que permite reconocerlo. */
    public const INDEX_MARK = 'Generado por «php artisan panel:publicar»';

    /** @var list<string> Lo que hay en `public/` y no es un archivo estático. */
    private const NOT_STATIC = ['build', 'storage', 'hot', 'index.php'];

    /**
     * Contenido que tuvieron estos archivos en versiones anteriores.
     *
     * Antes de existir este comando, en una instalación separada se copiaban a
     * mano y no quedaba registro. Si el que hay es uno de estos, nadie lo ha
     * cambiado: es solo antiguo.
     *
     * @var array<string, list<string>>
     */
    private const SHIPPED_BEFORE = [
        '.htaccess' => ['b7e379c77639fd56144947dbae84c84eb466d9c686ea81f2f013ae85421da923'],
    ];

    /** @var list<array{level: string, message: string}> */
    private array $messages = [];

    private bool $simulate = false;

    public function __construct(private readonly Filesystem $files) {}

    /**
     * @param  string|null  $build  Carpeta con la compilación; por defecto, la del proyecto
     * @return list<array{level: string, message: string}>
     *
     * @throws RuntimeException Si no se puede publicar. La web sigue como estaba.
     */
    public function publish(?string $build = null, bool $force = false, bool $simulate = false): array
    {
        $this->messages = [];
        $this->simulate = $simulate;

        if (PublicDirectory::exposesProject()) {
            throw new RuntimeException(
                'La carpeta pública ('.public_path().') contiene el proyecto, así que el .env quedaría a la vista. '
                .'Saca el proyecto de ella o corrige APP_PUBLIC_PATH.',
            );
        }

        // El enlace no depende de la compilación: se crea aunque falte.
        if (! $simulate) {
            $this->files->ensureDirectoryExists(public_path());
        }

        $this->linkStorage();

        // Se comprueba antes de tocar nada más: si la compilación no sirve, la
        // que hay publicada se queda como está.
        $manifest = $this->build($build);
        $record = $this->record();

        if (PublicDirectory::isSeparate()) {
            $record['files'] = $this->publishStatic($record['files'], $force);
            $this->publishIndex($force);
            $this->warnAboutIndexHtml();
        }

        $record = $this->publishBuild($manifest, $record);

        $this->write($this->recordPath(), (string) json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $this->messages;
    }

    private function build(?string $directory): BuildManifest
    {
        $manifest = new BuildManifest(rtrim($directory ?? PublicDirectory::bundled().'/build', '/\\'));

        // En una instalación separada se puede haber publicado y limpiado ya:
        // entonces se da por buena la que está publicada.
        if ($directory === null && ! $manifest->exists()) {
            $manifest = new BuildManifest(public_path('build'));
        }

        $problem = $manifest->problem();

        if ($problem !== null) {
            throw new RuntimeException($problem.'. Compila con `npm ci --include=dev && npm run build`.');
        }

        return $manifest;
    }

    /**
     * Imágenes, `.htaccess`, `robots.txt`…
     *
     * @param  array<string, string>  $published  Huella de lo que se publicó la última vez
     * @return array<string, string>
     */
    private function publishStatic(array $published, bool $force): array
    {
        $copied = 0;

        foreach ($this->staticFiles() as $file) {
            $source = PublicDirectory::bundled().'/'.$file;
            $target = public_path($file);
            $hash = (string) hash_file('sha256', $source);
            $current = is_file($target) ? hash_file('sha256', $target) : null;

            if ($current === $hash) {
                $published[$file] = $hash;

                continue;
            }

            $isOurs = $current === null
                || $current === ($published[$file] ?? null)
                || in_array($current, self::SHIPPED_BEFORE[$file] ?? [], true);

            if (! $isOurs && ! $force) {
                $this->note('warning', $file.' está cambiado a mano y se conserva. Para poner el del panel, --forzar');

                continue;
            }

            if (! $isOurs) {
                $this->backUp($file);
            }

            $this->copy($source, $target);
            $published[$file] = $hash;
            $copied++;
        }

        $this->note('info', $copied === 0 ? 'Archivos estáticos al día.' : "Archivos estáticos publicados: {$copied}.");

        return $published;
    }

    /**
     * El `index.php` de una carpeta separada sabe dónde está el proyecto.
     */
    private function publishIndex(bool $force): void
    {
        $target = public_path('index.php');
        $contents = self::indexContents();
        $current = is_file($target) ? (string) file_get_contents($target) : null;

        if ($current === $contents) {
            return;
        }

        $isOurs = $current === null || str_contains($current, self::INDEX_MARK);

        if (! $isOurs && ! $force) {
            $this->note('warning', 'index.php no lo ha generado este comando y se conserva. Si es el del alojamiento, '
                .'usa --forzar, que guarda una copia del anterior.');

            return;
        }

        if (! $isOurs) {
            $this->backUp('index.php');
        }

        $this->write($target, $contents);
        $this->note('info', 'index.php generado.');
    }

    /**
     * @param  PublicationRecord  $record
     * @return PublicationRecord
     */
    private function publishBuild(BuildManifest $source, array $record): array
    {
        $target = new BuildManifest(public_path('build'));

        if (PublicDirectory::same($source->directory, $target->directory)) {
            $this->note('info', 'Compilación del frontend completa.');

            return $record;
        }

        $files = $source->files();
        $changes = $source->hash() !== $target->hash();

        foreach ($files as $file) {
            $from = $source->directory.'/'.$file;
            $to = $target->directory.'/'.$file;

            if (! is_file($to) || hash_file('sha256', $to) !== hash_file('sha256', $from)) {
                $this->copy($from, $to);
            }
        }

        if (! $changes) {
            $this->note('info', 'Compilación del frontend al día.');

            return $record;
        }

        // Quien tenga el panel abierto sigue pidiendo archivos de la
        // compilación anterior hasta que recargue: esa se conserva. Lo que se
        // retira es lo de hace dos compilaciones.
        $previous = $target->files();
        $obsolete = array_diff([...$record['build'], ...$record['previous_build']], $files, $previous);

        $this->copy($source->path(), $target->path());

        foreach ($obsolete as $file) {
            if (! $this->simulate && ! str_contains($file, '..')) {
                $this->files->delete($target->directory.'/'.$file);
            }
        }

        $this->note('info', 'Compilación del frontend publicada: '.count($files).' archivos.');

        return ['files' => $record['files'], 'build' => $files, 'previous_build' => $previous];
    }

    /**
     * Enlace por el que se ven las imágenes de la biblioteca.
     */
    private function linkStorage(): void
    {
        $link = public_path('storage');
        $target = storage_path('app/public');

        // `is_dir` y no `file_exists`: en Windows un enlace roto «existe».
        clearstatcache(true);

        if (is_dir($link)) {
            match (true) {
                PublicDirectory::same($link, $target) => $this->note('info', 'El enlace «storage» ya existía.'),
                is_link($link) => $this->note(
                    'warning',
                    '«storage» enlaza con otra carpeta ('.readlink($link).') y se conserva.',
                ),
                default => $this->note('info', 'La carpeta «storage» ya existía.'),
            };

            return;
        }

        if ($this->simulate) {
            $this->note('info', 'Se crearía el enlace «storage».');

            return;
        }

        // Ya se sabe que aquí no se pueden crear enlaces: basta la carpeta.
        if (config('media.disk') === 'public_directo') {
            $this->files->ensureDirectoryExists($link);
            $this->note('info', 'Creada la carpeta «storage».');

            return;
        }

        try {
            // Un enlace que no lleva a ninguna parte, de cuando el proyecto
            // estaba en otra carpeta. Se quita el enlace; contenido no tiene.
            if (@lstat($link) !== false && ! is_file($link)) {
                @unlink($link) || @rmdir($link);
            }

            $this->files->link($target, $link);
        } catch (Throwable) {
            // Lo mismo que si no se hubiera creado: se mira a continuación.
        }

        clearstatcache(true);

        is_dir($link)
            ? $this->note('info', 'Creado el enlace «storage».')
            : $this->note('warning', 'Este alojamiento no deja crear enlaces simbólicos y las imágenes no se verán. '
                .'Pon MEDIA_DISK=public_directo en el .env: se guardarán directamente en la carpeta pública.');
    }

    private function warnAboutIndexHtml(): void
    {
        foreach (['index.html', 'index.htm'] as $file) {
            if (is_file(public_path($file))) {
                $this->note('warning', 'Hay un '.$file.' en la carpeta pública. Si es el de bienvenida del alojamiento, '
                    .'bórralo: puede salir en lugar del panel.');
            }
        }
    }

    /**
     * @return list<string> Rutas relativas a `public/`
     */
    private function staticFiles(): array
    {
        $root = PublicDirectory::bundled();
        $files = [];

        /** @var SplFileInfo $entry */
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (in_array($entry->getFilename(), self::NOT_STATIC, true)) {
                continue;
            }

            if ($entry->isFile()) {
                $files[] = $entry->getFilename();

                continue;
            }

            $inside = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($entry->getPathname(), FilesystemIterator::SKIP_DOTS),
            );

            /** @var SplFileInfo $file */
            foreach ($inside as $file) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Lo que debe contener el `index.php` de una carpeta separada.
     */
    public static function indexContents(): string
    {
        return str_replace(
            ['{{ marca }}', '{{ proyecto }}'],
            [self::INDEX_MARK, var_export(str_replace('\\', '/', base_path()), true)],
            (string) file_get_contents(resource_path('stubs/index.stub')),
        );
    }

    /**
     * Guarda lo que se va a sustituir a petición de quien instala.
     */
    private function backUp(string $file): void
    {
        $copy = storage_path('app/private/publicacion/'.now()->format('Ymd-His').'/'.$file);

        $this->copy(public_path($file), $copy);
        $this->note('info', "Copia del {$file} anterior en {$copy}");
    }

    private function copy(string $from, string $to): void
    {
        if (! $this->simulate) {
            $this->put($to, fn (string $temporary): bool => @copy($from, $temporary));
        }
    }

    private function write(string $path, string $contents): void
    {
        if (! $this->simulate) {
            $this->put($path, fn (string $temporary): bool => @file_put_contents($temporary, $contents) === strlen($contents));
        }
    }

    /**
     * Escribe en un archivo aparte y lo pone en su sitio de una vez, para que
     * nadie llegue a leer uno a medias.
     *
     * @param  callable(string): bool  $writer
     */
    private function put(string $path, callable $writer): void
    {
        $this->files->ensureDirectoryExists(dirname($path));
        $temporary = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.tmp';

        // El servidor web puede ser otro usuario y tiene que poder leerlo.
        if ($writer($temporary) && @chmod($temporary, 0644) && @rename($temporary, $path)) {
            return;
        }

        @unlink($temporary);

        throw new RuntimeException('No se ha podido escribir '.$path.'. Revisa los permisos y el espacio en disco.');
    }

    /**
     * @return PublicationRecord
     */
    private function record(): array
    {
        $record = is_file($this->recordPath())
            ? json_decode((string) file_get_contents($this->recordPath()), true)
            : null;

        $record = is_array($record) ? $record : [];
        $files = [];

        foreach ((array) ($record['files'] ?? []) as $file => $hash) {
            if (is_string($hash)) {
                $files[(string) $file] = $hash;
            }
        }

        return [
            'files' => $files,
            'build' => array_values(array_filter((array) ($record['build'] ?? []), is_string(...))),
            'previous_build' => array_values(array_filter((array) ($record['previous_build'] ?? []), is_string(...))),
        ];
    }

    private function recordPath(): string
    {
        return storage_path('app/private/publicacion/registro.json');
    }

    private function note(string $level, string $message): void
    {
        $this->messages[] = ['level' => $level, 'message' => $message];
    }
}
