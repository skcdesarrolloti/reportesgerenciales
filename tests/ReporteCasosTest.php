<?php
// php tests/ReporteCasosTest.php — reglas de los casos de Gestión contractual (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../ReporteCasos.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

// Temas y grupos
check('comercial', true, ReporteCasos::esComercial('Arriendo'));
check('comercial acentos', true, ReporteCasos::esComercial(' Avalúo '));
check('no comercial', false, ReporteCasos::esComercial('Reparaciones necesarias'));
check('grupo mantenimiento', 'mantenimiento', ReporteCasos::grupo('Mejoras útiles'));
check('grupo preventiva', 'preventiva', ReporteCasos::grupo('Revisión preventiva'));
check('grupo contractual', 'contractual', ReporteCasos::grupo('No prorroga de contrato'));
check('grupo servicios', 'servicios', ReporteCasos::grupo('Servicio publico critico'));
check('grupo otros', 'otros', ReporteCasos::grupo('Ruta'));

// Origen: Funcionario = app; Propietario, Arrendatario… = Guardian o portal; vacío = antiguo
check('origen app', 'app', ReporteCasos::origen('Funcionario'));
check('origen guardian', 'guardian', ReporteCasos::origen('Arrendatario'));
check('origen vacío', 'sin_dato', ReporteCasos::origen(''));

// Estado
check('cerrado', 'cerrado', ReporteCasos::estado('Cerrado', ''));
check('finalizado', 'cerrado', ReporteCasos::estado('En proceso', 'Finalizado'));
check('espera', 'espera', ReporteCasos::estado('En proceso', 'En espera de respuesta'));
check('abierto', 'abierto', ReporteCasos::estado('Nuevo', 'Nuevo'));
check('magnitud', 'critico', ReporteCasos::magnitud('Crítico'));
check('magnitud vacía', '', ReporteCasos::magnitud('otra'));

// Tiempos (días hábiles; 2026-03-02 es lunes). Solicitud contractual: 4 días.
$config = TicketsSla::defaultConfig();
$base = ['_ID' => 7, 'fecha' => '2026-03-02 08:00:00', 'tema_ayuda' => 'Solicitud contractual', 'creador_por' => 'Propietario', 'id_empleado' => '2871'];
$cerradoATiempo = ReporteCasos::caso($base + ['estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-05 09:00:00'], ReporteCasos::ts('2026-03-03 10:00:00'), $config);
check('plazo', 4, $cerradoATiempo['p']);
check('mes', 3, $cerradoATiempo['m']);
check('días a respuesta', 1, $cerradoATiempo['dr']);
check('días a solución', 3, $cerradoATiempo['ds']);
check('a tiempo', 'a_tiempo', $cerradoATiempo['at']);
check('origen fila', 'guardian', $cerradoATiempo['o']);
check('grupo fila', 'contractual', $cerradoATiempo['g']);

$tarde = ReporteCasos::caso($base + ['estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-12 09:00:00'], null, $config);
check('tarde', 'tarde', $tarde['at']);
check('cerrado sin respuesta: el cierre es la respuesta', $tarde['ds'], $tarde['dr']);

$ahora = ReporteCasos::ts('2026-03-20 08:00:00');
$vencido = ReporteCasos::caso($base + ['estado' => 'Nuevo'], null, $config, $ahora);
check('vencido', 'vencido', $vencido['at']);
check('sin respuesta', null, $vencido['dr']);
check('días abierto', 16, $vencido['da']);

$enPlazo = ReporteCasos::caso($base + ['estado' => 'En proceso'], null, $config, ReporteCasos::ts('2026-03-04 08:00:00'));
check('en plazo', 'en_plazo', $enPlazo['at']);
check('sin fecha', null, ReporteCasos::caso(['tema_ayuda' => 'Ruta'], null, $config));

// Foto de abiertos
$foto = ReporteCasos::abiertosHoy([$cerradoATiempo, $vencido, $enPlazo]);
check('abiertos hoy', 2, $foto['total']);
check('vencidos hoy', 1, $foto['vencidos']);
check('sin respuesta hoy', 2, $foto['sin_respuesta']);
check('más antiguo primero', 16, $foto['mas_antiguos'][0]['da']);
check('por funcionario', '2871', $foto['por_funcionario'][0]['id']);

echo "ReporteCasosTest: OK\n";
