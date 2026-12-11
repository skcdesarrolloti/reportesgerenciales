<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class GestionInmobiliaria
{
  protected static function table()
  {
    return DB_PREFIX . 'jet_cct_gestion_inmobiliaria';
  }

  // ===========================================================
  // LISTA COMPLETA
  // ===========================================================
  public static function listar()
  {
    $db = db();
    $sql = "SELECT * FROM " . self::table() . " ORDER BY year ASC, nombre_variable ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error"   => true,
        "message" => "Error al obtener registros",
        "detail"  => $db->error
      ], 500);
    }

    json([
      "success" => true,
      "items"   => fetch_all_assoc($res)
    ]);
  }

  // ===========================================================
  // LISTAR VARIABLES ÚNICAS
  // ===========================================================
  public static function listarVariables()
  {
    $db = db();
    $sql = "SELECT DISTINCT nombre_variable FROM " . self::table() . " ORDER BY nombre_variable ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error"   => true,
        "message" => "Error al consultar variables",
        "detail"  => $db->error
      ], 500);
    }

    json([
      "success" => true,
      "variables" => fetch_all_assoc($res)
    ]);
  }
  // ===========================================================
  // LISTAR TIPOS ÚNICOS
  // ===========================================================
  public static function listarTipos()
  {
    $db = db();
    $sql = "SELECT DISTINCT tipo FROM " . self::table() . " WHERE tipo IS NOT NULL AND tipo <> '' ORDER BY tipo ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error" => true,
        "message" => "Error al consultar tipos",
        "detail" => $db->error
      ], 500);
    }

    json([
      "success" => true,
      "tipos" => fetch_all_assoc($res)
    ]);
  }
  // ===========================================================
  // LISTAR AÑOS ÚNICOS

  public static function listarYears()
  {
    $db = db();
    $sql = "SELECT DISTINCT year FROM " . self::table() . " ORDER BY year ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error" => true,
        "message" => "Error al consultar años",
        "detail" => $db->error
      ], 500);
    }

    json([
      "success" => true,
      "years" => fetch_all_assoc($res)
    ]);
  }
  // ===========================================================
  // LISTAR VALORES ÚNICOS

  public static function listarValores()
  {
    $db = db();
    $sql = "SELECT DISTINCT valor FROM " . self::table() . " WHERE valor IS NOT NULL AND valor <> '' ORDER BY valor ASC";
    $res = $db->query($sql);

    if (!$res) {
      json([
        "error"   => true,
        "message" => "Error al consultar valores",
        "detail"  => $db->error
      ], 500);
    }

    json([
      "success" => true,
      "valores" => fetch_all_assoc($res)
    ]);
  }




  // ===========================================================
  // CREAR REGISTRO
  // ===========================================================
  public static function crear()
  {
    $tipo = clean_text(param('tipo'));
    $nombre = clean_text(param('nombre_variable'));
    $year   = clean_text(param('year'));
    $porc   = clean_text(param('porcentaje_participacion'));
    $valor  = clean_text(param('valor'));
    $valor_year = clean_text(param('valor_year'));
    if (!$nombre || !$year) {
      json([
        "error" => true,
        "message" => "nombre_variable y year son obligatorios"
      ], 400);
    }

    $data = [
      "tipo" => $tipo,
      "nombre_variable"          => $nombre,
      "year"                     => $year,
      "porcentaje_participacion" => $porc,
      "valor"                    => $valor,
      "valor_year"               => $valor_year
    ];

    $id = db_insert_array(self::table(), $data);

    json([
      "success" => true,
      "message" => "Registro creado correctamente",
      "_ID"     => $id
    ], 201);
  }


  // ===========================================================
  // ACTUALIZAR
  // ===========================================================
  public static function actualizar()
  {
    $id = param('_ID');
    if (!$id) {
      json(["error" => true, "message" => "Falta _ID"], 400);
    }

    $data = [];

    if (param('tipo') !== null) {
      $data['tipo'] = clean_text(param('tipo'));
    }
    if (param('nombre_variable') !== null) {
      $data['nombre_variable'] = clean_text(param('nombre_variable'));
    }
    if (param('year') !== null) {
      $data['year'] = clean_text(param('year'));
    }
    if (param('porcentaje_participacion') !== null) {
      $data['porcentaje_participacion'] = clean_text(param('porcentaje_participacion'));
    }
    if (param('valor') !== null) {
      $data['valor'] = clean_text(param('valor'));
    }
    if (param('valor_year') !== null) {  // NUEVO
      $data['valor_year'] = clean_text(param('valor_year'));
    }

    db_update_array(self::table(), $id, $data);

    json(["success" => true, "message" => "Registro actualizado"]);
  }


  // ===========================================================
  // ELIMINAR
  // ===========================================================
  public static function eliminar()
  {
    $id = param('_ID');
    if (!$id) {
      json(["error" => true, "message" => "Falta _ID"], 400);
    }

    $db = db();
    $sql = "DELETE FROM " . self::table() . " WHERE _ID = " . (int)$id;

    if (!$db->query($sql)) {
      json([
        "error" => true,
        "message" => "Error al eliminar",
        "detail" => $db->error
      ], 500);
    }

    json(["success" => true, "message" => "Registro eliminado"]);
  }
}
