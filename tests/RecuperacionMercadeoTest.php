<?php
// php tests/RecuperacionMercadeoTest.php — ingreso de los negocios recuperados por Mercadeo (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../RecuperacionMercadeo.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$R = 'RecuperacionMercadeo';
$ahora = $ts('2027-04-10 10:00');

// --- La cadena: perdida → intervención → reactivación → negocio
$cierre = fn($f, $x = []) => $x + ['id' => 1, 'id_tarea' => 50, 'accion' => 'cierre', 'resultado' => 'R05', 'id_empleado' => '12', 'fecha' => $ts($f)];
$cambio = fn($f, $a, $auto = false, $id = 50) => ['id_tarea' => $id, 'ts' => $ts($f), 'a' => $a, 'automatico' => $auto];
$negocio = fn($f, $id = 'contrato:900', $tarea = 50) => ['id_negocio' => $id, 'id_tarea' => $tarea, 'ts' => $ts($f), 'id_empleado' => '12', 'codigo' => '84016'];
$tarea = fn($f, $estado, $linea = 'arriendo') => ['ts' => $ts($f), 'linea' => $linea, 'estado' => $estado];
$i = ['id' => 7, 'linea' => 'arriendo', 'id_tarea' => 50, 'fecha' => $ts('2027-01-08 09:00'), 'id_empleado' => '40', 'verificada' => null];
$x = ['cierres' => [$cierre('2027-01-05 10:00')], 'cambios' => [$cambio('2027-01-05 10:00', 'Desistido'), $cambio('2027-01-09 11:00', 'Contactado')], 'tareas' => [50 => $tarea('2026-12-20', 'Entregado')], 'negocios' => [$negocio('2027-01-15')], 'ajenas' => []];
$c = fn(array $y = [], array $j = [], $cuando = null) => $R::cadena($j + $i, $y + $x, $cuando ?? $ahora);
$es = fn(array $r, string $res, ?string $razon) => [$r['resultado'], $r['razon']] === [$res, $razon];
$r = $c();
ok($es($r, 'recuperado', null) && $r['negocio']['id_negocio'] === 'contrato:900' && $r['perdida']['id_evento'] === 'cierre:1' && $r['reactivacion']['id_tarea'] === 50, 'cadena completa: recuperado, con su pérdida, su reactivación y su contrato');
ok($es($c(['cierres' => [$cierre('2027-01-05', ['accion' => 'postergacion', 'resultado' => ''])]]), 'recuperado', null), 'una postergación también se recupera');
ok($es($c([], ['verificada' => 'evidencia_no_encontrada']), 'descartado', 'evidencia_no_encontrada'), 'sin soporte no cuenta');
ok($es($c(['cierres' => []]), 'descartado', 'sin_perdida_anterior') && $es($c(['cierres' => [$cierre('2027-01-08 09:01')]]), 'descartado', 'sin_perdida_anterior'), 'sin pérdida antes de la intervención no hay qué recuperar');
ok($es($c(['cierres' => [$cierre('2027-01-05', ['resultado' => 'A02'])]]), 'descartado', 'sin_perdida_anterior'), 'seguir en otra tarea no es una pérdida');
ok($es($c([], ['id_empleado' => '12']), 'descartado', 'la_hizo_su_responsable'), 'lo que hace el responsable es su trabajo normal');
ok($es($c(['cambios' => [$cambio('2027-01-07', 'Contactado')]]), 'descartado', 'ya_estaba_activa'), 'si ya estaba activa no la recuperó Mercadeo');
ok($es($c(['cambios' => [$cambio('2027-01-20 07:00', 'Nuevo', true)]]), 'descartado', 'retoma_ordinaria'), 'la que vuelve sola en su fecha es una retoma ordinaria');
ok($es($c(['cambios' => [$cambio('2027-04-09', 'Contactado')], 'negocios' => []]), 'descartado', 'fuera_de_plazo'), 'más de 90 días después no se le atribuye');
ok($es($c(['cierres' => [$cierre('2027-01-05'), $cierre('2027-01-11', ['id' => 2])], 'cambios' => [$cambio('2027-01-09', 'Contactado'), $cambio('2027-01-12', 'Contactado')]]), 'descartado', 'se_perdio_otra_vez'), 'si se perdió otra vez, esa intervención ya no cuenta');
ok($es($c(['negocios' => [$negocio('2027-01-06')]]), 'descartado', 'negocio_anterior'), 'un negocio de antes no se recupera');
ok($es($c(['cambios' => []]), 'por_aclarar', 'sin_reactivacion_registrada') && $es($c(['negocios' => []]), 'por_aclarar', 'sin_negocio_enlazado'), 'con negocio y un enlace que falta queda por aclarar');
$abierta = ['tareas' => [50 => $tarea('2026-12-20', 'Contactado')], 'negocios' => []];
ok($es($c($abierta), 'en_curso', 'sin_negocio') && $es($c($abierta + ['cambios' => []], [], $ts('2027-02-01')), 'en_curso', 'sin_reactivar') && $es($c($abierta + ['cambios' => []]), 'descartado', 'no_se_reactivo'), 'sin negocio todavía está en curso; sin reactivarse en 90 días, no cuenta');
ok($es($c(['tareas' => [50 => $tarea('2026-12-20', 'Vendido')], 'negocios' => [], 'ajenas' => [50 => 'externa']]), 'en_curso', 'sin_negocio'), 'lo que vendió otro no es un enlace que falte');
// Vuelve a llamar y le abren otra tarea.
$otra = ['cambios' => [], 'tareas' => [50 => $tarea('2026-12-20', 'Desistido'), 61 => $tarea('2027-01-10', 'Entregado')], 'negocios' => [$negocio('2027-02-01', 'contrato:901', 61)]];
$r = $c($otra);
ok($es($r, 'recuperado', null) && $r['reactivacion']['id_tarea'] === 61 && $r['negocio']['id_negocio'] === 'contrato:901', 'si vuelve por otra tarea, cuenta el negocio de esa');
ok($es($c(['tareas' => [50 => $tarea('2026-12-20', 'Desistido'), 61 => $tarea('2027-01-10', 'Vendido', 'venta')]] + $otra), 'descartado', 'no_se_reactivo'), 'una tarea de la otra línea no la reactiva');
ok($es($c(['tareas' => [50 => $tarea('2026-12-20', 'Desistido'), 61 => $tarea('2026-12-28', 'Entregado')]] + $otra), 'descartado', 'no_se_reactivo'), 'una tarea que ya existía no es una reactivación');

// --- El registro de Mercadeo
$fila = fn($id, $x) => $x + ['id' => $id, 'accion' => 'registro', 'alcance' => '', 'id_anula' => 0, 'creado_en' => $ts('2027-01-01')];
$alcance = fn($id, $modo, $f) => $fila($id, ['accion' => 'alcance', 'alcance' => $modo, 'creado_en' => $ts($f)]);
ok($R::inicio([]) === null && $R::inicio([$alcance(1, 'prueba', '2027-01-01')]) === null, 'sin usar o en prueba no hay inicio fiable');
ok($R::inicio([$alcance(1, 'activa', '2027-01-01'), $alcance(2, 'apagada', '2027-02-01'), $alcance(3, 'activa', '2027-03-01')]) === $ts('2027-03-01'), 'si se apagó, vuelve a empezar');
ok(array_column($R::vigentes([$fila(1, []), $fila(2, []), $fila(3, ['accion' => 'anulacion', 'id_anula' => 1])]), 'id') === [2], 'lo anulado no cuenta y no se borra');

// --- Cobertura de los cobros
$corte = fn($d, $h, $n = []) => ['desde' => $d, 'hasta' => $h, 'negocios' => $n];
ok($R::cubre([$corte('2027-02-01', '2027-02-28'), $corte('2027-01-01', '2027-01-31')], '2027-01-01', '2027-02-28'), 'dos meses seguidos cubren los dos');
ok(!$R::cubre([$corte('2027-01-01', '2027-01-31'), $corte('2027-03-01', '2027-03-31')], '2027-01-01', '2027-03-31') && $R::cubiertoHasta([$corte('2027-01-01', '2027-01-31'), $corte('2027-03-01', '2027-03-31')], '2027-01-01') === '2027-01-31', 'un mes sin conciliar deja hueco');

// --- Aceptación: dos contratos con tres cobros de 160.000 cada uno son 2 negocios y 960.000
$inicio = $ts('2027-01-01 00:00');
$hecho = fn($id, $neg, $f, $res = 'recuperado', $int = '2027-01-08') => ['id_intervencion' => $id, 'fecha_ts' => $ts($int), 'resultado' => $res, 'razon' => null, 'negocio' => $neg === null ? null : ['id_negocio' => $neg, 'ts' => $ts($f), 'id_tarea' => 50, 'id_empleado' => '12']];
$cad = [$hecho(1, 'contrato:900', '2027-01-15'), $hecho(2, 'contrato:901', '2027-01-20'), $hecho(3, 'contrato:900', '2027-01-15'), $hecho(4, null, '2027-01-01', 'en_curso')];
$ids = ['contrato:900', 'contrato:901'];
$trim = [$corte('2027-01-01', '2027-03-31', $ids)];
$mov = fn($id, $neg, $f, $v, $x = []) => $x + ['id_movimiento' => $id, 'linea_concepto' => '1', 'id_negocio' => $neg, 'concepto' => 'honorarios_administracion', 'tipo' => 'cobro', 'ajusta' => '', 'ts' => $ts($f), 'ingreso_propio' => $v];
$movs = [];
foreach (['900', '901'] as $n) foreach (['01-25', '02-10', '03-10'] as $k => $d) $movs[] = $mov("m{$n}-{$k}", "contrato:{$n}", "2027-{$d}", '160000.00');
$b = fn($linea = 'arriendo', $cadenas = null, $cortes = null, $m = null, $a = '2027-01-01', $z = '2027-12-31', $ini = false, $permiso = true, $cuando = null) => $R::bloque($linea, $permiso, $ini === false ? $inicio : $ini, $cadenas ?? $cad, $cortes ?? $trim, $m ?? $movs, $ts($a . ' 00:00'), $ts($z . ' 23:59:59'), $cuando ?? $ahora);
$r = $b();
ok([$r['estado'], $r['moneda'], $r['negocios'], $r['ingreso_cop'], $r['razon']] === ['conciliado', 'COP', 2, 960000, null], 'dos contratos con tres cobros de 160.000: 2 negocios y 960.000, aunque haya otra tarea de la misma búsqueda');
ok($r['cobertura']['corte'] === '2027-03-31' && $r['cobertura']['financiera_hasta'] === '2027-03-31' && substr($r['cobertura']['comercial_desde'], 0, 10) === '2027-01-01', 'dice hasta dónde está conciliado: el último mes cerrado');
$feb = $b(a: '2027-02-01', z: '2027-02-28');
ok($feb['negocios'] === 2 && $feb['ingreso_cop'] === 320000, 'por mes: los mismos 2 negocios, que en el año no se suman');
ok($b(m: array_merge($movs, [$movs[0]]))['ingreso_cop'] === 960000, 'el mismo movimiento dos veces cuenta una');
ok($b(m: array_merge($movs, [$mov('viejo', 'contrato:900', '2027-01-14', '500000'), $mov('ajeno', 'contrato:999', '2027-02-01', '500000')]))['ingreso_cop'] === 960000, 'no entra lo cobrado antes del negocio ni lo de otros contratos');

// --- Aceptación: una venta con dos abonos
$ven = [$hecho(9, 'venta:30', '2027-02-10')];
$abono = fn($id, $f, $v, $x = []) => $mov($id, 'venta:30', $f, $v, $x + ['concepto' => 'comision_venta']);
$cv = [$corte('2027-01-01', '2027-03-31', ['venta:30'])];
$dos = [$abono('a1', '2027-02-12', '3000000'), $abono('a2', '2027-03-15', '3000000')];
$v = fn($a, $z, $m = null) => $b('venta', $ven, $cv, $m ?? $dos, $a, $z);
ok([$v('2027-02-01', '2027-02-28')['negocios'], $v('2027-02-01', '2027-02-28')['ingreso_cop']] === [1, 3000000], 'comisión de 6.000.000 con un abono de 3.000.000: en ese corte solo 3.000.000');
ok([$v('2027-01-01', '2027-12-31')['negocios'], $v('2027-01-01', '2027-12-31')['ingreso_cop']] === [1, 6000000], 'el segundo abono no duplica el negocio del año');
ok($b('arriendo', $ven, $cv, $dos)['ingreso_cop'] === 0, 'una línea no toma lo de la otra');

// --- Ajustes
$dev = $abono('a3', '2027-03-20', '-1000000.50', ['tipo' => 'devolucion', 'ajusta' => 'a1']);
ok($v('2027-02-01', '2027-02-28', array_merge($dos, [$dev]))['ingreso_cop'] === 3000000 && $v('2027-03-01', '2027-03-31', array_merge($dos, [$dev]))['ingreso_cop'] === 1999999.5, 'la devolución resta en su mes, no en el del cobro');
$antes = [$abono('p1', '2027-02-05', '800000'), $abono('p2', '2027-02-20', '-800000', ['tipo' => 'anulacion', 'ajusta' => 'p1'])];
ok($v('2027-02-01', '2027-02-28', array_merge($dos, $antes))['ingreso_cop'] === 3000000, 'devolver algo que no había contado no resta');

// --- Lo que falta nunca es cero
$sin = fn(array $r, string $e, string $razon) => [$r['estado'], $r['negocios'], $r['ingreso_cop'], $r['razon']] === [$e, null, null, $razon];
ok($sin($b(permiso: false), 'pendiente', 'sin_permiso') && $b(permiso: false)['cobertura']['financiera_hasta'] === null, 'sin permiso: pendiente y sin decir qué hay');
ok($sin($b(ini: null), 'pendiente', 'registro_de_mercadeo_sin_activar'), 'con el registro en prueba no hay cifra');
ok($sin($b(cortes: []), 'pendiente', 'sin_recaudos_de_financiera'), 'sin los cobros de Financiera: pendiente');
ok($sin($b(cortes: [$corte('2027-01-01', '2027-02-28', $ids)]), 'parcial', 'recaudos_incompletos'), 'con un mes sin conciliar: parcial');
ok($sin($b(cortes: [$corte('2027-01-01', '2027-03-31', ['contrato:900'])]), 'parcial', 'negocios_sin_conciliar'), 'un negocio que Financiera no concilió: parcial');
ok($sin($b(cadenas: array_merge($cad, [$hecho(5, null, '2027-01-01', 'por_aclarar')])), 'parcial', 'negocios_por_enlazar'), 'un enlace que falta: parcial');
ok($sin($b(ini: $ts('2027-02-10')), 'parcial', 'antes_del_registro_de_mercadeo') && $sin($b(a: '2027-01-01', z: '2027-01-31', ini: $ts('2027-02-10')), 'pendiente', 'antes_del_registro_de_mercadeo'), 'antes de que Mercadeo registrara no se puede saber');
ok($sin($b(a: '2027-04-01', z: '2027-04-30'), 'pendiente', 'periodo_abierto'), 'el mes en curso todavía no se concilia');
$cero = $b(cadenas: [], cortes: [$corte('2027-01-01', '2027-03-31')], m: []);
ok([$cero['estado'], $cero['negocios'], $cero['ingreso_cop']] === ['conciliado', 0, 0], 'cero solo si se concilió y no hubo nada');

// --- Un negocio del año anterior
$viejo = [$hecho(1, 'contrato:900', '2027-11-15')];
$enero = [$mov('n1', 'contrato:900', '2027-12-10', '160000'), $mov('n2', 'contrato:900', '2028-01-10', '160000'), $mov('n3', 'contrato:900', '2028-02-10', '-160000', ['tipo' => 'anulacion', 'ajusta' => 'n1'])];
$cor = [$corte('2027-01-01', '2028-02-29', ['contrato:900'])];
$r = $b(cadenas: $viejo, cortes: $cor, m: $enero, a: '2028-01-01', z: '2028-12-31', cuando: $ts('2028-03-05'));
ok($r['negocios'] === 1 && $r['ingreso_cop'] === 0, 'negocio del año pasado: cuenta lo cobrado este año y resta la anulación en su fecha');

// --- Lo que envía Gestión Financiera
$m1 = ['id_movimiento' => 'RC-100', 'linea_concepto' => '1', 'id_negocio' => 'contrato:900', 'concepto' => 'honorarios_administracion', 'tipo' => 'cobro', 'fecha' => '2027-03-10T09:00:00-05:00', 'ingreso_propio_cop' => 160000, 'impuestos_cop' => 30400, 'terceros_cop' => 1809600];
$envio = fn(array $movs, array $x = []) => $x + ['id_corte' => 'arriendo-2027-03', 'linea' => 'arriendo', 'desde' => '2027-03-01', 'hasta' => '2027-03-31', 'negocios' => ['contrato:900'], 'movimientos' => $movs];
$val = fn(array $movs, array $x = [], $prev = [], $aj = []) => $R::validarCorte($envio($movs, $x), $ahora, $prev, $aj);
$g = $val([$m1]);
ok(!$g['errores'] && count($g['nuevos']) === 1 && $g['nuevos']['RC-100|1']['ingreso_propio'] == 160000, 'un envío válido');
ok(!$val([], ['negocios' => []])['errores'], 'un mes conciliado sin cobros se puede enviar');
$guardado = ['RC-100|1' => ['id_negocio' => 'contrato:900', 'concepto' => 'honorarios_administracion', 'tipo' => 'cobro', 'ts' => $ts('2027-03-10 09:00'), 'ingreso_propio' => '160000.00', 'ajusta' => '']];
ok(!$val([$m1], [], $guardado)['errores'] && !$val([$m1], [], $guardado)['nuevos'], 'repetir el envío no lo duplica');
ok($val([['ingreso_propio_cop' => 170000] + $m1], [], $guardado)['conflicto'] === true, 'el mismo movimiento con otro valor es un conflicto');
$anula = ['id_movimiento' => 'NC-1', 'tipo' => 'anulacion', 'ajusta' => 'RC-100', 'motivo' => 'Cheque devuelto', 'ingreso_propio_cop' => -160000, 'impuestos_cop' => -30400, 'terceros_cop' => 0, 'fecha' => '2027-03-12T09:00:00-05:00'] + $m1;
ok(!$val([$m1, $anula])['errores'] && !$val([$anula], [], $guardado)['errores'], 'una anulación con su cobro y su motivo');
ok($val([$anula], [], $guardado, ['RC-100|1' => 16000000])['errores'] !== [] && $val([$m1, $anula, ['id_movimiento' => 'NC-2'] + $anula])['errores'] !== [], 'un cobro no se anula dos veces');
ok($val([$anula])['errores'] !== [] && $val([$m1, ['motivo' => ''] + $anula])['errores'] !== [], 'una anulación sin su cobro o sin motivo no entra');
foreach (['otro concepto' => ['concepto' => 'canon'], 'fecha sin zona' => ['fecha' => '2027-03-10 09:00'], 'fuera del período' => ['fecha' => '2027-02-10T09:00:00-05:00'], 'otro negocio' => ['id_negocio' => 'contrato:901'], 'sin impuestos' => ['impuestos_cop' => null], 'valor como texto' => ['ingreso_propio_cop' => '160000'], 'cobro negativo' => ['ingreso_propio_cop' => -1]] as $que => $mal) ok($val([$mal + $m1])['errores'] !== [], "se rechaza: {$que}");
ok($val([], ['negocios' => ['venta:3']])['errores'] !== [] && $val([], ['hasta' => '2027-05-01'])['errores'] !== [] && $val([], ['desde' => '2027-03-40'])['errores'] !== [], 'se rechaza un negocio de la otra línea, un día futuro o una fecha que no existe');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
