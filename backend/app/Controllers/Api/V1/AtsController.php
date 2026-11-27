<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\AtsService;

/** Anexo Transaccional Simplificado (SRI): vista previa mensual y descarga del XML (administración, supervisión global y gerencia). */
class AtsController extends BaseApi
{
    private function armarAts(): array
    {
        if (Auth::alcance($this->usuario()) !== null) {
            throw new \DomainException('El ATS es de toda la empresa: lo genera administración o un supervisor global.', 403);
        }
        $anio = (int) ($this->request->getGet('anio') ?: date('Y', strtotime('first day of last month')));
        $mes  = (int) ($this->request->getGet('mes') ?: date('n', strtotime('first day of last month')));

        return (new AtsService())->calcular($anio, $mes);
    }

    /** Vista previa: resumen, advertencias y detalle de compras, ventas, anulados. ?anio= &mes= */
    public function index()
    {
        try {
            return $this->respond($this->armarAts());
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    /** Descarga AT{mm}{aaaa}.xml (o .zip con ?formato=zip, como lo pide el portal del SRI). */
    public function xml()
    {
        try {
            $a   = $this->armarAts();
            $svc = new AtsService();
            $xml = $svc->xml($a);
            $nom = AtsService::nombreArchivo($a['anio'], $a['mes']);
            if ($this->request->getGet('formato') === 'zip' && class_exists(\ZipArchive::class)) {
                $tmp = tempnam(sys_get_temp_dir(), 'ats');
                $z   = new \ZipArchive();
                $z->open($tmp, \ZipArchive::OVERWRITE);
                $z->addFromString("$nom.xml", $xml);
                $z->close();
                $bin = file_get_contents($tmp);
                @unlink($tmp);

                return $this->response->setContentType('application/zip')->setHeader('Content-Disposition', "attachment; filename=\"$nom.zip\"")->setBody($bin);
            }

            return $this->response->setContentType('application/xml; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"$nom.xml\"")->setBody($xml);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }
}
