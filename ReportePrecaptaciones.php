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

class ReportePrecaptaciones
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
    $db = db();

    $year = (int) param('year', date('Y'));

    $monthFrom = param('month_from', null);
    $monthTo   = param('month_to', null);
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
    $monthRangeCutoffClause = '';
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
      $monthRangeClause = "AND fecha >= {$tsFrom} AND fecha <= {$tsTo}";
    }

    // Filtros
    $filtroFunc   = param('id_empleado', null);
    $filtroTipo   = param('tipo_inmueble', null);
    $filtroCat    = param('categoria', null);
    $filtroOrigen = param('origen', null);
    $filtroBarrio = param('barrio', null);
    $filtroSucursal = param('sucursal', null);
    $filtroProcedencia = param('procedencia', null);
    $filtroEstrato = param('estrato', null);
    $filtroDestinacion = param('destinacion', null);

    $table     = 'wp_jet_cct_precaptaciones';
    $dateField = 'fecha';
    $id_field  = 'id_empleado';

    // Helper para verificar si una columna existe
    $hasCol = function ($colName) use ($db, $table) {
      $sql = "SHOW COLUMNS FROM {$table} LIKE '{$colName}'";
      $res = $db->query($sql);
      return $res && $res->num_rows > 0;
    };

    // Expresiones SQL
    $tipoKey   = "UPPER(TRIM(COALESCE(p.`tipo_inmueble`, '')))";
    $tipoExpr  = "COALESCE(p.`tipo_inmueble`, 'Sin dato')";

    $catKey    = "UPPER(TRIM(COALESCE(p.`categoria`, '')))";
    $catExpr   = "COALESCE(p.`categoria`, 'Sin dato')";

    $origenKey  = "UPPER(TRIM(COALESCE(p.`origen`, '')))";
    $origenExpr = "COALESCE(p.`origen`, 'Sin dato')";

    $sucursalKey  = "UPPER(TRIM(COALESCE(p.`sucursal`, '')))";
    $sucursalExpr = "COALESCE(p.`sucursal`, 'Sin dato')";

    $funcKey  = "UPPER(TRIM(COALESCE(p.`{$id_field}`, '')))";
    $funcExpr = "COALESCE(f.nombre COLLATE utf8mb4_unicode_520_ci, p.`{$id_field}` COLLATE utf8mb4_unicode_520_ci, 'Sin asignar')";

    // Construir filtros
    $filtros = [];

    $addIdFilter = function ($paramName, $colName) use (&$filtros, $db, $hasCol) {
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

    $addIdFilter('id_empleado', $id_field);

    if ($filtroTipo !== null && $filtroTipo !== '') {
      $tipoEsc   = $db->real_escape_string($filtroTipo);
      $filtros[] = "{$tipoKey} = UPPER(TRIM('{$tipoEsc}'))";
    }

    if ($filtroCat !== null && $filtroCat !== '') {
      $catEsc    = $db->real_escape_string($filtroCat);
      $filtros[] = "{$catKey} = UPPER(TRIM('{$catEsc}'))";
    }

    if ($filtroOrigen !== null && $filtroOrigen !== '') {
      $origenEsc = $db->real_escape_string($filtroOrigen);
      $filtros[] = "{$origenKey} = UPPER(TRIM('{$origenEsc}'))";
    }

    $addTextFilter('barrio', 'barrio');
    $addTextFilter('sucursal', 'sucursal');
    $addTextFilter('procedencia', 'procedencia');
    $addTextFilter('estrato', 'estrato');
    $addTextFilter('destinacion', 'destinacion');

    $whereYear = "WHERE {$dateField} IS NOT NULL AND YEAR(FROM_UNIXTIME({$dateField})) = {$year}";

    // Si estamos en el año actual y no hay filtro de mes, limitar hasta hoy
    if ($year === $currentYear && $monthFrom === null) {
      $whereDateCutoff = "AND (MONTH(FROM_UNIXTIME({$dateField})) < {$currentMonth} OR (MONTH(FROM_UNIXTIME({$dateField})) = {$currentMonth} AND DAY(FROM_UNIXTIME({$dateField})) <= {$currentDay}))";
      $whereYear .= " " . $whereDateCutoff;
    }
    $whereYear .= " " . $monthRangeClause;

    $whereNotNull = "WHERE {$dateField} IS NOT NULL AND YEAR(FROM_UNIXTIME({$dateField})) <= {$year}";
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
      GROUP BY MONTH(FROM_UNIXTIME({$dateField}))
      ORDER BY month ASC
    ";

    // Serie anual (historico)
    $sqlAnual = "
      SELECT YEAR(FROM_UNIXTIME({$dateField})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereNotNull}
      GROUP BY YEAR(FROM_UNIXTIME({$dateField}))
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    // Por funcionario
    $sqlFunc = "
      SELECT
        {$funcKey} AS func_key,
        MIN({$funcExpr}) AS funcionario,
        COUNT(*) AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$id_field}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY {$funcKey}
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
      GROUP BY MONTH(FROM_UNIXTIME({$dateField})), {$tipoKey}
      ORDER BY month ASC, total DESC
    ";

    // Por categoria (tipo_negocio)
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
      GROUP BY MONTH(FROM_UNIXTIME({$dateField})), {$catKey}
      ORDER BY month ASC, total DESC
    ";

    // Por origen
    $sqlOrigen = "
      SELECT MIN({$origenExpr}) AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$origenKey}
      ORDER BY total DESC
    ";

    // Por sucursal
    $sqlSucursal = "
      SELECT MIN({$sucursalExpr}) AS sucursal, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY {$sucursalKey}
      ORDER BY total DESC
    ";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        $errMsg = $db->error;
        throw new \Exception("MySQL error: " . $errMsg . " | SQL: " . $sql);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q($sqlMensual);
    $serieAnual   = $q($sqlAnual);
    $porFunc      = $q($sqlFunc);
    $porTipo      = $q($sqlTipoInm);
    $porCategoria = $q($sqlCategoria);
    $porOrigen    = $q($sqlOrigen);
    $porSucursal  = $q($sqlSucursal);

    // Agrupaciones adicionales si existen las columnas
    $groupByCol = function ($colName) use ($q, $table, $whereYearBaseOptions, $hasCol) {
      if (!$hasCol($colName)) {
        return [];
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
      return $q($sql);
    };

    $normalizeYesNoExpr = function ($expr) {
      $normalized = "UPPER(TRIM(COALESCE({$expr}, '')))";
      return "
        CASE
          WHEN {$normalized} IN ('SI', 'SÍ', 'YES', 'Y', '1', 'TRUE') THEN 'Si'
          WHEN {$normalized} IN ('NO', 'N', '0', 'FALSE') THEN 'No'
          WHEN {$normalized} = '' THEN 'Sin dato'
          ELSE COALESCE({$expr}, 'Sin dato')
        END
      ";
    };

    $groupByYesNoCol = function ($colName) use ($q, $table, $whereYearBaseOptions, $hasCol, $normalizeYesNoExpr) {
      if (!$colName || !$hasCol($colName)) {
        return [];
      }
      $categoriaExpr = $normalizeYesNoExpr("p.`{$colName}`");
      $sql = "
        SELECT {$categoriaExpr} AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
          AND TRIM(COALESCE(p.`{$colName}`, '')) != ''
        GROUP BY {$categoriaExpr}
        ORDER BY
          CASE {$categoriaExpr} WHEN 'Si' THEN 1 WHEN 'No' THEN 2 ELSE 3 END,
          total DESC
      ";
      return $q($sql);
    };

    $groupByYesNoColPorMes = function ($colName) use ($q, $table, $whereYearBaseOptions, $dateField, $hasCol, $normalizeYesNoExpr) {
      if (!$colName || !$hasCol($colName)) {
        return [];
      }
      $categoriaExpr = $normalizeYesNoExpr("p.`{$colName}`");
      $sql = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateField})) AS month,
          {$categoriaExpr} AS categoria,
          COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
          AND TRIM(COALESCE(p.`{$colName}`, '')) != ''
        GROUP BY MONTH(FROM_UNIXTIME({$dateField})), {$categoriaExpr}
        ORDER BY month ASC,
          CASE {$categoriaExpr} WHEN 'Si' THEN 1 WHEN 'No' THEN 2 ELSE 3 END,
          total DESC
      ";
      return $q($sql);
    };

    $ticketCol = null;
    if ($hasCol('tine_ticket')) {
      $ticketCol = 'tine_ticket';
    } elseif ($hasCol('tiene_ticket')) {
      $ticketCol = 'tiene_ticket';
    }

    // Una precaptacion cuenta como inmueble publicado solo cuando su ticket
    // aparece realmente asociado a un inmueble. id_ticket_asignado es la fuente
    // prioritaria; el id_ticket historico solo se usa si no esta repetido, pues
    // existen valores antiguos reutilizados por muchas precaptaciones.
    $effectivenessJoins = "
      LEFT JOIN (
        SELECT BINARY TRIM(id_ticket) AS ticket_id, COUNT(*) AS occurrences
        FROM {$table}
        WHERE TRIM(COALESCE(id_ticket, '')) <> ''
          AND TRIM(id_ticket) <> '0'
        GROUP BY BINARY TRIM(id_ticket)
      ) precap_ticket_count
        ON precap_ticket_count.ticket_id = BINARY TRIM(p.id_ticket)
      LEFT JOIN (
        SELECT BINARY TRIM(id_ticket) AS ticket_id
        FROM wp_jet_cct_inmuebles
        WHERE TRIM(COALESCE(id_ticket, '')) <> ''
        GROUP BY BINARY TRIM(id_ticket)
      ) published_ticket
        ON published_ticket.ticket_id = BINARY (
          CASE
            WHEN TRIM(COALESCE(p.id_ticket_asignado, '')) <> ''
              AND TRIM(p.id_ticket_asignado) <> '0'
              THEN TRIM(p.id_ticket_asignado)
            WHEN TRIM(COALESCE(p.id_ticket, '')) <> ''
              AND TRIM(p.id_ticket) <> '0'
              AND precap_ticket_count.occurrences = 1
              THEN TRIM(p.id_ticket)
            ELSE ''
          END
        )
    ";

    $publishedStatusExpr = "CASE WHEN published_ticket.ticket_id IS NOT NULL THEN 1 ELSE 0 END";

    $buildEffectivenessRows = function () use ($q, $table, $whereYearBaseOptions, $hasCol, $effectivenessJoins, $publishedStatusExpr) {
      if (!$hasCol('id_ticket') || !$hasCol('id_ticket_asignado')) {
        return [];
      }
      $sql = "
        SELECT
          'Inmueble publicado' AS categoria,
          SUM({$publishedStatusExpr}) AS si,
          COUNT(*) - SUM({$publishedStatusExpr}) AS no,
          COUNT(*) AS base,
          ROUND(100 * SUM({$publishedStatusExpr}) / NULLIF(COUNT(*), 0), 1) AS total
        FROM {$table} p
        {$effectivenessJoins}
        {$whereYearBaseOptions}
      ";
      $rows = $q($sql);
      if (empty($rows)) {
        return [];
      }
      $row = $rows[0];
      $row['total'] = $row['total'] === null ? 0 : (float) $row['total'];
      $row['si'] = (int) ($row['si'] ?? 0);
      $row['no'] = (int) ($row['no'] ?? 0);
      $row['base'] = (int) ($row['base'] ?? 0);
      return [$row];
    };

    $buildEffectivenessRowsPorMes = function () use ($q, $table, $whereYearBaseOptions, $dateField, $hasCol, $effectivenessJoins, $publishedStatusExpr) {
      if (!$hasCol('id_ticket') || !$hasCol('id_ticket_asignado')) {
        return [];
      }
      $sql = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateField})) AS month,
          'Inmueble publicado' AS categoria,
          SUM({$publishedStatusExpr}) AS si,
          COUNT(*) - SUM({$publishedStatusExpr}) AS no,
          COUNT(*) AS base,
          ROUND(100 * SUM({$publishedStatusExpr}) / NULLIF(COUNT(*), 0), 1) AS total
        FROM {$table} p
        {$effectivenessJoins}
        {$whereYearBaseOptions}
        GROUP BY MONTH(FROM_UNIXTIME({$dateField}))
        ORDER BY month ASC
      ";
      $rows = [];
      foreach ($q($sql) as $row) {
        $row['month'] = (int) ($row['month'] ?? 0);
        $row['total'] = $row['total'] === null ? 0 : (float) $row['total'];
        $row['si'] = (int) ($row['si'] ?? 0);
        $row['no'] = (int) ($row['no'] ?? 0);
        $row['base'] = (int) ($row['base'] ?? 0);
        $rows[] = $row;
      }
      return $rows;
    };

    $porBarrio      = $groupByCol('barrio');
    $porProcedencia = $groupByCol('procedencia');
    $porEstrato     = $groupByCol('estrato');
    $porDestinacion = $groupByCol('destinacion');
    $porContactado  = $groupByYesNoCol('contactado');
    $porTieneTicket = $groupByYesNoCol($ticketCol);
    $porMereceTicket = $groupByYesNoCol('merece_ticket');
    $efectividadPrecaptacion = $buildEffectivenessRows();
    $efectividadPrecaptacionPorMes = $buildEffectivenessRowsPorMes();
    $porRazonesNo   = [];
    if ($hasCol('razones')) {
      $razonesExpr = "COALESCE(p.`razones`, 'Sin dato')";
      $razonesKey = "UPPER(TRIM({$razonesExpr}))";
      $sqlRazonesNo = "
        SELECT MIN({$razonesExpr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
          AND TRIM({$razonesExpr}) != ''
          AND {$razonesKey} != 'CREADO'
          AND {$razonesKey} != 'EN PROCESO'
          AND {$razonesKey} != 'SIN DATO'
        GROUP BY {$razonesKey}
        ORDER BY total DESC
      ";
      $porRazonesNo = $q($sqlRazonesNo);
    }

    // Por barrio por mes
    $porBarrioPorMes = [];
    if ($hasCol('barrio')) {
      $barrioExpr = "COALESCE(p.`barrio`, 'Sin dato')";
      $barrioKey  = "UPPER(TRIM({$barrioExpr}))";
      $sqlBarrioPorMes = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateField})) AS month,
          MIN({$barrioExpr}) AS categoria,
          COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
        GROUP BY MONTH(FROM_UNIXTIME({$dateField})), {$barrioKey}
        ORDER BY month ASC, total DESC
      ";
      $porBarrioPorMes = $q($sqlBarrioPorMes);
    }

    $porRazonesNoPorMes = [];
    if ($hasCol('razones')) {
      $razonesExpr = "COALESCE(p.`razones`, 'Sin dato')";
      $razonesKey = "UPPER(TRIM({$razonesExpr}))";
      $sqlRazonesNoPorMes = "
        SELECT
          MONTH(FROM_UNIXTIME({$dateField})) AS month,
          MIN({$razonesExpr}) AS categoria,
          COUNT(*) AS total
        FROM {$table} p
        {$whereYearBaseOptions}
          AND TRIM({$razonesExpr}) != ''
          AND {$razonesKey} != 'CREADO'
          AND {$razonesKey} != 'EN PROCESO'
          AND {$razonesKey} != 'SIN DATO'
        GROUP BY MONTH(FROM_UNIXTIME({$dateField})), {$razonesKey}
        ORDER BY month ASC, total DESC
      ";
      $porRazonesNoPorMes = $q($sqlRazonesNoPorMes);
    }

    $porContactadoPorMes = $groupByYesNoColPorMes('contactado');
    $porTieneTicketPorMes = $groupByYesNoColPorMes($ticketCol);
    $porMereceTicketPorMes = $groupByYesNoColPorMes('merece_ticket');

    $porTipoPorMes      = $q($sqlTipoInmPorMes);
    $porCategoriaPorMes = $q($sqlCategoriaPorMes);

    $totalYear = array_sum(array_column($serieMensual, 'total'));

    json([
      "success"             => true,
      "year"                => $year,
      "total_year"          => $totalYear,
      "serie_mensual"       => $serieMensual,
      "serie_anual"         => $serieAnual,
      "por_funcionario"     => $porFunc,
      "por_tipo"            => $porTipo,
      "por_tipo_por_mes"    => $porTipoPorMes,
      "por_categoria"       => $porCategoria,
      "por_categoria_por_mes" => $porCategoriaPorMes,
      "por_extra"           => $porOrigen,
      "por_origen"          => $porOrigen,
      "por_sucursal"        => $porSucursal,
      "por_barrio"          => $porBarrio,
      "por_barrio_por_mes"  => $porBarrioPorMes,
      "por_contactado"      => $porContactado,
      "por_contactado_por_mes" => $porContactadoPorMes,
      "por_tiene_ticket"    => $porTieneTicket,
      "por_tiene_ticket_por_mes" => $porTieneTicketPorMes,
      "por_tine_ticket"     => $porTieneTicket,
      "por_tine_ticket_por_mes" => $porTieneTicketPorMes,
      "por_merece_ticket"   => $porMereceTicket,
      "por_merece_ticket_por_mes" => $porMereceTicketPorMes,
      "efectividad_precaptacion" => $efectividadPrecaptacion,
      "efectividad_precaptacion_por_mes" => $efectividadPrecaptacionPorMes,
      "por_razones_no"      => $porRazonesNo,
      "por_razones_no_por_mes" => $porRazonesNoPorMes,
      "por_procedencia"     => $porProcedencia,
      "por_estrato"         => $porEstrato,
      "por_destinacion"     => $porDestinacion,
      "extra_label"         => 'Origen',
    ]);
  }
}
