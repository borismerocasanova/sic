<?php
/** @var array $p proforma @var array $est @var array $empresa */
$m = static fn ($v) => number_format((float) $v, 2, '.', ',');
$q = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
$f = static fn ($d) => date('d/m/Y', strtotime($d));
$nombre = ($est['nombre_comercial'] ?? '') ?: $empresa['razon_social'];
$anulada = $p['estado'] === 'ANULADA';
$bases = $ivas = [];
foreach ($p['detalles'] as $d) {
    $k = (float) $d['tarifa'];
    $bases[$k] = ($bases[$k] ?? 0) + (float) $d['base_imponible'];
    $ivas[$k]  = ($ivas[$k] ?? 0) + (float) $d['valor_iva'];
}
krsort($bases);
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title><?= ! empty($p['orden_numero']) ? 'Orden ' . esc($p['orden_numero']) : 'Proforma ' . esc($p['numero']) ?></title>
<style>
  @page { margin: 12mm 12mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #111; }
  table { border-collapse: collapse; width: 100%; }
  .mut { color: #555; } .lbl { font-weight: bold; } .r { text-align: right; }
  .box { border: 1px solid #333; border-radius: 6px; padding: 8px 10px; }
  h1 { font-size: 17pt; margin: 0; letter-spacing: 1px; color: #2C4E99; }
  .det th { background: #e9edf4; border: 1px solid #333; padding: 5px 6px; font-size: 8pt; text-align: left; }
  .det td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; }
  .tot td { border: 1px solid #333; padding: 4px 8px; }
  .tot .t td { background: #e9edf4; font-weight: bold; font-size: 10.5pt; }
  .nota { font-size: 8pt; color: #444; line-height: 1.5; }
  .estado { border: 2px solid #b9443a; color: #b9443a; font-weight: bold; text-align: center; padding: 5px; margin: 8px 0; border-radius: 4px; }
</style></head><body>

<table><tr>
  <td style="width: 55%; vertical-align: top;">
    <?php if (! empty($logo)): ?><img src="<?= $logo ?>" style="max-height: 58px; max-width: 220px;" alt=""><br><?php endif; ?>
    <div style="font-size: 12pt; font-weight: bold; margin-top: 4px;"><?= esc($nombre) ?></div>
    <?php if ($nombre !== $empresa['razon_social']): ?><div class="mut"><?= esc($empresa['razon_social']) ?></div><?php endif; ?>
    <div>RUC <?= esc($empresa['ruc']) ?></div>
    <div class="mut"><?= esc($est['direccion'] ?? $empresa['direccion_matriz']) ?></div>
    <?php if (! empty($est['telefono'])): ?><div class="mut">Tel. <?= esc($est['telefono']) ?></div><?php endif; ?>
    <?php if (! empty($est['email'])): ?><div class="mut"><?= esc($est['email']) ?></div><?php endif; ?>
  </td>
  <td style="vertical-align: top;">
    <div class="box">
      <?php if (! empty($p['orden_numero'])): ?>
        <h1 style="font-size: 15pt;">ORDEN DE VENTA</h1>
        <div style="font-size: 13pt; font-weight: bold;">No. <?= esc($p['orden_numero']) ?></div>
        <div class="mut" style="margin-top: 3px;">Proforma <?= esc($p['numero']) ?> del <?= $f($p['fecha']) ?></div>
        <div style="margin-top: 5px;"><span class="lbl">Orden generada:</span> <?= $f($p['orden_fecha']) ?></div>
      <?php else: ?>
        <h1>PROFORMA</h1>
        <div style="font-size: 13pt; font-weight: bold;">No. <?= esc($p['numero']) ?></div>
        <div style="margin-top: 5px;"><span class="lbl">Fecha:</span> <?= $f($p['fecha']) ?></div>
        <div><span class="lbl">Válida hasta:</span> <?= $f($p['valida_hasta']) ?></div>
      <?php endif; ?>
      <div><span class="lbl">Vendedor:</span> <?= esc($p['vendedor']) ?></div>
      <?php if (! empty($p['vendedor_telefono'])): ?><div><span class="lbl">Celular:</span> <?= esc($p['vendedor_telefono']) ?></div><?php endif; ?>
      <?php if (! empty($p['vendedor_email'])): ?><div><span class="lbl">Correo:</span> <?= esc($p['vendedor_email']) ?></div><?php endif; ?>
    </div>
  </td>
</tr></table>

<?php if ($anulada): ?><div class="estado"><?= ! empty($p['orden_numero']) ? 'ORDEN ANULADA' : 'PROFORMA ANULADA' ?></div><?php elseif ($p['vencida']): ?><div class="estado">PROFORMA VENCIDA — solicite una actualización de precios</div><?php endif; ?>

<div class="box" style="margin-top: 10px;">
  <span class="lbl">Cliente:</span> <?= esc($p['cliente']) ?> &nbsp;·&nbsp; <span class="lbl">C.I./RUC:</span> <?= esc($p['identificacion']) ?>
  <?php if (! empty($p['cliente_telefono'])): ?> &nbsp;·&nbsp; <span class="lbl">Tel.:</span> <?= esc($p['cliente_telefono']) ?><?php endif; ?>
</div>

<table class="det" style="margin-top: 10px;">
  <thead><tr><th style="width: 11%;">Código</th><th>Descripción</th><th style="width: 7%;" class="r">Cant.</th><th style="width: 15%;" class="r">P. unitario (con IVA)</th><th style="width: 14%;" class="r">Total (con IVA)</th></tr></thead>
  <tbody>
  <?php foreach ($p['detalles'] as $d): ?>
    <tr>
      <td><?= esc($d['codigo']) ?></td>
      <td><?= esc($d['descripcion']) ?></td>
      <td class="r"><?= $q($d['cantidad']) ?></td>
      <td class="r"><?= $m($d['precio_con_iva']) ?></td>
      <td class="r"><?= $m($d['total_linea']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<table style="margin-top: 10px;"><tr>
  <td style="width: 55%; vertical-align: top; padding-right: 12px;">
    <?php if (! empty($p['observaciones'])): ?><div class="lbl">Observaciones</div><div class="nota" style="margin-bottom: 8px;"><?= esc($p['observaciones']) ?></div><?php endif; ?>
    <div class="lbl">Condiciones</div>
    <div class="nota">
      <?php if (! empty($p['orden_numero'])): ?>• Orden de venta con precios y cantidades acordados, que ya no se pueden modificar; los precios incluyen IVA.<br>
      <?php else: ?>• Proforma válida hasta el <?= $f($p['valida_hasta']) ?>; los precios incluyen IVA y están sujetos a disponibilidad de stock.<br><?php endif; ?>
      • Este documento no tiene validez tributaria; la factura electrónica se emite al concretar la compra.<br>
      <?php if ((float) $empresa['monto_sistema_financiero'] > 0): ?>• Compras de $<?= $m($empresa['monto_sistema_financiero']) ?> o más deben pagarse por el sistema financiero (transferencia, depósito o tarjeta).<?php endif; ?>
    </div>
  </td>
  <td style="vertical-align: top;">
    <table class="tot">
      <?php foreach ($bases as $t => $b): ?><tr><td>Subtotal <?= rtrim(rtrim(number_format($t, 2), '0'), '.') ?>%</td><td class="r"><?= $m($b) ?></td></tr><?php endforeach; ?>
      <?php foreach ($ivas as $t => $v): if ($t > 0): ?><tr><td>IVA <?= rtrim(rtrim(number_format($t, 2), '0'), '.') ?>%</td><td class="r"><?= $m($v) ?></td></tr><?php endif; endforeach; ?>
      <tr class="t"><td>TOTAL</td><td class="r">$ <?= $m($p['importe_total']) ?></td></tr>
    </table>
  </td>
</tr></table>

</body></html>
