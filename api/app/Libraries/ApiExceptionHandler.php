<?php

namespace App\Libraries;

use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class ApiExceptionHandler implements ExceptionHandlerInterface
{
    public function handle(
        Throwable $exception,
        RequestInterface $request,
        ResponseInterface $response,
        int $statusCode,
        int $exitCode
    ): void {

        $message = ENVIRONMENT === 'development'
            ? $exception->getMessage()
            : 'Error interno del servidor';
        $response->setStatusCode($statusCode ?: 500)
            ->setJSON([
                "audit" => ["datetime" => date("Y-m-d H:i:s")],
                "status"  => false,
                "error"   => $exception->getMessage(),
                "message" => $message,
                "data"    => null
            ])
            ->send();

        exit($exitCode);
    }
}