<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

/**
 * Conexion principal usada por el modulo macro (adaptado a reportes).
 */
$mysqli = db();

function macroTableExists(mysqli $db, string $table): bool
{
  $safe = trim($table);
  if ($safe === '') return false;
  $esc = $db->real_escape_string($safe);
  $rs = $db->query("SHOW TABLES LIKE '{$esc}'");
  return ($rs instanceof mysqli_result) && $rs->num_rows > 0;
}

function macroColumnExists(mysqli $db, string $table, string $column): bool
{
  $tableEsc = $db->real_escape_string($table);
  $colEsc = $db->real_escape_string($column);
  $rs = $db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$colEsc}'");
  return ($rs instanceof mysqli_result) && $rs->num_rows > 0;
}

// Compatibilidad: migra PK _ID -> id si las tablas macro se crearon con el esquema inicial.
if (macroTableExists($mysqli, 'macro_indicadores')) {
  try {
    $hasId = macroColumnExists($mysqli, 'macro_indicadores', 'id');
    $hasLegacyId = macroColumnExists($mysqli, 'macro_indicadores', '_ID');
    if (!$hasId && $hasLegacyId) {
      $mysqli->query(
        "ALTER TABLE `macro_indicadores`
         CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT"
      );
    }
  } catch (Throwable $e) {
    // Si el usuario SQL no tiene ALTER, el modulo intentara operar con el esquema disponible.
  }
}

if (macroTableExists($mysqli, 'macro_indicadores_valores')) {
  try {
    $hasId = macroColumnExists($mysqli, 'macro_indicadores_valores', 'id');
    $hasLegacyId = macroColumnExists($mysqli, 'macro_indicadores_valores', '_ID');
    if (!$hasId && $hasLegacyId) {
      $mysqli->query(
        "ALTER TABLE `macro_indicadores_valores`
         CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT"
      );
    }
  } catch (Throwable $e) {
    // Si el usuario SQL no tiene ALTER, el modulo intentara operar con el esquema disponible.
  }
}
