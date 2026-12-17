<?php

declare(strict_types=1);

namespace App\Actions;

use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Borra de la caché lo que ya ha caducado.
 *
 * Los dos almacenes que se usan en un alojamiento compartido, la base de datos y
 * los archivos, no lo hacen solos: una entrada caducada se queda ahí hasta que
 * alguien vuelve a pedir justo esa clave. Los demás (Redis, Memcached) sí.
 *
 * Lo caducado no lo ve nadie, así que borrarlo no cambia nada para la aplicación.
 */
final class PruneExpiredCache
{
    private const BATCH = 1000;

    /** Tope por pasada, para no alargar una petición. Lo demás, en la siguiente. */
    private const LIMIT = 10_000;

    /**
     * @return int Entradas borradas
     */
    public function handle(): int
    {
        /** @var array{driver?: string, connection?: string|null, table?: string, path?: string} $store */
        $store = (array) config('cache.stores.'.config('cache.default'));

        return match ($store['driver'] ?? null) {
            'database' => $this->database($store['connection'] ?? null, (string) ($store['table'] ?? 'cache')),
            'file' => $this->files((string) ($store['path'] ?? '')),
            default => 0,
        };
    }

    private function database(?string $connection, string $table): int
    {
        $deleted = 0;

        do {
            $batch = DB::connection($connection)->table($table)
                ->where('expiration', '<=', now()->getTimestamp())
                ->limit(self::BATCH)
                ->delete();

            $deleted += $batch;
        } while ($batch === self::BATCH && $deleted < self::LIMIT);

        return $deleted;
    }

    private function files(string $path): int
    {
        if ($path === '' || ! is_dir($path)) {
            return 0;
        }

        $deleted = 0;
        $seen = 0;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if (++$seen > self::LIMIT) {
                break;
            }

            // Laravel guarda cada entrada en un archivo con nombre de huella y
            // la fecha de caducidad en los diez primeros caracteres. Lo que no
            // tenga esa forma no es suyo.
            if (preg_match('/^[0-9a-f]{40}$/', $file->getFilename()) !== 1) {
                continue;
            }

            $expiration = @file_get_contents($file->getPathname(), length: 10);

            if (is_string($expiration) && ctype_digit($expiration) && (int) $expiration <= now()->getTimestamp()) {
                $deleted += @unlink($file->getPathname()) ? 1 : 0;
            }
        }

        return $deleted;
    }
}
