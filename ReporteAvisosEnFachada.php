<?php
// ReporteAvisosEnFachada.php
// Cargado por index.php vÃ­a include - usa funciones globales de helpers.php
// No necesita headers propios ni require_once - index.php ya los maneja

/**
 * Obtener un valor de configuraciÃ³n numÃ©rico de la tabla confi_sistema
 */
function get_conf_int($db, $key, $default)
{
  $table = DB_PREFIX . 'jet_cct_confi_sistema';
  $check = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
  if (!$check || $check->num_rows === 0) return $default;

  $keyEsc = $db->real_escape_string($key);
  $res = $db->query("SELECT valor FROM {$table} WHERE funcion = '{$keyEsc}' LIMIT 1");
  if (!$res) return $default;

  $row = $res->fetch_assoc();
  return ($row && isset($row['valor']) && is_numeric($row['valor'])) ? (int)$row['valor'] : $default;
}

/**
 * Verifica si una columna existe en una tabla.
 */
function avisos_col_exists($db, $table, $column)
{
  static $cache = [];
  $cacheKey = $table . '|' . $column;
  if (isset($cache[$cacheKey])) {
    return $cache[$cacheKey];
  }

  $tableEsc = $db->real_escape_string($table);
  $columnEsc = $db->real_escape_string($column);
  $res = $db->query("SHOW COLUMNS FROM `{$tableEsc}` LIKE '{$columnEsc}'");
  $exists = ($res && $res->num_rows > 0);
  $cache[$cacheKey] = $exists;
  return $exists;
}

/**
 * Retorna la primera columna existente de una lista.
 */
function avisos_first_existing_column($db, $table, $candidates)
{
  foreach ((array)$candidates as $col) {
    if ($col && avisos_col_exists($db, $table, $col)) {
      return $col;
    }
  }
  return null;
}

/**
 * Filtro estricto igual al plugin:
 * estado = 'Publico'
 */
function avisos_sql_estado_publico($alias = 'i')
{
  $p = $alias ? "{$alias}." : '';
  return "{$p}estado = 'Publico'";
}

/**
 * Filtro base igual al plugin:
 * desea_aviso LIKE '%Si%'
 */
function avisos_sql_desea_aviso_si($alias = 'i')
{
  $p = $alias ? "{$alias}." : '';
  return "{$p}desea_aviso LIKE '%Si%'";
}

/**
 * Parsear fecha estilo plugin:
 * - si viene unix, la usa
 * - si viene string, intenta strtotime
 * - si no, 0
 */
function avisos_parsear_fecha($fecha)
{
  if ($fecha === null || $fecha === '') return 0;
  if (is_numeric($fecha)) return (int)$fecha;

  $ts = strtotime($fecha);
  return ($ts === false) ? 0 : $ts;
}

/**
 * DÃ­as mÃ¡ximos de mantenimiento segÃºn tipo de negocio
 * Replica gestor_avisos_get_dias_max() del plugin de la pÃ¡gina
 */
function avisos_get_dias_max($db, $tipo_negocio)
{
  $tipo = strtolower(trim((string)$tipo_negocio));

  if (strpos($tipo, 'arriendo') !== false && strpos($tipo, 'venta') === false) {
    return get_conf_int($db, 'dia-retoque-arriendo', 45);
  } elseif (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
    return get_conf_int($db, 'dia-retoque-venta', 60);
  }

  return get_conf_int($db, 'dia-retoque-arriendo-venta', 70);
}

/**
 * DÃ­as mÃ¡ximos para instalaciÃ³n de aviso nuevo
 * Replica gestor_avisos_get_dias_instalacion() del plugin de la pÃ¡gina
 */
function avisos_get_dias_instalacion($db)
{
  return get_conf_int($db, 'dias-atraso-aviso-nuevo', 5);
}

/**
 * ClasificaciÃ³n EXACTA de la pestaÃ±a Retoque del plugin:
 * WHERE ... AND (presenta_aviso IS NULL OR presenta_aviso NOT LIKE '%No%')
 */
function pagina_es_retoque($presenta_aviso)
{
  return $presenta_aviso === null || stripos((string)$presenta_aviso, 'No') === false;
}

/**
 * ClasificaciÃ³n EXACTA de la pestaÃ±a Avisos nuevos del plugin:
 * WHERE ... AND (presenta_aviso LIKE '%No%' OR presenta_aviso IS NULL OR presenta_aviso = '')
 */
function pagina_es_nuevo($presenta_aviso)
{
  return $presenta_aviso === null
    || trim((string)$presenta_aviso) === ''
    || stripos((string)$presenta_aviso, 'No') !== false;
}

/**
 * CÃ¡lculo de mantenimiento / retoque
 * Replica gestor_calc_mantenimiento() del plugin
 */
function avisos_calc_mantenimiento($db, array $row, $hoy = null)
{
  if ($hoy === null) $hoy = time();

  $fecha_ts = 0;
  $origen = 'Desconocido';
  $fecha_mostrar = 'Sin datos';

  if (!empty($row['fecha_retoque'])) {
    $ts = avisos_parsear_fecha($row['fecha_retoque']);
    if ($ts > 0) {
      $fecha_ts = $ts;
      $origen = 'Retoque';
      $fecha_mostrar = date('d/m/Y', $ts);
    }
  }

  if ($fecha_ts === 0 && !empty($row['fecha_aviso'])) {
    $ts = avisos_parsear_fecha($row['fecha_aviso']);
    if ($ts > 0) {
      $fecha_ts = $ts;
      $origen = 'InstalaciÃ³n';
      $fecha_mostrar = date('d/m/Y', $ts);
    }
  }

  if ($fecha_ts === 0) {
    $fecha_ts = $hoy;
    $origen = 'Sistema';
    $fecha_mostrar = 'Sin fecha';
  }

  $max = avisos_get_dias_max($db, $row['tipo_negocio'] ?? '');
  $dias = (int) floor(($hoy - $fecha_ts) / 86400);
  $alerta = $max - 10;

  $estado = 'OK';
  if ($dias >= $max) {
    $estado = 'Vencido';
  } elseif ($dias >= $alerta) {
    $estado = 'Alerta';
  }

  return [
    'estado' => $estado,
    'dias' => $dias,
    'max' => $max,
    'fecha_mostrar' => $fecha_mostrar,
    'origen' => $origen,
  ];
}

/**
 * CÃ¡lculo de instalaciÃ³n / aviso nuevo
 * Replica gestor_calc_instalacion() del plugin
 */
function avisos_calc_instalacion($db, array $row, $hoy = null)
{
  if ($hoy === null) $hoy = time();

  $captacion_ts = avisos_parsear_fecha($row['fecha_captacion'] ?? null);
  if ($captacion_ts === 0) {
    $captacion_ts = avisos_parsear_fecha($row['cct_created'] ?? null);
  }
  if ($captacion_ts === 0) {
    $captacion_ts = $hoy;
  }

  $max = avisos_get_dias_instalacion($db);
  $dias = (int) floor(($hoy - $captacion_ts) / 86400);
  $estado = ($dias > $max) ? 'Atrasado' : 'A Tiempo';

  return [
    'estado' => $estado,
    'dias' => $dias,
    'max' => $max,
    'fecha_captacion' => date('d/m/Y', $captacion_ts),
  ];
}

/**
 * EstadÃ­sticas de avisos en fachada
 * Replica la lÃ³gica REAL de la pÃ¡gina
 */
function avisos_estadisticas()
{
  $db = db();
  $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
  $table_func = DB_PREFIX . 'jet_cct_funcionarios';
  $hoy = time();
  $wherePublico = avisos_sql_estado_publico('i');
  $whereDeseaAviso = avisos_sql_desea_aviso_si('i');

  $colCodigo = avisos_first_existing_column($db, $table_inm, ['codigo']);
  $colDestinacion = avisos_first_existing_column($db, $table_inm, ['destinacion_publicacion', 'destinacion']);
  $colRuta = avisos_first_existing_column($db, $table_inm, ['ruta']);
  $colFechaCaptacion = avisos_first_existing_column($db, $table_inm, ['fecha_captacion']);
  $colCreated = avisos_first_existing_column($db, $table_inm, ['cct_created', 'created']);

  $id_empleado = isset($_GET['id_empleado']) && $_GET['id_empleado'] !== '' ? (int)$_GET['id_empleado'] : null;
  $tipo_negocio = isset($_GET['tipo_negocio']) && $_GET['tipo_negocio'] !== '' ? $db->real_escape_string(trim($_GET['tipo_negocio'])) : null;
  $tipo_inmueble = isset($_GET['tipo_inmueble']) && $_GET['tipo_inmueble'] !== '' ? $db->real_escape_string(trim($_GET['tipo_inmueble'])) : null;
  $destinacion = isset($_GET['destinacion']) && $_GET['destinacion'] !== '' ? $db->real_escape_string(trim($_GET['destinacion'])) : null;
  $ruta = isset($_GET['ruta']) && $_GET['ruta'] !== '' ? $db->real_escape_string(trim($_GET['ruta'])) : null;

  $sql = "SELECT i._ID,
                 " . ($colCodigo ? "i.`{$colCodigo}`" : "i._ID") . " AS codigo,
                 i.tipo_inmueble, i.tipo_negocio, i.presenta_aviso,
                 i.fecha_retoque, i.fecha_aviso,
                 " . ($colFechaCaptacion ? "i.`{$colFechaCaptacion}`" : "NULL") . " AS fecha_captacion,
                 " . ($colCreated ? "i.`{$colCreated}`" : "NULL") . " AS cct_created,
                 i.id_funcionario, i.barrio, i.direccion,
                 " . ($colDestinacion ? "i.`{$colDestinacion}`" : "NULL") . " AS destinacion_publicacion,
                 " . ($colRuta ? "i.`{$colRuta}`" : "NULL") . " AS ruta,
                 COALESCE(f.nombre, 'Sin asignar') AS funcionario_nombre
          FROM {$table_inm} i
          LEFT JOIN {$table_func} f ON f.id_empleado = i.id_funcionario
          WHERE {$wherePublico}
            AND {$whereDeseaAviso}";

  if ($id_empleado) {
    $sql .= " AND i.id_funcionario = {$id_empleado}";
  }
  if ($tipo_negocio) {
    $sql .= " AND i.tipo_negocio = '{$tipo_negocio}'";
  }
  if ($tipo_inmueble) {
    $sql .= " AND i.tipo_inmueble = '{$tipo_inmueble}'";
  }
  if ($destinacion && $colDestinacion) {
    $sql .= " AND i.`{$colDestinacion}` = '{$destinacion}'";
  }
  if ($ruta && $colRuta) {
    $sql .= " AND i.`{$colRuta}` = '{$ruta}'";
  }

  $sql .= " ORDER BY i.id_funcionario, i._ID DESC";

  $res = $db->query($sql);
  if (!$res) {
    echo json_encode([
      'success' => false,
      'message' => 'Error consultando avisos en fachada (estadisticas)',
      'detail' => $db->error,
    ]);
    return;
  }

  $retoque_stats = ['total' => 0, 'ok' => 0, 'alerta' => 0, 'vencido' => 0];
  $nuevo_stats = [
    'total' => 0,
    'a_tiempo' => 0,
    'atrasado' => 0,
    'total_deseados' => 0,
    'total_colocados' => 0,
    'total_pendientes' => 0,
    'pendientes' => 0,
  ];
  $nuevo_total_deseados = 0;

  $emp_retoque = [];
  $emp_nuevo = [];
  $tipo_retoque = [];
  $tipo_nuevo = [];

  if ($res && $res->num_rows > 0) {
    while ($row = $res->fetch_assoc()) {
      $func_nombre = $row['funcionario_nombre'];
      $tipo = !empty($row['tipo_negocio']) ? trim($row['tipo_negocio']) : 'Sin dato';
      $presenta = array_key_exists('presenta_aviso', $row) ? $row['presenta_aviso'] : null;

      if (pagina_es_retoque($presenta)) {
        $m = avisos_calc_mantenimiento($db, $row, $hoy);
        $estado_key = strtolower($m['estado']);

        $retoque_stats['total']++;
        $retoque_stats[$estado_key]++;

        if (!isset($emp_retoque[$func_nombre])) {
          $emp_retoque[$func_nombre] = [
            'funcionario_nombre' => $func_nombre,
            'ok' => 0,
            'alerta' => 0,
            'vencido' => 0,
            'total' => 0,
          ];
        }
        $emp_retoque[$func_nombre]['total']++;
        $emp_retoque[$func_nombre][$estado_key]++;

        if (!isset($tipo_retoque[$tipo])) {
          $tipo_retoque[$tipo] = [
            'tipo' => $tipo,
            'ok' => 0,
            'alerta' => 0,
            'vencido' => 0,
            'total' => 0,
          ];
        }
        $tipo_retoque[$tipo]['total']++;
        $tipo_retoque[$tipo][$estado_key]++;
      }

      $nuevo_total_deseados++;

      if (!isset($emp_nuevo[$func_nombre])) {
        $emp_nuevo[$func_nombre] = [
          'funcionario_nombre' => $func_nombre,
          'total' => 0,
          'a_tiempo' => 0,
          'atrasado' => 0,
          'pendientes' => 0,
          'total_deseados' => 0,
          'total_colocados' => 0,
          'total_pendientes' => 0,
        ];
      }
      $emp_nuevo[$func_nombre]['total_deseados']++;

      if (!isset($tipo_nuevo[$tipo])) {
        $tipo_nuevo[$tipo] = [
          'tipo' => $tipo,
          'total' => 0,
          'a_tiempo' => 0,
          'atrasado' => 0,
          'pendientes' => 0,
          'total_deseados' => 0,
          'total_colocados' => 0,
          'total_pendientes' => 0,
        ];
      }
      $tipo_nuevo[$tipo]['total_deseados']++;

      if (pagina_es_nuevo($presenta)) {
        $n = avisos_calc_instalacion($db, $row, $hoy);
        $estado_key = ($n['estado'] === 'Atrasado') ? 'atrasado' : 'a_tiempo';

        $nuevo_stats['total']++;
        $nuevo_stats[$estado_key]++;

        $emp_nuevo[$func_nombre]['total']++;
        $emp_nuevo[$func_nombre][$estado_key]++;
        $emp_nuevo[$func_nombre]['pendientes']++;
        $emp_nuevo[$func_nombre]['total_pendientes']++;

        $tipo_nuevo[$tipo]['total']++;
        $tipo_nuevo[$tipo][$estado_key]++;
        $tipo_nuevo[$tipo]['pendientes']++;
        $tipo_nuevo[$tipo]['total_pendientes']++;
      }
    }
  }

  $nuevo_stats['total_deseados'] = $nuevo_total_deseados;
  $nuevo_stats['total_pendientes'] = $nuevo_stats['total'];
  $nuevo_stats['pendientes'] = $nuevo_stats['total'];
  $nuevo_stats['total_colocados'] = max($nuevo_total_deseados - $nuevo_stats['total'], 0);

  foreach ($emp_nuevo as $k => $row) {
    $pend = (int)($row['total'] ?? 0);
    $dese = (int)($row['total_deseados'] ?? 0);
    $row['pendientes'] = $pend;
    $row['total_pendientes'] = $pend;
    $row['total_colocados'] = max($dese - $pend, 0);
    $emp_nuevo[$k] = $row;
  }

  foreach ($tipo_nuevo as $k => $row) {
    $pend = (int)($row['total'] ?? 0);
    $dese = (int)($row['total_deseados'] ?? 0);
    $row['pendientes'] = $pend;
    $row['total_pendientes'] = $pend;
    $row['total_colocados'] = max($dese - $pend, 0);
    $tipo_nuevo[$k] = $row;
  }

  $emp_retoque_arr = array_values($emp_retoque);
  usort($emp_retoque_arr, function ($a, $b) {
    return $b['total'] - $a['total'];
  });

  $emp_nuevo_arr = array_values($emp_nuevo);
  usort($emp_nuevo_arr, function ($a, $b) {
    return $b['total'] - $a['total'];
  });

  $tipo_retoque_arr = array_values($tipo_retoque);
  usort($tipo_retoque_arr, function ($a, $b) {
    return $b['total'] - $a['total'];
  });

  $tipo_nuevo_arr = array_values($tipo_nuevo);
  usort($tipo_nuevo_arr, function ($a, $b) {
    return $b['total'] - $a['total'];
  });

  echo json_encode([
    'success' => true,
    'retoque' => [
      'estadisticas' => $retoque_stats,
      'resumen_empleados' => $emp_retoque_arr,
      'resumen_tipos' => $tipo_retoque_arr,
    ],
    'nuevo' => [
      'estadisticas' => $nuevo_stats,
      'resumen_empleados' => $emp_nuevo_arr,
      'resumen_tipos' => $tipo_nuevo_arr,
    ],
  ]);
}
function avisos_filtros()
{
  $db = db();
  $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
  $wherePublico = avisos_sql_estado_publico('i');
  $whereDeseaAviso = avisos_sql_desea_aviso_si('i');

  $colTipoInmueble = avisos_first_existing_column($db, $table_inm, ['tipo_inmueble']);
  $colDestinacion = avisos_first_existing_column($db, $table_inm, ['destinacion_publicacion', 'destinacion']);
  $colRuta = avisos_first_existing_column($db, $table_inm, ['ruta']);

  $getDistinct = function ($field) use ($db, $table_inm, $colTipoInmueble, $colDestinacion, $colRuta, $wherePublico, $whereDeseaAviso) {
    $colMap = [
      'tipo_inmueble' => $colTipoInmueble,
      'destinacion' => $colDestinacion,
      'ruta' => $colRuta,
    ];
    $column = $colMap[$field] ?? null;
    if (!$column) return [];

    $sql = "SELECT DISTINCT TRIM(i.`{$column}`) AS value
            FROM {$table_inm} i
            WHERE {$wherePublico}
              AND {$whereDeseaAviso}
              AND i.`{$column}` IS NOT NULL
              AND TRIM(i.`{$column}`) <> ''
            ORDER BY value ASC";

    $res = $db->query($sql);
    if (!$res) {
      return [];
    }
    $values = [];

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $values[] = $row['value'];
      }
    }

    return $values;
  };

  echo json_encode([
    'success' => true,
    'tipo_inmueble' => $getDistinct('tipo_inmueble'),
    'destinacion' => $getDistinct('destinacion'),
    'ruta' => $getDistinct('ruta'),
  ]);
}

/**
 * Listado detallado de inmuebles con avisos
 * Adaptado para replicar la lÃ³gica de la pÃ¡gina
 */
function avisos_listar()
{
  $db = db();
  $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
  $table_func = DB_PREFIX . 'jet_cct_funcionarios';
  $hoy = time();
  $wherePublico = avisos_sql_estado_publico('i');
  $whereDeseaAviso = avisos_sql_desea_aviso_si('i');

  $colCodigo = avisos_first_existing_column($db, $table_inm, ['codigo']);
  $colDestinacion = avisos_first_existing_column($db, $table_inm, ['destinacion_publicacion', 'destinacion']);
  $colRuta = avisos_first_existing_column($db, $table_inm, ['ruta']);
  $colFechaCaptacion = avisos_first_existing_column($db, $table_inm, ['fecha_captacion']);
  $colCreated = avisos_first_existing_column($db, $table_inm, ['cct_created', 'created']);

  $id_empleado = isset($_GET['id_empleado']) && $_GET['id_empleado'] !== '' ? (int)$_GET['id_empleado'] : null;
  $tipo_negocio = isset($_GET['tipo_negocio']) && $_GET['tipo_negocio'] !== '' ? $db->real_escape_string(trim($_GET['tipo_negocio'])) : null;
  $tipo_inmueble = isset($_GET['tipo_inmueble']) && $_GET['tipo_inmueble'] !== '' ? $db->real_escape_string(trim($_GET['tipo_inmueble'])) : null;
  $tipo_aviso = isset($_GET['tipo_aviso']) && $_GET['tipo_aviso'] !== '' ? trim($_GET['tipo_aviso']) : null;
  $destinacion = isset($_GET['destinacion']) && $_GET['destinacion'] !== '' ? $db->real_escape_string(trim($_GET['destinacion'])) : null;
  $ruta = isset($_GET['ruta']) && $_GET['ruta'] !== '' ? $db->real_escape_string(trim($_GET['ruta'])) : null;

  $sql = "SELECT i._ID,
                 " . ($colCodigo ? "i.`{$colCodigo}`" : "i._ID") . " AS codigo,
                 i.tipo_inmueble, i.tipo_negocio, i.presenta_aviso,
                 i.fecha_retoque, i.fecha_aviso,
                 " . ($colFechaCaptacion ? "i.`{$colFechaCaptacion}`" : "NULL") . " AS fecha_captacion,
                 " . ($colCreated ? "i.`{$colCreated}`" : "NULL") . " AS cct_created,
                 i.id_funcionario, i.barrio, i.direccion,
                 " . ($colDestinacion ? "i.`{$colDestinacion}`" : "NULL") . " AS destinacion_publicacion,
                 " . ($colRuta ? "i.`{$colRuta}`" : "NULL") . " AS ruta,
                 COALESCE(f.nombre, 'Sin asignar') AS funcionario_nombre
          FROM {$table_inm} i
          LEFT JOIN {$table_func} f ON f.id_empleado = i.id_funcionario
          WHERE {$wherePublico}
            AND {$whereDeseaAviso}";

  if ($id_empleado) $sql .= " AND i.id_funcionario = {$id_empleado}";
  if ($tipo_negocio) $sql .= " AND i.tipo_negocio = '{$tipo_negocio}'";
  if ($tipo_inmueble) $sql .= " AND i.tipo_inmueble = '{$tipo_inmueble}'";
  if ($destinacion && $colDestinacion) $sql .= " AND i.`{$colDestinacion}` = '{$destinacion}'";
  if ($ruta && $colRuta) $sql .= " AND i.`{$colRuta}` = '{$ruta}'";

  $sql .= " ORDER BY i.id_funcionario, i.tipo_negocio";

  $res = $db->query($sql);
  if (!$res) {
    echo json_encode([
      'success' => false,
      'message' => 'Error consultando avisos en fachada (listar)',
      'detail' => $db->error,
    ]);
    return;
  }
  $data = [];

  if ($res && $res->num_rows > 0) {
    while ($row = $res->fetch_assoc()) {
      $presenta = array_key_exists('presenta_aviso', $row) ? $row['presenta_aviso'] : null;

      $es_retoque = pagina_es_retoque($presenta);
      $es_nuevo = pagina_es_nuevo($presenta);

      if ($tipo_aviso === 'retoque' && !$es_retoque) continue;
      if ($tipo_aviso === 'nuevo' && !$es_nuevo) continue;

      $estado = 'pendiente';
      $dias = 0;
      $max = 0;

      if ($tipo_aviso === 'nuevo') {
        $d = avisos_calc_instalacion($db, $row, $hoy);
        $estado = strtolower(str_replace(' ', '_', $d['estado'])); // atrasado / a_tiempo
        $dias = $d['dias'];
        $max = $d['max'];
      } elseif ($tipo_aviso === 'retoque') {
        $d = avisos_calc_mantenimiento($db, $row, $hoy);
        $estado = strtolower($d['estado']); // ok / alerta / vencido
        $dias = $d['dias'];
        $max = $d['max'];
      } else {
        // Si no envÃ­an tipo_aviso, priorizamos retoque si clasifica allÃ­
        if ($es_retoque) {
          $d = avisos_calc_mantenimiento($db, $row, $hoy);
          $estado = strtolower($d['estado']);
          $dias = $d['dias'];
          $max = $d['max'];
        } elseif ($es_nuevo) {
          $d = avisos_calc_instalacion($db, $row, $hoy);
          $estado = strtolower(str_replace(' ', '_', $d['estado']));
          $dias = $d['dias'];
          $max = $d['max'];
        }
      }

      $data[] = [
        'id' => $row['_ID'],
        'codigo' => $row['codigo'],
        'tipo_inmueble' => $row['tipo_inmueble'],
        'tipo_negocio' => $row['tipo_negocio'],
        'funcionario' => $row['funcionario_nombre'],
        'barrio' => $row['barrio'],
        'direccion' => $row['direccion'],
        'ruta' => $row['ruta'],
        'destinacion' => $row['destinacion_publicacion'],
        'es_retoque' => $es_retoque,
        'es_nuevo' => $es_nuevo,
        'estado' => $estado,
        'dias' => $dias,
        'max' => $max,
      ];
    }
  }

  echo json_encode([
    'success' => true,
    'data' => $data
  ]);
}

// Dispatch por action (llamado desde index.php vÃ­a include)
try {
  $action = isset($_GET['action']) ? $_GET['action'] : 'estadisticas';

  if ($action === 'estadisticas') {
    avisos_estadisticas();
  } elseif ($action === 'filtros') {
    avisos_filtros();
  } elseif ($action === 'listar') {
    avisos_listar();
  } else {
    echo json_encode(['success' => false, 'message' => 'AcciÃ³n no vÃ¡lida']);
  }
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
