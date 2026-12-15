<?php

declare(strict_types=1);

namespace App\Http\Controllers\Review;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Models\Buyer\Buyer;
use App\Models\Order\OrdersSales;
use App\Models\Reviews\BusinessReview;
use App\Models\Reviews\DomiciliaryReview;
use App\Models\Reviews\UserReview;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    use ComprobarPertenencia;

    public function store(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        // Sin esto cualquiera calificaba a nombre de otra cuenta mandando su id.
        if ($ajena = $this->negarCuentaAjena($request, $request->user_id)) {
            return $ajena;
        }

        $user = User::findOrFail($request->user_id);

        switch ($user->rol) {
            case 1: // Buyer
                $request->validate([
                    'type' => 'required|in:business,domiciliary',
                    'id' => $request->type === 'business'
                        ? 'required|integer|exists:businesses,id'
                        : 'required|integer|exists:couriers,id',
                    'qualification' => 'required|numeric|min:1|max:5',
                    'comment' => 'nullable|string',
                ]);

                if (! $user->buyer) {
                    return response()->json([
                        'message' => 'El usuario no tiene perfil de comprador',
                    ], 422);
                }

                $pedido = $this->pedidoQueSeCalifica($request, (int) $user->buyer->buyer_id);

                if ($pedido !== null && $this->yaCalificado($pedido, (string) $request->type)) {
                    return $this->yaCalificadoRespuesta();
                }

                try {
                    $review = $this->guardarDelComprador($request, (int) $user->buyer->buyer_id, $pedido);
                } catch (QueryException $e) {
                    // Dos toques a la vez: el índice único de la base deja pasar solo uno.
                    if (($e->errorInfo[0] ?? null) === '23505') {
                        return $this->yaCalificadoRespuesta();
                    }

                    throw $e;
                }
                break;

            case 3: // Domiciliario
                $request->validate([
                    'qualification' => 'required|numeric|min:1|max:5',
                    'comment' => 'nullable|string',
                ]);

                $review = UserReview::create([
                    'user_id' => $request->user_id,
                    'domiciliary_id' => $user->domiciliary->domiciliary_id,
                    'qualification' => $request->qualification,
                    'comment' => $request->comment,
                    'state' => 1,
                ]);
                break;

            default:
                return response()->json(['message' => 'Este rol no puede crear reviews'], 403);
        }

        // 🔹 Cargar solo las relaciones existentes según tipo de review
        $relations = [];
        if ($review instanceof BusinessReview) {
            $relations = ['business', 'buyer.user'];
        } elseif ($review instanceof DomiciliaryReview) {
            $relations = ['domiciliary', 'buyer.user'];
        } elseif ($review instanceof UserReview) {
            $relations = ['user', 'domiciliary'];
        }

        $review->loadMissing($relations);
        // En MySQL `rol` y `access_level` eran columnas; en la V3 se calculan y hay que pedirlos (ADR-002).
        if ($review instanceof BusinessReview || $review instanceof DomiciliaryReview) {
            $review->buyer?->user?->append(['rol', 'access_level']);
        }

        // La app comprueba data.review para saber si se creó
        return response()->json([
            'message' => 'Review creada',
            'review' => $review,
        ], 201);
    }

    private function guardarDelComprador(Request $request, int $buyerId, ?OrdersSales $pedido): BusinessReview|DomiciliaryReview
    {
        if ($request->type === 'business') {
            // La columna es busines_id (una «s»): con business_id salía del fillable y daba 500.
            $review = BusinessReview::create([
                'busines_id' => $request->id,
                'buyer_id' => $buyerId,
                'sale_id' => $pedido?->getKey(),
                'qualification' => $request->qualification,
                'comment' => $request->comment,
                'state' => 1,
            ]);

            // Y se vuelve a promediar: era el único camino de creación que no movía la estrella.
            BusinessReview::recalcularPromedio((int) $request->id);
        } else {
            $review = DomiciliaryReview::create([
                'domiciliary_id' => $request->id,
                'buyer_id' => $buyerId,
                'sale_id' => $pedido?->getKey(),
                'qualification' => $request->qualification,
                'comment' => $request->comment,
                'state' => 1,
            ]);

            DomiciliaryReview::recalcularPromedio((int) $request->id);
        }

        return $review;
    }

    // Solo se ata el pedido propio y de esa tienda o domiciliario; si no, la reseña queda como antes.
    private function pedidoQueSeCalifica(Request $request, int $buyerId): ?OrdersSales
    {
        $id = filter_var($request->input('order_id'), FILTER_VALIDATE_INT);

        $pedido = $id === false ? null : OrdersSales::query()
            ->whereKey($id)
            ->where('sales.buyer_id', $buyerId)
            ->first();

        if ($pedido === null) {
            return null;
        }

        $deQuien = $request->type === 'business' ? (int) $pedido->getAttribute('business_id') : $pedido->domiciliary_id;

        return $deQuien === (int) $request->id ? $pedido : null;
    }

    private function yaCalificado(OrdersSales $pedido, string $tipo): bool
    {
        return ($tipo === 'business' ? BusinessReview::query() : DomiciliaryReview::query())
            ->where('sale_id', $pedido->getKey())
            ->exists();
    }

    private function yaCalificadoRespuesta(): JsonResponse
    {
        return response()->json(['message' => 'Ya calificaste este pedido.', 'reason' => 'ya_calificado'], 409);
    }

    // ----------------- BUSINESS REVIEWS -----------------
}
