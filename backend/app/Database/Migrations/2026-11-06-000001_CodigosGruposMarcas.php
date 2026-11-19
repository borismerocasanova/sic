<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Los grupos (categorias) y las marcas se identifican con el código del sistema anterior
 * (grupo.csv / marca.csv), no con un entero autoincremental: `categorias.id`, `marcas.id`,
 * `productos.categoria_id` y `productos.marca_id` pasan a VARCHAR(10).
 *
 * No se pierde información: cada fila toma su código (`codigo_legado` / `codigo`) como nuevo id y
 * las referencias de productos y del historial de cambios se reasignan. Las filas sin código
 * (creadas a mano) reciben uno generado (G00012 / M00012). Los nombres dejan de ser únicos porque
 * el sistema anterior tiene códigos distintos con el mismo nombre.
 */
class CodigosGruposMarcas extends Migration
{
    public function up(): void
    {
        $db = $this->db;
        $db->query('ALTER TABLE productos DROP FOREIGN KEY productos_categoria_id_foreign');
        $db->query('ALTER TABLE productos DROP FOREIGN KEY productos_marca_id_foreign');

        $this->convertir('categorias', 'categoria_id', 'codigo_legado', 'G');
        $this->convertir('marcas', 'marca_id', 'codigo', 'M');

        $db->query('ALTER TABLE productos ADD CONSTRAINT productos_categoria_id_foreign FOREIGN KEY (categoria_id) REFERENCES categorias (id) ON DELETE RESTRICT ON UPDATE CASCADE');
        $db->query('ALTER TABLE productos ADD CONSTRAINT productos_marca_id_foreign FOREIGN KEY (marca_id) REFERENCES marcas (id) ON DELETE RESTRICT ON UPDATE CASCADE');
    }

    private function convertir(string $tabla, string $campo, string $colCodigo, string $prefijo): void
    {
        $db = $this->db;

        // 1) El id deja de ser autoincremental y pasa a texto (holgura temporal para el prefijo '~')
        $db->query("ALTER TABLE {$tabla} MODIFY id INT UNSIGNED NOT NULL");
        $db->query("ALTER TABLE {$tabla} MODIFY id VARCHAR(20) NOT NULL");
        $db->query("ALTER TABLE productos MODIFY {$campo} VARCHAR(20) NULL");

        // 2) Ids viejos con '~' para que ningún código nuevo choque con un id viejo durante el cambio
        $db->query("UPDATE {$tabla} SET id = CONCAT('~', id)");
        $db->query("UPDATE productos SET {$campo} = CONCAT('~', {$campo}) WHERE {$campo} IS NOT NULL");
        $db->query("UPDATE producto_cambios SET anterior = CONCAT('~', anterior) WHERE campo = ? AND anterior REGEXP '^[0-9]+$'", [$campo]);
        $db->query("UPDATE producto_cambios SET nuevo = CONCAT('~', nuevo) WHERE campo = ? AND nuevo REGEXP '^[0-9]+$'", [$campo]);

        // 3) Reasignación: id viejo -> código
        $filas = $db->query("SELECT id, {$colCodigo} AS codigo FROM {$tabla} ORDER BY id")->getResultArray();
        $usados = [];
        foreach ($filas as $f) {
            $c = trim((string) $f['codigo']);
            if ($c !== '') {
                $usados[mb_strtolower($c)] = true;
            }
        }
        foreach ($filas as $f) {
            $viejo = $f['id']; // '~12'
            $nuevo = trim((string) $f['codigo']);
            if ($nuevo === '') {
                $n = (int) substr($viejo, 1);
                do {
                    $nuevo = $prefijo . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
                    $n += 100000;
                } while (isset($usados[mb_strtolower($nuevo)]));
                $usados[mb_strtolower($nuevo)] = true;
            }
            $db->query("UPDATE {$tabla} SET id = ? WHERE id = ?", [$nuevo, $viejo]);
            $db->query("UPDATE productos SET {$campo} = ? WHERE {$campo} = ?", [$nuevo, $viejo]);
            $db->query('UPDATE producto_cambios SET anterior = ? WHERE campo = ? AND anterior = ?', [$nuevo, $campo, $viejo]);
            $db->query('UPDATE producto_cambios SET nuevo = ? WHERE campo = ? AND nuevo = ?', [$nuevo, $campo, $viejo]);
        }

        // 4) Estructura final: código de hasta 10 caracteres; el nombre puede repetirse
        $db->query("ALTER TABLE {$tabla} MODIFY id VARCHAR(10) NOT NULL COMMENT 'Código (el del sistema anterior)'");
        $db->query("ALTER TABLE productos MODIFY {$campo} VARCHAR(10) NULL");
        $db->query("ALTER TABLE {$tabla} DROP INDEX nombre");
        $db->query("ALTER TABLE {$tabla} ADD INDEX nombre (nombre)");
        $db->query("ALTER TABLE {$tabla} DROP INDEX {$colCodigo}");
        $db->query("ALTER TABLE {$tabla} DROP COLUMN {$colCodigo}");
    }

    public function down(): void
    {
        throw new \RuntimeException('Esta migración no es reversible: los códigos de grupos y marcas ya no tienen un id numérico equivalente.');
    }
}
