#!/usr/bin/env python3
"""
Cierres y arqueos de caja: SIC ERP → base local (SQL Anywhere u otra base ODBC).

Baja las cajas cerradas (GET /api/v1/sync/cierres-caja) y las registra en fa_encabezado_arqueo (totales por forma de pago y vales)
y fa_cuerpo_arqueo (conteo de billetes y monedas). Cada cierre se inserta en una transacción y no se repite
(se reconoce por fecha y hora de cierre, usuario, caja, tipo_doc y periodo).

Uso:
    python sic_arqueos.py                   # descarga e importa los cierres nuevos
    python sic_arqueos.py --simular         # muestra qué se importaría, sin escribir
    python sic_arqueos.py --desde 2026-10-01    # ignora la fecha de control y parte de esa fecha

Códigos de salida: 0 correcto · 1 hubo cierres con error · 2 error fatal.
Configuración: sección [arqueos] de config.ini (ver config.ejemplo.ini). Comparte conexión, llave y tabla de control con sic_sync.py.
"""
import argparse
import os
import sys
import urllib.parse

from sic_comun import AQUI, conectar, configurar_log, control_guardar, control_leer, dinero, fecha_hora, leer_config, leer_token, log, obtener, seccion, txt

# Denominaciones por defecto: valor → texto de fa_cuerpo_arqueo.moneda (ajustable en [mapa_monedas])
MONEDAS = {'100': 'BILLETE', '50': 'BILLETE', '20': 'BILLETE', '10': 'BILLETE', '5': 'BILLETE', '2': 'BILLETE', '1': 'BILLETE',
           '0.50': 'MONEDA', '0.25': 'MONEDA', '0.10': 'MONEDA', '0.05': 'MONEDA', '0.01': 'MONEDA'}


def leer_config_arqueos(cp):
    g = lambda k, d='': cp.get('arqueos', k, fallback=d).strip()  # noqa: E731
    return {
        'tarea': g('tarea', 'descargararqueos'),
        'desde_inicial': g('desde_inicial'),
        'tipo_doc': g('tipo_doc', 'ARQ'),
        'periodo': g('periodo', '020'),
        'caja_defecto': g('caja', '1'),
        'vendedor_defecto': g('vendedor_defecto') or None,
        'codigo_cheque': g('codigo_cheque', 'CH'),
        'codigos_tarjeta': {x.strip() for x in g('codigos_tarjeta', '16,19').split(',') if x.strip()},
        'consulta_transaccion': g('consulta_transaccion', 'SELECT COALESCE(MAX(transaccion), 0) + 1 FROM fa_encabezado_arqueo WHERE tipo_doc = ? AND periodo = ?'),
        'cajas': seccion(cp, 'mapa_cajas'),
        'vendedores': {k.upper(): v for k, v in seccion(cp, 'mapa_vendedores').items()},
        'monedas': {**MONEDAS, **seccion(cp, 'mapa_monedas')},
    }


def totales(cierre, x):
    """Totales por columna de fa_encabezado_arqueo. Cheques y tarjetas salen de lo contado en el arqueo."""
    contado = {o['codigo']: o['contado'] for o in cierre.get('otras_formas', [])}
    vendido = {p['codigo']: p['total'] for p in cierre.get('por_forma_pago', [])}
    cheques = contado.get(x['codigo_cheque'], 0.0)
    tarjeta = sum(contado.get(k, 0.0) for k in x['codigos_tarjeta'])
    credito = vendido.get('CR', 0.0)
    return cheques, credito, tarjeta, cierre.get('vales_salida', 0.0)


def lineas_efectivo(cierre, x):
    """(moneda, valor, cantidad) por denominación contada. Si el arqueo fue por total, una sola línea «EFECTIVO»."""
    filas = []
    for valor, cant in sorted((cierre.get('denominaciones') or {}).items(), key=lambda kv: -float(kv[0])):
        if int(cant) > 0:
            filas.append((x['monedas'].get(valor) or x['monedas'].get(str(float(valor))) or 'BILLETE', float(valor), int(cant)))
    if not filas and cierre.get('efectivo_contado', 0) > 0:
        filas.append(('EFECTIVO', float(cierre['efectivo_contado']), 1))
    return filas


def importar_cierre(cur, c, cierre):
    """Inserta un cierre de caja de SIC. Devuelve el número de transacción asignado."""
    x = c['arq']
    cierre_dt = fecha_hora(cierre['fecha_cierre'])
    cajaSic = f"{cierre['establecimiento']}-{cierre['punto_emision']}"
    caja = x['cajas'].get(cajaSic) or x['caja_defecto']
    usuario = cierre['usuario']['nombre']
    vendedor = x['vendedores'].get(usuario.strip().upper()) or x['vendedor_defecto']

    cur.execute(x['consulta_transaccion'], (x['tipo_doc'], x['periodo']))
    transaccion = int(cur.fetchone()[0])
    cheques, credito, tarjeta, vales = totales(cierre, x)

    cur.execute(
        '''INSERT INTO fa_encabezado_arqueo (transaccion, periodo, vendedor, fecha, hora, cheques, credito, tarjeta, vales, usuario, caja, tipo_doc)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?)''',
        (transaccion, x['periodo'], txt(vendedor, 5), cierre_dt.date().isoformat(), cierre_dt.strftime('%H:%M:%S'),
         dinero(cheques), dinero(credito), dinero(tarjeta), dinero(vales), txt(usuario, 50), txt(caja, 5), x['tipo_doc']))
    for moneda, valor, cantidad in lineas_efectivo(cierre, x):
        cur.execute('INSERT INTO fa_cuerpo_arqueo (transaccion, moneda, valor, cantidad, periodo, tipo_doc) VALUES (?,?,?,?,?,?)',
                    (transaccion, txt(moneda, 20), dinero(valor), cantidad, x['periodo'], x['tipo_doc']))  # «id» es autoincrement
    return transaccion


def existe(cur, c, cierre):
    x = c['arq']
    cierre_dt = fecha_hora(cierre['fecha_cierre'])
    caja = x['cajas'].get(f"{cierre['establecimiento']}-{cierre['punto_emision']}") or x['caja_defecto']
    cur.execute('SELECT COUNT(*) FROM fa_encabezado_arqueo WHERE fecha = ? AND hora = ? AND usuario = ? AND caja = ? AND tipo_doc = ? AND periodo = ?',
                (cierre_dt.date().isoformat(), cierre_dt.strftime('%H:%M:%S'), txt(cierre['usuario']['nombre'], 50), txt(caja, 5), x['tipo_doc'], x['periodo']))
    return cur.fetchone()[0] > 0


def descargar_arqueos(c, a):
    x = c['arq']
    desde = control_leer(c, x['tarea'])
    if a.desde:
        desde = a.desde + ' 00:00:00'
    if not desde:
        if not x['desde_inicial']:
            raise SystemExit("Primera descarga: indique [arqueos] desde_inicial (AAAA-MM-DD) o use --desde, para no traer todo el historial.")
        desde = x['desde_inicial'] + ' 00:00:00'
    desde = str(desde)[:19]
    log.info('Descarga de cierres de caja%s · desde: %s', ' (SIMULACIÓN)' if a.simular else '', desde)

    pagina, servidor, nuevos, existentes, errores = 1, None, 0, 0, 0
    con = conectar(c)
    try:
        cur = con.cursor()
        while True:
            r = obtener(c, f"/api/v1/sync/cierres-caja?desde={urllib.parse.quote(desde)}&page={pagina}&limit=100")
            servidor = servidor or r['servidor_hora']
            for cierre in r['items']:
                try:
                    if existe(cur, c, cierre):
                        existentes += 1
                        continue
                    if a.simular:
                        log.info('[simulación] Se importaría el cierre %s de %s (%s): efectivo contado %.2f', cierre['numero'], cierre['usuario']['nombre'], cierre['fecha_cierre'], cierre['efectivo_contado'])
                        nuevos += 1
                        continue
                    n = importar_cierre(cur, c, cierre)
                    con.commit()
                    nuevos += 1
                    log.info('Cierre %s importado como transacción %s.', cierre['numero'], n)
                except Exception as e:  # noqa: BLE001
                    con.rollback()
                    errores += 1
                    log.error('Cierre %s: %s', cierre.get('numero'), e)
            if pagina * r['limit'] >= r['total'] or not r['items']:
                break
            pagina += 1
    finally:
        con.close()

    log.info('Resumen: importados %d · ya existían %d · con error %d', nuevos, existentes, errores)
    if not a.simular and errores == 0 and servidor:
        control_guardar(c, x['tarea'], servidor)
        log.info('Fecha de control de «%s» actualizada a %s.', x['tarea'], servidor)
    return 1 if errores else 0


def main():
    ap = argparse.ArgumentParser(description='Descarga los cierres y arqueos de caja de SIC hacia la base local.')
    ap.add_argument('--config', default=os.path.join(AQUI, 'config.ini'))
    ap.add_argument('--simular', action='store_true', help='muestra qué se importaría, sin escribir')
    ap.add_argument('--desde', help='fecha inicial AAAA-MM-DD (ignora la fecha de control)')
    a = ap.parse_args()

    c = leer_config(a.config)
    c['arq'] = leer_config_arqueos(c['cp'])
    configurar_log(c['log'])
    try:
        if c['token_en_base']:
            c['llave'] = leer_token(c)
        return descargar_arqueos(c, a)
    except SystemExit as e:
        log.error(str(e))
        return 2
    except Exception as e:  # noqa: BLE001
        log.exception('Error inesperado: %s', e)
        return 2


if __name__ == '__main__':
    sys.exit(main())
