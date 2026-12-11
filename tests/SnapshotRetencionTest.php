<?php
require_once __DIR__ . '/../SnapshotRetencion.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$hoy = '2026-11-05';
check('el mes anterior queda completo', '2026-10-01', SnapshotRetencion::limite($hoy));

$fechas = ['2026-09-30', '2026-09-15', '2026-09-01', '2026-10-15', '2026-11-02'];
$plan = SnapshotRetencion::clasificar($fechas, $hoy);
check('no toca octubre ni noviembre', ['2026-09'], array_keys($plan));
check('conserva primero y ultimo', ['2026-09-01', '2026-09-30'], $plan['2026-09']['conservar']);
check('elimina lo intermedio', ['2026-09-15'], $plan['2026-09']['eliminar']);

// 31/05/2026 es domingo: debe conservar tambien el sabado 30.
$plan = SnapshotRetencion::clasificar(['2026-05-01', '2026-05-20', '2026-05-30', '2026-05-31'], $hoy);
check('conserva el ultimo dia habil', ['2026-05-01', '2026-05-30', '2026-05-31'], $plan['2026-05']['conservar']);
check('solo elimina el dia intermedio', ['2026-05-20'], $plan['2026-05']['eliminar']);

echo "OK\n";
