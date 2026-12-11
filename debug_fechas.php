<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

header('Content-Type: application/json; charset=utf-8');

try {
  $db = db();

  // Inmuebles Públicos sin fecha_publicacion
  $sql = "
    SELECT 
      codigo,
      _ID,
      funcionario,
      estado,
      tipo_inmueble,
      direccion,
      fecha_publicacion,
      fecha_captacion,
      fecha_actualizacion
    FROM " . DB_PREFIX . "jet_cct_inmuebles
    WHERE estado = 'Publico'
      AND fecha_publicacion IS NULL
    ORDER BY _ID ASC
  ";

  $result = $db->query($sql);

  if (!$result) {
    throw new Exception("Error: " . $db->error);
  }

  $registros = [];
  while ($row = $result->fetch_assoc()) {
    $registros[] = $row;
  }

  echo json_encode([
    "success" => true,
    "total_encontrados" => count($registros),
    "registros" => $registros
  ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
} catch (Exception $e) {
  http_response_code(500);
  echo json_encode([
    "success" => false,
    "error" => $e->getMessage()
  ], JSON_UNESCAPED_UNICODE);
}
