<?php
// php tests/CalificacionTest.php — cuándo una búsqueda está calificada, los datos nuevos de la ficha y la misma necesidad en
// arriendo y en compra (sin base de datos).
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
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$R = 'DemandaRequisitos';
$N = 'NecesidadesDemanda';

// Los mismos casos que prueba el panel
$reglas = Calificacion::reglas();
foreach ($reglas['casos'] as $c) {
  $datos = array_map(fn($x) => ['estado' => $x[0], 'valor' => $x[1]], $c['datos']);
  $r = Calificacion::evaluar($c['operacion'], $datos, $c['excepcion'] ?? [], $reglas['versiones'][($c['version'] ?? 1) - 1]);
  ok([$r['estado'], $r['pendientes'], $r['completa']] === [$c['estado'], $c['pendientes'], $c['completa']]
    && (!isset($c['no_aplican']) || $c['no_aplican'] === array_keys(array_filter($r['campos'], fn($x) => $x['aplica'] === false))), $c['caso']);
}
$panel = __DIR__ . '/../../../control-servicios-comerciales/resources/calificacion/reglas.json';
if (is_file($panel)) ok(file_get_contents($panel) === file_get_contents(__DIR__ . '/../calificacion_reglas.json'), 'las reglas son las del panel');
ok(!array_diff(array_keys($reglas['versiones'][0]['campos']), array_merge(['operacion', 'financiacion_preaprobada', 'contacto', 'responsable', 'proxima_accion'], array_keys(Calificacion::MEDIDA))) && !array_diff(Calificacion::MEDIDA, array_keys($R::MEDIDAS)), 'cada dato de las reglas tiene su medida');

$creada = $ts('2027-01-05 10:00:00');
// Los ejemplos de ficha se escribieron con la primera versión; la de gerencia va en los casos compartidos y al final.
$corte = $ts('2026-12-23 20:00:00');
$x = fn($estado, $valor = null, $fecha = '2027-01-06 10:00:00') => ['estado' => $estado, 'valor' => $valor, 'ts' => $ts($fecha)];

// 1. Anuncio mixto, solo comprador
$t = ['_ID' => 1, 'id_inmueble' => '70001', 'tipo_inmueble' => 'Local', 'destinacion' => 'Comercio', 'barrio' => 'Centro', 'presupuesto' => '', 'precio' => '3500000', 'proposito' => 'Inversión para revender'];
$d = $R::aplicar(DemandaArriendo::demanda($t, null, [], [], [], $creada, 'Venta'), [], $creada, 'Venta');
ok($d['canon_tope'] === null && $d['precio_compra_maximo'] === null, 'anuncio mixto: el canon del anuncio no se hereda');
ok($d['finalidad_compra'] === 'inversion' && $d['finalidad_compra_detalle'] === null, 'para qué compra: lo que dijo en la llamada, con su código');
$c = Calificacion::de($d, [], 'Venta', $creada, $corte);
ok($c['calificacion']['estado'] === 'pendiente' && $c['calificacion']['campos_pendientes'] === ['tipo_inmueble', 'destinacion', 'barrios', 'presupuesto', 'cuando', 'forma_pago'], 'lo del anuncio no califica');
ok($c['atributos']['tipo_inmueble']['fuente'] === 'anuncio' && $c['atributos']['tipo_inmueble']['estado'] === 'por_confirmar' && $c['atributos']['finalidad_compra']['fuente'] === 'tarea_o_llamada' && $c['atributos']['forma_pago']['estado'] === 'sin_dato' && $c['atributos']['sector_economico']['estado'] === 'no_aplica', 'cada dato dice de dónde sale; sin dato, por confirmar y no aplica son distintos');
ok($R::aplicar(DemandaArriendo::demanda($t, null, [], [], [], $creada), [], $creada, 'Arriendo')['finalidad_compra'] === 'no_aplica', 'en arriendo la finalidad de compra no aplica');
ok($R::finalidad('Para sus padres') === ['finalidad_compra' => 'otra', 'finalidad_compra_detalle' => 'Para sus padres'], 'otra finalidad con su detalle');

// Bodega comercial, 120 a 180 m², con tope ampliado y sector
$t = ['_ID' => 2, 'tipo_inmueble' => 'Bodega', 'destinacion' => 'Comercio', 'barrio' => 'Bosque', 'presupuesto' => '9000000', 'incluye_administracion' => 'No sabe'];
$ficha = ['area' => $x('obligatorio', ['min' => 120, 'max' => 180, 'clase' => 'Construida']), 'sector_economico' => $x('confirmado', ['codigo' => '52', 'nombre' => 'Almacenamiento', 'detalle' => null]), 'parqueaderos' => $x('deseable', 0),
  'flexibilidad_presupuesto' => $x('confirmado', ['respuesta' => 'Ampliable', 'tope' => 10000000]), 'fecha_mudanza' => $x('deseable', '2027-02-10', '2027-01-20 09:00:00')];
$d = $R::aplicar(DemandaArriendo::demanda($t, null, [], [], [], $creada), $ficha, $creada, 'Arriendo');
ok($d['area_m2_minima'] === 120 && $d['area_m2_maxima'] === 180 && $d['area_m2'] === null && $d['area_clase'] === 'construida', 'rango de área sin área exacta inventada');
ok($d['flexibilidad_presupuesto'] === 'ampliable' && $d['tope_flexible_cop'] === 10000000 && $d['canon_tope'] === 9000000, 'el tope ampliado va aparte del presupuesto');
ok($d['canon_incluye_administracion'] === null && $d['canon_incluye_administracion_estado'] === 'no_sabe', '«No sabe» no es lo mismo que sin dato');
ok($d['sector_economico'] === ['codigo' => '52', 'nombre' => 'Almacenamiento', 'detalle' => null] && $d['parqueaderos'] === 0, 'sector con su código; cero parqueaderos es un dato');
$c = Calificacion::de($d, $ficha, 'Arriendo', $creada, $corte);
ok($c['calificacion']['estado'] === 'calificada' && $c['calificacion']['completa'] === false && $c['calificacion']['pendiente_desde'] === null && substr($c['calificacion']['calificada_desde'], 0, 10) === '2027-01-20', 'calificada desde el último dato necesario');
ok($c['atributos']['habitaciones']['aplica'] === false && $c['atributos']['habitaciones']['fuente'] === 'reglas' && $c['atributos']['parqueaderos'] === ['aplica' => true, 'necesario' => false, 'estado' => 'confirmado', 'prioridad' => 'negociable', 'fuente' => 'ficha_del_cliente', 'fecha' => DemandaArriendo::iso($ts('2027-01-06 10:00:00'))], 'una bodega no tiene habitaciones; lo que prefiere es negociable');
ok($R::aplicar(DemandaArriendo::demanda(['_ID' => 3, 'presupuesto' => '2000000', 'barrio' => 'Manga'], null, [], [], [], $creada), ['presupuesto' => $x('por_confirmar'), 'barrios' => $x('por_confirmar')], $creada, 'Arriendo')['canon_tope'] === null, 'marcado por confirmar: lo de la tarea ya no se da por dicho');

// Pendiente desde y excepción
$t = ['_ID' => 4, 'tipo_inmueble' => 'Casa', 'destinacion' => 'Vivienda', 'barrio' => 'Manga', 'presupuesto' => '2000000'];
$ficha = ['fecha_mudanza' => $x('deseable', '2027-03-01')];
$d = $R::aplicar(DemandaArriendo::demanda($t, null, [], [], [], $creada), $ficha, $creada, 'Arriendo');
$c = Calificacion::de($d, $ficha, 'Arriendo', $creada, $corte)['calificacion'];
ok($c['campos_pendientes'] === ['habitaciones'] && $c['pendiente_desde'] === DemandaArriendo::iso($creada) && $c['excepcion'] === null, 'pendiente desde que se creó');
ok(substr(Calificacion::de($d, $ficha, 'Arriendo', $ts('2026-05-01 10:00:00'), $corte)['calificacion']['pendiente_desde'], 0, 10) === '2026-12-23', 'lo de antes cuenta desde que existe la regla');
$ficha['excepcion'] = $x('confirmado', ['motivo' => 'texto interno', 'campos' => ['habitaciones']]) + ['quien' => '303'];
$c = Calificacion::de($d, $ficha, 'Arriendo', $creada, $corte)['calificacion'];
ok($c['estado'] === 'calificada_con_excepcion' && $c['excepcion']['id_empleado'] === '303' && strpos(json_encode($c), 'texto interno') === false, 'la excepción dice quién y cuándo, sin el texto del motivo');
ok(!isset($R::aplicar($d, ['excepcion' => $ficha['excepcion'], 'operacion' => $x('confirmado', ['de' => 'Venta', 'a' => 'Arriendo'])], $creada, 'Arriendo')['confirmacion']['campos']['excepcion']), 'las filas especiales no son datos de la ficha');

// Cobertura por mes: denominador de lo que aplica
$casa = Calificacion::de($d, $ficha, 'Arriendo', $creada, $corte);
$bod = $R::aplicar(DemandaArriendo::demanda(['_ID' => 5, 'tipo_inmueble' => 'Bodega', 'destinacion' => 'Comercio', 'barrio' => 'Bosque', 'presupuesto' => ''], null, [], [], [], $creada), [], $creada, 'Arriendo');
$nada = $R::aplicar(DemandaArriendo::demanda(['_ID' => 6, 'presupuesto' => ''], null, [], [], [], $creada), [], $creada, 'Arriendo');
$bs = [['mes' => '2027-01', 'demanda' => $d, 'ficha' => $ficha] + $casa, ['mes' => '2027-01', 'demanda' => $bod, 'ficha' => []] + Calificacion::de($bod, [], 'Arriendo', $creada, $corte), ['mes' => '2027-02', 'demanda' => $nada, 'ficha' => []] + Calificacion::de($nada, [], 'Arriendo', $creada, $corte)];
$k = array_column($R::caracterizar($bs, 'Arriendo'), null, 'clave');
ok([$k['sector']['no_aplican'], $k['sector']['sin_definir'], $k['sector']['aplicables'], $k['sector']['cobertura_aplicables_pct']] === [1, 1, 1, 0.0], 'el sector solo se mide en lo comercial');
ok($k['habitaciones']['no_aplican'] === 1 && $k['habitaciones']['declarado'] + $k['habitaciones']['indicio'] + $k['habitaciones']['anuncio'] + $k['habitaciones']['sin_dato'] === 3, 'las cuatro fuentes siguen sumando las búsquedas');
$s = Calificacion::resumen($bs);
ok($s['busquedas'] === 3 && $s['calificadas'] + $s['con_excepcion'] + $s['pendientes'] === 3 && $s['con_excepcion'] === 1 && count($s['por_mes']) === 2 && $s['por_mes'][0]['busquedas'] === 2, 'calificadas, con excepción y pendientes suman las búsquedas');
ok(Calificacion::resumen([])['busquedas'] === 0 && Calificacion::resumen($bs) === Calificacion::resumen($bs), 'sin búsquedas no falla y repetir da lo mismo');

$vig = $R::vigentes([['id_ticket' => 7, 'campo' => 'presupuesto', 'estado' => 'obligatorio', 'valor' => '{"min":null,"max":460000000}', 'fecha' => '100'], ['id_ticket' => 7, 'campo' => 'habitaciones', 'estado' => 'obligatorio', 'valor' => '3', 'fecha' => '100'], ['id_ticket' => 7, 'campo' => 'operacion', 'estado' => 'confirmado', 'valor' => '{"de":"Venta","a":"Arriendo"}', 'fecha' => '200']]);
ok(!isset($vig[7]['presupuesto']) && $vig[7]['habitaciones']['valor'] === 3, 'al cambiar de operación el presupuesto se pregunta otra vez');
ok($reglas['rango_presupuesto'] === ['Arriendo' => [DemandaArriendo::CANON_MINIMO, DemandaArriendo::CANON_MAXIMO], 'Venta' => [DemandaArriendo::PRECIO_VENTA_MINIMO, DemandaArriendo::PRECIO_VENTA_MAXIMO]], 'los rangos de presupuesto del panel son los de Reportes');

// La misma necesidad en arriendo y compra
$f = fn($t, $campo, $estado, $valor, $fecha) => ['id_ticket' => $t, 'campo' => $campo, 'estado' => $estado, 'valor' => $valor === null ? '' : json_encode($valor), 'fecha' => (string) $ts($fecha)];
$filas = [$f(12, 'necesidad', 'confirmado', 20, '2027-01-06 10:00:00'), $f(30, 'necesidad', 'confirmado', 31, '2027-01-06 10:00:00'), $f(30, 'necesidad', 'por_confirmar', null, '2027-01-09 10:00:00')];
ok($N::vinculos($filas) === [[12, 20]] && $N::vinculos($filas, $ts('2027-01-07 00:00:00')) === [[12, 20], [30, 31]], 'vale el último vínculo, y a un corte el de entonces');
$raices = $N::raices($N::vinculos($filas), [12 => 10, 20 => 20]);
ok($raices === [10 => 10, 20 => 10], 'la raíz es la primera búsqueda de la cadena, también tras un traslado');
ok($N::consolidar(['Arriendo' => [10, 11], 'Venta' => [20, 21]], $raices) === ['arriendo' => 2, 'venta' => 2, 'en_ambas' => 1, 'unicas' => 3], 'una por operación y una sola al consolidar');
ok($N::idNecesidad(10) === $N::idNecesidad(10) && $N::idNecesidad(10) !== $N::idNecesidad(11), 'identificador estable');

// Cambio de compra a arriendo después del corte
$cam = $N::cambios([$f(7, 'operacion', 'confirmado', ['de' => 'Venta', 'a' => 'Arriendo'], '2027-02-10 10:00:00')]);
ok($N::operacionAl('Arriendo', $cam[7], $ts('2027-01-31 23:59:59')) === 'Venta' && $N::operacionAl('Arriendo', $cam[7], $ts('2027-02-28 23:59:59')) === 'Arriendo', 'el corte anterior conserva lo que buscaba');
ok($N::movidas($cam, 'Venta', $ts('2027-01-31 23:59:59')) === ['entran' => [7], 'salen' => []] && $N::movidas($cam, 'Arriendo', $ts('2027-01-31 23:59:59')) === ['entran' => [], 'salen' => [7]] && $N::movidas($cam, 'Venta', $ts('2027-03-01 00:00:00')) === ['entran' => [], 'salen' => []], 'a ese corte sale en compra y no en arriendo');
ok($N::operacion('Arriendo', $cam[7], null)['solicitada'] === 'Venta' && $N::operacion('Venta', [], null) === ['solicitada' => 'Venta', 'vigente' => 'Venta', 'al_corte' => 'Venta', 'cambios' => []], 'operación solicitada y vigente');

// La regla de gerencia (versión 2) con lo que dice la tarea
$g = ['contacto' => true, 'responsable' => true, 'proxima_accion' => true, 'abierta' => true];
$t = ['_ID' => 9, 'barrio' => 'Manga', 'presupuesto' => '2000000'];
$ficha = ['fecha_mudanza' => $x('deseable', '2027-03-01'), 'calificacion' => $x('confirmado', ['version' => 2], '2027-01-08 09:00:00')];
$d = $R::aplicar(DemandaArriendo::demanda($t, null, [], [], [], $creada), $ficha, $creada, 'Arriendo');
$c = Calificacion::de($d, $ficha, 'Arriendo', $creada, $ts('2027-02-01 10:00:00'), $g)['calificacion'];
ok($c['version_reglas'] === 2 && $c['estado'] === 'calificada' && substr($c['calificada_en'], 0, 10) === '2027-01-08', 'con contacto, barrio, presupuesto, plazo, responsable y próximo paso está calificada, y conserva desde cuándo');
$c = Calificacion::de($d, $ficha, 'Arriendo', $creada, $ts('2027-02-01 10:00:00'), ['proxima_accion' => false] + $g)['calificacion'];
ok($c['estado'] === 'pendiente' && $c['campos_pendientes'] === ['proxima_accion'] && $c['calificada_en'] !== null, 'sin próximo paso vuelve a pendiente, pero la fecha en que se calificó no se pierde');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
