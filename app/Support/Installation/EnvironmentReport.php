<?php

declare(strict_types=1);

namespace App\Support\Installation;

use App\Enums\RoleName;
use App\Enums\UserStatus;
use App\Models\User;
use App\Modules\ModuleRegistry;
use App\Support\ApiDocumentation;
use App\Support\ContentSecurityPolicy;
use App\Support\HtmlSanitizer;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Comprueba que la instalación está lista para atender público.
 *
 * Este panel se instala una vez por cliente, así que la pregunta «¿me he dejado
 * algo?» se hace muchas veces. Aquí está la respuesta en un comando, con las
 * mismas comprobaciones siempre y con la solución escrita al lado de cada
 * problema.
 */
class EnvironmentReport
{
    /** @var list<string> Extensiones de PHP que la aplicación necesita. */
    private const EXTENSIONS = ['pdo_mysql', 'gd', 'exif', 'fileinfo', 'mbstring', 'intl', 'json'];

    /**
     * Solo lo que impide que la aplicación funcione.
     *
     * Es lo que mira un despliegue antes de abrir: un correo sin configurar se
     * avisa en el informe completo, pero no es motivo para deshacer una
     * actualización.
     *
     * @return list<Check>
     */
    public function essentials(): array
    {
        return array_merge(
            $this->php(),
            $this->key(),
            $this->database(),
            $this->storage(),
            $this->publicDirectory(),
            $this->build(),
        );
    }

    /**
     * @return list<Check>
     */
    public function run(): array
    {
        return array_merge(
            $this->php(),
            $this->uploads(),
            $this->key(),
            $this->application(),
            $this->database(),
            $this->storage(),
            $this->publicDirectory(),
            $this->build(),
            $this->mail(),
            $this->security(),
            $this->sessions(),
            $this->hardening(),
            $this->morphAliases(),
            $this->content(),
        );
    }

    /**
     * @return list<Check>
     */
    private function php(): array
    {
        $checks = [];

        // Se usa `phpversion()` y no la constante PHP_VERSION porque el
        // análisis estático la resuelve con la versión de esta máquina y da la
        // comprobación por superada. Aquí interesa la del servidor de destino.
        $version = (string) phpversion();

        $checks[] = version_compare($version, '8.3', '>=')
            ? Check::ok('PHP', 'Versión '.$version)
            : Check::error(
                'PHP',
                'Versión '.$version.', y hace falta 8.3 o superior',
                'Cambia la versión de PHP en el panel del alojamiento.',
            );

        $missing = array_values(array_filter(
            self::EXTENSIONS,
            fn (string $extension): bool => ! extension_loaded($extension),
        ));

        $checks[] = $missing === []
            ? Check::ok('Extensiones', 'Todas las necesarias están activas')
            : Check::error(
                'Extensiones',
                'Faltan: '.implode(', ', $missing),
                'Actívalas en el panel del alojamiento. Sin `gd` no se pueden procesar imágenes.',
            );

        // El límite de memoria condiciona el tamaño de imagen admisible.
        $limit = $this->memoryLimitInBytes();

        $checks[] = match (true) {
            $limit === null => Check::ok('Memoria', 'Sin límite'),
            $limit >= 128 * 1024 * 1024 => Check::ok('Memoria', ini_get('memory_limit').' disponibles'),
            $limit >= 64 * 1024 * 1024 => Check::warning(
                'Memoria',
                ini_get('memory_limit').' puede quedarse corto con imágenes grandes',
                'Sube `memory_limit` a 128M, o baja el máximo con MEDIA_MAX_PROCESSING_MEMORY.',
            ),
            default => Check::error(
                'Memoria',
                ini_get('memory_limit').' es insuficiente para procesar imágenes',
                'Sube `memory_limit` a 128M en el panel del alojamiento.',
            ),
        };

        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function key(): array
    {
        return [config('app.key') === null || config('app.key') === ''
            ? Check::error('Clave', 'APP_KEY está vacía', 'Ejecuta `php artisan key:generate`.')
            : Check::ok('Clave', 'APP_KEY definida'),
        ];
    }

    /**
     * Que quepa lo que el propio panel deja enviar.
     *
     * Cuando no cabe, PHP descarta la petición antes de que llegue al panel y
     * quien sube la imagen solo ve un error.
     *
     * @return list<Check>
     */
    private function uploads(): array
    {
        $file = 1024 * max(array_map(
            fn (mixed $image): int => (int) (((array) $image)['max_kilobytes'] ?? 0),
            (array) config('media.images'),
        ));

        // Un artículo viaja como texto, y las comillas del HTML ocupan el doble.
        $request = max($file, 2 * HtmlSanitizer::maxBytes()) + 100 * 1024;

        $short = [];

        foreach (['upload_max_filesize' => $file, 'post_max_size' => $request] as $setting => $needed) {
            $limit = $this->bytes((string) ini_get($setting));

            if ($limit !== null && $limit !== 0 && $limit < $needed) {
                $short[] = $setting.' es '.ini_get($setting).' y hacen falta '.ceil($needed / 1024 / 1024).'M';
            }
        }

        return [$short === []
            ? Check::ok('Subidas', 'Caben los archivos y textos que admite el panel')
            : Check::warning(
                'Subidas',
                implode('; ', $short),
                'Súbelo en el panel del alojamiento. La consola puede usar otros valores que la web: compruébalo también allí.',
            ),
        ];
    }

    /**
     * @return list<Check>
     */
    private function application(): array
    {
        $checks = [];

        $checks[] = config('app.env') === 'production'
            ? Check::ok('Entorno', 'production')
            : Check::error(
                'Entorno',
                'APP_ENV es «'.config('app.env').'»',
                'Ponlo en `production` antes de abrir al público.',
            );

        $checks[] = config('app.debug') === false
            ? Check::ok('Depuración', 'Desactivada')
            : Check::error(
                'Depuración',
                'APP_DEBUG está activo y enseñaría la configuración en cualquier error',
                'Pon `APP_DEBUG=false`.',
            );

        $url = (string) config('app.url');

        if (ApiDocumentation::addressIsLocal()) {
            $checks[] = Check::error(
                'Dirección',
                'APP_URL apunta a '.$url,
                'Ponlo con el subdominio real, por ejemplo https://blog.tucliente.com.',
            );
        } elseif (! Str::startsWith($url, 'https://')) {
            $checks[] = Check::warning(
                'Dirección',
                'APP_URL no usa HTTPS',
                'Contrata o activa el certificado y cambia la dirección a https://.',
            );
        } else {
            $checks[] = Check::ok('Dirección', $url);
        }

        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function database(): array
    {
        $checks = [];

        try {
            DB::connection()->getPdo();
            $checks[] = Check::ok('Base de datos', 'Conexión correcta');
        } catch (Throwable $exception) {
            return [Check::error(
                'Base de datos',
                'No se puede conectar: '.Str::limit($exception->getMessage(), 80),
                'Revisa DB_DATABASE, DB_USERNAME y DB_PASSWORD en el .env.',
            )];
        }

        // Los dos relojes tienen que coincidir. Si no, todo lo que dependa de
        // una fecha (publicar, programar, podar) se desvía sin avisar.
        try {
            /** @var object{n: string} $row */
            $row = DB::selectOne('SELECT NOW() AS n');
            $difference = abs(now()->diffInMinutes($row->n));

            $checks[] = $difference <= 2
                ? Check::ok('Hora', 'La base de datos y la aplicación coinciden')
                : Check::error(
                    'Hora',
                    'La base de datos va '.round($difference).' minutos desviada',
                    'Ajusta DB_TIMEZONE para que coincida con APP_TIMEZONE. Hazlo antes de guardar datos.',
                );
        } catch (Throwable) {
            $checks[] = Check::warning('Hora', 'No se ha podido comprobar la hora de la base de datos');
        }

        array_push($checks, ...$this->migrations());

        foreach (['cache', 'sessions'] as $table) {
            if (! Schema::hasTable($table)) {
                $checks[] = Check::error(
                    'Tabla '.$table,
                    'No existe, y la configuración la necesita',
                    'Ejecuta `php artisan migrate --force`.',
                );
            }
        }

        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function storage(): array
    {
        $checks = [];

        foreach (['storage' => storage_path(), 'bootstrap/cache' => base_path('bootstrap/cache')] as $name => $path) {
            $checks[] = is_writable($path)
                ? Check::ok('Permisos '.$name, 'Se puede escribir')
                : Check::error(
                    'Permisos '.$name,
                    'No se puede escribir en '.$path,
                    'Dale permisos de escritura a la carpeta (755, y que el dueño sea el usuario de PHP).',
                );
        }

        // Sin este enlace las imágenes de la biblioteca no se ven en la web.
        $link = public_path('storage');

        $checks[] = is_dir($link)
            ? Check::ok('Enlace de archivos', 'public/storage existe')
            : Check::error(
                'Enlace de archivos',
                'Falta public/storage y las imágenes no se verán',
                'Ejecuta `php artisan panel:publicar`. Si el alojamiento no admite enlaces simbólicos, pon MEDIA_DISK=public_directo.',
            );

        try {
            $disk = Storage::disk((string) config('media.disk'));
            $probe = 'comprobacion-'.Str::random(8).'.txt';
            $disk->put($probe, 'ok');

            // Guardarlo no basta: el enlace puede llevar a otra carpeta, por
            // ejemplo a la de antes de mover el proyecto.
            $isVisible = ! $this->servesMediaFromPublic() || is_file(public_path('storage/'.$probe));
            $disk->delete($probe);

            $checks[] = $isVisible
                ? Check::ok('Biblioteca', 'Se pueden guardar archivos')
                : Check::error(
                    'Biblioteca',
                    'Los archivos se guardan, pero no se ven a través de '.public_path('storage'),
                    'Si ese enlace lleva a otra carpeta, bórralo. Después, `php artisan panel:publicar`.',
                );
        } catch (Throwable $exception) {
            $checks[] = Check::error(
                'Biblioteca',
                'No se pueden guardar archivos: '.Str::limit($exception->getMessage(), 60),
                'Revisa los permisos de storage/app/public.',
            );
        }

        return $checks;
    }

    /**
     * Si la biblioteca guarda en un disco que se ve a través de `storage`.
     */
    private function servesMediaFromPublic(): bool
    {
        $disk = (array) config('filesystems.disks.'.config('media.disk'));

        return ($disk['driver'] ?? null) === 'local' && Str::endsWith((string) ($disk['url'] ?? ''), '/storage');
    }

    /**
     * Que la carpeta del dominio lleve a este proyecto y no lo deje a la vista.
     *
     * @return list<Check>
     */
    private function publicDirectory(): array
    {
        if (PublicDirectory::exposesProject()) {
            return [Check::error(
                'Carpeta pública',
                'Contiene el proyecto: el .env y el código se podrían descargar',
                'Mueve el proyecto fuera de '.public_path().' y corrige APP_PUBLIC_PATH.',
            )];
        }

        if (! PublicDirectory::isSeparate()) {
            return [Check::ok('Carpeta pública', 'La del proyecto')];
        }

        $index = public_path('index.php');
        $contents = is_file($index) ? (string) file_get_contents($index) : null;

        return [match (true) {
            $contents === null => Check::error(
                'Carpeta pública',
                'Falta index.php en '.public_path(),
                'Ejecuta `php artisan panel:publicar`.',
            ),
            $contents === PublicFiles::indexContents() => Check::ok('Carpeta pública', public_path()),
            str_contains($contents, PublicFiles::INDEX_MARK) => Check::error(
                'Carpeta pública',
                'El index.php es de otra versión o lleva a otro proyecto',
                'Ejecuta `php artisan panel:publicar`.',
            ),
            // Uno hecho a mano puede escribir la ruta de muchas formas: no se
            // puede saber si está bien, así que no se da por roto.
            default => Check::warning(
                'Carpeta pública',
                'El index.php de '.public_path().' no lo ha generado el panel',
                'Si funciona, no hay prisa. `php artisan panel:publicar --forzar` lo sustituye y guarda una copia.',
            ),
        }];
    }

    /**
     * La compilación del frontend, que no va en el repositorio.
     *
     * @return list<Check>
     */
    private function build(): array
    {
        $published = new BuildManifest(public_path('build'));
        $problem = $published->problem();

        if ($problem !== null) {
            return [Check::error(
                'Frontend',
                $problem,
                'Compila con `npm ci --include=dev && npm run build` y ejecuta `php artisan panel:publicar`.',
            )];
        }

        // Con este archivo el panel pide los recursos al servidor de
        // desarrollo, que en producción no existe.
        if (is_file(public_path('hot'))) {
            return [Check::error(
                'Frontend',
                'Existe '.public_path('hot').' y el panel busca los recursos en el servidor de desarrollo',
                'Bórralo.',
            )];
        }

        $compiled = new BuildManifest(PublicDirectory::bundled().'/build');

        if ($compiled->exists() && $compiled->hash() !== $published->hash()) {
            return [Check::warning(
                'Frontend',
                'La última compilación no está publicada',
                'Ejecuta `php artisan panel:publicar`.',
            )];
        }

        return [Check::ok('Frontend', 'Compilado y completo')];
    }

    /**
     * @return list<Check>
     */
    private function mail(): array
    {
        $mailer = (string) config('mail.default');

        if (in_array($mailer, ['log', 'array', 'null'], true)) {
            return [Check::error(
                'Correo',
                'MAIL_MAILER es «'.$mailer.'», así que no se envía nada',
                'Configura el SMTP del alojamiento. Sin esto, quien pierda la contraseña no puede recuperarla.',
            )];
        }

        $from = (string) config('mail.from.address');

        if ($from === '' || Str::endsWith($from, ['.local', '.test', 'example.com'])) {
            return [Check::warning(
                'Correo',
                'La dirección del remitente («'.$from.'») no parece real',
                'Pon una del dominio del cliente, o los correos acabarán en spam.',
            )];
        }

        return [Check::ok('Correo', $mailer.' desde '.$from)];
    }

    /**
     * @return list<Check>
     */
    private function security(): array
    {
        $checks = [];

        $checks[] = config('api.require_key') === true
            ? Check::ok('API', 'Exige clave')
            : Check::warning(
                'API',
                'La API responde sin clave a cualquiera',
                'Pon `API_REQUIRE_KEY=true` salvo que sea a propósito.',
            );

        $https = Str::startsWith((string) config('app.url'), 'https://');

        if ($https) {
            $checks[] = config('security.hsts.enabled') === true
                ? Check::ok('HSTS', 'Activo')
                : Check::warning(
                    'HSTS',
                    'Desactivado, aunque el sitio va por HTTPS',
                    'Pon `SECURITY_HSTS_ENABLED=true` cuando el certificado esté estable.',
                );
        }

        $checks[] = config('queue.default') === 'sync'
            ? Check::ok('Colas', 'sync, sin procesos en segundo plano')
            : Check::warning(
                'Colas',
                'QUEUE_CONNECTION es «'.config('queue.default').'» y haría falta un worker',
                'En alojamiento compartido debe ser `sync`.',
            );

        return $checks;
    }

    /**
     * @return list<Check>
     */
    private function sessions(): array
    {
        if (in_array(config('session.driver'), ['array', null, ''], true)) {
            return [Check::error(
                'Sesiones',
                'SESSION_DRIVER no guarda nada y nadie podría entrar',
                'Pon `SESSION_DRIVER=database`.',
            )];
        }

        $sameSite = strtolower((string) config('session.same_site'));

        $problems = array_filter([
            config('session.secure') !== true ? 'viajaría también sin cifrar' : null,
            config('session.http_only') !== true ? 'la puede leer un script' : null,
            ! in_array($sameSite, ['lax', 'strict'], true) ? 'se envía desde otras webs' : null,
        ]);

        $checks = [$problems === []
            ? Check::ok('Cookie de sesión', 'Segura: solo HTTPS, fuera del alcance de scripts y de otras webs')
            : Check::warning(
                'Cookie de sesión',
                ucfirst(implode(', ', $problems)),
                'Con APP_ENV=production y APP_URL en https:// va cifrada. Deja SESSION_HTTP_ONLY=true y SESSION_SAME_SITE=lax.',
            ),
        ];

        if (config('session.encrypt') !== true) {
            $checks[] = Check::warning(
                'Sesiones',
                'Se guardan sin cifrar en el servidor',
                'Pon `SESSION_ENCRYPT=true`. Quien esté dentro tendrá que volver a entrar.',
            );
        }

        return $checks;
    }

    /**
     * Ajustes que no rompen nada, pero dejan el panel menos protegido.
     *
     * Son avisos y no errores: una instalación en marcha no debe dejar de
     * actualizarse por ellos.
     *
     * @return list<Check>
     */
    private function hardening(): array
    {
        $checks = [match (ContentSecurityPolicy::mode()) {
            ContentSecurityPolicy::ENFORCE => Check::ok('Política de contenido', 'Activa'),
            ContentSecurityPolicy::REPORT_ONLY => Check::ok(
                'Política de contenido',
                'En observación: apunta en la consola del navegador, sin bloquear',
            ),
            default => Check::warning(
                'Política de contenido',
                'Desactivada',
                'Pon `SECURITY_CSP=report-only`, que no bloquea nada, y más adelante `enforce`.',
            ),
        }];

        $mode = config('security.csp.mode');

        if (! in_array($mode, [ContentSecurityPolicy::OFF, ContentSecurityPolicy::REPORT_ONLY, ContentSecurityPolicy::ENFORCE], true)) {
            $checks[] = Check::warning(
                'SECURITY_CSP',
                'No se entiende el valor, así que se queda en observación',
                'Los valores son `report-only`, `enforce` y `off`.',
            );
        }

        if ($this->logsEverything()) {
            $checks[] = Check::warning(
                'Registro',
                'LOG_LEVEL es «debug» y el archivo crecerá sin necesidad',
                'Pon `LOG_LEVEL=warning`.',
            );
        }

        /** @var list<string> $origins */
        $origins = (array) config('api.allowed_origins');
        $odd = array_filter($origins, fn (string $origin): bool => preg_match('#^https://[^/*]+$#', $origin) !== 1);

        if ($odd !== []) {
            $checks[] = Check::warning(
                'Orígenes de la API',
                'No son dominios con https://: '.implode(', ', array_slice($odd, 0, 3)),
                'En API_ALLOWED_ORIGINS va cada dominio completo y sin barra final: https://www.tucliente.com. El «*» no se admite.',
            );
        }

        if (in_array(config('cache.default'), ['array', 'null', null], true)) {
            $checks[] = Check::warning(
                'Caché',
                'CACHE_STORE no guarda nada: tampoco los límites de intentos de acceso',
                'Pon `CACHE_STORE=database`.',
            );
        }

        // En Windows los permisos no funcionan así.
        $permissions = DIRECTORY_SEPARATOR === '/' ? @fileperms(app()->environmentFilePath()) : false;

        if ($permissions !== false && ($permissions & 0o007) !== 0) {
            $checks[] = Check::warning(
                'Permisos .env',
                'Lo puede leer cualquier usuario del servidor',
                'Ejecuta `chmod 640 .env`, o 600 si PHP se ejecuta con tu usuario.',
            );
        }

        return $checks;
    }

    private function logsEverything(): bool
    {
        $default = (string) config('logging.default');
        $channels = $default === 'stack' ? (array) config('logging.channels.stack.channels') : [$default];

        foreach ($channels as $channel) {
            if (config("logging.channels.{$channel}.level") === 'debug') {
                return true;
            }
        }

        return false;
    }

    /**
     * Las columnas polimórficas deben guardar alias, no nombres de clase.
     *
     * Una fila con el nombre de clase antiguo no da ningún error: simplemente
     * deja de encontrarse. Un usuario conserva su rol en la base de datos y se
     * comporta como si no tuviera ninguno; un archivo pierde el registro de
     * dónde se usa. Y no se nota en las pruebas, porque allí las filas se
     * escriben y se leen con el mapa ya puesto.
     *
     * Por eso se comprueba en la instalación: es barato y avisa de un desajuste
     * que de otro modo aparecería como «el panel ha perdido el menú».
     *
     * @return list<Check>
     */
    private function morphAliases(): array
    {
        $columns = [
            'media_usages' => 'usable_type',
            'activity_logs' => 'subject_type',
            'revisions' => 'revisionable_type',
            'redirects' => 'redirectable_type',
            'model_has_roles' => 'model_type',
            'model_has_permissions' => 'model_type',
        ];

        $registry = app(ModuleRegistry::class);

        // El contenido de un módulo apagado está bien guardado: solo espera a
        // que se encienda. Lo que se busca son alias que nadie reconoce.
        $known = [...array_keys($registry->morphMap()), ...array_keys($registry->disabledAliases())];
        $stale = [];

        foreach ($columns as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            try {
                $found = DB::table($table)
                    ->whereNotNull($column)
                    ->whereNotIn($column, $known)
                    ->distinct()
                    ->pluck($column)
                    ->all();
            } catch (Throwable) {
                continue;
            }

            foreach ($found as $value) {
                $stale[] = $table.'.'.$column.' = '.$value;
            }
        }

        if ($stale === []) {
            return [Check::ok('Tipos polimórficos', 'Todos usan el alias de su módulo')];
        }

        return [Check::error(
            'Tipos polimórficos',
            count($stale).' valor(es) sin convertir: '.implode(', ', array_slice($stale, 0, 3)),
            'Falta una migración que traduzca esos valores al alias del módulo, o la carpeta del módulo '
            .'que los declaraba ya no está en modules/. Mira database/migrations/*use_morph_aliases*.',
        )];
    }

    /**
     * @return list<Check>
     */
    private function content(): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $superAdmins = User::query()
            ->where('status', UserStatus::Active->value)
            ->whereHas('roles', fn ($query) => $query->where('name', RoleName::SuperAdmin->value))
            ->count();

        $checks = [
            $superAdmins > 0
                ? Check::ok('Superadministrador', $superAdmins.' cuenta(s) activa(s)')
                : Check::error(
                    'Superadministrador',
                    'No hay ninguna cuenta activa y nadie podría entrar',
                    'Ejecuta `php artisan panel:crear-superadmin`.',
                ),
        ];

        $mustChange = User::query()->where('must_change_password', true)->count();

        if ($mustChange > 0) {
            $checks[] = Check::warning(
                'Contraseñas',
                $mustChange.' cuenta(s) con contraseña provisional sin cambiar',
                'Recuérdales que la cambien al entrar: la conoce quien se la puso.',
            );
        }

        return $checks;
    }

    /**
     * Migraciones sin aplicar, del núcleo y de los módulos.
     *
     * Se comparan por nombre y con las mismas carpetas que usa `migrate`. No
     * sirve contar: la tabla guarda también las de los módulos, así que con
     * varios activos las cuentas salían siempre y nunca avisaba.
     *
     * @return list<Check>
     */
    private function migrations(): array
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        $applied = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
        $pending = $this->pendingIn($migrator, [database_path('migrations'), ...$migrator->paths()], $applied);

        $checks = [$pending === []
            ? Check::ok('Migraciones', 'Todas aplicadas')
            : Check::error(
                'Migraciones',
                count($pending).' sin aplicar: '.$this->summarize($pending),
                'Ejecuta `php artisan migrate --force`.',
            ),
        ];

        // Un módulo apagado que ya se usó conserva sus tablas. `migrate` no mira
        // su carpeta, así que tras una actualización pueden quedarse atrás. No
        // rompe nada mientras siga apagado, pero conviene saberlo. Uno que nunca
        // se instaló no tiene nada pendiente: no se menciona.
        $registry = app(ModuleRegistry::class);

        foreach (array_diff($registry->available(), $registry->keys()) as $key) {
            $path = $registry->path($key, 'Database/Migrations');
            $files = array_keys($migrator->getMigrationFiles([$path]));
            $pending = $this->pendingIn($migrator, [$path], $applied);

            if ($pending === [] || count($pending) === count($files)) {
                continue;
            }

            $checks[] = Check::warning(
                'Módulo '.$key,
                'Está desactivado y le faltan migraciones: '.$this->summarize($pending),
                'Se aplican solas al activarlo desde el panel. Para hacerlo ya: `php artisan migrate --force --path='
                .'modules/'.basename(dirname($path, 2)).'/Database/Migrations`.',
            );
        }

        return $checks;
    }

    /**
     * @param  list<string>  $paths
     * @param  array<int, string>  $applied
     * @return list<string>
     */
    private function pendingIn(Migrator $migrator, array $paths, array $applied): array
    {
        return array_values(array_diff(array_keys($migrator->getMigrationFiles($paths)), $applied));
    }

    /**
     * @param  list<string>  $names
     */
    private function summarize(array $names): string
    {
        return implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? '…' : '');
    }

    private function memoryLimitInBytes(): ?int
    {
        return $this->bytes((string) ini_get('memory_limit'));
    }

    /**
     * Tamaño escrito como en php.ini, o null si no hay límite.
     */
    private function bytes(string $limit): ?int
    {
        $limit = trim($limit);

        if ($limit === '' || $limit === '-1') {
            return null;
        }

        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
