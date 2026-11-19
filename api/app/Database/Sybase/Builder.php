<?php

declare(strict_types=1);

namespace App\Database\Sybase;

use CodeIgniter\Database\BaseBuilder;

/**
 * Builder for Sybase ASE.
 *
 * Inherits standard SELECT/INSERT/UPDATE/DELETE/WHERE/JOIN generation
 * from BaseBuilder, which is plain ANSI SQL and works as-is on Sybase.
 *
 * LIMIT/OFFSET note:
 * - Sybase ASE 16 SP02+ supports `SELECT TOP n ... ` and, more recently,
 *   ANSI `OFFSET ... ROWS FETCH NEXT ... ROWS ONLY` (similar to SQL Server).
 * - Older ASE (15.x and earlier) only supports `SELECT TOP n`, with no
 *   built-in OFFSET. If you're on an older ASE and your queries use
 *   ->limit()->offset(), override compileLimit() here to translate to
 *   TOP-based pagination, or handle paging in PHP.
 *
 * Verify against your actual ASE version before relying on limit()/offset()
 * in production.
 *
 * String concatenation note: Sybase ASE uses `+` (like SQL Server), not
 * `||` (ANSI) or `CONCAT()` (MySQL), if you build raw SQL that
 * concatenates strings.
 */
class Builder extends BaseBuilder
{
}