<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** El número de un cheque puede repetirse entre bancos: la unicidad anual del documento se evalúa también por banco emisor (solo cheques). */
class ChequesMismoNumero extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE venta_pagos ADD COLUMN doc_banco_ref INT UNSIGNED NOT NULL DEFAULT 0 COMMENT "Banco emisor si es cheque; 0 en otros documentos"');
        $this->db->query('ALTER TABLE venta_pagos DROP INDEX anio_numero_documento, ADD UNIQUE KEY anio_numero_documento (anio, numero_documento, doc_banco_ref)');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE venta_pagos DROP INDEX anio_numero_documento, ADD UNIQUE KEY anio_numero_documento (anio, numero_documento)');
        $this->db->query('ALTER TABLE venta_pagos DROP COLUMN doc_banco_ref');
    }
}
