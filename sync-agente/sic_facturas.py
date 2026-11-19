#!/usr/bin/env python3
"""
Facturas autorizadas: SIC ERP → base local (SQL Anywhere u otra base ODBC).

Baja las facturas autorizadas por el SRI (GET /api/v1/sync/facturas) y las registra en fa_encabezado, fa_cuerpo_doc y fa_pago.
Cada factura se inserta en una transacción y no se repite (se identifica por cod_acceso).

Uso:
    python sic_facturas.py                  # descarga e importa las facturas nuevas
    python sic_facturas.py --simular        # muestra qué se importaría, sin escribir
    python sic_facturas.py --desde 2026-10-01   # ignora la fecha de control y parte de esa fecha

Códigos de salida: 0 correcto · 1 hubo facturas con error · 2 error fatal.
Configuración: sección [facturas] de config.ini (ver config.ejemplo.ini). Comparte conexión, llave y tabla de control con sic_sync.py.
"""
import argparse
import datetime as dt
import os
import sys
import urllib.parse

from sic_comun import AQUI, conectar, configurar_log, control_guardar, control_leer, dinero, fecha_hora, leer_config, leer_token, log, obtener, seccion, txt


def leer_config_facturas(cp):
    g = lambda k, d='': cp.get('facturas', k, fallback=d).strip()  # noqa: E731
    return {
        'tarea': g('tarea', 'descargarfacturas'),
        'desde_inicial': g('desde_inicial'),
        'tipo_doc': g('tipo_doc', 'FAC'),
        'tipo': g('tipo', '01'),
        'periodo': g('periodo', '020'),
        'usuario': g('usuario', 'SIC-WEB'),
        'caja': g('caja') or None,
        'vendedor_defecto': g('vendedor_defecto') or None,
        'precio_lista': int(g('precio_lista', '1') or 1),
        'codigo_pago_otros': g('codigo_pago_otros', '2'),
        'consulta_transaccion': g('consulta_transaccion', 'SELECT COALESCE(MAX(transaccion), 0) + 1 FROM fa_encabezado WHERE tipo_doc = ? AND periodo = ?'),
        'consulta_cliente': g('consulta_cliente'),
        'pagos': {**{'01': '1', '19': '6'}, **seccion(cp, 'mapa_pagos')},
        'vendedores': {k.upper(): v for k, v in seccion(cp, 'mapa_vendedores').items()},
        'sucursales': seccion(cp, 'mapa_sucursales'),
    }


def importar_factura(cur, c, f):
    """Inserta una factura de SIC en fa_encabezado, fa_cuerpo_doc y fa_pago. Devuelve el número de transacción asignado."""
    x = c['fac']
    emi = fecha_hora(f['fecha_emision'])
    estab, punto = f['establecimiento'], f['punto_emision']
    suc = x['sucursales'].get(estab, estab.lstrip('0') or '0')

    cur.execute(x['consulta_transaccion'], (x['tipo_doc'], x['periodo']))
    transaccion = int(cur.fetchone()[0])

    cliente = None
    if x['consulta_cliente']:
        cur.execute(x['consulta_cliente'], (f['cliente']['identificacion'],))
        r = cur.fetchone()
        cliente = int(r[0]) if r and r[0] is not None else None

    # Crédito: el valor a crédito va a «financia» y su plazo a «dias»; el resto son pagos
    financia = sum(p['total'] for p in f['pagos'] if p.get('credito'))
    dias = max([p.get('plazo') or 0 for p in f['pagos'] if p.get('credito')] or [0])
    vence = (emi + dt.timedelta(days=dias)).date()
    vendedor = x['vendedores'].get((f.get('vendedor') or '').strip().upper()) or x['vendedor_defecto']
    cli = f['cliente']
    fa = f.get('fecha_autorizacion')

    cur.execute(
        '''INSERT INTO fa_encabezado (transaccion, nun_fac, punto, establecimiento, tipo_doc, tipo, periodo, vendedor, caja, fechae, fechav, hora, comentario, usuario,
               proforma, nombrefinal, direccionfinal, rucfinal, dias, autorizacion, doc_dos, nun_fac_dos, cliente, telefonofinal, financia, transporte, transaccion2,
               sucursal, compensacion, sucursal2, cod_acceso, fecha_autoriza, ambiente, emailfinal, errorautoriza)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)''',
        (transaccion, txt(f['secuencial'], 10), txt(punto, 3), txt(estab, 3), x['tipo_doc'], x['tipo'], x['periodo'], txt(vendedor, 5), txt(x['caja'], 5),
         emi.date().isoformat(), vence.isoformat(), emi.strftime('%H:%M:%S'), txt(f.get('observaciones'), 250), x['usuario'],
         None, txt(cli['razon_social'], 100), txt(cli['direccion'], 150), txt(cli['identificacion'], 13), dias, txt(f.get('numero_autorizacion'), 49), None,
         txt(f.get('orden_compra'), 20), cliente, txt(cli.get('telefono'), 50), dinero(financia), 0, None,
         txt(suc, 3), 0, None, txt(f['clave_acceso'], 49), txt(fa and str(fa)[:19], 20), txt(f['ambiente'], 1), txt(cli.get('email'), 75), None))

    for d in f['detalles']:
        costo = dinero(d.get('costo'), 6)
        cur.execute(
            '''INSERT INTO fa_cuerpo_doc (producto, costo, total, transporte, periodo, comentario, precio, impuesto, transaccion, tipo_doc, cantidad, sucursal,
                   pdescuento, costof, timpuesto, financia) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)''',
            (txt(d['codigo'], 20), costo, dinero(d['base_imponible'], 6), 0, x['periodo'], None, x['precio_lista'], dinero(d['tarifa_iva']), transaccion, x['tipo_doc'],
             dinero(d['cantidad']), txt(suc, 4), dinero(d.get('descuento_pct'), 6), costo, dinero(d['valor_iva'], 6), 0))

    for p in f['pagos']:
        if p.get('credito'):
            continue
        codigo = x['pagos'].get(p['forma_pago'], x['codigo_pago_otros'])
        cur.execute(
            '''INSERT INTO fa_pago (codigo_pago, fechae, fechav, pago, banco, recibo, transaccion, tipo_doc, periodo, vdescuento, rfuente, riva, rfuentet, ncuenta,
                   numero, tarjeta, caja, vendedor, sucursal) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)''',
            (txt(codigo, 4), emi.date().isoformat(), emi.date().isoformat(), dinero(p['total']), None, None, transaccion, x['tipo_doc'], x['periodo'], 0, 0, 0, 0,
             txt(p.get('cuenta_destino'), 25), txt(p.get('numero_documento'), 20), None, txt(x['caja'], 5), txt(vendedor, 5), txt(suc, 3)))
    return transaccion


def descargar_facturas(c, a):
    """Baja las facturas autorizadas desde SIC y las registra en las tablas de facturación locales."""
    x = c['fac']
    desde = control_leer(c, x['tarea'])
    if a.desde:
        desde = a.desde + ' 00:00:00'
    if not desde:
        if not x['desde_inicial']:
            raise SystemExit("Primera descarga: indique [facturas] desde_inicial (AAAA-MM-DD) o use --desde, para no traer todo el historial.")
        desde = x['desde_inicial'] + ' 00:00:00'
    desde = str(desde)[:19]
    log.info('Descarga de facturas%s · desde: %s', ' (SIMULACIÓN)' if a.simular else '', desde)

    pagina, servidor, nuevas, existentes, anuladas, errores = 1, None, 0, 0, 0, 0
    con = conectar(c)
    try:
        cur = con.cursor()
        while True:
            r = obtener(c, f"/api/v1/sync/facturas?desde={urllib.parse.quote(desde)}&page={pagina}&limit=100")
            servidor = servidor or r['servidor_hora']  # la hora del servidor al inicio: nada queda sin ver entre corridas
            for f in r['items']:
                try:
                    cur.execute('SELECT COUNT(*) FROM fa_encabezado WHERE cod_acceso = ?', (f['clave_acceso'],))
                    if cur.fetchone()[0]:
                        existentes += 1
                        if f.get('anulada'):
                            log.warning('Factura %s ya está en la base local pero fue ANULADA en SIC: anúlela manualmente.', f['numero'])
                        continue
                    if f.get('anulada'):
                        anuladas += 1
                        continue
                    if a.simular:
                        log.info('[simulación] Se importaría la factura %s (%s) por %.2f', f['numero'], f['cliente']['razon_social'], f['importe_total'])
                        nuevas += 1
                        continue
                    n = importar_factura(cur, c, f)
                    con.commit()
                    nuevas += 1
                    log.info('Factura %s importada como transacción %s.', f['numero'], n)
                except Exception as e:  # noqa: BLE001
                    con.rollback()
                    errores += 1
                    log.error('Factura %s: %s', f.get('numero'), e)
            if pagina * r['limit'] >= r['total'] or not r['items']:
                break
            pagina += 1
    finally:
        con.close()

    log.info('Resumen: importadas %d · ya existían %d · anuladas omitidas %d · con error %d', nuevas, existentes, anuladas, errores)
    if not a.simular and errores == 0 and servidor:
        control_guardar(c, x['tarea'], servidor)
        log.info('Fecha de control de «%s» actualizada a %s.', x['tarea'], servidor)
    return 1 if errores else 0


def main():
    ap = argparse.ArgumentParser(description='Descarga las facturas autorizadas de SIC hacia la base local.')
    ap.add_argument('--config', default=os.path.join(AQUI, 'config.ini'))
    ap.add_argument('--simular', action='store_true', help='muestra qué se importaría, sin escribir')
    ap.add_argument('--desde', help='fecha inicial AAAA-MM-DD (ignora la fecha de control)')
    a = ap.parse_args()

    c = leer_config(a.config)
    c['fac'] = leer_config_facturas(c['cp'])
    configurar_log(c['log'])
    try:
        if c['token_en_base']:
            c['llave'] = leer_token(c)
        return descargar_facturas(c, a)
    except SystemExit as e:
        log.error(str(e))
        return 2
    except Exception as e:  # noqa: BLE001
        log.exception('Error inesperado: %s', e)
        return 2


if __name__ == '__main__':
    sys.exit(main())
