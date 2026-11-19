<?php

namespace App\Controllers\v1;

use App\Models;
use Config\Services;
use App\Controllers\BaseController;

class Auth extends BaseController
{
    protected $userModel;
    protected $empresaModel;
    protected $permisoModel;

    public function __construct()
    {
        $this->userModel    = new Models\v1\UsuarioModel();
    }

    public function index()
    {
        return $this->get404();
    }

    public function register()
    {
        return $this->Unauthorized(self::MSG_NO_ACCESS);
    }

    public function validateMail($token = null)
    {
        return $this->Unauthorized(self::MSG_NO_ACCESS);
    }

    public function forgotPassword()
    {
        return $this->Unauthorized(self::MSG_NO_ACCESS);
    }

    public function loginWithGoogle()
    {
        return $this->Unauthorized(self::MSG_NO_ACCESS);
    }

    public function loginWithFacebook()
    {
        return $this->Unauthorized(self::MSG_NO_ACCESS);
    }

    public function login()
    {
        $this->throttle();
        $input = $this->getRequestInput();
        $this->validateLogin($input);
        $usuario = $this->getUsuario($input);
        $token = $this->generateToken(
            $usuario,
            $input['mantenersesion'] ?? false
        );
        return $this->Ok([
            'usuario' => $usuario,
            'token'   => $token
        ]);
    }

    public function loginrecaudacion()
    {
        $this->throttle();
        $input = $this->getRequestInput();
        $this->validateLogin($input);
        $usuario = $this->getUsuarioRecaudacion($input);
        $token = $this->generateToken(
            $usuario,
            $input['mantenersesion'] ?? false
        );
        return $this->Ok([
            'usuario' => $usuario,
            'token'   => $token
        ]);
    }

    public function getpassword($password) { 
        echo password_hash($password, PASSWORD_DEFAULT);
    }

    // =========================
    // 🔹 MÉTODOS PRIVADOS
    // =========================

    private function throttle()
    {
        $throttler = Services::throttler();
        $key = 'login_' . md5($this->request->getIPAddress());

        if ($throttler->check($key, 2, MINUTE) === false) {
            throw new \Exception('Demasiados intentos, intente más tarde', 429);
        }
    }

    private function validateLogin($input)
    {
        $rules = [
            'empresa' => 'required',
            'periodo' => 'required',
            'usuario' => 'required',
            'clave'   => 'required'
        ];
        if (!$this->validateRequest($input, $rules)) {
            throw new \Exception(
                implode(', ', $this->validator->getErrors()),
                400
            );
        }
    }

    private function getUsuario($input)
    {
        $usuario = $this->userModel->login(
            $input['empresa'],
            $input['periodo'],
            $input['usuario'],
            $input['clave']
        );

        if (!$usuario) {
            throw new \Exception(
                'Nombre de usuario o contraseña no válida',
                401
            );
        }

        return $usuario;
    }

    private function getUsuarioRecaudacion($input)
    {
        $usuario = $this->userModel->loginrecaudacion(
            $input['empresa'],
            $input['periodo'],
            $input['usuario'],
            $input['clave']
        );

        if (!$usuario) {
            throw new \Exception(
                'Nombre de usuario o contraseña no válida',
                401
            );
        }

        return $usuario;
    }
    

    private function generateToken($usuario, $mantener)
    {
        helper('jwt');

        return getSignedJWTForUser(
            $usuario,
            $mantener
        );
    }

    // =========================
    // 🔹 CONSTANTES
    // =========================

    private const MSG_NO_ACCESS = "Consulte con Soporte Técnico para mayor información";
}