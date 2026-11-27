<?php

namespace App\Services;

use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/** Registro de instaladores externos: identificación, contacto, datos para el pago y documentos legales con su vigencia. */
class InstaladorService
{
    public const DOCUMENTOS = ['CONTRATO', 'CERTIFICACION', 'LICENCIA', 'SEGURO', 'IESS', 'PERMISO', 'ANTECEDENTES', 'OTRO'];

    /** campo => longitud máxima (opcionales) */
    private const CAMPOS = [
        'nombre_comercial' => 200, 'representante_legal' => 200, 'representante_identificacion' => 20, 'telefono_alterno' => 30, 'email' => 150,
        'direccion' => 300, 'ciudad' => 80, 'contacto_nombre' => 200, 'contacto_telefono' => 30, 'especialidades' => 300, 'cobertura' => 300,
        'banco' => 100, 'cuenta_tipo' => 20, 'cuenta_numero' => 30, 'observaciones' => 500,
    ];

    /** Días de anticipación con que se avisa que un documento está por vencer. */
    private const AVISO_DIAS = 30;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private static function texto($v, int $max): ?string
    {
        return mb_substr(trim((string) $v), 0, $max) ?: null;
    }

    private static function fecha($v, string $campo): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw self::error("{$campo}: fecha inválida.");
        }

        return $v;
    }

    /** Documentos del instalador que a esa fecha ya estarán vencidos. @return list<string> tipos */
    public static function vencidos(int $id, string $fecha): array
    {
        return array_column(db_connect()->table('instalador_documentos')->select('tipo')->distinct()->where('instalador_id', $id)->where('vence <', $fecha)->get()->getResultArray(), 'tipo');
    }

    public function obtener(int $id): array
    {
        $i = $this->db->table('instaladores')->where('id', $id)->get()->getRowArray();
        if (! $i) {
            throw self::error('Instalador no encontrado.', 404);
        }
        $i = (new AgendaService())->conHorario([$i])[0];
        $i['documentos'] = $this->db->table('instalador_documentos')->where('instalador_id', $id)->orderBy('tipo')->orderBy('vence', 'DESC')->get()->getResultArray();
        $i['ausencias']  = $this->db->table('instalador_ausencias')->where('instalador_id', $id)->where('hasta >=', date('Y-m-d 00:00:00'))->orderBy('desde')->get()->getResultArray();

        return $i;
    }

    public function directorio(string $q, bool $conInactivos): array
    {
        $hoy   = date('Y-m-d');
        $aviso = date('Y-m-d', strtotime('+' . self::AVISO_DIAS . ' days'));
        $b = $this->db->table('instaladores i')->select("i.id, i.identificacion, i.nombre, i.nombre_comercial, i.telefono, i.email, i.ciudad, i.especialidades, i.activo,
            (SELECT COUNT(*) FROM instalador_documentos d WHERE d.instalador_id = i.id) AS documentos,
            (SELECT COUNT(*) FROM instalador_documentos d WHERE d.instalador_id = i.id AND d.vence < '{$hoy}') AS vencidos,
            (SELECT COUNT(*) FROM instalador_documentos d WHERE d.instalador_id = i.id AND d.vence >= '{$hoy}' AND d.vence <= '{$aviso}') AS por_vencer", false);
        if (! $conInactivos) {
            $b->where('i.activo', 1);
        }
        if (($q = trim($q)) !== '') {
            $b->groupStart()->like('i.nombre', $q)->orLike('i.nombre_comercial', $q)->orLike('i.identificacion', $q)->orLike('i.especialidades', $q)->orLike('i.ciudad', $q)->groupEnd();
        }

        return $b->orderBy('i.activo', 'DESC')->orderBy('i.nombre')->limit(300)->get()->getResultArray();
    }

    /** Crea o actualiza la ficha y reemplaza su lista de documentos. */
    public function guardar(?int $id, array $in): array
    {
        $tipo  = (string) ($in['tipo_identificacion'] ?? '');
        $ident = trim((string) ($in['identificacion'] ?? ''));
        if (! in_array($tipo, ['04', '05', '06', '08'], true) || ($msg = Identificacion::validar($tipo, $ident))) {
            throw self::error($msg ?? 'Tipo de identificación no válido.');
        }
        $nombre   = self::texto($in['nombre'] ?? '', 300);
        $telefono = self::texto($in['telefono'] ?? '', 30);
        if (! $nombre) {
            throw self::error('Ingrese los nombres completos o la razón social.');
        }
        if (! $telefono) {
            throw self::error('Ingrese un teléfono de contacto.');
        }
        $fila = ['tipo_identificacion' => $tipo, 'identificacion' => $ident, 'nombre' => mb_strtoupper($nombre), 'telefono' => $telefono, 'activo' => (int) (bool) ($in['activo'] ?? 1), 'updated_at' => date('Y-m-d H:i:s')];
        foreach (self::CAMPOS as $campo => $max) {
            $fila[$campo] = self::texto($in[$campo] ?? '', $max);
        }
        if ($fila['email'] && ! filter_var($fila['email'], FILTER_VALIDATE_EMAIL)) {
            throw self::error('El correo no es válido.');
        }

        $documentos = [];
        foreach ((array) ($in['documentos'] ?? []) as $d) {
            if (! in_array($d['tipo'] ?? '', self::DOCUMENTOS, true)) {
                throw self::error('Seleccione el tipo de cada documento.');
            }
            $doc = ['tipo' => $d['tipo'], 'numero' => self::texto($d['numero'] ?? '', 60), 'entidad' => self::texto($d['entidad'] ?? '', 200),
                'emitido' => self::fecha($d['emitido'] ?? '', 'Fecha de emisión'), 'vence' => self::fecha($d['vence'] ?? '', 'Fecha de vencimiento'), 'detalle' => self::texto($d['detalle'] ?? '', 300)];
            if ($doc['emitido'] && $doc['vence'] && $doc['vence'] < $doc['emitido']) {
                throw self::error('Un documento vence antes de su emisión: revise las fechas.');
            }
            $documentos[] = $doc;
        }

        $this->db->transException(true)->transStart();
        try {
            if ($id) {
                if (! $this->db->query('SELECT id FROM instaladores WHERE id = ? FOR UPDATE', [$id])->getRowArray()) {
                    throw self::error('Instalador no encontrado.', 404);
                }
            }
            $otro = $this->db->table('instaladores')->where('identificacion', $ident);
            if ($id) {
                $otro->where('id !=', $id);
            }
            if ($otro->countAllResults()) {
                throw self::error('Ya existe un instalador con esa identificación.', 409);
            }
            if ($id && ! $fila['activo'] && $this->db->table('instalaciones i')->join('entregas e', 'e.id = i.entrega_id')->join('ventas v', 'v.id = e.venta_id')
                ->where(['i.instalador_id' => $id, 'i.estado' => 'PROGRAMADA', 'v.estado' => 'EMITIDA'])->countAllResults()) {
                throw self::error('Tiene instalaciones programadas: reprográmelas o cancélelas antes de desactivarlo.', 409);
            }
            if ($id) {
                $this->db->table('instaladores')->where('id', $id)->update($fila);
            } else {
                $this->db->table('instaladores')->insert($fila + ['created_at' => $fila['updated_at']]);
                $id = (int) $this->db->insertID();
            }
            $this->db->table('instalador_documentos')->where('instalador_id', $id)->delete();
            foreach ($documentos as $doc) {
                $this->db->table('instalador_documentos')->insert(['instalador_id' => $id] + $doc);
            }
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }
}
