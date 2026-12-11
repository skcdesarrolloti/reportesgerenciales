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

class ReporteSemanal
{
  /**
   * Obtiene el rango de fechas para filtrar
   * @param string $startDate Fecha inicio en formato Y-m-d
   * @param string $endDate Fecha fin en formato Y-m-d (opcional, usa hoy si no se proporciona)
   * @return array ['start_timestamp' => int, 'end_timestamp' => int, 'start_date' => string, 'end_date' => string]
   */
  protected static function getDateRange($startDate = null, $endDate = null)
  {
    // Si no se proporciona fecha inicio, usar los Ãºltimos 7 dÃ­as
    if ($startDate === null || $startDate === '') {
      $startDate = date('Y-m-d', time() - (7 * 86400));
    }

    // Si no se proporciona fecha fin, usar hoy
    if ($endDate === null || $endDate === '') {
      $endDate = date('Y-m-d');
    }

    // Convertir a timestamps
    $startTs = strtotime($startDate . ' 00:00:00');
    $endTs = strtotime($endDate . ' 23:59:59');

    return [
      'start_timestamp' => $startTs,
      'end_timestamp' => $endTs,
      'start_date' => $startDate,
      'end_date' => $endDate,
    ];
  }

  protected static function parseTimestamp($value)
  {
    if ($value === null) {
      return null;
    }
    if (is_numeric($value)) {
      $num = (int) $value;
      if ($num > 2000000000) {
        $num = (int) floor($num / 1000);
      }
      return $num > 0 ? $num : null;
    }
    $txt = trim((string) $value);
    if ($txt === '' || strpos($txt, '0000-00-00') === 0) {
      return null;
    }
    $ts = strtotime($txt);
    return $ts ?: null;
  }

  protected static function obtenerLimitesActualizacion($tipo_negocio)
  {
    $tipo = strtolower((string) $tipo_negocio);
    $max = 90;
    $min = 80;

    if (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
      $max = 120;
      $min = 110;
    } elseif (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') !== false) {
      $max = 110;
      $min = 100;
    }

    return ['max' => $max, 'min' => $min];
  }

  protected static function countPendientesActualizacion($db, $endTs)
  {
    $table = DB_PREFIX . 'jet_cct_inmuebles';
    $sql = "SELECT tipo_negocio, fecha_actualizacion, fecha_publicacion FROM {$table} WHERE estado = 'Publico'";

    $stats = [
      'alerta' => 0,
      'vencido' => 0,
      'total_pendientes' => 0,
    ];

    $res = $db->query($sql);
    if (!$res) {
      return $stats;
    }

    while ($row = $res->fetch_assoc()) {
      $ref = null;
      $actTs = self::parseTimestamp($row['fecha_actualizacion'] ?? null);
      $pubTs = self::parseTimestamp($row['fecha_publicacion'] ?? null);

      if ($actTs && $actTs <= $endTs) {
        $ref = $actTs;
      } elseif ($pubTs && $pubTs <= $endTs) {
        $ref = $pubTs;
      }

      if (!$ref) {
        continue;
      }

      $dias = (int) floor(($endTs - $ref) / 86400);
      $limites = self::obtenerLimitesActualizacion($row['tipo_negocio'] ?? '');

      if ($dias >= $limites['max']) {
        $stats['vencido']++;
        $stats['total_pendientes']++;
      } elseif ($dias >= $limites['min']) {
        $stats['alerta']++;
        $stats['total_pendientes']++;
      }
    }

    return $stats;
  }

  protected static function countPendientesActualizacionPorFuncionario($db, $endTs)
  {
    $table = DB_PREFIX . 'jet_cct_inmuebles';
    $tableFunc = DB_PREFIX . 'jet_cct_funcionarios';
    $sql = "
      SELECT 
        i.tipo_negocio,
        i.fecha_actualizacion,
        i.fecha_publicacion,
        COALESCE(i.id_funcionario, 'Sin asignar') as funcionario_id,
        COALESCE(f.nombre, 'Sin nombre') as funcionario
      FROM {$table} i
      LEFT JOIN {$tableFunc} f ON f.id_empleado = i.id_funcionario
      WHERE i.estado = 'Publico'
    ";

    $res = $db->query($sql);
    if (!$res) {
      return [];
    }

    $stats = [];
    while ($row = $res->fetch_assoc()) {
      $ref = null;
      $actTs = self::parseTimestamp($row['fecha_actualizacion'] ?? null);
      $pubTs = self::parseTimestamp($row['fecha_publicacion'] ?? null);

      if ($actTs && $actTs <= $endTs) {
        $ref = $actTs;
      } elseif ($pubTs && $pubTs <= $endTs) {
        $ref = $pubTs;
      }

      if (!$ref) {
        continue;
      }

      $dias = (int) floor(($endTs - $ref) / 86400);
      $limites = self::obtenerLimitesActualizacion($row['tipo_negocio'] ?? '');
      $estado = null;

      if ($dias >= $limites['max']) {
        $estado = 'vencido';
      } elseif ($dias >= $limites['min']) {
        $estado = 'alerta';
      } else {
        continue;
      }

      $funcId = $row['funcionario_id'] ?? 'Sin asignar';
      $func = $row['funcionario'] ?? 'Sin nombre';

      if (!isset($stats[$funcId])) {
        $stats[$funcId] = [
          'funcionario_id' => $funcId,
          'funcionario' => $func,
          'pendientes' => 0,
          'alerta' => 0,
          'vencido' => 0,
        ];
      }

      $stats[$funcId]['pendientes']++;
      $stats[$funcId][$estado]++;
    }

    $values = array_values($stats);
    usort($values, function ($a, $b) {
      return ($b['pendientes'] ?? 0) <=> ($a['pendientes'] ?? 0);
    });

    return $values;
  }

  protected static function countTicketsAtrasados($db, $endTs)
  {
    $table = DB_PREFIX . 'jet_cct_tickets';
    $exclude = ["RETOQUE", "RUTA", "TEMA AYUDA", "AYUDA"];
    $excludeSql = '';
    if (!empty($exclude)) {
      $escaped = array_map(function ($v) use ($db) {
        return "'" . $db->real_escape_string($v) . "'";
      }, $exclude);
      $excludeSql = " AND (t.tema_ayuda IS NULL OR TRIM(t.tema_ayuda) = '' OR UPPER(TRIM(t.tema_ayuda)) NOT IN (" . implode(',', $escaped) . "))";
    }

    $sql = "
      SELECT t.id_ticket, t._ID, t.cct_modified, t.cct_created, t.tema_ayuda
      FROM {$table} t
      WHERE t.estado IN ('Nuevo', 'En proceso')
      {$excludeSql}
    ";

    $res = $db->query($sql);
    if (!$res) {
      return 0;
    }

    $latestByTicket = [];
    while ($row = $res->fetch_assoc()) {
      $ticketId = trim((string) ($row['id_ticket'] ?? ''));
      if ($ticketId === '') {
        $ticketId = trim((string) ($row['_ID'] ?? ''));
      }
      if ($ticketId === '') {
        continue;
      }

      $modTs = SkcColombiaBusinessCalendar::timestamp($row['cct_modified'] ?? null);
      $createdTs = SkcColombiaBusinessCalendar::timestamp($row['cct_created'] ?? null);
      $ref = null;

      if ($modTs && $modTs <= $endTs) {
        $ref = $modTs;
      } elseif ($createdTs && $createdTs <= $endTs) {
        $ref = $createdTs;
      }

      if (!$ref) {
        continue;
      }

      if (!isset($latestByTicket[$ticketId]) || $ref > $latestByTicket[$ticketId]) {
        $latestByTicket[$ticketId] = $ref;
      }
    }

    $count = 0;
    foreach ($latestByTicket as $refTs) {
      $dias = TicketsSla::elapsedBusinessDays($refTs, $endTs);
      if ($dias >= 5) {
        $count++;
      }
    }

    return $count;
  }

  protected static function buildTicketsCatalogos($db, $table, $dateWhere)
  {
    $catalogos = [
      'temas' => [],
      'comerciales' => [],
      'administrativos' => [],
    ];

    $queries = [
      'temas' => "SELECT DISTINCT TRIM(t.tema_ayuda) as value FROM {$table} t WHERE {$dateWhere} AND t.tema_ayuda IS NOT NULL AND TRIM(t.tema_ayuda) <> '' ORDER BY value ASC",
      'comerciales' => "SELECT DISTINCT TRIM(t.estado_comercial) as value FROM {$table} t WHERE {$dateWhere} AND t.estado_comercial IS NOT NULL AND TRIM(t.estado_comercial) <> '' ORDER BY value ASC",
      'administrativos' => "SELECT DISTINCT TRIM(t.estado_administrativo) as value FROM {$table} t WHERE {$dateWhere} AND t.estado_administrativo IS NOT NULL AND TRIM(t.estado_administrativo) <> '' ORDER BY value ASC",
    ];

    foreach ($queries as $key => $sql) {
      $values = [];
      if ($res = $db->query($sql)) {
        while ($row = $res->fetch_assoc()) {
          if (!empty($row['value'])) {
            $values[] = $row['value'];
          }
        }
      }
      $catalogos[$key] = $values;
    }

    return $catalogos;
  }

  protected static function calcularCumplimientoAvisosNuevos($db, $range)
  {
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $tableRet = DB_PREFIX . 'jet_cct_retoques';

    $publicacionExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_publicacion', [], false);
    $publicacionWhere = self::buildDateWhereExpr($db, $publicacionExpr, $range);
    $retoqueExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $retoqueWhere = self::buildDateWhereExpr($db, $retoqueExpr, $range);
    $tipoNegocioWhere = "LOWER(COALESCE(i.tipo_negocio, '')) IN ('arriendo', 'venta', 'arriendo/venta', 'arriendo-venta', 'arriendo y venta')";

    $sql = "
      SELECT 
        COUNT(DISTINCT i._ID) as publicados_total,
        COUNT(DISTINCT CASE 
          WHEN r._ID IS NOT NULL AND LOWER(COALESCE(r.pego_aviso, '')) = 'si' THEN i._ID 
        END) as cumplidos_total
      FROM {$tableInm} i
      LEFT JOIN {$tableRet} r ON r.id_inmueble COLLATE utf8mb4_unicode_520_ci = i.codigo COLLATE utf8mb4_unicode_520_ci
        AND {$retoqueWhere}
        AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'nuevo' COLLATE utf8mb4_unicode_ci
      WHERE {$publicacionWhere} AND {$tipoNegocioWhere}
    ";

    $publicados = 0;
    $cumplidos = 0;
    if ($res = $db->query($sql)) {
      $row = $res->fetch_assoc();
      $publicados = (int) ($row['publicados_total'] ?? 0);
      $cumplidos = (int) ($row['cumplidos_total'] ?? 0);
    }

    $faltan = max(0, $publicados - $cumplidos);
    $porcentaje = $publicados > 0 ? round(($cumplidos / $publicados) * 100, 1) : 0;

    return [
      'publicados_total' => $publicados,
      'cumplidos_total' => $cumplidos,
      'faltan' => $faltan,
      'porcentaje_cumplimiento' => $porcentaje,
    ];
  }

  protected static function calcularCumplimientoAvisosNuevosPorFuncionario($db, $range)
  {
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $tableRet = DB_PREFIX . 'jet_cct_retoques';

    $publicacionExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_publicacion', [], false);
    $publicacionWhere = self::buildDateWhereExpr($db, $publicacionExpr, $range);
    $retoqueExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $retoqueWhere = self::buildDateWhereExpr($db, $retoqueExpr, $range);
    $tipoNegocioWhere = "LOWER(COALESCE(i.tipo_negocio, '')) IN ('arriendo', 'venta', 'arriendo/venta', 'arriendo-venta', 'arriendo y venta')";

    $sql = "
      SELECT 
        COALESCE(f.nombre, 'Sin asignar') as consultor,
        i.id_funcionario as consultor_id,
        COUNT(DISTINCT i._ID) as publicados_total,
        COUNT(DISTINCT CASE 
          WHEN r._ID IS NOT NULL AND LOWER(COALESCE(r.pego_aviso, '')) = 'si' THEN i._ID 
        END) as cumplidos_total
      FROM {$tableInm} i
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = i.id_funcionario
      LEFT JOIN {$tableRet} r ON r.id_inmueble COLLATE utf8mb4_unicode_520_ci = i.codigo COLLATE utf8mb4_unicode_520_ci
        AND {$retoqueWhere}
        AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'nuevo' COLLATE utf8mb4_unicode_ci
      WHERE {$publicacionWhere} AND {$tipoNegocioWhere}
      GROUP BY i.id_funcionario, consultor
      ORDER BY publicados_total DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $publicados = (int) ($row['publicados_total'] ?? 0);
        $cumplidos = (int) ($row['cumplidos_total'] ?? 0);
        $faltan = max(0, $publicados - $cumplidos);
        $porcentaje = $publicados > 0 ? round(($cumplidos / $publicados) * 100, 1) : 0;
        $row['faltan'] = $faltan;
        $row['porcentaje_cumplimiento'] = $porcentaje;
        $result[] = $row;
      }
    }

    return $result;
  }

  protected static function getColumnType($db, $table, $colName)
  {
    static $cache = [];
    $key = $table . '.' . $colName;
    if (isset($cache[$key])) {
      return $cache[$key];
    }

    $type = null;
    $colEsc = $db->real_escape_string($colName);
    if ($res = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$colEsc}'")) {
      $row = $res->fetch_assoc();
      $type = strtolower($row['Type'] ?? '');
    }

    $cache[$key] = $type;
    return $type;
  }

  protected static function hasColumn($db, $table, $colName)
  {
    $type = self::getColumnType($db, $table, $colName);
    return $type !== null && $type !== '';
  }

  protected static function dateExprForColumn($alias, $colName, $type)
  {
    $colExpr = "{$alias}.`{$colName}`";

    if ($type && (strpos($type, 'int') !== false || strpos($type, 'decimal') !== false || strpos($type, 'float') !== false)) {
      $numExpr = "CASE WHEN {$colExpr} > 2000000000 THEN {$colExpr} / 1000 ELSE {$colExpr} END";
      return "FROM_UNIXTIME(NULLIF({$numExpr}, 0))";
    }

    if ($type && (strpos($type, 'date') !== false || strpos($type, 'time') !== false)) {
      $zero = (strpos($type, 'time') !== false) ? '0000-00-00 00:00:00' : '0000-00-00';
      return "NULLIF({$colExpr}, '{$zero}')";
    }

    $trimExpr = "NULLIF(TRIM({$colExpr}), '')";
    $numExpr = "CASE WHEN {$colExpr} REGEXP '^[0-9]+$' THEN {$colExpr} ELSE NULL END";
    $unixExpr = "CASE WHEN {$numExpr} > 2000000000 THEN {$numExpr} / 1000 ELSE {$numExpr} END";
    return "COALESCE(FROM_UNIXTIME(NULLIF({$unixExpr}, 0)), {$trimExpr})";
  }

  protected static function buildDateExpr($db, $table, $alias, $primaryCol, $fallbackCols = [], $includeCct = true)
  {
    $candidates = [];
    $primaryCol = $primaryCol ?: null;
    $fallbackCols = is_array($fallbackCols) ? $fallbackCols : [$fallbackCols];

    if ($includeCct) {
      if (self::hasColumn($db, $table, 'cct_modified')) {
        $candidates[] = ['col' => 'cct_modified', 'type' => self::getColumnType($db, $table, 'cct_modified')];
      }
      if (self::hasColumn($db, $table, 'cct_created')) {
        $candidates[] = ['col' => 'cct_created', 'type' => self::getColumnType($db, $table, 'cct_created')];
      }
    }
    if ($primaryCol && self::hasColumn($db, $table, $primaryCol)) {
      $candidates[] = ['col' => $primaryCol, 'type' => self::getColumnType($db, $table, $primaryCol)];
    }
    foreach ($fallbackCols as $col) {
      if ($col && self::hasColumn($db, $table, $col)) {
        $candidates[] = ['col' => $col, 'type' => self::getColumnType($db, $table, $col)];
      }
    }

    if (empty($candidates)) {
      return 'NULL';
    }

    $exprs = [];
    foreach ($candidates as $c) {
      $exprs[] = self::dateExprForColumn($alias, $c['col'], $c['type']);
    }

    return 'COALESCE(' . implode(', ', $exprs) . ')';
  }

  protected static function buildDateWhereExpr($db, $dateExpr, $range)
  {
    $startEsc = $db->real_escape_string($range['start_date']);
    $endEsc = $db->real_escape_string($range['end_date']);
    return "DATE({$dateExpr}) >= '{$startEsc}' AND DATE({$dateExpr}) <= '{$endEsc}'";
  }

  protected static function buildDateWhere($db, $table, $colName, $colExpr, $range)
  {
    $type = self::getColumnType($db, $table, $colName);
    $startDate = $range['start_date'];
    $endDate = $range['end_date'];

    if ($type && (strpos($type, 'date') !== false || strpos($type, 'time') !== false)) {
      $hasTime = strpos($type, 'time') !== false || strpos($type, 'datetime') !== false || strpos($type, 'timestamp') !== false;
      if ($hasTime) {
        $start = $startDate . ' 00:00:00';
        $end = $endDate . ' 23:59:59';
      } else {
        $start = $startDate;
        $end = $endDate;
      }
      $startEsc = $db->real_escape_string($start);
      $endEsc = $db->real_escape_string($end);
      return "{$colExpr} >= '{$startEsc}' AND {$colExpr} <= '{$endEsc}'";
    }

    $startTs = (int) $range['start_timestamp'];
    $endTs = (int) $range['end_timestamp'];
    $startTsMs = $startTs * 1000;
    $endTsMs = $endTs * 1000;

    if ($type && (strpos($type, 'char') !== false || strpos($type, 'text') !== false)) {
      $startEsc = $db->real_escape_string($startDate);
      $endEsc = $db->real_escape_string($endDate);
      $dateRange = "{$colExpr} >= '{$startEsc}' AND {$colExpr} <= '{$endEsc}'";
      $castRange = "(CAST({$colExpr} AS UNSIGNED) >= {$startTs} AND CAST({$colExpr} AS UNSIGNED) <= {$endTs})"
        . " OR (CAST({$colExpr} AS UNSIGNED) >= {$startTsMs} AND CAST({$colExpr} AS UNSIGNED) <= {$endTsMs})";
      return "({$dateRange} OR {$castRange})";
    }

    return "(({$colExpr} >= {$startTs} AND {$colExpr} <= {$endTs}) OR ({$colExpr} >= {$startTsMs} AND {$colExpr} <= {$endTsMs}))";
  }

  /**
   * Obtiene el rango de fechas de la semana (DEPRECATED - usar getDateRange)
   * @param string $startDate Fecha en formato Y-m-d para obtener el lunes de esa semana
   * @return array ['start_timestamp' => int, 'end_timestamp' => int, 'start_date' => string, 'end_date' => string]
   */
  protected static function getWeekRange($startDate = null)
  {
    // Si no se proporciona fecha, usar la actual
    if ($startDate === null || $startDate === '') {
      $now = time();
    } else {
      $now = strtotime($startDate);
      if ($now === false) {
        $now = time();
      }
    }

    // Obtener el lunes de esta semana
    $dayOfWeek = date('N', $now); // 1=Monday, 7=Sunday
    $daysToMonday = $dayOfWeek - 1;
    $mondayTimestamp = $now - ($daysToMonday * 86400);
    $mondayStart = strtotime('midnight', $mondayTimestamp);
    $sundayEnd = strtotime('23:59:59', $mondayStart + (6 * 86400));

    return [
      'start_timestamp' => $mondayStart,        // Unix timestamp en segundos
      'end_timestamp' => $sundayEnd,            // Unix timestamp en segundos
      'start_date' => date('Y-m-d', $mondayStart),
      'end_date' => date('Y-m-d', $sundayEnd),
    ];
  }

  /**
   * Tickets por funcionario en la semana
   */
  public static function ticketsPorFuncionario()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $temaAyuda = clean_text(param('tema_ayuda', null));
    $estadoComercial = clean_text(param('estado_comercial', null));
    $estadoAdministrativo = clean_text(param('estado_administrativo', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_tickets';
    $dateExpr = self::buildDateExpr($db, $table, 't', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $filters = [$dateWhere];

    if ($temaAyuda !== null && $temaAyuda !== '') {
      $temaEsc = $db->real_escape_string($temaAyuda);
      $filters[] = "t.tema_ayuda COLLATE utf8mb4_unicode_520_ci = '{$temaEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($estadoComercial !== null && $estadoComercial !== '') {
      $comEsc = $db->real_escape_string($estadoComercial);
      $filters[] = "t.estado_comercial COLLATE utf8mb4_unicode_520_ci = '{$comEsc}' COLLATE utf8mb4_unicode_520_ci";
    }
    if ($estadoAdministrativo !== null && $estadoAdministrativo !== '') {
      $admEsc = $db->real_escape_string($estadoAdministrativo);
      $filters[] = "t.estado_administrativo COLLATE utf8mb4_unicode_520_ci = '{$admEsc}' COLLATE utf8mb4_unicode_520_ci";
    }

    $where = "WHERE " . implode(' AND ', $filters);
    $catalogos = self::buildTicketsCatalogos($db, $table, $dateWhere);
    $ticketCutoff = SkcColombiaBusinessCalendar::timestamp($range['end_date'] . ' 23:59:59');
    $atrasosTotal = self::countTicketsAtrasados($db, $ticketCutoff);

    $sql = "
      SELECT 
        COALESCE(t.id_empleado, 'Sin asignar') as funcionario_id,
        COALESCE(f.nombre, 'Sin nombre') as funcionario,
        COUNT(DISTINCT t.id_ticket) as total_tickets,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'nuevo' THEN t.id_ticket END) as nuevos,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'abierto' THEN t.id_ticket END) as abiertos,
        COUNT(DISTINCT CASE WHEN REPLACE(LOWER(TRIM(t.estado)), ' ', '') = 'enproceso' THEN t.id_ticket END) as en_proceso,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'cerrado' THEN t.id_ticket END) as cerrados
      FROM {$table} t
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = t.id_empleado
      {$where}
      GROUP BY t.id_empleado, funcionario
      ORDER BY total_tickets DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json([
      'data' => $result,
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ],
      'catalogos' => $catalogos,
      'resumen' => [
        'atrasos_total' => $atrasosTotal,
      ],
    ]);
  }

  /**
   * Pre-captaciones en arriendo en la semana
   */
  public static function precaptacionesArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_precaptaciones';
    $dateWhere = self::buildDateWhere($db, $table, 'fecha', 'p.`fecha`', $range);

    $sql = "
      SELECT 
        COALESCE(p.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(p.categoria, 'Sin categorÃ­a') as categoria,
        COUNT(DISTINCT p._ID) as total,
        COALESCE(p.tipo_inmueble, 'No especificado') as tipo_inmueble
      FROM {$table} p
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_ci = p.id_empleado COLLATE utf8mb4_unicode_ci
      WHERE {$dateWhere}
      GROUP BY p.id_empleado, consultor, p.categoria
      ORDER BY total DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * EjecuciÃ³n de actualizaciÃ³n y recaptaciÃ³n de inmuebles en arriendo
   */
  public static function actualizacionesArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);
    $pendientes = self::countPendientesActualizacion($db, $range['end_timestamp']);
    $pendientesPorFuncionario = self::countPendientesActualizacionPorFuncionario(
      $db,
      $range['end_timestamp']
    );

    $tableActu = DB_PREFIX . 'jet_cct_actualizaciones';
    $dateExpr = self::buildDateExpr($db, $tableActu, 'a', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(a.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COUNT(DISTINCT a._ID) as total_actualizaciones
      FROM {$tableActu} a
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = a.id_empleado
      WHERE {$dateWhere}
      GROUP BY a.id_empleado, consultor
      ORDER BY total_actualizaciones DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json([
      'data' => $result,
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ],
      'resumen' => $pendientes,
      'pendientes_funcionarios' => $pendientesPorFuncionario,
    ]);
  }

  /**
   * EjecuciÃ³n de retoque de avisos
   */
  public static function retoquesAvisos()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableRet = DB_PREFIX . 'jet_cct_retoques';
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $dateExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(r.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(r.categoria, 'Sin categorÃ­a') as categoria,
        COUNT(DISTINCT r._ID) as total_retoques,
        COALESCE(r.pego_aviso, 'No especificado') as resultado
      FROM {$tableRet} r
      LEFT JOIN {$tableInm} i ON i.codigo COLLATE utf8mb4_unicode_520_ci = r.id_inmueble COLLATE utf8mb4_unicode_520_ci
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = r.id_empleado COLLATE utf8mb4_unicode_520_ci
      WHERE {$dateWhere} AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'retoque' COLLATE utf8mb4_unicode_ci
      GROUP BY r.id_empleado, consultor, r.categoria, r.pego_aviso
      ORDER BY total_retoques DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    $resumen = [
      'total' => 0,
      'cumplidos' => 0,
      'pendientes' => 0,
      'porcentaje_cumplimiento' => 0,
    ];
    $porFuncionario = [];

    foreach ($result as $row) {
      $total = (int) ($row['total_retoques'] ?? 0);
      $resumen['total'] += $total;
      $resultado = strtolower(trim((string) ($row['resultado'] ?? '')));
      $cumple = ($resultado === 'si');
      if ($cumple) {
        $resumen['cumplidos'] += $total;
      } else {
        $resumen['pendientes'] += $total;
      }

      $func = $row['consultor'] ?? 'Sin nombre';
      if (!isset($porFuncionario[$func])) {
        $porFuncionario[$func] = [
          'funcionario' => $func,
          'total' => 0,
          'cumplidos' => 0,
          'pendientes' => 0,
          'porcentaje_cumplimiento' => 0,
        ];
      }
      $porFuncionario[$func]['total'] += $total;
      if ($cumple) {
        $porFuncionario[$func]['cumplidos'] += $total;
      } else {
        $porFuncionario[$func]['pendientes'] += $total;
      }
    }

    $resumen['porcentaje_cumplimiento'] = $resumen['total'] > 0
      ? round(($resumen['cumplidos'] / $resumen['total']) * 100, 1)
      : 0;

    foreach ($porFuncionario as $key => $row) {
      $total = (int) ($row['total'] ?? 0);
      $row['porcentaje_cumplimiento'] = $total > 0
        ? round(($row['cumplidos'] / $total) * 100, 1)
        : 0;
      $porFuncionario[$key] = $row;
    }

    json([
      'data' => $result,
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ],
      'resumen' => $resumen,
      'resumen_funcionarios' => array_values($porFuncionario),
    ]);
  }

  /**
   * Detalle de inmuebles retocados
   */
  public static function retoquesDetalle()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableRet = DB_PREFIX . 'jet_cct_retoques';
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $dateExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        r._ID as id_retoque,
        i._ID as id_inmueble,
        i.codigo as codigo_inmueble,
        COALESCE(f.nombre, 'Sin asignar') as consultor,
        r.id_empleado as consultor_id,
        COALESCE(i.tipo_inmueble, 'No especificado') as tipo,
        COALESCE(i.tipo_negocio, 'Sin dato') as tipo_negocio,
        COALESCE(i.barrio, 'Sin dato') as barrio,
        COALESCE(i.direccion, 'Sin dato') as direccion,
        COALESCE(i.precio_arriendo, 'No especificado') as precio,
        COALESCE(i.precio_venta, 'No especificado') as precio_venta,
        COALESCE(i.destinacion, 'No especificado') as destinacion,
        DATE({$dateExpr}) as fecha_retoque,
        COALESCE(r.pego_aviso, 'No especificado') as resultado
      FROM {$tableRet} r
      LEFT JOIN {$tableInm} i ON i.codigo COLLATE utf8mb4_unicode_520_ci = r.id_inmueble COLLATE utf8mb4_unicode_520_ci
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = r.id_empleado COLLATE utf8mb4_unicode_520_ci
      WHERE {$dateWhere} AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'retoque' COLLATE utf8mb4_unicode_ci
      ORDER BY {$dateExpr} DESC
      LIMIT 500
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        if (!empty($row['codigo_inmueble'])) {
          $row['link_inmueble'] = 'https://sucasainmobiliaria.com.co/inmueble/?id_inmueble=' . $row['codigo_inmueble'];
        }
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * Avisos nuevos (tipo_aviso = Nuevo)
   */
  public static function avisosNuevos()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);
    $cumplimiento = self::calcularCumplimientoAvisosNuevos($db, $range);
    $cumplimientoPorFuncionario = self::calcularCumplimientoAvisosNuevosPorFuncionario($db, $range);

    $tableRet = DB_PREFIX . 'jet_cct_retoques';
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $dateExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(r.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(r.categoria, 'Sin categorA-a') as categoria,
        COUNT(DISTINCT r._ID) as total_avisos,
        COALESCE(r.pego_aviso, 'No especificado') as resultado
      FROM {$tableRet} r
      LEFT JOIN {$tableInm} i ON i.codigo COLLATE utf8mb4_unicode_520_ci = r.id_inmueble COLLATE utf8mb4_unicode_520_ci
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = r.id_empleado COLLATE utf8mb4_unicode_520_ci
      WHERE {$dateWhere} AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'nuevo' COLLATE utf8mb4_unicode_ci
      GROUP BY r.id_empleado, consultor, r.categoria, r.pego_aviso
      ORDER BY total_avisos DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json([
      'data' => $result,
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ],
      'resumen' => $cumplimiento,
      'resumen_funcionarios' => $cumplimientoPorFuncionario,
    ]);
  }

  /**
   * Detalle de avisos nuevos (tipo_aviso = Nuevo)
   */
  public static function avisosNuevosDetalle()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableRet = DB_PREFIX . 'jet_cct_retoques';
    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $dateExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        r._ID as id_aviso,
        i._ID as id_inmueble,
        i.codigo as codigo_inmueble,
        COALESCE(f.nombre, 'Sin asignar') as consultor,
        r.id_empleado as consultor_id,
        COALESCE(i.tipo_inmueble, 'No especificado') as tipo,
        COALESCE(i.tipo_negocio, 'Sin dato') as tipo_negocio,
        COALESCE(i.barrio, 'Sin dato') as barrio,
        COALESCE(i.direccion, 'Sin dato') as direccion,
        COALESCE(i.precio_arriendo, 'No especificado') as precio,
        COALESCE(i.precio_venta, 'No especificado') as precio_venta,
        COALESCE(i.destinacion, 'No especificado') as destinacion,
        DATE({$dateExpr}) as fecha_aviso,
        COALESCE(r.pego_aviso, 'No especificado') as resultado
      FROM {$tableRet} r
      LEFT JOIN {$tableInm} i ON i.codigo COLLATE utf8mb4_unicode_520_ci = r.id_inmueble COLLATE utf8mb4_unicode_520_ci
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = r.id_empleado COLLATE utf8mb4_unicode_520_ci
      WHERE {$dateWhere} AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci = 'nuevo' COLLATE utf8mb4_unicode_ci
      ORDER BY {$dateExpr} DESC
      LIMIT 500
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        if (!empty($row['codigo_inmueble'])) {
          $row['link_inmueble'] = 'https://sucasainmobiliaria.com.co/inmueble/?id_inmueble=' . $row['codigo_inmueble'];
        }
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * EjecuciÃ³n de captaciones en arriendo
   */
  public static function captacionesArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $captacionExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_captacion', [], false);
    $publicacionExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_publicacion', [], false);
    $captacionWhere = self::buildDateWhereExpr($db, $captacionExpr, $range);
    $publicacionWhere = self::buildDateWhereExpr($db, $publicacionExpr, $range);
    $tipoArriendo = "LOWER(COALESCE(i.tipo_negocio, '')) = 'arriendo'";
    $tipoVenta = "LOWER(COALESCE(i.tipo_negocio, '')) = 'venta'";
    $tipoMixto = "LOWER(COALESCE(i.tipo_negocio, '')) IN ('arriendo/venta', 'arriendo-venta', 'arriendo y venta')";
    $tipoCaptacionWhere = '';
    if (self::hasColumn($db, $tableInm, 'tipo_captacion')) {
      $tipoCaptacionWhere = " AND LOWER(COALESCE(i.tipo_captacion, '')) = 'nueva'";
    }

    $sql = "
      SELECT 
        COALESCE(i.id_funcionario, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COUNT(DISTINCT CASE WHEN {$captacionWhere}{$tipoCaptacionWhere} THEN i._ID END) as total_captaciones,
        COUNT(DISTINCT CASE WHEN {$captacionWhere}{$tipoCaptacionWhere} AND {$tipoArriendo} THEN i._ID END) as captadas_arriendo,
        COUNT(DISTINCT CASE WHEN {$captacionWhere}{$tipoCaptacionWhere} AND {$tipoVenta} THEN i._ID END) as captadas_venta,
        COUNT(DISTINCT CASE WHEN {$captacionWhere}{$tipoCaptacionWhere} AND {$tipoMixto} THEN i._ID END) as captadas_arriendo_venta,
        COUNT(DISTINCT CASE WHEN {$captacionWhere}{$tipoCaptacionWhere} AND LOWER(COALESCE(i.estado, '')) = 'borrador' THEN i._ID END) as borrador,
        COUNT(DISTINCT CASE WHEN {$publicacionWhere}{$tipoCaptacionWhere} THEN i._ID END) as publicados
      FROM {$tableInm} i
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = i.id_funcionario
      WHERE ({$captacionWhere} OR {$publicacionWhere}){$tipoCaptacionWhere}
      GROUP BY i.id_funcionario, consultor
      ORDER BY total_captaciones DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * Detalle de inmuebles captados en la semana
   */
  public static function captacionesDetalle()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $dateExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_captacion', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $tipoNegocioWhere = "LOWER(COALESCE(i.tipo_negocio, '')) IN ('arriendo', 'venta', 'arriendo/venta', 'arriendo-venta', 'arriendo y venta')";
    $tipoCaptacionWhere = '';
    if (self::hasColumn($db, $tableInm, 'tipo_captacion')) {
      $tipoCaptacionWhere = " AND LOWER(COALESCE(i.tipo_captacion, '')) = 'nueva'";
    }

    $sql = "
      SELECT 
        i._ID as id_inmueble,
        i.codigo as codigo_inmueble,
        COALESCE(f.nombre, 'Sin asignar') as consultor,
        i.id_funcionario as consultor_id,
        COALESCE(i.tipo_inmueble, 'No especificado') as tipo,
        COALESCE(i.tipo_negocio, 'Sin dato') as tipo_negocio,
        COALESCE(i.tipo_captacion, 'Sin dato') as tipo_captacion,
        COALESCE(i.barrio, 'Sin dato') as barrio,
        COALESCE(i.direccion, 'Sin dato') as direccion,
        COALESCE(i.precio_arriendo, 'No especificado') as precio,
        COALESCE(i.precio_venta, 'No especificado') as precio_venta,
        COALESCE(i.destinacion, 'No especificado') as destinacion,
        DATE({$dateExpr}) as fecha_captacion,
        i.foto_portada as foto,
        i.galeria as galeria
      FROM {$tableInm} i
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = i.id_funcionario
      WHERE {$dateWhere} AND {$tipoNegocioWhere}{$tipoCaptacionWhere}
      ORDER BY {$dateExpr} DESC
      LIMIT 500
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        if (!empty($row['codigo_inmueble'])) {
          $row['link_inmueble'] = 'https://sucasainmobiliaria.com.co/inmueble/?id_inmueble=' . $row['codigo_inmueble'];
        }
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * Club PPH por semana
   */
  public static function clubPPH()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_club_pph';
    $dateExpr = self::buildDateExpr($db, $table, 'p', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(p.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COUNT(DISTINCT p._ID) as total_club_pph
      FROM {$table} p
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = p.id_empleado
      WHERE {$dateWhere}
      GROUP BY p.id_empleado, consultor
      ORDER BY total_club_pph DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * EjecuciÃ³n de llamadas totales en arriendo
   */
  public static function llamadasTotalesArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableLlam = DB_PREFIX . 'jet_cct_cct_llamadas';
    $dateExpr = self::buildDateExpr($db, $tableLlam, 'l', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(l.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(l.tipo_inmueble, 'Sin especificar') as tipo_inmueble,
        COUNT(DISTINCT l._ID) as total_llamadas,
        COUNT(DISTINCT CASE WHEN l.merece_ticket = 'si' THEN l._ID END) as con_ticket,
        COUNT(DISTINCT CASE WHEN l.merece_ticket = 'no' THEN l._ID END) as sin_ticket
      FROM {$tableLlam} l
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = l.id_empleado
      WHERE {$dateWhere}
      GROUP BY l.id_empleado, consultor, l.tipo_inmueble
      ORDER BY total_llamadas DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * EjecuciÃ³n de llamadas de captaciÃ³n en arriendo
   */
  public static function llamadasCaptacionArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableLlam = DB_PREFIX . 'jet_cct_cct_llamadas';
    $dateExpr = self::buildDateExpr($db, $tableLlam, 'l', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(l.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(l.tema_ayuda, 'Sin tema') as tema,
        COUNT(DISTINCT l._ID) as total_llamadas,
        COUNT(DISTINCT CASE WHEN l.merece_ticket = 'si' THEN l._ID END) as generaron_ticket
      FROM {$tableLlam} l
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = l.id_empleado
      WHERE {$dateWhere}
      GROUP BY l.id_empleado, consultor, l.tema_ayuda
      ORDER BY total_llamadas DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * RevisiÃ³n de tickets de captaciÃ³n en arriendo
   */
  public static function ticketsCaptacionArriendo()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableTickets = DB_PREFIX . 'jet_cct_tickets';
    $dateExpr = self::buildDateExpr($db, $tableTickets, 't', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(t.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COALESCE(t.tema_ayuda, 'Sin tema') as tema,
        COUNT(DISTINCT t._ID) as total_tickets,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'nuevo' THEN t._ID END) as nuevos,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'abierto' THEN t._ID END) as abiertos,
        COUNT(DISTINCT CASE WHEN REPLACE(LOWER(TRIM(t.estado)), ' ', '') = 'enproceso' THEN t._ID END) as en_proceso,
        COUNT(DISTINCT CASE WHEN LOWER(TRIM(t.estado)) = 'cerrado' THEN t._ID END) as cerrados
      FROM {$tableTickets} t
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = t.id_empleado
      WHERE {$dateWhere} AND LOWER(COALESCE(t.tema_ayuda, '')) = 'captacion'
      GROUP BY t.id_empleado, consultor, t.tema_ayuda
      ORDER BY total_tickets DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * AuditorÃ­a de avisos nuevos de captaciÃ³n en arriendo - por semana
   * Retorna listado de inmuebles publicados con su informaciÃ³n
   */
  public static function auditoritaAvisosNuevos()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableInm = DB_PREFIX . 'jet_cct_inmuebles';
    $tableRet = DB_PREFIX . 'jet_cct_retoques';
    $dateExpr = self::buildDateExpr($db, $tableInm, 'i', 'fecha_aviso', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $tipoNegocioWhere = "LOWER(COALESCE(i.tipo_negocio, '')) IN ('arriendo', 'venta', 'arriendo/venta', 'arriendo-venta', 'arriendo y venta')";
    $presentaAvisoWhere = "LOWER(COALESCE(i.presenta_aviso, '')) COLLATE utf8mb4_unicode_520_ci = 'si' COLLATE utf8mb4_unicode_520_ci OR LOWER(COALESCE(i.desea_aviso, '')) COLLATE utf8mb4_unicode_520_ci = 'si' COLLATE utf8mb4_unicode_520_ci";
    $retoqueDateExpr = self::buildDateExpr($db, $tableRet, 'r', 'fecha', [], false);

    $sql = "
      SELECT 
        i._ID as id_inmueble,
        i.codigo as codigo_inmueble,
        COALESCE(f.nombre, 'Sin asignar') as consultor,
        i.id_funcionario as consultor_id,
        COALESCE(i.tipo_inmueble, 'No especificado') as tipo,
        COALESCE(i.tipo_negocio, 'Sin dato') as tipo_negocio,
        COALESCE(i.barrio, 'Sin dato') as barrio,
        COALESCE(i.direccion, 'Sin dato') as direccion,
        COALESCE(i.precio_arriendo, 'No especificado') as precio,
        COALESCE(i.precio_venta, 'No especificado') as precio_venta,
        COALESCE(i.destinacion, 'No especificado') as destinacion,
        DATE({$dateExpr}) as fecha_aviso,
        COALESCE(i.presenta_aviso, 'No') as presenta_aviso,
        COALESCE(i.desea_aviso, 'No') as desea_aviso,
        MAX(COALESCE(r.pego_aviso, 'No')) as aviso_colocado,
        MAX(DATE({$retoqueDateExpr})) as fecha_retoque,
        i.foto_portada as foto,
        i.galeria as galeria
      FROM {$tableInm} i
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = i.id_funcionario
      LEFT JOIN {$tableRet} r ON r.id_inmueble COLLATE utf8mb4_unicode_520_ci = i.codigo COLLATE utf8mb4_unicode_520_ci
        AND LOWER(COALESCE(r.tipo_aviso, '')) COLLATE utf8mb4_unicode_ci IN ('retoque', 'nuevo')
      WHERE {$dateWhere} AND {$tipoNegocioWhere} AND ({$presentaAvisoWhere})
      GROUP BY i._ID, codigo_inmueble, consultor, consultor_id, tipo, tipo_negocio, barrio, direccion, precio, precio_venta, destinacion, fecha_aviso, presenta_aviso, desea_aviso, foto, galeria
      ORDER BY {$dateExpr} DESC
      LIMIT 500
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        if (!empty($row['codigo_inmueble'])) {
          $row['link_inmueble'] = 'https://sucasainmobiliaria.com.co/inmueble/?id_inmueble=' . $row['codigo_inmueble'];
        }
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * Seguimiento de tickets en la semana
   */
  public static function seguimientoTickets()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableSeguimiento = DB_PREFIX . 'jet_cct_seguimiento_ticket';
    $dateExpr = self::buildDateExpr($db, $tableSeguimiento, 's', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $sql = "
      SELECT 
        COALESCE(s.id_empleado, 'Sin asignar') as empleado_id,
        COALESCE(f.nombre, 'Sin nombre') as empleado,
        COALESCE(fc.nombre, 'Sin nombre') as coordinador,
        COUNT(DISTINCT s.id_ticket) as total_tickets_seguidos,
        COUNT(DISTINCT s._ID) as total_seguimientos
      FROM {$tableSeguimiento} s
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = s.id_empleado
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios fc ON fc.id_empleado = s.id_coordinador
      WHERE {$dateWhere}
      GROUP BY s.id_empleado, empleado, coordinador
      ORDER BY total_seguimientos DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  public static function corregirSeguimientoEmpleado()
  {
    $db = db();
    $tableSeguimiento = DB_PREFIX . 'jet_cct_seguimiento_ticket';
    $tableTickets = DB_PREFIX . 'jet_cct_tickets';

    $sqlUpdate = "
      UPDATE {$tableSeguimiento} st
      JOIN {$tableTickets} t
        ON t._ID = CAST(st.id_ticket AS UNSIGNED)
      SET st.id_empleado = t.id_empleado
      WHERE (st.id_empleado IS NULL OR st.id_empleado = '')
        AND t.id_empleado IS NOT NULL
        AND t.id_empleado <> ''
    ";

    $updated = 0;
    if ($db->query($sqlUpdate)) {
      $updated = $db->affected_rows;
    }

    $remaining = 0;
    $sqlRemaining = "
      SELECT COUNT(*) AS total
      FROM {$tableSeguimiento} st
      WHERE st.id_empleado IS NULL OR st.id_empleado = ''
    ";
    if ($res = $db->query($sqlRemaining)) {
      $row = $res->fetch_assoc();
      $remaining = (int) ($row['total'] ?? 0);
    }

    json([
      'updated' => $updated,
      'remaining' => $remaining,
    ]);
  }

  /**
   * Cotizaciones de inmuebles en la semana
   */
  public static function cotizacionesInmuebles()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_cotizacion_inmuebles';
    $dateExpr = self::buildDateExpr($db, $table, 'c', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);

    $rawCotizaciones = [];
    $sqlRaw = "
      SELECT 
        c.id_empleado,
        c.inmuebles
      FROM {$table} c
      WHERE {$dateWhere}
    ";
    if ($res = $db->query($sqlRaw)) {
      while ($row = $res->fetch_assoc()) {
        $rawCotizaciones[] = $row;
      }
    }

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
    $statsPorConsultor = [];

    foreach ($rawCotizaciones as $row) {
      $idEmpRow = trim((string) ($row['id_empleado'] ?? ''));
      if ($idEmpRow === '') {
        $idEmpRow = 'Sin asignar';
      }

      $inmuebles = $parseInmuebles($row['inmuebles'] ?? null);
      $countInmuebles = count($inmuebles);

      $totalInmueblesRefs += $countInmuebles;
      if ($countInmuebles >= 3) {
        $cotizacionesCon3Plus++;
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

    $idsEmp = array_keys($statsPorConsultor);
    $nombresEmp = [];
    if (count($idsEmp) > 0) {
      $idsLookup = array_filter($idsEmp, function ($id) {
        return $id !== '' && $id !== 'Sin asignar';
      });
      if (count($idsLookup) > 0) {
        $idsEsc = array_map(function ($id) use ($db) {
          return "'" . $db->real_escape_string($id) . "'";
        }, $idsLookup);
        $tableFunc = DB_PREFIX . 'jet_cct_funcionarios';
        $resEmp = $db->query("
          SELECT id_empleado, nombre
          FROM {$tableFunc}
          WHERE id_empleado IN (" . implode(',', $idsEsc) . ")
        ");
        if ($resEmp) {
          while ($row = $resEmp->fetch_assoc()) {
            $nombresEmp[$row['id_empleado']] = $row['nombre'];
          }
        }
      }
    }

    $result = [];
    foreach ($statsPorConsultor as $idEmpRow => $stat) {
      $totalCot = (int) ($stat['total_cotizaciones'] ?? 0);
      $totalInm = (int) ($stat['total_inmuebles'] ?? 0);
      $cot3 = (int) ($stat['cotizaciones_3_plus'] ?? 0);
      $avgInm = $totalCot > 0 ? round($totalInm / $totalCot, 2) : 0;
      $pctCumpl = $totalCot > 0 ? round(($cot3 / $totalCot) * 100, 2) : 0;

      $consultorNombre =
        $nombresEmp[$idEmpRow] ?? ($idEmpRow !== '' ? $idEmpRow : 'Sin asignar');

      $result[] = [
        'consultor_id' => $idEmpRow,
        'consultor' => $consultorNombre,
        'total_cotizaciones' => $totalCot,
        'total_inmuebles' => $totalInm,
        'avg_inmuebles_por_cotizacion' => $avgInm,
        'cotizaciones_3_plus' => $cot3,
        'pct_cumplimiento' => $pctCumpl,
      ];
    }
    usort($result, function ($a, $b) {
      return ($b['total_cotizaciones'] ?? 0) <=> ($a['total_cotizaciones'] ?? 0);
    });

    $avgInmueblesGlobal = $totalCotizaciones > 0
      ? round($totalInmueblesRefs / $totalCotizaciones, 2)
      : 0;
    $pctCumplGlobal = $totalCotizaciones > 0
      ? round(($cotizacionesCon3Plus / $totalCotizaciones) * 100, 2)
      : 0;

    json([
      'data' => $result,
      'inmuebles_stats' => [
        'total_inmuebles_refs' => $totalInmueblesRefs,
        'avg_inmuebles_por_cotizacion' => $avgInmueblesGlobal,
        'cotizaciones_3_plus' => $cotizacionesCon3Plus,
        'pct_cumplimiento' => $pctCumplGlobal,
      ],
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ],
    ]);
  }

  /**
   * Contratos por semana
   */
  public static function contratosArrendamiento()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $dateExpr = self::buildDateExpr($db, $table, 'c', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $entregaExpr = self::buildDateExpr($db, $table, 'c', 'fecha_entrega', [], false);
    $entregaWhere = self::buildDateWhereExpr($db, $entregaExpr, $range);

    $sql = "
      SELECT 
        COALESCE(c.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COUNT(DISTINCT c._ID) as total_contratos,
        COUNT(DISTINCT CASE WHEN {$entregaWhere} THEN c._ID END) as entregados,
        SUM(CASE WHEN {$entregaWhere} THEN CAST(REPLACE(REPLACE(COALESCE(c.valor_canon, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) + CAST(REPLACE(REPLACE(COALESCE(c.valor_administracion, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_entregado
      FROM {$table} c
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = c.id_empleado
      WHERE {$dateWhere}
      GROUP BY c.id_empleado, consultor
      ORDER BY total_contratos DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    // Detalle de contratos en el rango
    $valorExpr = "
      CAST(REPLACE(REPLACE(COALESCE(c.valor_canon, '0'), '.', ''), ',', '.') AS DECIMAL(18,2))
      +
      CAST(REPLACE(REPLACE(COALESCE(c.valor_administracion, '0'), '.', ''), ',', '.') AS DECIMAL(18,2))
    ";
    $dateCol = 'fecha_entrega';
    $detalleSql = "
      SELECT 
        c._ID,
        COALESCE(c.id_empleado, 'Sin asignar') AS consultor_id,
        COALESCE(f.nombre, 'Sin nombre') AS consultor,
        FROM_UNIXTIME(c.{$dateCol}) AS fecha_entrega,
        c.sucursal,
        c.meses_contrato,
        c.valor_canon,
        c.valor_administracion,
        c.tasa_administracion,
        c.derechos_inmobiliarios,
        {$valorExpr} AS total_valor
      FROM {$table} c
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = c.id_empleado
      WHERE {$entregaWhere}
      ORDER BY c.{$dateCol} ASC
    ";

    $detalle = [];
    $detRes = $db->query($detalleSql);
    if ($detRes) {
      while ($row = $detRes->fetch_assoc()) {
        $detalle[] = $row;
      }
    }

    json([
      'data' => $result,
      'detalle' => $detalle,
      'rango' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
      ]
    ]);
  }

  /**
   * Estudios de aseguradoras por semana
   */
  public static function estudiosAseguradoras()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $table = DB_PREFIX . 'jet_cct_estudios_aseguradoras';
    $dateExpr = self::buildDateExpr($db, $table, 'e', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $estadoExpr = "LOWER(TRIM(COALESCE(e.estado, '')))";

    $sql = "
      SELECT 
        COALESCE(e.id_empleado, 'Sin asignar') as consultor_id,
        COALESCE(f.nombre, 'Sin nombre') as consultor,
        COUNT(DISTINCT e._ID) as total_estudios,
        COUNT(DISTINCT CASE WHEN {$estadoExpr} = 'aprobado' THEN e._ID END) as aprobados,
        COUNT(DISTINCT CASE WHEN {$estadoExpr} = 'desistido' THEN e._ID END) as desistidos,
        COUNT(DISTINCT CASE WHEN {$estadoExpr} = 'desaprobado' THEN e._ID END) as desaprobados,
        COUNT(DISTINCT CASE WHEN {$estadoExpr} = 'aplazado' THEN e._ID END) as aplazados,
        COUNT(DISTINCT CASE WHEN {$estadoExpr} = '' OR {$estadoExpr} NOT IN ('aprobado', 'desistido', 'desaprobado', 'aplazado') THEN e._ID END) as pendientes,
        SUM(CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2))) as total_valor,
        SUM(CASE WHEN {$estadoExpr} = 'aprobado' THEN CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_aprobados,
        SUM(CASE WHEN {$estadoExpr} = 'desistido' THEN CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_desistidos,
        SUM(CASE WHEN {$estadoExpr} = 'desaprobado' THEN CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_desaprobados,
        SUM(CASE WHEN {$estadoExpr} = 'aplazado' THEN CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_aplazados,
        SUM(CASE WHEN {$estadoExpr} = '' OR {$estadoExpr} NOT IN ('aprobado', 'desistido', 'desaprobado', 'aplazado') THEN CAST(REPLACE(REPLACE(COALESCE(e.valor, '0'), '.', ''), ',', '.') AS DECIMAL(18,2)) ELSE 0 END) as valor_pendientes
      FROM {$table} e
      LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f ON f.id_empleado = e.id_empleado
      WHERE {$dateWhere}
      GROUP BY e.id_empleado, consultor
      ORDER BY total_estudios DESC
    ";

    $result = [];
    if ($res = $db->query($sql)) {
      while ($row = $res->fetch_assoc()) {
        $result[] = $row;
      }
    }

    json(['data' => $result, 'rango' => [
      'start_date' => $range['start_date'],
      'end_date' => $range['end_date'],
    ]]);
  }

  /**
   * Debug: Muestra exactamente quÃ© parÃ¡metros se reciben y quÃ© se busca
   */
  public static function debug()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $endDate = clean_text(param('end_date', null));
    $range = self::getDateRange($startDate, $endDate);

    $tableTickets = DB_PREFIX . 'jet_cct_tickets';
    $dateExpr = self::buildDateExpr($db, $tableTickets, 't', 'fecha', [], false);
    $dateWhere = self::buildDateWhereExpr($db, $dateExpr, $range);
    $totalTickets = null;
    if ($res = $db->query("SELECT COUNT(*) as total FROM {$tableTickets} t WHERE {$dateWhere}")) {
      $row = $res->fetch_assoc();
      $totalTickets = $row['total'] ?? null;
    }

    $tablePre = DB_PREFIX . 'jet_cct_precaptaciones';
    $preDateExpr = self::buildDateExpr($db, $tablePre, 'p', 'fecha', [], false);
    $preDateWhere = self::buildDateWhereExpr($db, $preDateExpr, $range);
    $totalPre = null;
    if ($res = $db->query("SELECT COUNT(*) as total FROM {$tablePre} p WHERE {$preDateWhere}")) {
      $row = $res->fetch_assoc();
      $totalPre = $row['total'] ?? null;
    }

    $debug = [
      'request_received' => [
        'start_date_param' => $startDate,
        'end_date_param' => $endDate,
      ],
      'db_info' => [
        'database' => ($db->query('SELECT DATABASE() as db')->fetch_assoc()['db'] ?? null),
        'db_prefix' => DB_PREFIX,
      ],
      'calculated_range' => [
        'start_date' => $range['start_date'],
        'end_date' => $range['end_date'],
        'start_timestamp' => $range['start_timestamp'],
        'end_timestamp' => $range['end_timestamp'],
      ],
      'tickets_por_fecha' => [
        'table' => $tableTickets,
        'date_expr' => $dateExpr,
        'total_in_range' => $totalTickets,
      ],
      'precaptaciones_por_fecha' => [
        'table' => $tablePre,
        'date_expr' => $preDateExpr,
        'total_in_range' => $totalPre,
      ],
      'timestamps_readable' => [
        'start' => date('Y-m-d H:i:s', $range['start_timestamp']),
        'end' => date('Y-m-d H:i:s', $range['end_timestamp']),
      ],
      'current_time' => [
        'unix_timestamp' => time(),
        'readable' => date('Y-m-d H:i:s'),
      ]
    ];

    json(['debug' => $debug]);
  }

  /**
   * DiagnÃ³stico: Muestra quÃ© datos existen en las tablas
   */
  public static function diagnostico()
  {
    $db = db();
    $startDate = clean_text(param('start_date', null));
    $week = self::getWeekRange($startDate);
    $startTs = $week['start_timestamp'];
    $endTs = $week['end_timestamp'];

    $diagnostico = [
      'semana' => [
        'start_date' => $week['start_date'],
        'end_date' => $week['end_date'],
        'start_timestamp' => $startTs,
        'end_timestamp' => $endTs,
      ],
      'tablas' => []
    ];

    // Verificar cada tabla
    $tablas = [
      'jet_cct_tickets' => 'fecha',
      'jet_cct_precaptaciones' => 'fecha',
      'jet_cct_actualizaciones' => 'fecha',
      'jet_cct_retoques' => 'fecha',
      'jet_cct_inmuebles' => 'fecha_publicacion',
      'jet_cct_cct_llamadas' => 'fecha',
      'jet_cct_seguimiento_ticket' => 'fecha',
    ];

    foreach ($tablas as $tabla => $columnaFecha) {
      $tablaFull = DB_PREFIX . $tabla;

      // Total de registros en la tabla
      $sqlTotal = "SELECT COUNT(*) as total FROM {$tablaFull}";
      $rowTotal = $db->query($sqlTotal)->fetch_assoc();

      // Registros en el rango de la semana
      $sqlSemana = "
        SELECT COUNT(*) as total 
        FROM {$tablaFull} 
        WHERE {$columnaFecha} >= {$startTs} AND {$columnaFecha} <= {$endTs}
      ";
      $rowSemana = $db->query($sqlSemana)->fetch_assoc();

      // Primeros y Ãºltimos registros
      $sqlMinMax = "
        SELECT 
          MIN({$columnaFecha}) as min_timestamp,
          MAX({$columnaFecha}) as max_timestamp,
          FROM_UNIXTIME(MIN({$columnaFecha}), '%Y-%m-%d %H:%i:%s') as min_fecha,
          FROM_UNIXTIME(MAX({$columnaFecha}), '%Y-%m-%d %H:%i:%s') as max_fecha
        FROM {$tablaFull}
      ";
      $rowMinMax = $db->query($sqlMinMax)->fetch_assoc();

      // Registros con timestamp en rango
      $sqlDetalles = "
        SELECT 
          {$columnaFecha} as timestamp,
          FROM_UNIXTIME({$columnaFecha}, '%Y-%m-%d %H:%i:%s') as fecha,
          COUNT(*) as cantidad
        FROM {$tablaFull}
        WHERE {$columnaFecha} >= {$startTs} AND {$columnaFecha} <= {$endTs}
        GROUP BY DATE(FROM_UNIXTIME({$columnaFecha}))
        ORDER BY {$columnaFecha} DESC
      ";
      $resultDetalles = [];
      if ($res = $db->query($sqlDetalles)) {
        while ($row = $res->fetch_assoc()) {
          $resultDetalles[] = $row;
        }
      }

      $diagnostico['tablas'][$tabla] = [
        'columna_fecha' => $columnaFecha,
        'total_registros' => $rowTotal['total'],
        'registros_semana' => $rowSemana['total'],
        'rango_timestamps' => [
          'min_timestamp' => $rowMinMax['min_timestamp'],
          'max_timestamp' => $rowMinMax['max_timestamp'],
          'min_fecha' => $rowMinMax['min_fecha'],
          'max_fecha' => $rowMinMax['max_fecha'],
        ],
        'detalles_semana' => $resultDetalles
      ];
    }

    json(['diagnostico' => $diagnostico]);
  }

  /**
   * Obtiene el link del post de un inmueble
   * @param int $inmuebleId ID del inmueble
   * @return string URL del post
   */
  protected static function getInmuebleLink($inmuebleId)
  {
    // Si tienes un sistema de posts en WordPress que relaciona inmuebles con posts
    // Ajusta esta lÃ³gica segÃºn tu setup
    global $wpdb;
    $sql = "SELECT guid FROM {$wpdb->posts} WHERE post_parent = {$inmuebleId} AND post_type = 'inmueble' LIMIT 1";
    $result = $wpdb->get_var($sql);
    return $result ?: '#';
  }
}
