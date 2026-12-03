<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use RuntimeException;

/** Antes de escribir nada: lo que esta versión no pasa tiene que seguir vacío en el origen. */
final class TablasSinMigrar implements Paso
{
    // Vacías en producción el 2026-12-01: si alguna trae filas, hay que escribir su paso antes.
    public const DEBEN_ESTAR_VACIAS = [
        'coupons', 'coupon_redemptions', 'advertisers', 'ad_campaigns', 'banners', 'banner_events',
        'featured_businesses', 'push_campaigns', 'pharmacy_products', 'restaurant_products', 'car_parts_products',
        'grocery_products', 'domiciliary_documents', 'novedades_de_entrega', 'user_reviews', 'chat_reports',
        'landing_requests', 'complex_entry_requests', 'complex_change_requests', 'payment_events',
        'payment_transactions', 'returns', 'orderspurchase', 'orderspursh_detail', 'suppliers', 'business_hours',
        'pqrs_notes', 'resolutions', 'certificate', 'idempotency_keys', 'reasons',
    ];

    /** Lo que no se pasa a propósito, con el motivo (docs/bd-v3/MIGRACION-DE-DATOS.md). */
    public const NO_SE_PASAN = [
        'sessions' => 'sesiones web: se vuelve a iniciar sesión en el panel',
        'cache' => 'caché: se reconstruye sola',
        'cache_locks' => 'candados de caché',
        'jobs' => 'cola vacía en el corte (se drena antes)',
        'job_batches' => 'lotes de la cola',
        'failed_jobs' => 'fallos viejos de la cola',
        'migrations' => 'historial de migraciones de MySQL',
        'password_reset_tokens' => 'vencen a los 60 minutos',
        'model_has_roles' => 'Spatie sin uso (ADR-002)',
        'model_has_permissions' => 'Spatie sin uso (ADR-002)',
        'role_has_permissions' => 'Spatie sin uso (ADR-002)',
        'permissions' => 'Spatie sin uso (ADR-002)',
        'rol' => 'catálogo de roles reemplazado por `roles` (semilla)',
        'status_history' => 'el historial lo escribe el trigger; su motivo pasa a la cancelación',
    ];

    public function nombre(): string
    {
        return 'tablas_sin_migrar';
    }

    public function ejecutar(Contexto $c): int
    {
        $conFilas = [];
        foreach (self::DEBEN_ESTAR_VACIAS as $tabla) {
            $n = count($c->filas($tabla));
            if ($n > 0) {
                $conFilas[] = "{$tabla} ({$n})";
            }
        }

        if ($conFilas !== []) {
            throw new RuntimeException('Estas tablas ya tienen datos y esta versión no las migra: '.implode(', ', $conFilas));
        }

        foreach (self::NO_SE_PASAN as $tabla => $motivo) {
            $n = count($c->filas($tabla));
            if ($n > 0) {
                $c->hallazgo($tabla, null, 'no_se_pasa', "{$n} filas: {$motivo}");
            }
        }

        return 0;
    }
}
