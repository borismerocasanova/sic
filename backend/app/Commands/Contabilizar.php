<?php

namespace App\Commands;

use App\Libraries\Modulos;
use App\Services\ContabilizacionService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Genera los asientos contables pendientes (ventas, compras, cobros, pagos, etc.). También ocurre al abrir el panel contable y sus reportes;
 * este comando permite programarlo (p. ej. cada noche):  0 1 * * * cd /ruta/backend && php spark sic:contabilizar
 */
class Contabilizar extends BaseCommand
{
    protected $group       = 'sic';
    protected $name        = 'sic:contabilizar';
    protected $description = 'Contabiliza los documentos pendientes.';
    protected $usage       = 'sic:contabilizar';

    public function run(array $params)
    {
        if (! Modulos::activo('contabilidad')) {
            return;
        }
        $r = (new ContabilizacionService())->sincronizar();
        CLI::write("Asientos nuevos: {$r['creados']}, reversos: {$r['reversados']}, con error: " . count($r['errores']));
        foreach (array_slice($r['errores'], 0, 20) as $e) {
            CLI::write("  {$e['origen']} #{$e['id']} ({$e['fecha']}): {$e['motivo']}", 'yellow');
        }
    }
}
