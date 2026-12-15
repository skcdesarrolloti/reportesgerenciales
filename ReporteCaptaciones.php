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
require_once __DIR__ . '/CaptacionesIndicadores.php';

class ReporteCaptaciones
{
  public static function estadisticas()
  {
    try {
      self::runEstadisticas();
    } catch (\Throwable $e) {
      if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
      }
      echo json_encode([
        "error" => true,
        "message" => "Error interno en el servidor",
        "detail" => $e->getMessage(),
        "file" => $e->getFile(),
        "line" => $e->getLine(),
        "trace" => $e->getTraceAsString(),
      ], JSON_UNESCAPED_UNICODE);
      exit;
    }
  }

  private static function runEstadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));

    $monthFrom = param('month_from', null);
    $monthTo   = param('month_to', null);
    $monthSingle = param('month', null);
    if ($monthSingle !== null && $monthSingle !== '' && (int) $monthSingle > 0) {
      $m = max(1, min(12, (int) $monthSingle));
      $monthFrom = $monthFrom ?? $m;
      $monthTo   = $monthTo ?? $m;
    }
    if ($monthFrom !== null && $monthFrom !== '' && (int) $monthFrom > 0) {
      $monthFrom = max(1, min(12, (int) $monthFrom));
    } else {
      $monthFrom = null;
    }
    if ($monthTo !== null && $monthTo !== '' && (int) $monthTo > 0) {
      $monthTo = max(1, min(12, (int) $monthTo));
    } else {
      $monthTo = null;
    }
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      $tmp = $monthFrom;
      $monthFrom = $monthTo;
      $monthTo = $tmp;
    }
    $currentYear = (int) date('Y');
    $currentMonth = (int) date('m');
    $currentDay = (int) date('d');
    $monthRangeClause = '';
    $monthRangeEndDayClause = '';
    if ($monthFrom !== null && $monthTo !== null) {
      $tsFrom = mktime(0, 0, 0, $monthFrom, 1, $year);
      $lastDay = (int) date('t', mktime(0, 0, 0, $monthTo, 1, $year));
      $endDay = $lastDay;
      if ($year === $currentYear && $monthTo === $currentMonth && $currentDay < $lastDay) {
        $endDay = $currentDay;
      }
      // day_to: corta el ultimo mes en ese dia (comparar el mes en curso con los mismos dias del ano anterior).
      $dayTo = (int) param('day_to', 0);
      if ($dayTo >= 1 && $dayTo < $endDay) {
        $endDay = $dayTo;
      }
      $tsTo = mktime(23, 59, 59, $monthTo, $endDay, $year);
      $monthRangeClause = "AND fecha_publicacion >= {$tsFrom} AND fecha_publicacion <= {$tsTo}";
    }

    $table    = DB_PREFIX . 'jet_cct_inmuebles';
    $date_col = 'fecha_publicacion';
    $id_field = 'id_funcionario';
    $tipoFld  = 'tipo_inmueble';
    $extraFld = 'tipo_negocio';
    $catFld   = 'tipo_negocio';

    // columnas disponibles
    $columns = [];
    if ($resCols = $db->query("SHOW COLUMNS FROM {$table}")) {
      while ($row = $resCols->fetch_assoc()) {
        $columns[] = $row['Field'];
      }
    }
    $hasCol = function ($col) use ($columns) {
      return in_array($col, $columns, true);
    };

    $dateField    = "p.`{$date_col}`";
    $tipoExpr     = "COALESCE(p.`{$tipoFld}`, 'Sin dato')";
    $tipoKey      = "UPPER(TRIM({$tipoExpr}))";
    $extraExpr    = "COALESCE(p.`{$extraFld}`, 'Sin dato')";
    $extraKey     = "UPPER(TRIM({$extraExpr}))";
    $funcExpr     = "COALESCE(f.nombre, 'Sin nombre')";
    $funcKey      = "UPPER(TRIM({$funcExpr}))";
    $catExpr      = "COALESCE(p.`{$catFld}`, 'Sin categoria')";
    $catKey       = "UPPER(TRIM({$catExpr}))";

    $filtros    = [];
    $filtroFunc = clean_text(param('id_empleado', null));
    $filtroTipo = clean_text(param('tipo_inmueble', null));
    $filtroCat  = clean_text(param('categoria', null));
    $filtroExtra = clean_text(param('tipo_negocio', null));
    $filtroProcedencia = clean_text(param('procedencia', null));
    $filtroEstrato = clean_text(param('estrato', null));

    $addIdFilter = function ($paramVal, $col) use (&$filtros, $db, $hasCol) {
      if ($paramVal === null || $paramVal === '') {
        return;
      }
      if (!$hasCol($col)) {
        return;
      }
      $valEsc    = $db->real_escape_string($paramVal);
      $filtros[] = "p.`{$col}` = '{$valEsc}'";
    };

    $addTextFilter = function ($paramName, $colName) use (&$filtros, $db, $hasCol) {
      $val = clean_text(param($paramName, null));
      if ($val === null || $val === '') {
        return;
      }
      if (!$hasCol($colName)) {
        return;
      }
      $valEsc    = $db->real_escape_string($val);
      $exprKey   = "UPPER(TRIM(COALESCE(p.`{$colName}`, '')))";
      $filtros[] = "{$exprKey} = UPPER(TRIM('{$valEsc}'))";
    };

    $addIdFilter($filtroFunc, $id_field);

    if ($filtroTipo !== null && $filtroTipo !== '') {
      $tipoEsc   = $db->real_escape_string($filtroTipo);
      $filtros[] = "{$tipoKey} = UPPER(TRIM('{$tipoEsc}'))";
    }

    if ($filtroCat !== null && $filtroCat !== '') {
      $catEsc    = $db->real_escape_string($filtroCat);
      $filtros[] = "{$catKey} = UPPER(TRIM('{$catEsc}'))";
    }

    if ($filtroExtra !== null && $filtroExtra !== '' && $hasCol($extraFld)) {
      $extraEsc = $db->real_escape_string($filtroExtra);
      $filtros[] = "{$extraKey} = UPPER(TRIM('{$extraEsc}'))";
    }

    // Filtros opcionales segun columnas disponibles
    $addTextFilter('sucursal', 'sucursal');
    $addTextFilter('barrio', 'barrio');
    if ($filtroProcedencia !== null && $filtroProcedencia !== '') {
      $procEsc = $db->real_escape_string($filtroProcedencia);
      $exprProc = "UPPER(TRIM(COALESCE(p.`procedencia`, '')))";
      $filtros[] = "{$exprProc} = UPPER(TRIM('{$procEsc}'))";
    }
    if ($filtroEstrato !== null && $filtroEstrato !== '') {
      $estrEsc = $db->real_escape_string($filtroEstrato);
      $exprEstr = "UPPER(TRIM(COALESCE(p.`estrato`, '')))";
      $filtros[] = "{$exprEstr} = UPPER(TRIM('{$estrEsc}'))";
    }
    $addTextFilter('destinacion', 'destinacion');
    $addTextFilter('tipo_negocio', 'tipo_negocio');

    // Por defecto el reporte de captaciones se limita a captaciones nuevas
    // (si la columna existe). Puede sobreescribirse con ?tipo_captacion=...
    $tipoCaptCol = $hasCol('tipo_captacion')
      ? 'tipo_captacion'
      : ($hasCol('tipo') ? 'tipo' : null);
    if ($tipoCaptCol !== null) {
      $filtroTipoCapt = clean_text(param('tipo_captacion', 'Nueva'));
      if ($filtroTipoCapt !== null && $filtroTipoCapt !== '') {
        $tipoCaptEsc = $db->real_escape_string($filtroTipoCapt);
        $exprTipoCapt = "UPPER(TRIM(COALESCE(p.`{$tipoCaptCol}`, '')))";
        $filtros[] = "{$exprTipoCapt} = UPPER(TRIM('{$tipoCaptEsc}'))";
      }
    }

    // Filtro de estado opcional (solo si se envía ?estado=...).
    if ($hasCol('estado')) {
      $filtroEstado = clean_text(param('estado', null));
      if ($filtroEstado !== null && $filtroEstado !== '') {
        $estadoEsc = $db->real_escape_string($filtroEstado);
        $exprEstado = "UPPER(TRIM(COALESCE(p.`estado`, '')))";
        $filtros[] = "{$exprEstado} = UPPER(TRIM('{$estadoEsc}'))";
      }
    }

    $whereYear = "WHERE {$dateField} IS NOT NULL AND YEAR(FROM_UNIXTIME({$dateField})) = {$year}";
    $whereNotNull = "WHERE {$dateField} IS NOT NULL AND YEAR(FROM_UNIXTIME({$dateField})) <= {$year}";

    // Si estamos consultando el ano actual, cortar hasta la fecha actual.
    if ($year === $currentYear) {
      $cutoffCurrentYear = "(MONTH(FROM_UNIXTIME({$dateField})) < {$currentMonth} OR (MONTH(FROM_UNIXTIME({$dateField})) = {$currentMonth} AND DAY(FROM_UNIXTIME({$dateField})) <= {$currentDay}))";
      $whereYear .= " AND {$cutoffCurrentYear}";
      $whereNotNull .= " AND (YEAR(FROM_UNIXTIME({$dateField})) < {$year} OR {$cutoffCurrentYear})";
    }
    $whereYear .= " " . $monthRangeClause;
    $whereNotNull .= " " . $monthRangeClause;

    if (!empty($filtros)) {
      $and = " AND " . implode(' AND ', $filtros);
      $whereYear    .= $and;
      $whereNotNull .= $and;
    }
    // Desgloses del año respetando filtros activos
    $whereYearBaseOptions = $whereYear;

    // Serie mensual
    $sqlMensual = "
      SELECT MONTH(FROM_UNIXTIME({$dateField})) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ";

    // Serie anual (historico)
    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateField})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereNotNull}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    // Por funcionario
    $sqlFunc = "
      SELECT 
        {$funcKey} AS func_key,
        MIN({$funcExpr}) AS funcionario,
        MIN(NULLIF(TRIM(p.`{$id_field}`), '')) AS func_id,
        COUNT(*) AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$id_field}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY func_key
      ORDER BY total DESC
    ";

    // Por tipo de inmueble
    $sqlTipoInm = "
      SELECT MIN({$tipoExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$tipoKey}
      ORDER BY total DESC
    ";

    // Por tipo de inmueble por mes
    $sqlTipoInmPorMes = "
      SELECT
        MONTH(FROM_UNIXTIME({$dateField})) AS month,
        MIN({$tipoExpr}) AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month, {$tipoKey}
      ORDER BY month ASC, total DESC
    ";

    // Extra (origen / tipo_negocio)
    $sqlExtra = "
      SELECT MIN({$extraExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$extraKey}
      ORDER BY total DESC
    ";

    // Por categoria
    $sqlCategoria = "
      SELECT MIN({$catExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$catKey}
      ORDER BY total DESC
    ";

    // Por categoria por mes
    $sqlCategoriaPorMes = "
      SELECT
        MONTH(FROM_UNIXTIME({$dateField})) AS month,
        MIN({$catExpr}) AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month, {$catKey}
      ORDER BY month ASC, total DESC
    ";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        $errMsg = $db->error;
        error_log("[ReporteCaptaciones] MySQL error: " . $errMsg . " | SQL: " . $sql);
        throw new \Exception("MySQL error: " . $errMsg . " | SQL: " . $sql);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q($sqlMensual);
    $serieAnual   = $q($sqlAnual);
    $porFunc      = $q($sqlFunc);
    $porTipo      = $q($sqlTipoInm);
    $porTipoPorMes = $q($sqlTipoInmPorMes);
    $porExtra     = $q($sqlExtra);
    $porCategoria = $q($sqlCategoria);
    $porCategoriaPorMes = $q($sqlCategoriaPorMes);

    // Agrupaciones adicionales si existen las columnas
    $groupByCol = function ($colName) use ($q, $table, $whereYearBaseOptions, $hasCol, $dateField) {
      if (!$hasCol($colName)) {
        return [[], []];
      }
      $expr = "COALESCE(p.`{$colName}`, 'Sin dato')";
      $key  = "UPPER(TRIM({$expr}))";
      $sql  = "
        SELECT MIN({$expr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
        GROUP BY {$key}
        ORDER BY total DESC
      ";
      $sqlMes = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateField})) AS month,
          MIN({$expr}) AS categoria,
          COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
        GROUP BY month, {$key}
        ORDER BY month ASC, total DESC
      ";
      $rows = $q($sql);
      $rowsMes = $q($sqlMes);
      return [$rows, $rowsMes];
    };

    list($porBarrio, $porBarrioPorMes)       = $groupByCol('barrio');
    list($porProcedencia, $porProcedenciaPorMes) = $groupByCol('procedencia');
    list($porEstrato, $porEstratoPorMes)     = $groupByCol('estrato');
    list($porDestinacion, $porDestinacionPorMes) = $groupByCol('destinacion');

    // Por valor (marca de clase) - usa precio_arriendo o precio_venta según tipo_negocio
    $rangosArriendo = [
      [0,       500000,   '$250K',     '0 - 500K'],
      [500000,  1000000,  '$750K',     '500K - 1M'],
      [1000000, 2000000,  '$1.5M',     '1M - 2M'],
      [2000000, 3000000,  '$2.5M',     '2M - 3M'],
      [3000000, 5000000,  '$4M',       '3M - 5M'],
      [5000000, 10000000, '$7.5M',     '5M - 10M'],
      [10000000, null,    '$12M+',     '10M+'],
    ];
    $rangosVenta = [
      [0,         50000000,   '$25M',       '0 - 50M'],
      [50000000,  100000000,  '$75M',       '50M - 100M'],
      [100000000, 200000000,  '$150M',      '100M - 200M'],
      [200000000, 500000000,  '$350M',      '200M - 500M'],
      [500000000, 1000000000, '$750M',      '500M - 1.000M'],
      [1000000000, 2000000000, '$1.500M',   '1.000M - 2.000M'],
      [2000000000, null,      '$2.500M+',  '2.000M+'],
    ];

    $buildValorQuery = function ($colName, $rangos, $whereYearLocal) use ($db, $hasCol, $table) {
      if (!$hasCol($colName)) {
        return [[], []];
      }
      // "1500000.00" es un decimal (no 150.000.000): misma lectura que CaptacionesIndicadores.
      // Un canon mayor a $50 M o un precio de venta fuera de rango es error de digitacion: no entra.
      $precio = CaptacionesIndicadores::expresionPrecio("p.`{$colName}`");
      $valido = $colName === 'precio_venta' ? CaptacionesIndicadores::condicionVenta($precio) : CaptacionesIndicadores::condicionCanon($precio);
      $valorExpr = "(CASE WHEN {$valido} THEN {$precio} ELSE NULL END)";

      $caseClauses = [];
      foreach ($rangos as $i => [$min, $max, $marca, $rangoTxt]) {
        $caseClauses[] = "WHEN v >= {$min}" . ($max !== null ? " AND v < {$max}" : "") . " THEN {$i}";
      }
      $caseSql = implode(' ', $caseClauses);

      $labelCase = '';
      foreach ($rangos as $i => [$min, $max, $marca, $rangoTxt]) {
        $labelEsc = str_replace("'", "''", "{$marca} ({$rangoTxt})");
        $labelCase .= "WHEN rango_idx = {$i} THEN '{$labelEsc}' ";
      }

      $sqlTotal = "
        SELECT
          rango_idx,
          CASE {$labelCase} END AS categoria,
          COUNT(*) AS total
        FROM (
          SELECT
            CASE {$caseSql} ELSE -1 END AS rango_idx,
            v
          FROM (
            SELECT {$valorExpr} AS v
            FROM {$table} p
            {$whereYearLocal}
            HAVING v > 0
          ) AS t
        ) AS r
        WHERE rango_idx >= 0
        GROUP BY rango_idx
        ORDER BY rango_idx ASC
      ";

      $sqlMes = "
        SELECT
          MONTH(FROM_UNIXTIME(fecha_publicacion)) AS month,
          rango_idx,
          CASE {$labelCase} END AS categoria,
          COUNT(*) AS total
        FROM (
          SELECT
            fecha_publicacion,
            CASE {$caseSql} ELSE -1 END AS rango_idx,
            v
          FROM (
            SELECT fecha_publicacion, {$valorExpr} AS v
            FROM {$table} p
            {$whereYearLocal}
            HAVING v > 0
          ) AS t
        ) AS r
        WHERE rango_idx >= 0
        GROUP BY MONTH(FROM_UNIXTIME(fecha_publicacion)), rango_idx
        ORDER BY month ASC, rango_idx ASC
      ";

      $resTotal = $db->query($sqlTotal);
      $resMes   = $db->query($sqlMes);
      $rowsTotal = $resTotal ? fetch_all_assoc($resTotal) : [];
      $rowsMes   = $resMes ? fetch_all_assoc($resMes) : [];
      return [$rowsTotal, $rowsMes];
    };

    // Quitar filtros de tipo_negocio del whereYear para reemplazarlos con los nuestros
    $whereArriendo = preg_replace(
      "/AND\s+UPPER\(TRIM\(COALESCE\(p\.`tipo_negocio`,\s*''\)\)\)\s*=\s*UPPER\(TRIM\('[^']+'\)\)/i",
      '',
      $whereYear,
    );
    $whereVenta = $whereArriendo;
    // Para arriendo: Arriendo o Arriendo/Venta (si tiene precio_arriendo)
    $whereArriendo .= " AND UPPER(TRIM(COALESCE(p.`tipo_negocio`, ''))) IN (UPPER(TRIM('Arriendo')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";
    // Para venta: Venta o Arriendo/Venta (si tiene precio_venta)
    $whereVenta .= " AND UPPER(TRIM(COALESCE(p.`tipo_negocio`, ''))) IN (UPPER(TRIM('Venta')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";

    list($porValorArriendo, $porValorArriendoPorMes) = $buildValorQuery('precio_arriendo', $rangosArriendo, $whereArriendo);
    list($porValorVenta, $porValorVentaPorMes)         = $buildValorQuery('precio_venta', $rangosVenta, $whereVenta);

    // Valor captado por mes (con los mismos filtros): canon de lo captado en arriendo (o arriendo/venta)
    // y precio de lo captado en venta (o arriendo/venta). Solo precios validos (ver CaptacionesIndicadores);
    // *_n = cuantos inmuebles tienen precio valido, para el promedio.
    $valorPorMes = [];
    if ($hasCol('precio_arriendo') && $hasCol('precio_venta') && $hasCol('tipo_negocio')) {
      $canonV = CaptacionesIndicadores::expresionPrecio("p.`precio_arriendo`");
      $ventaV = CaptacionesIndicadores::expresionPrecio("p.`precio_venta`");
      $esArr = "UPPER(COALESCE(p.`tipo_negocio`, '')) LIKE '%ARRIENDO%'";
      $esVen = "UPPER(COALESCE(p.`tipo_negocio`, '')) LIKE '%VENTA%'";
      $okCanon = "({$esArr} AND " . CaptacionesIndicadores::condicionCanon($canonV) . ")";
      $okVenta = "({$esVen} AND " . CaptacionesIndicadores::condicionVenta($ventaV) . ")";
      $valorPorMes = array_map(function ($f) {
        return [
          'month' => (int) $f['month'],
          'canon' => round((float) ($f['canon'] ?? 0)),
          'canon_n' => (int) ($f['canon_n'] ?? 0),
          'venta' => round((float) ($f['venta'] ?? 0)),
          'venta_n' => (int) ($f['venta_n'] ?? 0),
        ];
      }, $q("
        SELECT MONTH(FROM_UNIXTIME({$dateField})) AS month,
               SUM(CASE WHEN {$okCanon} THEN {$canonV} ELSE 0 END) AS canon,
               SUM(CASE WHEN {$okCanon} THEN 1 ELSE 0 END) AS canon_n,
               SUM(CASE WHEN {$okVenta} THEN {$ventaV} ELSE 0 END) AS venta,
               SUM(CASE WHEN {$okVenta} THEN 1 ELSE 0 END) AS venta_n
        FROM {$table} p
        {$whereYear}
        GROUP BY month
        ORDER BY month ASC
      "));
    }

    $totalYear = array_sum(array_column($serieMensual, 'total'));

    json([
      "success"             => true,
      "year"                => $year,
      "month"               => ($monthFrom ?? null),
      "total_year"          => $totalYear,
      "serie_mensual"       => $serieMensual,
      "serie_anual"         => $serieAnual,
      "por_funcionario"     => $porFunc,
      "por_tipo"            => $porTipo,
      "por_tipo_por_mes"    => $porTipoPorMes,
      "por_categoria"       => $porCategoria,
      "por_categoria_por_mes" => $porCategoriaPorMes,
      "por_extra"           => $porExtra,
      "por_barrio"          => $porBarrio,
      "por_barrio_por_mes"  => $porBarrioPorMes,
      "por_procedencia"     => $porProcedencia,
      "por_procedencia_por_mes" => $porProcedenciaPorMes,
      "por_estrato"         => $porEstrato,
      "por_estrato_por_mes" => $porEstratoPorMes,
      "por_destinacion"     => $porDestinacion,
      "por_destinacion_por_mes" => $porDestinacionPorMes,
      "por_valor_arriendo"           => $porValorArriendo,
      "por_valor_arriendo_por_mes"   => $porValorArriendoPorMes,
      "por_valor_venta"               => $porValorVenta,
      "por_valor_venta_por_mes"       => $porValorVentaPorMes,
      "valor_por_mes"       => $valorPorMes,
      "extra_label"         => 'Tipo de negocio',
    ]);
  }
}
