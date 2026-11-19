<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/** Productos de ejemplo para probar el POS. `php spark db:seed DemoSeeder` */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $now = date('Y-m-d H:i:s');
        $iva15 = $this->db->table('impuestos')->where(['codigo_impuesto' => '2', 'codigo_porcentaje' => '4'])->get()->getRow()->id;
        $iva0  = $this->db->table('impuestos')->where(['codigo_impuesto' => '2', 'codigo_porcentaje' => '0'])->get()->getRow()->id;
        $cat   = fn (string $n) => $this->db->table('categorias')->where('nombre', $n)->get()->getRow()->id;

        $rows = [
            ['BEB-001', '7861000000011', 'Agua sin gas 500 ml', 'Bebidas', 0.4348, 0.25, $iva15, 120],
            ['BEB-002', '7861000000028', 'Gaseosa cola 1 L', 'Bebidas', 0.8696, 0.55, $iva15, 80],
            ['ABA-001', '7861000000035', 'Arroz 1 kg', 'Abarrotes', 1.10, 0.85, $iva0, 200],
            ['ABA-002', '7861000000042', 'Aceite de cocina 1 L', 'Abarrotes', 2.60, 2.10, $iva15, 60],
            ['ABA-003', '7861000000059', 'Azúcar 1 kg', 'Abarrotes', 1.05, 0.80, $iva0, 150],
            ['SRV-001', null, 'Servicio de entrega a domicilio', 'Servicios', 2.00, 0, $iva15, 0],
        ];
        foreach ($rows as [$codigo, $barras, $nombre, $categoria, $precio, $costo, $imp, $stock]) {
            $this->db->table('productos')->ignore(true)->insert([
                'codigo' => $codigo, 'codigo_barras' => $barras, 'nombre' => $nombre,
                'categoria_id' => $cat($categoria), 'tipo' => $stock > 0 ? 'BIEN' : 'SERVICIO',
                'precio' => $precio, 'costo' => $costo, 'impuesto_id' => $imp,
                'controla_stock' => $stock > 0 ? 1 : 0, 'stock' => $stock, 'stock_minimo' => $stock > 0 ? 10 : 0,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $pid = $this->db->insertID();
            $est = $this->db->table('establecimientos')->select('id')->orderBy('codigo')->get()->getRowArray();
            if ($pid && $stock > 0 && $est) {
                $this->db->table('stock_establecimiento')->ignore(true)->insert(['producto_id' => $pid, 'establecimiento_id' => $est['id'], 'stock' => $stock, 'updated_at' => $now]);
            }
        }
    }
}
