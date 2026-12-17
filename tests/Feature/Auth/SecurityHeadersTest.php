<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;

const CSP = 'Content-Security-Policy';
const CSP_REPORT = 'Content-Security-Policy-Report-Only';

/**
 * Fuentes de cada directiva de la política.
 *
 * @return array<string, list<string>>
 */
function cspDirectives(TestResponse $response, string $header = CSP_REPORT): array
{
    $directives = [];

    foreach (explode('; ', (string) $response->headers->get($header)) as $directive) {
        $parts = explode(' ', $directive);
        $directives[array_shift($parts)] = $parts;
    }

    return $directives;
}

/*
|--------------------------------------------------------------------------
| Política de contenido
|--------------------------------------------------------------------------
*/

it('empieza en observación, sin bloquear nada', function (): void {
    $response = $this->get(route('login'))->assertOk();

    expect($response->headers->has(CSP_REPORT))->toBeTrue()
        ->and($response->headers->has(CSP))->toBeFalse();
});

it('se activa y se desactiva por instalación', function (string $mode, bool $observes, bool $enforces): void {
    config()->set('security.csp.mode', $mode);

    $response = $this->get(route('login'))->assertOk();

    expect($response->headers->has(CSP_REPORT))->toBe($observes)
        ->and($response->headers->has(CSP))->toBe($enforces);
})->with([
    'observar' => ['report-only', true, false],
    'activa' => ['enforce', false, true],
    'apagada' => ['off', false, false],
    // Un error al escribirlo ni apaga la política ni deja el panel en blanco.
    'mal escrito' => ['enforced', true, false],
]);

it('no deja ejecutar scripts sin la marca de la página', function (): void {
    $directives = cspDirectives($this->get(route('login')));

    expect($directives['script-src'])->toContain("'self'")
        ->and($directives['script-src'])->not->toContain("'unsafe-inline'")
        ->and($directives['script-src'])->not->toContain("'unsafe-eval'")
        ->and($directives['style-src'])->not->toContain("'unsafe-inline'")
        ->and($directives['object-src'])->toBe(["'none'"])
        ->and($directives['base-uri'])->toBe(["'self'"])
        ->and($directives['frame-ancestors'])->toBe(["'none'"]);
});

it('todos los scripts en línea de la plantilla llevan la marca', function (): void {
    $response = $this->get(route('login'));

    preg_match("/'nonce-([^']+)'/", implode(' ', cspDirectives($response)['script-src']), $matches);
    $nonce = $matches[1] ?? null;

    expect($nonce)->not->toBeNull()
        ->and(strlen($nonce))->toBeGreaterThanOrEqual(32);

    preg_match_all('/<script\b([^>]*)>/', (string) $response->getContent(), $scripts);

    // Los datos de Inertia van en un bloque JSON, que el navegador no ejecuta.
    $executable = array_filter($scripts[1], fn (string $attributes): bool => ! str_contains($attributes, 'application/json'));

    expect($executable)->not->toBeEmpty();

    foreach ($executable as $attributes) {
        expect($attributes)->toContain('nonce="'.$nonce.'"');
    }

    $response->assertSee('<meta property="csp-nonce" nonce="'.$nonce.'">', false);
});

it('la marca cambia en cada página', function (): void {
    $first = cspDirectives($this->get(route('login')))['script-src'];
    $second = cspDirectives($this->get(route('login')))['script-src'];

    expect($first)->not->toBe($second);
});

it('admite los vídeos y las imágenes que admite el contenido', function (): void {
    config()->set('filesystems.disks.otro', ['driver' => 'local', 'root' => sys_get_temp_dir(), 'url' => 'https://cdn.test:8443/media']);
    config()->set('media.disk', 'otro');

    $directives = cspDirectives($this->get(route('login')));

    expect($directives['frame-src'])->toContain('https://www.youtube.com')
        ->and($directives['frame-src'])->not->toContain('*')
        ->and($directives['img-src'])->toContain('https://cdn.test:8443', 'blob:', 'data:');
});

it('solo va en las páginas, no en los datos', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $response = $this->actingAs(User::factory()->superAdmin()->create())->getJson(route('media.picker'))->assertOk();

    expect($response->headers->has(CSP_REPORT))->toBeFalse();
});

it('la API pública no cambia', function (): void {
    $response = $this->getJson(apiUrl('estado'))->assertOk();

    expect($response->headers->has(CSP_REPORT))->toBeFalse()
        ->and($response->headers->has(CSP))->toBeFalse();
});

it('puede enviar los avisos a una dirección', function (): void {
    expect(cspDirectives($this->get(route('login'))))->not->toHaveKey('report-uri');

    config()->set('security.csp.report_uri', 'https://avisos.test/csp');

    expect(cspDirectives($this->get(route('login')))['report-uri'])->toBe(['https://avisos.test/csp']);
});

/*
|--------------------------------------------------------------------------
| Cookie de sesión
|--------------------------------------------------------------------------
*/

it('en producción la cookie de sesión solo viaja cifrada', function (string $env, string $url, string $variable, string $expected): void {
    // En otro proceso: la configuración se lee al arrancar.
    $result = Process::path(base_path())
        ->env(['APP_ENV' => $env, 'APP_URL' => $url, 'SESSION_SECURE_COOKIE' => $variable])
        ->run([PHP_BINARY, 'artisan', 'tinker', '--execute=echo json_encode(config("session.secure"));']);

    expect(trim($result->output()))->toBe($expected);
})->with([
    'producción' => ['production', 'https://panel.test', 'false', 'true'],
    'producción sin certificado' => ['production', 'http://panel.test', 'false', 'false'],
    'en local no se toca' => ['local', 'http://localhost:8000', 'false', 'false'],
    'local con https a propósito' => ['local', 'https://panel.test', 'true', 'true'],
]);
