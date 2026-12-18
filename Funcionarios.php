<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// CORS headers MUST come first
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Others-Apps-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

header('Content-Type: application/json; charset=utf-8');

// Funcionarios.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/FuncionariosReporteConfig.php';

class Funcionarios
{
  public static function reporteConfig()
  {
    try {
      json(FuncionariosReporteConfig::read(db()));
    } catch (Throwable $e) {
      json(['error' => true, 'message' => 'No se pudo cargar la configuración del reporte funcionario.'], 500);
    }
  }

  public static function guardarReporteConfig()
  {
    try {
      $config = FuncionariosReporteConfig::save(db(), json_body());
      json(array_merge(['success' => true], $config));
    } catch (InvalidArgumentException $e) {
      json(['error' => true, 'message' => $e->getMessage()], 400);
    } catch (Throwable $e) {
      json(['error' => true, 'message' => 'No se pudo guardar la configuración del reporte funcionario.'], 500);
    }
  }

  protected static function table()
  {
    // Tabla JetEngine de funcionarios
    return DB_PREFIX . 'jet_cct_funcionarios';
  }

  protected static function tableGlobales()
  {
    return DB_PREFIX . 'jet_cct_funcionarios_globales';
  }

  protected static function tableExists($db, $table)
  {
    $esc = $db->real_escape_string($table);
    $res = $db->query("SHOW TABLES LIKE '{$esc}'");
    return $res && $res->num_rows > 0;
  }

  protected static function hasColumn($db, $table, $column)
  {
    if (!self::tableExists($db, $table)) return false;
    $tbl = $db->real_escape_string($table);
    $col = $db->real_escape_string($column);
    $res = $db->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
    return $res && $res->num_rows > 0;
  }

  protected static function ensureTableGlobales($db)
  {
    $table = self::tableGlobales();
    $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
      `_ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `id_empleado_global` VARCHAR(64) NOT NULL,
      `ids_funcionarios` LONGTEXT NOT NULL,
      `nombre_global` VARCHAR(255) NULL,
      `activo` VARCHAR(5) NOT NULL DEFAULT 'Si',
      `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`_ID`),
      UNIQUE KEY `uk_global` (`id_empleado_global`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci";
    $ok = $db->query($sql);
    if (!$ok) {
      json([
        "error" => true,
        "message" => "Error creando tabla de funcionarios globales",
        "detail" => $db->error,
      ], 500);
    }
  }

  protected static function normalizeIds($raw)
  {
    if ($raw === null) return [];

    $arr = [];
    if (is_array($raw)) {
      $arr = $raw;
    } else {
      $str = trim((string) $raw);
      if ($str === '') return [];

      $decoded = json_decode($str, true);
      if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $arr = $decoded;
      } else {
        $arr = array_map('trim', explode(',', $str));
      }
    }

    $ids = [];
    foreach ($arr as $id) {
      $val = trim((string) $id);
      if ($val !== '') $ids[] = $val;
    }

    return array_values(array_unique($ids));
  }

  protected static function parseActivo($value)
  {
    $v = strtolower(trim((string) $value));
    if (in_array($v, ['0', 'no', 'false', 'inactivo'], true)) return 'No';
    return 'Si';
  }

  protected static function othersAppsSharedKeyIsValid()
  {
    $expected = trim((string) (getenv('OTHERS_APPS_SHARED_KEY') ?: ''));
    if ($expected === '') return true;
    $provided = trim((string) ($_SERVER['HTTP_X_OTHERS_APPS_KEY'] ?? ''));
    if ($provided === '') return false;
    return hash_equals($expected, $provided);
  }

  public static function loginOthersApps()
  {
    if (!self::othersAppsSharedKeyIsValid()) {
      json([
        'success' => false,
        'message' => 'No autorizado para autenticacion externa.',
      ], 403);
    }

    $db = db();
    $table = self::table();

    if (!self::hasColumn($db, $table, 'user_others_apss') || !self::hasColumn($db, $table, 'pass_others_apss')) {
      json([
        'success' => false,
        'message' => 'No existen columnas de acceso user_others_apss/pass_others_apss en funcionarios.',
      ], 500);
    }

    $user = trim((string) param('user', ''));
    $pass = (string) param('pass', '');

    if ($user === '' || $pass === '') {
      json([
        'success' => false,
        'message' => 'Usuario y contrasena son obligatorios.',
      ], 400);
    }

    $cargoCol = '';
    foreach (['nombre_cargo', 'cargo', 'rol'] as $candidate) {
      if (self::hasColumn($db, $table, $candidate)) {
        $cargoCol = $candidate;
        break;
      }
    }
    $cargoSelect = $cargoCol !== '' ? (", `{$cargoCol}` AS cargo_auth") : ", '' AS cargo_auth";

    $sql = "SELECT _ID, id_empleado, nombre, activo, user_others_apss, pass_others_apss{$cargoSelect}
            FROM {$table}
            WHERE TRIM(COALESCE(user_others_apss, '')) = ?
            LIMIT 1";
    $st = $db->prepare($sql);
    if (!$st) {
      json([
        'success' => false,
        'message' => 'No se pudo preparar consulta de autenticacion.',
        'detail' => $db->error,
      ], 500);
    }

    $st->bind_param('s', $user);
    $st->execute();
    $res = $st->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    if ($res) $res->free();
    $st->close();

    if (!$row) {
      json([
        'success' => false,
        'message' => 'Credenciales invalidas.',
      ], 401);
    }

    $activo = strtolower(trim((string) ($row['activo'] ?? 'Si')));
    if (in_array($activo, ['no', '0', 'false', 'inactivo'], true)) {
      json([
        'success' => false,
        'message' => 'El funcionario esta inactivo.',
      ], 403);
    }

    $stored = (string) ($row['pass_others_apss'] ?? '');
    $ok = false;
    if ($stored !== '') {
      if (hash_equals($stored, $pass)) {
        $ok = true;
      } else {
        $info = password_get_info($stored);
        if (!empty($info['algo'])) {
          $ok = password_verify($pass, $stored);
        }
      }
    }

    if (!$ok) {
      json([
        'success' => false,
        'message' => 'Credenciales invalidas.',
      ], 401);
    }

    json([
      'success' => true,
      'auth' => [
        'ok' => true,
        'funcionario_row_id' => (int) ($row['_ID'] ?? 0),
        'id_empleado' => trim((string) ($row['id_empleado'] ?? '')),
        'nombre' => trim((string) ($row['nombre'] ?? '')),
        'cargo' => trim((string) ($row['cargo_auth'] ?? '')),
        'user' => trim((string) ($row['user_others_apss'] ?? '')),
      ],
    ]);
  }

  public static function listarGlobales()
  {
    $db = db();
    self::ensureTableGlobales($db);

    $table = self::tableGlobales();
    $all = strtolower((string) param('all', '0'));
    $includeAll = in_array($all, ['1', 'true', 'si', 'yes'], true);

    $sql = "SELECT _ID, id_empleado_global, ids_funcionarios, nombre_global, activo, updated_at
            FROM {$table}";
    if (!$includeAll) {
      $sql .= " WHERE activo = 'Si'";
    }
    $sql .= " ORDER BY id_empleado_global ASC";

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error" => true,
        "message" => "Error consultando funcionarios globales",
        "detail" => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);
    $groups = [];
    $mapa = [];
    foreach ($rows as $row) {
      $idGlobal = trim((string) ($row['id_empleado_global'] ?? ''));
      if ($idGlobal === '') continue;

      $ids = self::normalizeIds($row['ids_funcionarios'] ?? []);
      if (!in_array($idGlobal, $ids, true)) {
        array_unshift($ids, $idGlobal);
      }
      $ids = array_values(array_unique($ids));

      $group = [
        "_ID" => (int) ($row['_ID'] ?? 0),
        "id_empleado_global" => $idGlobal,
        "nombre_global" => (string) ($row['nombre_global'] ?? ''),
        "activo" => (string) ($row['activo'] ?? 'Si'),
        "ids_funcionarios" => $ids,
        "updated_at" => $row['updated_at'] ?? null,
      ];
      $groups[] = $group;
      $mapa[$idGlobal] = $ids;
    }

    json([
      "success" => true,
      "groups" => $groups,
      "mapa" => $mapa,
    ]);
  }

  public static function guardarGlobal()
  {
    $db = db();
    self::ensureTableGlobales($db);

    $idGlobal = trim((string) param('id_empleado_global', ''));
    $nombreGlobal = trim((string) param('nombre_global', ''));
    $idsRaw = param('ids_funcionarios', null);
    if ($idsRaw === null) $idsRaw = param('ids', null);
    if ($idsRaw === null) $idsRaw = param('funcionarios', null);
    $ids = self::normalizeIds($idsRaw);
    $activo = self::parseActivo(param('activo', 'Si'));

    if ($idGlobal === '') {
      json([
        "error" => true,
        "message" => "id_empleado_global es obligatorio",
      ], 400);
    }
    if (empty($ids)) {
      json([
        "error" => true,
        "message" => "Debes enviar al menos un id en ids_funcionarios",
      ], 400);
    }

    if (!in_array($idGlobal, $ids, true)) {
      array_unshift($ids, $idGlobal);
    }
    $ids = array_values(array_unique($ids));

    $table = self::tableGlobales();
    $idEsc = $db->real_escape_string($idGlobal);
    $nombreEsc = $db->real_escape_string($nombreGlobal);
    $activoEsc = $db->real_escape_string($activo);
    $idsJsonEsc = $db->real_escape_string(json_encode($ids, JSON_UNESCAPED_UNICODE));

    $sql = "INSERT INTO {$table}
      (id_empleado_global, ids_funcionarios, nombre_global, activo, updated_at)
      VALUES ('{$idEsc}', '{$idsJsonEsc}', '{$nombreEsc}', '{$activoEsc}', NOW())
      ON DUPLICATE KEY UPDATE
        ids_funcionarios = VALUES(ids_funcionarios),
        nombre_global = VALUES(nombre_global),
        activo = VALUES(activo),
        updated_at = NOW()";

    $ok = $db->query($sql);
    if (!$ok) {
      json([
        "error" => true,
        "message" => "Error guardando funcionario global",
        "detail" => $db->error,
      ], 500);
    }

    json([
      "success" => true,
      "group" => [
        "id_empleado_global" => $idGlobal,
        "nombre_global" => $nombreGlobal,
        "activo" => $activo,
        "ids_funcionarios" => $ids,
      ],
    ]);
  }

  public static function eliminarGlobal()
  {
    $db = db();
    self::ensureTableGlobales($db);

    $idGlobal = trim((string) param('id_empleado_global', ''));
    if ($idGlobal === '') {
      json([
        "error" => true,
        "message" => "id_empleado_global es obligatorio",
      ], 400);
    }

    $hard = strtolower((string) param('hard', '0'));
    $isHard = in_array($hard, ['1', 'true', 'si', 'yes'], true);
    $idEsc = $db->real_escape_string($idGlobal);
    $table = self::tableGlobales();

    if ($isHard) {
      $sql = "DELETE FROM {$table} WHERE id_empleado_global = '{$idEsc}'";
    } else {
      $sql = "UPDATE {$table}
              SET activo = 'No', updated_at = NOW()
              WHERE id_empleado_global = '{$idEsc}'";
    }

    $ok = $db->query($sql);
    if (!$ok) {
      json([
        "error" => true,
        "message" => "Error eliminando funcionario global",
        "detail" => $db->error,
      ], 500);
    }

    json([
      "success" => true,
      "id_empleado_global" => $idGlobal,
      "mode" => $isHard ? "hard" : "soft",
    ]);
  }

  public static function listarActivos()
  {
    $db = db();
    $table = self::table();
    $includeInactiveRaw = strtolower(trim((string) param('include_inactive', '0')));
    $includeInactive = in_array($includeInactiveRaw, ['1', 'true', 'si', 'yes'], true);
    $whereBase = $includeInactive ? '1=1' : "f.activo = 'Si'";
    $hasFuncIdCargo = self::hasColumn($db, $table, 'id_cargo');

    // Filtrar por roles si se especifica
    // OpciÃ³n 1: &compensacion=1 (legado)
    // OpciÃ³n 2: &roles=Comercial,Servicio%20al%20cliente (nuevo)

    $cargosTable = DB_PREFIX . 'jet_cct_cargos';
    $hasCargosTable = self::tableExists($db, $cargosTable);
    $hasFuncNombreCargo = self::hasColumn($db, $table, 'nombre_cargo');

    if ($hasCargosTable) {
      $nombreCargoSelect = $hasFuncNombreCargo
        ? "COALESCE(NULLIF(TRIM(c.nombre_cargo), ''), NULLIF(TRIM(f.nombre_cargo), '')) AS nombre_cargo"
        : "c.nombre_cargo";
      $sql = "SELECT f.*, {$nombreCargoSelect}
              FROM {$table} f
              LEFT JOIN {$cargosTable} c ON c._ID = f.id_cargo
              WHERE {$whereBase}";
    } elseif ($hasFuncNombreCargo) {
      $sql = "SELECT f.*, TRIM(COALESCE(f.nombre_cargo, '')) AS nombre_cargo
              FROM {$table} f
              WHERE {$whereBase}";
    } else {
      $sql = "SELECT f.*, '' AS nombre_cargo
              FROM {$table} f
              WHERE {$whereBase}";
    }

    // Si viene el parÃ¡metro roles
    if (isset($_GET['roles']) && !empty($_GET['roles'])) {
      $rolesStr = sanitize($_GET['roles']);
      $roles = array_map('trim', explode(',', $rolesStr));
      $roles = array_map(function ($r) use ($db) {
        return "'" . $db->real_escape_string($r) . "'";
      }, $roles);
      $rolesList = implode(',', $roles);
      $sql .= " AND f.rol IN ({$rolesList})";
    }
    // Si viene compensacion=1 (legado)
    else if (isset($_GET['compensacion']) && $_GET['compensacion'] === '1') {
      $sql .= " AND f.rol IN ('Servicio al cliente', 'Comercial', 'Gerencia')";
    }

    // Filtro opcional por id_cargo (acepta uno o varios separados por coma).
    // Soporta tanto valor exacto como formato CSV legacy en la columna.
    $idCargoRaw = trim((string) param('id_cargo', ''));
    if ($hasFuncIdCargo && $idCargoRaw !== '') {
      $idsCargo = array_values(array_unique(array_filter(
        array_map('trim', explode(',', $idCargoRaw)),
        fn($v) => $v !== ''
      )));

      if (!empty($idsCargo)) {
        $conds = [];
        foreach ($idsCargo as $idCargo) {
          $idEsc = $db->real_escape_string($idCargo);
          $conds[] = "TRIM(COALESCE(CAST(f.id_cargo AS CHAR), '')) = '{$idEsc}'";
          $conds[] = "FIND_IN_SET('{$idEsc}', REPLACE(TRIM(COALESCE(CAST(f.id_cargo AS CHAR), '')), ' ', '')) > 0";
        }
        if (!empty($conds)) {
          $sql .= " AND (" . implode(' OR ', $conds) . ")";
        }
      }
    }

    $sql .= " ORDER BY f.nombre ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error"   => true,
        "message" => "Error al consultar funcionarios",
        "detail"  => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);
    // La API es abierta: nunca devolver la clave de acceso de otras apps (la usa solo el login).
    foreach ($rows as &$row) unset($row['pass_others_apss']);
    unset($row);

    json([
      "success"      => true,
      "funcionarios" => $rows,
    ]);
  }

  public static function listarCargos()
  {
    $db = db();
    $cargos = [];
    $cargosItemsMap = [];

    $cargosTable = DB_PREFIX . 'jet_cct_cargos';
    $funcTable = self::table();
    $hasCargosTable = self::tableExists($db, $cargosTable);
    $hasFuncNombreCargo = self::hasColumn($db, $funcTable, 'nombre_cargo');
    $hasFuncIdCargo = self::hasColumn($db, $funcTable, 'id_cargo');

    $addCargoItem = function ($idRaw, $nombreRaw) use (&$cargosItemsMap) {
      $id = trim((string) $idRaw);
      $nombre = trim((string) $nombreRaw);
      if ($id === '' || $nombre === '') return;
      if (!isset($cargosItemsMap[$id])) {
        $cargosItemsMap[$id] = [
          'id_cargo' => $id,
          'nombre_cargo' => $nombre,
        ];
      }
    };

    if ($hasCargosTable) {
      $sqlCargos = "SELECT DISTINCT
                      TRIM(CAST(_ID AS CHAR)) AS id_cargo,
                      TRIM(nombre_cargo) AS nombre_cargo
                    FROM {$cargosTable}
                    WHERE TRIM(COALESCE(nombre_cargo, '')) <> ''";
      $resCargos = $db->query($sqlCargos);
      if ($resCargos) {
        foreach (fetch_all_assoc($resCargos) as $row) {
          $nombre = trim((string) ($row['nombre_cargo'] ?? ''));
          if ($nombre !== '') $cargos[] = $nombre;
          $addCargoItem($row['id_cargo'] ?? '', $nombre);
        }
      }
    }

    if ($hasCargosTable) {
      $sqlFromFunciones = "SELECT DISTINCT
                             TRIM(CAST(c._ID AS CHAR)) AS id_cargo,
                             TRIM(c.nombre_cargo) AS nombre_cargo
                           FROM {$funcTable} f
                           LEFT JOIN {$cargosTable} c ON c._ID = f.id_cargo
                           WHERE TRIM(COALESCE(c.nombre_cargo, '')) <> ''";
      $resFromFunciones = $db->query($sqlFromFunciones);
      if ($resFromFunciones) {
        foreach (fetch_all_assoc($resFromFunciones) as $row) {
          $nombre = trim((string) ($row['nombre_cargo'] ?? ''));
          if ($nombre !== '') $cargos[] = $nombre;
          $addCargoItem($row['id_cargo'] ?? '', $nombre);
        }
      }
    }

    if ($hasFuncNombreCargo) {
      $sqlFromFuncionarios = "SELECT DISTINCT TRIM(nombre_cargo) AS nombre_cargo
                              FROM {$funcTable}
                              WHERE TRIM(COALESCE(nombre_cargo, '')) <> ''";
      $resFromFuncionarios = $db->query($sqlFromFuncionarios);
      if ($resFromFuncionarios) {
        foreach (fetch_all_assoc($resFromFuncionarios) as $row) {
          $nombre = trim((string) ($row['nombre_cargo'] ?? ''));
          if ($nombre !== '') $cargos[] = $nombre;
        }
      }
    }

    if ($hasFuncNombreCargo && $hasFuncIdCargo) {
      $sqlItemsFromFuncionarios = "SELECT DISTINCT
                                     TRIM(CAST(id_cargo AS CHAR)) AS id_cargo,
                                     TRIM(nombre_cargo) AS nombre_cargo
                                   FROM {$funcTable}
                                   WHERE TRIM(COALESCE(nombre_cargo, '')) <> ''
                                     AND TRIM(COALESCE(CAST(id_cargo AS CHAR), '')) <> ''";
      $resItemsFromFuncionarios = $db->query($sqlItemsFromFuncionarios);
      if ($resItemsFromFuncionarios) {
        foreach (fetch_all_assoc($resItemsFromFuncionarios) as $row) {
          $addCargoItem($row['id_cargo'] ?? '', $row['nombre_cargo'] ?? '');
        }
      }
    }

    $uniq = [];
    foreach ($cargos as $cargo) {
      if (!in_array($cargo, $uniq, true)) $uniq[] = $cargo;
    }
    sort($uniq, SORT_NATURAL | SORT_FLAG_CASE);

    $cargosItems = array_values($cargosItemsMap);
    usort($cargosItems, function ($a, $b) {
      $na = (string) ($a['nombre_cargo'] ?? '');
      $nb = (string) ($b['nombre_cargo'] ?? '');
      $cmp = strcasecmp($na, $nb);
      if ($cmp !== 0) return $cmp;
      return strcmp((string) ($a['id_cargo'] ?? ''), (string) ($b['id_cargo'] ?? ''));
    });

    json([
      "success" => true,
      "cargos" => $uniq,
      "cargos_items" => $cargosItems,
    ]);
  }
}

