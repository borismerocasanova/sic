<?php namespace App\Models\v1;

use CodeIgniter\Model;
use PHPUnit\Framework\Constraint\IsEmpty;

class EventoOcurrenciaModel extends Model
{
    protected $table            = 'evento_ocurrencia';
    protected $primaryKey       = 'idocurrencia';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;

    protected $allowedFields = [
        'eventoid', 'fechaocurrencia', 'notificado'
    ];

    // Borra ocurrencias futuras aún no notificadas de un evento (usado al editar la recurrencia)
    public function borrarFuturasNoNotificadas($eventoid)
    {
        return $this->where('eventoid', $eventoid)
            ->where('notificado', 0)
            ->where('fechaocurrencia >=', date('Y-m-d H:i:s'))
            ->delete();
    }
}