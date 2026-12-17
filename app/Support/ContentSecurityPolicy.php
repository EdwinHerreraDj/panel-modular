<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Política de contenido del panel: de dónde puede cargar cosas una página.
 *
 * Es la red que queda debajo del saneador: si algún día se colara un `<script>`
 * en el contenido, el navegador no lo ejecutaría, porque no lleva la marca de un
 * solo uso (*nonce*) que se genera en cada página.
 *
 * Empieza en modo de observación (`report-only`): el navegador apunta en su
 * consola lo que bloquearía, pero no bloquea nada. Se pasa a `enforce` por
 * instalación, cuando se ha visto que no apunta nada.
 */
final class ContentSecurityPolicy
{
    public const OFF = 'off';

    public const REPORT_ONLY = 'report-only';

    public const ENFORCE = 'enforce';

    /**
     * Cualquier valor que no se reconozca se queda en observación: un despiste
     * en el `.env` no debe ni dejar el panel en blanco ni quitar la política.
     */
    public static function mode(): string
    {
        $mode = config('security.csp.mode');

        return in_array($mode, [self::OFF, self::ENFORCE], true) ? $mode : self::REPORT_ONLY;
    }

    /**
     * Crea la marca de esta página. Va antes de pintarla: Vite, la plantilla y
     * las rutas de Ziggy la ponen en lo que generan.
     */
    public static function prepare(): void
    {
        if (self::mode() !== self::OFF) {
            Vite::useCspNonce();
        }
    }

    public static function apply(Response $response): void
    {
        if (self::mode() === self::OFF || ! self::isPage($response)) {
            return;
        }

        // La pantalla de error de desarrollo trae sus propios scripts.
        if ($response->getStatusCode() >= 500 && config('app.debug') === true) {
            return;
        }

        $header = self::mode() === self::ENFORCE
            ? 'Content-Security-Policy'
            : 'Content-Security-Policy-Report-Only';

        if (! $response->headers->has($header)) {
            $response->headers->set($header, self::policy($response));
        }
    }

    private static function policy(Response $response): string
    {
        $nonce = Vite::cspNonce();
        $usesNonce = is_string($nonce) && str_contains((string) $response->getContent(), $nonce);
        $development = self::developmentServer();

        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'self'", ...($usesNonce ? ["'nonce-{$nonce}'"] : []), ...$development],
            // Las páginas de error del framework llevan sus estilos dentro y sin
            // marca. No hay en ellas nada escrito por nadie.
            'style-src' => ["'self'", $usesNonce ? "'nonce-{$nonce}'" : "'unsafe-inline'", ...$development],
            'img-src' => ["'self'", 'data:', 'blob:', ...self::mediaOrigins(), ...$development],
            'font-src' => ["'self'", 'data:', ...$development],
            'connect-src' => ["'self'", ...$development, ...self::webSockets($development)],
            'frame-src' => self::embedOrigins() ?: ["'none'"],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => ["'none'"],
        ];

        $reportUri = config('security.csp.report_uri');

        if (is_string($reportUri) && $reportUri !== '') {
            $directives['report-uri'] = [$reportUri];
        }

        return implode('; ', array_map(
            fn (string $name, array $sources): string => $name.' '.implode(' ', array_unique($sources)),
            array_keys($directives),
            $directives,
        ));
    }

    /**
     * Solo las páginas: en un JSON o una descarga no hay nada que cargar.
     */
    private static function isPage(Response $response): bool
    {
        return str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html');
    }

    /**
     * De dónde salen las imágenes de la biblioteca: este dominio, u otro si se
     * guardan en un almacenamiento externo.
     *
     * @return list<string>
     */
    private static function mediaOrigins(): array
    {
        $disk = (array) config('filesystems.disks.'.config('media.disk'));

        return array_values(array_filter([
            self::origin($disk['url'] ?? null),
            self::origin($disk['endpoint'] ?? null),
            ...self::embedOrigins(),
        ]));
    }

    /**
     * Los mismos dominios que admite el saneador del contenido.
     *
     * @return list<string>
     */
    private static function embedOrigins(): array
    {
        return array_values(array_map(
            fn (mixed $host): string => 'https://'.$host,
            (array) config('sanitizer.media_hosts'),
        ));
    }

    /**
     * Servidor de Vite, mientras se desarrolla.
     *
     * @return list<string>
     */
    private static function developmentServer(): array
    {
        if (! Vite::isRunningHot()) {
            return [];
        }

        $origin = self::origin(trim((string) file_get_contents(Vite::hotFile())));

        return $origin === null ? [] : [$origin];
    }

    /**
     * @param  list<string>  $origins
     * @return list<string>
     */
    private static function webSockets(array $origins): array
    {
        return array_map(fn (string $origin): string => (string) preg_replace('/^http/', 'ws', $origin), $origins);
    }

    private static function origin(mixed $url): ?string
    {
        $parts = is_string($url) ? parse_url($url) : false;

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
