#!/usr/bin/env python3
"""
Agente de sincronización SIC ERP <- Sybase SQL Anywhere (u otra base ODBC).

Lee productos y existencias con una consulta SQL que usted define en config.ini y los envía
a la API de SIC (POST /api/v1/sync/productos) con una llave de integración.

Uso:
    python sic_sync.py                      # sincroniza según config.ini
    python sic_sync.py --simular            # valida en el servidor sin guardar
    python sic_sync.py --completo           # ignora la última sincronización (envía todo)
    python sic_sync.py --config otra.ini    # usa otro archivo de configuración
    python sic_sync.py --probar             # solo prueba la conexión a la base y a la API
    (las facturas de SIC hacia la base local están en sic_facturas.py)

Códigos de salida: 0 correcto · 1 hubo productos con error · 2 error fatal (conexión, configuración).
Requiere Python 3.8+ y, para SQL Anywhere, el paquete pyodbc y el controlador ODBC de SQL Anywhere.
"""
import argparse
import datetime as dt
import decimal
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request

from sic_comun import AQUI, LOTE_MAX, conectar, configurar_log, control_guardar, leer_config, leer_token, log, sql_ahora  # noqa: F401

CAMPOS = {
    'codigo', 'nombre', 'modelo', 'tipo', 'codigo_barras', 'activo', 'categoria', 'categoria_id', 'marca', 'marca_id', 'tarifa_iva',
    'pvp', 'precio', 'precio_minimo_pvp', 'precio_minimo', 'costo', 'margen_minimo_pct', 'stock', 'stock_minimo',
}
RE_CAST = re.compile(r'^cast\(\s*(?:\w+\.)?(\w+)\s+as\b', re.I)
NUMERICOS = {'tarifa_iva', 'pvp', 'precio', 'precio_minimo_pvp', 'precio_minimo', 'costo', 'margen_minimo_pct', 'stock', 'stock_minimo'}


def valor(v):
    """Convierte tipos de la base a tipos JSON."""
    if v is None:
        return None
    if isinstance(v, decimal.Decimal):
        return float(v)
    if isinstance(v, (dt.datetime, dt.date)):
        return v.isoformat()
    if isinstance(v, bytes):
        return v.decode('utf-8', 'replace')
    if isinstance(v, str):
        return v.strip()
    return v


def nombre_columna(c, crudo):
    """Nombre de campo de la API a partir del nombre de la columna (con alias, sin alias, p. ej. «cast(costo as varchar)»)."""
    n = str(crudo).strip().lower()
    m = RE_CAST.match(n)
    if m:
        n = m.group(1).lower()
    if '.' in n and ' ' not in n:
        n = n.split('.')[-1]
    if n in ('grupo', 'marca') and n not in c['mapa_columnas']:  # son códigos del sistema anterior: sin mapa explícito NO deben viajar como nombres (crearía grupos/marcas con un código por nombre)
        return {'grupo': 'categoria_id', 'marca': 'marca_id'}[n]
    return c['mapa_columnas'].get(n, n)


def preparar_tabla_control(c, completo):
    """Asegura la fila de la tarea (la crea con fecha antigua si no existe) y devuelve la fecha actual de control."""
    con = conectar(c)
    try:
        cur = con.cursor()
        cur.execute(f"SELECT MAX(ultimafecha) FROM {c['tabla']} WHERE tarea = ?", (c['tarea'],))
        f = cur.fetchone()[0]
        if f is None:
            cur.execute(f"INSERT INTO {c['tabla']} (tarea, ultimafecha) VALUES (?, '1900-01-01 00:00:00')", (c['tarea'],))
            con.commit()
            log.info('Se creó la fila de control de la tarea «%s» (primera carga completa).', c['tarea'])
            f = '1900-01-01 00:00:00'
        elif completo:
            cur.execute(f"UPDATE {c['tabla']} SET ultimafecha = '1900-01-01 00:00:00' WHERE tarea = ?", (c['tarea'],))
            con.commit()
            log.info('Carga completa: la fecha de control de «%s» se reinició.', c['tarea'])
        return f
    finally:
        con.close()


def marcar_fin(c, momento_inicio):
    """Actualiza ultimafecha de la tarea (fecha de término de la sincronización, o de inicio si así se configuró)."""
    con = conectar(c)
    try:
        cur = con.cursor()
        if c['marca_fecha'] == 'inicio':
            cur.execute(f"UPDATE {c['tabla']} SET ultimafecha = ? WHERE tarea = ?", (momento_inicio, c['tarea']))
        else:
            cur.execute(f"UPDATE {c['tabla']} SET ultimafecha = {sql_ahora(c)} WHERE tarea = ?", (c['tarea'],))
        con.commit()
    finally:
        con.close()


def leer_productos(c, desde):
    con = conectar(c)
    try:
        cur = con.cursor()
        if c['estado_en_tabla']:
            cur.execute(c['consulta'])  # el filtro por fecha ya está dentro de la consulta (subconsulta a la tabla de control)
        elif c['incremental']:
            # La fecha se pasa a cada «?» de la consulta (p. ej. producto modificado O stock modificado)
            n = c['consulta'].count('?')
            cur.execute(c['consulta'], (desde or '1900-01-01 00:00:00',) * max(1, n))
        else:
            cur.execute(c['consulta'])
        columnas = [nombre_columna(c, d[0]) for d in cur.description]
        desconocidas = [x for x in columnas if x not in CAMPOS and x != 'establecimiento']
        if desconocidas:
            log.info('Columnas que no se envían (no son campos de la API): %s', ', '.join(sorted(set(desconocidas))))
        if 'codigo' not in columnas:
            raise SystemExit('La consulta debe devolver una columna «codigo».')
        filas = cur.fetchall()
    finally:
        con.close()
    return columnas, filas


def numero(v):
    """Acepta números o textos numéricos (p. ej. CAST(... AS VARCHAR) con coma o punto decimal)."""
    if v is None or isinstance(v, (int, float)):
        return v
    t = str(v).strip().replace(' ', '')
    if t == '':
        return None
    if ',' in t and '.' in t:
        t = t.replace('.', '').replace(',', '.') if t.rfind(',') > t.rfind('.') else t.replace(',', '')
    else:
        t = t.replace(',', '.')
    try:
        return float(t)
    except ValueError:
        return v  # la API lo rechazará con un mensaje claro


def codigo_establecimiento(c, bruto):
    """Código de agencia de SIC (3 dígitos) a partir de la sucursal de su sistema, o None si no corresponde."""
    if bruto is None or str(bruto).strip() == '':
        return c['establecimiento']
    b = str(bruto).strip()
    b = c['mapa'].get(b, b)
    return b.zfill(3) if b.isdigit() else None


def armar_items(c, columnas, filas):
    """Una fila por producto; si hay varias filas por producto con distinto «establecimiento», se agrupa su stock."""
    items = {}
    for fila in filas:
        d = {col: valor(v) for col, v in zip(columnas, fila)}
        codigo = str(d.get('codigo') or '').strip()
        if not codigo:
            continue
        item = items.setdefault(codigo, {'codigo': codigo})
        bruto = d.pop('establecimiento', None)
        estab = codigo_establecimiento(c, bruto)
        if 'stock' in d and bruto not in (None, '') and estab is None:
            log.warning('Sucursal «%s» sin correspondencia con un establecimiento de SIC (producto %s): defínala en [establecimientos].', bruto, codigo)
            d.pop('stock')
        for k, v in d.items():
            if k not in CAMPOS or k == 'codigo' or k == 'stock':
                continue
            if k == 'tarifa_iva' and isinstance(v, str) and not v.replace('.', '', 1).replace(',', '', 1).isdigit():
                v = 0 if v.strip().upper() in ('N', 'NO', 'EX', 'E') else 15  # texto tipo «S/N»: N = sin IVA
            item[k] = numero(v) if k in NUMERICOS else v
        if 'stock' in d and d['stock'] is not None:
            st = numero(d['stock'])
            if isinstance(st, (int, float)) and st < 0:
                log.info('Producto %s: stock negativo (%s) en origen, se envía 0.', codigo, st)
                st = 0.0
            if estab:
                item.setdefault('stock_establecimientos', []).append({'establecimiento': estab, 'stock': st})
            else:
                item['stock'] = st  # la API exige «establecimiento» si hay varios activos
        if 'activo' in item and item['activo'] is not None:
            item['activo'] = str(item['activo']).strip().upper() in ('1', 'S', 'SI', 'Y', 'YES', 'TRUE', 'T', 'A', 'ACTIVO')
    return list(items.values())


def enviar(c, lote, simular):
    cuerpo = json.dumps({'productos': lote, 'simular': simular}).encode('utf-8')
    req = urllib.request.Request(
        c['url'] + '/api/v1/sync/productos', data=cuerpo, method='POST',
        headers={'Content-Type': 'application/json', 'X-API-Key': c['llave'], 'Accept': 'application/json'},
    )
    ctx = None
    if not c['verificar_tls']:
        import ssl
        ctx = ssl._create_unverified_context()
    ultimo = None
    for intento in range(1, c['reintentos'] + 1):
        try:
            with urllib.request.urlopen(req, timeout=c['timeout'], context=ctx) as r:
                return json.loads(r.read().decode('utf-8'))
        except urllib.error.HTTPError as e:
            texto = e.read().decode('utf-8', 'replace')
            if e.code in (401, 403, 422):  # no tiene sentido reintentar
                raise SystemExit(f'La API rechazó el envío (HTTP {e.code}): {texto[:300]}')
            ultimo = f'HTTP {e.code}: {texto[:200]}'
        except Exception as e:  # red caída, tiempo agotado…
            ultimo = str(e)
        log.warning('Intento %d/%d falló: %s', intento, c['reintentos'], ultimo)
        time.sleep(min(30, 2 ** intento))
    raise SystemExit(f'No se pudo contactar la API tras {c["reintentos"]} intentos: {ultimo}')


def probar_api(c):
    req = urllib.request.Request(c['url'] + '/api/v1/sync/catalogos', headers={'X-API-Key': c['llave'], 'Accept': 'application/json'})
    with urllib.request.urlopen(req, timeout=c['timeout']) as r:
        data = json.loads(r.read().decode('utf-8'))
    return [e['codigo'] for e in data.get('establecimientos', [])]


def leer_estado(ruta):
    try:
        with open(ruta, encoding='utf-8') as f:
            return json.load(f).get('ultima_sincronizacion')
    except Exception:
        return None


def guardar_estado(ruta, momento):
    with open(ruta, 'w', encoding='utf-8') as f:
        json.dump({'ultima_sincronizacion': momento}, f)


def main():
    ap = argparse.ArgumentParser(description='Sincroniza productos y stock hacia SIC ERP.')
    ap.add_argument('--config', default=os.path.join(AQUI, 'config.ini'))
    ap.add_argument('--simular', action='store_true', help='valida en el servidor sin guardar')
    ap.add_argument('--completo', action='store_true', help='ignora la última sincronización')
    ap.add_argument('--probar', action='store_true', help='prueba la conexión a la base y a la API')
    a = ap.parse_args()

    c = leer_config(a.config)
    configurar_log(c['log'])
    inicio = (dt.datetime.now() - dt.timedelta(minutes=1)).strftime('%Y-%m-%d %H:%M:%S')  # margen por si hay cambios en curso

    try:
        if a.probar:
            con = conectar(c)
            con.close()
            log.info('Base de datos: conexión correcta.')
            log.info('API: correcta. Establecimientos activos: %s', ', '.join(probar_api(c)) or '(ninguno)')
            return 0

        if c['token_en_base']:
            c['llave'] = leer_token(c)
        if c['estado_en_tabla']:
            if a.completo and a.simular:
                log.warning('--completo con --simular no reinicia la fecha de control; se simula la carga incremental.')
            desde = preparar_tabla_control(c, a.completo and not a.simular)
        else:
            desde = None if a.completo else leer_estado(c['estado'])
        log.info('Inicio%s · desde: %s', ' (SIMULACIÓN)' if a.simular else '', desde or 'todo')
        columnas, filas = leer_productos(c, desde)
        items = armar_items(c, columnas, filas)
        log.info('Productos a enviar: %d', len(items))

        total = {'creado': 0, 'actualizado': 0, 'sin_cambios': 0, 'error': 0}
        for i in range(0, len(items), c['lote']):
            lote = items[i:i + c['lote']]
            r = enviar(c, lote, a.simular)
            for k in total:
                total[k] += r['resumen'].get(k, 0)
            for x in r['resultados']:
                if x['resultado'] == 'error':
                    log.error('Producto %s: %s', x['codigo'], x.get('mensaje'))
            log.info('Lote %d-%d enviado.', i + 1, i + len(lote))

        log.info('Resumen: creados %(creado)d · actualizados %(actualizado)d · sin cambios %(sin_cambios)d · con error %(error)d', total)
        # La marca de tiempo solo avanza si se aplicó de verdad y sin errores
        if not a.simular and total['error'] == 0:
            if c['estado_en_tabla']:
                marcar_fin(c, inicio)
                log.info('Fecha de control actualizada en %s (tarea «%s»).', c['tabla'], c['tarea'])
            elif c['incremental']:
                guardar_estado(c['estado'], inicio)
        return 1 if total['error'] else 0
    except SystemExit as e:
        log.error(str(e))
        return 2
    except Exception as e:  # noqa: BLE001
        log.exception('Error inesperado: %s', e)
        return 2


if __name__ == '__main__':
    sys.exit(main())
