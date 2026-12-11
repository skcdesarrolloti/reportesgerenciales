<?php
require_once __DIR__ . '/../VinculoTareaInmueble.php';
require_once __DIR__ . '/../CaptacionesIndicadores.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

// Primera captación por tarea, venga de la fuente que venga.
$vinc = [
  ['ref' => '11656', 'fuente' => 'postmeta', 'inmueble_id' => '13126', 'fecha' => '2026-09-10'],
  ['ref' => '11656', 'fuente' => 'tarea', 'inmueble_id' => '13126', 'fecha' => '2026-09-10'],
  ['ref' => '11700', 'fuente' => 'historial', 'inmueble_id' => '13200', 'fecha' => '2026-11-03'],
  ['ref' => '11700', 'fuente' => 'cct', 'inmueble_id' => '13201', 'fecha' => '2026-11-20'],
  ['ref' => '0', 'fuente' => 'cct', 'inmueble_id' => '1', 'fecha' => '2026-01-01'],
];
$primera = VinculoTareaInmueble::primeraPorTarea($vinc);
check('primera por tarea', ['11656' => '2026-09-10', '11700' => '2026-11-03'], $primera);

// Resumen por fuente: un inmueble cuenta una vez por fuente y una vez en "alguna".
$res = VinculoTareaInmueble::resumenFuentes($vinc);
$por = [];
foreach ($res as $r) $por[$r['year'] . '-' . $r['month'] . ' ' . $r['fuente']] = $r['inmuebles'];
check('resumen septiembre', ['postmeta' => 1, 'tarea' => 1, 'alguna' => 1], ['postmeta' => $por['2026-9 postmeta'], 'tarea' => $por['2026-9 tarea'], 'alguna' => $por['2026-9 alguna']]);
check('resumen noviembre alguna', 2, $por['2026-11 alguna']);

// Tareas: por _ID o por el id_ticket viejo; días y plazo.
$t = CaptacionesIndicadores::agruparTareas([
  ['fecha' => '2026-09-01', 'funcionario_id' => '5', 'id' => '11656', 'id_ticket' => ''],
  ['fecha' => '2026-09-02', 'funcionario_id' => '5', 'id' => '999', 'id_ticket' => '11700'],
  ['fecha' => '2026-09-03', 'funcionario_id' => '5', 'id' => '998', 'id_ticket' => '0'],
  ['fecha' => '2026-10-01', 'funcionario_id' => '6', 'id' => '997', 'id_ticket' => ''],
], $primera);
check('tareas septiembre', ['year' => 2026, 'month' => 9, 'funcionario_id' => '5', 'tareas' => 3, 'con_inmueble' => 2, 'en_plazo' => 1, 'dias_sum' => 9 + 62, 'dias_n' => 2], $t[0]);
check('tarea sin inmueble', [1, 0], [$t[1]['tareas'], $t[1]['con_inmueble']]);

// Precaptación: con vínculos usa la tabla derivada; sin ellos, la columna del inmueble.
require_once __DIR__ . '/../PrecaptacionesConversion.php';
[$j1] = PrecaptacionesConversion::publicacion(['id_ticket_asignado'], false, '(SELECT 1 AS ref) ');
check('usa vinculos', true, strpos($j1, 'FROM (SELECT 1 AS ref)  v') !== false);
[$j2] = PrecaptacionesConversion::publicacion(['id_ticket_asignado'], false);
check('sin vinculos usa inmuebles', true, strpos($j2, 'wp_jet_cct_inmuebles') !== false);

echo "OK VinculoTareaInmuebleTest\n";
