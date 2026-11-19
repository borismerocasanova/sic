<?php namespace App\Models\v1;

use CodeIgniter\Model;
use PHPUnit\Framework\Constraint\IsEmpty;

class EventoModel extends Model
{
    protected $table            = 'evento';
    protected $primaryKey       = 'idevento';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;

    protected $allowedFields = [
        'eventonombre', 'descripcion', 'lugarid', 'featuredimage',
        'destacado', 'estado', 'esrecurrente', 'tiporecurrencia',
        'intervalo', 'diassemana', 'hora', 'fechainicio',
        'fechafinrecurrencia', 'usuarioid'
    ];

    protected $useTimestamps  = true;
    protected $createdField   = 'fechacreacion';
    protected $updatedField   = 'fechamodificacion';
    protected $dateFormat     = 'datetime';

    protected $useSoftDeletes = true;
    protected $deletedField   = 'fechaanulacion';

    protected $validationRules = [
        'eventonombre' => 'required|max_length[150]',
        'fechainicio'  => 'required|valid_date',
        'tiporecurrencia' => 'permit_empty|in_list[diaria,semanal,mensual,anual]',
        'intervalo'    => 'permit_empty|integer|greater_than[0]',
    ];

    protected $validationMessages = [
        'eventonombre' => [
            'required' => 'El nombre del evento es obligatorio',
        ],
        'fechainicio' => [
            'required' => 'La fecha de inicio es obligatoria',
            'valid_date' => 'La fecha de inicio no es válida',
        ],
    ];

    // Listado con nombre de lugar incluido, para no resolverlo aparte en el frontend
    public function listado()
    {
        return $this->select('evento.*, lugar.lugarnombre')
            ->join('lugar', 'lugar.idlugar = evento.lugarid', 'left')
            ->orderBy('evento.fechainicio', 'ASC')
            ->findAll();
    }

    // Eventos con ocurrencia próxima (para el endpoint de "próximos" que consume la app)
    public function proximos()
    {
        return $this->db->table('evento_ocurrencia eo')
            ->select('eo.fechaocurrencia, e.*, l.lugarnombre')
            ->join('evento e', 'e.idevento = eo.eventoid')
            ->join('lugar l', 'l.idlugar = e.lugarid', 'left')
            ->where('eo.fechaocurrencia >=', date('Y-m-d H:i:s'))
            ->where('e.estado', 1)
            ->orderBy('eo.fechaocurrencia', 'ASC')
            ->get()
            ->getResultArray();
    }

    // Eventos pendientes de notificar (usado por el Command de push)
    public function pendientesDeNotificar()
    {
        return $this->db->table('evento_ocurrencia eo')
            ->select('eo.idocurrencia, eo.fechaocurrencia, e.eventonombre, e.idevento, e.lugarid')
            ->join('evento e', 'e.idevento = eo.eventoid')
            ->where('eo.notificado', 0)
            ->where('e.estado', 1)
            ->where('eo.fechaocurrencia >=', date('Y-m-d H:i:s'))
            ->where('eo.fechaocurrencia <=', date('Y-m-d H:i:s', strtotime('+1 day')))
            ->get()
            ->getResultArray();
    }
}