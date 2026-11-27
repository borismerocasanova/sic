<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\ComprobanteBancoService;

/** Comprobantes de egreso e ingreso y notas de crédito/débito bancarias (contabilidad: administración y supervisión global). */
class ComprobantesBancoController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        $u = $this->usuario();
        if (Auth::alcance($u) !== null) { // es contabilidad de toda la empresa: no se acota por agencia
            return $this->respond(['mensaje' => 'Los comprobantes de tesorería están disponibles para administración y supervisión global.'], 403);
        }
        try {
            return $this->respond($fn(new ComprobanteBancoService(), $u), $ok);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    /** ?tipo=EGRESO|INGRESO|NOTA_CREDITO,NOTA_DEBITO &estado= &q= &desde= &hasta= &cuenta_bancaria_id= &page= &limit= */
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();

        return $this->ejecutar(function (ComprobanteBancoService $s) use ($limit, $offset, $pagina) {
            $r = $s->listar($this->request->getGet(), $limit, $offset);

            return $r + ['page' => $pagina, 'limit' => $limit];
        });
    }

    public function catalogo()
    {
        return $this->ejecutar(fn (ComprobanteBancoService $s) => $s->catalogo());
    }

    public function pendientes($proveedorId = null)
    {
        return $this->ejecutar(fn (ComprobanteBancoService $s) => ['items' => $s->pendientesProveedor((int) $proveedorId)]);
    }

    public function show($id = null)
    {
        return $this->ejecutar(fn (ComprobanteBancoService $s) => $s->obtener((int) $id) ?? throw new \DomainException('Comprobante no encontrado.', 404));
    }

    public function create()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ComprobanteBancoService $s, array $u) => $s->crear((string) ($d['tipo'] ?? ''), $d, $u), 201);
    }

    public function anular($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ComprobanteBancoService $s, array $u) => $s->anular((int) $id, (string) ($d['motivo'] ?? ''), $u, (string) ($d['codigo'] ?? '')));
    }

    /** Paga un egreso pendiente (no incluido en un lote): fecha y referencia opcionales. */
    public function pagar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ComprobanteBancoService $s, array $u) => $s->pagar((int) $id, $d, $u));
    }

    /** Genera un código de baja de un solo uso para anular un egreso pagado (lo canjea otro usuario). */
    public function codigoBaja($id = null)
    {
        return $this->ejecutar(fn (ComprobanteBancoService $s, array $u) => $s->generarCodigoBaja((int) $id, $u), 201);
    }
}
