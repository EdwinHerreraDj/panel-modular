<?php

declare(strict_types=1);

use App\Support\Installation\PublicFiles;
use App\Support\Installation\WebReport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\TemporaryInstallation;

/**
 * Comprobar la instalación desde fuera, como la ve un navegador.
 */
beforeEach(function (): void {
    $this->installation = new TemporaryInstallation;
    app(PublicFiles::class)->publish($this->installation->build());

    config()->set('app.url', 'https://panel.test');
    Http::preventStrayRequests();
});

afterEach(function (): void {
    $this->installation->remove();
});

/**
 * Un sitio que funciona, con lo que se quiera cambiar.
 *
 * @param  array<string, mixed>  $overrides  Dirección => respuesta
 */
function fakeSite(array $overrides = []): void
{
    $page = '<script src="https://panel.test/build/assets/app-a1.js"></script>'
        .'<link href="https://panel.test/build/assets/app-a1.css">'
        .'<script data-page="app" type="application/json">{}</script>';

    Http::fake(function (Request $request) use ($overrides, $page) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (array_key_exists($path, $overrides)) {
            return value($overrides[$path]);
        }

        return match (true) {
            $path === route('login', absolute: false) => Http::response($page, 200, ['Set-Cookie' => 'panel-session=x; path=/; Secure; HttpOnly']),
            str_starts_with($path, '/build/'), str_ends_with($path, '/estado') => Http::response('ok'),
            default => Http::response('No encontrado', 404),
        };
    });
}

it('da por buena una instalación que se sirve bien', function (): void {
    fakeSite();

    foreach ((new WebReport)->run() as $check) {
        expect($check->level)->toBe('ok', $check->name.': '.$check->message);
    }
});

it('detecta que se puede descargar algo privado', function (string $file, string $contents): void {
    fakeSite(['/'.$file => Http::response($contents)]);

    $check = check((new WebReport)->run(), 'Web: privacidad');

    expect($check->isError())->toBeTrue()
        ->and($check->message)->toContain($file);
})->with([
    ['.env', "APP_NAME=Panel\nAPP_KEY=base64:xxx"],
    ['.git/HEAD', 'ref: refs/heads/main'],
    ['composer.json', '{"require": {}}'],
    ['storage/logs/laravel.log', '[2026-12-17] production.ERROR: Algo'],
]);

it('no confunde una página de inicio para todo con un archivo privado', function (): void {
    fakeSite(['/.env' => Http::response('<html>Bienvenido</html>')]);

    expect(check((new WebReport)->run(), 'Web: privacidad')->level)->toBe('ok');
});

it('detecta que la web sirve otra carpeta', function (array $overrides): void {
    fakeSite($overrides);

    $check = check((new WebReport)->run(), 'Web: recursos');

    expect($check->isError())->toBeTrue()
        ->and($check->fix)->toContain('panel:publicar');
})->with([
    'los recursos no están' => [fn () => ['/build/assets/app-a1.js' => Http::response('', 404)]],
    'son los de otra compilación' => [fn () => [route('login', absolute: false) => Http::response('<script src="/build/assets/app-vieja.js"></script> data-page')]],
    'apunta al servidor de desarrollo' => [fn () => [route('login', absolute: false) => Http::response('<script src="http://localhost:5173/app.tsx"></script> data-page')]],
]);

it('avisa de una pantalla de acceso rota o una API caída', function (): void {
    fakeSite([route('login', absolute: false) => Http::response('Error', 500), '/api/v1/estado' => Http::response('', 500)]);

    $checks = (new WebReport)->run();

    expect(check($checks, 'Web')->isError())->toBeTrue()
        ->and(check($checks, 'Web: API')->isError())->toBeTrue();
});

it('avisa de una cookie que no va cifrada', function (): void {
    fakeSite([route('login', absolute: false) => Http::response('data-page', 200, ['Set-Cookie' => 'panel-session=x; path=/; HttpOnly'])]);

    expect(check((new WebReport)->run(), 'Web: cookies')->isWarning())->toBeTrue();
});

it('explica que no llega al dominio en lugar de romperse', function (): void {
    Http::fake(fn () => throw new ConnectionException('Could not resolve host'));

    $checks = (new WebReport)->run();

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->isError())->toBeTrue()
        ->and($checks[0]->message)->toContain('https://panel.test');
});

it('con el secreto pasa en modo mantenimiento', function (): void {
    fakeSite(['/secreto-1234' => Http::response('', 200)]);

    (new WebReport)->run('secreto-1234');

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/secreto-1234'));
});

it('el comando solo sale a la web si se le pide', function (): void {
    fakeSite();

    $this->artisan('panel:comprobar --despliegue')->run();
    Http::assertNothingSent();

    $this->artisan('panel:comprobar --despliegue --web')->expectsOutputToContain('Web: recursos')->assertSuccessful()->run();
});
