<?php
/** Recibo tipo ticket (80 mm) de una factura o de una nota de venta (documento interno, sin SRI ni IVA discriminado). */
$esNota = ($venta['tipo_comprobante'] ?? '') === 'NV';
$m = static fn ($v) => number_format((float) $v, 2, '.', ',');
$q = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
$fecha = date('d/m/Y H:i', strtotime($venta['fecha_emision']));
$nombre = $est['nombre_comercial'] ?? '' ?: $empresa['razon_social'];
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title><?= $esNota ? 'Nota de venta' : 'Recibo' ?> <?= esc($venta['numero']) ?></title>
<style>
  @page { size: 80mm auto; margin: 3mm; }
  * { box-sizing: border-box; }
  body { width: 74mm; margin: 0 auto; font-family: 'DejaVu Sans Mono', 'Courier New', monospace; font-size: 10.5px; line-height: 1.35; color: #000; }
  .c { text-align: center; } .r { text-align: right; } .b { font-weight: bold; }
  hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
  table { width: 100%; border-collapse: collapse; }
  td { vertical-align: top; padding: 1px 0; }
  .big { font-size: 13px; }
  .sello { border: 1px solid #000; padding: 3px; margin: 6px 0; text-align: center; font-weight: bold; }
  .clave { word-break: break-all; font-size: 9px; }
  @media screen { body { padding: 8px; background: #fff; } }
</style></head><body>

<div class="c">
  <?php if (! empty($logo)): ?><img src="<?= $logo ?>" style="max-height: 46px; max-width: 60mm;" alt=""><br><?php endif; ?>
  <div class="b big"><?= esc($nombre) ?></div>
  <?php if ($nombre !== $empresa['razon_social']): ?><div><?= esc($empresa['razon_social']) ?></div><?php endif; ?>
  <div>RUC <?= esc($empresa['ruc']) ?></div>
  <div><?= esc($est['direccion'] ?? $empresa['direccion_matriz']) ?></div>
  <?php if (! empty($est['telefono'])): ?><div>Tel. <?= esc($est['telefono']) ?></div><?php endif; ?>
  <?php if (! empty($empresa['contribuyente_especial'])): ?><div>Contribuyente Especial Nro. <?= esc($empresa['contribuyente_especial']) ?></div><?php endif; ?>
  <div>Obligado a llevar contabilidad: <?= $empresa['obligado_contabilidad'] ? 'SI' : 'NO' ?></div>
</div>
<hr>
<div class="c b big"><?= $esNota ? 'NOTA DE VENTA' : 'FACTURA' ?></div>
<div class="c b"><?= esc($venta['numero']) ?></div>
<div>Fecha: <?= esc($fecha) ?></div>
<div>Cliente: <?= esc($cliente['razon_social']) ?></div>
<div>C.I./RUC: <?= esc($cliente['identificacion']) ?></div>
<?php if (! empty($cliente['direccion'])): ?><div>Dir.: <?= esc($cliente['direccion']) ?></div><?php endif; ?>
<div>Atendió: <?= esc($vendedor) ?></div>
<hr>
<table>
  <tr class="b"><td>Cant. Descripción</td><td class="r">Total</td></tr>
  <?php foreach ($detalles as $d): ?>
    <tr><td><?= $q($d['cantidad']) ?> x <?= esc($d['descripcion']) ?></td><td class="r"><?= $m($d['base_imponible']) ?></td></tr>
    <tr><td style="padding-left: 10px;" colspan="2">P.U. <?= number_format((float) $d['precio_unitario'], 2, '.', ',') ?><?= (float) $d['descuento'] > 0 ? ' · Dto. ' . $m($d['descuento']) : '' ?></td></tr>
  <?php endforeach; ?>
</table>
<hr>
<table>
  <?php if (! $esNota): foreach ($totales['subtotales'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; endif; ?>
  <?php if ($totales['descuento'] > 0): ?><tr><td>DESCUENTO</td><td class="r"><?= $m($totales['descuento']) ?></td></tr><?php endif; ?>
  <?php if (! $esNota): foreach ($totales['ivas'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; endif; ?>
  <tr class="b big"><td>TOTAL</td><td class="r">$ <?= $m($totales['total']) ?></td></tr>
</table>
<hr>
<table>
  <?php foreach ($pagos as $p): ?><tr><td><?= esc($p['nombre']) ?><?= ! empty($p['tarjeta_tipo']) ? ' ' . esc($p['tarjeta_tipo']) : '' ?></td><td class="r"><?= $m($p['total']) ?></td></tr><?php if (! empty($p['numero_voucher'])): ?><tr><td colspan="2" style="padding-left: 10px;">Voucher <?= esc($p['numero_voucher']) ?><?= ! empty($p['tarjeta_lote']) ? ' · Lote ' . esc($p['tarjeta_lote']) : '' ?></td></tr><?php elseif (! empty($p['tarjeta_lote'])): ?><tr><td colspan="2" style="padding-left: 10px;">Lote <?= esc($p['tarjeta_lote']) ?></td></tr><?php endif; ?><?php if (! empty($p['numero_documento'])): ?><tr><td colspan="2" style="padding-left: 10px;"><?= ['DEPOSITO' => 'Dep.', 'CHEQUE' => 'Cheque'][$p['tipo_documento']] ?? 'Transf.' ?> N° <?= esc($p['numero_documento']) ?></td></tr><?php endif; ?><?php endforeach; ?>
  <?php if ((float) $venta['vuelto'] > 0): ?><tr class="b"><td>Recibido <?= $m($venta['pagado']) ?> · Vuelto</td><td class="r"><?= $m($venta['vuelto']) ?></td></tr><?php endif; ?>
</table>
<hr>
<?php if ($esNota): ?><div class="sello">DOCUMENTO SIN VALOR TRIBUTARIO<br>NO ES FACTURA</div>
<?php else: ?>
<?php if (! $autorizado): ?><div class="sello">PENDIENTE DE AUTORIZACIÓN SRI</div><?php endif; ?>
<div class="b">Ambiente: <?= esc($ambiente) ?> · Emisión: NORMAL</div>
<?php if ($autorizado && ! empty($ce['numero_autorizacion'])): ?><div class="b">Autorización:</div><div class="clave"><?= esc($ce['numero_autorizacion']) ?></div><?php endif; ?>
<?php endif; ?>
<?php if (! $esNota && ! empty($ce['clave_acceso'])): ?>
  <div class="b" style="margin-top: 3px;">Clave de acceso:</div>
  <?php if (! empty($barcode)): ?><img src="<?= $barcode ?>" style="width: 100%; height: 34px;" alt="Código de barras"><?php endif; ?>
  <div class="clave"><?= esc($ce['clave_acceso']) ?></div>
<?php endif; ?>
<hr>
<div class="c">¡Gracias por su compra!<br><?= $esNota ? 'Conserve este recibo como constancia de su compra.' : 'Conserve este recibo. La factura electrónica puede consultarse en el portal del SRI.' ?></div>
<br>
</body></html>
