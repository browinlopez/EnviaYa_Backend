<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Exports\Personas\CopiaDeLosDatosExport;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\User;
use App\Queries\ResumenDelUsuario;
use App\Services\AltasYCambiosDeUsuario;
use App\Services\Identidad\CopiaDeLosDatos;
use App\Services\Identidad\RolesDelUsuario;
use App\Support\ListadoPaginado;
use App\Support\RangoDeFechas;
use App\Support\RastroEnAuditoria;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class UsuariosApiController extends Controller
{
    public function __construct(private readonly AltasYCambiosDeUsuario $personas) {}

    public function users(Request $request)
    {
        // La ficha trae quién verificó el correo: uno a mano no vale lo mismo que el enlace abierto.
        $q = AltasYCambiosDeUsuario::ficha(DB::table('users as u'));

        // «administrador_tienda» es el rol 2 que entra por el equipo; el 2 solo, los dueños de verdad.
        $pedido = (string) $request->query('rol');
        $rol = $pedido === 'administrador_tienda' ? RolesDelUsuario::NEGOCIO : (int) $pedido;
        if ($rol) {
            $q->whereRaw(RolesDelUsuario::sqlDelRol('u.id').' = ?', [$rol]);
        }
        if ($rol === RolesDelUsuario::NEGOCIO) {
            $q->whereRaw(($pedido === 'administrador_tienda' ? '' : 'NOT ').RolesDelUsuario::sqlEsAdministradorDeTienda('u.id'));
        }

        // Por la fecha de alta: el resumen se arma sobre esta misma consulta y queda del periodo.
        RangoDeFechas::recortar($q, RangoDeFechas::delPanel($request), 'u.created_at');

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['u.name', 'u.email', 'u.phone'],
            ordenables: [
                'user_id' => 'u.id',
                'name' => 'u.name',
                'rol' => 'rol',
                'state' => 'u.status',
                'qualification' => 'u.qualification',
                'email_verified_at' => 'u.email_verified_at',
                'created_at' => 'u.created_at',
            ],
            ordenPorDefecto: 'user_id',
            direccionPorDefecto: 'asc',
            resumen: fn ($f) => $this->personas->resumenDeUsuarios($f),
            columnaDelPeriodo: 'u.created_at',
        ));
    }

    /**
     * Da por bueno un correo sin que su duenio abra el enlace.
     *
     * PARA QUE EXISTE: durante las pruebas se dan de alta cuentas desde la app
     * —un domiciliario de prueba, un comprador de prueba— con correos de usar y
     * tirar a los que nunca va a llegar nada. Sin esto quedan bloqueadas al
     * iniciar sesion y hay que entrar a la base a mano.
     *
     * QUE CUESTA: `email_verified_at` deja de significar "esta direccion existe
     * y es suya" para significar "alguien lo dio por bueno". Por eso se guarda
     * QUIEN lo hizo: es lo unico que permite seguir distinguiendo una cosa de
     * la otra, y lo que explica, el dia que esa cuenta no pueda recuperar su
     * contrasena, por que no le llega el correo.
     *
     * Va por Eloquent y no por el constructor de consultas a proposito: `User`
     * es auditable y asi el cambio queda ademas en el registro de auditoria,
     * con fecha y con autor.
     */
    public function verifyUserEmail(Request $request, $id)
    {
        $user = ctype_digit((string) $id) ? User::find($id) : null;
        abort_if(! $user, 404, 'El usuario no existe.');

        if ($user->email_verified_at) {
            /*
             * No se vuelve a escribir. Si ya lo habia verificado la persona por
             * su correo, sobrescribirlo con un autor manual convertiria una
             * verificacion buena en una dudosa, y eso no se puede deshacer.
             */
            return response()->json([
                'message' => 'Este correo ya estaba verificado.',
            ], 422);
        }

        $user->update([
            'email_verified_at' => now(),
            'email_verified_by' => $request->user()?->user_id,
            // El enlace pendiente se apaga: ya no hay nada que confirmar.
            'email_verification_expires_at' => null,
        ]);

        return response()->json([
            'message' => 'Correo verificado. Ya puede iniciar sesion.',
            'user' => $this->personas->showUser($id)->getData(),
        ]);
    }

    /* ==================================================================
       NEGOCIOS
       ================================================================== */

    /*
     * El alta, la edicion y la ficha viven en `AltasYCambiosDeUsuario`.
     *
     * Van juntas porque `updateUser` termina devolviendo la ficha, y porque
     * las reglas de que rol puede convivir con que area y que conjunto se
     * tocan entre si. Aca solo queda la puerta HTTP.
     */
    public function storeUser(Request $request)
    {
        return $this->personas->storeUser($request);
    }

    public function updateUser(Request $request, $id)
    {
        return $this->personas->updateUser($request, $id);
    }

    public function showUser($id)
    {
        return $this->personas->showUser($id);
    }

    public function resumenUser(int $id)
    {
        abort_unless(DB::table('users')->where('id', $id)->exists(), 404, 'El usuario no existe.');

        return response()->json(ResumenDelUsuario::de($id));
    }

    // La copia de sus datos para entregársela (Ley 1581); queda en Auditoría quién la bajó.
    public function copiaDeLosDatos(int $id, CopiaDeLosDatos $copia)
    {
        $datos = $copia->de($id);
        abort_if($datos === null, 404, 'El usuario no existe.');

        RastroEnAuditoria::anotar(User::class, $id, 'copia_de_datos', [], ['secciones' => count($datos['secciones'])]);

        return Excel::download(new CopiaDeLosDatosExport($datos), "datos-de-la-cuenta-{$id}.xlsx");
    }
}
