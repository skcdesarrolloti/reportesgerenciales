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
require_once __DIR__ . '/MotivosEstudio.php';

class ReporteEstudiosAseguradoras
{
  protected static function cfg()
  {
    return [
      'table_full'  => DB_PREFIX . 'jet_cct_estudios_aseguradoras',
      'date_col'    => 'fecha',
      'id_field'    => 'id_empleado',
      'func_field'  => 'creador',
      'estado'      => 'estado',
      'aseguradora' => 'aseguradora',
      'sucursal'    => 'sucursal',
      'estado_contrato' => 'estado_contrato',
      'medio'      => 'medio',
    ];
  }

  public static function estadisticas()
  {
    $db = db();
    $cfg = self::cfg();

    $year        = (int) param('year', date('Y'));
    $monthFrom   = param('month_from', null);
    $monthTo     = param('month_to', null);
    $month       = param('month', null);
    $includeAcumulado = strtolower((string) clean_text(param('include_acumulado', '')));
    $includeAcumulado =
      $includeAcumulado === '1' ||
      $includeAcumulado === 'true' ||
      $includeAcumulado === 'si' ||
      $includeAcumulado === 'yes';
    $idEmp       = clean_text(param('id_empleado', null));
    $estado      = clean_text(param('estado', null));
    $aseguradora = clean_text(param('aseguradora', null));
    $sucursal    = clean_text(param('sucursal', null));
    $creador     = clean_text(param('creador', null));
    $estadoContrato = clean_text(param('estado_contrato', null));
    $medio       = clean_text(param('medio', null));
    $filtroTickets = clean_text(param('filtro_tickets', null));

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
    if ($month !== null && $month !== '' && (int) $month > 0) {
      $month = max(1, min(12, (int) $month));
    } else {
      $month = null;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }

    $table    = $cfg['table_full'];
    $dateCol  = $cfg['date_col'];
    $idField  = $cfg['id_field'];
    $funcFld  = $cfg['func_field'];

    // Usa la fecha unix principal (fecha), si no existe usa cct_created/cct_modified
    $refFecha = "COALESCE(NULLIF(FROM_UNIXTIME(NULLIF(p.`{$dateCol}`, 0)), '1970-01-01 00:00:00'), NULLIF(p.cct_created, '0000-00-00 00:00:00'), NULLIF(p.cct_modified, '0000-00-00 00:00:00'))";

    $filtersYear = [
      "{$refFecha} IS NOT NULL",
      "YEAR({$refFecha}) = {$year}",
    ];
    $filtersHist = [
      "{$refFecha} IS NOT NULL",
    ];

    if ($monthFrom !== null && $monthTo !== null) {
      $filtersYear[] = "MONTH({$refFecha}) BETWEEN {$monthFrom} AND {$monthTo}";
      $filtersHist[] = "MONTH({$refFecha}) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null) {
      $filtersYear[] = "MONTH({$refFecha}) = {$month}";
      $filtersHist[] = "MONTH({$refFecha}) = {$month}";
    }

    $addFilter = function ($col, $val) use (&$filtersYear, &$filtersHist, $db) {
      if ($val !== null && $val !== '') {
        $esc = $db->real_escape_string($val);
        $filtersYear[] = "p.`{$col}` = '{$esc}'";
        $filtersHist[] = "p.`{$col}` = '{$esc}'";
      }
    };

    if ($idEmp !== null && $idEmp !== '') {
      $esc = $db->real_escape_string($idEmp);
      $filtersYear[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$esc}' COLLATE utf8mb4_unicode_520_ci";
      $filtersHist[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$esc}' COLLATE utf8mb4_unicode_520_ci";
    }
    $addFilter($cfg['estado'], $estado);
    $addFilter($cfg['aseguradora'], $aseguradora);
    $addFilter($cfg['sucursal'], $sucursal);
    $addFilter($cfg['func_field'], $creador);
    $addFilter($cfg['estado_contrato'], $estadoContrato);
    $addFilter($cfg['medio'], $medio);

    $whereYear = "WHERE " . implode(' AND ', $filtersYear);
    $whereHist = "WHERE " . implode(' AND ', $filtersHist);

    $funcExpr = "COALESCE(f.nombre, p.`{$funcFld}`, 'Sin nombre')";
    $funcKey  = "UPPER(TRIM({$funcExpr}))";
    $funcIdExpr = "COALESCE(p.`{$idField}`, 'Sin asignar')";
    $funcIdKey = "UPPER(TRIM({$funcIdExpr}))";

    $mkExpr = function ($col) {
      return "COALESCE({$col}, 'Sin dato')";
    };
    $mkKey = function ($expr) {
      return "UPPER(TRIM({$expr}))";
    };

    // Canon del estudio. Un valor mayor a $50 M es un error de digitación (igual que Colocaciones):
    // el estudio cuenta, pero su valor no suma.
    $valorCrudo = "CAST(NULLIF(REPLACE(REPLACE(p.valor, ',', ''), ' ', ''), '') AS DECIMAL(18,2))";
    $topeValor = 50000000;
    $valorExpr = "(CASE WHEN {$valorCrudo} > {$topeValor} THEN NULL ELSE {$valorCrudo} END)";

    // Resultado del estudio. Respondidos = aprobados + rechazados + aplazados (la aseguradora contestó).
    // Desistidos (el cliente se retiró) y esperando respuesta van aparte.
    $estadoLow = "LOWER(COALESCE(p.estado, ''))";
    $aprobCond = "({$estadoLow} LIKE 'aprob%')";
    $rechCond = "({$estadoLow} LIKE 'desaprob%' OR {$estadoLow} LIKE 'rechaz%')";
    $aplazCond = "({$estadoLow} LIKE 'aplaz%')";
    $desistCond = "({$estadoLow} LIKE 'desist%')";
    $horasExpr = "(CASE WHEN p.fecha_respuesta > 0 AND p.fecha > 0 AND p.fecha_respuesta >= p.fecha THEN (p.fecha_respuesta - p.fecha) / 3600 END)";
    $selectResultado = "
        COUNT(*) AS total,
        SUM({$valorExpr}) AS valor_total,
        SUM(CASE WHEN {$aprobCond} THEN 1 ELSE 0 END) AS aprobados,
        SUM(CASE WHEN {$rechCond} THEN 1 ELSE 0 END) AS rechazados,
        SUM(CASE WHEN {$aplazCond} THEN 1 ELSE 0 END) AS aplazados,
        SUM(CASE WHEN {$desistCond} THEN 1 ELSE 0 END) AS desistidos,
        SUM(CASE WHEN NOT {$aprobCond} AND NOT {$rechCond} AND NOT {$aplazCond} AND NOT {$desistCond} THEN 1 ELSE 0 END) AS esperando,
        SUM(CASE WHEN {$aprobCond} AND LOWER(COALESCE(p.estado_contrato, '')) LIKE '%entregado%' THEN 1 ELSE 0 END) AS entregados,
        SUM(CASE WHEN {$aprobCond} AND LOWER(COALESCE(p.estado_contrato, '')) LIKE '%desistido%' THEN 1 ELSE 0 END) AS aprobados_caidos,
        SUM({$horasExpr}) AS horas_suma,
        COUNT({$horasExpr}) AS horas_n";

    $sqlMensual = "
      SELECT
        MONTH({$refFecha}) AS month,
        {$selectResultado}
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT 
        YEAR({$refFecha}) AS year,
        COUNT(*) AS total,
        SUM({$valorExpr}) AS valor_total
      FROM {$table} p
      {$whereHist}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    $sqlFunc = "
      SELECT
        MIN({$funcExpr}) AS funcionario,
        MIN(NULLIF(TRIM(p.`{$idField}`), '')) AS id_empleado,
        {$selectResultado}
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY {$funcKey}
      ORDER BY total DESC
    ";

    $groups = [
      'estado'      => $cfg['estado'],
      'aseguradora' => $cfg['aseguradora'],
      'sucursal'    => $cfg['sucursal'],
      'creador'     => $cfg['func_field'],
      'medio'       => $cfg['medio'],
      'estado_contrato' => $cfg['estado_contrato'],
    ];

    $queries = [];
    foreach ($groups as $key => $col) {
      $expr = $mkExpr("p.`{$col}`");
      $groupKey = $mkKey($expr);
      $queries[$key] = "
        SELECT
          MIN({$expr}) AS categoria,
          COUNT(*) AS total,
          SUM({$valorExpr}) AS valor_total
        FROM {$table} p
        {$whereYear}
        GROUP BY {$groupKey}
        ORDER BY total DESC
      ";
    }

    // Pendiente = esperando respuesta (sin aprobar, rechazar, aplazar ni desistir).
    $pendCond = "(NOT {$aprobCond} AND NOT {$rechCond} AND NOT {$aplazCond} AND NOT {$desistCond})";
    $pendEntregaCond = "(LOWER(COALESCE(p.estado, '')) LIKE 'aprob%' AND LOWER(COALESCE(p.estado_contrato, '')) LIKE 'por entregar%')";

    $sqlTotales = "
      SELECT 
        COUNT(*) AS total,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'aprob%' THEN 1 ELSE 0 END) AS aprobados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'aplaz%' THEN 1 ELSE 0 END) AS aplazados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'desaprob%' OR LOWER(COALESCE(p.estado, '')) LIKE 'rechaz%' THEN 1 ELSE 0 END) AS desaprobados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'aprob%' THEN {$valorExpr} ELSE 0 END) AS valor_aprobados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'aplaz%' THEN {$valorExpr} ELSE 0 END) AS valor_aplazados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado, '')) LIKE 'desaprob%' OR LOWER(COALESCE(p.estado, '')) LIKE 'rechaz%' THEN {$valorExpr} ELSE 0 END) AS valor_desaprobados,
        SUM(CASE WHEN {$pendCond} THEN 1 ELSE 0 END) AS pendientes,
        SUM(CASE WHEN {$pendCond} THEN {$valorExpr} ELSE 0 END) AS valor_pendientes,
        SUM(CASE WHEN {$desistCond} THEN 1 ELSE 0 END) AS desistidos,
        SUM(CASE WHEN {$desistCond} THEN {$valorExpr} ELSE 0 END) AS valor_desistidos,
        SUM(CASE WHEN {$valorCrudo} > {$topeValor} THEN 1 ELSE 0 END) AS valor_sobre_tope
      FROM {$table} p
      {$whereYear}
    ";

    // Resultado por aseguradora (tasa de aprobación sobre los respondidos).
    $sqlPorAseguradora = "
      SELECT
        MIN(COALESCE(NULLIF(TRIM(p.aseguradora), ''), 'Sin dato')) AS aseguradora,
        {$selectResultado}
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(TRIM(p.aseguradora), ''), 'Sin dato')))
      ORDER BY total DESC
    ";

    // Motivo de rechazo o aplazamiento: solo si el estudio tiene un campo de motivo.
    $campoMotivo = null;
    $colsEst = [];
    if ($rsCols = $db->query("SHOW COLUMNS FROM `{$table}`")) {
      while ($c = $rsCols->fetch_assoc()) $colsEst[] = $c['Field'];
    }
    foreach (['motivo_rechazo', 'causal_rechazo', 'motivo_negacion', 'causal', 'motivo'] as $col) {
      if (in_array($col, $colsEst, true)) {
        $campoMotivo = $col;
        break;
      }
    }

    $sqlAprobadosContrato = "
      SELECT
        COUNT(*) AS aprobados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado_contrato, '')) LIKE '%entregado%' THEN 1 ELSE 0 END) AS entregados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado_contrato, '')) LIKE '%desistido%' THEN 1 ELSE 0 END) AS desistidos
      FROM {$table} p
      {$whereYear}
        AND LOWER(COALESCE(p.estado, '')) LIKE 'aprob%'
    ";

    $sqlAprobadosContratoFuncionario = "
      SELECT
        {$funcIdExpr} AS id_empleado,
        MIN({$funcExpr}) AS funcionario,
        COUNT(*) AS aprobados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado_contrato, '')) LIKE '%entregado%' THEN 1 ELSE 0 END) AS entregados,
        SUM(CASE WHEN LOWER(COALESCE(p.estado_contrato, '')) LIKE '%desistido%' THEN 1 ELSE 0 END) AS desistidos
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
        AND LOWER(COALESCE(p.estado, '')) LIKE 'aprob%'
      GROUP BY {$funcIdKey}
      ORDER BY aprobados DESC, entregados DESC
    ";

    $sqlValor = "
      SELECT 
        SUM({$valorExpr}) AS valor_total,
        AVG({$valorExpr}) AS valor_promedio
      FROM {$table} p
      {$whereYear}
    ";

    $sqlTiempo = "
      SELECT 
        AVG({$horasExpr}) AS horas_prom,
        MIN({$horasExpr}) AS horas_min,
        MAX({$horasExpr}) AS horas_max
      FROM {$table} p
      {$whereYear}
        AND {$horasExpr} IS NOT NULL
    ";

    $sqlEstadoMes = "
      SELECT 
        MONTH({$refFecha}) AS month,
        MIN(COALESCE(p.estado, 'Sin estado')) AS estado,
        COUNT(*) AS total,
        SUM({$valorExpr}) AS valor_total
      FROM {$table} p
      {$whereYear}
      GROUP BY month, UPPER(TRIM(COALESCE(p.estado, 'Sin estado')))
      ORDER BY month ASC, total DESC
    ";

    // Filtro adicional por tickets
    $filtroTicketsClause = "";
    if ($filtroTickets === "con_tickets") {
      $filtroTicketsClause = "AND t.id_ticket IS NOT NULL";
    } elseif ($filtroTickets === "sin_tickets") {
      $filtroTicketsClause = "AND t.id_ticket IS NULL";
    }

    // Crear refFecha para tickets (usa alias e en lugar de p)
    $refFechaTickets = "COALESCE(NULLIF(FROM_UNIXTIME(NULLIF(e.`{$dateCol}`, 0)), '1970-01-01 00:00:00'), NULLIF(e.cct_created, '0000-00-00 00:00:00'), NULLIF(e.cct_modified, '0000-00-00 00:00:00'))";

    // Crear where clause para tickets con los mismos filtros
    $filtersTickets = [
      "e.num_solicitud IS NOT NULL AND e.num_solicitud <> ''",
      "{$refFechaTickets} IS NOT NULL",
      "YEAR({$refFechaTickets}) = {$year}",
    ];

    if ($monthFrom !== null && $monthTo !== null) {
      $filtersTickets[] = "MONTH({$refFechaTickets}) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null) {
      $filtersTickets[] = "MONTH({$refFechaTickets}) = {$month}";
    }

    // Aplicar los mismos filtros de estudios a los tickets
    if ($idEmp !== null && $idEmp !== '') {
      $esc = $db->real_escape_string($idEmp);
      $filtersTickets[] = "e.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$esc}' COLLATE utf8mb4_unicode_520_ci";
    }

    if ($estado !== null && $estado !== '') {
      $esc = $db->real_escape_string($estado);
      $filtersTickets[] = "e.`{$cfg['estado']}` = '{$esc}'";
    }
    if ($aseguradora !== null && $aseguradora !== '') {
      $esc = $db->real_escape_string($aseguradora);
      $filtersTickets[] = "e.`{$cfg['aseguradora']}` = '{$esc}'";
    }
    if ($sucursal !== null && $sucursal !== '') {
      $esc = $db->real_escape_string($sucursal);
      $filtersTickets[] = "e.`{$cfg['sucursal']}` = '{$esc}'";
    }
    if ($creador !== null && $creador !== '') {
      $esc = $db->real_escape_string($creador);
      $filtersTickets[] = "e.`{$cfg['func_field']}` = '{$esc}'";
    }
    if ($estadoContrato !== null && $estadoContrato !== '') {
      $esc = $db->real_escape_string($estadoContrato);
      $filtersTickets[] = "e.`{$cfg['estado_contrato']}` = '{$esc}'";
    }
    if ($medio !== null && $medio !== '') {
      $esc = $db->real_escape_string($medio);
      $filtersTickets[] = "e.`{$cfg['medio']}` = '{$esc}'";
    }

    $whereTickets = "WHERE " . implode(' AND ', $filtersTickets);

    $sqlTickets = "
      SELECT 
        e.num_solicitud,
        e.cliente,
        e.estado,
        e.estado_contrato,
        e.aseguradora,
        e.sucursal,
        e.medio,
        e.fecha,
        e.creador AS creador_estudio,
        e.id_ticket AS ticket_cliente,
        t._ID,
        t.estado AS estado_ticket,
        t.estado_administrativo,
        t.fecha AS fecha_ticket,
        t.id_inmueble,
        DATEDIFF(NOW(), FROM_UNIXTIME(t.fecha)) AS dias_ticket,
        t.nombre_empleado,
        t.prioridad,
        t.solicitante,
        t.direccion,
        t.barrio
      FROM {$table} e
      INNER JOIN " . DB_PREFIX . "jet_cct_tickets t
        ON (CAST(e._ID AS CHAR) = CAST(t.id_estudio_aseguradora AS CHAR))
        OR (CAST(e.num_solicitud AS CHAR) = CAST(t.numero_solicitud AS CHAR))
      {$whereTickets}
        AND t.id_estudio_aseguradora IS NOT NULL
        {$filtroTicketsClause}
      ORDER BY t.fecha DESC
    ";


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

    $serieMensual = $q($sqlMensual);
    $serieAnual   = $q($sqlAnual);
    $porFunc      = $q($sqlFunc);
    $porEstadoMes = $q($sqlEstadoMes);
    $aprobadosContratoRows = $q($sqlAprobadosContrato);
    $aprobadosContratoFuncionarioRows = $q($sqlAprobadosContratoFuncionario);

    $resp = [
      "success"           => true,
      "year"              => $year,
      "total_year"        => array_sum(array_column($serieMensual, 'total')),
      "serie_mensual"     => $serieMensual,
      "serie_anual"       => $serieAnual,
      "por_funcionario"   => $porFunc,
      "serie_estado_mes"  => $porEstadoMes,
      "filters" => [
        "id_empleado" => $idEmp,
        "estado" => $estado,
        "aseguradora" => $aseguradora,
        "sucursal" => $sucursal,
        "creador" => $creador,
        "estado_contrato" => $estadoContrato,
        "medio" => $medio,
      ],
    ];

    foreach ($queries as $key => $sql) {
      $resp["por_{$key}"] = $q($sql);
    }

    $totales = $q($sqlTotales);
    $stats = $totales[0] ?? ["total" => 0, "aprobados" => 0, "aplazados" => 0, "desaprobados" => 0, "pendientes" => 0];
    $total   = (int) ($stats['total'] ?? 0);
    $aprob   = (int) ($stats['aprobados'] ?? 0);
    $aplaz   = (int) ($stats['aplazados'] ?? 0);
    $desapr  = (int) ($stats['desaprobados'] ?? 0);
    $pend    = (int) ($stats['pendientes'] ?? max($total - ($aprob + $aplaz + $desapr), 0));
    $valorAprob = (float) ($stats['valor_aprobados'] ?? 0);
    $valorAplaz = (float) ($stats['valor_aplazados'] ?? 0);
    $valorDesap = (float) ($stats['valor_desaprobados'] ?? 0);
    $valorPend  = (float) ($stats['valor_pendientes'] ?? 0);
    $aprobadosContrato = $aprobadosContratoRows[0] ?? ["aprobados" => 0, "entregados" => 0, "desistidos" => 0];
    $aprobadosContratoTotal = (int) ($aprobadosContrato["aprobados"] ?? 0);
    $aprobadosContratoEntregados = (int) ($aprobadosContrato["entregados"] ?? 0);
    $aprobadosContratoDesistidos = (int) ($aprobadosContrato["desistidos"] ?? 0);
    $desist = (int) ($stats['desistidos'] ?? 0);
    $valorDesist = (float) ($stats['valor_desistidos'] ?? 0);
    $respondidos = $aprob + $desapr + $aplaz;
    $resp["totales"] = [
      "total"         => $total,
      "aprobados"     => $aprob,
      "aplazados"     => $aplaz,
      "desaprobados"  => $desapr,
      "desistidos"    => $desist,
      "pendientes"    => $pend,
      "respondidos"   => $respondidos,
      // Aprobados ÷ respondidos (aprobados + rechazados + aplazados): los pendientes y desistidos no cuentan.
      "tasa_aprobacion" => $respondidos > 0 ? round(($aprob / $respondidos) * 100, 2) : null,
      "tasa_aprobacion_sobre_total" => $total > 0 ? round(($aprob / $total) * 100, 2) : 0,
      "valor_sobre_tope" => (int) ($stats['valor_sobre_tope'] ?? 0),
      "tope_valor" => $topeValor,
      "aprobados_entregados" => $aprobadosContratoEntregados,
      "aprobados_desistidos" => $aprobadosContratoDesistidos,
      "porcentaje_aprobados_entregados" => $aprobadosContratoTotal > 0 ? round(($aprobadosContratoEntregados / $aprobadosContratoTotal) * 100, 2) : 0,
      "porcentaje_aprobados_desistidos" => $aprobadosContratoTotal > 0 ? round(($aprobadosContratoDesistidos / $aprobadosContratoTotal) * 100, 2) : 0,
    ];
    $resp["aprobados_contrato_por_funcionario"] = array_map(function ($row) {
      $aprobadosFuncionario = (int) ($row["aprobados"] ?? 0);
      $entregadosFuncionario = (int) ($row["entregados"] ?? 0);
      $desistidosFuncionario = (int) ($row["desistidos"] ?? 0);
      $row["aprobados"] = $aprobadosFuncionario;
      $row["entregados"] = $entregadosFuncionario;
      $row["desistidos"] = $desistidosFuncionario;
      $row["porcentaje_entregados"] = $aprobadosFuncionario > 0 ? round(($entregadosFuncionario / $aprobadosFuncionario) * 100, 2) : 0;
      $row["porcentaje_desistidos"] = $aprobadosFuncionario > 0 ? round(($desistidosFuncionario / $aprobadosFuncionario) * 100, 2) : 0;
      return $row;
    }, $aprobadosContratoFuncionarioRows);

    $valores = $q($sqlValor);
    $valorTotal = isset($valores[0]["valor_total"]) ? (float) $valores[0]["valor_total"] : 0;
    $resp["valores"] = [
      "valor_total"    => $valorTotal,
      "valor_promedio" => isset($valores[0]["valor_promedio"]) ? (float) $valores[0]["valor_promedio"] : 0,
    ];

    if ($includeAcumulado) {
      $pendientesTotalRows = $q("
        SELECT COUNT(*) AS total
        FROM {$table} p
        {$whereHist}
          AND {$pendCond}
      ");
      $pendientesValorRows = $q("
        SELECT SUM({$valorExpr}) AS total
        FROM {$table} p
        {$whereHist}
          AND {$pendCond}
      ");
      $pendientesEntregaTotalRows = $q("
        SELECT COUNT(*) AS total
        FROM {$table} p
        {$whereHist}
          AND {$pendEntregaCond}
      ");
      $pendientesEntregaValorRows = $q("
        SELECT SUM({$valorExpr}) AS total
        FROM {$table} p
        {$whereHist}
          AND {$pendEntregaCond}
      ");
      $pendientesTotal = isset($pendientesTotalRows[0]["total"])
        ? (int) $pendientesTotalRows[0]["total"]
        : 0;
      $pendientesValorTotal = isset($pendientesValorRows[0]["total"])
        ? (float) $pendientesValorRows[0]["total"]
        : 0;
      $pendientesEntregaTotal = isset($pendientesEntregaTotalRows[0]["total"])
        ? (int) $pendientesEntregaTotalRows[0]["total"]
        : 0;
      $pendientesEntregaValorTotal = isset($pendientesEntregaValorRows[0]["total"])
        ? (float) $pendientesEntregaValorRows[0]["total"]
        : 0;
      $pendientesPorFuncionario = $q("
        SELECT 
          {$funcIdExpr} AS id_empleado,
          MIN({$funcExpr}) AS funcionario,
          COUNT(*) AS pendientes
        FROM {$table} p
        LEFT JOIN wp_jet_cct_funcionarios f
          ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
        {$whereHist}
          AND {$pendCond}
        GROUP BY {$funcIdKey}
        ORDER BY pendientes DESC
      ");
      $pendientesEntregaDetalle = $q("
        SELECT 
          p._ID,
          MAX(p.num_solicitud) AS num_solicitud,
          MAX(p.cliente) AS cliente,
          MAX(p.aseguradora) AS aseguradora,
          MAX(p.id_ticket) AS ticket_cliente,
          GROUP_CONCAT(DISTINCT t._ID ORDER BY t._ID SEPARATOR ', ') AS ticket_entrega,
          MAX(CASE
            WHEN t.fecha IS NOT NULL AND t.fecha > 0
              THEN DATEDIFF(NOW(), FROM_UNIXTIME(t.fecha))
            ELSE NULL
          END) AS dias,
          MAX({$funcExpr}) AS funcionario,
          MAX(p.estado) AS estado,
          MAX(p.estado_contrato) AS estado_contrato,
          MAX(DATE({$refFecha})) AS fecha_ref,
          MAX({$valorExpr}) AS valor
        FROM {$table} p
        LEFT JOIN wp_jet_cct_funcionarios f
          ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
        LEFT JOIN " . DB_PREFIX . "jet_cct_tickets t
          ON (CAST(p._ID AS CHAR) = CAST(t.id_estudio_aseguradora AS CHAR))
          OR (CAST(p.num_solicitud AS CHAR) = CAST(t.numero_solicitud AS CHAR))
        {$whereHist}
          AND {$pendEntregaCond}
        GROUP BY p._ID
        ORDER BY fecha_ref DESC
        LIMIT 500
      ");
      $resp["pendientes_acumulado"] = [
        "total" => $pendientesTotal,
        "valor_total" => $pendientesValorTotal,
        "por_funcionario" => $pendientesPorFuncionario,
      ];
      $resp["pendientes_entrega_acumulado"] = [
        "total" => $pendientesEntregaTotal,
        "valor_total" => $pendientesEntregaValorTotal,
        "detalle" => $pendientesEntregaDetalle,
      ];
    }

    // DistribuciÃ³n porcentual por estado (conteo y valor)
    $totalValorEstados = $valorAprob + $valorAplaz + $valorDesap + $valorPend + $valorDesist;
    $mkEstado = function ($label, $count, $valor) use ($total, $totalValorEstados) {
      return [
        "estado"        => $label,
        "total"         => $count,
        "valor_total"   => $valor,
        "porcentaje_numero" => $total > 0 ? round(($count / $total) * 100, 2) : 0,
        "porcentaje_valor"  => $totalValorEstados > 0 ? round(($valor / $totalValorEstados) * 100, 2) : 0,
      ];
    };
    $resp["totales_estado"] = [
      $mkEstado("Aprobados", $aprob, $valorAprob),
      $mkEstado("Aplazados", $aplaz, $valorAplaz),
      $mkEstado("Desaprobados", $desapr, $valorDesap),
      $mkEstado("Desistidos", $desist, $valorDesist),
      $mkEstado("Esperando respuesta", $pend, $valorPend),
    ];

    $tiempos = $q($sqlTiempo);
    // Mediana de horas de respuesta: un estudio que tardó meses no mueve la mediana como mueve el promedio.
    $horasLista = array_map(function ($row) {
      return (float) $row['h'];
    }, $q("
      SELECT {$horasExpr} AS h
      FROM {$table} p
      {$whereYear}
        AND {$horasExpr} IS NOT NULL
      ORDER BY h ASC
    "));
    $nHoras = count($horasLista);
    $mediana = null;
    if ($nHoras > 0) {
      $mitad = intdiv($nHoras, 2);
      $mediana = $nHoras % 2 === 1 ? $horasLista[$mitad] : ($horasLista[$mitad - 1] + $horasLista[$mitad]) / 2;
    }
    $resp["tiempos"] = [
      "horas_promedio" => isset($tiempos[0]["horas_prom"]) ? round((float) $tiempos[0]["horas_prom"], 2) : null,
      "horas_min"      => isset($tiempos[0]["horas_min"]) ? round((float) $tiempos[0]["horas_min"], 2) : null,
      "horas_max"      => isset($tiempos[0]["horas_max"]) ? round((float) $tiempos[0]["horas_max"], 2) : null,
      "horas_mediana"  => $mediana === null ? null : round($mediana, 2),
      "horas_suma"     => round(array_sum($horasLista), 2),
      "respondidos_con_fecha" => $nHoras,
    ];

    $resp["por_aseguradora_resultado"] = $q($sqlPorAseguradora);
    $resp["motivo_rechazo_campo"] = $campoMotivo;
    $resp["motivos_rechazo"] = null;
    if ($campoMotivo !== null) {
      $motivoExpr = "COALESCE(NULLIF(TRIM(p.`{$campoMotivo}`), ''), 'Sin motivo')";
      $resp["motivos_rechazo"] = $q("
        SELECT MIN({$motivoExpr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYear}
          AND ({$rechCond} OR {$aplazCond})
        GROUP BY UPPER({$motivoExpr})
        ORDER BY total DESC
      ");
    }

    $resp["motivos"] = self::motivos($db, $q, $table, $whereYear, $funcExpr, $idField);

    $ticketsRaw = $q($sqlTickets);
    $resp["tickets"] = array_map(function ($row) {
      $row["fecha_ts"] = isset($row["fecha"]) ? (int) $row["fecha"] : null;
      return $row;
    }, $ticketsRaw);

    json($resp);
  }

  /**
   * Por qué se cae cada estudio del periodo, por etapa (categorías de MotivosEstudio):
   *   aplazados                 lo que pidió la aseguradora (campo faltante)
   *   rechazados                el rechazo no trae motivo: se usa el último aplazamiento del historial
   *                             de la tarea (si lo hubo); si no, «Sin motivo registrado»
   *   desistidos                razon_desistido
   *   aprobados_no_entregados   «Por entregar» si el contrato sigue en trámite; si no, razon_desistido
   * detalle: una fila por estudio con el texto original, para revisar la categoría.
   */
  private static function motivos($db, callable $q, string $table, string $whereYear, string $funcExpr, string $idField): array
  {
    $hist = DB_PREFIX . 'jet_cct_historial_del_ticket';
    $filas = $q("
      SELECT p._ID AS id, p.fecha, p.estado, p.estado_contrato, p.faltante, p.razon_desistido,
        p.aseguradora, {$funcExpr} AS funcionario
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
        AND (LOWER(COALESCE(p.estado, '')) LIKE 'aprob%' OR LOWER(COALESCE(p.estado, '')) LIKE 'aplaz%'
          OR LOWER(COALESCE(p.estado, '')) LIKE 'desaprob%' OR LOWER(COALESCE(p.estado, '')) LIKE 'rechaz%'
          OR LOWER(COALESCE(p.estado, '')) LIKE 'desist%')
      ORDER BY p.fecha ASC
    ");

    // Último aplazamiento en el historial de la tarea, solo para los rechazados.
    $rechazados = [];
    foreach ($filas as $f) {
      if (preg_match('/^(desaprob|rechaz)/i', trim((string) $f['estado']))) $rechazados[] = (int) $f['id'];
    }
    $previo = [];
    if ($rechazados) {
      $ids = implode(',', $rechazados);
      $res = $db->query("SELECT h.id_estudio_aseguradora AS id, h.respuesta FROM {$hist} h
        WHERE h.id_estudio_aseguradora IN ({$ids}) AND h.respuesta LIKE '%aplazado su solicitud%' ORDER BY h._ID ASC");
      if ($res) {
        while ($h = $res->fetch_assoc()) {
          $texto = MotivosEstudio::textoAplazamientoHistorial($h['respuesta']);
          if ($texto !== '') $previo[(int) $h['id']] = $texto; // queda el último
        }
      }
    }

    $etapas = ['aplazados' => [], 'rechazados' => [], 'desistidos' => [], 'aprobados_no_entregados' => []];
    $detalle = [];
    foreach ($filas as $f) {
      $estado = strtolower(trim((string) $f['estado']));
      $contrato = strtolower(trim((string) $f['estado_contrato']));
      $texto = '';
      if (strpos($estado, 'aplaz') === 0) {
        $etapa = 'aplazados';
        $texto = (string) $f['faltante'];
        $cat = MotivosEstudio::aplazamiento($texto);
      } elseif (preg_match('/^(desaprob|rechaz)/', $estado)) {
        $etapa = 'rechazados';
        $texto = $previo[(int) $f['id']] ?? '';
        $cat = $texto === '' ? MotivosEstudio::SIN_MOTIVO : 'Antes lo aplazaron: ' . mb_strtolower(MotivosEstudio::aplazamiento($texto), 'UTF-8');
      } elseif (strpos($estado, 'desist') === 0) {
        $etapa = 'desistidos';
        $texto = (string) $f['razon_desistido'];
        $cat = MotivosEstudio::desistimiento($texto);
      } else {
        if (strpos($contrato, 'entregado') !== false) continue; // aprobado y entregado: no se cayó
        $etapa = 'aprobados_no_entregados';
        $texto = (string) $f['razon_desistido'];
        if (trim($texto) !== '') $cat = MotivosEstudio::desistimiento($texto);
        elseif (strpos($contrato, 'por entregar') === 0) $cat = 'Por entregar (sigue en trámite)';
        elseif ($contrato === '') $cat = 'Sin estado de contrato (no se sabe si se entregó)';
        else $cat = MotivosEstudio::SIN_MOTIVO;
      }
      $etapas[$etapa][] = $cat;
      $detalle[] = [
        'id' => (int) $f['id'],
        'fecha' => (int) $f['fecha'],
        'etapa' => $etapa,
        'estado' => $f['estado'],
        'estado_contrato' => $f['estado_contrato'],
        'categoria' => $cat,
        'texto' => trim(preg_replace('/\s+/u', ' ', (string) $texto)),
        'funcionario' => $f['funcionario'],
        'aseguradora' => $f['aseguradora'],
      ];
    }
    $out = [];
    foreach ($etapas as $k => $cats) $out[$k] = MotivosEstudio::contar($cats);
    $out['detalle'] = $detalle;
    return $out;
  }
}
