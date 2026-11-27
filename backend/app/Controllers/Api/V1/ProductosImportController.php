<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\ProductoImportService;

/** Importación de productos desde CSV (administración y supervisión global: altera el catálogo y los precios de toda la empresa). */
class ProductosImportController extends BaseApi
{
    private function permitido()
    {
        if (Auth::alcance($this->usuario()) !== null) {
            return $this->respond(['mensaje' => 'La importación de productos está disponible para administración y supervisión global.'], 403);
        }

        return null;
    }

    /** Plantilla CSV con los encabezados y dos filas de ejemplo. */
    public function plantilla()
    {
        return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', 'attachment; filename="plantilla-productos.csv"')->setBody(ProductoImportService::plantilla());
    }

    /** Descripción de las columnas. */
    public function guia()
    {
        return $this->respond(['columnas' => ProductoImportService::guia(), 'max_filas' => ProductoImportService::MAX_FILAS]);
    }

    /** multipart: archivo (CSV), simular=1|0, establecimiento (código para el stock si el archivo no lo indica). */
    public function importar()
    {
        if ($no = $this->permitido()) {
            return $no;
        }
        $archivo = $this->request->getFile('archivo');
        if (! $archivo || ! $archivo->isValid()) {
            return $this->respond(['mensaje' => 'Seleccione el archivo CSV.'], 422);
        }
        if ($archivo->getSize() > 5 * 1024 * 1024) {
            return $this->respond(['mensaje' => 'El archivo supera 5 MB: divídalo en varios.'], 422);
        }
        $simular = filter_var($this->request->getPost('simular') ?? '1', FILTER_VALIDATE_BOOLEAN);
        $estab = trim((string) $this->request->getPost('establecimiento')) ?: null;
        try {
            $r = (new ProductoImportService())->procesar((string) file_get_contents($archivo->getTempName()), $simular, $estab);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], 422);
        }

        return $this->respond($r);
    }
}
