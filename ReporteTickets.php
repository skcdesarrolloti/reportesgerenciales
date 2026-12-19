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
require_once __DIR__ . '/MotivosEstudio.php';

class ReporteTickets
{
  protected static function cfg()
  {
    return [
      'table_full'  => DB_PREFIX . 'jet_cct_tickets',
      'date_col'    => 'fecha',
      'id_field'    => 'id_empleado',
      'func_field'  => 'nombre_empleado',
      'estado'      => 'estado',
      'departamento' => 'departamento',
      'medio'       => 'medio',
      'tema'        => 'tema_ayuda',
      'sucursal'    => 'sucursal',
    ];
  }

  protected static function hasColumn($db, $table, $column)
  {
    $tableEsc = str_replace('`', '``', (string)$table);
    $colEsc = $db->real_escape_string((string)$column);
    $res = $db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$colEsc}'");
    return $res && $res->num_rows > 0;
  }

  protected static function ticketEstadoComercialOptions()
  {
    return [
      'Aplazado',
      'Por publicar',
      'Captado',
      'Recaptado',
      'Contactado',
      'Desistido',
      'En busqueda',
      'En cierre',
      'En estudio',
      'Entregado',
      'Nuevo',
      'Postergado',
      'Prospectado',
      'Rechazado',
      'Trasladado',
      'Mostrando',
      'En ruta',
      'Retocando',
      'Finalizado',
      'Duplicado',
      'Aprobado',
      'En actividad comercial',
      'Pendiente colocar aviso',
    ];
  }

  protected static function ticketEstadoAdministrativoOptions()
  {
    return [
      'Nuevo',
      'Por inspecccionar',
      'Inspeccionado',
      'Cotizado',
      'En ejecucion',
      'Finalizado',
      'Trasladado',
      'Entregado',
      'Recibido',
      'Desistido',
    ];
  }

  public static function cerrarTicket()
  {
    $db = db();
    $cfg = self::cfg();
    $table = $cfg['table_full'];

    $ticketId = clean_text(param('_ID', null));
    if ($ticketId === null || $ticketId === '') {
      $ticketId = clean_text(param('id_ticket', null));
    }
    if ($ticketId === null || $ticketId === '') {
      $ticketId = clean_text(param('ticket_id', null));
    }
    if ($ticketId === null || $ticketId === '') {
      $ticketId = clean_text(param('id', null));
    }
    $estadoComercial = clean_text(param('estado_comercial', null));
    $estadoAdministrativo = clean_text(param('estado_administrativo', null));

    if ($ticketId === null || $ticketId === '') {
      json(['success' => false, 'message' => 'Falta identificador del ticket (_ID o id_ticket).'], 400);
    }
    if (!in_array($estadoComercial, self::ticketEstadoComercialOptions(), true)) {
      json(['success' => false, 'message' => 'estado_comercial no es valido.'], 400);
    }
    if (!in_array($estadoAdministrativo, self::ticketEstadoAdministrativoOptions(), true)) {
      json(['success' => false, 'message' => 'estado_administrativo no es valido.'], 400);
    }

    $setParts = [
      "estado = 'Cerrado'",
      "estado_comercial = '" . $db->real_escape_string($estadoComercial) . "'",
      "estado_administrativo = '" . $db->real_escape_string($estadoAdministrativo) . "'",
    ];
    if (self::hasColumn($db, $table, 'cct_modified')) {
      $setParts[] = "cct_modified = '" . $db->real_escape_string(date('Y-m-d H:i:s')) . "'";
    }
    if (self::hasColumn($db, $table, 'fecha_actualizacion')) {
      $setParts[] = "fecha_actualizacion = " . time();
    }

    $ticketEsc = $db->real_escape_string($ticketId);
    $where = "(_ID = '{$ticketEsc}' OR id_ticket = '{$ticketEsc}')";
    $exists = $db->query("SELECT _ID, id_ticket FROM {$table} WHERE {$where} LIMIT 1");
    if (!$exists || $exists->num_rows === 0) {
      json(['success' => false, 'message' => 'No se encontro el ticket indicado.'], 404);
    }
    $found = $exists->fetch_assoc();
    $idEsc = $db->real_escape_string((string)($found['_ID'] ?? ''));
    if ($idEsc === '') {
      json(['success' => false, 'message' => 'No se pudo identificar el ticket.'], 500);
    }

    $sql = "UPDATE {$table} SET " . implode(', ', $setParts) . " WHERE _ID = '{$idEsc}' LIMIT 1";
    if (!$db->query($sql)) {
      json(['success' => false, 'message' => 'No se pudo cerrar el ticket.', 'error' => $db->error], 500);
    }

    $res = $db->query("
      SELECT _ID, id_ticket, estado, estado_comercial, estado_administrativo, fecha_actualizacion, cct_modified
      FROM {$table}
      WHERE _ID = '{$idEsc}'
      LIMIT 1
    ");

    json([
      'success' => true,
      'message' => 'Ticket cerrado correctamente.',
      'ticket' => $res && $res->num_rows ? $res->fetch_assoc() : [
        '_ID' => $found['_ID'],
        'id_ticket' => $found['id_ticket'] ?? $ticketId,
        'estado' => 'Cerrado',
        'estado_comercial' => $estadoComercial,
        'estado_administrativo' => $estadoAdministrativo,
      ],
    ]);
  }

  protected static function buildDateExprSql($col)
  {
    return "CASE
      WHEN {$col} REGEXP '^[0-9]+$' AND CAST({$col} AS UNSIGNED) > 0
        THEN FROM_UNIXTIME(
          CASE
            WHEN CAST({$col} AS UNSIGNED) >= 1000000000000
              THEN CAST({$col} AS UNSIGNED) / 1000
            ELSE CAST({$col} AS UNSIGNED)
          END
        )
      ELSE NULLIF({$col}, '0000-00-00 00:00:00')
    END";
  }

  public static function estadisticas()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));
    $monthParam = param('month', null);
    if ($monthParam !== null && $monthParam !== '' && (int) $monthParam > 0) {
      $month = max(1, min(12, (int) $monthParam));
    } else {
      $month = null;
    }
    // Soporte de rango de meses (para "Acumulado del año" y "Año anterior")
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
    // Si viene month_from/month_to, ignoramos el month único
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }
    $idEmp = param('id_empleado', null);
    $estado = param('estado', null);
    $estados = param('estados', null); // CSV opcional para incluir estados especificos
    $departamentos = param('departamentos', null); // CSV opcional para filtrar varios deptos
    $departamento = param('departamento', null);
    $departamentosCsv = param('departamentos', null);
    $medio = param('medio', null);
    $tema = param('tema', null);
    $temas = param('temas', null); // CSV opcional para filtrar multiples temas_ayuda
    $estadoCom = param('estado_comercial', null);
    $estadoAdm = param('estado_administrativo', null);
    $creadorPor = param('creador_por', null);
    $creadoresPor = param('creadores_por', null); // CSV: Arrendatario,Propietario,Cliente,Copropiedad
    $excludeTemas = param('exclude_temas', null); // CSV de temas a excluir
    $includeCumpl = (int) param('include_cumplimiento', 0) === 1;
    $cumplAllYears = (int) param('cumplimiento_all_years', 0) === 1;
    $cumplLimit = (int) param('cumplimiento_limit', 200);
    if ($cumplLimit <= 0) {
      $cumplLimit = 200;
    }
    if ($cumplLimit > 500) {
      $cumplLimit = 500;
    }

    $cfg = self::cfg();
    $table = $cfg['table_full'];
    $dateCol = $cfg['date_col'];
    $idField = $cfg['id_field'];
    $funcFld = $cfg['func_field'];
    $hasCreadorPor = self::hasColumn($db, $table, 'creador_por');
    $estadosList = [];
    if ($estados !== null && $estados !== '') {
      $estadosList = array_values(array_filter(array_map('trim', explode(',', (string)$estados))));
    }
    $creadoresPorList = [];
    if ($creadoresPor !== null && $creadoresPor !== '') {
      $creadoresPorList = array_values(array_filter(array_map('trim', explode(',', (string)$creadoresPor))));
    }
    $temasList = [];
    if ($temas !== null && $temas !== '') {
      $temasList = array_values(array_filter(array_map('trim', explode(',', (string)$temas))));
    }
    $normalizarTema = function ($text) {
      $v = trim((string)$text);
      if ($v === '') return '';
      if (function_exists('mb_strtolower')) {
        $v = mb_strtolower($v, 'UTF-8');
      } else {
        $v = strtolower($v);
      }
      $v = strtr($v, [
        'á' => 'a',
        'é' => 'e',
        'í' => 'i',
        'ó' => 'o',
        'ú' => 'u',
        'ä' => 'a',
        'ë' => 'e',
        'ï' => 'i',
        'ö' => 'o',
        'ü' => 'u',
        'ñ' => 'n',
      ]);
      $v = preg_replace('/\s+/', ' ', $v);
      return trim((string)$v);
    };
    $expandirTemaAliases = function ($tema) use ($normalizarTema) {
      $norm = $normalizarTema($tema);
      $aliases = [];
      $add = function ($value) use (&$aliases) {
        $vv = trim((string)$value);
        if ($vv !== '') $aliases[] = $vv;
      };
      switch ($norm) {
        case 'entrega de inmuebles':
        case 'entrega de inmueble':
        case 'entrega inmueble':
        case 'entrega inmuebles':
        case 'entregas de inmuebles':
        case 'entregas de inmueble':
        case 'entregas inmueble':
          $add('Entrega de inmuebles');
          $add('Entrega de inmueble');
          $add('Entrega inmueble');
          $add('Entrega inmuebles');
          $add('Entregas de inmuebles');
          $add('Entregas de inmueble');
          $add('Entregas inmueble');
          break;
        case 'recibo de inmuebles':
        case 'recibo de inmueble':
        case 'recibo inmueble':
        case 'recibo inmuebles':
        case 'recibos de inmuebles':
        case 'recibos de inmueble':
        case 'recibos inmueble':
          $add('Recibo de inmuebles');
          $add('Recibo de inmueble');
          $add('Recibo inmueble');
          $add('Recibo inmuebles');
          $add('Recibos de inmuebles');
          $add('Recibos de inmueble');
          $add('Recibos inmueble');
          break;
        case 'revision preventiva':
        case 'revisiones preventivas':
        case 'revisiones preventiva':
        case 'revision preventivo':
        case 'revisiones preventivo':
        case 'revision preventiva de inmuebles':
        case 'revision preventiva de inmueble':
          $add('Revision preventiva');
          $add('Revisión preventiva');
          $add('Revisiones preventivas');
          $add('Revisiones preventiva');
          $add('Revision preventivo');
          $add('Revisiones preventivo');
          $add('Revision preventiva de inmuebles');
          $add('Revision preventiva de inmueble');
          $add('Revisión preventiva de inmuebles');
          $add('Revisión preventiva de inmueble');
          break;
        default:
          $add($tema);
          break;
      }
      return array_values(array_unique($aliases));
    };
    $temasListExpanded = [];
    foreach ($temasList as $temaItem) {
      foreach ($expandirTemaAliases($temaItem) as $alias) {
        $temasListExpanded[] = $alias;
      }
    }
    $temasListExpanded = array_values(array_unique($temasListExpanded));

    // Fecha de referencia del indicador: siempre la fecha operativa del ticket.
    $refFecha = self::buildDateExprSql("p.`{$dateCol}`");
    $defaultEstados = ['Nuevo', 'En proceso', 'Proceso', 'Cerrado', 'Postergado'];
    $estadoInSql = function ($estadosPermitidos) use ($db, $cfg) {
      $list = array_values(array_filter(array_map('trim', (array) $estadosPermitidos)));
      if (empty($list)) {
        return '';
      }
      $escaped = array_map(function ($v) use ($db) {
        return "UPPER(TRIM('" . $db->real_escape_string($v) . "'))";
      }, $list);
      return "UPPER(TRIM(COALESCE(p.`{$cfg['estado']}`, ''))) IN (" . implode(',', $escaped) . ")";
    };

    $filtersYear = [
      "{$refFecha} IS NOT NULL",
      "YEAR({$refFecha}) = {$year}",
    ];
    if (!empty($estadosList)) {
      $filtersYear[] = $estadoInSql($estadosList);
    } else {
      $filtersYear[] = $estadoInSql($defaultEstados);
    }

    $addFilter = function ($col, $val) use (&$filtersYear, $db) {
      if ($val !== null && $val !== '') {
        $filtersYear[] = "{$col} = '" . $db->real_escape_string($val) . "'";
      }
    };

    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersYear[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    $addFilter($cfg['estado'], $estado);
    $addFilter($cfg['departamento'], $departamento);
    $addFilter($cfg['medio'], $medio);
    $addFilter($cfg['tema'], $tema);
    if (!empty($temasListExpanded)) {
      $escapedTemas = array_map(function ($v) use ($db) {
        $up = function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
        return "'" . $db->real_escape_string($up) . "' COLLATE utf8mb4_unicode_520_ci";
      }, $temasListExpanded);
      $filtersYear[] = "UPPER(TRIM(COALESCE(p.`{$cfg['tema']}`, ''))) COLLATE utf8mb4_unicode_520_ci IN (" . implode(',', $escapedTemas) . ")";
    }
    $addFilter('estado_comercial', $estadoCom);
    $addFilter('estado_administrativo', $estadoAdm);
    if ($hasCreadorPor) {
      $addFilter('creador_por', $creadorPor);
      if (!empty($creadoresPorList)) {
        $escapedCreadores = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $creadoresPorList);
        $filtersYear[] = "p.`creador_por` IN (" . implode(',', $escapedCreadores) . ")";
      }
    }

    if ($excludeTemas !== null && $excludeTemas !== '') {
      $list = array_filter(array_map('trim', explode(',', $excludeTemas)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          $upper = function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
          return "'" . $db->real_escape_string($upper) . "'";
        }, $list);
        $temaCol = $cfg['tema'];
        $filtersYear[] = "(p.`{$temaCol}` IS NULL OR TRIM(p.`{$temaCol}`) = '' OR UPPER(TRIM(p.`{$temaCol}`)) NOT IN (" . implode(',', $escaped) . "))";
      }
    }

    if ($departamentosCsv !== null && $departamentosCsv !== '') {
      $list = array_filter(array_map('trim', explode(',', $departamentosCsv)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $list);
        $filtersYear[] = "{$cfg['departamento']} IN (" . implode(',', $escaped) . ")";
      }
    }

    // Filtro por mÃƒÂºltiples departamentos (ej: contractuales)
    if ($departamentos !== null && $departamentos !== '') {
      $list = array_filter(array_map('trim', explode(',', $departamentos)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $list);
        $filtersYear[] = "{$cfg['departamento']} IN (" . implode(',', $escaped) . ")";
      }
    }

    // HistÃƒÂ³ricos: solo filtra por funcionario y filtros estÃƒÂ¡ticos (estado, prioridad, etc.)
    $filtersHist = ["{$refFecha} IS NOT NULL"];
    if (!empty($estadosList)) {
      $filtersHist[] = $estadoInSql($estadosList);
    } else {
      $filtersHist[] = $estadoInSql($defaultEstados);
    }
    if ($idEmp !== null && $idEmp !== '') {
      $idEsc = $db->real_escape_string($idEmp);
      $filtersHist[] = "p.`{$idField}` COLLATE utf8mb4_unicode_520_ci = '{$idEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($estado !== null && $estado !== '') $filtersHist[] = "{$cfg['estado']} = '" . $db->real_escape_string($estado) . "'";
    if ($departamento !== null && $departamento !== '') $filtersHist[] = "{$cfg['departamento']} = '" . $db->real_escape_string($departamento) . "'";
    if ($departamentosCsv !== null && $departamentosCsv !== '') {
      $list = array_filter(array_map('trim', explode(',', $departamentosCsv)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $list);
        $filtersHist[] = "{$cfg['departamento']} IN (" . implode(',', $escaped) . ")";
      }
    }
    if ($departamentos !== null && $departamentos !== '') {
      $list = array_filter(array_map('trim', explode(',', $departamentos)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $list);
        $filtersHist[] = "{$cfg['departamento']} IN (" . implode(',', $escaped) . ")";
      }
    }
    if ($medio !== null && $medio !== '') $filtersHist[] = "{$cfg['medio']} = '" . $db->real_escape_string($medio) . "'";
    if ($tema !== null && $tema !== '') $filtersHist[] = "{$cfg['tema']} = '" . $db->real_escape_string($tema) . "'";
    if (!empty($temasListExpanded)) {
      $escapedTemas = array_map(function ($v) use ($db) {
        $up = function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
        return "'" . $db->real_escape_string($up) . "' COLLATE utf8mb4_unicode_520_ci";
      }, $temasListExpanded);
      $filtersHist[] = "UPPER(TRIM(COALESCE(p.`{$cfg['tema']}`, ''))) COLLATE utf8mb4_unicode_520_ci IN (" . implode(',', $escapedTemas) . ")";
    }
    if ($estadoCom !== null && $estadoCom !== '') $filtersHist[] = "estado_comercial = '" . $db->real_escape_string($estadoCom) . "'";
    if ($estadoAdm !== null && $estadoAdm !== '') $filtersHist[] = "estado_administrativo = '" . $db->real_escape_string($estadoAdm) . "'";
    if ($hasCreadorPor) {
      if ($creadorPor !== null && $creadorPor !== '') $filtersHist[] = "creador_por = '" . $db->real_escape_string($creadorPor) . "'";
      if (!empty($creadoresPorList)) {
        $escapedCreadores = array_map(function ($v) use ($db) {
          return "'" . $db->real_escape_string($v) . "'";
        }, $creadoresPorList);
        $filtersHist[] = "p.`creador_por` IN (" . implode(',', $escapedCreadores) . ")";
      }
    }
    if ($excludeTemas !== null && $excludeTemas !== '') {
      $list = array_filter(array_map('trim', explode(',', $excludeTemas)));
      if (!empty($list)) {
        $escaped = array_map(function ($v) use ($db) {
          $upper = function_exists('mb_strtoupper') ? mb_strtoupper($v, 'UTF-8') : strtoupper($v);
          return "'" . $db->real_escape_string($upper) . "'";
        }, $list);
        $temaCol = $cfg['tema'];
        $filtersHist[] = "(p.`{$temaCol}` IS NULL OR TRIM(p.`{$temaCol}`) = '' OR UPPER(TRIM(p.`{$temaCol}`)) NOT IN (" . implode(',', $escaped) . "))";
      }
    }

    // Filtro de rango de meses (si se proporcionó month_from y month_to)
    if ($monthFrom !== null && $monthTo !== null) {
      $filtersYear[] = "MONTH({$refFecha}) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null && $month > 0) {
      $filtersYear[] = "MONTH({$refFecha}) = {$month}";
    }

    $whereYear = "WHERE " . implode(' AND ', $filtersYear);
    $whereHist = "WHERE " . implode(' AND ', $filtersHist);
    $filtersSlaHist = array_values(array_filter($filtersHist, function ($condition) use ($refFecha) {
      return $condition !== "{$refFecha} IS NOT NULL";
    }));
    if (empty($filtersSlaHist)) {
      $filtersSlaHist = ['1=1'];
    }
    $whereSlaHist = "WHERE " . implode(' AND ', $filtersSlaHist);

    $funcExpr = "COALESCE(f.nombre, {$funcFld}, 'Sin nombre')";
    $funcKey  = "UPPER(TRIM({$funcExpr}))";

    $mkExpr = function ($col) {
      return "COALESCE({$col}, 'Sin dato')";
    };
    $mkKey = function ($expr) {
      return "UPPER(TRIM({$expr}))";
    };

    $sqlMensual = "
      SELECT MONTH({$refFecha}) AS month, COUNT(*) AS total
      FROM {$table} p
      {$whereYear}
      GROUP BY month
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT YEAR({$refFecha}) AS year, COUNT(*) AS total
      FROM {$table} p
      {$whereHist}
      GROUP BY year
      HAVING year IS NOT NULL
      ORDER BY year ASC
    ";

    // id_empleado: el de las tareas del grupo si es uno solo (para filtrar por ID en vez del nombre); si no, null.
    $sqlFunc = "
      SELECT MIN({$funcExpr}) AS funcionario, COUNT(*) AS total,
        CASE WHEN COUNT(DISTINCT TRIM(COALESCE(p.`{$idField}`, ''))) = 1 THEN NULLIF(NULLIF(TRIM(MIN(p.`{$idField}`)), ''), '0') END AS id_empleado
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY {$funcKey}
      ORDER BY total DESC
    ";

    $estadoExpr = "COALESCE(p.`{$cfg['estado']}`, 'Sin estado')";
    $estadoKey = $mkKey($estadoExpr);
    $sqlFuncEstado = "
      SELECT 
        MIN(p.`{$idField}`) AS id_empleado,
        MIN({$funcExpr}) AS funcionario,
        MIN({$estadoExpr}) AS estado,
        COUNT(*) AS total
      FROM {$table} p
      LEFT JOIN wp_jet_cct_funcionarios f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.`{$idField}` COLLATE utf8mb4_unicode_520_ci
      {$whereYear}
      GROUP BY {$funcKey}, {$estadoKey}
      ORDER BY funcionario ASC, total DESC
    ";

    $groups = [
      'estado'       => $cfg['estado'],
      'departamento' => $cfg['departamento'],
      'medio'        => $cfg['medio'],
      'tema'         => $cfg['tema'],
      'sucursal'     => $cfg['sucursal'],
      'estado_comercial' => 'estado_comercial',
      'estado_administrativo' => 'estado_administrativo',
      'tipo_inmueble' => 'tipo_inmueble',
      'destinacion'   => 'destinacion',
      'uso'           => 'uso',
    ];
    if ($hasCreadorPor) {
      $groups['creador_por'] = 'creador_por';
    }

    $queries = [];
    foreach ($groups as $key => $col) {
      $expr = $mkExpr($col);
      $groupKey = $mkKey($expr);
      $queries[$key] = "
        SELECT MIN({$expr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYear}
        GROUP BY {$groupKey}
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

    // Calculo atrasos por dias (solo estados Nuevo / En proceso / Proceso / Postergado)
    $sqlRawYear = "
      SELECT 
        p._ID,
        p.id_ticket,
        p.id_empleado,
        p.fecha,
        p.fecha_actualizacion,
        p.cct_created,
        p.cct_modified,
        p.estado_comercial,
        p.estado_administrativo,
        p.departamento,
        p.nombre_empleado,
        p.tema_ayuda,
        p.estado" . ($hasCreadorPor ? ",
        p.creador_por" : "") . "
      FROM {$table} p
      {$whereYear}
    ";
    $rawRowsYear = $q($sqlRawYear);
    $sqlRawAll = "
      SELECT 
        p._ID,
        p.id_ticket,
        p.id_empleado,
        p.fecha,
        p.fecha_actualizacion,
        p.cct_created,
        p.cct_modified,
        p.estado_comercial,
        p.estado_administrativo,
        p.departamento,
        p.nombre_empleado,
        p.tema_ayuda,
        p.estado" . ($hasCreadorPor ? ",
        p.creador_por" : "") . "
      FROM {$table} p
      {$whereSlaHist}
    ";
    $rawRowsAll = $q($sqlRawAll);
    $hoyTs = time();
    $slaConfig = TicketsSla::getConfig($db);
    $activeSlaStates = ['Nuevo', 'En proceso'];
    $bucketLabels = [
      'atrasado' => 'Atrasado',
    ];
    $atrasosCom = [];
    $atrasosAdm = [];
    $atrasosPorMes = []; // buckets de atraso por mes (fotografia al cierre del mes)
    $stockTotal = 0;
    $cumplimiento = [
      'total' => 0,
      'cumple' => 0,
      'incumple' => 0,
      'actualizados_mes' => 0,
      'porcentaje_cumple' => 0,
      'porcentaje_incumple' => 0,
    ];
    $cumplimientoFunc = [];
    $cumplimientoDept = [];
    $cumplimientoDetalle = [];
    $funcionariosMap = [];
    // Helper para obtener la fecha operativa del ticket.
    $getRefTs = function ($row) {
      $raw = $row['fecha'] ?? null;
      if ($raw === null || $raw === '') {
        return null;
      }
      if (is_numeric($raw)) {
        $ts = (int) $raw;
        if ($ts > 9999999999) {
          $ts = (int) floor($ts / 1000);
        }
        return $ts > 0 ? $ts : null;
      }
      $txt = trim((string) $raw);
      if ($txt === '' || strpos($txt, '0000-00-00') === 0) {
        return null;
      }
      $ts = strtotime($txt);
      return $ts ?: null;
    };
    $getFechaActualizacionTs = function ($row) {
      $raw = $row['fecha_actualizacion'] ?? null;
      if ($raw === null || $raw === '') {
        return null;
      }
      if (is_numeric($raw)) {
        $ts = (int) $raw;
        if ($ts > 9999999999) {
          $ts = (int) floor($ts / 1000);
        }
        return $ts > 0 ? $ts : null;
      }
      $txt = trim((string) $raw);
      if ($txt === '' || strpos($txt, '0000-00-00') === 0) {
        return null;
      }
      $ts = strtotime($txt);
      return $ts ?: null;
    };
    $getAttentionTs = function ($row) {
      return TicketsSla::parseTicketAttentionTs($row);
    };
    $getSlaState = function ($row, $days) use ($slaConfig) {
      return TicketsSla::calculateState((string)($row['tema_ayuda'] ?? ''), (int)$days, $slaConfig);
    };

    // Foto de hoy (todos los años): abiertas (Nuevo / En proceso), postergadas y, de las abiertas,
    // las atrasadas según el SLA. El % de atrasadas va sobre las abiertas de hoy (mismo universo).
    $abiertasHoy = 0;
    $postergadasHoy = 0;
    foreach ($rawRowsAll as $r) {
      // Misma base del plugin Control Tickets para backlog activo.
      $estadoTicket = $r['estado'] ?? '';
      if ($estadoTicket === 'Postergado') {
        $postergadasHoy += 1;
      }
      if (!in_array($estadoTicket, $activeSlaStates, true)) {
        continue;
      }
      $abiertasHoy += 1;

      $modTs = $getAttentionTs($r);
      if (!$modTs) continue;
      $diffDays = TicketsSla::elapsedBusinessDays($modTs, $hoyTs);
      $sla = $getSlaState($r, $diffDays);

      if (empty($sla['is_overdue'])) {
        continue;
      }

      $stockTotal += 1;
      $label = $bucketLabels[$sla['status']] ?? ($sla['label'] ?? 'Atrasado');

      $dept = $r['departamento'];
      if ($dept === 'Servicio al cliente') {
        $estadoVal = $r['estado_comercial'] ?: 'Sin estado';
        $atrasosCom[$label][$estadoVal] = ($atrasosCom[$label][$estadoVal] ?? 0) + 1;
      } elseif ($dept === 'Servicio al arrendatario' || $dept === 'Servicio al propietario') {
        $estadoVal = $r['estado_administrativo'] ?: 'Sin estado';
        $atrasosAdm[$label][$estadoVal] = ($atrasosAdm[$label][$estadoVal] ?? 0) + 1;
      }
    }

    $rawRowsCumpl = $rawRowsYear;
    if ($includeCumpl && $cumplAllYears) {
      $sqlRawCumpl = "
        SELECT 
          p._ID,
          p.id_ticket,
          p.id_empleado,
          p.fecha,
          p.fecha_actualizacion,
          p.cct_created,
          p.cct_modified,
          p.estado_comercial,
          p.estado_administrativo,
          p.departamento,
          p.nombre_empleado,
          p.tema_ayuda,
          p.estado" . ($hasCreadorPor ? ",
          p.creador_por" : "") . "
        FROM {$table} p
        {$whereSlaHist}
      ";
      $rawRowsCumpl = $q($sqlRawCumpl);
    }

    if ($includeCumpl) {
      $resFunc = $db->query("SELECT id_empleado, nombre FROM " . DB_PREFIX . "jet_cct_funcionarios");
      if ($resFunc) {
        while ($row = $resFunc->fetch_assoc()) {
          $id = trim((string) ($row['id_empleado'] ?? ''));
          $nombre = trim((string) ($row['nombre'] ?? ''));
          if ($id !== '') {
            $funcionariosMap[$id] = $nombre !== '' ? $nombre : $id;
          }
        }
      }
      foreach ($rawRowsCumpl as $r) {
        // Misma base del plugin Control Tickets para cumplimiento activo.
        $estadoTicket = $r['estado'] ?? '';
        if (!in_array($estadoTicket, $activeSlaStates, true)) {
          continue;
        }

        $modTs = $getAttentionTs($r);
        if (!$modTs) continue;
        $diffDays = TicketsSla::elapsedBusinessDays($modTs, $hoyTs);
        $sla = $getSlaState($r, $diffDays);

        $estadoCumpl = !empty($sla['is_overdue']) ? 'Incumple' : 'Cumple';

        $cumplimiento['total'] += 1;
        if ($estadoCumpl === 'Incumple') {
          $cumplimiento['incumple'] += 1;
        } else {
          $cumplimiento['cumple'] += 1;
        }
        $fechaActualizacionTs = $getFechaActualizacionTs($r);
        if ($fechaActualizacionTs) {
          $yy = (int) date('Y', $fechaActualizacionTs);
          $mm = (int) date('n', $fechaActualizacionTs);
          if ($yy === (int)$year && $mm === (int)$month) {
            $cumplimiento['actualizados_mes'] += 1;
          }
        }

        $funcId = trim((string) ($r['id_empleado'] ?? ''));
        $funcNombre = '';
        if ($funcId !== '' && isset($funcionariosMap[$funcId])) {
          $funcNombre = $funcionariosMap[$funcId];
        }
        if ($funcNombre === '') {
          $funcNombre = trim((string) ($r['nombre_empleado'] ?? ''));
        }
        if ($funcNombre === '') {
          $funcNombre = $funcId !== '' ? "ID {$funcId}" : 'Sin funcionario';
        }
        $funcKey = $funcId !== '' ? "ID:{$funcId}" : strtoupper(trim($funcNombre));
        if (!isset($cumplimientoFunc[$funcKey])) {
          $cumplimientoFunc[$funcKey] = [
            'funcionario_id' => $funcId,
            'funcionario' => $funcNombre,
            'total' => 0,
            'cumple' => 0,
            'incumple' => 0,
            'porcentaje_cumple' => 0,
            'porcentaje_incumple' => 0,
          ];
        }
        $cumplimientoFunc[$funcKey]['total'] += 1;
        if ($estadoCumpl === 'Incumple') {
          $cumplimientoFunc[$funcKey]['incumple'] += 1;
        } else {
          $cumplimientoFunc[$funcKey]['cumple'] += 1;
        }

        $dept = $r['departamento'];
        $deptKey = strtoupper(trim($dept ?: 'Sin departamento'));
        if (!isset($cumplimientoDept[$deptKey])) {
          $cumplimientoDept[$deptKey] = [
            'departamento' => $dept ?: 'Sin departamento',
            'total' => 0,
            'cumple' => 0,
            'incumple' => 0,
            'porcentaje_cumple' => 0,
            'porcentaje_incumple' => 0,
          ];
        }
        $cumplimientoDept[$deptKey]['total'] += 1;
        if ($estadoCumpl === 'Incumple') {
          $cumplimientoDept[$deptKey]['incumple'] += 1;
        } else {
          $cumplimientoDept[$deptKey]['cumple'] += 1;
        }

        if (count($cumplimientoDetalle) < $cumplLimit) {
          $ticketInternalId = trim((string)($r['_ID'] ?? ''));
          $ticketPublicId = trim((string)($r['id_ticket'] ?? ''));
          $cumplimientoDetalle[] = [
            '_ID' => $ticketInternalId !== '' ? $ticketInternalId : null,
            'id_ticket' => $ticketPublicId !== '' ? $ticketPublicId : $ticketInternalId,
            'funcionario_id' => $funcId,
            'funcionario' => $funcNombre,
            'tema_ayuda' => $r['tema_ayuda'] ?? 'Sin tema',
            'departamento' => $dept ?: 'Sin departamento',
            'estado_ticket' => $r['estado'] ?? 'Sin estado',
            'estado_comercial' => $r['estado_comercial'] ?? 'Sin estado',
            'estado_administrativo' => $r['estado_administrativo'] ?? 'Sin estado',
            'fecha_actualizacion' => $r['fecha_actualizacion'] ?? null,
            'dias' => $diffDays,
            'sla_status' => $sla['status'] ?? '',
            'sla_label' => $sla['label'] ?? '',
            'sla_due_days' => $sla['due_days'] ?? null,
            'cumplimiento' => $estadoCumpl,
          ];
        }
      }

      $totalCumpl = $cumplimiento['total'];
      $cumplimiento['porcentaje_cumple'] = $totalCumpl > 0
        ? round(($cumplimiento['cumple'] / $totalCumpl) * 100, 1)
        : 0;
      $cumplimiento['porcentaje_incumple'] = $totalCumpl > 0
        ? round(($cumplimiento['incumple'] / $totalCumpl) * 100, 1)
        : 0;

      foreach ($cumplimientoFunc as $key => $row) {
        $total = $row['total'];
        $row['porcentaje_cumple'] = $total > 0 ? round(($row['cumple'] / $total) * 100, 1) : 0;
        $row['porcentaje_incumple'] = $total > 0 ? round(($row['incumple'] / $total) * 100, 1) : 0;
        $cumplimientoFunc[$key] = $row;
      }

      foreach ($cumplimientoDept as $key => $row) {
        $total = $row['total'];
        $row['porcentaje_cumple'] = $total > 0 ? round(($row['cumple'] / $total) * 100, 1) : 0;
        $row['porcentaje_incumple'] = $total > 0 ? round(($row['incumple'] / $total) * 100, 1) : 0;
        $cumplimientoDept[$key] = $row;
      }

      $cumplimientoFuncArr = array_values($cumplimientoFunc);
      usort($cumplimientoFuncArr, function ($a, $b) {
        return $b['total'] <=> $a['total'];
      });

      $cumplimientoDeptArr = array_values($cumplimientoDept);
      usort($cumplimientoDeptArr, function ($a, $b) {
        return $b['total'] <=> $a['total'];
      });

      usort($cumplimientoDetalle, function ($a, $b) {
        return ($b['dias'] ?? 0) <=> ($a['dias'] ?? 0);
      });
    }

    // Serie mensual historica por cierre de mes usando fecha operativa
    $tz = new DateTimeZone(SkcColombiaBusinessCalendar::TIMEZONE);
    $hoy = new DateTime('now', $tz);
    $atrasosPorMes = [];
    $currentYear = (int) $hoy->format('Y');
    $currentMonth = (int) $hoy->format('n');
    $todayTs = $hoy->getTimestamp();
    for ($m = 1; $m <= 12; $m++) {
      $monthEnd = new DateTime("{$year}-{$m}-01", $tz);
      $monthEnd->modify('last day of this month')->setTime(23, 59, 59, 0);
      $cutoffTs = $monthEnd->getTimestamp();

      if ($year === $currentYear) {
        if ($m > $currentMonth) {
          $atrasosPorMes[$m] = [];
          continue;
        }
        if ($m === $currentMonth) {
          $cutoffTs = $todayTs;
        }
      }

      foreach ($rawRowsYear as $r) {
        $estadoTicket = $r['estado'] ?? '';
        if (!in_array($estadoTicket, $activeSlaStates, true)) {
          continue;
        }

        $refTs = $getAttentionTs($r);
        if (!$refTs || $refTs > $cutoffTs) {
          continue; // aun no aplica para ese mes
        }

        $ageDays = TicketsSla::elapsedBusinessDays($refTs, $cutoffTs);
        $sla = $getSlaState($r, $ageDays);
        if (empty($sla['is_overdue'])) {
          continue;
        }

        $atrasosPorMes[$m]['atrasado'] = ($atrasosPorMes[$m]['atrasado'] ?? 0) + 1;
      }
    }
    $serieMensual = $q($sqlMensual);
    $serieAnual   = $q($sqlAnual);
    $porFunc      = $q($sqlFunc);
    $porFuncEstado = $q($sqlFuncEstado);

    // Serie mensual de atrasos con la misma metodologia SLA de Control Tickets.
    $atrasosMensual = [];
    for ($m = 1; $m <= 12; $m++) {
      $monthData = $atrasosPorMes[$m] ?? [];
      $atrasadoMes = $monthData['atrasado'] ?? 0;
      $totalMes = $atrasadoMes;
      $atrasosMensual[] = [
        "month" => $m,
        "total" => $totalMes,
        "d5"    => $totalMes,
        "d10"   => 0,
        "d20"   => 0,
        "d30p"  => 0,
        "atrasado" => $atrasadoMes,
      ];
    }

    // Saldo mensual al cierre de cada mes con metodologia SLA.
    $tz = new DateTimeZone(SkcColombiaBusinessCalendar::TIMEZONE);
    $saldoMensual = [];
    for ($m = 1; $m <= 12; $m++) {
      $monthEnd = new DateTime("{$year}-{$m}-01", $tz);
      $monthEnd->modify('last day of this month')->setTime(23, 59, 59, 0);
      $saldoRow = ["month" => $m, "total" => 0, "d5" => 0, "d10" => 0, "d20" => 0, "d30p" => 0, "atrasado" => 0];
      foreach ($rawRowsYear as $r) {
        $estadoTicket = $r['estado'] ?? '';
        if (!in_array($estadoTicket, $activeSlaStates, true)) {
          continue;
        }

        $refTs = $getAttentionTs($r);
        if (!$refTs) continue;
        if ($refTs > $monthEnd->getTimestamp()) continue; // aun no existe para ese mes

        $ageDays = TicketsSla::elapsedBusinessDays($refTs, $monthEnd->getTimestamp());
        $sla = $getSlaState($r, $ageDays);
        if (empty($sla['is_overdue'])) {
          continue;
        }

        $saldoRow['atrasado'] += 1;
        $saldoRow['total'] += 1;
        $saldoRow['d5'] = $saldoRow['total'];
      }
      $saldoMensual[] = $saldoRow;
    }

    $resp = [
      "success"        => true,
      "year"           => $year,
      "total_year"     => array_sum(array_column($serieMensual, 'total')),
      "serie_mensual"  => $serieMensual,
      "serie_anual"    => $serieAnual,
      "por_funcionario" => $porFunc,
      "por_funcionario_estado" => $porFuncEstado,
      "filters"        => [
        "id_empleado" => $idEmp,
        "estado" => $estado,
        "estados" => $estadosList,
        "departamento" => $departamento,
        "medio" => $medio,
        "tema" => $tema,
        "temas" => !empty($temasListExpanded) ? $temasListExpanded : $temasList,
        "estado_comercial" => $estadoCom,
        "estado_administrativo" => $estadoAdm,
        "departamentos" => $departamentosCsv,
        "creador_por" => $hasCreadorPor ? $creadorPor : null,
        "creadores_por" => $hasCreadorPor ? $creadoresPorList : [],
      ],
      "atrasos_stock_total" => $stockTotal,
      "abiertas_stock_total" => $abiertasHoy,
      "postergadas_stock_total" => $postergadasHoy,
      "atrasos_comercial" => $atrasosCom,
      "atrasos_administrativo" => $atrasosAdm,
      "atrasos_mensual" => $atrasosMensual,
      "atrasos_saldo_mensual" => $saldoMensual,
      "sla_config" => $slaConfig,
      "sla_calendar" => SkcColombiaBusinessCalendar::metadata(),
    ];

    if ($includeCumpl) {
      $resp["cumplimiento"] = $cumplimiento;
      $resp["cumplimiento_resumen_funcionarios"] = $cumplimientoFuncArr ?? [];
      $resp["cumplimiento_resumen_departamentos"] = $cumplimientoDeptArr ?? [];
      $resp["cumplimiento_detalle"] = $cumplimientoDetalle;
    }

    foreach ($queries as $key => $sql) {
      $resp["por_{$key}"] = $q($sql);
    }

    // Motivos de desistimiento: solo si la tarea tiene un campo de motivo. Si no existe,
    // por_motivo_desistimiento = null y el frontend avisa que hace falta crearlo.
    $campoMotivo = null;
    foreach (['motivo_desistimiento', 'motivo_desistido', 'razon_desistimiento', 'causa_desistimiento', 'motivo_cierre', 'motivo'] as $col) {
      if (self::hasColumn($db, $table, $col)) {
        $campoMotivo = $col;
        break;
      }
    }
    // Venta: recuperación de búsquedas de compradores sin respuesta (IntervencionesRecuperacion). Solo con tema=Venta;
    // sin intervenciones verificables la serie se omite y recuperacion_estado lo explica.
    if ($tema !== null && $temasList === [] && DemandaArriendo::clave((string) $tema) === 'venta' && class_exists('IntervencionesRecuperacion')) {
      $rec = IntervencionesRecuperacion::recuperacionVenta($db, $rawRowsYear, $porFunc, time());
      if ($rec['filas'] !== null) $resp['recuperacion_mensual'] = $rec['filas'];
      $resp['recuperacion_estado'] = [
        'estado' => $rec['estado'],
        'corte' => $rec['corte'],
        'cuadra' => $rec['cuadra'] ?? null,
        'excluidas' => $rec['excluidas'] ?? null,
        'nota' => 'Búsquedas únicas de compradores con una intervención verificada, por mes de la primera intervención (meses cerrados). '
          . 'Una fila por mes con funcionario null (consolidado) y una por responsable: no sumar el consolidado con las personas. '
          . 'vendidas: venta registrada después de la intervención y antes del corte.',
      ];
    }

    $resp["motivo_desistimiento_campo"] = $campoMotivo;
    $resp["por_motivo_desistimiento"] = null;
    if ($campoMotivo !== null) {
      $motivoExpr = "COALESCE(NULLIF(TRIM(p.`{$campoMotivo}`), ''), 'Sin motivo')";
      $resp["por_motivo_desistimiento"] = $q("
        SELECT MIN({$motivoExpr}) AS categoria, COUNT(*) AS total
        FROM {$table} p
        {$whereYear}
          AND LOWER(TRIM(COALESCE(p.estado_comercial, ''))) LIKE 'desist%'
        GROUP BY UPPER({$motivoExpr})
        ORDER BY total DESC
      ");
    }

    json($resp);
  }

  /**
   * Vínculos de una tarea (alias t) con su estudio (alias e) y su contrato (alias c), y las condiciones de estudio
   * aprobado y de contrato entregado. Los usan reportes/tickets/conversion y su detalle (DemandaArriendo): mismas
   * reglas, mismos números.
   * Tarea -> estudio por tres vínculos (el estudio apunta a la tarea, la tarea apunta al estudio, o el mismo número de
   * solicitud). UNION quita los pares repetidos y los conteos son por COUNT(DISTINCT t._ID), así que una tarea con el
   * mismo estudio por dos vínculos (o con varios estudios) cuenta una vez.
   * @return array{pares:array<int,string>, join_estudio:string, join_contrato:string, aprobado:string, entregado:string}
   */
  public static function vinculosArriendo(mysqli $db): array
  {
    $tickets = DB_PREFIX . 'jet_cct_tickets';
    $estudios = DB_PREFIX . 'jet_cct_estudios_aseguradoras';
    $contratos = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $paresEstudio = [
      "SELECT CAST(TRIM(e0.id_ticket) AS CHAR) AS tid, e0._ID AS eid FROM " . $estudios . " e0
        WHERE NULLIF(TRIM(COALESCE(e0.id_ticket, '')), '') IS NOT NULL",
    ];
    if (self::hasColumn($db, $tickets, 'id_estudio_aseguradora')) {
      $paresEstudio[] = "SELECT CAST(t0._ID AS CHAR) AS tid, e0._ID AS eid FROM " . $tickets . " t0
        JOIN " . $estudios . " e0 ON BINARY TRIM(t0.id_estudio_aseguradora) = BINARY CAST(e0._ID AS CHAR)
        WHERE NULLIF(TRIM(COALESCE(t0.id_estudio_aseguradora, '')), '') IS NOT NULL";
    }
    if (self::hasColumn($db, $tickets, 'numero_solicitud') && self::hasColumn($db, $estudios, 'num_solicitud')) {
      $paresEstudio[] = "SELECT CAST(t0._ID AS CHAR) AS tid, e0._ID AS eid FROM " . $tickets . " t0
        JOIN " . $estudios . " e0 ON BINARY TRIM(t0.numero_solicitud) = BINARY TRIM(e0.num_solicitud)
        WHERE NULLIF(TRIM(COALESCE(t0.numero_solicitud, '')), '') IS NOT NULL
          AND NULLIF(TRIM(COALESCE(e0.num_solicitud, '')), '') IS NOT NULL
          AND TRIM(t0.numero_solicitud) NOT IN ('0', 'N/A', 'NA', '-')";
    }
    return [
      'pares' => $paresEstudio,
      'join_estudio' => "
      LEFT JOIN (" . implode(' UNION ', $paresEstudio) . ") te
        ON BINARY te.tid = BINARY CAST(t._ID AS CHAR)
      LEFT JOIN " . $estudios . " e
        ON e._ID = te.eid
    ",
      'join_contrato' => "
      LEFT JOIN " . $contratos . " c
        ON NULLIF(TRIM(COALESCE(e.id_contrato_mandato_arrendamiento, '')), '') IS NOT NULL
       AND BINARY TRIM(e.id_contrato_mandato_arrendamiento) = BINARY CAST(c._ID AS CHAR)
    ",
      'aprobado' => "(e._ID IS NOT NULL AND LOWER(TRIM(COALESCE(e.estado, ''))) LIKE 'aprob%')",
      'entregado' => "(
      c._ID IS NOT NULL
      AND (
        (c.fecha_entrega IS NOT NULL AND c.fecha_entrega > 0)
        OR LOWER(TRIM(COALESCE(c.estado, ''))) LIKE '%vigente%'
        OR LOWER(TRIM(COALESCE(c.estado, ''))) LIKE '%entregado%'
      )
    )",
    ];
  }

  /** Expresión SQL de fecha (unix en segundos o milisegundos, o datetime) para otras clases. */
  public static function fechaSql(string $col): string
  {
    return self::buildDateExprSql($col);
  }

  private static function conversionComercialV2()
  {
    $db = db();
    $year = (int) param('year', date('Y'));
    $monthParam = param('month', null);
    $monthFrom = param('month_from', null);
    $monthTo = param('month_to', null);
    // Esta estadística mide exclusivamente la efectividad de tickets de Arriendo.
    $tipo = 'arriendo';
    $typeConfig = [
      'theme' => 'ARRIENDO',
      'label' => 'Arriendo',
      'outcome_label' => 'Tareas con cierre realizado (contrato entregado)',
      'production_label' => 'Cierres realizados en el período',
      'production_has_date' => true,
      'quality_note' => '',
    ];

    $normalizeMonth = function ($value) {
      if ($value === null || $value === '' || (int) $value <= 0) {
        return null;
      }
      return max(1, min(12, (int) $value));
    };
    $month = $normalizeMonth($monthParam);
    $monthFrom = $normalizeMonth($monthFrom);
    $monthTo = $normalizeMonth($monthTo);
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      $tmp = $monthFrom;
      $monthFrom = $monthTo;
      $monthTo = $tmp;
    }
    if ($monthFrom !== null && $monthTo !== null) {
      $month = null;
    }

    $tickets = DB_PREFIX . 'jet_cct_tickets';
    $estudios = DB_PREFIX . 'jet_cct_estudios_aseguradoras';
    $contratos = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $cierres = DB_PREFIX . 'jet_cct_cierres';
    $funcionarios = DB_PREFIX . 'jet_cct_funcionarios';
    $ticketDate = self::buildDateExprSql('t.fecha');
    $deliveryDate = self::buildDateExprSql('c.fecha_entrega');
    $closureDate = self::buildDateExprSql('z.fecha');

    $buildPeriodCond = function ($dateExpr) use ($year, $month, $monthFrom, $monthTo) {
      $parts = [
        $dateExpr . ' IS NOT NULL',
        'YEAR(' . $dateExpr . ') = ' . $year,
      ];
      if ($monthFrom !== null && $monthTo !== null) {
        $parts[] = 'MONTH(' . $dateExpr . ') BETWEEN ' . $monthFrom . ' AND ' . $monthTo;
      } elseif ($month !== null) {
        $parts[] = 'MONTH(' . $dateExpr . ') = ' . $month;
      }
      return '(' . implode(' AND ', $parts) . ')';
    };
    $ticketPeriodCond = $buildPeriodCond($ticketDate);
    $deliveryPeriodCond = $buildPeriodCond($deliveryDate);
    $closurePeriodCond = $buildPeriodCond($closureDate);

    $themeEsc = $db->real_escape_string($typeConfig['theme']);
    $themeCond = "UPPER(TRIM(COALESCE(t.tema_ayuda, ''))) COLLATE utf8mb4_unicode_520_ci = '" .
      $themeEsc . "' COLLATE utf8mb4_unicode_520_ci";
    // Funcionario elegido: todo el reporte (embudo, conversión, producción, por estado) es solo de esa persona.
    $idEmp = trim((string) param('id_empleado', ''));
    $empCond = $idEmp !== ''
      ? " AND t.id_empleado COLLATE utf8mb4_unicode_520_ci = '" . $db->real_escape_string($idEmp) . "' COLLATE utf8mb4_unicode_520_ci"
      : '';
    $themeCond .= $empCond;

    // Vínculos tarea -> estudio -> contrato (los mismos del detalle, DemandaArriendo).
    $vinculos = self::vinculosArriendo($db);
    $paresEstudio = $vinculos['pares'];
    $joinStudy = $vinculos['join_estudio'];
    $joinContract = $vinculos['join_contrato'];
    $joinClosure = "
      LEFT JOIN " . $cierres . " z
        ON NULLIF(TRIM(COALESCE(z.id_ticket, '')), '') IS NOT NULL
       AND BINARY TRIM(z.id_ticket) = BINARY CAST(t._ID AS CHAR)
    ";
    $joinFuncionario = "
      LEFT JOIN " . $funcionarios . " f
        ON f.id_empleado COLLATE utf8mb4_unicode_520_ci =
           t.id_empleado COLLATE utf8mb4_unicode_520_ci
    ";
    $joins = $joinStudy . $joinContract . $joinClosure;

    // negocios_cerrados = la tarea tiene CUALQUIER registro en Cierres (incluye los que se cayeron).
    // El CIERRE de la pantalla es el realizado (contrato entregado): tareas_cierre_realizado. Decisión de
    // gerencia (dic. 2026): en 2026, 172 tareas con registro, 139 realizadas (= las 139 entregadas), 5 aprobadas, 28 caídas.
    $outcomeCond = 'z._ID IS NOT NULL';
    $closureRealizedCond = "UPPER(TRIM(COALESCE(z.estado, ''))) = 'REALIZADA'";
    $closureApprovedCond = "UPPER(TRIM(COALESCE(z.estado, ''))) = 'APROBADA'";
    $deliveredCond = $vinculos['entregado'];
    // Estudio aprobado por la aseguradora y, de esas tareas, las colocadas (contrato entregado o vigente).
    $approvedCond = $vinculos['aprobado'];
    $ticketState = "LOWER(TRIM(COALESCE(t.estado, '')))";
    $enProcesoCond = $ticketState . " IN ('en proceso', 'proceso')";
    $ticketClosedCond = $ticketState . " = 'cerrado'";
    $postergadoCond = $ticketState . " = 'postergado'";
    $estadoComercialExpr = "COALESCE(NULLIF(TRIM(t.estado_comercial), ''), 'Sin estado')";
    $estadoComercialKey = "UPPER(TRIM(COALESCE(t.estado_comercial, 'Sin estado')))";
    $funcExpr = "COALESCE(NULLIF(f.nombre, ''), NULLIF(t.nombre_empleado, ''), NULLIF(t.id_empleado, ''), 'Sin funcionario')";
    $funcKey = "UPPER(TRIM(COALESCE(NULLIF(t.id_empleado, ''), NULLIF(t.nombre_empleado, ''), 'Sin funcionario')))";

    $q = function ($sql) use ($db) {
      $res = $db->query($sql);
      if (!$res) {
        json(['error' => true, 'detail' => $db->error, 'query' => $sql], 500);
      }
      return fetch_all_assoc($res);
    };

    $baseSelect = "
      COUNT(DISTINCT t._ID) AS total_tickets,
      COUNT(DISTINCT CASE WHEN e._ID IS NOT NULL THEN t._ID END) AS tickets_con_estudio,
      COUNT(DISTINCT CASE WHEN " . $approvedCond . " THEN t._ID END) AS tickets_con_estudio_aprobado,
      COUNT(DISTINCT CASE WHEN " . $approvedCond . " AND " . $deliveredCond . " THEN t._ID END) AS aprobados_colocados,
      COUNT(DISTINCT CASE WHEN " . $approvedCond . " AND NOT " . $deliveredCond . " AND NOT " . $ticketClosedCond . " THEN t._ID END) AS aprobados_abiertos,
      COUNT(DISTINCT CASE WHEN " . $outcomeCond . " THEN t._ID END) AS negocios_cerrados,
      COUNT(DISTINCT CASE WHEN " . $closureRealizedCond . " THEN t._ID END) AS tareas_cierre_realizado,
      COUNT(DISTINCT CASE WHEN " . $closureApprovedCond . " AND NOT " . $closureRealizedCond . " THEN t._ID END) AS tareas_cierre_aprobado,
      COUNT(DISTINCT CASE WHEN " . $deliveredCond . " THEN t._ID END) AS entregados,
      COUNT(DISTINCT CASE WHEN " . $enProcesoCond . " THEN t._ID END) AS en_proceso,
      COUNT(DISTINCT CASE WHEN " . $ticketClosedCond . " THEN t._ID END) AS tickets_cerrados,
      COUNT(DISTINCT CASE WHEN " . $postergadoCond . " THEN t._ID END) AS postergados,
      COUNT(DISTINCT CASE WHEN z._ID IS NOT NULL THEN z._ID END) AS cierres_registrados,
      COUNT(DISTINCT CASE WHEN UPPER(TRIM(COALESCE(z.estado, ''))) = 'APROBADA' THEN z._ID END) AS cierres_aprobados,
      COUNT(DISTINCT CASE WHEN UPPER(TRIM(COALESCE(z.estado, ''))) = 'REALIZADA' THEN z._ID END) AS cierres_realizados
    ";

    $totalsRows = $q(
      'SELECT ' . $baseSelect .
      ' FROM ' . $tickets . ' t ' . $joins .
      ' WHERE ' . $themeCond . ' AND ' . $ticketPeriodCond
    );
    $totals = $totalsRows[0] ?? [];

    $productionResults = 0;
    $productionDeliveries = 0;
    $productionApproved = 0;
    $productionRealized = 0;
    $productionByMonth = [];
    if ($tipo === 'arriendo') {
      $productionClosureRows = $q(
        "SELECT
           MONTH(" . $closureDate . ") AS month,
           COUNT(DISTINCT z._ID) AS resultados_periodo,
           COUNT(DISTINCT CASE WHEN UPPER(TRIM(COALESCE(z.estado, ''))) = 'APROBADA' THEN z._ID END) AS aprobados_periodo,
           COUNT(DISTINCT CASE WHEN UPPER(TRIM(COALESCE(z.estado, ''))) = 'REALIZADA' THEN z._ID END) AS realizados_periodo
         FROM " . $cierres . " z
         JOIN " . $tickets . " t
           ON NULLIF(TRIM(COALESCE(z.id_ticket, '')), '') IS NOT NULL
          AND BINARY TRIM(z.id_ticket) = BINARY CAST(t._ID AS CHAR)
         WHERE " . $themeCond . " AND " . $closurePeriodCond . "
         GROUP BY MONTH(" . $closureDate . ")
         ORDER BY month"
      );
      foreach ($productionClosureRows as $row) {
        $m = (int) ($row['month'] ?? 0);
        if ($m < 1 || $m > 12) continue;
        $productionByMonth[$m] = [
          'resultados_periodo' => (int) ($row['resultados_periodo'] ?? 0),
          'aprobados_periodo' => (int) ($row['aprobados_periodo'] ?? 0),
          'realizados_periodo' => (int) ($row['realizados_periodo'] ?? 0),
          'entregas_periodo' => 0,
        ];
        $productionResults += (int) ($row['resultados_periodo'] ?? 0);
        $productionApproved += (int) ($row['aprobados_periodo'] ?? 0);
        $productionRealized += (int) ($row['realizados_periodo'] ?? 0);
      }

      $productionDeliveryRows = $q(
        "SELECT
           MONTH(" . $deliveryDate . ") AS month,
           COUNT(DISTINCT c._ID) AS entregas_periodo
         FROM " . $tickets . " t
         " . $joinStudy . $joinContract . "
         WHERE " . $themeCond . " AND " . $deliveryPeriodCond . " AND " . $deliveredCond . "
         GROUP BY MONTH(" . $deliveryDate . ")
         ORDER BY month"
      );
      foreach ($productionDeliveryRows as $row) {
        $m = (int) ($row['month'] ?? 0);
        if ($m < 1 || $m > 12) continue;
        if (!isset($productionByMonth[$m])) {
          $productionByMonth[$m] = [
            'resultados_periodo' => 0,
            'aprobados_periodo' => 0,
            'realizados_periodo' => 0,
            'entregas_periodo' => 0,
          ];
        }
        $productionByMonth[$m]['entregas_periodo'] = (int) ($row['entregas_periodo'] ?? 0);
        $productionDeliveries += (int) ($row['entregas_periodo'] ?? 0);
      }
    }

    $monthlyRows = $q(
      "SELECT
         MONTH(" . $ticketDate . ") AS month,
         " . $baseSelect . "
       FROM " . $tickets . " t
       " . $joins . "
       WHERE " . $themeCond . " AND " . $ticketPeriodCond . "
       GROUP BY MONTH(" . $ticketDate . ")
       ORDER BY month"
    );

    $addRates = function ($row) use ($tipo, $productionResults, $productionDeliveries, $productionApproved, $productionRealized) {
      $total = (int) ($row['total_tickets'] ?? 0);
      $studies = (int) ($row['tickets_con_estudio'] ?? 0);
      $results = (int) ($row['negocios_cerrados'] ?? 0);
      $delivered = (int) ($row['entregados'] ?? 0);
      $row['total_tickets'] = $total;
      $row['tickets_con_estudio'] = $studies;
      $row['tickets_con_estudio_aprobado'] = (int) ($row['tickets_con_estudio_aprobado'] ?? 0);
      $row['aprobados_colocados'] = (int) ($row['aprobados_colocados'] ?? 0);
      // Aprobadas sin entregar con la tarea aun abierta (pueden entregarse despues); el resto no se concreto.
      $row['aprobados_abiertos'] = (int) ($row['aprobados_abiertos'] ?? 0);
      $row['negocios_cerrados'] = $results;
      $row['resultados'] = $results;
      $row['entregados'] = $delivered;
      $row['en_proceso'] = (int) ($row['en_proceso'] ?? 0);
      $row['tickets_cerrados'] = (int) ($row['tickets_cerrados'] ?? 0);
      $row['cerrados'] = $row['tickets_cerrados'];
      $row['postergados'] = (int) ($row['postergados'] ?? 0);
      $row['cierres_registrados'] = (int) ($row['cierres_registrados'] ?? 0);
      $row['cierres_aprobados'] = (int) ($row['cierres_aprobados'] ?? 0);
      $row['cierres_realizados'] = (int) ($row['cierres_realizados'] ?? 0);
      $row['tareas_cierre_realizado'] = (int) ($row['tareas_cierre_realizado'] ?? 0);
      $row['tareas_cierre_aprobado'] = (int) ($row['tareas_cierre_aprobado'] ?? 0);
      $row['sin_estudio'] = max($total - $studies, 0);
      $row['no_convertidos'] = max($total - $results, 0);
      $row['no_entregados'] = max($studies - $delivered, 0);
      $row['tasa_estudio'] = $total > 0 ? round(($studies / $total) * 100, 2) : 0;
      $row['tasa_conversion'] = $total > 0 ? round(($results / $total) * 100, 2) : 0;
      $row['tasa_entrega'] = $total > 0 ? round(($delivered / $total) * 100, 2) : 0;
      if ($tipo === 'arriendo') {
        $row['produccion_resultados'] = $productionResults;
        $row['produccion_entregas'] = $productionDeliveries;
        $row['cierres_aprobados_periodo'] = $productionApproved;
        $row['cierres_realizados_periodo'] = $productionRealized;
      } else {
        $row['produccion_resultados'] = $results;
        $row['produccion_entregas'] = 0;
        $row['cierres_aprobados_periodo'] = 0;
        $row['cierres_realizados_periodo'] = 0;
      }
      $row['entregados_reales'] = $row['produccion_entregas'];
      $row['tasa_conversion_real'] = $row['tasa_conversion'];
      return $row;
    };
    $totals = $addRates($totals);

    $currentYear = (int) date('Y');
    $currentMonth = (int) date('n');
    $serieMensual = [];
    foreach ($monthlyRows as $row) {
      $m = (int) ($row['month'] ?? 0);
      $row = $addRates($row);
      $production = $productionByMonth[$m] ?? null;
      if ($tipo === 'arriendo') {
        $row['produccion_resultados'] = (int) ($production['resultados_periodo'] ?? 0);
        $row['produccion_entregas'] = (int) ($production['entregas_periodo'] ?? 0);
        $row['cierres_aprobados_periodo'] = (int) ($production['aprobados_periodo'] ?? 0);
        $row['cierres_realizados_periodo'] = (int) ($production['realizados_periodo'] ?? 0);
        $row['entregados_reales'] = $row['produccion_entregas'];
      }
      $row['provisional'] = $year === $currentYear && $m >= max(1, $currentMonth - 2);
      $serieMensual[] = $row;
    }

    $groupSelect = function ($prefix) use ($baseSelect) {
      return $prefix . $baseSelect;
    };
    $funcRows = $q(
      "SELECT
         MIN(" . $funcExpr . ") AS funcionario,
         MIN(COALESCE(NULLIF(t.id_empleado, ''), 'Sin asignar')) AS id_empleado,
         " . $groupSelect('') . "
       FROM " . $tickets . " t
       " . $joins . $joinFuncionario . "
       WHERE " . $themeCond . " AND " . $ticketPeriodCond . "
       GROUP BY " . $funcKey . "
       ORDER BY negocios_cerrados DESC, total_tickets DESC"
    );
    $porFuncionario = array_map($addRates, $funcRows);

    $estadoRows = $q(
      "SELECT
         MIN(" . $estadoComercialExpr . ") AS categoria,
         " . $groupSelect('') . "
       FROM " . $tickets . " t
       " . $joins . "
       WHERE " . $themeCond . " AND " . $ticketPeriodCond . "
       GROUP BY " . $estadoComercialKey . "
       ORDER BY total_tickets DESC, categoria"
    );
    $estadoBase = max((int) ($totals['total_tickets'] ?? 0), 0);
    $porEstado = array_map(function ($row) use ($addRates, $estadoBase) {
      $row = $addRates($row);
      $row['participacion'] = $estadoBase > 0
        ? round(((int) $row['total_tickets'] / $estadoBase) * 100, 2)
        : 0;
      return $row;
    }, $estadoRows);

    $funcEstadoRows = $q(
      "SELECT
         MIN(" . $funcExpr . ") AS funcionario,
         MIN(COALESCE(NULLIF(t.id_empleado, ''), 'Sin asignar')) AS id_empleado,
         MIN(" . $estadoComercialExpr . ") AS categoria,
         " . $groupSelect('') . "
       FROM " . $tickets . " t
       " . $joins . $joinFuncionario . "
       WHERE " . $themeCond . " AND " . $ticketPeriodCond . "
       GROUP BY " . $funcKey . ", " . $estadoComercialKey . "
       ORDER BY funcionario, total_tickets DESC, categoria"
    );
    $funcionarioTotals = [];
    foreach ($porFuncionario as $row) {
      $key = (string) ($row['id_empleado'] ?? '') . '|' . (string) ($row['funcionario'] ?? '');
      $funcionarioTotals[$key] = (int) ($row['total_tickets'] ?? 0);
    }
    $porFuncionarioEstado = array_map(function ($row) use ($addRates, $funcionarioTotals) {
      $row = $addRates($row);
      $key = (string) ($row['id_empleado'] ?? '') . '|' . (string) ($row['funcionario'] ?? '');
      $base = (int) ($funcionarioTotals[$key] ?? 0);
      $row['participacion_funcionario'] = $base > 0
        ? round(((int) $row['total_tickets'] / $base) * 100, 2)
        : 0;
      return $row;
    }, $funcEstadoRows);

    json([
      'success' => true,
      'year' => $year,
      'tipo' => $tipo,
      'totales' => $totals,
      'serie_mensual' => $serieMensual,
      'por_funcionario' => $porFuncionario,
      'por_estado_comercial' => $porEstado,
      'por_funcionario_estado_comercial' => $porFuncionarioEstado,
      'motivos_embudo' => self::motivosEmbudo($db, $q, $tickets, $joins, $themeCond . ' AND ' . $ticketPeriodCond, $approvedCond, $deliveredCond),
      'detalle' => [],
      'meta' => [
        'tipo_label' => $typeConfig['label'],
        'outcome_label' => $typeConfig['outcome_label'],
        'production_label' => $typeConfig['production_label'],
        'production_has_date' => $typeConfig['production_has_date'],
        'quality_note' => $typeConfig['quality_note'],
        'cohort_definition' => 'Tickets creados en el período que alcanzaron el resultado, aunque este ocurriera después.',
        'provisional_months' => 3,
      ],
      'filters' => [
        'year' => $year,
        'month' => $month,
        'month_from' => $monthFrom,
        'month_to' => $monthTo,
        'tipo' => $tipo,
        'id_empleado' => $idEmp !== '' ? $idEmp : null,
        'vinculo_estudio' => count($paresEstudio),
      ],
    ]);
  }

  /**
   * Por qué se caen las tareas en cada etapa del embudo de arriendo (mismas tareas y condiciones que
   * los totales, así que cada lista suma la diferencia entre dos etapas):
   *   sin_estudio   no llegaron a estudio: abierta, postergada o, si se cerró, el último mensaje al cliente
   *   sin_aprobado  llegaron a estudio pero ninguno se aprobó: estado del último estudio y su motivo
   *   sin_colocar   estudio aprobado sin contrato entregado: razón del desistimiento, o si sigue abierta
   * Categorías de MotivosEstudio. Es el agregado de motivosPorTarea.
   */
  private static function motivosEmbudo(mysqli $db, callable $q, string $tickets, string $joins, string $where, string $approvedCond, string $deliveredCond): array
  {
    $etapas = ['sin_estudio' => [], 'sin_aprobado' => [], 'sin_colocar' => []];
    foreach (self::motivosPorTarea($db, $q, $tickets, $joins, $where, $approvedCond, $deliveredCond) as $m) {
      $etapas[$m['etapa']][] = $m['categoria'];
    }
    $out = [];
    foreach ($etapas as $k => $cats) $out[$k] = MotivosEstudio::contar($cats);
    return $out;
  }

  /**
   * Motivo de cada tarea no colocada (la regla de motivos_embudo, tarea por tarea): [tid => fila].
   * Fila: etapa, categoria, submotivo, tipo y evidencia (sin textos):
   *   tipo  declarada    lo dice un campo (estado comercial, faltante o razon_desistido del estudio)
   *         inferida     sale del texto del último mensaje al cliente o del último aplazamiento antes del rechazo
   *         desconocida  no hay respaldo
   *         abierta      la tarea o el estudio siguen en curso: no es una causa
   *   evidencia  ID de evento del detalle (h:ID historial, est:ID estudio, tk:ID tarea) y campo leído.
   * Regla del último mensaje (sin cambios, para no mover el agregado): el último registro del historial de la tarea
   * que no sea «Estado comercial actualizado…»; puede ser una reasignación o un mensaje del cliente.
   */
  public static function motivosPorTarea(mysqli $db, callable $q, string $tickets, string $joins, string $where, string $approvedCond, string $deliveredCond): array
  {
    $filas = $q("
      SELECT t._ID AS tid, t.estado AS t_estado, t.estado_comercial AS t_ec,
        e._ID AS eid, e.estado AS e_estado, e.estado_contrato AS e_contrato, e.faltante, e.razon_desistido,
        CASE WHEN {$approvedCond} THEN 1 ELSE 0 END AS ap,
        CASE WHEN {$approvedCond} AND {$deliveredCond} THEN 1 ELSE 0 END AS col
      FROM {$tickets} t {$joins}
      WHERE {$where}
    ");
    $tareas = [];
    foreach ($filas as $f) {
      $id = (int) $f['tid'];
      if (!isset($tareas[$id])) $tareas[$id] = ['estado' => $f['t_estado'], 'ec' => $f['t_ec'], 'est' => [], 'col' => false];
      if ($f['eid'] !== null) $tareas[$id]['est'][(int) $f['eid']] = $f;
      if ((int) $f['col'] === 1) $tareas[$id]['col'] = true;
    }

    $hist = DB_PREFIX . 'jet_cct_historial_del_ticket';
    // Último mensaje al cliente de las tareas cerradas sin estudio.
    $cerradasSinEstudio = [];
    $rechazados = [];
    foreach ($tareas as $id => $t) {
      if (!$t['est'] && strtolower(trim((string) $t['estado'])) === 'cerrado') $cerradasSinEstudio[] = $id;
      foreach ($t['est'] as $eid => $e) {
        if (preg_match('/^(desaprob|rechaz)/i', trim((string) $e['e_estado']))) $rechazados[] = $eid;
      }
    }
    $ultimo = [];
    foreach (array_chunk($cerradasSinEstudio, 500) as $lote) {
      $ids = "'" . implode("','", $lote) . "'";
      $res = $db->query("SELECT h._ID, h.id_ticket, h.respuesta FROM {$hist} h
        JOIN (SELECT MAX(_ID) AS id FROM {$hist}
              WHERE id_ticket IN ({$ids}) AND COALESCE(respuesta, '') NOT LIKE 'Estado comercial actualizado%'
              GROUP BY id_ticket) m ON m.id = h._ID");
      if ($res) while ($h = $res->fetch_assoc()) $ultimo[(int) $h['id_ticket']] = ['id' => (int) $h['_ID'], 'texto' => (string) $h['respuesta']];
    }
    // Último aplazamiento de los estudios rechazados (el rechazo no trae motivo).
    $previo = [];
    if ($rechazados) {
      $res = $db->query("SELECT _ID, id_estudio_aseguradora AS id, respuesta FROM {$hist}
        WHERE id_estudio_aseguradora IN (" . implode(',', array_unique($rechazados)) . ")
          AND respuesta LIKE '%aplazado su solicitud%' ORDER BY _ID ASC");
      if ($res) while ($h = $res->fetch_assoc()) {
        $txt = MotivosEstudio::textoAplazamientoHistorial($h['respuesta']);
        if ($txt !== '') $previo[(int) $h['id']] = ['id' => (int) $h['_ID'], 'texto' => $txt];
      }
    }

    $out = [];
    foreach ($tareas as $id => $t) {
      if ($t['col']) continue;
      if (!$t['est']) {
        $msg = $ultimo[$id] ?? null;
        $cat = MotivosEstudio::cierreTarea($t['estado'], $t['ec'], $msg['texto'] ?? '');
        $tipo = MotivosEstudio::tipoCierreTarea($cat);
        $deEstado = in_array($cat, ['Se volvió captación', 'Tarea duplicada'], true);
        $out[$id] = ['etapa' => 'sin_estudio', 'categoria' => $cat,
          'submotivo' => $cat === 'No se encontró inmueble para su presupuesto' ? MotivosEstudio::submotivoCierre($msg['texto'] ?? '') : null, 'tipo' => $tipo,
          'evidencia' => $tipo === 'inferida' && $msg ? ['evento' => 'h:' . $msg['id'], 'campo' => 'historial.respuesta (último mensaje)']
            : ($deEstado || $tipo === 'abierta' ? ['evento' => "tk:{$id}:creada", 'campo' => $tipo === 'abierta' ? 'tickets.estado' : 'tickets.estado_comercial'] : null)];
        continue;
      }
      $aprobados = array_filter($t['est'], function ($e) { return (int) $e['ap'] === 1; });
      if (!$aprobados) {
        ksort($t['est']);
        $e = end($t['est']); // el último estudio de la tarea
        $eid = (int) $e['eid'];
        $estado = strtolower(trim((string) $e['e_estado']));
        $tipo = 'desconocida';
        $ev = null;
        if (strpos($estado, 'aplaz') === 0) {
          $cat = 'Aplazado: ' . mb_strtolower(MotivosEstudio::aplazamiento($e['faltante']), 'UTF-8');
          if (trim((string) $e['faltante']) !== '') { $tipo = 'declarada'; $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.faltante']; }
        } elseif (preg_match('/^(desaprob|rechaz)/', $estado)) {
          $p = $previo[$eid] ?? null;
          $cat = $p === null ? 'Rechazado (la aseguradora no da motivo)' : 'Rechazado; antes lo aplazaron: ' . mb_strtolower(MotivosEstudio::aplazamiento($p['texto']), 'UTF-8');
          if ($p !== null) { $tipo = 'inferida'; $ev = ['evento' => 'h:' . $p['id'], 'campo' => 'historial.respuesta (último aplazamiento)']; }
        } elseif (strpos($estado, 'desist') === 0) {
          $cat = 'Desistido: ' . mb_strtolower(MotivosEstudio::desistimiento($e['razon_desistido']), 'UTF-8');
          if (trim((string) $e['razon_desistido']) !== '') { $tipo = 'declarada'; $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.razon_desistido']; }
        } elseif (strpos($estado, 'esper') === 0) {
          $cat = 'Esperando respuesta de la aseguradora';
          $tipo = 'abierta';
          $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.estado'];
        } else $cat = 'Estudio sin estado';
        $out[$id] = ['etapa' => 'sin_aprobado', 'categoria' => $cat, 'submotivo' => null, 'tipo' => $tipo, 'evidencia' => $ev];
        continue;
      }
      ksort($aprobados);
      $e = end($aprobados);
      $eid = (int) $e['eid'];
      $razon = trim((string) $e['razon_desistido']);
      $contrato = strtolower(trim((string) $e['e_contrato']));
      $tipo = 'desconocida';
      $ev = null;
      if ($razon !== '') { $cat = MotivosEstudio::desistimiento($razon); $tipo = 'declarada'; $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.razon_desistido']; }
      elseif (strtolower(trim((string) $t['estado'])) !== 'cerrado') { $cat = 'Tarea abierta (aún puede entregarse)'; $tipo = 'abierta'; $ev = ['evento' => "tk:{$id}:creada", 'campo' => 'tickets.estado']; }
      elseif (strpos($contrato, 'por entregar') === 0) { $cat = 'Por entregar (sigue en trámite)'; $tipo = 'abierta'; $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.estado_contrato']; }
      elseif (strpos($contrato, 'entregado') !== false) { $cat = 'Marcado entregado, sin contrato ligado al estudio'; $ev = ['evento' => "est:{$eid}:creado", 'campo' => 'estudios_aseguradoras.estado_contrato']; }
      else $cat = MotivosEstudio::SIN_MOTIVO;
      $out[$id] = ['etapa' => 'sin_colocar', 'categoria' => $cat, 'submotivo' => null, 'tipo' => $tipo, 'evidencia' => $ev];
    }
    return $out;
  }

  public static function conversion()
  {
    self::conversionComercialV2();
  }
}
