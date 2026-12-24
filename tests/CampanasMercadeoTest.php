<?php
// Reglas de campañas y origen de negocios, sin base de datos: php tests/CampanasMercadeoTest.php
require_once __DIR__ . '/../CampanasMercadeo.php';

$fallas = 0;
function ok($si, string $que): void { global $fallas; if (!$si) $fallas++; echo ($si ? 'ok    ' : 'FALLA ') . $que . "\n"; }
$C = 'CampanasMercadeo';
$ts = fn(string $f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$campanas = [
  'CMP-0001' => ['tipo' => 'pagada', 'medios' => ['fincaraiz' => 'Finca Raíz'], 'audiencias' => ['comprador']],
  'CMP-0002' => ['tipo' => 'organica', 'medios' => ['instagram' => 'Instagram', 'facebook' => 'Facebook'], 'audiencias' => ['comprador', 'arrendatario']],
];
$medio = fn(array $m = []) => $m + ['nombre' => 'Proppit', 'codigo' => 'proppit', 'ts' => $ts('2027-01-10'), 'con_hora' => true, 'conocido' => true, 'dudoso' => false, 'asistencias' => []];

// 1. Proppit llegó primero y se digitó después de Finca Raíz: cuatro portales, una raíz, un origen, tres asistencias.
$r = $C::atribuir($medio(['asistencias' => ['Finca Raíz', 'Ciencuadras', 'Metrocuadrado']]), [], $campanas);
ok($r['grupo'] === 'sin_campana' && $r['campana'] === null && $r['medio'] === 'Proppit' && count($r['asistencias_medio']) === 3, 'cuatro portales: un origen y tres asistencias, sin inventar la campaña por el nombre del portal');
$r = $C::atribuir($medio(['asistencias' => ['Finca Raíz']]), [['campana' => 'CMP-0001', 'ts' => $ts('2027-01-12 09:00')]], $campanas);
ok($r['medio'] === 'Proppit' && $r['campana'] === null && $r['asistencias_campana'] === ['CMP-0001'], 'una campaña que llegó después solo ayudó');
$r = $C::atribuir($medio(['nombre' => 'Finca Raíz', 'codigo' => 'fincaraiz']), [['campana' => 'CMP-0001', 'ts' => $ts('2027-01-10 15:00')]], $campanas);
ok($r['grupo'] === 'pagada' && $r['campana'] === 'CMP-0001' && $r['medio'] === 'Finca Raíz' && !$r['asistencias_medio'], 'el mismo día y por el medio de la campaña es el mismo contacto');
$r = $C::atribuir($medio(['asistencias' => ['Finca Raíz']]), [['campana' => 'CMP-0001', 'ts' => $ts('2027-01-09 23:00')]], $campanas);
ok($r['campana'] === 'CMP-0001' && $r['medio'] === 'Finca Raíz' && $r['asistencias_medio'] === ['Proppit'], 'si la campaña fue antes, el portal ayudó, aunque se haya escrito primero');
$r = $C::atribuir($medio(), [['campana' => 'CMP-0002', 'ts' => $ts('2027-01-05')], ['campana' => 'CMP-0001', 'ts' => $ts('2027-01-05')]], $campanas);
ok($r['grupo'] === 'revision' && $r['campana'] === null && count($r['asistencias_campana']) === 2, 'dos campañas en el mismo instante van a revisión');
ok($C::atribuir($medio(['dudoso' => true]), [], $campanas)['grupo'] === 'revision', 'dos portales sin saber cuál fue primero van a revisión');
$r = $C::atribuir($medio(['nombre' => 'WhatsApp', 'codigo' => 'whatsapp', 'conocido' => false]), [], $campanas);
ok($r['grupo'] === 'desconocido' && $r['medio'] === 'WhatsApp', 'WhatsApp dice por dónde escribió, no dónde nos conoció');
$r = $C::atribuir($medio(['nombre' => 'WhatsApp', 'codigo' => 'whatsapp', 'conocido' => false, 'con_hora' => false]), [['campana' => 'CMP-0002', 'ts' => $ts('2027-01-10 10:00')]], $campanas);
ok($r['grupo'] === 'organica' && !$r['asistencias_medio'], 'la referencia dice la campaña aunque haya escrito por WhatsApp');
ok($C::atribuir($medio(), [['campana' => 'CMP-9999', 'ts' => 1]], $campanas)['campana'] === null, 'una campaña que no está en el catálogo no cuenta');

// 2. Ejemplo de control de gerencia: $600.000, 12 calificadas, 2 cierres.
$ahora = $ts('2027-12-01');
$op = fn(array $o = []) => $o + ['calificada' => true, 'excepcion' => false, 'calificada_ts' => $ts('2027-01-15'), 'cierre' => null, 'lineas' => ['arriendo'], 'asistencias' => 0];
$cierre = fn(string $id, string $f, string $l = 'arriendo') => ['id_negocio' => $id, 'ts' => $ts($f), 'linea' => $l];
$ops = array_merge(array_fill(0, 10, $op()), [$op(['cierre' => $cierre('contrato:1', '2027-02-10')]), $op(['cierre' => $cierre('contrato:2', '2027-08-10')])], [$op(['calificada' => false]), $op(['calificada' => false, 'excepcion' => true])]);
$m = $C::medir($ops, $ahora);
$i = $C::indicadores($m, 600000);
ok([$m['oportunidades'], $m['calificadas'], $m['con_excepcion'], $m['cierres']] === [14, 12, 1, 2], 'catorce oportunidades, doce calificadas, dos negocios');
ok($i['costo_por_calificada']['valor'] === 50000 && $i['costo_por_cierre']['valor'] === 300000, '$50.000 por calificada y $300.000 por negocio');
ok($i['productividad']['valor'] === 3.33 && $i['eficacia']['valor'] === null && $i['rentabilidad']['motivo'] !== null, 'negocios por millón; sin meta ni ingreso, null con su motivo');
ok($m['efectividad']['valor'] === 8.3 && $m['efectividad']['maduras'] === 12, 'la efectividad solo cuenta el negocio que cerró dentro de los 90 días');
$sin = $C::indicadores($m, null);
ok($sin['costo_por_calificada']['valor'] === null && $sin['costo_por_cierre']['motivo'] === 'Falta el gasto con soporte' && $sin['productividad']['valor'] === null, 'sin gasto con soporte los costos quedan pendientes, no en cero');
ok($C::indicadores($C::medir([], $ahora), 600000)['costo_por_calificada']['valor'] === null, 'no se divide por cero');
$m = $C::medir([$op(['cierre' => $cierre('venta:9', '2027-02-01', 'venta')]), $op(['cierre' => $cierre('venta:9', '2027-02-01', 'venta')])], $ahora);
ok($m['cierres'] === 1, 'el negocio que une al propietario con el comprador es uno solo');

// 3. Cohortes: las que no han cumplido el plazo se dicen aparte.
$c = $C::cohortes([$op(['cierre' => $cierre('contrato:1', '2027-02-10')]), $op(['calificada_ts' => $ts('2027-10-10')])], ['arriendo'], $ahora);
ok([$c[0]['dias'], $c[0]['maduras'], $c[0]['cierres']] === [30, 2, 1] && [$c[2]['dias'], $c[2]['maduras'], $c[2]['sin_completar']] === [90, 1, 1], 'a 30 días ya se miden las dos; a 90, una todavía no cumple');
$c = $C::cohortes([$op(['lineas' => ['arriendo', 'venta'], 'cierre' => $cierre('venta:1', '2027-02-01', 'venta')])], ['arriendo', 'venta'], $ahora);
ok($c[0]['cierres'] === 0 && $c[3]['linea'] === 'venta' && $c[3]['cierres'] === 1, 'una búsqueda de las dos cierra solo en la línea de su negocio');

// 4. El gasto siempre suma.
$l = fn(array $x) => $x + ['campana' => 'CMP-0001', 'linea' => 'venta', 'tipo' => 'gasto', 'valor' => 900000, 'dias_contratados' => 30, 'dias_usados' => 20];
$costos = [$l([]), $l(['campana' => '', 'valor' => 400000]), $l(['campana' => 'CMP-0002', 'linea' => 'todas', 'valor' => 100000, 'dias_contratados' => 0]), $l(['tipo' => 'ajuste', 'valor' => -50000, 'dias_contratados' => 0])];
foreach ([['', ''], ['venta', ''], ['', 'comprador'], ['arriendo', 'arrendatario']] as [$linea, $publico]) {
  [$g] = $C::gasto($costos, $campanas, $linea, $publico);
  ok($g['asignado'] + $g['ocioso'] + $g['pendiente'] + $g['compartido'] === $g['total'] && $g['ejecutado'] + $g['ajustes'] === $g['total'], "el gasto suma con linea={$linea} y publico={$publico}: {$g['total']}");
}
[$g, $por] = $C::gasto($costos, $campanas, 'venta', '');
ok($g['pendiente'] === 400000 && $g['compartido'] === 100000 && $por['CMP-0001']['asignado'] === 550000 && $por['CMP-0001']['ocioso'] === 300000, 'lo compartido con arriendo no se reparte solo; lo que no se usó queda aparte');

// 5. Solo gerencia.
ok(DemandaArriendo::validarAlcance('sesion', 'gerencia', [], ['permisos' => [], 'perfil' => ['id_empleado' => '9']])['rol'] === 'consultor', 'un consultor/a no puede pedir la consulta como gerencia');
ok(strpos((string) file_get_contents(__DIR__ . '/../CampanasMercadeo.php'), "!== 'gerencia') json(") < strpos((string) file_get_contents(__DIR__ . '/../CampanasMercadeo.php'), 'RespuestaCache::servir'), 'primero se revisa quién es y después se busca lo guardado');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
