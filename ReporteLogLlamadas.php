<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// CORS headers MUST come first
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class ReporteLogLlamadas
{
  protected static function table()
  {
    return DB_PREFIX . 'jet_cct_log_llamadas';
  }

  protected static function tableExists($db, $table)
  {
    $tableEsc = $db->real_escape_string($table);
    $res = $db->query("SHOW TABLES LIKE '{$tableEsc}'");
    return $res && $res->num_rows > 0;
  }

  public static function estadisticas()
  {
    $db = db();
    $table = self::table();

    $year = (int) param('year', date('Y'));
    $month = (int) param('month', 0);
    $idFuncionarioRaw = param('id_funcionario', param('id_empleado', null));
    $idFuncionario = clean_text($idFuncionarioRaw);

    if (!self::tableExists($db, $table)) {
      json([
        "success" => true,
        "year" => $year,
        "month" => ($month >= 1 && $month <= 12) ? $month : null,
        "id_funcionario" => $idFuncionario,
        "data" => [
          "total_llamadas" => 0,
          "por_motivo" => [],
        ],
      ]);
    }

    $filters = [
      "l.`fecha` IS NOT NULL",
      "YEAR(l.`fecha`) = {$year}",
    ];
    if ($month >= 1 && $month <= 12) {
      $filters[] = "MONTH(l.`fecha`) = {$month}";
    }
    if ($idFuncionario !== null && $idFuncionario !== '') {
      if (is_numeric($idFuncionario)) {
        $filters[] = "l.`id_funcionario` = " . (int) $idFuncionario;
      } else {
        $idEsc = $db->real_escape_string($idFuncionario);
        $filters[] = "l.`id_funcionario` = '{$idEsc}'";
      }
    }
    $where = "WHERE " . implode(' AND ', $filters);

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(["error" => true, "detail" => $db->error, "query" => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $totalRows = $q("
      SELECT COUNT(*) AS total
      FROM {$table} l
      {$where}
    ");

    $porMotivo = $q("
      SELECT
        MIN(COALESCE(NULLIF(TRIM(l.`motivo`), ''), 'Sin motivo')) AS categoria,
        COUNT(*) AS total
      FROM {$table} l
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(l.`motivo`, ''), 'Sin motivo')))
      ORDER BY total DESC, categoria ASC
    ");

    json([
      "success" => true,
      "year" => $year,
      "month" => ($month >= 1 && $month <= 12) ? $month : null,
      "id_funcionario" => $idFuncionario,
      "data" => [
        "total_llamadas" => (int) ($totalRows[0]['total'] ?? 0),
        "por_motivo" => $porMotivo,
      ],
    ]);
  }
}

