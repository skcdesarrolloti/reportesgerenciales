<?php
require_once __DIR__ . '/../PrecaptacionesProceso.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

check('estado valido', 'cerrada', PrecaptacionesProceso::estado(' Cerrada '));
check('estado vacio', 'sin_proceso', PrecaptacionesProceso::estado(''));
check('estado raro', 'sin_proceso', PrecaptacionesProceso::estado('otro'));
check('no contesto no es contestada', false, PrecaptacionesProceso::contestada('no_contesto'));
check('por llamar no es contestada', false, PrecaptacionesProceso::contestada('por_llamar'));
check('contactado es contestada', true, PrecaptacionesProceso::contestada('contactado'));

$e = PrecaptacionesProceso::armarEstados([
  ['year' => '2026', 'month' => '2', 'funcionario_id' => ' 5 ', 'estado' => 'cerrada', 'motivo' => 'Duplicada', 'total' => '3', 'convertidas' => '0', 'intentos' => '4'],
  ['year' => null, 'month' => null, 'funcionario_id' => '', 'estado' => null, 'motivo' => null, 'total' => '1', 'convertidas' => null, 'intentos' => null],
], ['5' => 'Ana']);
check('estado fila', ['year' => 2026, 'month' => 2, 'funcionario_id' => '5', 'funcionario' => 'Ana', 'estado' => 'cerrada', 'motivo' => 'Duplicada', 'total' => 3, 'convertidas' => 0, 'intentos' => 4], $e[0]);
check('sin fecha ni proceso', [null, 'Sin responsable', 'sin_proceso', 0], [$e[1]['year'], $e[1]['funcionario'], $e[1]['estado'], $e[1]['intentos']]);

$l = PrecaptacionesProceso::armarLlamadas([
  ['year' => '2026', 'month' => '3', 'funcionario_id' => '5', 'tipo' => 'llamada', 'resultado' => 'no_contesto', 'total' => '7', 'precaptaciones' => '5'],
  ['year' => '2026', 'month' => '3', 'funcionario_id' => '5', 'tipo' => 'llamada', 'resultado' => 'contactado', 'total' => '2', 'precaptaciones' => '2'],
  ['year' => '2026', 'month' => '3', 'funcionario_id' => '9', 'tipo' => 'administrativa', 'resultado' => 'por_llamar', 'total' => '1', 'precaptaciones' => '1'],
], ['5' => 'Ana']);
check('llamada no contestada', [7, 0, 0], [$l[0]['llamadas'], $l[0]['contestadas'], $l[0]['otras']]);
check('llamada contestada', [2, 2], [$l[1]['llamadas'], $l[1]['contestadas']]);
check('administrativa', [0, 1, 'Funcionario 9'], [$l[2]['llamadas'], $l[2]['otras'], $l[2]['funcionario']]);

$p = PrecaptacionesProceso::armarPrimera([['year' => '2026', 'month' => '1', 'funcionario_id' => '5', 'n' => '4', 'horas' => '30.26', 'en_24h' => '3']], []);
check('primera llamada', [4, 30.3, 3], [$p[0]['n'], $p[0]['horas'], $p[0]['en_24h']]);

echo "OK PrecaptacionesProcesoTest\n";
