<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Catalogo\Models\Product;

it('ordena sin empates los listados del catálogo', function (string $url): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->superAdmin()->create());
    Product::factory()->count(2)->create(['is_visible' => true, 'name' => 'Repetido', 'position' => 1]);

    expectStablePagination(fn () => $this->get($url, apiKeyHeaders()[0])->assertOk());
})->with([
    'API' => [fn () => apiUrl('productos')],
    'panel' => [fn () => route('products.index')],
]);
