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
check('captacion', ['year' => 2026, 'month' => 3, 'funcionario_id' => '5', 'funcionario' => 'Ana', 'negocio' => 'venta', 'total' => 2, 'canon' => 0.0, 'venta' => 700000000.0, 'colocables' => 0, 'maduras' => 0, 'en_plazo_col' => 0, 'colocadas' => 0, 'pedido_sum' => 0.0, 'logrado_sum' => 0.0, 'precio_n' => 0, 'vendibles' => 0, 'vendidas' => 0, 'dias_venta_sum' => 0], $c[0]);

$col = CaptacionesIndicadores::armarCaptaciones([
  ['year' => '2026', 'month' => '4', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'total' => '5', 'canon' => '9000000', 'venta' => null, 'colocables' => '5', 'maduras' => '4', 'en_plazo_col' => '2', 'colocadas' => '3', 'pedido_sum' => '6000000', 'logrado_sum' => '5700000', 'precio_n' => '3'],
], []);
check('colocacion de lo captado', [5, 4, 2, 3, 6000000.0, 5700000.0, 3], [$col[0]['colocables'], $col[0]['maduras'], $col[0]['en_plazo_col'], $col[0]['colocadas'], $col[0]['pedido_sum'], $col[0]['logrado_sum'], $col[0]['precio_n']]);

$t = CaptacionesIndicadores::armarTareas([
  ['year' => '2026', 'month' => '1', 'funcionario_id' => '0', 'tareas' => '10', 'con_inmueble' => '4', 'en_plazo' => '3', 'dias_sum' => '40', 'dias_n' => '4'],
], []);
check('tarea sin responsable', ['Sin responsable', 10, 4, 3, 40, 4], [$t[0]['funcionario'], $t[0]['tareas'], $t[0]['con_inmueble'], $t[0]['en_plazo'], $t[0]['dias_sum'], $t[0]['dias_n']]);

$caps = [
  ['id' => '10', 'codigo' => 'A-1', 'fecha' => '2026-03-01', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'canon' => '2000000'],
  ['id' => '11', 'codigo' => 'A-2', 'fecha' => '2026-03-05', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'canon' => '1000000'],
  ['id' => '12', 'codigo' => 'A-3', 'fecha' => '2026-03-09', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'canon' => '1000000'],
  ['id' => '13', 'codigo' => 'A-4', 'fecha' => '2026-11-20', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'canon' => '1000000'],
];
$contratos = [
  ['id_inmueble_data' => '10', 'id_inmueble' => '', 'entrega' => '2026-04-01', 'canon' => '1900000'],
  ['id_inmueble_data' => '10', 'id_inmueble' => '', 'entrega' => '2025-01-01', 'canon' => '500000'],
  ['id_inmueble_data' => '', 'id_inmueble' => 'a-2', 'entrega' => '2026-08-01', 'canon' => '900000'],
  ['id_inmueble_data' => '13', 'id_inmueble' => '', 'entrega' => '2026-12-01', 'canon' => '1000000'],
];
$m = CaptacionesIndicadores::colocacionCaptaciones($caps, $contratos, '2026-12-11');
$k3 = $m['2026|3|7|Arriendo'];
check('colocacion marzo', [3, 3, 1, 2, 3000000.0, 2800000.0, 2], [$k3['colocables'], $k3['maduras'], $k3['en_plazo_col'], $k3['colocadas'], $k3['pedido_sum'], $k3['logrado_sum'], $k3['precio_n']]);
$k11 = $m['2026|11|7|Arriendo'];
check('reciente no es madura', [1, 0, 0, 1], [$k11['colocables'], $k11['maduras'], $k11['en_plazo_col'], $k11['colocadas']]);
$sum = CaptacionesIndicadores::sumarColocacion([['year' => '2026', 'month' => '3', 'funcionario_id' => '7', 'negocio' => 'Arriendo', 'total' => '3']], $m);
check('sumar colocacion', 2, $sum[0]['colocadas']);

// Venta de lo captado: el caso real (codigo 95470 publicado el 23-jun-2026, vendido el 31-ago-2026).
$v = CaptacionesIndicadores::ventaCaptaciones([
  ['codigo' => '95470', 'fecha' => '2026-06-23', 'funcionario_id' => '8', 'negocio' => 'Venta'],
  ['codigo' => '91521', 'fecha' => '2026-06-02', 'funcionario_id' => '8', 'negocio' => 'Venta'],
  ['codigo' => 'X-1', 'fecha' => '2026-06-10', 'funcionario_id' => '8', 'negocio' => 'Venta'],
], [
  ['id_inmueble' => ' 95470 ', 'fecha' => '2026-08-31'],
  ['id_inmueble' => 'x-1', 'fecha' => '2026-01-05'],
]);
check('venta de lo captado', ['vendibles' => 3, 'vendidas' => 1, 'dias_venta_sum' => 69], $v['2026|6|8|Venta']);
$sv = CaptacionesIndicadores::sumarColocacion([['year' => 2026, 'month' => 6, 'funcionario_id' => '8', 'negocio' => 'Venta', 'total' => 3]], $v);
check('sumar venta', [3, 1], [$sv[0]['vendibles'], $sv[0]['vendidas']]);

if (strpos(CaptacionesIndicadores::expresionPrecio('i.`precio_venta`'), "'\$'") === false) { fwrite(STDERR, "FALLA precio sin \$\n"); exit(1); }
echo "OK CaptacionesIndicadoresTest\n";
