<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;

/**
 * Repara grupos y marcas creados por error con un CÓDIGO como nombre (por una columna mal asignada en el agente de sincronización).
 *
 *   php spark sic:reparar-catalogos            # solo informa
 *   php spark sic:reparar-catalogos --aplicar  # corrige
 *
 * Una fila «mala» es la que tiene por nombre el código (id) de otro grupo o marca.
 *  - El código es de la misma tabla (p. ej. la marca «M00005» creada como nombre): los productos pasan a la fila original y la mala se elimina.
 *  - El código es de la otra tabla (p. ej. la marca llamada «G00007»): el valor no corresponde a una marca; los productos quedan sin marca
 *    (la siguiente sincronización con el mapa correcto la vuelve a asignar) y la fila mala se elimina.
 */
class RepararCatalogos extends BaseCommand
{
    protected $group       = 'sic';
    protected $name        = 'sic:reparar-catalogos';
    protected $description = 'Corrige grupos y marcas creados con un código como nombre.';
    protected $usage       = 'sic:reparar-catalogos [--aplicar]';

    public function run(array $params)
    {
        $aplicar = array_key_exists('aplicar', $params) || \CodeIgniter\CLI\CLI::getOption('aplicar') !== null;
        $db      = db_connect();
        $mapa    = ['marcas' => 'marca_id', 'categorias' => 'categoria_id'];
        $total   = 0;
        $db->transStart();
        foreach ($mapa as $tabla => $campo) {
            $otra = $tabla === 'marcas' ? 'categorias' : 'marcas';
            $malas = $db->query("SELECT x.id, x.nombre, (SELECT COUNT(*) FROM productos p WHERE p.{$campo} = x.id) AS n,
                    (SELECT y.id FROM {$tabla} y WHERE y.id = x.nombre AND y.id <> x.id LIMIT 1) AS original,
                    (SELECT z.id FROM {$otra} z WHERE z.id = x.nombre LIMIT 1) AS en_otra
                FROM {$tabla} x WHERE x.nombre IN (SELECT id FROM {$tabla} WHERE id <> x.id) OR x.nombre IN (SELECT id FROM {$otra}) ORDER BY x.id")->getResultArray();
            foreach ($malas as $m) {
                $total++;
                $destino = $m['original'];
                \CodeIgniter\CLI\CLI::write(sprintf('%s %s «%s»: %d producto(s) → %s', $tabla, $m['id'], $m['nombre'], $m['n'], $destino ? "pasan a {$destino}" : 'quedan sin asignar (el código es de ' . $otra . ')'));
                if ($aplicar) {
                    $db->table('productos')->where($campo, $m['id'])->update([$campo => $destino]);
                    $db->table($tabla)->where('id', $m['id'])->delete();
                }
            }
        }
        $db->transComplete();
        \CodeIgniter\CLI\CLI::write($total === 0 ? 'No hay grupos ni marcas con un código como nombre.' : ($aplicar ? "Corregidos: {$total}." : "Encontrados: {$total}. Use --aplicar para corregir."));
    }
}
