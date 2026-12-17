<?php

declare(strict_types=1);

use App\Enums\RevisionType;
use App\Modules\ModuleRegistry;
use App\Support\TruncatedContentFinder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Blog\Models\Article;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

beforeEach(function (): void {
    requiresModule('blog');
});

/**
 * Lo que guardaba el panel antes de la corrección: el mismo sanitizador, con el
 * límite de 20.000 bytes que trae de fábrica.
 */
function truncatedHtml(string $sentence = 'Una frase normal que se repite muchas veces'): string
{
    $sanitizer = new SymfonySanitizer((new HtmlSanitizerConfig)->allowElement('p'));

    return $sanitizer->sanitize(str_repeat("<p>{$sentence}</p>", 1000));
}

/**
 * @return list<array<string, mixed>>
 */
function detectedContent(array $options = []): array
{
    expect(Artisan::call('panel:detectar-recortes', ['--json' => true] + $options))->toBe(0);

    return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
}

it('señala lo que se guardó recortado y nada más', function (): void {
    $truncated = Article::factory()->create(['title' => 'El recortado', 'content' => truncatedHtml()]);
    Article::factory()->create(['content' => '<p>Corto.</p>']);
    Article::factory()->create(['content' => null]);
    Article::factory()->create(['content' => '']);
    Article::factory()->create(['content' => str_repeat('<p>Largo y completo.</p>', 3000)]);

    $found = detectedContent();

    expect($found)->toHaveCount(1)
        ->and($found[0])->toMatchArray([
            'tipo' => 'Artículo',
            'id' => $truncated->id,
            'titulo' => 'El recortado',
            'columna' => 'articles.content',
            'motivo' => 'recortado',
            'indicio' => 'alto',
            'en_papelera' => false,
        ]);
});

it('señala lo que se quedó vacío si antes tenía texto', function (): void {
    $emptied = Article::factory()->create(['title' => 'El vaciado', 'content' => '']);
    $neverWritten = Article::factory()->create(['title' => 'Sin empezar', 'content' => '']);

    foreach ([[$emptied, '<p>Lo que había antes.</p>'], [$emptied, ''], [$neverWritten, '']] as [$article, $content]) {
        $article->revisions()->create(['type' => RevisionType::Manual, 'snapshot' => ['content' => $content]]);
    }

    expect(detectedContent())->toHaveCount(1)
        ->{0}->toMatchArray(['id' => $emptied->id, 'motivo' => 'vacío', 'indicio' => 'alto', 'bytes' => 0]);

    // Con --vacios salen todos, y el que nunca tuvo texto con menos indicio.
    expect(array_column(detectedContent(['--vacios' => true]), 'indicio', 'id'))
        ->toBe([$emptied->id => 'alto', $neverWritten->id => 'medio']);

    $this->artisan('panel:detectar-recortes')->expectsOutputToContain('2 contenido(s) sin texto');
});

it('baja el indicio si el texto acaba bien', function (): void {
    Article::factory()->create(['content' => '<p>'.str_repeat('a', 19_990).'.</p>']);

    expect(detectedContent()[0]['indicio'])->toBe('medio');
});

it('incluye la papelera y los módulos apagados', function (): void {
    Article::factory()->create(['content' => truncatedHtml()])->delete();

    config()->set('modules.enabled', []);
    app()->forgetInstance(ModuleRegistry::class);

    $found = detectedContent();

    expect($found)->toHaveCount(1)
        ->and($found[0]['en_papelera'])->toBeTrue();
});

it('respeta el margen que se le pida', function (): void {
    Article::factory()->create(['content' => '<p>'.str_repeat('a', 17_993).'</p>']);

    expect(detectedContent())->toBe([])
        ->and(detectedContent(['--margen' => 2000]))->toHaveCount(1);

    $this->artisan('panel:detectar-recortes', ['--margen' => 'mucho'])->assertExitCode(2);
});

it('solo lee: no escribe nada en la base de datos', function (): void {
    Article::factory()->create(['content' => truncatedHtml()]);

    $before = DB::table('articles')->get()->toJson();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->artisan('panel:detectar-recortes')
        ->expectsOutputToContain('No se ha modificado nada')
        ->assertSuccessful();

    expect($queries)->not->toBe([])
        ->each->toMatch('/^\s*select/i')
        ->and(DB::table('articles')->get()->toJson())->toBe($before);
});

it('lo dice cuando no hay nada que revisar', function (): void {
    $this->artisan('panel:detectar-recortes')
        ->expectsOutputToContain('No hay contenido con indicios')
        ->assertSuccessful();
});

it('las columnas que declara cada módulo existen', function (): void {
    $types = app(TruncatedContentFinder::class)->types();

    expect($types)->not->toBe([]);

    foreach ($types as $type) {
        expect(Schema::hasColumns((new $type->model)->getTable(), $type->htmlColumns))->toBeTrue($type->alias);
    }
});
