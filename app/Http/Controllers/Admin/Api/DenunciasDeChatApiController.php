<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FiltrarDenunciasDeChatRequest;
use App\Http\Requests\Admin\RevisarDenunciaDeChatRequest;
use App\Models\Seguridad\ChatReport;
use App\Support\ListadoPaginado;
use App\Support\RastroEnAuditoria;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// La app le dice al tendero «el equipo lo revisa»: esta es la bandeja donde de verdad se revisa.
class DenunciasDeChatApiController extends Controller
{
    public function index(FiltrarDenunciasDeChatRequest $request): JsonResponse
    {
        $q = $this->consulta()->select($this->columnas());

        if ($request->filled('state')) {
            $q->where('r.status', (int) $request->query('state'));
        } elseif ($request->boolean('pendientes')) {
            $q->whereIn('r.status', [ChatReport::ABIERTO, ChatReport::EN_REVISION]);
        }

        // Siempre por páginas: las denuncias solo crecen y nadie las borra.
        if (! $request->has('page')) {
            $request->query->set('page', 1);
        }

        $respuesta = ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['rep.name', 'den.name', 'b.name'],
            ordenables: ['id' => 'r.id', 'created_at' => 'r.created_at', 'state' => 'r.status'],
            ordenPorDefecto: 'id',
        );

        $respuesta['data'] = collect($respuesta['data'])->map(fn ($f) => $this->fila($f))->all();
        $respuesta['summary'] = $this->resumen();

        return response()->json($respuesta);
    }

    public function show(int $id): JsonResponse
    {
        $f = $this->consulta()->where('r.id', $id)
            ->addSelect($this->columnas())
            ->addSelect(['r.evidence', 'r.review_note'])
            ->first();

        abort_if($f === null, 404, 'La denuncia no existe.');

        return response()->json($this->fila($f) + [
            'evidence' => json_decode((string) ($f->evidence ?? '[]'), true) ?: [],
            'review_note' => $f->review_note,
        ]);
    }

    public function update(RevisarDenunciaDeChatRequest $request, int $id): JsonResponse
    {
        $denuncia = ChatReport::findOr($id, fn () => abort(404, 'La denuncia no existe.'));

        $datos = $request->validated();
        $estado = (int) $datos['state'];
        $estaba = (int) $denuncia->state;
        $cierra = $estado === ChatReport::CERRADO;

        if ($cierra && $estaba === ChatReport::CERRADO) {
            return response()->json(['message' => 'Esta denuncia ya se revisó.'], 422);
        }

        if ($estaba === ChatReport::CERRADO) {
            return $this->reabrir($denuncia, $estado);
        }

        if ($estado === ChatReport::ABIERTO) {
            return response()->json(['message' => 'Solo se reabre una denuncia ya revisada.'], 422);
        }

        // Por el modelo y con forceFill: quién revisó no lo puede mandar el cliente, lo pone la sesión.
        $denuncia->forceFill([
            'state' => $estado,
            'reviewed_by' => $request->user()?->getKey(),
            'review_note' => $datos['review_note'] ?? $denuncia->getAttribute('review_note'),
            'closed_at' => $cierra ? now() : null,
        ])->save();

        return response()->json([
            'message' => $cierra ? 'Denuncia revisada.' : 'Denuncia en revisión.',
        ]);
    }

    /** La revisión anterior se conserva: la nota y quién la cerró siguen en la fila y en Auditoría. */
    private function reabrir(ChatReport $denuncia, int $estado): JsonResponse
    {
        $antes = $denuncia->only(['reviewed_by', 'review_note', 'closed_at']);

        $denuncia->forceFill([
            'state' => $estado,
            'reopened_by' => auth()->id(),
            'reopened_at' => now(),
            'closed_at' => null,
        ])->save();

        RastroEnAuditoria::anotar(ChatReport::class, (int) $denuncia->getKey(), 'reabierta',
            ['estado' => ChatReport::CERRADO] + $antes, ['estado' => $estado]);

        return response()->json(['message' => 'Denuncia reabierta.']);
    }

    private function consulta(): Builder
    {
        return DB::table('chat_reports as r')
            ->leftJoin('users as rep', 'rep.id', '=', 'r.reported_user_id')
            ->leftJoin('users as den', 'den.id', '=', 'r.reported_by')
            ->leftJoin('users as rev', 'rev.id', '=', 'r.reviewed_by')
            ->leftJoin('users as reo', 'reo.id', '=', 'r.reopened_by')
            ->leftJoin('businesses as b', 'b.id', '=', 'r.business_id');
    }

    /** @return list<string> */
    private function columnas(): array
    {
        return [
            'r.id', 'r.chat_id', 'r.reason', 'r.description', 'r.status', 'r.created_at', 'r.closed_at',
            'r.reported_user_id', 'rep.name as reported_name',
            'r.reported_by', 'den.name as reporter_name',
            'r.business_id', 'b.name as business_name',
            'r.reviewed_by', 'rev.name as reviewer_name',
            'r.reopened_by', 'reo.name as reopener_name', 'r.reopened_at',
        ];
    }

    /** @return array<string, mixed> */
    private function fila(object $f): array
    {
        return [
            'id' => (int) $f->id,
            'chat_id' => (int) $f->chat_id,
            // El CHECK de la V3 guarda el motivo en inglés; el panel y la app lo leen en español.
            'reason' => array_flip(ChatReport::MOTIVOS_V3)[$f->reason] ?? $f->reason,
            'description' => $f->description,
            'state' => (int) $f->status,
            'created_at' => $f->created_at,
            'closed_at' => $f->closed_at,
            'reported_user_id' => $f->reported_user_id !== null ? (int) $f->reported_user_id : null,
            'reported_name' => $f->reported_name,
            'reported_by' => $f->reported_by !== null ? (int) $f->reported_by : null,
            'reporter_name' => $f->reporter_name,
            'business_id' => $f->business_id !== null ? (int) $f->business_id : null,
            'business_name' => $f->business_name,
            'reviewed_by' => $f->reviewed_by !== null ? (int) $f->reviewed_by : null,
            'reviewer_name' => $f->reviewer_name,
            'reopened_by' => $f->reopened_by !== null ? (int) $f->reopened_by : null,
            'reopener_name' => $f->reopener_name,
            'reopened_at' => $f->reopened_at,
            // El panel abre Conversaciones en este chat; la ruta la arma el cliente con este id.
            'chat_url' => '/chats?chat='.(int) $f->chat_id,
        ];
    }

    /** @return array{pendientes: int, abiertas: int, en_revision: int} */
    private function resumen(): array
    {
        $por = DB::table('chat_reports')->selectRaw('status, count(*) as total')->groupBy('status')
            ->pluck('total', 'status');

        $abiertas = (int) ($por[ChatReport::ABIERTO] ?? 0);
        $enRevision = (int) ($por[ChatReport::EN_REVISION] ?? 0);

        return ['pendientes' => $abiertas + $enRevision, 'abiertas' => $abiertas, 'en_revision' => $enRevision];
    }
}
