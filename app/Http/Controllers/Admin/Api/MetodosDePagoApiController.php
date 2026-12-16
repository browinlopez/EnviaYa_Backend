<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CambiarEstadoDeMetodoDePagoRequest;
use App\Models\Payment\PaymentForms;
use App\Models\Payment\PaymentMethods;
use App\Services\PagoEnLinea;
use Illuminate\Http\JsonResponse;

// Expone `se_cobra` porque un medio activo pero no cableado al cobro sale en la app y no cobra.
class MetodosDePagoApiController extends Controller
{
    public function index(): JsonResponse
    {
        $seCobran = PagoEnLinea::metodosQueSeCobran();

        $metodos = PaymentMethods::query()
            ->with(['forms' => fn ($q) => $q->orderBy('payment_forms.id')])
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentMethods $m) => [
                'id' => (int) $m->id,
                'name' => $m->name,
                'code' => $m->code,
                'status' => (int) $m->status,
                'se_cobra' => in_array((int) $m->id, $seCobran, true),
                'forms' => $m->forms->map(fn (PaymentForms $f) => [
                    'id' => (int) $f->id,
                    'name' => $f->name,
                    'status' => (int) $f->status,
                ])->values(),
            ]);

        $formas = PaymentForms::query()
            ->orderBy('id')
            ->get(['id', 'name', 'status'])
            ->map(fn (PaymentForms $f) => [
                'id' => (int) $f->id,
                'name' => $f->name,
                'status' => (int) $f->status,
            ]);

        return response()->json([
            'methods' => $metodos,
            'forms' => $formas,
        ]);
    }

    public function update(CambiarEstadoDeMetodoDePagoRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();

        $metodo = PaymentMethods::query()->findOrFail($id);
        $metodo->status = (int) $datos['status'];
        $metodo->save();

        return response()->json([
            'message' => $metodo->status === 1
                ? "«{$metodo->name}» quedó disponible en la app."
                : "«{$metodo->name}» dejó de ofrecerse en la app.",
        ]);
    }

    public function updateForm(CambiarEstadoDeMetodoDePagoRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();

        $forma = PaymentForms::query()->findOrFail($id);
        $forma->status = (int) $datos['status'];
        $forma->save();

        return response()->json([
            'message' => $forma->status === 1
                ? "«{$forma->name}» quedó activa."
                : "«{$forma->name}» quedó inactiva.",
        ]);
    }
}
