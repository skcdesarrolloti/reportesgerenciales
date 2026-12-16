<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/PresupuestosAnuales.php';

class Presupuestos
{
  protected static $columnCache = [];

  protected static function table()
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

  /** Recalcula el resumen anual (tabla que usa el Dashboard) de los anos tocados. */
  protected static function refrescarAnual(...$years)
  {
    $ok = true;
    foreach (array_unique(array_map('intval', $years)) as $y) {
      if ($y <= 0) continue;
      $r = PresupuestosAnuales::regenerar(db(), $y);
      $ok = $ok && $r['ok'];
    }
    return $ok;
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

  protected static function buildIdentityWhereSql($db, $row, $withMonth = null)
  {
    $table = self::table();
    $hasAreaId = self::hasColumn($table, 'id_area');
    $hasTipoId = self::hasColumn($table, 'id_tipo');

    $idEmpleado = (int)($row['id_empleado'] ?? 0);
    $year = (int)($row['year'] ?? 0);
    $area = $db->real_escape_string((string)($row['area'] ?? ''));
    $tipo = $db->real_escape_string((string)($row['tipo_presupuesto'] ?? ''));
    $idArea = (int)($row['id_area'] ?? 0);
    $idTipo = (int)($row['id_tipo'] ?? 0);

    $parts = [
      "id_empleado = {$idEmpleado}",
      "`year` = {$year}",
    ];

    // Cantidad y valor son presupuestos distintos: borrar o editar uno no toca el otro.
    $tipoValor = (($row['tipo_valor'] ?? '') === 'valor') ? 'valor' : 'cantidad';
    $parts[] = "COALESCE(NULLIF(tipo_valor, ''), 'cantidad') = '{$tipoValor}'";

    if ($hasAreaId && $idArea > 0) {
      $parts[] = "(id_area = {$idArea} OR area = '{$area}')";
    } else {
      $parts[] = "area = '{$area}'";
    }

    if ($hasTipoId && $idTipo > 0) {
      $parts[] = "(id_tipo = {$idTipo} OR tipo_presupuesto = '{$tipo}')";
    } else {
      $parts[] = "tipo_presupuesto = '{$tipo}'";
    }

    if ($withMonth !== null) {
      $parts[] = "month = " . (int)$withMonth;
    }

    return implode("\n               AND ", $parts);
  }

  protected static function debugSqlEnabled()
  {
    $raw = strtolower(trim((string) param('debug_sql', '')));
    return in_array($raw, ['1', 'true', 'si', 'yes', 'on'], true);
  }

  protected static function withDebugPayload(array $payload, array $debug)
  {
    if (!self::debugSqlEnabled()) {
      return $payload;
    }
    $payload['_debug'] = $debug;
    return $payload;
  }

  /* =====================================================
      LISTAR
  ===================================================== */
  public static function listar()
  {
    $db  = db();
    $sql = "SELECT * FROM " . self::table() . " WHERE 1=1";

    $year           = param('year');
    $id_empleado    = param('id_empleado');
    $id_sucursal    = param('id_sucursal');
    $area           = param('area');
    $tipo           = param('tipo_presupuesto');
    $id_area        = param('id_area');
    $id_tipo        = param('id_tipo');
    $tipo_valor_flt = param('tipo_valor');

    if ($year !== null && $year !== '') {
      $sql .= " AND `year` = " . (int)$year;
    }
    if ($id_empleado !== null && $id_empleado !== '') {
      $sql .= " AND `id_empleado` = " . (int)$id_empleado;
    }
    if ($id_sucursal !== null && $id_sucursal !== '') {
      $sql .= " AND `id_sucursal` = " . (int)$id_sucursal;
    }
    $hasAreaId = self::hasColumn(self::table(), 'id_area');
    $hasTipoId = self::hasColumn(self::table(), 'id_tipo');

    if ($hasAreaId && $id_area !== null && $id_area !== '') {
      $sql .= " AND `id_area` = " . (int)$id_area;
    } elseif ($area) {
      $areaEsc = $db->real_escape_string($area);
      if ($hasAreaId) {
        $resolvedAreaId = self::resolveAreaIdByName($db, $area);
        if ($resolvedAreaId > 0) {
          $sql .= " AND (`id_area` = {$resolvedAreaId} OR `area` = '{$areaEsc}')";
        } else {
          $sql .= " AND `area` = '{$areaEsc}'";
        }
      } else {
        $sql .= " AND `area` = '{$areaEsc}'";
      }
    }

    if ($hasTipoId && $id_tipo !== null && $id_tipo !== '') {
      $sql .= " AND `id_tipo` = " . (int)$id_tipo;
    } elseif ($tipo) {
      $tipoEsc = $db->real_escape_string($tipo);
      if ($hasTipoId) {
        $resolvedTipoId = self::resolveTipoIdByName($db, $tipo, (string)$area);
        if ($resolvedTipoId > 0) {
          $sql .= " AND (`id_tipo` = {$resolvedTipoId} OR `tipo_presupuesto` = '{$tipoEsc}')";
        } else {
          $sql .= " AND `tipo_presupuesto` = '{$tipoEsc}'";
        }
      } else {
        $sql .= " AND `tipo_presupuesto` = '{$tipoEsc}'";
      }
    }
    if ($tipo_valor_flt) {
      $sql .= " AND `tipo_valor` = '" . $db->real_escape_string($tipo_valor_flt) . "'";
    }

    $sql .= " ORDER BY `area` ASC, `tipo_presupuesto` ASC, `month` ASC";

    $res = $db->query($sql);
    if (!$res) {
      json(["error" => true, "message" => "Error SQL", "detail" => $db->error, "query" => $sql], 500);
    }

    $rows = fetch_all_assoc($res);

    foreach ($rows as &$row) {
      $tipo_valor = $row['tipo_valor'] ?? 'cantidad';
      $cantidad   = isset($row['cantidad']) ? (float)$row['cantidad'] : 0;
      $amount     = isset($row['amount'])   ? (float)$row['amount']   : 0;

      $row['value'] = ($tipo_valor === 'valor') ? $amount : $cantidad;
    }

    $payload = ["success" => true, "presupuestos" => $rows];
    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'id_empleado' => $id_empleado,
        'id_sucursal' => $id_sucursal,
        'area' => $area,
        'tipo_presupuesto' => $tipo,
        'id_area' => $id_area,
        'id_tipo' => $id_tipo,
        'tipo_valor' => $tipo_valor_flt,
      ],
      'sql' => [
        'list' => $sql,
      ],
      'total_rows' => count($rows),
    ]);

    json($payload);
  }

  /* =====================================================
      CREAR PRESUPUESTO ANUAL (12 MESES)
  ===================================================== */
  public static function crear()
  {
    $db   = db();
    $body = json_body();
    if (empty($body)) $body = $_POST;

    $id_empleado        = (int)($body['id_empleado'] ?? 0);
    $id_sucursal        = (int)($body['id_sucursal'] ?? 0);
    $nombre_funcionario = clean_text($body['nombre_funcionario'] ?? '');
    $year               = (int)($body['year'] ?? date('Y'));
    $normalizedAreaTipo = self::normalizeAreaTipoFromPayload($db, $body);
    $area               = $normalizedAreaTipo['area'];
    $tipo               = $normalizedAreaTipo['tipo_presupuesto'];
    $id_area            = (int)$normalizedAreaTipo['id_area'];
    $id_tipo            = (int)$normalizedAreaTipo['id_tipo'];
    $tipo_valor         = ($body['tipo_valor'] ?? 'cantidad') === 'valor' ? 'valor' : 'cantidad';
    $currency           = clean_text($body['currency'] ?? 'COP');

    if (!$id_empleado) {
      json(["error" => true, "message" => "id_empleado es obligatorio"], 400);
    }
    if ($area === '' || $tipo === '') {
      json(["error" => true, "message" => "Ãrea y tipo_presupuesto son obligatorios"], 400);
    }

    $table = self::table();
    $hasAreaId = self::hasColumn($table, 'id_area');
    $hasTipoId = self::hasColumn($table, 'id_tipo');

    // Si ya existe el mismo funcionario + ano + area + tipo + cantidad/valor, se reemplaza
    // (antes se duplicaban las 12 filas y la meta quedaba sumada dos veces).
    $existe = $db->query("SELECT COUNT(*) AS n FROM {$table} WHERE " . self::buildIdentityWhereSql($db, [
      'id_empleado' => $id_empleado, 'year' => $year, 'area' => $area, 'tipo_presupuesto' => $tipo,
      'id_area' => $id_area, 'id_tipo' => $id_tipo, 'tipo_valor' => $tipo_valor,
    ]));
    $reemplazado = $existe && (int)($existe->fetch_assoc()['n'] ?? 0) > 0;
    {
      $areaEsc = $db->real_escape_string($area);
      $tipoEsc = $db->real_escape_string($tipo);
      $whereParts = [
        "id_empleado = {$id_empleado}",
        "`year` = {$year}",
      ];
      if ($hasAreaId && $id_area > 0) {
        $whereParts[] = "(id_area = {$id_area} OR area = '{$areaEsc}')";
      } else {
        $whereParts[] = "area = '{$areaEsc}'";
      }
      if ($hasTipoId && $id_tipo > 0) {
        $whereParts[] = "(id_tipo = {$id_tipo} OR tipo_presupuesto = '{$tipoEsc}')";
      } else {
        $whereParts[] = "tipo_presupuesto = '{$tipoEsc}'";
      }

      $whereParts[] = "COALESCE(NULLIF(tipo_valor, ''), 'cantidad') = '" . $db->real_escape_string($tipo_valor) . "'";
      $db->query("DELETE FROM {$table}
                  WHERE " . implode("\n                    AND ", $whereParts));
    }

    $insertados = 0;
    for ($m = 1; $m <= 12; $m++) {
      $key = "mes_{$m}";
      $valor = isset($body[$key]) ? $body[$key] : 0;
      if ($valor === '' || $valor === null) $valor = 0;

      // Guardar ambos campos: cantidad y amount
      // tipo_valor solo indica cuÃ¡l es el valor "principal" para display
      $cantidad = ($tipo_valor === "cantidad") ? (float)$valor : 0;
      $amount   = ($tipo_valor === "valor")    ? (float)$valor : 0;

      $insertData = [
        'id_empleado'        => $id_empleado,
        'id_sucursal'        => $id_sucursal,
        'nombre_funcionario' => $nombre_funcionario,
        'year'               => $year,
        'month'              => $m,
        'area'               => $area,
        'tipo_presupuesto'   => $tipo,
        'tipo_valor'         => $tipo_valor,
        'cantidad'           => $cantidad,
        'amount'             => $amount,
        'currency'           => $currency,
      ];

      if ($hasAreaId && $id_area > 0) {
        $insertData['id_area'] = $id_area;
      }
      if ($hasTipoId && $id_tipo > 0) {
        $insertData['id_tipo'] = $id_tipo;
      }

      db_insert_array($table, $insertData);

      $insertados++;
    }

    $anualOk = self::refrescarAnual($year);
    json([
      "success" => true,
      "insertados" => $insertados,
      "reemplazado" => $reemplazado,
      "resumen_actualizado" => $anualOk,
    ]);
  }

  /* =====================================================
      ACTUALIZAR DATOS BASE (funcionario/area/tipo)
  ===================================================== */
  public static function actualizar()
  {
    $db = db();
    $table = self::table();

    $body = json_body();
    if (empty($body)) $body = $_POST;

    $id = (int)($body['_ID'] ?? param('_ID'));
    if ($id <= 0) {
      json(["error" => true, "message" => "Falta _ID"], 400);
    }

    $sqlBase = "SELECT * FROM {$table} WHERE `_ID` = {$id} LIMIT 1";
    $resBase = $db->query($sqlBase);
    if (!$resBase) {
      json(["error" => true, "message" => "Error SQL", "detail" => $db->error], 500);
    }
    $base = $resBase->fetch_assoc();
    if (!$base) {
      json(["error" => true, "message" => "Registro no encontrado"], 404);
    }

    $hasField = function ($key) use ($body) {
      return is_array($body) && array_key_exists($key, $body);
    };

    $id_empleado = $hasField('id_empleado')
      ? (int)$body['id_empleado']
      : (int)($base['id_empleado'] ?? 0);
    $id_sucursal = $hasField('id_sucursal')
      ? (int)$body['id_sucursal']
      : (int)($base['id_sucursal'] ?? 0);
    $nombre_funcionario = $hasField('nombre_funcionario')
      ? clean_text($body['nombre_funcionario'] ?? '')
      : clean_text($base['nombre_funcionario'] ?? '');
    if ($nombre_funcionario === null) $nombre_funcionario = '';

    $year = $hasField('year')
      ? (int)$body['year']
      : (int)($base['year'] ?? date('Y'));
    if ($year <= 0) {
      $year = (int)($base['year'] ?? date('Y'));
    }

    $normalizedAreaTipo = self::normalizeAreaTipoFromPayload($db, [
      'id_area' => $hasField('id_area') ? $body['id_area'] : ($base['id_area'] ?? 0),
      'id_tipo' => $hasField('id_tipo') ? $body['id_tipo'] : ($base['id_tipo'] ?? 0),
      'area' => $hasField('area') ? $body['area'] : ($base['area'] ?? ''),
      'tipo_presupuesto' => $hasField('tipo_presupuesto') ? $body['tipo_presupuesto'] : ($base['tipo_presupuesto'] ?? ''),
    ]);

    $area = $normalizedAreaTipo['area'];
    $tipo = $normalizedAreaTipo['tipo_presupuesto'];
    $id_area = (int)$normalizedAreaTipo['id_area'];
    $id_tipo = (int)$normalizedAreaTipo['id_tipo'];

    $hasAreaId = self::hasColumn($table, 'id_area');
    $hasTipoId = self::hasColumn($table, 'id_tipo');

    $nameEsc = $db->real_escape_string((string)$nombre_funcionario);
    $areaEsc = $db->real_escape_string((string)$area);
    $tipoEsc = $db->real_escape_string((string)$tipo);

    $sets = [
      "`id_empleado` = {$id_empleado}",
      "`id_sucursal` = {$id_sucursal}",
      "`nombre_funcionario` = '{$nameEsc}'",
      "`year` = {$year}",
      "`area` = '{$areaEsc}'",
      "`tipo_presupuesto` = '{$tipoEsc}'",
    ];

    if ($hasAreaId) {
      $sets[] = $id_area > 0 ? "`id_area` = {$id_area}" : "`id_area` = NULL";
    }
    if ($hasTipoId) {
      $sets[] = $id_tipo > 0 ? "`id_tipo` = {$id_tipo}" : "`id_tipo` = NULL";
    }
    if ($hasField('currency')) {
      $currency = clean_text($body['currency'] ?? '');
      $currencyEsc = $db->real_escape_string((string)$currency);
      $sets[] = "`currency` = '{$currencyEsc}'";
    }

    $identityWhere = self::buildIdentityWhereSql($db, $base);
    $sqlUpdate = "UPDATE {$table}
                  SET " . implode(",\n                      ", $sets) . "
                  WHERE {$identityWhere}";

    if (!$db->query($sqlUpdate)) {
      json(["error" => true, "message" => "Error al actualizar presupuesto", "detail" => $db->error], 500);
    }

    $affected = (int)$db->affected_rows;
    $anualOk = self::refrescarAnual((int)($base['year'] ?? 0), $year);
    json([
      "success" => true,
      "message" => "Presupuesto actualizado",
      "affected_rows" => $affected,
      "resumen_actualizado" => $anualOk,
    ]);
  }

  private static function updateCellByIdAndMonth($id, $value, $monthOverride = null)
  {
    $db = db();
    $id = (int)$id;
    $value = (float)$value;

    $sql = "SELECT * FROM " . self::table() . " WHERE `_ID` = {$id} LIMIT 1";
    $res = $db->query($sql);
    if (!$res) json(["error" => true, "message" => "Error SQL", "detail" => $db->error], 500);

    $base = $res->fetch_assoc();
    if (!$base) json(["error" => true, "message" => "Registro no encontrado"], 404);

    $tipo_valor = $base['tipo_valor'] ?? 'cantidad';
    // Actualizar AMBOS campos: si tipo_valor es cantidad, actualizar cantidad; si es valor, actualizar amount
    // pero mantener el otro campo sin cambios
    $col = ($tipo_valor === 'valor') ? 'amount' : 'cantidad';

    $month = $monthOverride !== null ? (int)$monthOverride : (int)$base['month'];
    if ($month < 1 || $month > 12) {
      json(["error" => true, "message" => "Mes invÃ¡lido: {$month}"], 400);
    }

    // Actualizar solo la columna correspondiente, manteniendo la otra intacta
    // Esto permite que ambos campos coexistan sin sobrescribirse
    $identityWhere = self::buildIdentityWhereSql($db, $base, $month);
    $sql2 = "UPDATE " . self::table() . "
             SET `$col` = {$value}
             WHERE {$identityWhere}";

    if (!$db->query($sql2)) {
      json(["error" => true, "message" => "Error al actualizar mes", "detail" => $db->error], 500);
    }

    return [
      "success" => true,
      "message" => "Mes actualizado",
      "col"     => $col,
      "month"   => $month,
      "value"   => $value,
      "year"    => (int)($base['year'] ?? 0),
    ];
  }

  /* =====================================================
      ENDPOINT: update-month
  ===================================================== */
  public static function updateMonth()
  {
    $id    = intval(param('_ID'));
    $value = floatval(param('value'));
    $month = param('month', null);

    if (!$id) json(["error" => true, "message" => "Falta _ID"], 400);

    $result = self::updateCellByIdAndMonth($id, $value, $month);
    $result['resumen_actualizado'] = self::refrescarAnual($result['year']);
    json($result);
  }

  /* =====================================================
      ENDPOINT: update-multiple-months
      Actualiza mÃºltiples meses para mÃºltiples presupuestos en UNA sola peticiÃ³n
  ===================================================== */
  public static function updateMultipleMonths()
  {
    $db = db();

    $ids_str = param('_IDs');
    $meses_str = param('meses');

    if (!$ids_str || !$meses_str) {
      json(["error" => true, "message" => "Faltan parÃ¡metros _IDs o meses"], 400);
    }

    // Decodificar JSON
    $ids = json_decode($ids_str, true);
    $meses = json_decode($meses_str, true);

    if (!is_array($ids) || !is_array($meses)) {
      json(["error" => true, "message" => "ParÃ¡metros invÃ¡lidos"], 400);
    }

    $actualizado = 0;
    $errores = [];
    $years = [];

    // Procesar cada ID
    foreach ($ids as $id) {
      $id = (int)$id;
      if (!$id) continue;

      // Obtener info base del presupuesto
      $sql = "SELECT * FROM " . self::table() . " WHERE `_ID` = {$id} LIMIT 1";
      $res = $db->query($sql);
      if (!$res) {
        $errores[] = "Error al obtener presupuesto {$id}";
        continue;
      }

      $base = $res->fetch_assoc();
      if (!$base) {
        $errores[] = "Presupuesto {$id} no encontrado";
        continue;
      }

      $years[] = (int)($base['year'] ?? 0);
      $tipo_valor = $base['tipo_valor'] ?? 'cantidad';
      // Actualizar AMBOS campos segÃºn tipo_valor, manteniendo el otro intacto
      $col = ($tipo_valor === 'valor') ? 'amount' : 'cantidad';
      // Actualizar cada mes que vino en el payload
      foreach ($meses as $mes => $valor) {
        $mes = (int)$mes;
        $valor = (float)$valor;

        if ($mes < 1 || $mes > 12) {
          $errores[] = "Mes invÃ¡lido: {$mes} para ID {$id}";
          continue;
        }

        // Actualizar solo la columna correspondiente, permitiendo que ambos campos coexistan
        $identityWhere = self::buildIdentityWhereSql($db, $base, $mes);
        $sql_update = "UPDATE " . self::table() . "
                       SET `$col` = {$valor}
                       WHERE {$identityWhere}";

        if ($db->query($sql_update)) {
          $actualizado++;
        } else {
          $errores[] = "Error al actualizar mes {$mes} para ID {$id}: " . $db->error;
        }
      }
    }

    json([
      "success" => true,
      "message" => "ActualizaciÃ³n completada",
      "actualizado" => $actualizado,
      "errores" => count($errores) > 0 ? $errores : null,
      "resumen_actualizado" => self::refrescarAnual(...$years),
    ]);
  }

  /* =====================================================
      ENDPOINT: presupuestos/id
      Recupera presupuesto anual consolidado
  ===================================================== */
  /**
   * Presupuestos del origen que chocan con uno que el destino ya tiene (mismo año, área, tipo y cantidad/valor).
   * Filas: [year, area, tipo_presupuesto, tipo_valor]. Devuelve las claves "año · área · tipo (valor)" repetidas.
   */
  public static function conflictosVinculo(array $origen, array $destino)
  {
    $clave = static function ($r) {
      $n = static function ($t) {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$t)), 'UTF-8');
      };
      $valor = (($r['tipo_valor'] ?? '') === 'valor') ? 'valor' : 'cantidad';
      return trim((string)($r['year'] ?? '')) . '|' . $n($r['area'] ?? '') . '|' . $n($r['tipo_presupuesto'] ?? '') . '|' . $valor;
    };
    $enDestino = [];
    foreach ($destino as $r) $enDestino[$clave($r)] = true;
    $choques = [];
    foreach ($origen as $r) {
      $k = $clave($r);
      if (isset($enDestino[$k])) {
        $choques[$k] = trim((string)($r['year'] ?? '')) . ' · ' . trim((string)($r['area'] ?? '')) . ' · ' . trim((string)($r['tipo_presupuesto'] ?? '')) . ' (' . ((($r['tipo_valor'] ?? '') === 'valor') ? 'valor' : 'cantidad') . ')';
      }
    }
    return array_values($choques);
  }

  /* =====================================================
      ENDPOINT: vincular (POST)
      Pasa los presupuestos de un id que NO está en el catálogo de funcionarios (p. ej. «Nuevo asesor 1»,
      cargado por gerencia antes de registrar a la persona) a un funcionario del catálogo.
      Parámetros: id_origen, id_destino y, opcional, year (si no, todos los años del origen).
      No mezcla: si el destino ya tiene el mismo presupuesto (año, área, tipo, cantidad/valor), no cambia nada.
  ===================================================== */
  public static function vincular()
  {
    $db = db();
    $table = self::table();
    $funcTable = DB_PREFIX . 'jet_cct_funcionarios';
    $origen = trim((string)param('id_origen', ''));
    $destino = trim((string)param('id_destino', ''));
    $year = (int)param('year', 0);

    if ($origen === '' || $destino === '' || $origen === $destino) {
      json(["error" => true, "message" => "Faltan id_origen e id_destino (distintos)."], 400);
    }
    $o = $db->real_escape_string($origen);
    $d = $db->real_escape_string($destino);

    // El origen no puede ser un funcionario real: así nunca se mueven por error los presupuestos de una persona.
    $res = $db->query("SELECT 1 FROM {$funcTable} WHERE TRIM(id_empleado) = '{$o}' LIMIT 1");
    if ($res && $res->num_rows > 0) {
      json(["error" => true, "message" => "El id {$origen} es de un funcionario del catálogo: solo se vinculan presupuestos de asesores sin registrar."], 409);
    }
    $res = $db->query("SELECT TRIM(nombre) AS nombre, id_sucursal FROM {$funcTable} WHERE TRIM(id_empleado) = '{$d}' LIMIT 1");
    $fila = $res ? $res->fetch_assoc() : null;
    if (!$fila) json(["error" => true, "message" => "El funcionario {$destino} no está en el catálogo. Regístrelo primero."], 404);
    $nombre = (string)$fila['nombre'];

    $whereYear = $year > 0 ? " AND year = '{$year}'" : "";
    $leer = static function ($id) use ($db, $table, $whereYear) {
      $res = $db->query("SELECT DISTINCT year, area, tipo_presupuesto, tipo_valor FROM {$table} WHERE TRIM(id_empleado) = '{$id}'{$whereYear}");
      return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    };
    $filasOrigen = $leer($o);
    if (!$filasOrigen) json(["error" => true, "message" => "No hay presupuestos con el id {$origen}" . ($year > 0 ? " en {$year}" : "") . "."], 404);
    $choques = self::conflictosVinculo($filasOrigen, $leer($d));
    if ($choques) {
      json(["error" => true, "message" => "{$nombre} ya tiene estos presupuestos; no se vinculó nada para no sumarlos dos veces.", "conflictos" => $choques], 409);
    }

    $n = $db->real_escape_string($nombre);
    $ok = $db->query("UPDATE {$table} SET id_empleado = '{$d}', nombre_funcionario = '{$n}' WHERE TRIM(id_empleado) = '{$o}'{$whereYear}");
    if (!$ok) json(["error" => true, "detail" => $db->error], 500);
    $movidas = $db->affected_rows;
    $years = array_unique(array_map(static function ($r) { return (int)$r['year']; }, $filasOrigen));
    json([
      "success" => true,
      "filas" => $movidas,
      "nombre" => $nombre,
      "years" => array_values($years),
      "resumen_actualizado" => self::refrescarAnual(...$years),
    ]);
  }

  public static function getById()
  {
    $db  = db();
    $id  = (int)param('_ID');
    if (!$id) json(["error" => true, "message" => "Falta _ID"], 400);

    $sqlBase = "SELECT * FROM " . self::table() . " WHERE `_ID` = {$id} LIMIT 1";
    $resBase = $db->query($sqlBase);
    if (!$resBase) json(["error" => true, "detail" => $db->error], 500);

    $base = $resBase->fetch_assoc();
    if (!$base) json(["error" => true, "message" => "No encontrado"], 404);

    $id_empleado = (int)$base['id_empleado'];
    $year        = (int)$base['year'];
    $identityWhere = self::buildIdentityWhereSql($db, $base);
    $sqlAll = "SELECT * FROM " . self::table() . "
               WHERE {$identityWhere}
               ORDER BY month ASC";

    $resAll = $db->query($sqlAll);
    if (!$resAll) json(["error" => true, "detail" => $db->error], 500);

    $rows = fetch_all_assoc($resAll);

    $tipo_valor = $base['tipo_valor'];
    $presupuesto = [
      "_ID"               => $id,
      "id_empleado"       => $id_empleado,
      "id_sucursal"       => $base['id_sucursal'],
      "nombre_funcionario" => $base['nombre_funcionario'],
      "year"              => $year,
      "id_area"           => isset($base['id_area']) ? (int)$base['id_area'] : null,
      "id_tipo"           => isset($base['id_tipo']) ? (int)$base['id_tipo'] : null,
      "area"              => $base['area'],
      "tipo_presupuesto"  => $base['tipo_presupuesto'],
      "tipo_valor"        => $tipo_valor,
      "currency"          => $base['currency'],
    ];

    for ($m = 1; $m <= 12; $m++) {
      $presupuesto["mes_{$m}"] = 0;
    }

    foreach ($rows as $r) {
      $m = (int)$r['month'];
      $valor = ($tipo_valor === 'valor') ? (float)$r['amount'] : (float)$r['cantidad'];
      $presupuesto["mes_{$m}"] = $valor;
    }

    json(["success" => true, "presupuesto" => $presupuesto]);
  }

  /* =====================================================
      ELIMINAR (acepta _ID ahora)
  ===================================================== */
  public static function eliminar()
  {
    $db = db();
    $table = self::table();

    $byId = param('_ID');
    if ($byId) {
      $id = (int)$byId;
      $sql = "SELECT * FROM {$table} WHERE `_ID` = {$id} LIMIT 1";
      $res = $db->query($sql);
      if (!$res) json(["error" => true, "detail" => $db->error], 500);
      $row = $res->fetch_assoc();
      if (!$row) json(["error" => true, "message" => "No encontrado"], 404);

      $identityWhere = self::buildIdentityWhereSql($db, $row);
      $sqlDel = "DELETE FROM {$table}
                 WHERE {$identityWhere}";

      $ok = $db->query($sqlDel);
      if (!$ok) json(["error" => true, "detail" => $db->error], 500);

      json([
        "success" => true,
        "message" => "Presupuesto eliminado",
        "resumen_actualizado" => self::refrescarAnual((int)($row['year'] ?? 0)),
      ]);
    }

    json(["error" => true, "message" => "Falta _ID"], 400);
  }

  /* =====================================================
      RESUMEN GENERAL
===================================================== */
  public static function resumenGeneral()
  {
    $db = db();
    $year = intval(param('year', date('Y')));

    $sql = "SELECT 
              area,
              tipo_presupuesto,
              id_empleado,
              nombre_funcionario,
              month,
              tipo_valor,
              cantidad,
              amount
            FROM " . self::table() . "
            WHERE `year` = {$year}";

    $res = $db->query($sql);
    if (!$res) json(["error" => true, "detail" => $db->error, "query" => $sql], 500);

    $rows = fetch_all_assoc($res);

    $totArea = [];
    $totTipo = [];
    $totFunc = [];
    $totMensual = array_fill(1, 12, 0);
    $totalGlobal = 0;

    foreach ($rows as $r) {
      $valor = ($r['tipo_valor'] === 'valor') ? floatval($r['amount']) : floatval($r['cantidad']);
      $mes = intval($r['month']);

      // Por Ã¡rea
      if (!isset($totArea[$r['area']])) $totArea[$r['area']] = 0;
      $totArea[$r['area']] += $valor;

      // Por tipo
      if (!isset($totTipo[$r['tipo_presupuesto']])) $totTipo[$r['tipo_presupuesto']] = 0;
      $totTipo[$r['tipo_presupuesto']] += $valor;

      // Por funcionario
      $keyFunc = $r['id_empleado'] . '||' . $r['nombre_funcionario'];
      if (!isset($totFunc[$keyFunc])) $totFunc[$keyFunc] = 0;
      $totFunc[$keyFunc] += $valor;

      // Por mes
      if ($mes >= 1 && $mes <= 12) {
        $totMensual[$mes] += $valor;
      }

      // Global
      $totalGlobal += $valor;
    }

    $payload = [
      "success" => true,
      "year" => $year,
      "totales_area" => $totArea,
      "totales_tipo" => $totTipo,
      "totales_funcionario" => $totFunc,
      "totales_mensuales" => $totMensual,
      "total_global" => $totalGlobal
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
      ],
      'sql' => [
        'resumen_general' => $sql,
      ],
      'total_rows' => count($rows),
    ]);

    json($payload);
  }
}
