<?php

class ReporteMantenimiento
{
  private static function dateExpr(string $alias, string $column): string
  {
    $field = $alias . '.`' . $column . '`';
    return "CASE
      WHEN {$field} IS NULL OR TRIM(CAST({$field} AS CHAR)) = '' THEN NULL
      WHEN TRIM(CAST({$field} AS CHAR)) REGEXP '^[0-9]{9,13}$'
        THEN FROM_UNIXTIME(
          CASE
            WHEN CAST({$field} AS UNSIGNED) > 9999999999
              THEN CAST({$field} AS UNSIGNED) / 1000
            ELSE CAST({$field} AS UNSIGNED)
          END
        )
      ELSE COALESCE(
        STR_TO_DATE(CAST({$field} AS CHAR), '%Y-%m-%d %H:%i:%s'),
        STR_TO_DATE(CAST({$field} AS CHAR), '%Y-%m-%d'),
        STR_TO_DATE(CAST({$field} AS CHAR), '%d/%m/%Y')
      )
    END";
  }

  private static function normalizeMonth($value): ?int
  {
    if ($value === null || $value === '' || (int) $value <= 0) return null;
    return max(1, min(12, (int) $value));
  }

  private static function periodCondition(string $dateExpr, int $year, ?int $month, ?int $monthFrom, ?int $monthTo): string
  {
    $parts = [
      "{$dateExpr} IS NOT NULL",
      "YEAR({$dateExpr}) = {$year}",
    ];
    if ($monthFrom !== null && $monthTo !== null) {
      $parts[] = "MONTH({$dateExpr}) BETWEEN {$monthFrom} AND {$monthTo}";
    } elseif ($month !== null) {
      $parts[] = "MONTH({$dateExpr}) = {$month}";
    }
    return '(' . implode(' AND ', $parts) . ')';
  }

  private static function query(mysqli $db, string $sql): array
  {
    $result = $db->query($sql);
    if (!$result) {
      json(['error' => true, 'message' => 'No se pudo consultar mantenimiento', 'detail' => $db->error], 500);
    }
    return fetch_all_assoc($result);
  }

  private static function number($value): float
  {
    if ($value === null || $value === '') return 0.0;
    if (is_numeric($value)) return (float) $value;
    $clean = preg_replace('/[^0-9,.-]/', '', (string) $value);
    if ($clean === null || $clean === '') return 0.0;
    if (str_contains($clean, ',') && str_contains($clean, '.')) {
      $clean = str_replace('.', '', $clean);
      $clean = str_replace(',', '.', $clean);
    } elseif (str_contains($clean, ',')) {
      $clean = str_replace(',', '.', $clean);
    }
    return is_numeric($clean) ? (float) $clean : 0.0;
  }

  private static function yes($value): bool
  {
    $key = mb_strtolower(trim((string) $value), 'UTF-8');
    return in_array($key, ['si', 'sí', '1', 'true'], true);
  }

  private static function quotationStatus($value): string
  {
    $raw = trim((string) $value);
    $key = mb_strtolower($raw, 'UTF-8');
    if ($key === '') return 'Sin estado';
    if (str_contains($key, 'desaprob') || str_contains($key, 'rechaz')) return 'Desaprobada';
    if (str_contains($key, 'aprob')) return 'Aprobada';
    if (str_contains($key, 'esperando') || str_contains($key, 'pendiente')) return 'Esperando respuesta';
    if (str_contains($key, 'finaliz') || str_contains($key, 'cerrad')) return 'Finalizada';
    return $raw;
  }

  private static function damageItems($serialized): array
  {
    $raw = trim((string) $serialized);
    if ($raw === '') return [];
    $decoded = @unserialize($raw, ['allowed_classes' => false]);
    if (!is_array($decoded)) return [];
    $items = [];
    foreach ($decoded as $item) {
      if (!is_array($item)) continue;
      $areas = [];
      foreach (['area_afectada_1', 'area_afectada_2', 'area_afectada_3', 'area_afectada_4'] as $field) {
        $value = trim(strip_tags((string) ($item[$field] ?? '')));
        if ($value !== '') $areas[] = $value;
      }
      $items[] = [
        'areas' => array_values(array_unique($areas)),
        'descripcion' => trim(preg_replace('/\s+/', ' ', strip_tags((string) ($item['descripcion_dano'] ?? '')))),
        'consecuencia' => trim(preg_replace('/\s+/', ' ', strip_tags((string) ($item['consecuencia'] ?? '')))),
        'nivel' => trim((string) ($item['nivel_dano'] ?? '')),
        'atencion' => trim((string) ($item['tiempo_atencion'] ?? '')),
        'responsable' => trim((string) ($item['a_quien_corresponde'] ?? '')),
      ];
    }
    return $items;
  }

  private static function emptyTotals(): array
  {
    return [
      'revisiones' => 0,
      'con_dano' => 0,
      'sin_dano' => 0,
      'con_cotizacion' => 0,
      'sin_cotizacion' => 0,
      'cotizaciones' => 0,
      'cotizaciones_enviadas' => 0,
      'cotizaciones_no_enviadas' => 0,
      'aprobadas' => 0,
      'esperando_respuesta' => 0,
      'desaprobadas' => 0,
      'finalizadas' => 0,
      'sin_estado' => 0,
      'valor_cotizado' => 0,
      'valor_aceptado' => 0,
      'valor_aprobado' => 0,
      'valor_finalizado' => 0,
      'valor_administracion_potencial' => 0,
      'valor_administracion_aceptada' => 0,
      'promedio_cotizacion' => 0,
      'porcentaje_administracion_promedio' => 0,
      'saldo_obra_aceptado' => 0,
      'saldo_materiales_aceptado' => 0,
      'saldo_maquinarias_aceptado' => 0,
      'saldo_otros_aceptado' => 0,
      'tasa_cotizacion' => 0,
      'tasa_envio' => 0,
      'tasa_aceptacion' => 0,
    ];
  }

  /** Solo suma las cotizaciones aceptadas: aprobadas y finalizadas. */
  public static function resumirAdministracion(array $filas): array
  {
    $resumen = ['total_administracion' => 0.0, 'cotizaciones' => 0];
    foreach ($filas as $fila) {
      if (!in_array(self::quotationStatus($fila['estado'] ?? ''), ['Aprobada', 'Finalizada'], true)) continue;
      $resumen['total_administracion'] += self::number($fila['total_admon'] ?? 0);
      $resumen['cotizaciones']++;
    }
    return $resumen;
  }

  /** La administracion se gana al aceptar: mes de respuesta, o de la cotizacion si no tiene respuesta. */
  public static function administracionGanada(): void
  {
    $db = db();
    $mes = (int) param('mes_num', (int) date('n'));
    $year = (int) param('year', (int) date('Y'));
    if ($mes < 1 || $mes > 12) {
      json(['success' => false, 'message' => 'mes_num inválido'], 400);
    }
    $tabla = DB_PREFIX . 'jet_cct_cotizacion_mantenimiento';
    $fecha = 'COALESCE(' . self::dateExpr('q', 'fecha_respuesta') . ', ' . self::dateExpr('q', 'fecha') . ')';
    $periodo = self::periodCondition($fecha, $year, $mes, null, null);
    $filas = self::query($db, "SELECT q.estado, q.total_admon FROM {$tabla} q WHERE {$periodo}");
    json(array_merge(['success' => true, 'mes_num' => $mes, 'year' => $year], self::resumirAdministracion($filas)));
  }

  /** Técnico cuyos reportes administrativos son el gasto del mantenimiento (como el panel inmobiliario). */
  const TECNICO_MANTENIMIENTO = 'Alvaro Florez De Oro';

  private static function nameKey(string $name): string
  {
    $name = strtr(mb_strtolower($name, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/\s+/u', ' ', $name));
  }

  /** Pesos enteros de una columna guardada como "30933" o "30933.00". */
  private static function stored($value): int
  {
    return max(0, (int) round((float) (preg_replace('/[^\d.\-]/', '', (string) $value) ?? '')));
  }

  /** Valor del servicio según la categoría del reporte (igual que AdministrativeReportsService::serviceValue). */
  private static function serviceValue(array $row): int
  {
    $values = [
      'valor_mantenimiento' => self::stored($row['valor_mantenimiento'] ?? 0),
      'valor_otro' => self::stored($row['valor_otro'] ?? 0),
      'valor_revision' => self::stored($row['valor_revision'] ?? 0),
    ];
    $categoria = mb_strtolower((string) ($row['categoria'] ?? ''), 'UTF-8');
    $columna = str_contains($categoria, 'mantenimiento') ? 'valor_mantenimiento'
      : ((str_contains($categoria, 'otro') || str_contains($categoria, 'adicional')) ? 'valor_otro' : 'valor_revision');
    if ($values[$columna] > 0) return $values[$columna];
    foreach ($values as $v) {
      if ($v > 0) return $v;
    }
    return 0;
  }

  /**
   * GET reportes/mantenimiento/gastos?year=Y
   * Gasto del mantenimiento: reportes administrativos del técnico de mantenimiento cuya categoría es una revisión
   * preventiva o correctiva, por mes de su fecha (o de creación), pagados o no. Mismas reglas que el costo-beneficio
   * del panel inmobiliario (MaintenanceCostBenefitReport, scope mantenimiento). El ingreso (administración de las
   * cotizaciones aprobadas) sale de reportes/mantenimiento.
   */
  public static function gastos(): void
  {
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $tabla = DB_PREFIX . 'jet_cct_reportes_administrativos';
    $existe = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    $mensual = [];
    for ($m = 1; $m <= 12; $m++) {
      foreach (['preventiva', 'correctiva'] as $tipo) {
        $mensual["{$m}|{$tipo}"] = ['month' => $m, 'tipo' => $tipo, 'registros' => 0, 'servicio' => 0, 'transporte' => 0, 'total' => 0, 'pagado' => 0, 'en_cobro' => 0, 'sin_cobrar' => 0];
      }
    }
    $sinFecha = ['registros' => 0, 'total' => 0];
    $tecnicoEncontrado = false;
    if ($existe && $existe->num_rows > 0) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $filas = self::query($db, "
        SELECT r.*, f.nombre AS nombre_funcionario
        FROM `{$tabla}` r
        LEFT JOIN (SELECT TRIM(COALESCE(id_empleado, '')) AS emp, MAX(nombre) AS nombre FROM `{$func}` GROUP BY emp) f
          ON f.emp = TRIM(COALESCE(r.id_empleado, ''))
      ");
      $tecnico = self::nameKey(self::TECNICO_MANTENIMIENTO);
      $zona = new DateTimeZone('America/Bogota');
      foreach ($filas as $row) {
        $nombre = trim((string) ($row['nombre_funcionario'] ?? '')) ?: trim((string) ($row['creador'] ?? ''));
        if (self::nameKey($nombre) !== $tecnico) continue;
        $tecnicoEncontrado = true;
        $categoria = self::nameKey((string) ($row['categoria'] ?? ''));
        $tipo = str_contains($categoria, 'prevent') ? 'preventiva' : (str_contains($categoria, 'correctiva') ? 'correctiva' : null);
        if ($tipo === null) continue;
        $servicio = self::serviceValue($row);
        $transporte = self::stored($row['transporte'] ?? 0);
        $valor = self::stored($row['valor'] ?? 0);
        $total = $valor > 0 ? $valor : $servicio + $transporte;
        $ts = 0;
        foreach ([$row['fecha'] ?? '', $row['cct_created'] ?? ''] as $f) {
          $f = trim((string) $f);
          if ($f === '') continue;
          $ts = ctype_digit($f) ? (int) $f : (int) strtotime($f);
          if ($ts > 9999999999) $ts = (int) floor($ts / 1000);
          if ($ts > 0) break;
        }
        if ($ts <= 0) {
          $sinFecha['registros']++;
          $sinFecha['total'] += $total;
          continue;
        }
        $fecha = (new DateTimeImmutable('@' . $ts))->setTimezone($zona);
        if ((int) $fecha->format('Y') !== $year) continue;
        $k = ((int) $fecha->format('n')) . '|' . $tipo;
        $mensual[$k]['registros']++;
        $mensual[$k]['servicio'] += $servicio;
        $mensual[$k]['transporte'] += $transporte;
        $mensual[$k]['total'] += $total;
        $pagado = strcasecmp(trim((string) ($row['fue_pagado'] ?? '')), 'Si') === 0;
        $exportado = strcasecmp(trim((string) ($row['exportado'] ?? '')), 'Si') === 0;
        $mensual[$k][$pagado ? 'pagado' : ($exportado ? 'en_cobro' : 'sin_cobrar')] += $total;
      }
    }
    json([
      'success' => true,
      'year' => $year,
      'tecnico' => self::TECNICO_MANTENIMIENTO,
      'tecnico_encontrado' => $tecnicoEncontrado,
      'mensual' => array_values($mensual),
      'sin_fecha' => $sinFecha,
    ]);
  }

  public static function estadisticas(): void
  {
    $db = db();
    $mode = strtolower(trim((string) param('mode', 'preventiva')));
    if (!in_array($mode, ['preventiva', 'correctiva'], true)) $mode = 'preventiva';

    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $month = self::normalizeMonth(param('month', null));
    $monthFrom = self::normalizeMonth(param('month_from', null));
    $monthTo = self::normalizeMonth(param('month_to', null));
    if ($monthFrom !== null && $monthTo !== null && $monthFrom > $monthTo) {
      [$monthFrom, $monthTo] = [$monthTo, $monthFrom];
    }
    if ($monthFrom !== null && $monthTo !== null) $month = null;

    $revisionTable = DB_PREFIX . ($mode === 'preventiva'
      ? 'jet_cct_revision_preventiva'
      : 'jet_cct_revision_correctiva');
    $quotationTable = DB_PREFIX . 'jet_cct_cotizacion_mantenimiento';
    $employeeTable = DB_PREFIX . 'jet_cct_funcionarios';
    $typeLabel = $mode === 'preventiva' ? 'Preventiva' : 'Correctiva';
    $typeEsc = $db->real_escape_string($typeLabel);
    $revisionDate = self::dateExpr('r', 'fecha');
    $quotationDate = self::dateExpr('q', 'fecha');
    $revisionPeriod = self::periodCondition($revisionDate, $year, $month, $monthFrom, $monthTo);
    $quotationPeriod = self::periodCondition($quotationDate, $year, $month, $monthFrom, $monthTo);

    $damageExpr = $mode === 'preventiva'
      ? "CASE WHEN UPPER(TRIM(COALESCE(r.encontro_danos, ''))) = 'SI' THEN 'Con daño' WHEN UPPER(TRIM(COALESCE(r.encontro_danos, ''))) = 'NO' THEN 'Sin daño' ELSE 'Sin dato' END"
      : "'Con daño'";
    $revisionSentExpr = $mode === 'preventiva' ? "COALESCE(NULLIF(TRIM(r.se_envio), ''), 'Sin dato')" : "'No aplica'";
    $recommendationsExpr = $mode === 'preventiva' ? "COALESCE(r.recomendaciones, '')" : "''";

    $revisionRows = self::query($db, "
      SELECT
        r._ID,
        MONTH({$revisionDate}) AS month,
        DATE_FORMAT({$revisionDate}, '%Y-%m-%d') AS fecha,
        COALESCE(NULLIF(TRIM(r.id_ticket), ''), '') AS id_ticket,
        COALESCE(NULLIF(TRIM(r.id_inmueble), ''), '') AS id_inmueble,
        COALESCE(NULLIF(TRIM(r.id_contrato), ''), '') AS id_contrato,
        COALESCE(NULLIF(TRIM(r.inmueble), ''), '') AS inmueble,
        COALESCE(NULLIF(TRIM(r.direccion), ''), '') AS direccion,
        COALESCE(NULLIF(TRIM(r.sucursal), ''), '') AS sucursal,
        COALESCE(NULLIF(TRIM(r.id_empleado), ''), '') AS id_empleado,
        COALESCE(NULLIF(TRIM(f.nombre), ''), NULLIF(TRIM(r.creador), ''), NULLIF(TRIM(r.coordinador), ''), 'Sin funcionario') AS funcionario,
        COALESCE(NULLIF(TRIM(r.coordinador), ''), '') AS coordinador,
        {$damageExpr} AS dano,
        COALESCE(NULLIF(TRIM(r.tiene_cotizacion), ''), 'Sin dato') AS tiene_cotizacion_registrado,
        {$revisionSentExpr} AS revision_enviada,
        {$recommendationsExpr} AS recomendaciones,
        COALESCE(r.evaluacion_de_danos, '') AS evaluacion_de_danos
      FROM {$revisionTable} r
      LEFT JOIN {$employeeTable} f
        ON TRIM(CAST(f.id_empleado AS CHAR)) = TRIM(CAST(r.id_empleado AS CHAR))
      WHERE {$revisionPeriod}
      ORDER BY {$revisionDate} DESC, r._ID DESC
    ");

    $quotationRows = self::query($db, "
      SELECT
        q._ID,
        q.id_revision,
        MONTH({$quotationDate}) AS month,
        DATE_FORMAT({$quotationDate}, '%Y-%m-%d') AS fecha,
        DATE_FORMAT(" . self::dateExpr('q', 'fecha_envio') . ", '%Y-%m-%d') AS fecha_envio,
        DATE_FORMAT(" . self::dateExpr('q', 'fecha_respuesta') . ", '%Y-%m-%d') AS fecha_respuesta,
        COALESCE(NULLIF(TRIM(q.estado), ''), 'Sin estado') AS estado,
        COALESCE(NULLIF(TRIM(q.se_envio), ''), 'Sin dato') AS se_envio,
        COALESCE(NULLIF(TRIM(q.categoria_cotizacion), ''), 'Sin tipo') AS categoria_cotizacion,
        COALESCE(NULLIF(TRIM(q.tipo_mantenimiento), ''), '{$typeEsc}') AS tipo_mantenimiento,
        COALESCE(NULLIF(TRIM(q.motivo), ''), '') AS motivo,
        COALESCE(NULLIF(TRIM(q.observacion_respuesta), ''), '') AS observacion_respuesta,
        COALESCE(NULLIF(TRIM(q.ejecutado), ''), '') AS ejecutado,
        COALESCE(NULLIF(TRIM(q.financiacion), ''), '') AS financiacion,
        COALESCE(NULLIF(TRIM(q.duracion), ''), '') AS duracion,
        COALESCE(NULLIF(TRIM(q.valides_oferta), ''), '') AS valides_oferta,
        COALESCE(NULLIF(TRIM(q.tuvo_seguimiento), ''), 'Sin dato') AS tuvo_seguimiento,
        COALESCE(NULLIF(TRIM(q.id_acta_satisfaccion), ''), '') AS id_acta_satisfaccion,
        q.total,
        q.total_admon,
        q.porcentaje_admon,
        q.saldo_obra,
        q.saldo_materiales,
        q.saldo_maquinarias,
        q.saldo_otros_costo
      FROM {$quotationTable} q
      JOIN {$revisionTable} r
        ON TRIM(CAST(q.id_revision AS CHAR)) = CAST(r._ID AS CHAR)
       AND UPPER(TRIM(COALESCE(q.tipo_mantenimiento, ''))) = UPPER('{$typeEsc}')
      WHERE {$revisionPeriod}
      ORDER BY {$quotationDate} DESC, q._ID DESC
    ");

    $cases = [];
    foreach ($revisionRows as $row) {
      $id = (string) $row['_ID'];
      $cases[$id] = [
        'id' => (int) $row['_ID'],
        'month' => (int) ($row['month'] ?? 0),
        'fecha' => $row['fecha'],
        'id_ticket' => $row['id_ticket'],
        'id_inmueble' => $row['id_inmueble'],
        'id_contrato' => $row['id_contrato'],
        'inmueble' => $row['inmueble'],
        'direccion' => $row['direccion'],
        'sucursal' => $row['sucursal'],
        'id_empleado' => $row['id_empleado'],
        'funcionario' => $row['funcionario'],
        'coordinador' => $row['coordinador'],
        'dano' => $row['dano'],
        'tiene_cotizacion_registrado' => $row['tiene_cotizacion_registrado'],
        'revision_enviada' => $row['revision_enviada'],
        'recomendaciones' => trim(preg_replace('/\s+/', ' ', strip_tags((string) $row['recomendaciones']))),
        'danos' => self::damageItems($row['evaluacion_de_danos']),
        'cotizaciones' => [],
      ];
    }

    foreach ($quotationRows as $row) {
      $revisionId = trim((string) $row['id_revision']);
      if (!isset($cases[$revisionId])) continue;
      $status = self::quotationStatus($row['estado']);
      $total = self::number($row['total']);
      $admin = self::number($row['total_admon']);
      $cases[$revisionId]['cotizaciones'][] = [
        'id' => (int) $row['_ID'],
        'month' => (int) ($row['month'] ?? 0),
        'fecha' => $row['fecha'],
        'fecha_envio' => $row['fecha_envio'],
        'fecha_respuesta' => $row['fecha_respuesta'],
        'estado' => $status,
        'se_envio' => self::yes($row['se_envio']) ? 'Sí' : 'No',
        'categoria' => $row['categoria_cotizacion'],
        'tipo_mantenimiento' => $typeLabel,
        'motivo' => $row['motivo'],
        'observacion_respuesta' => $row['observacion_respuesta'],
        'ejecutado' => $row['ejecutado'],
        'financiacion' => $row['financiacion'],
        'duracion' => $row['duracion'],
        'validez' => $row['valides_oferta'],
        'tuvo_seguimiento' => $row['tuvo_seguimiento'],
        'id_acta_satisfaccion' => $row['id_acta_satisfaccion'],
        'total' => $total,
        'total_administracion' => $admin,
        'porcentaje_administracion' => self::number($row['porcentaje_admon']),
        'saldo_obra' => self::number($row['saldo_obra']),
        'saldo_materiales' => self::number($row['saldo_materiales']),
        'saldo_maquinarias' => self::number($row['saldo_maquinarias']),
        'saldo_otros' => self::number($row['saldo_otros_costo']),
      ];
    }

    $totals = self::emptyTotals();
    $monthly = [];
    for ($m = 1; $m <= 12; $m++) {
      $monthly[$m] = [
        'month' => $m,
        'revisiones' => 0,
        'con_dano' => 0,
        'sin_dano' => 0,
        'con_cotizacion' => 0,
        'sin_cotizacion' => 0,
        'cotizaciones' => 0,
        'valor_cotizado' => 0,
        'valor_aceptado' => 0,
      ];
    }
    $status = [];
    $categories = [];
    $send = ['Enviadas' => 0, 'No enviadas' => 0];
    $adminPercentSum = 0.0;
    $adminPercentCount = 0;
    $quotationCountForAverage = 0;
    $flagMismatches = 0;

    foreach ($cases as &$case) {
      $m = (int) $case['month'];
      $hasQuotation = count($case['cotizaciones']) > 0;
      $case['tiene_cotizacion'] = $hasQuotation ? 'Sí' : 'No';
      $case['total_cotizado'] = 0;
      $case['total_aceptado'] = 0;
      $case['total_administracion_producida'] = 0;
      $case['estados_cotizacion'] = [];
      $case['cotizaciones_enviadas'] = 0;
      $totals['revisiones']++;
      if ($case['dano'] === 'Con daño') $totals['con_dano']++;
      elseif ($case['dano'] === 'Sin daño') $totals['sin_dano']++;
      if ($hasQuotation) $totals['con_cotizacion']++;
      else $totals['sin_cotizacion']++;
      if (self::yes($case['tiene_cotizacion_registrado']) !== $hasQuotation) $flagMismatches++;
      if (isset($monthly[$m])) {
        $monthly[$m]['revisiones']++;
        $monthly[$m][$case['dano'] === 'Con daño' ? 'con_dano' : 'sin_dano']++;
        $monthly[$m][$hasQuotation ? 'con_cotizacion' : 'sin_cotizacion']++;
      }

      foreach ($case['cotizaciones'] as $quotation) {
        $accepted = in_array($quotation['estado'], ['Aprobada', 'Finalizada'], true);
        $totals['cotizaciones']++;
        $quotationCountForAverage++;
        $totals['valor_cotizado'] += $quotation['total'];
        $totals['valor_administracion_potencial'] += $quotation['total_administracion'];
        $case['total_cotizado'] += $quotation['total'];
        if ($quotation['se_envio'] === 'Sí') {
          $totals['cotizaciones_enviadas']++;
          $case['cotizaciones_enviadas']++;
          $send['Enviadas']++;
        } else {
          $totals['cotizaciones_no_enviadas']++;
          $send['No enviadas']++;
        }
        $state = $quotation['estado'];
        $status[$state] = $status[$state] ?? ['categoria' => $state, 'total' => 0, 'valor' => 0, 'administracion' => 0];
        $status[$state]['total']++;
        $status[$state]['valor'] += $quotation['total'];
        $status[$state]['administracion'] += $quotation['total_administracion'];
        $category = $quotation['categoria'];
        $categories[$category] = $categories[$category] ?? ['categoria' => $category, 'total' => 0, 'valor' => 0];
        $categories[$category]['total']++;
        $categories[$category]['valor'] += $quotation['total'];
        $case['estados_cotizacion'][$state] = true;
        if ($state === 'Aprobada') {
          $totals['aprobadas']++;
          $totals['valor_aprobado'] += $quotation['total'];
        } elseif ($state === 'Esperando respuesta') $totals['esperando_respuesta']++;
        elseif ($state === 'Desaprobada') $totals['desaprobadas']++;
        elseif ($state === 'Finalizada') {
          $totals['finalizadas']++;
          $totals['valor_finalizado'] += $quotation['total'];
        } else $totals['sin_estado']++;
        if ($accepted) {
          $totals['valor_aceptado'] += $quotation['total'];
          $totals['valor_administracion_aceptada'] += $quotation['total_administracion'];
          $totals['saldo_obra_aceptado'] += $quotation['saldo_obra'];
          $totals['saldo_materiales_aceptado'] += $quotation['saldo_materiales'];
          $totals['saldo_maquinarias_aceptado'] += $quotation['saldo_maquinarias'];
          $totals['saldo_otros_aceptado'] += $quotation['saldo_otros'];
          $case['total_aceptado'] += $quotation['total'];
          $case['total_administracion_producida'] += $quotation['total_administracion'];
        }
        if ($quotation['porcentaje_administracion'] > 0) {
          $adminPercentSum += $quotation['porcentaje_administracion'];
          $adminPercentCount++;
        }
        if (isset($monthly[$m])) {
          $monthly[$m]['cotizaciones']++;
          $monthly[$m]['valor_cotizado'] += $quotation['total'];
          if ($accepted) $monthly[$m]['valor_aceptado'] += $quotation['total'];
        }
      }
      $case['estados_cotizacion'] = array_keys($case['estados_cotizacion']);
    }
    unset($case);

    $totals['promedio_cotizacion'] = $quotationCountForAverage > 0
      ? round($totals['valor_cotizado'] / $quotationCountForAverage, 2)
      : 0;
    $totals['porcentaje_administracion_promedio'] = $adminPercentCount > 0
      ? round($adminPercentSum / $adminPercentCount, 2)
      : 0;
    $totals['tasa_cotizacion'] = $totals['revisiones'] > 0
      ? round($totals['con_cotizacion'] * 100 / $totals['revisiones'], 2)
      : 0;
    $totals['tasa_envio'] = $totals['cotizaciones'] > 0
      ? round($totals['cotizaciones_enviadas'] * 100 / $totals['cotizaciones'], 2)
      : 0;
    $totals['tasa_aceptacion'] = $totals['cotizaciones_enviadas'] > 0
      ? round(($totals['aprobadas'] + $totals['finalizadas']) * 100 / $totals['cotizaciones_enviadas'], 2)
      : 0;

    foreach ($monthly as &$row) {
      $row['tasa_cotizacion'] = $row['revisiones'] > 0
        ? round($row['con_cotizacion'] * 100 / $row['revisiones'], 2)
        : 0;
    }
    unset($row);

    $statusRows = array_values($status);
    usort($statusRows, fn($a, $b) => $b['total'] <=> $a['total']);
    $categoryRows = array_values($categories);
    usort($categoryRows, fn($a, $b) => $b['total'] <=> $a['total']);

    $orphanRows = self::query($db, "
      SELECT COUNT(*) AS total
      FROM {$quotationTable} q
      LEFT JOIN {$revisionTable} r
        ON TRIM(CAST(q.id_revision AS CHAR)) = CAST(r._ID AS CHAR)
      WHERE UPPER(TRIM(COALESCE(q.tipo_mantenimiento, ''))) = UPPER('{$typeEsc}')
        AND {$quotationPeriod}
        AND r._ID IS NULL
    ");

    json([
      'success' => true,
      'mode' => $mode,
      'year' => $year,
      'totales' => $totals,
      'mensual' => array_values($monthly),
      'estados' => $statusRows,
      'tipos_cotizacion' => $categoryRows,
      'envio' => [
        ['categoria' => 'Enviadas', 'total' => $send['Enviadas']],
        ['categoria' => 'No enviadas', 'total' => $send['No enviadas']],
      ],
      'casos' => array_values($cases),
      'calidad' => [
        'discrepancias_marcacion' => $flagMismatches,
        'cotizaciones_sin_revision' => (int) ($orphanRows[0]['total'] ?? 0),
        'criterio_relacion' => 'id_revision + tipo_mantenimiento',
      ],
      'filters' => [
        'year' => $year,
        'month' => $month,
        'month_from' => $monthFrom,
        'month_to' => $monthTo,
      ],
    ]);
  }
}
