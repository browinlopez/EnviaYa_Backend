<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NegocioRequest;
use App\Models\Business;
use App\Models\Business\BusinessCategoryField;
use App\Models\Business\BusinessFieldValue;
use App\Models\Order\OrdersSales;
use App\Queries\FinanzasDelNegocio;
use App\Queries\NegociosDelPanel;
use App\Services\BusinessMediaService;
use App\Services\MediaService;
use App\Services\Negocios\DuenosDelNegocio;
use App\Support\ErrorParaElCliente;
use App\Support\ImagenPrincipalEnLaFila;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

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
    public function businesses(MediaService $medios)
    {
        $filas = (new NegociosDelPanel(OrdersSales::ENTREGADO))->listado();

        return response()->json(
            $this->conImagenPrincipal($filas, 'negocios', 'busines_id', 'logo', $medios)
        );
    }

    public function showBusiness($id)
    {
        $negocio = (new NegociosDelPanel(OrdersSales::ENTREGADO))->ficha($id);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        // Campos a medida del tipo de negocio, con el valor ya puesto en esta
        // tienda (null si todavía no lo llenó). La ficha publica el tipo como
        // `type` (nombre de antes); se deja business_category_id como respaldo.
        $negocio->extra_fields = $this->camposDelTipo(
            $negocio->type ?? $negocio->business_category_id ?? null,
            (int) $id,
        );

        return response()->json($negocio);
    }

    /**
     * La salud financiera del negocio, de SOLO LECTURA: caja, fiado, gastos y
     * margen de lo entregado. Es la operación del tendero; el admin la supervisa
     * para decidir, no la edita. El cálculo vive en la Query.
     */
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

    /** El catalogo para los selectores encadenados del formulario. */
    public function locations()
    {
        return response()->json(
            (new NegociosDelPanel(OrdersSales::ENTREGADO))->departamentosConMunicipios()
        );
    }

    /**
     * Los propietarios para el selector «Dueño» del formulario.
     *
     * Una sola instrucción, así que va en línea y no en una Query (AGENTS §5):
     * el nombre que se ve es el del usuario, no el de la ficha `owner`. Bajo
     * `modulo:negocios` y no `modulo:propietarios`: quien edita negocios tiene
     * que poder llenar este campo aunque no administre propietarios.
     */
    public function ownerOptions()
    {
        return response()->json(
            DB::table('owners as o')
                ->join('users as u', 'u.id', '=', 'o.user_id')
                ->orderBy('u.name')
                ->get([DB::raw('o.id as owner_id'), 'u.name'])
        );
    }

    /** Campos editables de un negocio, compartidos por crear y actualizar. */
    public function storeBusiness(NegocioRequest $request, DuenosDelNegocio $duenos)
    {
        $datos = $request->validated();

        // El dueño no vive en `businesses`: se sincroniza aparte, así que se
        // saca antes de crear para que `fill` no lo vea (no está en fillable,
        // igual lo descartaría, pero así queda explícito).
        unset($datos['owner_id']);

        $datos['state'] = $datos['state'] ?? 1;
        $datos['qualification'] = 0;

        // Por el modelo y no por DB::table: así nace con su organización (ADR-003).
        $negocio = Business::create($datos);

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

        if ($datos) {
            $negocio->fill($datos)->save();
        }

        $this->sincronizarDueno($duenos, $negocio, $request);

        // Valores de los campos a medida del tipo. Van fuera de NegocioRequest
        // porque dependen del tipo y se guardan en su propia tabla, no en
        // businesses.
        $this->guardarCamposExtra($negocio, $request->input('extra_fields'));

        return $this->showBusiness($id);
    }

    /**
     * Fija el dueño del negocio. Vínculo DIRECTO (sin paso de aceptación: es
     * una decisión de administración).
     *
     * Pasa por `DuenosDelNegocio::sincronizar` —NO por `owners()->sync()`—
     * porque vincular un dueño es más que una fila en `business_owners`:
     * también le da la membresía y el rol 2, y al quitarlo apaga la membresía
     * (ADR-003). Un pivote suelto dejaría al dueño sin rol y sin ver el negocio
     * en su login.
     *
     * Solo actúa si el formulario ENVIÓ `owner_id`: un guardado que no toca el
     * campo deja el vínculo como estaba, para no borrar el dueño sin querer.
     * El editor modela UN dueño; `owner_id` vacío lo quita («Sin dueño»).
     */
    private function sincronizarDueno(DuenosDelNegocio $duenos, Business $negocio, Request $request): void
    {
        if (! $request->has('owner_id')) {
            return;
        }

        $ownerId = $request->input('owner_id');
        $ownerId = ($ownerId === '' || $ownerId === null) ? null : (int) $ownerId;

        // Varias escrituras dependientes (pivote + membresía + rol): en una
        // transacción para no dejar un vínculo a medias si algo falla.
        DB::transaction(
            fn () => $duenos->sincronizar($negocio->getKey(), $ownerId === null ? [] : [$ownerId])
        );
    }

    /**
     * Definiciones de los campos del tipo con su valor en esta tienda.
     */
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

    /**
     * Guarda (o borra) los valores enviados, aceptando solo los campos que
     * pertenecen al tipo de este negocio: un field_id ajeno se ignora.
     */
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

    /**
     * Sube una imagen o documento a la carpeta del negocio.
     *
     * El archivo viaja por el backend y nunca desde el navegador: las llaves
     * de R2 dan permiso de escritura sobre todo el bucket y no pueden salir
     * del servidor.
     */
    public function uploadBusinessMedia(Request $request, $id, BusinessMediaService $medios)
    {
        $negocio = DB::table('businesses')->where('id', $id)->first(['id as busines_id', 'name']);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        $request->validate([
            'file' => 'required|file|max:8192|mimes:jpg,jpeg,png,webp,gif,pdf',
            'tipo' => 'sometimes|string|in:'.implode(',', MediaService::TIPOS),
        ]);

        $tipo = $request->input('tipo', 'galeria');

        try {
            $subido = $medios->subir($negocio, $request->file('file'), $tipo);
        } catch (RuntimeException $e) {
            // Solo lo que el servicio lanza a proposito, con mensaje
            // escrito para quien lo lee. Una averia del almacenamiento
            // no es un 422: sube, sale 500 y queda en Sentry.
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        // El logo además queda apuntado en el registro: es el que consume la
        // app móvil.
        if ($tipo === 'logo') {
            DB::table('businesses')->where('id', $id)->update(['logo' => $subido['url']]);
        }

        return response()->json([
            'message' => 'Archivo cargado.',
            'file' => $subido,
            'folder' => $medios->carpeta($negocio),
            'public' => $medios->tienePublico(),
        ], 201);
    }

    public function businessMedia($id, BusinessMediaService $medios)
    {
        $negocio = DB::table('businesses')->where('id', $id)->first(['id as busines_id', 'name']);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        return response()->json([
            'folder' => $medios->carpeta($negocio),
            'configured' => $medios->configurado(),
            'public' => $medios->tienePublico(),
            'files' => $medios->listar($negocio),
        ]);
    }

    public function deleteBusinessMedia(Request $request, $id, BusinessMediaService $medios)
    {
        $negocio = DB::table('businesses')->where('id', $id)->first(['id as busines_id', 'name', 'logo']);
        abort_if(! $negocio, 404, 'El negocio no existe.');

        $datos = $request->validate(['key' => 'required|string']);

        try {
            $medios->eliminar($negocio, $datos['key']);
        } catch (RuntimeException $e) {
            // Solo lo que el servicio lanza a proposito, con mensaje
            // escrito para quien lo lee. Una averia del almacenamiento
            // no es un 422: sube, sale 500 y queda en Sentry.
            return response()->json(['message' => ErrorParaElCliente::mensaje($e)], 422);
        }

        // Si se borró justo el archivo que servía de logo, la referencia en la
        // tabla queda apuntando a nada: se limpia para que la app no muestre
        // una imagen rota.
        if ($negocio->logo && str_contains($negocio->logo, basename($datos['key']))) {
            DB::table('businesses')->where('id', $id)->update(['logo' => null]);
        }

        return response()->json(['message' => 'Archivo eliminado.']);
    }

    /* ==================================================================
       PRODUCTOS
       ================================================================== */
}
