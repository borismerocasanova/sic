# Publicar SIC ERP en Hostinger

Esta guía deja el sistema en línea y le permite **publicar cada actualización con un solo comando, sin perder datos**.

## 0. Qué necesita

| Requisito | Detalle |
|---|---|
| Plan de Hostinger | Con **acceso SSH** (hPanel › Avanzado › Acceso SSH) y **Cron Jobs**. Sin SSH también se puede: vea la sección 6. |
| PHP | **8.3** (hPanel › Avanzado › Configuración de PHP) con las extensiones `intl`, `mysqli`, `mbstring`, `openssl`, `curl`, `zip`, `xml`, `fileinfo`. |
| Base de datos | MySQL, creada en hPanel. |
| Dominio | Ejemplo: `su-dominio.com` con dos subdominios: `erp.` (pantallas) y `api.` (servidor). |
| En su computador | `git` opcional, `node` 20+, `composer`, `rsync`, `zip` y acceso a internet. |

> **Importante:** en *Configuración de PHP › Opciones de PHP* compruebe que `proc_open` **no** esté en `disable_functions`. Solo se usa para convertir firmas `.p12` antiguas al registrarlas; si no puede habilitarlo, convierta la firma en su computador (`openssl pkcs12 -legacy ...`) antes de subirla.

## 1. Cómo queda organizado

```
/home/u123456789/
├── sic/
│   ├── backend/            ← código del API (FUERA de la carpeta pública)
│   │   ├── .env            ← configuración y secretos del servidor (se crea una vez, nunca se sobrescribe)
│   │   ├── public/         ← único lugar visible desde internet → api.su-dominio.com
│   │   └── writable/       ← logos, firma cifrada, comprobantes, logs (se conserva en cada actualización)
│   ├── respaldos/          ← respaldos de base de datos y código
│   └── datos/              ← CSV de importación (solo durante la carga inicial; luego se borra)
└── domains/su-dominio.com/public_html/erp/   ← frontend → erp.su-dominio.com
```

El API vive en `https://api.su-dominio.com/api/v1/…` y las pantallas en `https://erp.su-dominio.com`.

## 2. Primera instalación (una sola vez)

### 2.1 Subdominios y SSL (hPanel)
1. **Dominios › Subdominios**: cree `erp` (carpeta `public_html/erp`) y `api`.
2. Para `api`, la carpeta pública debe ser **`~/sic/backend/public`**. Si hPanel le deja elegir la carpeta, escriba esa ruta. Si solo permite carpetas dentro de `public_html`, por SSH reemplace la carpeta creada por un enlace:
   ```bash
   cd ~/domains/su-dominio.com/public_html
   rm -rf api && ln -s ~/sic/backend/public api
   ```
   (el servidor sigue enlaces simbólicos; si no lo hiciera, consulte con soporte de Hostinger).
3. **Seguridad › SSL**: active el SSL gratuito en ambos subdominios y active **Forzar HTTPS**.

### 2.2 Base de datos
hPanel › **Bases de datos › MySQL**: cree la base y su usuario (Hostinger antepone un prefijo: `u123456789_sic`). Anote nombre, usuario y clave.

### 2.3 SSH
hPanel › **Avanzado › Acceso SSH**: actívelo y anote IP, puerto (normalmente `65002`) y usuario. Recomendado: agregue su clave pública (`~/.ssh/id_ed25519.pub`) para no escribir la clave cada vez.

### 2.4 Configurar el script de publicación (en su computador)
```bash
cp deploy/deploy.conf.example deploy/deploy.conf
nano deploy/deploy.conf       # IP, puerto, usuario, rutas y URL del API
```

### 2.5 Crear el `.env` del servidor
```bash
ssh -p 65002 u123456789@IP
mkdir -p ~/sic/backend ~/sic/respaldos
nano ~/sic/backend/.env       # pegue deploy/env.production.example y complete los valores
chmod 600 ~/sic/backend/.env
```
Genere la clave JWT con `openssl rand -hex 48` y péguela en `jwt.secret`.

### 2.6 Primera publicación
```bash
deploy/deploy.sh
```
Compila el frontend, prepara el API sin dependencias de desarrollo, lo sube y ejecuta las migraciones (crean las tablas).

### 2.7 Datos iniciales y llave de cifrado (en el servidor, por SSH)
```bash
cd ~/sic/backend
php spark key:generate                    # llave de cifrado de la firma → ¡RESPÁLDELA!
php spark db:seed InitialSeeder           # catálogos SRI, formas de pago, bancos y usuario admin (muestra su clave inicial una vez)
```
Para importar agencias, productos y usuarios del sistema anterior, suba **temporalmente** la carpeta `datos/` (contiene claves en texto plano):
```bash
# desde su computador
scp -P 65002 -r datos u123456789@IP:~/sic/datos
# en el servidor
cd ~/sic/backend && php spark sic:importar --dry-run && php spark sic:importar --admins diana,john
rm -rf ~/sic/datos                        # bórrela al terminar
```
### 2.8 Verificar
* `https://api.su-dominio.com/` debe responder `{"sistema":"SIC ERP API","version":"v1"}`.
* Abra `https://erp.su-dominio.com`, ingrese como `admin` con la clave que mostró el seeder y cámbiela.
* Complete **Empresa y SRI** (consultar RUC, sincronizar establecimientos, firma electrónica) y **Bancos y cuentas**.

## 3. Publicar actualizaciones

Después de cada cambio (nuevas pantallas, correcciones, nuevas opciones):

```bash
deploy/deploy.sh                    # todo
deploy/deploy.sh --solo-frontend    # solo pantallas (lo más habitual)
deploy/deploy.sh --solo-backend     # solo el API
deploy/deploy.sh --prueba           # ensayo: muestra qué cambiaría, sin tocar el servidor
```

Qué hace, en orden: compila → **respalda la base de datos y el código del servidor** → sube solo lo que cambió → ejecuta **solo las migraciones nuevas** → limpia la caché. Nunca toca `.env`, `writable/` (logos, firma electrónica, comprobantes, logs) ni los datos.

Se recomienda guardar el código en Git (`git init`, un `commit` por cambio y una *etiqueta* por versión publicada) para poder volver atrás.

## 4. Cambios en la base de datos SIN perder datos

**Regla de oro:** las migraciones que ya existen son la base y **no se vuelven a editar**. Todo cambio de estructura (una tabla o columna nueva) va en una migración **nueva**, que se aplica una sola vez y conserva los datos.

```bash
cd backend
php spark make:migration AgregarCampoXAClientes     # crea app/Database/Migrations/<fecha>_AgregarCampoXAClientes.php
```
```php
public function up(): void
{
    $this->forge->addColumn('clientes', [
        'fecha_nacimiento' => ['type' => 'DATE', 'null' => true],   // las filas existentes quedan en NULL
    ]);
}
public function down(): void { $this->forge->dropColumn('clientes', 'fecha_nacimiento'); }
```
Pruébela primero en su computador (`php spark migrate`) y luego publique: `deploy/deploy.sh` la aplica en el servidor.

**Nunca en producción:** `php spark migrate:refresh`, `migrate:rollback` ni `db:seed DemoSeeder` (borran o ensucian datos).
**Es seguro repetir:** `db:seed InitialSeeder` (no duplica) y `sic:importar` (actualiza por código; no pisa el stock ni los usuarios ya creados).

> En su computador, si su base local se creó con versiones anteriores de las migraciones, haga **una última vez** `php spark migrate:refresh` + `db:seed InitialSeeder` + `sic:importar`. Desde ahí el esquema queda fijo y todo cambio entra por migraciones nuevas.

## 5. Respaldos

* **Automático antes de cada publicación:** `~/sic/respaldos/bd-<fecha>.sql.gz` y `codigo-<fecha>.tgz` (se conservan los 10 últimos).
* **Diario:** suba el script y programe una tarea cron (hPanel › Avanzado › Cron Jobs, todos los días a las 03:00):
  ```bash
  scp -P 65002 deploy/servidor/respaldar-bd.sh u123456789@IP:~/sic/
  # Comando del cron:
  /bin/bash /home/u123456789/sic/respaldar-bd.sh >> /home/u123456789/sic/respaldos/cron.log 2>&1
  ```
* **Fuera del servidor:** descargue periódicamente `~/sic/respaldos`, `~/sic/backend/writable/uploads` (logos, firma cifrada, comprobantes) y su `encryption.key`. Un respaldo que vive solo en el mismo hosting no protege de un fallo del hosting.
* **Restaurar** (por SSH): `gunzip < bd-FECHA.sql.gz | mysql -u USUARIO -p BASE`. Para volver al código anterior: extraiga `codigo-FECHA.tgz` sobre `~/sic/backend`.

## 6. Sin SSH (solo Administrador de archivos y cron)

1. En su computador: `deploy/deploy.sh --zip` (genera `deploy/salida/sic-backend-….zip` y `sic-frontend-….zip`).
2. hPanel › **Archivos › Administrador de archivos**: suba y **extraiga** el zip del frontend en `public_html/erp` y el del backend en `sic/backend` (no borre `.env` ni `writable/`).
3. Migraciones: hPanel › **Cron Jobs** › cree una tarea de «cada minuto» con
   `/usr/bin/php /home/u123456789/sic/backend/spark migrate >> /home/u123456789/sic/respaldos/migrate.log 2>&1`,
   espere un minuto, revise el log y **elimine la tarea**.
4. Antes de actualizar, exporte la base desde **phpMyAdmin › Exportar**.

## 7. Seguridad (lista de verificación)

- [ ] `CI_ENVIRONMENT = production` en el `.env` del servidor.
- [ ] `.env` con permisos `600`; no está dentro de la carpeta pública.
- [ ] `jwt.secret` largo y aleatorio; `encryption.key` generada en el servidor y respaldada.
- [ ] `cors.allowedOrigins` solo con su dominio del frontend.
- [ ] La carpeta `datos/` borrada del servidor tras importar.
- [ ] Contraseña de `admin` cambiada; usuarios importados con cambio de clave obligatorio.
- [ ] HTTPS forzado en ambos subdominios.
- [ ] Respaldos diarios activos y copias fuera del hosting.

## 7b. Cambiar la URL del API sin recompilar

El frontend lee la URL del API del archivo **`config.js`** que está junto a `index.html` (en la carpeta del frontend del servidor). Para apuntarlo a otro servidor basta editarlo ahí:

```js
window.SIC_CONFIG = { API_URL: 'https://api1.su-dominio.com/api/v1' }
```
Recargue con `Ctrl+Shift+R`. (`VITE_API_URL` solo se aplica al compilar con `npm run build`; el `.env` del frontend **no** se lee en el navegador.) En el servidor del API, `cors.allowedOrigins` debe ser el origen del frontend (por ejemplo `https://web.su-dominio.com`).

## 8. Problemas frecuentes

| Síntoma | Qué revisar |
|---|---|
| Error 500 en el API | `~/sic/backend/writable/logs/` (último archivo); versión de PHP 8.3; permisos de `writable/`; que exista el `.env`. |
| Las peticiones van al mismo dominio del frontend (`/api/v1` en vez del API) | Falta `config.js` o su `API_URL` está vacío (sección 7b). El `.env` del frontend solo vale al compilar. |
| «Error de red» / CORS en la pantalla | `cors.allowedOrigins` debe ser exactamente `https://erp.su-dominio.com` (sin `/` final); la URL del API en `deploy.conf` (`API_URL`) y volver a publicar el frontend. |
| Al recargar `/pos` aparece 404 | Falta el `.htaccess` en la carpeta del frontend (publique de nuevo el frontend). |
| `Undefined constant MYSQLI_…` | Active `mysqli` en Configuración de PHP. |
| Cambios que no se ven | Recargue con `Ctrl+Shift+R`; `index.html` no se guarda en caché pero el navegador puede conservar la pestaña anterior. |
| «No se pudo convertir la firma» | Habilite `proc_open`/`openssl` o convierta el `.p12` localmente (sección 0). |
