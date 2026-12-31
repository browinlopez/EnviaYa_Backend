<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ReciboDelChatRequest;
use App\Models\Chat\Chat;
use App\Services\RecibosDelChat;
use Illuminate\Http\JsonResponse;

class RecibosDelChatController extends Controller
{
    public function __construct(private readonly RecibosDelChat $recibos) {}

    public function entregado(ReciboDelChatRequest $request, int $chat): JsonResponse
    {
        return $this->anotar($request, $chat, false);
    }

    public function leido(ReciboDelChatRequest $request, int $chat): JsonResponse
    {
        return $this->anotar($request, $chat, true);
    }

    private function anotar(ReciboDelChatRequest $request, int $chatId, bool $leyo): JsonResponse
    {
        $chat = Chat::find($chatId);
        $quien = $chat === null ? null : $this->recibos->participanteDe($chat, (int) $request->user()->user_id);

        // Igual para el que no existe y el ajeno: no se confirma que esa conversación exista.
        if ($quien === null) {
            return response()->json(['message' => 'Esa conversación no es tuya.'], 403);
        }

        $hasta = $request->filled('hasta') ? (int) $request->validated('hasta') : null;
        $leyo ? $this->recibos->leido($chatId, $quien, $hasta) : $this->recibos->entregado($chatId, $quien, $hasta);

        return response()->json(['ok' => true]);
    }
}
