<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Queries\HistorialDelRegistro;
use App\Support\ListadoPaginado;
use App\Support\RangoDeFechas;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditoriaApiController extends Controller
{
    public function audits(Request $request)
    {
        $tabla = $this->tablaDeLectura();

        // Sin el permiso de leer la vista (falta el rol lector en la V3), se dice y no se cae.
        if (! $this->sePuedeLeer($tabla)) {
            return response()->json([
                'data' => [],
                'summary' => ['total' => 0, 'creados' => 0, 'actualizados' => 0, 'borrados' => 0, 'personas' => 0],
                'meta' => null,
                'unavailable' => true,
                'message' => 'La auditoría se guarda, pero esta conexión no tiene permiso para leerla.',
            ]);
        }

        $q = DB::table($tabla.' as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->select([
                'a.id', 'a.event', 'a.auditable_type', 'a.auditable_id',
                'a.old_values', 'a.new_values', 'a.url', 'a.ip_address', 'a.created_at',
                'u.name as user_name', 'u.email as user_email',
            ]);

        if ($evento = trim((string) $request->query('event', ''))) {
            $q->where('a.event', $evento);
        }

        // El historial de un registro: «¿quién cambió el pedido 1234?» sin hojear cientos de filas.
        $tipo = trim((string) $request->query('tipo', ''));
        if ($tipo !== '' && preg_match('/^[A-Za-z\\\\]{1,120}$/', $tipo)) {
            $q->where(fn ($w) => $w->where('a.auditable_type', $tipo)
                ->orWhere('a.auditable_type', 'like', '%\\\\'.$tipo));
        }

        if (ctype_digit($registro = (string) $request->query('registro', ''))) {
            $q->where('a.auditable_id', (int) $registro);
        }

        // `desde`/`hasta` mandan; `days` queda para los enlaces que ya lo usan.
        if ($rango = RangoDeFechas::delPanel($request)) {
            RangoDeFechas::recortar($q, $rango, 'a.created_at');
        } elseif ($dias = (int) $request->query('days')) {
            $q->where('a.created_at', '>=', Carbon::now()->subDays($dias));
        }

        $respuesta = ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['u.name', 'u.email', 'a.auditable_type', 'a.url'],
            ordenables: [
                'id' => 'a.id',
                'event' => 'a.event',
                'created_at' => 'a.created_at',
                'user_name' => 'u.name',
            ],
            ordenPorDefecto: 'id',
            resumen: fn ($f) => $this->resumenDeAuditoria($f),
            columnaDelPeriodo: 'a.created_at',
        );
        HistorialDelRegistro::nombrarPersonas($respuesta['data']);

        return response()->json($respuesta);
    }

    private function tablaDeLectura(): string
    {
        // La app no lee `audit.audits`: lee la vista sin valores sensibles (MR-20261203_019).
        return 'audit.audits_panel';
    }

    private function sePuedeLeer(string $tabla): bool
    {
        return (bool) DB::selectOne(
            "SELECT coalesce(has_table_privilege(to_regclass(?), 'SELECT'), false) AS puede",
            [$tabla],
        )->puede;
    }

    private function resumenDeAuditoria($q): array
    {
        $r = ListadoPaginado::soloAgregados($q, "
            COUNT(*) as total,
            SUM(CASE WHEN a.event = 'created' THEN 1 ELSE 0 END) as creados,
            SUM(CASE WHEN a.event = 'updated' THEN 1 ELSE 0 END) as actualizados,
            SUM(CASE WHEN a.event = 'deleted' THEN 1 ELSE 0 END) as borrados,
            COUNT(DISTINCT a.user_id) as personas
        ");

        return [
            'total' => (int) ($r->total ?? 0),
            'creados' => (int) ($r->creados ?? 0),
            'actualizados' => (int) ($r->actualizados ?? 0),
            'borrados' => (int) ($r->borrados ?? 0),
            'personas' => (int) ($r->personas ?? 0),
        ];
    }

    /* ==================================================================
       BLOQUES DEL PANEL DE INICIO, POR ÁREA

       El panel dejó de ser el mismo para todos. Dos reglas, y en este orden:

       1. QUÉ se ve lo decide el permiso, no el área. Cada bloque va detrás del
          módulo que lo alimenta, así que nadie recibe en el inicio un dato que
          no podría abrir en su sección. Que sea el mismo permiso evita que
          aparezca una tercera regla capaz de discrepar de las otras dos.

       2. QUÉ VA PRIMERO lo decide el área. SST puede ver los pedidos, pero lo
          que necesita al entrar es quién está rodando sin SOAT. Un panel que
          empieza con los ingresos obliga a bajar todos los días hasta lo suyo.
       ================================================================== */
}
