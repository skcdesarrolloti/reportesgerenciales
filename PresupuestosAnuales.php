<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class PresupuestosAnuales
{
  protected static $columnCache = [];

  protected static function table()
  {
    return DB_PREFIX . 'jet_cct_presupuestos_anuales';
  }

  protected static function tableDetalle()
  {
    return DB_PREFIX . 'jet_cct_presupuestos';
  }

  protected static function areasTable()
  {
    return DB_PREFIX . 'jet_cct_areas_presupuesto';
  }

  protected static function tiposTable()
  {
    return DB_PREFIX . 'jet_cct_tipos_presupuesto';
  }

  protected static function hasColumn($table, $column)
  {
    $key = $table . '|' . $column;
    if (array_key_exists($key, self::$columnCache)) {
      return self::$columnCache[$key];
    }

    $db = db();
    $tableEsc = $db->real_escape_string($table);
    $colEsc = $db->real_escape_string($column);
    $res = $db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$colEsc}'");
    $exists = $res && $res->num_rows > 0;
    if ($res) {
      $res->free();
    }
    self::$columnCache[$key] = $exists;
    return $exists;
  }

  protected static function resolveAreaIdByName($db, $area)
  {
    $txt = trim((string)$area);
    if ($txt === '') return 0;
    $esc = $db->real_escape_string($txt);
    $sql = "SELECT `_ID`
            FROM " . self::areasTable() . "
            WHERE LOWER(TRIM(nombre_area)) = LOWER(TRIM('{$esc}'))
            LIMIT 1";
    $res = $db->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_assoc();
    $res->free();
    return $row ? (int)$row['_ID'] : 0;
  }

  protected static function resolveAreaNameById($db, $idArea)
  {
    $id = (int)$idArea;
    if ($id <= 0) return '';
    $sql = "SELECT nombre_area FROM " . self::areasTable() . " WHERE `_ID` = {$id} LIMIT 1";
    $res = $db->query($sql);
    if (!$res) return '';
    $row = $res->fetch_assoc();
    $res->free();
    return trim((string)($row['nombre_area'] ?? ''));
  }

  protected static function resolveTipoIdByName($db, $tipo, $area = '')
  {
    $txt = trim((string)$tipo);
    if ($txt === '') return 0;
    $tipoEsc = $db->real_escape_string($txt);
    $where = "LOWER(TRIM(nombre_tipo)) = LOWER(TRIM('{$tipoEsc}'))";

    $areaTxt = trim((string)$area);
    if ($areaTxt !== '') {
      $areaEsc = $db->real_escape_string($areaTxt);
      $where .= " AND LOWER(TRIM(area)) = LOWER(TRIM('{$areaEsc}'))";
    }

    $sql = "SELECT `_ID`
            FROM " . self::tiposTable() . "
            WHERE {$where}
            ORDER BY `_ID` ASC
            LIMIT 1";
    $res = $db->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_assoc();
    $res->free();
    return $row ? (int)$row['_ID'] : 0;
  }

  protected static function resolveTipoNameById($db, $idTipo)
  {
    $id = (int)$idTipo;
    if ($id <= 0) return '';
    $sql = "SELECT nombre_tipo FROM " . self::tiposTable() . " WHERE `_ID` = {$id} LIMIT 1";
    $res = $db->query($sql);
    if (!$res) return '';
    $row = $res->fetch_assoc();
    $res->free();
    return trim((string)($row['nombre_tipo'] ?? ''));
  }

  protected static function normalizeAreaTipoFromPayload($db, $payload)
  {
    $idArea = (int)($payload['id_area'] ?? 0);
    $idTipo = (int)($payload['id_tipo'] ?? 0);
    $area = clean_text($payload['area'] ?? '');
    $tipo = clean_text($payload['tipo_presupuesto'] ?? '');

    if ($area === '' && $idArea > 0) {
      $area = self::resolveAreaNameById($db, $idArea);
    }
    if ($tipo === '' && $idTipo > 0) {
      $tipo = self::resolveTipoNameById($db, $idTipo);
    }
    if ($idArea <= 0 && $area !== '') {
      $idArea = self::resolveAreaIdByName($db, $area);
    }
    if ($idTipo <= 0 && $tipo !== '') {
      $idTipo = self::resolveTipoIdByName($db, $tipo, $area);
    }

    return [
      'id_area' => $idArea,
      'id_tipo' => $idTipo,
      'area' => trim((string)$area),
      'tipo_presupuesto' => trim((string)$tipo),
    ];
  }

  // GET /presupuestos/resumen?year=2025
  /* =====================================================
      REGLAS DE AGREGACIÓN POR TIPO
      - Saldo (Oferta inmobiliaria en cantidad): es un inventario al cierre de
        cada mes; el total del año es el último mes con meta, no la suma.
      - Porcentaje (Efectividad de precaptación): metas en %; entre funcionarios
        se promedian y el total del año es el promedio.
      - El resto se suma.
  ===================================================== */
  public static function normalizarTipo($tipo)
  {
    $t = strtolower(trim((string)$tipo));
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']);
    return preg_replace('/\s+/', ' ', $t);
  }

  public static function esTipoSaldo($tipo, $tipoValor = 'cantidad')
  {
    return self::normalizarTipo($tipo) === 'oferta inmobiliaria' && $tipoValor !== 'valor';
  }

  public static function esTipoPorcentaje($tipo)
  {
    return strpos(self::normalizarTipo($tipo), 'efectividad de precaptacion') === 0;
  }

  /** Total del año de una fila de 12 meses según el tipo. */
  public static function totalAnual(array $meses, $tipo, $tipoValor)
  {
    if (self::esTipoSaldo($tipo, $tipoValor)) {
      $ultimo = 0;
      for ($m = 1; $m <= 12; $m++) {
        if ((float)($meses[$m] ?? 0) != 0.0) $ultimo = (float)$meses[$m];
      }
      return $ultimo;
    }
    if (self::esTipoPorcentaje($tipo)) {
      $conDato = array_filter(array_map('floatval', array_values($meses)), function ($v) { return $v > 0; });
      return $conDato ? array_sum($conDato) / count($conDato) : 0;
    }
    return array_sum(array_map('floatval', array_values($meses)));
  }

  /** Expresión SQL de agregación de la cantidad entre funcionarios para un mes. */
  protected static function sqlAgregadoCantidad($alias = 'p')
  {
    return "COALESCE(CASE WHEN LOWER({$alias}.tipo_presupuesto) LIKE 'efectividad de precaptaci%'"
      . " THEN AVG(NULLIF({$alias}.cantidad, 0)) ELSE SUM({$alias}.cantidad) END, 0)";
  }

  public static function listarResumen()
  {
    $db   = db();
    $year = (int) param('year', date('Y'));

    $tableAnual = self::table();
    $hasAreaId = self::hasColumn($tableAnual, 'id_area');
    $hasTipoId = self::hasColumn($tableAnual, 'id_tipo');

    $groupCols = ['year', 'month', 'area', 'tipo_presupuesto', 'tipo_valor', 'currency', 'origen'];

    $sql = "
      SELECT
        year,
        month,
        area,
        tipo_presupuesto,
        tipo_valor,
        origen,
        " . ($hasAreaId ? "MAX(CASE WHEN id_area IS NULL OR id_area = 0 THEN NULL ELSE id_area END) AS id_area," : "") . "
        " . ($hasTipoId ? "MAX(CASE WHEN id_tipo IS NULL OR id_tipo = 0 THEN NULL ELSE id_tipo END) AS id_tipo," : "") . "
        SUM(cantidad) AS cantidad,
        SUM(amount)   AS amount,
        currency
      FROM {$tableAnual}
      WHERE year = {$year}
      GROUP BY " . implode(', ', $groupCols) . "
      ORDER BY area ASC, tipo_presupuesto ASC, month ASC
    ";

    $res = $db->query($sql);
    if (!$res) {
      json([
        'error'   => true,
        'message' => 'Error al consultar resumen anual',
        'detail'  => $db->error,
      ], 500);
    }

    // Se arma por origen y luego el ajuste manual reemplaza al calculado (no se suman).
    $porOrigen = ['manual' => [], 'sistema' => []];
    foreach (fetch_all_assoc($res) as $r) {
      $origen = ($r['origen'] ?? '') === 'manual' ? 'manual' : 'sistema';
      $key = (string)$r['area'] . '||' . (string)$r['tipo_presupuesto'] . '||' . (string)$r['tipo_valor'];
      if (!isset($porOrigen[$origen][$key])) {
        $idArea = isset($r['id_area']) ? (int)$r['id_area'] : 0;
        $idTipo = isset($r['id_tipo']) ? (int)$r['id_tipo'] : 0;
        $porOrigen[$origen][$key] = [
          'year'             => (int)$r['year'],
          'id_area'          => $idArea > 0 ? $idArea : null,
          'id_tipo'          => $idTipo > 0 ? $idTipo : null,
          'area'             => $r['area'],
          'tipo_presupuesto' => $r['tipo_presupuesto'],
          'tipo_valor'       => $r['tipo_valor'],
          'currency'         => $r['currency'],
          'origen'           => $origen,
          'meses'            => array_fill(1, 12, 0),
          'total'            => 0,
        ];
      }
      $mes = (int)$r['month'];
      $valor = ($r['tipo_valor'] === 'valor') ? (float)$r['amount'] : (float)$r['cantidad'];
      if ($mes >= 1 && $mes <= 12) {
        $porOrigen[$origen][$key]['meses'][$mes] += $valor;
      }
    }

    $resumen = $porOrigen['sistema'];
    foreach ($porOrigen['manual'] as $key => $fila) {
      $fila['reemplaza_calculado'] = isset($resumen[$key]);
      $resumen[$key] = $fila;
    }
    foreach ($resumen as $key => $fila) {
      $resumen[$key]['agregacion'] = self::esTipoSaldo($fila['tipo_presupuesto'], $fila['tipo_valor'])
        ? 'saldo'
        : (self::esTipoPorcentaje($fila['tipo_presupuesto']) ? 'porcentaje' : 'suma');
      $resumen[$key]['total'] = self::totalAnual($fila['meses'], $fila['tipo_presupuesto'], $fila['tipo_valor']);
    }

    json([
      'success' => true,
      'year'    => $year,
      'resumen' => array_values($resumen),
    ]);
  }

  // POST /presupuestos/resumen/manual-create
  // Ajuste manual de un total (área + tipo + cantidad/valor). Reemplaza al calculado.
  public static function crearManual()
  {
    $db   = db();
    $body = json_body();
    if (empty($body)) $body = $_POST;

    $year       = (int)($body['year'] ?? date('Y'));
    $normalized = self::normalizeAreaTipoFromPayload($db, $body);
    $area       = $normalized['area'];
    $tipo       = $normalized['tipo_presupuesto'];
    $id_area    = (int)$normalized['id_area'];
    $id_tipo    = (int)$normalized['id_tipo'];
    $tipo_valor = ($body['tipo_valor'] ?? 'cantidad') === 'valor' ? 'valor' : 'cantidad';
    $currency   = clean_text($body['currency'] ?? 'COP');

    if ($area === '' || $tipo === '') {
      json(['error' => true, 'message' => 'Area y tipo_presupuesto son obligatorios'], 400);
    }

    $table     = self::table();
    $hasAreaId = self::hasColumn($table, 'id_area');
    $hasTipoId = self::hasColumn($table, 'id_tipo');

    // Siempre reemplaza el ajuste manual anterior del mismo área, tipo y cantidad/valor.
    $db->query("DELETE FROM {$table} WHERE " . self::whereClaveManual($db, $year, $area, $tipo, $tipo_valor, $id_area, $id_tipo));

    for ($m = 1; $m <= 12; $m++) {
      $key   = "mes_{$m}";
      $valor = isset($body[$key]) ? $body[$key] : 0;
      if ($valor === '' || $valor === null) $valor = 0;

      $cantidad = ($tipo_valor === 'cantidad') ? (float)$valor : 0;
      $amount   = ($tipo_valor === 'valor') ? (float)$valor : 0;

      $insertData = [
        'year'             => $year,
        'month'            => $m,
        'area'             => $area,
        'tipo_presupuesto' => $tipo,
        'tipo_valor'       => $tipo_valor,
        'cantidad'         => $cantidad,
        'amount'           => $amount,
        'currency'         => $currency,
        'origen'           => 'manual',
      ];
      if ($hasAreaId && $id_area > 0) {
        $insertData['id_area'] = $id_area;
      }
      if ($hasTipoId && $id_tipo > 0) {
        $insertData['id_tipo'] = $id_tipo;
      }

      db_insert_array($table, $insertData);
    }

    $regen = self::regenerar($db, $year);
    json([
      'success' => true,
      'message' => 'Ajuste manual guardado',
      'resumen_actualizado' => $regen['ok'],
    ]);
  }

  // POST /presupuestos/resumen/manual-delete
  // Quita un ajuste manual: el total vuelve a calcularse desde el detalle.
  public static function eliminarManual()
  {
    $db   = db();
    $body = json_body();
    if (empty($body)) $body = $_POST;

    $year       = (int)($body['year'] ?? 0);
    $area       = clean_text($body['area'] ?? '');
    $tipo       = clean_text($body['tipo_presupuesto'] ?? '');
    $tipo_valor = ($body['tipo_valor'] ?? 'cantidad') === 'valor' ? 'valor' : 'cantidad';

    if ($year <= 0 || $area === '' || $tipo === '') {
      json(['error' => true, 'message' => 'year, area y tipo_presupuesto son obligatorios'], 400);
    }

    $table = self::table();
    if (!$db->query("DELETE FROM {$table} WHERE " . self::whereClaveManual($db, $year, $area, $tipo, $tipo_valor))) {
      json(['error' => true, 'message' => 'No se pudo quitar el ajuste manual', 'detail' => $db->error], 500);
    }
    $borradas = (int)$db->affected_rows;

    $regen = self::regenerar($db, $year);
    json([
      'success' => true,
      'message' => $borradas > 0 ? 'Ajuste manual eliminado' : 'No había ajuste manual',
      'resumen_actualizado' => $regen['ok'],
    ]);
  }

  protected static function whereClaveManual($db, $year, $area, $tipo, $tipoValor, $idArea = 0, $idTipo = 0)
  {
    $table = self::table();
    $areaEsc = $db->real_escape_string($area);
    $tipoEsc = $db->real_escape_string($tipo);
    $tvEsc = $db->real_escape_string($tipoValor);
    $where = [
      "year = " . (int)$year,
      "origen = 'manual'",
      "COALESCE(NULLIF(tipo_valor, ''), 'cantidad') = '{$tvEsc}'",
    ];
    $where[] = (self::hasColumn($table, 'id_area') && $idArea > 0)
      ? "(id_area = " . (int)$idArea . " OR area = '{$areaEsc}')"
      : "area = '{$areaEsc}'";
    $where[] = (self::hasColumn($table, 'id_tipo') && $idTipo > 0)
      ? "(id_tipo = " . (int)$idTipo . " OR tipo_presupuesto = '{$tipoEsc}')"
      : "tipo_presupuesto = '{$tipoEsc}'";
    return implode(' AND ', $where);
  }

  // POST /presupuestos/resumen/sync?year=2025
  // Ya no hace falta pulsarlo: el resumen se recalcula solo al guardar. Se deja por compatibilidad.
  public static function syncDesdeDetalle()
  {
    $db   = db();
    $year = param('year', null);

    if ($year === null || $year === '') {
      json([
        'error'   => true,
        'message' => 'Debe indicar un ano para regenerar el resumen.',
      ], 400);
    }

    $regen = self::regenerar($db, (int)$year);
    if (!$regen['ok']) {
      json(['error' => true, 'message' => 'Error al regenerar el resumen', 'detail' => $regen['error']], 500);
    }

    json([
      'success' => true,
      'message' => "Resumen regenerado correctamente para el ano {$year}",
    ]);
  }

  /**
   * Recalcula las filas 'sistema' del resumen anual de un año desde el detalle.
   * - Por área: suma (o promedio para metas en %) de los funcionarios de cada mes.
   * - Consolidado empresa: lo mismo para toda la empresa.
   * - Donde exista un ajuste manual (área + tipo + cantidad/valor) no se genera
   *   la fila calculada: el manual la reemplaza.
   * Devuelve ['ok' => bool, 'error' => string]. No responde JSON.
   */
  public static function regenerar($db, $year)
  {
    $year         = (int)$year;
    $tableAnual   = self::table();
    $tableDetalle = self::tableDetalle();
    $tiposTable   = self::tiposTable();
    $anualHasAreaId = self::hasColumn($tableAnual, 'id_area');
    $anualHasTipoId = self::hasColumn($tableAnual, 'id_tipo');
    $detalleHasAreaId = self::hasColumn($tableDetalle, 'id_area');
    $detalleHasTipoId = self::hasColumn($tableDetalle, 'id_tipo');
    $consolidado = 'Consolidado empresa';

    // Claves con ajuste manual: no se calculan.
    $clavesManual = [];
    $resManual = $db->query("SELECT DISTINCT area, tipo_presupuesto, COALESCE(NULLIF(tipo_valor, ''), 'cantidad') AS tipo_valor
                             FROM {$tableAnual} WHERE year = {$year} AND origen = 'manual'");
    if ($resManual) {
      while ($row = $resManual->fetch_assoc()) {
        $clavesManual[] = "'" . $db->real_escape_string($row['area'] . '||' . $row['tipo_presupuesto'] . '||' . $row['tipo_valor']) . "'";
      }
    }
    $claveDetalleArea = "CONCAT(COALESCE(p.area, ''), '||', p.tipo_presupuesto, '||', COALESCE(NULLIF(p.tipo_valor, ''), 'cantidad'))";
    $claveDetalleConsol = "CONCAT('{$consolidado}', '||', p.tipo_presupuesto, '||', COALESCE(NULLIF(p.tipo_valor, ''), 'cantidad'))";
    $sinManualArea = $clavesManual ? "AND {$claveDetalleArea} NOT IN (" . implode(',', $clavesManual) . ")" : '';
    $sinManualConsol = $clavesManual ? "AND {$claveDetalleConsol} NOT IN (" . implode(',', $clavesManual) . ")" : '';

    $aggCantidad = self::sqlAgregadoCantidad('p');

    // ---- Por área ----
    $insertColsAreas = ['year', 'month', 'area', 'tipo_presupuesto', 'tipo_valor'];
    $selectColsAreas = ['p.year', 'p.month', 'p.area', 'p.tipo_presupuesto', 'p.tipo_valor'];
    $groupColsAreas  = ['p.year', 'p.month', 'p.area', 'p.tipo_presupuesto', 'p.tipo_valor', 'p.currency'];
    if ($anualHasAreaId) {
      $insertColsAreas[] = 'id_area';
      $selectColsAreas[] = $detalleHasAreaId
        ? 'MAX(CASE WHEN p.id_area IS NULL OR p.id_area = 0 THEN NULL ELSE p.id_area END) AS id_area'
        : 'NULL AS id_area';
    }
    if ($anualHasTipoId) {
      $insertColsAreas[] = 'id_tipo';
      $selectColsAreas[] = $detalleHasTipoId
        ? 'MAX(CASE WHEN p.id_tipo IS NULL OR p.id_tipo = 0 THEN NULL ELSE p.id_tipo END) AS id_tipo'
        : 'NULL AS id_tipo';
    }
    array_push($insertColsAreas, 'cantidad', 'amount', 'currency', 'origen');
    array_push($selectColsAreas, "{$aggCantidad} AS cantidad", 'SUM(p.amount) AS amount', 'p.currency', "'sistema' AS origen");

    // Lo registrado directamente en "Consolidado empresa" entra solo en el consolidado (abajo).
    $sqlInsertAreas = "
      INSERT INTO {$tableAnual} (" . implode(', ', $insertColsAreas) . ")
      SELECT " . implode(', ', $selectColsAreas) . "
      FROM {$tableDetalle} p
      WHERE p.year = {$year}
        AND COALESCE(p.area, '') <> '{$consolidado}'
        {$sinManualArea}
      GROUP BY " . implode(', ', $groupColsAreas);

    // ---- Consolidado empresa ----
    $insertColsConsol = ['year', 'month', 'area', 'tipo_presupuesto', 'tipo_valor'];
    $selectColsConsol = ['p.year', 'p.month', "'{$consolidado}' AS area", 'p.tipo_presupuesto', 'p.tipo_valor'];
    $groupColsConsol  = ['p.year', 'p.month', 'p.tipo_presupuesto', 'p.tipo_valor', 'p.currency'];
    if ($anualHasAreaId) {
      $consolidadoAreaId = self::resolveAreaIdByName($db, $consolidado);
      $insertColsConsol[] = 'id_area';
      $selectColsConsol[] = ($consolidadoAreaId > 0 ? (string)$consolidadoAreaId : 'NULL') . ' AS id_area';
    }
    if ($anualHasTipoId) {
      $insertColsConsol[] = 'id_tipo';
      $selectColsConsol[] = "MAX((
          SELECT t._ID FROM {$tiposTable} t
          WHERE LOWER(TRIM(t.nombre_tipo)) = LOWER(TRIM(p.tipo_presupuesto))
            AND LOWER(TRIM(t.area)) = LOWER(TRIM('{$consolidado}'))
          LIMIT 1
        )) AS id_tipo";
    }
    array_push($insertColsConsol, 'cantidad', 'amount', 'currency', 'origen');
    array_push($selectColsConsol, "{$aggCantidad} AS cantidad", 'SUM(p.amount) AS amount', 'p.currency', "'sistema' AS origen");

    $sqlInsertConsol = "
      INSERT INTO {$tableAnual} (" . implode(', ', $insertColsConsol) . ")
      SELECT " . implode(', ', $selectColsConsol) . "
      FROM {$tableDetalle} p
      WHERE p.year = {$year}
        {$sinManualConsol}
      GROUP BY " . implode(', ', $groupColsConsol);

    // Borrar y recalcular en una sola transacción: nunca queda el resumen a medias.
    $db->begin_transaction();
    $pasos = [
      'borrar' => "DELETE FROM {$tableAnual} WHERE origen = 'sistema' AND year = {$year}",
      'areas' => $sqlInsertAreas,
      'consolidado' => $sqlInsertConsol,
    ];
    foreach ($pasos as $paso => $sql) {
      if (!$db->query($sql)) {
        $error = "{$paso}: " . $db->error;
        $db->rollback();
        return ['ok' => false, 'error' => $error];
      }
    }
    $db->commit();
    return ['ok' => true, 'error' => ''];
  }
}
