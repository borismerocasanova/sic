<?php

namespace App\Libraries;

/** Datos del cierre y arqueo de una sesión de caja (para el recibo y para la sincronización con otros sistemas). */
class CierreCaja
{
    public const CATEGORIAS = ['VENTAS' => 'Ventas', 'COBROS_CREDITO' => 'Cobros de crédito', 'PLANES' => 'Planes acumulativos'];

    /** Categoría de un renglón guardado antes de existir el campo `origen` (se deduce del prefijo del nombre). */
    private static function origenDe(string $nombre): string
    {
        return str_starts_with($nombre, 'Cobros de crédito') ? 'COBROS_CREDITO' : (str_starts_with($nombre, 'Planes acumulativos') ? 'PLANES' : 'VENTAS');
    }

    /** Cierre de una sesión CERRADA, o null si no existe o sigue abierta. */
    public static function datos(int $sesionId): ?array
    {
        $db = db_connect();
        $s  = $db->table('sesiones_caja')->where(['id' => $sesionId, 'estado' => 'CERRADA'])->get()->getRowArray();

        return $s ? self::armar($s) : null;
    }

    public static function armar(array $s): array
    {
        $db = db_connect();
        $a  = json_decode((string) ($s['arqueo'] ?? ''), true) ?: [];
        $r  = $a['resumen'] ?? []; // instantánea tomada al cerrar
        $u  = $db->table('usuarios')->select('id, nombre')->where('id', $s['usuario_id'])->get()->getRowArray() ?: ['id' => $s['usuario_id'], 'nombre' => ''];
        $ag = $db->table('puntos_emision pe')->select('e.id AS establecimiento_id, e.codigo AS establecimiento, e.nombre AS agencia, pe.codigo AS punto_emision')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $s['punto_emision_id'])->get()->getRowArray() ?: [];
        $f2 = static fn ($v) => round((float) $v, 2);

        return [
            'numero' => 'CC-' . str_pad((string) $s['id'], 6, '0', STR_PAD_LEFT), 'sesion_id' => (int) $s['id'],
            'usuario_id' => (int) $u['id'], 'usuario' => ['id' => (int) $u['id'], 'nombre' => $u['nombre']],
            'establecimiento_id' => isset($ag['establecimiento_id']) ? (int) $ag['establecimiento_id'] : null, 'establecimiento' => $ag['establecimiento'] ?? null, 'agencia' => $ag['agencia'] ?? null, 'punto_emision' => $ag['punto_emision'] ?? null,
            'fecha_apertura' => $s['fecha_apertura'], 'fecha_cierre' => $s['fecha_cierre'],
            'efectivo_inicial' => $f2($s['monto_apertura']),
            'num_ventas' => (int) ($r['num_ventas'] ?? 0), 'total_ventas' => $f2($r['total_ventas'] ?? 0),
            'num_notas_venta' => (int) ($r['num_notas_venta'] ?? 0), 'total_notas_venta' => $f2($r['total_notas_venta'] ?? 0), // notas de venta (sin comprobante SRI), incluidas en num_ventas y total_ventas
            'por_forma_pago' => array_map(static fn ($p) => ['origen' => $p['origen'] ?? self::origenDe($p['nombre']), 'categoria' => self::CATEGORIAS[$p['origen'] ?? self::origenDe($p['nombre'])], 'codigo' => $p['codigo'], 'nombre' => $p['nombre'], 'es_efectivo' => (bool) $p['es_efectivo'], 'total' => $f2($p['total'])], $r['por_forma_pago'] ?? []),
            'planes_acumulativos' => ['num_abonos' => (int) ($r['num_abonos'] ?? 0), 'abonos' => $f2($r['planes_abonos'] ?? 0), 'devoluciones' => $f2($r['planes_devoluciones'] ?? 0)],
            'vuelto_entregado' => $f2($r['vuelto_ventas'] ?? 0), 'devoluciones_efectivo' => $f2($r['efectivo_devuelto'] ?? 0),
            'vales_ingreso' => $f2($r['vales_ingreso'] ?? 0), 'vales_salida' => $f2($r['vales_salida'] ?? 0),
            'vales' => array_map(static fn ($v) => ['numero' => $v['numero'], 'tipo' => $v['tipo'], 'monto' => $f2($v['monto']), 'concepto' => $v['concepto'], 'banco' => $v['banco'], 'referencia' => $v['referencia'], 'autorizado_por' => $v['autorizado_por'] ?? null, 'estado' => $v['estado']], $a['vales'] ?? []),
            'cobros_credito' => CobrosCredito::deSesion((int) $s['id']),
            'denominaciones' => (object) ($a['denominaciones'] ?? []),
            'otras_formas' => array_map(static fn ($o) => ['codigo' => $o['codigo'], 'nombre' => $o['nombre'], 'esperado' => $f2($o['esperado']), 'contado' => $f2($o['contado']), 'diferencia' => $f2($o['diferencia'])], $a['otros'] ?? []),
            'efectivo_esperado' => $f2($s['efectivo_esperado']), 'efectivo_contado' => $f2($s['efectivo_contado']), 'diferencia' => $f2($s['diferencia']),
            'observaciones' => $s['observaciones'], 'modificado' => $s['updated_at'],
        ];
    }
}
