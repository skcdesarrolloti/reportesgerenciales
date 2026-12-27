<?php
// php tests/HistoriaVentasTest.php — qué se hizo con un inmueble de venta antes del retiro (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../HistoriaVentas.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$H = 'HistoriaVentas';
$ts = fn($f) => strtotime($f . ' 12:00:00');

// --- Grupos y calidad
ok($H::grupo(['visitas' => null, 'cotizaciones' => 3, 'leads' => 0, 'calidad' => ['visitas' => ['observadas' => 2]]]) === 'con_visita', 'lo observado cuenta como mínimo');
ok($H::grupo(['visitas' => 0, 'cotizaciones' => 0, 'leads' => 2]) === 'solo_interes' && $H::grupo(['visitas' => 0, 'cotizaciones' => 0, 'leads' => 0]) === 'sin_actividad', 'cada ficha en un solo grupo');
$fi = ['leads' => $ts('2022-06-24'), 'cotizaciones' => $ts('2024-01-02'), 'visitas' => $ts('2022-08-02'), 'toques' => null];
$m = $H::metricas(['leads' => 0, 'cotizaciones' => 0, 'visitas' => null, 'calidad' => ['visitas' => ['motivo' => 'Hay citas sin marcar', 'observadas' => 1]]], $fi, $ts('2023-05-01'), $ts('2025-01-01'));
ok($m['leads']['estado'] === 'completo' && $m['leads']['valor'] === 0, 'un cero con registro desde antes es cero');
ok($m['cotizaciones']['estado'] === 'parcial' && $m['cotizaciones']['valor'] === null && $m['cotizaciones']['observado'] === 0, 'si el registro empezó después, un cero no se asegura');
ok($m['visitas']['estado'] === 'parcial' && $m['visitas']['observado'] === 1 && $m['toques']['estado'] === 'sin_registro' && $m['toques']['valor'] === null, 'parcial con lo observado; sin registro no es cero');

// --- Responsables
$vig = ['5' => true, '4' => false];
$r = $H::responsables(['traslados' => [], 'retiro' => ['id_empleado' => '2854']], $ts('2024-05-14'), $ts('2025-10-29'), $vig);
ok(count($r) === 1 && $r[0]['id_empleado'] === '2854' && $r[0]['desde'] === null && $r[0]['vigente_hoy'] === null, 'el identificador que ya no existe se conserva y no se dice desde cuándo');
$r = $H::responsables(['traslados' => [['ts' => $ts('2024-09-01'), 'id_empleado' => '4'], ['ts' => $ts('2025-03-01'), 'id_empleado' => '5'], ['ts' => $ts('2026-01-01'), 'id_empleado' => '4']], 'retiro' => ['id_empleado' => '5']], $ts('2024-05-14'), $ts('2025-10-29'), $vig);
ok(array_column($r, 'id_empleado') === [null, '4', '5'] && $r[0]['origen'] === 'sin_registro' && $r[1]['vigente_hoy'] === false && $r[2]['hasta'] === DemandaArriendo::iso($ts('2025-10-29')), 'por tramos: antes del primer traslado no se sabe y lo de después del retiro no entra');
$r = $H::responsables(['traslados' => [['ts' => $ts('2024-09-01'), 'id_empleado' => '4']], 'retiro' => ['id_empleado' => '5']], $ts('2024-05-14'), $ts('2025-10-29'), $vig);
ok(count($r) === 3 && $r[2]['id_empleado'] === '5' && strpos($r[2]['nota'], 'no hay un traslado') !== false, 'si no cuadra con el retiro queda dicho, sin corregir');

// --- Portales
ok($H::diasVisibles([['desde' => $ts('2027-01-01'), 'hasta' => $ts('2027-01-10')], ['desde' => $ts('2027-01-05'), 'hasta' => null]], $ts('2026-12-20'), $ts('2027-01-12')) === 12, 'dos portales el mismo día son un día');

// --- De la cotización a la visita
$ev = fn($tipo, $id, $tarea, $inm, $pedido, $x = []) => $H::evento(['id' => $id, 'tipo' => $tipo, 'ts' => $ts('2025-01-10'), 'actor' => ['tipo' => 'funcionario', 'id_empleado' => '5'], 'canal' => 'x', 'detalle' => $x + ['inmuebles' => $inm]], $tarea, $x['b'] ?? $tarea, '22620', $pedido);
$l = [$ev('tarea_creada', 't1', 1, [], '22620'), $ev('cotizacion_enviada', 'c1', 1, ['22620', '500'], '22620'), $ev('cotizacion_enviada', 'c2', 2, ['22620', '600'], '600'), $ev('cotizacion_enviada', 'c3', 2, ['22620'], '600'), $ev('cotizacion_enviada', 'c4', 3, ['22620'], '', ['envio_confirmado' => false]),
  $ev('visita_realizada', 'v1', 2, ['600'], '600', ['cita' => 9]), $ev('cita_incumplida', 'v2', 1, ['22620'], '22620', ['cita' => 7])];
$x = $H::embudo($l);
ok($x['envios'] === 3 && $x['busquedas_cotizadas'] === 2 && $x['cotizadas_que_lo_pidieron'] === 1 && $x['cotizadas_como_alternativa'] === 1, 'varios envíos a una persona son una búsqueda, y la alternativa se distingue de quien lo pidió');
ok($x['visitas'] === 0 && $x['visitas_a_otro_inmueble'] === 1 && $x['citas_sin_marcar'] === 1, 'una visita a otro inmueble no es de este');
$v = $H::conVisitas($l, [['id' => 'cal:7', 'ts' => $ts('2025-01-10'), 'hecha' => true, 'seguro' => true, 'tarea' => 1], ['id' => 'his:2|2025-01-11', 'ts' => $ts('2025-01-11'), 'hecha' => true, 'seguro' => true, 'tarea' => 2], ['id' => 'his:3|2026-01-11', 'ts' => $ts('2026-01-11'), 'hecha' => true, 'seguro' => true, 'tarea' => 3]], $ts('2025-01-01'), $ts('2025-06-01'), '22620');
$y = $H::embudo($v);
ok($y['visitas'] === 2 && $y['citas_sin_marcar'] === 0 && count(array_unique(array_column($v, 'id_evento'))) === count($v), 'el reporte de la visita reemplaza a la cita sin marcar y no se repite; lo de después del retiro no entra');
ok(strpos(json_encode($l), '22620') === false && strpos(json_encode($l), '"600"') === false, 'los inmuebles van como ref, sin su código');

// --- Pérdida
ok($H::causa(['vendedor' => 'propietario', 'clase' => 'externa'], null) === ['como_termino' => 'venta_directa', 'segun' => 'motivo_del_retiro', 'fecha' => null, 'causa' => null, 'causa_estado' => 'sin_determinar'], 'saber quién vendió no dice por qué se perdió');
ok($H::resumen([])['casos'] === 0, 'sin casos');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
