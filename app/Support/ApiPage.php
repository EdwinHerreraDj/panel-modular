<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Qué página de un listado pide la web.
 *
 * El parámetro documentado es `pagina`. También se admite `page`, porque durante
 * un tiempo fue el único que entendía el listado de artículos y hay webs que lo
 * usan. Si llegan los dos manda `pagina`; y si el que manda no es un número de
 * página válido, se prueba con el otro antes de volver a la primera.
 */
final class ApiPage
{
    /** Nombres admitidos, por orden de preferencia. */
    private const PARAMETERS = ['pagina', 'page'];

    /** De sobra para cualquier listado, y evita desbordar el `OFFSET`. */
    private const MAX = 1_000_000_000;

    public static function current(Request $request): int
    {
        foreach (self::PARAMETERS as $parameter) {
            $page = filter_var($request->query($parameter), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => self::MAX],
            ]);

            if ($page !== false) {
                return $page;
            }
        }

        return 1;
    }
}
