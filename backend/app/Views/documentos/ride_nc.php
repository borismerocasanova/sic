<?php
/** @var array $nota @var array $factura @var array $empresa @var array $est @var array $cliente @var array $ce @var array $detalles @var array $totales */
$m  = static fn ($v) => number_format((float) $v, 2, '.', ',');
$q  = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Nota de crédito <?= esc($nota['numero']) ?></title>
<style>
  @page { margin: 12mm 11mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #111; }
  table { border-collapse: collapse; width: 100%; }
  .box { border: 1px solid #333; border-radius: 6px; padding: 7px 9px; }
  .mut { color: #555; } .lbl { font-weight: bold; }
  h1 { font-size: 13pt; margin: 4px 0 2px; }
  .num { font-size: 12pt; font-weight: bold; letter-spacing: .5px; }
  .det th { background: #e9edf4; border: 1px solid #333; padding: 4px 5px; font-size: 7.5pt; text-align: left; }
  .det td { border: 1px solid #999; padding: 3px 5px; vertical-align: top; }
  .r { text-align: right; }
  .tot td { border: 1px solid #333; padding: 3px 6px; }
  .tot .t { background: #e9edf4; font-weight: bold; }
  .sello { border: 2px solid #b9443a; color: #b9443a; font-weight: bold; text-align: center; padding: 5px; margin-top: 6px; border-radius: 4px; }
</style></head><body>
<table><tr>
  <td style="width:49%; vertical-align: top; padding-right: 8px;">
    <?php if (! empty($logo)): ?><div style="text-align:center; margin-bottom: 6px;"><img src="<?= $logo ?>" style="max-height: 62px; max-width: 100%;" alt=""></div><?php endif; ?>
    <div class="box">
      <div style="font-size: 11pt; font-weight: bold;"><?= esc($empresa['razon_social']) ?></div>
      <?php if (! empty($est['nombre_comercial'])): ?><div class="mut"><?= esc($est['nombre_comercial']) ?></div><?php endif; ?>
      <p style="margin: 6px 0 2px;"><span class="lbl">Dirección Matriz:</span> <?= esc($empresa['direccion_matriz']) ?></p>
      <p style="margin: 2px 0;"><span class="lbl">Dirección Sucursal:</span> <?= esc($est['direccion'] ?? '') ?></p>
      <?php if (! empty($empresa['contribuyente_especial'])): ?><p style="margin: 2px 0;"><span class="lbl">Contribuyente Especial Nro:</span> <?= esc($empresa['contribuyente_especial']) ?></p><?php endif; ?>
      <p style="margin: 2px 0;"><span class="lbl">OBLIGADO A LLEVAR CONTABILIDAD:</span> <?= $empresa['obligado_contabilidad'] ? 'SI' : 'NO' ?></p>
    </div>
  </td>
  <td style="width:51%; vertical-align: top;">
    <div class="box">
      <div><span class="lbl">R.U.C.:</span> <?= esc($empresa['ruc']) ?></div>
      <h1>NOTA DE CRÉDITO</h1>
      <div class="num">No. <?= esc($nota['numero']) ?></div>
      <p style="margin: 6px 0 1px;" class="lbl">NÚMERO DE AUTORIZACIÓN</p>
      <div style="font-size: 7.4pt; word-break: break-all;"><?= $autorizado ? esc($ce['numero_autorizacion'] ?? $ce['clave_acceso']) : '<span style="color:#b9443a">Pendiente de autorización del SRI</span>' ?></div>
      <p style="margin: 5px 0 1px;"><span class="lbl">FECHA Y HORA DE AUTORIZACIÓN:</span> <?= $autorizado && ! empty($ce['fecha_autorizacion']) ? esc(date('d/m/Y H:i:s', strtotime($ce['fecha_autorizacion']))) : '—' ?></p>
      <p style="margin: 1px 0;"><span class="lbl">AMBIENTE:</span> <?= esc($ambiente) ?> · <span class="lbl">EMISIÓN:</span> NORMAL</p>
      <p style="margin: 5px 0 2px;" class="lbl">CLAVE DE ACCESO</p>
      <?php if (! empty($barcode)): ?><img src="<?= $barcode ?>" style="width: 100%; height: 40px;" alt=""><div style="font-size: 7.4pt; text-align: center;"><?= esc($ce['clave_acceso']) ?></div><?php endif; ?>
    </div>
  </td>
</tr></table>
<?php if (! $autorizado): ?><div class="sello">DOCUMENTO PENDIENTE DE AUTORIZACIÓN — sin validez tributaria hasta que el SRI lo autorice</div><?php endif; ?>

<div class="box" style="margin-top: 8px;">
  <table><tr>
    <td style="width: 62%;"><span class="lbl">Razón Social / Nombres y Apellidos:</span> <?= esc($cliente['razon_social']) ?></td>
    <td><span class="lbl">Identificación:</span> <?= esc($cliente['identificacion']) ?></td>
  </tr><tr>
    <td><span class="lbl">Fecha Emisión:</span> <?= esc(date('d/m/Y', strtotime($nota['fecha_emision']))) ?></td>
    <td><span class="lbl">Comprobante que se modifica:</span> FACTURA <?= esc($factura['numero']) ?></td>
  </tr><tr>
    <td><span class="lbl">Fecha Emisión (comprobante a modificar):</span> <?= esc(date('d/m/Y', strtotime($factura['fecha_emision']))) ?></td>
    <td><span class="lbl">Razón de modificación:</span> <?= esc($nota['motivo']) ?></td>
  </tr></table>
</div>

<table class="det" style="margin-top: 8px;">
  <thead><tr><th style="width: 14%;">Cod. Principal</th><th style="width: 9%;" class="r">Cant.</th><th>Descripción</th><th style="width: 14%;" class="r">Precio Unitario</th><th style="width: 10%;" class="r">Descuento</th><th style="width: 14%;" class="r">Precio Total</th></tr></thead>
  <tbody>
  <?php foreach ($detalles as $d): ?>
    <tr><td><?= esc($d['codigo']) ?></td><td class="r"><?= $q($d['cantidad']) ?></td><td><?= esc($d['descripcion']) ?></td>
        <td class="r"><?= number_format((float) $d['precio_unitario'], 4, '.', ',') ?></td>
        <td class="r"><?php $b = (float) $d['cantidad'] * (float) $d['precio_unitario']; echo (float) $d['descuento'] > 0 && $b > 0 ? rtrim(rtrim(number_format((float) $d['descuento'] / $b * 100, 2, '.', ''), '0'), '.') . '%' : '0%'; ?></td>
        <td class="r"><?= $m($d['base_imponible']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<table style="margin-top: 8px;"><tr>
  <td style="vertical-align: top;"></td>
  <td style="width: 46%; vertical-align: top;">
    <table class="tot">
      <?php foreach ($totales['subtotales'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; ?>
      <tr><td>SUBTOTAL SIN IMPUESTOS</td><td class="r"><?= $m($totales['sin_impuestos']) ?></td></tr>
      <?php foreach ($totales['ivas'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; ?>
      <tr class="t"><td class="t">VALOR TOTAL</td><td class="r t"><?= $m($totales['total']) ?></td></tr>
    </table>
  </td>
</tr></table>
</body></html>
