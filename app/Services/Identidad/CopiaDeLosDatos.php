<?php

declare(strict_types=1);

namespace App\Services\Identidad;

use App\Models\Operacion\Pqrs;
use App\Services\Conjuntos\CarteraDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ConvivenciaDelConjunto;
use App\Services\Conjuntos\MiResidencia;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Lo que guardamos de una persona (Ley 1581), una tabla por sección; sin contraseña, 2FA ni tokens.
class CopiaDeLosDatos
{
    private const ESTADOS_DEL_PEDIDO = [
        'draft' => 'Borrador', 'pending' => 'Pendiente', 'confirmed' => 'Confirmado',
        'completed' => 'Entregado', 'cancelled' => 'Cancelado',
    ];

    private const ESTADOS_DEL_PAGO = [
        'pending' => 'Pendiente', 'succeeded' => 'Aprobado', 'failed' => 'Fallido',
        'refunded' => 'Reembolsado', 'cancelled' => 'Cancelado',
    ];

    private const ESTADOS_DEL_CASO = [Pqrs::ABIERTO => 'Abierto', Pqrs::EN_GESTION => 'En gestión', Pqrs::RESUELTO => 'Resuelto', Pqrs::CERRADO => 'Cerrado'];

    /** @return array{nombre: string, secciones: list<array{titulo: string, cabecera: list<string>, filas: list<list<mixed>>, pesos: list<int>}>}|null */
    public function de(int $usuarioId): ?array
    {
        $u = DB::table('users')->where('id', $usuarioId)->first();
        if (! $u) {
            return null;
        }

        $compradores = DB::table('buyers')->where('user_id', $usuarioId)->pluck('id')->all();

        $secciones = array_values(array_filter([
            $this->cuenta($u),
            $this->roles($usuarioId),
            $this->direcciones($usuarioId),
            $this->residencia($usuarioId),
            $this->pedidos($compradores),
            $this->pagos($compradores),
            $this->calificaciones($compradores),
            $this->casos($usuarioId),
            $this->casosDelConjunto($usuarioId),
            $this->mudanzas($usuarioId),
            $this->censo($usuarioId),
            $this->convivencia($usuarioId),
            $this->cartera($usuarioId),
            $this->fiado($usuarioId),
            $this->domiciliosGratis($usuarioId),
            $this->favoritas($usuarioId),
            $this->dispositivos($usuarioId),
            $this->comoDomiciliario($usuarioId),
            $this->comoDueno($usuarioId),
            $this->mensajes($usuarioId),
        ]));

        return ['nombre' => (string) $u->name, 'secciones' => $secciones];
    }

    private function cuenta(object $u): array
    {
        $referido = DB::table('referral_codes')->where('user_id', $u->id)->value('code');

        return $this->seccion('Tu cuenta', ['Dato', 'Valor'], [
            ['Nombre', $u->name],
            ['Correo', $u->email],
            ['Teléfono', $u->phone],
            ['Dirección', $u->address],
            ['Cuenta creada el', $this->fecha($u->created_at)],
            ['Correo verificado el', $this->fecha($u->email_verified_at)],
            ['Aceptó la política de datos el', $this->fecha($u->policy_accepted_at)],
            ['Versión de la política', $u->policy_version],
            ['Desde qué IP la aceptó', $u->policy_ip],
            ['Código para invitar', $referido],
            ['Estado', (int) $u->status === 1 ? 'Activa' : 'Inactiva'],
        ], siempre: true);
    }

    private function roles(int $id): ?array
    {
        return $this->seccion('Papeles en VeciPa\'Ya', ['Papel', 'Desde'], DB::table('user_roles as ur')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('ur.user_id', $id)->orderBy('ur.created_at')
            ->get(['r.name', 'ur.created_at'])
            ->map(fn ($r) => [$r->name, $this->fecha($r->created_at)])->all());
    }

    private function direcciones(int $id): ?array
    {
        return $this->seccion('Direcciones', ['Nombre', 'Dirección', 'Detalle', 'Conjunto', 'Latitud', 'Longitud', 'Activa'], DB::table('user_addresses as a')
            ->leftJoin('residential_complexes as c', 'c.id', '=', 'a.complex_id')
            ->where('a.user_id', $id)->orderBy('a.id')
            ->get(['a.name', 'a.address', 'a.street', 'c.name as conjunto', 'a.latitude', 'a.longitude', 'a.status'])
            ->map(fn ($a) => [$a->name, $a->address, $a->street, $a->conjunto, $a->latitude, $a->longitude, (int) $a->status === 1 ? 'Sí' : 'No'])->all());
    }

    private function residencia(int $id): ?array
    {
        return $this->seccion('Dónde vives en el conjunto', ['Conjunto', 'Torre', 'Apartamento', 'Como', 'Desde', 'Hasta'], DB::table('complex_unit_memberships as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->join('residential_complexes as c', 'c.id', '=', 'u.complex_id')
            ->where('m.user_id', $id)->orderBy('m.started_at')
            ->get(['c.name', 't.code', 'u.unit_code', 'm.role', 'm.started_at', 'm.ended_at'])
            ->map(fn ($r) => [$r->name, $r->code, $r->unit_code, $r->role, $this->fecha($r->started_at), $this->fecha($r->ended_at)])->all());
    }

    /** @param  list<int>  $compradores */
    private function pedidos(array $compradores): ?array
    {
        return $this->seccion('Pedidos', ['Pedido', 'Fecha', 'Tienda', 'Estado', 'Entrega', 'Subtotal', 'Domicilio', 'Descuento', 'Total'], DB::table('sales as s')
            ->leftJoin('businesses as b', 'b.id', '=', 's.business_id')
            ->whereIn('s.buyer_id', $compradores)->orderBy('s.id')
            ->get(['s.id', 's.created_at', 'b.name', 's.status', 's.fulfillment_type', 's.subtotal', 's.delivery_fee', 's.discount', 's.total'])
            ->map(fn ($s) => [
                '#'.$s->id, $this->fecha($s->created_at), $s->name, self::ESTADOS_DEL_PEDIDO[$s->status] ?? $s->status,
                $s->fulfillment_type === 'delivery' ? 'Domicilio' : 'Recoge en la tienda',
                (float) $s->subtotal, (float) $s->delivery_fee, (float) $s->discount, (float) $s->total,
            ])->all(), [5, 6, 7, 8]);
    }

    /** @param  list<int>  $compradores */
    private function pagos(array $compradores): ?array
    {
        return $this->seccion('Pagos', ['Pedido', 'Fecha', 'Medio', 'Estado', 'Valor'], DB::table('payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->leftJoin('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
            ->whereIn('s.buyer_id', $compradores)->orderBy('p.id')
            ->get(['p.sale_id', 'p.created_at', 'm.name', 'p.status', 'p.amount'])
            ->map(fn ($p) => ['#'.$p->sale_id, $this->fecha($p->created_at), $p->name, self::ESTADOS_DEL_PAGO[$p->status] ?? $p->status, (float) $p->amount])
            ->all(), [4]);
    }

    /** @param  list<int>  $compradores */
    private function calificaciones(array $compradores): ?array
    {
        $tiendas = DB::table('business_reviews as r')->join('businesses as b', 'b.id', '=', 'r.business_id')
            ->whereIn('r.buyer_id', $compradores)
            ->get(['b.name', 'r.qualification', 'r.comment', 'r.created_at'])
            ->map(fn ($r) => ['Tienda · '.$r->name, $r->qualification, $r->comment, $this->fecha($r->created_at)]);
        $domis = DB::table('courier_reviews as r')->join('couriers as c', 'c.id', '=', 'r.courier_id')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('r.buyer_id', $compradores)
            ->get(['u.name', 'r.qualification', 'r.comment', 'r.created_at'])
            ->map(fn ($r) => ['Domiciliario · '.$r->name, $r->qualification, $r->comment, $this->fecha($r->created_at)]);

        return $this->seccion('Calificaciones que hiciste', ['A quién', 'Estrellas', 'Comentario', 'Fecha'], [...$tiendas->all(), ...$domis->all()]);
    }

    private function casos(int $id): ?array
    {
        return $this->seccion('Casos de soporte', ['Radicado', 'Tipo', 'Asunto', 'Estado', 'Fecha', 'Respuesta'], Pqrs::where('user_id', $id)->orderBy('created_at')->get()
            ->map(fn (Pqrs $c) => [$c->code, ucfirst((string) $c->type), $c->subject, self::ESTADOS_DEL_CASO[(int) $c->state] ?? null, $this->fecha($c->created_at), $c->resolution])
            ->all());
    }

    private function casosDelConjunto(int $id): ?array
    {
        return $this->seccion('Casos con la administración del conjunto', ['Radicado', 'Tipo', 'Asunto', 'Qué escribiste', 'Estado', 'Fecha'],
            DB::table('complex_cases')->where('user_id', $id)->orderBy('id')->get()
                ->map(fn ($c) => [$c->code, ucfirst($c->type), $c->subject, $c->description, ucfirst(str_replace('_', ' ', $c->status)), $this->fecha($c->created_at)])
                ->all());
    }

    private function mudanzas(int $id): ?array
    {
        return $this->seccion('Mudanzas que pediste', ['Cuándo', 'Entra o sale', 'Placa', 'Nota', 'Estado'],
            DB::table('complex_moves')->where('created_by', $id)->orderBy('starts_at')->get()
                ->map(fn ($m) => [$this->fecha($m->starts_at), ucfirst($m->direction), $m->plate, $m->note, ucfirst($m->status)])->all());
    }

    private function convivencia(int $id): ?array
    {
        $r = MiResidencia::de($id);

        return $this->seccion('Llamados de convivencia a tu apartamento', ['Código', 'Asunto', 'Qué dice', 'Estado', 'Fecha'],
            $r?->confirmada() ? array_map(fn ($l) => [$l['code'], $l['subject'], $l['description'], ucfirst($l['status']), $this->fecha($l['created_at'])],
                app(ConvivenciaDelConjunto::class)->delVecino($r)) : []);
    }

    private function cartera(int $id): ?array
    {
        $r = MiResidencia::de($id);

        return $this->seccion('Estado de cuenta de tu apartamento', ['Concepto', 'Periodo', 'Saldo'],
            $r?->confirmada() ? array_map(fn ($b) => [$b['concept'], $b['period'], $b['amount']], app(CarteraDelConjunto::class)->delVecino($r, $id)['items']) : []);
    }

    // Lo ve quien vive en ese apartamento hoy, igual que en la app.
    private function censo(int $id): ?array
    {
        $r = MiResidencia::de($id);
        $c = $r?->confirmada() ? app(CensoDelConjunto::class)->delVecino($r) : null;

        return $c === null ? null : $this->seccion('Datos de tu apartamento', ['Qué', 'Tipo', 'Detalle'], [
            ['Vives como', ucfirst($c['tenure']), null],
            ...array_map(fn ($v) => ['Vehículo', ucfirst($v['type']), trim($v['plate'].' '.$v['description'])], $c['vehicles']),
            ...array_map(fn ($m) => ['Mascota', ucfirst($m['type']), trim($m['name'].' '.$m['breed'])], $c['pets']),
        ]);
    }

    private function fiado(int $id): ?array
    {
        return $this->seccion('Fiado', ['Tienda', 'Cupo', 'Debes', 'Disponible'], DB::table('v_store_credit_balances as f')
            ->join('businesses as b', 'b.id', '=', 'f.business_id')
            ->where('f.user_id', $id)
            ->get(['b.name', 'f.credit_limit', 'f.balance', 'f.available'])
            ->map(fn ($f) => [$f->name, (float) $f->credit_limit, (float) $f->balance, (float) $f->available])->all(), range(1, 3));
    }

    private function domiciliosGratis(int $id): ?array
    {
        return $this->seccion('Domicilios gratis', ['Motivo', 'Estado', 'Vence', 'Usado el', 'En el pedido'], DB::table('delivery_credits')
            ->where('user_id', $id)->orderBy('id')
            ->get(['reason', 'status', 'expires_at', 'used_at', 'used_sale_id'])
            ->map(fn ($d) => [
                ucfirst((string) $d->reason), $d->used_at ? 'Usado' : ((int) $d->status === 1 ? 'Disponible' : 'Inactivo'),
                $this->fecha($d->expires_at), $this->fecha($d->used_at), $d->used_sale_id ? '#'.$d->used_sale_id : null,
            ])->all());
    }

    private function favoritas(int $id): ?array
    {
        return $this->seccion('Tiendas favoritas', ['Tienda', 'Desde'], DB::table('business_user_favorites as f')
            ->join('businesses as b', 'b.id', '=', 'f.business_id')
            ->where('f.user_id', $id)
            ->get(['b.name', 'f.created_at'])
            ->map(fn ($f) => [$f->name, $this->fecha($f->created_at)])->all());
    }

    private function dispositivos(int $id): ?array
    {
        return $this->seccion('Celulares con la app', ['Plataforma', 'Equipo', 'Versión de la app', 'Última vez'], DB::table('device_tokens')
            ->where('user_id', $id)->orderBy('id')
            ->get(['platform', 'device_name', 'app_version', 'last_seen_at'])
            ->map(fn ($d) => [$d->platform, $d->device_name, $d->app_version, $this->fecha($d->last_seen_at)])->all());
    }

    private function comoDomiciliario(int $id): ?array
    {
        $c = DB::table('couriers')->where('user_id', $id)->first(['document', 'contract_signed_at', 'contract_city', 'status']);

        return $c ? $this->seccion('Como domiciliario', ['Dato', 'Valor'], [
            ['Documento', $c->document],
            ['Contrato firmado el', $this->fecha($c->contract_signed_at)],
            ['Ciudad del contrato', $c->contract_city],
            ['Estado', (int) $c->status === 1 ? 'Activo' : 'Inactivo'],
        ]) : null;
    }

    private function comoDueno(int $id): ?array
    {
        $o = DB::table('owners')->where('user_id', $id)->first(['document_number', 'birth_date', 'contact_secondary']);
        $tiendas = DB::table('business_memberships as m')->join('businesses as b', 'b.id', '=', 'm.business_id')
            ->leftJoin('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.user_id', $id)
            ->get(['b.name', 'r.name as papel', 'm.is_active'])
            ->map(fn ($t) => ['Tienda · '.$t->name, trim(($t->papel ?? '').($t->is_active ? '' : ' (ya no)'))]);

        $filas = $o ? [['Documento', $o->document_number], ['Fecha de nacimiento', $this->fecha($o->birth_date, false)], ['Otro contacto', $o->contact_secondary]] : [];

        return $this->seccion('Como dueño o administrador de tienda', ['Dato', 'Valor'], [...$filas, ...$tiendas->all()]);
    }

    private function mensajes(int $id): ?array
    {
        return $this->seccion('Mensajes que escribiste en los chats', ['Fecha', 'Mensaje'], DB::table('messages')
            ->where('user_id', $id)->orderBy('id')->limit(5000)
            ->get(['created_at', 'content'])
            ->map(fn ($m) => [$this->fecha($m->created_at), $m->content])->all());
    }

    /**
     * @param  list<list<mixed>>  $filas
     * @param  list<int>  $pesos
     */
    private function seccion(string $titulo, array $cabecera, array $filas, array $pesos = [], bool $siempre = false): ?array
    {
        if ($filas === [] && ! $siempre) {
            return null;
        }

        return ['titulo' => $titulo, 'cabecera' => $cabecera, 'filas' => array_values($filas), 'pesos' => $pesos];
    }

    private function fecha(mixed $valor, bool $conHora = true): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $f = Carbon::parse((string) $valor)->setTimezone('America/Bogota');

        return $conHora ? $f->format('d/m/Y h:i a') : $f->format('d/m/Y');
    }
}
