<!doctype html>
<html lang="es">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GSI - Autorización de Permiso</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.4/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-DQvkBjpPgn7RC31MCQoOeC9TI2kdqa4+BSgNMNj8v77fdC77Kj5zpWFTJaaAoMbC" crossorigin="anonymous">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css" rel="stylesheet">
  </head>
  <body>
    <div class="container p-5">
      <div class="text-center">
        <img height="100" src="/images/<?= $item->rucempresa ?>.png" alt="<?= $item->rucempresa ?>"/>
      </div>
      <div class="card mt-2">
        <div class="card-body bg-success rounded text-white"">
            <div class="row">
                <div class="col-2 display-1 text-center">
                    <i class="fa-solid fa-check"></i>
                </div>
                <div class="col-10 display-5 fw-bold">
                    La solicitud fue autorizada correctamente. Por favor informar a Talento Humano para su debido registro.
                </div>
            </div>
        </div>
      </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.4/dist/js/bootstrap.bundle.min.js" integrity="sha384-YUe2LzesAfftltw+PEaao2tjU/QATaW/rOitAq67e0CT0Zi2VVRL0oC4+gAaeBKu" crossorigin="anonymous"></script>
  </body>
</html>