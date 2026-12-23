<?php
// php tests/LlamadasVinculadasTest.php — llamadas de cada tarea, comisionistas y búsquedas repetidas (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$L = 'LlamadasVinculadas';
$ts = fn($f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$m = fn($valor, $fuente, $f = '2026-12-24 10:00') => ['valor' => $valor, 'fuente' => $fuente, 'fecha' => $ts($f)];

// --- La marca
$r = $L::marca('No', null);
ok($r['es_comisionista'] === null && $r['origen_marca'] === 'automatico' && $r['valor_registrado'] === 'No' && $r['fecha_validacion'] === null, 'el No que ponía el formulario queda sin confirmar');
ok($L::marca('Si', null)['es_comisionista'] === true && $L::marca('Si', null)['origen_marca'] === 'declaracion', 'un Si de antes es una declaración, no una verificación');
ok($L::marca('', null) === ['es_comisionista' => null, 'origen_marca' => 'sin_registro', 'valor_registrado' => null, 'fecha_marca' => null, 'fecha_validacion' => null], 'sin registro: null');
ok($L::marca('Por confirmar', $m('Por confirmar', 'sin_respuesta'))['es_comisionista'] === null, 'por confirmar: null');
ok($L::marca('Si', $m('Si', 'automatico'))['es_comisionista'] === null, 'lo que solo leyó la IA no se da por cierto');
$r = $L::marca('No', $m('No', 'declaracion'));
ok($r['es_comisionista'] === false && $r['fecha_validacion'] === null && substr($r['fecha_marca'], 0, 10) === '2026-12-24', 'lo que dijo el cliente es false, sin fecha de validación');
$r = $L::marca('Si', $m('Si', 'verificacion'));
ok($r['es_comisionista'] === true && substr($r['fecha_validacion'], 0, 10) === '2026-12-24', 'comprobado: con su fecha de validación');
ok($L::marca('Si', $m('No', 'verificacion'))['origen_marca'] === 'declaracion', 'una marca de otro valor no describe el de hoy');

// --- De la tarea o del contacto
$l = fn($id, $x) => ['id' => 'll:' . $id] + $x;
$r = $L::intermediacion([$l(1, $L::marca('Si', $m('Si', 'verificacion'))), $l(2, $L::marca('No', $m('No', 'declaracion')))]);
ok($r['es_comisionista'] === true && $r['origen_marca'] === 'verificacion' && $r['id_llamada'] === 'll:1' && $r['contradictoria'] === true, 'manda lo comprobado y dice que hay otra respuesta');
ok($L::intermediacion([$l(1, $L::marca('No', null)), $l(2, $L::marca('', null))])['es_comisionista'] === null, 'sin respuestas confirmadas: null');
ok($L::intermediacion([])['es_comisionista'] === null, 'sin llamadas: null');

// --- Contactos con dos búsquedas
$t = fn($id, $tel, $fecha, $estado = 'Desistido') => ['_ID' => $id, 'celular_solicitante' => $tel, 'fecha' => $ts($fecha), 'estado_comercial' => $estado];
$filas = [$t(8786, '300 000 0001', '2026-05-01'), $t(8984, '+57 3000000001', '2026-07-01'), $t(9000, '3000000002', '2026-05-01', 'Trasladado'), $t(9001, '3000000002', '2026-05-03'), $t(9100, '3000000003', '2026-05-01')];
$b = DemandaArriendo::busquedas($filas);
$rep = $L::repetidos($filas, $b);
ok($rep === ['tel:3000000001' => [8786 => [8786], 8984 => [8984]]], 'dos búsquedas del mismo teléfono, con y sin 57; un traslado no es otra búsqueda');
$s = $L::resumen($rep);
ok($s['contactos'] === 1 && $s['busquedas'] === 2 && $s['tareas'] === 2 && $s['por_base'] === ['tel' => 1] && !isset($s['intermediacion']), 'resumen con solo cantidades');
$s = $L::resumen($rep, ['tel:3000000001' => ['es_comisionista' => null, 'origen_marca' => null]], [8786 => ['k_a'], 8984 => ['k_a']]);
ok($s['intermediacion']['por_confirmar'] === 1 && $s['contactos_con_entrega'] === 1 && $s['contratos_entregados'] === 1, 'un mismo contrato en dos tareas es una entrega y repetirse no confirma nada');
ok($L::resumen($rep, [], [8786 => ['k_a'], 8984 => ['k_b']])['contratos_entregados'] === 2, 'dos contratos distintos son dos entregas');
ok($L::conMismaLlamada($rep, [8786 => [5], 8984 => [5]]) === 1 && $L::conMismaLlamada($rep, [8786 => [5], 8984 => [6]]) === 0 && $L::conMismaLlamada($rep, []) === 0, 'dos búsquedas abiertas con la misma llamada');
ok($L::resumen($rep, [], [], [8786 => [5], 8984 => [5, 6]])['contactos_con_la_misma_llamada'] === 1, 'y sale en el resumen');
ok(json_encode($L::resumen([])['por_base']) === '{}', 'sin repetidos, el mismo formato');

ok($L::relacion('posterior', 'inferida', 'coincide') === 'sin_fecha' && $L::relacion('posterior', 'inferida', 'solo_llamada') === 'posterior' && $L::relacion('posterior', 'real', 'coincide') === 'posterior' && $L::relacion('origen', 'inferida', 'coincide') === 'origen', 'la llamada que creó la tarea, sin su fecha, no sale como posterior');

// --- Lo que no cuadra
$con = ['ref' => 'i_1', 'tipo' => 'Local', 'barrio' => 'Getsemaní', 'ficha' => ['tipo' => 'Local', 'barrio' => 'Getsemani', 'comprobada' => false]];
$lla = fn($id, $ref, $tipo, $barrio, $rel = 'origen') => ['id' => $id, 'relacion' => $rel, 'inmueble' => ['ref' => $ref, 'tipo' => $tipo, 'barrio' => $barrio]];
$d = $L::discrepancias($con, [$lla('ll:1', 'i_1', 'Apartamento', 'getsemaní')]);
ok(count($d) === 1 && $d[0]['campo'] === 'tipo_inmueble' && $d[0]['contra'] === 'llamada' && $d[0]['en_llamada'] === 'Apartamento' && $d[0]['id_llamada'] === 'll:1', 'la llamada dice otro tipo; el barrio sin tilde es el mismo');
ok($L::discrepancias($con, [$lla('ll:1', 'i_2', 'Casa', 'Crespo')])[0]['campo'] === 'inmueble', 'otro inmueble: una sola discrepancia');
ok($L::discrepancias($con, [$lla('ll:1', null, 'Casa', 'Crespo', 'anterior'), $lla('ll:2', null, null, null)]) === [], 'una llamada de otra búsqueda o sin datos no es discrepancia');
ok($L::discrepancias(['ficha' => ['tipo' => 'Casa', 'barrio' => null]] + $con, [])[0]['contra'] === 'ficha', 'la ficha dice otro tipo');

// --- La ficha en su fecha
$hoy = ['tipo_inmueble' => 'Local', 'barrio' => 'Getsemaní'];
$cam = ['tipo_inmueble' => [[$ts('2026-12-23'), 'Apartamento']]];
ok($L::fichaEn($hoy, $cam, $ts('2026-12-21'), $ts('2026-12-22')) === ['tipo' => 'Apartamento', 'barrio' => 'Getsemaní', 'comprobada' => true], 'antes del cambio: lo que decía la ficha');
ok($L::fichaEn($hoy, $cam, $ts('2026-12-21'), $ts('2026-12-24'))['tipo'] === 'Local', 'después del cambio: lo de hoy');
ok($L::fichaEn($hoy, [], $ts('2026-12-21'), $ts('2026-06-01'))['comprobada'] === false, 'antes del historial no se puede comprobar');
ok($L::fichaEn(null, [], null, null) === null, 'inmueble que ya no existe: null');

// --- Acceso y privacidad
ok($L::permitido('gerencia') && !$L::permitido('consultor') && !$L::permitido('equipo'), 'solo gerencia');
ok($L::idContrato(77) === $L::idContrato(77) && $L::idContrato(77) !== $L::idContrato(78) && strpos($L::idContrato(77), '77') !== 0 && preg_match('/^k_[0-9a-f]{16}$/', $L::idContrato(77)) === 1, 'contrato opaco y estable');
$panel = @file_get_contents(__DIR__ . '/../../../control-servicios-comerciales/src/Commercial/Calls/BrokerMarks.php');
if ($panel) {
  preg_match("/TABLE = '([^']+)'/", $panel, $tabla);
  preg_match_all("/public const (?:AUTOMATIC|DECLARED|VERIFIED|UNKNOWN) = '([^']+)'/", $panel, $f);
  ok($tabla[1] === $L::MARCAS && $f[1] === $L::FUENTES, 'la tabla y las fuentes son las del panel comercial');
}

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "LlamadasVinculadasTest: todo bien\n";
