<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Cuenta de ingresos independiente para las notas de venta (4.1.03) y su parámetro contable `ventas_notas`. */
class CuentaNotasVenta extends Migration
{
    public function up(): void
    {
        $cuenta = $this->db->table('cont_cuentas')->where('codigo', '4.1.03')->get()->getRowArray();
        if (! $cuenta) {
            $padre = $this->db->table('cont_cuentas')->select('id')->where('codigo', '4.1')->get()->getRow('id');
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('cont_cuentas')->insert([
                'codigo' => '4.1.03', 'nombre' => 'Ventas por notas de venta', 'tipo' => 'INGRESO', 'padre_id' => $padre ?: null, 'nivel' => 3,
                'acepta_movimiento' => 1, 'es_banco' => 0, 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $cuenta = ['id' => $this->db->insertID()];
        }
        if (! $this->db->table('cont_parametros')->where('clave', 'ventas_notas')->countAllResults()) {
            $this->db->table('cont_parametros')->insert(['clave' => 'ventas_notas', 'cuenta_id' => $cuenta['id']]);
        }
    }

    public function down(): void
    {
        $this->db->table('cont_parametros')->where('clave', 'ventas_notas')->delete();
    }
}
