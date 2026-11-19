<?php

namespace App\Models;

use CodeIgniter\Model;

class ProductoModel extends Model
{
    protected $table         = 'productos';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['codigo', 'codigo_barras', 'nombre', 'modelo', 'marca_id', 'categoria_id', 'tipo', 'precio', 'precio_minimo', 'margen_minimo_pct', 'costo',
        'impuesto_id', 'controla_stock', 'stock', 'stock_minimo', 'activo'];
    protected $useTimestamps = true;

    /** Consulta base con los datos de impuesto y categoría. */
    public function conImpuesto(): static
    {
        return $this->select('productos.*, i.codigo_impuesto, i.codigo_porcentaje, i.tarifa, i.nombre AS impuesto_nombre, c.nombre AS categoria, m.nombre AS marca')
            ->join('impuestos i', 'i.id = productos.impuesto_id')
            ->join('categorias c', 'c.id = productos.categoria_id', 'left')
            ->join('marcas m', 'm.id = productos.marca_id', 'left');
    }
}
