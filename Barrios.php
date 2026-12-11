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

class Barrios
{
  public static function listar()
  {
    $db = db();
    $table = DB_PREFIX . 'jet_cct_barrios';

    $rows = [];
    $hasCol = $db->query("SHOW COLUMNS FROM {$table} LIKE 'barrio'");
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
}
