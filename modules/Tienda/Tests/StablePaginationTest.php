<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Tienda\Models\Product;
use Modules\Tienda\Models\Promotion;

it('ordena sin empates los listados de la tienda', function (string $url, Closure $prepare): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->superAdmin()->create());
    $prepare();

    expectStablePagination(fn () => $this->get($url, apiKeyHeaders()[0])->assertOk());
})->with([
    'API' => [fn () => apiUrl('tienda/articulos'), fn () => Product::factory()->visible()->count(2)->create()],
    'artículos' => [fn () => route('tienda.products.index'), fn () => Product::factory()->count(2)->create()],
    'inventario' => [fn () => route('tienda.stock.index'), fn () => Product::factory()->withStock(3)->count(2)->create()],
    'movimientos' => [fn () => route('tienda.stock.history'), fn () => DB::table('shop_stock_movements')->insert([
        'product_id' => Product::factory()->withStock(3)->create()->id,
        'type' => 'entry', 'quantity' => 3, 'stock_after' => 3, 'created_at' => now(),
    ])],
    'promociones' => [fn () => route('tienda.promotions.index'), fn () => Promotion::factory()->count(2)->create()],
]);
