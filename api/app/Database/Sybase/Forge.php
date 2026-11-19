<?php

declare(strict_types=1);

namespace App\Database\Sybase;

use CodeIgniter\Database\Forge as BaseForge;

/**
 * Forge for Sybase ASE (DDL: CREATE/ALTER/DROP TABLE, migrations).
 *
 * This is a minimal skeleton — it inherits BaseForge's ANSI-ish DDL
 * generation, which covers basic CREATE TABLE / ADD COLUMN / DROP COLUMN
 * for many databases. Sybase ASE DDL has its own quirks (e.g. no
 * `AUTO_INCREMENT`/`IDENTITY` keyword differences, column
 * add/modify/drop syntax differences across versions). If you run CI4
 * migrations against Sybase, generate one migration, inspect the SQL CI4
 * produces (enable DBDebug and log queries), and adjust the methods below
 * (_alterTable, _processColumn/type mapping, etc.) as issues come up.
 *
 * Notes for when you hit a concrete migration issue:
 * - Sybase ASE has no UNSIGNED integer types — drop `unsigned()` calls
 *   from migrations targeting this connection.
 * - Sybase ASE uses `IDENTITY` for auto-incrementing columns (e.g.
 *   `id numeric(10,0) IDENTITY`), not `AUTO_INCREMENT`. If a migration
 *   needs this, override the relevant attribute-handling method — check
 *   the exact property/method name in the BaseForge version you have
 *   installed (`vendor/codeigniter4/framework/system/Database/Forge.php`)
 *   before adding an override, since these have changed across CI4
 *   releases and a wrong property name/visibility will fatal like the
 *   $escapeChar issue did.
 *
 * @extends BaseForge
 */
class Forge extends BaseForge
{
}