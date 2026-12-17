<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Installation\PublicDirectory;
use App\Support\Installation\PublicFiles;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Pone en la carpeta del dominio lo que tiene que servir el servidor web.
 */
class PublishPublicFiles extends Command
{
    protected $signature = 'panel:publicar
                            {--compilacion= : Carpeta con la compilación del frontend, si no es public/build}
                            {--forzar : Sustituye también los archivos cambiados a mano, guardando una copia}
                            {--simular : Dice lo que haría sin escribir nada}';

    protected $description = 'Publica los archivos públicos y la compilación del frontend';

    public function handle(PublicFiles $files): int
    {
        $build = $this->option('compilacion');

        $this->components->info(
            'Carpeta pública: '.public_path()
            .(PublicDirectory::isSeparate() ? ' (fuera del proyecto)' : ' (la del proyecto)'),
        );

        try {
            $messages = $files->publish(
                is_string($build) && $build !== '' ? PublicDirectory::resolve($build, base_path()) : null,
                (bool) $this->option('forzar'),
                (bool) $this->option('simular'),
            );
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($messages as ['level' => $level, 'message' => $message]) {
            $level === 'warning' ? $this->components->warn($message) : $this->components->info($message);
        }

        if ($this->option('simular')) {
            $this->components->warn('Simulación: no se ha escrito nada.');
        }

        return self::SUCCESS;
    }
}
