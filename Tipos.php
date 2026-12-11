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

class Tipos
{
  protected static function table()
  {
    return DB_PREFIX . 'jet_cct_tipos_presupuesto';
  }

  public static function listar()
  {
    $db  = db();
    $sql = 'SELECT * FROM ' . self::table() . ' ORDER BY nombre_tipo ASC';
    $res = $db->query($sql);

    if (!$res) {
      json([
        'error'   => true,
        'message' => 'Error al consultar tipos',
        'detail'  => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);
    $byKey = [];

    $pushRow = function ($row) use (&$rows, &$byKey) {
      $tipo = trim((string) ($row['nombre_tipo'] ?? $row['tipo_presupuesto'] ?? ''));
      $area = trim((string) ($row['area'] ?? ''));
      if ($tipo === '') return;

      $key = strtolower($tipo) . '|' . strtolower($area);
      if (isset($byKey[$key])) return;

      $byKey[$key] = true;
      $rows[] = $row;
    };

    $rowsBase = $rows;
    $rows = [];
    foreach ($rowsBase as $row) {
      $pushRow($row);
    }

    usort($rows, function ($a, $b) {
      $tipoA = strtolower((string) ($a['nombre_tipo'] ?? ''));
      $tipoB = strtolower((string) ($b['nombre_tipo'] ?? ''));
      if ($tipoA === $tipoB) {
        return strcmp(
          strtolower((string) ($a['area'] ?? '')),
          strtolower((string) ($b['area'] ?? ''))
        );
      }
      return strcmp($tipoA, $tipoB);
    });

    json([
      'success' => true,
      'tipos'   => $rows,
    ]);
  }

  public static function crear()
  {
    $nombre = clean_text(param('nombre_tipo'));
    $desc   = clean_text(param('descripcion'));
    $area   = clean_text(param('area'));

    if ($nombre === null || $nombre === '') {
      json([
        'error'   => true,
        'message' => 'El nombre del tipo es obligatorio',
      ], 400);
    }

    $data = [
      'nombre_tipo' => $nombre,
      'descripcion' => $desc,
      'area'        => $area,
    ];

    $id = db_insert_array(self::table(), $data);

    json([
      'success' => true,
      'message' => 'Tipo creado correctamente',
      '_ID'     => $id,
    ], 201);
  }

  public static function actualizar()
  {
    $id = param('_ID', param('id'));
    if (!$id) {
      json([
        'error'   => true,
        'message' => 'Falta el parametro _ID para actualizar tipo',
      ], 400);
    }

    $nombre = clean_text(param('nombre_tipo'));
    $desc   = clean_text(param('descripcion'));
    $area   = clean_text(param('area'));

    $data = [];
    if ($nombre !== null && $nombre !== '') {
      $data['nombre_tipo'] = $nombre;
    }
    if ($desc !== null) {
      $data['descripcion'] = $desc;
    }
    if ($area !== null) {
      $data['area'] = $area;
    }

    if (empty($data)) {
      json([
        'error'   => true,
        'message' => 'No hay datos para actualizar tipo',
      ], 400);
    }

    db_update_array(self::table(), $id, $data);

    json([
      'success' => true,
      'message' => 'Tipo actualizado correctamente',
    ]);
  }

  public static function eliminar()
  {
    $id = param('_ID', param('id'));
    if (!$id) {
      json([
        'error'   => true,
        'message' => 'Falta el parametro _ID para eliminar tipo',
      ], 400);
    }

    $db  = db();
    $id  = (int) $id;
    $sql = 'DELETE FROM ' . self::table() . " WHERE `_ID` = {$id}";
    $ok  = $db->query($sql);

    if (!$ok) {
      json([
        'error'   => true,
        'message' => 'Error al eliminar tipo',
        'detail'  => $db->error,
      ], 500);
    }

    json([
      'success' => true,
      'message' => 'Tipo eliminado correctamente',
    ]);
  }

  public static function listarPorArea()
  {
    $area = clean_text(param('area'));

    if (!$area) {
      json([
        'error'   => true,
        'message' => 'Falta parametro area',
      ], 400);
    }

    $db = db();
    $areaEsc = $db->real_escape_string($area);

    $sql = 'SELECT * FROM ' . self::table() . "
          WHERE area = '{$areaEsc}'
          ORDER BY nombre_tipo ASC";

    $res = $db->query($sql);

    if (!$res) {
      json([
        'error'   => true,
        'message' => 'Error al consultar tipos por area',
        'detail'  => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);

    json([
      'success' => true,
      'tipos'   => $rows,
    ]);
  }
}
