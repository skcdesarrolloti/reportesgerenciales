<?php
// php tests/ReportePortalesTest.php — conciliación de anuncios en portales (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ReportePortales.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$RP = 'ReportePortales';
$inm = fn(array $x = []) => $x + ['codigo' => '100', 'estado' => 'Publico', 'publico' => true, 'modalidad' => 'arriendo', 'tipo' => 'Apartamento', 'barrio' => 'Manga',
  'canon' => 2000000, 'precio_venta' => null, 'administracion' => 300000, 'modificado' => 1000, 'contrato_vigente' => false];
$mixto = fn(array $x = []) => $inm($x + ['modalidad' => 'mixta', 'precio_venta' => 400000000]);
$sinLeer = ['operaciones' => [], 'administracion' => null, 'fotos' => null, 'destacado' => null, 'activo' => null];
$reg = fn(array $x = []) => $x + ['codigo' => '100', 'variante' => 'default', 'estado' => 'synced', 'external_id' => 'e1', 'url' => null, 'error' => null,
  'observado' => $sinLeer, 'confirmado' => 2000, 'intento' => 2000, 'intentos' => 1];
$lee = fn(array $ops, $activo = null) => ['observado' => ['operaciones' => $ops, 'activo' => $activo] + $sinLeer];
$clases = fn(array $filas) => array_map(fn($f) => ($f['operacion'] ?? '-') . ':' . $f['clase'], $filas);

// --- Elegibles
ok($RP::elegibles($inm()) === ['arriendo' => 2000000], 'público en arriendo con canon');
ok($RP::elegibles($mixto()) === ['arriendo' => 2000000, 'venta' => 400000000], 'mixto: dos operaciones');
ok($RP::elegibles($mixto(['contrato_vigente' => true])) === ['venta' => 400000000], 'mixto ocupado: solo venta');
ok($RP::elegibles($inm(['publico' => false])) === [] && $RP::elegibles($inm(['canon' => null])) === [], 'no público o sin precio: no elegible');

// --- Lo que respondió cada portal
$o = $RP::observado('fincaraiz', ['listing_verification' => ['offer' => 'sell', 'price' => 350000000, 'status' => 4, 'administration' => ['price' => 200000], 'photos' => [1, 2]]]);
ok($o['operaciones'] === ['venta' => 350000000] && $o['activo'] === true && $o['administracion'] === 200000 && $o['fotos'] === 2, 'Finca Raíz: venta activa con precio');
$o = $RP::observado('proppit', json_encode(['response' => ['data' => ['operations' => [['type' => 'rent', 'price' => ['value' => 1500000]]], 'isBoosted' => true]]]));
ok($o['operaciones'] === ['arriendo' => 1500000] && $o['destacado'] === true && $o['activo'] === null, 'Proppit: canon y destacado; no dice si está activo');
$o = $RP::observado('ciencuadras', ['property_check' => ['message' => [['transactionTypeId' => 3, 'sellingPrice' => '400000000', 'leasingFee' => '2000000', 'active' => 'Activo']]]]);
ok($o['operaciones'] === ['venta' => 400000000, 'arriendo' => 2000000] && $o['activo'] === true, 'Ciencuadras: un aviso con las dos operaciones');
ok($RP::observado('proppit', '{"response":{"ok":false,"data":{"error":"x"}}}') === $sinLeer && $RP::observado('fincaraiz', null) === $sinLeer, 'sin datos del portal: null, no cero');

// --- Clases
ok($clases($RP::evaluar('proppit', $inm(), [$reg($lee(['arriendo' => 2000000]))])) === ['arriendo:coincide'], 'mismo precio: coincide');
ok($clases($RP::evaluar('proppit', $inm(), [$reg($lee(['arriendo' => 1900000]))])) === ['arriendo:precio_distinto'], 'precio distinto');
$f = $RP::evaluar('ciencuadras', $inm(), [$reg()]);
ok($clases($f) === ['arriendo:coincide'] && $f[0]['precio_portal'] === null, 'publicado sin precio leído: coincide sin verificar el precio');
$f = $RP::evaluar('fincaraiz', $inm(), []);
ok($clases($f) === ['arriendo:ausente'] && $f[0]['motivo'] === 'nunca_enviado', 'elegible sin registro: ausente');
ok($RP::evaluar('fincaraiz', $inm(), [$reg(['estado' => 'paused'])])[0]['motivo'] === 'pausado_en_el_panel', 'pausado y público: ausente');
$f = $RP::evaluar('fincaraiz', $inm(), [$reg(['estado' => 'error', 'external_id' => null, 'error' => '{"listings":[{"error":{"status":{"description":"No quota"}}}]}'])]);
ok($clases($f) === ['arriendo:rechazado'] && $f[0]['motivo'] === 'sin_cupo', 'rechazado por cupo: no cuenta también como ausente');
ok($clases($RP::evaluar('fincaraiz', $inm(), [$reg(['estado' => 'pending'])])) === ['arriendo:en_proceso'], 'enviado sin respuesta: en proceso');
ok($clases($RP::evaluar('proppit', $inm(['publico' => false, 'estado' => 'Arrendado']), [$reg()])) === ['arriendo:retiro_pendiente'], 'arrendado y aún publicado: retiro pendiente');
ok($RP::evaluar('proppit', $inm(['publico' => false]), [$reg(['estado' => 'paused'])]) === [], 'retirado y pausado: sin hallazgo');
ok($clases($RP::evaluar('proppit', $inm(['contrato_vigente' => true]), [$reg()])) === ['arriendo:contrato_vigente'], 'público con contrato entregado y anunciado');
ok($clases($RP::evaluar('proppit', null, [$reg()])) === ['-:por_homologar'], 'registro sin inmueble: por homologar');
ok($clases($RP::evaluar('fincaraiz', $inm(), [$reg($lee(['arriendo' => 2000000], false))])) === ['arriendo:ausente'], 'el portal lo da por inactivo: ausente');

// --- Publicación mixta según el portal
ok($clases($RP::evaluar('fincaraiz', $mixto(), [$reg($lee(['arriendo' => 2000000]))])) === ['arriendo:coincide'], 'Finca Raíz: un aviso basta, venta no es faltante');
ok($clases($RP::evaluar('fincaraiz', $mixto(), [])) === ['arriendo:ausente'], 'Finca Raíz: falta un solo aviso');
ok($clases($RP::evaluar('ciencuadras', $mixto(), [$reg()])) === ['arriendo:coincide', 'venta:coincide'], 'Ciencuadras: un aviso cubre las dos');
ok($clases($RP::evaluar('mercadolibre', $mixto(), [$reg(['variante' => 'rent'])])) === ['arriendo:coincide', 'venta:ausente'], 'Mercado Libre: falta el aviso de venta');
ok($clases($RP::evaluar('fincaraiz', $mixto(['contrato_vigente' => true]), [$reg($lee(['arriendo' => 2000000]))])) === ['arriendo:contrato_vigente', 'venta:ausente'],
  'mixto ocupado anunciado en arriendo: contrato vigente y falta venta');

// --- Portal completo y resumen
$filas = $RP::conciliarPortal('proppit', ['100' => $inm(), '200' => $inm(['codigo' => '200']), '300' => $inm(['codigo' => '300', 'publico' => false])], [$reg($lee(['arriendo' => 2000000])), $reg(['codigo' => '999'])]);
$r = $RP::resumenPortal('proppit', [$reg(), $reg(['codigo' => '999'])], $filas);
ok($r['clases']['coincide'] === 1 && $r['clases']['ausente'] === 1 && $r['clases']['por_homologar'] === 1 && array_sum($r['clases']) === 3, 'cada fila tiene una sola clase');
ok($r['precio_verificado'] === ['publicados' => 1, 'con_precio_del_portal' => 1], 'cuenta los precios verificados');
ok($RP::resumenPortal('mercadolibre', [], [])['clases'] === null, 'portal sin registros: pendiente, no cero');
ok($RP::cambioSinEnviar($inm(['modificado' => 3000]), $reg()) === true && $RP::cambioSinEnviar($inm(), $reg(['confirmado' => null])) === null, 'cambio de la ficha sin enviar');

// --- Causas y cupos
ok($RP::causa('... sellAndRentNotSupported ...') === 'venta_y_arriendo_no_admitidos' && $RP::causa('Faltan coordenadas.') === 'ubicacion', 'causas del rechazo');
ok($RP::causa('') === 'sin_detalle' && $RP::causa('algo raro') === 'otra', 'causa desconocida');
$c = $RP::productos(['finca_raiz_silver' => 50], ['finca_raiz_silver' => 45], [], null);
ok($c[0]['sin_asignar'] === 5 && $c[0]['contratados'] === null && $c[0]['uso_pct'] === null && $c[1]['limite_interno'] === null, 'cupos: sin contrato queda pendiente');
ok(OfertaCobertura::ref('100') === OfertaCobertura::ref('100') && strpos(OfertaCobertura::ref('100'), 'i_') === 0, 'la referencia es la misma de la cobertura');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
