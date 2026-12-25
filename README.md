> [!IMPORTANT]
> **Antes de tocar este repositorio, lee [REGLAS.md](REGLAS.md).** Flujo de ramas, checks
> antes del merge y la regla de comentarios (una línea, solo el porqué) son obligatorios para
> cualquier persona o herramienta.

# Backend de VeciPa'Ya

La API que usan la app, el panel de administración, el panel de aliados y la web. También manda los
avisos, cobra con Bold, atiende el websocket y corre las tareas programadas.

- **PHP 8.2** (la versión de la imagen; la CI prueba 8.2 y 8.3) y **Laravel 12**, con Octane y Swoole.
- **PostgreSQL**: la base V3, con los esquemas `app` y `audit`. Es la única; MySQL se retiró en
  diciembre de 2026.
- **Reverb** para el tiempo real y la cola de trabajos en la base.

## Levantarlo en local

Hace falta PHP 8.2 con `pdo_pgsql`, Composer y Docker Desktop abierto.

1. `composer install`
2. Copia `.env.example` a `.env` y corre `php artisan key:generate`.
3. En el `.env`, pon claves tuyas en las `DB_V3_*` y quita el `#` de `AUDIT_TABLE=audit.audits`.
4. Crea y migra la base local (PostgreSQL 16 en `127.0.0.1:5434`):

   ```powershell
   powershell -ExecutionPolicy Bypass -File scripts/v3-local.ps1
   ```

5. `php artisan serve`

Para tener una cuenta de cada rol: `php artisan v3:cuentas-de-prueba`. El detalle está en
[`database/v3/LEEME.md`](database/v3/LEEME.md).

## Probar

```bash
vendor/bin/pest --configuration=phpunit.v3.xml
```

Corre sobre `vecipaya_v3_test`. La lista completa de revisiones antes de un merge está en
[REGLAS.md](REGLAS.md) §3, y la CI en `.github/workflows/pruebas-pgsql.yml`.

## Dónde está cada cosa

| Carpeta | Qué tiene |
|---|---|
| `routes/api.php` | Las rutas de la API, en `/v1` |
| `routes/console.php` | Las tareas programadas y su hora |
| `app/Http/Controllers/<Dominio>/` | Los controladores |
| `app/Services/`, `app/Queries/` | La lógica del negocio y las consultas grandes |
| `app/Models/` | Los modelos |
| `database/migrations_v3/` | Las migraciones. Todo cambio de la base va aquí |
| `tests/V3/` | Las pruebas |

## Desplegar

Producción se construye desde `main` con `docker-compose.yml`: cuatro contenedores (`api`, `reverb`,
`worker` y `scheduler`) con una sola imagen. La `api` aplica las migraciones al arrancar si tiene
`DB_V3_MIGRATOR_PASSWORD`.

## Más documentación

- [`docs/RESTAURAR-LA-BASE.md`](docs/RESTAURAR-LA-BASE.md): qué hacer si se pierde la base.
- [`docs/bd-v3/`](docs/bd-v3/): las decisiones de la base V3 y el paso desde MySQL.
- [`AGENTS.md`](AGENTS.md) y [`docs/laravel-12/`](docs/laravel-12/): el estándar de código y sus excepciones.
- La guía de despliegue, las variables y los comandos están en la carpeta `Documentacion` del proyecto.
