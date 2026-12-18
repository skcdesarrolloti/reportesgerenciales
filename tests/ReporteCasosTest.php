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

// Tiempos (días hábiles; 2026-03-02 es lunes, el 8 y el 15 son domingo). Solicitud contractual: 4 días sin gestión.
$config = TicketsSla::defaultConfig();
$ts = fn ($f) => ReporteCasos::ts($f);
$base = ['_ID' => 7, 'fecha' => '2026-03-02 08:00:00', 'tema_ayuda' => 'Solicitud contractual', 'creador_por' => 'Propietario', 'id_empleado' => '2871'];
$cerradoATiempo = ReporteCasos::caso($base + ['estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-05 09:00:00'], [$ts('2026-03-03 10:00:00')], $config);
check('plazo', 4, $cerradoATiempo['p']);
check('mes', 3, $cerradoATiempo['m']);
check('días a respuesta', 1, $cerradoATiempo['dr']);
check('días a solución', 3, $cerradoATiempo['ds']);
check('máximo sin gestión', 1, $cerradoATiempo['sg']);
check('a tiempo', 'a_tiempo', $cerradoATiempo['at']);
check('origen fila', 'guardian', $cerradoATiempo['o']);
check('grupo fila', 'contractual', $cerradoATiempo['g']);

// Cerrado a los 9 días, pero con gestión cada 2 o 3 días: atendido a tiempo (el tiempo máximo es sin gestión).
$largoAtendido = ReporteCasos::caso($base + ['estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-12 09:00:00'], [$ts('2026-03-04 08:00:00'), $ts('2026-03-07 08:00:00'), $ts('2026-03-10 08:00:00')], $config);
check('solución larga', 9, $largoAtendido['ds']);
check('tramos cortos', 3, $largoAtendido['sg']);
check('largo pero atendido a tiempo', 'a_tiempo', $largoAtendido['at']);

$tarde = ReporteCasos::caso($base + ['estado' => 'Cerrado', 'fecha_actualizacion' => '2026-03-12 09:00:00'], [], $config);
check('tarde', 'tarde', $tarde['at']);
check('cerrado sin gestión: el cierre es la respuesta', $tarde['ds'], $tarde['dr']);

// El registro automático de la creación (mismo minuto) no es una respuesta.
$ahora = $ts('2026-03-20 08:00:00');
$vencido = ReporteCasos::caso($base + ['estado' => 'Nuevo'], [$ts('2026-03-02 08:00:40')], $config, $ahora);
check('vencido', 'vencido', $vencido['at']);
check('sin respuesta', null, $vencido['dr']);
check('días abierto', 16, $vencido['da']);
check('días sin gestión hoy', 16, $vencido['ug']);

$retomado = ReporteCasos::caso($base + ['estado' => 'En proceso'], [$ts('2026-03-18 08:00:00')], $config, $ahora);
check('abierto al día pero con un tramo tarde', 'tarde', $retomado['at']);
check('días desde la última gestión', 2, $retomado['ug']);

// Abierto: la última modificación del caso cuenta como gestión (como el panel).
$modificado = ReporteCasos::caso($base + ['estado' => 'En proceso', 'fecha_actualizacion' => '2026-03-19 08:00:00'], [], $config, $ahora);
check('modificado ayer: al día', 1, $modificado['ug']);
check('modificado ayer, pero con un tramo tarde antes', 'tarde', $modificado['at']);
$modificadoReciente = ReporteCasos::caso($base + ['estado' => 'En proceso', 'fecha_actualizacion' => '2026-03-03 08:00:00'], [], $config, $ts('2026-03-06 08:00:00'));
check('modificado dentro del plazo: en plazo', 'en_plazo', $modificadoReciente['at']);
$espera = ReporteCasos::caso($base + ['estado' => 'En proceso', 'estado_administrativo' => 'Postergado'], [], $config, $ahora);
check('en espera no se juzga', 'espera', $espera['at']);
$enPlazo = ReporteCasos::caso($base + ['estado' => 'En proceso'], [], $config, $ts('2026-03-04 08:00:00'));
check('en plazo', 'en_plazo', $enPlazo['at']);
check('sin fecha', null, ReporteCasos::caso(['tema_ayuda' => 'Ruta'], [], $config));

// Foto de abiertos
$foto = ReporteCasos::abiertosHoy([$cerradoATiempo, $vencido, $enPlazo]);
check('abiertos hoy', 2, $foto['total']);
check('vencidos hoy', 1, $foto['vencidos']);
check('sin respuesta hoy', 2, $foto['sin_respuesta']);
check('más antiguo primero', 16, $foto['mas_antiguos'][0]['da']);
check('por funcionario', '2871', $foto['por_funcionario'][0]['id']);

echo "ReporteCasosTest: OK\n";
