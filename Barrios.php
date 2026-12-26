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
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/AvisosFachada.php';

class Barrios
{
  public static function listar()
  {
    $db = db();
    $table = DB_PREFIX . 'jet_cct_barrios';

    $rows = [];
    $hasCol = $db->query("SHOW COLUMNS FROM {$table} LIKE 'barrio'");
    // detalle=1: una fila por registro del catálogo con su identificador (_ID), ciudad, departamento y la clave
    // normalizada con la que se cruzan tickets y oferta. Sin detalle, la lista de nombres distintos de siempre.
    if ((string) param('detalle', '0') === '1' && $hasCol && $hasCol->num_rows > 0) {
      $res = $db->query("SELECT _ID, TRIM(barrio) AS barrio, TRIM(COALESCE(ciudad, '')) AS ciudad, TRIM(COALESCE(departamento, '')) AS departamento
        FROM {$table} WHERE barrio IS NOT NULL AND TRIM(barrio) != '' ORDER BY barrio ASC, _ID ASC");
      $claves = [];
      while ($res && ($r = $res->fetch_assoc())) {
        $clave = self::clave($r['barrio']);
        $claves[$clave] = ($claves[$clave] ?? 0) + 1;
        $rows[] = ['id' => (int) $r['_ID'], 'barrio' => $r['barrio'], 'clave' => $clave,
          'ciudad' => $r['ciudad'] !== '' ? $r['ciudad'] : null, 'departamento' => $r['departamento'] !== '' ? $r['departamento'] : null];
      }
      // Su ruta, su punto y su polígono, y las rutas aunque no tengan barrios (SKC 2.4.1).
      $dir = AvisosFachada::delDirectorio($db);
      foreach ($rows as &$r) $r = $r + ['repetido' => $claves[$r['clave']] > 1, 'sector' => null] + ($dir['barrios'][$r['id']] ?? []);
      unset($r);
      json([
        'success' => true,
        'items' => $rows,
        'total' => count($rows),
        'claves_distintas' => count($claves),
        'con_ruta' => count(array_filter($rows, fn($r) => ($r['ruta_maestra_id'] ?? null) !== null)),
        'rutas' => $dir['rutas'],
        'version_catalogo' => $dir['version'],
        'historial_de_rutas_desde' => $dir['historial_desde'],
        'pendiente' => [
          'tipo' => 'El catálogo no distingue barrio oficial, sector ni urbanización.',
          'poligono' => 'El polígono de cada barrio y su correspondencia están en barrios/poligonos (barrio_ids = el id de esta lista).',
        ],
        'nota' => 'clave: minúsculas, sin tildes ni espacios de más (castillo grande = castillogrande). Es la clave de por_barrio en reportes/oferta/cobertura. ruta_desde null: la ruta es de antes del historial y no se sabe desde cuándo.',
      ]);
    }
    if ($hasCol && $hasCol->num_rows > 0) {
      $sql = "SELECT DISTINCT TRIM(barrio) AS barrio
              FROM {$table}
              WHERE barrio IS NOT NULL AND TRIM(barrio) != ''
              ORDER BY barrio ASC";
      $res = $db->query($sql);
      if ($res) {
        while ($r = $res->fetch_assoc()) {
          $rows[] = ['barrio' => $r['barrio']];
        }
      }
    }

    json([
      "success" => true,
      "items"   => $rows,
      "total"   => count($rows),
    ]);
  }

  /** Clave normalizada de un barrio (OfertaCobertura::claveBarrio). */
  public static function clave(string $nombre): string
  {
    return OfertaCobertura::claveBarrio($nombre);
  }
}
