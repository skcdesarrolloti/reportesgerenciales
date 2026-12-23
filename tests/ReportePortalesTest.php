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
// --- Primer canal
$tarea = fn($id, $medio, $x = []) => $x + ['_ID' => $id, 'medio' => $medio, 'estudios' => 0, 'aprobado' => 0, 'vinculado' => 0];
$org = fn($tc, $fc, $st, $as = [], $leads = 0) => ['ticket_channel' => $tc, 'first_channel' => $fc, 'status' => $st, 'assisting' => json_encode($as), 'leads' => $leads];
$filasO = [$tarea(1, 'Finca Raíz', ['estudios' => 1, 'aprobado' => 1, 'vinculado' => 1]), $tarea(2, 'Finca Raíz'), $tarea(3, 'Finca Raíz', ['estudios' => 1]), $tarea(4, 'Aviso'), $tarea(5, 'Proppit'), $tarea(6, 'Cien Cuadras')];
$ro = $RP::resumenOrigen($filasO, [1 => ['origen' => 1], 2 => ['origen' => 2], 3 => ['origen' => 2]],
  [1 => $org('fincaraiz', 'proppit', 'confirmed', ['fincaraiz'], 1), 2 => $org('fincaraiz', 'fincaraiz', 'confirmed'), 4 => $org('Aviso', 'Aviso', 'pending'), 5 => $org('proppit', 'fincaraiz', 'ambiguous')], ['proppit' => 1000, 'fincaraiz' => null]);
$cn = array_column($ro['canales'], null, 'canal');
ok($ro['total']['busquedas'] === 5 && $ro['total']['otro_canal_primero'] === 1 && $ro['total']['sin_confirmar'] === 1 && $ro['total']['sin_contacto'] === 1 && $ro['total']['sin_calcular'] === 1, 'origen: una búsqueda trasladada cuenta una vez');
ok($cn['Proppit']['primero'] === 1 && $cn['Proppit']['entregas'] === 1 && $cn['Proppit']['costo_por_entrega'] === 1000 && $cn['Proppit']['sin_confirmar'] === 1, 'origen: la entrega es del canal que llegó primero');
ok($cn['Finca Raíz']['por_tarea'] === 2 && $cn['Finca Raíz']['entregas_por_tarea'] === 1 && $cn['Finca Raíz']['primero'] === 1 && $cn['Finca Raíz']['asiste'] === 1 && $cn['Finca Raíz']['estudios'] === 1 && $cn['Finca Raíz']['costo'] === null, 'origen: Finca Raíz asiste y no suma dos veces');
ok(isset($cn['Ciencuadras']) && array_sum(array_column($ro['canales'], 'primero')) + 1 === 5 && array_sum(array_column($ro['canales'], 'entregas')) === 1, 'origen: los primeros más los sin confirmar son el total');
$ct = fn($p, $i, $f, $m) => ['portal' => $p, 'inicio' => $i, 'fin' => $f, 'costo_mensual' => $m];
$cp = $RP::costosPeriodo([$ct('fincaraiz', '2025-09-29', '2026-09-29', 1000), $ct('fincaraiz', '2026-09-29', '2027-09-29', 2000), $ct('proppit', '2026-02-01', '2027-02-01', 500), $ct('ciencuadras', '2026-01-01', '2027-01-01', null)], '2026-01-01', '2026-12-31');
ok($cp['fincaraiz'] > 14900 && $cp['fincaraiz'] < 15200 && $cp['proppit'] === null && $cp['ciencuadras'] === null && $cp['mercadolibre'] === null, 'origen: sin cubrir todo el periodo no hay costo');
$filaContrato = ['portal' => 'fincaraiz', 'name' => 'Plan 700', 'account' => null, 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'cost' => '12000000', 'billing' => 'total', 'evidence' => 'Factura 1',
  'usage' => json_encode([['product' => 'finca_raiz_silver', 'label' => 'Asciende tu anuncio', 'cycle' => 'month', 'quantity' => 56, 'used' => 35, 'remaining' => 21, 'over' => 0, 'percent' => 62.5, 'source' => 'reading', 'as_of' => '2026-12-22T07:30:00+00:00', 'renews_on' => '2026-12-29', 'unused_projection' => 10],
    ['product' => 'avisos', 'label' => 'Anuncios publicados', 'cycle' => 'simultaneous', 'quantity' => 700, 'used' => null, 'remaining' => null, 'over' => null, 'percent' => null, 'source' => null, 'as_of' => null, 'renews_on' => null, 'unused_projection' => null]])];
$con = $RP::contratos([$filaContrato], '2026-12-22');
ok($con[0]['estado'] === 'por_vencer' && $con[0]['dias_restantes'] === 10 && $con[0]['costo_mensual'] === 1000000 && $con[0]['productos'][0]['fuente'] === 'portal', 'contratos: vigencia, costo al mes y fuente');
ok($con[0]['productos'][1]['usados'] === null && $con[0]['productos'][1]['uso_pct'] === null && $RP::contratos(null, '2026-12-22') === null, 'contratos: lo que no se sabe queda null');
$cc = $RP::conContrato($c, $con);
ok($cc[0]['contratados'] === 56 && $cc[0]['consumidos'] === 35 && $cc[0]['saldo'] === 21 && $cc[0]['estado'] === 'contrato_registrado' && $cc[0]['limite_interno'] === 50 && $cc[1]['estado'] === 'pendiente_contrato', 'contratos: llenan solo su producto');
$vencido = $RP::contratos([['ends_on' => '2026-12-01'] + $filaContrato], '2026-12-22');
ok($vencido[0]['estado'] === 'vencido' && $RP::conContrato($c, $vencido)[0]['contratados'] === null, 'contratos: uno vencido no cuenta');
ok($c[0]['sin_asignar'] === 5 && $c[0]['contratados'] === null && $c[0]['uso_pct'] === null && $c[1]['limite_interno'] === null, 'cupos: sin contrato queda pendiente');
$cupo = ['contracted' => 700, 'used' => 700, 'remaining' => 0, 'products' => [['type' => 'FEATURED', 'identifier' => '_DESTACADO_GOLD_', 'name' => 'Destacado Gold', 'remaining' => 0],
  ['type' => 'TURBO', 'identifier' => 'TURBO_X1', 'name' => 'Asciende tu anuncio', 'remaining' => 54]]];
$c = array_column($RP::conSaldo($c, ['cupo' => $cupo]), null, 'clave');
ok($c['finca_raiz_gold']['saldo'] === 0 && $c['finca_raiz_gold']['contratados'] === null && $c['finca_raiz_silver']['saldo'] === null && $c['proppit_promocionados']['saldo'] === null, 'saldo del proveedor: solo el que informa, y cero no es null');
$p = $RP::cupoProveedor('fincaraiz', $cupo, null)['paquetes'];
ok(count($p) === 3 && $p[0]['uso_pct'] === 100.0 && $p[2]['unidad'] === 'ascenso_por_uso' && $p[2]['saldo'] === 54, 'cupo del proveedor: avisos y destacados por separado');
ok(OfertaCobertura::ref('100') === OfertaCobertura::ref('100') && strpos(OfertaCobertura::ref('100'), 'i_') === 0, 'la referencia es la misma de la cobertura');

// --- Resultados
$l = fn($p, $h, $o, $c = '1') => ['portal' => $p, 'code' => $c, 'persona' => $h, 'primero' => $o];
$r = $RP::resumenResultados([['portal' => 'fincaraiz', 'impresiones' => null, 'visitas' => '100', 'contactos' => '4', 'costo' => '1000']],
  [$l('fincaraiz', 'a', 'fincaraiz|1'), $l('ciencuadras', 'a', 'fincaraiz|1'), $l('ciencuadras', 'b', 'ciencuadras|0', null), $l('ciencuadras', null, null)]);
$p = array_column($r['portales'], null, 'portal');
ok($r['personas'] === 2 && $r['personas_en_varios_portales'] === 1 && $p['fincaraiz']['primer_origen'] === 1 && $p['ciencuadras']['primer_origen'] === 0, 'resultados: personas distintas y primer origen');
ok($p['fincaraiz']['costo_por_contacto'] === 250 && $p['fincaraiz']['impresiones'] === null && $p['ciencuadras']['contactos'] === 3 && $p['proppit']['contactos'] === null, 'resultados: lo no cargado es null');

// --- 7A.1: tres contactos de arriendo, dos de venta y uno mixto
$inv7 = ['1' => ['modalidad' => 'arriendo'], '2' => ['modalidad' => 'venta'], '3' => ['modalidad' => 'mixta']];
$seis = [];
foreach (['1' => ['a', 'b', 'c'], '2' => ['a', 'd'], '3' => ['e']] as $codigo => $gente) foreach ($gente as $g) $seis[] = $l('proppit', $g, 'proppit|1', (string) $codigo) + ['operacion' => $RP::operacionContacto((string) $codigo, $inv7)];
$cif = [['portal' => 'proppit', 'impresiones' => '900', 'visitas' => '80', 'contactos' => '6', 'costo' => '600']];
$de = fn($op) => array_column($RP::resumenResultados($cif, $seis, $op)['portales'], null, 'portal')['proppit'];
ok($de(null)['contactos'] === 6 && $de('arriendo')['contactos'] === 3 && $de('venta')['contactos'] === 2 && $de(null)['por_operacion'] === ['arriendo' => 3, 'venta' => 2, 'sin_identificar' => 1], '7A.1: empresa 6, líneas 3 y 2, y 1 sin identificar');
ok($de(null)['personas'] === 5 && $de('arriendo')['personas'] === 3 && $de('venta')['personas'] === 2, '7A.1: las personas se cuentan de nuevo en cada vista');
ok($de('arriendo')['visitas'] === null && $de('arriendo')['costo'] === null && $de('arriendo')['empresa'] === ['impresiones' => 900, 'visitas' => 80, 'contactos' => 6, 'costo' => 600] && $de('arriendo')['costo_distribuido'] === false, '7A.1: visitas y costo quedan en la empresa, no se reparten');
$solo = array_column($RP::resumenResultados([], [$seis[0]], 'venta')['portales'], null, 'portal');
ok($solo['proppit']['contactos'] === 0 && $solo['fincaraiz']['contactos'] === null, '7A.1: cero medido y sin archivo no son lo mismo');
ok($RP::operacionContacto(null, $inv7) === 'sin_identificar' && $RP::operacionContacto('99', $inv7) === 'sin_identificar', '7A.1: sin inmueble conocido queda sin identificar');

// --- 7A.2: enero a marzo con febrero ausente
$carga = fn($m, $q = 'cifras', $p = 'proppit') => ['portal' => $p, 'mes' => $m, 'que' => $q, 'cuando' => 1800000000];
$x = array_column($RP::conCarga($RP::resumenResultados([], []), [$carga('2026-01'), $carga('2026-03', 'contactos')], '2026-01', '2026-03', '2026-12')['portales'], 'carga', 'portal');
ok($x['proppit']['estado'] === 'parcial' && $x['proppit']['pendientes'] === ['2026-02'] && $x['proppit']['recibidos'] === ['2026-01', '2026-03'] && $x['fincaraiz']['estado'] === 'sin_carga', '7A.2: dice que falta febrero');
$x = array_column($RP::conCarga($RP::resumenResultados([], []), [$carga('2026-11')], '2026-11', '2027-02', '2026-12')['portales'], 'carga', 'portal')['proppit'];
ok($x['solicitados'] === ['2026-11', '2026-12'] && $x['mes_en_curso'] === '2026-12', '7A.2: no pide meses que aún no empiezan');
$cero = array_column($RP::resumenResultados([['portal' => 'proppit', 'impresiones' => null, 'visitas' => null, 'contactos' => '0', 'costo' => '500']], [])['portales'], null, 'portal')['proppit'];
ok($cero['contactos'] === 0 && $cero['costo_por_contacto'] === null, '7A.2: cero contactos se conserva y no calcula costo por contacto');

// --- 7A.3: un anuncio con dos operaciones
$an = fn($id, array $ops) => ['ref' => $id, 'operaciones' => array_map(fn($o) => ['operacion' => $o], $ops)];
$todos = [$an('a', ['arriendo']), $an('b', ['arriendo', 'venta']), $an('c', ['venta']), $an('d', []), $an('e', ['arriendo'])];
ok($RP::totalesPorOperacion($todos) === ['empresa' => 5, 'arriendo' => 3, 'venta' => 2, 'sin_identificar' => 1], '7A.3: uno con dos operaciones sale en cada vista y una vez en la empresa');
ok(array_column($RP::porOperacion($todos, 'arriendo'), 'ref') === ['a', 'b', 'e'] && count($RP::porOperacion($todos, null)) === 5, '7A.3: filtra antes de paginar');

// --- Lectura diaria del portal
$v = fn(array $x = []) => $x + ['referencia' => 'r1', 'codigo' => '100', 'operacion' => null, 'activo' => true, 'copias' => 1, 'precio_venta' => null, 'canon' => null,
  'administracion' => null, 'fotos' => null, 'destacado' => null, 'url' => null, 'primera_vista' => 1000, 'ultima_vista' => 2000, 'retirado' => null];
$inv = ['100' => $inm(), '200' => $inm(['codigo' => '200']), '300' => $inm(['codigo' => '300', 'publico' => false, 'estado' => 'Arrendado'])];
$leidos = [$v(['copias' => 3]), $v(['referencia' => 'r1b']), $v(['referencia' => 'r3', 'codigo' => '300']), $v(['referencia' => 'rx', 'codigo' => null])];
$f = $RP::conciliarLectura('ciencuadras', $inv, $leidos, 'complete');
$n = array_count_values(array_column($f, 'clase'));
ok($n === ['coincide' => 1, 'duplicado' => 1, 'no_visible' => 1, 'retirado_visible' => 1, 'por_homologar' => 1], 'lectura: visible, duplicado, no visible, retirado aún visible y sin homologar');
ok($RP::duplicados($leidos) === ['inmuebles' => 1, 'copias_adicionales' => 3], 'copias repetidas: 3 en una referencia y 1 en otra son 3 de más');
ok(!in_array('no_visible', array_column($RP::conciliarLectura('ciencuadras', $inv, $leidos, 'partial'), 'clase'), true), 'cobertura parcial: no afirma que falte nada');
ok($RP::conciliarLectura('proppit', ['100' => $inm()], [$v(['operacion' => 'rent', 'canon' => 1900000])], 'references')[0]['clase'] === 'precio_distinto', 'precio distinto visto en el portal');
$lec = ['valida' => ['fecha' => 100000, 'estado' => 'partial', 'cobertura' => 'partial', 'anuncios' => 4, 'referencias' => 4, 'fallidos' => 0, 'cupo' => ['contracted' => 700, 'used' => 714, 'remaining' => -14], 'error' => null],
  'ultima' => ['fecha' => 200000, 'estado' => 'error', 'cobertura' => null, 'anuncios' => null, 'referencias' => null, 'fallidos' => 0, 'cupo' => null, 'error' => 'x']];
$r = $RP::resumenLectura('fincaraiz', $lec, $leidos, $f, 100000 + 40 * 3600);
ok($r['estado'] === 'desactualizada' && $r['ultimo_intento']['resultado'] === 'fallida' && $r['clases']['no_visible'] === null, 'fallo posterior: conserva la válida, la marca desactualizada');
ok($r['cupo']['paquetes'][0]['uso_pct'] === 102.0 && $r['cupo']['paquetes'][0]['revisar_exceso'] === true, 'uso sobre lo contratado; más de 100 % se revisa');
$r = $RP::resumenLectura('proppit', null, [], null, 0);
ok($r['estado'] === 'sin_lecturas' && $r['clases'] === null && $r['cupo'] === null, 'sin lecturas: pendiente, no cero');

// --- Alertas de cupos y contratos
$prod = fn(array $x) => $x + ['producto' => 'Gold', 'ciclo' => 'mes', 'contratados' => 28, 'usados' => 10, 'libres' => 18, 'exceso' => 0, 'renueva' => null, 'sin_usar_proyectado' => null];
$con = fn(array $x) => $x + ['portal' => 'fincaraiz', 'estado' => 'vigente', 'fin' => '2027-09-29', 'dias_restantes' => 280, 'costo' => 1000, 'productos' => []];
$lect = fn(string $f) => ['valida' => ['fecha' => strtotime($f), 'anuncios' => 5]];
$ah = strtotime('2026-12-24 08:00');
$al = $RP::alertas([$con(['productos' => [$prod(['sin_usar_proyectado' => 9, 'renueva' => '2026-12-29'])]]),
  $con(['portal' => 'proppit', 'estado' => 'por_vencer', 'dias_restantes' => 1, 'fin' => '2026-12-25', 'productos' => [$prod(['producto' => 'Super', 'ciclo' => 'a_la_vez', 'contratados' => 200, 'usados' => 202, 'libres' => 0, 'exceso' => 2]), $prod(['producto' => 'Dest', 'ciclo' => 'a_la_vez', 'contratados' => 800, 'usados' => 790, 'libres' => 10])]]),
  $con(['portal' => 'ciencuadras', 'costo' => null, 'fin' => '2027-02-04', 'productos' => [$prod(['ciclo' => 'contrato', 'sin_usar_proyectado' => 32])]]), $con(['portal' => 'ciencuadras', 'estado' => 'vencido', 'fin' => '2026-11-04'])],
  ['fincaraiz' => $lect('2026-12-24 02:30'), 'ciencuadras' => $lect('2026-12-22 02:30'), 'mercadolibre' => $lect('2026-12-24 02:30')], '2026-12-24', $ah);
ok(array_map(fn($a) => $a['portal'] . ':' . $a['tipo'], $al) === ['fincaraiz:por_perder', 'proppit:exceso', 'ciencuadras:lectura_atrasada', 'proppit:por_vencer', 'ciencuadras:por_perder', 'mercadolibre:sin_contrato', 'proppit:libres', 'ciencuadras:sin_valor'], 'alertas de lo más urgente a lo menos, sin repetir el contrato viejo');
ok(strpos($al[0]['texto'], 'perderían 9 en 5 días') !== false && $al[3]['texto'] === 'El contrato vence en 1 día.', 'textos con su plazo');
ok(array_column($RP::alertas([$con(['estado' => 'vencido'])], [], '2026-12-24', $ah), 'tipo') === ['vencido'] && $RP::alertas(null, [], '2026-12-24', $ah) === [], 'vencido sin reemplazo avisa; sin la tabla no se inventa nada');

// --- Historial diario y ocupación
$fila = fn($d, $k, $ciclo, $con, $uso, $c = 1) => ['day' => $d, 'contract_id' => $c, 'portal' => 'proppit', 'product' => $k, 'label' => $k, 'cycle' => $ciclo, 'quantity' => $con, 'used' => $uso, 'rejected' => null, 'pending' => 3, 'source' => 'registered', 'as_of' => "$d 04:00:00"];
$h = $RP::historialCupos([$fila('2026-12-23', 'S', 'simultaneous', 100, 50), $fila('2026-12-24', 'S', 'simultaneous', 100, 120), $fila('2026-12-25', 'S', 'simultaneous', 100, null),
  $fila('2026-12-23', 'M', 'month', 28, 20), $fila('2026-12-24', 'M', 'month', 28, 25), $fila('2026-12-25', 'M', 'month', 28, 4)], '2026-12-23', '2026-12-01', '2026-12-26');
$oc = array_column($h['ocupacion'], null, 'clave');
ok($oc['S']['ocupacion_pct'] === 75.0 && $oc['S']['cupos_dia_contratados'] === 200 && $oc['S']['cupos_dia_usados'] === 150 && $oc['S']['dias_con_exceso'] === 1, 'ocupación por cupos-día: el exceso de un día no compensa otro');
ok($oc['S']['dias_con_dato'] === 2 && $oc['S']['dias_sin_dato'] === 2, 'un día sin dato no cuenta como cero');
ok($oc['M']['gastados'] === 9 && $oc['M']['ocupacion_pct'] === null, 'los que se gastan: suma lo activado y vuelve a empezar al renovarse');
ok($h['registra_desde'] === '2026-12-23' && count($h['dias']) === 6 && $h['dias'][2]['libres'] === null && $h['dias'][0]['fecha'] === '2026-12-22T23:00:00-05:00', 'día por día, con lo desconocido en null');
$dosC = $RP::historialCupos([$fila('2026-12-23', 'S', 'simultaneous', 100, 50, 1), $fila('2026-12-23', 'S', 'simultaneous', 50, 50, 2)], '2026-12-23', '2026-12-23', '2026-12-23');
ok($dosC['ocupacion'][0]['cupos_dia_contratados'] === 150 && $dosC['ocupacion'][0]['ocupacion_pct'] === 66.7 && $dosC['ocupacion'][0]['dias_con_dato'] === 1, 'dos contratos el mismo día se suman');
ok($RP::historialCupos(null, null, '2026-12-01', '2026-12-02') === null, 'sin la tabla: null');

echo $fallas ?"\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
