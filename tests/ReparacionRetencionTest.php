<?php
// php tests/ReparacionRetencionTest.php — reglas del ciclo de reparación y de retención (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ReporteReparacion.php';
require_once __DIR__ . '/../ReporteRetencion.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}
$ts = fn ($f) => SkcColombiaBusinessCalendar::timestamp($f);

// Plazos del panel y números
check('plazo por defecto', 3, PlazosControlServicios::desdeJson('')['ordenes_sin_respuesta_dias']);
check('plazo configurado', 5, PlazosControlServicios::desdeJson('{"version":1,"settings":{"admin_due_calendar_days":{"terminacion_contrato_dias":5}}}')['terminacion_contrato_dias']);
check('días calendario mismo día', 0, PlazosControlServicios::diasCalendario($ts('2026-03-02 08:00:00'), $ts('2026-03-02 23:00:00')));
check('días calendario', 3, PlazosControlServicios::diasCalendario($ts('2026-03-02 23:00:00'), $ts('2026-03-05 01:00:00')));
check('número con puntos de miles', 1250000.0, PlazosControlServicios::numero('1.250.000'));
check('número con decimales', 1250000.0, PlazosControlServicios::numero('1250000.00'));
check('número con signo pesos', 85000.0, PlazosControlServicios::numero('$ 85.000'));

// Órdenes
check('estado orden', 'aprobada', ReporteReparacion::estadoOrden('Aprobada'));
check('estado vacío = pendiente', 'pendiente', ReporteReparacion::estadoOrden(''));
check('categoría', 'Mano de obra', ReporteReparacion::categoria('Mano de obra'));
check('categoría maquinaria', 'Maquinaria', ReporteReparacion::categoria('Maquinarias'));
$o = ['_ID' => 9, 'fecha' => '2026-03-02 10:00:00', 'estado' => 'Aprobada', 'valor' => '450000', 'categoria' => 'Materiales', 'id_cotizacion' => '77', 'id_empleado' => '2871'];
$aTiempo = ReporteReparacion::orden($o, $ts('2026-03-05 09:00:00'), 3, $ts('2026-03-20 00:00:00'));
check('orden mes', 3, $aTiempo['m']);
check('orden días a respuesta', 3, $aTiempo['dr']);
check('orden a tiempo', 'a_tiempo', $aTiempo['at']);
check('orden valor', 450000.0, $aTiempo['valor']);
$tarde = ReporteReparacion::orden($o, $ts('2026-03-06 09:00:00'), 3, $ts('2026-03-20 00:00:00'));
check('orden tarde', 'tarde', $tarde['at']);
$sinHist = ReporteReparacion::orden($o + ['cct_modified' => '2026-03-03 10:00:00'], null, 3, $ts('2026-03-20 00:00:00'));
check('sin historial usa la modificación', 1, $sinHist['dr']);
$pend = ReporteReparacion::orden(['estado' => 'Esperando respuesta'] + $o, null, 3, $ts('2026-03-09 00:00:00'));
check('pendiente vencida', 'vencida', $pend['at']);
check('días esperando', 7, $pend['de']);
check('acta firmada', 'firmada', ReporteReparacion::estadoActa('signed'));
check('acta anulada', 'anulada', ReporteReparacion::estadoActa('cancelled'));
// El acta de otro arreglo anterior del mismo caso no cuenta; gana la primera firmada desde el inicio del ciclo.
$actas = [
  ['estado' => 'firmada', 'creada' => $ts('2026-01-10'), 'firmada' => $ts('2026-01-12')],
  ['estado' => 'firmada', 'creada' => $ts('2026-04-01'), 'firmada' => $ts('2026-04-20')],
  ['estado' => 'firmada', 'creada' => $ts('2026-05-01'), 'firmada' => $ts('2026-05-03')],
];
check('acta del ciclo', $ts('2026-04-20'), ReporteReparacion::actaDelCiclo($actas, $ts('2026-03-15'))['firmada']);
check('acta anterior no cuenta', null, ReporteReparacion::actaDelCiclo([$actas[0]], $ts('2026-03-15')));
check('pendiente del ciclo', 'pendiente', ReporteReparacion::actaDelCiclo([['estado' => 'pendiente', 'creada' => $ts('2026-03-20'), 'firmada' => null]], $ts('2026-03-15'))['estado']);

// Retención
check('tipo terminación', 'terminacion', ReporteRetencion::tipo('Terminación de contrato'));
check('tipo no prórroga', 'no_prorroga', ReporteRetencion::tipo('No prorroga de contrato'));
check('tipo otro', null, ReporteRetencion::tipo('Reparaciones necesarias'));
$ahora = $ts('2026-12-18 12:00:00');
check('salió', 'salio', ReporteRetencion::resultado(['estado' => 'Recibido', 'fin_contrato' => (string) $ts('2026-05-01')], $ahora));
check('retenido', 'retenido', ReporteRetencion::resultado(['estado' => 'Entregado', 'fin_contrato' => (string) $ts('2026-05-01')], $ahora));
check('por definir', 'por_definir', ReporteRetencion::resultado(['estado' => 'Entregado', 'fin_contrato' => (string) $ts('2027-05-01')], $ahora));
check('sin contrato', 'sin_contrato', ReporteRetencion::resultado(null, $ahora));
check('dentro de término', 'dentro', ReporteRetencion::termino($ts('2026-02-01 10:00:00'), $ts('2026-05-01 00:00:00')));
check('fuera de término', 'fuera', ReporteRetencion::termino($ts('2026-02-02 10:00:00'), $ts('2026-05-01 00:00:00')));
check('tasa en fracción', 10.0, ReporteRetencion::tasa('0.1'));
check('tasa con %', 8.0, ReporteRetencion::tasa('8%'));

$plazos = PlazosControlServicios::POR_DEFECTO;
$t = ['_ID' => 50, 'fecha' => '2026-02-01 10:00:00', 'tema_ayuda' => 'Terminacion de contrato', 'estado' => 'Cerrado', 'fecha_actualizacion' => '2026-02-09 10:00:00', 'creador_por' => 'Arrendatario', 'id_empleado' => '2871'];
$sol = ['estado' => 'Fuera de término', 'motivo' => 'Compra de vivienda', 'carta_archivo' => serialize(['tipo_respuesta' => 'Fuera de término', 'fecha_respuesta' => '2026-02-03 15:00:00'])];
$c = ['estado' => 'Recibido', 'fin_contrato' => (string) $ts('2026-05-01'), 'valor_canon' => '1.500.000', 'tasa_administracion' => '10'];
$s = ReporteRetencion::solicitud($t, $sol, $c, $plazos, $ahora);
check('respondida', true, $s['resp']);
check('días a respuesta (acta)', 2, $s['dr']);
check('a tiempo', 'a_tiempo', $s['at']);
check('manda el término respondido', 'fuera', $s['termino']);
check('resultado', 'salio', $s['resultado']);
check('comisión', 150000.0, $s['comision']);
check('origen', 'guardian', $s['o']);
$np = ReporteRetencion::solicitud(['_ID' => 51, 'fecha' => '2026-12-10 10:00:00', 'tema_ayuda' => 'No prórroga de contrato', 'estado' => 'Nuevo'], null, null, $plazos, $ahora);
check('no prórroga vencida', 'vencida', $np['at']);
check('sin contrato sin término', '', $np['termino']);
// No prórroga respondida: la respuesta es la primera gestión (no la última actualización, que crece con cualquier toque).
$npr = ReporteRetencion::solicitud(['_ID' => 52, 'fecha' => '2026-03-02 10:00:00', 'tema_ayuda' => 'No prorroga de contrato', 'estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-30 10:00:00'], null, null, $plazos, $ahora, [$ts('2026-03-02 10:00:30'), $ts('2026-03-04 09:00:00'), $ts('2026-03-30 10:00:00')]);
check('primera gestión', 2, $npr['dr']);
check('no prórroga a tiempo', 'a_tiempo', $npr['at']);
check('no es solicitud', null, ReporteRetencion::solicitud(['tema_ayuda' => 'Ruta', 'fecha' => '2026-01-01'], null, null, $plazos, $ahora));

echo "ReparacionRetencionTest: OK\n";
