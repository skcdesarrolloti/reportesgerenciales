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

class ReporteOferta
{
  protected static function cfg()
  {
    return [
      'table_full'    => DB_PREFIX . 'jet_cct_inmuebles',
      'date_col'      => 'fecha_publicacion',
      'id_field'      => 'id_funcionario',
      'func_field'    => 'funcionario',
      'tipo_inmueble' => 'tipo_inmueble',
      'tipo_negocio'  => 'tipo_negocio',
      'destinacion'   => 'destinacion',
      'barrio'        => 'barrio',
      'procedencia'   => 'procedencia',
      'estrato'       => 'estrato',
      'estado'        => 'estado',
    ];
  }

  public static function estadisticas()
  {
    $db   = db();
    $year = param('year', date('Y'));
    $idEmp = param('id_empleado', null);
    $fltTipoInm = param('tipo_inmueble', null);
    $fltTipoNeg = param('tipo_negocio', null);
    if ($fltTipoNeg === null || $fltTipoNeg === '') {
      $fltTipoNeg = param('categoria', null);
    }
    $fltEstrato = param('estrato', null);
    $fltProcedencia = param('procedencia', null);
    $fltDestinacion = param('destinacion', null);
    $fltBarrio = param('barrio', null);
    $cfg  = self::cfg();

    $monthFrom = param('month_from', null);
    $monthTo   = param('month_to', null);
    $monthSingle = param('month', null);
    $cutoffYear = param('cutoff_year', null);
    $cutoffMonth = param('cutoff_month', null);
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

    $table   = $cfg['table_full'];
    $dateCol = $cfg['date_col'];
    $idField = $cfg['id_field'];
    $funcFld = $cfg['func_field'];
    $estadoCol = $cfg['estado'];
    $estadoFilter = "AND {$estadoCol} = 'Publico'";

    $cols = [
      'tipo_inmueble',
      'tipo_negocio',
      'destinacion',
      'barrio',
      'procedencia',
      'estrato',
      'estado',
    ];

    // Si year es "all", traer todos los años, si no convertir a int
    $yearFilter = '';
    $isAllYears = ($year === 'all');
    if (!$isAllYears) {
      $year = (int) $year;
      $yearFilter = "YEAR(FROM_UNIXTIME({$dateCol})) = {$year}";
    }

    $monthRangeClause = '';
    if (!$isAllYears && $monthFrom !== null && $monthTo !== null) {
      $tsFrom = mktime(0, 0, 0, $monthFrom, 1, $year);
      $lastDay = (int) date('t', mktime(0, 0, 0, $monthTo, 1, $year));
      $endDay = $lastDay;
      if ($year === $currentYear && $monthTo === $currentMonth && $currentDay < $lastDay) {
        $endDay = $currentDay;
      }
      $tsTo = mktime(23, 59, 59, $monthTo, $endDay, $year);
      $monthRangeClause = "AND {$dateCol} >= {$tsFrom} AND {$dateCol} <= {$tsTo}";
    }

    // Filtros BASE (solo año y estado, para serie anual/histórica)
    $baseFilters = [];
    $baseFilters[] = "{$dateCol} IS NOT NULL";
    $historicalCutoff = time();
    if ($cutoffYear !== null && $cutoffYear !== '' && $cutoffMonth !== null && $cutoffMonth !== '') {
      $cutoffYear = (int) $cutoffYear;
      $cutoffMonth = max(1, min(12, (int) $cutoffMonth));
      $cutoffDay = (int) date('t', mktime(0, 0, 0, $cutoffMonth, 1, $cutoffYear));
      $requestedCutoff = mktime(23, 59, 59, $cutoffMonth, $cutoffDay, $cutoffYear);
      $historicalCutoff = min($historicalCutoff, $requestedCutoff);
    }
    $baseFilters[] = "{$dateCol} <= {$historicalCutoff}";
    $baseFilters[] = "{$estadoCol} = 'Publico'";

    // Filtros USUARIO (todos los filtros aplicados por el usuario)
    $userFilters = [];
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $userFilters[] = "`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($fltTipoInm) {
      $userFilters[] = "{$cfg['tipo_inmueble']} = '" . $db->real_escape_string($fltTipoInm) . "'";
    }
    if ($fltTipoNeg) {
      $userFilters[] = "{$cfg['tipo_negocio']} = '" . $db->real_escape_string($fltTipoNeg) . "'";
    }
    if ($fltEstrato !== null && $fltEstrato !== '') {
      $userFilters[] = "{$cfg['estrato']} = '" . $db->real_escape_string($fltEstrato) . "'";
    }
    if ($fltProcedencia !== null && $fltProcedencia !== '') {
      $userFilters[] = "{$cfg['procedencia']} = '" . $db->real_escape_string($fltProcedencia) . "'";
    }
    if ($fltDestinacion !== null && $fltDestinacion !== '') {
      $userFilters[] = "{$cfg['destinacion']} = '" . $db->real_escape_string($fltDestinacion) . "'";
    }
    if ($fltBarrio !== null && $fltBarrio !== '') {
      $userFilters[] = "{$cfg['barrio']} = '" . $db->real_escape_string($fltBarrio) . "'";
    }
    // solo_activos=1: solo inmuebles a cargo de funcionarios activos, la misma base de la foto diaria
    // del inventario (CapturaHistorial solo fotografia a los activos). Asi la composicion cuadra con la tarjeta.
    if (param('solo_activos', '') === '1') {
      $userFilters[] = "`{$idField}` COLLATE utf8mb4_unicode_520_ci IN (SELECT fa.id_empleado COLLATE utf8mb4_unicode_520_ci FROM wp_jet_cct_funcionarios fa WHERE fa.activo = 'Si')";
    }

    // WHERE para año actual CON filtros de usuario
    $filters = array_merge($baseFilters, $userFilters);
    if ($yearFilter) {
      $filters[] = $yearFilter;
      $currentYear = (int) date('Y');
      if ($year === $currentYear) {
        $currentMonth = (int) date('m');
        $currentDay = (int) date('d');
        $filters[] = "(MONTH(FROM_UNIXTIME({$dateCol})) < {$currentMonth} OR (MONTH(FROM_UNIXTIME({$dateCol})) = {$currentMonth} AND DAY(FROM_UNIXTIME({$dateCol})) <= {$currentDay}))";
      }
    }
    $whereYear = "WHERE " . implode(' AND ', $filters);

    // WHERE para serie anual (con MISMOS filtros que whereYear para coherencia)
    $filtersHistorico = array_merge($baseFilters, $userFilters);
    if (!$isAllYears) {
      $filtersHistorico[] = "YEAR(FROM_UNIXTIME({$dateCol})) <= {$year}";
      $currentYear = (int) date('Y');
      if ($year === $currentYear) {
        $currentMonth = (int) date('m');
        $currentDay = (int) date('d');
        $filtersHistorico[] = "(YEAR(FROM_UNIXTIME({$dateCol})) < {$year} OR (MONTH(FROM_UNIXTIME({$dateCol})) < {$currentMonth} OR (MONTH(FROM_UNIXTIME({$dateCol})) = {$currentMonth} AND DAY(FROM_UNIXTIME({$dateCol})) <= {$currentDay})))";
      }
    }
    $whereNotNull = "WHERE " . implode(' AND ', $filtersHistorico);

    if ($monthRangeClause !== '') {
      $whereYear    .= " " . $monthRangeClause;
    }

    $funcExpr = "COALESCE({$funcFld}, 'Sin nombre')";
    $funcKey  = "UPPER(TRIM({$funcExpr}))";

    // Para datos históricos (todos los años), agrupar por año y mes
    if ($isAllYears) {
      // Cuando es histórico, usar whereNotNull que INCLUYE los filtros de usuario
      $sqlMensual = "
        SELECT 
          YEAR(FROM_UNIXTIME({$dateCol})) AS year,
          MONTH(FROM_UNIXTIME({$dateCol})) AS month, 
          COUNT(*) AS total
        FROM {$table}
        {$whereNotNull}
        GROUP BY YEAR(FROM_UNIXTIME({$dateCol})), MONTH(FROM_UNIXTIME({$dateCol}))
        ORDER BY year ASC, month ASC
      ";
    } else {
      $sqlMensual = "
        SELECT 
          MONTH(FROM_UNIXTIME({$dateCol})) AS month, 
          COUNT(*) AS total,
          SUM(COUNT(*)) OVER (ORDER BY MONTH(FROM_UNIXTIME({$dateCol}))) AS acumulado
        FROM {$table}
        {$whereYear}
        GROUP BY month
        ORDER BY month ASC
      ";
    }

    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table}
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
      FROM {$table}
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
      {$whereYear}
      GROUP BY {$funcKey}
      ORDER BY total DESC
    ";

    $queries = [];
    foreach ($cols as $c) {
      $expr = "COALESCE({$cfg[$c]}, 'Sin dato')";
      $key  = "UPPER(TRIM({$expr}))";
      $queries[$c] = "
        SELECT MIN({$expr}) AS categoria, COUNT(*) AS total
        FROM {$table}
        {$whereYear}
        GROUP BY {$key}
        ORDER BY total DESC
      ";

      // Queries históricas (todos los años con acumulado)
      $queries[$c . "_historico"] = "
        SELECT
          MIN({$expr}) AS categoria,
          COUNT(*) AS total,
          COUNT(*) AS acumulado,
          MAX({$dateCol}) AS ultimo_historico
        FROM {$table}
        {$whereNotNull}
        GROUP BY {$key}
        ORDER BY total DESC
      ";

      // Desglose por mes (compatible con Captaciones)
      $queries[$c . "_por_mes"] = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateCol})) AS month,
          MIN({$expr}) AS categoria,
          COUNT(*) AS total,
          SUM(COUNT(*)) OVER (PARTITION BY {$key} ORDER BY MONTH(FROM_UNIXTIME({$dateCol}))) AS acumulado
        FROM {$table}
        {$whereYear}
        GROUP BY month, {$key}
        ORDER BY month ASC, total DESC
      ";

      $queries[$c . "_historico_por_mes"] = "
        SELECT
          YEAR(FROM_UNIXTIME({$dateCol})) AS year,
          MONTH(FROM_UNIXTIME({$dateCol})) AS month,
          MIN({$expr}) AS categoria,
          COUNT(*) AS total
        FROM {$table}
        {$whereNotNull}
        GROUP BY year, month, {$key}
        ORDER BY year ASC, month ASC, total DESC
      ";
    }

    // Por valor (marca de clase) - estilo Captaciones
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

    $buildValorQuery = function ($colName, $rangos, $whereYearLocal, $includeYear = false) use ($db, $table) {
      // "1500000.00" es un decimal (no 150.000.000). Canon mayor a $50 M o venta fuera de rango: no entra.
      $precio = CaptacionesIndicadores::expresionPrecio($colName);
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
            FROM {$table}
            {$whereYearLocal}
            HAVING v > 0
          ) AS t
        ) AS r
        WHERE rango_idx >= 0
        GROUP BY rango_idx
        ORDER BY rango_idx ASC
      ";

      $yearSelect = $includeYear ? "YEAR(FROM_UNIXTIME(fecha_publicacion)) AS year," : "";
      $yearGroup = $includeYear ? "YEAR(FROM_UNIXTIME(fecha_publicacion))," : "";
      $yearOrder = $includeYear ? "year ASC," : "";
      $sqlMes = "
        SELECT
          {$yearSelect}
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
            FROM {$table}
            {$whereYearLocal}
            HAVING v > 0
          ) AS t
        ) AS r
        WHERE rango_idx >= 0
        GROUP BY {$yearGroup} MONTH(FROM_UNIXTIME(fecha_publicacion)), rango_idx
        ORDER BY {$yearOrder} month ASC, rango_idx ASC
      ";

      $resTotal = $db->query($sqlTotal);
      $resMes   = $db->query($sqlMes);
      $rowsTotal = $resTotal ? fetch_all_assoc($resTotal) : [];
      $rowsMes   = $resMes ? fetch_all_assoc($resMes) : [];
      return [$rowsTotal, $rowsMes];
    };

    // Quitar el filtro existente de tipo_negocio del whereYear para reemplazarlo
    $whereArriendo = preg_replace(
      "/AND\s+`?tipo_negocio`?\s*=\s*'[^']+'/i",
      '',
      $whereYear,
    );
    $whereVenta = $whereArriendo;
    $whereArriendo .= " AND UPPER(TRIM(COALESCE(tipo_negocio, ''))) IN (UPPER(TRIM('Arriendo')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";
    $whereVenta .= " AND UPPER(TRIM(COALESCE(tipo_negocio, ''))) IN (UPPER(TRIM('Venta')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";

    $valorArriendo = $buildValorQuery('precio_arriendo', $rangosArriendo, $whereArriendo);
    $valorVenta    = $buildValorQuery('precio_venta', $rangosVenta, $whereVenta);
    $whereHistoricoValor = preg_replace(
      "/AND\s+`?tipo_negocio`?\s*=\s*'[^']+'/i",
      '',
      $whereNotNull,
    );
    $whereHistoricoArriendo = $whereHistoricoValor . " AND UPPER(TRIM(COALESCE(tipo_negocio, ''))) IN (UPPER(TRIM('Arriendo')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";
    $whereHistoricoVenta = $whereHistoricoValor . " AND UPPER(TRIM(COALESCE(tipo_negocio, ''))) IN (UPPER(TRIM('Venta')), UPPER(TRIM('Arriendo/Venta')), UPPER(TRIM('Arriendo-Venta')), UPPER(TRIM('Arriendo y Venta')))";
    $valorArriendoHistorico = $buildValorQuery('precio_arriendo', $rangosArriendo, $whereHistoricoArriendo, true);
    $valorVentaHistorico = $buildValorQuery('precio_venta', $rangosVenta, $whereHistoricoVenta, true);
    $porValorArriendo          = $valorArriendo[0];
    $porValorArriendoPorMes    = $valorArriendo[1];
    $porValorVenta             = $valorVenta[0];
    $porValorVentaPorMes       = $valorVenta[1];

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
      "total_year"     => array_sum(array_column($serieMensual, 'total')),
      "serie_mensual"  => $serieMensual,
      "serie_anual"    => $serieAnual,
      "serie_acumulado" => $serieAcumulado,
      "por_funcionario" => $porFunc,
    ];

    $resp["por_tipo_inmueble"] = $q($queries['tipo_inmueble']);
    $resp["por_tipo_negocio"]  = $q($queries['tipo_negocio']);
    $resp["por_destinacion"]   = $q($queries['destinacion']);
    $resp["por_barrio"]        = $q($queries['barrio']);
    $resp["por_procedencia"]   = $q($queries['procedencia']);
    $resp["por_estrato"]       = $q($queries['estrato']);

    // Aliases estilo Captaciones (para uso en informe gerencial)
    $resp["por_tipo"]               = $resp["por_tipo_inmueble"];
    $resp["por_tipo_por_mes"]       = $q($queries['tipo_inmueble_por_mes']);
    $resp["por_categoria"]          = $resp["por_tipo_negocio"];
    $resp["por_categoria_por_mes"]  = $q($queries['tipo_negocio_por_mes']);
    $resp["por_estrato_por_mes"]    = $q($queries['estrato_por_mes']);
    $resp["por_barrio_por_mes"]     = $q($queries['barrio_por_mes']);
    $resp["por_destinacion_por_mes"] = $q($queries['destinacion_por_mes']);

    // Por valor (arriendo / venta)
    $resp["por_valor_arriendo"]         = $porValorArriendo;
    $resp["por_valor_arriendo_por_mes"] = $porValorArriendoPorMes;
    $resp["por_valor_venta"]            = $porValorVenta;
    $resp["por_valor_venta_por_mes"]    = $porValorVentaPorMes;
    $resp["por_valor_arriendo_historico"] = array_map(function ($row) {
      $row['acumulado'] = $row['total'];
      return $row;
    }, $valorArriendoHistorico[0]);
    $resp["por_valor_venta_historico"] = array_map(function ($row) {
      $row['acumulado'] = $row['total'];
      return $row;
    }, $valorVentaHistorico[0]);
    $resp["por_valor_arriendo_historico_por_mes"] = $valorArriendoHistorico[1];
    $resp["por_valor_venta_historico_por_mes"] = $valorVentaHistorico[1];
    $resp["extra_label"]                = 'Tipo de negocio';

    // Datos históricos con acumulado
    $resp["por_tipo_inmueble_historico"] = $q($queries['tipo_inmueble_historico']);
    $resp["por_tipo_negocio_historico"]  = $q($queries['tipo_negocio_historico']);
    $resp["por_destinacion_historico"]   = $q($queries['destinacion_historico']);
    $resp["por_barrio_historico"]        = $q($queries['barrio_historico']);
    $resp["por_procedencia_historico"]   = $q($queries['procedencia_historico']);
    $resp["por_estrato_historico"]       = $q($queries['estrato_historico']);
    $resp["por_tipo_historico_por_mes"] = $q($queries['tipo_inmueble_historico_por_mes']);
    $resp["por_categoria_historico_por_mes"] = $q($queries['tipo_negocio_historico_por_mes']);
    $resp["por_estrato_historico_por_mes"] = $q($queries['estrato_historico_por_mes']);
    $resp["por_barrio_historico_por_mes"] = $q($queries['barrio_historico_por_mes']);
    $resp["por_destinacion_historico_por_mes"] = $q($queries['destinacion_historico_por_mes']);
    $resp["por_estado"]        = $q($queries['estado']);

    // Antiguedad del inventario publico de HOY (dias desde la fecha de publicacion), por
    // funcionario y negocio ("Arriendo/Venta" cuenta en arriendo). Si un inmueble se volvio a
    // publicar conserva su fecha original: los dias pueden quedar altos.
    $dias = "DATEDIFF(CURDATE(), DATE(FROM_UNIXTIME(p.`fecha_publicacion`)))";
    $resp["antiguedad_actual"] = array_map(function ($row) {
      foreach (['n', 'dias_sum', 'd90', 'd180', 'd365', 'mas365'] as $k) $row[$k] = (int) ($row[$k] ?? 0);
      return $row;
    }, $q("
      SELECT TRIM(COALESCE(p.`id_funcionario`, '')) AS id_funcionario,
             MIN(COALESCE(f.nombre, p.`funcionario`, 'Sin nombre')) AS funcionario,
             CASE WHEN p.`tipo_negocio` LIKE '%rriendo%' THEN 'arriendo' ELSE 'venta' END AS negocio,
             COUNT(*) AS n, SUM({$dias}) AS dias_sum,
             SUM({$dias} <= 90) AS d90, SUM({$dias} BETWEEN 91 AND 180) AS d180,
             SUM({$dias} BETWEEN 181 AND 365) AS d365, SUM({$dias} > 365) AS mas365
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`id_funcionario` COLLATE utf8mb4_unicode_520_ci
      WHERE p.`estado` = 'Publico' AND p.`fecha_publicacion` IS NOT NULL AND p.`fecha_publicacion` > 0
      GROUP BY TRIM(COALESCE(p.`id_funcionario`, '')), negocio
    "));

    // Inventario publico de HOY por funcionario, con su valor en $ y si el funcionario esta activo
    // (la foto diaria solo cuenta a los activos). Arriendo = tipo de negocio con arriendo (incluye
    // «arriendo o venta», como la foto); venta = solo venta. Solo suman precios validos (ver
    // CaptacionesIndicadores): *_n = inmuebles con precio valido, para el promedio. No usa los filtros.
    $canonO = CaptacionesIndicadores::expresionPrecio("p.`precio_arriendo`");
    $ventaO = CaptacionesIndicadores::expresionPrecio("p.`precio_venta`");
    $esArrO = "p.`tipo_negocio` LIKE '%rriendo%'";
    $okCanonO = "({$esArrO} AND " . CaptacionesIndicadores::condicionCanon($canonO) . ")";
    $okVentaO = "(NOT ({$esArrO}) AND " . CaptacionesIndicadores::condicionVenta($ventaO) . ")";
    $resp["inventario_actual"] = array_map(function ($row) {
      foreach (['activo', 'n', 'arriendo', 'venta', 'canon_n', 'venta_n', 'sin_fecha'] as $k) $row[$k] = (int) ($row[$k] ?? 0);
      foreach (['canon_sum', 'venta_sum'] as $k) $row[$k] = round((float) ($row[$k] ?? 0));
      return $row;
    }, $q("
      SELECT TRIM(COALESCE(p.`id_funcionario`, '')) AS id_funcionario,
             MIN(COALESCE(f.nombre, p.`funcionario`, 'Sin nombre')) AS funcionario,
             MAX(CASE WHEN f.activo = 'Si' THEN 1 ELSE 0 END) AS activo,
             COUNT(*) AS n,
             SUM(CASE WHEN {$esArrO} THEN 1 ELSE 0 END) AS arriendo,
             SUM(CASE WHEN {$esArrO} THEN 0 ELSE 1 END) AS venta,
             SUM(CASE WHEN {$okCanonO} THEN {$canonO} ELSE 0 END) AS canon_sum,
             SUM(CASE WHEN {$okCanonO} THEN 1 ELSE 0 END) AS canon_n,
             SUM(CASE WHEN {$okVentaO} THEN {$ventaO} ELSE 0 END) AS venta_sum,
             SUM(CASE WHEN {$okVentaO} THEN 1 ELSE 0 END) AS venta_n,
             SUM(CASE WHEN p.`fecha_publicacion` IS NULL OR p.`fecha_publicacion` <= 0 THEN 1 ELSE 0 END) AS sin_fecha
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`id_funcionario` COLLATE utf8mb4_unicode_520_ci
      WHERE p.`estado` = 'Publico'
      GROUP BY TRIM(COALESCE(p.`id_funcionario`, ''))
    "));

    json($resp);
  }
}
