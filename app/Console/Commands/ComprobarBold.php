<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Services\BoldDatafono;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Dice si Bold está listo para cobrar, ANTES de que alguien pague de verdad.
 *
 * POR QUÉ EXISTE. Con pago en línea el pedido se guarda antes de cobrar y queda
 * ESCONDIDO hasta que llega el aviso de Bold. Si ese aviso se rechaza —y sin
 * `BOLD_SECRET_KEY` se rechaza TODO, a propósito, porque una firma HMAC sin
 * clave la falsifica cualquiera— el cliente paga y no tiene pedido, y la tienda
 * ni se entera de que hay algo que preparar.
 *
 * Eso no se descubre revisando código: se descubre cuando alguien reclama un
 * cobro. Con esto se comprueba en diez segundos:
 *
 *     php artisan bold:comprobar
 *
 * Y con `--simular` va más lejos: crea un pedido de prueba, le manda un aviso
 * FIRMADO como lo firmaría Bold, y comprueba que el pedido pasa a pagado.
 * Después lo borra. Es el ensayo completo sin mover un peso.
 */
class ComprobarBold extends Command
{
    protected $signature = 'bold:comprobar
                            {--simular : Ensayar el aviso completo con un pedido de prueba}';

    protected $description = 'Comprueba que Bold está configurado para cobrar y confirmar pedidos';

    public function handle(): int
    {
        $this->newLine();
        $this->line('  <options=bold>CONFIGURACIÓN DE BOLD</>');
        $this->newLine();

        $apiKey = (string) config('services.bold.identity_key');
        $secreto = (string) config('services.bold.secret_key');
        $baseUrl = (string) config('services.bold.base_url');
        $entorno = (string) config('services.bold.entorno');

        $this->fila('BOLD_BASE_URL', $baseUrl !== '', $baseUrl ?: '(vacío)');
        $this->fila(
            'BOLD_IDENTITY_KEY',
            $apiKey !== '',
            $apiKey !== '' ? 'puesta ('.strlen($apiKey).' caracteres)' : 'VACÍA',
        );
        $this->fila(
            'BOLD_SECRET_KEY',
            $secreto !== '',
            $secreto !== '' ? 'puesta ('.strlen($secreto).' caracteres)' : 'VACÍA',
        );

        /*
         * EL ENTORNO NO SE PUEDE ADIVINAR, Y ES LO QUE SEPARA ENSAYAR DE
         * COBRARLE A ALGUIEN DE VERDAD.
         *
         * Las llaves de prueba y las de producción tienen exactamente la
         * misma pinta —43 y 22 caracteres— y las dos autentican contra el
         * mismo host. No hay forma de mirarlas y saberlo, así que esto no lo
         * deduce: lo lee de BOLD_ENTORNO y lo pone delante. Un ensayo hecho
         * sin querer con las llaves de producción le cobra a una tarjeta.
         */
        $esProduccion = $entorno === 'produccion';

        $this->fila(
            'BOLD_ENTORNO',
            in_array($entorno, ['prueba', 'produccion'], true),
            $esProduccion ? 'PRODUCCIÓN · estas llaves mueven plata real' : $entorno,
        );

        $this->newLine();

        if ($esProduccion && app()->environment('local')) {
            $this->warn('  Llaves de PRODUCCIÓN en un entorno local.');
            $this->line('  Cualquier cobro de prueba de aquí le cobra a una tarjeta de verdad.');
            $this->newLine();
        }

        if ($secreto === '') {
            $this->error('  Sin BOLD_SECRET_KEY, TODO aviso de Bold se rechaza.');
            $this->line('  El cliente paga, Bold cobra, y el pedido nunca se marca como pagado.');
            $this->newLine();
            $this->line('  El valor está en el panel de Bold, en la configuración del webhook.');
            $this->line('  Se pone en el entorno del servidor y se reinicia el contenedor.');
            $this->newLine();

            return self::FAILURE;
        }

        if ($apiKey === '') {
            $this->error('  Sin BOLD_IDENTITY_KEY no se puede abrir un cobro: no habría qué confirmar.');
            $this->newLine();

            return self::FAILURE;
        }

        $this->info('  La configuración está completa.');
        $this->newLine();
        $this->datafono();

        if (! $this->option('simular')) {
            $this->line('  Para el ensayo completo:  <options=bold>php artisan bold:comprobar --simular</>');
            $this->newLine();

            return self::SUCCESS;
        }

        return $this->simular($secreto);
    }

    // El ensayo, en una transacción que siempre se deshace: se corre en producción y no deja rastro.
    private function simular(string $secreto): int
    {
        $this->line('  <options=bold>ENSAYO DEL AVISO</>');
        $this->newLine();

        $ok = false;

        DB::beginTransaction();

        try {
            $saldo = DB::table('v_sale_payment_totals as t')->join('sales as s', 's.id', '=', 't.sale_id')
                ->whereIn('s.status', ['draft', 'pending', 'confirmed'])->where('s.channel', '!=', 'pos')
                ->where('t.outstanding', '>', 0)->orderByDesc('s.id')->first(['s.id', 't.outstanding']);

            if ($saldo === null) {
                $this->error('  No hay ningún pedido abierto en la base con el que ensayar.');
                DB::rollBack();

                return self::FAILURE;
            }

            $monto = min(1000.0, (float) $saldo->outstanding);
            $referencia = 'ensayo-'.uniqid();
            $intento = PaymentIntent::create([
                'sale_id' => $saldo->id, 'provider' => 'bold', 'provider_reference' => $referencia,
                'amount' => $monto, 'status' => 'active',
            ]);
            PaymentTransaction::create([
                'payment_intent_id' => $intento->id, 'sale_id' => $saldo->id, 'method' => 'QR', 'status' => 'pending', 'amount' => $monto,
            ]);
            $pago = Payment::create([
                'sale_id' => $saldo->id, 'business_id' => (int) DB::table('sales')->where('id', $saldo->id)->value('business_id'),
                'payment_method_id' => 5, 'payment_intent_id' => $intento->id, 'provider' => 'bold', 'amount' => $monto,
                'status' => 'pending', 'idempotency_key' => 'ensayo:'.$referencia,
            ]);

            // La consulta de estado se simula: el ensayo prueba la firma y el cierre, no le cobra a nadie.
            Http::fake(['*/v1/payment/'.$referencia => Http::response(['payload' => [
                'status' => 'APPROVED', 'transaction_id' => 'ensayo-tx-'.uniqid(), 'amount' => ['total_amount' => $monto],
            ]])]);

            $cuerpo = (string) json_encode([
                'id' => 'ensayo-'.uniqid(),
                'type' => 'SALE_APPROVED',
                'subject' => 'ensayo-tx',
                'data' => ['metadata' => ['reference' => $referencia]],
            ]);

            // Se firma igual que Bold: base64 del cuerpo, HMAC-SHA256.
            $respuesta = app()->handle(Request::create('/v1/webhooks/bold', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), $secreto),
            ], $cuerpo));

            $estado = $respuesta->getStatusCode();
            $marcado = $pago->fresh()?->status === 'succeeded';

            $this->fila('El webhook acepta la firma', $estado === 200, "HTTP {$estado}");
            $this->fila('El pago queda cobrado', $marcado, $marcado ? 'sí' : 'NO');

            $ok = $estado === 200 && $marcado;
        } catch (\Throwable $e) {
            $this->error('  El ensayo reventó: '.$e->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->newLine();

        if ($ok) {
            $this->info('  Bold está listo. Un cobro aprobado marcará el pedido.');
            $this->newLine();

            return self::SUCCESS;
        }

        $this->error('  El aviso no marcó el pedido. Revisa el secreto y el registro.');
        $this->newLine();

        return self::FAILURE;
    }

    // El datáfono es opcional: sin su llave se cobra igual, solo que no con el datáfono enlazado.
    private function datafono(): void
    {
        $this->line('  <options=bold>DATÁFONO (API INTEGRATIONS)</>');
        $this->newLine();
        $bold = app(BoldDatafono::class);
        $llave = (string) config('services.bold.datafono_key');
        $correo = (string) config('services.bold.datafono_email');

        $entorno = (string) config('services.bold.datafono_entorno');
        $this->fila('Entorno del datáfono', true, $entorno === 'prueba' ? 'prueba (sandbox: no cobra plata)' : 'producción');
        $this->fila('BOLD_DATAFONO_KEY', $llave !== '', $llave !== '' ? 'puesta ('.strlen($llave).' caracteres)' : 'VACÍA');
        $this->fila('BOLD_DATAFONO_EMAIL', $correo !== '', $correo !== '' ? $correo : 'VACÍO');

        if ($bold->configurado()) {
            try {
                $this->fila('Datáfonos conectados', true, (string) count($bold->terminales()));
            } catch (\Throwable $e) {
                $this->fila('Datáfonos conectados', false, 'Bold no contestó: '.mb_substr($e->getMessage(), 0, 80));
            }
        }

        $this->newLine();
    }

    private function fila(string $que, bool $bien, string $detalle): void
    {
        $marca = $bien ? '<fg=green>OK   </>' : '<fg=red>FALTA</>';

        $this->line("  {$marca} ".str_pad($que, 30)." {$detalle}");
    }
}
