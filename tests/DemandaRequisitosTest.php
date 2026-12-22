<?php
// php tests/DemandaRequisitosTest.php — ficha del cliente y caracterización de la demanda (sin base de datos).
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
$R = 'DemandaRequisitos';
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$creada = $ts('2027-01-05 10:00:00');
$fila = fn($t, $campo, $estado, $valor, $fecha) => ['id_ticket' => $t, 'campo' => $campo, 'estado' => $estado, 'valor' => $valor === null ? '' : json_encode($valor), 'fecha' => (string) $ts($fecha)];
$filas = [
  $fila(1, 'habitaciones', 'obligatorio', 2, '2027-01-05 10:00:00'), $fila(1, 'banos', 'deseable', 1, '2027-01-05 10:00:00'),
  $fila(1, 'habitaciones', 'obligatorio', 3, '2027-01-08 10:00:00'), $fila(2, 'banos', 'sin_preferencia', null, '2027-01-10 10:00:00'),
];
$vig = $R::vigentes($filas);
ok($vig[1]['habitaciones']['valor'] === 3 && $vig[1]['banos']['valor'] === 1, 'vigente: lo último que se dijo de cada dato');
ok($R::vigentes($filas, $ts('2027-01-06 00:00:00'))[1]['habitaciones']['valor'] === 2, 'a un corte anterior, lo que se sabía entonces');
$bus = [1 => ['origen' => 1, 'anterior' => null], 2 => ['origen' => 1, 'anterior' => 1]];
ok($R::cadena(2, $bus) === [1, 2] && $R::cadena(7, []) === [7], 'cadena de traslados');
$ac = $R::acumulada($R::cadena(2, $bus), $vig);
ok($ac['habitaciones']['valor'] === 3 && $ac['banos']['estado'] === 'sin_preferencia', 'el traslado hereda la ficha y conserva lo que cambió');

$base = DemandaArriendo::demanda(['_ID' => 2, 'id_inmueble' => '70001', 'tipo_inmueble' => 'Apartamento', 'barrio' => 'Bocagrande', 'destinacion' => 'Vivienda', 'presupuesto' => ''], null, [], [], [], $creada);
$sin = $R::aplicar($base, [], $creada, 'Arriendo');
ok($sin['tipo_inmueble'] === null && $sin['banos'] === null && $sin['amoblado'] === null && $sin['confirmacion'] === null, 'sin ficha: todo queda en null, nunca en cero');
$x = fn($estado, $valor = null, $fecha = '2027-01-06 10:00:00') => ['estado' => $estado, 'valor' => $valor, 'ts' => $ts($fecha)];
$ficha = ['tipo_inmueble' => $x('obligatorio', 'Casa'), 'barrios' => $x('obligatorio', ['Manga', 'Castillo Grande']), 'presupuesto' => $x('obligatorio', ['min' => null, 'max' => 2500000, 'administracion' => 'No']),
  'habitaciones' => $x('deseable', 0), 'area' => $x('deseable', ['min' => 60, 'max' => 90]), 'estratos' => $x('deseable', ['3', '4']), 'amoblado' => $x('sin_preferencia'),
  'caracteristicas' => $x('deseable', ['Balcón', 'Acepta mascotas']), 'fecha_mudanza' => $x('deseable', '2027-01-20'), 'parqueaderos' => $x('por_confirmar')];
$d = $R::aplicar($base, $ficha, $creada, 'Arriendo');
ok($d['tipo_inmueble'] === 'Casa' && $d['tipo_inmueble_consultado'] === 'Apartamento', 'el tipo pedido y el del anuncio van aparte');
ok($d['barrios_pedidos'] === ['Manga', 'Castillo Grande'] && $d['barrios_pedidos_claves'] === ['manga', 'castillogrande'] && $d['preferencia_barrio'] === 'expresada', 'barrios de la ficha con su clave');
ok($d['canon_tope'] === 2500000 && $d['canon_tope_fuente'] === 'ficha_del_cliente' && $d['canon_incluye_administracion'] === false && $d['precio_compra_maximo'] === null, 'presupuesto de arriendo');
ok($d['habitaciones'] === 0 && $d['parqueaderos'] === null, 'cero dicho por el cliente es cero; por confirmar es null');
ok($d['area_m2_minima'] === 60 && $d['area_m2_maxima'] === 90 && $d['area_m2'] === null && $d['estratos_aceptados'] === [3, 4], 'área en rango y estratos como números');
ok($d['amoblado'] === 'indiferente' && $d['caracteristicas_especiales'] === ['Balcón', 'Acepta mascotas'], 'le da igual = indiferente');
ok($d['fecha_mudanza'] === '2027-01-20' && $d['urgencia_dias'] === 15 && $d['mudanza_inmediata'] === false, 'urgencia en días desde la creación');
ok($d['confirmacion']['por_confirmar'] === ['parqueaderos'] && $d['confirmacion']['campos']['habitaciones']['estado'] === 'deseable' && substr($d['confirmacion']['actualizada_en'], 0, 10) === '2027-01-06', 'confirmación con estado y fecha por campo');
ok($R::aplicar($base, ['barrios' => $x('sin_preferencia')], $creada, 'Arriendo')['preferencia_barrio'] === 'sin_preferencia', 'le sirve cualquier barrio');
$bv = DemandaArriendo::demanda(['_ID' => 3, 'presupuesto' => ''], null, [], [], [], $creada, 'Venta');
$v = $R::aplicar($bv, ['presupuesto' => $x('obligatorio', ['min' => 300000000, 'max' => 400000000]), 'plazo_compra' => $x('deseable', 'En tres meses', '2027-01-07 10:00:00'), 'forma_pago' => $x('deseable', 'Subsidio'), 'financiacion_preaprobada' => $x('deseable', 'No')], $creada, 'Venta');
ok($v['precio_compra_maximo'] === 400000000 && $v['precio_compra_minimo'] === 300000000 && $v['urgencia_dias'] === 92 && $v['forma_pago'] === 'Subsidio' && $v['financiacion_preaprobada'] === false, 'compra: rango, plazo, forma de pago y crédito');

// Caracterización: las cuatro fuentes suman las búsquedas
ok($R::medir('tipo', $sin, [], 'Arriendo') === ['anuncio', ['Apartamento']], 'el tipo del anuncio no es declarado');
ok($R::medir('destinacion', $sin, [], 'Arriendo')[0] === 'sin_dato', 'la destinación de un anuncio tampoco');
ok($R::medir('amoblado', $d, $ficha, 'Arriendo') === ['declarado', ['Le da igual']], 'que le dé igual también es una respuesta');
ok($R::medir('presupuesto', $d, $ficha, 'Arriendo')[1] === ['Más de $2 a $3 millones'], 'presupuesto por rango');
$bs = [['mes' => '2027-01', 'demanda' => $d, 'ficha' => $ficha], ['mes' => '2027-01', 'demanda' => $sin, 'ficha' => []], ['mes' => '2027-02', 'demanda' => $sin, 'ficha' => []]];
$c = array_column($R::caracterizar($bs, 'Arriendo'), null, 'clave');
ok(!isset($c['forma_pago']) && isset(array_column($R::caracterizar([], 'Venta'), null, 'clave')['forma_pago']), 'forma de pago solo en venta');
$suma = true;
foreach ($c as $m) if ($m['declarado'] + $m['indicio'] + $m['anuncio'] + $m['sin_dato'] !== 3) $suma = false;
ok($suma, 'declarado + indicio + anuncio + sin dato = búsquedas');
ok($c['barrio']['declarado'] === 1 && $c['barrio']['anuncio'] === 2 && count($c['barrio']['valores']) === 3 && $c['barrio']['valores'][0]['declarado'] === 1, 'una búsqueda con dos barrios suma en cada uno y una vez en el total');
ok($c['tipo']['por_mes'][0] === ['mes' => '2027-01', 'busquedas' => 2, 'declarado' => 1, 'cobertura_pct' => 50.0] && $c['tipo']['por_mes'][1]['declarado'] === 0, 'cobertura por mes');
ok($R::caracterizar([], 'Arriendo')[0]['cobertura_pct'] === null, 'sin búsquedas: sin porcentaje');
$panel = @file_get_contents(__DIR__ . '/../../../control-servicios-comerciales/src/Commercial/Requirements/ClientRequirements.php');
if (is_string($panel) && preg_match('/PURCHASE_TERMS = \[(.*?)\]/', $panel, $m)) {
  $iguales = true;
  foreach ($R::PLAZOS_COMPRA as $k => $n) if (strpos($m[1], "'{$k}' => {$n}") === false) $iguales = false;
  ok($iguales, 'los plazos de compra son los del panel');
}

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
