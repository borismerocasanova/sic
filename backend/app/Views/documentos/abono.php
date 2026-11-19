<?php
/** Recibo tipo ticket (80 mm) de un abono o devolución de un plan acumulativo. No es un comprobante tributario. */
$m = static fn ($v) => number_format((float) $v, 2, '.', ',');
$nombre = ($est['nombre_comercial'] ?? '') ?: ($est['nombre'] ?? '') ?: $empresa['razon_social'];
$esAbono = $mov['tipo'] === 'ABONO';
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Recibo <?= esc($plan['numero']) ?></title>
<style>
  @page { size: 80mm auto; margin: 3mm; }
  * { box-sizing: border-box; }
  body { width: 74mm; margin: 0 auto; font-family: 'DejaVu Sans Mono', 'Courier New', monospace; font-size: 10.5px; line-height: 1.35; color: #000; }
  .c { text-align: center; } .r { text-align: right; } .b { font-weight: bold; }
  hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
  table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 1px 0; }
  .big { font-size: 13px; }
  @media screen { body { padding: 8px; background: #fff; } }
</style></head><body>
<div class="c">
  <div class="b big"><?= esc($nombre) ?></div>
  <div>RUC <?= esc($empresa['ruc']) ?></div>
  <?php if (! empty($est['direccion'])): ?><div><?= esc($est['direccion']) ?></div><?php endif; ?>
  <?php if (! empty($est['telefono'])): ?><div>Tel. <?= esc($est['telefono']) ?></div><?php endif; ?>
</div>
<hr>
<div class="c b big"><?= $esAbono ? 'RECIBO DE ABONO' : 'DEVOLUCIÓN' ?></div>
<div class="c">Plan acumulativo <?= esc($plan['numero']) ?></div>
<div>Fecha: <?= esc(date('d/m/Y H:i', strtotime($mov['fecha']))) ?></div>
<div>Cliente: <?= esc($plan['cliente']) ?></div>
<div>C.I./RUC: <?= esc($plan['identificacion']) ?></div>
<div>Recibió: <?= esc($mov['usuario']) ?></div>
<hr>
<table>
  <tr class="b big"><td><?= esc($mov['forma']) ?><?= ! empty($mov['tarjeta_tipo']) ? ' ' . esc($mov['tarjeta_tipo']) : '' ?></td><td class="r">$ <?= $m($mov['monto']) ?></td></tr>
  <?php if (! empty($mov['numero_documento'])): ?><tr><td colspan="2"><?= ['DEPOSITO' => 'Depósito', 'CHEQUE' => 'Cheque'][$mov['tipo_documento']] ?? 'Transferencia' ?> N° <?= esc($mov['numero_documento']) ?></td></tr><?php endif; ?>
  <?php if (! empty($mov['numero_voucher'])): ?><tr><td colspan="2">Voucher <?= esc($mov['numero_voucher']) ?><?= ! empty($mov['tarjeta_lote']) ? ' · Lote ' . esc($mov['tarjeta_lote']) : '' ?></td></tr><?php endif; ?>
</table>
<hr>
<table>
  <tr><td>Acumulado a la fecha</td><td class="r">$ <?= $m($acumulado_hasta) ?></td></tr>
  <?php if ((float) $plan['total_referencial'] > 0): ?><tr><td>Valor de los productos</td><td class="r">$ <?= $m($plan['total_referencial']) ?></td></tr>
  <tr class="b"><td>Pendiente referencial</td><td class="r">$ <?= $m(max(0, (float) $plan['total_referencial'] - $acumulado_hasta)) ?></td></tr><?php endif; ?>
</table>
<hr>
<div class="c" style="font-size: 9px;">Comprobante interno. La factura se emite al completar el plan.</div>
<script>window.addEventListener('load', function () { window.print(); });</script>
</body></html>
