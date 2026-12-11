<?php
require_once __DIR__ . '/../PrecaptacionesConversion.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

function contiene($nombre, $aguja, $pajar)
{
  if (strpos($pajar, $aguja) === false) {
    fwrite(STDERR, "FALLA {$nombre}: no contiene {$aguja}\n");
    exit(1);
  }
}

// Misma regla que Control de servicios comerciales.
$cond = PrecaptacionesConversion::condicionConvertida(['razones', 'id_ticket', 'id_ticket_asignado', 'tiene_ticket', 'fecha']);
contiene('razon ticket creado', "IN ('ticket creado','tarea creada')", $cond);
contiene('id_ticket', "TRIM(COALESCE(p.`id_ticket`, '')) NOT IN ('', '0')", $cond);
contiene('id_ticket_asignado', "p.`id_ticket_asignado`", $cond);
contiene('tiene ticket', "IN ('si','sí','1','true')", $cond);
check('sin columnas no convierte nada', '(1=0)', PrecaptacionesConversion::condicionConvertida(['fecha']));
check('ignora columnas que no existen', false, strpos($cond, 'url_ticket') !== false);

// Responsable: proceso primero, luego id_empleado y autor.
$resp = PrecaptacionesConversion::expresionResponsable(['id_empleado', 'cct_author_id'], true);
check('proceso va primero', true, strpos($resp, 'w.`responsible_id`') < strpos($resp, 'p.`id_empleado`'));
check('autor despues de id_empleado', true, strpos($resp, 'p.`id_empleado`') < strpos($resp, 'p.`cct_author_id`'));
check('sin tabla de proceso no la usa', false, strpos(PrecaptacionesConversion::expresionResponsable(['id_empleado'], false), 'w.`') !== false);

// Armado de filas.
$filas = PrecaptacionesConversion::armar([
  ['year' => '2026', 'month' => '3', 'funcionario_id' => ' 12 ', 'total' => '10', 'convertidas' => '4'],
  ['year' => null, 'month' => null, 'funcionario_id' => '', 'total' => '2', 'convertidas' => null],
  ['year' => '2025', 'month' => '1', 'funcionario_id' => '99', 'total' => '1', 'convertidas' => '1'],
], ['12' => 'Ana Pérez']);
check('nombre del funcionario', 'Ana Pérez', $filas[0]['funcionario']);
check('id limpio', '12', $filas[0]['funcionario_id']);
check('numeros enteros', [2026, 3, 10, 4], [$filas[0]['year'], $filas[0]['month'], $filas[0]['total'], $filas[0]['convertidas']]);
check('sin fecha queda null', null, $filas[1]['year']);
check('sin responsable', 'Sin responsable', $filas[1]['funcionario']);
check('convertidas null es cero', 0, $filas[1]['convertidas']);
check('funcionario sin nombre', 'Funcionario 99', $filas[2]['funcionario']);


// Tarea vinculada: primero la del proceso, luego campos numericos de la precaptacion.
$tarea = PrecaptacionesConversion::expresionTarea(['id_ticket_asignado', 'id_ticket', 'fecha'], true);
check('tarea del proceso primero', true, strpos($tarea, 'w.`task_id`') < strpos($tarea, 'p.`id_ticket_asignado`'));
check('ignora columnas que no existen (tarea)', false, strpos($tarea, 'numero_de_ticket') !== false);
check('sin campos de tarea', 'NULL', PrecaptacionesConversion::expresionTarea(['fecha'], false));
contiene('fecha con alias', 't.`fecha`', PrecaptacionesConversion::expresionFecha('fecha', 't'));
echo "OK\n";
