<?php

declare(strict_types=1);

namespace App\Database\Sybase;

use CodeIgniter\Database\BaseResult;
use PDO;
use PDOStatement;
use stdClass;

/**
 * Result for Sybase (PDO_DBLIB).
 *
 * pdo_dblib (FreeTDS) does not reliably support scrollable/seekable
 * cursors, so this class fetches the full result set once into a buffer
 * the first time it's needed, and serves dataSeek()/fetch*() from that
 * buffer. Fine for typical web request result sets; if you expect very
 * large result sets, add pagination at the query level instead of relying
 * on dataSeek().
 *
 * @extends BaseResult<PDO, PDOStatement>
 */
class Result extends BaseResult
{
    /**
     * @var list<array<string, mixed>>|null
     */
    protected $buffer;

    protected int $bufferPos = 0;

    /**
     * @return list<array<string, mixed>>
     */
    protected function buffer(): array
    {
        if ($this->buffer === null) {
            $this->buffer = $this->resultID instanceof PDOStatement
                ? $this->resultID->fetchAll(PDO::FETCH_ASSOC)
                : [];
        }

        return $this->buffer;
    }

    /**
     * Generates the number of columns in the result set.
     */
    public function getFieldCount(): int
    {
        return count($this->getFieldNames());
    }

    /**
     * Generates an array of column names.
     */
    public function getFieldNames(): array
    {
        $rows = $this->buffer();

        return $rows === [] ? [] : array_keys($rows[0]);
    }

    /**
     * Generates an array of objects representing field meta-data.
     *
     * NOTE: PDO's dblib driver does not expose reliable column
     * type/length metadata the way native drivers do, so only `name`
     * is populated. Use getFieldData() on the Connection (schema
     * introspection) instead if you need type/length information.
     */
    public function getFieldData(): array
    {
        $data = [];

        foreach ($this->getFieldNames() as $name) {
            $field              = new stdClass();
            $field->name        = $name;
            $field->type        = null;
            $field->max_length  = null;
            $field->primary_key = 0;

            $data[] = $field;
        }

        return $data;
    }

    /**
     * Frees the current result.
     */
    public function freeResult()
    {
        $this->resultID = null;
        $this->buffer   = null;
    }

    /**
     * Moves the internal pointer to the desired offset.
     */
    public function dataSeek(int $n = 0)
    {
        $rows = $this->buffer();

        if ($n < 0 || $n > count($rows)) {
            return false;
        }

        $this->bufferPos = $n;

        return true;
    }

    /**
     * Returns the result set as an array.
     *
     * @return array|false
     */
    protected function fetchAssoc()
    {
        $rows = $this->buffer();

        return $rows[$this->bufferPos++] ?? false;
    }

    /**
     * Returns the result set as an object.
     *
     * @return false|object
     */
    protected function fetchObject(string $className = 'stdClass')
    {
        $row = $this->fetchAssoc();

        if ($row === false) {
            return false;
        }

        if ($className === 'stdClass') {
            return (object) $row;
        }

        $instance = new $className();

        foreach ($row as $key => $value) {
            $instance->{$key} = $value;
        }

        return $instance;
    }
}