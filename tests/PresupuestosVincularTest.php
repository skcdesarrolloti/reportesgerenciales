<?php
// php tests/PresupuestosVincularTest.php
// Conflictos al vincular los presupuestos de un asesor sin registrar a un funcionario.
require_once __DIR__ . '/../Presupuestos.php';

$fallos = 0;
$ok = function ($cond, $msg) use (&$fallos) {
  if (!$cond) { $fallos++; echo "FALLA: {$msg}\n"; }
};

$origen = [
  ['year' => '2027', 'area' => 'Arrendamientos', 'tipo_presupuesto' => 'Numero de negocios', 'tipo_valor' => 'cantidad'],
  ['year' => '2027', 'area' => 'Arrendamientos', 'tipo_presupuesto' => 'Valores de negocios', 'tipo_valor' => 'valor'],
];
$ok(Presupuestos::conflictosVinculo($origen, []) === [], 'destino vacío: sin conflictos');
$ok(Presupuestos::conflictosVinculo($origen, [
  ['year' => '2026', 'area' => 'Arrendamientos', 'tipo_presupuesto' => 'Numero de negocios', 'tipo_valor' => 'cantidad'],
]) === [], 'otro año no choca');
$ok(Presupuestos::conflictosVinculo($origen, [
  ['year' => '2027', 'area' => 'Arrendamientos', 'tipo_presupuesto' => 'Numero de negocios', 'tipo_valor' => 'valor'],
]) === [], 'mismo tipo en valor no choca con cantidad');
$c = Presupuestos::conflictosVinculo($origen, [
  ['year' => '2027', 'area' => ' arrendamientos ', 'tipo_presupuesto' => 'Numero  de negocios', 'tipo_valor' => ''],
]);
$ok(count($c) === 1 && strpos($c[0], 'Numero de negocios (cantidad)') !== false, 'mismo presupuesto (sin tildes de espacio ni mayúsculas) choca: ' . json_encode($c));

echo $fallos ? "{$fallos} fallas\n" : "OK\n";
exit($fallos ? 1 : 0);
