<?php
/** Recibo tipo ticket (80 mm) del cierre y arqueo de caja. */
$m = static fn ($v) => number_format((float) $v, 2, '.', ',');
$nombre = ($est['nombre_comercial'] ?? '') ?: $empresa['razon_social'];
$tipos = ['DEPOSITO' => 'Depósito', 'GASTO_VARIOS' => 'Gastos varios', 'AUTORIZACION_GERENCIA' => 'Autorización gerencia', 'RETIRO' => 'Retiro', 'INGRESO' => 'Ingreso'];
$efectivoVentas = 0.0;
foreach ($c['por_forma_pago'] as $p) { if ($p['es_efectivo']) { $efectivoVentas += $p['total']; } }
$efectivoVentas += $c['vuelto_entregado'];
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Cierre de caja <?= esc($c['numero']) ?></title>
<style>
  @page { size: 80mm auto; margin: 3mm; }
  * { box-sizing: border-box; }
  body { width: 74mm; margin: 0 auto; font-family: 'DejaVu Sans Mono', 'Courier New', monospace; font-size: 10.5px; line-height: 1.35; color: #000; }
  .c { text-align: center; } .r { text-align: right; } .b { font-weight: bold; }
  hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
  table { width: 100%; border-collapse: collapse; }
  td { vertical-align: top; padding: 1px 0; }
  .big { font-size: 13px; }
  .firma { margin-top: 26px; border-top: 1px solid #000; text-align: center; padding-top: 2px; }
  @media screen { body { padding: 8px; background: #fff; } }
</style></head><body>
<div class="c">
  <div class="b big"><?= esc($nombre) ?></div>
  <div>RUC <?= esc($empresa['ruc']) ?></div>
  <div><?= esc($c['agencia']) ?> · <?= esc($c['establecimiento']) ?>-<?= esc($c['punto_emision']) ?></div>
</div>
<hr>
<div class="c b big">CIERRE Y ARQUEO DE CAJA</div>
<div class="c b"><?= esc($c['numero']) ?></div>
<div>Cajero: <?= esc($c['usuario']['nombre']) ?></div>
<div>Apertura: <?= date('d/m/Y H:i', strtotime($c['fecha_apertura'])) ?></div>
<div>Cierre: <?= date('d/m/Y H:i', strtotime($c['fecha_cierre'])) ?></div>
<hr>
<?php
$grupos = ['VENTAS' => [], 'COBROS_CREDITO' => [], 'PLANES' => []];
foreach ($c['por_forma_pago'] as $p) { $grupos[$p['origen'] ?? 'VENTAS'][] = $p; }
$quitar = static fn ($n) => preg_replace('/^(Cobros de crédito|Planes acumulativos) · /u', '', $n);
?>
<div class="b">VENTAS (<?= (int) $c['num_ventas'] ?>)</div>
<table>
  <?php foreach ($grupos['VENTAS'] as $p): ?><tr><td><?= esc($quitar($p['nombre'])) ?></td><td class="r"><?= $m($p['total']) ?></td></tr><?php endforeach; ?>
  <tr class="b"><td>Total vendido</td><td class="r"><?= $m($c['total_ventas']) ?></td></tr>
</table>
<?php if ($grupos['COBROS_CREDITO']): ?>
<hr>
<div class="b">COBROS DE CRÉDITO</div>
<table>
  <?php foreach ($grupos['COBROS_CREDITO'] as $p): ?><tr><td><?= esc($quitar($p['nombre'])) ?></td><td class="r"><?= $m($p['total']) ?></td></tr><?php endforeach; ?>
</table>
<?php endif; ?>
<?php if ($grupos['PLANES']): ?>
<hr>
<div class="b">PLANES ACUMULATIVOS (<?= (int) $c['planes_acumulativos']['num_abonos'] ?> abonos)</div>
<table>
  <?php foreach ($grupos['PLANES'] as $p): ?><tr><td><?= esc($quitar($p['nombre'])) ?></td><td class="r"><?= $m($p['total']) ?></td></tr><?php endforeach; ?>
  <?php if ($c['planes_acumulativos']['devoluciones'] > 0): ?><tr><td>(Abonos <?= $m($c['planes_acumulativos']['abonos']) ?> − devoluciones <?= $m($c['planes_acumulativos']['devoluciones']) ?>)</td><td></td></tr><?php endif; ?>
  <tr class="b"><td>Neto planes</td><td class="r"><?= $m($c['planes_acumulativos']['abonos'] - $c['planes_acumulativos']['devoluciones']) ?></td></tr>
</table>
<?php endif; ?>
<hr>
<div class="b">CUADRE DE EFECTIVO</div>
<table>
  <tr><td>Efectivo inicial</td><td class="r"><?= $m($c['efectivo_inicial']) ?></td></tr>
  <tr><td>+ Efectivo recibido</td><td class="r"><?= $m($efectivoVentas) ?></td></tr>
  <?php if ($c['vuelto_entregado'] > 0): ?><tr><td>− Vuelto entregado</td><td class="r"><?= $m($c['vuelto_entregado']) ?></td></tr><?php endif; ?>
  <?php if ($c['devoluciones_efectivo'] > 0): ?><tr><td>− Devoluciones</td><td class="r"><?= $m($c['devoluciones_efectivo']) ?></td></tr><?php endif; ?>
  <?php if ($c['vales_ingreso'] > 0): ?><tr><td>+ Vales de ingreso</td><td class="r"><?= $m($c['vales_ingreso']) ?></td></tr><?php endif; ?>
  <?php if ($c['vales_salida'] > 0): ?><tr><td>− Vales de caja</td><td class="r"><?= $m($c['vales_salida']) ?></td></tr><?php endif; ?>
  <tr class="b"><td>Efectivo esperado</td><td class="r"><?= $m($c['efectivo_esperado']) ?></td></tr>
</table>
<?php if ($c['vales']): ?>
<hr><div class="b">VALES DE CAJA</div>
<table>
  <?php foreach ($c['vales'] as $v): if ($v['estado'] !== 'REGISTRADO') { continue; } ?>
    <tr><td><?= esc($v['numero']) ?> <?= esc($tipos[$v['tipo']] ?? $v['tipo']) ?></td><td class="r"><?= $v['tipo'] === 'INGRESO' ? '+' : '−' ?><?= $m($v['monto']) ?></td></tr>
    <tr><td colspan="2" style="padding-left: 8px;"><?= esc($v['concepto']) ?><?= $v['banco'] ? ' · ' . esc($v['banco']) : '' ?><?= $v['referencia'] ? ' · Pap. ' . esc($v['referencia']) : '' ?><?= ! empty($v['autorizado_por']) ? ' · Autorizó: ' . esc($v['autorizado_por']) : '' ?></td></tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<hr>
<div class="b">ARQUEO DE EFECTIVO</div>
<table>
  <?php foreach ((array) $c['denominaciones'] as $den => $n): ?><tr><td>$<?= esc((string) $den) ?> × <?= (int) $n ?></td><td class="r"><?= $m((float) $den * (int) $n) ?></td></tr><?php endforeach; ?>
  <tr class="b"><td>Efectivo contado</td><td class="r"><?= $m($c['efectivo_contado']) ?></td></tr>
  <tr class="b big"><td>Diferencia</td><td class="r"><?= $m($c['diferencia']) ?></td></tr>
</table>
<?php if ($c['otras_formas']): ?>
<hr><div class="b">OTRAS FORMAS DE PAGO</div>
<table>
  <tr class="b"><td></td><td class="r">Esperado</td><td class="r">Contado</td></tr>
  <?php foreach ($c['otras_formas'] as $o): ?>
    <tr><td><?= esc($o['nombre']) ?></td><td class="r"><?= $m($o['esperado']) ?></td><td class="r"><?= $m($o['contado']) ?></td></tr>
    <?php if ($o['diferencia'] != 0): ?><tr><td colspan="3" class="r">Diferencia <?= $m($o['diferencia']) ?></td></tr><?php endif; ?>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php if ($c['observaciones']): ?><hr><div>Obs.: <?= esc($c['observaciones']) ?></div><?php endif; ?>
<div class="firma">Cajero: <?= esc($c['usuario']['nombre']) ?></div>
<div class="firma">Supervisor</div>
</body></html>
