<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\CashDeposit;
use App\Models\Operacion\CashMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * El libro de efectivo de los domiciliarios.
 *
 * Un solo sitio donde se apunta y se consulta, para que nadie sume el saldo
 * por su cuenta con un `where` distinto y le dé otro número.
 */
class CustodiaDeEfectivo
{
    // El recaudo lo apunta `CobroContraEntrega` al entregar: la V3 lo exige atado al pago (ADR-007 §3).

    /** Lo que un domiciliario tiene encima ahora mismo. */
    public function saldo(int $domiciliaryId): float
    {
        return $this->saldosDe([$domiciliaryId])[$domiciliaryId] ?? 0.0;
    }

    /**
     * Lo mismo, para varios a la vez y en UNA consulta.
     *
     * POR QUE EXISTE: `GET /v1/negocio/efectivo` llamaba a `saldo()` dentro de
     * un recorrido de la flota, y a `pendienteConLaTienda()` —que llama a
     * `saldo()` otra vez al final— tambien. Medido contra la base de
     * desarrollo: **cuatro consultas por domiciliario**, 50 en total para una
     * tienda con diez. Una con cuarenta haria ciento ochenta.
     *
     * Y `saldo()` pasa a delegar aqui en vez de tener su propia consulta: con
     * dos implementaciones del mismo numero, basta que alguien cambie un
     * `where` en una para que la pantalla del tendero y la del domiciliario
     * dejen de coincidir. Que es exactamente lo que el comentario de esta
     * clase dice que no debe pasar.
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public function saldosDe(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        // El saldo sale de la vista de la V3, que suma los movimientos con su signo.
        return DB::table('v_courier_cash_balances')->whereIn('courier_id', $ids)
            ->pluck('balance', 'courier_id')
            ->mapWithKeys(fn ($t, $id) => [(int) $id => round((float) $t, 2)])
            ->all();
    }

    /**
     * El domiciliario declara que consignó. NO toca el saldo todavía.
     *
     * Queda pendiente hasta que alguien lo confirme contra el extracto. Si
     * bajara el saldo al declararlo, saldar la deuda sería cuestión de
     * escribir un número de referencia cualquiera.
     */
    public function declararDeposito(int $domiciliaryId, array $datos): CashDeposit
    {
        return CashDeposit::create([
            'domiciliary_id' => $domiciliaryId,
            'channel' => $datos['channel'] ?? CashDeposit::CONSIGNACION,
            'busines_id' => $datos['busines_id'] ?? null,
            'amount' => $datos['amount'],
            'reference' => $datos['reference'] ?? null,
            'deposited_at' => $datos['deposited_at'] ?? now(),
            'receipt_path' => $datos['receipt_path'] ?? null,
            'status' => CashDeposit::PENDIENTE,
            'notes' => $datos['notes'] ?? null,
            /* Sólo la pone `recibirEnMostrador`; las consignaciones del
               domiciliario llevan su propia referencia bancaria. */
            'idempotency_key' => $datos['idempotency_key'] ?? null,
        ]);
    }

    /**
     * Alguien del equipo confirma el depósito: ahí sí baja el saldo.
     *
     * En transacción y con el movimiento atado al depósito, para que no pueda
     * quedar un depósito confirmado sin su apunte —o al revés, un apunte sin
     * respaldo—.
     */
    /**
     * @param  string|null  $nota  Lo que anotó quien confirmó, tal cual.
     *                             Se guardaba solo al rechazar: al confirmar el
     *                             controlador la validaba y la tiraba, así que
     *                             «verificado contra el extracto del 5» se perdía
     *                             y quedaba una confirmación sin sustento.
     */
    public function confirmarDeposito(CashDeposit $deposito, int $usuarioId, ?string $nota = null): CashDeposit
    {
        if ($deposito->status === CashDeposit::CONFIRMADA) {
            throw new RuntimeException('Este depósito ya estaba confirmado.');
        }

        if ($deposito->status === CashDeposit::RECHAZADA) {
            throw new RuntimeException('Este depósito fue rechazado; no se puede confirmar.');
        }

        return DB::transaction(function () use ($deposito, $usuarioId, $nota) {
            // Bloqueo por domiciliario: dos confirmaciones a la vez no pasan el tope viendo el mismo saldo.
            $nombre = (string) DB::table('couriers as c')->join('users as u', 'u.id', '=', 'c.user_id')
                ->where('c.id', $deposito->courier_id)->lockForUpdate()->value('u.name');
            $estado = CashDeposit::whereKey($deposito->getKey())->lockForUpdate()->value('status');
            if ($estado !== CashDeposit::PENDIENTE) {
                throw new RuntimeException('Este depósito ya no está pendiente.');
            }
            self::exigirQueLoDebe($nombre, $this->saldo((int) $deposito->courier_id), (float) $deposito->amount);

            // La V3 solo acepta el apunte de un depósito ya confirmado: primero el depósito, luego el libro.
            $deposito->status = CashDeposit::CONFIRMADA;
            $deposito->confirmed_by = $usuarioId;
            $deposito->confirmed_at = now();
            $deposito->notes = $nota ?: $deposito->notes;
            $deposito->save();

            CashMovement::create([
                'domiciliary_id' => $deposito->courier_id,
                'type' => CashMovement::CONSIGNACION,
                // Negativo: baja lo que debe.
                'amount' => -1 * (float) $deposito->amount,
                'deposit_id' => $deposito->id,
                'created_by' => $usuarioId,
            ]);

            return $deposito;
        });
    }

    // Un pago más grande que la deuda dejaba a VeciPa'Ya debiéndole al domiciliario (31-12).
    public static function exigirQueLoDebe(string $nombre, float $saldo, float $monto): void
    {
        $quien = trim($nombre) !== '' ? trim($nombre) : 'Este domiciliario';

        if ($saldo <= 0) {
            throw new RuntimeException("{$quien} no debe nada ahora. No puedes registrar un pago.");
        }

        if ($monto > $saldo + 0.004) {
            throw new RuntimeException("{$quien} solo debe $".number_format($saldo, 0, ',', '.').'. No puedes registrar más de eso.');
        }
    }

    /**
     * Lo que un domiciliario cobró en pedidos de ESTA tienda y todavía no ha
     * salido de su bolsa.
     *
     * Es el tope de lo que la tienda puede recibir. La bolsa es una sola para
     * todas las tiendas en que reparte: sin este tope, una tienda podría
     * «recibir» la plata que él cobró para la de al lado.
     *
     * SE RECORRE EN ORDEN. Cada cobro suma a la tienda del pedido; cada
     * entrega en un mostrador resta de esa tienda; y cada consignación a la
     * PLATAFORMA se reparte entre lo que en ESE MOMENTO estaba pendiente con
     * cada tienda —la consignación no dice de quién era cada peso—. Sumar y
     * restar totales no sirve: si consignó todo y después cobró para la
     * vecina, el reparto de totales le asignaba a esta tienda parte del cobro
     * nuevo. Y nunca más de lo que lleva encima.
     */
    public function pendienteConLaTienda(int $negocioId, int $domiciliaryId): float
    {
        return $this->pendientesConLaTienda($negocioId, [$domiciliaryId])[$domiciliaryId] ?? 0.0;
    }

    /**
     * Lo mismo, para toda una flota y en TRES consultas en vez de cuatro por
     * cabeza.
     *
     * POR QUÉ EXISTE. `GET /v1/negocio/efectivo` recorría la flota llamando a
     * `saldo()` y a `pendienteConLaTienda()` por cada domiciliario, y este
     * último hace dos consultas más y vuelve a llamar a `saldo()` al final.
     * Medido contra la base de desarrollo: **50 consultas para una tienda con
     * diez domiciliarios**, y 42 de ellas eran tres líneas repetidas. Cuatro
     * por cabeza, así que una tienda con cuarenta haría ciento ochenta.
     *
     * EL REPARTO NO CAMBIA NI UNA LÍNEA. Lo único que se mueve es de dónde
     * salen los datos: antes dos consultas por domiciliario, ahora dos para
     * todos y un `groupBy` en memoria. El recorrido cronológico vive en
     * `repartirEntreTiendas()` y lo usan los dos caminos, así que no hay dos
     * copias del algoritmo que puedan separarse — que es justo lo que acaba
     * con dos pantallas dando números distintos.
     *
     * @param  list<int>  $ids
     * @return array<int, float>
     */
    public function pendientesConLaTienda(int $negocioId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $cobros = CashMovement::whereIn('cash_movements.courier_id', $ids)
            ->where('cash_movements.type', CashMovement::RECAUDO)
            ->leftJoin('sales as o', 'o.id', '=', 'cash_movements.sale_id')
            ->get([
                'cash_movements.id', 'cash_movements.amount', 'cash_movements.created_at',
                'cash_movements.courier_id', 'o.business_id',
            ])
            ->groupBy(fn ($m) => (int) $m->courier_id);

        $depositos = CashDeposit::whereIn('courier_id', $ids)
            ->where('status', CashDeposit::CONFIRMADA)
            ->get([
                'id', 'amount', 'channel', 'business_id', 'confirmed_at', 'created_at',
                'courier_id',
            ])
            ->groupBy(fn ($d) => (int) $d->courier_id);

        // El tope: nunca más de lo que lleva encima. Una consulta para todos.
        $saldos = $this->saldosDe($ids);

        $salida = [];

        foreach ($ids as $id) {
            $id = (int) $id;
            $eventos = collect();

            foreach ($cobros->get($id, collect()) as $m) {
                $eventos->push([
                    'cuando' => (string) $m->created_at, 'orden' => 0, 'id' => $m->id,
                    'tipo' => 'cobro', 'tienda' => (int) $m->business_id,
                    'monto' => (float) $m->amount,
                ]);
            }

            foreach ($depositos->get($id, collect()) as $d) {
                $eventos->push([
                    'cuando' => (string) ($d->confirmed_at ?? $d->created_at),
                    'orden' => 1, 'id' => $d->id,
                    'tipo' => $d->channel === CashDeposit::MOSTRADOR ? 'mostrador' : 'plataforma',
                    'tienda' => (int) $d->busines_id, 'monto' => (float) $d->amount,
                ]);
            }

            $porTienda = $this->repartirEntreTiendas($eventos);
            $pendiente = $porTienda[$negocioId] ?? 0.0;

            $salida[$id] = max(0.0, round(min($pendiente, $saldos[$id] ?? 0.0), 2));
        }

        return $salida;
    }

    /**
     * El recorrido cronológico, tal cual estaba.
     *
     * Vive aparte para que haya UNA sola copia: la versión por lotes y la de
     * uno solo acaban aquí. Por qué el orden importa está explicado arriba, en
     * `pendienteConLaTienda`.
     *
     * @param  Collection<int, array<string, mixed>>  $eventos
     * @return array<int, float>
     */
    private function repartirEntreTiendas($eventos): array
    {
        $porTienda = [];

        foreach ($eventos->sortBy(fn ($e) => [$e['cuando'], $e['orden'], $e['id']]) as $e) {
            if ($e['tipo'] === 'cobro') {
                $porTienda[$e['tienda']] = ($porTienda[$e['tienda']] ?? 0) + $e['monto'];
            } elseif ($e['tipo'] === 'mostrador') {
                $porTienda[$e['tienda']] = max(0, ($porTienda[$e['tienda']] ?? 0) - $e['monto']);
            } else {
                $total = array_sum($porTienda);
                if ($total <= 0) {
                    continue;
                }
                $parte = min(1, $e['monto'] / $total);
                foreach ($porTienda as $t => $v) {
                    $porTienda[$t] = $v * (1 - $parte);
                }
            }
        }

        return $porTienda;
    }

    /**
     * EL DOMICILIARIO LE ENTREGA EL EFECTIVO A LA TIENDA, en el mostrador.
     *
     * Es una consignación más, pero hecha a la tienda: se declara y se
     * confirma en el mismo acto, porque quien la registra es quien recibió la
     * plata y la tiene en la mano. Va por `declararDeposito` y
     * `confirmarDeposito` para que el apunte que baja el saldo sea el mismo
     * de siempre.
     *
     * No puede pasar de lo que cobró en pedidos de esta tienda ni de lo que
     * tiene encima.
     */
    public function recibirEnMostrador(
        int $negocioId,
        int $domiciliaryId,
        float $monto,
        int $usuarioId,
        ?string $nota = null,
        ?string $clave = null,
    ): CashDeposit {
        if ($monto <= 0) {
            throw new RuntimeException('El monto tiene que ser mayor que cero.');
        }

        /*
         * EL MISMO BILLETE NO SE CUENTA DOS VECES.
         *
         * Esto no era idempotente, y con una red de barrio eso es un agujero
         * de plata: la petición sale, el servidor la ejecuta --baja el saldo,
         * crea el depósito-- y la respuesta no llega. La app dice «No se pudo
         * guardar, inténtalo de nuevo», que es lo único honesto que puede
         * decir cuando no sabe, y el tendero vuelve a tocar «Recibir».
         * Quedan dos entregas de $5.000 por un solo billete de $5.000, y la
         * diferencia se la lleva el domiciliario.
         *
         * Medido contra el servidor local: con el cliente abortando a los
         * 0,3 s el saldo bajó de 49.600 a 44.600 con la app creyendo que
         * había fallado; al reintentar quedó en 39.600.
         *
         * LA CLAVE LA PONE QUIEN PULSA. El servidor no puede distinguir «me
         * entregó otros $5.000» de «es el mismo de antes» --dos entregas
         * iguales seguidas pasan de verdad--. Quien sí lo sabe es la app, que
         * genera una clave al abrir el formulario y la repite en cada
         * reintento DE ESE intento.
         *
         * Se devuelve el depósito que ya existía, no un error: para quien
         * reintenta, que le digan «ya estaba» y que le digan «listo» son la
         * misma cosa, y un error le haría dudar de si se registró.
         */
        if ($clave !== null) {
            $yaEstaba = CashDeposit::where('idempotency_key', $clave)->first();

            if ($yaEstaba) {
                return $yaEstaba;
            }
        }

        return DB::transaction(function () use ($negocioId, $domiciliaryId, $monto, $usuarioId, $nota, $clave) {
            // Bloqueo por domiciliario: dos entregas a la vez no pueden pasar
            // juntas el tope, cada una viendo el saldo sin la otra.
            DB::table('couriers')->where('id', $domiciliaryId)->lockForUpdate()->first();

            $tope = min(
                $this->pendienteConLaTienda($negocioId, $domiciliaryId),
                max(0.0, $this->saldo($domiciliaryId)),
            );

            if ($tope <= 0) {
                throw new RuntimeException('Este domiciliario no tiene efectivo pendiente de tus pedidos.');
            }

            if ($monto > $tope + 0.004) {
                throw new RuntimeException(
                    'De tus pedidos solo tiene pendientes $'.number_format($tope, 0, ',', '.').'.'
                );
            }

            $deposito = $this->declararDeposito($domiciliaryId, [
                'amount' => round($monto, 2),
                'reference' => 'Entregado en el mostrador',
                'notes' => $nota,
                'idempotency_key' => $clave,
                'channel' => CashDeposit::MOSTRADOR,
                'busines_id' => $negocioId,
            ]);

            return $this->confirmarDeposito($deposito, $usuarioId, $nota);
        });
    }

    public function rechazarDeposito(CashDeposit $deposito, int $usuarioId, ?string $motivo = null): CashDeposit
    {
        if ($deposito->status === CashDeposit::CONFIRMADA) {
            throw new RuntimeException(
                'Este depósito ya está confirmado. Para revertirlo, registra un ajuste.'
            );
        }

        $deposito->status = CashDeposit::RECHAZADA;
        $deposito->confirmed_by = $usuarioId;
        $deposito->confirmed_at = now();
        $deposito->notes = $motivo ?: $deposito->notes;
        $deposito->save();

        return $deposito;
    }
}
