#!/usr/bin/env bash
# Publica SIC ERP en Hostinger (o cualquier hosting con SSH).
#
#   deploy/deploy.sh                 compila y publica backend + frontend (respalda, migra y limpia caché)
#   deploy/deploy.sh --solo-frontend solo el frontend (cambios de pantallas)
#   deploy/deploy.sh --solo-backend  solo el API
#   deploy/deploy.sh --sin-migrar    no ejecuta migraciones
#   deploy/deploy.sh --prueba        muestra qué se copiaría, sin cambiar nada en el servidor
#   deploy/deploy.sh --zip           NO usa SSH: deja deploy/salida/*.zip para subir por el Administrador de archivos
#
# Los datos nunca se borran: .env, writable/ (logos, firma, comprobantes, logs) y la base de datos no se tocan,
# salvo las migraciones NUEVAS, que solo agregan o modifican estructura.
set -euo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
cd "$RAIZ"

FRONT=1; BACK=1; MIGRAR=1; PRUEBA=0; ZIP=0
for a in "$@"; do
  case "$a" in
    --solo-frontend) BACK=0 ;;
    --solo-backend)  FRONT=0 ;;
    --sin-migrar)    MIGRAR=0 ;;
    --prueba)        PRUEBA=1 ;;
    --zip)           ZIP=1 ;;
    -h|--help)       sed -n '2,13p' "$0"; exit 0 ;;
    *) echo "Opción desconocida: $a"; exit 1 ;;
  esac
done

if [[ -f deploy/deploy.conf ]]; then source deploy/deploy.conf
elif [[ $ZIP -eq 0 ]]; then echo "Falta deploy/deploy.conf (copie deploy/deploy.conf.example)"; exit 1
else API_URL="${API_URL:-https://api.su-dominio.com/api/v1}"; fi

PASO() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
STAGE="$RAIZ/deploy/.stage"
SALIDA="$RAIZ/deploy/salida"
FECHA="$(date +%Y%m%d-%H%M%S)"
RSH="ssh -p ${SSH_PORT:-22} -o StrictHostKeyChecking=accept-new"
DEST="${SSH_USER:-}@${SSH_HOST:-}"
RSYNC_OPC=(-rlptz --delete --human-readable)
[[ $PRUEBA -eq 1 ]] && RSYNC_OPC+=(--dry-run --itemize-changes)

rm -rf "$STAGE" && mkdir -p "$STAGE"

# ---------------------------------------------------------------- compilación
if [[ $FRONT -eq 1 ]]; then
  PASO "Compilando el frontend (API: $API_URL)"
  ( cd frontend && npm ci --no-audit --no-fund && VITE_API_URL="$API_URL" npm run build )
  mkdir -p "$STAGE/frontend" && rsync -a frontend/dist/ "$STAGE/frontend/"
  # config.js en tiempo de ejecución con la URL del API (también se puede editar luego en el servidor)
  printf "window.SIC_CONFIG = { API_URL: '%s' }\n" "$API_URL" > "$STAGE/frontend/config.js"
fi

if [[ $BACK -eq 1 ]]; then
  PASO "Preparando el backend (sin dependencias de desarrollo)"
  mkdir -p "$STAGE/backend"
  rsync -a \
    --exclude '/vendor' --exclude '/.env' --exclude '/writable/' --exclude '/tests' --exclude '/builds' \
    --exclude '/.git*' --exclude '/phpunit*' backend/ "$STAGE/backend/"
  # La estructura de writable/ se crea vacía; su contenido (logos, firma, comprobantes) nunca se envía
  mkdir -p "$STAGE/backend/writable"/{cache,debugbar,logs,session,uploads}
  cp backend/writable/.htaccess "$STAGE/backend/writable/" 2>/dev/null || true
  ( cd "$STAGE/backend" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress )
fi

# ---------------------------------------------------------------- modo sin SSH
if [[ $ZIP -eq 1 ]]; then
  PASO "Generando paquetes .zip en deploy/salida"
  mkdir -p "$SALIDA"
  [[ $FRONT -eq 1 ]] && ( cd "$STAGE/frontend" && zip -qr "$SALIDA/sic-frontend-$FECHA.zip" . )
  [[ $BACK  -eq 1 ]] && ( cd "$STAGE/backend"  && zip -qr "$SALIDA/sic-backend-$FECHA.zip" . )
  ls -lh "$SALIDA" | tail -n +2
  echo; echo "Suba y extraiga cada zip en su carpeta (vea deploy/GUIA-HOSTINGER.md, sección «Sin SSH»)."
  exit 0
fi

# ---------------------------------------------------------------- publicación
PASO "Comprobando la conexión con el servidor"
$RSH "$DEST" "echo conectado; mkdir -p '$REMOTE_BACKUPS'" >/dev/null

if [[ $PRUEBA -eq 0 && $BACK -eq 1 ]]; then
  PASO "Respaldo previo (base de datos y código)"
  $RSH "$DEST" bash -s <<REMOTO
set -e
cd '$REMOTE_BACKEND'
if [[ -f .env ]]; then
  val() { grep -E "^\$1 *=" .env | head -1 | sed -E "s/^[^=]+= *//; s/^['\"]//; s/['\"] *\$//"; }
  DB=\$(val database.default.database); US=\$(val database.default.username); PW=\$(val database.default.password); HO=\$(val database.default.hostname)
  mysqldump -h "\$HO" -u "\$US" -p"\$PW" --single-transaction --routines "\$DB" 2>/dev/null | gzip > '$REMOTE_BACKUPS/bd-$FECHA.sql.gz' && echo "BD respaldada: bd-$FECHA.sql.gz"
  tar --exclude=vendor --exclude=writable -czf '$REMOTE_BACKUPS/codigo-$FECHA.tgz' . && echo "Código respaldado: codigo-$FECHA.tgz"
  # conserva los 10 respaldos más recientes de cada tipo
  ls -1t '$REMOTE_BACKUPS'/bd-*.sql.gz 2>/dev/null | tail -n +11 | xargs -r rm -f
  ls -1t '$REMOTE_BACKUPS'/codigo-*.tgz 2>/dev/null | tail -n +11 | xargs -r rm -f
else
  echo "Primera publicación: aún no hay .env en el servidor, se omite el respaldo."
fi
REMOTO
fi

if [[ $BACK -eq 1 ]]; then
  PASO "Publicando el backend"
  $RSH "$DEST" "mkdir -p '$REMOTE_BACKEND'"
  rsync "${RSYNC_OPC[@]}" -e "$RSH" \
    --exclude '/.env' --exclude '/writable/' \
    "$STAGE/backend/" "$DEST:$REMOTE_BACKEND/"
  # Crea las carpetas de writable si no existen (sin tocar su contenido)
  [[ $PRUEBA -eq 0 ]] && $RSH "$DEST" "cd '$REMOTE_BACKEND' && mkdir -p writable/{cache,debugbar,logs,session,uploads} && chmod -R u+rwX,g+rwX writable"
fi

if [[ $FRONT -eq 1 ]]; then
  PASO "Publicando el frontend"
  $RSH "$DEST" "mkdir -p '$REMOTE_FRONTEND'"
  rsync "${RSYNC_OPC[@]}" -e "$RSH" "$STAGE/frontend/" "$DEST:$REMOTE_FRONTEND/"
fi

if [[ $PRUEBA -eq 0 && $BACK -eq 1 ]]; then
  if [[ $MIGRAR -eq 1 ]]; then
    PASO "Migraciones de base de datos (solo las nuevas; los datos se conservan)"
    $RSH "$DEST" "cd '$REMOTE_BACKEND' && $REMOTE_PHP spark migrate && $REMOTE_PHP spark migrate:status | tail -n 8"
  fi
  PASO "Limpiando caché"
  $RSH "$DEST" "cd '$REMOTE_BACKEND' && $REMOTE_PHP spark cache:clear || true"
fi

rm -rf "$STAGE"
PASO "Listo ✔  ${PRUEBA:+(simulación) }$(date '+%d/%m/%Y %H:%M')"
