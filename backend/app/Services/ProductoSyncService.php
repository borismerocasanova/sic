<?php

namespace App\Services;

use App\Libraries\HistorialProductos;
use App\Libraries\Precios;
use CodeIgniter\Database\BaseConnection;

/**
 * Alta y actualización de productos desde una aplicación externa (por `codigo`).
 * Solo se modifican los campos presentes en cada ítem; enviar `null` limpia los campos que lo admiten
 * (precio_minimo, margen_minimo_pct, codigo_barras, categoria, marca).
 */
class ProductoSyncService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m): \DomainException
    {
        return new \DomainException($m);
    }

    /** @return array{codigo: string, resultado: string, campos?: list<string>, mensaje?: string} */
    public function procesar(array $item, string $origen, bool $simular): array
    {
        $codigo = trim((string) ($item['codigo'] ?? ''));
        try {
            if ($codigo === '' || ! preg_match('/^[\p{L}\p{N}._\/\-]{1,25}$/u', $codigo)) {
                throw self::error('«codigo» es obligatorio (máx. 25 caracteres: letras, números, . _ / -).');
            }
            $this->db->transBegin();
            $r = $this->aplicar($codigo, $item, $origen);
            $simular ? $this->db->transRollback() : $this->db->transCommit();

            return ['codigo' => $codigo] + $r;
        } catch (\DomainException $e) {
            $this->db->transRollback();

            return ['codigo' => $codigo, 'resultado' => 'error', 'mensaje' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', 'Sync producto {codigo}: {m}', ['codigo' => $codigo, 'm' => $e->getMessage()]);

            return ['codigo' => $codigo, 'resultado' => 'error', 'mensaje' => 'Error interno al procesar el producto.'];
        }
    }

    private function aplicar(string $codigo, array $it, string $origen): array
    {
        $actual = $this->db->query(
            'SELECT p.*, i.tarifa FROM productos p JOIN impuestos i ON i.id = p.impuesto_id WHERE p.codigo = ? FOR UPDATE',
            [$codigo]
        )->getRowArray();
        $crear = $actual === null;
        $tiene = static fn (string $k) => array_key_exists($k, $it);

        $d = []; // columnas a escribir

        // --- Datos descriptivos
        if ($tiene('nombre')) {
            $n = trim((string) $it['nombre']);
            if ($n === '' || mb_strlen($n) > 300) {
                throw self::error('«nombre» debe tener entre 1 y 300 caracteres.');
            }
            $d['nombre'] = $n;
        }
        if ($tiene('modelo')) {
            $d['modelo'] = ($it['modelo'] ?? '') !== '' ? mb_substr(trim((string) $it['modelo']), 0, 100) : null;
        }
        if ($tiene('tipo')) {
            if (! in_array($it['tipo'], ['BIEN', 'SERVICIO'], true)) {
                throw self::error('«tipo» debe ser BIEN o SERVICIO.');
            }
            $d['tipo'] = $it['tipo'];
        }
        if ($tiene('codigo_barras')) {
            $b = ($it['codigo_barras'] ?? '') !== '' ? trim((string) $it['codigo_barras']) : null;
            if ($b !== null) {
                if (mb_strlen($b) > 50) {
                    throw self::error('«codigo_barras» supera los 50 caracteres.');
                }
                $otro = $this->db->table('productos')->select('codigo')->where('codigo_barras', $b)->where('codigo !=', $codigo)->get()->getRowArray();
                if ($otro) {
                    throw self::error("El código de barras {$b} ya pertenece al producto {$otro['codigo']}.");
                }
            }
            $d['codigo_barras'] = $b;
        }
        if ($tiene('activo')) {
            $d['activo'] = (int) filter_var($it['activo'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($tiene('categoria') || $tiene('categoria_id')) {
            $d['categoria_id'] = $this->resolverCatalogo('categorias', $it['categoria'] ?? null, $it['categoria_id'] ?? null, $tiene('categoria_id') ? 'categoria_id' : 'categoria');
        }
        if ($tiene('marca') || $tiene('marca_id')) {
            $d['marca_id'] = $this->resolverCatalogo('marcas', $it['marca'] ?? null, $it['marca_id'] ?? null, $tiene('marca_id') ? 'marca_id' : 'marca');
        }

        // --- IVA
        $tarifa = (float) ($actual['tarifa'] ?? 15);
        if ($tiene('tarifa_iva') || $tiene('impuesto_id')) {
            $imp = $this->resolverImpuesto($it);
            $d['impuesto_id'] = (int) $imp['id'];
            $tarifa = (float) $imp['tarifa'];
        } elseif ($crear) {
            $imp = $this->resolverImpuesto(['tarifa_iva' => 15]);
            $d['impuesto_id'] = (int) $imp['id'];
        }

        // --- Precios (sin IVA en la base; el externo puede enviarlos con IVA: pvp / precio_minimo_pvp)
        if ($tiene('pvp') && $tiene('precio')) {
            throw self::error('Envíe «pvp» (con IVA) o «precio» (sin IVA), no ambos.');
        }
        if ($tiene('pvp') || $tiene('precio')) {
            $v = $this->numero($it['pvp'] ?? $it['precio'], $tiene('pvp') ? 'pvp' : 'precio');
            $d['precio'] = $tiene('pvp') ? round($v / (1 + $tarifa / 100), 6) : round($v, 6);
        }
        if ($tiene('precio_minimo_pvp') && $tiene('precio_minimo')) {
            throw self::error('Envíe «precio_minimo_pvp» (con IVA) o «precio_minimo» (sin IVA), no ambos.');
        }
        if ($tiene('precio_minimo_pvp') || $tiene('precio_minimo')) {
            $k = $tiene('precio_minimo_pvp') ? 'precio_minimo_pvp' : 'precio_minimo';
            $d['precio_minimo'] = $it[$k] === null ? null : ($k === 'precio_minimo_pvp' ? round($this->numero($it[$k], $k) / (1 + $tarifa / 100), 6) : round($this->numero($it[$k], $k), 6));
        }
        if ($tiene('costo')) {
            $d['costo'] = round($this->numero($it['costo'], 'costo'), 6);
        }
        if ($tiene('margen_minimo_pct')) {
            $d['margen_minimo_pct'] = $it['margen_minimo_pct'] === null ? null : $this->numero($it['margen_minimo_pct'], 'margen_minimo_pct', 0, 999.99);
        }
        if ($tiene('stock_minimo')) {
            $d['stock_minimo'] = $this->numero($it['stock_minimo'], 'stock_minimo');
        }

        // --- Coherencia del conjunto
        $precioFinal = (float) ($d['precio'] ?? $actual['precio'] ?? 0);
        $minFinal    = array_key_exists('precio_minimo', $d) ? $d['precio_minimo'] : ($actual['precio_minimo'] ?? null);
        if ($minFinal !== null && (float) $minFinal > $precioFinal + 0.000001) {
            throw self::error('El precio mínimo no puede ser mayor al precio de venta.');
        }

        // Stock por establecimiento: «stock» + «establecimiento» (código, p. ej. 001) o «stock_establecimientos»: [{establecimiento, stock}]
        $stocks = [];
        if ($tiene('stock_establecimientos')) {
            if (! is_array($it['stock_establecimientos']) || ! array_is_list($it['stock_establecimientos'])) {
                throw self::error('«stock_establecimientos» debe ser una lista de {establecimiento, stock}.');
            }
            foreach ($it['stock_establecimientos'] as $se) {
                // Un stock negativo del sistema de origen (ventas sin existencias, descuadres) se registra como 0
                $stocks[$this->resolverEstablecimiento($se['establecimiento'] ?? null)] = max(0.0, round($this->numero($se['stock'] ?? null, 'stock', -99999999.0), 4));
            }
        }
        if ($tiene('stock')) {
            $stocks[$this->resolverEstablecimiento($it['establecimiento'] ?? null)] = max(0.0, round($this->numero($it['stock'], 'stock', -99999999.0), 4));
        }

        // --- Alta
        $ahora = date('Y-m-d H:i:s');
        if ($crear) {
            foreach (['nombre', 'precio'] as $req) {
                if (! array_key_exists($req, $d)) {
                    throw self::error("Para crear el producto es obligatorio «{$req}»" . ($req === 'precio' ? ' (o «pvp»)' : '') . '.');
                }
            }
            $tipo = $d['tipo'] ?? 'BIEN';
            $fila = $d + [
                'codigo' => $codigo, 'tipo' => $tipo, 'costo' => 0, 'controla_stock' => $tipo === 'BIEN' ? 1 : 0,
                'stock' => 0, 'stock_minimo' => 0, 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
            ];
            $this->db->table('productos')->insert($fila);
            $id = (int) $this->db->insertID();
            HistorialProductos::alta($id, $origen, "{$fila['nombre']} · precio {$fila['precio']}");
            if ($tipo === 'BIEN') {
                foreach ($stocks as $e => $n) {
                    if ($n > 0) {
                        InventarioService::ajustar($id, $e, $n, 'SYNC ' . $origen);
                    }
                }
            }

            return ['resultado' => 'creado', 'campos' => array_keys($d)];
        }

        // --- Actualización: solo los campos que realmente cambian
        $cambios = [];
        foreach ($d as $k => $v) {
            if (! self::igual($actual[$k] ?? null, $v)) {
                $cambios[$k] = $v;
            }
        }
        if (isset($cambios['tipo'])) {
            $cambios['controla_stock'] = $cambios['tipo'] === 'BIEN' ? 1 : 0;
        }
        HistorialProductos::registrar((int) $actual['id'], $actual, $cambios, $origen);
        $campos = array_values(array_diff(array_keys($cambios), ['controla_stock']));

        if ($cambios) {
            $this->db->table('productos')->where('id', $actual['id'])->update($cambios + ['updated_at' => $ahora]);
        }
        if ($actual['tipo'] === 'BIEN' || ($cambios['tipo'] ?? '') === 'BIEN') {
            foreach ($stocks as $e => $n) {
                if (abs($n - InventarioService::disponible((int) $actual['id'], $e)) > 0.00005) {
                    InventarioService::ajustar((int) $actual['id'], $e, $n, 'SYNC ' . $origen);
                    $campos[] = 'stock';
                }
            }
        }
        $campos = array_values(array_unique($campos));

        return $campos ? ['resultado' => 'actualizado', 'campos' => $campos] : ['resultado' => 'sin_cambios'];
    }

    /** Código de establecimiento (001…) → id. Sin indicar, solo vale si existe un único establecimiento activo. */
    private function resolverEstablecimiento($codigo): int
    {
        $b = $this->db->table('establecimientos')->select('id, codigo')->where('activo', 1);
        if ($codigo === null || $codigo === '') {
            $todos = $b->get()->getResultArray();
            if (count($todos) !== 1) {
                throw self::error('Indique «establecimiento» (código, p. ej. 001): hay varios establecimientos activos.');
            }

            return (int) $todos[0]['id'];
        }
        $r = $b->where('codigo', str_pad(trim((string) $codigo), 3, '0', STR_PAD_LEFT))->get()->getRowArray();
        if (! $r) {
            throw self::error("El establecimiento «{$codigo}» no existe o está inactivo (consulte /sync/catalogos).");
        }

        return (int) $r['id'];
    }

    private static function igual($a, $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.0000005 : (string) $a === (string) $b;
    }

    private function numero($v, string $campo, float $min = 0.0, float $max = 99999999.0): float
    {
        if (! is_numeric($v) || (float) $v < $min || (float) $v > $max) {
            throw self::error("«{$campo}» debe ser un número entre {$min} y {$max}.");
        }

        return (float) $v;
    }

    /**
     * Resuelve un grupo (categoría) o una marca. Se identifican por código (VARCHAR 10, el del sistema
     * anterior): `categoria_id` / `marca_id` deben existir. Por nombre (`categoria` / `marca`) se busca y,
     * si no existe, se crea con un código generado. null limpia la asignación.
     */
    private function resolverCatalogo(string $tabla, $nombre, $id, string $campo): ?string
    {
        if ($campo === 'categoria_id' || $campo === 'marca_id') {
            $codigo = $id === null ? '' : trim((string) $id);
            if ($id === null || $codigo === '') {
                return null;
            }
            if (mb_strlen($codigo) > 10 || ! $this->db->table($tabla)->where('id', $codigo)->countAllResults()) {
                throw self::error("«{$campo}» no existe (código «{$codigo}»; consulte /sync/catalogos).");
            }

            return (string) $this->db->table($tabla)->select('id')->where('id', $codigo)->get()->getRow()->id; // con el formato guardado
        }
        $n = trim((string) $nombre);
        if ($nombre === null || $n === '') {
            return null;
        }
        $fila = $this->db->table($tabla)->where('nombre', $n)->orderBy('id')->get()->getRowArray(); // sin distinguir mayúsculas (collation)
        if ($fila) {
            return (string) $fila['id'];
        }
        // Un valor que coincide con el CÓDIGO de un grupo o de una marca no es un nombre: llegó en «categoria»/«marca» en lugar de «categoria_id»/«marca_id»
        // (columna mal asignada en [mapa_columnas] del agente). Se usa el existente o se rechaza; nunca se crea un grupo/marca con un código por nombre.
        $comoCodigo = $this->db->table($tabla)->select('id')->where('id', $n)->get()->getRowArray();
        if ($comoCodigo) {
            return (string) $comoCodigo['id'];
        }
        $otra = $tabla === 'marcas' ? 'categorias' : 'marcas';
        if ($this->db->table($otra)->where('id', $n)->countAllResults()) {
            throw self::error("«{$campo}» trae «{$n}», que es el código de " . ($tabla === 'marcas' ? 'un grupo' : 'una marca') . ' y no un nombre: revise [mapa_columnas] del agente (use categoria_id / marca_id para los códigos).');
        }
        $prefijo = $tabla === 'marcas' ? 'M' : 'G';
        $sig     = (int) ($this->db->query("SELECT COALESCE(MAX(CAST(SUBSTRING(id, 2) AS UNSIGNED)), 0) + 1 AS n FROM {$tabla} WHERE id REGEXP '^{$prefijo}[0-9]+\$'")->getRow()->n ?? 1);
        $codigo  = $prefijo . str_pad((string) $sig, 5, '0', STR_PAD_LEFT);
        $this->db->table($tabla)->insert(['id' => $codigo, 'nombre' => mb_substr($n, 0, 100), 'activo' => 1]);

        return $codigo;
    }

    /** Por tarifa de IVA (0, 5, 15…) o por impuesto_id. */
    private function resolverImpuesto(array $it): array
    {
        if (isset($it['impuesto_id'])) {
            $r = $this->db->table('impuestos')->where(['id' => (int) $it['impuesto_id'], 'activo' => 1])->get()->getRowArray();
        } else {
            $t = (float) $it['tarifa_iva'];
            $b = $this->db->table('impuestos')->where(['codigo_impuesto' => '2', 'tarifa' => $t, 'activo' => 1]);
            $r = ($t == 0.0 ? $b->where('codigo_porcentaje', '0') : $b)->get()->getRowArray();
        }
        if (! $r) {
            throw self::error('La tarifa de IVA indicada no existe o está inactiva (consulte /sync/catalogos).');
        }

        return $r;
    }
}
