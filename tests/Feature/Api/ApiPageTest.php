<?php

declare(strict_types=1);

use App\Support\ApiPage;
use Illuminate\Http\Request;

/**
 * `pagina` es el parámetro documentado y `page` el que entendía el blog. Hay
 * webs publicadas con cada uno, así que valen los dos.
 */
it('entiende los dos nombres y sabe cuál manda', function (string $query, int $expected): void {
    parse_str($query, $parameters);

    expect(ApiPage::current(Request::create('/', 'GET', $parameters)))->toBe($expected);
})->with([
    'ninguno' => ['', 1],
    'solo pagina' => ['pagina=3', 3],
    'solo page' => ['page=3', 3],
    'los dos: manda pagina' => ['pagina=2&page=5', 2],
    'los dos, en otro orden' => ['page=5&pagina=2', 2],
    'pagina no vale: se usa page' => ['pagina=abc&page=4', 4],
    'pagina vacía: se usa page' => ['pagina=&page=4', 4],
    'ninguno vale' => ['pagina=0&page=-1', 1],
    'como lista' => ['pagina[]=2', 1],
    'con decimales' => ['pagina=2.5', 1],
    'desorbitado' => ['pagina=9223372036854775807', 1],
]);
