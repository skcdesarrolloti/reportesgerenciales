<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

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
require_once __DIR__ . '/ClubPphFicha.php';

class ReporteFondoClubPPH
{
  protected static $tableClub = DB_PREFIX . 'jet_cct_club_pph';
  protected static $tableFondo = DB_PREFIX . 'jet_cct_fondo_pph';
  protected static $tableHistorial = DB_PREFIX . 'jet_cct_historial_fondos_pph';

  public static function estadisticas()
  {
    $db = db();
    $yearRaw = param('year', null);
    $year = (is_numeric($yearRaw) && (int) $yearRaw > 0) ? (int) $yearRaw : null;
    $monthFrom = param('month_from', null);
    $monthTo = param('month_to', null);
    $month = param('month', null);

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

    $idEmp = clean_text(param('id_empleado', null));
    $membresia = clean_text(param('membresia', null));
    $activo = clean_text(param('activo', null));
    $sexo = clean_text(param('sexo', null));
    $barrio = clean_text(param('barrio', null));
    $tieneTarjeta = clean_text(param('tiene_tarjeta', null));
    $tipoPunto = clean_text(param('tipo_punto', null));
    $search = clean_text(param('search', param('q', null)));

    // Las listas con nombre, documento, teléfono o correo de un aliado solo salen con una sesión de Reportes gerenciales, igual
    // que en reportes/club-pph. Sin ella, totales, y no se puede buscar a una persona.
    $conSesion = AccesoReportes::perfilDelPedido() !== null;
    if ($search !== null && $search !== '' && !$conSesion) {
      json(['success' => false, 'error' => true, 'message' => 'search busca datos personales: pide una sesión de Reportes gerenciales.'], 403);
    }

    $tableClub = self::$tableClub;
    $tableFondo = self::$tableFondo;
    $tableHistorial = self::$tableHistorial;

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json([
          'error' => true,
          'detail' => $db->error,
          'query' => $sql,
        ], 500);
      }
      return fetch_all_assoc($res);
    };

    $numberExpr = function ($field) {
      return "CASE
        WHEN TRIM(COALESCE({$field}, '')) REGEXP '^-?[0-9]+(\\.[0-9]+)?$'
        THEN CAST(TRIM(COALESCE({$field}, '')) AS DECIMAL(18,2))
        WHEN TRIM(COALESCE({$field}, '')) REGEXP '^-?[0-9]+,[0-9]+$'
        THEN CAST(REPLACE(TRIM(COALESCE({$field}, '')), ',', '.') AS DECIMAL(18,2))
        WHEN TRIM(COALESCE({$field}, '')) REGEXP '^-?[0-9]{1,3}(\\.[0-9]{3})+(,[0-9]+)?$'
        THEN CAST(REPLACE(REPLACE(TRIM(COALESCE({$field}, '')), '.', ''), ',', '.') AS DECIMAL(18,2))
        WHEN TRIM(COALESCE({$field}, '')) REGEXP '^-?[0-9]{1,3}(,[0-9]{3})+(\\.[0-9]+)?$'
        THEN CAST(REPLACE(TRIM(COALESCE({$field}, '')), ',', '') AS DECIMAL(18,2))
        ELSE 0
      END";
    };

    // For points-like fields we prioritize decimal formats (2.70 / 2,70) and integers.
    $pointsExpr = function ($field) {
      return "CASE
        WHEN TRIM(COALESCE({$field}, '')) REGEXP '^-?[0-9]+([.,][0-9]+)?$'
        THEN CAST(REPLACE(TRIM(COALESCE({$field}, '')), ',', '.') AS DECIMAL(18,2))
        ELSE 0
      END";
    };

    $isYesExpr = function ($field) {
      $normalized = "LOWER(TRIM(COALESCE({$field}, '')))";
      return "({$normalized} IN ('si','1','true','x') OR {$normalized} LIKE 's%')";
    };

    $clubDateExpr = function ($alias = 'p') {
      return "CASE
        WHEN {$alias}.`fecha_fondo` IS NOT NULL AND {$alias}.`fecha_fondo` > 0
        THEN {$alias}.`fecha_fondo`
        ELSE {$alias}.`fecha`
      END";
    };

    $buildMonthFilter = function ($dateExpr) use ($monthFrom, $monthTo, $month) {
      if ($monthFrom !== null && $monthTo !== null) {
        return "MONTH(FROM_UNIXTIME({$dateExpr})) BETWEEN {$monthFrom} AND {$monthTo}";
      }
      if ($month !== null) {
        return "MONTH(FROM_UNIXTIME({$dateExpr})) = {$month}";
      }
      return null;
    };

    $buildClubFilters = function ($alias = 'p', $includeYear = true, $requireBelongs = true) use (
      $db,
      $year,
      $idEmp,
      $membresia,
      $activo,
      $sexo,
      $barrio,
      $tieneTarjeta,
      $search,
      $clubDateExpr,
      $isYesExpr,
      $buildMonthFilter
    ) {
      $filters = [];
      $dateExpr = $clubDateExpr($alias);

      if ($requireBelongs) {
        $filters[] = $isYesExpr("{$alias}.`pertenece_fondo`");
      }
      $filters[] = "{$dateExpr} IS NOT NULL AND {$dateExpr} > 0";
      if ($includeYear && $year !== null) {
        $filters[] = "YEAR(FROM_UNIXTIME({$dateExpr})) = {$year}";
      }
      $monthClause = $buildMonthFilter($dateExpr);
      if ($monthClause) {
        $filters[] = $monthClause;
      }

      $addEq = function ($col, $value) use (&$filters, $alias, $db) {
        if ($value === null || $value === '') {
          return;
        }
        $esc = $db->real_escape_string($value);
        $filters[] = "{$alias}.`{$col}` = '{$esc}'";
      };

      $addEq('id_empleado', $idEmp);
      $addEq('membresia', $membresia);
      $addEq('activo', $activo);
      $addEq('sexo', $sexo);
      $addEq('barrio_residencia', $barrio);
      $addEq('tiene_tarjeta', $tieneTarjeta);

      if ($search !== null && $search !== '') {
        $esc = $db->real_escape_string($search);
        $filters[] = "(
          {$alias}.`nombre` LIKE '%{$esc}%'
          OR {$alias}.`telefono` LIKE '%{$esc}%'
          OR {$alias}.`correo` LIKE '%{$esc}%'
          OR {$alias}.`documento` LIKE '%{$esc}%'
        )";
      }

      return $filters;
    };

    $clubFiltersYear = $buildClubFilters('p', true, true);
    $clubFiltersNoYear = $buildClubFilters('p', false, true);
    $clubFiltersYearAll = $buildClubFilters('p', true, false);

    $whereClubYear = 'WHERE ' . implode(' AND ', $clubFiltersYear);
    $whereClubNoYear = 'WHERE ' . implode(' AND ', $clubFiltersNoYear);
    $whereClubYearAll = 'WHERE ' . implode(' AND ', $clubFiltersYearAll);

    $joinFunc = "LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";

    $fondoMatchWithClub = "(
      (TRIM(COALESCE(f.documento, '')) <> '' AND TRIM(f.documento) = TRIM(COALESCE(p.documento, '')))
      OR (TRIM(COALESCE(f.telefono, '')) <> '' AND TRIM(f.telefono) = TRIM(COALESCE(p.telefono, '')))
      OR (
        TRIM(COALESCE(f.tarjeta_pph, '')) <> ''
        AND (
          TRIM(f.tarjeta_pph) = TRIM(COALESCE(p.numero_cuenta, ''))
          OR TRIM(f.tarjeta_pph) = TRIM(COALESCE(p.tarjeta_bienvenida, ''))
        )
      )
    )";

    $historialMatchWithClub = "(
      (TRIM(COALESCE(h.id_pph, '')) <> '' AND TRIM(h.id_pph) = CAST(p._ID AS CHAR))
      OR (
        TRIM(COALESCE(h.tarjeta_pph, '')) <> ''
        AND (
          TRIM(h.tarjeta_pph) = TRIM(COALESCE(p.numero_cuenta, ''))
          OR TRIM(h.tarjeta_pph) = TRIM(COALESCE(p.tarjeta_bienvenida, ''))
        )
      )
      OR (
        TRIM(COALESCE(h.nombre, '')) <> ''
        AND UPPER(TRIM(h.nombre)) = UPPER(TRIM(COALESCE(p.nombre, '')))
      )
    )";

    $clubMemberExistsForFondo = "EXISTS (
      SELECT 1
      FROM {$tableClub} p
      {$whereClubNoYear}
      AND {$fondoMatchWithClub}
      LIMIT 1
    )";

    $clubMemberExistsForHistorial = "EXISTS (
      SELECT 1
      FROM {$tableClub} p
      {$whereClubNoYear}
      AND {$historialMatchWithClub}
      LIMIT 1
    )";

    $whereFondoParts = [
      "f.`fecha` IS NOT NULL",
      "f.`fecha` > 0",
      $clubMemberExistsForFondo,
    ];
    if ($year !== null) {
      $whereFondoParts[] = "YEAR(FROM_UNIXTIME(f.`fecha`)) = {$year}";
    }
    $monthClauseFondo = $buildMonthFilter('f.`fecha`');
    if ($monthClauseFondo) {
      $whereFondoParts[] = $monthClauseFondo;
    }
    $whereFondo = "WHERE " . implode(' AND ', $whereFondoParts);

    $whereHistorialParts = [
      "h.`fecha` IS NOT NULL",
      "h.`fecha` > 0",
      $clubMemberExistsForHistorial,
    ];
    if ($year !== null) {
      $whereHistorialParts[] = "YEAR(FROM_UNIXTIME(h.`fecha`)) = {$year}";
    }
    $monthClauseHistorial = $buildMonthFilter('h.`fecha`');
    if ($monthClauseHistorial) {
      $whereHistorialParts[] = $monthClauseHistorial;
    }

    if ($tipoPunto !== null && $tipoPunto !== '') {
      $escTipoPunto = $db->real_escape_string($tipoPunto);
      $whereHistorialParts[] = "h.`tipo_punto` = '{$escTipoPunto}'";
    }

    $whereHistorial = "WHERE " . implode(' AND ', $whereHistorialParts);

    $totales = $q("
      SELECT
        COUNT(*) AS miembros,
        COUNT(*) AS pertenecen_fondo,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.activo, ''))) = 'si' THEN 1 ELSE 0 END) AS activos,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.tiene_tarjeta, ''))) = 'si' THEN 1 ELSE 0 END) AS con_tarjeta,
        SUM(CASE WHEN " . $isYesExpr("p.interesado_fondo") . " THEN 1 ELSE 0 END) AS interesados_pertenecen,
        SUM(" . $pointsExpr('p.puntos_fondo') . ") AS puntos_fondo
      FROM {$tableClub} p
      {$whereClubYear}
    ");

    $totalesResumen = $q("
      SELECT
        COUNT(*) AS total_club_evaluado,
        SUM(CASE WHEN " . $isYesExpr("p.interesado_fondo") . " THEN 1 ELSE 0 END) AS interesados_fondo,
        SUM(CASE WHEN " . $isYesExpr("p.pertenece_fondo") . " THEN 1 ELSE 0 END) AS pertenecen_fondo,
        SUM(" . $pointsExpr('p.puntos_fondo') . ") AS puntos_fondo_total
      FROM {$tableClub} p
      {$whereClubYearAll}
    ");

    $totalesFondo = $q("
      SELECT
        COUNT(*) AS registros,
        SUM(" . $pointsExpr('f.cantidad') . ") AS total_cantidad,
        SUM(" . $numberExpr('f.valor') . ") AS total_valor,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(f.actor, ''))) = 'aliado' THEN " . $pointsExpr('f.cantidad') . " ELSE 0 END) AS puntos_aliado,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(f.actor, ''))) = 'aliado' THEN " . $numberExpr('f.valor') . " ELSE 0 END) AS valor_aliado,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(f.actor, ''))) = 'fundador' THEN " . $pointsExpr('f.cantidad') . " ELSE 0 END) AS puntos_fundador,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(f.actor, ''))) = 'fundador' THEN " . $numberExpr('f.valor') . " ELSE 0 END) AS valor_fundador
      FROM {$tableFondo} f
      {$whereFondo}
    ");

    $totalesHistorial = $q("
      SELECT
        COUNT(*) AS registros,
        SUM(" . $pointsExpr('h.cantidad') . ") AS total_cantidad,
        SUM(" . $pointsExpr('h.fondo') . ") AS total_fondo_empresa
      FROM {$tableHistorial} h
      {$whereHistorial}
    ");

    $dateExprClub = $clubDateExpr('p');
    $serieMensualMiembros = $q("
      SELECT
        MONTH(FROM_UNIXTIME({$dateExprClub})) AS month,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY month
      ORDER BY month ASC
    ");

    $serieAnualMiembros = $q("
      SELECT
        YEAR(FROM_UNIXTIME({$dateExprClub})) AS year,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubNoYear}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $serieMensualFondo = $q("
      SELECT
        MONTH(FROM_UNIXTIME(f.`fecha`)) AS month,
        COUNT(*) AS total_registros,
        SUM(" . $pointsExpr('f.cantidad') . ") AS total_cantidad,
        SUM(" . $numberExpr('f.valor') . ") AS total_valor
      FROM {$tableFondo} f
      {$whereFondo}
      GROUP BY month
      ORDER BY month ASC
    ");

    $serieMensualHistorial = $q("
      SELECT
        MONTH(FROM_UNIXTIME(h.`fecha`)) AS month,
        COUNT(*) AS total_registros,
        SUM(" . $pointsExpr('h.cantidad') . ") AS total_cantidad
      FROM {$tableHistorial} h
      {$whereHistorial}
      GROUP BY month
      ORDER BY month ASC
    ");

    $porMembresia = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.membresia), ''), 'Sin membresia') AS membresia,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(p.membresia, ''), 'Sin membresia')))
      ORDER BY total DESC
    ");

    $porSexo = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.sexo), ''), 'Sin dato') AS sexo,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(p.sexo, ''), 'Sin dato')))
      ORDER BY total DESC
    ");

    $porActivo = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.activo), ''), 'Sin dato') AS activo,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(p.activo, ''), 'Sin dato')))
      ORDER BY total DESC
    ");

    $porFuncionario = $q("
      SELECT
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS emp_key,
        MIN(COALESCE(f.nombre, 'Sin funcionario')) AS funcionario,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$joinFunc}
      {$whereClubYear}
      GROUP BY emp_key
      ORDER BY total DESC
    ");

    $porBarrio = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.barrio_residencia), ''), 'Sin dato') AS barrio,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(p.barrio_residencia, ''), 'Sin dato')))
      ORDER BY total DESC
    ");

    $porCopropiedad = $q("
      SELECT
        COALESCE(NULLIF(TRIM(p.nombre_copropiedad), ''), 'Sin dato') AS copropiedad,
        COUNT(*) AS total
      FROM {$tableClub} p
      {$whereClubYear}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(p.nombre_copropiedad, ''), 'Sin dato')))
      ORDER BY total DESC
    ");

    $porTipoPunto = $q("
      SELECT
        COALESCE(NULLIF(TRIM(h.tipo_punto), ''), 'Sin tipo') AS tipo_punto,
        COUNT(*) AS total_registros,
        SUM(" . $pointsExpr('h.cantidad') . ") AS total_cantidad
      FROM {$tableHistorial} h
      {$whereHistorial}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(h.tipo_punto, ''), 'Sin tipo')))
      ORDER BY total_registros DESC, total_cantidad DESC
    ");

    $porActorFondo = $q("
      SELECT
        COALESCE(NULLIF(TRIM(f.actor), ''), 'Sin actor') AS actor,
        COUNT(*) AS total_registros,
        SUM(" . $numberExpr('f.valor') . ") AS total_valor
      FROM {$tableFondo} f
      {$whereFondo}
      GROUP BY UPPER(TRIM(COALESCE(NULLIF(f.actor, ''), 'Sin actor')))
      ORDER BY total_valor DESC, total_registros DESC
    ");

    $puntosPasadosPorAliado = !$conSesion ? [] : $q("
      SELECT
        COALESCE(NULLIF(TRIM(f.nombre_aliado), ''), 'Sin aliado') AS aliado,
        COALESCE(NULLIF(TRIM(f.tarjeta_pph), ''), 'Sin tarjeta') AS tarjeta_pph,
        COUNT(*) AS registros,
        SUM(" . $pointsExpr('f.cantidad') . ") AS puntos_pasados,
        SUM(" . $numberExpr('f.valor') . ") AS valor_total
      FROM {$tableFondo} f
      {$whereFondo}
      AND LOWER(TRIM(COALESCE(f.actor, ''))) = 'aliado'
      GROUP BY
        UPPER(TRIM(COALESCE(NULLIF(f.nombre_aliado, ''), 'Sin aliado'))),
        TRIM(COALESCE(NULLIF(f.tarjeta_pph, ''), 'Sin tarjeta'))
      ORDER BY puntos_pasados DESC, valor_total DESC
    ");

    $aporteEmpresaPorHistorial = !$conSesion ? [] : $q("
      SELECT
        COALESCE(NULLIF(TRIM(h.nombre), ''), 'Sin aliado') AS aliado,
        COALESCE(NULLIF(TRIM(h.tarjeta_pph), ''), 'Sin tarjeta') AS tarjeta_pph,
        COUNT(*) AS registros,
        SUM(" . $pointsExpr('h.cantidad') . ") AS puntos_repartidos,
        SUM(" . $pointsExpr('h.fondo') . ") AS puntos_empresa_fondo
      FROM {$tableHistorial} h
      {$whereHistorial}
      GROUP BY
        UPPER(TRIM(COALESCE(NULLIF(h.nombre, ''), 'Sin aliado'))),
        TRIM(COALESCE(NULLIF(h.tarjeta_pph, ''), 'Sin tarjeta'))
      ORDER BY puntos_empresa_fondo DESC, puntos_repartidos DESC
    ");

    $miembrosRecientes = !$conSesion ? [] : $q("
      SELECT
        p._ID,
        p.nombre,
        p.documento,
        p.telefono,
        p.correo,
        p.membresia,
        p.barrio_residencia,
        p.municipio,
        p.id_empleado,
        COALESCE(f.nombre, '') AS empleado_nombre,
        FROM_UNIXTIME({$dateExprClub}) AS fecha_registro,
        p.puntos_fondo,
        p.interesado_fondo,
        p.pertenece_fondo,
        p.tiene_tarjeta,
        p.activo
      FROM {$tableClub} p
      {$joinFunc}
      {$whereClubYear}
      ORDER BY {$dateExprClub} DESC
      LIMIT 120
    ");

    $movimientosFondoRecientes = !$conSesion ? [] : $q("
      SELECT
        f._ID,
        FROM_UNIXTIME(f.fecha) AS fecha,
        f.cantidad,
        f.valor,
        f.actor,
        f.nombre_aliado,
        f.documento,
        f.telefono,
        f.tarjeta_pph
      FROM {$tableFondo} f
      {$whereFondo}
      ORDER BY f.fecha DESC
      LIMIT 120
    ");

    $historialReciente = !$conSesion ? [] : $q("
      SELECT
        h._ID,
        FROM_UNIXTIME(h.fecha) AS fecha,
        h.tipo_punto,
        h.cantidad,
        h.nombre,
        h.fondo,
        h.id_pph,
        h.tarjeta_pph
      FROM {$tableHistorial} h
      {$whereHistorial}
      ORDER BY h.fecha DESC
      LIMIT 120
    ");

    json([
      'year' => $year,
      'filters' => [
        'id_empleado' => $idEmp,
        'membresia' => $membresia,
        'activo' => $activo,
        'sexo' => $sexo,
        'barrio' => $barrio,
        'tiene_tarjeta' => $tieneTarjeta,
        'tipo_punto' => $tipoPunto,
        'search' => $search,
      ],
      'totales' => $totales[0] ?? [],
      'totales_resumen' => $totalesResumen[0] ?? [],
      'totales_fondo' => $totalesFondo[0] ?? [],
      'totales_historial' => $totalesHistorial[0] ?? [],
      'serie_mensual_miembros' => $serieMensualMiembros,
      'serie_anual_miembros' => $serieAnualMiembros,
      'serie_mensual_fondo' => $serieMensualFondo,
      'serie_mensual_historial' => $serieMensualHistorial,
      'por_membresia' => $porMembresia,
      'por_sexo' => $porSexo,
      'por_activo' => $porActivo,
      'por_funcionario' => $porFuncionario,
      'por_barrio' => $conSesion ? $porBarrio : ClubPphFicha::juntarPequenos($porBarrio, 'barrio'),
      'por_copropiedad' => $conSesion ? $porCopropiedad : ClubPphFicha::juntarPequenos($porCopropiedad, 'copropiedad'),
      'por_tipo_punto' => $porTipoPunto,
      'por_actor_fondo' => $porActorFondo,
      'puntos_pasados_por_aliado' => $puntosPasadosPorAliado,
      'aporte_empresa_por_historial' => $aporteEmpresaPorHistorial,
      'miembros_recientes' => $miembrosRecientes,
      'movimientos_fondo_recientes' => $movimientosFondoRecientes,
      'historial_reciente' => $historialReciente,
      'personas_nota' => $conSesion ? null : 'Las listas con datos de los aliados solo salen con una sesión de Reportes gerenciales.',
    ]);
  }
}

