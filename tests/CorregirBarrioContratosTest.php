<?php
require_once __DIR__ . '/../CorregirBarrioContratos.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', real ' . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
  }
}

$casos = [
  // barrio del contrato, del inmueble por id_inmueble_data, por codigo => tipo, propuesta
  ['Manga', 'Bocagrande', 'Bocagrande', 'con barrio', ''],
  ['', 'Villa Estrella', 'Villa Estrella', 'desde inmueble', 'Villa Estrella'],
  [null, null, 'El  Socorro ', 'desde inmueble', 'El Socorro'],
  ['Sin dato', '', 'Crespo', 'desde inmueble', 'Crespo'],
  ['', 'NULL', '', 'manual', ''],
  [null, null, null, 'manual', ''],
];
foreach ($casos as [$c, $d, $cod, $tipo, $prop]) {
  check("clasificar " . json_encode([$c, $d, $cod]), ['tipo' => $tipo, 'propuesta' => $prop], CorregirBarrioContratos::clasificar($c, $d, $cod));
}

echo "CorregirBarrioContratos: OK\n";
