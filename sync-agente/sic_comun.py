"""
Funciones comunes del agente SIC: configuración, bitácora, conexión a la base, API y tabla de control.
Las usan sic_sync.py (productos y stock) y sic_facturas.py (facturas).
"""
import configparser
import datetime as dt
import json
import logging
import logging.handlers
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

LOTE_MAX = 500
AQUI = os.path.dirname(os.path.abspath(__file__))
log = logging.getLogger('sic_sync')


# ------------------------------------------------------------------ configuración
def leer_config(ruta):
    cp = configparser.ConfigParser(interpolation=None)
    try:
        with open(ruta, 'rb') as f:
            crudo = f.read()
    except OSError:
        raise SystemExit(f'No se encontró el archivo de configuración: {ruta}')
    try:  # UTF-8 (con o sin BOM, como lo guarda el Bloc de notas) o, si no, ANSI de Windows
        texto = crudo.decode('utf-8-sig')
    except UnicodeDecodeError:
        texto = crudo.decode('cp1252')
    cp.read_string(texto, source=ruta)
    c = {
        'url': cp.get('sic', 'url').rstrip('/'),
        'llave': cp.get('sic', 'llave').strip(),
        'verificar_tls': cp.getboolean('sic', 'verificar_tls', fallback=True),
        'timeout': cp.getint('sic', 'timeout_segundos', fallback=60),
        'lote': min(cp.getint('sic', 'lote', fallback=200), LOTE_MAX),
        'establecimiento': cp.get('sic', 'establecimiento_defecto', fallback='').strip() or None,
        'driver': cp.get('base', 'driver', fallback='odbc').strip().lower(),
        'conexion': cp.get('base', 'conexion').strip(),
        'consulta': cp.get('base', 'consulta_productos').strip(),
        'incremental': cp.getboolean('base', 'incremental', fallback=False),
        # Control de la sincronización en la propia base: tabla con (tarea, token, ultimafecha)
        'estado_en_tabla': cp.get('base', 'estado', fallback='archivo').strip().lower() == 'tabla',
        'tabla': cp.get('base', 'tabla_control', fallback='ctrl_sincronizacion_tareas').strip(),
        'tarea': cp.get('base', 'tarea', fallback='actualizarproductos').strip(),
        'marca_fecha': cp.get('base', 'marca_fecha', fallback='fin').strip().lower(),  # fin | inicio
        'token_en_base': cp.getboolean('base', 'token_en_base', fallback=False),
        'mapa_columnas': {k.strip().lower(): v.strip().lower() for k, v in cp.items('mapa_columnas')} if cp.has_section('mapa_columnas') else {},
        'estado': cp.get('agente', 'archivo_estado', fallback=os.path.join(AQUI, 'estado.json')),
        'log': cp.get('agente', 'archivo_log', fallback=os.path.join(AQUI, 'sic_sync.log')),
        'reintentos': cp.getint('agente', 'reintentos', fallback=3),
        # Correspondencia entre las sucursales de su sistema y los códigos de establecimiento de SIC
        'mapa': {k.strip(): v.strip() for k, v in cp.items('establecimientos')} if cp.has_section('establecimientos') else {},
    }
    c['cp'] = cp  # para las secciones propias de cada tarea (p. ej. [facturas])
    if not c['token_en_base'] and (not c['llave'] or c['llave'].startswith('sic_XXXX')):
        raise SystemExit('Falta la llave de API en [sic] llave (créela en SIC › Configuración › Integraciones).')
    return c


def seccion(cp, nombre):
    return {k.strip().lower(): v.strip() for k, v in cp.items(nombre)} if cp.has_section(nombre) else {}


def configurar_log(ruta):
    log.setLevel(logging.INFO)
    fmt = logging.Formatter('%(asctime)s %(levelname)s %(message)s')
    fh = logging.handlers.RotatingFileHandler(ruta, maxBytes=2_000_000, backupCount=5, encoding='utf-8')
    fh.setFormatter(fmt)
    sh = logging.StreamHandler(sys.stdout)
    sh.setFormatter(fmt)
    log.addHandler(fh)
    log.addHandler(sh)


def conectar(c):
    if c['driver'] == 'sqlite':  # solo para pruebas del agente sin SQL Anywhere
        import sqlite3
        return sqlite3.connect(c['conexion'])
    try:
        import pyodbc
    except ImportError:
        raise SystemExit('Falta pyodbc: pip install pyodbc  (y el controlador ODBC de SQL Anywhere).')
    # c['conexion'] puede ser "DSN=MiBase;UID=dba;PWD=sql" o "DRIVER={SQL Anywhere 17};ServerName=...;DatabaseName=...;UID=...;PWD=..."
    return pyodbc.connect(c['conexion'], timeout=30)


def sql_ahora(c):
    return 'CURRENT_TIMESTAMP' if c['driver'] == 'sqlite' else 'CURRENT TIMESTAMP'


def leer_token(c):
    con = conectar(c)
    try:
        cur = con.cursor()
        top, limit = ('', ' LIMIT 1') if c['driver'] == 'sqlite' else ('TOP 1 ', '')
        cur.execute(f"SELECT {top}token FROM {c['tabla']} WHERE tarea = ? AND token IS NOT NULL AND token <> '' ORDER BY ids DESC{limit}", (c['tarea'],))
        r = cur.fetchone()
    finally:
        con.close()
    if not r or not str(r[0]).strip():
        raise SystemExit(f"No hay token en {c['tabla']} para la tarea «{c['tarea']}». Registre la llave de API en la columna token.")
    return str(r[0]).strip()


def obtener(c, ruta):
    req = urllib.request.Request(c['url'] + ruta, headers={'X-API-Key': c['llave'], 'Accept': 'application/json'})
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
            if e.code in (401, 403, 422):
                raise SystemExit(f'La API rechazó la consulta (HTTP {e.code}): {texto[:300]}')
            ultimo = f'HTTP {e.code}: {texto[:200]}'
        except Exception as e:  # noqa: BLE001
            ultimo = str(e)
        log.warning('Intento %d/%d falló: %s', intento, c['reintentos'], ultimo)
        time.sleep(min(30, 2 ** intento))
    raise SystemExit(f'No se pudo contactar la API tras {c["reintentos"]} intentos: {ultimo}')


def txt(v, n):
    return None if v is None or str(v).strip() == '' else str(v).strip()[:n]


def dinero(v, dec=2):
    return round(float(v or 0), dec)


def control_leer(c, tarea):
    con = conectar(c)
    try:
        cur = con.cursor()
        cur.execute(f"SELECT MAX(ultimafecha) FROM {c['tabla']} WHERE tarea = ?", (tarea,))
        return cur.fetchone()[0]
    finally:
        con.close()


def control_guardar(c, tarea, valor):
    """Fija ultimafecha de la tarea (la crea si no existe)."""
    con = conectar(c)
    try:
        cur = con.cursor()
        cur.execute(f"UPDATE {c['tabla']} SET ultimafecha = ? WHERE tarea = ?", (valor, tarea))
        if cur.rowcount == 0:
            cur.execute(f"INSERT INTO {c['tabla']} (tarea, ultimafecha) VALUES (?, ?)", (tarea, valor))
        con.commit()
    finally:
        con.close()


def fecha_hora(texto):
    d = dt.datetime.strptime(str(texto)[:19], '%Y-%m-%d %H:%M:%S')
    return d
