#!/usr/bin/env bash
#
# ARRANQUE DE CADA CONTENEDOR
#
# La misma imagen sirve para los cuatro procesos que necesita la plataforma —la
# API, el websocket, la cola y el programador— y el primer argumento decide cuál
# es este contenedor. Un proceso por contenedor: si la cola se atasca, se
# reinicia sola sin tumbar la API.
#
# Uso:  entrypoint.sh {api|reverb|worker|scheduler}

set -euo pipefail

ROL="${1:-api}"

log() { echo "[$(date -u '+%Y-%m-%d %H:%M:%S')] [$ROL] $*"; }

# ---------------------------------------------------------------------------
# Esperar a la base de datos
#
# Docker arranca los contenedores a la vez, así que el primer `migrate` suele
# llegar antes de que MySQL acepte conexiones. Sin esta espera el contenedor
# muere, Dokploy lo reinicia, y el despliegue parece roto cuando solo iba
# rápido.
# ---------------------------------------------------------------------------
# Con la V3 la API entra a PostgreSQL con el rol de runtime; MySQL queda para la vuelta atrás.
CONEXION="${DB_CONNECTION:-mysql}"
es_v3() { [ "$CONEXION" = "pgsql_v3" ]; }

# Abre la conexión por defecto con PDO: corre antes de `config:cache`, así que lee el entorno.
PDO_DE_LA_APP='
  $e = fn (string $k, string $d = "") => getenv($k) ?: $d;
  $o = [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
  $v3 = $e("DB_CONNECTION") === "pgsql_v3";
  $pdo = $v3
    ? new PDO(sprintf("pgsql:host=%s;port=%s;dbname=%s;sslmode=%s", $e("DB_V3_HOST", "127.0.0.1"),
        $e("DB_V3_PORT", "5434"), $e("DB_V3_DATABASE", "vecipaya_v3"), $e("DB_V3_SSLMODE", "prefer")),
        $e("DB_V3_USERNAME", "vecipaya_app"), $e("DB_V3_PASSWORD"), $o)
    : new PDO(sprintf("mysql:host=%s;port=%s;dbname=%s", $e("DB_HOST", "127.0.0.1"), $e("DB_PORT", "3306"),
        $e("DB_DATABASE")), $e("DB_USERNAME"), $e("DB_PASSWORD"), $o);
'

esperar_base() {
  local intentos=0
  until php -r 'try {'"$PDO_DE_LA_APP"' exit(0); } catch (Throwable $t) { exit(1); }' 2>/dev/null; do
    intentos=$((intentos + 1))
    if [ "$intentos" -ge 60 ]; then
      log "La base de datos no respondió en 120 s."
      if es_v3; then
        log "  Intentado: ${DB_V3_HOST:-sin DB_V3_HOST}:${DB_V3_PORT:-5434}, base '${DB_V3_DATABASE:-sin DB_V3_DATABASE}'."
      else
        log "  Intentado: ${DB_HOST:-sin DB_HOST}:${DB_PORT:-3306}, base '${DB_DATABASE:-sin DB_DATABASE}'."
      fi
      log "  Si la base vive en este mismo servidor, el host no puede ser su IP"
      log "  pública: un contenedor no puede salir y volver a entrar por ella."
      log "  Usar host.docker.internal, o el nombre del servicio de la base."
      exit 1
    fi
    log "Esperando a la base de datos ($CONEXION)… ($intentos)"
    sleep 2
  done
  log "Base de datos disponible ($CONEXION)."
}

# ---------------------------------------------------------------------------
# Cachés de Laravel
#
# Se generan AQUÍ y no en el Dockerfile. `config:cache` congela el valor de
# cada env() en un archivo, y durante el build las variables del servidor
# todavía no existen: la imagen quedaba con la configuración de desarrollo
# dentro y la ignoraba en producción, porque la caché gana sobre el entorno.
# ---------------------------------------------------------------------------
cachear() {
  php artisan config:cache
  php artisan route:cache
  php artisan view:cache
  log "Configuración, rutas y vistas cacheadas."
}

esperar_base

# Las migraciones van ANTES de cachear la configuración, y no al revés.
#
# `config:cache` congela el valor de cada env() en un archivo, CACHE_STORE
# incluido, y a partir de ahí la caché gana sobre el entorno. Cacheando primero,
# el `CACHE_STORE=array` de la línea de migración no tenía ningún efecto: la
# migración seguía buscando la tabla `cache` que aún no existía.
# La V3 la migra solo su dueño; el rol de runtime no puede crear tablas y no debe intentarlo.
migrar_v3() {
  if [ -z "${DB_V3_MIGRATOR_PASSWORD:-}" ]; then
    log "Sin DB_V3_MIGRATOR_PASSWORD: no se migra al arrancar; la V3 la migra el operador."
    return 0
  fi
  log "Aplicando las migraciones de la V3 con el migrador…"
  CACHE_STORE=array php artisan migrate --database=pgsql_v3_migrador     --path=database/migrations_v3 --force --no-interaction
}

migrar_si_toca() {
  [ "$ROL" = "api" ] || return 0

  # La configuracion cacheada del arranque ANTERIOR se tira antes de migrar.
  #
  # Mas abajo se hace `unset DB_V3_MIGRATOR_PASSWORD` antes de `cachear`, a
  # proposito: la clave del dueno del esquema no debe quedar congelada en el
  # archivo que usa el proceso que atiende. El efecto no previsto es que ese
  # archivo queda con la clave del migrador VACIA, y sobrevive en la capa
  # escribible del contenedor.
  #
  # `restart: unless-stopped` reinicia el MISMO contenedor, no uno nuevo. En ese
  # segundo arranque `migrate` carga el archivo viejo en vez del entorno, se
  # encuentra la clave vacia y muere con "fe_sendauth: no password supplied".
  # Como vuelve a morir cada vez, el contenedor queda en bucle para siempre y
  # Traefik contesta 404 porque no hay a quien enrutar. Medido en produccion:
  # la API estuvo asi once dias, del 28 de noviembre al 9 de diciembre de 2026.
  #
  # Un despliegue nuevo no lo destapaba porque crea un contenedor limpio: el
  # fallo solo aparece al primer reinicio, que es cuando nadie esta mirando.
  php artisan config:clear

  # Con la caché en la base —que es lo normal acá— la primera migración de un
  # servidor nuevo se muerde la cola: spatie/permission vacía su caché al
  # migrar, esa caché vive en la tabla `cache`, y esa tabla la crea justamente
  # la migración que todavía no ha corrido. El contenedor moría con
  # "Base table or view not found: enviaya.cache" y Dokploy lo reiniciaba en
  # bucle, sin base y sin explicación.
  #
  # Durante la migración la caché va en memoria. El resto de la vida del
  # contenedor usa la que diga el entorno.
  if es_v3; then
    migrar_v3
  else
    log "Aplicando migraciones…"
    CACHE_STORE=array php artisan migrate --force --no-interaction
  fi

  # Enlace público de storage. Es idempotente; si ya existe no hace nada.
  php artisan storage:link --force || true
}

# ---------------------------------------------------------------------------
# Los demás esperan a que la API haya migrado
#
# Antes esto lo resolvía `depends_on: service_healthy` en el compose, pero eso
# ata el despliegue entero a que la API pase su comprobación de salud dentro
# del plazo que decida quien lance el `compose up`. Dokploy se cansaba de
# esperar y daba el despliegue por fallido —"dependency failed to start"—
# aunque la API estuviera arrancando perfectamente.
#
# Ahora cada contenedor se espera solo, y lo que espera es lo único que de
# verdad necesita: que exista la tabla `cache`. Es la que crea la primera
# migración, así que su presencia significa "las migraciones ya corrieron".
# Sin ella el trabajador de la cola muere al arrancar.
# ---------------------------------------------------------------------------
# En MySQL basta la tabla `cache`; en la V3 la última migración, que el runtime puede leer.
testigo_de_migraciones() {
  if es_v3; then
    basename "$(ls database/migrations_v3/*.php | sort | tail -n 1)" .php
  else
    echo cache
  fi
}

esperar_migraciones() {
  [ "$ROL" = "api" ] && return 0

  local intentos=0
  # El nombre de la tabla viaja por el entorno y no escrito dentro del PHP.
  # Entre las comillas simples que envuelven a `php -r` no caben más comillas
  # simples, y escapar las dobles deja el código roto: así se evitan las dos.
  until TESTIGO="$(testigo_de_migraciones)" php -r 'try {'"$PDO_DE_LA_APP"'
      $sql = $v3 ? "select count(*) from app.migrations where migration = ?"
        : "select count(*) from information_schema.tables where table_schema = database() and table_name = ?";
      $c = $pdo->prepare($sql);
      $c->execute([getenv("TESTIGO")]);
      exit($c->fetchColumn() ? 0 : 1);
    } catch (Throwable $t) { exit(1); }' 2>/dev/null; do
    intentos=$((intentos + 1))
    if [ "$intentos" -ge 150 ]; then
      log "Las migraciones no terminaron en 5 minutos. Se arranca igual."
      return 0
    fi
    log "Esperando a que la API termine de migrar… ($intentos)"
    sleep 2
  done
  log "Migraciones aplicadas."
}

# Solo la API migra. Si lo hicieran los cuatro contenedores a la vez, dos
# podrían aplicar la misma migración y dejar la tabla a medias.
migrar_si_toca
esperar_migraciones
# La clave del dueño del esquema no se queda en la caché de configuración del proceso que atiende.
unset DB_V3_MIGRATOR_PASSWORD
cachear

case "$ROL" in
  api)
    log "Arrancando Octane en el puerto 8000."
    exec php artisan octane:start \
      --server=swoole \
      --host=0.0.0.0 \
      --port=8000 \
      --workers=auto \
      --task-workers=auto
    ;;

  reverb)
    # El websocket. Escucha en 8080 dentro de la red de Docker; el dominio
    # público lo termina Traefik, que es quien pone el TLS.
    log "Arrancando Reverb en el puerto 8080."
    exec php artisan reverb:start --host=0.0.0.0 --port=8080
    ;;

  worker)
    # La cola. Acá se entregan los avisos por websocket, las notificaciones al
    # teléfono y los correos: sin este contenedor el pedido avanza igual pero
    # nadie se entera.
    #
    # `--max-time` recicla el proceso cada hora: PHP de larga vida acumula
    # memoria, y reiniciarlo a propósito sale más barato que perseguir la fuga.
    log "Arrancando el trabajador de la cola."
    exec php artisan queue:work \
      --queue=default \
      --tries=3 \
      --backoff=10 \
      --max-time=3600 \
      --sleep=3
    ;;

  scheduler)
    # El programador: resumen diario a las 7:00 y copias de seguridad de
    # madrugada. `schedule:work` es el equivalente al cron de toda la vida,
    # pero dentro del contenedor y sin tener que tocar el crontab del VPS.
    log "Arrancando el programador de tareas."
    exec php artisan schedule:work
    ;;

  *)
    log "Rol desconocido: '$ROL'. Se esperaba api, reverb, worker o scheduler."
    exit 1
    ;;
esac
