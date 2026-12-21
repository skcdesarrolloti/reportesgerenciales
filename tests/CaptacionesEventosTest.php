<?php
// php tests/CaptacionesEventosTest.php — eventos de captación, publicación y colocación (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../CaptacionesEventos.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$CE = 'CaptacionesEventos';
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$h = fn($tipo, $id, $f, $x = []) => $x + ['tipo' => $tipo, 'id' => $id, 'ts' => $f === null ? null : $ts($f), 'fuente' => strpos($id, ':d') ? 'despublicaciones' : (strpos($id, ':i') ? 'ficha' : 'historial'), 'modificado' => null];
$actual = ['barrio' => 'Manga', 'clave' => 'manga', 'tipo' => 'Apartamento', 'estrato' => '5', 'canon' => 2386000, 'precio_venta' => null, 'administracion' => null, 'estado' => 'Publico',
  'publico' => true, 'ocupado' => false, 'modificada' => $ts('2027-01-20 10:00:00')];
$inm = fn(array $hechos, array $x = []) => $x + ['codigo' => '100', 'ref' => OfertaCobertura::ref('100'), 'modalidad' => 'arriendo', 'procedencia' => 'Llamada', 'responsable' => '7',
  'hechos' => $hechos, 'contratos' => [], 'intervalos' => [], 'tareas' => [], 'actual' => $actual];
$ver = fn(array $ev) => array_map(fn($e) => $e['tipo'] . ($e['condicion'] ? ':' . $e['condicion'] : '') . '@' . substr($e['id_ciclo'], -1), $ev);

// --- Historia completa: captación, publicación, colocación, retiro y regreso
$hist = [$h('captada', 'cap:i1', '2026-12-22 09:00:00'), $h('publicacion', 'pub:h1', '2026-12-28 10:00:00'), $h('publicacion', 'pub:h2', '2027-01-05 10:00:00'),
  $h('colocada', 'col:c9', '2027-01-20 09:00:00', ['operacion' => 'arriendo', 'canon' => 2300000]), $h('retirada', 'ret:h3', '2027-01-20 11:00:00', ['motivo' => 'Arrendado']),
  $h('publicacion', 'pub:h4', '2028-02-01 10:00:00')];
$ev = $CE::deInmueble($inm($hist));
ok($ver($ev) === ['captada:nuevo@1', 'publicada:nuevo@1', 'publicada:republicado@1', 'colocada@1', 'retirada@1', 'reactivada:reactivado@2'], 'historia: nueva, republicada, colocada, retirada y reactivada en otro ciclo');
ok($ev[5]['id_captacion'] === 'cap:i1' && count(array_filter($ev, fn($e) => $e['tipo'] === 'captada')) === 1, 'tras el retiro se conserva una sola captación histórica');
ok($ev[4]['id_publicacion'] === 'pub:h2', 'el retiro señala la publicación que cierra');
ok($CE::deInmueble($inm($hist)) === $ev, 'repetir la consulta da los mismos eventos y versiones');

// --- Captada sin anuncio
$e = $CE::deInmueble($inm([$h('captada', 'cap:i1', '2026-12-22 09:00:00')]));
$c = $CE::control($e);
ok($c['por_tipo']['captada'] === 1 && $c['por_tipo']['publicada'] === 0 && $c['captadas_sin_publicacion_en_el_filtro'] === 1, 'captación sin anuncio: una captada, cero publicadas');

// --- Recaptación y anulación
$e = $CE::deInmueble($inm([$h('captada', 'cap:i1', '2024-01-01 09:00:00'), $h('publicacion', 'pub:h1', '2024-01-02 09:00:00'), $h('retirada', 'ret:h2', '2024-06-01 09:00:00'),
  $h('captada', 'cap:r5', '2026-01-10 09:00:00', ['recaptacion' => true]), $h('publicacion', 'pub:h6', '2026-01-12 09:00:00')]));
ok($ver($e) === ['captada:nuevo@1', 'publicada:nuevo@1', 'retirada@1', 'captada:recaptado@2', 'reactivada:reactivado@2'], 'recaptación: ciclo nuevo, y su publicación no abre otro');
ok($ver($CE::deInmueble($inm([$h('anulada', 'anu:h1', '2026-12-04 09:00:00')]))) === ['anulada@1'], 'código adelantado eliminado: anulada');

// --- El mismo hecho en dos tablas cuenta una vez
$e = $CE::deInmueble($inm([$h('publicacion', 'pub:h1', '2026-12-28 10:00:00'), $h('publicacion', 'pub:i1:1', '2026-12-28 10:00:02'),
  $h('retirada', 'ret:h3', '2027-01-20 11:00:00'), $h('retirada', 'ret:d8', '2027-01-20 11:00:03', ['motivo' => 'Arrendado'])]));
ok(array_column($e, 'id_evento') === ['pub:h1', 'ret:h3'] && $e[1]['motivo'] === 'Arrendado', 'dos registros del mismo hecho son un evento, con el motivo de ambos');
$o = $CE::ordenarCaptaciones([$h('captada', 'cap:i1', '2026-12-22 09:00:00'), $h('captada', 'cap:h7', '2026-12-29 09:00:00', ['ticket' => '55'])]);
ok(count($o) === 1 && $o[0]['id'] === 'cap:i1' && $o[0]['ticket'] === '55', 'la nota Captacion del historial aporta la tarea, no otra captación');

// --- Versión: una corrección conserva el id y cambia la versión
$b = $CE::deInmueble($inm([$h('captada', 'cap:i1', '2026-12-23 09:00:00')]));
ok($b[0]['id_evento'] === 'cap:i1' && $b[0]['version'] !== $ev[0]['version'], 'corregir la fecha cambia la versión, no el identificador');
ok($CE::control($ev)['huella'] === $CE::control(array_reverse($ev))['huella'] && $CE::control($ev)['huella'] !== $CE::control($b)['huella'], 'la huella no depende del orden y detecta cambios');
ok(isset($CE::control($ev)['por_semana']['2026-12-21']) && $CE::control($ev)['por_semana']['2026-12-21']['captada'] === 1, 'conteo por semana de Bogotá (lunes 21 de diciembre)');

// --- Cursor estable
usort($ev, fn($a, $b) => [$a['ts'], $a['id_evento']] <=> [$b['ts'], $b['id_evento']]);
$vistos = []; $cur = ''; $vueltas = 0;
do { $p = $CE::pagina($ev, $cur, 2); array_push($vistos, ...array_column($p['filas'], 'id_evento')); $cur = (string) $p['paginacion']['siguiente_cursor']; } while ($cur !== '' && ++$vueltas < 9);
ok($vistos === array_column($ev, 'id_evento') && $vueltas === 2, 'el cursor recorre todo sin repetir');

// --- Origen: la tarea de captación, su precaptación y su canal; Mercadeo pendiente
$i = $inm($hist, ['tareas' => [
  ['id' => 50, 'canal' => 'Aviso', 'creada' => $ts('2026-12-20 09:00:00'), 'fuente' => 'cct', 'precaptaciones' => [901]],
  ['id' => 60, 'canal' => 'Web', 'creada' => $ts('2027-06-01 09:00:00'), 'fuente' => 'tarea', 'precaptaciones' => []]]]);
$o = $CE::origen($i, $CE::deInmueble($i)[0]);
ok($o['id_ticket_captacion'] === 50 && $o['id_precaptacion'] === 901 && $o['canal'] === 'Aviso', 'origen: la tarea anterior a la captación, no una posterior');
ok($o['atribucion'] === 'pendiente' && $o['solicitud_mercadeo'] === null, 'sin vínculo de Mercadeo: atribución pendiente');
$o = $CE::origen($inm($hist), $ev[0]);
ok($o['id_ticket_captacion'] === null && $o['canal_fuente'] === 'procedencia_de_la_ficha', 'sin tarea: null, y el canal de la ficha');

// --- Salida: valores del evento separados de los actuales, sin código ni personas
$s = $CE::salida($CE::deInmueble($inm($hist))[3] + ['_inmueble' => $inm($hist)], ['manga' => [1]]);
ok($s['al_evento']['canon'] === 2300000 && $s['actual']['canon'] === 2386000, 'canon del contrato y canon actual por separado');
ok($s['fecha'] === '2027-01-20T09:00:00-05:00' && $s['actual']['barrio_ids'] === [1], 'fecha con zona y barrio identificado');
ok(strpos(json_encode($s), '"100"') === false && !array_key_exists('codigo', $s), 'no sale el código comercial');
$s = $CE::salida($ev[0] + ['_inmueble' => $inm($hist)], []);
ok($s['al_evento']['canon'] === null && $s['al_evento']['ficha_modificada_despues'] === true, 'canon al captar: no registrado, y avisa que la ficha cambió');

ok(DemandaArriendo::iso($CE::fecha('1665619200')) === '2022-10-13T00:00:00-05:00' && $CE::fecha('1665619201') === 1665619201, 'una fecha guardada solo como día no pasa al día anterior');

// --- Una búsqueda con tres barrios
$d = DemandaArriendo::demanda(['_ID' => 1, 'barrio' => 'Manga', 'barrios_pedidos' => 'Manga, Crespo, Torices', 'presupuesto' => '2000000', 'presupuesto_minimo' => '1500000', 'incluye_administracion' => 'No'], null, [], [], [], null);
$a = DemandaArriendo::barriosAceptados($d, ['crespo' => [3]]);
ok(count($a) === 3 && $a[0]['principal'] && !$a[1]['principal'] && $a[1]['barrio_ids'] === [3], 'Manga, Crespo y Torices: tres alternativas, una principal');
ok($d['canon_minimo'] === 1500000 && $d['canon_tope'] === 2000000 && $d['canon_incluye_administracion'] === false, 'rango de canon y administración declarados');
$r = DemandaArriendo::demandaPorBarrio([1 => DemandaArriendo::barriosPedidos(['barrio' => 'Manga', 'barrios_pedidos' => 'Manga, Crespo, Torices'], null)], []);
ok($r['busquedas'] === 1 && $r['con_barrio'] === 1 && count($r['barrios']) === 3, 'sigue siendo una sola búsqueda');
$d = DemandaArriendo::demanda(['_ID' => 2, 'id_inmueble' => '555', 'barrio' => 'Manga', 'barrios_pedidos' => 'Crespo'], null, [], [], [], null);
ok($d['barrios_pedidos'] === ['Crespo'] && $d['barrio_principal'] === null && $d['anuncios_relacionados'] === [['ref' => OfertaCobertura::ref('555'), 'relacion' => 'consultado']],
  'desde un anuncio: solo los barrios que aceptó, y el anuncio aparte');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
