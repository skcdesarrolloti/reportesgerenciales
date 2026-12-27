<?php
// php tests/TerrenoOfrecidoTest.php — terreno ofrecido de los lotes y datos por tipo (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../OfertaCobertura.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}

$casos = json_decode(file_get_contents(__DIR__ . '/../terreno_casos.json'), true)['casos'];
foreach ($casos as $c) {
  $r = TerrenoOfrecido::resolver((float) $c['ficha'] ?: null, $c['precios'], $c['filas'], $c['conjunto_de'] ?? '');
  $e = $c['espera'];
  $bien = $r['estado'] === $e['estado'] && $r['validado'] === $e['validado'] && $r['ofrecida'] == $e['ofrecida'];
  foreach (['arriendo', 'venta'] as $l) if (isset($e[$l])) $bien = $bien && $r['lineas'][$l]['ofrecida'] == $e[$l];
  ok($bien, 'caso: ' . $c['nombre']);
}
$panel = __DIR__ . '/../../../control-servicios-comerciales/resources/inmuebles/terreno-casos.json';
if (is_file($panel)) ok(json_decode(file_get_contents($panel), true)['casos'] === $casos, 'los casos son los mismos del panel');

ok(DatosPorTipo::medida('492.14') === 492.14 && DatosPorTipo::medida('10.380.357') === 10380357.0 && DatosPorTipo::medida('1.875,5') === 1875.5, 'medidas como se escriben en el panel');
ok(DatosPorTipo::medida('000') === null && DatosPorTipo::medida('') === null && DatosPorTipo::medida('-') === null, 'vacío y ceros no son una medida');

$base = ['codigo' => '84367', 'tipo' => 'Lote', 'modalidad' => 'venta', 'canon' => null, 'precio_venta' => 1500000000, 'area_terreno' => '864', 'area' => 120.0, 'ascensor_ficha' => false, 'situacion' => 'disponible'];
$fila = fn($x = []) => $x + ['id' => 7, 'operacion' => '', 'total' => '864.00', 'ofrecida' => '864.00', 'alcance' => 'total', 'codigos' => '', 'base' => 'total_ofrecido', 'fuente' => 'escritura', 'estado' => 'validado', 'huella' => '864|-|1500000000', 'fecha' => strtotime('2026-12-27')];
$sin = DatosPorTipo::deInmueble($base, [], [], null, '');
ok($sin['area_terreno_ofrecida_m2'] === null && $sin['terreno_validado'] === false && $sin['terreno']['superficie_ficha_m2'] === 864.0 && $sin['alcance_oferta'] === 'por_confirmar', 'la ficha sola, o el área construida, nunca valida el terreno');
$con = DatosPorTipo::deInmueble($base, [$fila()], ['frente_m' => ['valor' => '14.5', 'motivo' => '']], null, '');
ok($con['area_terreno_ofrecida_m2'] === 864.0 && $con['terreno_validado'] === true && $con['fuente_terreno'] === 'escritura' && $con['fecha_validacion_terreno'] === '2026-12-27' && $con['frente_m'] === 14.5, 'validado: superficie, fuente y fecha');
ok($con['terreno']['por_operacion']['venta']['version'] === 7 && $con['piso'] === null && $con['ascensor'] === null, 'versión de la oferta; lo que no se sabe es null');
$cj = DatosPorTipo::conjuntos(['67123' => [$fila(['alcance' => 'conjunto', 'codigos' => '67143'])]]);
ok($cj === ['67143' => '67123'], 'el conjunto dice quién lleva a cada lote');
$otro = DatosPorTipo::deInmueble(['codigo' => '67143'] + $base, [], [], null, '67123');
ok($otro['terreno']['estado'] === 'en_conjunto' && $otro['area_terreno_ofrecida_m2'] === null && $otro['terreno']['conjunto_de'] === OfertaCobertura::ref('67123'), 'el total del conjunto no se repite en cada lote');
ok(strpos(json_encode([$otro, DatosPorTipo::deInmueble($base, [$fila(['alcance' => 'conjunto', 'codigos' => '67143'])], [], null, '')]), '671') === false, 'los otros lotes van como ref, sin su código');
$dos = DatosPorTipo::deInmueble(['modalidad' => 'mixta', 'canon' => 116788500, 'precio_venta' => 7585000000, 'area_terreno' => '4100'] + $base, [$fila(['total' => 4100, 'ofrecida' => 4100, 'huella' => '4100|116788500|7585000000']), $fila(['operacion' => 'arriendo', 'total' => 4100, 'ofrecida' => 2050, 'alcance' => 'fraccion', 'huella' => '4100|116788500|7585000000'])], [], null, '');
ok($dos['terreno_validado'] === false && $dos['area_terreno_ofrecida_m2'] === null && $dos['terreno']['por_operacion']['arriendo']['area_ofrecida_m2'] === 2050.0 && $dos['terreno']['por_operacion']['venta']['validado'] === true, 'porciones distintas: por operación y lo común sin validar');

$apto = DatosPorTipo::deInmueble(['tipo' => 'Apartamento', 'ascensor_ficha' => true] + $base, [], ['administracion_incluida' => ['valor' => 'No', 'motivo' => ''], 'altura_m' => ['valor' => 'no_aplica', 'motivo' => 'x']], '4', '');
ok($apto['terreno'] === null && $apto['terreno_validado'] === false && $apto['alcance_oferta'] === null, 'un apartamento no lleva terreno');
ok($apto['piso'] === 4 && $apto['ascensor'] === true && $apto['administracion_incluida'] === false && $apto['no_aplica'] === ['altura_m' => 'x'] && $apto['altura_m'] === null, 'no es una respuesta y no aplica lleva su motivo');
$no = DatosPorTipo::deInmueble(['tipo' => 'Apartamento', 'ascensor_ficha' => true] + $base, [], ['ascensor' => ['valor' => 'No', 'motivo' => '']], '0', '');
ok($no['ascensor'] === false && $no['piso'] === 0, 'lo que se respondió manda sobre las características');

$bodega = DatosPorTipo::deInmueble(['tipo' => 'Bodega', 'carga_ficha' => true] + $base, [], [], null, '');
ok($bodega['acceso_carga'] === true && $bodega['ascensor'] === null, 'la entrada de camiones marcada en las características cuenta');

$r = DatosPorTipo::resumen([['datos_tipo' => $con] + $base, ['datos_tipo' => $dos, 'modalidad' => 'mixta', 'area' => null] + $base, ['datos_tipo' => $sin, 'situacion' => 'no'] + $base, ['datos_tipo' => $apto, 'tipo' => 'Apartamento'] + $base]);
ok($r['lotes']['total'] === 2 && $r['lotes']['venta']['total'] === 2 && $r['lotes']['arriendo']['total'] === 1 && $r['lotes']['validados'] === 1, 'un mixto está en las dos líneas y una vez en el total');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
