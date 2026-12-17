<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ContentSecurityPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Añade las cabeceras de seguridad a todas las respuestas del área privada.
 */
class SecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        ContentSecurityPolicy::prepare();

        $response = $next($request);

        /** @var array<string, string> $headers */
        $headers = config('security.headers', []);

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        ContentSecurityPolicy::apply($response);

        if (config('security.hsts.enabled') && $request->isSecure()) {
            $value = 'max-age='.config('security.hsts.max_age');

            if (config('security.hsts.include_subdomains')) {
                $value .= '; includeSubDomains';
            }

            $response->headers->set('Strict-Transport-Security', $value);
        }

        return $response;
    }
}
