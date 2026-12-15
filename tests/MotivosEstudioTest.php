<?php
require_once __DIR__ . '/../MotivosEstudio.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', real ' . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n");
    exit(1);
  }
}

// Textos reales del campo faltante (aplazados).
$aplazados = [
  ['Presentar un codeudor con ingresos el doble del cánon.', 'Pide deudor solidario o codeudor'],
  ['PENDIENTE VALIDACION BIOMETRICA DEL SOLICITANTE Y CODEUDOR', 'Validación biométrica pendiente'],
  ['Cámara de comercio a fecha actual con la renovación.', 'Documentos de la empresa'],
  ['Presentar paz y salvo de todos los créditos que ha tenido en mora en los últimos 3 meses.', 'Moras o reportes en centrales'],
  ['APLAZADO.  PENDIENTE PROCESO DE VALIDACIÓN DE LA INFORMACIÓN CON EL SOLICITANTE', 'Validación de información pendiente'],
  ['Anexar extractos bancarios del trimestre', 'Soportes de ingresos'],
  ['', MotivosEstudio::SIN_MOTIVO],
  ['Algo que no se reconoce', 'Otro requisito'],
];
foreach ($aplazados as [$t, $esp]) check("aplazamiento «{$t}»", $esp, MotivosEstudio::aplazamiento($t));

// Textos reales de razon_desistido.
$desistidos = [
  ['Arrendatario desistio · no tiene otro deudor', 'Arrendatario desistió'],
  ['Propietario desistio', 'Propietario desistió o inmueble no disponible'],
  ['No hubo acuerdo económico', 'No hubo acuerdo económico'],
  ['Documentacion incompleta · DEUDOR SOLIDARIO DESISTIO', 'Documentación incompleta'],
  ['No cuenta con deudor solidario.', 'No consiguió deudor solidario'],
  ['Se cierra el tiket, cliente no contestó mensajes ni llamadas.', 'El cliente dejó de responder'],
  ['Encontraron otro inmueble directo', 'Encontró otro inmueble'],
  ['Casa ya no esta disponible.', 'Propietario desistió o inmueble no disponible'],
  ['INFORMA QUE EL DEUDOR TIENE REPORTE EN CENTRALES DE RIESGO.', 'No consiguió deudor solidario'],
  ['LAMENTAMOS NO PODER ASEGURARLO. Moras sector financiero.', 'Reportes o moras del cliente'],
  ['Cliente desisitiò del proceso.', 'Arrendatario desistió'],
  ['  ', MotivosEstudio::SIN_MOTIVO],
];
foreach ($desistidos as [$t, $esp]) check("desistimiento «{$t}»", $esp, MotivosEstudio::desistimiento($t));

// Tareas que no llegan a estudio: abiertas o, si se cerraron, por el último mensaje al cliente.
$cierres = [
  ['Postergado', 'Postergado', '', 'Postergada (puede retomarse)'],
  ['En proceso', 'Mostrando', '', 'Sigue abierta'],
  ['Cerrado', 'Desistido', '<p>Debido a que no hemos recibido respuesta a nuestros últimos mensajes, procederemos a cerrar este ticket.</p>', 'El cliente dejó de responder'],
  ['Cerrado', 'Desistido', 'Después de ofrecer varios inmuebles y recomendar subir un poco él presupuestó para ajustar', 'No se encontró inmueble para su presupuesto'],
  ['Cerrado', 'Desistido', 'Por este medio le informo que en razón a que usted desistió del proceso, nos vemos precisados a cerrar el ticket.', 'El cliente desistió (sin detalle)'],
  ['Cerrado', 'Desistido', 'Cliente se decidio por otro inmueble en la misma zona.', 'Encontró otro inmueble'],
  ['Cerrado', 'Captado', 'Se procede al cierre del ticket.', 'Se volvió captación'],
  ['Cerrado', 'Finalizado', 'Se procede al cierre del ticket.', 'Cerrada sin motivo registrado'],
];
foreach ($cierres as [$e, $ec, $m, $esp]) check("cierre {$e}/{$ec}", $esp, MotivosEstudio::cierreTarea($e, $ec, $m));

$hist ='<p>Apreciado <b>Edison</b>,</br><br /> Por este medio le informo que la afianzadora ha aplazado su solicitud, debido a que le falta completar:</br><br /> <b>Codeudor salió reportado;<br /> Presentar un deudor</b></br>';
check('texto del historial', 'Codeudor salió reportado; Presentar un deudor', MotivosEstudio::textoAplazamientoHistorial($hist));
check('historial sin aplazamiento', '', MotivosEstudio::textoAplazamientoHistorial('<p>Le informamos que la aseguradora ha rechazado</p>'));

check('contar', [
  ['categoria' => 'B', 'total' => 2],
  ['categoria' => 'A', 'total' => 1],
  ['categoria' => MotivosEstudio::SIN_MOTIVO, 'total' => 3],
], MotivosEstudio::contar(['A', 'B', MotivosEstudio::SIN_MOTIVO, 'B', MotivosEstudio::SIN_MOTIVO, MotivosEstudio::SIN_MOTIVO]));

echo "MotivosEstudio: OK\n";
