#!/usr/bin/env bash
#
# Instala o actualiza el panel en un servidor. Sirve para cualquier cliente: todo
# lo que cambia de uno a otro va en las opciones y en el .env de la instalación.
#
#   desplegar.sh comprobar  --version=<commit|etiqueta>   Revisa sin cambiar nada
#   desplegar.sh instalar                                 Primera vez
#   desplegar.sh actualizar --version=<commit|etiqueta>   Actualiza, o vuelve atrás si falla
#   desplegar.sh revertir   [<id>]                        Deshace una actualización
#   desplegar.sh listar                                   Enseña las actualizaciones guardadas
#
# Se ejecuta con el usuario de la instalación, nunca con root. La guía completa
# está en docs/DESPLIEGUE.md.
#
# Cómo actualiza: todo lo que tarda (Composer, npm, la compilación) se hace en una
# carpeta aparte, con la web funcionando. Solo después se pone en mantenimiento,
# se hacen las copias y se cambia lo nuevo por lo viejo. Si algo falla a partir de
# ahí, se deja como estaba, también la base de datos.

# Todo el archivo son funciones y se ejecuta en la última línea: así bash lo ha
# leído entero antes de empezar, y que el despliegue lo sustituya no le afecta.
set -euo pipefail

# ---------------------------------------------------------------------------
# Salida
# ---------------------------------------------------------------------------

REGISTRO=/dev/null

# Si se corta la conexión no hay a quién escribir, y eso no puede parar nada.
decir() {
    printf '%s\n' "$*" 2>/dev/null || true
    printf '%s %s\n' "$(date '+%H:%M:%S')" "$*" >>"$REGISTRO" 2>/dev/null || true
}

paso() { decir "→ $*"; }
bien() { decir "  ✓ $*"; }
aviso() { decir "  ! $*"; }

morir() {
    decir "✗ $*"
    exit 1
}

# Ejecuta algo con la salida al registro. Si falla, enseña el final.
silencioso() {
    local codigo=0 salida
    salida=$(mktemp)
    "$@" >"$salida" 2>&1 </dev/null || codigo=$?
    cat "$salida" >>"$REGISTRO" 2>/dev/null || true

    if [ "$codigo" -ne 0 ]; then
        decir "  Ha fallado: $1 ${2:-} (código $codigo)"
        tail -n 25 "$salida" 2>/dev/null | sed 's/^/    /' || true
    fi

    rm -f "$salida"
    return "$codigo"
}

ayuda() {
    cat <<'AYUDA'
Uso: desplegar.sh <comprobar|instalar|actualizar|revertir|listar> [opciones]

  --version=<commit|etiqueta>  Versión exacta. No se admiten ramas: cambian solas
  --proyecto=<carpeta>         Donde está el panel (por defecto, la de este script)
  --respaldos=<carpeta>        Copias y registros (por defecto, storage/despliegues)
  --conservar=<n>              Actualizaciones que se guardan (por defecto, 3)
  --php=<ruta>                 PHP de consola (por defecto, php)
  --composer=<ruta>            Composer (por defecto, el del PATH)
  --nvm=<carpeta>              NVM (por defecto, $NVM_DIR o ~/.nvm)
  --instalar-node              Si falta la versión de Node de .nvmrc, la instala con NVM
  --sin-copia-bd               No copia la base de datos. Entonces tampoco se puede restaurar
  --sin-http                   No comprueba la web pidiendo páginas a APP_URL
  --con-base-de-datos          Con «revertir»: restaura también la base de datos. Se
                               pierde lo que se haya guardado desde la actualización
AYUDA
}

# ---------------------------------------------------------------------------
# Opciones
# ---------------------------------------------------------------------------

ORDEN=""
VERSION=""
PROYECTO=""
RESPALDOS=""
CONSERVAR=3
PHP="${PANEL_PHP:-php}"
COMPOSER_BIN="${PANEL_COMPOSER:-}"
NVM_CARPETA="${NVM_DIR:-$HOME/.nvm}"
INSTALAR_NODE=0
COPIA_BD=1
HTTP=1
RESTAURAR_BD=0
ID=""

leer_opciones() {
    [ $# -gt 0 ] || { ayuda; exit 1; }

    ORDEN="$1"
    shift

    while [ $# -gt 0 ]; do
        case "$1" in
            --version=*) VERSION="${1#*=}" ;;
            --proyecto=*) PROYECTO="${1#*=}" ;;
            --respaldos=*) RESPALDOS="${1#*=}" ;;
            --conservar=*) CONSERVAR="${1#*=}" ;;
            --php=*) PHP="${1#*=}" ;;
            --composer=*) COMPOSER_BIN="${1#*=}" ;;
            --nvm=*) NVM_CARPETA="${1#*=}" ;;
            --instalar-node) INSTALAR_NODE=1 ;;
            --sin-copia-bd) COPIA_BD=0 ;;
            --sin-http) HTTP=0 ;;
            --con-base-de-datos) RESTAURAR_BD=1 ;;
            --ayuda | --help | -h) ayuda; exit 0 ;;
            --*) morir "No conozco la opción $1. Mira: desplegar.sh --ayuda" ;;
            *) [ -z "$ID" ] || morir "Sobra «$1»."; ID="$1" ;;
        esac
        shift
    done

    [[ "$CONSERVAR" =~ ^[1-9][0-9]*$ ]] || morir "--conservar tiene que ser un número mayor que cero."

    if [ -z "$PROYECTO" ]; then
        PROYECTO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
    fi

    [ -f "$PROYECTO/artisan" ] || morir "En $PROYECTO no está el panel. Indícalo con --proyecto=<carpeta>."

    PROYECTO="$(cd "$PROYECTO" && pwd -P)"
    RESPALDOS="${RESPALDOS:-$PROYECTO/storage/despliegues}"
}

# ---------------------------------------------------------------------------
# Herramientas
# ---------------------------------------------------------------------------

# Los permisos de los archivos cambian con un chmod y no son un cambio de código.
g() { git -C "$PROYECTO" -c core.fileMode=false -c advice.detachedHead=false "$@"; }

artisan() { (cd "$PROYECTO" && "$PHP" artisan "$@" --no-interaction --no-ansi); }

existe_orden_artisan() { artisan list --raw 2>/dev/null | grep -q "^$1 "; }

composer_() {
    if [[ "$COMPOSER_BIN" == *.phar ]] || head -n 1 "$COMPOSER_BIN" 2>/dev/null | grep -q '^#!.*php'; then
        # Con el mismo PHP que la aplicación, no con el que tenga por defecto.
        "$PHP" "$COMPOSER_BIN" "$@"
    else
        "$COMPOSER_BIN" "$@"
    fi
}

exigir_herramientas() {
    local orden

    for orden in git tar gzip mktemp; do
        command -v "$orden" >/dev/null 2>&1 || morir "Falta «$orden» en el servidor."
    done

    command -v "$PHP" >/dev/null 2>&1 || morir "No encuentro PHP ($PHP). Indícalo con --php=<ruta>."

    "$PHP" -r 'exit(version_compare(PHP_VERSION, "8.3", ">=") ? 0 : 1);' \
        || morir "Hace falta PHP 8.3 o superior y $PHP es $("$PHP" -r 'echo PHP_VERSION;'). Indica otro con --php=<ruta>."

    COMPOSER_BIN="${COMPOSER_BIN:-$(command -v composer || true)}"
    [ -n "$COMPOSER_BIN" ] && [ -f "$COMPOSER_BIN" ] || morir "No encuentro Composer. Indícalo con --composer=<ruta>."
}

exigir_usuario() {
    [ "$(id -u)" -ne 0 ] || morir "No lo ejecutes como root: los archivos quedarían a su nombre y la web no podría escribir. Usa el usuario de la instalación."
    [ -O "$PROYECTO/artisan" ] || morir "Los archivos de $PROYECTO son de otro usuario. Ejecútalo con ese."
}

# Deja en el PATH la versión de Node que pide el proyecto.
cargar_node() {
    local carpeta="$1" version bin

    version="$(tr -d '[:space:]' <"$carpeta/.nvmrc" 2>/dev/null || true)"

    if [ -s "$NVM_CARPETA/nvm.sh" ]; then
        # NVM no está pensado para `set -e`, así que va en un subproceso y de él
        # solo se toma la ruta.
        bin="$(
            set +eu +o pipefail
            trap - EXIT
            export NVM_DIR="$NVM_CARPETA"
            # shellcheck disable=SC1091
            . "$NVM_DIR/nvm.sh" --no-use >/dev/null 2>&1
            nvm use "$version" >/dev/null 2>&1 || {
                [ "$INSTALAR_NODE" = 1 ] && nvm install "$version" >>"$REGISTRO" 2>&1 && nvm use "$version" >/dev/null 2>&1
            }
            [ $? -eq 0 ] && dirname "$(command -v node)"
        )" || true

        [ -n "$bin" ] || morir "NVM no tiene Node $version. Instálalo con «nvm install $version», o repite con --instalar-node."
        PATH="$bin:$PATH"
        export PATH
    elif ! command -v node >/dev/null 2>&1; then
        morir "No hay Node. Instala NVM en la cuenta de este usuario (no necesita permisos de administración) y después Node $version. Si ya está, indica dónde con --nvm=<carpeta>."
    fi

    command -v npm >/dev/null 2>&1 || morir "Hay Node pero no npm."

    node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit(a > 22 || (a === 22 && b >= 12) ? 0 : 1)' \
        || morir "Hace falta Node 22.12 o superior y este es $(node -v)."

    [ "$(node -v)" = "v$version" ] || aviso "Se compila con Node $(node -v); el recomendado es $version."
    bien "Node $(node -v)"
}

# Código PHP que necesita la aplicación arrancada. Escribe lo que se le pide en
# archivos, nunca en pantalla, porque hay contraseñas.
preguntar_a_la_aplicacion() {
    "$PHP" -r '
        [, $proyecto, $que, $destino] = $argv;
        chdir($proyecto);
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        $db = $app->make("db")->connection();

        if ($que === "conexion") {
            $c = $db->getConfig();
            $cita = fn ($v) => "\"".addcslashes((string) $v, "\\\"\n\r\t")."\"";
            $lineas = ["[client]", "user=".$cita($c["username"] ?? ""), "password=".$cita($c["password"] ?? "")];
            if (($c["unix_socket"] ?? "") !== "") {
                $lineas[] = "socket=".$cita($c["unix_socket"]);
            } else {
                $lineas[] = "host=".$cita(is_array($c["host"] ?? "") ? reset($c["host"]) : ($c["host"] ?? "127.0.0.1"));
                $lineas[] = "port=".(int) ($c["port"] ?? 3306);
            }
            file_put_contents($destino, implode("\n", $lineas)."\n");
            file_put_contents($destino.".nombre", $db->getDatabaseName());
            file_put_contents($destino.".motor", $c["driver"] ?? "");
        }

        if ($que === "tablas") {
            $tablas = $db->getSchemaBuilder()->getTableListing($db->getDatabaseName(), false);
            sort($tablas);
            file_put_contents($destino, implode("\n", $tablas)."\n");
        }

        if ($que === "pendientes") {
            $m = $app->make("migrator");
            $todas = array_keys($m->getMigrationFiles([database_path("migrations"), ...$m->paths()]));
            $hechas = $m->repositoryExists() ? $m->getRepository()->getRan() : [];
            file_put_contents($destino, (string) count(array_diff($todas, $hechas)));
        }

        // Se quitan solo las que no existían al hacer la copia: las demás las
        // sustituye la propia copia al importarse.
        if ($que === "quitar-tablas-nuevas") {
            $antes = file($destino, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $esquema = $db->getSchemaBuilder();
            $esquema->disableForeignKeyConstraints();
            foreach (array_diff($esquema->getTableListing($db->getDatabaseName(), false), $antes) as $tabla) {
                $db->statement("DROP TABLE ".$db->getQueryGrammar()->wrapTable($tabla));
                echo "Quitada la tabla nueva {$tabla}\n";
            }
        }
    ' -- "$PROYECTO" "$1" "$2"
}

# ---------------------------------------------------------------------------
# Estado de cada actualización
# ---------------------------------------------------------------------------

COPIA=""

anotar() { printf '%s=%s\n' "$1" "$2" >>"$COPIA/estado"; }

# El último valor anotado es el que vale.
anotado() { sed -n "s/^$1=//p" "$COPIA/estado" 2>/dev/null | tail -n 1; }

es_copia_valida() { [[ "$(basename "$1")" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$ ]] && [ -f "$1/estado" ]; }

preparar_respaldos() {
    mkdir -p "$RESPALDOS"
    RESPALDOS="$(cd "$RESPALDOS" && pwd -P)"
    # Hay copias de la base de datos y del .env: solo las puede leer su dueño.
    chmod 700 "$RESPALDOS"

    case "$RESPALDOS/" in
        "$PROYECTO"/public/*) morir "Las copias no pueden ir dentro de la carpeta pública." ;;
    esac
}

CERROJO=""

bloquear() {
    local cerrojo="$RESPALDOS/en-curso" pid

    # `mkdir` es atómico: de dos que lo intenten a la vez, solo lo consigue uno.
    if ! mkdir "$cerrojo" 2>/dev/null; then
        pid="$(cat "$cerrojo/pid" 2>/dev/null || true)"

        if [ -z "$pid" ] || kill -0 "$pid" 2>/dev/null; then
            morir "Ya hay otro despliegue en marcha (proceso ${pid:-desconocido}). Si no es así, borra $cerrojo y repite."
        fi

        aviso "Había un despliegue interrumpido (proceso $pid); se retira su cerrojo."
        rm -f "$cerrojo/pid"
        rmdir "$cerrojo"
        mkdir "$cerrojo" 2>/dev/null || morir "Otro despliegue acaba de empezar."
    fi

    CERROJO="$cerrojo"
    echo "$$" >"$cerrojo/pid"
}

desbloquear() {
    [ -n "$CERROJO" ] || return 0
    rm -f "$CERROJO/pid"
    rmdir "$CERROJO" 2>/dev/null || true
    CERROJO=""
}

# Una actualización que se quedó a medias (apagón, `kill -9`).
exigir_que_no_haya_nada_a_medias() {
    local carpeta

    for carpeta in "$RESPALDOS"/*/; do
        COPIA="${carpeta%/}"
        es_copia_valida "$COPIA" || continue
        [ "$(anotado fase)" != cambiando ] \
            || morir "La actualización $(basename "$COPIA") se quedó a medias. Deshazla primero: desplegar.sh revertir $(basename "$COPIA")"
    done

    COPIA=""
}

# ---------------------------------------------------------------------------
# Comprobaciones previas
# ---------------------------------------------------------------------------

ANTERIOR=""
NUEVA=""

resolver_version() {
    [ -n "$VERSION" ] || morir "Indica la versión: --version=<commit|etiqueta>."
    g rev-parse --git-dir >/dev/null 2>&1 || morir "$PROYECTO no es un repositorio de Git. Para pasarlo a Git, mira docs/DESPLIEGUE.md."

    if g remote get-url origin >/dev/null 2>&1; then
        silencioso g fetch --quiet --tags origin || aviso "No se ha podido consultar el repositorio remoto; se busca la versión entre lo ya descargado."
    fi

    if g show-ref --verify --quiet "refs/heads/$VERSION" || g show-ref --verify --quiet "refs/remotes/origin/$VERSION"; then
        morir "«$VERSION» es una rama y puede cambiar entre que se prueba y se despliega. Usa un commit o una etiqueta. Ahora mismo es $(g rev-parse --short "$VERSION" 2>/dev/null || g rev-parse --short "origin/$VERSION")."
    fi

    NUEVA="$(g rev-parse --verify --quiet "$VERSION^{commit}")" || morir "No existe la versión «$VERSION»."
    ANTERIOR="$(g rev-parse HEAD)"
}

# Lo que Git pisaría o se negaría a pisar, dicho antes de empezar.
comprobar_archivos() {
    local archivo cambiados choques="" ajenos=""

    cambiados="$(g diff --name-only HEAD -- . ':!public/build')"

    if [ -n "$cambiados" ]; then
        while IFS= read -r archivo; do
            g diff --quiet "$ANTERIOR" "$NUEVA" -- "$archivo" || choques+="    $archivo"$'\n'
        done <<<"$cambiados"

        [ -z "$choques" ] || morir "Estos archivos están cambiados a mano y la versión nueva también los cambia. Guarda los cambios o deshazlos:"$'\n'"$choques"
        aviso "Se conservan los cambios hechos a mano en: $(tr '\n' ' ' <<<"$cambiados")"
    fi

    while IFS= read -r archivo; do
        [ -z "$archivo" ] || [ ! -e "$PROYECTO/$archivo" ] || ajenos+="    $archivo"$'\n'
    done <<<"$(g diff --name-only --diff-filter=A "$ANTERIOR" "$NUEVA" -- . ':!public/build')"

    [ -z "$ajenos" ] || morir "La versión nueva trae estos archivos y ya hay otros con el mismo nombre. Muévelos a otro sitio:"$'\n'"$ajenos"
}

# Copia de la base de datos: con qué herramienta y con qué opciones.
VOLCAR=""
IMPORTAR=""
OPCIONES_VOLCADO=()

buscar_herramientas_bd() {
    local ayuda_volcado

    [ "$COPIA_BD" = 1 ] || return 0

    VOLCAR="${PANEL_MYSQLDUMP:-$(command -v mysqldump || command -v mariadb-dump || true)}"
    IMPORTAR="${PANEL_MYSQL:-$(command -v mysql || command -v mariadb || true)}"
    [ -n "$VOLCAR" ] && [ -n "$IMPORTAR" ] \
        || morir "No encuentro mysqldump y mysql para copiar la base de datos. Haz la copia desde el panel del alojamiento y repite con --sin-copia-bd."

    ayuda_volcado="$("$VOLCAR" --help 2>/dev/null || true)"
    OPCIONES_VOLCADO=(--single-transaction --quick --hex-blob --triggers --default-character-set=utf8mb4)

    # Sin permisos de administración fallan, y entre MySQL y MariaDB cambian.
    if grep -q -- '--no-tablespaces' <<<"$ayuda_volcado"; then OPCIONES_VOLCADO+=(--no-tablespaces); fi
    if grep -q -- '--set-gtid-purged' <<<"$ayuda_volcado"; then OPCIONES_VOLCADO+=(--set-gtid-purged=OFF); fi
    if grep -q -- '--column-statistics' <<<"$ayuda_volcado"; then OPCIONES_VOLCADO+=(--column-statistics=0); fi
}

comprobar_espacio() {
    local libres

    # Dependencias de Node y de PHP, copia del código y de la base de datos.
    libres="$(df -Pm "$RESPALDOS" 2>/dev/null | awk 'NR == 2 { print $4 }')"

    if [[ "$libres" =~ ^[0-9]+$ ]] && [ "$libres" -lt "${PANEL_ESPACIO_MINIMO:-1024}" ]; then
        morir "Quedan $libres MB de disco y hacen falta al menos ${PANEL_ESPACIO_MINIMO:-1024}."
    fi
}

comprobaciones_previas() {
    paso "Comprobaciones previas"

    exigir_herramientas
    exigir_usuario
    # Lo primero: lo demás también falla si se cortó a mitad, y el consejo sería otro.
    exigir_que_no_haya_nada_a_medias
    [ -f "$PROYECTO/.env" ] || morir "Falta $PROYECTO/.env. Si es la primera vez, usa «instalar»."
    [ -f "$PROYECTO/vendor/autoload.php" ] || morir "Faltan las dependencias. Si es la primera vez, usa «instalar»."
    [ ! -f "$PROYECTO/storage/framework/down" ] \
        || morir "La web ya está en mantenimiento. Si es a propósito, ábrela con «php artisan up» antes de actualizar."

    resolver_version
    comprobar_archivos
    comprobar_espacio
    buscar_herramientas_bd
    preguntar_a_la_aplicacion pendientes /dev/null >>"$REGISTRO" 2>&1 \
        || morir "La instalación actual no arranca o no llega a su base de datos. Arréglala antes de actualizar: php artisan panel:comprobar"

    bien "De $(g rev-parse --short "$ANTERIOR") a $(g rev-parse --short "$NUEVA"): $(g log -1 --format=%s "$NUEVA")"
}

# ---------------------------------------------------------------------------
# Preparar la versión nueva, sin tocar la que funciona
# ---------------------------------------------------------------------------

TRABAJO=""

lleva_compilacion() { g cat-file -e "$1:public/build/manifest.json" 2>/dev/null; }

preparar_codigo() {
    paso "Descargando el código y las dependencias de PHP"

    TRABAJO="$RESPALDOS/trabajo-$(basename "$COPIA")"
    mkdir "$TRABAJO"
    g archive --format=tar "$NUEVA" | tar -x -f - -C "$TRABAJO"

    # Sin los scripts de Composer: necesitan la aplicación configurada, y eso
    # llega al ponerla en su sitio.
    silencioso composer_ install --working-dir="$TRABAJO" --no-dev --prefer-dist --optimize-autoloader \
        --no-interaction --no-progress --no-scripts \
        || morir "Composer no ha podido instalar las dependencias. La web sigue como estaba."

    bien "Dependencias de PHP"
}

compilar() {
    local carpeta="$1"

    cargar_node "$carpeta"

    # Las dependencias de desarrollo son las que compilan: hacen falta aunque el
    # servidor tenga NODE_ENV=production.
    (
        cd "$carpeta"
        silencioso npm ci --include=dev --no-audit --no-fund --no-progress || exit 1
        silencioso npm run build || exit 1
    ) || morir "No se ha podido compilar el frontend. Si el registro acaba en «Killed» o «heap out of memory», falta memoria: hacen falta unos 700 MB libres."

    comprobar_compilacion "$carpeta"
}

comprobar_compilacion() {
    local problema

    [ -s "$1/public/build/manifest.json" ] || morir "La compilación no ha generado public/build/manifest.json."

    if [ -f "$1/app/Support/Installation/BuildManifest.php" ]; then
        problema="$("$PHP" -r '
            require $argv[1]."/app/Support/Installation/BuildManifest.php";
            echo (new App\Support\Installation\BuildManifest($argv[1]."/public/build"))->problem();
        ' -- "$1")"
        [ -z "$problema" ] || morir "La compilación está incompleta. $problema"
    fi

    bien "Frontend compilado"
}

preparar_frontend() {
    if lleva_compilacion "$NUEVA"; then
        bien "Esta versión trae el frontend ya compilado"
        return
    fi

    paso "Compilando el frontend (la web sigue abierta)"

    # Vite solo necesita el nombre de la aplicación: las contraseñas no salen de
    # su sitio.
    (umask 077 && grep -E '^(APP_NAME|VITE_[A-Z0-9_]+)=' "$PROYECTO/.env" >"$TRABAJO/.env" || true)
    compilar "$TRABAJO"
    rm -rf "${TRABAJO:?}/node_modules" "${TRABAJO:?}/.env"
}

# ---------------------------------------------------------------------------
# Copias
# ---------------------------------------------------------------------------

# La carpeta que sirve la web, que puede estar fuera del proyecto. La instalación
# que se actualiza quizá no conozca todavía APP_PUBLIC_PATH; la nueva, sí.
CARPETA_PUBLICA=""

averiguar_carpeta_publica() {
    CARPETA_PUBLICA="$("$PHP" -r '
        [, $proyecto, $codigo] = $argv;
        require $proyecto."/vendor/autoload.php";
        $clase = $codigo."/app/Support/Installation/PublicDirectory.php";
        $ruta = Dotenv\Dotenv::parse((string) file_get_contents($proyecto."/.env"))["APP_PUBLIC_PATH"] ?? "";
        if (trim($ruta) === "" || ! is_file($clase)) {
            echo $proyecto."/public";
            exit;
        }
        require_once $clase;
        echo str_replace("\\", "/", App\Support\Installation\PublicDirectory::resolve($ruta, $proyecto));
    ' -- "$PROYECTO" "$1")"
}

es_separada() { [ "$CARPETA_PUBLICA" != "$PROYECTO/public" ] && [ ! "$CARPETA_PUBLICA" -ef "$PROYECTO/public" ]; }

conexion_bd() { (umask 077 && preguntar_a_la_aplicacion conexion "$COPIA/conexion.cnf"); }

borrar_conexion() { [ -z "$COPIA" ] || rm -f "$COPIA/conexion.cnf" "$COPIA/conexion.cnf.nombre" "$COPIA/conexion.cnf.motor"; }

volcar_bd() {
    local destino="$1" motor

    conexion_bd
    motor="$(cat "$COPIA/conexion.cnf.motor")"
    [[ "$motor" = mysql || "$motor" = mariadb ]] || { aviso "No sé copiar una base de datos «$motor»."; return 1; }

    (umask 077 && "$VOLCAR" --defaults-extra-file="$COPIA/conexion.cnf" "${OPCIONES_VOLCADO[@]}" \
        "$(cat "$COPIA/conexion.cnf.nombre")" 2>>"$REGISTRO" | gzip >"$destino") || return 1

    # Un volcado cortado también pesa: solo el completo termina con esta línea.
    gzip -dc "$destino" | tail -n 3 | grep -q 'Dump completed'
}

copiar_todo() {
    paso "Copias de seguridad"

    (umask 077 && cp "$PROYECTO/.env" "$COPIA/env")

    if [ "$COPIA_BD" = 1 ]; then
        volcar_bd "$COPIA/base-de-datos.sql.gz" \
            || morir "No se ha podido copiar la base de datos. Mira $REGISTRO."
        preguntar_a_la_aplicacion tablas "$COPIA/tablas"
        anotar copia_bd 1
        bien "Base de datos ($(du -h "$COPIA/base-de-datos.sql.gz" | cut -f1))"
    else
        aviso "Sin copia de la base de datos: si una migración falla, habrá que restaurarla a mano."
    fi

    if es_separada && [ -d "$CARPETA_PUBLICA/build" ]; then
        cp -R -p "$CARPETA_PUBLICA/build" "$COPIA/build-publicado"
    fi

    bien "Configuración y archivos"
}

# ---------------------------------------------------------------------------
# Cambiar la versión
# ---------------------------------------------------------------------------

# Pone un commit en la carpeta del proyecto. Antes aparta public/build: unas
# versiones la llevan en el repositorio y otras no, y Git la borraría o se negaría
# a pisarla.
poner_codigo() {
    local commit="$1" apartar="$2"

    if [ -d "$PROYECTO/public/build" ]; then
        [ ! -e "$apartar" ] || rm -rf "$apartar"
        mv "$PROYECTO/public/build" "$apartar"
    fi

    silencioso g checkout --quiet --detach "$commit" || return 1

    if lleva_compilacion "$commit"; then
        silencioso g restore --source="$commit" --worktree -- public/build || return 1
    fi
}

limpiar_caches() { rm -f "$PROYECTO"/bootstrap/cache/*.php; }

rehacer_caches() {
    limpiar_caches
    silencioso artisan package:discover || return 1
    silencioso artisan config:cache || return 1
    silencioso artisan route:cache || return 1
    silencioso artisan view:cache || return 1
}

publicar() {
    local compilacion="$1"

    if existe_orden_artisan panel:publicar; then
        silencioso artisan panel:publicar --compilacion="$compilacion" || return 1
        # Los avisos interesan: archivos que no se han tocado, por ejemplo.
        tail -n 60 "$REGISTRO" | grep 'WARN' | sort -u | while IFS= read -r linea; do aviso "${linea#*WARN }"; done || true
    elif [ "$compilacion" != "$PROYECTO/public/build" ]; then
        rm -rf "$PROYECTO/public/build"
        cp -R "$compilacion" "$PROYECTO/public/build" || return 1
    fi
}

SECRETO=""

poner_en_mantenimiento() {
    SECRETO="despliegue-$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
    silencioso artisan down --render="errors::503" --retry=60 --secret="$SECRETO"
}

cambiar_version() {
    local pendientes

    paso "Cambiando de versión (la web pasa a mantenimiento)"

    anotar fase cambiando
    poner_en_mantenimiento || morir "No se ha podido poner en mantenimiento."
    INICIO_CORTE=$SECONDS

    copiar_todo

    paso "Poniendo la versión nueva"
    anotar codigo_cambiado 1
    poner_codigo "$NUEVA" "$COPIA/build-proyecto" || morir "Git no ha podido cambiar de versión."

    mv "$PROYECTO/vendor" "$COPIA/vendor"
    mv "$TRABAJO/vendor" "$PROYECTO/vendor"
    limpiar_caches
    silencioso artisan package:discover || morir "La versión nueva no arranca."
    bien "Código y dependencias"

    if [ -d "$TRABAJO/public/build" ]; then
        publicar "$TRABAJO/public/build" || morir "No se han podido publicar los archivos."
        bien "Archivos públicos en $CARPETA_PUBLICA"
    fi

    preguntar_a_la_aplicacion pendientes "$COPIA/pendientes" >>"$REGISTRO" 2>&1 || morir "La versión nueva no arranca."
    pendientes="$(cat "$COPIA/pendientes")"
    anotar migraciones "$pendientes"

    if [ "$pendientes" != 0 ]; then
        silencioso artisan migrate --force || morir "Una migración ha fallado."
        bien "Migraciones aplicadas: $pendientes"
    else
        bien "Sin migraciones pendientes"
    fi

    rehacer_caches || morir "No se han podido generar las cachés."
    bien "Configuración, rutas y vistas en caché"
}

comprobar_resultado() {
    local opciones=(--despliegue)

    paso "Comprobando el resultado"

    if ! existe_orden_artisan panel:publicar; then
        aviso "Esta versión no sabe comprobarse sola. Entra en el panel y revísalo."
        return 0
    fi

    [ "$HTTP" = 0 ] || opciones+=(--web --secreto="$SECRETO")
    silencioso artisan panel:comprobar "${opciones[@]}" || return 1
    bien "La aplicación responde"
}

# ---------------------------------------------------------------------------
# Volver atrás
# ---------------------------------------------------------------------------

restaurar_bd() {
    conexion_bd || return 1
    preguntar_a_la_aplicacion quitar-tablas-nuevas "$COPIA/tablas" >>"$REGISTRO" 2>&1 || return 1
    gzip -dc "$COPIA/base-de-datos.sql.gz" \
        | "$IMPORTAR" --defaults-extra-file="$COPIA/conexion.cnf" --default-character-set=utf8mb4 \
            "$(cat "$COPIA/conexion.cnf.nombre")" >>"$REGISTRO" 2>&1
}

# Deja el código, las dependencias y los archivos públicos como estaban. Cada
# parte mira si hay algo que deshacer, así que se puede repetir.
deshacer_archivos() {
    local anterior rama

    anterior="$(anotado anterior)"
    rama="$(anotado rama)"

    if [ "$(anotado codigo_cambiado)" = 1 ]; then
        # Sin compilación apartada es que el cambio se cortó antes de moverla.
        if [ -d "$COPIA/build-proyecto" ] || [ "$(g rev-parse HEAD)" != "$anterior" ]; then
            poner_codigo "$anterior" "$COPIA/build-descartado" || return 1

            if [ -d "$COPIA/build-proyecto" ]; then
                rm -rf "$PROYECTO/public/build"
                cp -R -p "$COPIA/build-proyecto" "$PROYECTO/public/build" || return 1
            fi
        fi

        # Vuelve a la rama en la que estaba, si la rama no se ha movido.
        if [ -n "$rama" ] && [ "$(g rev-parse --verify --quiet "refs/heads/$rama")" = "$anterior" ]; then
            g symbolic-ref HEAD "refs/heads/$rama" || return 1
        fi

        if [ -d "$COPIA/vendor" ]; then
            rm -rf "$COPIA/vendor-descartado"
            [ ! -d "$PROYECTO/vendor" ] || mv "$PROYECTO/vendor" "$COPIA/vendor-descartado" || return 1
            mv "$COPIA/vendor" "$PROYECTO/vendor" || return 1
        fi

        if [ -d "$COPIA/build-publicado" ]; then
            averiguar_carpeta_publica "$PROYECTO" || return 1
            # Primero los archivos y al final el manifest, como al publicar.
            mkdir -p "$CARPETA_PUBLICA/build" || return 1
            (cd "$COPIA/build-publicado" && tar -c -f - --exclude=./manifest.json .) | tar -x -f - -C "$CARPETA_PUBLICA/build" || return 1
            cp -p "$COPIA/build-publicado/manifest.json" "$CARPETA_PUBLICA/build/.manifest.tmp" || return 1
            mv -f "$CARPETA_PUBLICA/build/.manifest.tmp" "$CARPETA_PUBLICA/build/manifest.json" || return 1
        fi
    fi
}

deshacer() {
    local con_bd="$1"

    deshacer_archivos || return 1
    bien "Código, dependencias y archivos públicos"

    if [ "$con_bd" = 1 ]; then
        limpiar_caches
        silencioso artisan package:discover || return 1
        restaurar_bd || return 1
        bien "Base de datos"
    fi

    rehacer_caches || return 1

    if existe_orden_artisan panel:publicar && [ -f "$PROYECTO/public/build/manifest.json" ]; then
        publicar "$PROYECTO/public/build" || return 1
    fi

    silencioso artisan up || return 1
    anotar fase revertida
}

# Se ejecuta siempre al terminar, bien o mal, y decide qué hay que recoger.
CAMBIANDO=0

al_salir() {
    local codigo=$? con_bd=0

    trap - EXIT
    trap '' INT TERM HUP
    set +e

    if [ "$CAMBIANDO" = 1 ]; then
        decir ""
        paso "Algo ha fallado: se vuelve a la versión anterior"

        # Nadie ha podido guardar nada desde la copia, porque la web estaba en
        # mantenimiento: restaurarla no pierde nada.
        if [ "$(anotado copia_bd)" = 1 ] && [ "$(anotado migraciones)" != "" ] && [ "$(anotado migraciones)" != 0 ]; then con_bd=1; fi

        if deshacer "$con_bd"; then
            decir ""
            decir "✗ No se ha actualizado. La web funciona con la versión anterior."
        else
            decir ""
            decir "✗ NO SE HA PODIDO VOLVER ATRÁS. La web sigue en mantenimiento."
            decir "  Las copias están en $COPIA. Corrige la causa y repite:"
            decir "  desplegar.sh revertir $(basename "$COPIA")"
            codigo=2
        fi
    fi

    borrar_conexion

    if [ -n "$TRABAJO" ] && [[ "$(basename "$TRABAJO")" == trabajo-* ]]; then
        rm -rf "$TRABAJO"
    fi

    desbloquear
    [ "$REGISTRO" = /dev/null ] || decir "  Registro: $REGISTRO"
    exit "$codigo"
}

# ---------------------------------------------------------------------------
# Órdenes
# ---------------------------------------------------------------------------

orden_comprobar() {
    preparar_respaldos
    comprobaciones_previas

    if ! lleva_compilacion "$NUEVA"; then
        TRABAJO="$RESPALDOS/trabajo-comprobar-$$"
        mkdir "$TRABAJO"
        g show "$NUEVA:.nvmrc" >"$TRABAJO/.nvmrc" 2>/dev/null || true
        cargar_node "$TRABAJO"
    fi

    averiguar_carpeta_publica "$PROYECTO"
    bien "Carpeta pública: $CARPETA_PUBLICA"
    bien "Cambios de la versión nueva: $(g rev-list --count "$ANTERIOR..$NUEVA") commits"
    decir ""
    decir "✓ Se puede actualizar. No se ha cambiado nada."
}

orden_actualizar() {
    preparar_respaldos
    bloquear

    REGISTRO="$RESPALDOS/registro-$(date '+%Y%m%d-%H%M%S').log"
    (umask 077 && : >"$REGISTRO")

    comprobaciones_previas

    if [ "$ANTERIOR" = "$NUEVA" ]; then
        bien "Ya está en esa versión."
        return
    fi

    COPIA="$RESPALDOS/$(date '+%Y%m%d-%H%M%S')-${NUEVA:0:7}"
    (umask 077 && mkdir "$COPIA" && : >"$COPIA/estado")
    mv "$REGISTRO" "$COPIA/registro.log"
    REGISTRO="$COPIA/registro.log"
    anotar fase preparando
    anotar anterior "$ANTERIOR"
    anotar nueva "$NUEVA"
    anotar rama "$(g symbolic-ref --short -q HEAD || true)"

    preparar_codigo
    preparar_frontend
    averiguar_carpeta_publica "$TRABAJO"

    # A partir de aquí, si se corta la conexión se sigue hasta el final: el
    # resultado queda en el registro.
    trap '' HUP
    CAMBIANDO=1
    cambiar_version
    comprobar_resultado || morir "La versión nueva no funciona como debe."
    silencioso artisan up || morir "No se ha podido abrir la web."
    CAMBIANDO=0

    anotar fase terminada
    limpiar_antiguas

    decir ""
    decir "✓ Actualizado a $(g rev-parse --short HEAD). La web ha estado en mantenimiento $((SECONDS - INICIO_CORTE)) segundos."
    decir "  Para volver atrás: desplegar.sh revertir $(basename "$COPIA")"
}

# Borra las copias de actualizaciones viejas. Solo carpetas creadas por este
# script, y nunca una que se quedó a medias.
limpiar_antiguas() {
    local carpeta actual="$COPIA" vistas=0

    while IFS= read -r carpeta; do
        es_copia_valida "$carpeta" || continue
        vistas=$((vistas + 1))
        COPIA="$carpeta"

        if [ "$vistas" -gt "$CONSERVAR" ] && [ "$carpeta" != "$actual" ] && [ "$(anotado fase)" != cambiando ]; then
            rm -rf "$carpeta"
        fi
    done <<<"$(find "$RESPALDOS" -mindepth 1 -maxdepth 1 -type d | sort -r)"

    COPIA="$actual"
}

ultima_terminada() {
    local carpeta

    while IFS= read -r carpeta; do
        es_copia_valida "$carpeta" || continue
        COPIA="$carpeta"
        case "$(anotado fase)" in terminada | cambiando) basename "$carpeta"; return ;; esac
    done <<<"$(find "$RESPALDOS" -mindepth 1 -maxdepth 1 -type d | sort -r)"
}

orden_revertir() {
    local fase actual con_bd="$RESTAURAR_BD"

    preparar_respaldos
    bloquear
    exigir_herramientas
    exigir_usuario

    [ -n "$ID" ] || ID="$(ultima_terminada)"
    [ -n "$ID" ] || morir "No hay ninguna actualización que deshacer."
    COPIA="$RESPALDOS/$ID"
    es_copia_valida "$COPIA" || morir "No existe la actualización «$ID». Mira: desplegar.sh listar"

    fase="$(anotado fase)"
    actual="$(g rev-parse HEAD)"
    REGISTRO="$COPIA/registro.log"

    case "$fase" in
        terminada)
            [ "$actual" = "$(anotado nueva)" ] || morir "Después de esa hubo otra actualización. Deshaz primero la última."
            ;;
        cambiando)
            # Se cortó con la web cerrada: nadie ha escrito nada desde la copia.
            if [ "$(anotado copia_bd)" = 1 ] && [ "$(anotado migraciones)" != "" ] && [ "$(anotado migraciones)" != 0 ]; then con_bd=1; fi
            ;;
        *) morir "Esa actualización no llegó a aplicarse o ya está deshecha ($fase)." ;;
    esac

    if [ "$con_bd" = 1 ]; then
        [ "$(anotado copia_bd)" = 1 ] || morir "De esa actualización no se guardó la base de datos."
        COPIA_BD=1
        buscar_herramientas_bd
    elif [ "$(anotado migraciones)" != 0 ] && [ "$(anotado migraciones)" != "" ]; then
        aviso "Esa actualización aplicó $(anotado migraciones) migraciones, que se quedan. Si la versión anterior no funciona con ellas, repite con --con-base-de-datos."
    fi

    paso "Volviendo a $(g rev-parse --short "$(anotado anterior)")"
    anotar fase cambiando

    [ -f "$PROYECTO/storage/framework/down" ] || poner_en_mantenimiento || morir "No se ha podido poner en mantenimiento."

    if [ "$RESTAURAR_BD" = 1 ] && [ "$fase" = terminada ]; then
        volcar_bd "$COPIA/base-de-datos-antes-de-revertir.sql.gz" || morir "No se ha podido copiar la base de datos actual. No se ha cambiado nada; la web sigue en mantenimiento."
        bien "Copia de la base de datos actual, por si acaso"
    fi

    set +e
    deshacer "$con_bd"
    local resultado=$?
    set -e

    [ "$resultado" -eq 0 ] || morir "No se ha podido volver atrás. La web sigue en mantenimiento. Las copias están en $COPIA."

    decir ""
    decir "✓ La web vuelve a estar en $(g rev-parse --short HEAD)."
}

orden_listar() {
    local carpeta

    [ -d "$RESPALDOS" ] || { decir "Todavía no hay ninguna."; return; }
    RESPALDOS="$(cd "$RESPALDOS" && pwd -P)"

    for carpeta in "$RESPALDOS"/*/; do
        COPIA="${carpeta%/}"
        es_copia_valida "$COPIA" || continue
        decir "$(basename "$COPIA")  $(anotado fase)  $(anotado anterior | cut -c1-7) → $(anotado nueva | cut -c1-7)  $(du -sh "$COPIA" | cut -f1)"
    done

    COPIA=""
}

orden_instalar() {
    preparar_respaldos
    bloquear
    REGISTRO="$RESPALDOS/registro-$(date '+%Y%m%d-%H%M%S').log"
    (umask 077 && : >"$REGISTRO")

    paso "Comprobaciones previas"
    exigir_herramientas
    exigir_usuario
    exigir_que_no_haya_nada_a_medias

    if [ ! -f "$PROYECTO/.env" ]; then
        (umask 077 && cp "$PROYECTO/.env.example" "$PROYECTO/.env")
        morir "He creado $PROYECTO/.env. Rellénalo (docs/DESPLIEGUE.md, paso 4) y repite este comando."
    fi

    if [ -f "$PROYECTO/vendor/autoload.php" ] && artisan migrate:status >/dev/null 2>&1; then
        morir "Aquí ya hay una instalación con datos. Usa «actualizar»."
    fi

    comprobar_espacio

    if [ -n "$VERSION" ]; then
        resolver_version
        comprobar_archivos
        silencioso g checkout --quiet --detach "$NUEVA" || morir "Git no ha podido cambiar de versión."
        bien "Versión $(g rev-parse --short HEAD)"
    fi

    paso "Dependencias de PHP"
    silencioso composer_ install --working-dir="$PROYECTO" --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress \
        || morir "Composer no ha podido instalar las dependencias."
    bien "Hecho"

    if ! lleva_compilacion HEAD; then
        paso "Compilando el frontend"
        compilar "$PROYECTO"
        rm -rf "${PROYECTO:?}/node_modules"
    fi

    paso "Instalando"
    # Su repaso del final se queja del correo y de que no haya superadministrador,
    # que todavía no toca: solo interesa lo que comprueba la línea siguiente.
    artisan panel:instalar --sin-superadmin >>"$REGISTRO" 2>&1 </dev/null || true
    silencioso artisan panel:comprobar --despliegue || morir "La instalación no está completa."

    decir ""
    decir "✓ Instalado. Falta crear la cuenta de superadministrador y repasarlo todo:"
    decir "  cd $PROYECTO && $PHP artisan panel:crear-superadmin && $PHP artisan panel:comprobar --web"
}

principal() {
    leer_opciones "$@"
    umask 022
    unset NODE_ENV

    trap al_salir EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP
    trap '' PIPE

    case "$ORDEN" in
        comprobar) orden_comprobar ;;
        instalar) orden_instalar ;;
        actualizar) orden_actualizar ;;
        revertir) orden_revertir ;;
        listar) orden_listar ;;
        ayuda | --ayuda | --help | -h) ayuda ;;
        *) morir "No conozco «$ORDEN». Mira: desplegar.sh --ayuda" ;;
    esac
}

{
    principal "$@"
    exit
}
