# SIC ERP

ERP de una sola empresa (no multiempresa) con módulo de **Punto de Venta** ajustado a la normativa ecuatoriana (SRI).

| Carpeta | Contenido |
|---|---|
| `backend/` | API REST — CodeIgniter 4, MySQL 8, JWT |
| `frontend/` | SPA — Vue 3, Vite, Tailwind CSS 4, Pinia (diseño base: manual de identidad SIC ERP v2.0) |
| `docker-compose.yml` | MySQL 8.4 para desarrollo |
| `api/` | Proyecto previo (apibienes), no forma parte de este sistema |

## Puesta en marcha

Requisitos: PHP ≥ 8.2 con **`mysqli`** (`sudo apt install php8.4-mysql`), Composer, Node ≥ 20 y MySQL 8.

```bash
# 1. Base de datos (o use su propio MySQL y ajuste backend/.env)
docker compose up -d

# 2. Backend
cd backend
composer install
# editar .env: jwt.secret (aleatorio, ≥ 32 caracteres) y credenciales de BD
php spark migrate
php spark db:seed InitialSeeder     # catálogos SRI, consumidor final, usuario admin
php spark sic:importar --dry-run    # valida los CSV de datos/ sin tocar la BD
php spark sic:importar [--admins diana,john]  # agencias + logos, productos y usuarios de datos/
php spark serve                     # http://localhost:8080

# 3. Frontend
cd ../frontend
npm install
npm run dev                         # http://localhost:5173 (proxy /api → :8080)
```

Usuario inicial: `admin` / `Admin123!` (cámbielo; o fije `seed.adminPassword` en `.env` antes del seeder).
Antes de facturar, ingrese como admin a **Empresa y SRI** y registre RUC, razón social y dirección reales: la API rechaza ventas mientras la empresa tenga datos de ejemplo.

## Importación de datos (`datos/`)

`php spark sic:importar` es idempotente (upsert por código) y carga:

- **Agencias** → establecimientos 001, 002, 003, cada uno con su punto de emisión `001` y secuencial propio; los logos `agenciaNNN.jpeg` se copian a `backend/writable/uploads/logos/` y se muestran al abrir caja y en el POS.
- **Productos** (2.215) → el precio del CSV (`pvp1`) se toma como PVP con IVA incluido (15 %, o 0 % cuando `impuesto` = N) y se guarda sin IVA (6 decimales). `grupo.csv` y `marca.csv` aportan los nombres de categorías (90) y marcas (340); los nombres repetidos con distinto código se unifican.
- **Usuarios** (31) → clave cifrada, cambio de clave obligatorio al ingresar; el punto de emisión se asigna en Configuración › Usuarios. El CSV no trae permisos: todos quedan como cajeros salvo los indicados con `--admins usuario1,usuario2` (más el `admin` del seeder).

`datos/` contiene claves en texto plano: está en `.gitignore`; elimínelo tras importar.

## Firma electrónica

*Configuración › Empresa y SRI › Firma electrónica* (solo admin): se sube el `.p12`/`.pfx` con su clave. Se valida (clave correcta, llave y certificado coinciden, vigente) y se muestran titular, entidad certificadora y vencimiento; avisa si no encuentra el RUC en el certificado o si vence en menos de 30 días, y el panel alerta al administrador. Los `.p12` antiguos que OpenSSL 3 rechaza se convierten a formato moderno al registrarlos (requiere el comando `openssl` en el servidor).

**Seguridad:** el archivo se guarda cifrado (AES-256) en `backend/writable/uploads/firmas/` y la clave cifrada en la base de datos, ambos con `encryption.key` del `.env` (se genera con `php spark key:generate`). **Respalde esa llave**: sin ella la firma registrada no se puede descifrar y habría que volver a cargarla. Nunca la suba a un repositorio. La API jamás devuelve la clave ni el archivo.

## Perfil de usuario

Cada usuario puede abrir **Mi perfil** desde el menú de su avatar (arriba a la derecha) para editar nombre, correo y teléfono, cambiar su contraseña y ver su rol, agencia y último ingreso. Usuario, rol y punto de emisión los administra el administrador.

## Establecimientos, puntos de emisión y usuarios

En **Configuración** (rol admin): *Establecimientos y puntos de emisión* (alta/edición, logo, primer secuencial, activar/desactivar) y *Usuarios* (rol, punto de emisión, restablecer clave). Un cajero solo puede abrir caja y vender en el punto de emisión que tiene asignado; supervisor y administrador eligen la agencia al abrir caja. El código y el secuencial de un punto no se pueden modificar una vez emitidos comprobantes.

## Publicación y actualizaciones

Guía completa para Hostinger en [deploy/GUIA-HOSTINGER.md](deploy/GUIA-HOSTINGER.md). Resumen: `deploy/deploy.sh` compila, respalda, sube y migra sin tocar datos (`--solo-frontend`, `--solo-backend`, `--prueba`, `--zip`). **Desde ahora las migraciones existentes no se editan**: todo cambio de base de datos va en una migración nueva (`php spark make:migration …`) y nunca se usa `migrate:refresh` con datos reales.

## Proformas, vendedor y precio mínimo

- **Rol vendedor** (Configuración › Usuarios): solo ve *Proformas* y *Clientes*; no accede a caja, ventas ni costos.
- **Precio mínimo negociable** por producto (con IVA en pantalla) y **margen mínimo sobre el costo** (Empresa y SRI, por defecto 10 %). Piso del vendedor = precio mínimo del producto; si está vacío, costo × (1 + margen); sin costo, el precio de lista. El **costo** solo lo ven administrador y supervisor (la API lo oculta a vendedores y cajeros).
- **Ajuste de precio por producto:** en el editor de proformas el precio se muestra solo como precio. Junto al nombre de cada producto hay un botón discreto (etiqueta) que abre una **pantalla flotante** con el precio de lista, el mínimo, el precio acordado y el **porcentaje de descuento** (se puede escribir el precio o el %; el otro se recalcula). La lista, el mínimo y el descuento solo se ven ahí; el PDF de la proforma nunca muestra descuentos.
- **Descuento en la factura:** el precio acordado se convierte en un **porcentaje de descuento** sobre el precio de lista. La factura se emite al precio de lista con ese descuento (columna `descuento_pct`; en el XML del SRI van `precioUnitario` = lista y `descuento` = valor en dólares, que es el único campo que admite el esquema; el RIDE muestra también el %).
- **Proforma** (`PF-000001`): el vendedor elige cliente y productos y acuerda el precio de cada uno sin bajar del piso (el servidor lo valida para todos los roles, incluidos supervisor y administrador; al generar la orden se revalida contra el mínimo vigente). Se imprime en PDF con la agencia, la vigencia (por defecto 15 días) y condiciones.
- **Cliente identificado:** las proformas siempre requieren un cliente con cédula o RUC (nunca consumidor final). En las ventas es configurable en *Empresa y SRI* (por defecto activo): el POS no permite cobrar a consumidor final; la orden de venta fija su cliente y el cajero no puede cambiarlo.
- **POS:** *Cargar orden de venta…* lista las órdenes pendientes, con filtro por número, cliente, cédula/RUC o vendedor.
- **Clientes:** el correo es obligatorio (excepto consumidor final). Los clientes marcados como **contribuyente especial** (se detecta al consultar su RUC o se marca a mano) no admiten proformas ni órdenes.
- **Orden de venta** (`OV-000001`): el vendedor *cierra la proforma con una orden*; desde ese momento la proforma ya no se puede modificar (ni anular por el vendedor). Solo supervisor o administrador pueden anular una orden (la proforma queda anulada). El PDF pasa a titularse «Orden de venta».
- **Facturación:** en el POS, *Cargar orden de venta…* (número `OV-…`) trae el cliente, los productos y los precios acordados; solo se factura una orden pendiente, una sola vez. Una proforma sin orden no se puede facturar.
- Migraciones nuevas: `2026-10-09-000001_AddProformasYPrecioMinimo` `2026-10-10-000001_AddOrdenesVenta` y `2026-10-11-000001_AddDescuentoPorcentaje` y `2026-10-12-000001_AddContribuyenteEspecialClientes` y `2026-10-13-000001_AddExigirClienteIdentificado` (solo agrega; en el servidor se aplica con `deploy/deploy.sh` o `php spark migrate`).

## API de sincronización y control de stock

- **API para aplicaciones externas** (`/api/v1/sync/*`, llave `X-API-Key` creada en *Configuración › Integraciones*): crear productos, actualizar precio de venta, precio mínimo, costo, margen mínimo y stock, con simulación, lotes y bitácora. Documentación: [docs/API-SINCRONIZACION.md](docs/API-SINCRONIZACION.md).
- **Historial de cambios** de cada producto (`producto_cambios`): quién y desde dónde (usuario o integración) cambió precios, costos, mínimos, IVA, nombre o estado.
- **Margen mínimo por producto** (opcional; si no, el general de Empresa y SRI).
- **No se vende sin stock:** todo bien controla stock; el POS y el servidor rechazan ventas sin existencias suficientes y no se genera una orden de venta si falta stock. El stock se carga por la API de sincronización o con *Ajustar stock* en Productos (queda en el kardex).
- Migración: `2026-10-14-000001_AddSincronizacionYStock` (marca todos los bienes como controlados por stock). Los productos importados quedan con stock 0 hasta cargar existencias.

## Documentos impresos

- **Recibo (ticket 80 mm):** `GET /api/v1/ventas/{id}/recibo` (HTML). Se imprime desde el navegador (diálogo de impresión; elija la impresora térmica y papel de 80 mm, sin márgenes).
- **RIDE (A4, PDF):** `GET /api/v1/ventas/{id}/ride`, con los datos de la Ficha Técnica del SRI y código de barras de la clave de acceso. Mientras el SRI no autorice el comprobante se imprime con la leyenda *Pendiente de autorización*.
- Disponibles al terminar una venta en el POS y en el detalle de *Ventas y facturación*. Usan el logo y el nombre comercial del establecimiento emisor. Generados con dompdf (`composer install` lo instala).

## Pagos con transferencia o depósito

Las formas de pago con `requiere_documento = 1` (por defecto la 20, «Otros con utilización del sistema financiero») piden al cobrar: tipo (transferencia/depósito), número, fecha, entidad financiera de origen y cuenta de la empresa destino; la imagen del comprobante es opcional y también se puede adjuntar después desde *Ventas y facturación*. El número no puede repetirse **dentro del mismo año** del documento (sí entre años; índice único `anio + numero_documento`). Entidades y cuentas se administran en *Configuración › Bancos y cuentas*. Las imágenes se guardan en `backend/writable/uploads/comprobantes/{año}/`.

## Ventas de monto alto

Si el total de la factura es **igual o mayor a 500 USD** (configurable en *Empresa y SRI*; 0 desactiva la regla) no se admite efectivo: el POS solo ofrece las formas de pago con `sistema_financiero = 1` (tarjetas, dinero electrónico, «Otros con utilización del sistema financiero»…), empezando por transferencia/depósito, y el servidor rechaza cualquier otro pago. Para limitarlo solo a transferencia/depósito basta poner `sistema_financiero = 0` en las demás filas de `formas_pago`.

## Cumplimiento normativo implementado

- Factura (código 01) con numeración `establecimiento-punto de emisión-secuencial` (001-001-000000001), secuencial atómico por punto de emisión (bloqueo de fila en transacción).
- **Clave de acceso de 49 dígitos** con dígito verificador módulo 11.
- **XML de factura v1.1.0** (sin firma) guardado en `comprobantes_electronicos`.
- IVA por línea con redondeo a 2 decimales y totales agrupados por tarifa (0 %, 5 %, 15 %, no objeto, exento). Códigos de porcentaje según Ficha Técnica del SRI.
- Validación de **cédula y RUC** (módulos 10 y 11; persona natural, sociedad y entidad pública).
- **Consumidor final** (07 / 9999999999999) con tope de 50 USD.
- Formas de pago de la tabla SRI; la suma de pagos del comprobante es igual al importe total (el vuelto se descuenta del efectivo).
- Apertura, arqueo y cierre de caja por usuario. Los comprobantes emitidos no se borran.

## Pendiente (siguientes fases)

1. **Firma XAdES-BES** con certificado `.p12` y **envío SOAP al SRI** (recepción/autorización, reintentos, ambiente pruebas/producción). Hoy los comprobantes quedan en estado `PENDIENTE`.
2. **RIDE** (PDF) y envío por correo al cliente.
3. Notas de crédito (anulación/devolución), retenciones, guías de remisión.
4. Gestión de usuarios y puntos de emisión desde la interfaz; compras e inventario completo; contabilidad.

> Verifique los códigos de tarifa y formas de pago contra la Ficha Técnica de Comprobantes Electrónicos vigente antes de pasar a producción.

## Envío de comprobantes al SRI

Menú Ventas › **Comprobantes electrónicos** (admin/supervisor): lista las facturas emitidas que aún no están autorizadas y permite enviarlas una a una o todas (de 10 en 10). El sistema firma el XML (XAdES-BES con la firma .p12 registrada), lo envía a Recepción, consulta Autorización y guarda el XML autorizado. Ambiente de pruebas o producción según Empresa y SRI. Una factura «En el SRI sin respuesta» se resuelve con «Consultar autorización». Requiere la migración `AddEnvioSri` (`php spark migrate`).

## Notas de crédito (devoluciones)

Ventas y facturación › abrir una factura **autorizada** de un cliente identificado › **Nota de crédito…** (admin/supervisor). Dos modalidades: *devolución de productos* (cantidades por línea, con su descuento proporcional y reingreso opcional al inventario de la agencia) o *por valor* (descuentos u otros conceptos, con IVA). La suma de las notas de una factura no supera su total. Se numeran con la serie 04 del mismo punto de emisión de la factura, se envían al SRI desde Comprobantes electrónicos y se consultan en Notas de crédito (RIDE y XML). El efectivo devuelto desde caja reduce el efectivo esperado del cierre. La API de sincronización expone `/sync/notas-credito`. Requiere la migración `AddNotasCredito`.

## Compras y gastos (facturas de proveedores)

Menú **Compras y gastos**. Cada factura de proveedor se registra una sola vez y se destina a **una** transacción: *ingreso de mercadería* (entra al inventario de la agencia y actualiza el costo con el último costo de compra) o *gasto* (con categoría). Cada transacción genera su **cuenta por pagar**; los pagos (parciales o totales) pertenecen a la transacción, no a la factura.

- **Cargar XML:** la factura electrónica del proveedor (con o sin sobre de autorización) llena proveedor, factura y líneas; sugiere el producto por código o código de barras y crea el proveedor si no existe.
- **Reemplazar factura:** la nueva factura sustituye a la anterior (queda «reemplazada» con su historial); se conservan los pagos y el inventario se ajusta solo por la diferencia.
- **Liberar factura:** anula la transacción (sin pagos vigentes) y deja la factura *disponible* para aplicarla al otro destino.
- **Anular:** anula la transacción y la factura; revierte el inventario si ya no hay existencias suficientes lo rechaza.
- Un mismo número de factura de un proveedor no puede estar vigente dos veces; los reemplazados y anulados quedan solo como historial.

Pendiente (fase 2): retenciones (comprobante 07) cuando la empresa es agente de retención. Requiere la migración `CreateComprasGastos`.

### Retenciones (fase 2)

Si Empresa y SRI tiene registrado el **agente de retención**, cada compra o gasto permite **Emitir retención** (renta e IVA): se eligen los conceptos del catálogo (Configuración › Conceptos de retención, editable), el sistema calcula los valores, genera el comprobante 07 (esquema 2.0.0), reduce el saldo por pagar y lo envía al SRI desde Comprobantes electrónicos (con RIDE y XML). Una transacción tiene una retención vigente; para corregirla se anula y se emite otra. Al reemplazar la factura, la retención vigente se anula automáticamente (si ya estaba autorizada debe anularse también en el portal del SRI). Requiere la migración `AddRetenciones`.

### Pagos y reportes de compras (fase 3)

- **Cuentas por pagar:** saldos por proveedor con antigüedad (por vencer, 1-30, 31-60, 61-90, +90 días), detalle por factura y exportación CSV. Desde allí se registra un **pago único a un proveedor**, que se reparte entre sus cuentas empezando por las que vencen primero.
- **Reportes de compras:** totales de compras y gastos por proveedor, categoría, mes o tipo; **estado de cuenta** por proveedor (cargos por facturas, abonos por pagos y retenciones, saldo corrido) con CSV e impresión.
- El panel muestra el total por pagar y lo vencido (admin/supervisor).
- No requiere migración nueva.

## Uso en celulares y tabletas

- **Barra inferior** (pantallas pequeñas): 4 accesos según el rol (o los favoritos del usuario) y **Más**, que abre todo el menú con buscador, acciones rápidas, perfil y cierre de sesión.
- **Favoritos:** la estrella junto a cada opción la fija en la barra inferior. Se guardan en el dispositivo del usuario.
- **Aplicación instalable (PWA):** manifiesto, íconos y un service worker mínimo (sin caché de datos). En Android/escritorio aparece «Instalar aplicación» en *Más*; en iPhone/iPad: Compartir › Añadir a pantalla de inicio. Requiere HTTPS.

### Navegación (inicio y paleta de comandos)

El menú lateral fue reemplazado por un **inicio tipo lanzador** (`/inicio`): tarjetas por módulo con sus opciones, accesos rápidos, favoritos (estrella) y recientes. Dentro de un módulo, sus opciones aparecen como una fila de pestañas bajo la cabecera, sin importar cuántas sean. La **paleta de comandos** (`Ctrl`/`⌘` + `K`, o el buscador de la cabecera) busca cualquier pantalla o acción (nueva proforma, registrar factura, nueva nota de crédito…) con teclado. Para agregar una opción basta registrarla en `src/lib/menu.js`.

### Formularios de registros

Crear y editar registros (clientes, proveedores, productos, usuarios, bancos y cuentas, establecimientos y puntos de emisión, conceptos de retención, integraciones) se hace en un **panel lateral** (`DrawerDialog`) con botón «Volver»; en el celular ocupa toda la pantalla. Las acciones puntuales (cobrar, anular, registrar pago, ajustar stock) siguen en ventanas centradas (`ModalDialog`).

## Guías de remisión

Ventas › **Guías de remisión** (admin, supervisor y cajero) o el botón *Guía de remisión…* en el detalle de una factura (precarga destinatario, productos y documento de sustento). Datos del traslado, transportista (con catálogo opcional), destinatario y productos sin valores. Genera el comprobante 06 (XML 1.1.0), con RIDE en PDF; se envía al SRI desde Comprobantes electrónicos. La anulación es local y, si ya estaba autorizada, debe hacerse también en el portal del SRI. No mueve inventario. Requiere la migración `AddGuiasRemision`.

### Convención: datos de personas por identificación

Cuando un formulario pida los datos de una persona por su número de identificación (cédula o RUC) se usa `src/components/IdentificacionPersona.vue`: solo dígitos, tipo deducido por longitud (10 = cédula, 13 = RUC; pasaporte y exterior aparte), y **recuperación automática** del nombre y la dirección al completar los dígitos (registro local primero, luego el servicio de consulta). Ya se usa en guías de remisión (transportista y destinatario).

### Confirmaciones del sistema

Las confirmaciones y preguntas (anular, eliminar, pedir un motivo…) usan un diálogo propio (`stores/dialogo.js` + `DialogoHost`), no `confirm()`/`prompt()` del navegador, que los usuarios pueden bloquear. En código: `await dialogo.confirmar('…')` y `await dialogo.pedirTexto('…')`.

### Apariencia (por usuario)

Menú de usuario › **Apariencia** (o *Más* en el celular): **distribución** (tira de opciones, menú lateral, o sin tira ni menú), **modo día/noche** (claro, oscuro, automático según el dispositivo, o por horario configurable) y **color del sistema** (6 paletas). Se guarda en el navegador de cada usuario y se aplica antes de cargar la pantalla. El botón sol/luna de la cabecera alterna el modo manualmente. La tira de opciones se adapta al ancho: las que no caben pasan a un menú «Más» y la opción activa siempre queda visible; junto a ellas aparecen las acciones de creación del módulo (nueva proforma, nueva guía, registrar factura…). Los colores salen de los tokens de `src/style.css` y `src/lib/tema.js`; en componentes se usa `bg-surface` (no `bg-white`) para que respeten el modo oscuro.

### Imágenes de productos (opcionales)

En Productos › crear/editar: *Imagen del producto* (JPG, PNG o WebP, hasta 6 MB; si el servidor tiene GD se reduce a 640 px). Se guarda en `writable/uploads/productos` y se sirve por `GET /api/v1/productos/{id}/imagen` (pública, con caché). Se muestra en el listado de productos, las tarjetas del punto de venta, el carrito y las búsquedas de proformas. Los productos sin imagen siguen mostrándose igual (con su inicial en el listado). Requiere la migración `AddImagenProductos`.

### Punto de venta: áreas dedicadas

- **Cliente** (`ClienteArea`): en el panel de la venta, sin ventanas. Una caja admite cédula/RUC o nombre; si es nuevo, recupera sus datos y solo pide el correo.
- **Productos:** pestañas *Todos / Más vendidos (últimos 60 días) / Favoritos* (estrella por usuario), vista de tarjetas con imagen o lista compacta, búsqueda y escáner.
- **Forma de pago:** botones grandes por forma de pago, importes rápidos (exacto y billetes), teclado numérico para pantallas táctiles y división de pagos; los pagos bancarios piden los datos del documento.

## Crédito a clientes y cuentas por cobrar

- **Ficha del cliente** (admin/supervisor): crédito activo, **cupo**, **plazo** en días y bloqueo manual. Consumidor final no tiene crédito.
- **Punto de venta:** forma de pago **Crédito** (sola o combinada con anticipo). Valida cupo disponible, bloqueo y facturas vencidas; si algo lo impide, un **supervisor puede autorizar** con su usuario y contraseña (autorización de 10 minutos ligada al cliente y al cajero, queda registrada en la cuenta). Al SRI se declara como forma 20 con plazo en días; por tanto cumple la regla del sistema financiero.
- **Cuentas por cobrar:** cartera por edades, detalle por factura, **cobros** repartidos entre las facturas que vencen primero (o las elegidas), **retenciones recibidas** (renta/IVA) registradas como pago de la factura, notas de crédito que reducen el saldo, estado de cuenta (CSV) y tarjeta en el panel.
- **Caja:** los cobros en efectivo suman al efectivo esperado del cierre; las ventas a crédito se muestran aparte.
- **Reglas en Empresa y SRI:** cumplir la regla del sistema financiero al cobrar (facturas de monto alto no se cobran en efectivo) y días de gracia antes de bloquear por vencidas. Sin intereses. Requiere la migración `AddCreditoCuentasPorCobrar`.

## Empleados, cargos y vendedor de la venta

- **Configuración › Empleados y cargos:** registro de empleados (cédula con recuperación automática de datos) con uno o varios **cargos**; los cargos marcados como *vendedor* habilitan al empleado como vendedor de ventas. El **usuario** puede vincularse (opcionalmente) a un empleado; un empleado no necesita usuario.
- **Empresa y SRI › Vendedor de la venta:** *El usuario que registra la venta* (aparece por defecto, con su empleado vinculado, y el cajero puede cambiarlo) o *Designar al empleado vendedor* (obligatorio, para comisiones; en ventas desde una orden se propone el vendedor de la proforma).
- El **número de orden de compra** del cliente (alfanumérico, hasta 20, opcional) sale como campo adicional `OrdenCompra` del XML y en el RIDE; el **archivo** de la orden (imagen o PDF) se adjunta en la venta y se consulta desde Ventas y facturación (migración `AddOrdenCompraVenta`).
- El vendedor y la **observación** de la venta se guardan en la factura, salen como campos adicionales del XML (`vendedor` y `Observacion`) y en el RIDE. Requiere la migración `AddEmpleadosCargos`.

### Plantillas de diseño

Apariencia › **Plantilla de diseño**: *Clásica* (la original) o *SIC versión 2* (identidad del manual: marino `#16233A`, azul `#1E4D8C`, turquesa `#2FB3BC/#1A7880`, Montserrat para títulos, logotipo e isotipo propios en `public/brand/sic3/`). SIC v3 usa menú lateral por módulos con las opciones del módulo como pestañas subrayadas, campana de notificaciones en la cabecera y su pantalla de inicio de sesión. Las plantillas se definen en `src/lib/tema.js` (`PLANTILLAS`) y se guardan por usuario; el modo claro/oscuro y el color se combinan con cualquiera de ellas.

## Agente de sincronización con SQL Anywhere

`sync-agente/` contiene un agente (`sic_sync.py` para productos y stock, `sic_facturas.py` para facturas) en Python (Windows, Linux o macOS) que lee productos y stock de una base Sybase SQL Anywhere por ODBC, con una consulta configurable, y los envía a la API de sincronización con una llave de integración (por lotes, incremental, con reintentos y bitácora). Ver `sync-agente/README.md`.

## Bodega de despacho (stock de una bodega desde otras sucursales)

Empresa y SRI › **Bodega de la que se descuenta el stock**: *La agencia de quien vende* (por defecto), *El vendedor elige la bodega* o *Una sola bodega central*. En el modo «elige», la proforma (y la venta directa en el POS) lleva un selector de **bodega de despacho** y las existencias que se muestran y validan son las de esa bodega; en el modo «central», todas las agencias ven y descuentan el stock de la bodega central. La bodega queda guardada en la proforma, se mantiene en la **orden de venta** y la factura que se emite desde el POS de cualquier sucursal descuenta de esa bodega (kardex con su movimiento); una **nota de crédito** con reingreso devuelve el stock a la misma bodega. Requiere la migración `AddBodegaDespacho`.
