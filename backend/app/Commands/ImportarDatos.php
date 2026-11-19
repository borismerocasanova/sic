<?php

namespace App\Commands;

use App\Libraries\Sri\CalculadoraVenta;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Importa los datos del sistema anterior (carpeta datos/): agencias + logos, categorías,
 * productos y usuarios. Es idempotente: puede ejecutarse varias veces (upsert por código).
 *
 *   php spark sic:importar [--dir ../datos] [--dry-run]
 */
class ImportarDatos extends BaseCommand
{
    protected $group       = 'SIC';
    protected $name        = 'sic:importar';
    protected $description = 'Importa agencias, logos, productos y usuarios desde los CSV del sistema anterior.';
    protected $usage       = 'sic:importar [--dir <ruta>] [--dry-run] [--admins usuario1,usuario2]';
    protected $options     = ['--dir' => 'Carpeta con los CSV (por defecto ../datos)', '--dry-run' => 'Solo valida y muestra el resumen', '--admins' => 'Usuarios (username) que serán administradores'];

    /** Los precios del sistema anterior son PVP con IVA incluido (tarifa general vigente). */
    private const TARIFA_IVA = 15.0;

    private bool $dry = false;
    private string $dir;

    public function run(array $params)
    {
        $this->dry = CLI::getOption('dry-run') !== null;
        $dir       = CLI::getOption('dir') ?: ROOTPATH . '../datos';
        $this->dir = rtrim(realpath($dir) ?: $dir, '/');
        if (! is_dir($this->dir)) {
            CLI::error("No existe la carpeta {$this->dir}");

            return EXIT_ERROR;
        }
        CLI::write(($this->dry ? '[SIMULACIÓN] ' : '') . "Importando desde {$this->dir}", 'yellow');

        $db = null; // en simulación no se abre la conexión (basta con los CSV)
        if (! $this->dry) {
            $db = db_connect();
            $db->transException(true);
            $db->transStart();
        }
        try {
            $this->agencias($db);
            $this->productos($db);
            $this->usuarios($db);
            if (! $this->dry) {
                $db->transComplete();
            }
        } catch (\Throwable $e) {
            if (! $this->dry) {
                $db->transRollback();
            }
            CLI::error('Importación cancelada: ' . $e->getMessage());

            return EXIT_ERROR;
        }
        CLI::write('Listo.', 'green');
    }

    /** @return list<list<string>> filas del CSV (sin encabezado) convertidas a UTF-8 */
    private function csv(string $archivo): array
    {
        $ruta = "{$this->dir}/{$archivo}";
        if (! is_file($ruta)) {
            throw new \RuntimeException("Falta {$archivo}");
        }
        $texto = file_get_contents($ruta);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
        }
        $f = fopen('php://memory', 'r+');
        fwrite($f, $texto);
        rewind($f);
        $filas = [];
        while (($r = fgetcsv($f, 0, ',', '"', '')) !== false) {
            if ($r !== [null]) {
                $filas[] = array_map(fn ($v) => trim((string) $v), $r);
            }
        }
        fclose($f);

        return $filas;
    }

    /**
     * Lee un CSV con encabezado y devuelve filas asociativas con las claves en minúsculas.
     * Si el archivo no trae encabezado se usa $porDefecto como orden de columnas.
     *
     * @param list<string> $requeridas
     * @param list<string> $porDefecto
     *
     * @return list<array<string, string>>
     */
    private function csvAsoc(string $archivo, array $requeridas, array $porDefecto): array
    {
        $filas = $this->csv($archivo);
        $primera = array_map('strtolower', $filas[0] ?? []);
        if (in_array($requeridas[0], $primera, true)) {
            $cab = $primera;
            array_shift($filas);
        } else {
            $cab = $porDefecto;
            CLI::write("  ! {$archivo} sin encabezado: se asume el orden estándar.", 'yellow');
        }
        if ($faltan = array_diff($requeridas, $cab)) {
            throw new \RuntimeException("{$archivo} sin columnas: " . implode(', ', $faltan));
        }
        $n = count($cab);

        return array_map(fn ($r) => array_combine(
            array_map(fn ($c, $i) => $c !== '' ? $c : "col{$i}", $cab, array_keys($cab)),
            array_slice(array_pad($r, $n, ''), 0, $n)
        ), $filas);
    }

    // ------------------------------------------------------------------ agencias
    private function agencias(?object $db): void
    {
        CLI::newLine();
        CLI::write('Agencias', 'cyan');
        $ahora = date('Y-m-d H:i:s');
        $hashes = [];
        foreach ($this->csvAsoc('agencias.csv', ['codigo', 'agencia', 'direccion'], ['codigo', 'agencia', 'periodo', 'col3', 'col4', 'direccion', 'telefono', 'col7', 'email']) as $r) {
            ['codigo' => $n, 'agencia' => $nombre, 'direccion' => $direccion] = $r;
            $telefono = $r['telefono'] ?? '';
            $email    = $r['email'] ?? '';
            if ($nombre === '') {
                continue;
            }
            $codigo = str_pad((string) (int) $n, 3, '0', STR_PAD_LEFT);
            $nombre = mb_convert_case($nombre, MB_CASE_TITLE, 'UTF-8');

            $logoOrigen = "{$this->dir}/agencia{$codigo}.jpeg";
            $logo = null;
            if (is_file($logoOrigen)) {
                $logo = "agencia{$codigo}.jpg";
                $hash = md5_file($logoOrigen);
                if (isset($hashes[$hash])) {
                    CLI::write("  ! El logo de {$nombre} es idéntico al de la agencia {$hashes[$hash]}: reemplácelo por el correcto.", 'yellow');
                }
                $hashes[$hash] ??= $nombre;
                if (! $this->dry) {
                    copy($logoOrigen, WRITEPATH . "uploads/logos/{$logo}");
                }
            } else {
                CLI::write("  ! Sin logo para {$nombre}", 'yellow');
            }

            $fila = ['codigo' => $codigo, 'nombre' => $nombre, 'direccion' => $direccion, 'telefono' => $telefono ?: null,
                'email' => $email ?: null, 'logo' => $logo, 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora];
            if (! $this->dry) {
                $db->table('establecimientos')->upsert($fila);
                $est = $db->table('establecimientos')->where('codigo', $codigo)->get()->getRow();
                $db->table('puntos_emision')->ignore(true)->insert([
                    'establecimiento_id' => $est->id, 'codigo' => '001', 'descripcion' => "Caja 1 - {$nombre}",
                    'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $pe = $db->table('puntos_emision')->where(['establecimiento_id' => $est->id, 'codigo' => '001'])->get()->getRow();
                $db->table('secuenciales')->ignore(true)->insert(['punto_emision_id' => $pe->id, 'tipo_comprobante' => '01', 'ultimo' => 0]);
                if ($codigo === '001') { // la matriz da la dirección a la empresa mientras sea la de ejemplo
                    $db->table('empresa')->where('id', 1)->like('direccion_matriz', '[', 'after')->update(['direccion_matriz' => $direccion]);
                }
            }
            CLI::write("  {$codigo}-001  {$nombre}  ·  {$direccion}" . ($logo ? "  ·  logo {$logo}" : ''));
        }
    }

    /**
     * Lee un catálogo (codigo, <nombre>). El código del CSV es el identificador (no se unifican nombres repetidos).
     *
     * @return array{nombres: array<string, string>, alias: array<string, string>, unificados: list<string>}
     *         nombres: código => nombre · alias: código => código (se conserva por compatibilidad)
     */
    private function catalogo(string $archivo, string $columna): array
    {
        $nombres = $alias = $unificados = [];
        if (! is_file("{$this->dir}/{$archivo}")) {
            CLI::write("  ! Falta {$archivo}: los productos quedarán sin esa clasificación.", 'yellow');

            return compact('nombres', 'alias', 'unificados');
        }
        foreach ($this->csvAsoc($archivo, ['codigo', $columna], ['codigo', $columna]) as $r) {
            $cod    = trim($r['codigo']);
            $nombre = preg_replace('/\s+/', ' ', trim($r[$columna]));
            if ($cod === '' || $nombre === '') {
                continue;
            }
            if (mb_strlen($cod) > 10) {
                throw new \RuntimeException("{$archivo}: el código «{$cod}» supera los 10 caracteres.");
            }
            // El código es el identificador: nombres repetidos con distinto código son registros distintos
            $alias[$cod]   = $cod;
            $nombres[$cod] = mb_substr($nombre, 0, 100);
        }

        return compact('nombres', 'alias', 'unificados');
    }

    // ----------------------------------------------------------------- productos
    /**
     * Columnas de productos.csv: codigo, producto, referencia, grupo (categoría), marca, medida, barra,
     * observacion, impuesto (S = grava IVA, N = tarifa 0 %), costo, pvp1..pvp4 (niveles de precio; se usa pvp1), imprime.
     * Se leen por nombre de columna; si el archivo no trae encabezado se asume ese orden.
     */
    private const COLUMNAS_PRODUCTOS = ['codigo', 'producto', 'referencia', 'grupo', 'marca', 'medida', 'barra',
        'observacion', 'impuesto', 'costo', 'pvp1', 'pvp2', 'pvp3', 'pvp4', 'imprime'];

    private function productos(?object $db): void
    {
        CLI::newLine();
        CLI::write('Productos', 'cyan');
        $filas = $this->csv('productos.csv');
        if (strtolower($filas[0][0] ?? '') === 'codigo') {
            $cab = array_map('strtolower', array_shift($filas));
        } else {
            $cab = self::COLUMNAS_PRODUCTOS;
            CLI::write('  ! productos.csv sin encabezado: se asume el orden estándar.', 'yellow');
        }
        $faltan = array_diff(['codigo', 'producto', 'grupo', 'impuesto', 'costo', 'pvp1'], $cab);
        if ($faltan) {
            throw new \RuntimeException('productos.csv sin columnas: ' . implode(', ', $faltan));
        }
        $filas = array_map(fn ($r) => array_combine($cab, array_slice(array_pad($r, count($cab), ''), 0, count($cab))), $filas);
        $ahora = date('Y-m-d H:i:s');

        // Catálogos de grupos (categorías) y marcas: el código del CSV es el identificador (id VARCHAR 10)
        $grupos = $this->catalogo('grupo.csv', 'grupo');
        $marcas = $this->catalogo('marca.csv', 'marca');
        $iva = [];
        $catIds = $marcaIds = [];
        if (! $this->dry) {
            foreach (['15' => '4', '0' => '0'] as $tarifa => $codigoPct) {
                $iva[$tarifa] = $db->table('impuestos')->where(['codigo_impuesto' => '2', 'codigo_porcentaje' => $codigoPct])->get()->getRow()->id ?? null;
                if (! $iva[$tarifa]) {
                    throw new \RuntimeException('Ejecute primero: php spark db:seed InitialSeeder');
                }
            }
            foreach ($grupos['nombres'] as $cod => $nombre) {
                $db->table('categorias')->upsert(['id' => (string) $cod, 'nombre' => $nombre, 'activo' => 1]);
                $catIds[$cod] = (string) $cod;
            }
            foreach ($marcas['nombres'] as $cod => $nombre) {
                $db->table('marcas')->upsert(['id' => (string) $cod, 'nombre' => $nombre, 'activo' => 1]);
                $marcaIds[$cod] = (string) $cod;
            }
        }
        $sinGrupo = $sinMarca = 0;

        $lote = [];
        $barras = [];
        $omitidos = $sinPrecio = $sinCosto = $iva0 = $descuadre = $barraRepetida = 0;
        foreach ($filas as $r) {
            if ($r['codigo'] === '0' || $r['producto'] === '') { // "SALDO INICIAL DE CARTERA": artefacto contable, no es un producto
                $omitidos++;
                continue;
            }
            $pvp    = (float) $r['pvp1'];
            $costo  = (float) $r['costo'];
            $tarifa = $r['impuesto'] === 'N' ? 0.0 : self::TARIFA_IVA; // los precios son PVP final (IVA incluido cuando aplica)
            $precio = $pvp > 0 ? round($pvp / (1 + $tarifa / 100), 6) : 0.0;
            $sinPrecio += $pvp > 0 ? 0 : 1;
            $sinCosto  += $costo > 0 ? 0 : 1;
            $iva0      += $tarifa == 0.0 ? 1 : 0;

            $base = CalculadoraVenta::r2($precio);
            if ($pvp > 0 && abs($base + CalculadoraVenta::r2($base * $tarifa / 100) - CalculadoraVenta::r2($pvp)) > 0.0051) {
                $descuadre++;
            }

            // Código de barras: único en el sistema; si se repite se conserva solo en el primer producto
            $barra = $r['barra'];
            if ($barra !== '' && isset($barras[$barra])) {
                $barraRepetida++;
                $barra = '';
            }
            if ($barra !== '') {
                $barras[$barra] = true;
            }

            $sinGrupo += isset($grupos['alias'][$r['grupo']]) ? 0 : 1;
            $sinMarca += isset($marcas['alias'][$r['marca']]) ? 0 : 1;

            $lote[] = [
                'codigo' => mb_substr($r['codigo'], 0, 25), 'codigo_barras' => $barra !== '' ? mb_substr($barra, 0, 50) : null,
                'nombre' => mb_substr(preg_replace('/\s+/', ' ', $r['producto']), 0, 300),
                'modelo' => ($r['referencia'] ?? '') !== '' ? mb_substr($r['referencia'], 0, 100) : null,
                'marca_id' => $marcaIds[$marcas['alias'][$r['marca']] ?? ''] ?? null,
                'categoria_id' => $catIds[$grupos['alias'][$r['grupo']] ?? ''] ?? null, 'tipo' => 'BIEN', 'precio' => $precio, 'costo' => $costo,
                'impuesto_id' => $iva[$tarifa == 0.0 ? '0' : '15'] ?? null, 'controla_stock' => 1, 'stock' => 0, 'stock_minimo' => 0,
                'activo' => $pvp > 0 ? 1 : 0, 'created_at' => $ahora, 'updated_at' => $ahora,
            ];
        }
        if (! $this->dry) {
            foreach (array_chunk($lote, 500) as $chunk) {
                // En reimportaciones no se pisan stock ni fecha de creación
                $db->table('productos')->updateFields(['nombre', 'modelo', 'marca_id', 'codigo_barras', 'categoria_id', 'impuesto_id', 'precio', 'costo', 'activo', 'updated_at'])->upsertBatch($chunk);
            }
        }
        CLI::write('  Productos importados: ' . count($lote) . "  ·  omitidos: {$omitidos}");
        CLI::write('  Grupos (categorías): ' . count($grupos['nombres']));
        CLI::write('  Marcas: ' . count($marcas['nombres']));
        CLI::write("  Productos sin grupo en grupo.csv: {$sinGrupo}  ·  sin marca en marca.csv: {$sinMarca}", $sinGrupo + $sinMarca ? 'yellow' : null);
        CLI::write("  Con IVA 0 % (impuesto = N): {$iva0}  ·  sin precio (quedan inactivos): {$sinPrecio}  ·  sin costo: {$sinCosto}");
        CLI::write("  Códigos de barras repetidos (se omiten tras el primero): {$barraRepetida}");
        CLI::write("  PVP que difieren ±1 centavo al desglosar IVA con el redondeo del SRI: {$descuadre}");
        CLI::write('  Se importa pvp1; pvp2-pvp4 (otros niveles de precio) no se cargan.', 'yellow');
        CLI::write('  Stock inicial: 0 (el CSV no trae existencias): no se podrán vender hasta cargar el stock (sincronización o «Ajustar stock»).', 'yellow');
    }

    // ------------------------------------------------------------------ usuarios
    /** Roles: el CSV (periodo, usuario, clave) no trae permisos. Todos son cajeros salvo los indicados en --admins. */
    private function usuarios(?object $db): void
    {
        CLI::newLine();
        CLI::write('Usuarios', 'cyan');
        $ahora  = date('Y-m-d H:i:s');
        $admins = array_filter(array_map('trim', explode(',', strtolower((string) CLI::getOption('admins')))));
        $usados = [];
        $cuenta = ['admin' => 0, 'cajero' => 0];
        foreach ($this->csvAsoc('usuarios.csv', ['usuario', 'clave'], ['periodo', 'usuario', 'clave']) as $r) {
            $nombre = preg_replace('/\s+/', ' ', $r['usuario']);
            $clave  = $r['clave'];
            if ($nombre === '' || $clave === '') {
                continue;
            }

            $base = strtolower(trim(preg_replace('/[^a-z0-9]+/', '.', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nombre))), '.'));
            $user = $base;
            for ($i = 2; isset($usados[$user]); $i++) {
                $user = "{$base}{$i}";
            }
            $usados[$user] = true;
            $rol = in_array($user, $admins, true) ? 'admin' : 'cajero';
            $cuenta[$rol]++;

            if (! $this->dry && ! $db->table('usuarios')->where('username', $user)->countAllResults()) {
                $db->table('usuarios')->insert([
                    'nombre' => mb_convert_case($nombre, MB_CASE_TITLE, 'UTF-8'), 'username' => $user, 'email' => "{$user}@sic.local",
                    'password_hash' => password_hash($clave, PASSWORD_DEFAULT), 'rol' => $rol, 'punto_emision_id' => null,
                    'activo' => 1, 'debe_cambiar_password' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }
            CLI::write(sprintf('  %-22s %s', $user, $rol));
        }
        CLI::write("  Roles: admin {$cuenta['admin']} · cajero {$cuenta['cajero']}  (use --admins diana,john para asignar administradores)");
        CLI::write('  Las claves se guardan cifradas y cada usuario deberá cambiarla al ingresar. Asigne a cada cajero su punto de emisión en Configuración > Usuarios.', 'yellow');
    }
}
