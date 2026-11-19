<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Contabilidad básica: plan de cuentas, períodos, asientos, centros de costo, parámetros de contabilización y conciliación bancaria. */
class CreateContabilidad extends Migration
{
    /** [codigo, nombre, tipo, acepta_movimiento, es_banco] */
    private const PLAN = [
        ['1', 'ACTIVO', 'ACTIVO', 0], ['1.1', 'Activo corriente', 'ACTIVO', 0],
        ['1.1.01', 'Efectivo y equivalentes', 'ACTIVO', 0], ['1.1.01.01', 'Caja general', 'ACTIVO', 1], ['1.1.01.02', 'Bancos', 'ACTIVO', 1, 1],
        ['1.1.02', 'Cuentas por cobrar', 'ACTIVO', 0], ['1.1.02.01', 'Clientes', 'ACTIVO', 1], ['1.1.02.02', 'Tarjetas de crédito por cobrar', 'ACTIVO', 1], ['1.1.02.03', 'Otras cuentas por cobrar', 'ACTIVO', 1],
        ['1.1.03', 'Inventarios', 'ACTIVO', 0], ['1.1.03.01', 'Inventario de mercaderías', 'ACTIVO', 1],
        ['1.1.04', 'Impuestos a favor', 'ACTIVO', 0], ['1.1.04.01', 'Crédito tributario IVA', 'ACTIVO', 1], ['1.1.04.02', 'Retenciones de IVA recibidas', 'ACTIVO', 1], ['1.1.04.03', 'Retenciones de renta recibidas', 'ACTIVO', 1],
        ['1.2', 'Activo no corriente', 'ACTIVO', 0], ['1.2.01', 'Propiedad, planta y equipo', 'ACTIVO', 0], ['1.2.01.01', 'Muebles, equipos y vehículos', 'ACTIVO', 1], ['1.2.01.02', '(-) Depreciación acumulada', 'ACTIVO', 1],
        ['2', 'PASIVO', 'PASIVO', 0], ['2.1', 'Pasivo corriente', 'PASIVO', 0],
        ['2.1.01', 'Cuentas por pagar', 'PASIVO', 0], ['2.1.01.01', 'Proveedores', 'PASIVO', 1], ['2.1.01.02', 'Anticipos de clientes', 'PASIVO', 1], ['2.1.01.03', 'Otras cuentas por pagar', 'PASIVO', 1],
        ['2.1.02', 'Obligaciones tributarias', 'PASIVO', 0], ['2.1.02.01', 'IVA en ventas por pagar', 'PASIVO', 1], ['2.1.02.02', 'Retenciones de IVA por pagar', 'PASIVO', 1], ['2.1.02.03', 'Retenciones en la fuente por pagar', 'PASIVO', 1], ['2.1.02.04', 'Impuesto a la renta por pagar', 'PASIVO', 1],
        ['2.1.03', 'Obligaciones laborales', 'PASIVO', 0], ['2.1.03.01', 'Sueldos y beneficios por pagar', 'PASIVO', 1],
        ['3', 'PATRIMONIO', 'PATRIMONIO', 0], ['3.1', 'Patrimonio de los propietarios', 'PATRIMONIO', 0],
        ['3.1.01', 'Capital social', 'PATRIMONIO', 1], ['3.1.02', 'Reservas', 'PATRIMONIO', 1], ['3.1.03', 'Resultados acumulados', 'PATRIMONIO', 1], ['3.1.04', 'Resultado del ejercicio', 'PATRIMONIO', 1],
        ['4', 'INGRESOS', 'INGRESO', 0], ['4.1', 'Ingresos operacionales', 'INGRESO', 0], ['4.1.01', 'Ventas de bienes y servicios', 'INGRESO', 1], ['4.1.02', '(-) Descuentos y devoluciones en ventas', 'INGRESO', 1], ['4.2', 'Otros ingresos', 'INGRESO', 0], ['4.2.01', 'Otros ingresos', 'INGRESO', 1],
        ['5', 'COSTOS', 'COSTO', 0], ['5.1', 'Costo de ventas', 'COSTO', 0], ['5.1.01', 'Costo de ventas', 'COSTO', 1],
        ['6', 'GASTOS', 'GASTO', 0], ['6.1', 'Gastos operacionales', 'GASTO', 0], ['6.1.01', 'Gastos generales', 'GASTO', 1], ['6.1.02', 'Sueldos y beneficios', 'GASTO', 1], ['6.1.03', 'Servicios básicos', 'GASTO', 1], ['6.1.04', 'Arriendos', 'GASTO', 1], ['6.1.05', 'Gastos varios de caja', 'GASTO', 1], ['6.1.06', 'Depreciaciones', 'GASTO', 1],
    ];

    /** clave de parámetro => código de cuenta por defecto */
    private const PARAMETROS = [
        'caja' => '1.1.01.01', 'bancos' => '1.1.01.02', 'clientes' => '1.1.02.01', 'tarjetas' => '1.1.02.02', 'otras_cxc' => '1.1.02.03', 'inventario' => '1.1.03.01',
        'iva_credito' => '1.1.04.01', 'ret_iva_cobrar' => '1.1.04.02', 'ret_renta_cobrar' => '1.1.04.03', 'proveedores' => '2.1.01.01', 'anticipos_clientes' => '2.1.01.02',
        'iva_ventas' => '2.1.02.01', 'ret_iva_pagar' => '2.1.02.02', 'ret_renta_pagar' => '2.1.02.03', 'ventas' => '4.1.01', 'devoluciones_ventas' => '4.1.02', 'otros_ingresos' => '4.2.01',
        'costo_ventas' => '5.1.01', 'gastos_generales' => '6.1.01', 'gastos_varios' => '6.1.05', 'resultado_ejercicio' => '3.1.04', 'resultados_acumulados' => '3.1.03',
    ];

    public function up(): void
    {
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo'             => ['type' => 'VARCHAR', 'constraint' => 30],
            'nombre'             => ['type' => 'VARCHAR', 'constraint' => 150],
            'tipo'               => ['type' => 'ENUM', 'constraint' => ['ACTIVO', 'PASIVO', 'PATRIMONIO', 'INGRESO', 'COSTO', 'GASTO']],
            'padre_id'           => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'nivel'              => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 1],
            'acepta_movimiento'  => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'es_banco'           => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => 'Se concilia contra el extracto del banco'],
            'activo'             => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->createTable('cont_cuentas');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'codigo' => ['type' => 'VARCHAR', 'constraint' => 20], 'nombre' => ['type' => 'VARCHAR', 'constraint' => 100],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->createTable('cont_centros');

        $this->forge->addField([
            'clave' => ['type' => 'VARCHAR', 'constraint' => 40], 'cuenta_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('clave');
        $this->forge->createTable('cont_parametros');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'anio' => ['type' => 'SMALLINT', 'unsigned' => true], 'mes' => ['type' => 'TINYINT', 'unsigned' => true],
            'estado' => ['type' => 'ENUM', 'constraint' => ['ABIERTO', 'CERRADO'], 'default' => 'ABIERTO'],
            'cerrado_at' => ['type' => 'DATETIME', 'null' => true], 'cerrado_por' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['anio', 'mes']);
        $this->forge->createTable('cont_periodos');

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'fecha'              => ['type' => 'DATE'],
            'periodo_id'         => ['type' => 'INT', 'unsigned' => true],
            'tipo'               => ['type' => 'ENUM', 'constraint' => ['MANUAL', 'AUTOMATICO', 'REVERSO', 'CIERRE'], 'default' => 'MANUAL'],
            'concepto'           => ['type' => 'VARCHAR', 'constraint' => 300],
            'origen_tipo'        => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'origen_id'          => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'origen_hash'        => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'origen_vigente'     => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true, 'comment' => '1 = asiento vigente del documento de origen'],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'reversa_de'         => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['origen_tipo', 'origen_id', 'origen_vigente']);
        $this->forge->addKey('fecha');
        $this->forge->addKey('periodo_id');
        $this->forge->addForeignKey('periodo_id', 'cont_periodos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cont_asientos');

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'asiento_id'    => ['type' => 'INT', 'unsigned' => true],
            'cuenta_id'     => ['type' => 'INT', 'unsigned' => true],
            'debe'          => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'haber'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'detalle'       => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'centro_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'conciliacion_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('asiento_id');
        $this->forge->addKey(['cuenta_id', 'asiento_id']);
        $this->forge->addForeignKey('asiento_id', 'cont_asientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cuenta_id', 'cont_cuentas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cont_asiento_lineas');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'cuenta_id' => ['type' => 'INT', 'unsigned' => true], 'fecha_corte' => ['type' => 'DATE'],
            'saldo_extracto' => ['type' => 'DECIMAL', 'constraint' => '14,2'], 'saldo_libros' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'estado' => ['type' => 'ENUM', 'constraint' => ['CERRADA', 'ANULADA'], 'default' => 'CERRADA'], 'observaciones' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'usuario_id' => ['type' => 'INT', 'unsigned' => true], 'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['cuenta_id', 'fecha_corte']);
        $this->forge->createTable('cont_conciliaciones');

        // Cuenta contable de cada cuenta bancaria y categoría de gasto
        $this->forge->addColumn('cuentas_bancarias', ['cuenta_contable_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true]]);
        $this->forge->addColumn('categorias_gasto', ['cuenta_contable_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true]]);

        // Plan de cuentas inicial (plantilla comercial editable)
        $ahora = date('Y-m-d H:i:s');
        $ids = [];
        foreach (self::PLAN as $c) {
            $partes = explode('.', $c[0]);
            array_pop($partes);
            $padre = $partes ? ($ids[implode('.', $partes)] ?? null) : null;
            $this->db->table('cont_cuentas')->insert([
                'codigo' => $c[0], 'nombre' => $c[1], 'tipo' => $c[2], 'padre_id' => $padre, 'nivel' => count(explode('.', $c[0])), 'acepta_movimiento' => $c[3], 'es_banco' => $c[4] ?? 0,
                'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $ids[$c[0]] = (int) $this->db->insertID();
        }
        foreach (self::PARAMETROS as $k => $cod) {
            $this->db->table('cont_parametros')->insert(['clave' => $k, 'cuenta_id' => $ids[$cod] ?? null]);
        }
        $this->db->table('cont_centros')->insert(['codigo' => 'GEN', 'nombre' => 'General', 'activo' => 1]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('cuentas_bancarias', 'cuenta_contable_id');
        $this->forge->dropColumn('categorias_gasto', 'cuenta_contable_id');
        foreach (['cont_conciliaciones', 'cont_asiento_lineas', 'cont_asientos', 'cont_periodos', 'cont_parametros', 'cont_centros', 'cont_cuentas'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
