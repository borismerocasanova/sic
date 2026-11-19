<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Class BaseController
 *
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 * Extend this class in any new controllers:
 *     class Home extends BaseController
 *
 * For security be sure to declare any new methods as protected or private.
 */
##prueba 01 comentario
abstract class BaseController extends Controller
{
	/**
	 * Instance of the main Request object.
	 *
	 * @var IncomingRequest|CLIRequest
	 */
	protected $request;
	protected $user;

	/**
	 * An array of helpers to be loaded automatically upon
	 * class instantiation. These helpers will be available
	 * to all other controllers that extend BaseController.
	 *
	 * @var array
	 */
	protected $helpers = [];

	/**
	 * Constructor.
	 *
	 * @param RequestInterface  $request
	 * @param ResponseInterface $response
	 * @param LoggerInterface   $logger
	 */
	public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
	{
		// Do Not Edit This Line
		parent::initController($request, $response, $logger);
		$this->user = isset($request->user) ? $request->user: null;
	}
	private function nullaudit($audit = null) {
		if (is_null($audit)) {
			$audit = (object)["datetime" => date("Y-m-d H:i:s")];
		}
		return $audit;
	}

	protected function Ok($data, $audit = null) {
		$audit = $this->nullaudit($audit);
		return $this->response->setStatusCode(ResponseInterface::HTTP_OK)->setJSON((object)[
			"audit" => $this->nullaudit($audit),
			"error" => "",
			"data" => $data,
			"status" => true,
			"message" => ""
		]);
	}

	protected function Unauthorized($message="Acceso no Autorizado", $error = "Acceso no Autorizado") {
		return $this->response->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)->setJSON((object)[
			"audit" => $this->nullaudit(), 
			"error" => $error,
			"data" => null,
			"status" => false,
			"message" => $message
		]);
	}

	protected function Error($error = "Ocurrió un error", $message = "", $code = ResponseInterface::HTTP_INTERNAL_SERVER_ERROR)
	{
		return $this->response->setStatusCode($code)->setJSON((object)[
			"audit" => $this->nullaudit(),
			"error" => $error,
			"data" => null,
			"status" => false,
			"message" => $message
		]);
	}

	protected function getResponse(array $responseBody, int $code = ResponseInterface::HTTP_OK)
	{
		return $this
			->response
			->setStatusCode($code)
			->setJSON($responseBody);
	}

	protected function getRequestInput(){
		$input = $this->request->getPost();
		if (empty($input)) {
			//convert request body to associative array
			$input = json_decode($this->request->getBody(), true);
		}
		return $input;
	}

	protected function toStringArray($arr, $pre = "<li>", $suf = "</li>") {
		$str = "";
		foreach($arr as $item) {
			$str .= $pre.$item.$suf;
		}
		return $str;
	}

	protected function validateRequest($input, array $rules, array $messages =[]){
		$validation = service('validation');
		$this->validator = $validation->setRules($rules);
		// If you replace the $rules array with the name of the group
		if (is_string($rules)) {
			$validation = config('Validation');
	
			// If the rule wasn't found in the \Config\Validation, we
			// should throw an exception so the developer can find it.
			if (!isset($validation->$rules)) {
				throw $validation->forRuleNotFound($rules);
			}
	
			// If no error message is defined, use the error message in the Config\Validation file
			if (!$messages) {
				$errorName = $rules . '_errors';
				$messages = $validation->$errorName ?? [];
			}
	
			$rules = $validation->$rules;
		}
		return $this->validator->setRules($rules, $messages)->run($input);
	}

	protected function get404() {
		//return $this->response->setStatusCode(404)->setBody(view('errors/html/error_404'));
		return $this->response->setStatusCode(404)->setJSON((object)[
			"audit" => $this->nullaudit(),
			"error" => "Opción no Disponible - Error 404",
			"data" => null,
			"status" => false,
			"message" => ""
		]);
	}

    protected function getOrFail($data, $message = 'Registro no encontrado')
    {
        if (!$data) {
            throw new \Exception($message, 404);
        }
        return $data;
    }
}
