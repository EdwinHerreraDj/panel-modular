<?php

declare(strict_types=1);

namespace App\Support;

use App\Modules\Values\ApiEndpoint;
use Illuminate\Http\Request;

/**
 * Qué petición de la API es, quitando lo que no cambia la respuesta.
 *
 * La dirección la escribe quien llama, así que no puede ser la clave de la caché
 * tal cual: bastaría con añadir `?x=1`, `?x=2`… para llenarla de copias de la
 * misma respuesta. Aquí solo cuentan los parámetros que el endpoint declara, y
 * con su valor ya interpretado igual que lo interpreta el controlador.
 */
final class ApiCacheKey
{
    /** Más largo que cualquier dirección o marca de verdad. */
    private const MAX_TEXT = 200;

    /**
     * Parámetros que distinguen la respuesta, o null si no debe guardarse.
     *
     * @return array{name: string, parameters: array<string, string|int|bool>}|null
     */
    public static function for(Request $request): ?array
    {
        $endpoint = self::endpoint($request);

        if ($endpoint === null) {
            return null;
        }

        $parameters = [];

        foreach ($endpoint->parameters as $parameter) {
            $name = $parameter['name'];
            $value = $request->route($name) ?? $request->query($name);
            $cache = $parameter['cache'] ?? 'text';

            if ($name === 'pagina') {
                $parameters[$name] = ApiPage::current($request);

                continue;
            }

            if ($value === null || $value === '') {
                // `?por_pagina=` llega vacío pero presente, y el controlador no
                // lo trata igual que si no estuviera.
                if ($name === 'por_pagina' && $request->query->has($name)) {
                    return null;
                }

                continue;
            }

            if (! is_string($value) || strlen($value) > self::MAX_TEXT || $cache === false) {
                return null;
            }

            $normalized = self::normalize($request, $name, $value, $cache);

            if ($normalized !== null) {
                $parameters[$name] = $normalized;
            }
        }

        ksort($parameters);

        return ['name' => $endpoint->key, 'parameters' => $parameters];
    }

    /**
     * Valor tal como lo entiende el controlador; null si es como no ponerlo.
     *
     * @param  'text'|'boolean'|list<string>  $cache
     */
    private static function normalize(Request $request, string $name, string $value, string|array $cache): string|int|bool|null
    {
        if ($name === 'por_pagina') {
            return min(max($request->integer($name), 1), (int) config('api.max_per_page'));
        }

        if (is_array($cache)) {
            return in_array($value, $cache, true) ? $value : null;
        }

        if ($cache === 'boolean') {
            return $request->boolean($name) ? true : null;
        }

        // La base de datos no distingue mayúsculas al buscar por dirección.
        return mb_strtolower($value);
    }

    /**
     * El endpoint del catálogo al que corresponde la ruta.
     */
    private static function endpoint(Request $request): ?ApiEndpoint
    {
        $uri = trim((string) $request->route()?->uri(), '/');
        $prefix = trim((string) config('api.prefix'), '/');

        foreach (ApiCatalog::all() as $endpoint) {
            if ($uri === trim($prefix.'/'.trim($endpoint->path, '/'), '/')) {
                return $endpoint;
            }
        }

        return null;
    }
}
