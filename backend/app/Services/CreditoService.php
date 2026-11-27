<?php

namespace App\Services;

use App\Libraries\AutorizacionCredito;
use App\Libraries\Caja;
use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/** Crédito a clientes: cupo y plazo, cuentas por cobrar, cobros y retenciones recibidas. */
class CreditoService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    // ------------------------------------------------------------------ estado del crédito de un cliente
    /** @return array{activo: bool, limite: float, plazo_dias: int, bloqueado: bool, deuda: float, vencido: float, disponible: float, facturas_vencidas: int, dias_gracia: int} */
    public function estado(int $clienteId): array
    {
        $c = $this->db->table('clientes')->where('id', $clienteId)->get()->getRowArray();
        if (! $c) {
            throw self::error('Cliente no encontrado.', 404);
        }
        $gracia = (int) ($this->db->table('empresa')->select('credito_dias_gracia')->where('id', 1)->get()->getRowArray()['credito_dias_gracia'] ?? 0);
        $corte  = date('Y-m-d', strtotime("-{$gracia} days"));
        $r = $this->db->query("SELECT COALESCE(SUM(total - cobrado), 0) AS deuda,
                COALESCE(SUM(CASE WHEN vencimiento < ? THEN total - cobrado ELSE 0 END), 0) AS vencido,
                COALESCE(SUM(CASE WHEN vencimiento < ? THEN 1 ELSE 0 END), 0) AS n
            FROM cuentas_por_cobrar WHERE cliente_id = ? AND estado = 'PENDIENTE'", [$corte, $corte, $clienteId])->getRowArray();
        $deuda = round((float) $r['deuda'], 2);
        $limite = round((float) $c['limite_credito'], 2);

        return [
            'activo' => (int) $c['credito_activo'] === 1, 'limite' => $limite, 'plazo_dias' => (int) $c['plazo_credito_dias'], 'bloqueado' => (int) $c['credito_bloqueado'] === 1,
            'deuda' => $deuda, 'vencido' => round((float) $r['vencido'], 2), 'disponible' => max(0.0, round($limite - $deuda, 2)),
            'facturas_vencidas' => (int) $r['n'], 'dias_gracia' => $gracia,
        ];
    }

    /**
     * Valida una venta a crédito. Devuelve el id del supervisor que autorizó (o null si no hizo falta).
     * Si hay algo que impide el crédito y no hay autorización válida, lanza CreditoException (requiere autorización).
     */
    public function validarVenta(array $cliente, float $montoCredito, ?string $token, int $cajeroId): ?int
    {
        if ($cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('No se puede vender a crédito a consumidor final: identifique al cliente.');
        }
        $e = $this->estado((int) $cliente['id']);
        $motivos = [];
        if (! $e['activo']) {
            $motivos[] = 'el cliente no tiene crédito asignado';
        }
        if ($e['bloqueado']) {
            $motivos[] = 'el crédito del cliente está bloqueado';
        }
        if ($e['facturas_vencidas'] > 0) {
            $motivos[] = sprintf('tiene %d factura(s) vencida(s) por $%.2f', $e['facturas_vencidas'], $e['vencido']);
        }
        if ($montoCredito > $e['disponible'] + 0.001) {
            $motivos[] = sprintf('el crédito ($%.2f) excede el cupo disponible ($%.2f de $%.2f)', $montoCredito, $e['disponible'], $e['limite']);
        }
        if (! $motivos) {
            return null;
        }
        $aut = AutorizacionCredito::validar($token, (int) $cliente['id'], $cajeroId);
        if ($aut) {
            return $aut;
        }
        throw new CreditoException('No se puede vender a crédito: ' . implode('; ', $motivos) . '. Requiere autorización de un supervisor.');
    }

    /** Credencial de un supervisor/administrador para autorizar un crédito puntual. */
    public function autorizar(int $clienteId, string $usuario, string $clave, int $cajeroId): array
    {
        $u = $this->db->table('usuarios')->groupStart()->where('username', $usuario)->orWhere('email', $usuario)->groupEnd()->get()->getRowArray();
        if (! $u || ! $u['activo'] || ! password_verify($clave, $u['password_hash']) || ! \App\Libraries\Auth::tiene($u, 'admin', 'supervisor')) {
            throw self::error('Credenciales de supervisor no válidas.', 403);
        }
        if (! $this->db->table('clientes')->where('id', $clienteId)->countAllResults()) {
            throw self::error('Cliente no encontrado.', 404);
        }

        return AutorizacionCredito::emitir($clienteId, $cajeroId, (int) $u['id']) + ['autorizado_por' => $u['nombre']];
    }

    // ------------------------------------------------------------------ cuentas por cobrar
    /** Se llama dentro de la transacción de la venta. */
    public function crearCuenta(int $ventaId, int $clienteId, float $monto, int $plazoDias, ?int $autorizadoPor): void
    {
        $hoy = date('Y-m-d');
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('cuentas_por_cobrar')->insert([
            'venta_id' => $ventaId, 'cliente_id' => $clienteId, 'fecha' => $hoy, 'plazo_dias' => $plazoDias, 'vencimiento' => date('Y-m-d', strtotime("+{$plazoDias} days")),
            'total' => $monto, 'cobrado' => 0, 'estado' => 'PENDIENTE', 'autorizado_por' => $autorizadoPor, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
    }

    private function recalcular(int $cuentaId): void
    {
        $c = (float) $this->db->query("SELECT COALESCE(SUM(monto),0) s FROM cobros_cliente WHERE cuenta_id = ? AND estado = 'REGISTRADO'", [$cuentaId])->getRowArray()['s'];
        $t = $this->db->table('cuentas_por_cobrar')->select('total, cobrado_inicial')->where('id', $cuentaId)->get()->getRowArray();
        $c += (float) $t['cobrado_inicial']; // lo cobrado antes de la migración
        $pagada = round((float) $t['total'] - $c, 2) <= 0.004;
        $this->db->table('cuentas_por_cobrar')->where('id', $cuentaId)->update(['cobrado' => round($c, 2), 'estado' => $pagada ? 'PAGADA' : 'PENDIENTE', 'updated_at' => date('Y-m-d H:i:s')]);
    }

    /** Una nota de crédito sobre una factura a crédito reduce su saldo (hasta el saldo pendiente). */
    public function aplicarNotaCredito(int $ventaId, int $notaId, float $importe, int $usuarioId): void
    {
        $cta = $this->db->query("SELECT * FROM cuentas_por_cobrar WHERE venta_id = ? AND estado <> 'ANULADA' FOR UPDATE", [$ventaId])->getRowArray();
        if (! $cta) {
            return;
        }
        $aplica = round(min($importe, (float) $cta['total'] - (float) $cta['cobrado']), 2);
        if ($aplica <= 0) {
            return;
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('cobros_cliente')->insert([
            'cuenta_id' => $cta['id'], 'cliente_id' => $cta['cliente_id'], 'tipo' => 'NOTA_CREDITO', 'fecha' => date('Y-m-d'), 'monto' => $aplica, 'nota_credito_id' => $notaId,
            'observaciones' => 'Nota de crédito', 'establecimiento_id' => InventarioService::establecimientoDe($this->db->table('usuarios')->where('id', $usuarioId)->get()->getRowArray() ?? ['id' => $usuarioId]), 'usuario_id' => $usuarioId, 'estado' => 'REGISTRADO', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $this->recalcular((int) $cta['id']);
    }

    /**
     * Cobro único repartido entre las cuentas pendientes del cliente (las que vencen primero, o las indicadas).
     *
     * @param array $in monto, forma_pago_codigo, fecha?, referencia?, observaciones?, cuenta_ids?
     */
    public function cobrar(int $clienteId, array $in, array $usuario): array
    {
        $monto = round((float) ($in['monto'] ?? 0), 2);
        if ($monto <= 0) {
            throw self::error('El monto del cobro debe ser mayor a cero.');
        }
        if (empty($in['forma_pago_codigo'])) {
            throw self::error('Seleccione la forma de cobro.');
        }
        // Mismas reglas y datos que un pago del punto de venta (documento bancario, tarjeta); un cobro nunca se registra «a crédito»
        $d = (new VentaService())->validarPagoSuelto($in);
        $forma = $d['forma'];
        $codigo = $forma['codigo'];
        $detalle = ($d['documento'] ?? []) + ($d['tarjeta'] ?? []);
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! strtotime($fecha) || $fecha > date('Y-m-d')) {
            throw self::error('La fecha del cobro no puede ser futura.');
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($in['cuenta_ids'] ?? []))));
        $empresa = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();

        $this->db->transException(true)->transStart();
        try {
            // Todo cobro (efectivo, transferencia, tarjeta…) entra al cuadre de la caja abierta del usuario
            $sesion = Caja::sesion($usuario);
            if (! $sesion) {
                throw self::error(Caja::usa() ? 'Debe abrir la caja antes de recibir cobros.' : 'Seleccione la agencia donde va a operar.', 409);
            }
            $sql = "SELECT cpc.*, COALESCE(v.numero, cpc.numero_documento) AS numero, COALESCE(v.importe_total, cpc.total_original, cpc.total) AS total_factura FROM cuentas_por_cobrar cpc LEFT JOIN ventas v ON v.id = cpc.venta_id
                     WHERE cpc.cliente_id = ? AND cpc.estado = 'PENDIENTE'" . ($ids ? ' AND cpc.id IN (' . implode(',', $ids) . ')' : '') . ' ORDER BY cpc.vencimiento, cpc.id FOR UPDATE';
            $cuentas = $this->db->query($sql, [$clienteId])->getResultArray();
            $restante = $monto;
            $primerId = null;
            $lote = 'L' . strtoupper(bin2hex(random_bytes(5)));
            $aplicados = [];
            $ahora = date('Y-m-d H:i:s');
            $umbral = (float) ($empresa['monto_sistema_financiero'] ?? 500);
            foreach ($cuentas as $c) {
                if ($restante <= 0.004) {
                    break;
                }
                // Regla del sistema financiero: facturas de monto alto no se cobran en efectivo
                if ((int) ($empresa['credito_exigir_sistema_financiero'] ?? 1) === 1 && $umbral > 0 && (float) $c['total_factura'] >= $umbral && ! $forma['sistema_financiero']) {
                    throw self::error(sprintf('La factura %s es de $%.2f o más: el cobro debe hacerse por el sistema financiero (transferencia, depósito u otra forma bancaria), no en «%s».', $c['numero'], $umbral, $forma['nombre']));
                }
                $saldo = round((float) $c['total'] - (float) $c['cobrado'], 2);
                $x = round(min($saldo, $restante), 2);
                $this->db->table('cobros_cliente')->insert([
                    'cuenta_id' => $c['id'], 'cliente_id' => $clienteId, 'lote' => $lote, 'tipo' => 'COBRO', 'fecha' => date('Y-m-d', strtotime($fecha)), 'monto' => $x,
                    'forma_pago_codigo' => $codigo, 'referencia' => mb_substr(trim((string) ($in['referencia'] ?? '')), 0, 100) ?: null,
                    'observaciones' => mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null, 'sesion_caja_id' => $sesion['id'] ?? null, 'establecimiento_id' => InventarioService::establecimientoDeSesion($sesion, $usuario),
                    'usuario_id' => $usuario['id'], 'estado' => 'REGISTRADO', 'created_at' => $ahora, 'updated_at' => $ahora,
                ] + $detalle);
                $primerId ??= (int) $this->db->insertID();
                $this->recalcular((int) $c['id']);
                $aplicados[] = ['cuenta_id' => (int) $c['id'], 'factura' => $c['numero'], 'monto' => $x];
                $restante = round($restante - $x, 2);
            }
            if (! $cuentas) {
                throw self::error('El cliente no tiene cuentas pendientes.');
            }
            if ($restante > 0.004) {
                throw self::error(sprintf('El cobro ($%.2f) supera lo que el cliente adeuda ($%.2f).', $monto, $monto - $restante));
            }
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['lote' => $lote, 'id' => $primerId, 'monto' => $monto, 'aplicados' => $aplicados];
    }

    /** Retención en la fuente emitida por el cliente: se registra como pago de la factura (no es efectivo ni toca caja). */
    public function registrarRetencion(int $cuentaId, array $in, array $usuario): array
    {
        $numero = trim((string) ($in['numero'] ?? ''));
        if (! preg_match('/^\d{3}-\d{3}-\d{9}$/', $numero)) {
            throw self::error('El número de la retención debe tener el formato 001-001-000000123.');
        }
        $aut = trim((string) ($in['autorizacion'] ?? ''));
        if ($aut !== '' && ! preg_match('/^\d{10}$|^\d{37}$|^\d{49}$/', $aut)) {
            throw self::error('La autorización debe tener 10, 37 o 49 dígitos.');
        }
        $renta = round(max(0, (float) ($in['valor_renta'] ?? 0)), 2);
        $iva   = round(max(0, (float) ($in['valor_iva'] ?? 0)), 2);
        $monto = round($renta + $iva, 2);
        if ($monto <= 0) {
            throw self::error('Ingrese el valor retenido de renta y/o IVA.');
        }
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! strtotime($fecha) || $fecha > date('Y-m-d')) {
            throw self::error('La fecha de la retención no puede ser futura.');
        }

        $this->db->transException(true)->transStart();
        try {
            $c = $this->db->query("SELECT * FROM cuentas_por_cobrar WHERE id = ? FOR UPDATE", [$cuentaId])->getRowArray();
            if (! $c || $c['estado'] === 'ANULADA') {
                throw self::error('Cuenta por cobrar no encontrada.', 404);
            }
            $saldo = round((float) $c['total'] - (float) $c['cobrado'], 2);
            if ($monto > $saldo + 0.001) {
                throw self::error(sprintf('La retención ($%.2f) supera el saldo de la factura ($%.2f).', $monto, $saldo));
            }
            if ($this->db->table('cobros_cliente')->where(['cliente_id' => $c['cliente_id'], 'tipo' => 'RETENCION', 'ret_numero' => $numero, 'estado' => 'REGISTRADO'])->countAllResults()) {
                throw self::error('Esa retención ya está registrada.', 409);
            }
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('cobros_cliente')->insert([
                'cuenta_id' => $cuentaId, 'cliente_id' => $c['cliente_id'], 'tipo' => 'RETENCION', 'fecha' => date('Y-m-d', strtotime($fecha)), 'monto' => $monto,
                'ret_numero' => $numero, 'ret_autorizacion' => $aut ?: null, 'ret_renta' => $renta, 'ret_iva' => $iva,
                'observaciones' => 'Retención recibida', 'establecimiento_id' => InventarioService::establecimientoDe($usuario), 'usuario_id' => $usuario['id'], 'estado' => 'REGISTRADO', 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $id = (int) $this->db->insertID();
            $this->recalcular($cuentaId);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['id' => $id, 'monto' => $monto];
    }

    /** Anula un cobro (todo su lote) o una retención registrada. Las notas de crédito aplicadas no se anulan aquí. */
    public function anularCobro(int $cobroId, array $usuario): array
    {
        $c = $this->db->table('cobros_cliente')->where('id', $cobroId)->get()->getRowArray();
        if (! $c) {
            throw self::error('Cobro no encontrado.', 404);
        }
        if ($c['tipo'] === 'NOTA_CREDITO') {
            throw self::error('Un descuento por nota de crédito no se anula desde aquí.');
        }
        if ($c['estado'] === 'ANULADO') {
            throw self::error('El cobro ya está anulado.', 409);
        }
        $this->db->transException(true)->transStart();
        try {
            $filas = $c['lote'] ? $this->db->query('SELECT * FROM cobros_cliente WHERE lote = ? FOR UPDATE', [$c['lote']])->getResultArray() : [$c];
            foreach ($filas as $f) {
                $this->db->table('cobros_cliente')->where('id', $f['id'])->update(['estado' => 'ANULADO', 'updated_at' => date('Y-m-d H:i:s')]);
                $this->recalcular((int) $f['cuenta_id']);
            }
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['anulados' => count($filas)];
    }
}
