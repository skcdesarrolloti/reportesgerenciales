<?php
require_once __DIR__ . '/../ReporteMantenimiento.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$resumen = ReporteMantenimiento::resumirAdministracion([
  ['estado' => 'Aprobada', 'total_admon' => '100000'],
  ['estado' => 'Finalizada', 'total_admon' => '50000,50'],
  ['estado' => 'Desaprobada', 'total_admon' => '900000'],
  ['estado' => 'Esperando respuesta', 'total_admon' => '700000'],
  ['estado' => '', 'total_admon' => '100'],
]);
check('solo suma aprobadas y finalizadas', 150000.5, $resumen['total_administracion']);
check('cuenta solo las aceptadas', 2, $resumen['cotizaciones']);

echo "OK\n";
