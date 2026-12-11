<?php
require_once __DIR__ . '/../RevisionesCumplimiento.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$bogota = new DateTimeZone('America/Bogota');
$ts = function ($fecha) use ($bogota) {
  return (new DateTimeImmutable($fecha, $bogota))->getTimestamp();
};
$ahora = $ts('2026-11-05 23:59:59');
$servicios = serialize(['Energia']);

$contratos = [
  // Anterior a 2026, preventiva de 2025 con vencimiento en noviembre; servicios vencen en noviembre.
  ['_ID' => 1, 'fecha_entrega' => $ts('2024-03-01'), 'ultima_revision_preventiva' => $ts('2025-11-10'),
    'ultima_revision_servicios' => $ts('2026-08-20'), 'servicios_publicos' => $servicios],
  // Preventiva hecha en 2026; servicios todavia no vencen en el corte.
  ['_ID' => 2, 'fecha_entrega' => $ts('2024-03-01'), 'ultima_revision_preventiva' => $ts('2026-02-10'),
    'ultima_revision_servicios' => $ts('2026-10-20'), 'servicios_publicos' => $servicios],
  // Entregado en 2026 no aplica preventiva. Lista vacia explicita no aplica servicios.
  ['_ID' => 3, 'fecha_entrega' => $ts('2026-02-01'), 'servicios_publicos' => serialize([]), 'luz' => '123'],
  // La fecha manual reemplaza el calculo.
  ['_ID' => 4, 'fecha_entrega' => $ts('2026-02-01'), 'ultima_revision_servicios' => $ts('2026-01-10'),
    'proxima_revision_servicios' => $ts('2026-12-15'), 'servicios_publicos' => $servicios],
  // Campo vacio con cuenta legada: tiene servicios, y usa el mes programado.
  ['_ID' => 5, 'fecha_entrega' => $ts('2026-03-10'), 'servicios_publicos' => '', 'agua' => '999', 'mes_revision_servicios' => '6'],
  // Sin ultima revision, recupera la fecha real desde la tabla de revisiones.
  ['_ID' => 6, 'contrato' => 'C-6', 'id_inmueble' => '77', 'fecha_entrega' => $ts('2026-01-10'), 'servicios_publicos' => $servicios],
];

$revisiones = [
  ['id_contrato' => '6', 'id_inmueble' => '77', 'contrato' => 'C-6', 'fecha' => $ts('2026-08-15')],
  ['id_contrato' => '6', 'id_inmueble' => 'otro', 'contrato' => 'C-6', 'fecha' => $ts('2026-10-30')],
  ['id_contrato' => '6', 'id_inmueble' => '77', 'contrato' => 'C-6', 'fecha' => $ts('2026-12-30')],
];
$recuperadas = RevisionesCumplimiento::fechasRecuperadas($contratos, $revisiones, $ahora);
check('fecha recuperada', [6 => $ts('2026-08-15')], $recuperadas);

$pendientes = RevisionesCumplimiento::contarPendientes($contratos, $recuperadas, $ahora);
check('total preventiva', 1, $pendientes['pendientes_preventiva']);
check('mes preventiva', 1, $pendientes['por_mes_preventiva'][10]['total']);
check('total servicios', 3, $pendientes['pendientes_servicios']);
check('servicios junio', 1, $pendientes['por_mes_servicios'][5]['total']);
check('servicios noviembre', 2, $pendientes['por_mes_servicios'][10]['total']);

// Fin de mes: agosto 31 + 3 meses cae en noviembre 30, no en diciembre.
$finDeMes = RevisionesCumplimiento::contarPendientes(
  [['_ID' => 7, 'fecha_entrega' => $ts('2024-01-01'), 'ultima_revision_preventiva' => $ts('2026-01-01'),
    'ultima_revision_servicios' => $ts('2026-08-31'), 'servicios_publicos' => $servicios]],
  [],
  $ts('2026-11-30 23:59:59')
);
check('tope fin de mes', 1, $finDeMes['por_mes_servicios'][10]['total']);

// Vence por revision anterior + ciclo: mayo -> agosto; agosto -> noviembre.
$revisiones = [
  ['id_contrato' => '1', 'fecha' => $ts('2026-05-10')],
  ['id_contrato' => '1', 'fecha' => $ts('2026-08-12')], // Vencia en agosto, a tiempo.
  ['id_contrato' => '2', 'fecha' => $ts('2026-04-02')],
  ['id_contrato' => '2', 'fecha' => $ts('2026-10-20')], // Vencia en julio, tarde.
  ['id_contrato' => '3', 'fecha' => $ts('2026-10-21')], // Sin anterior: cuenta en octubre.
  ['id_contrato' => '4', 'fecha' => $ts('2025-01-05')],
  ['id_contrato' => '4', 'fecha' => $ts('2026-11-02')], // Vencia en 2025: solo suma al acumulado.
  ['id_contrato' => '5', 'fecha' => $ts('2026-07-01')],
  ['id_contrato' => '5', 'fecha' => $ts('2026-08-30')], // Vencia en octubre, hecha antes.
];
$clasificadas = RevisionesCumplimiento::clasificarRevisiones($revisiones, 3, 2026);
check('a tiempo agosto', 1, $clasificadas['a_tiempo'][8]);
check('tarde julio', 1, $clasificadas['tarde'][7]);
check('sin anterior y adelantada en octubre', 2, $clasificadas['a_tiempo'][10]);
check('vencida de otro anio no entra al mes', 0, $clasificadas['a_tiempo'][11] + $clasificadas['tarde'][1]);
check('realizadas de 2026', 8, array_sum($clasificadas['realizadas']));

$porMes = [];
for ($m = 1; $m <= 12; $m++) $porMes[] = ['month' => $m, 'total' => $m === 11 ? 3 : ($m === 12 ? 5 : 0)];
$pendientesV2 = [
  'version' => 2, 'fecha_corte' => '2026-11-04', 'pendientes_preventiva' => 8, 'pendientes_servicios' => 3,
  'por_mes_preventiva' => $porMes, 'por_mes_servicios' => $porMes,
];
$v2 = RevisionesCumplimiento::resumen($pendientesV2, $revisiones, $revisiones, 7, 2026);
check('total incluye las tarde', 2, $v2['servicios']['mes']['total']);
check('las tarde no cumplen el mes', 50.0, $v2['servicios']['mes']['porcentaje']);
check('compensacion recibe a tiempo', 1, $v2['realizadas_servicios']);
check('acumulado sin meses posteriores', 3, $v2['preventiva']['acumulado']['pendientes']);
check('acumulado cuenta todo lo hecho', 8, $v2['servicios']['acumulado']['realizadas']);
$conCampo = RevisionesCumplimiento::resumen(['pendientes_preventiva_hasta_fecha' => 2] + $pendientesV2, $revisiones, $revisiones, 7, 2026);
check('usa el dato del snapshot', 2, $conCampo['preventiva']['acumulado']['pendientes']);

// Snapshots anteriores: por_mes ya era el total a realizar.
$v1 = RevisionesCumplimiento::resumen([
  'pendientes_preventiva' => 3, 'pendientes_servicios' => 3,
  'por_mes_preventiva' => $porMes, 'por_mes_servicios' => $porMes,
], $revisiones, $revisiones, 11, 2026);
check('v1 conserva total', 3, $v1['pendientes_preventiva']);

echo "OK\n";
