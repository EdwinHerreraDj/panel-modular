<?php

declare(strict_types=1);

use Modules\Tienda\Models\Product;

it('interpreta los filtros de la tienda antes de guardar la respuesta', function (string $first, string $second, bool $shared): void {
    config()->set('api.cache_seconds', 300);
    Product::factory()->visible()->featured()->withStock(5)->count(2)->create();

    [$headers] = apiKeyHeaders();

    $this->getJson(apiUrl('tienda/articulos'.$first), $headers)->assertOk();

    expect($this->getJson(apiUrl('tienda/articulos'.$second), $headers)->assertOk()->headers->get('X-Cache'))
        ->toBe($shared ? 'HIT' : 'MISS');
})->with([
    'sí o no' => ['?destacados=1', '?destacados=true', true],
    'no es como no ponerlo' => ['', '?destacados=0', true],
    'orden que no existe, el de siempre' => ['', '?orden=aleatorio', true],
    'el de siempre, escrito' => ['', '?orden=destacados', true],
    'otro orden' => ['', '?orden=nombre', false],
    'otro filtro' => ['?destacados=1', '?disponibles=1', false],
]);
