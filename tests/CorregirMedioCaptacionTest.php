<?php
require_once __DIR__ . '/../CorregirMedioCaptacion.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$casos = [
  // procedencia, medio de la tarea, tipo, propuesta
  ['Referido', 'Referido', 'igual', ''],
  ['Sitio web', 'Sitio Web', 'igual', ''],
  ['Whatsapp', 'Estado whatsapp', 'igual', ''],
  ['Whatsapp', 'Chat', 'igual', ''],
  ['Finca Raiz', 'Finca Raíz', 'igual', ''],
  ['Por ruta', 'Ruta', 'igual', ''],
  ['Referido propietario', 'Referido', 'compatible', ''],
  ['Inmobiliaria', 'Chat', 'compatible', ''],
  ['Captadores', 'Referido', 'compatible', ''],
  ['Club PPH', 'Referido', 'compatible', ''],
  ['Referido', 'Por actualización', 'sin equivalente', ''],
  ['Referido', 'Propietario', 'sin equivalente', ''],
  ['Por ruta', 'Referido', 'distinto', 'Referido'],
  ['Presencial', 'Referido', 'distinto', 'Referido'],
  ['Referido', 'Sitio Web', 'distinto', 'Sitio web'],
  ['060-239984', 'Referido', 'distinto', 'Referido'],
  ['', 'Ruta', 'distinto', 'Por ruta'],
];
foreach ($casos as [$p, $m, $tipo, $prop]) {
  $c = CorregirMedioCaptacion::clasificar($p, $m);
  check("{$p} / {$m}", [$tipo, $prop], [$c['tipo'], $c['propuesta']]);
}
echo "CorregirMedioCaptacion: OK\n";
