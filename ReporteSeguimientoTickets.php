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

class ReporteSeguimientoTickets
{
  protected static $table = DB_PREFIX . 'jet_cct_seguimiento_ticket';

  public static function estadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));
    $month = (int) param('month', 0);
    $monthFrom = param('month_from', null);
    $monthTo = param('month_to', null);
    $allYears = (int) param('all_years', 0) === 1;
    $idTicket = clean_text(param('id_ticket', null));
    $idCoord  = clean_text(param('id_coordinador', null));
    $idEmp    = clean_text(param('id_empleado', null));

    $table   = self::$table;
    $dateCol = 'fecha';

    // BASE FILTERS (year + fecha IS NOT NULL)
    $baseFilters = [];
    $baseFilters[] = "{$dateCol} IS NOT NULL";
    if (!$allYears) {
      $baseFilters[] = "YEAR(FROM_UNIXTIME({$dateCol})) = {$year}";
      if (is_numeric($monthFrom) && is_numeric($monthTo)) {
        $monthFrom = max(1, min(12, (int) $monthFrom));
        $monthTo = max(1, min(12, (int) $monthTo));
        if ($monthFrom > $monthTo) {
          [$monthFrom, $monthTo] = [$monthTo, $monthFrom];
        }
        $baseFilters[] = "MONTH(FROM_UNIXTIME({$dateCol})) BETWEEN {$monthFrom} AND {$monthTo}";
      } elseif ($month >= 1 && $month <= 12) {
        $baseFilters[] = "MONTH(FROM_UNIXTIME({$dateCol})) = {$month}";
      }
    }

    // Temas del ticket seguido (CSV, p. ej. "Arriendo,Venta"): Gestión comercial solo cuenta los seguimientos
    // de tareas, no los de casos. Se aplica también a la base porque delimita el universo, no es un filtro de usuario.
    $temas = array_values(array_filter(array_map('trim', explode(',', (string) param('temas', '')))));
    if (!empty($temas)) {
      $temasSql = implode(',', array_map(function ($t) use ($db) {
        $up = function_exists('mb_strtoupper') ? mb_strtoupper($t, 'UTF-8') : strtoupper($t);
        return "'" . $db->real_escape_string($up) . "' COLLATE utf8mb4_unicode_520_ci";
      }, $temas));
      $baseFilters[] = "EXISTS (SELECT 1 FROM " . DB_PREFIX . "jet_cct_tickets tk
        WHERE tk._ID = CAST(p.id_ticket AS UNSIGNED)
          AND UPPER(TRIM(COALESCE(tk.tema_ayuda, ''))) COLLATE utf8mb4_unicode_520_ci IN ({$temasSql}))";
    }

    // USER FILTERS (coordinador, empleado, ticket)
    $userFilters = $baseFilters; // Start with base

    $resolveFuncionarioIds = function ($value) use ($db) {
      if ($value === null || $value === '') return [];
      if (is_numeric($value)) return [];
      $esc = $db->real_escape_string($value);
      $rows = $db->query(
        "SELECT id_empleado FROM " . DB_PREFIX . "jet_cct_funcionarios WHERE nombre = '{$esc}'"
      );
      if (!$rows) return [];
      $ids = [];
      while ($r = $rows->fetch_assoc()) {
        if (!empty($r['id_empleado'])) $ids[] = $r['id_empleado'];
      }
      return $ids;
    };

    $addEqOrIds = function ($col, $val, $ids = []) use (&$userFilters, $db) {
      if ($val === null || $val === '') return;
      if (!empty($ids)) {
        $escaped = array_map(
          function ($v) use ($db) {
            return "'" . $db->real_escape_string($v) . "'";
          },
          $ids,
        );
        $userFilters[] = "p.`{$col}` IN (" . implode(',', $escaped) . ")";
        return;
      }
      $esc = $db->real_escape_string($val);
      $userFilters[] = "p.`{$col}` = '{$esc}'";
    };

    $coordIds = $resolveFuncionarioIds($idCoord);
    $empIds = $resolveFuncionarioIds($idEmp);

    $addEqOrIds('id_ticket', $idTicket);
    $addEqOrIds('id_coordinador', $idCoord, $coordIds);
    $addEqOrIds('id_empleado', $idEmp, $empIds);

    $whereYear = "WHERE " . implode(' AND ', $userFilters);
    $whereBase = "WHERE " . implode(' AND ', $baseFilters);

    $funcJoin = "LEFT JOIN wp_jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";
    $coordJoin = "LEFT JOIN wp_jet_cct_funcionarios fc ON fc.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_coordinador COLLATE utf8mb4_unicode_520_ci";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(["error" => true, "detail" => $db->error, "query" => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q("
      SELECT MONTH(FROM_UNIXTIME({$dateCol})) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ");

    $serieAnual = $q("
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    // POR_COORDINADOR with filters applied
    $porCoordinador = $q("
      SELECT 
        UPPER(TRIM(COALESCE(fc.nombre, p.id_coordinador, 'Sin dato'))) AS coord_key,
        MIN(COALESCE(p.id_coordinador, '')) AS id_coordinador,
        MIN(COALESCE(fc.nombre, 'Sin coordinador')) AS coordinador,
        COUNT(*) AS total
      FROM {$table} p
      {$coordJoin}
      {$whereYear}
      GROUP BY coord_key
      ORDER BY total DESC
    ");

    // POR_EMPLEADO with filters applied
    $porEmpleado = $q("
      SELECT 
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS emp_key,
        MIN(COALESCE(p.id_empleado, '')) AS id_empleado,
        MIN(COALESCE(f.nombre, 'Sin empleado')) AS empleado,
        COUNT(*) AS total
      FROM {$table} p
      {$funcJoin}
      {$whereYear}
      GROUP BY emp_key
      ORDER BY total DESC
    ");

    // DETALLE similar a reporte semanal: coordinador + funcionario
    $seguimientosRegistrados = $q("
      SELECT
        COALESCE(p.id_empleado, 'Sin asignar') AS empleado_id,
        COALESCE(f.nombre, 'Sin nombre') AS empleado,
        COALESCE(p.id_coordinador, 'Sin asignar') AS coordinador_id,
        COALESCE(fc.nombre, 'Sin nombre') AS coordinador,
        COUNT(DISTINCT p.id_ticket) AS total_tickets_seguidos,
        COUNT(DISTINCT p._ID) AS total_seguimientos
      FROM {$table} p
      {$funcJoin}
      {$coordJoin}
      {$whereYear}
      GROUP BY empleado_id, empleado, coordinador_id, coordinador
      ORDER BY total_seguimientos DESC
    ");

    $porTicket = $q("
      SELECT 
        COALESCE(p.id_ticket, 'Sin tarea o caso') AS id_ticket,
        COUNT(*) AS total,
        MAX(FROM_UNIXTIME({$dateCol})) AS ultima_fecha
      FROM {$table} p
      {$whereYear}
      GROUP BY id_ticket
      ORDER BY total DESC
    ");

    $totalTicketsSeguidosRows = $q("
      SELECT COUNT(DISTINCT p.id_ticket) AS total
      FROM {$table} p
      {$whereYear}
      AND TRIM(COALESCE(p.id_ticket, '')) <> ''
    ");

    $totalesRows = $q("
      SELECT
        COUNT(*) AS total_seguimientos,
        COUNT(DISTINCT NULLIF(TRIM(COALESCE(p.id_coordinador, '')), '')) AS total_coordinadores,
        COUNT(DISTINCT NULLIF(TRIM(COALESCE(p.id_empleado, '')), '')) AS total_empleados
      FROM {$table} p
      {$whereYear}
    ");

    $recientes = $q("
      SELECT 
        p.id_ticket,
        p.fecha,
        FROM_UNIXTIME(p.fecha) AS fecha_iso,
        p.nombre,
        p.observacion,
        p.id_coordinador,
        COALESCE(fc.nombre, p.id_coordinador) AS coordinador_nombre,
        p.id_empleado,
        COALESCE(f.nombre, p.id_empleado) AS empleado_nombre,
        p.evidencia
      FROM {$table} p
      {$coordJoin}
      {$funcJoin}
      {$whereYear}
      ORDER BY p.fecha DESC
      LIMIT 100
    ");

    // Get base data for comparison (all data without user filters)
    $serieAnualBase = $q("
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $totalYear = array_sum(array_column($serieMensual, 'total'));

    json([
      "success"         => true,
      "year"            => $year,
      "month"           => (!$allYears && $month >= 1 && $month <= 12) ? $month : null,
      "month_from"      => (!$allYears && is_numeric($monthFrom)) ? (int) $monthFrom : null,
      "month_to"        => (!$allYears && is_numeric($monthTo)) ? (int) $monthTo : null,
      "total_year"      => $totalYear,
      "totales"         => [
        "total_seguimientos" => (int) ($totalesRows[0]['total_seguimientos'] ?? 0),
        "total_coordinadores" => (int) ($totalesRows[0]['total_coordinadores'] ?? 0),
        "total_empleados" => (int) ($totalesRows[0]['total_empleados'] ?? 0),
      ],
      "total_tickets_seguidos" => (int) ($totalTicketsSeguidosRows[0]['total'] ?? 0),
      "serie_mensual"   => $serieMensual,
      "serie_anual"     => $serieAnual,
      "serie_anual_base" => $serieAnualBase,
      "por_coordinador" => $porCoordinador,
      "por_empleado"    => $porEmpleado,
      "seguimientos_registrados" => $seguimientosRegistrados,
      "por_ticket"      => $porTicket,
      "recientes"       => $recientes,
    ]);
  }
}
