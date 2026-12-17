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

it('admite justo el máximo de caracteres aunque sean emojis', function (): void {
    config()->set('sanitizer.max_length', 30_000);

    $fits = '<p>'.str_repeat('😀', 29_993).'</p>';

    $this->actingAs($this->editor)
        ->post(route('articles.store'), articlePayload(['title' => 'Cabe', 'content' => $fits]))
        ->assertSessionHasNoErrors();

    expect(Article::query()->where('title', 'Cabe')->firstOrFail()->content)->toBe($fits);

    $this->actingAs($this->editor)
        ->post(route('articles.store'), articlePayload(['title' => 'No cabe', 'content' => $fits.'a']))
        ->assertSessionHasErrors('content');

    expect(Article::query()->where('title', 'No cabe')->exists())->toBeFalse();
});
