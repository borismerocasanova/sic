<?php
/** @var array $guia @var array $empresa @var array $est @var array $detalles @var array $ce */
$q = static fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
$f = static fn ($d) => $d ? date('d/m/Y', strtotime($d)) : '';
?><!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Guía de remisión <?= esc($guia['numero']) ?></title>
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
    </div>
  </td>
  <td style="width:51%; vertical-align: top;">
    <div class="box">
      <div><span class="lbl">R.U.C.:</span> <?= esc($empresa['ruc']) ?></div>
      <h1>GUÍA DE REMISIÓN</h1>
      <div class="num">No. <?= esc($guia['numero']) ?></div>
      <p style="margin: 6px 0 1px;" class="lbl">NÚMERO DE AUTORIZACIÓN</p>
      <div style="font-size: 7.4pt; word-break: break-all;"><?= $autorizado ? esc($ce['numero_autorizacion'] ?? $ce['clave_acceso']) : '<span style="color:#b9443a">Pendiente de autorización del SRI</span>' ?></div>
      <p style="margin: 5px 0 1px;"><span class="lbl">FECHA Y HORA DE AUTORIZACIÓN:</span> <?= $autorizado && ! empty($ce['fecha_autorizacion']) ? esc(date('d/m/Y H:i:s', strtotime($ce['fecha_autorizacion']))) : '—' ?></p>
      <p style="margin: 1px 0;"><span class="lbl">AMBIENTE:</span> <?= esc($ambiente) ?> · <span class="lbl">EMISIÓN:</span> NORMAL</p>
      <p style="margin: 5px 0 2px;" class="lbl">CLAVE DE ACCESO</p>
      <?php if (! empty($barcode)): ?><img src="<?= $barcode ?>" style="width: 100%; height: 40px;" alt=""><div style="font-size: 7.4pt; text-align: center;"><?= esc($ce['clave_acceso']) ?></div><?php endif; ?>
    </div>
  </td>
</tr></table>
<?php if ($guia['estado'] === 'ANULADA'): ?><div class="sello">GUÍA ANULADA — <?= esc($guia['motivo_anulacion'] ?? '') ?></div>
<?php elseif (! $autorizado): ?><div class="sello">DOCUMENTO PENDIENTE DE AUTORIZACIÓN — sin validez tributaria hasta que el SRI lo autorice</div><?php endif; ?>

<div class="box" style="margin-top: 8px;">
  <table>
    <tr><td style="width:60%;"><span class="lbl">Identificación (transportista):</span> <?= esc($guia['transp_identificacion']) ?></td><td><span class="lbl">Placa:</span> <?= esc($guia['placa']) ?></td></tr>
    <tr><td colspan="2"><span class="lbl">Razón social / Nombres y apellidos:</span> <?= esc($guia['transp_razon_social']) ?></td></tr>
    <tr><td><span class="lbl">Punto de partida:</span> <?= esc($guia['dir_partida']) ?></td><td><span class="lbl">Fecha emisión:</span> <?= esc(date('d/m/Y', strtotime($guia['fecha_emision']))) ?></td></tr>
    <tr><td><span class="lbl">Fecha inicio traslado:</span> <?= $f($guia['fecha_ini_transporte']) ?></td><td><span class="lbl">Fecha fin traslado:</span> <?= $f($guia['fecha_fin_transporte']) ?></td></tr>
  </table>
</div>

<div class="box" style="margin-top: 8px;">
  <table>
    <tr><td style="width:60%;"><span class="lbl">Destinatario:</span> <?= esc($guia['dest_razon_social']) ?></td><td><span class="lbl">Identificación:</span> <?= esc($guia['dest_identificacion']) ?></td></tr>
    <tr><td colspan="2"><span class="lbl">Destino (punto de llegada):</span> <?= esc($guia['dest_direccion']) ?></td></tr>
    <tr><td colspan="2"><span class="lbl">Motivo del traslado:</span> <?= esc($guia['motivo_traslado']) ?><?= ! empty($guia['ruta']) ? ' · <span class="lbl">Ruta:</span> ' . esc($guia['ruta']) : '' ?></td></tr>
    <?php if (! empty($guia['doc_sustento_numero'])): ?>
    <tr><td><span class="lbl">Comprobante de venta:</span> FACTURA <?= esc($guia['doc_sustento_numero']) ?></td><td><span class="lbl">Fecha emisión:</span> <?= $f($guia['doc_sustento_fecha']) ?></td></tr>
    <?php if (! empty($guia['doc_sustento_autorizacion'])): ?><tr><td colspan="2"><span class="lbl">N° de autorización:</span> <span style="font-size: 7.4pt;"><?= esc($guia['doc_sustento_autorizacion']) ?></span></td></tr><?php endif; ?>
    <?php endif; ?>
  </table>
</div>

<table class="det" style="margin-top: 8px;">
  <thead><tr><th style="width: 12%;" class="r">Cantidad</th><th>Descripción</th><th style="width: 22%;">Código principal</th></tr></thead>
  <tbody>
  <?php foreach ($detalles as $d): ?>
    <tr><td class="r"><?= $q($d['cantidad']) ?></td><td><?= esc($d['descripcion']) ?></td><td><?= esc($d['codigo']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</body></html>
