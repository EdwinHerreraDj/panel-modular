<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Tienda\Models\Product;

/**
 * La descripción admite 50.000 caracteres, pero la columna mide bytes: lo que
 * cabe se guarda entero y lo que no, se rechaza con un aviso.
 */
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->editor = User::factory()->editor()->create();
});

it('guarda entera una descripción larga', function (): void {
    $description = '<p>'.implode('</p><p>', array_map(
        fn (int $number): string => "Característica {$number}: edición única ✨.",
        range(1, 900),
    )).'</p>';

    expect(strlen($description))->toBeGreaterThan(40_000);

    $this->actingAs($this->editor)
        ->post(route('tienda.products.store'), tiendaProductPayload(['description' => $description]))
        ->assertSessionHasNoErrors();

    expect(Product::query()->firstOrFail()->description)->toBe($description);
});

it('avisa en lugar de fallar si los caracteres caben pero los bytes no', function (): void {
    $this->actingAs($this->editor)
        ->post(route('tienda.products.store'), tiendaProductPayload(['description' => '<p>'.str_repeat('😀', 20_000).'</p>']))
        ->assertSessionHasErrors('description');

    expect(session('errors')->first('description'))->toContain('descripción')->toContain('63 KB')
        ->and(Product::query()->exists())->toBeFalse();
});
