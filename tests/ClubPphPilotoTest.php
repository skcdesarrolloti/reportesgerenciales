<?php
// php tests/ClubPphPilotoTest.php - Piloto del Club PPH, sus indicadores y la revista Esencia (sin base de datos).
date_default_timezone_set('America/Bogota');
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require_once __DIR__ . '/../helpers.php';
require __DIR__ . '/../ClubPphPiloto.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$P = 'ClubPphPiloto';
$t = fn(string $d) => strtotime($d);
$ahora = $t('2027-02-10 12:00');

// ---- La lista: diez fichas; la 9 está inactiva y la 10 ya no existe. La 20 es del Club, pero no de la lista.
$lista = $fichas = [];
for ($i = 1; $i <= 10; $i++) {
  $lista[] = ['cohorte' => '2026-12', 'version' => '1', 'id_aliado' => (string) $i, 'grupos' => $i === 1 ? 'parque heredia,manga' : 'manga', 'fuente' => 'Listado', 'fecha' => (string) $t('2027-01-02 09:00')];
  if ($i < 10) $fichas[$i] = ['telefono' => '300111000' . $i, 'correo' => "a{$i}@example.test", 'documento' => $i >= 7 && $i < 9 ? '55667788' : '0', 'activo' => $i === 9 ? 'No' : 'Si'];
}
$fichas[20] = ['telefono' => '3001110020', 'correo' => '', 'documento' => '0', 'activo' => 'Si'];
$n = 0;
$rev = function (int $aliado, string $resultado, string $dia, array $x = []) use (&$n, $t) { $n++; return $x + ['id' => (string) $n, 'id_aliado' => (string) $aliado, 'resultado' => $resultado, 'id_revision' => '0', 'campos' => '{}', 'corregidos' => '', 'vinculo' => $resultado === 'resuelta' ? 'sigue' : '', 'canal' => $resultado === 'resuelta' ? 'whatsapp' : '', 'repetida_de' => '0', 'proxima' => $resultado === 'resuelta' ? (string) $t('2027-07-01') : '0', 'id_empleado' => '5', 'fecha' => (string) $t($dia)]; };
$revisiones = [
  $rev(1, 'pendiente', '2027-01-11 10:00'), $rev(1, 'resuelta', '2027-01-12 10:00', ['corregidos' => 'telefono', 'campos' => '{"telefono":["confirmado","x"]}']),
  $rev(2, 'resuelta', '2027-01-12 11:00'), $rev(3, 'no_contactable', '2027-01-12 12:00'), $rev(4, 'repetida', '2027-01-12 13:00', ['repetida_de' => '2']),
  $rev(5, 'resuelta', '2027-02-09 10:00'), $rev(6, 'salio', '2027-01-12 14:00'), $rev(7, 'resuelta', '2027-01-13 10:00', ['proxima' => (string) $t('2027-02-01')]),
  $rev(8, 'resuelta', '2027-01-13 11:00'), $rev(20, 'resuelta', '2027-01-13 11:30'),
];
$revisiones[] = ['id' => '99', 'id_aliado' => '6', 'resultado' => 'anulada', 'id_revision' => '7', 'campos' => '{}', 'corregidos' => '', 'vinculo' => '', 'canal' => '', 'repetida_de' => '0', 'proxima' => '0', 'id_empleado' => '5', 'fecha' => (string) $t('2027-01-14')];
$registro = [
  ['id' => '1', 'accion' => 'inicio', 'dia' => (string) $t('2027-01-10'), 'horas' => '0', 'id_registro' => '0', 'id_empleado' => '5'],
  ['id' => '2', 'accion' => 'horas', 'dia' => (string) $t('2027-01-12'), 'horas' => '9', 'id_registro' => '0', 'id_empleado' => '5'],
  ['id' => '3', 'accion' => 'confirma', 'dia' => '0', 'horas' => '0', 'id_registro' => '2', 'id_empleado' => '6'],
  ['id' => '4', 'accion' => 'horas', 'dia' => (string) $t('2027-01-12'), 'horas' => '3', 'id_registro' => '0', 'id_empleado' => '5'],
  ['id' => '5', 'accion' => 'confirma', 'dia' => '0', 'horas' => '0', 'id_registro' => '4', 'id_empleado' => '6'],
  ['id' => '6', 'accion' => 'horas', 'dia' => (string) $t('2027-01-13'), 'horas' => '2', 'id_registro' => '0', 'id_empleado' => '5'],
];
$baja = fn(int $id, string $motivo, array $x) => $x + ['id' => (string) $id, 'accion' => 'restriccion', 'id_restriccion' => '0', 'motivo' => $motivo, 'canales' => '', 'finalidades' => '', 'celulares' => '', 'correos' => '', 'documentos' => ''];
$si = fn(int $id, int $aliado, array $x = []) => $x + ['id' => (string) $id, 'accion' => 'autoriza', 'id_autorizacion' => '0', 'canales' => 'whatsapp', 'finalidades' => 'esencia', 'formato' => 'digital', 'prueba' => 'mensaje', 'celulares' => '300111000' . $aliado, 'correos' => ''];
$datos = ['lista' => $lista, 'revisiones' => $revisiones, 'registro' => $registro, 'fichas' => $fichas, 'permisos' => [], 'restricciones' => [], 'pruebas' => PermisosContacto::PRUEBAS, 'envios' => []];
$ind = fn(array $r) => array_column($r['indicadores'], null, 'clave');

$r = $P::resumen($datos, $ahora);
ok('avance: abrir o quitar una revisión no cuenta, y cada ficha cuenta una vez', array_slice($r['avance'], 0, 7), ['revisadas' => 7, 'sin_revisar' => 3, 'resueltas' => 6, 'pendientes' => 0, 'no_contactables' => 1, 'repetidas' => 1, 'salieron_del_club' => 0]);
ok('activas, inactivas y eliminadas', [$r['avance']['activas'], $r['avance']['inactivas'], $r['avance']['ficha_eliminada'], $r['avance']['corregidas']], [8, 1, 1, 1]);
$i = $ind($r);
ok('eficacia: solo lo de los 30 días', [$i['eficacia']['numerador'], $i['eficacia']['denominador'], $i['eficacia']['valor'], $i['eficacia']['fuera_de_plazo']], [6, 10, 60.0, 1]);
ok('eficiencia: horas confirmadas, y al cambiarlas hay que confirmar otra vez', [$i['eficiencia']['numerador'], $i['eficiencia']['denominador'], $i['eficiencia']['valor'], $i['eficiencia']['horas_por_confirmar']], [3.0, 6, 0.5, 2.0]);
ok('productividad: por jornada confirmada', [$i['productividad']['numerador'], $i['productividad']['denominador'], $i['productividad']['valor']], [3, 1, 3.0]);
// Activas 1 a 8; la 4 es la misma persona que la 2, y la 7 y la 8 tienen el mismo documento: 6 personas. Confirmadas: 1, 2, 5 y 8.
ok('efectividad: personas, con el vínculo vigente', [$i['efectividad']['numerador'], $i['efectividad']['denominador'], $i['efectividad']['valor']], [4, 6, 66.7]);
ok('por mes', $r['por_mes'], [['mes' => '2027-01', 'revisadas' => 6, 'resueltas' => 5, 'horas_confirmadas' => 3.0, 'jornadas' => 1, 'fichas_de_la_lista' => 10], ['mes' => '2027-02', 'revisadas' => 1, 'resueltas' => 1, 'horas_confirmadas' => 0, 'jornadas' => 0, 'fichas_de_la_lista' => 10]]);
ok('los grupos no se suman', [$r['lista']['por_grupo'], $r['lista']['fichas'], $r['lista']['fin']], [['parque heredia' => 1, 'manga' => 10], 10, '2027-02-08']);

// ---- Lo que no se puede evaluar dice por qué
$sin = $ind($P::resumen(['registro' => [], 'revisiones' => []] + $datos, $ahora));
ok('sin fecha de inicio', [$sin['eficacia']['valor'], $sin['eficacia']['motivo'], $sin['efectividad']['valor']], [null, 'Falta decir desde qué día cuenta el piloto.', null]);
ok('sin horas', [$sin['eficiencia']['valor'], $sin['eficiencia']['numerador'], $sin['eficiencia']['motivo'], $sin['productividad']['valor']], [null, null, 'No hay horas anotadas.', null]);
ok('horas sin confirmar', $ind($P::resumen(['registro' => [$registro[0], $registro[1]]] + $datos, $ahora))['eficiencia']['motivo'], 'Hay horas sin confirmar.');
ok('sin lista no hay piloto', $P::resumen(['lista' => []] + $datos, $ahora), null);

// ---- Número equivocado: ya no se le encuentra por ahí, pero por correo sí
$mal = $baja(1, 'equivocado', ['celulares' => '3001110001']);
ok('un número equivocado quita el medio confirmado', $ind($P::resumen(['restricciones' => [$mal]] + $datos, $ahora))['efectividad']['numerador'], 3);
ok('al corregirlo vuelve', $ind($P::resumen(['restricciones' => [$mal, ['id' => '2', 'accion' => 'levantar', 'id_restriccion' => '1'] + $mal]] + $datos, $ahora))['efectividad']['numerador'], 4);
ok('no querer publicidad no borra su revisión', $ind($P::resumen(['restricciones' => [$baja(1, 'no_publicidad', ['celulares' => '3001110001'])]] + $datos, $ahora))['efectividad']['numerador'], 4);

// ---- La revista
$rev1 = function (array $permisos, array $bajas) use ($P, $datos, $ahora): string { $x = $P::resumen(['fichas' => array_fill_keys(range(1, 9), $datos['fichas'][1]), 'permisos' => $permisos, 'restricciones' => $bajas] + $datos, $ahora, true)['revista_esencia']['club']; return array_search(9, array_slice($x, 0, 4), true) . ($x['se_le_puede_enviar'] === 9 ? ' y se envía' : ''); };
ok('sin prueba no es aceptación', $rev1([$si(1, 1, ['prueba' => 'verbal'])], []), 'sin_decision');
ok('aceptar ofertas no es aceptar la revista', $rev1([$si(1, 1, ['finalidades' => 'ofertas,referidos'])], []), 'sin_decision');
ok('acepta', $rev1([$si(1, 1)], []), 'acepta y se envía');
ok('impresa no se envía por un mensaje', $rev1([$si(1, 1, ['formato' => 'impresa'])], []), 'acepta');
ok('autorización anulada', $rev1([$si(1, 1), ['id' => '2', 'accion' => 'anula', 'id_autorizacion' => '1'] + $si(2, 1)], []), 'sin_decision');
ok('no la quiere', $rev1([], [$baja(1, 'no_publicidad', ['celulares' => '3001110001', 'finalidades' => 'esencia'])]), 'no_acepta');
ok('retiró su autorización', $rev1([$si(1, 1)], [$baja(1, 'revoca', ['celulares' => '3001110001', 'finalidades' => 'esencia'])]), 'revocada');
ok('no querer ofertas no cambia la revista', $rev1([$si(1, 1)], [$baja(1, 'no_publicidad', ['celulares' => '3001110001', 'finalidades' => 'ofertas'])]), 'acepta y se envía');
ok('una negativa general también la frena', $rev1([], [$baja(1, 'no_publicidad', ['correos' => 'a1@example.test'])]), 'no_acepta');
ok('una pausa no es una negativa', $rev1([$si(1, 1)], [$baja(1, 'ahora_no', ['celulares' => '3001110001'])]), 'acepta');
$x = fn(bool $e) => $P::resumen(['permisos' => [$si(1, 1)]] + $datos, $ahora, $e)['revista_esencia']['lista'];
ok('de 1 a 4 personas sale null, y tampoco se sabe por resta', $x(false), ['acepta' => null, 'no_acepta' => 0, 'revocada' => 0, 'sin_decision' => null, 'se_le_puede_enviar' => null]);
ok('con sesión salen todas', $x(true), ['acepta' => 1, 'no_acepta' => 0, 'revocada' => 0, 'sin_decision' => 8, 'se_le_puede_enviar' => 1]);

// ---- Control: la publicidad que salió sin pasar por la revisión
$fila = fn(string $a, string $dia, string $modulo, array $m) => ['destination' => $a, 'sent_at' => gmdate('Y-m-d H:i:s', strtotime($dia)), 'source_module' => $modulo, 'meta_json' => json_encode($m)];
$envios = $P::envios([$fila('573001110001', '2027-01-20 10:00', 'commercial_campaigns', ['gda' => ['categoria' => 'promo', 'revisada' => 1]]), $fila('a2@example.test', '2027-01-20 10:00', 'commercial_campaigns', ['gda' => ['categoria' => 'info', 'revisada' => 0]]), $fila('3001110003', '2027-01-20 10:00', 'commercial_notifications', []),
  $fila('3001110003', '2027-01-20 10:00', 'commercial_campaigns', ['gda' => ['categoria' => 'notif']]), $fila('3001110003', '2027-01-20 10:00', 'commercial_notifications', ['commercial_notifications' => ['servicio' => true]]), $fila('3001110004', '2027-01-01 10:00', 'commercial_campaigns', ['gda' => ['categoria' => 'promo']]), $fila('3009999999', '2027-01-20 10:00', 'commercial_campaigns', ['gda' => ['categoria' => 'promo']])]);
$c = $P::resumen(['envios' => $envios] + $datos, $ahora)['control'];
ok('control', [$c['publicidad_enviada'], $c['sin_revision'], $c['cumple']], [3, 2, false]);
ok('sin envíos cumple', $r['control']['cumple'], true);
ok('pruebas que valen', [PermisosContacto::pruebas(''), PermisosContacto::pruebas('{"commercial_contact_policy":{"pruebas":["escrito","verbal"]}}')], [PermisosContacto::PRUEBAS, ['escrito']]);
ok('sin datos personales', preg_match('/30011100|example\.test|55667788/', json_encode($r)), 0);
echo $fallas ? "{$fallas} fallas\n" : "ClubPphPilotoTest OK\n";
exit($fallas ? 1 : 0);
