<?php

namespace App\Services;

use App\Libraries\Auth;
use CodeIgniter\Database\BaseConnection;

/**
 * Cheques girados y su formato de impresión (posiciones en milímetros, por cuenta bancaria, porque cada banco imprime su chequera distinto).
 * El cheque no tiene flujo propio: se anula junto con el comprobante de egreso o con los pagos directos que lo originaron.
 */
class ChequeService
{
    public const FORMA = 'CH';

    /** Posiciones iniciales; se ajustan a cada chequera con la impresión de prueba. */
    public const FORMATO = [
        'ancho' => 156, 'alto' => 72, 'dx' => 0, 'dy' => 0, 'letra' => 10,
        'beneficiario' => ['x' => 25, 'y' => 21], 'valor' => ['x' => 122, 'y' => 21],
        'letras' => ['x' => 25, 'y' => 29, 'ancho' => 125], 'lugar' => ['x' => 8, 'y' => 45],
        'ciudad' => '', 'formato_fecha' => 'iso',
    ];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    public static function referencia(string $numero): string
    {
        return "Cheque {$numero}";
    }

    private function exigirCuenta(int $cuentaId): void
    {
        if (! $cuentaId || ! $this->db->table('cuentas_bancarias')->where(['id' => $cuentaId, 'activo' => 1])->countAllResults()) {
            throw self::error('Seleccione la cuenta bancaria del cheque.');
        }
    }

    /**
     * Registra un cheque. Llamar dentro de la transacción del pago o del egreso.
     *
     * @param array $in cuenta_bancaria_id, numero, fecha, beneficiario, monto, concepto?, comprobante_id?, establecimiento_id?
     */
    public function emitir(array $in, array $usuario): int
    {
        $cuenta = (int) $in['cuenta_bancaria_id'];
        $this->exigirCuenta($cuenta);
        $numero = trim((string) $in['numero']);
        if (! preg_match('/^\d{1,20}$/', $numero)) {
            throw self::error('Ingrese el número del cheque (solo dígitos).');
        }
        $fecha = (string) $in['fecha'];
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw self::error('Fecha del cheque inválida.');
        }
        $beneficiario = trim((string) $in['beneficiario']);
        if ($beneficiario === '') {
            throw self::error('Indique a la orden de quién se gira el cheque.');
        }
        // mismo número aunque cambien los ceros a la izquierda
        $existe = $this->db->query("SELECT numero FROM cheques WHERE cuenta_bancaria_id = ? AND TRIM(LEADING '0' FROM numero) = TRIM(LEADING '0' FROM ?) FOR UPDATE", [$cuenta, $numero])->getRowArray();
        if ($existe) {
            throw self::error("El cheque N.º {$numero} ya fue registrado en esa cuenta bancaria.", 409);
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('cheques')->insert([
            'cuenta_bancaria_id' => $cuenta, 'numero' => $numero, 'fecha' => $fecha, 'beneficiario' => mb_substr($beneficiario, 0, 200),
            'monto' => $in['monto'], 'concepto' => mb_substr((string) ($in['concepto'] ?? ''), 0, 300) ?: null,
            'comprobante_id' => $in['comprobante_id'] ?? null, 'establecimiento_id' => $in['establecimiento_id'] ?? null,
            'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return (int) $this->db->insertID();
    }

    public function anular(array $where): void
    {
        $this->db->table('cheques')->where($where)->update(['estado' => 'ANULADO', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    private function formatoDe(?string $json): array
    {
        $g = json_decode((string) $json, true);

        return is_array($g) ? array_replace_recursive(self::FORMATO, $g) : self::FORMATO;
    }

    /** Cuentas bancarias activas con el siguiente número sugerido y su formato de impresión. */
    public function cuentas(): array
    {
        $filas = $this->db->query("SELECT cb.id, cb.tipo_cuenta, cb.numero, cb.alias, cb.cheque_formato, e.nombre AS entidad,
                (SELECT c.numero FROM cheques c WHERE c.cuenta_bancaria_id = cb.id ORDER BY CAST(c.numero AS UNSIGNED) DESC LIMIT 1) AS ultimo
            FROM cuentas_bancarias cb JOIN entidades_financieras e ON e.id = cb.entidad_id WHERE cb.activo = 1 ORDER BY e.nombre, cb.numero")->getResultArray();

        return array_map(function ($c) {
            $c['siguiente'] = $c['ultimo'] ? str_pad((string) ((int) $c['ultimo'] + 1), strlen($c['ultimo']), '0', STR_PAD_LEFT) : '';
            $c['configurado'] = $c['cheque_formato'] !== null;
            $c['formato'] = $this->formatoDe($c['cheque_formato']);
            unset($c['cheque_formato'], $c['ultimo']);

            return $c;
        }, $filas);
    }

    public function guardarFormato(int $cuentaId, array $in): array
    {
        $this->exigirCuenta($cuentaId);
        $n = static fn ($v, float $min, float $max, float $def): float => is_numeric($v) ? round(min($max, max($min, (float) $v)), 1) : $def;
        $d = self::FORMATO;
        $f = [
            'ancho' => $n($in['ancho'] ?? null, 100, 300, $d['ancho']), 'alto' => $n($in['alto'] ?? null, 50, 300, $d['alto']),
            'dx' => $n($in['dx'] ?? null, -50, 50, 0), 'dy' => $n($in['dy'] ?? null, -50, 50, 0), 'letra' => $n($in['letra'] ?? null, 6, 16, $d['letra']),
            'ciudad' => mb_substr(trim((string) ($in['ciudad'] ?? '')), 0, 60),
            'formato_fecha' => in_array($in['formato_fecha'] ?? '', ['iso', 'dmy', 'largo'], true) ? $in['formato_fecha'] : 'iso',
        ];
        foreach (['beneficiario', 'valor', 'letras', 'lugar'] as $campo) {
            foreach ($d[$campo] as $k => $def) {
                $f[$campo][$k] = $n($in[$campo][$k] ?? null, 0, 300, $def);
            }
        }
        $this->db->table('cuentas_bancarias')->where('id', $cuentaId)->update(['cheque_formato' => json_encode($f, JSON_UNESCAPED_UNICODE)]);

        return $f;
    }

    private function consulta(array $usuario)
    {
        $b = $this->db->table('cheques c')
            ->select("c.*, CONCAT(en.nombre, ' · ', cb.tipo_cuenta, ' ', cb.numero) AS cuenta_bancaria, cp.numero AS comprobante_numero, cp.estado AS comprobante_estado, u.nombre AS usuario", false)
            ->join('cuentas_bancarias cb', 'cb.id = c.cuenta_bancaria_id')->join('entidades_financieras en', 'en.id = cb.entidad_id')
            ->join('comprobantes_banco cp', 'cp.id = c.comprobante_id', 'left')->join('usuarios u', 'u.id = c.usuario_id', 'left');
        if (($a = Auth::alcance($usuario)) !== null) { // supervisor local: solo los cheques de pagos de su agencia
            $b->where('c.establecimiento_id', $a);
        }

        return $b;
    }

    /** filtros: ids (separados por coma), cuenta_bancaria_id, estado, por_imprimir, q */
    public function listar(array $f, int $limit, int $offset, array $usuario): array
    {
        $b = $this->consulta($usuario);
        if (! empty($f['ids'])) {
            $b->whereIn('c.id', array_filter(array_map('intval', explode(',', (string) $f['ids']))) ?: [0]);
        }
        if (! empty($f['cuenta_bancaria_id'])) {
            $b->where('c.cuenta_bancaria_id', (int) $f['cuenta_bancaria_id']);
        }
        if (! empty($f['estado'])) {
            $b->where('c.estado', $f['estado']);
        }
        if (! empty($f['por_imprimir'])) {
            $b->where(['c.estado' => 'EMITIDO', 'c.impresiones' => 0]);
        }
        if (! empty($f['q'])) {
            $b->groupStart()->like('c.numero', $f['q'])->orLike('c.beneficiario', $f['q'])->orLike('c.concepto', $f['q'])->orLike('cp.numero', $f['q'])->groupEnd();
        }
        $total = $b->countAllResults(false);

        return ['items' => $b->orderBy('c.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total];
    }

    /** Deja constancia de que se enviaron a imprimir. */
    public function marcarImpresos(array $ids, array $usuario): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (! $ids) {
            return 0;
        }
        $validos = array_column($this->consulta($usuario)->whereIn('c.id', $ids)->where('c.estado', 'EMITIDO')->get()->getResultArray(), 'id');
        if ($validos) {
            $this->db->table('cheques')->whereIn('id', $validos)->set('impresiones', 'impresiones + 1', false)->update(['impreso_at' => date('Y-m-d H:i:s')]);
        }

        return count($validos);
    }
}
