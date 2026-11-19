<?php
/** @var array $venta @var array $empresa @var array $est @var array $cliente @var array $ce @var array $detalles @var array $pagos @var array $totales */
$m  = static fn ($v) => number_format((float) $v, 2, '.', ',');
$pu = static function ($v) { // 2 a 4 decimales: sin ceros de más
    $t = rtrim(number_format((float) $v, 4, '.', ','), '0');

    return substr($t, -2, 1) === '.' || substr($t, -1) === '.' ? str_pad($t, strlen($t) + (substr($t, -1) === '.' ? 2 : 1), '0') : $t;
};
$q  = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
$fecha = date('d/m/Y H:i', strtotime($venta['fecha_emision']));
$dirEst = $est['direccion'] ?? '';
$rimpe = ['RIMPE_EMPRENDEDOR' => 'CONTRIBUYENTE RÉGIMEN RIMPE', 'RIMPE_NEGOCIO_POPULAR' => 'CONTRIBUYENTE NEGOCIO POPULAR - RÉGIMEN RIMPE'][$empresa['regimen']] ?? null;
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Factura <?= esc($venta['numero']) ?></title>
<style>
  @page { margin: 12mm 11mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #111; }
  table { border-collapse: collapse; width: 100%; }
  .box { border: 1px solid #333; border-radius: 6px; padding: 7px 9px; }
  .mut { color: #555; }
  .lbl { font-weight: bold; }
  h1 { font-size: 13pt; margin: 4px 0 2px; }
  .num { font-size: 12pt; font-weight: bold; letter-spacing: .5px; }
  .det { table-layout: fixed; }
  .det th { background: #e9edf4; border: 1px solid #333; padding: 3px 3px; font-size: 7pt; text-align: left; }
  .det td { border: 1px solid #999; padding: 2px 3px; vertical-align: top; font-size: 7.5pt; word-wrap: break-word; }
  .r { text-align: right; }
  .det td.s { font-size: 7pt; }
  .det td.nw { white-space: nowrap; overflow: hidden; }
  .tot td { border: 1px solid #333; padding: 3px 6px; }
  .tot .t { background: #e9edf4; font-weight: bold; }
  .ttl { font-weight: bold; background: #e9edf4; border: 1px solid #333; padding: 3px 6px; }
</style></head><body>

<table><tr>
  <td style="width:49%; vertical-align: top; padding-right: 8px;">
    <?php if (! empty($logo)): ?><div style="text-align:center; margin-bottom: 6px;"><img src="<?= $logo ?>" style="max-height: 62px; max-width: 100%;" alt=""></div><?php endif; ?>
    <div class="box">
      <div style="font-size: 11pt; font-weight: bold;"><?= esc($empresa['razon_social']) ?></div>
      <?php if (! empty($est['nombre_comercial'])): ?><div class="mut"><?= esc($est['nombre_comercial']) ?></div><?php endif; ?>
      <p style="margin: 6px 0 2px;"><span class="lbl">Dirección Matriz:</span> <?= esc($empresa['direccion_matriz']) ?></p>
      <p style="margin: 2px 0;"><span class="lbl">Dirección Sucursal:</span> <?= esc($dirEst) ?></p>
      <?php if (! empty($est['telefono'])): ?><p style="margin: 2px 0;"><span class="lbl">Teléfono:</span> <?= esc($est['telefono']) ?></p><?php endif; ?>
      <?php if (! empty($empresa['contribuyente_especial'])): ?><p style="margin: 2px 0;"><span class="lbl">Contribuyente Especial Nro:</span> <?= esc($empresa['contribuyente_especial']) ?></p><?php endif; ?>
      <p style="margin: 2px 0;"><span class="lbl">OBLIGADO A LLEVAR CONTABILIDAD:</span> <?= $empresa['obligado_contabilidad'] ? 'SI' : 'NO' ?></p>
      <?php if (! empty($empresa['agente_retencion'])): ?><p style="margin: 2px 0;"><span class="lbl">Agente de Retención:</span> Resolución No. <?= esc($empresa['agente_retencion']) ?></p><?php endif; ?>
      <?php if ($rimpe): ?><p style="margin: 2px 0;" class="lbl"><?= esc($rimpe) ?></p><?php endif; ?>
    </div>
  </td>
  <td style="width:51%; vertical-align: top;">
    <div class="box">
      <div><span class="lbl">R.U.C.:</span> <span style="font-size: 10.5pt;"><?= esc($empresa['ruc']) ?></span></div>
      <h1>F A C T U R A</h1>
      <div class="num">No. <?= esc($venta['numero']) ?></div>
      <p style="margin: 6px 0 1px;" class="lbl">NÚMERO DE AUTORIZACIÓN</p>
      <div style="font-size: 7.4pt; word-break: break-all;"><?= esc(($autorizado ? ($ce['numero_autorizacion'] ?? null) : null) ?: ($ce['clave_acceso'] ?? '')) ?></div>
      <p style="margin: 5px 0 1px;"><span class="lbl">FECHA Y HORA DE AUTORIZACIÓN:</span> <?= $autorizado && ! empty($ce['fecha_autorizacion']) ? esc(date('d/m/Y H:i:s', strtotime($ce['fecha_autorizacion']))) : '' ?></p>
      <p style="margin: 1px 0;"><span class="lbl">AMBIENTE:</span> <?= esc($ambiente) ?></p>
      <p style="margin: 1px 0;"><span class="lbl">EMISIÓN:</span> NORMAL</p>
      <p style="margin: 5px 0 2px;" class="lbl">CLAVE DE ACCESO</p>
      <?php if (! empty($barcode)): ?><img src="<?= $barcode ?>" style="width: 100%; height: 40px;" alt="Código de barras"><div style="font-size: 7.4pt; text-align: center; letter-spacing: .3px;"><?= esc($ce['clave_acceso']) ?></div><?php endif; ?>
    </div>
  </td>
</tr></table>


<div class="box" style="margin-top: 8px;">
  <table><tr>
    <td style="width: 62%;"><span class="lbl">Razón Social / Nombres y Apellidos:</span> <?= esc($cliente['razon_social']) ?></td>
    <td><span class="lbl">Identificación:</span> <?= esc($cliente['identificacion']) ?></td>
  </tr><tr>
    <td><span class="lbl">Fecha Emisión:</span> <?= esc($fecha) ?></td>
    <td><span class="lbl">Dirección:</span> <?= esc($cliente['direccion'] ?? '') ?></td>
  </tr></table>
</div>

<?php $conMarca = (bool) array_filter(array_column($detalles, 'marca')); $conModelo = (bool) array_filter(array_column($detalles, 'modelo')); // columnas solo si algún ítem las tiene
$maxDesc = (int) floor((63 - ($conMarca ? 11 : 0) - ($conModelo ? 13 : 0)) * 0.95); // caracteres que caben en una línea de la descripción ?>
<table class="det" style="margin-top: 8px;">
  <thead><tr><th style="width: 7%;">Código</th><th>Descripción</th><?php if ($conMarca): ?><th style="width: 11%;">Marca</th><?php endif; ?><?php if ($conModelo): ?><th style="width: 13%;">Modelo</th><?php endif; ?><th style="width: 6%;" class="r">Cant.</th><th style="width: 10%;" class="r">P. Unit.</th><th style="width: 8%;" class="r">Desc.</th><th style="width: 8%;" class="r">Total</th></tr></thead>
  <tbody>
  <?php foreach ($detalles as $d): ?>
    <tr><td><?= esc($d['codigo']) ?></td><td class="nw"><?= esc(mb_strimwidth((string) $d['descripcion'], 0, $maxDesc, '…', 'UTF-8')) ?><?php if (! empty($d['info_producto'])): ?><br><span class="mut"><?= esc($d['info_producto']) ?></span><?php endif; ?></td>
        <?php if ($conMarca): ?><td><?= esc($d['marca'] ?? '') ?></td><?php endif; ?><?php if ($conModelo): ?><td><?= esc($d['modelo'] ?? '') ?></td><?php endif; ?>
        <td class="r"><?= $q($d['cantidad']) ?></td><td class="r"><?= $pu($d['precio_unitario']) ?></td><td class="r s"><?= $m($d['descuento']) ?></td><td class="r s"><?= $m($d['base_imponible']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<table style="margin-top: 8px;"><tr>
  <td style="width: 55%; vertical-align: top; padding-right: 10px;">
    <div class="ttl">Información Adicional</div>
    <table style="border: 1px solid #333; border-top: 0;"><tr><td style="padding: 5px 7px;">
      <?php if (! empty($cliente['email'])): ?><div><span class="lbl">Email:</span> <?= esc($cliente['email']) ?></div><?php endif; ?>
      <?php if (! empty($cliente['telefono'])): ?><div><span class="lbl">Teléfono:</span> <?= esc($cliente['telefono']) ?></div><?php endif; ?>
      <div><span class="lbl">Vendedor:</span> <?= esc($vendedor) ?></div>
      <?php if (! empty($venta['orden_compra_numero'])): ?><div><span class="lbl">Orden de compra:</span> <?= esc($venta['orden_compra_numero']) ?></div><?php endif; ?>
      <?php if (! empty($venta['observaciones'])): ?><div><span class="lbl">Observaciones:</span> <?= esc($venta['observaciones']) ?></div><?php endif; ?>
    </td></tr></table>

    <table class="det" style="margin-top: 8px;"><thead><tr><th>Forma de pago</th><th class="r" style="width: 28%;">Valor</th></tr></thead><tbody>
      <?php foreach ($pagos as $p): ?><tr><td><?= esc($p['forma_pago_codigo'] == '01' && $totales['total'] ? 'Otros con utilización del Sistema Financiero': $p['nombre']) ?><?php if (! empty($p['tarjeta_tipo'])): ?><br><span class="mut"><?= esc($p['tarjeta_tipo']) ?><?= ! empty($p['banco_tarjeta']) ? ' · ' . esc($p['banco_tarjeta']) : '' ?><?= ! empty($p['numero_voucher']) ? ' · Voucher ' . esc($p['numero_voucher']) : '' ?><?= ! empty($p['tarjeta_lote']) ? ' · Lote ' . esc($p['tarjeta_lote']) : '' ?></span><?php endif; ?><?php if (! empty($p['numero_documento'])): ?><br><span class="mut"><?= ['DEPOSITO' => 'Depósito', 'CHEQUE' => 'Cheque'][$p['tipo_documento']] ?? 'Transferencia' ?> N° <?= esc($p['numero_documento']) ?><?= ! empty($p['entidad_origen']) ? ' · ' . esc($p['entidad_origen']) : '' ?></span><?php endif; ?></td><td class="r"><?= $m($p['total']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </td>
  <td style="vertical-align: top;">
    <table class="tot">
      <?php foreach ($totales['subtotales'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; ?>
      <tr><td>SUBTOTAL SIN IMPUESTOS</td><td class="r"><?= $m($totales['sin_impuestos']) ?></td></tr>
      <tr><td>DESCUENTO</td><td class="r"><?= $m($totales['descuento']) ?></td></tr>
      <?php foreach ($totales['ivas'] as [$etq, $val]): ?><tr><td><?= esc($etq) ?></td><td class="r"><?= $m($val) ?></td></tr><?php endforeach; ?>
      <tr class="t"><td>VALOR TOTAL</td><td class="r">$ <?= $m($totales['total']) ?></td></tr>
    </table>
  </td>
</tr></table>

<?php if (! empty($empresa['ride_leyenda'])): ?>
<div style="margin-top: 10px; background: #cfe0f3; border: 1px solid #9db7d3; padding: 6px 8px; font-size: 7.5pt; font-weight: bold; text-align: justify;"><?= nl2br(esc($empresa['ride_leyenda'])) ?></div>
<?php endif; ?>

</body></html>
