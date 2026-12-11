<?php
require_once __DIR__ . '/../ColocacionesIndicadores.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$c = ColocacionesIndicadores::armarColocaciones([
  ['year' => '2026', 'month' => '2', 'funcionario_id' => ' 1508 ', 'total' => '3', 'canon' => '4500000.00', 'admin' => '450000', 'vitrina_sum' => '60', 'vitrina_n' => '2', 'en_plazo' => '2', 'pedido_sum' => '4800000', 'logrado_sum' => '4500000', 'precio_n' => '3'],
  ['year' => '2026', 'month' => '2', 'funcionario_id' => '', 'total' => '1'],
], ['1508' => 'Kellys']);
check('fila', ['Kellys', 3, 4500000.0, 450000.0, 60, 2, 2, 4800000.0, 4500000.0, 3], [$c[0]['funcionario'], $c[0]['total'], $c[0]['canon'], $c[0]['admin'], $c[0]['vitrina_sum'], $c[0]['vitrina_n'], $c[0]['en_plazo'], $c[0]['pedido_sum'], $c[0]['logrado_sum'], $c[0]['precio_n']]);
check('sin responsable', ['Sin responsable', 0, 0], [$c[1]['funcionario'], $c[1]['vitrina_n'], $c[1]['precio_n']]);

$p = ColocacionesIndicadores::armarPublicados([['year' => '2026', 'month' => '1', 'publicados' => '40', 'colocados' => '12', 'en_plazo' => '9']]);
check('publicados', ['year' => 2026, 'month' => 1, 'publicados' => 40, 'colocados' => 12, 'en_plazo' => 9], $p[0]);
$ap = ColocacionesIndicadores::armarColocaciones([['year' => '2026', 'month' => '11', 'funcionario_id' => '5', 'total' => '3', 'aprob_sum' => '24', 'aprob_n' => '2', 'aprob_plazo' => '1']], []);
check('aprobado a entrega', [24, 2, 1], [$ap[0]['aprob_sum'], $ap[0]['aprob_n'], $ap[0]['aprob_plazo']]);

echo "OK ColocacionesIndicadoresTest\n";
