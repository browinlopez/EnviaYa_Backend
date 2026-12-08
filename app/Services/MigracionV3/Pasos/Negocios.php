<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;
use App\Services\MigracionV3\UnidadesDelConjunto;

/** Negocios y su organización, domiciliarios, conjuntos con personal, direcciones, residencia. */
final class Negocios implements Paso
{
    public function nombre(): string
    {
        return 'negocios';
    }

    public function ejecutar(Contexto $c): int
    {
        return $this->negocios($c) + $this->domiciliarios($c) + $this->conjuntos($c) + $this->direcciones($c)
            + $this->clientes($c);
    }

    // Después de las direcciones: la afiliación apunta a la dirección desde la que se hizo (ADR-003).
    private function clientes(Contexto $c): int
    {
        return $c->insertar('business_customers', array_map(fn ($a) => [
            'id' => $a['id'], 'business_id' => $a['busines_id'], 'user_id' => $a['user_id'],
            'address_id' => $a['address_id'] ?? null,
        ], $c->filas('business_user_affiliations')));
    }

    // ADR-003 §1: una organización por negocio; dos locales con el mismo NIT la comparten.
    private function negocios(Contexto $c): int
    {
        $colombia = (int) $c->db()->table('countries')->where('iso_code', 'COL')->value('id');
        $organizaciones = [];
        $deNit = [];
        $negocios = [];

        foreach ($c->filas('business') as $b) {
            $nit = trim((string) $b['NIT']) !== '' ? trim((string) $b['NIT']) : null;
            $org = $nit !== null && isset($deNit[$nit]) ? $deNit[$nit] : (int) $b['busines_id'];

            if ($org === (int) $b['busines_id']) {
                $razon = trim((string) $b['razonSocial_DCD']);
                $organizaciones[] = [
                    'id' => $org, 'legal_name' => $razon !== '' ? $razon : $b['name'], 'tax_id' => $nit,
                    'country_id' => $colombia, 'created_at' => $c->fecha($b['created_at']) ?? $c->momento(),
                ];
                if ($nit !== null) {
                    $deNit[$nit] = $org;
                }
            } else {
                $c->hallazgo('business', $b['busines_id'], 'nit_compartido', "comparte la organización {$org}");
            }

            $negocios[] = [
                'id' => $b['busines_id'], 'name' => $b['name'], 'phone' => $b['phone'], 'address' => $b['address'],
                'qualification' => $b['qualification'], 'logo' => $b['logo'], 'description' => $b['description'],
                'latitude' => $b['latitude'], 'longitude' => $b['longitude'], 'municipality_id' => $b['municipality_id'],
                'business_category_id' => $b['type'], 'max_courier_cash' => $b['max_courier_cash'],
                'credit_debt_cap' => $b['credit_debt_cap'], 'is_active' => (bool) $b['state'],
                'is_accepting_orders' => (bool) $b['accepting_orders'],
                'accepting_changed_at' => $c->fecha($b['accepting_changed_at']), 'accepting_until' => $c->fecha($b['accepting_until']),
                'organization_id' => $org,
                'created_at' => $c->fecha($b['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($b['updated_at']) ?? $c->momento(),
            ];
        }

        $n = $c->insertar('organizations', $organizaciones) + $c->insertar('businesses', $negocios);
        $duenoRol = (int) $c->db()->table('roles')->where('scope', 'business')->where('name', 'owner')->value('id');
        $duenos = $c->porClave('owner', 'owner_id');

        // ADR-003 §4: el vínculo y la membresía `owner` van juntos; la membresía da el rol 2.
        foreach ($c->filas('owner_busines') as $ob) {
            $n += $c->insertar('business_owners', [['owner_id' => $ob['owner_id'], 'business_id' => $ob['busines_id'], 'status' => (int) $ob['state']]]);
            $n += $c->insertar('business_memberships', [[
                'user_id' => $duenos[$ob['owner_id']]['user_id'], 'business_id' => $ob['busines_id'],
                'role_id' => $duenoRol, 'is_active' => (int) $ob['state'] === 1,
            ]]);
        }

        $n += $c->insertar('business_user_favorites', array_map(fn ($f) => [
            'id' => $f['id'], 'user_id' => $f['user_id'], 'business_id' => $f['busines_id'],
            'created_at' => $c->fecha($f['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($f['updated_at']) ?? $c->momento(),
        ], $c->filas('business_user_favorites')));

        return $n + $c->insertar('business_reviews', array_map(fn ($r) => [
            'id' => $r['reviews_id'], 'business_id' => $r['busines_id'], 'buyer_id' => $r['buyer_id'],
            'qualification' => $r['qualification'], 'comment' => $r['comment'], 'status' => (int) $r['state'],
            'created_at' => $c->fecha($r['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($r['updated_at']) ?? $c->momento(),
        ], $c->filas('business_reviews')));
    }

    private function domiciliarios(Contexto $c): int
    {
        $n = $c->insertar('couriers', array_map(fn ($d) => [
            'id' => $d['domiciliary_id'], 'user_id' => $d['user_id'],
            'is_available' => $d['available'] === null ? null : (bool) $d['available'], 'document' => $d['document'],
            'contract_media_id' => $d['contract_media_id'], 'contract_signed_at' => $c->fecha($d['contract_signed_at']),
            'contract_city' => $d['contract_city'], 'qualification' => $d['qualification'], 'status' => (int) $d['state'],
            'registered_by_business_id' => $d['registrado_por_negocio'],
        ], $c->filas('domiciliary')));

        return $n + $c->insertar('business_couriers', array_map(fn ($v) => [
            'business_id' => $v['busines_id'], 'courier_id' => $v['domiciliary_id'], 'status' => (int) $v['state'],
        ], $c->filas('business_domiciliary')));
    }

    private function conjuntos(Contexto $c): int
    {
        $n = $c->insertar('residential_complexes', array_map(fn ($x) => [
            'id' => $x['complex_id'], 'name' => $x['name'], 'photo' => $x['photo'], 'address' => $x['address'],
            'phone' => $x['phone'], 'email' => $x['email'], 'admin_name' => $x['admin_name'], 'tax_id' => $x['nit'],
            'gate_notes' => $x['gate_notes'], 'requires_authorization' => (bool) $x['require_authorization'],
            'latitude' => $x['latitude'], 'longitude' => $x['longitude'], 'municipality_id' => $x['municipality_id'],
            'status' => (int) $x['state'], 'inside_alert_hours' => $x['horas_alerta_adentro'],
            'towers_count' => $x['towers_count'], 'apartments_per_tower' => $x['apartments_per_tower'],
            'people_count' => (int) $x['people_count'],
            'created_at' => $c->fecha($x['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($x['updated_at']) ?? $c->momento(),
        ], $c->filas('residential_complexes')));

        $roles = $c->db()->table('roles')->where('scope', 'complex')->pluck('id', 'name')->all();
        $personal = [];
        $membresias = [];

        // ADR-002: el permiso del rol 5/6 va en `complex_role_memberships`; la ficha, en `complex_staff`.
        foreach ($c->filas('complex_staff') as $s) {
            $personal[] = [
                'id' => $s['id'], 'user_id' => $s['user_id'], 'complex_id' => $s['complex_id'], 'role' => $s['role'],
                'is_active' => (bool) $s['state'], 'created_by' => $s['created_by'],
                'created_at' => $c->fecha($s['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($s['updated_at']) ?? $c->momento(),
            ];
            $rol = Transformaciones::ROLES_DEL_CONJUNTO[$s['role']] ?? null;
            if ($rol === null) {
                $c->hallazgo('complex_staff', $s['id'], 'rol_desconocido', 'sin membresía de conjunto');

                continue;
            }
            $membresias[] = [
                'complex_id' => $s['complex_id'], 'user_id' => $s['user_id'], 'role_id' => $roles[$rol],
                'is_active' => (bool) $s['state'], 'created_at' => $c->fecha($s['created_at']) ?? $c->momento(),
            ];
        }

        $n += $c->insertar('complex_staff', $personal) + $c->insertar('complex_role_memberships', $membresias);

        return $n + $c->insertar('complex_shifts', array_map(fn ($t) => [
            'id' => $t['id'], 'complex_id' => $t['complex_id'], 'user_id' => $t['user_id'],
            'started_at' => $c->fecha($t['started_at']), 'ended_at' => $c->fecha($t['ended_at']),
            'created_at' => $c->fecha($t['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($t['updated_at']) ?? $c->momento(),
        ], $c->filas('complex_shifts')));
    }

    // ADR-003 §3 y ADR-008 §1: torre y apartamento se buscan o crean; la dirección abre la residencia.
    private function direcciones(Contexto $c): int
    {
        $unidades = new UnidadesDelConjunto($c);
        $direcciones = [];
        $residencias = [];
        $compradorDe = [];
        foreach ($c->filas('buyer') as $b) {
            $compradorDe[$b['user_id']] = $b['buyer_id'];
        }
        $desde = [];
        foreach ($c->filas('buyer_complex') as $bc) {
            $desde[$bc['buyer_id'].'|'.$bc['complex_id']] = $c->fecha($bc['created_at']);
        }
        $usuarios = $c->porClave('user', 'user_id');

        foreach ($c->filas('user_address') as $d) {
            $conjunto = $d['complex_id'];
            $unidad = $conjunto !== null ? $unidades->buscarOCrear((int) $conjunto, $d['tower'], $d['apartment']) : null;

            if ($conjunto !== null && $unidad === null) {
                $c->hallazgo('user_address', $d['address_id'], 'conjunto_sin_unidad', 'sin torre o apartamento: queda sin conjunto');
                $conjunto = null;
            }

            $direcciones[] = [
                'id' => $d['address_id'], 'user_id' => $d['user_id'], 'address' => $d['address'], 'street' => $d['street'],
                'complex_id' => $conjunto, 'complex_unit_id' => $unidad, 'latitude' => $d['latitude'],
                'longitude' => $d['longitude'], 'alias_id' => $d['alias_id'], 'status' => (int) $d['state'],
                'municipality_id' => $d['municipality_id'], 'name' => $d['nombre'],
            ];

            if ($unidad !== null && (int) $d['state'] === 1) {
                $comprador = $compradorDe[$d['user_id']] ?? null;
                $clave = $d['user_id'].'|'.$unidad;
                $residencias[$clave] ??= [
                    'complex_unit_id' => $unidad, 'user_id' => $d['user_id'], 'role' => 'resident',
                    'started_at' => $desde[$comprador.'|'.$conjunto] ?? $c->fecha($usuarios[$d['user_id']]['created_at'] ?? null) ?? $c->momento(),
                    'confirmation_status' => null, 'reviewed_by' => null, 'reviewed_at' => null,
                ];
                $this->confirmacion($c, $residencias[$clave], $d);
                unset($desde[$comprador.'|'.$conjunto]);
            }
        }

        foreach (array_keys($desde) as $sinDireccion) {
            $c->hallazgo('buyer_complex', null, 'residencia_sin_direccion', "comprador|conjunto {$sinDireccion} sin dirección activa: no abre residencia");
        }

        return $c->insertar('user_addresses', $direcciones) + $c->insertar('complex_unit_memberships', array_values($residencias))
            + $unidades->creadas();
    }

    /**
     * @param  array<string, mixed>  $residencia
     * @param  array<string, mixed>  $d
     */
    private function confirmacion(Contexto $c, array &$residencia, array $d): void
    {
        // La decisión del administrador pasa tal cual; si dos direcciones discrepan, gana la más estricta.
        $estado = Transformaciones::residencia($d['residency_state'] ?? null, $residencia['confirmation_status']);

        if ($estado !== $residencia['confirmation_status']) {
            $residencia['confirmation_status'] = $estado;
            $residencia['reviewed_by'] = $d['residency_reviewed_by'] ?? null;
            $residencia['reviewed_at'] = $c->fecha($d['residency_reviewed_at'] ?? null);
        }
    }
}
