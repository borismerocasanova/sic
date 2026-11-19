<?php
/** @var array $ret @var array $empresa @var array $est @var array $proveedor @var array $factura @var array $detalles @var array $ce */
$m = static fn ($v) => number_format((float) $v, 2, '.', ',');
$tipos = ['01' => 'FACTURA', '02' => 'NOTA DE VENTA', '03' => 'LIQUIDACIÓN DE COMPRA', '99' => 'COMPROBANTE'];
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Retención <?= esc($ret['numero']) ?></title>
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
      <?php if (! empty($empresa['agente_retencion'])): ?><p style="margin: 2px 0;"><span class="lbl">Agente de Retención:</span> Resolución No. <?= esc($empresa['agente_retencion']) ?></p><?php endif; ?>
    </div>
  </td>
  <td style="width:51%; vertical-align: top;">
    <div class="box">
      <div><span class="lbl">R.U.C.:</span> <?= esc($empresa['ruc']) ?></div>
      <h1>COMPROBANTE DE RETENCIÓN</h1>
      <div class="num">No. <?= esc($ret['numero']) ?></div>
      <p style="margin: 6px 0 1px;" class="lbl">NÚMERO DE AUTORIZACIÓN</p>
      <div style="font-size: 7.4pt; word-break: break-all;"><?= $autorizado ? esc($ce['numero_autorizacion'] ?? $ce['clave_acceso']) : '<span style="color:#b9443a">Pendiente de autorización del SRI</span>' ?></div>
      <p style="margin: 5px 0 1px;"><span class="lbl">FECHA Y HORA DE AUTORIZACIÓN:</span> <?= $autorizado && ! empty($ce['fecha_autorizacion']) ? esc(date('d/m/Y H:i:s', strtotime($ce['fecha_autorizacion']))) : '—' ?></p>
      <p style="margin: 1px 0;"><span class="lbl">AMBIENTE:</span> <?= esc($ambiente) ?> · <span class="lbl">EMISIÓN:</span> NORMAL</p>
      <p style="margin: 5px 0 2px;" class="lbl">CLAVE DE ACCESO</p>
      <?php if (! empty($barcode)): ?><img src="<?= $barcode ?>" style="width: 100%; height: 40px;" alt=""><div style="font-size: 7.4pt; text-align: center;"><?= esc($ce['clave_acceso']) ?></div><?php endif; ?>
    </div>
  </td>
</tr></table>
<?php if ($ret['estado'] === 'ANULADA'): ?><div class="sello">RETENCIÓN ANULADA — <?= esc($ret['motivo_anulacion'] ?? '') ?></div>
<?php elseif (! $autorizado): ?><div class="sello">DOCUMENTO PENDIENTE DE AUTORIZACIÓN — sin validez tributaria hasta que el SRI lo autorice</div><?php endif; ?>

<div class="box" style="margin-top: 8px;">
  <table><tr>
    <td style="width: 62%;"><span class="lbl">Razón Social / Nombres y Apellidos:</span> <?= esc($proveedor['razon_social']) ?></td>
    <td><span class="lbl">Identificación:</span> <?= esc($proveedor['identificacion']) ?></td>
  </tr><tr>
    <td><span class="lbl">Fecha Emisión:</span> <?= esc(date('d/m/Y', strtotime($ret['fecha_emision']))) ?></td>
    <td><span class="lbl">Período fiscal:</span> <?= esc($ret['periodo_fiscal']) ?></td>
  </tr><tr>
    <td><span class="lbl">Comprobante de venta:</span> <?= esc($tipos[$factura['tipo_documento']] ?? 'COMPROBANTE') ?> <?= esc($factura['numero']) ?></td>
    <td><span class="lbl">Fecha emisión comprobante:</span> <?= esc(date('d/m/Y', strtotime($factura['fecha_emision']))) ?></td>
  </tr></table>
</div>

<table class="det" style="margin-top: 8px;">
  <thead><tr><th style="width: 12%;">Impuesto</th><th style="width: 10%;">Código</th><th>Concepto</th><th style="width: 15%;" class="r">Base imponible</th><th style="width: 10%;" class="r">% Retención</th><th style="width: 15%;" class="r">Valor retenido</th></tr></thead>
  <tbody>
  <?php foreach ($detalles as $d): ?>
    <tr><td><?= $d['impuesto'] === 'RENTA' ? 'RENTA' : 'IVA' ?></td><td><?= esc($d['codigo']) ?></td><td><?= esc($d['concepto']) ?></td><td class="r"><?= $m($d['base_imponible']) ?></td><td class="r"><?= $m($d['porcentaje']) ?></td><td class="r"><?= $m($d['valor_retenido']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<table style="margin-top: 8px;"><tr><td></td><td style="width: 40%;">
  <table class="det"><tr><td class="lbl" style="background:#e9edf4;">TOTAL RETENIDO</td><td class="r lbl"><?= $m($ret['total_retenido']) ?></td></tr></table>
</td></tr></table>
</body></html>
