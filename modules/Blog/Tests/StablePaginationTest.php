<?php

declare(strict_types=1);

use App\Models\Redirect;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Blog\Models\Article;
use Modules\Blog\Models\Category;
use Modules\Blog\Models\Tag;

it('reparte los artículos con la misma fecha sin repetir ninguno', function (): void {
    // Lo que pasa al importar contenido o publicar varios de golpe.
    Article::factory()->published()->count(23)->create(['published_at' => now()->subDay()->startOfDay()]);

    $slugs = [];

    foreach (range(1, 5) as $page) {
        $data = $this->getJson(apiUrl("articulos?por_pagina=5&pagina={$page}"), apiKeyHeaders()[0])
            ->assertOk()
            ->json('datos');

        $slugs = [...$slugs, ...array_column($data, 'slug')];
    }

    // Todos, una sola vez, y a igualdad de fecha el último creado primero.
    expect($slugs)->toBe(Article::query()->orderByDesc('id')->pluck('slug')->all());
});

it('ordena sin empates los listados del blog', function (string $url, Closure $prepare): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->superAdmin()->create());
    $prepare();

    expectStablePagination(fn () => $this->get($url, apiKeyHeaders()[0])->assertOk());
})->with([
    'API' => [fn () => apiUrl('articulos'), fn () => Article::factory()->published()->count(2)->create()],
    'artículos' => [fn () => route('articles.index'), fn () => Article::factory()->count(2)->create()],
    'categorías' => [fn () => route('categories.index'), fn () => Category::factory()->count(2)->create()],
    'etiquetas' => [fn () => route('tags.index'), fn () => Tag::factory()->count(2)->create()],
    // El listado solo enseña las que apuntan a contenido de algún módulo.
    'redirecciones' => [fn () => route('redirects.index'), fn () => Redirect::factory()->create([
        'redirectable_type' => (new Article)->getMorphClass(),
        'redirectable_id' => Article::factory()->create()->id,
    ])],
]);
