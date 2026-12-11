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

class ReporteAvisos
{
  protected static function normalizeTipoAviso($value)
  {
    if ($value === null) return null;

    $value = trim((string)$value);
    if ($value === '') return '';

    $lower = function_exists('mb_strtolower')
      ? mb_strtolower($value, 'UTF-8')
      : strtolower($value);

    if ($lower === 'nuevo' || $lower === 'nuevos') {
      return 'nuevo';
    }
    if ($lower === 'retoque' || $lower === 'retoques') {
      return 'retoque';
    }

    return $lower;
  }

  protected static function cfg()
  {
    return [
      'table_full'     => DB_PREFIX . 'jet_cct_retoques',
      'date_col'       => 'fecha',
      'id_field'       => 'id_empleado',
      'func_field'     => 'creador',
      'tipo_aviso'     => 'tipo_aviso',
      'ruta'           => 'ruta',
      'barrio'         => 'barrio',
      'tipo_inmueble'  => 'tipo_inmueble',
      'categoria'      => 'categoria',
      'sucursal'       => 'sucursal',
      'pego_aviso'     => 'pego_aviso',
      'razon'          => 'razon',
      'sector'         => 'sector',
    ];
  }

  public static function estadisticas()
  {
    $db     = db();
    $year   = (int) param('year', date('Y'));
    $month  = (int) param('month', 0);
    $idEmp  = param('id_empleado', null);
    $tipoAv = self::normalizeTipoAviso(param('tipo_aviso', null));
    $cfg    = self::cfg();

    $table   = $cfg['table_full'];
    $dateCol = $cfg['date_col'];
    $idField = $cfg['id_field'];
    $funcFld = $cfg['func_field'];

    // Filtros BASE (solo NOT NULL)
    $baseFilters = [];
    $baseFilters[] = "{$dateCol} IS NOT NULL";

    // Filtros USUARIO (todos los filtros aplicados por el usuario)
    $userFilters = [];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $userFilters[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($tipoAv !== null && $tipoAv !== '') {
      $tipoEsc = $db->real_escape_string($tipoAv);
      $userFilters[] = "UPPER(TRIM(p.{$cfg['tipo_aviso']})) = UPPER(TRIM('{$tipoEsc}'))";
    }

    // Agregar filtros adicionales
    $addTextFilter = function ($paramName, $colName) use (&$userFilters, $db, $cfg) {
      $val = param($paramName, null);
      if ($val !== null && $val !== '') {
        $valEsc = $db->real_escape_string($val);
        $userFilters[] = "UPPER(TRIM(p.{$cfg[$colName]})) = UPPER(TRIM('{$valEsc}'))";
      }
    };

    $addTextFilter('ruta', 'ruta');
    $addTextFilter('barrio', 'barrio');
    $addTextFilter('tipo_inmueble', 'tipo_inmueble');
    $addTextFilter('categoria', 'categoria');
    $addTextFilter('sucursal', 'sucursal');
    $addTextFilter('pego_aviso', 'pego_aviso');
    $addTextFilter('razon', 'razon');
    $addTextFilter('sector', 'sector');

    // WHERE para año actual CON filtros de usuario
    $filters = array_merge($baseFilters, $userFilters);
    $filters[] = "YEAR(FROM_UNIXTIME({$dateCol})) = {$year}";
    if ($month >= 1 && $month <= 12) {
      $filters[] = "MONTH(FROM_UNIXTIME({$dateCol})) = {$month}";
    }
    $where = "WHERE " . implode(' AND ', $filters);

    // WHERE para serie anual (con MISMOS filtros que where para coherencia)
    $whereNotNull = "WHERE " . implode(' AND ', array_merge($baseFilters, $userFilters));

    $funcExpr = "COALESCE({$funcFld}, 'Sin nombre')";
    $funcKey  = "UPPER(TRIM({$funcExpr}))";

    $mkExpr = function ($col) {
      return "COALESCE({$col}, 'Sin dato')";
    };
    $mkKey = function ($expr) {
      return "UPPER(TRIM({$expr}))";
    };

    $sqlMensual = "
      SELECT MONTH(FROM_UNIXTIME({$dateCol})) AS month, COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereNotNull}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    // Acumulado por año (con los mismos filtros de usuario para coherencia)
    $sqlAcumulado = "
      SELECT 
        YEAR(FROM_UNIXTIME({$dateCol})) AS year,
        COUNT(*) AS total_year,
        SUM(COUNT(*)) OVER (ORDER BY YEAR(FROM_UNIXTIME({$dateCol}))) AS acumulado
      FROM {$table} p
      {$whereNotNull}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    $sqlFunc = "
      SELECT MIN({$funcExpr}) AS funcionario, COUNT(*) AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$where}
      GROUP BY {$funcKey}
      ORDER BY total DESC
    ";

    $groupCols = [
      'tipo_aviso',
      'ruta',
      'barrio',
      'tipo_inmueble',
      'categoria',
      'sucursal',
      'pego_aviso',
      'razon',
      'sector',
    ];

    $queries = [];
    foreach ($groupCols as $c) {
      $expr = $mkExpr($cfg[$c]);
      $key  = $mkKey($expr);
      $queries[$c] = "
        SELECT MIN({$expr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$where}
        GROUP BY {$key}
        ORDER BY total DESC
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
    $serieAcumulado = $q($sqlAcumulado);

    $resp = [
      "success"        => true,
      "year"           => $year,
      "month"          => ($month >= 1 && $month <= 12) ? $month : null,
      "total_year"     => array_sum(array_column($serieMensual, 'total')),
      "serie_mensual"  => $serieMensual,
      "serie_anual"    => $serieAnual,
      "serie_acumulado" => $serieAcumulado,
      "por_funcionario" => $porFunc,
      "filters"        => [
        "id_empleado" => $idEmp,
        "tipo_aviso"  => $tipoAv,
      ],
    ];

    foreach ($queries as $key => $sql) {
      $resp["por_{$key}"] = $q($sql);
    }

    json($resp);
  }
}
