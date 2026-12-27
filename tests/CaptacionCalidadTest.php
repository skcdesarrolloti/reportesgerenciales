<?php
// php tests/CaptacionCalidadTest.php — calidad con la que entra cada captación nueva (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../CaptacionCalidad.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$CC = 'CaptacionCalidad';
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$reglas = $CC::reglas();
$panel = __DIR__ . '/../../../control-servicios-comerciales/resources/captaciones/calidad.json';
if (is_file($panel)) ok(json_decode(file_get_contents($panel), true) === $reglas, 'los criterios son los mismos del panel');

$todos = array_fill_keys(array_keys($reglas['criterios']), 'si');
ok(array_sum(array_column($reglas['criterios'], 'puntos')) === 100 && $CC::puntaje($todos)['aprobada'], 'los cinco suman 100');
ok($CC::puntaje(['demanda' => 'no'] + $todos) === ['puntos' => 85, 'pendientes' => [], 'aprobada' => true] && !$CC::puntaje(['ficha' => 'no'] + $todos)['aprobada'], 'con 85 aprueba y con 80 no');
ok($CC::puntaje(['demanda' => 'pendiente'] + $todos)['aprobada'] === false, 'un pendiente no deja aprobar aunque sume 85');

// --- Un inmueble con su historia
$h = fn($tipo, $id, $f, $x = []) => $x + ['tipo' => $tipo, 'id' => $id, 'ts' => $ts($f), 'fuente' => strpos($id, ':i') ? 'ficha' : 'historial', 'modificado' => null];
$inm = fn(string $c, array $hechos, string $m = 'arriendo') => ['codigo' => $c, 'ref' => OfertaCobertura::ref($c), 'modalidad' => $m, 'responsable' => '7', 'hechos' => $hechos];
$foto = fn(int $id, string $f, string $op = 'arriendo') => ['id' => $id, 'codigo' => '100', 'operaciones' => $op, 'id_consultor' => '7', 'id_editor' => '8', 'fecha' => $ts($f)];
$fila = fn(int $id, string $r, string $s = '') => ['id' => $id, 'resultado' => $r, 'soporte' => $s, 'version' => 1, 'id_empleado' => '9', 'fecha' => $ts('2027-01-20 10:00:00')];
$ev = fn(array $r) => array_combine(array_keys($r), array_map(fn($v, $n) => $fila($n + 1, $v, $n === 1 ? 'https://x/f' : ''), $r, array_keys(array_values($r))));
$caso = fn(array $i, array $fotos = [], array $e = []) => $CC::casos($i, CaptacionesEventos::deInmueble($i), $fotos, $e);

$nueva = $inm('100', [$h('captada', 'cap:i1', '2027-01-10 09:00:00'), $h('publicacion', 'pub:h1', '2027-01-15 10:00:00'), $h('retirada', 'ret:h2', '2027-03-01 10:00:00'), $h('publicacion', 'pub:h3', '2027-05-01 10:00:00')]);
$a = $caso($nueva, [$foto(1, '2027-01-15 10:00:01')], [1 => ['arriendo' => $ev(['demanda' => 'no'] + $todos)]]);
ok(count($a) === 1 && $a[0]['excluida'] === null && $a[0]['operaciones']['arriendo']['aprobada'] && $a[0]['id_ciclo'] === $nueva['ref'] . '-1', 'una captación nueva publicada, con su ciclo; volver a publicarla no es otra');
ok([$a[0]['captador'], $a[0]['editor']] === ['7', '8'], 'quien la captó y quien la publicó van por aparte');
$c = $a[0]['operaciones']['arriendo']['criterios'];
ok($c['demanda']['estado'] === 'no' && $c['demanda']['puntos'] === 0 && $c['demanda']['id_evidencia'] !== null && strpos(json_encode($a), 'https') === false, 'un no sustentado vale cero y cuenta como evaluado; el soporte no sale');
$sin = $caso($nueva);
ok($sin[0]['operaciones']['arriendo']['registro'] === 'sin_registro' && $sin[0]['operaciones']['arriendo']['criterios']['ficha']['puntos'] === null, 'sin la foto de ese día no se reconstruye');
ok($caso($nueva, [$foto(1, '2027-05-01 10:00:00')])[0]['id_entrada'] === null, 'la foto de otra publicación no sirve');
ok($caso($inm('101', [$h('captada', 'cap:i1', '2027-01-10 09:00:00')]))[0]['excluida'] === 'sin_publicar', 'sin publicar no entra en la base');
$re = $caso($inm('102', [$h('captada', 'cap:i1', '2024-01-01 09:00:00'), $h('publicacion', 'pub:h1', '2024-01-02 09:00:00'), $h('retirada', 'ret:h2', '2024-06-01 09:00:00'), $h('captada', 'cap:r5', '2027-01-10 09:00:00', ['recaptacion' => true]), $h('publicacion', 'pub:h6', '2027-01-12 09:00:00')]));
ok(array_column($re, 'excluida') === [null, 'recaptacion'], 'una recaptación no cuenta');

// --- El mes
$mixta = $caso($inm('103', [$h('captada', 'cap:i3', '2027-01-11 09:00:00'), $h('publicacion', 'pub:h1', '2027-01-15 10:00:00')], 'mixta'), [$foto(2, '2027-01-15 10:00:00', 'arriendo,venta')], [2 => ['arriendo' => $ev($todos), 'venta' => $ev(['ficha' => 'no'] + $todos)]]);
$pend = $caso($inm('104', [$h('captada', 'cap:i4', '2027-01-12 09:00:00'), $h('publicacion', 'pub:h1', '2027-01-15 10:00:00')]), [$foto(3, '2027-01-15 10:00:00')], [3 => ['arriendo' => $ev(['disponibilidad' => 'si', 'precio' => 'si', 'ficha' => 'si'])]]);
$r = $CC::resumen(array_merge($a, $mixta, $pend, $re))['por_mes']['2027-01'];
ok($r['arriendo']['validas'] === 3 && $r['arriendo']['aprobadas'] === 2 && $r['arriendo']['cumplimiento'] === 66.67, 'arriendo: 2 de 3, el pendiente sigue en la base');
ok($r['venta']['validas'] === 1 && $r['venta']['cumplimiento'] === 0.0, 'venta: ninguna de 1');
ok($r['conjunto']['validas'] === 3 && $r['conjunto']['aprobadas'] === 1, 'en conjunto la mixta cuenta una vez y necesita las dos');
ok($r['arriendo']['cobertura_captacion'] === 100.0 && $r['arriendo']['cobertura_mercadeo'] === 66.67, 'cobertura por área');
$m = $CC::resumen(array_merge($a, $sin))['por_mes']['2027-01']['arriendo'];
ok($m['cumplimiento'] === null && $m['motivo_sin_resultado'] === 'sin_registro_de_entrada', 'con una sin registro el mes no tiene resultado, no cero');
ok($CC::resumen([])['total']['venta']['motivo_sin_resultado'] === 'sin_base' && $CC::resumen($re)['excluidas'] === ['recaptacion' => 1], 'sin captaciones: sin base; lo excluido sale con su causa');

// --- Validaciones antes de publicar
$pub = $ts('2027-01-15 10:00:00');
$int = fn(int $id, string $f, int $b, array $av, array $re = [], string $op = 'publicar') => ['id' => $id, 'operacion' => $op, 'momento' => 'guardar', 'bloqueado' => $b, 'version' => 1, 'avisos' => json_encode($av), 'respuestas' => $re ? json_encode($re) : '', 'id_empleado' => '8', 'fecha' => $ts($f)];
$av = ['codigo' => 'area_rara', 'nivel' => 'revisar', 'campos' => ['area_construida'], 'valor' => '1.2', 'texto' => 'Área de 1,2 m²'];
$cam = fn(string $c, string $f) => ['campo' => $c, 'anterior' => '1.2', 'nuevo' => '1200', 'id_empleado' => '8', 'fecha' => $ts($f)];
$v = $CC::validacion([$int(1, '2027-01-14 10:00:00', 1, [$av]), $int(2, '2027-01-14 16:00:00', 1, [$av]), $int(3, '2027-01-15 09:59:00', 0, []), $int(4, '2027-01-20 09:00:00', 1, [$av], [], 'actualizar')], [], [$cam('area_construida', '2027-01-15 09:00:00'), $cam('area_construida', '2027-01-10 09:00:00'), $cam('descripcion', '2027-01-15 09:00:00')], $pub);
ok($v['primer_intento_correcto'] === false && $v['intentos_frenados'] === 2 && $v['horas_hasta_publicar'] === 24.0 && $v['reincidencias'] === ['area_rara'] && count($v['intentos']) === 3, 'dos frenos del mismo dato y 24 horas hasta publicar');
ok(count($v['correcciones']) === 1 && $v['correcciones'][0]['corregido'] === '1200' && strpos(json_encode($v), 'Área de') === false, 'lo corregido entre el freno y la publicación, sin textos');
ok($CC::validacion([$int(5, '2027-01-15 09:59:00', 0, [$av], ['area_rara' => ['valor' => '1.2', 'motivo' => 'x']])], [], [], $pub)['primer_intento_correcto'] === true, 'confirmarlo a la primera es un intento correcto');
ok($CC::validacion([], [], [], $pub) === null, 'sin validaciones: null');
$rev = $CC::revision(['id' => 3, 'creado' => '2027-01-14 10:00:00', 'estado' => 'autorizada', 'intentos' => 2, 'revisado_por' => '9', 'datos' => json_encode(['area' => 90, 'area_label' => 'Área privada', 'limit' => 15, 'modes' => [['modo' => 'Arriendo', 'precio' => 5000000, 'm2' => 55555.5, 'enough' => true, 'variation' => 66.7, 'atypical' => true, 'scope' => 'la ruta 4 (pocas en Bosque)', 'stats' => ['mean' => 33333, 'n' => 4], 'items' => [['codigo' => '74101']]]]])],
  [['id' => 11, 'accion' => 'solicitud', 'vigente_hasta' => 0, 'id_empleado' => '1'], ['id' => 12, 'accion' => 'autorizada', 'vigente_hasta' => $ts('2027-04-01'), 'id_empleado' => '9']]);
ok($rev['excepcion']['id_evidencia'] === 11 && $rev['excepcion']['decidio'] === '9' && $rev['por_operacion'][0]['por_ruta'] && strpos(json_encode($rev), '74101') === false, 'la revisión de precio con su excepción, sin decir con cuáles se comparó');
$p = $CC::validacion([], [$rev], [], $pub);
ok($p['primer_intento_correcto'] === false && $p['precio'][0]['estado'] === 'autorizada' && !isset($p['precio'][0]['creado']), 'un precio fuera del rango también es un freno');
$rv = $CC::resumenValidacion([['validacion' => $v] + $a[0], ['validacion' => null] + $a[0]]);
ok($rv['revisadas'] === 1 && $rv['porcentaje'] === 0.0 && $rv['captaciones_por_regla'] === ['area_rara' => 1] && $CC::resumenValidacion([])['porcentaje'] === null, 'resumen de validaciones; sin revisadas no hay porcentaje');

$s = $CC::salida(['validacion' => $v] + $a[0]);
ok(!isset($s['ts'], $s['excluida']) && $s['fecha'] === DemandaArriendo::iso($ts('2027-01-10 09:00:00')) && strpos(json_encode($s), '"100"') === false, 'la salida lleva fechas de Bogotá y no el código');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
