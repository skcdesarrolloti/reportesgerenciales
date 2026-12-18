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

class ReporteServiciosPublicos
{
  protected static $table = DB_PREFIX . 'jet_cct_revisiones_servicios';

  public static function estadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));
    if ($year < 2000 || $year > 2100) {
      $year = (int) date('Y');
    }
    $monthFrom = param('month_from', null);
    $monthTo = param('month_to', null);
    $month = param('month', null);

    if ($monthFrom !== null && trim((string) $monthFrom) !== '' && (int) $monthFrom > 0) {
      $monthFrom = max(1, min(12, (int) $monthFrom));
    } else {
      $monthFrom = null;
    }
    if ($monthTo !== null && trim((string) $monthTo) !== '' && (int) $monthTo > 0) {
      $monthTo = max(1, min(12, (int) $monthTo));
    } else {
      $monthTo = null;
    }
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      $tmp = $monthFrom;
      $monthFrom = $monthTo;
      $monthTo = $tmp;
    }
    if ($month !== null && trim((string) $month) !== '' && (int) $month > 0) {
      $month = max(1, min(12, (int) $month));
    } else {
      $month = null;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }

    $idEmp        = clean_text(param('id_empleado', null));
    $sucursal     = clean_text(param('sucursal', null));
    $tipoInmueble = clean_text(param('tipo_inmueble', null));
    $tipoNegocio  = clean_text(param('tipo_negocio', null));
    $destinacion  = clean_text(param('destinacion', null));
    $barrio       = clean_text(param('barrio', null));
    $estrato      = clean_text(param('estrato', null));
    $resultado    = clean_text(param('resultado', null));
    $search       = clean_text(param('search', param('q', null)));

    $table = self::$table;
    $dateCol = 'fecha';
    $yearStartTs = (int) strtotime("{$year}-01-01 00:00:00");
    $yearEndTs = (int) strtotime("{$year}-12-31 23:59:59");

    $filters = [];
    $filtersNoYear = [];
    $addFilter = function ($clause, $includeInNoYear = true) use (&$filters, &$filtersNoYear) {
      $filters[] = $clause;
      if ($includeInNoYear) {
        $filtersNoYear[] = $clause;
      }
    };

    $addFilter("p.`{$dateCol}` IS NOT NULL AND p.`{$dateCol}` > 0", true);
    $addFilter("p.`{$dateCol}` >= {$yearStartTs} AND p.`{$dateCol}` <= {$yearEndTs}", false);
    if ($monthFrom !== null && $monthTo !== null) {
      $addFilter("MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) BETWEEN {$monthFrom} AND {$monthTo}", true);
    } elseif ($month !== null) {
      $addFilter("MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) = {$month}", true);
    }

    $addEq = function ($col, $val) use ($db, $addFilter) {
      if ($val === null || $val === '') return;
      $esc = $db->real_escape_string($val);
      $addFilter("p.`{$col}` = '{$esc}'", true);
    };

    $addEq('id_empleado', $idEmp);
    if ($sucursal !== null && $sucursal !== '') {
      $esc = $db->real_escape_string($sucursal);
      $addFilter("(COALESCE(c.sucursal, p.sucursal) = '{$esc}')", true);
    }
    if ($tipoInmueble !== null && $tipoInmueble !== '') {
      $esc = $db->real_escape_string($tipoInmueble);
      $addFilter("(c.tipo_inmueble = '{$esc}')", true);
    }
    if ($tipoNegocio !== null && $tipoNegocio !== '') {
      $esc = $db->real_escape_string($tipoNegocio);
      $addFilter("(c.tipo = '{$esc}')", true);
    }
    if ($destinacion !== null && $destinacion !== '') {
      $esc = $db->real_escape_string($destinacion);
      $addFilter("(c.destinacion_inmueble = '{$esc}')", true);
    }
    if ($barrio !== null && $barrio !== '') {
      $esc = $db->real_escape_string($barrio);
      $addFilter("(c.barrio = '{$esc}')", true);
    }
    if ($estrato !== null && $estrato !== '') {
      $esc = $db->real_escape_string($estrato);
      $addFilter("(c.estrato = '{$esc}')", true);
    }
    if ($resultado !== null && $resultado !== '') {
      $esc = $db->real_escape_string($resultado);
      $addFilter("(
        LOWER(TRIM(COALESCE(p.resultado_tiempo_luz, ''))) = LOWER(TRIM('{$esc}')) OR
        LOWER(TRIM(COALESCE(p.resultado_tiempo_agua, ''))) = LOWER(TRIM('{$esc}')) OR
        LOWER(TRIM(COALESCE(p.resultado_tiempo_gas, ''))) = LOWER(TRIM('{$esc}'))
      )", true);
    }

    if ($search !== null && $search !== '') {
      $esc = $db->real_escape_string($search);
      $addFilter("(p.contrato LIKE '%{$esc}%' OR p.inmueble LIKE '%{$esc}%' OR p.direccion LIKE '%{$esc}%' OR p.arrendatario LIKE '%{$esc}%' OR p.propietario LIKE '%{$esc}%')", true);
    }

    $where = $filters ? "WHERE " . implode(' AND ', $filters) : '';
    $whereNoYear = $filtersNoYear ? "WHERE " . implode(' AND ', $filtersNoYear) : '';

    $joinFunc = "LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";
    $joinContrato = "LEFT JOIN " . DB_PREFIX . "jet_cct_contratos_arrendamiento c ON c.contrato COLLATE utf8mb4_unicode_520_ci = p.id_contrato COLLATE utf8mb4_unicode_520_ci";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json([
          "error" => true,
          "detail" => $db->error,
          "query" => $sql,
        ], 500);
      }
      return fetch_all_assoc($res);
    };
    $alDiaLuzExpr = "REPLACE(LOWER(TRIM(COALESCE(p.resultado_tiempo_luz, ''))), ' ', '') = 'aldia'";
    $alDiaAguaExpr = "REPLACE(LOWER(TRIM(COALESCE(p.resultado_tiempo_agua, ''))), ' ', '') = 'aldia'";
    $alDiaGasExpr = "REPLACE(LOWER(TRIM(COALESCE(p.resultado_tiempo_gas, ''))), ' ', '') = 'aldia'";

    $totales = $q("
      SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN p.fecha_revision_luz IS NOT NULL AND p.fecha_revision_luz > 0 THEN 1 ELSE 0 END) AS luz,
        SUM(CASE WHEN p.fecha_revision_agua IS NOT NULL AND p.fecha_revision_agua > 0 THEN 1 ELSE 0 END) AS agua,
        SUM(CASE WHEN p.fecha_revision_gas IS NOT NULL AND p.fecha_revision_gas > 0 THEN 1 ELSE 0 END) AS gas,
        SUM(CASE WHEN {$alDiaLuzExpr} THEN 1 ELSE 0 END)  AS al_dia_luz,
        SUM(CASE WHEN {$alDiaAguaExpr} THEN 1 ELSE 0 END) AS al_dia_agua,
        SUM(CASE WHEN {$alDiaGasExpr} THEN 1 ELSE 0 END)  AS al_dia_gas
      FROM {$table} p
      {$joinContrato}
      {$where}
    ");

    $serieMensual = $q("
      SELECT MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) AS month, COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY month
      ORDER BY month ASC
    ");

    $serieAnual = $q("
      SELECT YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) AS year, COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$whereNoYear}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $porFuncionario = $q("
      SELECT 
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS emp_key,
        MIN(COALESCE(f.nombre, 'Sin funcionario')) AS funcionario,
        COUNT(*) AS total
      FROM {$table} p
      {$joinFunc}
      {$where}
      GROUP BY emp_key
      ORDER BY total DESC
    ");

    // Gestión contractual (dic. 2026): cada revisión se clasifica por su peor servicio, como el panel inmobiliario
    // (MaintenanceMetricsReport::publicServices): crítico > mora (30 o 60 días) > al día; sin ningún resultado = sin resultado.
    // «Durante la ocupación» (columna tipo) es la que cuenta para el cumplimiento; las demás son antes de la entrega.
    $resServicio = function ($s) {
      return "LOWER(COALESCE(p.resultado_tiempo_{$s}, ''))";
    };
    $alguno = function ($cond) use ($resServicio) {
      return '(' . implode(' OR ', array_map(function ($s) use ($cond, $resServicio) {
        return str_replace('{r}', $resServicio($s), $cond);
      }, ['luz', 'agua', 'gas'])) . ')';
    };
    $criticoExpr = $alguno("{r} LIKE '%critic%'");
    $moraExpr = "(NOT {$criticoExpr} AND " . $alguno("({r} LIKE '%30%' OR {r} LIKE '%60%')") . ")";
    $alDiaExpr = "(NOT {$criticoExpr} AND NOT " . $alguno("({r} LIKE '%30%' OR {r} LIKE '%60%')") . " AND " . $alguno("REPLACE({r}, ' ', '') LIKE '%aldia%'") . ")";
    $sinResultadoExpr = "(" . implode(' AND ', array_map(function ($s) use ($resServicio) {
      return "TRIM({$resServicio($s)}) = ''";
    }, ['luz', 'agua', 'gas'])) . ")";
    $duranteExpr = "LOWER(COALESCE(p.tipo, '')) LIKE '%durante%'";
    $camposGestion = "
        COUNT(*) AS total,
        SUM(CASE WHEN {$duranteExpr} THEN 1 ELSE 0 END) AS durante,
        SUM(CASE WHEN {$alDiaExpr} THEN 1 ELSE 0 END) AS al_dia,
        SUM(CASE WHEN {$moraExpr} THEN 1 ELSE 0 END) AS mora,
        SUM(CASE WHEN {$criticoExpr} THEN 1 ELSE 0 END) AS critico,
        SUM(CASE WHEN {$sinResultadoExpr} THEN 1 ELSE 0 END) AS sin_resultado";

    $serieGestion = $q("
      SELECT MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) AS month, {$camposGestion}
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY month
      ORDER BY month ASC
    ");

    $porFuncionarioGestion = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.id_empleado), ''), '') AS id_empleado,
        MIN(COALESCE(f.nombre, '')) AS nombre,
        {$camposGestion}
      FROM {$table} p
      {$joinContrato}
      {$joinFunc}
      {$where}
      GROUP BY COALESCE(NULLIF(TRIM(p.id_empleado), ''), '')
      ORDER BY total DESC
    ");

    $porSucursal = $q("
      SELECT COALESCE(c.sucursal, p.sucursal, 'Sin sucursal') AS sucursal,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.sucursal, p.sucursal, 'Sin sucursal')))
      ORDER BY total DESC
    ");

    $porTipoInmueble = $q("
      SELECT COALESCE(c.tipo_inmueble, 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.tipo_inmueble, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porTipoNegocio = $q("
      SELECT COALESCE(c.tipo, 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.tipo, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porDestinacion = $q("
      SELECT COALESCE(c.destinacion_inmueble, 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.destinacion_inmueble, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porBarrio = $q("
      SELECT COALESCE(c.barrio, 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.barrio, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porEstrato = $q("
      SELECT COALESCE(c.estrato, 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$joinContrato}
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(c.estrato, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porResultado = function ($campoFecha, $campoResultado) use ($table, $where, $q, $joinContrato) {
      $sql = "
        SELECT
          COALESCE(p.{$campoResultado}, 'Sin dato') AS categoria,
          COUNT(*) AS total
        FROM {$table} p
        {$joinContrato}
        {$where}
        AND p.{$campoFecha} IS NOT NULL AND p.{$campoFecha} > 0
        GROUP BY UPPER(TRIM(COALESCE(p.{$campoResultado}, 'Sin dato')))
        ORDER BY total DESC
      ";
      return $q($sql);
    };

    $luz = $porResultado('fecha_revision_luz', 'resultado_tiempo_luz');
    $agua = $porResultado('fecha_revision_agua', 'resultado_tiempo_agua');
    $gas = $porResultado('fecha_revision_gas', 'resultado_tiempo_gas');

    $recientes = $q("
      SELECT
        p._ID,
        p.fecha,
        FROM_UNIXTIME(p.fecha) AS fecha_iso,
        p.contrato,
        p.inmueble,
        p.direccion,
        p.arrendatario,
        p.propietario,
        p.resultado_tiempo_luz,
        p.resultado_tiempo_agua,
        p.resultado_tiempo_gas,
        p.id_empleado,
        COALESCE(f.nombre, '') AS empleado_nombre,
        COALESCE(c.sucursal, p.sucursal, '') AS sucursal,
        COALESCE(c.tipo_inmueble, '') AS tipo_inmueble,
        COALESCE(c.destinacion_inmueble, '') AS destinacion_inmueble,
        COALESCE(c.barrio, '') AS barrio,
        COALESCE(c.estrato, '') AS estrato
      FROM {$table} p
      {$joinContrato}
      {$joinFunc}
      {$where}
      ORDER BY p.fecha DESC
      LIMIT 120
    ");

    json([
      "success" => true,
      "year" => $year,
      "totales" => $totales[0] ?? [],
      "serie_mensual" => $serieMensual,
      "serie_anual" => $serieAnual,
      "por_funcionario" => $porFuncionario,
      "serie_gestion" => $serieGestion,
      "por_funcionario_gestion" => $porFuncionarioGestion,
      "por_sucursal" => $porSucursal,
      "por_tipo_inmueble" => $porTipoInmueble,
      "por_tipo_negocio" => $porTipoNegocio,
      "por_destinacion" => $porDestinacion,
      "por_barrio" => $porBarrio,
      "por_estrato" => $porEstrato,
      "por_resultado_luz" => $luz,
      "por_resultado_agua" => $agua,
      "por_resultado_gas" => $gas,
      "resultados" => [
        "luz" => $luz,
        "agua" => $agua,
        "gas" => $gas,
      ],
      "recientes" => $recientes,
    ]);
  }
}
