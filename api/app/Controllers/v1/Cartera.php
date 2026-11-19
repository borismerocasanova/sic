<?php 
namespace App\Controllers\v1;
use App\Controllers\Api\BaseAuthController;
use App\Models\v1\CarteraModel;

class Cartera extends BaseAuthController
{
    protected $objModel;

    public function __construct()
    {
        $this->objModel = new CarteraModel();
    }

    public function deudas($fecha = null)
    {
        if (is_null($fecha)) $fecha = date('Y-m-d');
        return $this->Ok($this->objModel->listado($this->user, $fecha));
    }

    public function show($id)
    {
        $evento = $this->objModel->find($id);

        if (!$evento) {
            throw new \Exception('Evento no encontrado', 404);
        }

        return $this->Ok($evento);
    }

    public function proximos()
    {
        return $this->Ok($this->objModel->proximos());
    }

    public function save($cod = null)
    {
        $data = $this->request->getJSON(true);

        if (!$data) {
            throw new \Exception('Datos inválidos', 400);
        }

        // Campos que no pertenecen a la tabla (por si el frontend manda algo extra, ej. lugarnombre del join)
        unset($data['lugarnombre'], $data['fechaocurrencia']);

        // Si no es recurrente, limpiamos los campos de recurrencia por seguridad
        // (aunque el frontend ya lo hace, no confiamos ciegamente en el cliente)
        if (empty($data['esrecurrente'])) {
            $data['tiporecurrencia'] = null;
            $data['intervalo'] = 1;
            $data['diassemana'] = null;
            $data['fechafinrecurrencia'] = null;
        }

        $db = \Config\Database::connect();
        $db->transStart();

        try {

            $esNuevo = is_null($cod);

            if ($esNuevo) {
                $cod = $this->objModel->insert($data);
                if ($cod === false) {
                    throw new \Exception(
                        implode(', ', $this->objModel->errors()),
                        400
                    );
                }
            } else {
                $data['idevento'] = $cod;
                if (!$this->objModel->save($data)) {
                    throw new \Exception(
                        implode(', ', $this->objModel->errors()),
                        400
                    );
                }

                // Si se está editando, borramos ocurrencias futuras no notificadas
                // para que se regeneren con la nueva regla (ver Command GenerarOcurrencias)
                //$this->ocurrenciaModel->borrarFuturasNoNotificadas($cod);
            }

            $db->transComplete();

            if ($db->transStatus() === false) {
                throw new \Exception('Error al guardar el evento', 500);
            }

        } catch (\Throwable $e) {

            $db->transRollback();
            throw $e;
        }

        return $this->Ok($this->objModel->find($cod));
    }

    public function delete($id)
    {
        $evento = $this->objModel->find($id);

        if (!$evento) {
            throw new \Exception('Evento no encontrado', 404);
        }

        $this->objModel->delete($id); // soft delete

        return $this->Ok(['mensaje' => 'Evento eliminado correctamente']);
    }
}