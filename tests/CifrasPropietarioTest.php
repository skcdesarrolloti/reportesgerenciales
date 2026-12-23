<?php
// php tests/CifrasPropietarioTest.php — las cifras del informe al propietario (sin base de datos).
// Los casos son los de «API de promoción para informes a propietarios», sección 6.
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../CifrasPropietario.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$C = 'CifrasPropietario';
$ts = fn($f) => strtotime($f);
$a = $ts('2026-09-24 00:00:00');
$b = $ts('2026-12-22 23:59:59');
$tarea = fn($id, $codigo, $f, $claves, $x = []) => $x + ['id' => $id, 'codigo' => $codigo, 'ts' => $ts($f), 'claves' => $claves, 'postergada' => false, 'interesado' => true];
$cot = fn($id, $f, $inmuebles, $envio = null) => ['id' => "cot:{$id}", 'tipo' => 'cotizacion_enviada', 'ts' => $ts($f), 'canal' => 'cotizacion', 'detalle' => ['inmuebles' => $inmuebles, 'envio_confirmado' => $envio]];
$cita = fn($id, $f, $tipo = 'visita_realizada', $inm = [], $fuente = null) => ['id' => "cal:{$id}:x", 'tipo' => $tipo, 'ts' => $ts($f), 'canal' => 'calendario', 'detalle' => ['cita' => $id, 'inmuebles' => $inm, 'inmuebles_fuente' => $fuente]];
$resp = fn($id, $f, $canal = 'llamada') => ['id' => $id, 'tipo' => 'respuesta_efectiva', 'ts' => $ts($f), 'canal' => $canal, 'detalle' => []];
$unir = function (array ...$partes) {
  $out = [];
  foreach ($partes as $p) foreach ($p as $c => $listas) foreach ($listas as $k => $f) $out[$c][$k] = array_merge($out[$c][$k] ?? [], $f);
  return $out;
};
$cifras = fn(array $h, $c = '900001', $fiable = []) => $C::cifras($h[$c] ?? [], $a, $b, $fiable);

// --- Interesados: personas, no registros
$cuatro = ['900001' => ['llamadas' => [
  ['ts' => $ts('2026-10-01 09:00'), 'claves' => ['tel:3001112233'], 'tarea' => null], ['ts' => $ts('2026-10-02 09:00'), 'claves' => ['tel:3001112233', 'cli:7'], 'tarea' => null],
  ['ts' => $ts('2026-10-05 09:00'), 'claves' => ['tel:3009998877', 'cli:7'], 'tarea' => null], ['ts' => $ts('2026-10-06 09:00'), 'claves' => ['tel:3104445566'], 'tarea' => null]]]];
$r = $cifras($cuatro);
ok($r['leads'] === 2 && $r['llamadas'] === 4, 'una persona por dos portales y WhatsApp y otra por teléfono: 2 interesados, 4 registros');
ok($r['toques'] === null && $r['calidad']['toques']['observadas'] === 0, 'cuatro registros no son cuatro toques, ni cero');
ok($C::claves('+57 300 111 2233', '3001112233', '7', 'x@y.co') === ['tel:3001112233', 'cli:7'] && $C::claves(null, '', '0', 'X@y.co') === ['mail:x@y.co'] && $C::claves('12', null, null, 'nada') === [], 'el correo solo identifica si no hay celular ni cliente');
$sin = $cifras(['900001' => ['llamadas' => [['ts' => $ts('2026-10-01'), 'claves' => [], 'tarea' => null], ['ts' => $ts('2026-10-01'), 'claves' => ['cli:1'], 'tarea' => null]]]]);
ok($sin['leads'] === null && $sin['calidad']['leads']['sin_identificar'] === 1 && $sin['calidad']['leads']['observadas'] === 1, 'un registro sin identidad: no se inventa una persona');

// --- Toques: conversaciones, no mensajes ni intentos
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$resp('n:1:efectiva', '2026-10-01 10:00'), $resp('n:2:efectiva', '2026-10-01 10:05'), $resp('h:3', '2026-10-01 11:00', 'enlace_publico'), $resp('n:4:efectiva', '2026-10-09 10:00'),
  ['id' => 'n:5', 'tipo' => 'llamada_saliente', 'ts' => $ts('2026-10-10 10:00'), 'canal' => 'llamada', 'detalle' => ['contestada' => false]]]);
$r = $cifras($h);
ok($r['toques'] === 3 && $r['leads'] === 1, 'tres conversaciones, un intento fallido y una copia: 3 toques');
ok($cifras($h, '900001', ['toques' => $ts('2026-12-21')])['toques'] === null, 'si el registro de contactos empezó después, no se asegura');
$dos = $unir($h, $C::deTarea($tarea(2, '900001', '2026-10-03 08:00', ['tel:2']), []));
ok($cifras($dos)['toques'] === null && $cifras($dos)['calidad']['toques']['observadas'] === 3 && $cifras($dos)['calidad']['toques']['interesados_sin_contacto'] === 1, 'otro interesado sin contacto registrado: null, con lo que sí se vio');
$varios = $C::deTarea($tarea(3, '900001', '2026-10-01 08:00', ['tel:1']), [$cot(10, '2026-10-01 09:00', ['900001', '900002'], true), $resp('n:9:efectiva', '2026-10-02 10:00')]);
ok($cifras($varios)['toques'] === null && $cifras($varios)['calidad']['toques']['sin_resolver'] === 1, 'un contacto de una tarea con dos inmuebles no se le asigna a ninguno');

// --- Cotizaciones: propuestas que salieron
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cot(10, '2026-10-01 09:00', ['900001'], true), $cot(11, '2026-10-04 09:00', ['900001'], true), $cot(12, '2026-10-05 09:00', ['900002'], false)]);
ok($cifras($h)['cotizaciones'] === 1 && $cifras($h, '900002')['cotizaciones'] === 0, 'reenviada o corregida cuenta una vez; la que no salió, ninguna');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cot(10, '2026-10-01 09:00', ['900001'])], [10 => true]);
ok($cifras($h)['cotizaciones'] === 1, 'publicada en la tarea del cliente: salió');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cot(10, '2026-10-01 09:00', ['900001'])]);
ok($cifras($h)['cotizaciones'] === null && $cifras($h)['calidad']['cotizaciones']['sin_resolver'] === 1, 'sin ninguna prueba de envío: null');
$h = $C::deTarea($tarea(1, '900001', '2026-08-01 08:00', ['tel:1']), [$cot(10, '2026-08-01 09:00', ['900001'], true), $cot(11, '2026-10-04 09:00', ['900001'], true)]);
ok($cifras($h)['cotizaciones'] === 0 && $cifras($h)['leads'] === 0, 'vale la fecha del primer envío; lo de antes del ciclo no entra');

// --- Visitas: las hechas
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cita(5, '2026-10-08 15:00'), ['id' => 'cal:6:cancelada', 'tipo' => 'cita_cancelada', 'ts' => null, 'canal' => 'calendario', 'detalle' => ['cita' => 6]], ['id' => 'cal:5:reprogramada', 'tipo' => 'cita_reprogramada', 'ts' => null, 'canal' => 'calendario', 'detalle' => ['cita' => 5]]]);
ok($cifras($h)['visitas'] === 1, 'una reprogramada y hecha y otra cancelada: 1 visita');
$lista = [$cot(10, '2026-10-01 09:00', ['900001', '900002'], true), $cita(5, '2026-10-08 15:00')];
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), $lista);
ok($cifras($h)['visitas'] === null && $cifras($h, '900002')['visitas'] === null, 'visita de una tarea con dos inmuebles y sin reporte: no se sabe cuál');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), $lista, [], [['ts' => $ts('2026-10-10 18:00'), 'codigo' => '900002']]);
ok($cifras($h)['visitas'] === 0 && $cifras($h, '900002')['visitas'] === 1, 'el reporte de dos días después dice cuál fue');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cita(5, '2026-10-08 08:30'), $cita(7, '2026-10-08 16:30')], [], [['ts' => $ts('2026-10-10 18:00'), 'codigo' => '900001'], ['ts' => $ts('2026-10-10 18:05'), 'codigo' => '900001']]);
ok($cifras($h)['visitas'] === 2, 'dos citas el mismo día con su reporte cada una son dos visitas');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cita(5, '2026-10-08 15:00', 'visita_realizada', ['900001', '900002'], 'reporte_de_la_visita')]);
ok($cifras($h)['visitas'] === 1 && $cifras($h, '900002')['visitas'] === 1, 'una visita que mostró dos inmuebles cuenta una vez en cada uno');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cita(5, '2026-10-08 15:00', 'cita_incumplida')]);
ok($cifras($h)['visitas'] === null && strpos($cifras($h)['calidad']['visitas']['motivo'], 'sin marcar') !== false, 'una cita que pasó sin marcar: falta confirmar la asistencia');
$h = $C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), [$cita(5, '2026-10-08 15:00'), $cot(10, '2026-10-20 09:00', ['900002'], true)]);
ok($cifras($h)['visitas'] === 1, 'lo que se cotizó después de la visita no la vuelve dudosa');

// --- Cero comprobado, sin datos y mixtos
$r = $cifras([]);
ok([$r['leads'], $r['toques'], $r['cotizaciones'], $r['visitas'], $r['llamadas'], $r['casos']] === [0, 0, 0, 0, 0, 0] && $r['calidad']['visitas']['estado'] === 'completo', 'sin nada registrado: cero en todo');
$h = $C::deTarea($tarea(1, '900005', '2026-10-01 08:00', ['tel:1']), [$cot(10, '2026-10-01 09:00', ['900001'], true)]);
ok($cifras($h)['leads'] === 0 && $cifras($h)['cotizaciones'] === 1 && $cifras($h)['toques'] === null, 'se cotizó sin que preguntaran por él: el cero de toques no se puede asegurar');
$h = $unir($C::deTarea($tarea(1, '900001', '2026-10-01 08:00', ['tel:1']), []), $C::deTarea($tarea(2, '900001', '2026-10-02 08:00', ['tel:1'], ['postergada' => true]), []));
ok($cifras($h)['leads'] === 1 && $cifras($h)['casos'] === 2 && $cifras($h)['postergados'] === 1, 'lo pide en venta y en arriendo: 1 interesado, 2 casos');
$h = $C::deTarea($tarea(1, '108352', '2026-11-01 08:00', ['tel:1'], ['postergada' => true]), []);
$r = $C::cifras(['llamadas' => [['ts' => $ts('2024-04-10'), 'claves' => ['tel:9'], 'tarea' => null]]] + $h['108352'], $ts('2026-08-13'), $b);
ok($r['llamadas'] === 0 && $r['visitas'] === 0 && $r['toques'] === null && $r['postergados'] === 1, '108352: la llamada de 2024 no entra y un caso postergado no prueba una visita ni un toque');
ok($C::deTarea($tarea(1, '900001', '2026-10-01', ['tel:1'], ['interesado' => false]), []) === [], 'una consulta del equipo no es un interesado');

// --- El mismo corte, el mismo id
ok($C::idCorte('2026-12-22T10:00:00-05:00', [['a' => 1]]) === $C::idCorte('2026-12-22T18:00:00-05:00', [['a' => 1]]) && $C::idCorte('2026-12-22', [['a' => 1]]) !== $C::idCorte('2026-12-22', [['a' => 2]]), 'dos actualizaciones sin cambios dan el mismo corte');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
