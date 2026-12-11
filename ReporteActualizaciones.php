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

class ReporteActualizaciones
{
  protected static function cfg($tipo)
  {
    $tipo = strtolower($tipo);
    if (!in_array($tipo, ['actualizaciones', 'despublicaciones'])) {
      json(["error" => true, "message" => "Tipo invÃ¡lido"], 400);
    }

    $table = $tipo === 'actualizaciones'
      ? 'jet_cct_actualizaciones'
      : 'jet_cct_despublicaciones';

    return [
      'table_full'   => DB_PREFIX . $table,
      'date_col'     => 'fecha',
      'id_field'     => 'id_empleado',
      'func_field'   => 'empleado',
      'estado_field' => $tipo === 'actualizaciones' ? 'observacion_actualizacion' : 'estado',
      'tipo_field'   => 'tipo_publicacion',
      'obs_field'    => $tipo === 'despublicaciones' ? 'observacion_despublicacion' : null,
    ];
  }

  public static function estadisticas()
  {
    $db   = db();
    $tipo = strtolower(param('tipo', 'actualizaciones'));
    $year = (int)param('year', date('Y'));
    $month = (int) param('month', 0);
    $idEmp = param('id_empleado', null);
    $tipoPublicacion = param('tipo_publicacion', null);
    $categoriaPublicacion = param('categoria_publicacion', null);
    $destinacionPublicacion = param('destinacion_publicacion', null);
    $estadoFiltro = param('estado', null);

    $cfg     = self::cfg($tipo);
    $table   = $cfg['table_full'];
    $dateCol = $cfg['date_col'];
    $idField = $cfg['id_field'];
    $funcFld = $cfg['func_field'];
    $estado  = $cfg['estado_field'];
    $tipoPub = $cfg['tipo_field'];
    $obsFld  = $cfg['obs_field'];

    // DueÃ±o (solo despublicaciones)
    $funcIdField = ($tipo === 'despublicaciones') ? 'id_empleado_dueno' : $idField;
    $filterIdField = "p.`{$funcIdField}`";

    $filtersYear = [
      "p.`{$dateCol}` IS NOT NULL",
      "YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) = {$year}"
    ];
    if ($month >= 1 && $month <= 12) {
      $filtersYear[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) = {$month}";
    }
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersYear[] = "{$filterIdField} COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($tipoPublicacion !== null && $tipoPublicacion !== '') {
      $tipoEsc = $db->real_escape_string($tipoPublicacion);
      $filtersYear[] = "p.`tipo_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$tipoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($categoriaPublicacion !== null && $categoriaPublicacion !== '') {
      $catEsc = $db->real_escape_string($categoriaPublicacion);
      $filtersYear[] = "p.`categoria_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$catEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($destinacionPublicacion !== null && $destinacionPublicacion !== '') {
      $destEsc = $db->real_escape_string($destinacionPublicacion);
      $filtersYear[] = "p.`destinacion_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$destEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($estadoFiltro !== null && $estadoFiltro !== '') {
      $estadoEsc = $db->real_escape_string($estadoFiltro);
      $filtersYear[] = "p.`{$estado}` COLLATE utf8mb4_unicode_520_ci = '{$estadoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    // Filtros base para obtener opciones (sin filtros de publicación)
    $filtersBase = [
      "p.`{$dateCol}` IS NOT NULL",
      "YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) = {$year}"
    ];
    if ($month >= 1 && $month <= 12) {
      $filtersBase[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) = {$month}";
    }
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersBase[] = "{$filterIdField} COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    // HistÃ³rico (serie anual) respeta todos los filtros
    $filtersHist = ["p.`{$dateCol}` IS NOT NULL"];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersHist[] = "{$filterIdField} COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($tipoPublicacion !== null && $tipoPublicacion !== '') {
      $tipoEsc = $db->real_escape_string($tipoPublicacion);
      $filtersHist[] = "p.`tipo_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$tipoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($categoriaPublicacion !== null && $categoriaPublicacion !== '') {
      $catEsc = $db->real_escape_string($categoriaPublicacion);
      $filtersHist[] = "p.`categoria_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$catEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($destinacionPublicacion !== null && $destinacionPublicacion !== '') {
      $destEsc = $db->real_escape_string($destinacionPublicacion);
      $filtersHist[] = "p.`destinacion_publicacion` COLLATE utf8mb4_unicode_520_ci = '{$destEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($estadoFiltro !== null && $estadoFiltro !== '') {
      $estadoEsc = $db->real_escape_string($estadoFiltro);
      $filtersHist[] = "p.`{$estado}` COLLATE utf8mb4_unicode_520_ci = '{$estadoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    $whereYear = "WHERE " . implode(' AND ', $filtersYear);
    $whereBase = "WHERE " . implode(' AND ', $filtersBase);
    $whereHist = "WHERE " . implode(' AND ', $filtersHist);

    $funcExpr   = "COALESCE(f.nombre, {$funcFld}, 'Sin nombre')";
    $funcKey    = "UPPER(TRIM({$funcExpr}))";
    $estadoExpr = "COALESCE({$estado}, 'Sin dato')";
    $estadoKey  = "UPPER(TRIM({$estadoExpr}))";
    $tipoExpr   = "COALESCE({$tipoPub}, 'Sin dato')";
    $tipoKey    = "UPPER(TRIM({$tipoExpr}))";
    $obsExpr    = $obsFld ? "COALESCE({$obsFld}, 'Sin dato')" : null;
    $obsKey     = $obsExpr ? "UPPER(TRIM({$obsExpr}))" : null;
    $inmuebleUniqueExpr = "CASE
      WHEN TRIM(COALESCE(p.`id_inmueble`, '')) = '' THEN CONCAT('__ROW__', p.`_ID`)
      ELSE UPPER(TRIM(COALESCE(p.`id_inmueble`, '')))
    END";
    $countExpr = ($tipo === 'despublicaciones')
      ? "COUNT(DISTINCT {$inmuebleUniqueExpr})"
      : "COUNT(*)";

    $sqlMensual = "
      SELECT MONTH(FROM_UNIXTIME({$dateCol})) AS month, {$countExpr} AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, {$countExpr} AS total
      FROM {$table} p
      {$whereHist}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    $sqlFunc = "
      SELECT MIN({$funcExpr}) AS funcionario, {$countExpr} AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = {$filterIdField} COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY {$funcKey}
      ORDER BY total DESC
    ";

    $sqlEstado = "
      SELECT MIN({$estadoExpr}) AS categoria, {$countExpr} AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$estadoKey}
      ORDER BY total DESC
    ";

    $sqlTipo = "
      SELECT MIN({$tipoExpr}) AS categoria, {$countExpr} AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$tipoKey}
      ORDER BY total DESC
    ";

    $categoriaExpr = "COALESCE(p.`categoria_publicacion`, 'Sin dato')";
    $categoriaKey = "UPPER(TRIM({$categoriaExpr}))";
    $sqlCategoria = "
      SELECT MIN({$categoriaExpr}) AS categoria, {$countExpr} AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$categoriaKey}
      ORDER BY total DESC
    ";

    $destinacionExpr = "COALESCE(p.`destinacion_publicacion`, 'Sin dato')";
    $destinacionKey = "UPPER(TRIM({$destinacionExpr}))";
    $sqlDestinacion = "
      SELECT MIN({$destinacionExpr}) AS categoria, {$countExpr} AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$destinacionKey}
      ORDER BY total DESC
    ";

    $sqlObs = $obsExpr ? "
      SELECT MIN({$obsExpr}) AS categoria, {$countExpr} AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$obsKey}
      ORDER BY total DESC
    " : null;

    // Solo para despublicaciones: agrupados por inmueble y por dueÃ±o del inmueble (funcionario)
    $sqlInmueble = null;
    $sqlFuncMes = null;
    $sqlFuncInm = null;
    if ($tipo === 'despublicaciones') {
      $inmExpr = "COALESCE(p.`id_inmueble`, 'Sin inmueble')";
      $inmKey  = "UPPER(TRIM({$inmExpr}))";
      $sqlInmueble = "
        SELECT MIN({$inmExpr}) AS categoria, {$countExpr} AS total
        FROM {$table} p
        {$whereYear}
        GROUP BY {$inmKey}
        ORDER BY total DESC
      ";

      $sqlFuncInm = "
        SELECT 
          COALESCE(f.nombre, 'Sin nombre') AS funcionario,
          {$countExpr} AS total
        FROM {$table} p
        LEFT JOIN wp_jet_cct_funcionarios f
          ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`id_empleado_dueno` COLLATE utf8mb4_unicode_520_ci
        {$whereYear}
        GROUP BY funcionario
        ORDER BY total DESC
      ";

      $sqlFuncMes = "
        SELECT 
          MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) AS month,
          MIN(COALESCE(f.nombre, 'Sin nombre')) AS funcionario,
          {$countExpr} AS total
        FROM {$table} p
        LEFT JOIN wp_jet_cct_funcionarios f
          ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`id_empleado_dueno` COLLATE utf8mb4_unicode_520_ci
        {$whereYear}
        GROUP BY month, {$funcKey}
        ORDER BY month ASC, total DESC
      ";
    }

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(["error" => true, "detail" => $db->error, "query" => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q($sqlMensual);
    $serieAnual   = $q($sqlAnual);
    $porFunc      = $q($sqlFunc);
    $porEstado    = $q($sqlEstado);
    $porTipo      = $q($sqlTipo);
    $porCategoria = $q($sqlCategoria);
    $porDestinacion = $q($sqlDestinacion);
    $porObs       = $sqlObs ? $q($sqlObs) : [];
    $porInmueble  = $sqlInmueble ? $q($sqlInmueble) : [];
    $porFuncMes   = $sqlFuncMes ? $q($sqlFuncMes) : [];
    $porFuncInm   = $sqlFuncInm ? $q($sqlFuncInm) : [];

    $totalYear = array_sum(array_column($serieMensual, 'total'));

    json([
      "success"        => true,
      "tipo"           => $tipo,
      "year"           => $year,
      "month"          => ($month >= 1 && $month <= 12) ? $month : null,
      "total_year"     => $totalYear,
      "serie_mensual"  => $serieMensual,
      "serie_anual"    => $serieAnual,
      "por_funcionario" => $porFunc,
      "por_estado"     => $porEstado,
      "por_tipo"       => $porTipo,
      "por_categoria"  => $porCategoria,
      "por_destinacion" => $porDestinacion,
      "por_observacion" => $porObs,
      "por_inmueble"   => $porInmueble,
      "por_funcionario_mes" => $porFuncMes,
      "por_funcionario_inmueble" => $porFuncInm,
    ]);
  }
}
