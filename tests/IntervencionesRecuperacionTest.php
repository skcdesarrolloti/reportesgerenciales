<?php
// php tests/IntervencionesRecuperacionTest.php — intervenciones de recuperación y recuperación de venta (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../IntervencionesRecuperacion.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$ahora = $ts('2027-03-10 10:00:00');
$IR = 'IntervencionesRecuperacion';

// --- Validación del pedido
$base = ['id_evento' => 'panel:int:1001', 'id_tarea' => 50, 'fecha' => '2027-02-03T10:15:00-05:00',
  'actor' => ['tipo' => 'supervisor', 'id_empleado' => '12'], 'accion' => 'llamada', 'evidencia' => ['tipo' => 'llamada', 'id' => '900']];
$v = $IR::validarPedido($base, $ahora, []);
ok(!$v['errores'] && $v['datos']['precision'] === 'segundo' && $v['datos']['fecha_ts'] === $ts('2027-02-03 10:15:00'), 'pedido válido de un supervisor, precisión segundo');
ok($IR::validarPedido(['fecha' => '2027-02-03T10:15-05:00'] + $base, $ahora, [])['datos']['precision'] === 'minuto', 'sin segundos: precisión minuto');
ok(isset($IR::validarPedido(['simulacion' => true] + $base, $ahora, [])['errores']['tipo']), 'una simulación no cuenta');
ok(isset($IR::validarPedido(['tipo' => 'aviso preventivo'] + $base, $ahora, [])['errores']['tipo'])
  || isset($IR::validarPedido(['tipo' => 'preventivo'] + $base, $ahora, [])['errores']['tipo']), 'un aviso preventivo no cuenta');
ok(isset($IR::validarPedido(['tipo' => 'preventivo'] + $base, $ahora, [])['errores']['tipo']), 'tipo preventivo se rechaza');
ok(isset($IR::validarPedido(['fecha' => '2027-02-03 10:15:00'] + $base, $ahora, [])['errores']['fecha']), 'fecha sin zona se rechaza');
ok(isset($IR::validarPedido(['fecha' => '2027-04-01T10:15:00-05:00'] + $base, $ahora, [])['errores']['fecha']), 'fecha futura se rechaza');
$ia = ['actor' => ['tipo' => 'ia', 'agente' => 'Asistente-Comercial']] + $base;
ok(isset($IR::validarPedido($ia, $ahora, [])['errores']['actor.agente']), 'IA sin lista de autorizadas se rechaza');
ok(isset($IR::validarPedido($ia, $ahora, ['otro'])['errores']['actor.agente']), 'IA no autorizada se rechaza');
ok(!$IR::validarPedido($ia, $ahora, ['asistente-comercial'])['errores'], 'IA autorizada se acepta');
ok(isset($IR::validarPedido(['accion' => 'alerta'] + $base, $ahora, [])['errores']['accion']), 'acción fuera del catálogo se rechaza');
ok(isset($IR::validarPedido(['evidencia' => ['tipo' => 'historial']] + $base, $ahora, [])['errores']['evidencia.id']), 'sin evidencia no se registra');
ok(isset($IR::validarPedido(['id_evento' => 'x'] + $base, $ahora, [])['errores']['id_evento']), 'id_evento corto se rechaza');

// --- La tarea admite intervención
$p = $v['datos'];
$tarea = ['tema_ayuda' => 'Venta', 'estado_comercial' => 'Contactado', 'fecha' => '2027-01-20 09:00:00'];
ok($IR::validarTarea($tarea, $p) === [], 'tarea de venta abierta admite intervención');
ok(isset($IR::validarTarea(['estado_comercial' => 'Captado'] + $tarea, $p)['id_tarea']), 'una captación no admite intervención');
ok(isset($IR::validarTarea(['estado_comercial' => 'Duplicado'] + $tarea, $p)['id_tarea']), 'un duplicado no admite intervención');
ok(isset($IR::validarTarea(['estado_comercial' => 'Vendido'] + $tarea, $p)['id_tarea']), 'una venta anterior no se recupera');
ok(isset($IR::validarTarea(['tema_ayuda' => 'Mantenimiento'] + $tarea, $p)['id_tarea']), 'otro tema no admite intervención');
ok(isset($IR::validarTarea(['fecha' => '2027-02-10 09:00:00'] + $tarea, $p)['fecha']), 'intervención anterior a la tarea se rechaza');

// --- Verificación contra la evidencia
ok($IR::verificar(null, $p)['motivo'] === 'evidencia_no_encontrada', 'sin evidencia: no verificada');
ok($IR::verificar(['id_tarea' => 51, 'ts' => $p['fecha_ts'], 'actor' => '12'], $p)['motivo'] === 'evidencia_de_otra_tarea', 'evidencia de otra tarea');
ok($IR::verificar(['id_tarea' => 50, 'ts' => $p['fecha_ts'] + 3600, 'actor' => '12'], $p)['motivo'] === 'evidencia_en_otra_fecha', 'evidencia una hora después: no verificada');
ok($IR::verificar(['id_tarea' => 50, 'ts' => $p['fecha_ts'] + 120, 'actor' => '13'], $p)['motivo'] === 'evidencia_de_otro_funcionario', 'evidencia de otro funcionario');
ok($IR::verificar(['id_tarea' => 50, 'ts' => $p['fecha_ts'] + 120, 'actor' => '12'], $p)['verificada'] === true, 'evidencia de la tarea, cerca y del mismo supervisor: verificada');
ok($IR::verificar(['id_tarea' => 50, 'ts' => $ts('2027-02-03 00:00:00'), 'actor' => ''], $p)['verificada'] === true, 'evidencia con solo fecha: basta el mismo día');
ok($IR::verificar(['id_tarea' => 50, 'ts' => null, 'actor' => '12'], $p)['motivo'] === 'evidencia_sin_fecha', 'evidencia sin fecha: no verificada');

// --- Recuperación mensual de venta
$corte = $IR::corteMesesCerrados($ahora);
ok($corte === $ts('2027-03-01 00:00:00'), 'corte = inicio del mes en curso (Bogotá)');
$i = fn($ev, $tarea, $busq, $f) => ['id_evento' => $ev, 'id_tarea' => $tarea, 'id_busqueda' => $busq, 'ts' => $ts($f)];
$tareas = [
  1 => ['origen' => 1, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Contactado'],
  2 => ['origen' => 2, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Vendido'],
  3 => ['origen' => 3, 'funcionario' => 'Sin nombre', 'id_empleado' => null, 'estado_comercial' => 'Nuevo'],
  4 => ['origen' => 4, 'funcionario' => 'Luis Retirado', 'id_empleado' => '99', 'estado_comercial' => 'Contactado'],
  5 => ['origen' => 5, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Duplicado'],
  6 => ['origen' => 6, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Vendido'],
  // 8 es el traslado de 7: la misma búsqueda.
  7 => ['origen' => 7, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Trasladado'],
  8 => ['origen' => 7, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Vendido'],
  9 => ['origen' => 9, 'funcionario' => 'Ana Ruiz', 'id_empleado' => '7', 'estado_comercial' => 'Contactado'],
];
$int = [
  $i('a1', 1, 1, '2027-02-03 10:00:00'), $i('a2', 1, 1, '2027-02-05 10:00:00'),   // dos intervenciones, una búsqueda
  $i('b1', 2, 2, '2027-02-04 11:00:00'),                                          // vendida después
  $i('c1', 3, 3, '2027-01-15 09:00:00'),                                          // sin asignar, sin éxito
  $i('d1', 4, 4, '2027-02-10 09:00:00'),                                          // retirado, sin éxito
  $i('e1', 5, 5, '2027-02-11 09:00:00'),                                          // duplicado: no cuenta
  $i('f1', 6, 6, '2027-02-12 09:00:00'),                                          // venta anterior: no cuenta
  $i('g1', 8, 7, '2027-02-14 09:00:00'),                                          // en el traslado, búsqueda original 7
  $i('h1', 9, 9, '2027-03-02 09:00:00'),                                          // mes abierto: fuera
];
$ventas = [
  ['id_tarea' => 2, 'confirmada' => $ts('2027-02-20 16:00:00'), 'fecha_venta' => $ts('2027-02-20 00:00:00')],
  ['id_tarea' => 6, 'confirmada' => $ts('2027-02-13 08:00:00'), 'fecha_venta' => $ts('2027-02-01 00:00:00')],  // vendida antes, registrada después
  ['id_tarea' => 8, 'confirmada' => $ts('2027-02-25 12:00:00'), 'fecha_venta' => $ts('2027-02-25 00:00:00')],
];
$r = $IR::recuperacionMensual($int, $tareas, $ventas, $corte);
$filas = $r['filas'];
$fila = function ($mes, $func) use ($filas) {
  foreach ($filas as $f) if ($f['mes'] === $mes && $f['funcionario'] === $func) return $f;
  return null;
};
$feb = $fila('2027-02', null);
ok($feb && $feb['intervenidas'] === 4 && $feb['vendidas'] === 2, 'febrero: 4 búsquedas intervenidas (2 intervenciones en una cuentan una vez) y 2 vendidas');
ok($fila('2027-02', 'Ana Ruiz')['intervenidas'] === 3 && $fila('2027-02', 'Ana Ruiz')['vendidas'] === 2, 'una persona con sus búsquedas y ventas');
ok($fila('2027-02', 'Ana Ruiz')['id_empleado'] === '7', 'la fila de la persona trae id_empleado');
ok($fila('2027-02', 'Luis Retirado')['intervenidas'] === 1 && $fila('2027-02', 'Luis Retirado')['vendidas'] === 0, 'una intervención sin éxito cuenta en el denominador (retirado incluido)');
ok($fila('2027-01', 'Sin nombre')['intervenidas'] === 1 && $fila('2027-01', null)['intervenidas'] === 1, 'sin asignar cuenta en su mes');
ok($fila('2027-03', null) === null, 'el mes en curso no sale (solo meses cerrados)');
ok($r['excluidas']['venta_anterior'] === 1 && $r['excluidas']['estado_excluido'] === 1, 'venta anterior y duplicado se excluyen y se informan');
ok($r['cuadra'] === true, 'el consolidado cuadra con los responsables');
$suma = 0;
foreach ($filas as $f) if ($f['mes'] === '2027-02' && $f['funcionario'] !== null) $suma += $f['intervenidas'];
ok($suma === $feb['intervenidas'], 'la suma de las personas es el consolidado (con retirados y sin asignar)');
ok($filas[0]['funcionario'] === null, 'cada mes empieza por el consolidado');

// Una cita o promesa no es venta: solo cuenta la venta registrada.
$r2 = $IR::recuperacionMensual([$i('x1', 1, 1, '2027-02-03 10:00:00')], $tareas, [], $corte);
ok($r2['filas'][0]['vendidas'] === 0 && $r2['filas'][0]['intervenidas'] === 1, 'sin venta registrada no hay recuperación');
// Venta registrada después del corte: intervenida, no vendida.
$r3 = $IR::recuperacionMensual([$i('y1', 2, 2, '2027-02-04 11:00:00')], $tareas,
  [['id_tarea' => 2, 'confirmada' => $ts('2027-03-05 10:00:00'), 'fecha_venta' => $ts('2027-03-05 00:00:00')]], $corte);
ok($r3['filas'][0]['vendidas'] === 0, 'una venta después del corte no cuenta todavía');
ok($IR::recuperacionMensual([], $tareas, [], $corte)['filas'] === [], 'sin intervenciones verificables: sin filas (pendiente)');

// --- Eventos y hitos
$fila = fn($u, $eventos, $x, $tema) => (function () use ($u, $eventos, $x, $tema, $ahora) {
  $m = new ReflectionMethod('DemandaArriendo', 'fila');
  $m->setAccessible(true);
  return $m->invoke(null, $u, $eventos, $x, null, [], $ahora, [], [], $tema);
})();
$tk = ['_ID' => 70, 'fecha' => '2027-02-01 09:00:00', 'tema_ayuda' => 'Venta', 'estado' => 'Cerrado', 'estado_comercial' => 'Vendido', 'id_empleado' => '7'];
$interv = ['id_evento' => 'panel:int:7', 'tema' => 'Venta', 'id_tarea' => 70, 'id_busqueda' => 70, 'fecha_ts' => $ts('2027-02-03 10:15:30'),
  'fecha_iso' => '2027-02-03T10:15:30-05:00', 'precision_fecha' => 'segundo', 'actor_tipo' => 'supervisor', 'actor_id' => '12',
  'responsable_id' => '7', 'accion' => 'llamada', 'evidencia_tipo' => 'llamada', 'evidencia_id' => '900', 'evidencia_ts' => null, 'verificada' => 1];
$x = ['ticket' => $tk, 'intervenciones' => [$interv],
  'ventas' => [['_ID' => 5, 'fecha' => (string) $ts('2027-02-20 00:00:00'), 'cct_created' => '2027-02-20 16:05:00', 'id_empleado' => '7', 'id_inmueble' => '4321']],
  'historial' => [['_ID' => 1, 'fecha' => (string) $ts('2027-02-10 09:00:00'), 'id_empleado' => '7', 'texto' => 'Estado comercial actualizado de "Contactado" a "Postergado".']]];
$ev = DemandaArriendo::cronologia($tk, $x, $ahora);
$porTipo = [];
foreach ($ev as $e) $porTipo[$e['tipo']] = $e;
$e = $porTipo['intervencion_sin_respuesta'] ?? null;
ok($e && $e['id'] === 'int:panel:int:7' && $e['tipo_hora'] === 'real' && $e['precision'] === 'segundo', 'intervención: evento con hora real y precisión segundo');
ok($e && $e['actor']['rol'] === 'supervisor' && $e['detalle']['id_busqueda'] === 70 && $e['detalle']['evidencia']['tipo'] === 'llamada', 'intervención: actor, búsqueda original y evidencia');
$vc = $porTipo['venta_confirmada'] ?? null;
ok($vc && $vc['tipo_hora'] === 'real' && $vc['precision'] === 'hora' && $vc['detalle']['inmueble'] === '4321', 'venta confirmada: cuándo se registró, con su inmueble');
ok(!array_key_exists('cliente', $vc['detalle']) && !array_key_exists('valor', $vc['detalle']), 'la venta no trae cliente ni valor');
$h = DemandaArriendo::hitosDetalle($ev, 'Venta');
ok($h['primera_intervencion']['evento'] === 'int:panel:int:7' && $h['venta_confirmada']['evento'] === 'ven:5', 'hitos de venta: intervención y venta confirmada');
ok($h['oferta']['estado'] === 'sin_fuente' && $h['financiacion']['estado'] === 'sin_fuente', 'oferta y financiación sin fuente: no se inventan');
ok($h['pausa_acordada']['estado'] === 'con_fecha' && $h['pausa_acordada']['evidencia'] === 'solo_estado', 'pausa: el cambio a Postergado, solo estado');
ok(!isset(DemandaArriendo::hitosDetalle($ev)['venta_confirmada']) && isset(DemandaArriendo::hitosDetalle($ev)['primera_intervencion']), 'Arriendo: sin hitos de venta, con primera_intervencion');

$u = $tk + ['grupo' => DemandaArriendo::grupoEmbudo('Vendido', 'Venta'), 'conciliacion' => DemandaArriendo::conciliacion(true, true), 'vinculado' => 1];
$f = $fila($u, $ev, $x, 'Venta');
ok($f['estado']['grupo'] === 'vendida' && $f['controles']['venta_por_estado'] && $f['controles']['venta_registrada'], 'Venta: grupo vendida y venta registrada');
ok($f['conteos']['intervenciones'] === 1 && $f['controles']['entrega_vinculada'] === false, 'conteo de intervenciones; en Venta no hay entrega');
ok(array_key_exists('primera_propuesta', $f['hitos']) && array_key_exists('desistimiento', $f['hitos']) && $f['hitos_evidencia']['oferta']['estado'] === 'sin_fuente', 'la fila de venta trae sus hitos');
ok(DemandaArriendo::grupoEmbudo('Vendido') === 'excluida', 'en Arriendo Vendido sigue excluido');

// --- Privacidad de lo que se publica
$pub = $IR::publica($interv + ['sistema' => 'panel', 'registrada_en' => '2027-02-03 10:16:00']);
ok($pub['actor'] === ['tipo' => 'supervisor', 'id_empleado' => '12'] && $pub['fecha'] === '2027-02-03T10:15:30-05:00', 'publica: actor y fecha ISO con zona');
$plano = json_encode($pub);
ok(strpos($plano, 'celular') === false && strpos($plano, 'correo') === false, 'publica: sin datos de contacto');
$pubIa = $IR::publica(['actor_tipo' => 'ia', 'actor_id' => 'asistente-comercial'] + $interv);
ok($pubIa['actor'] === ['tipo' => 'ia', 'agente' => 'asistente-comercial'], 'publica: IA con su agente');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
