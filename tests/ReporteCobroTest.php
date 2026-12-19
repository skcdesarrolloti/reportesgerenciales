<?php
// php tests/ReporteCobroTest.php — reglas de la gestión de cobro (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ReporteCobro.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}
$ts = fn ($f) => SkcColombiaBusinessCalendar::timestamp($f);
$ev = fn ($t, $pb, $b, $f, $n = '', $imp = 2) => ['t' => $t, 'pb' => $pb, 'b' => $b, 'ts' => $ts($f), 'n' => $n, 'imp' => $imp];

// Tipos y recordatorios
check('tipo canon', 'canon', ReporteCobro::tipo('Canon'));
check('tipo vacío = canon', 'canon', ReporteCobro::tipo(''));
check('tipo administración', 'admin', ReporteCobro::tipo('Administración'));
check('tipo servicios', 'servicios', ReporteCobro::tipo('Servicios públicos'));
check('recordatorio de fecha de pago', true, ReporteCobro::esRecordatorio('Notificación informativa de fecha de pago día 5 (primera fecha de pago). Canales: Email.'));
check('gestión normal', false, ReporteCobro::esRecordatorio('Se llamó al arrendatario, se compromete a pagar el viernes.'));
check('fecha unix', $ts('2026-03-02 10:00:00'), ReporteCobro::fechaGestion(['fecha' => (string) $ts('2026-03-02 10:00:00'), 'cct_created' => '2026-04-01 00:00:00']));
check('fecha sin unix = creación', $ts('2026-04-01 00:00:00'), ReporteCobro::fechaGestion(['fecha' => '', 'cct_created' => '2026-04-01 00:00:00']));

// Escalamiento
check('siniestro notificado', 'siniestro', ReporteCobro::etapaDeEvento('siniestro_notificado', ''));
check('carta prejurídica', 'prejuridico', ReporteCobro::etapaDeEvento('letter_sent_prejuridico', ''));
check('cambio de etapa por nota', 'prejuridico', ReporteCobro::etapaDeEvento('stage_changed', 'Estado actualizado a prejuridico'));
check('vuelta a normal', '', ReporteCobro::etapaDeEvento('stage_changed', 'Estado actualizado a normal'));
check('hoy: normal en el auxiliar pero con aviso a la aseguradora', 'siniestro', ReporteCobro::etapaHoy('normal', 'siniestro'));
check('hoy: prejurídico del auxiliar', 'prejuridico', ReporteCobro::etapaHoy('prejuridico', ''));
check('hoy: sin escalar', 'normal', ReporteCobro::etapaHoy('normal', ''));

// Deuda pagada con un abono antes
$e = ReporteCobro::episodios([
  $ev('imported', null, 0, '2026-02-01 09:00:00', 'Cuenta incorporada desde el auxiliar 1380.', 1),
  $ev('debt_detected', 0, 1000000, '2026-03-01 09:00:00'),
  $ev('balance_updated', 1000000, 1300000, '2026-03-15 09:00:00'),
  $ev('balance_updated', 1300000, 600000, '2026-04-01 09:00:00'),
  $ev('payment_received', 600000, 0, '2026-04-15 09:00:00'),
], ['status' => 'al_dia', 'balance' => 0, 'collection_stage' => 'normal'], 1);
check('una deuda', 1, count($e));
check('inicio', $ts('2026-03-01 09:00:00'), $e[0]['d0']);
check('saldo inicial', 1000000.0, $e[0]['saldo']);
check('saldo máximo', 1300000.0, $e[0]['max']);
check('recuperado = abono + pago', 1300000.0, $e[0]['rec']);
check('fin', $ts('2026-04-15 09:00:00'), $e[0]['fin']);
check('sin escalar', '', $e[0]['esc']);
check('no heredada', false, $e[0]['h']);

// Deuda heredada (primera importación), escalada y abierta hoy
$e = ReporteCobro::episodios([
  $ev('debt_detected', null, 2000000, '2026-02-01 09:00:00', 'Cuenta incorporada desde el auxiliar 1380.', 1),
  $ev('letter_sent_prejuridico', null, null, '2026-02-20 09:00:00'),
  $ev('balance_updated', 2000000, 1500000, '2026-03-01 09:00:00'),
], ['status' => 'deuda', 'balance' => 1200000, 'collection_stage' => 'siniestro'], 1);
check('abierta', null, $e[0]['fin']);
check('heredada', true, $e[0]['h']);
check('escalada a siniestro (etapa de hoy)', 'siniestro', $e[0]['esc']);
check('saldo de hoy', 1200000.0, $e[0]['hoy']);
check('recuperado con el saldo de hoy', 800000.0, $e[0]['rec']);

// Dos deudas en la misma cuenta y saldo manual
$e = ReporteCobro::episodios([
  $ev('debt_detected', 0, 500000, '2026-01-10 09:00:00'),
  $ev('manual_balance', 500000, 0, '2026-01-20 09:00:00'),
  $ev('manual_balance', 0, 700000, '2026-05-10 09:00:00'),
  $ev('payment_received', 700000, null, '2026-06-10 09:00:00'),
], null, 1);
check('dos deudas', 2, count($e));
check('primera pagada con saldo manual', $ts('2026-01-20 09:00:00'), $e[0]['fin']);
check('segunda con saldo manual', 700000.0, $e[1]['saldo']);
check('pago sin saldo recupera todo', 700000.0, $e[1]['rec']);

// Gestiones dentro de la deuda
$g = [[$ts('2026-02-25 09:00:00'), '10'], [$ts('2026-03-03 09:00:00'), '2871'], [$ts('2026-05-01 09:00:00'), '10']];
$dentro = ReporteCobro::gestionesDe($g, $ts('2026-03-01 09:00:00'), $ts('2026-04-15 09:00:00'), $ts('2026-12-18 09:00:00'));
check('gestiones de la deuda', 1, count($dentro));
check('primera gestión', '2871', $dentro[0][1]);

echo "ReporteCobroTest: todo bien\n";
