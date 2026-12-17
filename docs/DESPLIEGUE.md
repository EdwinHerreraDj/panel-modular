# Instalar y actualizar el panel en un cliente

Guía para poner el panel en un **subdominio** de un servidor **compartido**, sin
permisos de administración. Es el mismo procedimiento para todos los clientes.

- [Antes de empezar](#antes-de-empezar)
- [Instalar](#1-elegir-la-modalidad)
- [Actualizar](#actualizar)
- [Volver atrás](#volver-atrás)
- [Actualizar una instalación anterior a este procedimiento](#actualizar-una-instalación-anterior-a-este-procedimiento)
- [Si algo va mal](#si-algo-va-mal)

---

## Antes de empezar

Del servidor:

- **PHP 8.3 o superior**, en la web y en la consola, con `pdo_mysql`, `gd`,
  `exif`, `fileinfo`, `mbstring` e `intl`, y `memory_limit` de **128 MB o más**
- `upload_max_filesize` de 5 MB y `post_max_size` de 6 MB, como mínimo
- **MySQL 8** o MariaDB, con `mysqldump` y `mysql` en la consola
- **SSH**, Git, Composer 2 y 1 GB de disco libre
- Unos 700 MB de memoria libre durante la compilación
- **Certificado SSL** para el subdominio y datos de **SMTP**

Del cliente: el dominio de la web pública, el nombre y el logotipo.

### Node.js, sin permisos de administración

El frontend se compila en el servidor. Node se instala con NVM **en la cuenta del
usuario**, así que no afecta a las demás webs:

1. Instala NVM siguiendo <https://github.com/nvm-sh/nvm#installing-and-updating>.
2. Instala la versión exacta que pide el proyecto, la del archivo `.nvmrc`:

```bash
nvm install 24.24.0
```

Vale cualquier Node desde el 22.12, pero la versión probada es esa.

---

## 1. Elegir la modalidad

| | Convencional | Separada |
|---|---|---|
| Cuándo | Se puede elegir la carpeta raíz del dominio | La carpeta del dominio es fija (**HestiaCP** y parecidos) |
| Código | `~/paneles/tucliente` | Una carpeta privada, por ejemplo `private/panel` |
| Carpeta del dominio | `~/paneles/tucliente/public` | La que da el alojamiento, por ejemplo `public_html` |
| `APP_PUBLIC_PATH` | Sin poner | La carpeta del dominio |

En la modalidad separada, `php artisan panel:publicar` lleva a la carpeta del
dominio los archivos públicos, la compilación y un `index.php` que sabe dónde está
el proyecto. El script de despliegue lo hace solo.

> **Nunca dejes el proyecto dentro de la carpeta del dominio.** Quedarían a la
> vista el `.env`, con sus contraseñas, y todo el código. Es la equivocación más
> grave de toda la instalación.

Crea el subdominio y activa el certificado antes de seguir.

## 2. Descargar el proyecto

```bash
# Convencional
git clone <repositorio> ~/paneles/tucliente

# Separada, con la estructura de HestiaCP
git clone <repositorio> ~/web/panel.tucliente.com/private/panel
```

Y sitúate en la versión que vas a instalar:

```bash
cd <carpeta del proyecto>
git checkout <etiqueta o commit>
```

## 3. La base de datos

Créala desde el panel del alojamiento con **utf8mb4** y guarda la contraseña.

## 4. Configuración

```bash
cd <carpeta del proyecto>
cp .env.example .env
chmod 600 .env
nano .env
```

Lo que **hay que cambiar sí o sí**:

```dotenv
APP_NAME="Panel de Tu Cliente"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.tucliente.com

# Solo en la modalidad separada. Absoluta, o relativa a la carpeta del proyecto
APP_PUBLIC_PATH=../../public_html

DB_DATABASE=tucliente_panel
DB_USERNAME=tucliente_panel
DB_PASSWORD="la-que-generaste"
DB_TIMEZONE=+00:00

MODULES_ENABLED=blog

MAIL_MAILER=smtp
MAIL_HOST=smtp.tualojamiento.com
MAIL_PORT=587
MAIL_USERNAME=panel@tucliente.com
MAIL_PASSWORD="..."
MAIL_FROM_ADDRESS=panel@tucliente.com

LOG_LEVEL=warning
SECURITY_HSTS_ENABLED=true

# Dominios de la web pública, si va a llamar a la API desde el navegador
API_ALLOWED_ORIGINS=https://www.tucliente.com
```

> **`DB_TIMEZONE` se fija ahora y no se toca más.** Cambiarla con datos ya
> guardados desplaza todas las fechas.

## 5. Instalar

```bash
bash scripts/desplegar.sh instalar --version=<etiqueta o commit>
php artisan panel:crear-superadmin
php artisan panel:comprobar --web
```

El primero instala las dependencias, compila, crea las tablas, los roles y el
enlace de las imágenes, y publica los archivos. Si PHP, Composer o NVM no están en
su sitio habitual, indícalo: `--php=/usr/bin/php8.3`, `--composer=<ruta>`,
`--nvm=<carpeta>`.

El último es **la lista de comprobación**: tiene que salir todo en verde. Con
`--web` pide páginas a `APP_URL` como un navegador y comprueba, entre otras cosas,
que el `.env` no se puede descargar.

## 6. Tareas programadas

Si hay cron, una sola entrada:

```cron
* * * * * cd <carpeta del proyecto> && php artisan schedule:run >> /dev/null 2>&1
```

**Si no lo hay, no pasa nada**: la aplicación hace lo mismo después de responder a
una visita. La única diferencia es que lo programado se publica cuando alguien
entra o la web pide contenido, no al minuto exacto.

## 7. Conectar la web pública y entregar

En el panel, **Administración → Conexión web**: descarga la documentación para
quien haga la web, crea una clave (añade su dominio si llama desde el navegador) y
**envíala por otro canal**. El probador confirma que la API responde.

Al cliente, la dirección y su cuenta. Recuérdale que cambie la contraseña al
entrar.

---

## Actualizar

```bash
cd <carpeta del proyecto>

# Revisa si se puede, sin cambiar nada
bash scripts/desplegar.sh comprobar  --version=<etiqueta o commit>

# Actualiza
bash scripts/desplegar.sh actualizar --version=<etiqueta o commit>
```

La versión es siempre **exacta**: una etiqueta o un commit. Una rama se rechaza,
porque puede cambiar entre que se prueba y se despliega.

Qué hace, por este orden:

1. **Comprueba**: usuario, PHP, Composer, espacio, base de datos, archivos
   cambiados a mano y que no haya otro despliegue en marcha.
2. **Prepara** la versión nueva en una carpeta aparte, con la web abierta:
   Composer, Node, `npm ci --include=dev` y `npm run build`. Si algo falla aquí, la
   web ni se entera.
3. Pone la web **en mantenimiento** y copia la base de datos, el `.env`, las
   dependencias y la compilación anterior.
4. **Cambia** el código, publica los archivos, aplica las migraciones y rehace las
   cachés.
5. **Comprueba** la versión nueva, también desde la web, antes de abrirla.
6. **Abre** la web. Si algo ha fallado desde el paso 3, deja antes todo como
   estaba, incluida la base de datos.

La web está cerrada solo entre los pasos 3 y 6: segundos, más lo que tarden las
migraciones. Mientras tanto, la API también responde 503.

El `.env`, `storage/` y los archivos cambiados a mano no se tocan.

| Opción | Para qué |
|---|---|
| `--php=`, `--composer=`, `--nvm=` | Rutas, si no son las habituales |
| `--instalar-node` | Instala con NVM la versión de `.nvmrc` si falta |
| `--respaldos=<carpeta>` | Dónde guardar las copias (por defecto, `storage/despliegues`) |
| `--conservar=<n>` | Cuántas guardar (por defecto, 3) |
| `--sin-copia-bd` | Si la copia se hace por otro medio. Un fallo en una migración habrá que arreglarlo a mano |
| `--sin-http` | Si el servidor no puede acceder a su propio dominio. Compruébalo tú después |

Si se corta la conexión SSH durante el cambio, el script sigue hasta el final y
deja el resultado en el registro. Si el servidor se apaga a mitad, la siguiente
ejecución lo detecta y dice cómo deshacerlo.

### Volver atrás

```bash
bash scripts/desplegar.sh listar
bash scripts/desplegar.sh revertir          # la última
```

Vuelven el código, las dependencias y la compilación. **La base de datos se queda
como está**, con lo que se haya escrito desde la actualización. Si la versión
anterior no funciona con las migraciones nuevas:

```bash
bash scripts/desplegar.sh revertir --con-base-de-datos
```

> Eso **borra lo guardado desde la actualización**: artículos, imágenes
> registradas, usuarios. Antes se guarda una copia de cómo estaba.

---

## Actualizar una instalación anterior a este procedimiento

Las versiones antiguas llevaban `public/build` dentro del repositorio y no traían
el script. **No uses `git pull`**: al quitar esa carpeta del repositorio, Git
borraría la compilación y el panel se quedaría en blanco hasta volver a compilar.

La primera vez se saca el script de la versión nueva:

```bash
cd <carpeta del proyecto>
git fetch --tags origin
git show <commit>:scripts/desplegar.sh > ~/desplegar.sh

bash ~/desplegar.sh comprobar  --proyecto="$PWD" --version=<commit>
bash ~/desplegar.sh actualizar --proyecto="$PWD" --version=<commit>
```

Se conserva la compilación antigua hasta que la nueva está lista, y vuelve si hay
que dar marcha atrás.

**Si la carpeta del dominio está separada del proyecto**, añade antes
`APP_PUBLIC_PATH` al `.env`. Sin eso, la versión nueva se publicaría en un sitio y
la web serviría otro: el script lo detecta y vuelve atrás. El `index.php` hecho a
mano se respeta. Cuando todo funcione, conviene cambiarlo por el del panel:

```bash
php artisan panel:publicar --forzar    # guarda una copia del anterior
```

**Si el proyecto se subió sin Git**, el script no puede volver atrás solo. Haz
copia de la base de datos, clona el repositorio en una carpeta nueva, sitúala en
la versión con `git checkout <commit>`, copia en ella el `.env` y `storage/app`, y
ejecuta ahí `bash scripts/desplegar.sh instalar`: con una base de datos que ya tiene
contenido, solo aplica las migraciones que falten. Cuando funcione, cambia la carpeta del dominio.

---

## Seguridad

`php artisan panel:comprobar` revisa todo esto y dice cómo arreglarlo. Los avisos
(`!`) no impiden funcionar; los errores (`✗`), sí.

| Qué | Cómo queda |
|---|---|
| Cookie de sesión | Con `APP_ENV=production` y `APP_URL` en `https://` viaja siempre cifrada, diga lo que diga el `.env` |
| HSTS | `SECURITY_HSTS_ENABLED=true` cuando el certificado se renueve solo. Incluye los subdominios del panel |
| Política de contenido (CSP) | En **observación**: no bloquea nada |
| Archivos privados | `panel:comprobar --web` intenta descargarlos |

### Activar la política de contenido

Limita de dónde puede cargar cosas el panel. Al principio solo observa
(`SECURITY_CSP=report-only`). Para activarla en una instalación:

1. Usa el panel unos días: el editor, la biblioteca y la vista previa.
2. Mira la consola del navegador (F12). No debe haber avisos de
   *Content-Security-Policy*.
3. Pon `SECURITY_CSP=enforce` y ejecuta `php artisan config:cache`.

Para volver atrás, lo mismo con `report-only`.

### Servidores con nginx

nginx no lee los `.htaccess`. Si sirve él la web, sin Apache detrás, la
configuración del dominio debe enviar a `index.php` lo que no exista, negar los
archivos ocultos (salvo `.well-known`) y no ejecutar PHP bajo `/storage/`.

---

## Casos particulares

### No se pueden crear enlaces simbólicos

`panel:publicar` avisa. Antes de subir la primera imagen, pon en el `.env`:

```dotenv
MEDIA_DISK=public_directo
```

Los archivos se guardarán directamente en la carpeta pública. Con imágenes ya
subidas, muévelas de `storage/app/public/` a `storage/` dentro de la carpeta
pública **y** cambia la columna `disk` de la tabla `media`.

### No hay memoria para compilar

Si el proceso termina con «Killed», compila en otra máquina con el mismo commit,
súbelo y publícalo:

```bash
php artisan panel:publicar --compilacion=<carpeta subida>
```

### Sin acceso SSH

No se puede instalar así. Usa la terminal del panel del alojamiento, si la trae, o
cambia de plan. **No inventes una ruta web que ejecute Artisan**: acabaría siendo
una puerta abierta.

---

## Copias de seguridad

Las del script sirven para deshacer una actualización; no sustituyen a las
habituales, que deben guardarse **fuera del servidor**:

| Qué | Cada cuánto |
|---|---|
| Base de datos | Diaria |
| `storage/app/public`, con las imágenes | Semanal |
| `.env` | Cuando cambie |

> Comprueba alguna vez que la copia **se puede restaurar**.

---

## Si algo va mal

**Empieza por `php artisan panel:comprobar --web`.** Casi todo lo de abajo lo dice
él.

| Síntoma | Causa y solución |
|---|---|
| Página en blanco o sin estilos | Falta la compilación o no está publicada: `php artisan panel:publicar` |
| Error 500 | `storage/logs/laravel.log`. Tras cambiar el `.env`, `php artisan config:cache` |
| No se ven las imágenes | Falta el enlace `storage`, o lleva a otra carpeta |
| Sale la página del alojamiento | Hay un `index.html` en la carpeta del dominio: bórralo |
| No se puede entrar: vuelve siempre al acceso | Se accede por `http://`. Activa el certificado y la redirección a `https://` |
| Fechas desplazadas | `DB_TIMEZONE` no coincide con la de la aplicación |
| La actualización vuelve atrás sola | El motivo está en `storage/despliegues/<id>/registro.log` |
| «Ya hay otro despliegue en marcha» | Lo hay, o se cortó. El mensaje dice qué carpeta borrar |
| La web pública no recibe nada | El probador de **Conexión web**. Comprueba que la clave no esté revocada |
