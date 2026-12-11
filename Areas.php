<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class Areas
{
  protected static function table()
  {
    return DB_PREFIX . 'jet_cct_areas_presupuesto';
  }

  public static function listar()
  {
    $db = db();
    $rows = [];
    $seen = [];

    $pushArea = function ($nombre, $baseRow = [], $origen = 'catalogo') use (&$rows, &$seen) {
      $txt = trim((string) $nombre);
      if ($txt === '') return;

      $key = strtolower($txt);
      if (isset($seen[$key])) return;
      $seen[$key] = true;

      $rows[] = array_merge([
        '_ID'         => null,
        'nombre_area' => $txt,
        'descripcion' => '',
        '_origen'     => $origen,
      ], $baseRow);
    };

    $sqlBase = 'SELECT * FROM ' . self::table() . ' ORDER BY nombre_area ASC';
    $resBase = $db->query($sqlBase);
    if ($resBase) {
      while ($row = $resBase->fetch_assoc()) {
        $pushArea($row['nombre_area'] ?? $row['area'] ?? '', $row, 'areas');
      }
    }

    usort($rows, function ($a, $b) {
      return strcmp(
        strtolower((string) ($a['nombre_area'] ?? '')),
        strtolower((string) ($b['nombre_area'] ?? ''))
      );
    });

    json([
      'success' => true,
      'areas'   => $rows,
    ]);
  }

  public static function crear()
  {
    $nombre = clean_text(param('nombre_area'));
    $desc   = clean_text(param('descripcion'));

    if ($nombre === null || $nombre === '') {
      json([
        'error'   => true,
        'message' => 'El nombre del area es obligatorio',
      ], 400);
    }

    $data = [
      'nombre_area' => $nombre,
      'descripcion' => $desc,
    ];

    $id = db_insert_array(self::table(), $data);

    json([
      'success' => true,
      'message' => 'Area creada correctamente',
      '_ID'     => $id,
    ], 201);
  }

  public static function actualizar()
  {
    $id = param('_ID', param('id'));
    if (!$id) {
      json([
        'error'   => true,
        'message' => 'Falta el parametro _ID para actualizar area',
      ], 400);
    }

    $nombre = clean_text(param('nombre_area'));
    $desc   = clean_text(param('descripcion'));

    $data = [];
    if ($nombre !== null && $nombre !== '') {
      $data['nombre_area'] = $nombre;
    }
    if ($desc !== null) {
      $data['descripcion'] = $desc;
    }

    if (empty($data)) {
      json([
        'error'   => true,
        'message' => 'No hay datos para actualizar area',
      ], 400);
    }

    db_update_array(self::table(), $id, $data);

    json([
      'success' => true,
      'message' => 'Area actualizada correctamente',
    ]);
  }

  public static function eliminar()
  {
    $id = param('_ID', param('id'));
    if (!$id) {
      json([
        'error'   => true,
        'message' => 'Falta el parametro _ID para eliminar area',
      ], 400);
    }

    $db  = db();
    $id  = (int) $id;
    $sql = 'DELETE FROM ' . self::table() . " WHERE `_ID` = {$id}";
    $ok  = $db->query($sql);

    if (!$ok) {
      json([
        'error'   => true,
        'message' => 'Error al eliminar area',
        'detail'  => $db->error,
      ], 500);
    }

    json([
      'success' => true,
      'message' => 'Area eliminada correctamente',
    ]);
  }
}
