<?php
// CatalogoPresupuestos.php
// Areas y tipos de presupuesto, administrados desde Presupuestos -> Areas y tipos.
//
// Los presupuestos guardan el NOMBRE del area y del tipo (ademas de id_area/id_tipo),
// asi que renombrar en el catalogo sin mas los dejaba huerfanos. Aqui:
//  - renombrar o mover un tipo/area actualiza tambien sus presupuestos y el resumen anual;
//  - no se puede borrar un area o tipo que tenga presupuestos;
//  - no se crean duplicados (mismo nombre, o mismo tipo en la misma area).

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/PresupuestosAnuales.php';

class CatalogoPresupuestos
{
  const CONSOLIDADO = 'Consolidado empresa';

  protected static function tAreas() { return DB_PREFIX . 'jet_cct_areas_presupuesto'; }
  protected static function tTipos() { return DB_PREFIX . 'jet_cct_tipos_presupuesto'; }
  protected static function tPres() { return DB_PREFIX . 'jet_cct_presupuestos'; }
  protected static function tAnual() { return DB_PREFIX . 'jet_cct_presupuestos_anuales'; }

  /** Normaliza para comparar nombres: minusculas, sin tildes ni espacios repetidos. */
  public static function clave($texto)
  {
    $t = PresupuestosAnuales::normalizarTipo($texto);
    return trim($t);
  }

  protected static function body()
  {
    $body = json_body();
    return empty($body) ? $_POST : $body;
  }

  protected static function texto($v)
  {
    $t = clean_text($v ?? '');
    return trim(preg_replace('/\s+/', ' ', (string)$t));
  }

  protected static function filas($db, $sql)
  {
    $res = $db->query($sql);
    if (!$res) throw new \RuntimeException($db->error);
    return fetch_all_assoc($res);
  }

  protected static function columnas($db, $tabla)
  {
    $cols = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $cols[] = $c['Field'];
    return $cols;
  }

  /** Anos con presupuestos que cumplen la condicion (para recalcular el resumen). */
  protected static function anos($db, $where)
  {
    $anos = [];
    foreach (self::filas($db, "SELECT DISTINCT `year` FROM " . self::tPres() . " WHERE {$where}") as $r) $anos[] = (int)$r['year'];
    foreach (self::filas($db, "SELECT DISTINCT `year` FROM " . self::tAnual() . " WHERE {$where}") as $r) $anos[] = (int)$r['year'];
    return array_values(array_unique(array_filter($anos)));
  }

  protected static function regenerar($db, array $anos)
  {
    foreach ($anos as $y) PresupuestosAnuales::regenerar($db, $y);
  }

  // GET presupuestos/catalogo
  // Areas con sus tipos y cuantos presupuestos usan cada uno.
  public static function listar()
  {
    $db = db();
    try {
      $areas = self::filas($db, "SELECT _ID, nombre_area, descripcion FROM " . self::tAreas() . " ORDER BY nombre_area");
      $tipos = self::filas($db, "SELECT _ID, nombre_tipo, descripcion, area FROM " . self::tTipos() . " ORDER BY nombre_tipo");
      $uso = self::filas($db, "
        SELECT area, tipo_presupuesto,
               COUNT(DISTINCT CONCAT(id_empleado, '|', `year`, '|', COALESCE(NULLIF(tipo_valor, ''), 'cantidad'))) AS presupuestos,
               GROUP_CONCAT(DISTINCT `year` ORDER BY `year`) AS anos
        FROM " . self::tPres() . "
        GROUP BY area, tipo_presupuesto");
    } catch (\Throwable $e) {
      json(['error' => true, 'message' => 'No se pudo leer el catalogo', 'detail' => $e->getMessage()], 500);
    }

    $usoPorTipo = [];
    $usoPorArea = [];
    foreach ($uso as $u) {
      $k = self::clave($u['area']) . '|' . self::clave($u['tipo_presupuesto']);
      $usoPorTipo[$k] = ['presupuestos' => (int)$u['presupuestos'], 'anos' => $u['anos'] ? array_map('intval', explode(',', $u['anos'])) : []];
      $ka = self::clave($u['area']);
      $usoPorArea[$ka] = ($usoPorArea[$ka] ?? 0) + (int)$u['presupuestos'];
    }

    $salidaAreas = [];
    $vistos = [];
    foreach ($areas as $a) {
      $ka = self::clave($a['nombre_area']);
      $vistos[$ka] = true;
      $salidaAreas[$ka] = [
        '_ID' => (int)$a['_ID'],
        'nombre_area' => $a['nombre_area'],
        'descripcion' => $a['descripcion'] ?? '',
        'presupuestos' => $usoPorArea[$ka] ?? 0,
        'tipos' => [],
        'en_catalogo' => true,
      ];
    }
    $tiposEnCatalogo = [];
    foreach ($tipos as $t) {
      $ka = self::clave($t['area']);
      if (!isset($salidaAreas[$ka])) {
        // Tipo cuya area no esta en el catalogo de areas.
        $salidaAreas[$ka] = ['_ID' => null, 'nombre_area' => $t['area'], 'descripcion' => '', 'presupuestos' => $usoPorArea[$ka] ?? 0, 'tipos' => [], 'en_catalogo' => false];
      }
      $kt = $ka . '|' . self::clave($t['nombre_tipo']);
      $tiposEnCatalogo[$kt] = true;
      $salidaAreas[$ka]['tipos'][] = [
        '_ID' => (int)$t['_ID'],
        'nombre_tipo' => $t['nombre_tipo'],
        'descripcion' => $t['descripcion'] ?? '',
        'area' => $t['area'],
        'presupuestos' => $usoPorTipo[$kt]['presupuestos'] ?? 0,
        'anos' => $usoPorTipo[$kt]['anos'] ?? [],
        'en_catalogo' => true,
      ];
    }
    // Presupuestos con un area/tipo que no existe en el catalogo.
    foreach ($uso as $u) {
      $ka = self::clave($u['area']);
      $kt = $ka . '|' . self::clave($u['tipo_presupuesto']);
      if (isset($tiposEnCatalogo[$kt])) continue;
      if (!isset($salidaAreas[$ka])) {
        $salidaAreas[$ka] = ['_ID' => null, 'nombre_area' => $u['area'], 'descripcion' => '', 'presupuestos' => $usoPorArea[$ka] ?? 0, 'tipos' => [], 'en_catalogo' => false];
      }
      $salidaAreas[$ka]['tipos'][] = [
        '_ID' => null,
        'nombre_tipo' => $u['tipo_presupuesto'],
        'descripcion' => '',
        'area' => $u['area'],
        'presupuestos' => (int)$u['presupuestos'],
        'anos' => $usoPorTipo[$kt]['anos'] ?? [],
        'en_catalogo' => false,
      ];
      $tiposEnCatalogo[$kt] = true;
    }

    $lista = array_values($salidaAreas);
    usort($lista, function ($a, $b) { return strcasecmp($a['nombre_area'], $b['nombre_area']); });
    foreach ($lista as &$a) {
      usort($a['tipos'], function ($x, $y) { return strcasecmp($x['nombre_tipo'], $y['nombre_tipo']); });
    }
    json(['success' => true, 'areas' => $lista]);
  }

  // POST presupuestos/catalogo/area-guardar  { _ID?, nombre_area, descripcion }
  public static function guardarArea()
  {
    $db = db();
    $b = self::body();
    $id = (int)($b['_ID'] ?? 0);
    $nombre = self::texto($b['nombre_area'] ?? '');
    $desc = self::texto($b['descripcion'] ?? '');
    if ($nombre === '') json(['error' => true, 'message' => 'El nombre del area es obligatorio'], 400);

    foreach (self::filas($db, "SELECT _ID, nombre_area FROM " . self::tAreas()) as $a) {
      if ((int)$a['_ID'] !== $id && self::clave($a['nombre_area']) === self::clave($nombre)) {
        json(['error' => true, 'message' => "Ya existe el area \"{$a['nombre_area']}\""], 409);
      }
    }

    $nombreEsc = $db->real_escape_string($nombre);
    $descEsc = $db->real_escape_string($desc);

    if ($id <= 0) {
      $db->query("INSERT INTO " . self::tAreas() . " (nombre_area, descripcion) VALUES ('{$nombreEsc}', '{$descEsc}')");
      if ($db->error) json(['error' => true, 'message' => 'No se pudo crear el area', 'detail' => $db->error], 500);
      json(['success' => true, 'message' => 'Area creada', '_ID' => (int)$db->insert_id]);
    }

    $actual = self::filas($db, "SELECT nombre_area FROM " . self::tAreas() . " WHERE _ID = {$id}");
    if (!$actual) json(['error' => true, 'message' => 'Area no encontrada'], 404);
    $viejo = $actual[0]['nombre_area'];
    if (self::clave($viejo) === self::clave(self::CONSOLIDADO) && self::clave($nombre) !== self::clave(self::CONSOLIDADO)) {
      json(['error' => true, 'message' => 'El area "Consolidado empresa" la usa el sistema y no se puede renombrar'], 409);
    }
    $viejoEsc = $db->real_escape_string($viejo);

    $db->begin_transaction();
    $sqls = ["UPDATE " . self::tAreas() . " SET nombre_area = '{$nombreEsc}', descripcion = '{$descEsc}' WHERE _ID = {$id}"];
    $anos = [];
    if ($viejo !== $nombre) {
      $anos = self::anos($db, "area = '{$viejoEsc}'");
      $sqls[] = "UPDATE " . self::tTipos() . " SET area = '{$nombreEsc}' WHERE area = '{$viejoEsc}'";
      $sqls[] = "UPDATE " . self::tPres() . " SET area = '{$nombreEsc}' WHERE area = '{$viejoEsc}'";
      $sqls[] = "UPDATE " . self::tAnual() . " SET area = '{$nombreEsc}' WHERE area = '{$viejoEsc}'";
    }
    foreach ($sqls as $sql) {
      if (!$db->query($sql)) {
        $err = $db->error;
        $db->rollback();
        json(['error' => true, 'message' => 'No se pudo actualizar el area', 'detail' => $err], 500);
      }
    }
    $db->commit();
    self::regenerar($db, $anos);
    json(['success' => true, 'message' => $viejo !== $nombre ? "Area renombrada; sus tipos y presupuestos tambien" : 'Area actualizada']);
  }

  // POST presupuestos/catalogo/area-eliminar  { _ID }
  public static function eliminarArea()
  {
    $db = db();
    $b = self::body();
    $id = (int)($b['_ID'] ?? 0);
    $actual = $id > 0 ? self::filas($db, "SELECT nombre_area FROM " . self::tAreas() . " WHERE _ID = {$id}") : [];
    if (!$actual) json(['error' => true, 'message' => 'Area no encontrada'], 404);
    $nombre = $actual[0]['nombre_area'];
    $esc = $db->real_escape_string($nombre);
    if (self::clave($nombre) === self::clave(self::CONSOLIDADO)) {
      json(['error' => true, 'message' => 'El area "Consolidado empresa" la usa el sistema y no se puede eliminar'], 409);
    }
    $tipos = (int)self::filas($db, "SELECT COUNT(*) n FROM " . self::tTipos() . " WHERE area = '{$esc}'")[0]['n'];
    $pres = (int)self::filas($db, "SELECT COUNT(*) n FROM " . self::tPres() . " WHERE area = '{$esc}'")[0]['n'];
    if ($tipos > 0 || $pres > 0) {
      json(['error' => true, 'message' => "No se puede eliminar \"{$nombre}\": tiene {$tipos} tipos y " . ($pres > 0 ? 'presupuestos registrados' : 'ningun presupuesto') . ". Elimina o mueve primero sus tipos."], 409);
    }
    $db->query("DELETE FROM " . self::tAreas() . " WHERE _ID = {$id}");
    json(['success' => true, 'message' => 'Area eliminada']);
  }

  // POST presupuestos/catalogo/tipo-guardar  { _ID?, nombre_tipo, area, descripcion }
  public static function guardarTipo()
  {
    $db = db();
    $b = self::body();
    $id = (int)($b['_ID'] ?? 0);
    $nombre = self::texto($b['nombre_tipo'] ?? '');
    $area = self::texto($b['area'] ?? '');
    $desc = self::texto($b['descripcion'] ?? '');
    if ($nombre === '' || $area === '') json(['error' => true, 'message' => 'El nombre y el area son obligatorios'], 400);

    foreach (self::filas($db, "SELECT _ID, nombre_tipo, area FROM " . self::tTipos()) as $t) {
      if ((int)$t['_ID'] !== $id && self::clave($t['nombre_tipo']) === self::clave($nombre) && self::clave($t['area']) === self::clave($area)) {
        json(['error' => true, 'message' => "Ya existe el tipo \"{$t['nombre_tipo']}\" en {$t['area']}"], 409);
      }
    }

    $nombreEsc = $db->real_escape_string($nombre);
    $areaEsc = $db->real_escape_string($area);
    $descEsc = $db->real_escape_string($desc);

    if ($id <= 0) {
      $db->query("INSERT INTO " . self::tTipos() . " (nombre_tipo, descripcion, area) VALUES ('{$nombreEsc}', '{$descEsc}', '{$areaEsc}')");
      if ($db->error) json(['error' => true, 'message' => 'No se pudo crear el tipo', 'detail' => $db->error], 500);
      json(['success' => true, 'message' => 'Tipo creado', '_ID' => (int)$db->insert_id]);
    }

    $actual = self::filas($db, "SELECT nombre_tipo, area FROM " . self::tTipos() . " WHERE _ID = {$id}");
    if (!$actual) json(['error' => true, 'message' => 'Tipo no encontrado'], 404);
    $viejoTipo = $actual[0]['nombre_tipo'];
    $viejaArea = $actual[0]['area'];
    $vtEsc = $db->real_escape_string($viejoTipo);
    $vaEsc = $db->real_escape_string($viejaArea);

    $db->begin_transaction();
    $sqls = ["UPDATE " . self::tTipos() . " SET nombre_tipo = '{$nombreEsc}', area = '{$areaEsc}', descripcion = '{$descEsc}' WHERE _ID = {$id}"];
    $anos = [];
    if ($viejoTipo !== $nombre || $viejaArea !== $area) {
      // Los presupuestos de este tipo: por id_tipo, o por nombre + area si no tienen id.
      $colsPres = self::columnas($db, self::tPres());
      $wherePres = "(tipo_presupuesto = '{$vtEsc}' AND area = '{$vaEsc}')";
      if (in_array('id_tipo', $colsPres, true)) $wherePres = "(id_tipo = {$id} OR {$wherePres})";
      $anos = self::anos($db, "tipo_presupuesto = '{$vtEsc}' AND area = '{$vaEsc}'");
      $setArea = "area = '{$areaEsc}'";
      if (in_array('id_area', $colsPres, true)) {
        $idArea = self::filas($db, "SELECT _ID FROM " . self::tAreas() . " WHERE nombre_area = '{$areaEsc}' LIMIT 1");
        $setArea .= $idArea ? ", id_area = " . (int)$idArea[0]['_ID'] : '';
      }
      $sqls[] = "UPDATE " . self::tPres() . " SET tipo_presupuesto = '{$nombreEsc}', {$setArea} WHERE {$wherePres}";
      $sqls[] = "UPDATE " . self::tAnual() . " SET tipo_presupuesto = '{$nombreEsc}', area = '{$areaEsc}' WHERE origen = 'manual' AND tipo_presupuesto = '{$vtEsc}' AND area = '{$vaEsc}'";
    }
    foreach ($sqls as $sql) {
      if (!$db->query($sql)) {
        $err = $db->error;
        $db->rollback();
        json(['error' => true, 'message' => 'No se pudo actualizar el tipo', 'detail' => $err], 500);
      }
    }
    $db->commit();
    self::regenerar($db, $anos);
    json(['success' => true, 'message' => ($viejoTipo !== $nombre || $viejaArea !== $area) ? 'Tipo actualizado; sus presupuestos tambien' : 'Tipo actualizado']);
  }

  // POST presupuestos/catalogo/tipo-eliminar  { _ID }
  public static function eliminarTipo()
  {
    $db = db();
    $b = self::body();
    $id = (int)($b['_ID'] ?? 0);
    $actual = $id > 0 ? self::filas($db, "SELECT nombre_tipo, area FROM " . self::tTipos() . " WHERE _ID = {$id}") : [];
    if (!$actual) json(['error' => true, 'message' => 'Tipo no encontrado'], 404);
    $tEsc = $db->real_escape_string($actual[0]['nombre_tipo']);
    $aEsc = $db->real_escape_string($actual[0]['area']);
    $pres = (int)self::filas($db, "SELECT COUNT(*) n FROM " . self::tPres() . " WHERE tipo_presupuesto = '{$tEsc}' AND area = '{$aEsc}'")[0]['n'];
    if ($pres > 0) {
      json(['error' => true, 'message' => "No se puede eliminar \"{$actual[0]['nombre_tipo']}\" en {$actual[0]['area']}: tiene presupuestos registrados. Elimina primero esos presupuestos."], 409);
    }
    $db->query("DELETE FROM " . self::tTipos() . " WHERE _ID = {$id}");
    json(['success' => true, 'message' => 'Tipo eliminado']);
  }
}
