<?php
// php tests/ReporteCitasTest.php — reglas de las citas con cliente y de caso (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ReporteCitas.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}
$ts = fn ($f) => SkcColombiaBusinessCalendar::timestamp($f);
$ahora = $ts('2026-12-19 10:00:00');

check('estado Si = realizada', 'realizada', ReporteCitas::estado('Si'));
check('estado Sí = realizada', 'realizada', ReporteCitas::estado('Sí'));
check('estado Cancelado', 'cancelada', ReporteCitas::estado('Cancelado'));
check('estado No = pendiente', 'pendiente', ReporteCitas::estado('No'));
check('meta tipo cita', true, ReporteCitas::metaEsCita('{"origen":"comercial","modulo":"tarea","tipo":"cita"}'));
check('meta tipo evento', false, ReporteCitas::metaEsCita('{"origen":"comercial","modulo":"tarea","tipo":"evento"}'));
check('meta vacía', false, ReporteCitas::metaEsCita(null));
check('tarea comercial', true, ReporteCitas::esTareaComercial(['estado_comercial' => 'En proceso', 'estado_administrativo' => '']));
check('caso', false, ReporteCitas::esTareaComercial(['estado_comercial' => '', 'estado_administrativo' => 'Nuevo']));

$ev = ['fecha_inicio' => '2026-12-10 09:00:00', 'fecha_fin' => '2026-12-10 10:00:00', 'creado_en' => '2026-12-07 15:00:00', 'estado' => 'No',
  'fue_trasladado' => 'Si', 'id_empleado' => '2871', 'creado_por' => '10', 'id_categoria' => '8', 'origen_app' => 'control-servicios-inmobiliarios'];
$caso = ['tema_ayuda' => 'Reparaciones necesarias', 'estado_comercial' => '', 'estado_administrativo' => 'En proceso', 'creado' => $ts('2026-12-01 08:00:00')];
$c = ReporteCitas::cita($ev, $caso, 2026, $ahora);
check('cita de caso', 'caso', $c['tipo']);
check('grupo del caso', 'mantenimiento', $c['grupo']);
check('mes', 12, $c['m']);
check('pendiente hace 9 días = atrasada', true, $c['atr']);
check('trasladada', true, $c['tras']);
check('días de agendar a la cita', 3, $c['ant']);
check('días del caso a la cita', 9, $c['dc']);
check('minutos', 60, $c['min']);
check('otro año = null', null, ReporteCitas::cita($ev, $caso, 2025, $ahora));

$tarea = ['tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Visita', 'estado_administrativo' => '', 'creado' => null];
$c = ReporteCitas::cita(['estado' => 'Si', 'fecha_fin' => '2026-12-18 12:00:00'] + $ev, $tarea, 2026, $ahora);
check('cita con cliente', 'cliente', $c['tipo']);
check('tema de la tarea', 'arriendo', $c['grupo']);
check('realizada no se atrasa', false, $c['atr']);
check('sin fecha del caso', null, $c['dc']);
$c = ReporteCitas::cita(['fecha_fin' => '2026-12-18 12:00:00'] + $ev, $caso, 2026, $ahora);
check('pendiente de hace 1 día aún no se atrasa', false, $c['atr']);
$c = ReporteCitas::cita(['origen_app' => 'control-servicios-comerciales'] + $ev, null, 2026, $ahora);
check('sin tarea: por el panel que la creó', 'cliente', $c['tipo']);

echo "ReporteCitasTest: todo bien\n";
