<?php

declare(strict_types=1);

namespace App\Support\Installation;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Comprueba la instalación desde fuera, pidiendo páginas como un navegador.
 *
 * Hay cosas que desde la consola no se ven: que el dominio lleve a la carpeta
 * correcta, que los recursos compilados se sirvan y, sobre todo, que no se pueda
 * descargar el `.env`.
 */
final class WebReport
{
    /**
     * Archivos privados y un trozo que solo puede salir del original.
     *
     * Se mira el contenido y no solo el código de respuesta: hay servidores que
     * contestan 200 con la página de inicio a cualquier dirección.
     *
     * @var array<string, string>
     */
    private const PRIVATE_FILES = [
        '.env' => 'APP_KEY',
        '.git/HEAD' => 'ref:',
        'composer.json' => '"require"',
        'artisan' => 'handleCommand',
        'storage/logs/laravel.log' => '.ERROR:',
        'storage/app/private/publicacion/registro.json' => '"build"',
    ];

    private readonly CookieJar $cookies;

    public function __construct()
    {
        $this->cookies = new CookieJar;
    }

    /**
     * @param  string|null  $secret  El de `artisan down --secret`, para pasar en modo mantenimiento
     * @return list<Check>
     */
    public function run(?string $secret = null): array
    {
        try {
            if ($secret !== null && $secret !== '') {
                $this->get($secret);
            }

            $login = $this->get(ltrim(route('login', absolute: false), '/'));
        } catch (Throwable $exception) {
            return [Check::error(
                'Web',
                'No se puede abrir '.config('app.url').': '.Str::limit($exception->getMessage(), 100),
                'Revisa APP_URL, el dominio y el certificado. Puede que el servidor no llegue a su propio dominio.',
            )];
        }

        return [
            $this->login($login),
            $this->cookies($login),
            $this->assets($login),
            ...$this->privateFiles(),
            $this->api(),
        ];
    }

    private function login(Response $response): Check
    {
        return $response->ok() && str_contains($response->body(), 'data-page')
            ? Check::ok('Web', 'La pantalla de acceso responde')
            : Check::error(
                'Web',
                'La pantalla de acceso responde '.$response->status(),
                'Mira storage/logs/laravel.log. Si es 404, la carpeta del dominio no lleva a este proyecto.',
            );
    }

    private function cookies(Response $response): Check
    {
        $unsafe = array_filter(
            (array) ($response->headers()['Set-Cookie'] ?? []),
            fn (mixed $cookie): bool => ! str_contains(strtolower((string) $cookie), '; secure'),
        );

        return $unsafe === []
            ? Check::ok('Web: cookies', 'Solo viajan cifradas')
            : Check::warning(
                'Web: cookies',
                'La cookie de sesión también se enviaría sin cifrar',
                'Pon APP_ENV=production y APP_URL con https://, y repite `php artisan config:cache`.',
            );
    }

    /**
     * Que los recursos que pide la página existan y sean los publicados.
     */
    private function assets(Response $response): Check
    {
        preg_match_all('#(?:src|href)="([^"]*/build/([^"]+\.(?:js|css)))"#', $response->body(), $matches);

        $assets = array_combine($matches[2], $matches[1]);

        if ($assets === []) {
            return Check::error(
                'Web: recursos',
                'La página no pide ningún recurso compilado',
                'Ejecuta `php artisan panel:publicar` y revisa que no exista el archivo «hot».',
            );
        }

        $published = (new BuildManifest(public_path('build')))->files();

        foreach ($assets as $file => $url) {
            $path = (string) parse_url(html_entity_decode($url), PHP_URL_PATH);

            if (! in_array($file, $published, true) || ! $this->get(ltrim($path, '/'))->ok()) {
                return Check::error(
                    'Web: recursos',
                    'La web no sirve '.$file.', así que el panel saldría en blanco',
                    'La carpeta del dominio no es '.public_path().'. Corrige APP_PUBLIC_PATH y ejecuta `php artisan panel:publicar`.',
                );
            }
        }

        return Check::ok('Web: recursos', 'Se sirven los '.count($assets).' que pide la pantalla de acceso');
    }

    /**
     * @return list<Check>
     */
    private function privateFiles(): array
    {
        $exposed = [];

        foreach (self::PRIVATE_FILES as $file => $mark) {
            $response = $this->get($file);

            if ($response->ok() && str_contains($response->body(), $mark)) {
                $exposed[] = $file;
            }
        }

        return [$exposed === []
            ? Check::ok('Web: privacidad', 'No se puede descargar nada del proyecto')
            : Check::error(
                'Web: privacidad',
                'Se puede descargar desde internet: '.implode(', ', $exposed),
                'Cierra la web ahora. Apunta el dominio a public/ o usa APP_PUBLIC_PATH, y cambia todas las claves del .env.',
            ),
        ];
    }

    private function api(): Check
    {
        $response = $this->get(trim((string) config('api.prefix'), '/').'/estado');

        return $response->ok()
            ? Check::ok('Web: API', 'Responde')
            : Check::error(
                'Web: API',
                'El estado de la API responde '.$response->status(),
                'Mira storage/logs/laravel.log.',
            );
    }

    private function get(string $path): Response
    {
        return $this->client()->get(rtrim((string) config('app.url'), '/').'/'.$path);
    }

    private function client(): PendingRequest
    {
        return Http::withOptions(['cookies' => $this->cookies])
            ->withUserAgent('panel-comprobar')
            ->connectTimeout(10)
            ->timeout(30);
    }
}
