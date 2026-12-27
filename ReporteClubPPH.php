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
require_once __DIR__ . '/ClubPphFicha.php';
require_once __DIR__ . '/ClubPphPiloto.php';

class ReporteClubPPH
{
  protected static $table = DB_PREFIX . 'jet_cct_club_pph';

  public static function estadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));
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

    $idEmp        = clean_text(param('id_empleado', null));
    $membresia    = clean_text(param('membresia', null));
    $activo       = clean_text(param('activo', null));
    $sexo         = clean_text(param('sexo', null));
    $barrio       = clean_text(param('barrio', null));
    $tieneTarjeta = clean_text(param('tiene_tarjeta', null));
    $search       = clean_text(param('search', param('q', null)));

    $table = self::$table;
    $dateCol = 'fecha';

    $filters = [];
    $filters[] = "p.`{$dateCol}` IS NOT NULL AND p.`{$dateCol}` > 0";
    $filters[] = "YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) = {$year}";
    if ($monthFrom !== null && $monthTo !== null) {
      $filters[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null) {
      $filters[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) = {$month}";
    }

    $addEq = function ($col, $val) use (&$filters, $db) {
      if ($val === null || $val === '') return;
      $esc = $db->real_escape_string($val);
      $filters[] = "p.`{$col}` = '{$esc}'";
    };

    $addEq('id_empleado', $idEmp);
    $addEq('membresia', $membresia);
    $addEq('activo', $activo);
    $addEq('sexo', $sexo);
    $addEq('barrio_residencia', $barrio);
    $addEq('tiene_tarjeta', $tieneTarjeta);

    // Buscar por nombre, teléfono o correo permitiría saber si alguien está en el Club.
    $conSesion = AccesoReportes::perfilDelPedido() !== null;
    if ($search !== null && $search !== '' && !$conSesion) {
      json(['success' => false, 'error' => true, 'message' => 'search busca datos personales: pide una sesión de Reportes gerenciales. Para buscar un conjunto o un barrio use texto.'], 403);
    }
    if ($search !== null && $search !== '') {
      $esc = $db->real_escape_string($search);
      $filters[] = "(p.`nombre` LIKE '%{$esc}%' OR p.`telefono` LIKE '%{$esc}%' OR p.`correo` LIKE '%{$esc}%')";
    }

    $where = $filters ? "WHERE " . implode(' AND ', $filters) : '';
    $whereNotNullParts = ["p.`{$dateCol}` IS NOT NULL AND p.`{$dateCol}` > 0"];
    if ($monthFrom !== null && $monthTo !== null) {
      $whereNotNullParts[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null) {
      $whereNotNullParts[] = "MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) = {$month}";
    }
    $whereNotNull = "WHERE " . implode(' AND ', $whereNotNullParts);

    $joinFunc = "LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";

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

    // fue_referido = el afiliado FUE referido por otro afiliado (cómo llegó al club).
    // total_referidos = inmuebles que el afiliado ha referido: «refieren» = afiliados con al menos uno.
    // inactivos = afiliados que no están activos (activo distinto de «Si»): esfuerzo de afiliación perdido (Eficiencia).
    $refExpr = "CASE WHEN p.total_referidos REGEXP '^[0-9]+' THEN CAST(p.total_referidos AS UNSIGNED) ELSE 0 END";
    $selectPph = "
        COUNT(*) AS total,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.tiene_tarjeta, ''))) = 'si' THEN 1 ELSE 0 END) AS con_tarjeta,
        SUM(CASE WHEN ({$refExpr}) > 0 THEN 1 ELSE 0 END) AS refieren,
        SUM({$refExpr}) AS inmuebles_referidos,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.fue_referido, ''))) = 'si' THEN 1 ELSE 0 END) AS fueron_referidos,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.activo, ''))) = 'si' THEN 0 ELSE 1 END) AS inactivos";
    $totales = $q("
      SELECT
        {$selectPph},
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.activo, ''))) = 'si' THEN 1 ELSE 0 END) AS activos,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(p.fue_referido, ''))) = 'si' THEN 1 ELSE 0 END) AS referidos,
        SUM(CASE WHEN p.total_puntos REGEXP '^[0-9]+' THEN CAST(p.total_puntos AS UNSIGNED) ELSE 0 END) AS puntos
      FROM {$table} p
      {$where}
    ");

    $serieMensual = $q("
      SELECT MONTH(FROM_UNIXTIME(p.`{$dateCol}`)) AS month, {$selectPph}
      FROM {$table} p
      {$where}
      GROUP BY month
      ORDER BY month ASC
    ");

    // Captaciones de inmuebles con procedencia «Club PPH» (fecha de publicación en el periodo).
    // La procedencia es un texto del inmueble: no dice qué afiliado lo refirió, así que no se puede
    // atribuir a un afiliado. Si la tabla o la columna no existen, queda en null.
    $captacionesPph = null;
    $tablaInm = DB_PREFIX . 'jet_cct_inmuebles';
    $colsInm = [];
    if ($rsCols = $db->query("SHOW COLUMNS FROM `{$tablaInm}`")) {
      while ($c = $rsCols->fetch_assoc()) $colsInm[] = $c['Field'];
    }
    if (in_array('procedencia', $colsInm, true) && in_array('fecha_publicacion', $colsInm, true)) {
      $fInm = [
        "i.fecha_publicacion IS NOT NULL AND i.fecha_publicacion > 0",
        "YEAR(FROM_UNIXTIME(i.fecha_publicacion)) = {$year}",
        "LOWER(COALESCE(i.procedencia, '')) LIKE '%pph%'",
      ];
      if ($monthFrom !== null && $monthTo !== null) {
        $fInm[] = "MONTH(FROM_UNIXTIME(i.fecha_publicacion)) BETWEEN {$monthFrom} AND {$monthTo}";
      } elseif ($month !== null) {
        $fInm[] = "MONTH(FROM_UNIXTIME(i.fecha_publicacion)) = {$month}";
      }
      if (in_array('tipo_captacion', $colsInm, true)) {
        $fInm[] = "UPPER(TRIM(COALESCE(i.tipo_captacion, ''))) = 'NUEVA'";
      }
      if ($idEmp !== null && $idEmp !== '' && in_array('id_funcionario', $colsInm, true)) {
        $fInm[] = "i.id_funcionario = '" . $db->real_escape_string($idEmp) . "'";
      }
      $resInm = $db->query("
        SELECT MONTH(FROM_UNIXTIME(i.fecha_publicacion)) AS month, COUNT(*) AS total
        FROM {$tablaInm} i
        WHERE " . implode(' AND ', $fInm) . "
        GROUP BY month
        ORDER BY month ASC
      ");
      if ($resInm) {
        $serieInm = fetch_all_assoc($resInm);
        $captacionesPph = [
          "total" => array_sum(array_map('intval', array_column($serieInm, 'total'))),
          "serie_mensual" => $serieInm,
        ];
      }
    }

    $serieAnual = $q("
      SELECT YEAR(FROM_UNIXTIME(p.`{$dateCol}`)) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereNotNull}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $porMembresia = $q("
      SELECT 
        COALESCE(p.membresia, 'Sin membresia') AS membresia,
        COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(p.membresia, 'Sin membresia')))
      ORDER BY total DESC
    ");

    $porSexo = $q("
      SELECT 
        COALESCE(p.sexo, 'Sin dato') AS sexo,
        COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(p.sexo, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porActivo = $q("
      SELECT 
        COALESCE(p.activo, 'Sin dato') AS activo,
        COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(p.activo, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porFuncionario = $q("
      SELECT 
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS emp_key,
        MIN(COALESCE(f.nombre, 'Sin funcionario')) AS funcionario,
        MIN(NULLIF(TRIM(p.id_empleado), '')) AS id_empleado,
        {$selectPph}
      FROM {$table} p
      {$joinFunc}
      {$where}
      GROUP BY emp_key
      ORDER BY total DESC
    ");

    $porBarrio = $q("
      SELECT 
        COALESCE(p.barrio_residencia, 'Sin dato') AS barrio,
        COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(p.barrio_residencia, 'Sin dato')))
      ORDER BY total DESC
    ");

    $porCopropiedad = $q("
      SELECT 
        COALESCE(p.nombre_copropiedad, 'Sin dato') AS copropiedad,
        COUNT(*) AS total
      FROM {$table} p
      {$where}
      GROUP BY UPPER(TRIM(COALESCE(p.nombre_copropiedad, 'Sin dato')))
      ORDER BY total DESC
    ");

    // Miembros con nombre y teléfono: solo a un funcionario con sesión de Reportes. A los otros sistemas, solo totales.
    $recientes = !$conSesion ? [] : $q("
      SELECT 
        p._ID,
        p.nombre,
        p.telefono,
        p.correo,
        p.membresia,
        p.barrio_residencia,
        p.municipio,
        p.id_empleado,
        COALESCE(f.nombre, '') AS empleado_nombre,
        FROM_UNIXTIME(p.`{$dateCol}`) AS fecha,
        p.total_puntos,
        p.total_referidos,
        p.tiene_tarjeta,
        p.activo,
        p.zona
      FROM {$table} p
      {$joinFunc}
      {$where}
      ORDER BY p.`{$dateCol}` DESC
      LIMIT 120
    ");

    json([
      // Gestión Financiera solo acepta respuestas con success (ReportesApi::valid).
      "success"          => true,
      "error"            => false,
      "year"             => $year,
      "filters"          => [
        "id_empleado"   => $idEmp,
        "membresia"     => $membresia,
        "activo"        => $activo,
        "sexo"          => $sexo,
        "barrio"        => $barrio,
        "tiene_tarjeta" => $tieneTarjeta,
        "search"        => $search,
      ],
      "totales"          => $totales[0] ?? [],
      "serie_mensual"    => $serieMensual,
      "serie_anual"      => $serieAnual,
      "por_membresia"    => $porMembresia,
      "por_sexo"         => $porSexo,
      "por_activo"       => $porActivo,
      "por_funcionario"  => $porFuncionario,
      "por_barrio"       => $conSesion ? $porBarrio : ClubPphFicha::juntarPequenos($porBarrio, 'barrio'),
      "por_copropiedad"  => $conSesion ? $porCopropiedad : ClubPphFicha::juntarPequenos($porCopropiedad, 'copropiedad'),
      "recientes"        => $recientes,
      "recientes_nota"   => $conSesion ? null : 'Los miembros con nombre solo salen con una sesión de Reportes gerenciales.',
      "captaciones_pph"  => $captacionesPph,
    ] + ClubPphFicha::deLaRuta($db, [
      'texto' => param('texto', ''), 'barrio_id' => param('barrio_id', ''), 'territorio' => param('territorio', ''),
      'cargo' => param('cargo', ''), 'activo' => param('padron_activo', ''), 'alta_hasta' => param('alta_hasta', ''),
    ]) + ['piloto' => ClubPphPiloto::deLaRuta($db, $conSesion)]);
  }
}
