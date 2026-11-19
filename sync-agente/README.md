# Agente de sincronización SIC ← Sybase SQL Anywhere

Lee productos y existencias de su base **SQL Anywhere** (o cualquier base con ODBC) y los envía a SIC ERP
por la API de sincronización, usando una llave de integración. Corre en Windows (Programador de tareas),
Linux o macOS (cron), sin instalar nada en el servidor de SIC.

## Archivos
| Archivo | Para qué |
|---|---|
| `sic_sync.py` | Productos y stock: base local → SIC |
| `sic_facturas.py` | Facturas autorizadas: SIC → base local |
| `sic_arqueos.py` | Cierres y arqueos de caja: SIC → base local |
| `sic_comun.py` | Código compartido (configuración, conexión, API, tabla de control, bitácora) |
| `config.ini` | Configuración de ambos (copiar de `config.ejemplo.ini`) |

## 1. Requisitos
- **Python 3.8 o superior** y `pip install pyodbc`.
- El **controlador ODBC de SQL Anywhere** (viene con el cliente de SQL Anywhere). Debe coincidir en 32 o 64 bits con Python.
- Una **llave de integración** con permiso ESCRITURA: SIC › Configuración › Integraciones › Nueva integración. Se muestra una sola vez.

## 2. Configuración
1. Copie `config.ejemplo.ini` como `config.ini`.
2. En `[sic]` ponga la URL del API y la llave.
3. En `[base]` ponga la cadena de conexión ODBC y **su consulta** `consulta_productos`: cada columna debe llamarse
   como el campo de la API (`codigo`, `nombre`, `pvp` o `precio`, `costo`, `stock`, `establecimiento`, `categoria`, `marca`…).
   No hace falta tocar el código: cambie los nombres de tabla y columna por los de su sistema.
4. Pruebe: `python sic_sync.py --probar` (conecta a la base y a la API y lista los establecimientos).
5. Valide sin guardar: `python sic_sync.py --simular` y revise el resumen y el log (`sic_sync.log`).
6. Primera carga real: `python sic_sync.py --completo`.

## 3. Cómo se aplican los datos en SIC
- Los productos se identifican por **`codigo`**: si no existe se crea; si existe se actualizan solo los campos enviados.
- Precios: `pvp` (con IVA) o `precio` (sin IVA); `costo`; `precio_minimo_pvp`; `margen_minimo_pct`.
- **Stock negativo:** si el sistema de origen trae un stock negativo, se registra como **0** (el agente y la API lo ajustan).
- **Stock por establecimiento (agencia):** una fila por producto y agencia con la columna `establecimiento`
  (código de 3 dígitos, p. ej. `001`). Si no la trae se usa `establecimiento_defecto`. El stock se envía como valor absoluto;
  la diferencia queda en el kardex como ajuste «SYNC api:<nombre de la integración>».
- Grupos y marcas se envían por código (`grupo = categoria_id`, `marca = marca_id` en `[mapa_columnas]`); el código debe existir en SIC (se cargan con `php spark sic:importar` desde grupo.csv y marca.csv). Con `categoria` / `marca` (nombre) se crean si no existen.
- Cada cambio queda en el historial del producto con el nombre de la integración.

## 3.1 Control dentro de su base (tabla `ctrl_sincronizacion_tareas`)
Con `estado = tabla` en `[base]` el agente usa su tabla `ctrl_sincronizacion_tareas (ids, tarea, token, ultimafecha)`:
- Su consulta filtra con `(select max(ultimafecha) from ctrl_sincronizacion_tareas where tarea='actualizarproductos')`.
- Al terminar **sin errores**, el agente actualiza `ultimafecha` de esa tarea con la hora del servidor de la base
  (`marca_fecha = fin`) o con la hora en que empezó la ejecución (`marca_fecha = inicio`, más seguro: no se pierden cambios
  hechos mientras corría la sincronización).
- Si no existe la fila de la tarea, la crea con fecha 1900-01-01 y hace la primera carga completa.
- `--completo` reinicia `ultimafecha` a 1900-01-01 para reenviar todo; `--simular` no modifica la tabla.
- Con `token_en_base = true`, la llave de API se lee de la columna `token` (fila más reciente de la tarea).
- Las columnas de su `SELECT` se reconocen por nombre, con o sin alias (incluso `cast(costo as varchar)`); la correspondencia
  con los campos de SIC se define en `[mapa_columnas]`.

## 3.2 Facturas autorizadas: de SIC a la base local
`python sic_facturas.py` (archivo propio, comparte `config.ini` y `sic_comun.py` con `sic_sync.py`) baja las facturas **autorizadas por el SRI** (`GET /sync/facturas`) y las registra en
`fa_encabezado`, `fa_cuerpo_doc` y `fa_pago`. Cada factura se inserta en una transacción (todo o nada) y no se repite
(se identifica por `cod_acceso`). La fecha de control es la **hora del servidor de SIC** al iniciar, guardada en
`ctrl_sincronizacion_tareas` con la tarea `descargarfacturas`; avanza solo si no hubo errores.

Correspondencia (ajustable en `[facturas]` de `config.ini`):
- **Encabezado:** `nun_fac` = secuencial, `punto`, `establecimiento` y `sucursal` (de la serie 001-002-…), `fechae`/`hora` = emisión,
  `fechav` = emisión + plazo, `nombrefinal`/`direccionfinal`/`rucfinal`/`telefonofinal`/`emailfinal` = cliente, `comentario` = observación,
  `nun_fac_dos` = orden de compra del cliente, `autorizacion`, `cod_acceso` (clave de acceso), `fecha_autoriza`, `ambiente`,
  `vendedor` (por `[mapa_vendedores]`), `compensacion` = 0. Si la venta fue a crédito: `financia` = valor a crédito y `dias` = plazo.
- **Líneas:** `producto` = código, `costo`/`costof` = costo actual del producto, `total` = base sin IVA, `impuesto` = tarifa de IVA,
  `timpuesto` = valor del IVA, `pdescuento` = % de descuento, `precio` = `precio_lista`.
- **Pagos:** efectivo (SRI 01) → `1`; tarjeta de crédito (SRI 19) → `6`; los demás → `codigo_pago_otros`. La parte a crédito no genera pago
  (va en `financia`). Se llevan `numero` (documento bancario) y `ncuenta` (cuenta que recibe) cuando existen.
- Las facturas anuladas en SIC se omiten; si una ya importada se anula después, el agente lo advierte en el log (no se anula sola).

Primera vez: defina `desde_inicial`, pruebe con `python sic_facturas.py --simular` y luego `python sic_facturas.py`.


## 3.3 Cierres y arqueos de caja: de SIC a la base local
`python sic_arqueos.py` baja las cajas **cerradas** (`GET /sync/cierres-caja`) y las registra en `fa_encabezado_arqueo` (totales) y `fa_cuerpo_arqueo` (billetes y monedas contados). Cada cierre se inserta en una transacción; no se repite (se reconoce por fecha y hora de cierre, usuario, caja, `tipo_doc` y `periodo`). Usa la tarea `descargararqueos` de `ctrl_sincronizacion_tareas`; avanza solo si no hubo errores.

Correspondencia (ajustable en `[arqueos]` de `config.ini`):
- `fa_encabezado_arqueo`: `transaccion` = siguiente número (consulta configurable) · `periodo`/`tipo_doc` fijos · `fecha`/`hora` = cierre · `usuario` = cajero · `vendedor` = `[mapa_vendedores]` por nombre del cajero (o `vendedor_defecto`) · `caja` = `[mapa_cajas]` por establecimiento-punto (`001-001`) o `caja` por defecto.
- Totales: `cheques` = cheques contados en el arqueo · `tarjeta` = tarjetas de débito y crédito contadas (`codigos_tarjeta`) · `credito` = ventas a crédito de la caja · `vales` = depósitos y gastos pagados desde la caja (vales de salida).
- `fa_cuerpo_arqueo`: una fila por denominación contada (`moneda` = BILLETE o MONEDA según `[mapa_monedas]`, `valor`, `cantidad`; `id` es autoincrement). Si el arqueo se hizo por total, una sola fila `EFECTIVO` (valor = total, cantidad 1).

Primera vez: defina `desde_inicial`, pruebe con `python sic_arqueos.py --simular` y luego `python sic_arqueos.py`.

## 4. Modo incremental (con archivo de estado)
Con `incremental = true` la consulta debe contener `?` (una o varias veces) y recibe la fecha de la última
sincronización correcta. Si el stock tiene su propia fecha, use ambas:

```sql
WHERE p.fecha_modificacion >= ? OR s.fecha_modificacion >= ?
```

La marca de tiempo (`estado.json`) solo avanza cuando la ejecución real termina **sin errores**; si algo falla, la próxima
vez se reenvía desde la última correcta. `--completo` ignora la marca y envía todo.

## 5. Programarlo
**Windows** (PowerShell como administrador, en esta carpeta):
```powershell
.\instalar-tarea-windows.ps1 -Minutos 15
# cierres y arqueos de caja (tercera tarea):
.\instalar-tarea-windows.ps1 -Minutos 30 -Nombre "SIC Arqueos" -Archivo sic_arqueos.py

# facturas (segunda tarea):
.\instalar-tarea-windows.ps1 -Minutos 10 -Nombre "SIC Facturas" -Archivo sic_facturas.py
# probar ahora:  Start-ScheduledTask -TaskName "SIC Sincronizacion"
```
Si usa un Python específico: `-Python "C:\Python312\python.exe"`.

**Linux / macOS** (cron cada 15 minutos):
```
*/15 * * * * cd /opt/sic-sync && /usr/bin/python3 sic_sync.py >/dev/null 2>&1
```

**Sin instalar Python en cada equipo:** genere un ejecutable una vez con
`pip install pyinstaller` y `pyinstaller --onefile sic_sync.py` (y `sic_facturas.py`, `sic_arqueos.py`); copie los `.exe` y `config.ini` al equipo.

## 6. Operación y seguridad
- Códigos de salida: `0` correcto, `1` hubo productos con error (detalle en el log), `2` error fatal.
- Reintentos con espera si la red falla. No reintenta ante 401/403/422.
- El log rota solo (`sic_sync.log`, hasta 5 archivos de 2 MB).
- `config.ini` contiene la llave: restrinja el acceso a la carpeta. Si se filtra, regenere la llave en SIC (la anterior deja de funcionar).
- Cada integración puede tener su propia llave: use una por sucursal o sistema para auditar quién cambió qué.
- Más detalle de la API: `docs/API-SINCRONIZACION.md`.
