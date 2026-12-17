<?php

declare(strict_types=1);

use App\Actions\PruneExpiredCache;
use App\Models\Setting;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\ApiCache;
use App\Support\ApiCatalog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Blog\Models\Article;
use Modules\Blog\Models\Category;
use Tests\Support\TemporaryInstallation;

beforeEach(function (): void {
    config()->set('api.require_key', true);
    config()->set('api.cache_seconds', 300);
});

/*
|--------------------------------------------------------------------------
| Funcionamiento básico
|--------------------------------------------------------------------------
*/

it('sirve la segunda petición desde la caché', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    Article::factory()->published()->create(['title' => 'Primero']);

    $first = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();
    expect($first->headers->get('X-Cache'))->toBe('MISS');

    $second = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();
    expect($second->headers->get('X-Cache'))->toBe('HIT')
        ->and($second->json())->toBe($first->json());
});

it('no cachea nada cuando el plazo es cero', function (): void {
    requiresModule('blog');

    config()->set('api.cache_seconds', 0);

    [$headers] = apiKeyHeaders();
    Article::factory()->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'));

    $response = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();

    expect($response->headers->get('X-Cache'))->toBeNull();
});

it('guarda por separado cada combinación de parámetros', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    Article::factory()->count(4)->published()->create();

    $uno = $this->withHeaders($headers)->getJson(apiUrl('articulos?por_pagina=1'))->assertOk();
    $dos = $this->withHeaders($headers)->getJson(apiUrl('articulos?por_pagina=2'))->assertOk();

    expect($uno->json('datos'))->toHaveCount(1)
        ->and($dos->json('datos'))->toHaveCount(2)
        ->and($dos->headers->get('X-Cache'))->toBe('MISS');
});

it('comparte entrada aunque los parámetros vengan en otro orden', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    Article::factory()->count(3)->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos?por_pagina=2&pagina=1'))->assertOk();

    $segunda = $this->withHeaders($headers)->getJson(apiUrl('articulos?pagina=1&por_pagina=2'))->assertOk();

    expect($segunda->headers->get('X-Cache'))->toBe('HIT');
});

/*
|--------------------------------------------------------------------------
| Invalidación
|--------------------------------------------------------------------------
*/

it('deja de servir lo viejo en cuanto se publica un artículo', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    Article::factory()->published()->create(['title' => 'El primero']);

    $antes = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();
    expect($antes->json('datos'))->toHaveCount(1);

    // Se cachea…
    $this->withHeaders($headers)->getJson(apiUrl('articulos'));

    // …y ahora entra uno nuevo.
    Article::factory()->published()->create(['title' => 'El segundo']);

    $despues = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();

    expect($despues->headers->get('X-Cache'))->toBe('MISS')
        ->and($despues->json('datos'))->toHaveCount(2);
});

it('se invalida al cambiar cualquier cosa que sirva la API', function (string $action): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    $article = Article::factory()->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'));
    expect($this->withHeaders($headers)->getJson(apiUrl('articulos'))->headers->get('X-Cache'))->toBe('HIT');

    match ($action) {
        'editar artículo' => $article->update(['title' => 'Otro título']),
        'borrar artículo' => $article->delete(),
        'crear categoría' => Category::factory()->create(),
        'cambiar la configuración' => Setting::current()->forceFill(['site_name' => 'Otro'])->save(),
    };

    expect($this->withHeaders($headers)->getJson(apiUrl('articulos'))->headers->get('X-Cache'))->toBe('MISS');
})->with(['editar artículo', 'borrar artículo', 'crear categoría', 'cambiar la configuración']);

it('sube la versión al vaciar, sin borrar entradas una a una', function (): void {
    $before = ApiCache::version();

    ApiCache::flush();

    expect(ApiCache::version())->toBeGreaterThan($before);
});

/*
|--------------------------------------------------------------------------
| Lo que NO debe cachearse
|--------------------------------------------------------------------------
*/

it('no cachea las respuestas de error', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();

    $this->withHeaders($headers)->getJson(apiUrl('articulos/no-existe'))->assertNotFound();

    // Ahora sí existe: si el 404 se hubiese cacheado, seguiría fallando.
    $article = Article::factory()->published()->create(['title' => 'Ya existe']);

    $this->withHeaders($headers)
        ->getJson(apiUrl('articulos/'.$article->slug))
        ->assertOk()
        ->assertJsonPath('datos.titulo', 'Ya existe');
});

it('una clave revocada deja de servir aunque la respuesta esté cacheada', function (): void {
    requiresModule('blog');

    [$headers, $key] = apiKeyHeaders();
    Article::factory()->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();
    $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();

    $key->revoke();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertForbidden();
});

it('sigue contando el uso de la clave aunque responda la caché', function (): void {
    requiresModule('blog');

    [$headers, $key] = apiKeyHeaders();
    Article::factory()->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'));
    $this->withHeaders($headers)->getJson(apiUrl('articulos'));
    $this->withHeaders($headers)->getJson(apiUrl('articulos'));

    expect($key->refresh()->requests_count)->toBe(3);
});

it('no mezcla la cabecera de CORS de un dominio con la de otro', function (): void {
    requiresModule('blog');

    [$headers] = apiKeyHeaders();
    Article::factory()->published()->create();

    config()->set('api.allowed_origins', ['https://www.una.com', 'https://www.otra.com']);

    $una = $this->withHeaders($headers + ['Origin' => 'https://www.una.com'])
        ->getJson(apiUrl('articulos'))
        ->assertOk();

    // La segunda sale de la caché, pero la cabecera debe ser la suya.
    $otra = $this->withHeaders($headers + ['Origin' => 'https://www.otra.com'])
        ->getJson(apiUrl('articulos'))
        ->assertOk();

    expect($una->headers->get('Access-Control-Allow-Origin'))->toBe('https://www.una.com')
        ->and($otra->headers->get('X-Cache'))->toBe('HIT')
        ->and($otra->headers->get('Access-Control-Allow-Origin'))->toBe('https://www.otra.com');
});

/*
|--------------------------------------------------------------------------
| Vaciado desde el panel
|--------------------------------------------------------------------------
*/

it('el superadministrador puede vaciar la caché a mano', function (): void {
    requiresModule('blog');

    $this->seed(RolesAndPermissionsSeeder::class);
    $superAdmin = User::factory()->superAdmin()->create();

    [$headers] = apiKeyHeaders();
    Article::factory()->published()->create();

    $this->withHeaders($headers)->getJson(apiUrl('articulos'));
    expect($this->withHeaders($headers)->getJson(apiUrl('articulos'))->headers->get('X-Cache'))->toBe('HIT');

    $this->actingAs($superAdmin)
        ->from(route('api.connection'))
        ->post(route('api.connection.flush'))
        ->assertSessionHas('success');

    expect($this->withHeaders($headers)->getJson(apiUrl('articulos'))->headers->get('X-Cache'))->toBe('MISS');
});

it('el editor no puede vaciar la caché', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $editor = User::factory()->editor()->create();

    $this->actingAs($editor)->post(route('api.connection.flush'))->assertForbidden();
});

it('la primerísima invalidación también invalida', function (): void {
    requiresModule('blog');

    // Con la caché recién estrenada, la clave de versión todavía no existe.
    // Es el caso de un despliegue nuevo: alguien lee la API, se publica un
    // artículo y lo publicado tiene que verse ya.
    [$headers] = apiKeyHeaders();

    $response = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();
    expect($response->json('datos'))->toHaveCount(0);

    Article::factory()->published()->create(['title' => 'El primero de todos']);

    $despues = $this->withHeaders($headers)->getJson(apiUrl('articulos'))->assertOk();

    expect($despues->headers->get('X-Cache'))->toBe('MISS')
        ->and($despues->json('datos.0.titulo'))->toBe('El primero de todos');
});

/*
|--------------------------------------------------------------------------
| Crecimiento acotado
|--------------------------------------------------------------------------
*/

/**
 * Pide dos direcciones seguidas y dice si la segunda salió de la caché.
 */
function sharesCache(string $first, string $second): bool
{
    [$headers] = apiKeyHeaders();

    test()->getJson(apiUrl($first), $headers)->assertOk();

    return test()->getJson(apiUrl($second), $headers)->assertOk()->headers->get('X-Cache') === 'HIT';
}

it('ignora los parámetros que el endpoint no declara', function (string $query): void {
    requiresModule('blog');
    Article::factory()->published()->create();

    expect(sharesCache('articulos?por_pagina=5', 'articulos?por_pagina=5&'.$query))->toBeTrue();
})->with(['utm_source=boletin', '_=1734450000', 'x[]=1&x[]=2', 'POR_PAGINA=9']);

it('trata como iguales las formas de pedir lo mismo', function (string $first, string $second): void {
    requiresModule('blog');
    Article::factory()->published()->hasAttached(Category::factory()->create(['name' => 'Noticias']), [], 'categories')->create();

    expect(sharesCache($first, $second))->toBeTrue();
})->with([
    'página por defecto' => ['articulos', 'articulos?pagina=1'],
    'página inválida' => ['articulos', 'articulos?pagina=abc'],
    'pagina y page' => ['articulos?pagina=1', 'articulos?page=1'],
    'más del máximo por página' => ['articulos?por_pagina=50', 'articulos?por_pagina=99999'],
    'ceros delante' => ['articulos?por_pagina=5', 'articulos?por_pagina=005'],
    'mayúsculas en un filtro' => ['articulos?categoria=noticias', 'articulos?categoria=NOTICIAS'],
    'filtro vacío' => ['articulos', 'articulos?categoria='],
]);

it('no confunde peticiones que sí son distintas', function (string $first, string $second): void {
    requiresModule('blog');
    Article::factory()->published()->count(3)->hasAttached(Category::factory()->create(['name' => 'Noticias']), [], 'categories')->create();

    expect(sharesCache($first, $second))->toBeFalse();
})->with([
    'otra página' => ['articulos?por_pagina=1', 'articulos?por_pagina=1&page=2'],
    'otro tamaño' => ['articulos?por_pagina=1', 'articulos?por_pagina=2'],
    'con filtro y sin él' => ['articulos', 'articulos?categoria=noticias'],
    'otro endpoint' => ['categorias', 'etiquetas'],
]);

it('no guarda lo que cualquiera puede variar sin fin', function (string $path): void {
    requiresModule('blog');
    Article::factory()->published()->create(['title' => 'Persianas venecianas']);

    expect(sharesCache($path, $path))->toBeFalse();
})->with([
    'búsqueda libre' => 'articulos?buscar=persianas',
    'categoría que no existe' => 'articulos?categoria=inventada-1234',
    'página que no existe' => 'articulos?pagina=999',
    'un texto larguísimo' => 'articulos?etiqueta='.str_repeat('a', 300),
]);

it('deja de guardar al llegar al tope y sigue respondiendo', function (): void {
    requiresModule('blog');
    config()->set('api.cache_max_entries', 3);
    Article::factory()->published()->count(10)->create();

    foreach (range(1, 5) as $size) {
        sharesCache("articulos?por_pagina={$size}", 'estado');
    }

    expect(sharesCache('articulos?por_pagina=1', 'articulos?por_pagina=1'))->toBeTrue()
        ->and(sharesCache('articulos?por_pagina=5', 'articulos?por_pagina=5'))->toBeFalse();

    // En el plazo siguiente vuelve a haber sitio.
    $this->travel(6)->minutes();

    expect(sharesCache('articulos?por_pagina=5', 'articulos?por_pagina=5'))->toBeTrue();
});

it('todo lo que lee un controlador de la API está declarado en su endpoint', function (): void {
    // Si un controlador leyera un filtro sin declararlo, la caché no lo tendría
    // en cuenta y contestaría a una petición con la respuesta de otra.
    $declared = ['page'];

    foreach (ApiCatalog::all() as $endpoint) {
        $declared = [...$declared, ...array_column($endpoint->parameters, 'name')];
    }

    $files = glob(base_path('app/Http/Controllers/Api/*.php')) ?: [];

    foreach (app(ModuleRegistry::class)->keys() as $module) {
        $files = [...$files, ...(glob(app(ModuleRegistry::class)->path($module, 'Http/Controllers/Api').'/*.php') ?: [])];
    }

    $read = [];

    foreach ($files as $file) {
        preg_match_all('/\$request->(?!route|attributes|header)\w+\(\s*[\'"](\w+)[\'"]/', (string) file_get_contents($file), $matches);
        $read = [...$read, ...$matches[1]];
    }

    expect(array_values(array_diff(array_unique($read), $declared)))->toBe([]);
});

it('no enseña cómo se guarda cada parámetro', function (): void {
    expect(json_encode(ApiCatalog::endpoints()))->not->toContain('"cache"');
});

it('retira lo caducado de los almacenes que no lo hacen solos', function (string $driver): void {
    $installation = new TemporaryInstallation;
    config()->set('cache.default', $driver);
    config()->set('cache.stores.file.path', $installation->root.'/cache');
    Cache::forgetDriver($driver);
    Cache::put('corta', 'x', 60);
    Cache::put('larga', 'x', 3600);
    Cache::forever('siempre', 'x');

    $this->travel(2)->minutes();

    expect(app(PruneExpiredCache::class)->handle())->toBe(1)
        ->and(Cache::get('larga'))->toBe('x')
        ->and(Cache::get('siempre'))->toBe('x');

    $installation->remove();
})->with(['database', 'file']);

it('la limpieza no toca archivos que no son de la caché', function (): void {
    $installation = new TemporaryInstallation;
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', $installation->root.'/cache');
    mkdir($installation->root.'/cache');
    file_put_contents($installation->root.'/cache/.gitignore', '0000000000');

    expect(app(PruneExpiredCache::class)->handle())->toBe(0)
        ->and($installation->root.'/cache/.gitignore')->toBeFile();

    $installation->remove();
});

it('la API retira lo caducado después de responder, sin ayuda del panel ni de cron', function (): void {
    config()->set('cache.default', 'database');
    Cache::put('corta', 'x', 60);
    $this->travel(10)->minutes();

    [$headers] = apiKeyHeaders();
    $this->getJson(apiUrl('sitio'), $headers)->assertOk();

    expect(DB::table('cache')->where('key', 'like', '%corta')->exists())->toBeFalse();
});
