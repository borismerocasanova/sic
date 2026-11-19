<?php

declare(strict_types=1);

namespace App\Database\Sybase;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\TableName;
use PDO;
use PDOException;
use PDOStatement;
use stdClass;

/**
 * Connection for Sybase ASE, via PDO_DBLIB (FreeTDS).
 *
 * Sybase ASE has no native PHP extension since PHP 7 (the old `sybase_*`
 * functions and `mssql` extension were removed). This driver talks to the
 * server through PDO's `dblib` driver, which is backed by FreeTDS and is
 * shared with old SQL Server connections since they use the same TDS wire
 * protocol.
 *
 * @extends BaseConnection<PDO, PDOStatement>
 */
class Connection extends BaseConnection
{
    /**
     * Must match the value used in app/Config/Database.php: 'DBDriver' => 'App\Database\Sybase'
     *
     * @var string
     */
    public $DBDriver = 'App\Database\Sybase';

    /**
     * Database name.
     *
     * @var string
     */
    public $database;

    /**
     * Identifier escape character.
     * Sybase ASE quoted identifiers use double quotes when
     * `quoted_identifier` is enabled server-side; otherwise it uses
     * brackets like old SQL Server. Double quotes is the common default.
     *
     * @var string
     */
    public $escapeChar = '"';

    /**
     * Default owner/schema for object lookups (sysobjects, syscolumns, ...).
     * Sybase ASE historically calls this the "user" who owns the object,
     * commonly 'dbo'. Adjust if your objects are owned by a different user.
     *
     * @var string
     */
    public $schema = 'dbo';

    /**
     * @var list<string>
     */
    protected $_reserved_identifiers = ['*'];

    /**
     * Connect to the database.
     *
     * @return PDO
     *
     * @throws DatabaseException
     */
    public function connect(bool $persistent = false)
    {
        $dsn = $this->DSN;

        if ($dsn === '' || $dsn === null) {
            $host = $this->hostname;

            if ($this->port !== '' && $this->port !== null) {
                $host .= ':' . $this->port;
            }

            $charset = $this->charset !== '' ? $this->charset : 'UTF-8';

            // FreeTDS DSN. `dbname` here is the Sybase database, not a file path.
            $dsn = "dblib:host={$host};dbname={$this->database};charset={$charset}";
        }

        try {
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ];

            if ($persistent) {
                $options[PDO::ATTR_PERSISTENT] = true;
            }

            return new PDO($dsn, $this->username, $this->password, $options);
        } catch (PDOException $e) {
            throw new DatabaseException('Sybase connection failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Close the database connection.
     *
     * @return void
     */
    protected function _close()
    {
        $this->connID = null;
    }

    /**
     * Platform-dependent string escape.
     */
    protected function _escapeString(string $str): string
    {
        return str_replace("'", "''", remove_invisible_characters($str, false));
    }

    /**
     * Insert ID.
     *
     * Sybase ASE exposes the last identity value via @@IDENTITY within the
     * same connection/session.
     */
    public function insertID(): int
    {
        return (int) ($this->query('SELECT @@IDENTITY AS insert_id')->getRow()->insert_id ?? 0);
    }

    /**
     * Generates the SQL for listing tables.
     */
    protected function _listTables(bool $prefixLimit = false, ?string $tableName = null): string
    {
        $sql = 'SELECT name FROM sysobjects WHERE type = ' . $this->escape('U');

        if ($tableName !== null) {
            return $sql . ' AND name LIKE ' . $this->escape($tableName);
        }

        if ($prefixLimit && $this->DBPrefix !== '') {
            $sql .= " AND name LIKE '" . $this->escapeLikeString($this->DBPrefix) . "%' "
                . sprintf($this->likeEscapeStr, $this->likeEscapeChar);
        }

        return $sql;
    }

    /**
     * Generates the SQL for listing columns of a table.
     *
     * @param string|TableName $table
     */
    protected function _listColumns($table = ''): string
    {
        $tableName = $table instanceof TableName
            ? $table->getActualTableName()
            : $this->DBPrefix . $table;

        return 'SELECT c.name AS column_name'
            . ' FROM syscolumns c'
            . ' INNER JOIN sysobjects o ON o.id = c.id'
            . ' WHERE o.name = ' . $this->escape($tableName)
            . ' AND o.type = ' . $this->escape('U');
    }

    /**
     * Returns an array of objects with field data.
     *
     * @return list<stdClass>
     *
     * @throws DatabaseException
     */
    protected function _fieldData(string $table): array
    {
        $sql = 'SELECT c.name AS name, t.name AS type, c.length AS max_length,
                       c.prec AS numeric_precision, c.isnullable AS nullable
                FROM syscolumns c
                INNER JOIN sysobjects o ON o.id = c.id
                INNER JOIN systypes t ON t.usertype = c.usertype
                WHERE o.name = ' . $this->escape($table);

        if (($query = $this->query($sql)) === false) {
            throw new DatabaseException('Unable to fetch field data for "' . $table . '".');
        }

        $retVal = [];

        foreach ($query->getResultObject() as $row) {
            $field = new stdClass();
            $field->name = $row->name;
            $field->type = $row->type;
            $field->max_length = $row->max_length;
            $field->nullable = (bool) $row->nullable;
            $field->default = null;
            $field->primary_key = 0;

            $retVal[] = $field;
        }

        return $retVal;
    }

    /**
     * Returns an array of objects with index data.
     *
     * NOTE: sp_helpindex output format has varied across ASE versions.
     * Verify against your server (`EXEC sp_helpindex your_table`) and
     * adjust the parsing below if the columns differ.
     *
     * @return array<string, stdClass>
     *
     * @throws DatabaseException
     */
    protected function _indexData(string $table): array
    {
        $sql = 'EXEC sp_helpindex ' . $this->escape($table);

        if (($query = $this->query($sql)) === false) {
            throw new DatabaseException('Unable to fetch index data for "' . $table . '".');
        }

        $retVal = [];

        foreach ($query->getResultObject() as $row) {
            $obj = new stdClass();
            $obj->name = $row->index_name;
            $obj->fields = array_map('trim', explode(',', $row->index_keys));
            $obj->type = str_contains(strtolower($row->index_description), 'unique')
                ? 'UNIQUE'
                : 'INDEX';

            $retVal[$obj->name] = $obj;
        }

        return $retVal;
    }

    /**
     * Returns an array of objects with foreign key data.
     *
     * TODO: not implemented. Sybase ASE foreign key metadata lives across
     * sysreferences / sysconstraints and the exact join differs by ASE
     * version. Implement this only if getForeignKeyData()/migrations that
     * inspect FKs are actually needed in your project.
     *
     * @return array<string, stdClass>
     */
    protected function _foreignKeyData(string $table): array
    {
        return [];
    }

    /**
     * Sybase ASE has no single statement to globally disable FK checks like
     * MySQL's `SET FOREIGN_KEY_CHECKS=0`. Constraints are normally
     * enabled/disabled per-table with ALTER TABLE ... {ENABLE|DISABLE}
     * TRIGGERS/CONSTRAINT. Adjust this if you rely on CI4's
     * disableForeignKeyChecks()/enableForeignKeyChecks() in seeders/tests.
     */
    protected function _disableForeignKeyChecks()
    {
        return 'SELECT 1'; // no-op placeholder — see note above
    }

    protected function _enableForeignKeyChecks()
    {
        return 'SELECT 1'; // no-op placeholder — see note above
    }

    protected function _transBegin(): bool
    {
        return $this->connID->beginTransaction();
    }

    protected function _transCommit(): bool
    {
        return $this->connID->commit();
    }

    protected function _transRollback(): bool
    {
        return $this->connID->rollBack();
    }

    /**
     * Returns the last error code and message.
     *
     * @return array{code: int|string, message: string}
     */
    public function error(): array
    {
        if (! $this->connID instanceof PDO) {
            return ['code' => '00000', 'message' => ''];
        }

        $error = $this->connID->errorInfo();

        return [
            'code'    => $error[1] ?? '00000',
            'message' => $error[2] ?? '',
        ];
    }

    /**
     * Returns the total number of rows affected by the last query.
     */
    public function affectedRows(): int
    {
        return $this->resultID instanceof PDOStatement ? $this->resultID->rowCount() : 0;
    }

    /**
     * Select a specific database to use.
     */
    public function setDatabase(?string $databaseName = null)
    {
        if ($databaseName === null || $databaseName === '') {
            $databaseName = $this->database;
        }

        if (empty($this->connID)) {
            $this->initialize();
        }

        if ($this->connID->exec('USE ' . $databaseName) !== false) {
            $this->database = $databaseName;
            $this->dataCache = [];

            return true;
        }

        return false;
    }

    /**
     * Executes the query against the database.
     *
     * @return false|PDOStatement
     */
    protected function execute(string $sql)
    {
        try {
            return $this->connID->query($sql);
        } catch (PDOException $e) {
            log_message('error', $e->getMessage());

            if ($this->DBDebug) {
                throw new DatabaseException($e->getMessage(), 0, $e);
            }

            return false;
        }
    }

    /**
     * Returns a string containing the version of the database being used.
     */
    public function getVersion(): string
    {
        if (isset($this->dataCache['version'])) {
            return $this->dataCache['version'];
        }

        if (! $this->connID) {
            $this->initialize();
        }

        $row = $this->query('SELECT @@version AS v')->getRow();

        return $this->dataCache['version'] = $row->v ?? '';
    }
}