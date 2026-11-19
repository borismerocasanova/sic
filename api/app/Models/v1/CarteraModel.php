<?php namespace App\Models\v1;

use CodeIgniter\Model;
use PHPUnit\Framework\Constraint\IsEmpty;

class CarteraModel extends Model
{
    protected $table            = 'car_cuentascobras';
    protected $primaryKey       = 'idcuentacobrar';
    protected $returnType       = 'array';
    protected $useAutoIncrement = true;

    protected $allowedFields = [
    ];

    protected $useTimestamps  = false;
    protected $createdField   = 'fechacreacion';
    protected $updatedField   = 'fechamodificacion';
    protected $dateFormat     = 'datetime';

    protected $useSoftDeletes = true;
    protected $deletedField   = 'fechaanulacion';


    // Listado con nombre de lugar incluido, para no resolverlo aparte en el frontend
    public function listado($user, $fecha)
    {
        $db = $this->db($user->empresa);
        $query = $db->query('call car_cxc_letras_detalle_app(?,?,null,null,null,null)', [$user->periodo, $fecha]);
        return $query->getResult();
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