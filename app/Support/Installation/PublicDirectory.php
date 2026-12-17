<?php

declare(strict_types=1);

namespace App\Support\Installation;

use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Env;

/**
 * Dónde está la carpeta que sirve el servidor web.
 *
 * Lo normal es que sea `public/`, dentro del proyecto. Hay alojamientos en los
 * que la carpeta del dominio es fija y el código tiene que ir fuera de ella:
 * para esos se indica con `APP_PUBLIC_PATH` y `php artisan panel:publicar` lleva
 * allí los archivos públicos.
 */
final class PublicDirectory
{
    /**
     * Aplica la carpeta configurada al arrancar la aplicación.
     *
     * Se hace dos veces a propósito. La primera, antes de leer la configuración,
     * porque hay archivos de `config/` que llaman a `public_path()`. La segunda,
     * después, porque con `config:cache` el `.env` ya no se lee y la única
     * fuente es la configuración guardada.
     */
    public static function register(Application $app): void
    {
        $app->afterBootstrapping(
            LoadEnvironmentVariables::class,
            fn (Application $app) => self::apply($app, Env::get('APP_PUBLIC_PATH')),
        );

        $app->afterBootstrapping(
            LoadConfiguration::class,
            fn (Application $app) => self::apply($app, $app->make('config')->get('app.public_path')),
        );
    }

    /**
     * Ruta absoluta de una carpeta escrita en el `.env`.
     *
     * Se admite relativa al proyecto, que es lo que sobrevive a un cambio de
     * dominio o de usuario. Se resuelve sin mirar el disco: la carpeta puede no
     * existir todavía.
     */
    public static function resolve(string $path, string $basePath): string
    {
        $path = str_replace('\\', '/', trim($path));

        if (preg_match('#^(/|[A-Za-z]:/)#', $path) !== 1) {
            $path = str_replace('\\', '/', $basePath).'/'.$path;
        }

        preg_match('#^(/|[A-Za-z]:/)(.*)$#', $path, $matches);

        $segments = [];

        foreach (explode('/', $matches[2] ?? '') as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return str_replace('/', DIRECTORY_SEPARATOR, ($matches[1] ?? '/').implode('/', $segments));
    }

    /**
     * La carpeta pública que trae el proyecto.
     */
    public static function bundled(): string
    {
        return base_path('public');
    }

    /**
     * Si los archivos públicos viven fuera de la carpeta `public/` del proyecto.
     */
    public static function isSeparate(): bool
    {
        return ! self::same(public_path(), self::bundled());
    }

    /**
     * Si la carpeta pública contiene el proyecto, y con él el `.env`.
     */
    public static function exposesProject(): bool
    {
        $public = rtrim(self::real(public_path()), '/').'/';

        return str_starts_with(rtrim(self::real(base_path()), '/').'/', $public);
    }

    public static function same(string $one, string $other): bool
    {
        return self::real($one) === self::real($other);
    }

    private static function apply(ApplicationContract $app, mixed $path): void
    {
        if ($app instanceof Application && is_string($path) && trim($path) !== '') {
            $app->usePublicPath(self::resolve($path, $app->basePath()));
        }
    }

    /**
     * Ruta comparable: sin enlaces simbólicos y, en Windows, sin mayúsculas.
     */
    private static function real(string $path): string
    {
        $real = str_replace('\\', '/', realpath($path) ?: $path);

        return DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($real) : $real;
    }
}
