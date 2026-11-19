<?php

declare(strict_types=1);

namespace App\Database\Sybase;

use CodeIgniter\Database\BaseUtils;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * Utils for Sybase ASE (list databases, optimize, backup).
 */
class Utils extends BaseUtils
{
    /**
     * SQL to list databases on the server.
     */
    protected function _listDatabases(): string
    {
        return 'SELECT name FROM master..sysdatabases ORDER BY name';
    }

    /**
     * SQL to refresh statistics for a table (closest Sybase equivalent
     * to MySQL's OPTIMIZE TABLE).
     */
    protected function _optimizeTable(string $table): string
    {
        return 'UPDATE STATISTICS ' . $this->db->escapeIdentifiers($table);
    }

    /**
     * Native SQL-level backup isn't implemented for Sybase — ASE backups
     * are normally done with `dump database` at the DBA/tooling level, not
     * through a PHP-generated SQL dump. If you need CI4's backupDatabase()
     * to work, implement row-by-row export here.
     */
    protected function _backup(array $prefs = [])
    {
        throw new DatabaseException(
            'Backup is not implemented for the Sybase driver. Use Sybase\'s native "dump database" tooling instead.'
        );
    }
}