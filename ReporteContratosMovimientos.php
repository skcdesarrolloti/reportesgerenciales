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

class ReporteContratosMovimientos
{
  private static function fieldType($field)
  {
    $field = strtolower(trim((string) $field));
    $dateFields = [
      'fecha_entrega',
      'inicio_contrato',
      'fin_contrato',
      'fecha_recibo',
      'fecha_incremento_canon',
      'fecha_incremento_admin',
    ];
    $intFields = [
      'valor_administracion',
      'valor_canon',
      'tasa_administracion',
      'derechos_inmobiliarios',
      'meses_contrato',
    ];
    if (in_array($field, $dateFields, true)) return 'date_unix';
    if (in_array($field, $intFields, true)) return 'int';
    return 'text';
  }

  private static function parseIntLike($value)
  {
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') return null;
    if (is_numeric($raw)) return (int) round((float) $raw);

    $normalized = str_replace(['$', 'COP', 'cop', ' '], '', $raw);
    $normalized = preg_replace('/[^0-9,.\-]/', '', $normalized);
    if ($normalized === '' || in_array($normalized, ['-', '.', ','], true)) return null;

    if (strpos($normalized, '.') !== false && strpos($normalized, ',') !== false) {
      if (strrpos($normalized, ',') > strrpos($normalized, '.')) {
        $normalized = str_replace('.', '', $normalized);
        $normalized = str_replace(',', '.', $normalized);
      } else {
        $normalized = str_replace(',', '', $normalized);
      }
    } elseif (strpos($normalized, '.') !== false) {
      $parts = explode('.', $normalized);
      if (count($parts) > 2 || (count($parts) === 2 && strlen($parts[1]) === 3)) {
        $normalized = implode('', $parts);
      }
    } elseif (strpos($normalized, ',') !== false) {
      $parts = explode(',', $normalized);
      if (count($parts) > 2 || (count($parts) === 2 && strlen($parts[1]) === 3)) {
        $normalized = implode('', $parts);
      } else {
        $normalized = str_replace(',', '.', $normalized);
      }
    }

    if (!is_numeric($normalized)) return null;
    return (int) round((float) $normalized);
  }

  private static function parseUnixDate($value)
  {
    if ($value === null) return null;
    $raw = trim((string) $value);
    if ($raw === '') return null;

    if (preg_match('/^\d+$/', $raw)) {
      $n = (int) $raw;
      if ($n > 9999999999) {
        return (int) floor($n / 1000);
      }
      return $n > 0 ? $n : null;
    }

    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $raw, $m)) {
      $d = (int) $m[1];
      $mo = (int) $m[2];
      $y = (int) $m[3];
      $ts = mktime(0, 0, 0, $mo, $d, $y);
      return $ts > 0 ? (int) $ts : null;
    }

    $ts = strtotime($raw);
    if ($ts === false || $ts <= 0) return null;
    return (int) $ts;
  }

  private static function normalizeValueForField($field, $value)
  {
    $type = self::fieldType($field);
    if ($type === 'date_unix') {
      $v = self::parseUnixDate($value);
      if ($v === null || $v <= 0) {
        return ['ok' => false, 'reason' => 'fecha_invalida', 'value' => null];
      }
      return ['ok' => true, 'value' => (string) $v];
    }
    if ($type === 'int') {
      $v = self::parseIntLike($value);
      if ($v === null || $v <= 0) {
        return ['ok' => false, 'reason' => 'numero_invalido', 'value' => null];
      }
      return ['ok' => true, 'value' => (string) $v];
    }

    $text = trim((string) ($value ?? ''));
    if ($text === '') return ['ok' => false, 'reason' => 'texto_vacio', 'value' => null];
    return ['ok' => true, 'value' => $text];
  }

  private static function valuesEqualForField($field, $current, $next)
  {
    $type = self::fieldType($field);
    if ($type === 'date_unix' || $type === 'int') {
      return (int) $current === (int) $next;
    }
    return trim((string) $current) === trim((string) $next);
  }

  private static function mapCampoActualizacion($campo)
  {
    $campo = strtolower(trim((string) $campo));
    $map = [
      'contrato' => 'contrato',
      'estado' => 'estado',
      'numero_inmueble_simi' => 'id_inmueble_data',
      'id_inmueble_data' => 'id_inmueble_data',
      'fecha_entrega' => 'fecha_entrega',
      'inicio_contrato' => 'inicio_contrato',
      'fin_contrato' => 'fin_contrato',
      'fecha_recibo' => 'fecha_recibo',
      'valor_administracion' => 'valor_administracion',
      'valor_canon' => 'valor_canon',
      'tasa_administracion' => 'tasa_administracion',
      'derechos_inmobiliarios' => 'derechos_inmobiliarios',
      'meses_contrato' => 'meses_contrato',
      'fecha_incremento' => 'fecha_incremento_canon',
      'fecha_incremento_canon' => 'fecha_incremento_canon',
      'ipc' => 'porcentaje_incremento_canon',
      'numero_solicitud' => 'numero_solicitud',
      'aseguradora' => 'aseguradora',
    ];
    return $map[$campo] ?? '';
  }

  private static function isMissingValueForField($field, $value)
  {
    $type = self::fieldType($field);
    if ($type === 'date_unix' || $type === 'int') {
      $n = is_numeric($value) ? (int) $value : 0;
      return $n <= 0;
    }
    $raw = strtolower(trim((string) ($value ?? '')));
    return $raw === '' || in_array($raw, ['sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'], true);
  }

  public static function actualizarPendientesConsolidacion()
  {
    $db = db();
    $table = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $payload = json_body();
    $items = [];
    $soloFaltantes = true;

    if (isset($payload['items']) && is_array($payload['items'])) {
      $items = $payload['items'];
      $soloFaltantes = !isset($payload['solo_faltantes']) ? true : (bool) $payload['solo_faltantes'];
    } else {
      $rawItems = param('items', []);
      if (is_string($rawItems)) {
        $decoded = json_decode($rawItems, true);
        if (is_array($decoded)) {
          $rawItems = $decoded;
        }
      }
      if (is_array($rawItems)) {
        $items = $rawItems;
      }
      $soloFaltantes = (bool) param('solo_faltantes', true);
    }

    if (count($items) === 0) {
      json([
        'success' => false,
        'message' => 'No se recibieron items para actualizar',
        'content_type' => isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : '',
      ], 400);
    }

    $resumen = [
      'total_items' => count($items),
      'actualizados' => 0,
      'sin_cambios' => 0,
      'errores' => 0,
    ];
    $detalle = [];

    foreach ($items as $item) {
      $id = isset($item['_ID']) ? (int) $item['_ID'] : 0;
      $campos = isset($item['campos']) && is_array($item['campos']) ? $item['campos'] : [];
      if ($id <= 0) {
        $resumen['errores']++;
        $detalle[] = [
          '_ID' => $id,
          'status' => 'error',
          'message' => 'ID invalido',
        ];
        continue;
      }

      $sqlRow = "SELECT * FROM {$table} WHERE `_ID` = {$id} LIMIT 1";
      $rowRes = $db->query($sqlRow);
      $row = $rowRes ? $rowRes->fetch_assoc() : null;
      if (!$row) {
        $resumen['errores']++;
        $detalle[] = [
          '_ID' => $id,
          'status' => 'error',
          'message' => 'Contrato no encontrado',
        ];
        continue;
      }

      $updates = [];
      $aplicados = [];
      $omitidos = [];

      foreach ($campos as $campoIn => $nuevoValor) {
        $campoDb = self::mapCampoActualizacion($campoIn);
        if ($campoDb === '') {
          $omitidos[] = [
            'campo' => (string) $campoIn,
            'motivo' => 'campo_no_permitido',
          ];
          continue;
        }

        $norm = self::normalizeValueForField($campoDb, $nuevoValor);
        if (!$norm['ok']) {
          $omitidos[] = [
            'campo' => $campoDb,
            'motivo' => $norm['reason'],
          ];
          continue;
        }
        $nuevoNormalizado = $norm['value'];

        $actual = $row[$campoDb] ?? null;
        if ($soloFaltantes && !self::isMissingValueForField($campoDb, $actual)) {
          $omitidos[] = [
            'campo' => $campoDb,
            'motivo' => 'ya_tiene_valor',
          ];
          continue;
        }

        if (self::valuesEqualForField($campoDb, $actual, $nuevoNormalizado)) {
          $omitidos[] = [
            'campo' => $campoDb,
            'motivo' => 'sin_cambio',
          ];
          continue;
        }

        $updates[$campoDb] = (string) $nuevoNormalizado;
        $aplicados[] = [
          'campo' => $campoDb,
          'anterior' => $actual,
          'nuevo' => $nuevoNormalizado,
        ];
      }

      if (count($updates) === 0) {
        $resumen['sin_cambios']++;
        $detalle[] = [
          '_ID' => $id,
          'status' => 'sin_cambios',
          'aplicados' => [],
          'omitidos' => $omitidos,
        ];
        continue;
      }

      $sets = [];
      foreach ($updates as $col => $val) {
        $sets[] = "`" . $db->real_escape_string($col) . "` = '" . $db->real_escape_string((string) $val) . "'";
      }
      $sqlUpdate = "UPDATE {$table} SET " . implode(', ', $sets) . " WHERE `_ID` = {$id}";
      $ok = $db->query($sqlUpdate);
      if (!$ok) {
        $resumen['errores']++;
        $detalle[] = [
          '_ID' => $id,
          'status' => 'error',
          'message' => $db->error,
          'aplicados' => [],
          'omitidos' => $omitidos,
        ];
        continue;
      }

      $resumen['actualizados']++;
      $detalle[] = [
        '_ID' => $id,
        'status' => 'actualizado',
        'aplicados' => $aplicados,
        'omitidos' => $omitidos,
      ];
    }

    json([
      'success' => true,
      'resumen' => $resumen,
      'detalle' => $detalle,
    ]);
  }

  private static function valorCanonExpr()
  {
    return "
      CAST(
        REPLACE(
          REPLACE(
            REPLACE(
              REPLACE(
                REPLACE(TRIM(COALESCE(e.valor_canon, '0')), '$', ''),
                'COP',
                ''
              ),
              ' ',
              ''
            ),
            '.',
            ''
          ),
          ',',
          '.'
        ) AS DECIMAL(15,2)
      )
    ";
  }

  private static function fechaIngresoExpr()
  {
    return "
      CASE
        WHEN e.fecha_entrega IS NOT NULL AND e.fecha_entrega > 0 THEN e.fecha_entrega
        WHEN e.inicio_contrato IS NOT NULL AND e.inicio_contrato > 0 THEN e.inicio_contrato
        ELSE NULL
      END
    ";
  }

  private static function fechaEgresoExpr()
  {
    return "
      CASE
        WHEN e.fecha_recibo IS NOT NULL AND e.fecha_recibo > 0 THEN e.fecha_recibo
        WHEN e.fin_contrato IS NOT NULL AND e.fin_contrato > 0 THEN e.fin_contrato
        ELSE NULL
      END
    ";
  }

  private static function estadoNormExpr()
  {
    return "LOWER(TRIM(COALESCE(e.estado, '')))";
  }

  private static function queryAll($db, $sql)
  {
    $res = $db->query($sql);
    if (!$res) {
      json([
        'error' => true,
        'detail' => $db->error,
        'query' => $sql,
      ], 500);
    }
    return fetch_all_assoc($res);
  }

  private static function parseYear()
  {
    $yearRaw = param('year', null);
    if ($yearRaw === null || trim((string) $yearRaw) === '') {
      return null;
    }
    $year = (int) $yearRaw;
    return $year > 0 ? $year : null;
  }

  private static function whereBase($db)
  {
    $parts = [];

    $idEmpleado = param('id_empleado', null);
    $tipoInmueble = param('tipo_inmueble', null);
    $destinacion = param('destinacion_inmueble', null);
    $sucursal = param('sucursal', null);

    if ($idEmpleado) {
      $safe = $db->real_escape_string($idEmpleado);
      $parts[] = "e.id_empleado = '{$safe}'";
    }
    if ($tipoInmueble) {
      $safe = $db->real_escape_string($tipoInmueble);
      $parts[] = "e.tipo_inmueble = '{$safe}'";
    }
    if ($destinacion) {
      $safe = $db->real_escape_string($destinacion);
      $parts[] = "e.destinacion_inmueble = '{$safe}'";
    }
    if ($sucursal) {
      $safe = $db->real_escape_string($sucursal);
      $parts[] = "e.sucursal = '{$safe}'";
    }

    return "WHERE " . (count($parts) ? implode(" AND ", $parts) : "1=1");
  }

  private static function buildRowsByYearMap($rows, $countKey, $valueKey)
  {
    $out = [];
    foreach ($rows as $row) {
      $year = (int) ($row['year'] ?? 0);
      if ($year <= 0) continue;
      $out[$year] = [
        $countKey => (int) ($row['total'] ?? 0),
        $valueKey => (float) ($row['total_valor'] ?? 0),
      ];
    }
    return $out;
  }

  public static function ocupaciones()
  {
    self::estadisticas('ocupaciones');
  }

  public static function desocupaciones()
  {
    self::estadisticas('desocupaciones');
  }

  public static function consolidacion()
  {
    $db = db();
    $table = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    $whereBase = self::whereBase($db);

    $estadoNormExpr = self::estadoNormExpr();
    $fechaSalidaExpr = self::fechaEgresoExpr();
    $isDesocupadoExpr = "(
      {$estadoNormExpr} LIKE '%recibido%'
      OR {$estadoNormExpr} LIKE '%desocup%'
      OR {$estadoNormExpr} LIKE '%desist%'
    )";
    $segmentoExpr = "
      CASE
        WHEN {$isDesocupadoExpr} THEN 'desocupado'
        WHEN ({$fechaSalidaExpr}) IS NOT NULL AND ({$fechaSalidaExpr}) > UNIX_TIMESTAMP(NOW()) THEN 'por_desocupar'
        ELSE 'actual'
      END
    ";

    $sql = "
      SELECT
        e._ID,
        e.contrato,
        e.id_inmueble,
        e.id_inmueble_data,
        e.direccion,
        e.arrendatario,
        e.estado,
        e.tasa_administracion,
        e.derechos_inmobiliarios,
        e.valor_canon,
        e.valor_administracion,
        e.meses_contrato,
        e.sucursal,
        e.id_empleado,
        e.fecha_entrega,
        e.inicio_contrato,
        e.fecha_recibo,
        e.fin_contrato,
        e.fecha_incremento_admin,
        e.fecha_incremento_canon,
        e.porcentaje_incremento_admin,
        e.porcentaje_incremento_canon,
        e.numero_solicitud,
        e.aseguradora,
        {$fechaSalidaExpr} AS fecha_salida_estimada,
        {$segmentoExpr} AS segmento_arrendado
      FROM {$table} e
      {$whereBase}
      ORDER BY e._ID DESC
      LIMIT 10000
    ";

    $rowsRaw = self::queryAll($db, $sql);
    $nowTs = time();

    $rows = array_map(function ($row) use ($nowTs) {
      $fechaSalida = isset($row['fecha_salida_estimada']) ? (int) $row['fecha_salida_estimada'] : null;
      $diasParaSalida = null;
      if ($fechaSalida !== null && $fechaSalida > 0) {
        $diasParaSalida = (int) floor(($fechaSalida - $nowTs) / 86400);
      }

      return [
        '_ID' => (int) ($row['_ID'] ?? 0),
        'contrato' => $row['contrato'] ?? '',
        'id_inmueble' => $row['id_inmueble'] ?? '',
        'id_inmueble_data' => $row['id_inmueble_data'] ?? '',
        'numero_inmueble_simi' => ($row['id_inmueble_data'] ?? '') !== '' ? ($row['id_inmueble_data'] ?? '') : ($row['id_inmueble'] ?? ''),
        'direccion' => $row['direccion'] ?? '',
        'arrendatario' => $row['arrendatario'] ?? '',
        'estado' => $row['estado'] ?? '',
        'tasa_administracion' => $row['tasa_administracion'] ?? '',
        'derechos_inmobiliarios' => $row['derechos_inmobiliarios'] ?? '',
        'valor_canon' => $row['valor_canon'] ?? '',
        'valor_administracion' => $row['valor_administracion'] ?? '',
        'meses_contrato' => $row['meses_contrato'] ?? '',
        'sucursal' => $row['sucursal'] ?? '',
        'id_empleado' => $row['id_empleado'] ?? '',
        'fecha_entrega' => isset($row['fecha_entrega']) ? (int) $row['fecha_entrega'] : null,
        'inicio_contrato' => isset($row['inicio_contrato']) ? (int) $row['inicio_contrato'] : null,
        'fecha_recibo' => isset($row['fecha_recibo']) ? (int) $row['fecha_recibo'] : null,
        'fin_contrato' => isset($row['fin_contrato']) ? (int) $row['fin_contrato'] : null,
        'fecha_incremento_admin' => isset($row['fecha_incremento_admin']) ? (int) $row['fecha_incremento_admin'] : null,
        'fecha_incremento_canon' => isset($row['fecha_incremento_canon']) ? (int) $row['fecha_incremento_canon'] : null,
        'fecha_incremento' => (isset($row['fecha_incremento_canon']) && (int) $row['fecha_incremento_canon'] > 0)
          ? (int) $row['fecha_incremento_canon']
          : (isset($row['fecha_incremento_admin']) ? (int) $row['fecha_incremento_admin'] : null),
        'porcentaje_incremento_admin' => $row['porcentaje_incremento_admin'] ?? '',
        'porcentaje_incremento_canon' => $row['porcentaje_incremento_canon'] ?? '',
        'ipc' => ($row['porcentaje_incremento_canon'] ?? '') !== '' ? ($row['porcentaje_incremento_canon'] ?? '') : ($row['porcentaje_incremento_admin'] ?? ''),
        'numero_solicitud' => $row['numero_solicitud'] ?? '',
        'aseguradora' => $row['aseguradora'] ?? '',
        'fecha_salida_estimada' => $fechaSalida !== null && $fechaSalida > 0 ? $fechaSalida : null,
        'dias_para_salida' => $diasParaSalida,
        'segmento_arrendado' => $row['segmento_arrendado'] ?? 'actual',
      ];
    }, $rowsRaw);

    $resumen = [
      'total_contratos' => count($rows),
      'arrendados_actuales' => 0,
      'arrendados_por_desocupar' => 0,
      'desocupados' => 0,
    ];

    $arrendadosActuales = [];
    $arrendadosPorDesocupar = [];
    $desocupados = [];

    foreach ($rows as $row) {
      $segmento = $row['segmento_arrendado'];
      if ($segmento === 'desocupado') {
        $resumen['desocupados']++;
        $desocupados[] = $row;
      } elseif ($segmento === 'por_desocupar') {
        $resumen['arrendados_por_desocupar']++;
        $arrendadosPorDesocupar[] = $row;
      } else {
        $resumen['arrendados_actuales']++;
        $arrendadosActuales[] = $row;
      }
    }

    json([
      'success' => true,
      'fuente_db' => $table,
      'resumen' => $resumen,
      'arrendados_actuales' => $arrendadosActuales,
      'arrendados_por_desocupar' => $arrendadosPorDesocupar,
      'desocupados' => $desocupados,
      'registros' => $rows,
    ]);
  }

  public static function estadisticas($modo = 'ocupaciones')
  {
    $db = db();
    $table = DB_PREFIX . 'jet_cct_contratos_arrendamiento';

    $year = self::parseYear();
    $whereBase = self::whereBase($db);

    $valorCanonExpr = self::valorCanonExpr();
    $fechaIngresoExpr = self::fechaIngresoExpr();
    $fechaEgresoExpr = self::fechaEgresoExpr();
    $estadoNormExpr = self::estadoNormExpr();

    $condIngreso = "({$estadoNormExpr} LIKE '%entregado%')";
    $condEgreso = "({$estadoNormExpr} LIKE '%recibido%' OR {$estadoNormExpr} LIKE '%desist%')";

    $fechaModoExpr = $modo === 'desocupaciones' ? $fechaEgresoExpr : $fechaIngresoExpr;
    $condModo = $modo === 'desocupaciones' ? $condEgreso : $condIngreso;

    $canonRawExpr = "LOWER(TRIM(COALESCE(e.valor_canon, '')))";
    $canonNormExpr = "
      REPLACE(
        REPLACE(
          REPLACE(
            REPLACE(
              REPLACE(TRIM(COALESCE(e.valor_canon, '')), '$', ''),
              'COP',
              ''
            ),
            ' ',
            ''
          ),
          '.',
          ''
        ),
        ',',
        '.'
      )
    ";
    $errFechaExpr = "(($fechaModoExpr) IS NULL OR ($fechaModoExpr) <= 0)";
    $errCanonExpr = "(
      {$canonRawExpr} IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-')
      OR ({$canonNormExpr}) NOT REGEXP '^-?[0-9]+(\\\\.[0-9]+)?$'
    )";
    $contratoNoAsignadoExpr = "(LOWER(TRIM(COALESCE(e.contrato, ''))) = 'no asignado')";
    $errContratoExpr = "(LOWER(TRIM(COALESCE(e.contrato, ''))) IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'))";
    $errArrendatarioExpr = "(LOWER(TRIM(COALESCE(e.arrendatario, ''))) IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'))";
    $errTipoExpr = "(LOWER(TRIM(COALESCE(e.tipo_inmueble, ''))) IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'))";
    $errDestinoExpr = "(LOWER(TRIM(COALESCE(e.destinacion_inmueble, ''))) IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'))";
    $errSucursalExpr = "(LOWER(TRIM(COALESCE(e.sucursal, ''))) IN ('', 'sin dato', 'n/a', 'na', 'null', 'undefined', 'nan', '-'))";
    $errAnyExpr = "(
      {$errFechaExpr}
      OR {$errCanonExpr}
      OR {$errContratoExpr}
      OR {$errArrendatarioExpr}
      OR {$errTipoExpr}
      OR {$errDestinoExpr}
      OR {$errSucursalExpr}
    )";

    $whereModo = "{$whereBase} AND {$condModo} AND ({$fechaModoExpr}) IS NOT NULL";
    if ($year !== null) {
      $whereModo .= " AND YEAR(FROM_UNIXTIME({$fechaModoExpr})) = {$year}";
    }

    $whereIngreso = "{$whereBase} AND {$condIngreso} AND ({$fechaIngresoExpr}) IS NOT NULL";
    $whereEgreso = "{$whereBase} AND {$condEgreso} AND ({$fechaEgresoExpr}) IS NOT NULL";
    if ($year !== null) {
      $whereIngreso .= " AND YEAR(FROM_UNIXTIME({$fechaIngresoExpr})) = {$year}";
      $whereEgreso .= " AND YEAR(FROM_UNIXTIME({$fechaEgresoExpr})) = {$year}";
    }

    $wherePendientes = "{$whereBase} AND {$condModo}";
    if ($year !== null) {
      $wherePendientes .= " AND (({$fechaModoExpr}) IS NULL OR YEAR(FROM_UNIXTIME({$fechaModoExpr})) = {$year})";
    }
    $wherePendientes .= " AND NOT {$contratoNoAsignadoExpr}";
    $wherePendientes .= " AND {$errAnyExpr}";

    $sqlTotales = "
      SELECT
        COUNT(*) AS total_eventos,
        SUM({$valorCanonExpr}) AS total_valor,
        AVG({$valorCanonExpr}) AS promedio_valor
      FROM {$table} e
      {$whereModo}
    ";

    $sqlMensual = "
      SELECT
        MONTH(FROM_UNIXTIME({$fechaModoExpr})) AS month,
        COUNT(*) AS total,
        SUM({$valorCanonExpr}) AS total_valor
      FROM {$table} e
      {$whereModo}
      GROUP BY MONTH(FROM_UNIXTIME({$fechaModoExpr}))
      ORDER BY month ASC
    ";

    $sqlAnual = "
      SELECT
        YEAR(FROM_UNIXTIME({$fechaModoExpr})) AS year,
        COUNT(*) AS total,
        SUM({$valorCanonExpr}) AS total_valor
      FROM {$table} e
      {$whereModo}
      GROUP BY YEAR(FROM_UNIXTIME({$fechaModoExpr}))
      ORDER BY year ASC
    ";

    $sqlIngresoAnual = "
      SELECT
        YEAR(FROM_UNIXTIME({$fechaIngresoExpr})) AS year,
        COUNT(*) AS total,
        SUM({$valorCanonExpr}) AS total_valor
      FROM {$table} e
      {$whereIngreso}
      GROUP BY YEAR(FROM_UNIXTIME({$fechaIngresoExpr}))
      ORDER BY year ASC
    ";

    $sqlEgresoAnual = "
      SELECT
        YEAR(FROM_UNIXTIME({$fechaEgresoExpr})) AS year,
        COUNT(*) AS total,
        SUM({$valorCanonExpr}) AS total_valor
      FROM {$table} e
      {$whereEgreso}
      GROUP BY YEAR(FROM_UNIXTIME({$fechaEgresoExpr}))
      ORDER BY year ASC
    ";

    $sqlPorTipo = "
      SELECT
        COALESCE(NULLIF(TRIM(e.tipo_inmueble), ''), 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} e
      {$whereModo}
      GROUP BY categoria
      ORDER BY total DESC
      LIMIT 20
    ";

    $sqlPorDestino = "
      SELECT
        COALESCE(NULLIF(TRIM(e.destinacion_inmueble), ''), 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} e
      {$whereModo}
      GROUP BY categoria
      ORDER BY total DESC
      LIMIT 20
    ";

    $sqlPorSucursal = "
      SELECT
        COALESCE(NULLIF(TRIM(e.sucursal), ''), 'Sin dato') AS categoria,
        COUNT(*) AS total
      FROM {$table} e
      {$whereModo}
      GROUP BY categoria
      ORDER BY total DESC
      LIMIT 20
    ";

    $sqlListado = "
      SELECT
        e._ID,
        e.contrato,
        e.arrendatario,
        e.direccion,
        e.id_empleado,
        e.sucursal,
        e.tipo_inmueble,
        e.destinacion_inmueble,
        e.estado,
        e.valor_canon,
        {$fechaModoExpr} AS fecha_evento
      FROM {$table} e
      {$whereModo}
      ORDER BY fecha_evento DESC
      LIMIT 250
    ";

    $sqlPendientes = "
      SELECT
        e._ID,
        e.contrato,
        e.arrendatario,
        e.direccion,
        e.id_empleado,
        e.sucursal,
        e.tipo_inmueble,
        e.destinacion_inmueble,
        e.estado,
        e.valor_canon,
        {$fechaModoExpr} AS fecha_evento,
        IF({$errFechaExpr}, 1, 0) AS err_fecha,
        IF({$errCanonExpr}, 1, 0) AS err_valor_canon,
        IF({$errContratoExpr}, 1, 0) AS err_contrato,
        IF({$errArrendatarioExpr}, 1, 0) AS err_arrendatario,
        IF({$errTipoExpr}, 1, 0) AS err_tipo_inmueble,
        IF({$errDestinoExpr}, 1, 0) AS err_destinacion,
        IF({$errSucursalExpr}, 1, 0) AS err_sucursal
      FROM {$table} e
      {$wherePendientes}
      ORDER BY IF({$errFechaExpr}, 1, 0) DESC, fecha_evento DESC
      LIMIT 250
    ";

    $sqlCatalogoTipo = "
      SELECT DISTINCT COALESCE(NULLIF(TRIM(e.tipo_inmueble), ''), 'Sin dato') AS categoria
      FROM {$table} e
      {$whereBase}
      ORDER BY categoria ASC
    ";

    $sqlCatalogoDestino = "
      SELECT DISTINCT COALESCE(NULLIF(TRIM(e.destinacion_inmueble), ''), 'Sin dato') AS categoria
      FROM {$table} e
      {$whereBase}
      ORDER BY categoria ASC
    ";

    $sqlCatalogoSucursal = "
      SELECT DISTINCT COALESCE(NULLIF(TRIM(e.sucursal), ''), 'Sin dato') AS categoria
      FROM {$table} e
      {$whereBase}
      ORDER BY categoria ASC
    ";

    $totalesRaw = self::queryAll($db, $sqlTotales);
    $serieMensual = self::queryAll($db, $sqlMensual);
    $serieAnual = self::queryAll($db, $sqlAnual);
    $ingresosAnual = self::queryAll($db, $sqlIngresoAnual);
    $egresosAnual = self::queryAll($db, $sqlEgresoAnual);
    $porTipo = self::queryAll($db, $sqlPorTipo);
    $porDestino = self::queryAll($db, $sqlPorDestino);
    $porSucursal = self::queryAll($db, $sqlPorSucursal);
    $listado = self::queryAll($db, $sqlListado);
    $listadoPendientes = self::queryAll($db, $sqlPendientes);
    $catalogoTipo = self::queryAll($db, $sqlCatalogoTipo);
    $catalogoDestino = self::queryAll($db, $sqlCatalogoDestino);
    $catalogoSucursal = self::queryAll($db, $sqlCatalogoSucursal);

    $ingresosMap = self::buildRowsByYearMap($ingresosAnual, 'contratos_nuevos', 'valor_nuevos');
    $egresosMap = self::buildRowsByYearMap($egresosAnual, 'contratos_expirados', 'valor_expirados');
    $years = array_unique(array_merge(array_keys($ingresosMap), array_keys($egresosMap)));
    sort($years);

    $tablaAnual = [];
    foreach ($years as $yr) {
      $n = $ingresosMap[$yr] ?? ['contratos_nuevos' => 0, 'valor_nuevos' => 0];
      $e = $egresosMap[$yr] ?? ['contratos_expirados' => 0, 'valor_expirados' => 0];
      $tablaAnual[] = [
        'year' => (int) $yr,
        'contratos_nuevos' => (int) $n['contratos_nuevos'],
        'valor_nuevos' => (float) $n['valor_nuevos'],
        'contratos_expirados' => (int) $e['contratos_expirados'],
        'valor_expirados' => (float) $e['valor_expirados'],
        'diferencia_valor' => (float) $n['valor_nuevos'] - (float) $e['valor_expirados'],
      ];
    }

    $totales = $totalesRaw[0] ?? [];
    $totalEventos = (int) ($totales['total_eventos'] ?? 0);
    $totalValor = (float) ($totales['total_valor'] ?? 0);
    $promedioValor = (float) ($totales['promedio_valor'] ?? 0);

    $mapPct = function ($rows) use ($totalEventos) {
      return array_map(function ($row) use ($totalEventos) {
        $total = (int) ($row['total'] ?? 0);
        return [
          'categoria' => $row['categoria'] ?? 'Sin dato',
          'total' => $total,
          'porcentaje' => $totalEventos > 0 ? round(($total / $totalEventos) * 100, 2) : 0,
        ];
      }, $rows);
    };

    $resumenPendientes = [
      'total' => count($listadoPendientes),
      'con_fecha_pendiente' => 0,
      'con_valor_canon_pendiente' => 0,
      'con_contrato_pendiente' => 0,
      'con_arrendatario_pendiente' => 0,
      'con_tipo_inmueble_pendiente' => 0,
      'con_destinacion_pendiente' => 0,
      'con_sucursal_pendiente' => 0,
    ];

    foreach ($listadoPendientes as $row) {
      if ((int) ($row['err_fecha'] ?? 0) === 1) $resumenPendientes['con_fecha_pendiente']++;
      if ((int) ($row['err_valor_canon'] ?? 0) === 1) $resumenPendientes['con_valor_canon_pendiente']++;
      if ((int) ($row['err_contrato'] ?? 0) === 1) $resumenPendientes['con_contrato_pendiente']++;
      if ((int) ($row['err_arrendatario'] ?? 0) === 1) $resumenPendientes['con_arrendatario_pendiente']++;
      if ((int) ($row['err_tipo_inmueble'] ?? 0) === 1) $resumenPendientes['con_tipo_inmueble_pendiente']++;
      if ((int) ($row['err_destinacion'] ?? 0) === 1) $resumenPendientes['con_destinacion_pendiente']++;
      if ((int) ($row['err_sucursal'] ?? 0) === 1) $resumenPendientes['con_sucursal_pendiente']++;
    }

    json([
      'success' => true,
      'modo' => $modo,
      'year' => $year,
      'totales' => [
        'total_eventos' => $totalEventos,
        'total_valor' => $totalValor,
        'promedio_valor' => $promedioValor,
      ],
      'serie_mensual_eventos' => array_map(function ($row) {
        return [
          'month' => (int) ($row['month'] ?? 0),
          'total' => (int) ($row['total'] ?? 0),
          'total_valor' => (float) ($row['total_valor'] ?? 0),
        ];
      }, $serieMensual),
      'serie_anual_eventos' => array_map(function ($row) {
        return [
          'year' => (int) ($row['year'] ?? 0),
          'total' => (int) ($row['total'] ?? 0),
          'total_valor' => (float) ($row['total_valor'] ?? 0),
        ];
      }, $serieAnual),
      'tabla_anual' => $tablaAnual,
      'por_tipo_inmueble' => $mapPct($porTipo),
      'por_destinacion' => $mapPct($porDestino),
      'por_sucursal' => $mapPct($porSucursal),
      'catalogos' => [
        'tipo_inmueble' => $catalogoTipo,
        'destinacion_inmueble' => $catalogoDestino,
        'sucursal' => $catalogoSucursal,
      ],
      'listado' => array_map(function ($row) {
        return [
          '_ID' => (int) ($row['_ID'] ?? 0),
          'contrato' => $row['contrato'] ?? '',
          'arrendatario' => $row['arrendatario'] ?? '',
          'direccion' => $row['direccion'] ?? '',
          'id_empleado' => $row['id_empleado'] ?? '',
          'sucursal' => $row['sucursal'] ?? '',
          'tipo_inmueble' => $row['tipo_inmueble'] ?? '',
          'destinacion_inmueble' => $row['destinacion_inmueble'] ?? '',
          'estado' => $row['estado'] ?? '',
          'valor_canon' => $row['valor_canon'] ?? '',
          'fecha_evento' => isset($row['fecha_evento']) ? (int) $row['fecha_evento'] : null,
        ];
      }, $listado),
      'resumen_pendientes' => $resumenPendientes,
      'listado_pendientes' => array_map(function ($row) {
        $errores = [];
        if ((int) ($row['err_fecha'] ?? 0) === 1) $errores[] = 'Fecha evento pendiente';
        if ((int) ($row['err_valor_canon'] ?? 0) === 1) $errores[] = 'Valor canon pendiente/invalido';
        if ((int) ($row['err_contrato'] ?? 0) === 1) $errores[] = 'Contrato pendiente/invalido';
        if ((int) ($row['err_arrendatario'] ?? 0) === 1) $errores[] = 'Arrendatario pendiente/invalido';
        if ((int) ($row['err_tipo_inmueble'] ?? 0) === 1) $errores[] = 'Tipo inmueble pendiente/invalido';
        if ((int) ($row['err_destinacion'] ?? 0) === 1) $errores[] = 'Destinacion pendiente/invalida';
        if ((int) ($row['err_sucursal'] ?? 0) === 1) $errores[] = 'Sucursal pendiente/invalida';

        return [
          '_ID' => (int) ($row['_ID'] ?? 0),
          'contrato' => $row['contrato'] ?? '',
          'arrendatario' => $row['arrendatario'] ?? '',
          'direccion' => $row['direccion'] ?? '',
          'id_empleado' => $row['id_empleado'] ?? '',
          'sucursal' => $row['sucursal'] ?? '',
          'tipo_inmueble' => $row['tipo_inmueble'] ?? '',
          'destinacion_inmueble' => $row['destinacion_inmueble'] ?? '',
          'estado' => $row['estado'] ?? '',
          'valor_canon' => $row['valor_canon'] ?? '',
          'fecha_evento' => isset($row['fecha_evento']) ? (int) $row['fecha_evento'] : null,
          'errores' => $errores,
        ];
      }, $listadoPendientes),
    ]);
  }
}
