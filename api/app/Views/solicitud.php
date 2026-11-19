<!doctype html>
<html lang="es">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GSI - Autorización de Permiso</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.4/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-DQvkBjpPgn7RC31MCQoOeC9TI2kdqa4+BSgNMNj8v77fdC77Kj5zpWFTJaaAoMbC" crossorigin="anonymous">
  </head>
  <body>
    <div class="container bg-light p-5">
      <div class="text-center">
        <img height="100" src="/images/<?= $item->rucempresa ?>.png" alt="<?= $item->rucempresa ?>"/>
      </div>
      <div class="card mt-2">
        <div class="card-header">
          <h3>Solicitud de Permiso</h3>
        </div>
        <div class="card-body">
          <div><strong>Solicitante:</strong> <?= $item->razonsocial ?></div>
          <div><strong>Fecha Solicitud:</strong> <?= $item->fecha ?></div>
          <div><strong>Desde:</strong><?= $item->fechadesde ?><?= ' '.$item->horadesde ?> - <strong>Hasta:</strong> <?= $item->fechahasta ?><?=' '.$item->horahasta?></div>
        <?php if ($item->cantidad != 0): ?>
          <div><strong>Días Solicitados:</strong> <?= $item->cantidad ?></div>
        <?php endif; ?>
          <div><strong>Fecha de Retorno:</strong> <?= $item->fecharetorno ?></div>
          <div><strong>Tipo de Permiso:</strong> <?= $item->nombretipopermiso ?></div>
        <?php if ($item->archivoid != '' || $item->archivoid != null): ?>
          <div>
            <a class="text-primary" href="https://apifile.sanisidrosa.com/download/<?= $item->archivoid?>" target="_blank">Haga clic aquí para visualizar el archivo Anexo de la solicitud</a>
          </div>
        <?php endif; ?>
        <?php if ($item->observacion != ""): ?>
          <div><strong>Observaci&oacute;n:</strong><?= $item->observacion ?></div>
        <?php endif ?>
        </div>
        <div class="card-footer">
          <button class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#modalAutorizar">Autorizar</button>
          <button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#modalRechazar">Denegar</button>
        </div>
      </div>
    </div>
    <div class="modal fade" id="modalAutorizar" tabindex="-1" aria-labelledby="modalAutorizarLabel" aria-hidden="true">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h1 class="modal-title fs-5" id="modalAutorizarLabel">Autorización</h1>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            ¿Está seguro de proceder con la autorización del permiso? 
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
            <a href="https://intrapi.sanisidrosa.com/index.php/permiso/autorizar/<?= $item->jefe ?>/<?= $item->refid?>/<?= $item->token?>" type="button" class="btn btn-primary">Autorizar Permiso</a>
          </div>
        </div>
      </div>
    </div>
    <div class="modal fade" id="modalRechazar" tabindex="-1" aria-labelledby="modalRechazarLabel" aria-hidden="true">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h1 class="modal-title fs-5" id="modalRechazarLabel">Rechazo Solicitud</h1>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            Esta opción descartará la solicitud dell permiso. ¿Aún así desea continuar? 
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
            <a href="https://intrapi.sanisidrosa.com/index.php/permiso/rechazar/<?= $item->jefe ?>/<?= $item->refid?>/<?= $item->token?>"  type="button" class="btn btn-danger">Rechazar Permiso</a>
          </div>
        </div>
      </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.4/dist/js/bootstrap.bundle.min.js" integrity="sha384-YUe2LzesAfftltw+PEaao2tjU/QATaW/rOitAq67e0CT0Zi2VVRL0oC4+gAaeBKu" crossorigin="anonymous"></script>
  </body>
</html>