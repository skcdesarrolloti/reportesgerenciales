<?php
// php tests/ControlCierresTest.php — control mensual de cierres y retomas (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ControlCierres.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$C = 'ControlCierres';
$n = 0;
$fila = function (array $x) use (&$n, $ts) {
  $x['fecha'] = $ts($x['fecha']);
  if (isset($x['fecha_retomar'])) $x['fecha_retomar'] = $ts($x['fecha_retomar']);
  // Lo que dice el cliente y lo que acuerda llevan soporte, salvo que la prueba diga otra cosa.
  if (!isset($x['soporte_tipo']) && (($x['motivo_fuente'] ?? '') === 'cliente' || ($x['pausa_acordada'] ?? '') === 'si')) $x += ['soporte_tipo' => 'mensaje', 'soporte_id' => '50'];
  return $x + ['id' => ++$n, 'id_tarea' => 1, 'accion' => 'cierre', 'tema' => 'Arriendo', 'id_empleado' => '12', 'resultado' => '', 'motivo' => '', 'motivo_codigo' => '', 'motivo_fuente' => '', 'soporte_tipo' => '', 'soporte_id' => '',
    'revision' => '', 'pausa_acordada' => '', 'fecha_retomar' => 0, 'estado_previo' => 'Mostrando', 'version' => 1];
};
$ver = fn(array $eventos) => array_map(fn($e) => $C::filaEvento($e, []), $eventos);

// --- Prueba de aceptación del documento: dos postergaciones, una corregida y otra sin retoma válida, dan 1 de 2.
$pausa = ['accion' => 'postergacion', 'motivo' => 'Se muda más adelante'];
$filas = [
  $fila($pausa + ['fecha' => '2027-01-05 09:00', 'fecha_retomar' => '2027-01-20 07:00', 'pausa_acordada' => 'desconocido']),
  $fila($pausa + ['fecha' => '2027-01-05 09:20', 'fecha_retomar' => '2027-01-25 07:00', 'pausa_acordada' => 'si', 'estado_previo' => 'Postergado']),
  $fila($pausa + ['fecha' => '2027-01-26 10:00', 'fecha_retomar' => '2027-01-26 18:00', 'pausa_acordada' => 'si']),
];
$e = $ver($C::eventos($filas, [], null));
ok(count($e) === 2, 'la corregida el mismo día no es otra postergación');
ok($e[0]['id_evento'] === 'postergacion:1' && $e[0]['revision_vigente'] === 2 && substr($e[0]['fecha_retoma'], 0, 10) === '2027-01-25', 'conserva su id y manda la última fecha');
ok($e[1]['razon'] === 'no_es_posterior', 'una retoma el mismo día no vale');
$r = $C::resumen($e, []);
ok($r['postergaciones']['cumplen'] === 1 && $r['postergaciones']['total'] === 2 && $r['postergaciones']['porcentaje'] === 50.0, 'dos postergaciones, una sin fecha válida: 1 de 2');
$otra = $C::eventos([$filas[0], $fila($pausa + ['fecha' => '2027-01-08 09:00', 'fecha_retomar' => '2027-02-01 07:00', 'pausa_acordada' => 'si', 'estado_previo' => 'Postergado'])], [], null);
ok(count($otra) === 2, 'postergar otra vez otro día es otro evento');

// --- Tres clases de retoma
$clases = $ver($C::eventos([
  $fila($pausa + ['id_tarea' => 1, 'fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-20', 'pausa_acordada' => 'si']), $fila($pausa + ['id_tarea' => 2, 'fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-20', 'pausa_acordada' => 'si', 'soporte_tipo' => 'ninguno']),
  $fila($pausa + ['id_tarea' => 3, 'fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-20', 'pausa_acordada' => 'no']), $fila($pausa + ['id_tarea' => 4, 'fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-08', 'pausa_acordada' => 'desconocido']),
], [], null));
ok(array_column($clases, 'clase_retoma') === ['acordada', 'acordada', 'interna', 'reintento'] && array_column($clases, 'razon') === [null, 'acuerdo_sin_soporte', null, 'sin_hablar_con_el_cliente'], 'cada retoma con su clase; un acuerdo sin soporte no cumple');
$k = $C::resumen($clases, [])['postergaciones']['por_clase'];
ok($k['acordada']['total'] === 2 && $k['acordada']['cumplen'] === 1 && $k['interna']['porcentaje'] === 100.0 && $k['reintento']['total'] === 1, 'cada clase con su base, y el reintento no se mide como acuerdo');
ok($C::retomaValida($fila($pausa + ['fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-20', 'pausa_acordada' => 'si', 'soporte_tipo' => '']))[1] === 'no_se_pidio_el_soporte', 'las de antes de pedir el soporte quedan por comprobar');

// --- Un cierre replicado con motivo válido da 1 de 1.
$cierre = ['resultado' => 'R05', 'motivo' => 'Se cansó de esperar', 'motivo_codigo' => 'M08', 'motivo_fuente' => 'cliente'];
$dos = $C::eventos([$fila($cierre + ['fecha' => '2027-01-10 09:00']), $fila($cierre + ['fecha' => '2027-01-10 09:01', 'estado_previo' => 'Desistido'])], [], null);
$r = $C::resumen($ver($dos), [])['cierres'];
ok($r['total'] === 1 && $r['cumplen'] === 1 && $r['porcentaje'] === 100.0, 'un cierre replicado: 1 de 1');
ok(count($C::eventos([$fila($cierre + ['fecha' => '2027-01-10 09:00']), $fila($cierre + ['fecha' => '2027-02-10 09:01'])], [], null)) === 2, 'reabierta y cerrada otra vez son dos cierres');

// --- Motivo válido
ok($C::motivoValido($fila(['fecha' => '2027-01-01', 'resultado' => 'R01']))[0] === true, 'arrendar con nosotros no necesita motivo de pérdida');
ok($C::motivoValido($fila(['fecha' => '2027-01-01', 'motivo' => '']))[1] === 'sin_motivo' && $C::motivoValido($fila(['fecha' => '2027-01-01', 'motivo' => 'Motivo desconocido']))[1] === 'motivo_desconocido', 'sin motivo o desconocido no cumple');
ok($C::motivoValido($fila(['fecha' => '2027-01-01', 'motivo' => 'Se fue del país']))[0] === true, 'uno escrito por el equipo cumple');

// --- Sin comprobar es pendiente, nunca cero
$simple = $ver($C::eventos([$fila(['tema' => 'Venta', 'fecha' => '2027-01-05', 'fecha_retomar' => '2027-01-20'] + $pausa)], [], null));
$r = $C::resumen($simple, [])['postergaciones'];
ok($r['estado'] === 'pendiente' && $r['porcentaje'] === null && $r['por_comprobar'] === 1, 'una venta sin decir si se acordó queda por comprobar');
$r = $C::resumen([], []);
ok($r['cierres']['estado'] === 'sin_base' && $r['cierres']['porcentaje'] === null && $r['perdidas']['estado'] === 'sin_base', 'sin eventos: sin base');
ok($C::resumen($e, [], true, false)['postergaciones']['estado'] === 'pendiente', 'un mes sin registro completo queda pendiente');

// --- Cierres que no dejaron fila
$t = fn(array $x) => $x + ['tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Entregado', 'id_empleado' => '12', 'motivo_cierre' => '', '_ts' => $ts('2026-12-01'), '_cierre' => $ts('2027-01-15 10:00')];
$desde = $ts('2026-11-01');
$s = $C::eventos([], [5 => $t([]), 6 => $t(['_cierre' => $ts('2026-10-01')]), 7 => $t(['estado_comercial' => 'Mostrando']), 8 => $t(['tema_ayuda' => 'Captacion', 'estado_comercial' => 'Captado']), 9 => $t(['estado_comercial' => 'Trasladado'])], $desde);
ok(array_column($s, 'id') === ['cierre:tarea-5', 'cierre:tarea-9'], 'entra la entregada con acta; no las anteriores al registro, las abiertas ni las de captación');
$r = $C::resumen($ver($s), [])['cierres'];
ok($r['total'] === 1 && $r['cumplen'] === 1 && $r['aparte'] === 1, 'la trasladada va aparte');
$con = $C::eventos([$fila($cierre + ['id_tarea' => 5, 'fecha' => '2027-01-15 09:59'])], [5 => $t(['estado_comercial' => 'Desistido', '_cierre' => $ts('2027-01-18 10:00')])], $desde);
ok(count($con) === 1, 'con su fila no se cuenta otra vez, aunque la tarea se tocara después');

// --- En qué terminó la búsqueda
$fin = fn($x, $estado = 'Desistido') => $C::resultadoBusqueda($fila($x + ['fecha' => '2027-01-01']), $estado);
ok($fin(['resultado' => 'R03']) === 'perdida' && $fin(['resultado' => 'R06'], 'Cerrado') === 'silencio' && $fin(['resultado' => 'R08'], 'Cerrado') === 'por_aclarar' && $fin(['resultado' => 'A01'], 'Duplicado') === 'aparte', 'con el formulario manda lo que se respondió');
ok($fin(['motivo' => 'Falta de respuesta del cliente']) === 'silencio' && $fin(['motivo' => 'Mejor oferta económica']) === 'perdida' && $fin(['motivo' => 'Negocio realizado'], 'Finalizado') === 'por_aclarar', 'sin él, el estado y el motivo');

ok($C::resultadoBusqueda(['sin_venta' => 'pendiente'] + $fila(['fecha' => '2027-01-01']), 'Vendido') === 'por_aclarar' && $C::resultadoBusqueda(['sin_venta' => 'externa'] + $fila(['fecha' => '2027-01-01']), 'Vendido') === 'perdida' && $fin([], 'Vendido') === 'exito', 'Vendido sin una venta nuestra registrada no es un éxito');

// --- Causa sustentada
$ahora = $ts('2027-02-01');
$causa = fn($x, $s = null) => $C::causaSustentada($fila($x + $cierre + ['fecha' => '2027-01-01']), $s, $ahora);
ok($causa([])[0] === true && $causa([])[2] === ['tipo' => 'mensaje', 'id' => 'mensaje:50'], 'lo dijo el cliente, con su mensaje');
ok($causa(['soporte_tipo' => 'ninguno'])[1] === 'lo_dijo_sin_soporte' && $causa(['soporte_tipo' => ''])[0] === null, 'sin soporte no se sustenta; si no se pidió, no se puede comprobar');
ok($causa(['motivo_fuente' => 'aseguradora', 'soporte_tipo' => 'estudio', 'soporte_id' => '7'])[0] === true, 'la aseguradora, con su estudio');
ok($causa(['motivo_fuente' => 'consultor'])[1] === 'es_lo_que_cree_el_equipo', 'lo que cree el equipo no la sustenta');
ok($causa(['motivo' => 'El cliente desistió', 'motivo_codigo' => 'M19'])[1] === 'motivo_generico', 'un motivo genérico tampoco');
ok($causa(['revision' => 'pendiente'])[1] === 'por_confirmar' && $causa(['motivo_fuente' => ''])[0] === null, 'una por confirmar tampoco; sin preguntar quién lo dijo, no se puede comprobar');
$enc = fn($motivo, $x = []) => $x + ['id' => 9, 'estado' => 'respondida', 'nota' => 3, 'revisar' => 0, 'conclusion' => '', 'interno' => '', 'respuesta' => json_encode(['resultado' => 'desiste', 'motivo' => $motivo])];
ok($causa(['motivo_fuente' => 'consultor'], $enc('servicio'))[0] === true, 'el cliente la confirmó en la encuesta');
ok($causa([], $enc('precio'))[1] === 'contradiccion_pendiente' && $causa([], $enc('precio', ['conclusion' => 'corroborada']))[1] === 'el_cliente_dijo_otra_causa', 'si la contradice queda pendiente hasta revisarla; revisarla no la vuelve cierta');
ok($causa([], $enc('desconocido', ['revisar' => 1]))[0] === true, 'una nota baja por revisar no quita una causa que dijo el cliente');

// --- Una pérdida sin soporte entre 20 da 5 %, por búsqueda
$filas = $tareas = [];
for ($i = 1; $i <= 20; $i++) {
  $filas[] = $fila(['id_tarea' => $i, 'fecha' => '2027-01-10', 'motivo_fuente' => $i === 7 ? 'consultor' : 'cliente'] + $cierre);
  $tareas[$i] = $t(['estado_comercial' => 'Desistido', '_cierre' => $ts('2027-01-10')]);
}
// La 21 se trasladó a la 22, que sigue abierta; la 23 se reabrió; la 24 ganó.
$tareas[21] = $t(['estado_comercial' => 'Trasladado']);
$tareas[22] = $t(['estado_comercial' => 'Mostrando', '_ts' => $ts('2027-01-16')]);
$tareas[23] = $t(['estado_comercial' => 'Nuevo']);
$filas[] = $fila(['id_tarea' => 23, 'fecha' => '2027-01-11'] + $cierre);
$tareas[24] = $t([]);
$d = $C::desenlaces($C::eventos($filas, $tareas, $desde), $tareas, [22 => ['origen' => 21]], [], $ahora);
$r = $C::perdidas($d['desenlaces']);
ok($r['perdidas'] === 20 && $r['sin_causa_sustentada'] === 1 && $r['porcentaje_sin_causa'] === 5.0, 'una pérdida sin soporte entre 20: 5 %');
$conDuda = $C::perdidas(array_merge($d['desenlaces'], [['resultado_busqueda' => 'perdida', 'causa_sustentada' => null, 'razon' => 'sin_fuente']]));
ok($conDuda['estado'] === 'pendiente' && $conDuda['porcentaje_sin_causa'] === null && $conDuda['por_comprobar'] === 1, 'con una por comprobar queda pendiente');
ok($r['exitos'] === 1 && $d['abiertas']['arriendo'] === ['pendientes' => 2, 'postergadas' => 0, 'reabiertas' => 1], 'éxitos, pendientes y reaperturas aparte');
ok($d['desenlaces'][0]['codigo_principal'] === 'M08' && $d['desenlaces'][0]['resultado_busqueda'] === 'perdida', 'cada pérdida con su causa principal');
ok(!preg_match('/celular|correo|nombre/', json_encode([$ver($C::eventos($filas, $tareas, $desde)), $d])), 'sin datos de contacto');

$antes = [['resultado_busqueda' => 'exito', 'causa_sustentada' => null, 'razon' => null, 'fecha_ts' => 100], ['resultado_busqueda' => 'perdida', 'causa_sustentada' => null, 'razon' => 'sin_fuente', 'fecha_ts' => 100],
  ['resultado_busqueda' => 'perdida', 'causa_sustentada' => true, 'razon' => null, 'fecha_ts' => 200]];
$r = $C::perdidasDelTotal($antes, 150);
ok($r['perdidas'] === 1 && $r['estado'] === 'con_datos' && $r['exitos'] === 1, 'el total mide las pérdidas desde que se pregunta quién lo dijo, sin perder los negocios de antes');
ok($C::perdidasDelTotal($antes, null)['estado'] === 'pendiente', 'si nunca se ha preguntado, queda pendiente');

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "ControlCierresTest: todo bien\n";
