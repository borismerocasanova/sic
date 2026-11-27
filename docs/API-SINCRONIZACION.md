# API de sincronización de productos

Para aplicaciones externas (ERP contable, tienda en línea, hojas de cálculo, etc.) que necesiten **crear productos, actualizar precios, costos, mínimos y márgenes, y ajustar el stock** de SIC ERP.

* **Base:** `https://api.su-dominio.com/api/v1/sync`
* **Autenticación:** cabecera `X-API-Key: sic_…` (también se acepta `Authorization: Bearer sic_…`).
  Las llaves las crea un administrador en *Configuración › Integraciones*. La llave completa se muestra **una sola vez**; si se pierde, se genera otra (la anterior deja de funcionar). Permisos: **LECTURA** (solo consultar) o **ESCRITURA** (consultar y modificar).
* **Formato:** JSON UTF-8. Respuestas de error: `{"mensaje": "…"}` con código HTTP 401 (llave inválida), 403 (sin permiso de escritura), 422 (datos inválidos).
* Use siempre HTTPS y guarde la llave como un secreto (variable de entorno, no en el código).

## 1. Catálogos de apoyo
`GET /sync/catalogos` → tarifas de IVA vigentes, categorías, marcas y margen mínimo general.

## 2. Consultar productos
`GET /sync/productos?desde=2026-10-01 08:00:00&activos=1&page=1&limit=500`

* `desde`: solo los modificados desde esa fecha/hora (sincronización incremental). Úselo con la fecha de su última sincronización.
* `activos`: `1` activos, `0` inactivos; omitido = todos. `limit` máximo 500.

`GET /sync/productos/{codigo}` → un producto.

Cada producto devuelve: `codigo, codigo_barras, nombre, modelo, tipo, categoria, marca, tarifa_iva, precio` (sin IVA), `pvp` (con IVA), `precio_minimo, precio_minimo_pvp, precio_minimo_efectivo_pvp, costo, margen_minimo_pct` (propio del producto, o `null`), `margen_minimo_efectivo_pct, stock, stock_minimo, activo, actualizado`.

## 3. Crear y actualizar productos
`POST /sync/productos` (requiere permiso ESCRITURA)

```json
{
  "simular": false,
  "productos": [
    {
      "codigo": "TV-5001",
      "nombre": "TV LED 50\" SAMSUNG SMART",
      "modelo": "UN50DU7000",
      "codigo_barras": "7861000000999",
      "categoria_id": "046",
      "marca_id": "131",
      "tarifa_iva": 15,
      "pvp": 650.00,
      "precio_minimo_pvp": 590.00,
      "costo": 480.00,
      "margen_minimo_pct": 15,
      "stock": 12,
      "stock_minimo": 3,
      "activo": true
    }
  ]
}
```

**Reglas**

| Regla | Detalle |
|---|---|
| Clave | `codigo` (máx. 25). Si no existe se **crea**; si existe se **actualiza**. |
| Actualización parcial | Solo se modifican los campos enviados. `null` limpia: `precio_minimo`, `precio_minimo_pvp`, `margen_minimo_pct`, `codigo_barras`, `categoria_id`, `marca_id`, `categoria`, `marca`. |
| Al crear | Obligatorios `nombre` y un precio (`pvp` **o** `precio`). Por defecto: tipo `BIEN`, IVA 15 %, stock 0, activo. |
| Precios | Envíe `pvp` (con IVA) **o** `precio` (sin IVA), nunca ambos. Igual para el mínimo: `precio_minimo_pvp` **o** `precio_minimo`. El `costo` es sin IVA. |
| Precio mínimo | No puede superar el precio de venta. Si un producto no define precio mínimo, el sistema usa `costo × (1 + margen mínimo %)`; el margen propio (`margen_minimo_pct`) tiene prioridad sobre el general. |
| IVA | `tarifa_iva`: 0, 5, 15… (consulte `/sync/catalogos`). Si se cambia la tarifa sin enviar precio, se conserva el precio sin IVA. |
| Stock | `stock` es un valor **absoluto**: el sistema calcula la diferencia y la registra como ajuste en el kardex. No aplica a servicios. **Un bien sin stock no se puede vender.** |
| Catálogos | Grupos y marcas se identifican por **código** (texto de hasta 10 caracteres, el del sistema anterior, p. ej. `"001"`; siempre como texto para conservar los ceros). Envíe `categoria_id` / `marca_id` con ese código: debe existir (consulte `/sync/catalogos`), si no el producto se rechaza. Alternativa: `categoria` / `marca` por nombre (se busca y, si no existe, se crea con un código generado `G00001` / `M00001`). |
| Lotes | Máximo 500 productos por llamada. Cada producto es independiente: uno con error no impide los demás. |
| Simulación | `"simular": true` valida y devuelve el resultado **sin guardar nada**. Recomendado para probar. |
| Idempotencia | Reenviar el mismo lote no duplica nada; los productos sin diferencias responden `sin_cambios`. |
| Auditoría | Todo cambio de precio, costo, mínimo, margen, IVA, nombre o estado queda en el historial del producto con el nombre de la integración. |

**Respuesta**
```json
{
  "simulacion": false,
  "resumen": {"creado": 1, "actualizado": 0, "sin_cambios": 0, "error": 0},
  "resultados": [
    {"indice": 0, "codigo": "TV-5001", "resultado": "creado", "campos": ["nombre", "precio", "…"]}
  ]
}
```
`resultado` puede ser `creado`, `actualizado`, `sin_cambios` o `error` (con `mensaje`).

## 4. Ejemplo con curl
```bash
curl -X POST https://api.su-dominio.com/api/v1/sync/productos \
  -H "X-API-Key: $SIC_API_KEY" -H "Content-Type: application/json" \
  -d '{"simular": true, "productos": [{"codigo": "TV-5001", "pvp": 649.99, "costo": 480}]}'
```

## 4b. Descargar facturas autorizadas

`GET /sync/facturas?desde=2026-10-09 08:00:00&page=1&limit=100&xml=1` (permiso de lectura)

Devuelve las facturas con estado **AUTORIZADO** por el SRI que cambiaron desde `desde` (autorización o anulación posterior), ordenadas por fecha de cambio. Cada factura trae cliente, totales, detalles (con `descuento` y `descuento_pct`), `vendedor_id` (id del empleado vendedor, `null` si la venta no tiene empleado asignado), `usuario_id`, `usuario` (login) y `usuario_nombre` (usuario que emitió), pagos (con los identificadores `tarjeta_id`, `banco_emisor_tarjeta_id`, `entidad_origen_id` y `cuenta_destino_id`, además de sus nombres), `clave_acceso`, `numero_autorizacion`, `anulada` y, con `xml=1`, el `xml_autorizado`.

Sincronización incremental:
1. Primera vez: sin `desde` (descarga todo, paginando con `page`).
2. Guarde el `servidor_hora` de la **primera página** de la corrida.
3. En la siguiente corrida use ese valor como `desde`. El límite es inclusivo, así que puede repetirse alguna factura: identifique por `clave_acceso` y reemplace.
4. Si `anulada` es `true`, marque la factura como anulada en su sistema.

`GET /sync/facturas/{clave_acceso o número 001-001-000000001}` → una factura con su XML (`?xml=0` para omitirlo).

`GET /sync/facturas` (y `/sync/facturas/{clave|número}`) trae `plan_acumulativo`: el código del plan (`PA-000001`) si la factura se emitió desde un plan acumulativo, o `null` si no. Incluye además `establecimiento`, `punto_emision`, `secuencial`, `vendedor`, `observaciones`, `orden_compra`; en cada pago `credito` y `plazo`; y en cada línea `costo` (costo actual del producto).

Archivos de una factura autorizada (mismo `X-API-Key`, permiso de lectura):
- `GET /sync/facturas/{clave_acceso o número}/xml` → descarga el XML autorizado (`{clave}.xml`).
- `GET /sync/facturas/{clave_acceso o número}/ride` → descarga el RIDE en PDF (`{clave}.pdf`).

Ejemplo: `curl -H "X-API-Key: sic_..." -o factura.xml https://api1.sistemas-sic.net/api/v1/sync/facturas/<clave>/xml`

## 4c. Notas de crédito autorizadas

`GET /sync/notas-credito?desde=2026-10-09 08:00:00&page=1&limit=100&xml=1` — mismas reglas de sincronización incremental que las facturas (`servidor_hora`). Cada nota trae `factura_modificada` (número y fecha), `motivo`, `tipo` (`PRODUCTOS` o `VALOR`), cliente, totales y detalles.

`GET /sync/notas-credito/{clave_acceso o número}/xml` → descarga el XML autorizado.

## 5. Buenas prácticas
1. Pruebe con `simular: true` y revise `resultados` antes de enviar en firme.
2. Para sincronizar muchos productos, envíe lotes de 200–500 y registre los `error`.
3. Reenvíe solo lo que cambió en su sistema; el stock enviado **reemplaza** al del sistema, así que envíelo solo si su aplicación es la fuente de verdad de existencias.
4. Una llave por aplicación, con el permiso mínimo necesario. Si se compromete una llave, regenérela o desactívela desde *Integraciones*.


## Usuario y vendedor en las respuestas

Todas las sincronizaciones con datos de operaciones traen los ids de quien las registró (`usuario_id`, el usuario del sistema) y del vendedor (`vendedor_id`, el `id` del empleado; `null` si no hubo vendedor):

| Respuesta | `usuario_id` | `vendedor_id` |
|---|---|---|
| `/sync/facturas` | usuario que emitió la factura | vendedor de la factura |
| `/sync/notas-credito` | usuario que emitió la nota | vendedor de la factura modificada |
| `/sync/cobros-credito` (y `cobros_credito` dentro de los cierres) | usuario que registró el pago | vendedor de la factura que se paga (`null` en cuentas migradas) |
| `/sync/planes` | usuario que abrió el plan | vendedor que concretó el plan (`id` del empleado, `null` si se registró solo con un nombre); el nombre va en `vendedor` |
| `/sync/planes` → `abonos` | usuario que registró el abono o la devolución | — |
| `/sync/planes` → `facturas` | usuario que emitió la factura | vendedor de la factura |
| `/sync/cierres-caja` | cajero dueño de la caja (también en `usuario.id`) | — |

### Establecimiento (sucursal) de cada operación

Facturas, pagos, notas de crédito, abonos y cobros traen además `establecimiento_id`: el `id` del establecimiento (agencia o sucursal) donde se realizó (los códigos y nombres están en `GET /sync/catalogos` → `establecimientos`).

- `/sync/facturas`: en la factura y en cada elemento de `pagos` (la agencia de la factura).
- `/sync/notas-credito`: agencia de la caja donde se emitió; si no hubo caja, la de la factura modificada.
- `/sync/cobros-credito` (y `cobros_credito` dentro de los cierres): agencia de la caja que recibió el pago; si no hubo caja, la de la factura.
- `/sync/planes`: en el plan (agencia donde se abrió) y en cada abono (`establecimiento_id` y `establecimiento` con el código; agencia de la caja que lo recibió) y en cada factura del plan.
- `/sync/cierres-caja`: agencia de la caja cerrada.

La agencia del abono y del pago de crédito se guarda en el propio movimiento: un plan abierto en una agencia puede abonarse en otra, y cada abono trae la agencia donde realmente se recibió (el plan conserva la agencia donde se abrió).

El `vendedor_id` es el `id` del empleado vendedor de la factura. Puede ser `null` cuando la venta se hizo con el nombre del usuario o un nombre libre (modo «usuario» de la empresa) sin un empleado vinculado: en ese caso use `usuario_id` y el campo `vendedor` (nombre) de la factura.


## Stock por establecimiento

El stock se controla por establecimiento (agencia). `stock` en las consultas es el total; `stock_establecimientos` trae el detalle `[{"establecimiento": "001", "stock": 12}]`. Los códigos válidos están en `GET /sync/catalogos` (`establecimientos`).

Al enviar stock (`POST /sync/productos`) indique el establecimiento:
- `{"codigo": "A1", "stock": 10, "establecimiento": "001"}` fija el stock de esa agencia.
- `{"codigo": "A1", "stock_establecimientos": [{"establecimiento": "001", "stock": 10}, {"establecimiento": "002", "stock": 4}]}` fija varias.
- Si solo hay un establecimiento activo, `establecimiento` es opcional; con varios es obligatorio.


## Cierres y arqueos de caja

`GET /sync/cierres-caja?desde=2026-10-09 08:00:00&page=1&limit=100` — cajas **cerradas** con cambios desde `desde` (`servidor_hora` para la siguiente consulta, igual que las facturas). Cada cierre trae:

- `numero` (`CC-000001`), `sesion_id`, `usuario`, `establecimiento`, `agencia`, `punto_emision`, `fecha_apertura`, `fecha_cierre`.
- Cuadre: `efectivo_inicial`, `num_ventas`, `total_ventas`, `por_forma_pago` (`origen`, `categoria`, `codigo`, `nombre`, `es_efectivo`, `total`; `origen` es `VENTAS`, `COBROS_CREDITO` o `PLANES`: los abonos de planes acumulativos se reportan en su propia categoría y no suman a `total_ventas`), `planes_acumulativos` (`num_abonos`, `abonos`, `devoluciones`), `vuelto_entregado`, `devoluciones_efectivo`, `vales_ingreso`, `vales_salida`, `efectivo_esperado`.
- Arqueo: `denominaciones` (`{"20": 3}` = 3 billetes de $20), `efectivo_contado`, `diferencia`, `otras_formas` (`esperado`, `contado`, `diferencia` por forma de pago) y `observaciones`.
- `vales`: depósitos al banco, gastos varios, taxis, gastos por autorización de gerencia e ingresos (`numero`, `tipo`, `monto`, `concepto`, `banco`, `referencia`, `autorizado_por`, `estado`).

Los cierres anteriores a esta función no traen el detalle de ventas ni de vales (quedan en cero).



### Pagos de crédito (cobros recibidos)

`GET /sync/cobros-credito?desde=2026-11-01 00:00:00&page=1&limit=100` — pagos recibidos sobre cuentas por cobrar (cobros, retenciones y notas de crédito aplicadas) con **cambios** desde `desde` (`servidor_hora` para la siguiente consulta). Filtros opcionales: `fecha_desde` / `fecha_hasta` (fecha del pago, AAAA-MM-DD) e `identificacion` del cliente. Cada pago trae:

- `id`, `lote` (agrupa un cobro repartido entre varias facturas), `tipo` (`COBRO`, `RETENCION`, `NOTA_CREDITO`), `estado`, `fecha`, `monto`, `cliente`.
- `factura`: `numero`, `clave_acceso`, `vencimiento`, `cuenta_id`, `migrada`, `total_factura`, `total_credito`, `cobrado`, `saldo` y `estado` de la cuenta (con los datos de la deuda al momento de la consulta).
- `forma_pago` (`codigo`, `codigo_sri`, `nombre`), `referencia`, `observaciones`.
- `documento` (transferencia, depósito o cheque): `tipo`, `numero`, `fecha`, `entidad_origen_id`, `entidad_origen`, `cuenta_destino_id`, `cuenta_destino`. `null` si la forma no lo requiere.
- `tarjeta`: `tarjeta_id`, `tipo`, `voucher`, `lote`, `banco_emisor_id`, `banco_emisor`. `null` si no es tarjeta.
- `comprobante_imagen`: ruta para descargar la imagen del comprobante (`GET /sync/pagos/COBRO/{id}/comprobante`), o `null` si no tiene.
- `retencion` (solo retenciones): `numero`, `autorizacion`, `renta`, `iva`. `nota_credito`: número, si el pago es una nota de crédito aplicada.
- `cierre_caja` (p. ej. `CC-000012`, la caja donde se recibió), `usuario`, `registrado`, `modificado`.

Los pagos **anulados** llegan con `estado: "ANULADO"`: el sistema externo debe revertirlos. Subir o cambiar la imagen del comprobante también cuenta como cambio.

### Abonos de planes acumulativos

Van dentro de cada plan en `GET /sync/planes` y `GET /sync/planes/{número}`, en `abonos` (abonos y devoluciones, anulados incluidos con `anulado: true`). Cada abono trae: `id`, `tipo` (`ABONO`/`DEVOLUCION`), `fecha`, `monto`, `forma_pago` (código SRI) y `forma_pago_interna`, `tipo_documento`, `numero_documento`, `fecha_documento`, `entidad_origen_id`/`entidad_origen`, `cuenta_destino_id`/`cuenta_destino`, `tarjeta_id`, `tarjeta`, `voucher`, `lote`, `banco_emisor_tarjeta_id`/`banco_emisor_tarjeta`, `comprobante_imagen` (`GET /sync/pagos/PLAN/{id}/comprobante`), `cierre_caja`, `observaciones`, `usuario`, `registrado` y `modificado`. El plan aparece en la consulta incremental cuando cambia cualquiera de sus abonos (incluida la imagen del comprobante).

### Imagen del comprobante de un pago

`GET /sync/pagos/{VENTA|PLAN|COBRO}/{id}/comprobante` devuelve el archivo (JPG, PNG, WebP o PDF) del comprobante bancario de ese pago, o 404 si no tiene. El `id` es el del pago (`id` del cobro o del abono).

Los cierres de caja (`/sync/cierres-caja`) incluyen además `cobros_credito`: el detalle de los pagos de crédito recibidos en esa caja.

## Planes acumulativos

`GET /sync/planes?desde=2026-10-09 08:00:00&page=1&limit=100` (permiso de lectura) — planes con cambios desde `desde`: del propio plan, de uno de sus abonos o de una de sus facturas (`servidor_hora` para la siguiente consulta, igual que las facturas; identifique por `numero` y reemplace). `GET /sync/planes/{PA-000001}` devuelve uno.

Cada plan trae:
- `numero`, `estado` (`ACTIVO`, `COMPLETADO` o `CANCELADO` en planes antiguos), `fecha`, `completado`, `usuario`, `observaciones`, `precio_congelado`, `cliente` (`tipo_identificacion`, `identificacion`, `razon_social`, `direccion`, `email`, `telefono`).
- Saldos: `total_referencial` (valor con IVA de los productos acordados), `abonado`, `aplicado` (lo usado para pagar facturas) y `saldo` (disponible).
- `detalles`: productos acordados (`codigo`, `descripcion`, `cantidad`, `retirado`, `precio_lista` sin IVA, `descuento_pct`, `tarifa_iva`).
- `abonos`: movimientos (`id`, `tipo` `ABONO`/`DEVOLUCION`, `anulado`, `fecha`, `monto`, `forma_pago` (código SRI), `forma_pago_interna`, datos del documento bancario o de la tarjeta, `usuario`). Los abonos son recibos internos: no son comprobantes electrónicos.
- `facturas`: las facturas emitidas contra el plan (`numero`, `clave_acceso`, `estado_sri`, `fecha_emision`, `importe_total`, `pagado_con_plan` y `anulada`). Cada factura viaja completa en `/sync/facturas` cuando el SRI la autoriza; sus pagos con abonos llevan la forma de pago original del abono.

El dinero de los abonos entra al cuadre de caja en el cierre (`origen: PLANES`), no en las ventas.

## Cartera: cupos de crédito y cuentas por cobrar (carga desde el sistema anterior)

Requieren una llave con permiso **ESCRITURA**. Son idempotentes: se pueden repetir; cada elemento se procesa por separado (uno con error no impide los demás). Máximo 500 por llamada. Con `"simular": true` solo valida.

### Cupos: `POST /sync/creditos-clientes`

```json
{ "clientes": [ { "identificacion": "0912345678", "razon_social": "JUAN PEREZ", "limite_credito": 1500.00, "plazo_dias": 30, "credito_activo": true, "bloqueado": false } ] }
```

`limite_credito` es el monto del crédito asignado. Si el cliente no existe se crea (requiere `razon_social`; opcionales `tipo_identificacion`, `direccion`, `email`, `telefono`).

### Facturas a crédito con saldo vigente: `POST /sync/cuentas-por-cobrar`

```json
{ "cuentas": [ {
    "identificacion": "0912345678", "razon_social": "JUAN PEREZ",
    "numero": "001-001-000000123", "fecha_emision": "2026-09-15", "plazo_dias": 30,
    "total_factura": 500.00, "total_credito": 500.00, "saldo": 300.00,
    "establecimiento": "001", "referencia": "FA-45210",
    "clave_acceso": "49 dígitos (opcional)", "xml": "<factura>…</factura> (opcional)"
} ] }
```

- `saldo` es el saldo vigente; `total_credito` el monto que se dio a crédito (por defecto `total_factura`, o el saldo). Lo ya cobrado (`total_credito − saldo`) queda como «cobrado antes de la migración».
- `vencimiento` (AAAA-MM-DD) o `plazo_dias`; por defecto 30 días desde la emisión.
- `establecimiento`: código de la agencia (por defecto el de la factura). Los supervisores locales solo ven las cuentas de su agencia.
- `xml`: comprobante de la factura (solo o dentro del documento `autorizacion` del SRI). Si se envía, SIC completa `numero`, `clave_acceso`, `fecha_emision`, `total_factura` y datos del cliente que falten, y permite ver el detalle del comprobante en Cuentas por cobrar. Sin XML, solo se muestran los datos de la deuda.
- La clave de idempotencia es `referencia` (por defecto el número de factura) por cliente. Si la factura ya existe en SIC con su cuenta por cobrar, se rechaza.
- Si SIC ya registró cobros sobre una cuenta migrada, una nueva carga **no la modifica** (`sin_cambios`): desde ese momento SIC es la fuente de verdad.
- Respuesta: `{"simulacion": false, "resumen": {"creado": 1, "actualizado": 0, "sin_cambios": 0, "error": 0}, "resultados": [{"indice": 0, "referencia": "...", "resultado": "creado"}]}`.

## Notas de venta

La **nota de venta** es un documento interno con su propia opción, formulario y numeración (`NV-001-001-000000001`), que se activa en Configuración › Módulos del sistema: no es una factura, no genera comprobante electrónico ni va al SRI. En contabilidad acredita una cuenta de ingresos independiente (4.1.03, parámetro `ventas_notas`).

- `/sync/facturas` y `/sync/notas-credito` **no** las incluyen: solo traen facturas autorizadas por el SRI. Tampoco entran al ATS.
- `/sync/cierres-caja` y las cajas del sistema sí las suman en `num_ventas` y `total_ventas` (es dinero que entró a la caja). Para conciliar contra las facturas recibidas, restar `num_notas_venta` y `total_notas_venta` (campos nuevos del cierre, ya incluidos en los anteriores).
- `/sync/cobros-credito`: cada pago trae `documento_tipo` (`FACTURA` o `NOTA_VENTA`); los de una nota de venta a crédito no corresponden a ninguna factura de `/sync/facturas`.

