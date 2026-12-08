<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;

/** Personas, sus roles de plataforma, perfiles, archivos y sesiones de la app que siguen vivas. */
final class Identidad implements Paso
{
    public function nombre(): string
    {
        return 'identidad';
    }

    public function ejecutar(Contexto $c): int
    {
        $roles = $c->db()->table('roles')->where('scope', 'platform')->pluck('id', 'name')->all();
        $usuarios = [];
        $deRol = [];

        foreach ($c->filas('user') as $u) {
            $usuarios[] = [
                'id' => $u['user_id'], 'name' => $u['name'], 'email' => $u['email'],
                'email_verified_at' => $c->fecha($u['email_verified_at']), 'email_verified_by' => $u['email_verified_by'],
                'email_verification_expires_at' => $c->fecha($u['email_verification_expires_at']),
                // La huella del token de hoy: el enlace que ya está en el correo sigue sirviendo (ADR-002 §3).
                'email_verification_token_hash' => $u['email_verification_token'] !== null
                    ? hash('sha256', (string) $u['email_verification_token']) : null,
                'password' => $u['password'], 'two_factor_secret' => $u['two_factor_secret'],
                'two_factor_recovery_codes' => $u['two_factor_recovery_codes'],
                'two_factor_confirmed_at' => $c->fecha($u['two_factor_confirmed_at']),
                'remember_token' => $u['remember_token'], 'phone' => $u['phone'], 'address' => $u['address'],
                'area_id' => $u['area_id'], 'qualification' => $u['qualification'], 'status' => (int) ($u['state'] ?? 1),
                'created_at' => $c->fecha($u['created_at']) ?? $c->momento(),
                'updated_at' => $c->fecha($u['updated_at']) ?? $c->momento(),
                'policy_accepted_at' => $c->fecha($u['policy_accepted_at']), 'policy_version' => $u['policy_version'],
                'policy_ip' => $this->ip($c, $u['policy_ip'], (int) $u['user_id']),
                'must_change_password' => (bool) $u['must_change_password'],
            ];

            foreach (Transformaciones::rolesDePlataforma((int) $u['rol'], $u['access_level']) as $nombre) {
                $deRol[] = ['user_id' => $u['user_id'], 'role_id' => $roles[$nombre], 'created_at' => $c->fecha($u['created_at']) ?? $c->momento()];
            }
        }

        $n = $c->insertar('users', $usuarios) + $c->insertar('user_roles', $deRol);
        $n += $this->archivos($c);

        $n += $c->insertar('buyers', array_map(fn ($b) => [
            'id' => $b['buyer_id'], 'user_id' => $b['user_id'], 'qualification' => $b['qualification'],
            'is_complex_resident' => (bool) $b['belongs_to_complex'], 'status' => (int) $b['state'],
        ], $c->filas('buyer')));

        $n += $c->insertar('owners', array_map(fn ($o) => [
            'id' => $o['owner_id'], 'user_id' => $o['user_id'], 'document_type_id' => $o['document_type_id'],
            'document_number' => $o['document_number'], 'birth_date' => $o['birthdate'],
            'contact_secondary' => $o['contact_secondary'], 'notes' => $o['notes'], 'status' => (int) $o['state'],
            'profile_photo' => $o['profile_photo'],
        ], $c->filas('owner')));

        return $n + $this->sesiones($c);
    }

    private function archivos(Contexto $c): int
    {
        return $c->insertar('media_files', array_map(fn ($m) => [
            'id' => $m['id'], 'entity_type' => $m['entity_type'], 'entity_id' => $m['entity_id'], 'type' => $m['tipo'],
            'object_key' => $m['object_key'], 'original_name' => $m['original_name'], 'mime_type' => $m['mime_type'],
            'size_bytes' => $m['size_bytes'], 'is_primary' => (bool) $m['is_primary'], 'uploaded_by' => $m['uploaded_by'],
            'created_at' => $c->fecha($m['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($m['updated_at']) ?? $c->momento(),
        ], $c->filas('media_files')));
    }

    // Solo los tokens vigentes: así nadie tiene que volver a entrar a la app el día del corte.
    private function sesiones(Contexto $c): int
    {
        $vivos = [];
        $vencidos = 0;

        foreach ($c->filas('personal_access_tokens') as $t) {
            $vence = $c->fecha($t['expires_at']);
            if ($vence !== null && $vence <= $c->momento()) {
                $vencidos++;

                continue;
            }
            $vivos[] = [
                'id' => $t['id'], 'tokenable_type' => $t['tokenable_type'], 'tokenable_id' => $t['tokenable_id'],
                'name' => $t['name'], 'token' => $t['token'], 'abilities' => $t['abilities'],
                'last_used_at' => $c->fecha($t['last_used_at']), 'ip' => $this->ip($c, $t['ip'], null),
                'user_agent' => $t['user_agent'], 'expires_at' => $vence,
                'created_at' => $c->fecha($t['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($t['updated_at']) ?? $c->momento(),
            ];
        }

        if ($vencidos > 0) {
            $c->hallazgo('personal_access_tokens', null, 'no_se_pasa', "{$vencidos} tokens vencidos");
        }

        return $c->insertar('personal_access_tokens', $vivos) + $c->insertar('device_tokens', array_map(fn ($d) => [
            'id' => $d['id'], 'user_id' => $d['user_id'], 'token' => $d['token'], 'platform' => $d['platform'],
            'app_version' => $d['app_version'], 'device_name' => $d['device_name'],
            'last_seen_at' => $c->fecha($d['last_seen_at']), 'failed_at' => $c->fecha($d['failed_at']),
            'fail_reason' => $d['fail_reason'],
            'created_at' => $c->fecha($d['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($d['updated_at']) ?? $c->momento(),
        ], $c->filas('device_tokens')));
    }

    private function ip(Contexto $c, mixed $valor, ?int $userId): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (filter_var($valor, FILTER_VALIDATE_IP) === false) {
            $c->hallazgo('user', $userId, 'ip_invalida', 'IP que no es inet: queda nula');

            return null;
        }

        return (string) $valor;
    }
}
