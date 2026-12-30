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

// ======================================================================
// Validaciones de calidad (19/12/2026)
// ======================================================================

// --- 3 y 4. Una visita no es respuesta efectiva; hora real, inferida y desconocida
$tv = ['_ID' => 800, 'fecha' => (string) $ts('2026-10-01 09:00:00'), 'id_empleado' => '77', 'estado' => 'En proceso', 'estado_comercial' => 'Mostrando', 'id_llamada' => '41'];
$xv = ['ticket' => $tv] + $vacio;
$xv['citas'] = [['id' => 401, 'fecha_inicio' => '2026-10-04 15:00:00', 'fecha_fin' => '2026-10-04 16:00:00', 'creado_en' => '2026-10-02 10:00:00',
  'estado' => 'Si', 'fue_trasladado' => 'No', 'meta_json' => '{"tipo":"cita"}', 'id_empleado' => '77', 'con_observacion' => 0]];
$xv['llamadas'] = [
  41 => ['_ID' => 41, 'fecha' => (string) $ts('2026-09-30 17:00:00'), 'medio' => 'Llamada', 'id_empleado' => '77'],
  12 => ['_ID' => 12, 'fecha' => (string) $ts('2026-03-02 10:00:00'), 'medio' => 'Llamada', 'id_empleado' => '77'],
  55 => ['_ID' => 55, 'fecha' => (string) $ts('2026-10-10 10:00:00'), 'medio' => 'Llamada', 'id_empleado' => '77'],
];
$evv = DemandaArriendo::cronologia($tv, $xv, $ahora);
$hd = DemandaArriendo::hitosDetalle($evv);
ok($hd['primera_respuesta_efectiva']['estado'] === 'sin_evento', 'una visita no cuenta como respuesta efectiva');
ok($hd['primer_contacto_efectivo']['tipo_evento'] === 'visita_realizada', 'la visita sí es contacto efectivo (hito aparte)');
ok($hd['primera_visita']['tipo_hora'] === 'inferida' && $hd['primera_visita']['evidencia'] === 'solo_estado', 'visita: hora programada (inferida) y evidencia solo_estado');
ok($hd['solicitud']['evento'] === 'll:41' && $hd['solicitud']['tipo_hora'] === 'real', 'la solicitud es la llamada de origen');
$rel = array_column(array_map(fn($e) => ['id' => $e['id'], 'r' => $e['detalle']['relacion'] ?? null], array_filter($evv, fn($e) => $e['tipo'] === 'llamada_recibida')), 'r', 'id');
ok($rel['ll:12'] === 'anterior' && $rel['ll:55'] === 'posterior' && $rel['ll:41'] === 'origen', 'llamada de otra búsqueda = anterior; después = posterior');
$durV = DemandaArriendo::duracionesTarea(array_map(fn($h) => $h['ts'], $hd), [], true, $ahora, $hd);
ok($durV['asignacion']['horas'] !== null && $durV['asignacion']['horas'] < 24, 'la asignación se mide desde la llamada de origen, no desde la de marzo');
ok($durV['visita']['hora_inferida'] === true, 'el tramo de visita queda marcado con hora inferida');
$relSolo = DemandaArriendo::relacionLlamadas([['_ID' => 9, 'fecha' => (string) $ts('2026-01-05 10:00:00')]], '9', $ts('2026-10-01 09:00:00'));
ok($relSolo[9] === 'anterior', 'id_llamada de hace meses no es la solicitud (búsqueda anterior o fecha migrada)');

// Sin llamada de origen: solicitud inferida y el tramo de asignación no se mide (no da cero).
$hdS = DemandaArriendo::hitosDetalle(DemandaArriendo::cronologia($sin, ['ticket' => $sin] + $vacio, $ahora));
ok($hdS['solicitud']['tipo_hora'] === 'inferida' && $hdS['solicitud']['evidencia'] === 'indirecta', 'solicitud sin llamada: inferida de la creación');
ok(!isset(DemandaArriendo::duracionesTarea(array_map(fn($h) => $h['ts'], $hdS), [], true, $ahora, $hdS)['asignacion']), 'sin llamada no se mide la asignación');

// Hecho sin fecha: no es pendiente ni cero.
$xd = ['ticket' => $t] + $vacio;
$xd['estudios'] = [['tid' => 900, 'eid' => 21, 'e_fecha' => (string) $ts('2026-11-06 10:00:00'), 'e_respuesta' => null, 'e_estado' => 'Aprobado', 'cid' => null, 'entregado' => 0]];
$hdD = DemandaArriendo::hitosDetalle(DemandaArriendo::cronologia($t, $xd, $ahora));
ok($hdD['primera_decision']['estado'] === 'sin_fecha' && $hdD['primera_decision']['ts'] === null, 'decisión registrada sin fecha: sin_fecha, fecha null');
$durD = DemandaArriendo::duracionesTarea(array_map(fn($h) => $h['ts'], $hdD), [], true, $ahora, $hdD);
ok($durD['decision']['sin_fecha'] === true && $durD['decision']['pendiente'] === false, 'tramo con hecho sin fecha: sin_fecha, no pendiente');
$estD = DemandaArriendo::estadisticaTramo([['tramos' => $durD]], 'decision', null);
ok($estD['ocurrio_sin_fecha'] === 1 && $estD['con_dato'] === 0 && $estD['mediana_horas'] === null, 'la estadística separa los casos sin fecha');
ok(DemandaArriendo::soloFecha($ts('2026-11-06 00:00:00')) && !DemandaArriendo::soloFecha($ts('2026-11-06 10:00:00')), 'precisión de día cuando solo hay fecha');

// Evidencia de cotización.
ok(DemandaArriendo::evidenciaEvento(['tipo' => 'cotizacion_enviada', 'detalle' => ['evidencia' => 'documento_de_cotizacion']]) === 'directa', 'cotización con documento: directa');
ok(DemandaArriendo::evidenciaEvento(['tipo' => 'cotizacion_enviada', 'detalle' => ['evidencia' => 'registro']]) === 'indirecta', 'cotización solo registrada: indirecta');
$cov = DemandaArriendo::coberturaHitos([['hitos' => ['primera_visita' => ['estado' => 'con_fecha', 'tipo_hora' => 'inferida', 'evidencia' => 'solo_estado']]],
  ['hitos' => ['primera_visita' => ['estado' => 'sin_evento', 'tipo_hora' => null, 'evidencia' => null]]]]);
ok($cov['primera_visita']['con_fecha'] === 1 && $cov['primera_visita']['sin_evento'] === 1 && $cov['primera_visita']['hora_inferida'] === 1, 'cobertura de hitos por estado y hora');

// --- 2. Causa declarada, inferida y desconocida; regla del agregado
ok(MotivosEstudio::tipoCierreTarea('No se encontró inmueble para su presupuesto') === 'inferida', 'el motivo del último mensaje es inferido');
ok(MotivosEstudio::tipoCierreTarea('Cerrada sin motivo registrado') === 'desconocida' && MotivosEstudio::tipoCierreTarea('Sigue abierta') === 'abierta', 'sin motivo = desconocida; abierta no es causa');
ok(MotivosEstudio::submotivoCierre('Después de ofrecer varios inmuebles y recomendar subir el presupuesto') === 'presupuesto', 'submotivo presupuesto');
ok(MotivosEstudio::submotivoCierre('Por ahora no hay disponibilidad de inmuebles') === 'disponibilidad', 'submotivo disponibilidad');
$inf = ['etapa' => 'sin_estudio', 'categoria' => 'No se encontró inmueble para su presupuesto', 'submotivo' => 'presupuesto', 'tipo' => 'inferida',
  'evidencia' => ['evento' => 'h:77', 'campo' => 'historial.respuesta (último mensaje)']];
$c1 = DemandaArriendo::causaTarea('', $inf);
ok($c1['tipo'] === 'inferida' && $c1['causa'] === 'falta_oferta' && $c1['subcausa'] === 'precio' && $c1['evidencia'] === 'h:77', 'causa inferida con etapa, submotivo y evidencia');
ok($c1['inferida']['requiere_revision'] === true && $c1['declarada'] === null, 'la inferida pide revisión humana');
$c2 = DemandaArriendo::causaTarea('Sin respuesta del cliente', $inf);
ok($c2['tipo'] === 'declarada' && $c2['causa'] === 'sin_respuesta' && $c2['inferida']['causa'] === 'falta_oferta', 'la declarada manda y la inferida se conserva para comparar');
ok(DemandaArriendo::causaTarea(null, ['etapa' => 'sin_estudio', 'categoria' => 'Cerrada sin motivo registrado', 'tipo' => 'desconocida'])['tipo'] === 'desconocida', 'sin respaldo: desconocida');
ok(DemandaArriendo::causaDeCategoria('Desistido: no hubo acuerdo económico') === ['rechazo_oferta', 'precio'], 'desistimiento del estudio por precio');
$uni = DemandaArriendo::universos([
  ['estudios' => 0, 'aprobado' => 0, 'colocada' => 0, 'motivo_embudo' => $inf, 'cerrada' => true, 'causa' => $c1],
  ['estudios' => 1, 'aprobado' => 0, 'colocada' => 0, 'motivo_embudo' => ['etapa' => 'sin_aprobado', 'categoria' => 'Esperando respuesta de la aseguradora', 'tipo' => 'abierta'], 'cerrada' => false],
  ['estudios' => 1, 'aprobado' => 1, 'colocada' => 1, 'motivo_embudo' => null, 'cerrada' => true, 'causa' => DemandaArriendo::causaTarea('Negocio realizado', null)],
]);
ok($uni['embudo']['motivos_embudo']['sin_estudio']['cuadra'] && $uni['embudo']['motivos_embudo']['sin_aprobado']['cuadra'] && $uni['embudo']['motivos_embudo']['sin_colocar']['cuadra'], 'cada etapa del agregado cuadra con el embudo');
ok($uni['cierres']['tareas_cerradas'] === 2 && $uni['cierres']['por_tipo'] === ['declarada' => 1, 'inferida' => 1, 'desconocida' => 0], 'los cierres son otro universo, separados por tipo');

// Conciliado por asesor y empresa.
$fa = [];
foreach ([['1', 'en_gestion'], ['1', 'entregada'], ['2', 'perdida'], ['', 'en_gestion']] as $i => [$e, $g]) {
  $fa[] = ['_ID' => 10 + $i, 'id_empleado' => $e, 'grupo' => $g, 'conciliacion' => $g === 'entregada' ? 'coincide' : 'sin_entrega',
    'cerrada' => $g !== 'en_gestion', 'causa' => $g !== 'en_gestion' ? $c1 : null];
}
$conc = DemandaArriendo::conciliarPorAsesor($fa, [], ['1' => 'Ana']);
ok($conc['cuadra'] === true && $conc['empresa']['tareas'] === 4 && count($conc['asesores']) === 3, 'asesores (y sin asignar) suman la empresa');
ok($conc['asesores'][0]['nombre'] === 'Ana' && $conc['empresa']['causas']['inferida'] === 2, 'conciliado con nombres y causas');

// --- 1. Demanda: pedido frente a consultado y ofrecido; tope frente a cotizado; extracción del texto
ok(DemandaArriendo::extraerCanon('Cliente con presupuesto de $1.500.000 para apto') === ['valor' => 1500000, 'confianza' => 'media'], 'canon con palabra clave');
ok(DemandaArriendo::extraerCanon('Busca algo hasta 2,5 millones') === ['valor' => 2500000, 'confianza' => 'media'], 'canon en millones');
ok(DemandaArriendo::extraerCanon('Llamar al 3001234567 en la tarde') === null, 'un teléfono no es canon');
ok(DemandaArriendo::extraerCanon('Paga $ 1.800.000 más administración')['confianza'] === 'media', 'pagar + monto');
ok(DemandaArriendo::extraerCanon('Apto de 3 alcobas, $ 900.000')['confianza'] === 'baja', 'monto suelto: confianza baja');
ok(DemandaArriendo::extraerAdministracion('1.500.000 con administración incluida')['valor'] === true, 'administración incluida');
ok(DemandaArriendo::extraerAdministracion('2 millones más administración')['valor'] === false, 'administración aparte');
ok(DemandaArriendo::extraerAdministracion('busca apartamento') === null, 'sin mención: null');
$cat = ['Manga', 'Crespo', 'Centro', 'El Bosque'];
$bx = DemandaArriendo::extraerBarrios('Busca en el barrio Manga o cerca de Crespo, no centro', $cat);
ok(in_array('Manga', array_column($bx, 'valor'), true) && in_array('Crespo', array_column($bx, 'valor'), true), 'barrios del catálogo en el texto');
$conf = array_column($bx, 'confianza', 'valor');
ok($conf['Manga'] === 'media' && $conf['Centro'] === 'baja', 'nombre genérico: confianza baja');
$tq = ['_ID' => 950, 'barrio' => 'Bocagrande', 'id_inmueble' => '70001', 'presupuesto' => '45', 'precio' => '',
  '_texto_descripcion' => 'Cliente busca en el sector Manga, presupuesto hasta 2 millones con administración incluida. Tel 3001234567', '_texto_asunto' => ''];
$evq = [['id' => 'cot:1', 'tipo' => 'cotizacion_enviada', 'ts' => 1, 'detalle' => ['inmuebles' => ['70002', '70003']]]];
$inmq = ['70002' => ['barrio' => 'Crespo', 'precio_arriendo' => '1.900.000', 'precio_admin' => '250000'], '70003' => ['barrio' => 'Manga', 'precio_arriendo' => '2200000', 'precio_admin' => '']];
$dq = DemandaArriendo::demanda($tq, ['_ID' => 41, 'presupuesto' => '2000000', 'fecha' => (string) $ts('2026-10-01 09:00:00')], $evq, $inmq, $cat, $ts('2026-10-01 10:00:00'));
ok($dq['barrios'] === [] && $dq['barrio_inmueble_consultado'] === 'Bocagrande' && $dq['inmueble_consultado'] === '70001', 'el barrio del inmueble consultado no es barrio pedido');
ok($dq['barrios_ofrecidos'] === ['Crespo', 'Manga'], 'barrios ofrecidos = los de los inmuebles cotizados');
ok($dq['canon_tope'] === 2000000 && $dq['canon_tope_fuente'] === 'llamadas.presupuesto', 'tope del cliente desde la llamada si el de la tarea no sirve');
ok($dq['canon_cotizado']['minimo'] === 1900000 && $dq['canon_cotizado']['maximo'] === 2200000 && $dq['canon_cotizado']['administracion_minima'] === 250000, 'canon cotizado aparte del tope');
ok($dq['canon_incluye_administracion'] === null, 'administración declarada: null (solo extraída)');
$campos = array_column($dq['extraidos_de_texto'], 'valor', 'campo');
ok(($campos['canon_tope'] ?? null) === 2000000 && ($campos['canon_incluye_administracion'] ?? null) === true && ($campos['barrio_pedido'] ?? null) === 'Manga', 'extraídos: canon, administración y barrio pedido');
$ex = $dq['extraidos_de_texto'][0];
ok($ex['fuente'] === 'tickets.descripcion' && $ex['evento'] === 'tk:950:creada' && $ex['requiere_revision'] === true && $ex['fecha'] !== null, 'cada extraído con fuente, fecha, evento y revisión humana');
ok(strpos(json_encode($dq, JSON_UNESCAPED_UNICODE), '3001234567') === false && strpos(json_encode($dq, JSON_UNESCAPED_UNICODE), 'Cliente busca') === false, 'no se devuelve el texto ni el teléfono');
// --- Urgencia: un Si por defecto del formulario no es urgencia
$DA = 'DemandaArriendo';
ok($DA::mudanzaInmediata('Si', $ts('2026-10-01 09:00:00')) === [null, 'valor_por_defecto_del_formulario'], 'Si antes de 2027: no prueba urgencia');
ok($DA::mudanzaInmediata('Si', $ts('2027-01-02 09:00:00')) === [true, 'declarada'], 'Si desde 2027: urgencia declarada');
ok($DA::mudanzaInmediata('No', $ts('2026-10-01 09:00:00')) === [false, 'declarada'], 'No siempre lo dijo el cliente');
ok($DA::mudanzaInmediata('Por confirmar', $ts('2027-01-02 09:00:00')) === [null, 'por_confirmar'] && $DA::mudanzaInmediata('', null) === [null, null], 'por confirmar y sin dato: null');

// --- Precio de compra aparte del canon
$dv = $DA::demanda(['_ID' => 952, 'tema_ayuda' => 'Venta', 'presupuesto' => '350000000', 'presupuesto_minimo' => '250000000'], null, [], [], [], null, 'Venta');
ok($dv['precio_compra_maximo'] === 350000000 && $dv['precio_compra_minimo'] === 250000000, 'venta: rango de compra en sus propios campos');
ok($dq['precio_compra_maximo'] === null && $dq['precio_compra_minimo'] === null, 'arriendo: sin precio de compra');

// --- ¿Tiene presupuesto? Sí, No y desconocido no son lo mismo, y quién lo registró
$pr = fn(array $t, ?array $l, string $dia = '2026-12-10', string $tema = 'Arriendo') => $DA::demanda($t + ['_ID' => 960], $l === null ? null : $l + ['_ID' => 61, 'fecha' => (string) $ts($dia . ' 09:00:00'), 'cct_author_id' => '18'], [], [], [], $ts($dia . ' 10:00:00'), $tema);
$p1 = $pr(['presupuesto' => '1500000', 'incluye_administracion' => 'Si', 'tiene_presupuesto' => 'Si'], ['presupuesto' => '1500000', 'tiene_presupuesto' => 'Si']);
ok($p1['tiene_presupuesto'] === true && $p1['presupuesto_faltante'] === null && $p1['canon_tope'] === 1500000 && $p1['canon_incluye_administracion'] === true, 'arriendo: valor y administración llegan iguales');
ok($p1['registro_presupuesto']['id_empleado'] === 18 && $p1['registro_presupuesto']['conciliado'] === true && $p1['presupuesto_llamada_tarea'] === 'igual', 'quien lo registró es quien tomó la llamada');
$p2 = $pr(['tiene_presupuesto' => 'No'], ['tiene_presupuesto' => 'No']);
ok($p2['tiene_presupuesto'] === false && $p2['presupuesto_faltante'] === 'no' && $p2['canon_tope'] === null, 'No es una respuesta');
$p3 = $pr([], ['_texto_descripcion' => "Busca en Manga\n" . $DA::NOTA_SIN_PRESUPUESTO]);
ok($p3['tiene_presupuesto'] === false && $p3['tiene_presupuesto_fuente'] === 'llamadas.nota_del_formulario' && $p3['presupuesto_llamada_tarea'] === 'solo_llamada', 'la nota del formulario vale como No en lo anterior al campo');
ok($pr([], ['_texto_descripcion' => 'No tiene presupuesto definido todavía'])['tiene_presupuesto'] === null, 'otro texto no se interpreta');
ok($pr([], [], '2026-10-01')['presupuesto_faltante'] === 'sin_registro_historico' && $pr([], [])['presupuesto_faltante'] === 'sin_respuesta', 'sin dato: antes no se preguntaba; ahora falta la respuesta');
ok($pr(['tiene_presupuesto' => 'Si'], null)['presupuesto_faltante'] === 'si_sin_monto' && $pr(['presupuesto' => '45'], null)['presupuesto_faltante'] === 'valor_descartado', 'Sí sin monto y valor imposible van aparte');
$p4 = $pr(['presupuesto' => '1800000'], ['tiene_presupuesto' => 'No']);
ok($p4['tiene_presupuesto'] === true && $p4['presupuesto_llamada_tarea'] === 'distinto' && $p4['registro_presupuesto']['conciliado'] === false, 'lo definió después: vale el valor y no se le carga a quien tomó la llamada');
$p5 = $pr(['presupuesto' => '340000000', 'presupuesto_minimo' => '250000000'], null, '2026-12-10', 'Venta');
ok($p5['precio_compra_maximo'] === 340000000 && $p5['precio_compra_minimo'] === 250000000 && $p5['registro_presupuesto'] === null, 'venta en pesos; sin llamada no se inventa quién lo registró');
$p6 = DemandaRequisitos::aplicar($p1, ['presupuesto' => ['estado' => 'confirmado', 'valor' => ['min' => null, 'max' => 2000000, 'administracion' => 'No'], 'ts' => $ts('2026-12-20 09:00:00')]], $ts('2026-12-10 10:00:00'), 'Arriendo');
ok($p6['canon_tope'] === 2000000 && $p6['tiene_presupuesto'] === true && $p6['registro_presupuesto']['conciliado'] === false, 'cambiado en la ficha: manda la ficha');

// --- ¿Busca lo mismo del anuncio?
$an = ['id_inmueble' => '70001', 'barrio' => 'Crespo', 'tipo_inmueble' => 'Casa'];
$a1 = $pr($an + ['busca_como_anuncio' => 'Si', 'barrios_pedidos' => 'Crespo'], null);
ok($a1['tipo_inmueble'] === 'Casa' && $a1['barrios_pedidos'] === ['Crespo'] && $a1['origen_busqueda'] === 'anuncio', 'confirmado por el cliente: tipo y barrio del anuncio cuentan');
ok($pr($an + ['busca_como_anuncio' => 'No'], null)['tipo_inmueble'] === null && $pr($an, null)['busca_como_anuncio'] === null, 'sin confirmarlo siguen siendo solo del anuncio');

// --- Envío real de la cotización
$en = fn(array $c) => $DA::envioCotizacion($c);
$e1 = $en(['envio_correo' => 'Si', 'envio_whatsapp' => 'No', '_cola' => ['correo' => ['status' => 'sent', 'sent_at' => '2026-12-05 10:00:00']]]);
ok($e1['envio']['correo']['estado'] === 'enviado' && substr($e1['envio']['correo']['fecha'], 0, 16) === '2026-12-05T10:00' && $e1['envio']['whatsapp']['estado'] === 'no_enviado' && $e1['envio_confirmado'] === true, 'salió por correo, no por WhatsApp');
ok($en(['envio_correo' => 'No', '_cola' => ['whatsapp' => ['status' => 'failed', 'sent_at' => null]]])['envio_confirmado'] === false, 'falló en los dos canales: no enviada');
ok($en(['_cola' => ['whatsapp' => ['status' => 'pending', 'sent_at' => null]]])['envio_confirmado'] === null, 'en cola: todavía no se sabe');
ok($en([])['envio_confirmado'] === null && $en([])['envio']['correo']['estado'] === null, 'sin registro del envío: null, no enviada por suposición');
$dd = DemandaArriendo::demanda(['_ID' => 951, 'presupuesto' => '45'], null, [], [], [], null);
ok($dd['canon_tope'] === null && $dd['canon_tope_descartado']['valor'] === 45, 'un presupuesto fuera de rango se descarta y se informa');

// --- Acceso por rol
ok(DemandaArriendo::validarAlcance('anonimo', '', [], null)['http'] === 401, 'sin token ni sesión: 401');
ok(DemandaArriendo::validarAlcance('token', 'consultor', [], null)['http'] === 400, 'consultor sin id_empleado: 400');
ok(DemandaArriendo::validarAlcance('token', 'consultor', ['7', '8'], null)['http'] === 400, 'consultor con dos asesores: 400');
ok(DemandaArriendo::validarAlcance('token', 'equipo', ['7', '8'], null)['ids'] === ['7', '8'], 'equipo con su lista');
ok(DemandaArriendo::validarAlcance('token', '', [], null)['rol'] === 'gerencia', 'token sin rol = gerencia');
$s = DemandaArriendo::validarAlcance('sesion', '', ['99'], ['perfil' => ['id_empleado' => '7'], 'permisos' => ['admin' => false]]);
ok($s['ids'] === ['7'] && $s['forzado'] === true, 'sesión de consultor: solo sus tareas aunque pida otro');
ok(DemandaArriendo::validarAlcance('sesion', '', [], null)['http'] === 401, 'sesión vencida: 401');

require_once __DIR__ . '/../helpers.php';
// --- Un solo extremo del rango de meses: el corte y el total hablan de lo mismo
$rango = function (array $q) {
  $_GET = $q + ['year' => '2026'];
  $m = new ReflectionMethod('DemandaArriendo', 'filtros');
  $m->setAccessible(true);
  $f = $m->invoke(null, mysqli_init(), ['ids' => [], 'rol' => 'gerencia']);
  $_GET = [];
  return [$f['month'], $f['month_from'], $f['month_to']];
};
ok($rango(['month_to' => '11']) === [null, 1, 11] && $rango(['month_from' => '3']) === [null, 3, 12] && $rango(['month' => '5', 'month_to' => '11']) === [5, null, 11] && $rango([]) === [null, null, null], 'con un solo mes del rango, el otro es el del año');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
