<?php
// php tests/AvisosFachadaTest.php - Reglas de AvisosFachada (sin base de datos).
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require_once __DIR__ . '/../helpers.php';
require __DIR__ . '/../AvisosFachada.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$t = fn(string $f) => (new DateTimeImmutable($f . ' America/Bogota'))->getTimestamp();
$ahora = $t('2026-12-23 10:00');
$plazos = AvisosFachada::PLAZOS;

// ---- Estado del aviso: igual que SignState del panel
$e = fn(array $f) => AvisosFachada::estado($f + ['presenta_aviso' => 'Si', 'tipo_negocio' => 'Arriendo'], $plazos, $ahora)['estado'];
ok('al día', $e(['fecha_retoque' => $t('2026-12-01 09:00')]), 'al_dia');
ok('por vencer', $e(['fecha_retoque' => $t('2026-11-15 09:00')]), 'retoque_por_vencer');
ok('vencido', $e(['fecha_retoque' => $t('2026-10-01 09:00')]), 'retoque_vencido');
ok('la venta tiene más plazo', $e(['fecha_retoque' => $t('2026-11-04 09:00'), 'tipo_negocio' => 'Venta']), 'al_dia');
ok('puesto sin fecha no está al día', $e(['fecha_captacion' => $t('2026-01-01 09:00')]), 'sin_fecha');
ok('sin poner, atrasado', $e(['presenta_aviso' => 'No', 'fecha_captacion' => $t('2026-12-01 09:00')]), 'instalacion_atrasada');
ok('sin poner, en plazo', $e(['presenta_aviso' => '', 'fecha_captacion' => $t('2026-12-20 09:00')]), 'por_instalar');

// ---- Directorio: todos los barrios y las rutas sin barrios
$barrio = fn($id, $n, $ruta = '', $lat = '', $lng = '', $c = 'Cartagena') => ['_ID' => $id, 'barrio' => $n, 'ciudad' => $c, 'departamento' => 'Bolívar', 'ruta_asignada' => $ruta, 'latitud' => $lat, 'longitud' => $lng];
$cambio = fn($id, $tipo, $b, $antes, $r, $f, $datos = '') => ['id' => $id, 'tipo' => $tipo, 'id_barrio' => $b, 'id_ruta_antes' => $antes, 'id_ruta' => $r, 'fecha' => $f, 'datos' => $datos];
$d = AvisosFachada::directorio(
  [$barrio(1, 'Manga', 'Ruta 4', '10,41', '-75.53'), $barrio(2, 'Crespo', 'Ruta 1'), $barrio(3, 'Sector nuevo', '', '0', '0'), $barrio(4, 'Arjona', '', '', '', 'Arjona')],
  [['_ID' => 11, 'ruta' => 'Ruta 1'], ['_ID' => 14, 'ruta' => 'Ruta 4'], ['_ID' => 20, 'ruta' => 'Ruta 10']],
  [$cambio(1, 'inicial', 1, 0, 14, $t('2026-12-25 08:00')), $cambio(2, 'ruta', 2, 14, 11, $t('2026-12-26 08:00')), $cambio(3, 'cobertura', 4, 0, 0, $t('2026-12-26 09:00'), '{"fuera":true}'), $cambio(4, 'responsable', 0, 0, 14, $t('2026-12-26 09:30'), '{"despues":"57"}')]
);
ok('están todos los barrios', array_keys($d['barrios']), [1, 2, 3, 4]);
ok('ruta sin barrios', array_column($d['rutas'], 'barrios', 'nombre'), ['Ruta 1' => 1, 'Ruta 4' => 1, 'Ruta 10' => 0]);
ok('punto con coma', $d['barrios'][1]['coordenadas'], ['lat' => 10.41, 'lng' => -75.53, 'fuente' => 'catalogo_barrios']);
ok('un punto en cero no es un punto', $d['barrios'][3]['coordenadas'], null);
ok('sin polígono ni ruta', [$d['barrios'][3]['id_poligono'], $d['barrios'][3]['ruta_maestra_id']], [null, null]);
ok('no se sabe desde cuándo', [$d['barrios'][1]['ruta_maestra_id'], $d['barrios'][1]['ruta_desde']], [14, null]);
ok('cambió ese día', $d['barrios'][2]['ruta_desde'], '2026-12-26');
ok('fuera de cobertura', [$d['barrios'][4]['fuera_de_cobertura'], $d['barrios'][4]['municipio_id']], [true, null]);
ok('responsable de la ruta', [$d['rutas'][1]['responsable_id'], $d['rutas'][1]['responsable_desde'], $d['rutas'][0]['responsable_id']], ['57', '2026-12-26', null]);
ok('versión', $d['version']['id'], 4);

// ---- Días puestos
$tramo = fn($id, $desde, $hasta, $ruta = 'Ruta 4', $x = []) => $x + ['id' => $id, 'desde' => $t($desde), 'hasta' => $hasta ? $t($hasta) : 0, 'ruta' => $ruta, 'barrio' => 'Manga', 'negocio' => 'arriendo', 'ciclo' => 1, 'desde_fiable' => 1, 'hasta_fiable' => 1];
[$ini, $fin] = [$t('2026-11-01 00:00'), $t('2026-12-31 23:59:59')];
ok('el día del retiro no cuenta', AvisosFachada::diasPorMes($tramo(1, '2026-11-10 15:00', '2026-11-20 08:00'), $ini, $fin), ['2026-11' => 10]);
ok('parte por mes y recorta', AvisosFachada::diasPorMes($tramo(1, '2026-10-05 15:00', '2026-12-03 08:00'), $ini, $fin), ['2026-11' => 30, '2026-12' => 2]);
ok('el que sigue puesto llega al corte', AvisosFachada::diasPorMes($tramo(1, '2026-12-20 15:00', null), $ini, $ahora), ['2026-12' => 4]);
ok('fuera del período', AvisosFachada::diasPorMes($tramo(1, '2026-01-05 15:00', '2026-02-03 08:00'), $ini, $fin), []);
$dos = [$tramo(1, '2026-11-01 08:00', '2026-11-16 10:00', 'Ruta 4'), $tramo(2, '2026-11-16 10:00', '2026-12-01 08:00', 'Ruta 7')];
ok('un cambio de ruta no repite el día', array_sum(array_map(fn($x) => array_sum(AvisosFachada::diasPorMes($x, $ini, $fin)), $dos)), 30);
ok('tramo de ese momento', [AvisosFachada::tramoEn($dos, $t('2026-11-10 12:00'))['ruta'], AvisosFachada::tramoEn($dos, $t('2026-11-20 12:00'))['ruta'], AvisosFachada::tramoEn($dos, $t('2026-12-05 12:00'))], ['Ruta 4', 'Ruta 7', null]);
ok('ciclo interrumpido', AvisosFachada::tramoEn([$tramo(1, '2026-11-01 08:00', '2026-11-05 08:00'), $tramo(2, '2026-11-20 08:00', null)], $t('2026-11-10 08:00')), null);

// ---- Retoques e instalaciones
$r = fn(array $v, array $tr) => array_map(fn($x) => $x['a_tiempo'], AvisosFachada::retoques(array_map($t, $v), $tr, $plazos, $ini, $fin, $ahora));
ok('a tiempo y el siguiente aún no vence', $r(['2026-10-01 09:00', '2026-11-14 09:00'], [$tramo(1, '2026-10-01 09:00', null)]), [true]);
ok('el mismo día del plazo es a tiempo', $r(['2026-10-01 09:00', '2026-11-15 18:00'], [$tramo(1, '2026-10-01 09:00', null)]), [true]);
ok('tarde', $r(['2026-10-01 09:00', '2026-11-20 09:00'], [$tramo(1, '2026-10-01 09:00', null)]), [false]);
ok('vencido y sin hacer', $r(['2026-10-01 09:00'], [$tramo(1, '2026-10-01 09:00', null)]), [false]);
ok('se quitó antes', $r(['2026-10-01 09:00'], [$tramo(1, '2026-10-01 09:00', '2026-11-01 09:00')]), []);
ok('vence hoy, todavía se puede', $r(['2026-11-08 09:00'], [$tramo(1, '2026-11-08 09:00', null)]), []);
$i = fn($c, $p, $pend = false) => AvisosFachada::instalacion($c ? $t($c) : null, $p ? $t($p) : null, $pend, 5, $ini, $fin, $ahora)['a_tiempo'] ?? null;
ok('instalado a tiempo', $i('2026-12-01 09:00', '2026-12-06 17:00'), true);
ok('instalado tarde', $i('2026-12-01 09:00', '2026-12-09 09:00'), false);
ok('pendiente vencido', $i('2026-12-01 09:00', null, true), false);
ok('pendiente en plazo', $i('2026-12-20 09:00', null, true), null);
ok('sin fecha de captación', $i(null, '2026-12-09 09:00'), null);
ok('no lo quiso', $i('2026-12-01 09:00', null, false), null);

// ---- Primer contacto
$o = fn($c, $f) => ['origen' => ['codigo' => $c, 'fuente' => $f]];
ok('comprobado', AvisosFachada::lectura($o('aviso', 'primer_contacto')), 'primer_contacto');
ok('solo el medio de la tarea', AvisosFachada::lectura($o('aviso', 'medio_de_la_tarea')), 'provisional');
ok('primero un portal: el aviso solo asiste', AvisosFachada::lectura($o('finca_raiz', 'primer_contacto')), null);
ok('sin origen', AvisosFachada::lectura($o(null, null)), null);
ok('señuelo aparte', [AvisosFachada::clase('Aviso señuelo'), AvisosFachada::clase('Aviso'), AvisosFachada::clase(null)], ['senuelo', 'fachada', 'fachada']);

// ---- Lo mismo se cuenta una vez: dos llamadas, una necesidad, un contrato
$x = ['mes' => '2026-12', 'linea' => 'arriendo', 'ruta' => 14, 'barrio' => 1];
$hechos = [['m' => 'llamadas', 'id' => 1] + $x, ['m' => 'llamadas', 'id' => 2, 'barrio' => 2] + $x, ['m' => 'busquedas_primer_contacto', 'id' => 'arriendo|9'] + $x, ['m' => 'busquedas_con_cierre', 'id' => 'arriendo|9'] + $x, ['m' => 'negocios_unicos_atribuidos', 'id' => 'contrato:5'] + $x,
  ['m' => 'dias_expuestos', 'id' => '1|2026-12', 'n' => 20, 'linea' => ['arriendo', 'venta']] + $x, ['m' => 'dias_expuestos', 'id' => '2|2026-12', 'n' => 30] + $x];
$m = AvisosFachada::medir($hechos);
ok('dos contactos, una búsqueda, un negocio', [$m['llamadas'], $m['busquedas_primer_contacto'], $m['busquedas_con_cierre'], $m['negocios_unicos_atribuidos']], [2, 1, 1, 1]);
ok('repetir no cambia', AvisosFachada::medir(array_merge($hechos, $hechos)), $m);
ok('días y productividad', [$m['dias_expuestos'], $m['productividad']], [50, ['valor' => 2.0, 'motivo' => null]]);
$l = AvisosFachada::por($hechos, 'linea');
ok('el mixto va en las dos y una vez en el total', [AvisosFachada::medir($l['arriendo'])['dias_expuestos'], AvisosFachada::medir($l['venta'])['dias_expuestos']], [50, 20]);
ok('una sola ruta', array_keys(AvisosFachada::por($hechos, 'ruta')), [14]);
$n = AvisosFachada::medir([]);
ok('sin días no hay productividad', [$n['llamadas'], $n['dias_expuestos'], $n['productividad']['valor'], $n['puntualidad_retoque']['valor']], [0, 0, null, null]);
$n = AvisosFachada::medir($hechos, ['dias_expuestos' => 'No hay historial', 'tramos_sin_fecha' => 'No hay historial']);
ok('sin fuente es null con motivo', [$n['dias_expuestos'], $n['exposicion']['cobertura'], $n['productividad']], [null, 'sin_fuente', ['valor' => null, 'motivo' => 'No hay historial']]);
ok('con pocos avisos anotados no se compara', AvisosFachada::medir($hechos, [], 'Solo se sabe de 1')['productividad'], ['valor' => null, 'motivo' => 'Solo se sabe de 1']);

// ---- El mes: antes del historial no hay cero
$h = [['m' => 'llamadas', 'id' => 1], ['m' => 'puestos_fin_de_mes', 'id' => '7001'], ['m' => 'puestos_fin_de_mes', 'id' => '7001']];
$n = AvisosFachada::delMes($h, '2026-06', $t('2026-07-12 09:00'));
ok('mes anterior al historial', [$n['llamadas'], $n['avisos_instalados_al_corte'], $n['dias_expuestos'], $n['productividad']], [1, null, null, ['valor' => null, 'motivo' => 'El historial de los avisos empieza el 2026-07-12']]);
$n = AvisosFachada::delMes($h, '2026-08', $t('2026-07-12 09:00'));
$p = AvisosFachada::delMes(array_merge($h, [['m' => 'por_confirmar', 'id' => '7002'], ['m' => 'por_confirmar_fin_de_mes', 'id' => '7002'], ['m' => 'por_confirmar_fin_de_mes', 'id' => '7003']]), '2026-08', $t('2026-07-12 09:00'));
ok('avisos que ya podían estar puestos', [$p['avisos_instalados_al_corte'], $p['exposicion']], [1, ['cobertura' => 'parcial', 'tramos_sin_fecha' => 0, 'avisos_por_confirmar' => 2]]);
ok('mes con historial', [$n['avisos_instalados_al_corte'], $n['dias_expuestos'], isset($n['pendientes_mapa'])], [1, 0, false]);

// ---- Barrio de un inmueble
$ind = ['filas' => [1 => ['ciudad' => 'cartagena'], 2 => ['ciudad' => 'turbaco'], 3 => ['ciudad' => 'cartagena']], 'exacto' => ['centro' => [1, 2], 'líbano' => [3]], 'clave' => ['centro' => [1, 2], 'libano' => [3]]];
ok('el de su ciudad', [AvisosFachada::barrioDe($ind, 'Centro', 'Turbaco'), AvisosFachada::barrioDe($ind, 'centro ', 'Cartagena')], [2, 1]);
ok('sin tilde', AvisosFachada::barrioDe($ind, 'Libano', 'Cartagena'), 3);
ok('no se adivina', AvisosFachada::barrioDe($ind, 'Otro', 'Cartagena'), null);

echo $fallas ? "{$fallas} fallas\n" : "AvisosFachadaTest: todo bien\n";
exit($fallas ? 1 : 0);
