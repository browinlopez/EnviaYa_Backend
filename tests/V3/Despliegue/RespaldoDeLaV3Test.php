<?php

use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Spatie\DbDumper\Databases\PostgreSql;

/** @return array<string, mixed> */
function configDeCopiasCon(string $conexion): array
{
    $antes = [$_ENV['DB_CONNECTION'] ?? null, $_SERVER['DB_CONNECTION'] ?? null, getenv('DB_CONNECTION')];
    $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = $conexion;
    putenv("DB_CONNECTION={$conexion}");

    try {
        return require base_path('config/backup.php');
    } finally {
        [$_ENV['DB_CONNECTION'], $_SERVER['DB_CONNECTION']] = [$antes[0], $antes[1]];
        putenv($antes[2] === false ? 'DB_CONNECTION' : "DB_CONNECTION={$antes[2]}");
    }
}

it('con la V3 la copia nocturna sale del rol de respaldo y no del de runtime', function () {
    expect(configDeCopiasCon('pgsql_v3')['backup']['source']['databases'])->toBe(['pgsql_v3_respaldo'])
        ->and(configDeCopiasCon('mysql')['backup']['source']['databases'])->toBe(['mysql']);
});

it('la copia de la V3 es un pg_dump de los esquemas de la app con el rol de respaldo', function () {
    config(['database.connections.pgsql_v3_respaldo.username' => 'vecipaya_respaldo']);
    $dumper = DbDumperFactory::createFromConnection('pgsql_v3_respaldo');

    expect($dumper)->toBeInstanceOf(PostgreSql::class)
        ->and($dumper->getDumpCommand('copia.sql'))->toContain('pg_dump')
        ->toContain('--schema=app --schema=audit')
        ->toContain('--format=custom')
        ->toContain('vecipaya_respaldo');
});

it('el volcado de la V3 lleva la extensión de pg_restore y el de MySQL sigue en .sql', function () {
    expect(configDeCopiasCon('pgsql_v3')['backup']['database_dump_file_extension'])->toBe('dump')
        ->and(configDeCopiasCon('mysql')['backup']['database_dump_file_extension'])->toBe('');
});
