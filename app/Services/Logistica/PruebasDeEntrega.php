<?php

declare(strict_types=1);

namespace App\Services\Logistica;

use App\Models\Order\OrdersSales;
use Illuminate\Support\Facades\DB;

// La prueba de cada entrega cuelga de su evento `delivered`: el PIN, la marca a mano y las fotos.
class PruebasDeEntrega
{
    public const FOTO = 'entrega';

    public function alEntregar(OrdersSales $venta, int $eventoId, string $tipo, ?int $autor): void
    {
        DB::table('delivery_proofs')->insert([
            'delivery_event_id' => $eventoId,
            'proof_type' => in_array($tipo, ['pin_verified', 'manual'], true) ? $tipo : 'manual',
            'verified_by' => $autor,
        ]);

        // La foto que el domiciliario subió antes de marcar la entrega también cuenta como prueba.
        DB::table('media_files')->where('entity_type', 'order')->where('entity_id', $venta->id)
            ->where('type', self::FOTO)->orderBy('id')->pluck('id')
            ->each(fn ($media) => $this->foto($eventoId, (int) $media, $autor));
    }

    // La foto subida después de entregar se cuelga del evento que ya existe.
    public function fotoDespuesDeEntregar(int $ventaId, int $mediaId, ?int $autor): void
    {
        $evento = DB::table('delivery_events as e')
            ->join('delivery_assignments as a', 'a.id', '=', 'e.delivery_assignment_id')
            ->where('a.sale_id', $ventaId)->where('e.event_type', 'delivered')
            ->value('e.id');

        if ($evento !== null) {
            $this->foto((int) $evento, $mediaId, $autor);
        }
    }

    private function foto(int $eventoId, int $mediaId, ?int $autor): void
    {
        DB::table('delivery_proofs')->insert([
            'delivery_event_id' => $eventoId,
            'media_file_id' => $mediaId,
            'proof_type' => 'photo',
            'verified_by' => $autor,
        ]);
    }
}
