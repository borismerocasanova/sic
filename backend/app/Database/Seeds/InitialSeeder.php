<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * Datos mínimos para operar: tarifas, formas de pago SRI, consumidor final,
 * empresa de ejemplo (editar con los datos reales), establecimiento 001-001 y usuario admin.
 */
class InitialSeeder extends Seeder
{
    public function run(): void
    {
        $now = date('Y-m-d H:i:s');

        // Tarifas IVA (codigoPorcentaje: Ficha Técnica SRI, tabla de porcentajes de IVA)
        $this->db->table('impuestos')->ignore(true)->insertBatch([
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '0', 'nombre' => 'IVA 0%', 'tarifa' => 0, 'activo' => 1],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '4', 'nombre' => 'IVA 15%', 'tarifa' => 15, 'activo' => 1],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '5', 'nombre' => 'IVA 5%', 'tarifa' => 5, 'activo' => 1],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '6', 'nombre' => 'No objeto de IVA', 'tarifa' => 0, 'activo' => 1],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '7', 'nombre' => 'Exento de IVA', 'tarifa' => 0, 'activo' => 1],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '2', 'nombre' => 'IVA 12% (histórico)', 'tarifa' => 12, 'activo' => 0],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '3', 'nombre' => 'IVA 14% (histórico)', 'tarifa' => 14, 'activo' => 0],
            ['codigo_impuesto' => '2', 'codigo_porcentaje' => '10', 'nombre' => 'IVA 13%', 'tarifa' => 13, 'activo' => 0],
        ]);

        // Formas de pago SRI
        // Todas las filas con las mismas columnas (insertBatch toma las del primer registro)
        $formas = [
            // código, nombre, es_efectivo, sistema_financiero, requiere_documento, activo
            ['01', 'Sin utilización del sistema financiero (efectivo)', 1, 0, 0, 1],
            ['16', 'Tarjeta de débito', 0, 1, 0, 1],
            ['19', 'Tarjeta de crédito', 0, 1, 0, 1],
            ['20', 'Otros con utilización del sistema financiero (transferencia / depósito)', 0, 1, 1, 1],
            ['17', 'Dinero electrónico', 0, 1, 0, 1],
            ['18', 'Tarjeta prepago', 0, 1, 0, 1],
            ['15', 'Compensación de deudas', 0, 0, 0, 0],
            ['21', 'Endoso de títulos', 0, 1, 0, 0],
        ];
        $this->db->table('formas_pago')->ignore(true)->insertBatch(array_map(
            fn ($f) => ['codigo' => $f[0], 'nombre' => $f[1], 'es_efectivo' => $f[2], 'sistema_financiero' => $f[3], 'requiere_documento' => $f[4], 'activo' => $f[5]],
            $formas
        ));

        // Entidades financieras (editable desde Configuración › Bancos y cuentas)
        $this->db->table('entidades_financieras')->ignore(true)->insertBatch(array_map(
            fn ($n) => ['nombre' => $n, 'activo' => 1],
            ['Banco Pichincha', 'Banco Guayaquil', 'Banco del Pacífico', 'Produbanco', 'Banco Bolivariano', 'Banco Internacional',
                'Banco del Austro', 'Banco de Loja', 'Banco de Machala', 'Banco Solidario', 'Banco ProCredit', 'Banco Amazonas',
                'Banco Comercial de Manabí', 'Banco Coopnacional', 'Banco Capital', 'Banco D-MIRO', 'Banco Diners Club', 'Banco Litoral',
                'Banco General Rumiñahui', 'BanEcuador', 'BIESS', 'Cooperativa JEP', 'Cooperativa Jardín Azuayo', 'Cooperativa 29 de Octubre',
                'Cooperativa CACPECO', 'Cooperativa Alianza del Valle', 'Cooperativa Policía Nacional', 'Cooperativa Mego', 'Cooperativa Andalucía',
                'Cooperativa Oscus', 'Otra entidad']
        ));

        // Consumidor final (id = 1, referenciado por el POS)
        $this->db->table('clientes')->ignore(true)->insert([
            'id' => 1, 'tipo_identificacion' => '07', 'identificacion' => '9999999999999',
            'razon_social' => 'CONSUMIDOR FINAL', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Empresa de ejemplo: reemplazar con los datos reales (RUC válido) antes de emitir
        $this->db->table('empresa')->ignore(true)->insert([
            'id' => 1, 'ruc' => '1790000000001', 'razon_social' => '[RAZON SOCIAL]',
            'direccion_matriz' => '[DIRECCION MATRIZ]',
            'obligado_contabilidad' => 0, 'regimen' => 'GENERAL', 'ambiente' => 1, 'tipo_emision' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->db->table('establecimientos')->ignore(true)->insert([
            'id' => 1, 'codigo' => '001', 'nombre' => 'Matriz', 'direccion' => '[DIRECCION MATRIZ]',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('puntos_emision')->ignore(true)->insert([
            'id' => 1, 'establecimiento_id' => 1, 'codigo' => '001', 'descripcion' => 'Caja 1',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->table('secuenciales')->ignore(true)->insert([
            'punto_emision_id' => 1, 'tipo_comprobante' => '01', 'ultimo' => 0,
        ]);

        // En producción la clave inicial es aleatoria (se muestra una sola vez) salvo que se fije seed.adminPassword
        $password = env('seed.adminPassword') ?: (ENVIRONMENT === 'production' ? bin2hex(random_bytes(7)) : 'Admin123!');
        if (! env('seed.adminPassword') && ENVIRONMENT === 'production' && $this->db->table('usuarios')->where('username', 'admin')->countAllResults() === 0) {
            \CodeIgniter\CLI\CLI::write("Usuario admin creado. Clave inicial (cámbiela al ingresar): {$password}", 'yellow');
        }
        $this->db->table('usuarios')->ignore(true)->insert([
            'nombre' => 'Administrador', 'username' => 'admin', 'email' => 'admin@sic.local',
            'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'rol' => 'admin',
            'punto_emision_id' => 1, 'activo' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

    }
}
