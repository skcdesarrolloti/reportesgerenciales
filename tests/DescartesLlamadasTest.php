<?php
// php tests/DescartesLlamadasTest.php — control de descartes de llamadas y visitas por canal (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DescartesLlamadas.php';
require_once __DIR__ . '/../ReportePortales.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$D = 'DescartesLlamadas';
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$panel = __DIR__ . '/../../../dashboard-comercial/resources/llamadas/descartes.json';
if (is_file($panel)) ok(json_decode(file_get_contents($panel), true) === $D::catalogo(), 'los motivos son los mismos del panel');

$corte = $ts('2027-01-20 18:00:00');
$l = fn(int $id, array $x = []) => $x + ['id' => $id, 'fecha' => $ts('2027-01-12 10:00:00'), 'medio' => 'Finca Raíz', 'tema' => 'Arriendo', 'id_empleado' => '7', 'merece' => 'No', 'id_ticket' => '', 'tarea' => null, 'tarea_fecha' => null, 'tarea_llamada' => null, 'tarea_tema' => null, 'tarea_medio' => null];
$f = fn(int $id, string $estado, string $f, array $x = []) => $x + ['id' => $id, 'version' => '1', 'estado' => $estado, 'espera' => '', 'causa' => 'C04', 'secundarias' => '', 'visita' => 'No', 'origen' => '', 'origen_confirmado' => '', 'area' => 'Mercadeo', 'vence' => 0, 'resuelta' => 0, 'decide' => '7', 'aprueba' => '', 'fecha' => $ts($f)];
$t = ['tarea' => 90, 'id_ticket' => '90', 'tarea_fecha' => $ts('2027-01-12 11:00:00'), 'tarea_tema' => 'Arriendo', 'tarea_medio' => 'Finca Raíz'];
$c = fn(array $l, array $filas = [], ?int $al = null) => $D::clasificar($l, $filas, $al ?? $corte);

ok($c($l(1))['estado'] === 'historico' && $c($l(1))['causa'] === null, 'un No de antes es histórico y no tiene causa');
ok($c($l(1, ['merece' => '']))['estado'] === 'historico', 'sin respuesta tampoco se le pone causa');
ok($c($l(1, ['merece' => 'Si']))['espera'] === 'tarea', 'merece tarea y no la tiene: pendiente');
ok($c($l(1, $t + ['tarea_llamada' => 1]))['vinculo'] === 'creada' && $c($l(2, $t + ['tarea_llamada' => 1]))['vinculo'] === 'vinculada', 'tarea creada o vinculada');
ok($c($l(1), [$f(1, 'validado', '2027-01-13 09:00:00')])['estado'] === 'validado', 'descarte validado');
ok($c($l(1, $t), [$f(1, 'validado', '2027-01-13 09:00:00')])['estado'] === 'con_tarea', 'si tiene tarea, manda la tarea');
$dos = [$f(1, 'pendiente', '2027-01-13 09:00:00', ['espera' => 'aprobacion', 'causa' => 'C07']), $f(2, 'validado', '2027-01-15 09:00:00', ['causa' => 'C07', 'aprueba' => '9'])];
ok($c($l(1), $dos)['estado'] === 'validado' && $c($l(1), $dos, $ts('2027-01-14 12:00:00'))['espera'] === 'aprobacion', 'el corte lee la fila de ese día');
ok($c($l(1, $t), [], $ts('2027-01-12 10:30:00'))['tarea'] === null, 'una tarea posterior al corte no cuenta');
ok($c($l(1), [$f(1, 'validado', '2027-01-13 09:00:00'), $f(2, 'reabierto', '2027-01-14 09:00:00')])['estado'] === 'pendiente', 'reabierta: vuelve a pendiente');

$casos = [
  $c($l(1)), $c($l(2, ['merece' => 'Si'] + $t + ['tarea_llamada' => 2])), $c($l(3), [$f(1, 'validado', '2027-01-13 09:00:00', ['vence' => $ts('2027-01-15 18:00:00'), 'resuelta' => $ts('2027-01-14 18:00:00')])]),
  $c($l(4, ['id_empleado' => '0', 'medio' => '']), [$f(2, 'pendiente', '2027-01-13 09:00:00', ['espera' => 'datos', 'causa' => '', 'visita' => 'Si'])]),
  $c($l(5), [$f(3, 'pendiente', '2027-01-13 09:00:00', ['espera' => 'gestion', 'causa' => 'A01', 'vence' => $ts('2027-01-15 18:00:00')])]),
  $c($l(6, ['fecha' => $corte - 3600]), [$f(4, 'pendiente', '2027-01-20 17:30:00', ['espera' => 'gestion', 'causa' => 'A02', 'visita' => 'Si', 'vence' => $ts('2027-01-25 18:00:00')])]),
];
$r = $D::resumen($casos, $corte, ['7' => 'Consultora Uno']);
$n = $r['total'];
ok($n['recibidas'] === 6 && $n['con_tarea'] + $n['pendientes'] + $n['descartes_validados'] + $n['historicos_sin_causa'] === 6, 'los cuatro estados suman las recibidas');
ok($n['descartes_nuevos'] === 2 && $n['descartes_sin_soporte'] === 1 && $n['tasas']['causa_documentada'] === 50.0, 'un obstáculo no cuenta como descarte nuevo');
ok($n['visitas_solicitadas'] === 2 && $n['visitas_sin_gestion'] === 1, 'la visita de hoy todavía está a tiempo');
ok($n['pendientes_sin_responsable'] === 1 && $n['correcciones_exigibles'] === 2 && $n['correcciones_a_tiempo'] === 1 && $n['correcciones_vencidas'] === 1, 'responsables y correcciones con plazo vencido');
ok($n['tasas']['descarte_bruto'] === 16.67 && $n['tasas']['descarte_historico_observado'] === 33.33 && $n['tasas']['base'] === 'pequena', 'las dos tasas de descarte van aparte');
ok($r['por_funcionario'][1]['nombre'] === 'Sin asignar' && in_array('Sin medio', array_column($r['por_medio'], 'medio'), true), 'sin asignar y sin medio se ven');
ok(array_column($r['por_causa'], 'causa') === ['A01', 'A02', 'C04'] && $r['por_causa'][0]['cierra'] === false, 'por causa');
$vacio = $D::resumen([], $corte)['total'];
ok($vacio['recibidas'] === 0 && $vacio['tasas']['descarte_bruto'] === null && $vacio['tasas']['base'] === 'sin_base', 'sin llamadas la tasa es null, no cero');
ok(count($D::filtrar($casos, ['estado' => 'pendiente', 'causa' => 'A01', 'version' => '1'])) === 1, 'filtra por estado, causa y versión');
$dif = $D::diferencias([$c($l(1), $dos, $ts('2027-01-14 12:00:00')), $c($l(2))], [$c($l(1), $dos), $c($l(2, $t)), $c($l(3))]);
ok($dif['por_motivo'] === ['descarte_validado_despues' => 1, 'registrada_despues' => 1, 'tarea_creada_despues' => 1], 'dice por qué dos cortes no dan igual');
$disc = $D::discrepancias([$l(1, $t), $l(2, $t + ['merece' => 'Si']), $l(3, ['merece' => 'Si']), $l(4, ['merece' => 'Si', 'id_ticket' => '55'])]);
ok($disc['tarea_sin_merecer'] === [1] && $disc['misma_tarea'] === [2] && $disc['merece_sin_tarea'] === [3] && $disc['tarea_eliminada'] === [4], 'explica por ID las tareas que superan a las merecedoras');
ok(date('Y-m-d', $D::finDelDia($ts('2027-01-10 10:00:00'))) === '2027-01-12', 'domingo y lunes festivo: el martes');
$todo = json_encode([$r, $D::salida($casos[2])]);
ok(strpos($todo, '"soporte"') === false && strpos($todo, 'celular') === false, 'sin datos personales ni el texto del soporte');

// --- Visitas por canal
$tarea = fn(int $id, string $g, string $f = '2026-03-05 10:00:00') => ['_ID' => $id, 'grupo' => $g, 'medio' => 'Fincaraiz', 'fecha' => $ts($f), 'cct_created' => null];
$cita = fn(string $e, string $f = '2026-03-10 10:00:00') => ['estado' => $e, 'fecha_inicio' => $f, 'fecha_fin' => $f];
$ahora = $ts('2026-12-30 10:00:00');
$filas = [$tarea(1, 'en_gestion'), $tarea(2, 'entregada'), $tarea(3, 'perdida'), $tarea(4, 'entregada')];
$v = ReportePortales::resumenVisitas($filas, [2 => ['origen' => 1]], [3 => ['ticket_channel' => 'Fincaraiz', 'first_channel' => 'Ciencuadras', 'status' => 'confirmed']],
  [1 => [$cita('Cancelado')], 2 => [$cita('Si'), $cita('Si')], 3 => [$cita('No'), $cita('No', '2027-01-05 10:00:00')]], $ahora, '2026-01');
ok($v['total']['busquedas'] === 3 && $v['total']['realizadas'] === 2 && $v['total']['canceladas'] === 1 && $v['total']['sin_cerrar'] === 1 && $v['total']['programadas'] === 1, 'cada estado de la cita va aparte y un traslado es una búsqueda');
ok($v['total']['busquedas_con_realizada'] === 1 && $v['total']['cerraron'] === 1 && $v['total']['cerraron_sin_visita_registrada'] === 1 && $v['total']['ausencias'] === null, 'búsquedas con visita y cuántas cerraron');
ok(array_sum(array_column($v['canales'], 'busquedas')) === 3 && in_array('ciencuadras', array_column($v['canales'], 'portal'), true), 'va al canal del primer contacto y los canales suman el total');
$v = ReportePortales::resumenVisitas([$tarea(1, 'perdida', '2020-03-05 10:00:00')], [], [], [], $ahora, '2026-01');
ok($v['total']['realizadas'] === null && $v['total']['cobertura'] === 'sin_informacion', 'antes del calendario no hay cero: no se sabe');
$v = ReportePortales::resumenVisitas([$tarea(1, 'perdida')], [], [], [], $ahora, '2026-01');
ok($v['total']['realizadas'] === 0 && $v['total']['cobertura'] === 'completa', 'con calendario y sin citas es cero');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
