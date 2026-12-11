<?php
require_once __DIR__ . '/../CaptacionesIndicadores.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

check('arriendo', 'arriendo', CaptacionesIndicadores::negocio('Arriendo'));
check('venta', 'venta', CaptacionesIndicadores::negocio(' Venta '));
check('ambos', 'ambos', CaptacionesIndicadores::negocio('Arriendo/Venta'));
check('vacio es arriendo', 'arriendo', CaptacionesIndicadores::negocio(''));

$c = CaptacionesIndicadores::armarCaptaciones([
  ['year' => '2026', 'month' => '3', 'funcionario_id' => ' 5 ', 'negocio' => 'Venta', 'total' => '2', 'canon' => null, 'venta' => '700000000.00'],
], ['5' => 'Ana']);
check('captacion', ['year' => 2026, 'month' => 3, 'funcionario_id' => '5', 'funcionario' => 'Ana', 'negocio' => 'venta', 'total' => 2, 'canon' => 0.0, 'venta' => 700000000.0, 'colocables' => 0, 'maduras' => 0, 'en_plazo_col' => 0, 'colocadas' => 0, 'pedido_sum' => 0.0, 'logrado_sum' => 0.0, 'precio_n' => 0], $c[0]);

$col = CaptacionesIndicadores::armarCaptaciones([
  ['year' => '2026', 'month' => '4', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'total' => '5', 'canon' => '9000000', 'venta' => null, 'colocables' => '5', 'maduras' => '4', 'en_plazo_col' => '2', 'colocadas' => '3', 'pedido_sum' => '6000000', 'logrado_sum' => '5700000', 'precio_n' => '3'],
], []);
check('colocacion de lo captado', [5, 4, 2, 3, 6000000.0, 5700000.0, 3], [$col[0]['colocables'], $col[0]['maduras'], $col[0]['en_plazo_col'], $col[0]['colocadas'], $col[0]['pedido_sum'], $col[0]['logrado_sum'], $col[0]['precio_n']]);

$t = CaptacionesIndicadores::armarTareas([
  ['year' => '2026', 'month' => '1', 'funcionario_id' => '0', 'tareas' => '10', 'con_inmueble' => '4', 'en_plazo' => '3', 'dias_sum' => '40', 'dias_n' => '4'],
], []);
check('tarea sin responsable', ['Sin responsable', 10, 4, 3, 40, 4], [$t[0]['funcionario'], $t[0]['tareas'], $t[0]['con_inmueble'], $t[0]['en_plazo'], $t[0]['dias_sum'], $t[0]['dias_n']]);

if (strpos(CaptacionesIndicadores::expresionPrecio('i.`precio_venta`'), "'\$'") === false) { fwrite(STDERR, "FALLA precio sin \$\n"); exit(1); }
echo "OK CaptacionesIndicadoresTest\n";
