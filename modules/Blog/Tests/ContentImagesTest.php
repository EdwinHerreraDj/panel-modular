<?php

declare(strict_types=1);

use App\Models\Media;
use App\Models\User;
use App\Support\HtmlSanitizer;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Storage;
use Modules\Blog\Models\Article;

/**
 * Imágenes de la biblioteca colocadas entre el texto de un artículo.
 */
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->editor = User::factory()->editor()->create();
    Storage::fake('public');
    config()->set('app.url', 'https://panel.ejemplo.es');
    HtmlSanitizer::flush();
});

afterEach(fn () => HtmlSanitizer::flush());

/**
 * Una imagen de la biblioteca con su variante grande ya generada.
 */
function largeMedia(): Media
{
    $media = Media::factory()->create(['width' => 2800, 'height' => 1400]);
    $base = pathinfo($media->path, PATHINFO_FILENAME);

    $media->variants = [
        ...$media->variants,
        'large' => "biblioteca/variantes/{$base}-large.png",
        'large.webp' => "biblioteca/variantes/{$base}-large.webp",
    ];
    $media->save();

    return $media;
}

it('ofrece en el selector la variante grande con su dirección relativa y sus medidas', function (): void {
    $media = largeMedia();
    $base = pathinfo($media->path, PATHINFO_FILENAME);

    $item = collect($this->actingAs($this->editor)->getJson(route('media.picker'))->assertOk()->json('data'))
        ->firstWhere('id', $media->id);

    expect($item['content_url'])->toBe("/storage/biblioteca/variantes/{$base}-large.webp")
        ->and($item['content_size'])->toBe(['width' => 1400, 'height' => 700]);
});

it('conserva al guardar las imágenes de la biblioteca y quita las de fuera', function (): void {
    $media = largeMedia();
    $src = '/storage/biblioteca/variantes/'.pathinfo($media->path, PATHINFO_FILENAME).'-large.webp';
    $article = Article::factory()->by($this->editor)->create();

    $this->actingAs($this->editor)
        ->post(route('articles.update', $article), articlePayload([
            'title' => $article->title,
            'content' => '<p>Antes.</p>'
                ."<img src=\"{$src}\" alt=\"La casa\" width=\"1400\" height=\"700\" loading=\"lazy\">"
                .'<img src="https://otra-web.com/foto.jpg" alt="Ajena">'
                .'<img src="data:image/png;base64,AAAA" alt="Pegada">'
                .'<p>Después.</p>',
        ]))
        ->assertSessionHasNoErrors();

    expect($article->fresh()->content)->toBe(
        "<p>Antes.</p><img src=\"{$src}\" alt=\"La casa\" width=\"1400\" height=\"700\" loading=\"lazy\"><p>Después.</p>",
    );
});

it('anota la imagen como usada y no deja enviarla a la papelera', function (): void {
    $media = largeMedia();
    $base = pathinfo($media->path, PATHINFO_FILENAME);
    $article = Article::factory()->by($this->editor)->create();

    $this->actingAs($this->editor)->post(route('articles.update', $article), articlePayload([
        'title' => $article->title,
        'content' => "<p>Texto.</p><img src=\"/storage/biblioteca/variantes/{$base}-large.webp\" alt=\"\">",
    ]))->assertSessionHasNoErrors();

    $this->assertDatabaseHas('media_usages', [
        'media_id' => $media->id,
        'usable_id' => $article->id,
        'role' => 'content',
    ]);

    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)
        ->delete(route('media.destroy', $media))
        ->assertSessionHasErrors('media');

    expect($media->fresh()->trashed())->toBeFalse();
});

it('libera la imagen al quitarla del texto', function (): void {
    $media = largeMedia();
    $base = pathinfo($media->path, PATHINFO_FILENAME);
    $article = Article::factory()->by($this->editor)->create();

    $this->actingAs($this->editor)->post(route('articles.update', $article), articlePayload([
        'title' => $article->title,
        'content' => "<img src=\"/storage/biblioteca/variantes/{$base}-large.webp\" alt=\"\">",
    ]));

    $this->actingAs($this->editor)->post(route('articles.update', $article), articlePayload([
        'title' => $article->title,
        'content' => '<p>Ya sin imagen.</p>',
    ]))->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('media_usages', ['media_id' => $media->id, 'role' => 'content']);
});

it('entrega a la web las imágenes del texto con el dominio del panel', function (): void {
    [$headers] = apiKeyHeaders();

    $article = Article::factory()->published()->create([
        'content' => '<p>Texto.</p><img src="/storage/biblioteca/variantes/abc-large.webp" alt="Una calle">',
    ]);

    $this->withHeaders($headers)
        ->getJson(apiUrl('articulos/'.$article->slug))
        ->assertOk()
        ->assertJsonPath(
            'datos.contenido_html',
            '<p>Texto.</p><img src="https://panel.ejemplo.es/storage/biblioteca/variantes/abc-large.webp" alt="Una calle">',
        );
});

it('entrega la variante grande aunque se colocara el original recién subido', function (): void {
    [$headers] = apiKeyHeaders();

    $media = largeMedia();
    $base = pathinfo($media->path, PATHINFO_FILENAME);

    $article = Article::factory()->published()->create([
        'content' => "<img loading=\"lazy\" src=\"/storage/{$media->path}\" alt=\"Una plaza\" width=\"2800\" height=\"1400\">",
    ]);

    $this->withHeaders($headers)
        ->getJson(apiUrl('articulos/'.$article->slug))
        ->assertOk()
        ->assertJsonPath(
            'datos.contenido_html',
            "<img loading=\"lazy\" src=\"https://panel.ejemplo.es/storage/biblioteca/variantes/{$base}-large.webp\" alt=\"Una plaza\" width=\"1400\" height=\"700\">",
        );
});
