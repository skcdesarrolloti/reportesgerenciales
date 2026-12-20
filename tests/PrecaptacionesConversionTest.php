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

// Contacto comparable entre años.
$contacto = PrecaptacionesConversion::expresionContacto(["razones", "contactado"], "(CONV)", "(F)");
check("convertida primero", true, strpos($contacto, "WHEN (CONV) THEN 1") < strpos($contacto, "p.`razones`"));
contiene("razon con contacto", "'no desea inmobiliaria'", $contacto);
contiene("otra razon es sin contacto", "NOT IN ('','creado','en proceso','sin dato') THEN 0", $contacto);
contiene("campo solo desde 2026", "(F) >= '2026-01-01'", $contacto);
check("razones antes que el campo", true, strpos($contacto, "p.`razones`") < strpos($contacto, "p.`contactado`"));
check("no contestó no es contacto", false, strpos($contacto, "'no contesto'") !== false || strpos($contacto, "'no contestó',") !== false);
check("sin columnas solo convertida", "(CASE WHEN (CONV) THEN 1 ELSE 0 END)", PrecaptacionesConversion::expresionContacto([], "(CONV)", "(F)"));

// Publicada: tarea del proceso, luego asignada, luego id_ticket no repetido.
[$joins, $pub] = PrecaptacionesConversion::publicacion(["id_ticket", "id_ticket_asignado"], true);
check("proceso antes que asignado", true, strpos($joins, "w.`task_id`") < strpos($joins, "p.`id_ticket_asignado`"));
contiene("id_ticket solo si no se repite", "rep.veces = 1", $joins);
contiene("cruza con inmuebles", "wp_jet_cct_inmuebles", $joins);
check("expresion publicada", "CASE WHEN inm.tid IS NOT NULL THEN 1 ELSE 0 END", $pub);
check("sin campos no publica", ["", "0"], PrecaptacionesConversion::publicacion(["fecha"], false));
check("armar incluye contactadas", 3, PrecaptacionesConversion::armar([["year" => "2025", "month" => "1", "funcionario_id" => "1", "total" => "5", "convertidas" => "1", "contactadas" => "3"]], [])[0]["contactadas"]);

$conProceso = PrecaptacionesConversion::expresionContacto(["razones", "contactado"], "(CONV)", "(F)", true);
contiene("estado del proceso con contacto", "'contactado','seguimiento','pendiente_tarea','convertida'", $conProceso);
check("proceso antes que razones", true, strpos($conProceso, "w.`status`") < strpos($conProceso, "p.`razones`"));
check("sin proceso no usa w", false, strpos($contacto, "w.`status`") !== false);

// Quien logró el primer contacto: una cerrada con «No interesado» después de hablar sigue contactada.
$conPrimer = PrecaptacionesConversion::expresionContacto(["razones", "contactado"], "(CONV)", "(F)", true, true);
contiene("primer contacto registrado", "WHEN COALESCE(w.`contacted_by`, '') <> '' THEN 1", $conPrimer);
check("primer contacto antes que razones", true, strpos($conPrimer, "w.`contacted_by`") < strpos($conPrimer, "p.`razones`"));
check("sin la columna no la usa", false, strpos($conProceso, "contacted_by") !== false);

// Por quien registró vs por responsable: un asesor retirado registró 84, pero el proceso
// pasó 81 a otra persona y solo le quedaron las 3 convertidas (salía 100% de conversión).
$crudas = [
  ["year" => "2026", "month" => "2", "funcionario_id" => "4", "registrador_id" => "4", "total" => "3", "convertidas" => "3", "publicadas" => "1"],
  ["year" => "2026", "month" => "2", "funcionario_id" => "2837", "registrador_id" => "4", "total" => "81", "convertidas" => "0", "publicadas" => "0"],
  ["year" => "2026", "month" => "2", "funcionario_id" => "2837", "registrador_id" => "2837", "total" => "10", "convertidas" => "2", "publicadas" => "1"],
];
$porResp = PrecaptacionesConversion::agrupar($crudas, "funcionario_id");
$porReg = PrecaptacionesConversion::agrupar($crudas, "registrador_id");
$de = fn($filas, $id) => array_values(array_filter($filas, fn($f) => $f["funcionario_id"] === $id))[0];
check("a cargo del retirado: solo las convertidas", [3, 3], [$de($porResp, "4")["total"], $de($porResp, "4")["convertidas"]]);
check("registradas por el retirado", [84, 3, 1], [$de($porReg, "4")["total"], $de($porReg, "4")["convertidas"], $de($porReg, "4")["publicadas"]]);
check("registradas por quien recibió", 10, $de($porReg, "2837")["total"]);
check("corte por defecto = total", 84, $de($porReg, "4")["total_corte"]);
contiene("registrador = id_empleado", "p.`id_empleado`", PrecaptacionesConversion::expresionRegistrador(["id_empleado"], "RESP"));
check("sin id_empleado usa el responsable", "RESP", PrecaptacionesConversion::expresionRegistrador(["fecha"], "RESP"));
echo "OK\n";
