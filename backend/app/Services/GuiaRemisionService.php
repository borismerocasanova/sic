<?php

namespace App\Services;

use App\Libraries\Sri\ClaveAcceso;
use App\Libraries\Sri\GuiaRemisionXml;
use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/** Guías de remisión electrónicas: traslado de mercadería con o sin factura de sustento. */
class GuiaRemisionService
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

    /** Datos para precargar el formulario a partir de una factura emitida. */
    public function desdeFactura(int $ventaId, array $usuario): array
    {
        $v = $this->db->table('ventas v')->select('v.*, c.tipo_identificacion, c.identificacion, c.razon_social, c.direccion')->join('clientes c', 'c.id = v.cliente_id')->where('v.id', $ventaId)->get()->getRowArray();
        if (! $v || (\App\Libraries\Auth::limitadoAPropias($usuario, 'cajero') && (int) $v['usuario_id'] !== (int) $usuario['id'])) {
            throw self::error('Factura no encontrada.', 404);
        }
        if ($v['tipo_comprobante'] === VentaService::TIPO_NOTA_VENTA) {
            throw self::error('La guía de remisión se emite sobre facturas: una nota de venta no es documento de sustento.', 409);
        }
        $ce  = $this->db->table('comprobantes_electronicos')->where('venta_id', $ventaId)->get()->getRowArray() ?? [];
        $est = $this->establecimiento($usuario);
        $guiadas = $this->cantidadesGuiadas($ventaId);

        return [
            'venta_id' => (int) $v['id'], 'dir_partida' => $est['direccion'] ?? '', 'motivo_traslado' => 'Venta',
            'destinatario' => ['identificacion' => $v['identificacion'], 'razon_social' => $v['razon_social'], 'direccion' => $v['direccion'] ?? ''],
            'doc_sustento' => ['numero' => $v['numero'], 'fecha' => substr($v['fecha_emision'], 0, 10), 'autorizacion' => $ce['numero_autorizacion'] ?? ($ce['clave_acceso'] ?? null)],
            'lineas' => array_map(function ($d) use ($guiadas) {
                $vend  = (float) $d['cantidad'];
                $guiada = $guiadas[(int) $d['producto_id']] ?? 0.0;

                return ['producto_id' => (int) $d['producto_id'], 'codigo' => $d['codigo'], 'descripcion' => $d['descripcion'], 'vendida' => $vend, 'guiada' => $guiada,
                    'disponible' => max(0.0, round($vend - $guiada, 4)), 'cantidad' => max(0.0, round($vend - $guiada, 4))];
            }, $this->db->table('venta_detalles')->where('venta_id', $ventaId)->orderBy('id')->get()->getResultArray()),
        ];
    }

    /** Cantidad ya enviada por producto en las guías vigentes de una factura: [producto_id => cantidad]. */
    private function cantidadesGuiadas(int $ventaId): array
    {
        $o = [];
        foreach ($this->db->query("SELECT d.producto_id, SUM(d.cantidad) c FROM guia_remision_detalles d JOIN guias_remision g ON g.id = d.guia_id
            WHERE g.venta_id = ? AND g.estado = 'EMITIDA' AND d.producto_id IS NOT NULL GROUP BY d.producto_id", [$ventaId])->getResultArray() as $r) {
            $o[(int) $r['producto_id']] = (float) $r['c'];
        }

        return $o;
    }

    private function establecimiento(array $usuario): array
    {
        return $this->db->table('establecimientos')->where('id', InventarioService::establecimientoDe($usuario))->get()->getRowArray() ?? [];
    }

    /**
     * @param array $in venta_id?, dir_partida, motivo_traslado, ruta?, cod_estab_destino?, fecha_ini_transporte, fecha_fin_transporte, placa,
     *                  transportista{tipo_identificacion, identificacion, razon_social} | transportista_id, destinatario{identificacion, razon_social, direccion},
     *                  doc_sustento?{numero, fecha, autorizacion}, lineas[{producto_id?, codigo, descripcion, cantidad}]
     */
    public function emitir(array $in, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $id = $this->persistir($in, $usuario);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    /** Crea la guía dentro de una transacción que ya abrió quien llama (p. ej. el envío de una transferencia). Devuelve el id. */
    public function emitirEnTransaccion(array $in, array $usuario): int
    {
        return $this->persistir($in, $usuario);
    }

    private function persistir(array $in, array $usuario): int
    {
        $emp = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
        if (! $emp || ! Identificacion::rucValido($emp['ruc'])) {
            throw self::error('Configure los datos de la empresa antes de emitir comprobantes.', 409);
        }
        $txt = static fn ($v, int $max) => mb_substr(trim((string) $v), 0, $max);

        // --- Transportista
        $t = $in['transportista'] ?? [];
        $transportistaId = null;
        if (! empty($in['transportista_id'])) { // si el id no existe, se usan los datos enviados
            $g = $this->db->table('transportistas')->where('id', (int) $in['transportista_id'])->get()->getRowArray();
            if ($g) {
                $t = $g;
                $transportistaId = (int) $g['id'];
            }
        }
        $tTipo = (string) ($t['tipo_identificacion'] ?? '');
        $tId   = trim((string) ($t['identificacion'] ?? ''));
        if (! in_array($tTipo, ['04', '05', '06', '08'], true) || ($msg = Identificacion::validar($tTipo, $tId))) {
            throw self::error('Transportista: ' . ($msg ?? 'seleccione el tipo de identificación (RUC, cédula, pasaporte o exterior).'));
        }
        $tNombre = $txt($t['razon_social'] ?? '', 300);
        if ($tNombre === '') {
            throw self::error('Transportista: la razón social o nombre es obligatorio.');
        }
        $placa = strtoupper($txt($in['placa'] ?? ($t['placa'] ?? ''), 20));
        if ($placa === '') {
            throw self::error('Ingrese la placa del vehículo.');
        }

        // --- Fechas
        $hoy  = date('Y-m-d');
        $fIni = (string) ($in['fecha_ini_transporte'] ?? $hoy);
        $fFin = (string) ($in['fecha_fin_transporte'] ?? $fIni);
        foreach ([$fIni, $fFin] as $f) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || ! strtotime($f)) {
                throw self::error('Fechas de transporte inválidas.');
            }
        }
        if ($fIni < $hoy) {
            throw self::error('La fecha de inicio del transporte no puede ser anterior a la fecha de emisión (hoy).');
        }
        if ($fFin < $fIni) {
            throw self::error('La fecha de fin del transporte no puede ser anterior a la de inicio.');
        }

        // --- Textos obligatorios
        $partida = $txt($in['dir_partida'] ?? '', 300);
        $motivo  = $txt($in['motivo_traslado'] ?? '', 300);
        $d       = $in['destinatario'] ?? [];
        $dId     = $txt($d['identificacion'] ?? '', 20);
        $dNom    = $txt($d['razon_social'] ?? '', 300);
        $dDir    = $txt($d['direccion'] ?? '', 300);
        foreach (['La dirección de partida' => $partida, 'El motivo del traslado' => $motivo, 'La identificación del destinatario' => $dId, 'El nombre del destinatario' => $dNom, 'La dirección de destino' => $dDir] as $n => $v) {
            if ($v === '') {
                throw self::error("{$n} es obligatoria.");
            }
        }

        // --- Detalle
        $lineas = [];
        foreach ((array) ($in['lineas'] ?? []) as $i => $l) {
            $desc = $txt($l['descripcion'] ?? '', 300);
            $cant = round((float) ($l['cantidad'] ?? 0), 4);
            if ($desc === '' || $cant <= 0) {
                throw self::error('Línea ' . ($i + 1) . ': descripción y cantidad mayor a cero son obligatorias.');
            }
            $lineas[] = ['producto_id' => ! empty($l['producto_id']) ? (int) $l['producto_id'] : null, 'codigo' => $txt($l['codigo'] ?? '', 25) ?: 'S/C', 'descripcion' => $desc, 'cantidad' => $cant];
        }
        if (! $lineas) {
            throw self::error('La guía no tiene productos.');
        }

        // --- Documento de sustento (factura)
        $ventaId = ! empty($in['venta_id']) ? (int) $in['venta_id'] : null;
        $sust = ['numero' => null, 'fecha' => null, 'autorizacion' => null];
        if ($ventaId) {
            $v = $this->db->table('ventas')->where('id', $ventaId)->get()->getRowArray();
            if (! $v || (\App\Libraries\Auth::limitadoAPropias($usuario, 'cajero') && (int) $v['usuario_id'] !== (int) $usuario['id'])) {
                throw self::error('Factura no encontrada.', 404);
            }
            if ($v['estado'] !== 'EMITIDA') {
                throw self::error('La factura está anulada.');
            }
            $ce = $this->db->table('comprobantes_electronicos')->where('venta_id', $ventaId)->get()->getRowArray() ?? [];
            $sust = ['numero' => $v['numero'], 'fecha' => substr($v['fecha_emision'], 0, 10), 'autorizacion' => $ce['numero_autorizacion'] ?? ($ce['clave_acceso'] ?? null)];

            // Solo se puede trasladar lo vendido en la factura y que aún no viajó en otra guía vigente
            $vendidas = [];
            foreach ($this->db->table('venta_detalles')->where('venta_id', $ventaId)->get()->getResultArray() as $d) {
                $vendidas[(int) $d['producto_id']] = ($vendidas[(int) $d['producto_id']] ?? 0) + (float) $d['cantidad'];
            }
            $guiadas = $this->cantidadesGuiadas($ventaId);
            $pedido  = [];
            foreach ($lineas as $l) {
                if (! $l['producto_id'] || ! isset($vendidas[$l['producto_id']])) {
                    throw self::error("«{$l['descripcion']}» no pertenece a la factura {$v['numero']}.");
                }
                $pedido[$l['producto_id']] = ($pedido[$l['producto_id']] ?? 0) + $l['cantidad'];
            }
            foreach ($pedido as $pid => $cant) {
                $disp = round($vendidas[$pid] - ($guiadas[$pid] ?? 0), 4);
                if ($cant > $disp + 0.00005) {
                    $nombre = array_values(array_filter($lineas, fn ($l) => $l['producto_id'] === $pid))[0]['descripcion'];
                    throw self::error("«{$nombre}»: solo quedan {$disp} por enviar de esta factura (vendidas {$vendidas[$pid]}, ya enviadas " . ($guiadas[$pid] ?? 0) . ').');
                }
            }
        } elseif (! empty($in['doc_sustento']['numero'])) {
            $ds = $in['doc_sustento'];
            if (! preg_match('/^\d{3}-\d{3}-\d{9}$/', (string) $ds['numero'])) {
                throw self::error('El número del documento de sustento debe tener el formato 001-001-000000123.');
            }
            $sust = ['numero' => $ds['numero'], 'fecha' => $ds['fecha'] ?? null, 'autorizacion' => $txt($ds['autorizacion'] ?? '', 49) ?: null];
        }
        $codDestino = $txt($in['cod_estab_destino'] ?? '', 3);
        if ($codDestino !== '' && ! preg_match('/^\d{3}$/', $codDestino)) {
            throw self::error('El código del establecimiento de destino tiene 3 dígitos.');
        }

        // --- Punto de emisión y secuencial
        $estId = ! empty($in['establecimiento_id']) ? (int) $in['establecimiento_id'] : InventarioService::establecimientoDe($usuario); // traslados: el origen de la transferencia
        $punto = null;
        if (! empty($usuario['punto_emision_id'])) {
            $punto = $this->db->table('puntos_emision')->where(['id' => $usuario['punto_emision_id'], 'establecimiento_id' => $estId, 'activo' => 1])->get()->getRowArray();
        }
        $punto ??= $this->db->table('puntos_emision')->where(['establecimiento_id' => $estId, 'activo' => 1])->orderBy('codigo')->get()->getRowArray();
        if (! $punto) {
            throw self::error('La agencia no tiene un punto de emisión activo.', 409);
        }
        $est = $this->db->table('establecimientos')->where('id', $punto['establecimiento_id'])->get()->getRowArray();
        $sec = $this->db->query('SELECT id, ultimo FROM secuenciales WHERE punto_emision_id = ? AND tipo_comprobante = ? FOR UPDATE', [$punto['id'], GuiaRemisionXml::TIPO])->getRowArray();
        if (! $sec) {
            $this->db->table('secuenciales')->insert(['punto_emision_id' => $punto['id'], 'tipo_comprobante' => GuiaRemisionXml::TIPO, 'ultimo' => 0]);
            $sec = ['id' => $this->db->insertID(), 'ultimo' => 0];
        }
        $nuevo = (int) $sec['ultimo'] + 1;
        $this->db->table('secuenciales')->where('id', $sec['id'])->update(['ultimo' => $nuevo]);
        $secuencial = str_pad((string) $nuevo, 9, '0', STR_PAD_LEFT);
        $ahora = date('Y-m-d H:i:s');

        $cab = [
            'venta_id' => $ventaId, 'transferencia_id' => ! empty($in['transferencia_id']) ? (int) $in['transferencia_id'] : null, 'usuario_id' => $usuario['id'], 'punto_emision_id' => (int) $punto['id'], 'establecimiento' => $est['codigo'], 'punto_emision' => $punto['codigo'],
            'secuencial' => $secuencial, 'numero' => "{$est['codigo']}-{$punto['codigo']}-{$secuencial}", 'fecha_emision' => $ahora, 'dir_partida' => $partida,
            'transportista_id' => $transportistaId,
            'transp_tipo_identificacion' => $tTipo, 'transp_identificacion' => $tId, 'transp_razon_social' => $tNombre, 'placa' => $placa,
            'fecha_ini_transporte' => $fIni, 'fecha_fin_transporte' => $fFin, 'motivo_traslado' => $motivo, 'ruta' => $txt($in['ruta'] ?? '', 300) ?: null,
            'dest_identificacion' => $dId, 'dest_razon_social' => $dNom, 'dest_direccion' => $dDir, 'cod_estab_destino' => $codDestino ?: null,
            'doc_sustento_numero' => $sust['numero'], 'doc_sustento_fecha' => $sust['fecha'], 'doc_sustento_autorizacion' => $sust['autorizacion'],
            'estado' => 'EMITIDA', 'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        $this->db->table('guias_remision')->insert($cab);
        $gid = (int) $this->db->insertID();
        foreach ($lineas as $l) {
            $this->db->table('guia_remision_detalles')->insert(['guia_id' => $gid] + $l);
        }

        $clave = ClaveAcceso::generar(new \DateTimeImmutable($ahora), GuiaRemisionXml::TIPO, $emp['ruc'], (int) $emp['ambiente'], $est['codigo'], $punto['codigo'], $secuencial, (int) $emp['tipo_emision']);
        $xml = (new GuiaRemisionXml())->generar($emp, $cab + ['dir_establecimiento' => (string) ($est['direccion'] ?: $emp['direccion_matriz'])], $lineas, $clave, $est['nombre_comercial'] ?? null);
        $this->db->table('comprobantes_electronicos')->insert([
            'venta_id' => null, 'tipo_comprobante' => GuiaRemisionXml::TIPO, 'guia_remision_id' => $gid, 'clave_acceso' => $clave, 'ambiente' => $emp['ambiente'],
            'estado' => 'PENDIENTE', 'xml_generado' => $xml, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return $gid;
    }

    /** Anula la guía en el sistema; si ya fue autorizada por el SRI debe anularse también en su portal. */
    public function anular(int $id, string $motivo): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw self::error('Indique el motivo.');
        }
        $g = $this->db->table('guias_remision')->where('id', $id)->get()->getRowArray();
        if (! $g) {
            throw self::error('Guía no encontrada.', 404);
        }
        if ($g['estado'] === 'ANULADA') {
            throw self::error('La guía ya está anulada.', 409);
        }
        $this->db->table('guias_remision')->where('id', $id)->update(['estado' => 'ANULADA', 'motivo_anulacion' => mb_substr($motivo, 0, 300), 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->obtener($id);
    }

    public function obtener(int $id): ?array
    {
        $g = $this->db->table('guias_remision g')->select('g.*, ce.id AS comprobante_id, ce.estado AS estado_sri, ce.clave_acceso, ce.numero_autorizacion, ce.mensajes, v.numero AS factura')
            ->join('comprobantes_electronicos ce', 'ce.guia_remision_id = g.id', 'left')->join('ventas v', 'v.id = g.venta_id', 'left')->where('g.id', $id)->get()->getRowArray();
        if (! $g) {
            return null;
        }
        $g['detalles']       = $this->db->table('guia_remision_detalles')->where('guia_id', $id)->orderBy('id')->get()->getResultArray();
        $g['anular_en_sri']  = $g['estado'] === 'ANULADA' && $g['estado_sri'] === 'AUTORIZADO';

        return $g;
    }
}
