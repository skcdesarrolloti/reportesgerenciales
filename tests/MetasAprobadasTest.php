<?php
// php tests/MetasAprobadasTest.php — metas aprobadas con versiones (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../MetasAprobadas.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$M = 'MetasAprobadas';
$f = fn($m, $c, $a = 'Arrendamientos', $t = 'Captaciones', $tv = 'cantidad', $v = '0') => ['month' => (string) $m, 'area' => $a, 'tipo_presupuesto' => $t, 'tipo_valor' => $tv, 'cantidad' => (string) $c, 'amount' => (string) $v];
$filas = [$f(1, 30), $f(1, 30), $f(2, 0), $f(1, 10, 'Ventas'), $f(1, 9, 'Arrendamientos', 'Recaptacion'), $f(1, 5, 'Arrendamientos', 'Numero de negocios'), $f(1, 0, 'Arrendamientos', 'Numero de negocios', 'valor', '12000000')];
$c = $M::cargado($filas, 'captaciones_arriendo');
ok($c[1] === 60.0 && $c[2] === 0.0 && $c[3] === null, 'suma por mes; cero cargado no es lo mismo que sin meta');
ok($M::cargado($filas, 'captaciones_venta')[1] === 10.0 && $M::cargado($filas, 'negocios_arriendo')[1] === 5.0 && $M::cargado($filas, 'valor_arriendo')[1] === 12000000.0, 'cada meta toma su área, tipo y medida; la recaptación no suma');

ok($M::estado(null, false, null) === 'sin_meta' && $M::estado(0.0, false, null) === 'por_aprobar', 'una meta en cero se puede aprobar');
ok($M::estado(60.0, true, 60.0) === 'aprobada' && $M::estado(55.0, true, 60.0) === 'cambio' && $M::estado(null, true, 60.0) === 'cambio' && $M::estado(20.0, true, null) === 'por_aprobar' && $M::estado(null, true, null) === 'sin_meta', 'estados de un mes');

$ver = fn(int $n, array $v) => ['version' => $n, 'valores' => $v + array_fill(1, 12, null), 'justificacion' => 'x', 'fuente' => null, 'aprobada_por' => 'Ana', 'aprobada_en' => ''];
$a = $M::armar('captaciones_arriendo', $c, []);
ok($a['estado'] === 'por_aprobar' && $a['version'] === null && $a['total_cargado'] === 60.0 && $a['total_aprobado'] === null && $a['meses_sin_meta'] === 10, 'sin versiones: por aprobar');
$a = $M::armar('captaciones_arriendo', $c, [$ver(1, [1 => 50.0, 2 => 0.0]), $ver(2, [1 => 60.0, 2 => 0.0])]);
ok($a['estado'] === 'aprobada' && $a['version'] === 2 && $a['total_aprobado'] === 60.0 && array_column($a['versiones'], 'version') === [2, 1], 'vale la última versión y las anteriores se conservan');
ok($M::armar('captaciones_arriendo', [1 => 70.0] + $c, [$ver(1, [1 => 60.0, 2 => 0.0])])['estado'] === 'cambio', 'si Presupuestos cambia después, se nota');

ok($M::coincide($c, [60, 0, null, null, null, null, null, null, null, null, null, null]) && !$M::coincide($c, [60, null, null, null, null, null, null, null, null, null, null, null]), 'se aprueba lo que la persona vio');
ok(!$M::coincide($c, [60, 0]) && !$M::coincide($c, null) && !$M::coincide($c, [59, 0, null, null, null, null, null, null, null, null, null, null]), 'si cambió mientras la revisaba, no');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
