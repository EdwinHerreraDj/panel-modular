<?php

declare(strict_types=1);

use App\Enums\RevisionType;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Blog\Models\Article;

/**
 * Un artículo largo tiene que sobrevivir a todos los caminos por los que pasa:
 * guardar, autoguardar, restaurar una versión y salir por la API.
 */
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->editor = User::factory()->editor()->create();
    $this->long = '<p>'.implode('</p><p>', array_map(
        fn (int $number): string => "Párrafo {$number}: el otoño llegó con niebla 🌫️.",
        range(1, 1500),
    )).'</p>';
});

it('guarda entero un artículo largo y lo sirve entero por la API', function (): void {
    $this->actingAs($this->editor)
        ->post(route('articles.store'), articlePayload([
            'title' => 'Uno muy largo',
            'content' => $this->long,
            'status' => 'published',
        ]))
        ->assertSessionHasNoErrors();

    $article = Article::query()->where('title', 'Uno muy largo')->firstOrFail();

    expect($article->content)->toBe($this->long)
        ->and($article->content_text)->toContain('Párrafo 1500:');

    [$headers] = apiKeyHeaders();
    $response = $this->getJson(apiUrl('articulos/'.$article->slug), $headers)->assertOk();

    expect($response->json('datos.contenido_html'))->toBe($this->long);
});

it('no recorta el autoguardado', function (): void {
    $article = Article::factory()->by($this->editor)->create();

    $this->actingAs($this->editor)
        ->postJson(route('articles.autosave', $article), ['title' => 'Título', 'content' => $this->long])
        ->assertOk();

    $autosave = $article->revisions()->where('type', RevisionType::Autosave->value)->firstOrFail();

    expect($autosave->snapshot['content'])->toBe($this->long);
});

it('restaura entera una versión larga', function (): void {
    $article = Article::factory()->by($this->editor)->create();

    foreach ([$this->long, '<p>Versión corta.</p>'] as $content) {
        $this->actingAs($this->editor)
            ->post(route('articles.update', $article), articlePayload(['content' => $content]))
            ->assertSessionHasNoErrors();
    }

    $revision = $article->revisions()->oldest('id')->get()
        ->first(fn ($revision): bool => ($revision->snapshot['content'] ?? null) === $this->long);

    $this->actingAs($this->editor)
        ->post(route('articles.revisions.restore', [$article, $revision]))
        ->assertSessionHasNoErrors();

    expect($article->fresh()->content)->toBe($this->long);
});

it('admite justo el máximo, medido en bytes', function (): void {
    config()->set('sanitizer.max_bytes', 30_000);

    // Con el `<p>` y el `</p>` son exactamente 30.000 bytes, en 7.500 caracteres.
    $fits = '<p>'.str_repeat('😀', 7_498).'a</p>';

    expect(strlen($fits))->toBe(30_000);

    $this->actingAs($this->editor)
        ->post(route('articles.store'), articlePayload(['title' => 'Cabe', 'content' => $fits]))
        ->assertSessionHasNoErrors();

    expect(Article::query()->where('title', 'Cabe')->firstOrFail()->content)->toBe($fits);

    $this->actingAs($this->editor)
        ->post(route('articles.store'), articlePayload(['title' => 'No cabe', 'content' => str_replace('a</p>', 'aa</p>', $fits)]))
        ->assertSessionHasErrors('content');

    expect(Article::query()->where('title', 'No cabe')->exists())->toBeFalse();
});

it('avisa en el formulario, y no guarda nada, si el texto no se puede limpiar entero', function (string $content, string $message): void {
    $article = Article::factory()->create(['content' => '<p>Lo de antes</p>']);

    $this->actingAs($this->editor)
        ->post(route('articles.update', $article), articlePayload(['content' => $content]))
        ->assertSessionHasErrors('content');

    expect(session('errors')->first('content'))->toContain($message)
        ->and($article->fresh()->content)->toBe('<p>Lo de antes</p>');

    // La copia automática avisa igual, en lugar de dar un error 500.
    $this->postJson(route('articles.autosave', $article), ['title' => 'x', 'content' => $content])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('content');
})->with([
    'demasiado largo' => [fn (): string => '<p>'.str_repeat('a', 500_000).'</p>', 'demasiado largo'],
    'demasiadas etiquetas' => [fn (): string => str_repeat('<p>a</p>', 30_000), 'demasiado formato'],
    'demasiado anidado' => [fn (): string => str_repeat('<blockquote>', 300).'a', 'unas dentro de otras'],
]);

it('explica por qué no se puede restaurar una versión que ya no cabe', function (): void {
    $article = Article::factory()->create(['content' => $this->long]);

    $this->actingAs($this->editor)
        ->post(route('articles.update', $article), articlePayload(['content' => $this->long]))
        ->assertSessionHasNoErrors();

    $revision = $article->revisions()->firstOrFail();
    config()->set('sanitizer.max_bytes', 1_000);

    $this->from(route('articles.edit', $article))
        ->post(route('articles.revisions.restore', [$article, $revision]))
        ->assertRedirect(route('articles.edit', $article))
        ->assertSessionHas('error');

    expect($article->fresh()->content)->toBe($this->long);
});
