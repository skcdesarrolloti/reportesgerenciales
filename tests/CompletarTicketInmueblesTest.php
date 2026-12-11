<?php
require_once __DIR__ . '/../CompletarTicketInmuebles.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$inmuebles = [
  ['_ID' => '13126', 'codigo' => '153039', 'id_propietario' => '50', 'fecha' => '2026-09-10'], // la tarea apunta por código
  ['_ID' => '13130', 'codigo' => '153050', 'id_propietario' => '51', 'fecha' => '2026-09-12'], // historial de la tarea
  ['_ID' => '13140', 'codigo' => '153060', 'id_propietario' => '52', 'fecha' => '2026-10-01'], // única tarea del propietario
  ['_ID' => '13150', 'codigo' => '153070', 'id_propietario' => '53', 'fecha' => '2026-10-05'], // dos tareas del propietario
  ['_ID' => '13160', 'codigo' => '153080', 'id_propietario' => '54', 'fecha' => '2026-10-07'], // tarea vieja: fuera de plazo
  ['_ID' => '13170', 'codigo' => '153090', 'id_propietario' => '0', 'fecha' => '2026-10-09'],  // sin pista
];
$tareas = [
  ['_ID' => '11656', 'fecha' => '2026-09-01', 'id_propietario' => '50', 'id_inmueble' => '153039', 'id_inmueble_data' => '', 'captacion' => 1],
  ['_ID' => '11700', 'fecha' => '2026-09-02', 'id_propietario' => '51', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 1],
  ['_ID' => '11800', 'fecha' => '2026-09-20', 'id_propietario' => '52', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 1],
  ['_ID' => '11801', 'fecha' => '2026-09-21', 'id_propietario' => '52', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 0], // no es de captación
  ['_ID' => '11900', 'fecha' => '2026-09-25', 'id_propietario' => '53', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 1],
  ['_ID' => '11901', 'fecha' => '2026-09-28', 'id_propietario' => '53', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 1],
  ['_ID' => '10000', 'fecha' => '2026-01-01', 'id_propietario' => '54', 'id_inmueble' => '', 'id_inmueble_data' => '', 'captacion' => 1],
];
$historial = [['id_ticket' => '11700', 'id_inmueble' => '153050']];

$p = CompletarTicketInmuebles::proponer($inmuebles, $tareas, $historial, 120);
$res = array_map(fn($x) => [$x['codigo'], $x['tarea'], $x['pista'], $x['confianza']], $p);
check('propuestas', [
  ['153039', '11656', 'tarea', 'alta'],
  ['153050', '11700', 'hist', 'alta'],
  ['153060', '11800', 'prop', 'media'],
  ['153070', '', 'prop', 'ambiguo'],
  ['153080', '', '', 'sin pista'],
  ['153090', '', '', 'sin pista'],
], $res);
check('ambiguo lista candidatas', '11900 11901', $p[3]['candidatas']);
check('alta se aplica', true, CompletarTicketInmuebles::seAplica($p[0], false));
check('media no se aplica sin opcion', false, CompletarTicketInmuebles::seAplica($p[2], false));
check('media con opcion', true, CompletarTicketInmuebles::seAplica($p[2], true));
check('ambiguo nunca', false, CompletarTicketInmuebles::seAplica($p[3], true));
echo "OK CompletarTicketInmueblesTest\n";
