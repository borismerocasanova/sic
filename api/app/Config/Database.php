<?php

namespace Config;

use CodeIgniter\Database\Config;

/**
 * Database Configuration
 */
class Database extends Config
{
    /**
     * The directory that holds the Migrations
     * and Seeds directories.
     *
     * @var string
     */
    public $filesPath = APPPATH . 'Database' . DIRECTORY_SEPARATOR;

    /**
     * Lets you choose which connection group to
     * use if no other is specified.
     *
     * @var string
     */
    public $defaultGroup = 'pruebas';

    /**
     * The default database connection.
     *
     * @var array
     */
    public $pruebas = [
        'DSN'      => '',
        'hostname' => '10.243.14.93',
        'username' => 'dba',
        //'password' => 'm_TjNTQB%l7#88Iy',
        'password' => 'ctrl2701',
        'database' => 'cejardepapruebas',
        'DBDriver' => 'App\Database\Sybase',
        'DBPrefix' => '',
        'pConnect' => false,
        'DBDebug'  => (ENVIRONMENT !== 'production'),
        'charset'  => 'utf8',
        'DBCollat' => 'utf8_general_ci',
        'swapPre'  => '',
        'encrypt'  => false,
        'compress' => false,
        'strictOn' => false,
        'failover' => [],
        'port'     => 2639,
    ];

    public $cejardepa = [
        'DSN'      => '',
        'hostname' => '10.243.14.93',
        'username' => 'dba',
        //'password' => 'm_TjNTQB%l7#88Iy',
        'password' => 'ctrl2701',
        'database' => 'cejardepa',
        'DBDriver' => 'App\Database\Sybase',
        'DBPrefix' => '',
        'pConnect' => false,
        'DBDebug'  => (ENVIRONMENT !== 'production'),
        'charset'  => 'utf8',
        'DBCollat' => 'utf8_general_ci',
        'swapPre'  => '',
        'encrypt'  => false,
        'compress' => false,
        'strictOn' => false,
        'failover' => [],
        'port'     => 2689,
    ];


    public function __construct()
    {
        parent::__construct();

        // Ensure that we always set the database group to 'tests' if
        // we are currently running an automated test suite, so that
        // we don't overwrite live data on accident.
        if (ENVIRONMENT === 'testing') {
            $this->defaultGroup = 'tests';
        }
    }
}
