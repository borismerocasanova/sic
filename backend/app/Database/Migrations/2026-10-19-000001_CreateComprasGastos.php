<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Facturas de proveedores y sus transacciones.
 *  - documentos_proveedor: la factura del proveedor (una sola tabla). Estados: DISPONIBLE (sin usar / liberada), APLICADO (en uso por
 *    una transacción), REEMPLAZADO (sustituida por otra, con historial) y ANULADO.
 *  - transacciones_proveedor: el hecho económico: COMPRA (ingreso de mercadería al inventario) o GASTO. Una factura sirve a una sola
 *    transacción a la vez. La cuenta por pagar y los pagos pertenecen a la transacción, no a la factura: reemplazar la factura no mueve los pagos.
 */
class CreateComprasGastos extends Migration
{
    private function ts(): array
    {
        return ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
    }

    public function up(): void
    {
        // ---- Proveedores
        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo_identificacion' => ['type' => 'CHAR', 'constraint' => 2],
            'identificacion'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'razon_social'        => ['type' => 'VARCHAR', 'constraint' => 300],
            'nombre_comercial'    => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'direccion'           => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'email'               => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'telefono'            => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'plazo_dias'          => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0, 'comment' => 'Plazo de pago habitual'],
            'activo'              => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->ts(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('identificacion');
        $this->forge->createTable('proveedores');

        // ---- Categorías de gasto
        $this->forge->addField([
            'id'     => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 100],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('nombre');
        $this->forge->createTable('categorias_gasto');
        foreach (['Servicios básicos', 'Arriendo', 'Transporte y fletes', 'Suministros y útiles', 'Mantenimiento y reparaciones', 'Publicidad', 'Honorarios profesionales', 'Combustible', 'Impuestos y tasas', 'Otros gastos'] as $n) {
            $this->db->table('categorias_gasto')->insert(['nombre' => $n, 'activo' => 1]);
        }

        // ---- Factura del proveedor
        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'proveedor_id'        => ['type' => 'INT', 'unsigned' => true],
            'tipo_documento'      => ['type' => 'CHAR', 'constraint' => 2, 'default' => '01', 'comment' => '01 factura, 02 nota de venta, 03 liquidación de compra, 99 otro'],
            'numero'              => ['type' => 'VARCHAR', 'constraint' => 17],
            'clave_acceso'        => ['type' => 'CHAR', 'constraint' => 49, 'null' => true],
            'numero_autorizacion' => ['type' => 'VARCHAR', 'constraint' => 49, 'null' => true],
            'fecha_emision'       => ['type' => 'DATE'],
            'total_sin_impuestos' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'total_descuento'     => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'total_iva'           => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'importe_total'       => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'estado'              => ['type' => 'ENUM', 'constraint' => ['DISPONIBLE', 'APLICADO', 'REEMPLAZADO', 'ANULADO'], 'default' => 'DISPONIBLE'],
            'reemplaza_a_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'motivo'              => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'origen'              => ['type' => 'ENUM', 'constraint' => ['MANUAL', 'XML'], 'default' => 'MANUAL'],
            'xml_origen'          => ['type' => 'LONGTEXT', 'null' => true],
            'usuario_id'          => ['type' => 'INT', 'unsigned' => true],
            ...$this->ts(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('proveedor_id');
        $this->forge->addKey('clave_acceso');
        $this->forge->addKey('estado');
        $this->forge->addForeignKey('proveedor_id', 'proveedores', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('documentos_proveedor');
        // Un mismo número de un proveedor solo puede estar vigente una vez (los reemplazados/anulados quedan como historial)
        $this->db->query("ALTER TABLE documentos_proveedor
            ADD COLUMN numero_vigente VARCHAR(17) GENERATED ALWAYS AS (IF(estado IN ('DISPONIBLE','APLICADO'), numero, NULL)) STORED,
            ADD UNIQUE KEY uq_doc_vigente (proveedor_id, tipo_documento, numero_vigente)");

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'documento_id'      => ['type' => 'INT', 'unsigned' => true],
            'codigo'            => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'descripcion'       => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'          => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'precio_unitario'   => ['type' => 'DECIMAL', 'constraint' => '14,6'],
            'descuento'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'base_imponible'    => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'codigo_impuesto'   => ['type' => 'CHAR', 'constraint' => 1, 'default' => '2'],
            'codigo_porcentaje' => ['type' => 'VARCHAR', 'constraint' => 4],
            'tarifa'            => ['type' => 'DECIMAL', 'constraint' => '5,2'],
            'valor_iva'         => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('documento_id', 'documentos_proveedor', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('documento_proveedor_lineas');

        // ---- Transacción (compra / gasto)
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo'               => ['type' => 'ENUM', 'constraint' => ['COMPRA', 'GASTO']],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'proveedor_id'       => ['type' => 'INT', 'unsigned' => true],
            'documento_id'       => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Factura vigente de la transacción'],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'categoria_gasto_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'concepto'           => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'fecha'              => ['type' => 'DATE'],
            'vencimiento'        => ['type' => 'DATE', 'null' => true],
            'total_sin_impuestos' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'total_iva'          => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'importe_total'      => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'pagado'             => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'retenido'           => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['REGISTRADA', 'ANULADA'], 'default' => 'REGISTRADA'],
            'motivo_anulacion'   => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true],
            ...$this->ts(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['tipo', 'estado']);
        $this->forge->addKey('proveedor_id');
        $this->forge->addKey('fecha');
        $this->forge->addForeignKey('proveedor_id', 'proveedores', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('documento_id', 'documentos_proveedor', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('establecimiento_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('categoria_gasto_id', 'categorias_gasto', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('transacciones_proveedor');

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'transaccion_id' => ['type' => 'INT', 'unsigned' => true],
            'producto_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'descripcion'    => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'       => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'costo_unitario' => ['type' => 'DECIMAL', 'constraint' => '14,6', 'comment' => 'Base sin IVA / cantidad (neto de descuento)'],
            'base_imponible' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'tarifa'         => ['type' => 'DECIMAL', 'constraint' => '5,2'],
            'valor_iva'      => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('transaccion_id', 'transacciones_proveedor', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('transaccion_proveedor_lineas');

        // ---- Pagos de la cuenta por pagar
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'transaccion_id'    => ['type' => 'INT', 'unsigned' => true],
            'fecha'             => ['type' => 'DATE'],
            'monto'             => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'forma_pago_codigo' => ['type' => 'CHAR', 'constraint' => 2],
            'referencia'        => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            ...$this->ts(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('transaccion_id');
        $this->forge->addForeignKey('transaccion_id', 'transacciones_proveedor', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('pagos_proveedor');

        // ---- Historial de la transacción y de su factura
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'transaccion_id' => ['type' => 'INT', 'unsigned' => true],
            'documento_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'accion'         => ['type' => 'VARCHAR', 'constraint' => 30],
            'detalle'        => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'usuario_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('transaccion_id');
        $this->forge->addKey('documento_id');
        $this->forge->createTable('transaccion_eventos');
    }

    public function down(): void
    {
        foreach (['transaccion_eventos', 'pagos_proveedor', 'transaccion_proveedor_lineas', 'transacciones_proveedor', 'documento_proveedor_lineas', 'documentos_proveedor', 'categorias_gasto', 'proveedores'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
