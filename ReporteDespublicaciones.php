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

class ReporteDespublicaciones
{
  public static function estadisticas()
  {
    $db = db();
    $year = (int)param('year', date('Y'));
    $idEmp = param('id_empleado', null);
    $tipoPublicacion = param('tipo_publicacion', null);
    $categoriaPublicacion = param('categoria_publicacion', null);
    $destinacionPublicacion = param('destinacion_publicacion', null);
    $estadoFiltro = param('estado', null);

    $table = DB_PREFIX . 'jet_cct_despublicaciones';
    $dateCol = 'fecha';
    $idField = 'id_empleado_dueno'; // Para despublicaciones, el dueño del inmueble es quien lo despublicó

    // Filtros año completo (con todos los filtros)
    $filtersYear = [
      "p.`{$dateCol}` IS NOT NULL",
      "YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) = {$year}"
    ];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersYear[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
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
      $filtersYear[] = "p.`estado` COLLATE utf8mb4_unicode_520_ci = '{$estadoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    // Filtros base para obtener opciones de dropdowns (solo fecha y empleado, sin filtros de publicación)
    $filtersBase = [
      "p.`{$dateCol}` IS NOT NULL",
      "YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) = {$year}"
    ];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersBase[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    // Filtros históricos (serie anual) respetan todos los filtros
    $filtersHist = ["p.`{$dateCol}` IS NOT NULL"];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersHist[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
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
      $filtersHist[] = "p.`estado` COLLATE utf8mb4_unicode_520_ci = '{$estadoEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    $whereYear = "WHERE " . implode(' AND ', $filtersYear);
    $whereBase = "WHERE " . implode(' AND ', $filtersBase);
    $whereHist = "WHERE " . implode(' AND ', $filtersHist);

    // Expresiones para consolidar datos
    $estadoExpr = "COALESCE(p.`estado`, 'Sin dato')";
    $estadoKey  = "UPPER(TRIM({$estadoExpr}))";
    $tipoExpr   = "COALESCE(p.`tipo_publicacion`, 'Sin dato')";
    $tipoKey    = "UPPER(TRIM({$tipoExpr}))";
    $categoriaExpr = "COALESCE(p.`categoria_publicacion`, 'Sin dato')";
    $categoriaKey = "UPPER(TRIM({$categoriaExpr}))";
    $destinacionExpr = "COALESCE(p.`destinacion_publicacion`, 'Sin dato')";
    $destinacionKey = "UPPER(TRIM({$destinacionExpr}))";

    // Series mensuales y anuales
    $sqlMensual = "
      SELECT MONTH(FROM_UNIXTIME({$dateCol})) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereHist}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    // Tablas
    $sqlFunc = "
      SELECT 
        COALESCE(f.nombre, p.`empleado`, 'Sin nombre') AS funcionario,
        COUNT(*) AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY funcionario
      ORDER BY total DESC
    ";

    $sqlEstado = "
      SELECT MIN({$estadoExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$estadoKey}
      ORDER BY total DESC
    ";

    $sqlTipo = "
      SELECT MIN({$tipoExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$tipoKey}
      ORDER BY total DESC
    ";

    $sqlCategoria = "
      SELECT MIN({$categoriaExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$categoriaKey}
      ORDER BY total DESC
    ";

    $sqlDestinacion = "
      SELECT MIN({$destinacionExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereBase}
      GROUP BY {$destinacionKey}
      ORDER BY total DESC
    ";

    // Tabla por inmueble
    $inmExpr = "COALESCE(p.`id_inmueble`, 'Sin inmueble')";
    $inmKey  = "UPPER(TRIM({$inmExpr}))";
    $sqlInmueble = "
      SELECT MIN({$inmExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$inmKey}
      ORDER BY total DESC
    ";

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
    $porInmueble  = $q($sqlInmueble);

    // Totales
    $total = array_reduce($serieMensual, fn($sum, $row) => $sum + (int)$row['total'], 0);
    $totalHistorico = array_reduce($serieAnual, fn($sum, $row) => $sum + (int)$row['total'], 0);

    return json([
      "total" => $total,
      "totalHistorico" => $totalHistorico,
      "serieMensual" => $serieMensual,
      "serieAnual" => $serieAnual,
      "porFunc" => $porFunc,
      "porEstado" => $porEstado,
      "porTipo" => $porTipo,
      "porCategoria" => $porCategoria,
      "porDestinacion" => $porDestinacion,
      "porInmueble" => $porInmueble,
    ]);
  }
}

if (route('/reportes/despublicaciones', ['GET'])) {
  ReporteDespublicaciones::estadisticas();
}
