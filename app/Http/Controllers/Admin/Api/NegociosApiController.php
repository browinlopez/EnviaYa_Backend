<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NegocioRequest;
use App\Http\Requests\Admin\OpcionesDeNegociosRequest;
use App\Models\Business;
use App\Models\Business\BusinessCategoryField;
use App\Models\Business\BusinessFieldValue;
use App\Models\Order\OrdersSales;
use App\Queries\FinanzasDelNegocio;
use App\Queries\NegociosDelPanel;
use App\Services\Comercial\Captacion;
use App\Services\MediaService;
use App\Services\Negocios\DuenosDelNegocio;
use App\Support\ImagenPrincipalEnLaFila;
use App\Support\PaginaOpcional;
use App\Support\RangoDeFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NegociosApiController extends Controller
{
    use ImagenPrincipalEnLaFila;

    /**
     * El listado del panel.
     *
     * LA CONSULTA VIVE EN `App\Queries\NegociosDelPanel`, que es lo que §12
     * pide --«consultas complejas en `Queries/`»-- y lo que §21 concreta para
     * un listado con varias relaciones y agregados. Aqui quedan las tres
     * decisiones que SI son del controlador: que estado cuenta como venta,
     * pasar las filas por el presentador de imagenes, y responder.
     *
     * `OrdersSales::ENTREGADO` se pasa en vez de leerse dentro de la Query
     * para no crear una copia mas del numero. Cuando esto se escribio, el
     * mismo 4 vivia como constante PRIVADA en seis clases y el comentario
     * decia que unificarlas era otro trabajo: ese trabajo ya se hizo --los
     * cinco estados son publicos en el modelo-- y por eso aqui se pasa la
     * constante y no un literal.
     */
    public function businesses(Request $request, MediaService $medios)
    {
        // Por fecha de alta, y sin tope sin página: la pantalla de Negocios aún no pagina.
        [$filas, $meta] = PaginaOpcional::filas(
            $request,
            (new NegociosDelPanel(OrdersSales::ENTREGADO))->consultaDelListado(RangoDeFechas::delPanel($request)),
            tope: null,
        );

        return response()->json(PaginaOpcional::lista(
            $this->conImagenPrincipal($filas, 'negocios', 'busines_id', 'logo', $medios), $meta,
        ));
    }

    /** Tiendas para un selector, sin las cifras del listado completo. */
    public function opciones(OpcionesDeNegociosRequest $request, MediaService $medios)
    {
        // Las ya elegidas vuelven todas, hasta el tope; la búsqueda respeta el límite pedido.
        $limite = $request->ids() ? OpcionesDeNegociosRequest::TOPE : $request->limite();
        $filas = (new NegociosDelPanel(OrdersSales::ENTREGADO))->opciones($request->buscar(), $request->ids(), $limite);

        return response()->json(
            $this->conImagenPrincipal($filas, 'negocios', 'busines_id', 'logo', $medios)
        );
    }

    public function showBusiness($id)
    {
        $negocio = (new NegociosDelPanel(OrdersSales::ENTREGADO))->ficha($id);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        // El logo como en el listado: la foto principal manda sobre la columna.
        $negocio = $this->conImagenPrincipal(collect([$negocio]), 'negocios', 'busines_id', 'logo', app(MediaService::class))->first();

        // La ficha publica el tipo como `type` (nombre de antes); business_category_id queda de respaldo.
        $negocio->extra_fields = $this->camposDelTipo(
            $negocio->type ?? $negocio->business_category_id ?? null,
            (int) $id,
        );

        return response()->json($negocio);
    }

    // Solo lectura: es la operación del tendero; el admin la supervisa para decidir, no la edita.
    public function finanzas(Request $request, $id)
    {
        abort_if(! Business::query()->whereKey($id)->exists(), 404, 'El negocio no existe.');

        $dias = max(1, min(365, (int) $request->query('days', 30)));
        $hasta = now();
        $desde = now()->subDays($dias);

        return response()->json([
            'caja' => FinanzasDelNegocio::caja((int) $id),
            'fiado' => FinanzasDelNegocio::fiado((int) $id),
            'gastos' => FinanzasDelNegocio::gastos((int) $id),
            'margen' => FinanzasDelNegocio::margen((int) $id, $desde, $hasta),
            'periodo' => [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'dias' => $dias,
            ],
        ]);
    }

    // La lista completa del fiado: la ficha muestra solo los diez que más deben.
    public function fiado($id)
    {
        abort_if(! Business::query()->whereKey($id)->exists(), 404, 'El negocio no existe.');

        return response()->json(FinanzasDelNegocio::deudores((int) $id));
    }

    /** El catalogo para los selectores encadenados del formulario. */
    public function locations()
    {
        return response()->json(
            (new NegociosDelPanel(OrdersSales::ENTREGADO))->departamentosConMunicipios()
        );
    }

    // Va en modulo:negocios: quien edita negocios llena el dueño aunque no gestione propietarios.
    public function ownerOptions()
    {
        return response()->json(
            DB::table('owners as o')
                ->join('users as u', 'u.id', '=', 'o.user_id')
                ->orderBy('u.name')
                ->get([DB::raw('o.id as owner_id'), 'u.name'])
        );
    }

    // Los conjuntos activos para escoger en cuál queda la tienda, sin pedir el módulo de conjuntos.
    public function complexOptions()
    {
        return response()->json(
            DB::table('residential_complexes')->where('status', 1)->orderBy('name')->get(['id', 'name'])
        );
    }

    /** Campos editables de un negocio, compartidos por crear y actualizar. */
    public function storeBusiness(NegocioRequest $request, DuenosDelNegocio $duenos, Captacion $captacion)
    {
        $datos = $request->validated();

        $prospecto = isset($datos['prospect_id']) ? $captacion->tiendaPorCrear((int) $datos['prospect_id']) : null;
        unset($datos['prospect_id']);
        // Si el editor no dijo nada del conjunto, la tienda queda en el que anotó Comercial.
        if ($prospecto !== null && ! array_key_exists('complex_id', $datos)) {
            $datos['complex_id'] = $prospecto->complex_id;
        }

        // El dueño no vive en `businesses`: se sincroniza aparte, así que se saca antes de `fill`.
        unset($datos['owner_id']);

        $datos['state'] = $datos['state'] ?? 1;
        $datos['qualification'] = 0;

        // Por el modelo y no por DB::table: así nace con su organización (ADR-003).
        $negocio = DB::transaction(function () use ($datos, $request, $prospecto, $captacion) {
            $negocio = Business::create($datos);
            if ($prospecto !== null) {
                $captacion->convertirEnTienda($prospecto, $negocio, $request->user());
            }
            // Lo llenado en «Campos del tipo» al crear se perdía: solo lo guardaba la edición.
            $this->guardarCamposExtra($negocio, $request->input('extra_fields'));

            return $negocio;
        });

        $this->sincronizarDueno($duenos, $negocio, $request);

        return response()->json([
            'message' => 'Negocio creado.',
            'busines_id' => (int) $negocio->getKey(),
        ], 201);
    }

    public function updateBusiness(Request $request, $id, DuenosDelNegocio $duenos)
    {
        $negocio = Business::find($id);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        /*
         * EN LINEA Y NO EN UN FormRequest: el `abort_if` de arriba contesta
         * 404 cuando el negocio no existe, y eso va ANTES que un error de
         * validacion. Las reglas no se repiten: se piden a `NegocioRequest`.
         */
        $datos = $request->validate(NegocioRequest::reglas(creando: false));

        // El dueño no es columna de `businesses`: se sincroniza aparte.
        unset($datos['owner_id']);

        // Encenderlo sin aprobar saltaría la revisión; la base también lo impide (CHECK).
        abort_if(
            ! empty($datos['state']) && $negocio->approval_status !== Business::APROBADO,
            422,
            'Este negocio no está aprobado: apruébalo antes de activarlo.',
        );

        if ($datos) {
            $negocio->fill($datos)->save();
        }

        $this->sincronizarDueno($duenos, $negocio, $request);

        // Van fuera de NegocioRequest porque dependen del tipo y se guardan en su propia tabla.
        $this->guardarCamposExtra($negocio, $request->input('extra_fields'));

        return $this->showBusiness($id);
    }

    // Por DuenosDelNegocio, no owners()->sync(): el dueño también necesita membresía y rol 2.
    private function sincronizarDueno(DuenosDelNegocio $duenos, Business $negocio, Request $request): void
    {
        if (! $request->has('owner_id')) {
            return;
        }

        $ownerId = $request->input('owner_id');
        $ownerId = ($ownerId === '' || $ownerId === null) ? null : (int) $ownerId;

        // Pivote, membresía y rol dependen entre sí: en transacción para no dejar un vínculo a medias.
        DB::transaction(
            fn () => $duenos->sincronizar($negocio->getKey(), $ownerId === null ? [] : [$ownerId])
        );
    }

    // Definición y valor juntos para que la ficha pinte cada campo ya lleno en una sola llamada.
    private function camposDelTipo($tipoId, int $negocioId): array
    {
        if (! $tipoId) {
            return [];
        }

        $valores = BusinessFieldValue::where('business_id', $negocioId)
            ->pluck('value', 'field_id');

        return BusinessCategoryField::where('business_category_id', $tipoId)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'name', 'data_type', 'options', 'required'])
            ->map(fn ($f) => [
                'id' => $f->id,
                'name' => $f->name,
                'data_type' => $f->data_type,
                'options' => $f->options,
                'required' => $f->required,
                'value' => $valores[$f->id] ?? null,
            ])
            ->all();
    }

    // Solo campos del tipo de este negocio, para que un field_id ajeno no se cuele en la ficha.
    private function guardarCamposExtra(Business $negocio, $valores): void
    {
        if (! is_array($valores)) {
            return;
        }

        $permitidos = BusinessCategoryField::where('business_category_id', $negocio->business_category_id)
            ->pluck('id')
            ->all();

        foreach ($valores as $fieldId => $valor) {
            $fid = (int) $fieldId;
            if (! in_array($fid, $permitidos, true)) {
                continue;
            }

            $limpio = is_string($valor) ? trim($valor) : $valor;

            if ($limpio === '' || $limpio === null) {
                BusinessFieldValue::where('business_id', $negocio->id)
                    ->where('field_id', $fid)
                    ->delete();

                continue;
            }

            BusinessFieldValue::updateOrCreate(
                ['business_id' => $negocio->id, 'field_id' => $fid],
                ['value' => is_bool($limpio) ? ($limpio ? '1' : '0') : (string) $limpio],
            );
        }
    }

    /* ==================================================================
       PRODUCTOS
       ================================================================== */
}
