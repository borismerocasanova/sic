<?php

namespace App\Services;

/**
 * Importación de productos desde un archivo CSV (Excel «CSV UTF-8» o «CSV delimitado por comas/punto y coma»).
 * Cada fila se aplica con las mismas reglas que la sincronización externa (ProductoSyncService): el producto se identifica por `codigo`,
 * se crea si no existe y, si existe, solo se modifican las columnas con valor (una celda vacía no cambia nada).
 * Siempre se puede revisar el archivo primero (`simular`): se calcula el resultado de cada fila y se deshace.
 */
class ProductoImportService
{
    public const MAX_FILAS  = 5000;
    public const ORIGEN     = 'Importación CSV';

    /** columna => [requerida al crear, descripción, ejemplo 1, ejemplo 2] */
    public const COLUMNAS = [
        'codigo'            => [true, 'Identifica al producto (máx. 25: letras, números, . _ / -). Si ya existe se actualiza; si no, se crea.', 'LAP-001', 'SRV-010'],
        'nombre'            => [true, 'Nombre del producto (máx. 300).', 'Laptop 14 pulgadas', 'Instalación de equipo'],
        'pvp'               => [true, 'Precio de venta CON IVA, en dólares (por ejemplo 1150.00 o 1150,00).', '1150.00', '25.00'],
        'tarifa_iva'        => [false, 'Tarifa de IVA en %: 0, 5, 15… (si se omite al crear: 15).', '15', '0'],
        'costo'             => [false, 'Costo unitario sin IVA.', '820.50', '0'],
        'stock'             => [false, 'Existencia actual en el establecimiento (reemplaza la actual y queda en el kardex como ajuste). Solo para bienes.', '10', ''],
        'establecimiento'   => [false, 'Código del establecimiento del stock (001, 002…). Puede omitirse si se elige uno al importar o si hay uno solo.', '001', ''],
        'stock_minimo'      => [false, 'Stock mínimo para las alertas de reposición.', '2', ''],
        'categoria'         => [false, 'Nombre de la categoría; si no existe se crea.', 'Computación', 'Servicios'],
        'marca'             => [false, 'Nombre de la marca; si no existe se crea.', 'Lenovo', ''],
        'modelo'            => [false, 'Modelo (máx. 100).', 'IdeaPad 3', ''],
        'codigo_barras'     => [false, 'Código de barras (único).', '7861234567890', ''],
        'tipo'              => [false, 'BIEN o SERVICIO (si se omite al crear: BIEN).', 'BIEN', 'SERVICIO'],
        'precio_minimo_pvp' => [false, 'Precio mínimo CON IVA al que se puede vender.', '1000.00', ''],
        'activo'            => [false, 'SI o NO.', 'SI', 'SI'],
    ];

    /** Encabezados alternativos aceptados (ya normalizados) => columna. */
    private const ALIAS = [
        'cod' => 'codigo', 'sku' => 'codigo', 'codigo_producto' => 'codigo',
        'descripcion' => 'nombre', 'producto' => 'nombre', 'nombre_producto' => 'nombre',
        'precio_con_iva' => 'pvp', 'precio_venta' => 'pvp', 'precio_venta_con_iva' => 'pvp', 'precio_publico' => 'pvp',
        'precio_sin_iva' => 'precio', 'precio_neto' => 'precio',
        'iva' => 'tarifa_iva', 'tarifa' => 'tarifa_iva', 'iva_pct' => 'tarifa_iva',
        'costo_unitario' => 'costo',
        'existencia' => 'stock', 'existencias' => 'stock', 'cantidad' => 'stock',
        'agencia' => 'establecimiento', 'sucursal' => 'establecimiento', 'bodega' => 'establecimiento',
        'minimo' => 'stock_minimo', 'grupo' => 'categoria',
        'barras' => 'codigo_barras', 'ean' => 'codigo_barras',
        'precio_minimo' => 'precio_minimo_pvp', 'minimo_pvp' => 'precio_minimo_pvp', 'estado' => 'activo',
    ];

    /** Plantilla descargable: encabezados y dos filas de ejemplo (punto y coma, con BOM para que Excel respete los acentos). */
    public static function plantilla(): string
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        $cols = array_keys(self::COLUMNAS);
        fputcsv($f, $cols, ';');
        foreach ([2, 3] as $i) {
            fputcsv($f, array_map(fn ($c) => self::COLUMNAS[$c][$i], $cols), ';');
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);

        return $out;
    }

    /** Descripción de las columnas para la pantalla. */
    public static function guia(): array
    {
        $o = [];
        foreach (self::COLUMNAS as $c => [$req, $desc, $ej]) {
            $o[] = ['columna' => $c, 'requerida' => $req, 'descripcion' => $desc, 'ejemplo' => $ej];
        }

        return $o;
    }

    private static function normalizar(string $h, bool $alias = true): string
    {
        $h = mb_strtolower(trim(str_replace("\xEF\xBB\xBF", '', $h)));
        $h = strtr($h, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $h = preg_replace('/\([^)]*\)/', '', $h);          // «pvp (con IVA)» → «pvp»
        $h = preg_replace('/[^a-z0-9]+/', '_', $h);
        $h = trim($h, '_');

        return $alias ? (self::ALIAS[$h] ?? $h) : $h;
    }

    /** Número con coma o punto decimal («1.234,50», «1,234.50», «12,5»). null si no es un número. */
    private static function numero(string $v): ?float
    {
        $v = str_replace([' ', '$'], '', trim($v));
        if ($v === '' || ! preg_match('/^-?[\d.,]+$/', $v)) {
            return null;
        }
        $coma = strrpos($v, ',');
        $punto = strrpos($v, '.');
        if ($coma !== false && $punto !== false) {
            $v = $coma > $punto ? str_replace(',', '.', str_replace('.', '', $v)) : str_replace(',', '', $v);
        } elseif ($coma !== false) {
            $v = substr_count($v, ',') === 1 ? str_replace(',', '.', $v) : str_replace(',', '', $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * Lee el CSV. @return array{columnas: list<string>, ignoradas: list<string>, filas: list<array{fila: int, datos: array<string,string>}>}
     *
     * @throws \DomainException si el archivo no sirve
     */
    public function leer(string $contenido): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        if (trim($contenido) === '') {
            throw new \DomainException('El archivo está vacío.');
        }
        if (! mb_check_encoding($contenido, 'UTF-8')) { // Excel en Windows guarda «CSV (delimitado por comas)» en ANSI
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        $primera = strtok($contenido, "\n") ?: '';
        $sep = ';';
        $mejor = -1;
        foreach ([';', ',', "\t"] as $s) {
            $n = substr_count($primera, $s);
            if ($n > $mejor) {
                $mejor = $n;
                $sep = $s;
            }
        }
        $h = fopen('php://temp', 'w+');
        fwrite($h, $contenido);
        rewind($h);
        $cab = fgetcsv($h, 0, $sep, '"', '');
        if (! $cab) {
            throw new \DomainException('No se pudo leer el encabezado del archivo.');
        }
        $columnas = [];
        $ignoradas = [];
        foreach ($cab as $i => $nombre) {
            if (self::normalizar((string) $nombre, false) === 'precio') {
                throw new \DomainException('La columna «precio» es ambigua: use «pvp» (precio con IVA) o «precio_sin_iva».');
            }
            $c = self::normalizar((string) $nombre);
            if ($c !== '' && isset(self::COLUMNAS[$c]) && ! in_array($c, $columnas, true)) {
                $columnas[$i] = $c;
            } elseif ($c !== '' && $c !== 'precio') {
                $ignoradas[] = trim((string) $nombre);
            } elseif ($c === 'precio') {
                $columnas[$i] = 'precio'; // precio sin IVA (alternativa a pvp)
            }
        }
        if (! in_array('codigo', $columnas, true)) {
            throw new \DomainException('Falta la columna «codigo». Descargue la plantilla y use sus encabezados.');
        }
        $filas = [];
        $n = 1;
        while (($r = fgetcsv($h, 0, $sep, '"', '')) !== false) {
            $n++;
            if (count(array_filter($r, fn ($x) => trim((string) $x) !== '')) === 0) {
                continue; // fila en blanco
            }
            if (count($filas) >= self::MAX_FILAS) {
                throw new \DomainException('El archivo supera ' . self::MAX_FILAS . ' filas: divídalo en varios.');
            }
            $d = [];
            foreach ($columnas as $i => $c) {
                $d[$c] = trim((string) ($r[$i] ?? ''));
            }
            $filas[] = ['fila' => $n, 'datos' => $d];
        }
        fclose($h);
        if (! $filas) {
            throw new \DomainException('El archivo solo tiene el encabezado: no hay productos para importar.');
        }

        return ['columnas' => array_values($columnas), 'ignoradas' => $ignoradas, 'filas' => $filas];
    }

    /** Celdas con valor → ítem para ProductoSyncService (las vacías no se envían: no modifican nada). */
    private function aItem(array $d, ?string $estabPorDefecto): array
    {
        $it = [];
        foreach ($d as $c => $v) {
            if ($v === '') {
                continue;
            }
            switch ($c) {
                case 'pvp': case 'precio': case 'costo': case 'stock': case 'stock_minimo': case 'precio_minimo_pvp':
                    $n = self::numero($v);
                    if ($n === null) {
                        throw new \DomainException("«{$c}» no es un número válido («{$v}»).");
                    }
                    $it[$c] = $n;
                    break;
                case 'tarifa_iva':
                    $n = self::numero(str_replace('%', '', $v));
                    if ($n === null) {
                        throw new \DomainException("«tarifa_iva» no es válida («{$v}»).");
                    }
                    $it[$c] = $n;
                    break;
                case 'tipo':
                    $t = mb_strtoupper($v);
                    $it[$c] = $t;
                    break;
                case 'activo':
                    $b = mb_strtolower(strtr($v, ['Sí' => 'si', 'sí' => 'si']));
                    if (in_array($b, ['si', 'x', '1', 'true', 'activo', 'yes'], true)) {
                        $it[$c] = true;
                    } elseif (in_array($b, ['no', '0', 'false', 'inactivo'], true)) {
                        $it[$c] = false;
                    } else {
                        throw new \DomainException("«activo» debe ser SI o NO («{$v}»).");
                    }
                    break;
                default:
                    $it[$c] = $v;
            }
        }
        if (isset($it['pvp'], $it['precio'])) {
            throw new \DomainException('Use «pvp» (con IVA) o «precio_sin_iva», no ambas columnas con valor.');
        }
        if (isset($it['stock']) && ! isset($it['establecimiento']) && $estabPorDefecto) {
            $it['establecimiento'] = $estabPorDefecto;
        }

        return $it;
    }

    /**
     * @return array{simulacion: bool, total: int, resumen: array<string,int>, filas: list<array>, columnas: list<string>, columnas_ignoradas: list<string>}
     */
    public function procesar(string $contenido, bool $simular, ?string $estabPorDefecto = null): array
    {
        @set_time_limit(300);
        $lectura = $this->leer($contenido);
        $svc = new ProductoSyncService();
        $resumen = ['creado' => 0, 'actualizado' => 0, 'sin_cambios' => 0, 'error' => 0];
        $vistos = [];
        $filas = [];
        foreach ($lectura['filas'] as ['fila' => $n, 'datos' => $d]) {
            $codigo = $d['codigo'] ?? '';
            $base = ['fila' => $n, 'codigo' => $codigo, 'nombre' => $d['nombre'] ?? ''];
            try {
                if ($codigo !== '' && isset($vistos[mb_strtolower($codigo)])) {
                    throw new \DomainException("El código se repite en el archivo (ya aparece en la fila {$vistos[mb_strtolower($codigo)]}).");
                }
                $vistos[mb_strtolower($codigo)] = $n;
                $r = $svc->procesar(['codigo' => $codigo] + $this->aItem($d, $estabPorDefecto), self::ORIGEN, $simular);
                $fila = $base + ['resultado' => $r['resultado'], 'campos' => $r['campos'] ?? [], 'mensaje' => $r['mensaje'] ?? null];
            } catch (\DomainException $e) {
                $fila = $base + ['resultado' => 'error', 'campos' => [], 'mensaje' => $e->getMessage()];
            }
            $resumen[$fila['resultado']]++;
            $filas[] = $fila;
        }

        return ['simulacion' => $simular, 'total' => count($filas), 'resumen' => $resumen, 'filas' => $filas, 'columnas' => $lectura['columnas'], 'columnas_ignoradas' => $lectura['ignoradas']];
    }
}
