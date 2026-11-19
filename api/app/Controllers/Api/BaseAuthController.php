<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;

abstract class BaseAuthController extends BaseController
{	
	protected $objModel;

    public function index($method = null, $code = null)
	{
		if (!$method || !method_exists($this, $method)) {
			return $this->get404();
		}

		return $this->$method($code);
	}

	protected function baseGet($id)
	{
		return $this->Ok($this->getOrFail($data));
	}

	protected function baseGetAll()
	{
		return $this->Ok(
			$this->objModel->findAll()
		);
	}

	protected function getUser()
	{
		if (!$this->user) {
			throw new \Exception('Usuario no autenticado', 401);
		}

		return $this->user;
	}

	protected function checkacceso()
	{
		$user = $this->getUser();

		if ($user->nivelacceso != -1) {
			return false;
		}

		return true;
	}
}