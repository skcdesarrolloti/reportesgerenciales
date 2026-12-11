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
require_once __DIR__ . '/TicketsSla.php';

class ReporteActualizacionesTickets
{
  protected static $table = DB_PREFIX . 'jet_cct_tickets';

  public static function estadisticas()
  {
    $db   = db();
    $yearParam = param('year', null);
    $month = (int) param('month', 0);
    $yearStr = strtolower(trim((string) $yearParam));
    $useYear = true;
    if ($yearParam === null || $yearStr === '') {
      $year = (int) date('Y');
    } elseif ($yearStr === 'all' || (int) $yearStr <= 0) {
      $year = 0;
      $useYear = false;
    } else {
      $year = (int) $yearStr;
      if ($year <= 0) {
        $useYear = false;
      }
    }

    $estado    = clean_text(param('estado', ''));
    $tema      = clean_text(param('tema', ''));
    $estCom    = clean_text(param('estado_comercial', ''));
    $estAdm    = clean_text(param('estado_administrativo', ''));
    $idFunc    = clean_text(param('id_empleado', ''));
    $segState  = clean_text(param('seguimiento_state', ''));
    $encSeg    = clean_text(param('encargado_seg', ''));
    $antiguedad = param('antiguedad', 'all'); // dias minimos o "all"
    $departamento = clean_text(param('departamento', ''));

    $table = self::$table;

    $refFecha = "COALESCE(NULLIF(p.cct_modified,'0000-00-00 00:00:00'), p.cct_created)";

    $filtersBase = [];
    $filtersBase[] = "{$refFecha} IS NOT NULL";
    // Base: solo tickets activos (como el panel admin)
    $filtersBase[] = "p.estado IN ('Nuevo', 'En proceso')";

    $filtersYear = $filtersBase;
    if ($useYear) {
      $filtersYear[] = "YEAR({$refFecha}) = {$year}";
      if ($month >= 1 && $month <= 12) {
        $filtersYear[] = "MONTH({$refFecha}) = {$month}";
      }
    }
    $filtersAll = $filtersBase;

    $addEq = function ($col, $val) use (&$filtersYear, &$filtersAll, $db) {
      if ($val === null || $val === '') return;
      $esc = $db->real_escape_string($val);
      $filtersYear[] = "p.`{$col}` = '{$esc}'";
      $filtersAll[] = "p.`{$col}` = '{$esc}'";
    };

    $addEq('estado', $estado);
    $addEq('tema_ayuda', $tema);
    $addEq('estado_comercial', $estCom);
    $addEq('estado_administrativo', $estAdm);
    $addEq('id_empleado', $idFunc);

    if ($segState !== '') {
      if (strtolower($segState) === 'si') {
        $filtersYear[] = "p.tuvo_seguimiento = 'Si'";
        $filtersAll[] = "p.tuvo_seguimiento = 'Si'";
      } else {
        $filtersYear[] = "(p.tuvo_seguimiento IS NULL OR p.tuvo_seguimiento != 'Si')";
        $filtersAll[] = "(p.tuvo_seguimiento IS NULL OR p.tuvo_seguimiento != 'Si')";
      }
    }

    if ($encSeg !== '') {
      $esc = $db->real_escape_string($encSeg);
      $filtersYear[] = "p.id_encargado_seguimiento = '{$esc}'";
      $filtersAll[] = "p.id_encargado_seguimiento = '{$esc}'";
    }

    if ($departamento !== '') {
      $addEq('departamento', $departamento);
    }

    $hoy = time();
    if ($antiguedad !== 'all' && is_numeric($antiguedad) && (int)$antiguedad > 0) {
      // Filtrar tambien los agregados con el calendario real, no con TIMESTAMPDIFF.
      $dias = (int)$antiguedad;
      $candidateWhere = implode(' AND ', $filtersAll);
      $candidates = $db->query("SELECT p._ID, p.cct_modified, p.cct_created FROM {$table} p WHERE {$candidateWhere}");
      if (!$candidates) {
        json(["error" => true, "detail" => $db->error], 500);
        return;
      }
      $eligibleIds = [];
      while ($candidate = $candidates->fetch_assoc()) {
        if (TicketsSla::elapsedBusinessDays(TicketsSla::parseTicketAttentionTs($candidate), $hoy) >= $dias) {
          $eligibleIds[] = (int)$candidate['_ID'];
        }
      }
      $ageFilter = $eligibleIds ? 'p._ID IN (' . implode(',', $eligibleIds) . ')' : '1 = 0';
      $filtersYear[] = $ageFilter;
      $filtersAll[] = $ageFilter;
    }

    $whereYear = "WHERE " . implode(' AND ', $filtersYear);
    $whereAll = "WHERE " . implode(' AND ', $filtersAll);

    $joinFunc = "LEFT JOIN wp_jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";
    $joinEnc  = "LEFT JOIN wp_users u ON u.ID = p.id_encargado_seguimiento";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(["error" => true, "detail" => $db->error, "query" => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q("
      SELECT MONTH({$refFecha}) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ");

    // Regla heredada de este reporte: vencido con >=5 dias habiles; solo Nuevo/En proceso.
    $ticketsRaw = $q("
      SELECT 
        p._ID,
        p.id_ticket,
        p.cct_created,
        p.cct_modified,
        p.estado,
        p.id_empleado,
        p.nombre_empleado,
        p.departamento,
        COALESCE(f.nombre, p.nombre_empleado, p.id_empleado, 'Sin funcionario') AS funcionario_nombre
      FROM {$table} p
      {$joinFunc}
      {$whereYear}
    ");
    $al_dia = 0;
    $vencido = 0;
    $dias_vencido = 5; // Umbral independiente del SLA por tema: >=5 dias habiles.
    $resumen_empleados = [];
    $resumen_departamentos = [];
    foreach ($ticketsRaw as $row) {
      $fechaRef = TicketsSla::parseTicketAttentionTs($row);
      $dias = TicketsSla::elapsedBusinessDays($fechaRef, $hoy);
      $es_vencido = $dias >= $dias_vencido;
      if ($es_vencido) {
        $vencido++;
      } else {
        $al_dia++;
      }

      $funcionario_nombre = trim((string)($row['funcionario_nombre'] ?? ''));
      $funcionario_id = trim((string)($row['id_empleado'] ?? ''));
      if ($funcionario_nombre === '') {
        $funcionario_nombre = $funcionario_id !== '' ? $funcionario_id : 'Sin funcionario';
      }
      $func_key = strtoupper(trim($funcionario_nombre));
      if ($func_key === '') {
        $func_key = 'SIN_FUNCIONARIO';
      }
      if (!isset($resumen_empleados[$func_key])) {
        $resumen_empleados[$func_key] = [
          'funcionario_id' => $funcionario_id,
          'funcionario_nombre' => $funcionario_nombre,
          'al_dia' => 0,
          'vencido' => 0,
          'total' => 0,
        ];
      }
      $resumen_empleados[$func_key]['total']++;
      if ($es_vencido) {
        $resumen_empleados[$func_key]['vencido']++;
      } else {
        $resumen_empleados[$func_key]['al_dia']++;
      }

      $departamento_val = trim((string)($row['departamento'] ?? ''));
      if ($departamento_val === '') {
        $departamento_val = 'Sin departamento';
      }
      $dept_key = strtoupper(trim($departamento_val));
      if (!isset($resumen_departamentos[$dept_key])) {
        $resumen_departamentos[$dept_key] = [
          'departamento' => $departamento_val,
          'al_dia' => 0,
          'vencido' => 0,
          'total' => 0,
        ];
      }
      $resumen_departamentos[$dept_key]['total']++;
      if ($es_vencido) {
        $resumen_departamentos[$dept_key]['vencido']++;
      } else {
        $resumen_departamentos[$dept_key]['al_dia']++;
      }
    }
    $total_activos = $al_dia + $vencido;
    $porcentaje_al_dia = $total_activos > 0 ? round(($al_dia / $total_activos) * 100, 1) : 0;
    $porcentaje_vencido = $total_activos > 0 ? round(($vencido / $total_activos) * 100, 1) : 0;

    foreach ($resumen_empleados as $key => $emp) {
      $total = $emp['total'];
      $emp['porcentaje_cumple'] = $total > 0 ? round(($emp['al_dia'] / $total) * 100, 1) : 0;
      $emp['porcentaje_incumple'] = $total > 0 ? round(($emp['vencido'] / $total) * 100, 1) : 0;
      $resumen_empleados[$key] = $emp;
    }

    foreach ($resumen_departamentos as $key => $dep) {
      $total = $dep['total'];
      $dep['porcentaje_cumple'] = $total > 0 ? round(($dep['al_dia'] / $total) * 100, 1) : 0;
      $dep['porcentaje_incumple'] = $total > 0 ? round(($dep['vencido'] / $total) * 100, 1) : 0;
      $resumen_departamentos[$key] = $dep;
    }

    $resumen_empleados_arr = array_values($resumen_empleados);
    usort($resumen_empleados_arr, function ($a, $b) {
      return $b['total'] <=> $a['total'];
    });

    $resumen_departamentos_arr = array_values($resumen_departamentos);
    usort($resumen_departamentos_arr, function ($a, $b) {
      return $b['total'] <=> $a['total'];
    });

    $serieAnual = $q("
      SELECT YEAR({$refFecha}) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereAll}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $porEstado = $q("
      SELECT COALESCE(p.estado, 'Sin estado') AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.estado,'Sin estado')))
      ORDER BY total DESC
    ");

    $porTema = $q("
      SELECT COALESCE(p.tema_ayuda, 'Sin tema') AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.tema_ayuda,'Sin tema')))
      ORDER BY total DESC
    ");

    $porEstadoCom = $q("
      SELECT COALESCE(p.estado_comercial, 'Sin dato') AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.estado_comercial,'Sin dato')))
      ORDER BY total DESC
    ");

    $porEstadoAdm = $q("
      SELECT COALESCE(p.estado_administrativo, 'Sin dato') AS categoria, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.estado_administrativo,'Sin dato')))
      ORDER BY total DESC
    ");

    $porFuncionario = $q("
      SELECT 
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS func_key,
        MIN(COALESCE(f.nombre, 'Sin funcionario')) AS funcionario,
        COUNT(*) AS total
      FROM {$table} p
      {$joinFunc}
      {$whereYear}
      GROUP BY func_key
      ORDER BY total DESC
    ");

    $porSeguimiento = $q("
      SELECT 
        COALESCE(p.tuvo_seguimiento, 'No') AS categoria,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.tuvo_seguimiento,'No')))
      ORDER BY total DESC
    ");

    $porEncargado = $q("
      SELECT 
        UPPER(TRIM(COALESCE(u.display_name, 'Sin encargado'))) AS enc_key,
        MIN(COALESCE(u.display_name, 'Sin encargado')) AS encargado,
        MIN(u.ID) AS id_encargado,
        COUNT(*) AS total
      FROM {$table} p
      {$joinEnc}
      {$whereYear}
      GROUP BY enc_key
      ORDER BY total DESC
    ");

    $porTicket = $q("
      SELECT 
        COALESCE(p.id_ticket, 'Sin tarea o caso') AS id_ticket,
        COUNT(*) AS total,
        MAX(COALESCE(NULLIF(p.cct_modified,'0000-00-00 00:00:00'), p.cct_created)) AS ultima_fecha
      FROM {$table} p
      {$whereYear}
      GROUP BY id_ticket
      ORDER BY total DESC
    ");

    $antFilter = function ($row) use ($antiguedad, $hoy) {
      $fechaRef = TicketsSla::parseTicketAttentionTs($row);
      $dias = TicketsSla::elapsedBusinessDays($fechaRef, $hoy);
      $row['dias'] = $dias;
      if ($antiguedad === 'all') return $row;
      $min = (int) $antiguedad;
      return $dias >= $min ? $row : null;
    };

    $recientesRaw = $q("
      SELECT 
        p._ID,
        p.id_ticket,
        p.cct_created,
        p.cct_modified,
        p.nombre_empleado,
        p.departamento,
        p.estado,
        p.estado_comercial,
        p.estado_administrativo,
        p.tema_ayuda,
        p.tuvo_seguimiento,
        p.fecha_seguimiento,
        u.display_name AS encargado_nombre
      FROM {$table} p
      {$joinEnc}
      {$whereYear}
      ORDER BY p.cct_created DESC
      LIMIT 150
    ");

    $dropdownDepartamentos = $q("
      SELECT DISTINCT p.departamento AS departamento
      FROM {$table} p
      {$whereYear}
      AND p.departamento IS NOT NULL AND p.departamento <> ''
      ORDER BY p.departamento ASC
    ");

    $recientes = [];
    foreach ($recientesRaw as $row) {
      $enri = $antFilter($row);
      if ($enri !== null) {
        $recientes[] = $enri;
      }
    }

    usort($recientes, function ($a, $b) {
      return $b['cct_created'] <=> $a['cct_created'];
    });

    $totalYear = array_sum(array_column($serieMensual, 'total'));
    $yearOut = $useYear ? $year : null;

    json([
      "success"            => true,
      "year"               => $yearOut,
      "month"              => ($useYear && $month >= 1 && $month <= 12) ? $month : null,
      "total_year"         => $totalYear,
      "total_activos"      => $total_activos,
      "al_dia"             => $al_dia,
      "vencido"            => $vencido,
      "porcentaje_al_dia"  => $porcentaje_al_dia,
      "porcentaje_vencido" => $porcentaje_vencido,
      "serie_mensual"      => $serieMensual,
      "serie_anual"        => $serieAnual,
      "por_estado"         => $porEstado,
      "por_tema"           => $porTema,
      "por_estado_com"     => $porEstadoCom,
      "por_estado_adm"     => $porEstadoAdm,
      "por_funcionario"    => $porFuncionario,
      "por_seguimiento"    => $porSeguimiento,
      "por_encargado"      => $porEncargado,
      "por_ticket"         => $porTicket,
      "resumen_empleados"  => $resumen_empleados_arr,
      "resumen_departamentos" => $resumen_departamentos_arr,
      "dropdown_departamento" => $dropdownDepartamentos,
      "recientes"          => $recientes,
    ]);
  }
}
