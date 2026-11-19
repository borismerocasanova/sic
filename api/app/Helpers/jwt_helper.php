<?php

use App\Models\UsuarioModel;
use Config\Services;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

function getJWTFromRequest($authenticationHeader): string
{
    if (is_null($authenticationHeader)) { //JWT is absent
        throw new Exception('Acceso no autorizado');
    }
    //JWT is sent from client in the format Bearer XXXXXXXXX
    return explode(' ', $authenticationHeader)[1];
}

function validateJWTFromRequest(string $encodedToken)
{
    $key = Services::getSecretKey();
    $decodedToken = JWT::decode($encodedToken, new Key($key, 'HS256'));
    $req = new StdClass();
    $req->empresa = $decodedToken->empresa;
    $req->code = $decodedToken->code;
    $req->username = $decodedToken->username;
    $req->periodo = $decodedToken->periodo;
    return $req;
}

function getSignedJWTForUser($user, $mantenersesion = false)
{
    $issuedAtTime = time();
    $tokenTimeToLive = Services::getTimeToLive();
    $tokenExpiration = $issuedAtTime + $tokenTimeToLive * ($mantenersesion ? 60: 1);
    $payload = [
        'empresa' => $user->empresa,
        'username' => $user->usuario,
        'periodo' => $user->periodo, 
        'code' => $user->codigo, 
        'iat' => $issuedAtTime,
        'exp' => $tokenExpiration,
    ];

    $jwt = JWT::encode($payload, Services::getSecretKey(), 'HS256');
    return $jwt;
}
