<?php
// php tests/PromocionInmuebleTest.php — ciclo de promoción, renovaciones y avisos a propietarios (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../PromocionInmueble.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => strtotime($f);
$P = 'PromocionInmueble';
$desde = $ts('2026-10-01 00:00:00');
$corte = $ts('2026-12-22 23:59:59');
$inter = fn($ini, $fin, $vigente = false, $motivo = null) => ['inicio' => $ini ? $ts($ini) : null, 'fin' => $fin ? $ts($fin) : null, 'motivo_fin' => $motivo, 'vigente' => $vigente, 'fin_desconocido' => false];
$base = ['modalidad' => 'arriendo', 'publico_hoy' => true, 'situacion' => 'disponible', 'contratos' => [], 'intervalos' => [$inter('2026-11-10 15:00:00', null, true)]];

// --- Ventana: el mayor entre el inicio del ciclo y el de la ventana
$dias = fn($v) => [date('Y-m-d', $v[0]), date('Y-m-d', $v[1])];
ok($dias($P::ventana($base, $desde, $corte)) === ['2026-11-10', '2026-12-22'], 'publicado dentro de la ventana: desde que se publicó');
ok($dias($P::ventana(['intervalos' => [$inter('2025-01-01', null, true)]] + $base, $desde, $corte)) === ['2026-10-01', '2026-12-22'], 'publicado antes: desde el inicio de la ventana');
ok($dias($P::ventana(['intervalos' => [$inter(null, null, true)]] + $base, $desde, $corte)) === ['2026-10-01', '2026-12-22'], 'sin fecha de publicación: la ventana completa');
$arrendado = ['publico_hoy' => false, 'situacion' => 'no', 'intervalos' => [$inter('2026-10-20 08:00:00', '2026-11-05 10:00:00', false, 'Arrendado')]] + $base;
ok($dias($P::ventana($arrendado, $desde, $corte)) === ['2026-10-20', '2026-11-05'], 'ya arrendado: hasta que salió');

// --- Qué pasó en el ciclo
$e = [
  'cifras' => ['interesados' => [['ts' => $ts('2026-11-12 09:00'), 'claves' => ['tel:1'], 'tarea' => 1], ['ts' => $ts('2026-11-15 09:00'), 'claves' => ['tel:1'], 'tarea' => 2], ['ts' => $ts('2026-10-05 09:00'), 'claves' => ['tel:9'], 'tarea' => 4]],
    'cotizaciones' => [['ts' => $ts('2026-11-12 10:00'), 'tarea' => 1, 'salio' => true], ['ts' => $ts('2026-11-20 10:00'), 'tarea' => 2, 'salio' => true]]],
  'estudios' => [['ts' => $ts('2026-12-01 10:00'), 'id' => 7]], 'retoques' => [['ts' => $ts('2026-12-02 10:00')]],
];
$r = $P::resumenCiclo($base, $e, $desde, $corte);
ok($r['leads'] === 1, 'un contacto con dos tareas es un interesado; lo de antes del ciclo no cuenta');
ok($r['cotizaciones'] === 2 && $r['visitas'] === 0 && $r['retoques'] === 1, 'cotizaciones, visitas y retoques');
ok($r['inicio_ciclo'] === '2026-11-10' && $r['ciclo_id'] === null && $r['contratos'] === 0 && $P::resumenCiclo(['ciclo_id' => 'i_x-2', 'destacados' => 1] + $base, [], $desde, $corte)['ciclo_id'] === 'i_x-2', 'el ciclo, los contratos y los destacados de hoy');
ok($r['estudios'] === 1 && $r['estudios_fechas'] === ['2026-12-01'], 'estudios con su fecha');
ok($r['ofertas'] === null && $r['ofertas_fechas'] === [] && $r['portales'] === null && $r['toques'] === null, 'lo que no se puede comprobar es null');
$vacio = $P::resumenCiclo($base, [], $desde, $corte);
ok($vacio['leads'] === 0 && $vacio['visitas'] === 0 && $vacio['toques'] === 0 && $vacio['cotizaciones'] === 0 && $vacio['estudios'] === 0 && $vacio['cierres_venta'] === 0, 'cero solo donde el registro está completo');
ok($P::resumenCiclo($base, ['estudios_sin_inmueble' => [['ts' => $ts('2026-12-01 10:00')]]], $desde, $corte)['estudios'] === null, 'un estudio sin inmueble de una tarea que lo cotizó: no se asigna ni se niega');
$con = $P::resumenCiclo(['contratos' => [['fecha' => $ts('2026-11-04'), 'entrega' => null, 'estado' => 'Activo'], ['fecha' => $ts('2026-11-01'), 'entrega' => null, 'estado' => 'Desistido']]] + $arrendado, [], $desde, $corte);
ok($con['cierres_arriendo'] === 1 && $con['cierres_venta'] === null, 'contrato del ciclo; los desistidos no cuentan');

// --- Vencimientos
$ahora = $ts('2026-12-22 12:00:00');
$v = $P::vencimientos([$ts('2026-01-01 10:00')], [], 90, $ahora);
ok($v === ['2026-04' => ['resultado' => 'sin_renovar', 'fin' => null, 'motivo' => null, 'vence' => $ts('2026-04-01 10:00')]], 'sin nada después: sin renovar');
$v = $P::vencimientos([$ts('2026-01-01 10:00'), $ts('2026-03-20 10:00'), $ts('2026-07-15 10:00'), $ts('2026-12-01 10:00')], [['ts' => $ts('2026-08-02 10:00'), 'motivo' => 'Arrendado']], 90, $ahora);
ok($v['2026-04']['resultado'] === 'a_tiempo' && $v['2026-06']['resultado'] === 'tarde' && $v['2026-10']['resultado'] === 'retirado' && count($v) === 3, 'a tiempo, tarde y retirado; lo que no ha vencido no cuenta');
$v = $P::vencimientos([$ts('2026-01-01 10:00'), $ts('2026-01-01 10:05'), $ts('2026-01-10 10:00')], [], 90, $ahora);
ok(count($v) === 1 && $v['2026-04']['resultado'] === 'sin_renovar', 'un vencimiento por inmueble y mes: vale el último');

// --- Resumen
$x = fn($res, $motivo = null) => ['resultado' => $res, 'vence' => 0, 'fin' => null, 'motivo' => $motivo];
$aviso = fn($mes, $cierre, $resp = '', $por = '', $g = 1) => ['grupo' => $g, 'enviado' => $ts("$mes-05"), 'respuesta' => $resp, 'respondido' => $resp ? 1 : 0, 'respondio_por' => $por, 'cierre' => $cierre];
$s = $P::resumen([
  ['codigo' => '1', 'id_empleado' => '5', 'nombre' => 'Ana', 'vencimientos' => ['2026-04' => $x('a_tiempo'), '2026-07' => $x('retirado', 'Arrendado'), '2025-12' => $x('tarde')]],
  ['codigo' => '2', 'id_empleado' => '5', 'nombre' => 'Ana', 'vencimientos' => ['2026-04' => $x('retirado', 'Desistido')]],
  ['codigo' => '3', 'id_empleado' => '8', 'nombre' => 'Beto', 'vencimientos' => ['2026-04' => $x('sin_renovar')]],
], [$aviso('2026-04', 'renovado', 'igual'), $aviso('2026-04', '', 'retirar', '5'), $aviso('2026-05', '', '', '', 2), $aviso('2025-04', 'renovado', 'igual')], '2026-01', '2026-12');
ok($s['total'] === ['vencimientos' => 4, 'a_tiempo' => 1, 'tarde' => 0, 'sin_renovar' => 1, 'arrendado_o_vendido' => 1, 'retirado' => 1], 'el total suma y separa el negocio hecho del retiro');
ok(array_column($s['por_mes'], 'vencimientos', 'mes') === ['2026-04' => 3, '2026-07' => 1] && $s['por_consultor'][0]['nombre'] === 'Ana' && $s['por_consultor'][0]['vencimientos'] === 3, 'por mes y por consultor/a');
ok($s['avisos']['mensajes'] === 2 && $s['avisos']['inmuebles'] === 3 && $s['avisos']['respondieron'] === 2 && $s['avisos']['desde_el_enlace'] === 1 && $s['avisos']['renovados'] === 1 && $s['avisos']['abiertos'] === 2, 'avisos: responder no es renovar');
$notas = $P::resumen([], [['nota' => 5] + $aviso('2026-04', 'renovado', 'igual'), ['nota' => 0] + $aviso('2026-04', 'renovado', 'igual'), ['nota' => 2] + $aviso('2026-05', '')], '2026-01', '2026-12')['avisos']['calificaciones'];
ok($notas === [5 => 1, 2 => 1], 'las notas de los propietarios, sin las que no calificaron');

// --- Lo que sale de un aviso, sin datos privados
$pub = $P::avisoPublico(['grupo' => 1, 'codigo' => '84016', 'vence' => $ts('2027-01-15'), 'id_empleado' => '5', 'enviado' => $ts('2027-01-05 09:00'), 'correo' => 1, 'whatsapp' => 0, 'respuesta' => 'cambios', 'respondido' => $ts('2027-01-06 09:00'), 'respondio_por' => '', 'cierre' => '', 'cerrado' => 0]);
ok($pub['canales'] === ['correo'] && $pub['vencia'] === '2027-01-15' && $pub['respondio'] === 'propietario' && $pub['cierre'] === null && $pub['cerrado'] === null && !isset($pub['id_empleado'], $pub['codigo']), 'aviso sin código, consultor/a ni texto');

// --- Aprobación de Mercadeo y revisión de días después
$ap = fn($mes, $estado) => ['codigo' => '1', 'vence' => $ts('2027-01-15'), 'id_empleado' => '5', 'version' => '2', 'estado' => $estado, 'pedido' => $ts("$mes-05"), 'decidido' => 0, 'enviado' => 0];
$re = fn($dia, $estado, $resultado = '') => ['codigo' => '1', 'id_empleado' => '5', 'enviado' => $ts('2026-12-10'), 'vence' => $ts($dia), 'estado' => $estado, 'resultado' => $resultado, 'motivo' => '', 'cerrada' => 0];
$k = $P::control([$ap('2026-12', 'pendiente'), $ap('2026-12', 'enviado'), $ap('2026-12', 'aprobado'), $ap('2026-12', 'devuelto'), $ap('2026-12', 'anulado'), $ap('2025-12', 'enviado')],
  [$re('2026-12-20', 'pendiente'), $re('2026-12-28', 'pendiente'), $re('2026-12-25', 'hecha', 'anuncio'), $re('2026-12-25', 'cancelada'), $re('2026-12-25', 'sustituida'), $re('2027-01-05', 'pendiente')], '2026-01', '2026-12', $ts('2026-12-23 10:00'));
ok($k['aprobaciones'] === ['preparados' => 5, 'por_aprobar' => 1, 'aprobados' => 2, 'devueltos' => 1, 'anulados' => 1], 'aprobaciones: lo aprobado suma con lo enviado y lo anulado va aparte');
ok($k['revisiones'] === ['programadas' => 5, 'pendientes' => 2, 'atrasadas' => 1, 'hechas' => 1, 'canceladas' => 1, 'sustituidas' => 1, 'resultados' => ['anuncio' => 1]], 'revisiones: por el mes en que tocan');
ok(!array_intersect(['id_empleado', 'codigo', 'pedido_por', 'decidido_por'], array_keys($P::aprobacionPublica($ap('2026-12', 'enviado')) + $P::revisionPublica($re('2026-12-20', 'pendiente')))), 'sin personas ni código');

// --- Portales en que se vio, con su alta y su baja
$po = fn($p, $d, $h = null, $primera = false) => ['portal' => $p, 'desde' => $ts($d), 'hasta' => $h ? $ts($h) : null, 'primera' => $primera];
$vistos = [$po('Finca Raíz', '2026-12-21', null, true), $po('Proppit', '2026-12-24', '2027-01-02'), $po('Proppit', '2027-01-05'), $po('Ciencuadras', '2026-12-22', '2026-12-23')];
$pc = $P::portalesDelCiclo($vistos, $ts('2026-12-25'), $ts('2027-01-10'));
ok(array_column($pc, 'portal') === ['Finca Raíz', 'Proppit'], 'solo los visibles en el ciclo, una vez por portal');
ok($pc[0]['alta'] === null && $pc[0]['visto_desde'] === '2026-12-21' && $pc[1]['alta'] === '2026-12-24' && $pc[1]['baja'] === null, 'si ya estaba en la primera lectura no se sabe el alta');
ok($P::portalesDelCiclo($vistos, $ts('2026-11-01'), $ts('2026-12-01')) === [], 'antes de la primera lectura no hay evidencia');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
