<?php

namespace App\Controllers\v1;
use App\Controllers\Api\BaseAuthController;
use CodeIgniter\Files\Exceptions\FileNotFoundException;
use Exception;

use function PHPUnit\Framework\fileExists;

class File extends BaseAuthController {
    function __construct()
    {
    }

    function upload() {
        $validationRule = [
            'file' => [
                'label' => 'Archivo',
                'rules' => [
                    'uploaded[userfile]',
                    'is_image[userfile]',
                    'mime_in[userfile,image/jpg,image/jpeg,image/gif,image/png,image/webp,image/avif]',
                    'max_size[userfile,2048]'
                ],
            ],
        ];
        if (! $this->validateData([], $validationRule)) {
            return $this->error($this->validator->getErrors());
        }

        $img = $this->request->getFile('userfile');
        if (! $img->hasMoved()) {
            $filename = uniqid("userfile").".".$img->getClientExtension();
            $img->move(FILEDIR, $filename);
            return $this->ok($filename);
        }
        return $this->error('Ocurrió un error al querer subir el archivo');
    }

    function download($filename) {
        try {
            return $this->response->download(FILEDIR."/".$filename, null)->inline();
        }
        catch (FileNotFoundException $ec) {
            return $this->get404();
        }
        catch (Exception $ec) {
            return $this->error($ec->getMessage());
        }
    }
}