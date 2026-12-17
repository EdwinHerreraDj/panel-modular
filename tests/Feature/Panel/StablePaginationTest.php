<?php

declare(strict_types=1);

use App\Models\Media;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

/**
 * Los listados del núcleo desempatan siempre por la clave.
 */
beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->superAdmin()->create());
});

it('ordena sin empates', function (string $route, Closure $prepare): void {
    $prepare();

    expectStablePagination(fn () => $this->get(route($route))->assertOk());
})->with([
    'usuarios' => ['users.index', fn () => User::factory()->count(2)->create()],
    'biblioteca' => ['media.index', fn () => Media::factory()->count(2)->create()],
    'selector de imágenes' => ['media.picker', fn () => Media::factory()->count(2)->create()],
    'auditoría' => ['activity-logs.index', fn () => DB::table('activity_logs')->insert([
        'subject_type' => 'user', 'subject_id' => 1, 'event' => 'updated', 'description' => 'Algo', 'created_at' => now(),
    ])],
    'accesos' => ['auth-logs.index', fn () => DB::table('auth_logs')->insert([
        'event' => 'login', 'created_at' => now(),
    ])],
]);
