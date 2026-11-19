# Driver Sybase ASE para CodeIgniter 4

Driver personalizado basado en `PDO_DBLIB` (FreeTDS), ya que Sybase ASE no
tiene extensión nativa de PHP desde PHP 7 (las funciones `sybase_*` y la
extensión `mssql` fueron removidas).

## 1. Instala la extensión en Docker

```dockerfile
FROM php:8.2-fpm

RUN apt-get update && apt-get install -y \
    freetds-dev \
    freetds-bin \
    unixodbc-dev \
    && docker-php-ext-configure pdo_dblib \
    && docker-php-ext-install pdo_dblib
```

Verifica:
```bash
docker compose exec app php -m | grep -i dblib
```

## 2. Configura FreeTDS (opcional pero recomendado)

Edita `/etc/freetds/freetds.conf` dentro del contenedor (o móntalo como
volumen) para fijar la versión de protocolo TDS. Sybase ASE suele requerir
`tds version = 5.0`:

```ini
[global]
    tds version = 5.0
```

Si no fijas esto, FreeTDS puede negociar una versión pensada para SQL
Server y fallar la conexión o truncar tipos de datos.

## 3. Copia estos archivos a tu proyecto

Coloca esta carpeta completa en `app/Database/Sybase/` dentro de tu
proyecto CodeIgniter 4 (el namespace `App\Database\Sybase` ya asume esa
ruta, gracias al autoload PSR-4 por defecto de CI4 para `App`).

## 4. Configura la conexión

En `app/Config/Database.php`:

```php
public array $sybase = [
    'DSN'      => '',
    'hostname' => 'tu_host_sybase',
    'username' => 'usuario',
    'password' => 'password',
    'database' => 'tu_bd',
    'DBDriver' => 'App\Database\Sybase', // debe apuntar al namespace, no a la clase
    'DBPrefix' => '',
    'pConnect' => false,
    'DBDebug'  => (ENVIRONMENT !== 'production'),
    'charset'  => 'utf8',
    'swapPre'  => '',
    'port'     => 5000,
];
```

Importante: `DBDriver` debe ser el **namespace** (`App\Database\Sybase`),
no `App\Database\Sybase\Connection`. CodeIgniter arma automáticamente la
clase final como `{DBDriver}\Connection`.

Si prefieres usar esta conexión como la de por defecto, renombra la clave
`$sybase` a `$default`, o cambia `$defaultGroup` en el mismo archivo.

## 5. Prueba la conexión

Antes de usar el Query Builder, valida la conexión cruda:

```php
$db = \Config\Database::connect('sybase');
$query = $db->query('SELECT 1 AS ok');
var_dump($query->getResult());
```

Luego prueba el Query Builder:

```php
$db->table('mi_tabla')->get()->getResultArray();
```

## Limitaciones conocidas / puntos a revisar

- **LIMIT/OFFSET**: Sybase ASE < 16 SP02 no soporta `OFFSET...FETCH`.
  Si usas `->limit()->offset()` y tu servidor es antiguo, tendrás que
  adaptar `Builder::compileLimit()` a `SELECT TOP n`.
- **Claves foráneas**: `_foreignKeyData()` está sin implementar
  (devuelve un array vacío). Sybase guarda esta metadata en
  `sysreferences`/`sysconstraints`, cuyo esquema exacto varía según la
  versión de ASE.
- **Migraciones (Forge)**: el esqueleto de `Forge.php` es mínimo. Si vas
  a correr migraciones de CI4 contra Sybase, genera una migración de
  prueba, revisa el SQL que produce (con `DBDebug` activo) y ajusta tipo
  por tipo según los errores que te devuelva el servidor.
- **Metadata de columnas en resultados**: `Result::getFieldData()` solo
  expone el nombre de columna, no tipo/longitud, porque `pdo_dblib` no
  entrega esa metadata de forma confiable. Para tipo/longitud reales, usa
  la introspección de esquema del lado de `Connection` (`getFieldData()`
  sobre una tabla), no la del resultado de una consulta.
- **Cursores**: `Result` bufferiza el set de resultados completo en
  memoria la primera vez que se necesita, porque `pdo_dblib` no soporta
  cursores scrollables de forma confiable. Está bien para la mayoría de
  requests web; si esperas result sets muy grandes, pagina en la consulta
  en lugar de depender de `dataSeek()`.

Estos puntos no bloquean el uso básico (SELECT/INSERT/UPDATE/DELETE con
Query Builder y Models), pero sí conviene probarlos contra tu servidor
real antes de confiar en ellos en producción.