<?php

namespace App\Libraries;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/** Emisión/validación de JWT y contenedor del usuario autenticado en la petición actual. */
class Auth
{
    private static ?array $usuario = null;
    private static ?array $api = null;

    public static function emitir(array $usuario): array
    {
        $ttl = (int) env('jwt.ttl', 28800);
        $now = time();
        $token = JWT::encode([
            'iss' => 'sic', 'sub' => (int) $usuario['id'], 'rol' => $usuario['rol'],
            'iat' => $now, 'exp' => $now + $ttl,
        ], self::secret(), 'HS256');

        return ['token' => $token, 'expira_en' => $ttl];
    }

    /** @return object|null claims del token, o null si es inválido/expirado */
    public static function decodificar(string $token): ?object
    {
        try {
            return JWT::decode($token, new Key(self::secret(), 'HS256'));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function establecer(?array $usuario): void
    {
        self::$usuario = $usuario;
    }

    /** Aplicación externa autenticada con llave de API en la petición actual. */
    public static function establecerApi(?array $api): void
    {
        self::$api = $api;
    }

    public static function api(): ?array
    {
        return self::$api;
    }

    public const ROLES = ['admin', 'supervisor', 'gerencia', 'cajero', 'vendedor']; // de mayor a menor jerarquía

    /**
     * Todos los roles del usuario: el principal (`usuarios.rol`) más los de `usuario_roles`.
     * Acepta una fila de usuarios con o sin la clave `roles` ya cargada.
     *
     * @return list<string>
     */
    public static function rolesDe(array $u): array
    {
        if (isset($u['roles']) && is_array($u['roles'])) {
            return $u['roles'];
        }
        $roles = ! empty($u['rol']) ? [$u['rol']] : [];
        if (! empty($u['id'])) {
            foreach (db_connect()->table('usuario_roles')->select('rol')->where('usuario_id', (int) $u['id'])->get()->getResultArray() as $r) {
                $roles[] = $r['rol'];
            }
        }
        $roles = array_unique($roles);
        usort($roles, static fn ($a, $b) => array_search($a, self::ROLES, true) <=> array_search($b, self::ROLES, true));

        return $roles;
    }

    /** ¿El usuario tiene al menos uno de los roles indicados? */
    public static function tiene(?array $u, string ...$roles): bool
    {
        return $u !== null && array_intersect($roles, self::rolesDe($u)) !== [];
    }

    /**
     * Restricción «solo lo propio» (cajero: sus ventas; vendedor: sus proformas): aplica si el usuario tiene ese rol
     * y no tiene un rol de supervisión que le dé acceso a todo.
     */
    public static function limitadoAPropias(?array $u, string $rol): bool
    {
        return self::tiene($u, $rol) && ! self::tiene($u, 'admin', 'supervisor');
    }

    /**
     * Alcance geográfico del usuario: id del establecimiento (agencia) si es un supervisor LOCAL, o null si ve todo.
     * Es local el supervisor (sin rol de administrador) que tiene un punto de emisión asignado; sin punto de emisión es supervisor global.
     * Administrador, cajero y vendedor no se acotan por aquí (el cajero y el vendedor ya trabajan solo con lo propio).
     */
    public static function alcance(?array $u): ?int
    {
        if ($u === null || ! self::tiene($u, 'supervisor') || self::tiene($u, 'admin') || empty($u['punto_emision_id'])) {
            return null;
        }
        $e = db_connect()->table('puntos_emision')->select('establecimiento_id')->where('id', (int) $u['punto_emision_id'])->get()->getRowArray();

        return $e ? (int) $e['establecimiento_id'] : null;
    }

    /** ¿Un dato de ese establecimiento queda fuera del alcance del usuario? (un supervisor local solo ve su agencia) */
    public static function fueraDeAlcance(?array $u, $establecimientoId): bool
    {
        $a = self::alcance($u);

        return $a !== null && (int) $establecimientoId !== $a;
    }

    /** Igual que fueraDeAlcance(), a partir de un punto de emisión. */
    public static function fueraDeAlcancePunto(?array $u, $puntoEmisionId): bool
    {
        if (self::alcance($u) === null) {
            return false;
        }
        $e = db_connect()->table('puntos_emision')->select('establecimiento_id')->where('id', (int) $puntoEmisionId)->get()->getRowArray();

        return ! $e || self::fueraDeAlcance($u, $e['establecimiento_id']);
    }

    /** ¿El documento `$id` de esa tabla (con columna `punto_emision_id`) es de otra agencia? Para supervisores locales. */
    public static function fueraDeAlcanceDoc(?array $u, string $tabla, $id, string $columna = 'punto_emision_id', bool $esEstablecimiento = false): bool
    {
        if (self::alcance($u) === null) {
            return false;
        }
        $f = db_connect()->table($tabla)->select($columna)->where('id', (int) $id)->get()->getRowArray();

        if ($f && $esEstablecimiento) {
            return self::fueraDeAlcance($u, $f[$columna] ?? 0);
        }

        return $f ? self::fueraDeAlcancePunto($u, $f[$columna]) : false; // si no existe, el controlador responde 404 por su cuenta
    }

    /**
     * Condición SQL (o null si el usuario ve todo) que limita al establecimiento del supervisor local un dato identificado
     * por una expresión de punto de emisión (p. ej. `v.punto_emision_id` o `COALESCE(v.punto_emision_id, nc.punto_emision_id)`).
     */
    public static function condicionPunto(?array $u, string $exprPunto): ?string
    {
        $a = self::alcance($u);

        return $a === null ? null : "(SELECT pa.establecimiento_id FROM puntos_emision pa WHERE pa.id = {$exprPunto}) = {$a}";
    }

    /** Acota una consulta al establecimiento del supervisor local. `$columna`: expresión del establecimiento (p. ej. `pe.establecimiento_id`). */
    public static function acotar($builder, ?array $u, string $columna)
    {
        if (($a = self::alcance($u)) !== null) {
            $builder->where($columna, $a);
        }

        return $builder;
    }

    public static function usuario(): ?array
    {
        return self::$usuario;
    }

    private static function secret(): string
    {
        $s = (string) env('jwt.secret', '');
        if (strlen($s) < 32) {
            throw new \RuntimeException('jwt.secret no configurado (mínimo 32 caracteres) en .env');
        }

        return $s;
    }
}
