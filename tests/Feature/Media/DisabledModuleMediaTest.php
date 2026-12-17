<?php

declare(strict_types=1);

use App\Actions\Media\SyncMediaUsage;
use App\Models\Media;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Catalogo\Models\Product as CatalogoProduct;
use Modules\Tienda\Models\Product as TiendaProduct;

/**
 * Apagar un módulo no borra su contenido: al volver a encenderlo, sus imágenes
 * tienen que seguir ahí. Mientras tanto la biblioteca no sabe qué contenido es,
 * pero sí que el archivo está en uso.
 */
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->superAdmin = User::factory()->superAdmin()->create();
    Storage::fake('public');

    $this->media = Media::factory()->create(['name' => 'Foto del módulo apagado']);

    foreach ($this->media->allPaths() as $path) {
        Storage::disk('public')->put($path, 'contenido');
    }

    DB::table('media_usages')->insert([
        'media_id' => $this->media->id,
        'usable_type' => 'apagado.product',
        'usable_id' => 7,
        'role' => 'image',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

function expectMediaIntact(Media $media): void
{
    foreach ($media->allPaths() as $path) {
        Storage::disk('public')->assertExists($path);
    }

    expect(Media::withTrashed()->whereKey($media->id)->exists())->toBeTrue()
        ->and(DB::table('media_usages')->where('media_id', $media->id)->count())->toBe(1);
}

it('no deja borrar un archivo que usa un módulo apagado, y lo explica', function (): void {
    $this->actingAs($this->superAdmin)
        ->from(route('media.index'))
        ->delete(route('media.destroy', $this->media))
        ->assertRedirect(route('media.index'))
        ->assertSessionHasErrors('media');

    expect(session('errors')->first('media'))->toContain('módulo desactivado')
        ->and($this->media->fresh()->trashed())->toBeFalse();

    expectMediaIntact($this->media);
});

it('enseña ese uso en la ficha del archivo', function (): void {
    $this->actingAs($this->superAdmin)
        ->getJson(route('media.show', $this->media))
        ->assertOk()
        ->assertJsonCount(1, 'usages')
        ->assertJsonPath('usages.0.label', 'Contenido de un módulo desactivado');
});

it('mezcla usos de módulos activos y apagados sin fallar', function (): void {
    DB::table('media_usages')->insert([
        'media_id' => $this->media->id,
        'usable_type' => $this->superAdmin->getMorphClass(),
        'usable_id' => $this->superAdmin->id,
        'role' => 'avatar',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->superAdmin)
        ->from(route('media.index'))
        ->delete(route('media.destroy', $this->media))
        ->assertSessionHasErrors('media');

    expect(session('errors')->first('media'))
        ->toContain($this->superAdmin->name)
        ->toContain('módulo desactivado');
});

it('no lo elimina definitivamente aunque ya estuviera en la papelera', function (): void {
    $this->media->delete();

    $this->actingAs($this->superAdmin)
        ->from(route('media.index'))
        ->delete(route('media.purge', $this->media))
        ->assertSessionHasErrors('media');

    expectMediaIntact($this->media);
});

it('lo conserva al vaciar la papelera', function (): void {
    $this->media->delete();

    $this->actingAs($this->superAdmin)
        ->from(route('media.index'))
        ->delete(route('media.trash.empty'))
        ->assertSessionHas('success');

    expectMediaIntact($this->media);
});

it('nombra el producto que usa la imagen al impedir el borrado', function (string $module, string $model): void {
    requiresModule($module);

    $product = $model::factory()->create(['name' => 'Silla de roble']);
    $media = Media::factory()->create();
    app(SyncMediaUsage::class)->set($product, 'image', $media->id);

    $this->actingAs($this->superAdmin)
        ->from(route('media.index'))
        ->delete(route('media.destroy', $media))
        ->assertSessionHasErrors('media');

    expect(session('errors')->first('media'))->toContain('Silla de roble');
})->with([
    'catálogo' => ['catalogo', CatalogoProduct::class],
    'tienda' => ['tienda', TiendaProduct::class],
]);
