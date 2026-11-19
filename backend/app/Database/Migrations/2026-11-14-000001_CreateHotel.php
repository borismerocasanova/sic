<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Administración hotelera: tipos de habitación, habitaciones, reservas/estancias y cargos de la cuenta. */
class CreateHotel extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre'      => ['type' => 'VARCHAR', 'constraint' => 80],
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'capacidad'   => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 2],
            'tarifa_noche' => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0, 'comment' => 'Tarifa por noche con IVA (referencial; la reserva fija la suya)'],
            'producto_id' => ['type' => 'INT', 'unsigned' => true, 'comment' => 'Servicio de hospedaje que se factura'],
            'activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'updated_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('hotel_tipos');

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'tipo_id'            => ['type' => 'INT', 'unsigned' => true],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 20],
            'piso'               => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['DISPONIBLE', 'LIMPIEZA', 'MANTENIMIENTO'], 'default' => 'DISPONIBLE', 'comment' => 'La ocupación sale de las estancias en curso'],
            'notas'              => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'activo'             => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['establecimiento_id', 'numero']);
        $this->forge->addForeignKey('establecimiento_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('tipo_id', 'hotel_tipos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('hotel_habitaciones');

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'habitacion_id'      => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'         => ['type' => 'INT', 'unsigned' => true],
            'producto_id'        => ['type' => 'INT', 'unsigned' => true, 'comment' => 'Servicio de hospedaje (del tipo al reservar)'],
            'fecha_entrada'      => ['type' => 'DATE'],
            'fecha_salida'       => ['type' => 'DATE'],
            'adultos'            => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 1],
            'ninos'              => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
            'tarifa_noche'       => ['type' => 'DECIMAL', 'constraint' => '14,2', 'comment' => 'Con IVA'],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['RESERVADA', 'EN_CASA', 'FINALIZADA', 'CANCELADA'], 'default' => 'RESERVADA'],
            'anticipo'           => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'anticipo_forma'     => ['type' => 'CHAR', 'constraint' => 2, 'null' => true],
            'anticipo_referencia' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'observaciones'      => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'checkin_at'         => ['type' => 'DATETIME', 'null' => true],
            'checkout_at'        => ['type' => 'DATETIME', 'null' => true],
            'motivo_cancelacion' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'venta_id'           => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['habitacion_id', 'fecha_entrada', 'fecha_salida']);
        $this->forge->addKey(['estado', 'fecha_entrada']);
        $this->forge->addKey('cliente_id');
        $this->forge->addForeignKey('habitacion_id', 'hotel_habitaciones', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('hotel_reservas');

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'reserva_id'      => ['type' => 'INT', 'unsigned' => true],
            'producto_id'     => ['type' => 'INT', 'unsigned' => true],
            'descripcion'     => ['type' => 'VARCHAR', 'constraint' => 200],
            'cantidad'        => ['type' => 'DECIMAL', 'constraint' => '12,4'],
            'precio_unitario' => ['type' => 'DECIMAL', 'constraint' => '14,4', 'comment' => 'Con IVA'],
            'fecha'           => ['type' => 'DATE'],
            'usuario_id'      => ['type' => 'INT', 'unsigned' => true],
            'estado'          => ['type' => 'ENUM', 'constraint' => ['ACTIVO', 'ANULADO'], 'default' => 'ACTIVO'],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('reserva_id');
        $this->forge->addForeignKey('reserva_id', 'hotel_reservas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('hotel_cargos');
    }

    public function down(): void
    {
        foreach (['hotel_cargos', 'hotel_reservas', 'hotel_habitaciones', 'hotel_tipos'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
