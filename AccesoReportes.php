<?php
// AccesoReportes.php - Quién entra a Reportes gerenciales y qué ve, según su cargo.
//
// Rutas:
//   POST acceso/enlace        { token }  → valida el enlace firmado del panel y entrega una sesión.
//   GET  acceso/estado        (Authorization: Bearer <sesión>) → si el acceso está activo, el perfil y lo que puede ver.
//   GET  acceso/config        (administrador) → cargos, cuántos funcionarios tiene cada uno y su visibilidad guardada.
//   POST acceso/config/save   (administrador) { id_cargo, claves[], admin } → guarda la visibilidad de un cargo.
//
// La visibilidad se guarda en {prefijo}rg_acceso_cargos. Un cargo sin fila no ve ninguna sección.
// Administradores: los cargos marcados como administradores y los id_empleado de REPORTES_ACCESO_ADMINS (config):
// ven todo y configuran. Sin REPORTES_ENLACE_SECRET el acceso queda apagado y todo se ve como antes.
//
// Nada de esto toca las demás rutas de la API: «Mis presupuestos y ejecuciones» y Métricas de los paneles
// siguen consultando presupuestos/ejecución igual que hoy.

require_once __DIR__ . '/AccesoFirma.php';

class AccesoReportes
{
  protected static function tabla()
  {
    return DB_PREFIX . 'rg_acceso_cargos';
  }

  protected static function tablaFuncionarios()
  {
    return DB_PREFIX . 'jet_cct_funcionarios';
  }

  protected static function tablaCargos()
  {
    return DB_PREFIX . 'jet_cct_cargos';
  }

  protected static function asegurarTabla($db)
  {
    $t = self::tabla();
    $ok = $db->query("CREATE TABLE IF NOT EXISTS `{$t}` (
      `id_cargo` VARCHAR(40) NOT NULL,
      `claves` LONGTEXT NOT NULL,
      `admin` TINYINT(1) NOT NULL DEFAULT 0,
      `updated_by` VARCHAR(40) NULL,
      `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id_cargo`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    if (!$ok) json(['success' => false, 'message' => 'No se pudo crear la tabla de visibilidad por cargo.', 'detail' => $db->error], 500);
  }

  protected static function hayColumna($db, $tabla, $columna)
  {
    $t = $db->real_escape_string($tabla);
    $c = $db->real_escape_string($columna);
    $res = $db->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
    return $res && $res->num_rows > 0;
  }

  /** Funcionario activo con su cargo, o null. */
  protected static function funcionario($db, $idEmpleado)
  {
    $f = self::tablaFuncionarios();
    $c = self::tablaCargos();
    $idCargo = self::hayColumna($db, $f, 'id_cargo') ? 'TRIM(CAST(f.id_cargo AS CHAR))' : "''";
    $st = $db->prepare("SELECT f.id_empleado, f.nombre, f.activo, {$idCargo} AS id_cargo, TRIM(COALESCE(c.nombre_cargo, '')) AS nombre_cargo
                        FROM {$f} f LEFT JOIN {$c} c ON c._ID = f.id_cargo
                        WHERE TRIM(CAST(f.id_empleado AS CHAR)) = ? LIMIT 1");
    if (!$st) return null;
    $st->bind_param('s', $idEmpleado);
    $st->execute();
    $res = $st->get_result();
    $fila = $res ? $res->fetch_assoc() : null;
    $st->close();
    if (!$fila) return null;
    if (in_array(strtolower(trim((string) ($fila['activo'] ?? 'Si'))), ['no', '0', 'false', 'inactivo'], true)) return null;
    return [
      'id_empleado' => trim((string) $fila['id_empleado']),
      'nombre' => trim((string) $fila['nombre']),
      'id_cargo' => trim((string) $fila['id_cargo']),
      'cargo' => trim((string) $fila['nombre_cargo']),
    ];
  }

  /** Visibilidad guardada de un cargo: ['claves' => [...], 'admin' => bool, 'guardado' => bool]. */
  protected static function visibilidad($db, $idCargo)
  {
    self::asegurarTabla($db);
    $t = self::tabla();
    $st = $db->prepare("SELECT claves, admin FROM {$t} WHERE id_cargo = ? LIMIT 1");
    $st->bind_param('s', $idCargo);
    $st->execute();
    $res = $st->get_result();
    $fila = $res ? $res->fetch_assoc() : null;
    $st->close();
    if (!$fila) return ['claves' => [], 'admin' => false, 'guardado' => false];
    return ['claves' => AccesoFirma::limpiarClaves(json_decode((string) $fila['claves'], true)), 'admin' => (int) $fila['admin'] === 1, 'guardado' => true];
  }

  /** Perfil y permisos de un id_empleado, o null si no es un funcionario activo. */
  protected static function perfil($db, $idEmpleado)
  {
    $f = self::funcionario($db, $idEmpleado);
    if (!$f) return null;
    $v = self::visibilidad($db, $f['id_cargo']);
    $admin = $v['admin'] || in_array($f['id_empleado'], AccesoFirma::adminsConfig(), true);
    return [
      'perfil' => $f,
      'permisos' => ['admin' => $admin, 'todo' => $admin, 'claves' => $admin ? [] : $v['claves']],
    ];
  }

  protected static function sesionDelPedido()
  {
    $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($h, 'Bearer ') === 0) return trim(substr($h, 7));
    return trim((string) param('sesion', ''));
  }

  /** Perfil y permisos de quien hace el pedido con una sesión firmada, o null (sin sesión, vencida o sin firma activa). */
  public static function perfilDelPedido()
  {
    $secreto = AccesoFirma::secreto();
    if ($secreto === '') return null;
    $datos = AccesoFirma::verificar(self::sesionDelPedido(), 'sesion', $secreto);
    return $datos ? self::perfil(db(), $datos['id']) : null;
  }

  /** Modo de la API (ApiClaves.php): el frontend envía la sesión también en las consultas si es «exigir». */
  protected static function modoApi()
  {
    return class_exists('ApiClaves') ? ApiClaves::modoEfectivo() : 'abierta';
  }

  /** POST acceso/enlace */
  public static function enlace()
  {
    $secreto = AccesoFirma::secreto();
    if ($secreto === '') json(['success' => true, 'activo' => false, 'api_modo' => self::modoApi()]);
    $datos = AccesoFirma::verificar((string) param('token', ''), 'enlace', $secreto);
    if (!$datos) json(['success' => false, 'activo' => true, 'message' => 'El enlace no es válido o ya venció. Vuelva a entrar desde el panel.'], 401);
    $db = db();
    $p = self::perfil($db, $datos['id']);
    if (!$p) json(['success' => false, 'activo' => true, 'message' => 'No encontramos un funcionario activo con ese enlace.'], 403);
    json(['success' => true, 'activo' => true, 'api_modo' => self::modoApi(), 'sesion' => AccesoFirma::sesion($datos['id'], $secreto)] + $p);
  }

  /** GET acceso/estado */
  public static function estado()
  {
    $secreto = AccesoFirma::secreto();
    if ($secreto === '') json(['success' => true, 'activo' => false, 'api_modo' => self::modoApi()]);
    $datos = AccesoFirma::verificar(self::sesionDelPedido(), 'sesion', $secreto);
    if (!$datos) json(['success' => true, 'activo' => true, 'api_modo' => self::modoApi(), 'perfil' => null]);
    $p = self::perfil(db(), $datos['id']);
    if (!$p) json(['success' => true, 'activo' => true, 'api_modo' => self::modoApi(), 'perfil' => null]);
    json(['success' => true, 'activo' => true, 'api_modo' => self::modoApi()] + $p);
  }

  /** Corta el pedido si quien lo hace no es administrador. Devuelve su perfil. */
  protected static function exigirAdmin($db)
  {
    $secreto = AccesoFirma::secreto();
    if ($secreto === '') json(['success' => false, 'message' => 'El acceso por cargos no está activo (falta REPORTES_ENLACE_SECRET).'], 409);
    $datos = AccesoFirma::verificar(self::sesionDelPedido(), 'sesion', $secreto);
    $p = $datos ? self::perfil($db, $datos['id']) : null;
    if (!$p || !$p['permisos']['admin']) json(['success' => false, 'message' => 'Solo un administrador puede ver o cambiar la visibilidad por cargo.'], 403);
    return $p;
  }

  /** GET acceso/config */
  public static function config()
  {
    $db = db();
    self::exigirAdmin($db);
    self::asegurarTabla($db);
    $c = self::tablaCargos();
    $f = self::tablaFuncionarios();
    $t = self::tabla();
    $conteo = [];
    if (self::hayColumna($db, $f, 'id_cargo')) {
      $res = $db->query("SELECT TRIM(CAST(id_cargo AS CHAR)) AS id_cargo, COUNT(*) AS n FROM {$f} WHERE activo = 'Si' GROUP BY id_cargo");
      foreach ($res ? fetch_all_assoc($res) : [] as $r) $conteo[$r['id_cargo']] = (int) $r['n'];
    }
    $guardado = [];
    $res = $db->query("SELECT id_cargo, claves, admin, updated_at FROM {$t}");
    foreach ($res ? fetch_all_assoc($res) : [] as $r) {
      $guardado[$r['id_cargo']] = ['claves' => AccesoFirma::limpiarClaves(json_decode((string) $r['claves'], true)), 'admin' => (int) $r['admin'] === 1, 'updated_at' => $r['updated_at']];
    }
    $cargos = [];
    $res = $db->query("SELECT TRIM(CAST(_ID AS CHAR)) AS id_cargo, TRIM(nombre_cargo) AS nombre_cargo FROM {$c} WHERE TRIM(COALESCE(nombre_cargo, '')) <> '' ORDER BY nombre_cargo");
    foreach ($res ? fetch_all_assoc($res) : [] as $r) {
      $g = $guardado[$r['id_cargo']] ?? null;
      $cargos[] = [
        'id_cargo' => $r['id_cargo'],
        'nombre_cargo' => $r['nombre_cargo'],
        'funcionarios' => $conteo[$r['id_cargo']] ?? 0,
        'claves' => $g ? $g['claves'] : [],
        'admin' => $g ? $g['admin'] : false,
        'guardado' => (bool) $g,
        'updated_at' => $g ? $g['updated_at'] : null,
      ];
    }
    json(['success' => true, 'cargos' => $cargos, 'admins_config' => AccesoFirma::adminsConfig()]);
  }

  /** POST acceso/config/save */
  public static function guardar()
  {
    $db = db();
    $quien = self::exigirAdmin($db);
    self::asegurarTabla($db);
    $idCargo = trim((string) param('id_cargo', ''));
    if ($idCargo === '' || !preg_match('/^[0-9A-Za-z_-]{1,40}$/', $idCargo)) json(['success' => false, 'message' => 'Cargo no válido.'], 400);
    $claves = AccesoFirma::limpiarClaves(param('claves', []));
    $admin = in_array(strtolower(trim((string) param('admin', '0'))), ['1', 'true', 'si'], true) ? 1 : 0;
    // Nadie se quita a sí mismo el permiso de administrador por accidente (salvo que lo sea por config).
    $propio = $quien['perfil']['id_cargo'] === $idCargo && !in_array($quien['perfil']['id_empleado'], AccesoFirma::adminsConfig(), true);
    if ($propio && !$admin) json(['success' => false, 'message' => 'No puede quitarle a su propio cargo el permiso de administrar: pídaselo a otro administrador.'], 409);
    $json = json_encode($claves, JSON_UNESCAPED_UNICODE);
    $por = $quien['perfil']['id_empleado'];
    $t = self::tabla();
    $st = $db->prepare("INSERT INTO {$t} (id_cargo, claves, admin, updated_by) VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE claves = VALUES(claves), admin = VALUES(admin), updated_by = VALUES(updated_by)");
    $st->bind_param('ssis', $idCargo, $json, $admin, $por);
    $ok = $st->execute();
    $st->close();
    if (!$ok) json(['success' => false, 'message' => 'No se pudo guardar.', 'detail' => $db->error], 500);
    json(['success' => true, 'id_cargo' => $idCargo, 'claves' => $claves, 'admin' => (bool) $admin]);
  }
}
