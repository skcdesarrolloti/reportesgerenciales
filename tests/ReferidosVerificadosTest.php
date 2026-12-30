<?php
// php tests/ReferidosVerificadosTest.php - Quién recomendó cada caso (sin base de datos).
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require __DIR__ . '/../ReferidosVerificados.php';
require __DIR__ . '/../CampanasMercadeo.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$R = 'ReferidosVerificados';
$caso = fn(int $id, bool $si, array $mas = []) => $mas + ['caso' => $id, 'tareas' => [$id], 'inmueble' => 74000 + $id, 'mes' => '2026-03', 'origen' => ['codigo' => 'referido'], 'resultados' => ['captadas' => $si]];
$marca = fn(int $id, int $aliado, string $estado, int $actor = 16) => ['id' => $id, 'id_pph' => $aliado, 'actor' => $actor, 'recomendado' => '2026-03-01', 'soporte' => 'cliente', 'estado' => $estado, 'fecha' => 1790000000];

$casos = [$caso(1, true), $caso(2, false), $caso(3, true), $caso(4, true, ['tareas' => [4, 40]]), $caso(5, true), $caso(6, true, ['origen' => ['codigo' => 'instagram']]), $caso(7, false, ['inmueble' => 90001]), $caso(7, true, ['inmueble' => 90002]), $caso(8, true)];
$marcas = [1 => $marca(1, 7, 'verificado'), 2 => $marca(2, 7, 'verificado'), 3 => $marca(3, 9, 'registrado'), 4 => $marca(4, 7, 'verificado'), 40 => $marca(5, 9, 'verificado'), 5 => $marca(6, 7, 'quitado'), 6 => $marca(7, 7, 'verificado'), 7 => $marca(8, 12, 'verificado', 4), 8 => $marca(9, 3, 'verificado', 19)];
$filas = $R::filas($casos, $marcas, 'Captacion');
ok('estado por caso', array_column($filas, 'estado', 'caso'), [1 => 'verificado', 2 => 'verificado', 3 => 'por_verificar', 4 => 'en_conflicto', 5 => 'sin_evidencia', 7 => 'verificado', 8 => 'en_conflicto']);
$v = $R::verificados($filas);
ok('lo que lee Financiera', $v[2], ['caso' => 7, 'aliado' => 12, 'actor' => 4, 'inmueble' => 90002, 'resultado' => true, 'estado' => 'verificado']);
ok('un caso, una fila, y solo los de origen Referido', array_column($v, 'caso'), [1, 2, 7]);
$c = $R::conciliacion($filas);
ok('los estados suman el total', array_map(fn($k) => array_sum(array_column($c['por_estado'], $k)) === $c['total'][$k], array_keys($c['total'])), [true, true, true, true]);
ok('casos y unidades', $c['total'], ['casos' => 7, 'con_resultado' => 6, 'unidades' => 8, 'unidades_con_resultado' => 6]);
ok('aliados y porcentaje', [$c['aliados'], $c['aliados_que_repiten'], $c['verificados_pct']], [2, 1, 33.3]);
ok('nadie ha revisado: ausente', $R::verificados($R::filas($casos, [], 'Captacion')), null);
ok('se revisó y no hubo: vacío', $R::verificados($R::filas([$caso(3, true)], $marcas, 'Captacion')), []);
ok('sin casos', [$R::conciliacion([])['verificados_pct'], $R::verificados([])], [null, null]);

// Las reglas y los papeles son los del panel, si está al lado.
$panel = __DIR__ . '/../../../dashboard-comercial/src/Commercial/Medios/TaskReferrals.php';
if (is_file($panel)) {
  $texto = file_get_contents($panel);
  foreach (array_keys($R::DEL_PANEL) as $e) ok("estado {$e} en el panel", str_contains($texto, "'{$e}' =>"), true);
  ok('18 papeles', preg_match_all('/\b\d{1,2} => \'/', substr($texto, strpos($texto, 'const ACTORS'), 900)), 18);
}

// Publicación exacta de una campaña.
$medio = ['nombre' => null, 'codigo' => null, 'ts' => null, 'con_hora' => false, 'conocido' => false, 'dudoso' => false, 'asistencias' => []];
$campanas = ['CMP-0001' => ['tipo' => 'pagada', 'medios' => ['instagram' => 'Instagram']]];
$ev = fn(int $ts, string $pieza) => ['campana' => 'CMP-0001', 'ts' => $ts, 'pieza' => $pieza];
$de = fn(array $e) => CampanasMercadeo::atribuir($medio, $e, $campanas)['pieza'];
ok('la del primer contacto', $de([$ev(200, 'FB1'), $ev(100, 'IG1')]), 'IG1');
ok('dos a la vez: no se sabe', $de([$ev(100, 'FB1'), $ev(100, 'IG1')]), null);
ok('sin publicación', [$de([$ev(100, '')]), $de([])], [null, null]);

echo $fallas ? "{$fallas} fallas\n" : "Todo bien\n";
exit($fallas ? 1 : 0);
