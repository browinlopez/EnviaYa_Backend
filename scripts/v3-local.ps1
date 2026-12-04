# Levanta la base V3 en local de punta a punta; se puede correr las veces que haga falta.
# Uso (desde la raíz del backend): powershell -ExecutionPolicy Bypass -File scripts/v3-local.ps1
$ErrorActionPreference = 'Stop'
$raiz = Split-Path -Parent $PSScriptRoot
Set-Location $raiz

$env_ = @{}
Get-Content (Join-Path $raiz '.env') | ForEach-Object {
    if ($_ -match '^\s*(DB_V3_[A-Z_]+)\s*=\s*(.*)$') { $env_[$Matches[1]] = $Matches[2].Trim('"') }
}
foreach ($clave in 'DB_V3_PORT', 'DB_V3_DATABASE', 'DB_V3_DATABASE_TEST', 'DB_V3_USERNAME', 'DB_V3_PASSWORD',
    'DB_V3_MIGRATOR_USERNAME', 'DB_V3_MIGRATOR_PASSWORD', 'DB_V3_ADMIN_PASSWORD') {
    if (-not $env_[$clave]) { throw "Falta $clave en el .env (ver .env.example)." }
}

$contenedor = 'vecipaya-pg'
# Lo que docker o psql dicen por stderr (un NOTICE) no es un fallo; el código de salida, sí.
function Invoke-Docker {
    $ErrorActionPreference = 'Continue'
    & docker @args
    if ($LASTEXITCODE -ne 0) { throw "docker $($args -join ' ') falló" }
}

# 1. El contenedor propio de la V3 (PostgreSQL 16, como la CI), con su volumen.
$existe = docker ps -a --filter "name=^$contenedor$" --format '{{.Names}}'
if (-not $existe) {
    Write-Host "Creando el contenedor $contenedor en el puerto $($env_.DB_V3_PORT)…"
    Invoke-Docker run -d --name $contenedor --restart unless-stopped `
        -p "127.0.0.1:$($env_.DB_V3_PORT):5432" -v vecipaya-pgdata:/var/lib/postgresql/data `
        -e "POSTGRES_PASSWORD=$($env_.DB_V3_ADMIN_PASSWORD)" -e TZ=UTC postgres:16 | Out-Null
} else {
    Invoke-Docker start $contenedor | Out-Null
}
for ($i = 0; $i -lt 60; $i++) {
    docker exec $contenedor pg_isready -U postgres -q
    if ($LASTEXITCODE -eq 0) { break }
    Start-Sleep -Seconds 1
}

# 2. Roles y bases (desarrollo y pruebas), con el superusuario del contenedor.
Invoke-Docker cp database/v3/. "${contenedor}:/tmp/v3/"
# El rol del respaldo es opcional en local: solo si el .env trae su clave.
$respaldo = @()
if ($env_.DB_V3_BACKUP_PASSWORD) {
    $usuario = if ($env_.DB_V3_BACKUP_USERNAME) { $env_.DB_V3_BACKUP_USERNAME } else { 'vecipaya_respaldo' }
    $respaldo = @('-v', "respaldo=$usuario", '-v', "respaldo_clave=$($env_.DB_V3_BACKUP_PASSWORD)")
}
foreach ($base in $env_.DB_V3_DATABASE, $env_.DB_V3_DATABASE_TEST) {
    Invoke-Docker exec $contenedor psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres `
        -v "base=$base" -v "migrador=$($env_.DB_V3_MIGRATOR_USERNAME)" -v "migrador_clave=$($env_.DB_V3_MIGRATOR_PASSWORD)" `
        -v "runtime=$($env_.DB_V3_USERNAME)" -v "runtime_clave=$($env_.DB_V3_PASSWORD)" @respaldo -f /tmp/v3/aprovisionar.sql
}

# 3. Migraciones de Laravel, el único que cambia el esquema (norma, operaciones §1).
foreach ($base in $env_.DB_V3_DATABASE, $env_.DB_V3_DATABASE_TEST) {
    $env:DB_V3_DATABASE = $base
    & php artisan migrate --database=pgsql_v3_migrador --path=database/migrations_v3 --force
    if ($LASTEXITCODE -ne 0) { throw "Las migraciones V3 fallaron en $base" }
}
Remove-Item Env:DB_V3_DATABASE

# 4. Catálogos de referencia en las dos bases y pruebas de integridad en la de pruebas.
foreach ($base in $env_.DB_V3_DATABASE, $env_.DB_V3_DATABASE_TEST) {
    Invoke-Docker exec -e "PGPASSWORD=$($env_.DB_V3_MIGRATOR_PASSWORD)" $contenedor psql -X -q -v ON_ERROR_STOP=1 `
        -h 127.0.0.1 -U $env_.DB_V3_MIGRATOR_USERNAME -d $base -f /tmp/v3/semilla_referencia.sql
}
Invoke-Docker exec $contenedor psql -X -q -v ON_ERROR_STOP=1 -U postgres -d $env_.DB_V3_DATABASE_TEST `
    -v "runtime=$($env_.DB_V3_USERNAME)" -f /tmp/v3/integridad.sql

Write-Host "Listo: $($env_.DB_V3_DATABASE) y $($env_.DB_V3_DATABASE_TEST) en 127.0.0.1:$($env_.DB_V3_PORT)."
