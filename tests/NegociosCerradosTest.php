<?php
// php tests/NegociosCerradosTest.php — valor contratado por m² (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../NegociosCerrados.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$N = 'NegociosCerrados';
$ahora = $ts('2027-02-01');
$historial = $ts('2026-12-21');
$contrato = ['id' => 9, 'ejecucion' => $ts('2026-08-10'), 'estado' => 'Entregado', 'codigo' => '84016', 'id_empleado' => '12', 'id_tarea' => '500', 'barrio' => 'Manga', 'tipo' => 'Apartamento', 'destinacion' => 'Vivienda', 'contrato_estrato' => '4', 'mandato_estrato' => '4',
  'hoja_canon' => '2.400.000', 'hoja_admin' => '350.000', 'mandato_canon' => '2400000', 'mandato_admin' => '350000', 'contrato_canon' => '2.524.800', 'contrato_admin' => '0', 'incremento' => 0, 'iva' => 'No',
  'mandato_area' => '80', 'ficha_area' => '95', 'ficha_estrato' => '5', 'ficha_amoblado' => 'a:1:{i:0;s:2:"Si";}', 'ficha_barrio' => 'Manga', 'publicacion' => (string) $ts('2026-07-01'), 'ficha_modificada' => '2027-01-20 10:00:00', 'tarea_fecha' => (string) $ts('2026-07-21')];

// --- Prueba de aceptación: $2.400.000 sin administración y 80 m² aportan $30.000/m²
$f = $N::negocio($contrato, 'arriendo', [], $historial, $ahora);
ok($f['valor_m2'] === 30000 && $f['canon_mensual'] === 2400000 && $f['administracion'] === 350000, '2.400.000 y 80 m²: 30.000 por m², con la administración aparte');
ok($f['canon_fuente'] === 'hoja_de_cierre' && $f['area_fuente'] === 'mandato_firmado' && $f['area_m2'] === 80.0 && $f['area_ficha_hoy'] === 95.0, 'usa lo firmado, no el contrato con incremento ni la ficha de hoy');
ok($f['amoblado'] === null && $f['amoblado_ficha_hoy'] === 'Si', 'lo que no se sabe al cierre es null; el de hoy va aparte');
ok($f['dias_desde_solicitud'] === 20 && $f['dias_desde_publicacion'] === 40, 'días hasta la entrega');
ok($f['precio_venta'] === null && $f['id_poligono'] !== null && !isset($f['codigo']), 'un arriendo no trae precio de venta, y no sale el código del inmueble');

// --- Área y valor inválidos
ok($N::area('57,6') === 57.6 && $N::area('1.250') === 1250.0 && $N::area('62.5 m²') === 62.5 && $N::area('0') === null && $N::area('N/A') === null, 'formas de escribir el área');
ok($N::negocio(['mandato_area' => '0', 'ficha_area' => '95'] + $contrato, 'arriendo', [], $historial, $ahora)['valor_m2'] === null, 'sin área del cierre no hay valor por m²: no se completa con la de hoy');
ok($N::canonPactado(['hoja_canon' => '350.000.000', 'mandato_canon' => '1.200.000'], $ts('2026-08-10'), $ahora) === [1200000, null, 'mandato'], 'un canon imposible se descarta y se usa el del mandato');
ok($N::canonPactado(['contrato_canon' => '1.285.200'], $ts('2025-06-09'), $ahora) === [null, null, null], 'el contrato de más de un año ya tuvo incremento: null');
ok($N::canonPactado(['contrato_canon' => '900.000', 'contrato_admin' => 'No aplica'], $ts('2027-01-10'), $ahora) === [900000, 0, 'contrato'], 'el contrato reciente sí sirve');
ok($N::administracion('') === null && $N::administracion('No aplica') === 0, 'sin administración es 0; sin dato es null');

// --- Venta: el área de ese día, con el historial de cambios
$venta = ['id' => 3, 'ejecucion' => $ts('2027-01-15 12:00'), 'valor' => '320000000', 'ficha_area' => '90', 'ficha_modificada' => '2027-01-28 10:00:00', 'barrio' => null] + $contrato;
$v = $N::negocio($venta, 'venta', ['area_construida' => [['ts' => $ts('2027-01-28'), 'anterior' => '80']]], $historial, $ahora);
ok($v['area_m2'] === 80.0 && $v['valor_m2'] === 4000000 && $v['precio_venta'] === 320000000 && $v['canon_mensual'] === null, 'en venta, el precio total y el área de la fecha de la venta');
ok($v['amoblado'] === true && $v['amoblamiento_fuente'] === 'ficha_al_cierre' && $v['barrio'] === 'Manga', 'con historial se sabe cómo estaba');

// --- Amoblado: lo que dice el inventario de entrega de ese contrato
$inv = ['inventario' => 300, 'inventario_contrato' => '9', 'inventario_fecha' => (string) $ts('2026-08-09'), 'inventario_categoria' => 'No amoblado', 'inventario_muebles' => '0'];
$am = fn(array $x = []) => $N::negocio($x + $inv + $contrato, 'arriendo', [], $historial, $ahora);
$a = $am();
ok($a['amoblado'] === false && $a['amoblamiento_estado'] === 'confirmado' && $a['amoblamiento_evidencia'] === 'inventario:300' && $a['amoblado_ficha_hoy'] === 'Si', 'sin amoblar es false aunque la ficha de hoy diga que sí');
ok(!in_array('amoblado_sin_confirmar', $N::faltantes($a), true), 'false no es un dato que falte');
ok($am(['inventario_categoria' => 'Amoblado', 'inventario_muebles' => '4'])['amoblado'] === true && $am(['inventario_categoria' => 'Semiamoblado', 'inventario_muebles' => '1'])['amoblado'] === 'parcial', 'amoblado y parcial');
foreach (['inventario_contradictorio' => ['inventario_categoria' => 'Amoblado'], 'inventario_de_otro_contrato' => ['inventario_contrato' => '8'], 'inventario_sin_categoria' => ['inventario_categoria' => ''], 'sin_inventario_de_entrega' => ['inventario' => null]] as $motivo => $x) {
  $n = $am($x);
  ok($n['amoblado'] === null && $n['amoblamiento_estado'] === 'por_confirmar' && $n['motivo_pendiente'] === $motivo && in_array('amoblado_sin_confirmar', $N::faltantes($n), true), 'por confirmar: ' . $motivo);
}
ok($N::gruposAmoblado([$a, $am(['inventario' => null]), $am(['inventario_categoria' => 'Amoblado', 'inventario_muebles' => '4'])]) === ['amoblado' => 1, 'sin_amoblar' => 1, 'parcial' => 0, 'sin_confirmar' => 1], 'cada negocio en un solo grupo');
ok($N::negocio(['ejecucion' => $ts('2026-08-31')] + $venta + $inv, 'venta', [], $historial, $ahora)['motivo_pendiente'] === 'venta_sin_comprobar', 'una venta no usa el inventario de un arriendo');
ok($N::negocio(['ejecucion' => $ts('2026-08-31')] + $venta, 'venta', [], $historial, $ahora)['area_m2'] === null, 'una venta de antes del historial no tiene área al cierre');

// --- Medianas
$filas = [];
foreach ([20000, 30000, 25000, null] as $i => $m2) $filas[] = ['tipo' => 'Apartamento', 'estrato' => $i < 2 ? '4' : '3', 'valor_m2' => $m2, 'canon_mensual' => 1000000, 'precio_venta' => null, 'dias_desde_solicitud' => $i ? 10 * $i : null];
$m = $N::medir($filas);
ok($m['mediana_m2'] === 25000 && $m['observaciones'] === 3 && $m['negocios'] === 4 && $m['muestra_suficiente'] === false, 'mediana, observaciones y aviso de pocos casos');
$g = $N::agrupar($filas, ['tipo', 'estrato']);
ok(count($g) === 2 && $g[0]['estrato'] === '4' && $g[0]['mediana_m2'] === 25000, 'por tipo y estrato');
$b = fn($n, $p, $k) => ['barrio' => $n, 'clave_barrio' => $k, 'id_poligono' => $p] + $filas[0];
$x = $N::porBarrio([$b('Bosque', 'b1', 'bosque'), $b('El Bosque', 'b1', 'el bosque'), $b('El Bosque', 'b1', 'el bosque'), $b('Turbaco', null, 'turbaco')]);
ok(count($x) === 2 && $x[0]['barrio'] === 'El Bosque' && $x[0]['negocios'] === 3 && $x[1]['id_poligono'] === null, 'un barrio escrito de dos formas es uno');
ok($N::medir([])['mediana_m2'] === null, 'sin negocios no hay mediana');

// --- Ventas: la publicación que terminó con cada una (SKC 3.2.2)
$V = 'VentasConciliadas';
$iv = fn($a, $b, $m = 'Vendido') => ['inicio' => $a ? $ts($a) : null, 'fin' => $b ? $ts($b) : null, 'motivo_fin' => $m, 'vigente' => !$b];
$ev = [['tipo' => 'publicada', 'ts' => $ts('2026-01-10'), 'id_evento' => 'pub:h1', 'id_ciclo' => 'R-1'], ['tipo' => 'reactivada', 'ts' => $ts('2026-06-01'), 'id_evento' => 'pub:h2', 'id_ciclo' => 'R-2']];
$p = $V::publicacion([$iv('2026-01-10', '2026-03-10', 'Retirado'), $iv('2026-06-01', '2026-08-30')], $ev, $ts('2026-08-31'));
ok($p['estado'] === 'vinculada' && $p['id_ciclo'] === 'R-2' && $p['id_publicacion'] === 'pub:h2' && $p['dias_publicado'] === 90, 'la última publicación, sin sumar los días de la anterior');
ok($V::publicacion([$iv('2026-01-10', '2026-03-10', 'Retirado')], $ev, $ts('2026-08-31'))['motivo'] === 'se_retiro_por_otro_motivo', 'si se retiró por otra cosa queda por confirmar');
$p = $V::publicacion([$iv(null, '2026-08-30')], $ev, $ts('2026-08-31'));
ok($p['motivo'] === 'inicio_desconocido' && $p['dias_publicado'] === null, 'sin saber cuándo empezó no se inventan días');
ok($V::publicacion([$iv('2026-09-20', null)], $ev, $ts('2026-08-31'))['motivo'] === 'sin_publicacion', 'una publicación posterior no es la de esa venta');
$p = $V::publicacion([$iv('2026-06-23', '2026-08-24'), $iv(null, '2026-08-31')], $ev, $ts('2026-08-31'));
ok($p['estado'] === 'vinculada' && $p['dias_publicado'] === 62, 'marcado vendido dos veces es el mismo final');
$vf = fn($id) => ['linea' => 'venta', 'id_negocio' => 'venta:' . $id, 'ref' => 'R', 'fecha_ts' => $ts('2026-08-31')];
$h = ['R' => ['intervalos' => [$iv('2026-06-01', '2026-08-30')], 'eventos' => $ev]];
ok($N::conPublicacion([$vf(1)], $h)[0]['publicacion']['estado'] === 'vinculada' && array_column(array_column($N::conPublicacion([$vf(1), $vf(2)], $h), 'publicacion'), 'motivo') === array_fill(0, 2, 'varias_ventas_en_la_misma_publicacion'), 'dos ventas de la misma publicación quedan por confirmar');
$o = $N::negocio(['ficha_precio_venta' => '320000000'] + $venta, 'venta', ['precio_venta' => [['ts' => $ts('2027-01-15 12:00'), 'anterior' => '350000000']]], $historial, $ahora);
ok($o['precio_ofertado'] === 350000000 && $o['precio_venta'] === 320000000 && $v['precio_ofertado'] === null, 'el ofertado y el pactado van por aparte; sin dato es null');
$caso = ['clase' => 'pendiente', 'id_tarea' => null, 'texto' => 'Vendido por nosotros', 'modalidad' => 'Venta'];
ok($V::motivoPendiente($caso) === 'dice_que_la_vendimos_y_no_esta_registrada' && $V::motivoPendiente(['id_tarea' => 7] + $caso) === 'tarea_vendida_sin_venta_ni_soporte' && $V::motivoPendiente(['clase' => 'externa'] + $caso) === null, 'por qué sigue pendiente');
ok($V::conflictos(['texto' => 'El propietario lo arrendó directamente', 'modalidad' => 'Arriendo'] + $caso) === ['la_ficha_es_solo_de_arriendo', 'el_motivo_habla_de_arriendo'] && $V::conflictos($caso) === [], 'los conflictos de modalidad avisan sin reclasificar');

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "NegociosCerradosTest: todo bien\n";
