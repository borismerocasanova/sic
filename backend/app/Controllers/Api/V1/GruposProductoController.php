<?php

namespace App\Controllers\Api\V1;

/**
 * Categorías (grupos) y marcas de productos. Ambas tablas se identifican con un código de texto
 * (VARCHAR 10, el del sistema anterior); los creados aquí reciben G00001 / M00001 si no se indica uno.
 * No se eliminan: se desactivan (los productos conservan su asignación y el POS deja de ofrecerlas).
 */
class GruposProductoController extends BaseApi
{
    private const TABLAS = ['categorias' => ['campo' => 'categoria_id', 'prefijo' => 'G'], 'marcas' => ['campo' => 'marca_id', 'prefijo' => 'M']];

    private function tabla(): string
    {
        return str_contains((string) $this->request->getUri()->getPath(), '/marcas') ? 'marcas' : 'categorias';
    }

    public function index()
    {
        $t = $this->tabla();
        $c = self::TABLAS[$t]['campo'];
        $q = trim((string) $this->request->getGet('q'));
        $b = db_connect()->table("{$t} g")->select("g.id, g.nombre, g.activo, (SELECT COUNT(*) FROM productos p WHERE p.{$c} = g.id) AS productos")->orderBy('g.nombre')->orderBy('g.id');
        if ($q !== '') {
            $b->groupStart()->like('g.nombre', $q)->orLike('g.id', $q)->groupEnd();
        }

        return $this->respond(['items' => $b->get()->getResultArray()]);
    }

    public function show($id = null)
    {
        $f = $this->buscar($this->tabla(), (string) $id);

        return $f ? $this->respond($f) : $this->failNotFound('No encontrado.');
    }

    public function create()
    {
        $t = $this->tabla();
        $d = $this->datos();
        $codigo = strtoupper(trim((string) ($d['id'] ?? '')));
        $reglas = ['nombre' => 'required|max_length[100]', 'id' => 'permit_empty|max_length[10]|regex_match[/^[A-Za-z0-9._-]+$/]'];
        if (! $this->validateData(['nombre' => trim((string) ($d['nombre'] ?? '')), 'id' => $codigo], $reglas)) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db = db_connect();
        if ($codigo !== '' && $db->table($t)->where('id', $codigo)->countAllResults()) {
            return $this->errorValidacion(['id' => 'Ya existe un registro con ese código.']);
        }
        if ($codigo === '') {
            $p = self::TABLAS[$t]['prefijo'];
            $sig = (int) ($db->query("SELECT COALESCE(MAX(CAST(SUBSTRING(id, 2) AS UNSIGNED)), 0) + 1 AS n FROM {$t} WHERE id REGEXP '^{$p}[0-9]+\$'")->getRow()->n ?? 1);
            $codigo = $p . str_pad((string) $sig, 5, '0', STR_PAD_LEFT);
        }
        $db->table($t)->insert(['id' => $codigo, 'nombre' => trim($d['nombre']), 'activo' => 1]);

        return $this->respondCreated(['id' => $codigo]);
    }

    public function update($id = null)
    {
        $t = $this->tabla();
        $d = $this->datos();
        if (! $this->validateData(['nombre' => trim((string) ($d['nombre'] ?? ''))], ['nombre' => 'required|max_length[100]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if (! $this->buscar($t, (string) $id)) {
            return $this->failNotFound('No encontrado.');
        }
        db_connect()->table($t)->where('id', (string) $id)->update(['nombre' => trim($d['nombre']), 'activo' => (int) (bool) ($d['activo'] ?? 1)]);

        return $this->respond(['id' => (string) $id]);
    }

    private function buscar(string $t, string $id): ?array
    {
        $c = self::TABLAS[$t]['campo'];

        return db_connect()->table("{$t} g")->select("g.id, g.nombre, g.activo, (SELECT COUNT(*) FROM productos p WHERE p.{$c} = g.id) AS productos")->where('g.id', $id)->get()->getRowArray();
    }
}
