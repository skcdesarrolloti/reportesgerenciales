<?php
// php tests/DemandaArriendoTest.php — reglas del detalle de búsquedas de arriendo (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
function tipos(array $eventos): array { return array_column($eventos, 'tipo'); }
function fila(array $u, array $eventos, array $x, ?array $busqueda, int $ahora): array
{
  $m = new ReflectionMethod('DemandaArriendo', 'fila');
  $m->setAccessible(true);
  return $m->invoke(null, $u, $eventos, $x, $busqueda, [], $ahora);
}
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$ahora = $ts('2026-12-19 10:00:00');
$vacio = ['ticket' => null, 'llamadas' => [], 'historial' => [], 'notas' => [], 'cotizaciones' => [], 'citas' => [], 'estudios' => [],
  'cierres' => [], 'log' => [], 'seguimientos' => []];

// --- Grupos del embudo y conciliación de entregas (mismas reglas que cartera)
ok(DemandaArriendo::grupoEmbudo('Entregado') === 'entregada', 'Entregado = entregada');
ok(DemandaArriendo::grupoEmbudo('Captado') === 'excluida', 'Captado se excluye del embudo');
ok(DemandaArriendo::grupoEmbudo('Desistido') === 'perdida' && DemandaArriendo::grupoEmbudo('Rechazado') === 'perdida', 'Desistido y Rechazado = perdida');
ok(DemandaArriendo::grupoEmbudo('Trasladado') === 'por_aclarar' && DemandaArriendo::grupoEmbudo('') === 'por_aclarar', 'Trasladado y sin estado = por aclarar');
ok(DemandaArriendo::grupoEmbudo('En búsqueda') === 'en_gestion' && DemandaArriendo::grupoEmbudo('Postergado') === 'postergada', 'abiertos en gestión; Postergado aparte');
ok(DemandaArriendo::conciliacion(true, true) === 'coincide', 'Entregado y vinculado = coincide');
ok(DemandaArriendo::conciliacion(true, false) === 'entregado_sin_vinculo', 'Entregado sin vínculo');
ok(DemandaArriendo::conciliacion(false, true) === 'vinculado_otro_estado', 'vinculado con otro estado');

// Corte de referencia (consulta del 19/12/2026): 139 entregas por estado, 138 vinculadas, 137 coincidencias.
// Con esos números deben quedar 2 entregas sin vínculo y 1 vinculada con otro estado (la desistida), y se pueden localizar.
$filas = [];
$id = 1;
for ($i = 0; $i < 137; $i++) $filas[] = ['_ID' => $id++, 'estado_comercial' => 'Entregado', 'vinculado' => 1];
for ($i = 0; $i < 2; $i++) $filas[] = ['_ID' => $id++, 'estado_comercial' => 'Entregado', 'vinculado' => 0];
$filas[] = ['_ID' => $id++, 'estado_comercial' => 'Desistido', 'vinculado' => 1];
for ($i = 0; $i < 45; $i++) $filas[] = ['_ID' => $id++, 'estado_comercial' => 'En busqueda', 'vinculado' => 0];
for ($i = 0; $i < 115; $i++) $filas[] = ['_ID' => $id++, 'estado_comercial' => $i % 2 ? 'Cerrado' : 'Trasladado', 'vinculado' => 0, 'celular_solicitante' => '300' . str_pad((string) $i, 7, '0', STR_PAD_LEFT)];
foreach ($filas as &$f) {
  $f['grupo'] = DemandaArriendo::grupoEmbudo($f['estado_comercial']);
  $f['conciliacion'] = DemandaArriendo::conciliacion($f['grupo'] === 'entregada', $f['vinculado'] === 1);
  $f['fecha'] = (string) ($ts('2026-03-01 09:00:00') + $f['_ID']);
}
unset($f);
$r = DemandaArriendo::resumen($filas, DemandaArriendo::busquedas($filas));
ok($r['conciliacion']['coincide'] === 137, 'corte: 137 coincidencias entre entregas y vínculos');
ok($r['conciliacion']['entregado_sin_vinculo'] === 2, 'corte: se localizan las 2 entregas sin vínculo');
ok($r['conciliacion']['vinculado_otro_estado'] === 1, 'corte: se localiza la entrega vinculada con estado desistido');
ok($r['por_grupo']['en_gestion'] === 45 && $r['por_grupo']['por_aclarar'] === 115, 'corte: 45 en gestión y 115 por aclarar');
ok(array_sum($r['por_grupo']) === count($filas), 'los grupos son excluyentes: suman las tareas una sola vez');

// --- Una búsqueda con tres inmuebles cotizados y dos estudios cuenta una vez
$t = ['_ID' => 900, 'fecha' => (string) $ts('2026-11-02 09:00:00'), 'id_empleado' => '77', 'nombre_empleado' => 'Asesor', 'estado' => 'En proceso',
  'estado_comercial' => 'En estudio', 'tema_ayuda' => 'Arriendo', 'medio' => 'Llamada', 'celular_solicitante' => '+57 300 123 4567'];
$x = ['ticket' => $t] + $vacio;
$x['cotizaciones'] = [['_ID' => 51, 'fecha' => (string) $ts('2026-11-03 10:00:00'), 'inmuebles' => serialize(['7001', '7002', '7003']), 'id_empleado' => '77']];
$x['estudios'] = [
  ['tid' => 900, 'eid' => 11, 'e_fecha' => (string) $ts('2026-11-06 10:00:00'), 'e_respuesta' => (string) $ts('2026-11-07 10:00:00'), 'e_estado' => 'Rechazado', 'cid' => null, 'entregado' => 0],
  ['tid' => 900, 'eid' => 12, 'e_fecha' => (string) $ts('2026-11-09 10:00:00'), 'e_respuesta' => null, 'e_estado' => 'Esperando respuesta', 'cid' => null, 'entregado' => 0],
  ['tid' => 900, 'eid' => 12, 'e_fecha' => (string) $ts('2026-11-09 10:00:00'), 'e_respuesta' => null, 'e_estado' => 'Esperando respuesta', 'cid' => null, 'entregado' => 0],
];
$x['citas'] = [
  ['id' => 301, 'fecha_inicio' => '2026-11-04 15:00:00', 'fecha_fin' => '2026-11-04 16:00:00', 'creado_en' => '2026-11-03 11:00:00', 'estado' => 'Si',
    'fue_trasladado' => 'No', 'meta_json' => '{"tipo":"cita","codigo_inmueble":"7002"}', 'id_empleado' => '77', 'con_observacion' => 1],
  ['id' => 302, 'fecha_inicio' => '2026-11-05 15:00:00', 'fecha_fin' => '2026-11-05 16:00:00', 'creado_en' => '2026-11-03 11:05:00', 'estado' => 'Cancelado',
    'fue_trasladado' => 'No', 'meta_json' => '{"tipo":"cita","codigo_inmueble":"7003"}', 'id_empleado' => '77', 'con_observacion' => 0],
];
$ev = DemandaArriendo::cronologia($t, $x, $ahora);
$ids = array_column($ev, 'id');
ok(count($ids) === count(array_unique($ids)), 'cada evento tiene un ID único');
ok(count(array_keys(tipos($ev), 'estudio')) === 2, 'dos estudios distintos (el repetido por dos vínculos no se duplica)');
ok(count(array_keys(tipos($ev), 'visita_realizada')) === 1, 'solo la cita realizada es visita');
ok(in_array('cita_cancelada', tipos($ev), true), 'la cita cancelada queda como cancelada');
$cancelada = array_values(array_filter($ev, fn($e) => $e['tipo'] === 'cita_cancelada'))[0];
ok($cancelada['fecha'] === null, 'la cancelación sin fecha registrada va en null (no se inventa)');
foreach ($ev as $e) if ($e['fecha'] !== null) { ok((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-05:00$/', $e['fecha']), 'fecha ISO 8601 con zona de Bogotá'); break; }
$u = $t + ['grupo' => 'en_gestion', 'conciliacion' => 'sin_entrega', 'vinculado' => 0];
$fl = fila($u, $ev, $x, null, $ahora);
ok($fl['conteos']['estudios'] === 2 && $fl['conteos']['inmuebles_cotizados'] === 3, 'la fila trae 2 estudios y 3 inmuebles');
ok($fl['conteos']['visitas'] === 1 && $fl['conteos']['citas_canceladas'] === 1, 'conteo: 1 visita, 1 cancelada');
ok($fl['controles']['cotizacion_antes_de_visita'] === true, 'la cotización del inmueble antecede la visita');
ok($fl['demanda']['alternativas_presentadas'] === ['7001', '7002', '7003'], 'alternativas presentadas = inmuebles cotizados');
ok($fl['demanda']['inventario_compatible_al_buscar'] === null && $fl['demanda']['canon_incluye_administracion'] === null, 'lo no registrado va en null');
$r1 = DemandaArriendo::resumen([$u + ['contacto_clave' => DemandaArriendo::claveContacto($t)]], DemandaArriendo::busquedas([$u]));
ok($r1['tareas'] === 1 && $r1['busquedas_unicas'] === 1, 'la búsqueda cuenta una vez en el resumen');
$json = json_encode($fl, JSON_UNESCAPED_UNICODE);
ok(strpos($json, '1234567') === false && strpos($json, '300') === false, 'la fila no trae el teléfono del cliente');
ok(preg_match('/^c_[0-9a-f]{16}$/', (string) $fl['contacto']['ref']) === 1 && $fl['contacto']['base'] === 'tel', 'contacto seudonimizado');
ok(DemandaArriendo::seudonimo('tel:3001234567', 'k1') === DemandaArriendo::seudonimo('tel:3001234567', 'k1'), 'seudónimo estable');
ok(DemandaArriendo::claveContacto(['celular_solicitante' => '+57 300 123 4567']) === DemandaArriendo::claveContacto(['celular_wsp' => '3001234567']), 'mismo celular con o sin indicativo = mismo contacto');

// Visita sin cotización previa del inmueble.
$ev2 = [
  ['id' => 'cot:1', 'tipo' => 'cotizacion_enviada', 'ts' => 100, 'detalle' => ['inmuebles' => ['A']]],
  ['id' => 'cal:9:visita', 'tipo' => 'visita_realizada', 'ts' => 200, 'detalle' => ['inmueble' => 'B']],
];
$c = DemandaArriendo::cotizacionAntesDeVisita($ev2);
ok($c['resultado'] === false && $c['visitas_sin_cotizacion_previa'][0]['inmueble'] === 'B', 'visita de un inmueble no cotizado antes: se señala');
ok(DemandaArriendo::cotizacionAntesDeVisita([])['resultado'] === null, 'sin visitas: null');

// --- Cita incumplida (pendiente después de la gracia) tampoco es visita
$inc = DemandaArriendo::eventosCita(['id' => 5, 'fecha_inicio' => '2026-12-01 09:00:00', 'fecha_fin' => '2026-12-01 10:00:00', 'creado_en' => '2026-11-28 09:00:00',
  'estado' => 'No', 'fue_trasladado' => 'Si'], $ahora);
ok(in_array('cita_incumplida', tipos($inc), true) && !in_array('visita_realizada', tipos($inc), true), 'cita pendiente vencida = incumplida, no visita');
ok(in_array('cita_reprogramada', tipos($inc), true), 'cita trasladada = reprogramada');

// --- Un traslado no duplica la oportunidad
$a = ['_ID' => 10, 'fecha' => (string) $ts('2026-05-01 09:00:00'), 'estado_comercial' => 'Trasladado', 'celular_solicitante' => '3105550000'];
$b = ['_ID' => 25, 'fecha' => (string) $ts('2026-05-03 09:00:00'), 'estado_comercial' => 'Entregado', 'celular_solicitante' => '573105550000'];
$otro = ['_ID' => 30, 'fecha' => (string) $ts('2026-05-03 09:00:00'), 'estado_comercial' => 'Nuevo', 'celular_solicitante' => '3200000000'];
$bq = DemandaArriendo::busquedas([$a, $b, $otro]);
ok($bq[25]['origen'] === 10 && $bq[10]['destino'] === 25 && $bq[25]['anterior'] === 10, 'la tarea trasladada y su reemplazo son la misma búsqueda');
ok($bq[30]['origen'] === 30, 'otro contacto es otra búsqueda');
$filasT = [];
foreach ([$a, $b, $otro] as $f) $filasT[] = $f + ['grupo' => DemandaArriendo::grupoEmbudo($f['estado_comercial']), 'conciliacion' => 'sin_entrega'];
ok(DemandaArriendo::resumen($filasT, $bq)['busquedas_unicas'] === 2, '3 tareas con un traslado = 2 búsquedas');
$tardia = ['_ID' => 99, 'fecha' => (string) $ts('2026-12-01 09:00:00'), 'estado_comercial' => 'Nuevo', 'celular_solicitante' => '3105550000'];
ok(DemandaArriendo::busquedas([$a, $tardia])[99]['origen'] === 99, 'una tarea muy posterior del mismo contacto es otra búsqueda');

// --- Tarea sin asesor
$sin = ['_ID' => 700, 'fecha' => (string) $ts('2026-12-10 09:00:00'), 'id_empleado' => '', 'estado' => 'Nuevo', 'estado_comercial' => 'Nuevo', 'tema_ayuda' => 'Arriendo'];
$evS = DemandaArriendo::cronologia($sin, ['ticket' => $sin] + $vacio, $ahora);
ok(!in_array('asignacion', tipos($evS), true), 'sin asesor no hay asignación inventada');
$flS = fila($sin + ['grupo' => 'en_gestion', 'conciliacion' => 'sin_entrega', 'vinculado' => 0], $evS, ['ticket' => $sin] + $vacio, null, $ahora);
ok($flS['responsable'] === null && $flS['hitos']['asignacion'] === null, 'responsable y asignación en null');
ok(in_array('Tarea abierta sin asesor', array_column($flS['revision_sugerida'], 'motivo'), true), 'se sugiere revisar la tarea sin asesor');
ok($flS['ultimo_contacto_efectivo'] === null && $flS['hitos']['primer_intento_humano'] === null, 'sin contacto: null, no cero');

// --- Llamada sin tarea
ok(DemandaArriendo::motivoLlamadaSinTarea('No') === 'No merecía tarea', 'llamada que no merecía tarea');
ok(DemandaArriendo::motivoLlamadaSinTarea('Si') === 'Merecía tarea y no se creó', 'llamada que merecía tarea y no la tiene');
ok(DemandaArriendo::motivoLlamadaSinTarea(null) === 'Sin dato', 'llamada sin dato');

// --- Historial: asignaciones, estados, respuestas automáticas separadas
$h = fn($txt, $emp = '77', $extra = []) => ['_ID' => 1, 'texto' => $txt, 'id_empleado' => $emp, 'nombre' => 'X', 'fecha' => (string) $ts('2026-11-02 12:00:00')] + $extra;
$creada = $ts('2026-11-02 09:00:00');
$asig = DemandaArriendo::tipoHistorial($h('Responsable comercial actualizado de "Ana" a "Luis". Motivo: vacaciones'), $creada);
ok($asig['tipo'] === 'asignacion' && $asig['de'] === 'Ana' && $asig['a'] === 'Luis' && $asig['con_motivo'] === true, 'reasignación con de, a y motivo (sin su texto)');
ok(DemandaArriendo::tipoHistorial($h('Estado comercial actualizado de "Nuevo" a "Postergado".'), $creada)['a'] === 'Postergado', 'cambio de estado');
ok(DemandaArriendo::tipoHistorial($h('Hola, ¿cómo va?', 'cliente'), $creada)['tipo'] === 'respuesta_efectiva', 'mensaje del cliente = respuesta efectiva');
ok(DemandaArriendo::tipoHistorial($h('Aviso', ''), $creada)['tipo'] === 'respuesta_automatica', 'sin funcionario = automática');
ok(DemandaArriendo::tipoHistorial(['texto' => 'Bienvenido', 'id_empleado' => '77', 'nombre' => 'X', 'fecha' => (string) ($creada + 20)], $creada)['tipo'] === 'respuesta_automatica', 'plantilla en el primer minuto = automática');
ok(DemandaArriendo::tipoHistorial($h('Le comparto opciones'), $creada)['tipo'] === 'intento_humano', 'mensaje del asesor = intento humano');
ok(DemandaArriendo::tipoHistorial($h('Cotización', '77', ['id_cotizacion_comercial' => '51']), $creada) === null, 'la cotización no se cuenta dos veces');
ok(DemandaArriendo::llamadaEfectiva('Contestó') === true && DemandaArriendo::llamadaEfectiva('No contestó') === false && DemandaArriendo::llamadaEfectiva('') === null, 'resultado de llamada');

// --- Pausas por Postergado y horas hábiles (domingos y festivos no cuentan)
$pz = DemandaArriendo::pausas([
  ['tipo' => 'cambio_estado', 'ts' => 1000, 'detalle' => ['de' => 'Nuevo', 'a' => 'Postergado']],
  ['tipo' => 'reactivacion', 'ts' => 5000, 'detalle' => ['de' => 'Postergado', 'a' => 'Nuevo']],
], 9000);
ok($pz === [[1000, 5000]], 'pausa desde Postergado hasta la reactivación');
ok(DemandaArriendo::horasHabiles($ts('2026-12-12 10:00:00'), $ts('2026-12-14 10:00:00')) === 24.0, 'sábado a lunes: el domingo no cuenta');
ok(DemandaArriendo::horasHabiles($ts('2026-12-07 10:00:00'), $ts('2026-12-09 10:00:00')) === 24.0, 'el festivo del 8 de diciembre no cuenta');
ok(DemandaArriendo::horasHabiles($ts('2026-12-14 08:00:00'), $ts('2026-12-14 18:00:00'), [[$ts('2026-12-14 10:00:00'), $ts('2026-12-14 12:00:00')]]) === 8.0, 'se descuenta la pausa');
ok(DemandaArriendo::horasHabiles(null, $ahora) === null, 'sin inicio: null');

// --- Tramos y estadísticas: los faltantes no son cero
$hitos = ['tarea_creada' => $ts('2026-12-14 08:00:00'), 'primer_intento_humano' => $ts('2026-12-14 12:00:00'), 'primera_respuesta_efectiva' => null,
  'primera_cotizacion' => $ts('2026-12-13 08:00:00')];
$d = DemandaArriendo::duracionesTarea($hitos, [], true, $ahora);
ok($d['primer_intento']['horas'] === 4.0, 'tramo de primer intento en horas hábiles');
ok($d['primera_respuesta']['horas'] === null && $d['primera_respuesta']['pendiente'] === true, 'sin respuesta: pendiente, no cero');
ok($d['cotizacion']['inconsistente'] === true && $d['cotizacion']['horas'] === null, 'cotización anterior a la tarea: inconsistente, no cero');
ok(!isset($d['decision']), 'tramo sin inicio no aplica');
$est = DemandaArriendo::estadisticaTramo([['tramos' => $d], ['tramos' => DemandaArriendo::duracionesTarea(array_merge($hitos, ['primera_respuesta_efectiva' => $ts('2026-12-14 09:00:00')]), [], false, $ahora)]], 'primera_respuesta', 2.0);
ok($est['aplican'] === 2 && $est['con_dato'] === 1 && $est['sin_respuesta_abiertas'] === 1 && $est['mediana_horas'] === 1.0, 'mediana solo con datos reales; la abierta queda sin respuesta');
ok($est['cobertura'] === 50.0, 'cobertura 50 %');
ok(DemandaArriendo::percentil([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 0.9) === 9.1 && DemandaArriendo::percentil([], 0.5) === null, 'percentil 90 interpolado; sin datos null');

// --- Causa de cierre
ok(DemandaArriendo::causaCierre('Presupuesto del cliente insuficiente') === ['causa' => 'falta_oferta', 'subcausa' => 'precio'], 'falta de oferta por precio');
ok(DemandaArriendo::causaCierre('Fuera de la zona o del servicio')['subcausa'] === 'zona', 'falta de oferta por zona');
ok(DemandaArriendo::causaCierre('El cliente ya encontró inmueble por su cuenta')['causa'] === 'competencia', 'competencia');
ok(DemandaArriendo::causaCierre('')['causa'] === 'sin_determinar' && DemandaArriendo::causaCierre('Otro')['causa'] === 'sin_determinar', 'sin respaldo: sin determinar');

// --- Acceso por rol
ok(DemandaArriendo::validarAlcance('anonimo', '', [], null)['http'] === 401, 'sin token ni sesión: 401');
ok(DemandaArriendo::validarAlcance('token', 'consultor', [], null)['http'] === 400, 'consultor sin id_empleado: 400');
ok(DemandaArriendo::validarAlcance('token', 'consultor', ['7', '8'], null)['http'] === 400, 'consultor con dos asesores: 400');
ok(DemandaArriendo::validarAlcance('token', 'equipo', ['7', '8'], null)['ids'] === ['7', '8'], 'equipo con su lista');
ok(DemandaArriendo::validarAlcance('token', '', [], null)['rol'] === 'gerencia', 'token sin rol = gerencia');
$s = DemandaArriendo::validarAlcance('sesion', '', ['99'], ['perfil' => ['id_empleado' => '7'], 'permisos' => ['admin' => false]]);
ok($s['ids'] === ['7'] && $s['forzado'] === true, 'sesión de consultor: solo sus tareas aunque pida otro');
ok(DemandaArriendo::validarAlcance('sesion', '', [], null)['http'] === 401, 'sesión vencida: 401');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
