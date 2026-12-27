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

class ReporteCotizaciones
{
  protected static $table = DB_PREFIX . 'jet_cct_cotizacion_inmuebles';
  protected static $tableEstudios = DB_PREFIX . 'jet_cct_estudios_aseguradoras';

  public static function estadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));
    $allYears = (int) param('all_years', 0) === 1;
    $idTicket = clean_text(param('id_ticket', null));
    $idEmp    = clean_text(param('id_empleado', null));
    $sucursal = clean_text(param('sucursal', null));
    $tipo = clean_text(param('tipo', null));

    $table   = self::$table;
    $dateCol = 'fecha';

    $filters = [];
    $filters[] = "{$dateCol} IS NOT NULL";
    if (!$allYears) {
      $filters[] = "YEAR(FROM_UNIXTIME({$dateCol})) = {$year}";
    }

    $addEq = function ($col, $val) use (&$filters, $db) {
      if ($val === null || $val === '') return;
      $esc = $db->real_escape_string($val);
      $filters[] = "p.`{$col}` = '{$esc}'";
    };

    $addEq('id_ticket', $idTicket);
    $addEq('id_empleado', $idEmp);
    $addEq('sucursal', $sucursal);
    $addEq('tipo', $tipo);

    $whereYear = "WHERE " . implode(' AND ', $filters);

    $joinFunc = "LEFT JOIN wp_jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(["error" => true, "detail" => $db->error, "query" => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $serieMensual = $q("
      SELECT MONTH(FROM_UNIXTIME({$dateCol})) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ");

    $serieAnual = $q("
      SELECT YEAR(FROM_UNIXTIME({$dateCol})) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ");

    $porFuncionario = $q("
      SELECT 
        UPPER(TRIM(COALESCE(f.nombre, p.id_empleado, 'Sin dato'))) AS emp_key,
        MIN(COALESCE(f.nombre, 'Sin funcionario')) AS funcionario,
        COUNT(*) AS total
      FROM {$table} p
      {$joinFunc}
      {$whereYear}
      GROUP BY emp_key
      ORDER BY total DESC
    ");

    $porSucursal = $q("
      SELECT 
        COALESCE(p.sucursal, 'Sin sucursal') AS sucursal,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.sucursal, 'Sin sucursal')))
      ORDER BY total DESC
    ");

    $porTipo = $q("
      SELECT 
        COALESCE(p.tipo, 'Sin tipo') AS tipo,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.tipo, 'Sin tipo')))
      ORDER BY total DESC
    ");

    // A quién se le cotizó, con su nombre, correo y celular: solo con una sesión de Reportes gerenciales. A los demás, totales.
    $conSesion = AccesoReportes::perfilDelPedido() !== null;
    $porDestinatario = !$conSesion ? [] : $q("
      SELECT 
        COALESCE(p.destinatario, 'Sin destinatario') AS destinatario,
        COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY UPPER(TRIM(COALESCE(p.destinatario, 'Sin destinatario')))
      ORDER BY total DESC
    ");

    $porTicket = $q("
      SELECT 
        COALESCE(p.id_ticket, 'Sin tarea') AS id_ticket,
        COUNT(*) AS total,
        MAX(FROM_UNIXTIME({$dateCol})) AS ultima_fecha
      FROM {$table} p
      {$whereYear}
      GROUP BY id_ticket
      ORDER BY total DESC
    ");

    $recientes = !$conSesion ? [] : $q("
      SELECT 
        p.id_ticket,
        p.fecha,
        FROM_UNIXTIME(p.fecha) AS fecha_iso,
        p.creador,
        p.destinatario,
        p.sucursal,
        p.tipo,
        p.email,
        p.celular,
        p.observaciones
      FROM {$table} p
      {$whereYear}
      ORDER BY p.fecha DESC
      LIMIT 100
    ");

    $rawCotizaciones = $q("
      SELECT 
        p.id_ticket,
        p.id_empleado,
        p.inmuebles,
        p.fecha
      FROM {$table} p
      {$whereYear}
    ");

    $parseInmuebles = function ($raw) {
      if ($raw === null) return [];
      $raw = trim((string) $raw);
      if ($raw === '') return [];
      $items = [];
      $un = @unserialize($raw);
      if (is_array($un)) {
        $items = $un;
      } else {
        $json = json_decode($raw, true);
        if (is_array($json)) {
          $items = $json;
        }
      }
      $flat = [];
      foreach ($items as $val) {
        if ($val === null) continue;
        $val = trim((string) $val);
        if ($val === '') continue;
        $flat[] = $val;
      }
      return array_values(array_unique($flat));
    };

    $totalCotizaciones = count($rawCotizaciones);
    $totalInmueblesRefs = 0;
    $cotizacionesCon3Plus = 0;
    $cotizacionesConInmuebles = 0;
    $inmueblesCount = [];
    $statsPorConsultor = [];
    $ticketsCotizaciones = [];
    $ticketsPorConsultor = [];
    $ticketsUnicosPorMes = [];
    $ticketsUnicosPorAno = [];

    foreach ($rawCotizaciones as $row) {
      $idEmpRow = (string) ($row['id_empleado'] ?? '');
      $idTicketRow = trim((string) ($row['id_ticket'] ?? ''));
      $fechaRow = (int) ($row['fecha'] ?? 0);
      if ($idTicketRow !== '') {
        $ticketsCotizaciones[$idTicketRow] = true;
        if (!isset($ticketsPorConsultor[$idEmpRow])) {
          $ticketsPorConsultor[$idEmpRow] = [];
        }
        $ticketsPorConsultor[$idEmpRow][$idTicketRow] = true;

        if ($fechaRow > 0) {
          $monthKey = (int) date('n', $fechaRow);
          $yearKey = (int) date('Y', $fechaRow);
          if (!isset($ticketsUnicosPorMes[$monthKey])) {
            $ticketsUnicosPorMes[$monthKey] = [];
          }
          if (!isset($ticketsUnicosPorAno[$yearKey])) {
            $ticketsUnicosPorAno[$yearKey] = [];
          }
          $ticketsUnicosPorMes[$monthKey][$idTicketRow] = true;
          $ticketsUnicosPorAno[$yearKey][$idTicketRow] = true;
        }
      }

      $inmuebles = $parseInmuebles($row['inmuebles'] ?? null);
      $countInmuebles = count($inmuebles);

      if ($countInmuebles > 0) {
        $cotizacionesConInmuebles++;
      }

      $totalInmueblesRefs += $countInmuebles;
      if ($countInmuebles >= 3) {
        $cotizacionesCon3Plus++;
      }

      foreach ($inmuebles as $idInmueble) {
        if (!isset($inmueblesCount[$idInmueble])) {
          $inmueblesCount[$idInmueble] = 0;
        }
        $inmueblesCount[$idInmueble]++;
      }

      if (!isset($statsPorConsultor[$idEmpRow])) {
        $statsPorConsultor[$idEmpRow] = [
          'id_empleado' => $idEmpRow,
          'total_cotizaciones' => 0,
          'total_inmuebles' => 0,
          'cotizaciones_3_plus' => 0,
        ];
      }

      $statsPorConsultor[$idEmpRow]['total_cotizaciones']++;
      $statsPorConsultor[$idEmpRow]['total_inmuebles'] += $countInmuebles;
      if ($countInmuebles >= 3) {
        $statsPorConsultor[$idEmpRow]['cotizaciones_3_plus']++;
      }
    }

    $inmueblesRepetidos = [];
    foreach ($inmueblesCount as $idInmueble => $count) {
      if ($count > 1) {
        $inmueblesRepetidos[] = [
          'id_inmueble' => $idInmueble,
          'total_cotizaciones' => $count,
        ];
      }
    }
    usort($inmueblesRepetidos, function ($a, $b) {
      return $b['total_cotizaciones'] <=> $a['total_cotizaciones'];
    });

    $idsEmp = array_keys($statsPorConsultor);
    $nombresEmp = [];
    if (count($idsEmp) > 0) {
      $idsEsc = array_map(function ($id) use ($db) {
        return "'" . $db->real_escape_string($id) . "'";
      }, $idsEmp);
      $resEmp = $q("
        SELECT id_empleado, nombre
        FROM wp_jet_cct_funcionarios
        WHERE id_empleado IN (" . implode(',', $idsEsc) . ")
      ");
      foreach ($resEmp as $row) {
        $nombresEmp[$row['id_empleado']] = $row['nombre'];
      }
    }

    $statsConsultorFinal = [];
    foreach ($statsPorConsultor as $idEmpRow => $stat) {
      $totalCot = (int) $stat['total_cotizaciones'];
      $totalInm = (int) $stat['total_inmuebles'];
      $cot3 = (int) $stat['cotizaciones_3_plus'];
      $avgInm = $totalCot > 0 ? round($totalInm / $totalCot, 2) : 0;
      $pctCumpl = $totalCot > 0 ? round(($cot3 / $totalCot) * 100, 2) : 0;

      $statsConsultorFinal[] = [
        'id_empleado' => $idEmpRow,
        'consultor' => $nombresEmp[$idEmpRow] ?? ($idEmpRow !== '' ? $idEmpRow : 'Sin dato'),
        'total_cotizaciones' => $totalCot,
        'total_inmuebles' => $totalInm,
        'avg_inmuebles_por_cotizacion' => $avgInm,
        'cotizaciones_3_plus' => $cot3,
        'pct_cumplimiento' => $pctCumpl,
      ];
    }
    usort($statsConsultorFinal, function ($a, $b) {
      return $b['total_cotizaciones'] <=> $a['total_cotizaciones'];
    });

    ksort($ticketsUnicosPorMes);
    $serieMensualTicketsUnicos = [];
    foreach ($ticketsUnicosPorMes as $month => $ticketsSet) {
      $serieMensualTicketsUnicos[] = [
        'month' => (int) $month,
        'total' => count($ticketsSet),
      ];
    }

    ksort($ticketsUnicosPorAno);
    $serieAnualTicketsUnicos = [];
    foreach ($ticketsUnicosPorAno as $yearKey => $ticketsSet) {
      $serieAnualTicketsUnicos[] = [
        'year' => (int) $yearKey,
        'total' => count($ticketsSet),
      ];
    }

    $ticketsList = array_keys($ticketsCotizaciones);
    $estudiosTotal = 0;
    $estudiosAprobadosTotal = 0;
    $ticketsConEstudio = [];
    $ticketsConEstudioAprobado = [];
    $estudiosPorTicket = [];
    $estudiosAprobadosPorTicket = [];
    if (count($ticketsList) > 0) {
      $chunks = array_chunk($ticketsList, 500);
      foreach ($chunks as $chunk) {
        $idsEsc = array_map(function ($id) use ($db) {
          return "'" . $db->real_escape_string($id) . "'";
        }, $chunk);
        $resEst = $q("
          SELECT
            id_ticket,
            COUNT(*) AS total,
            SUM(CASE WHEN UPPER(TRIM(estado)) = 'APROBADO' THEN 1 ELSE 0 END) AS aprobados
          FROM " . self::$tableEstudios . "
          WHERE id_ticket IN (" . implode(',', $idsEsc) . ")
          GROUP BY id_ticket
        ");
        foreach ($resEst as $row) {
          $countEst = (int) $row['total'];
          $countAprob = (int) $row['aprobados'];
          $estudiosTotal += $countEst;
          $estudiosAprobadosTotal += $countAprob;
          $ticketId = (string) $row['id_ticket'];
          if ($ticketId !== '') {
            $ticketsConEstudio[$ticketId] = true;
            $estudiosPorTicket[$ticketId] = $countEst;
            $estudiosAprobadosPorTicket[$ticketId] = $countAprob;
            if ($countAprob > 0) {
              $ticketsConEstudioAprobado[$ticketId] = true;
            }
          }
        }
      }
    }

    $estudiosPorConsultor = [];
    foreach ($ticketsPorConsultor as $idEmpRow => $ticketsSet) {
      $ticketsCot = array_keys($ticketsSet);
      $ticketsCotTotal = count($ticketsCot);
      $ticketsConEst = 0;
      $ticketsConEstAprob = 0;
      $estudiosSum = 0;
      $estudiosAprobSum = 0;

      foreach ($ticketsCot as $ticketId) {
        if (isset($ticketsConEstudio[$ticketId])) {
          $ticketsConEst++;
          $estudiosSum += (int) ($estudiosPorTicket[$ticketId] ?? 0);
        }
        if (isset($ticketsConEstudioAprobado[$ticketId])) {
          $ticketsConEstAprob++;
          $estudiosAprobSum += (int) ($estudiosAprobadosPorTicket[$ticketId] ?? 0);
        }
      }

      $estudiosPorConsultor[] = [
        'id_empleado' => $idEmpRow,
        'consultor' => $nombresEmp[$idEmpRow] ?? ($idEmpRow !== '' ? $idEmpRow : 'Sin dato'),
        'tickets_cotizaciones' => $ticketsCotTotal,
        'tickets_con_estudio' => $ticketsConEst,
        'tickets_con_estudio_aprobado' => $ticketsConEstAprob,
        'estudios_total' => $estudiosSum,
        'estudios_aprobados_total' => $estudiosAprobSum,
        'efectividad_tickets_pct' => $ticketsCotTotal > 0
          ? round(($ticketsConEst / $ticketsCotTotal) * 100, 2)
          : 0,
        'efectividad_aprobado_pct' => $ticketsCotTotal > 0
          ? round(($ticketsConEstAprob / $ticketsCotTotal) * 100, 2)
          : 0,
      ];
    }
    usort($estudiosPorConsultor, function ($a, $b) {
      return $b['tickets_cotizaciones'] <=> $a['tickets_cotizaciones'];
    });

    $ticketsCotizacionesTotal = count($ticketsList);
    $ticketsConEstudioTotal = count($ticketsConEstudio);
    $ticketsConEstudioAprobadoTotal = count($ticketsConEstudioAprobado);
    $efectividadTickets = $ticketsCotizacionesTotal > 0
      ? round(($ticketsConEstudioTotal / $ticketsCotizacionesTotal) * 100, 2)
      : 0;
    $efectividadAprobado = $ticketsCotizacionesTotal > 0
      ? round(($ticketsConEstudioAprobadoTotal / $ticketsCotizacionesTotal) * 100, 2)
      : 0;

    $avgInmueblesGlobal = $totalCotizaciones > 0
      ? round($totalInmueblesRefs / $totalCotizaciones, 2)
      : 0;
    $pctCumplGlobal = $totalCotizaciones > 0
      ? round(($cotizacionesCon3Plus / $totalCotizaciones) * 100, 2)
      : 0;

    $totalYear = array_sum(array_column($serieMensual, 'total'));
    $ticketsUnicosYear = $ticketsCotizacionesTotal;

    json([
      "success"          => true,
      "year"             => $year,
      "total_year"       => $totalYear,
      "tickets_unicos_year" => $ticketsUnicosYear,
      "total_cotizaciones" => $totalCotizaciones,
      "serie_mensual"    => $serieMensual,
      "serie_mensual_tickets_unicos" => $serieMensualTicketsUnicos,
      "serie_anual"      => $serieAnual,
      "serie_anual_tickets_unicos" => $serieAnualTicketsUnicos,
      "por_funcionario"  => $porFuncionario,
      "por_sucursal"     => $porSucursal,
      "por_tipo"         => $porTipo,
      "por_destinatario" => $porDestinatario,
      "por_ticket"       => $porTicket,
      "recientes"        => $recientes,
      "personas_nota" => $conSesion ? null : 'Los destinatarios solo salen con una sesión de Reportes gerenciales.',
      "inmuebles_stats"   => [
        "total_inmuebles_refs" => $totalInmueblesRefs,
        "avg_inmuebles_por_cotizacion" => $avgInmueblesGlobal,
        "cotizaciones_3_plus" => $cotizacionesCon3Plus,
        "pct_cumplimiento" => $pctCumplGlobal,
        "inmuebles_con_mas_de_una_cotizacion" => count($inmueblesRepetidos),
        "inmuebles_repetidos" => $inmueblesRepetidos,
      ],
      "inmuebles_por_consultor" => $statsConsultorFinal,
      "estudios_por_consultor" => $estudiosPorConsultor,
      "estudios_stats" => [
        "tickets_cotizaciones" => $ticketsCotizacionesTotal,
        "tickets_con_estudio" => $ticketsConEstudioTotal,
        "tickets_con_estudio_aprobado" => $ticketsConEstudioAprobadoTotal,
        "estudios_total" => $estudiosTotal,
        "estudios_aprobados_total" => $estudiosAprobadosTotal,
        "efectividad_tickets_pct" => $efectividadTickets,
        "efectividad_aprobado_pct" => $efectividadAprobado,
      ],
    ]);
  }
}
