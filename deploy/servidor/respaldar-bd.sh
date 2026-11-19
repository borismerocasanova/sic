#!/usr/bin/env bash
# Respaldo diario de la base de datos de SIC ERP. Se instala EN EL SERVIDOR (vea deploy/GUIA-HOSTINGER.md, «Respaldos»).
# Lee las credenciales del .env del backend, guarda un .sql.gz y conserva los últimos 14.
set -euo pipefail
BACKEND="${1:-$HOME/sic/backend}"
DESTINO="${2:-$HOME/sic/respaldos}"
mkdir -p "$DESTINO"
val() { grep -E "^$1 *=" "$BACKEND/.env" | head -1 | sed -E "s/^[^=]+= *//; s/^['\"]//; s/['\"] *\$//"; }
BD="$(val database.default.database)"; US="$(val database.default.username)"
PW="$(val database.default.password)"; HO="$(val database.default.hostname)"
ARCHIVO="$DESTINO/bd-diario-$(date +%Y%m%d).sql.gz"
mysqldump -h "$HO" -u "$US" -p"$PW" --single-transaction --routines "$BD" | gzip > "$ARCHIVO"
chmod 600 "$ARCHIVO"
ls -1t "$DESTINO"/bd-diario-*.sql.gz | tail -n +15 | xargs -r rm -f
echo "Respaldo: $ARCHIVO ($(du -h "$ARCHIVO" | cut -f1))"
