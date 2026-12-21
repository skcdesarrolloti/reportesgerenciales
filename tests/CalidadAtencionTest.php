<?php
// php tests/CalidadAtencionTest.php — encuestas de atención y su contraste (sin base de datos). Si cartera está al lado,
// pasa una respuesta de reportes/tickets/calidad por su validador (ServiceQuality::aggregate).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../ColombiaBusinessCalendar.php';
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../CalidadAtencion.php';
require_once __DIR__ . '/../MotivosCierre.php';

$fallas = 0;
function check($nombre, $esperado, $real)
{
  global $fallas;
  if ($esperado !== $real) {
    $fallas++;
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', real ' . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n");
  }
}
$ts = fn(string $f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$ahora = $ts('2026-12-21 16:00:00');

// Estados
check('respondida', 'respondida', CalidadAtencion::estado(['estado' => 'respondida'], $ahora));
check('enviada vigente = encolada', 'encolada', CalidadAtencion::estado(['estado' => 'enviada', 'vence' => $ahora + 10], $ahora));
check('enviada vencida', 'vencida', CalidadAtencion::estado(['estado' => 'enviada', 'vence' => $ahora - 10], $ahora));
check('tomada hace poco', 'procesando', CalidadAtencion::estado(['estado' => 'procesando', 'fecha' => $ahora - 900], $ahora));
check('envío trabado', 'revisar_envio', CalidadAtencion::estado(['estado' => 'procesando', 'fecha' => $ahora - 7200], $ahora));
check('pendiente', 'pendiente', CalidadAtencion::estado(['estado' => 'pendiente'], $ahora));
check('acuse de encolada', true, CalidadAtencion::acuse('encolada'));
check('sin acuse si se omitió', false, CalidadAtencion::acuse('omitida'));

// Lo registrado, en el vocabulario de la encuesta
$cierre = ['id' => 7, 'id_tarea' => 100, 'accion' => 'cierre', 'resultado' => 'R02', 'motivo' => 'Se cansó de esperar', 'motivo_codigo' => 'M08', 'fecha' => $ts('2026-12-21 10:00:00'), 'id_empleado' => '12', 'pausa_acordada' => ''];
check('interno calculado del cierre', ['resultado' => 'directo', 'motivo' => 'servicio', 'pausa' => 'na', 'alertas' => 0], CalidadAtencion::interno(null, $cierre));
check('interno guardado manda; pausa vacía = na', ['resultado' => 'otra', 'motivo' => 'precio', 'pausa' => 'na', 'alertas' => 2],
  CalidadAtencion::interno(['interno' => json_encode(['resultado' => 'otra', 'motivo' => 'precio', 'pausa' => '', 'alertas' => 2])], $cierre));
$pausa = ['id' => 8, 'id_tarea' => 101, 'accion' => 'postergacion', 'resultado' => '', 'motivo' => 'Se muda más adelante', 'motivo_codigo' => 'P02', 'pausa_acordada' => 'si', 'fecha' => $ts('2026-12-21 11:00:00'), 'id_empleado' => '12'];
check('interno de postergación', ['resultado' => 'pausa', 'motivo' => 'desconocido', 'pausa' => 'si', 'alertas' => 0], CalidadAtencion::interno(null, $pausa));

// Contraste
check('contraste', ['resultado' => 'difiere', 'motivo' => 'coincide'], CalidadAtencion::contraste(['resultado' => 'otra', 'motivo' => 'servicio'], ['resultado' => 'directo', 'motivo' => 'servicio'], 'cierre'));
check('sin base si alguno no sabe', ['resultado' => 'sin_base', 'motivo' => 'sin_base', 'pausa' => 'coincide'],
  CalidadAtencion::contraste(['resultado' => 'desconocido', 'motivo' => 'otro', 'pausa' => 'si'], ['resultado' => 'pausa', 'motivo' => 'desconocido', 'pausa' => 'si'], 'postergacion'));

// Emparejar cierre y encuesta (misma tarea, mismo momento, misma hora)
$enc = [
  ['id' => 1, 'panel' => 'comercial', 'momento' => 'cierre', 'id_registro' => 100, 'fecha' => $cierre['fecha'], 'estado' => 'respondida', 'nota' => 2,
    'respuesta' => json_encode(['nota' => '2', 'resultado' => 'otra', 'motivo' => 'servicio', 'respuesta' => 'no', 'opciones' => 'si', 'seguimiento' => 'no', 'influencia' => 'negativa']),
    'interno' => json_encode(['resultado' => 'directo', 'motivo' => 'servicio', 'pausa' => '', 'alertas' => 1]), 'revisar' => 1, 'conclusion' => '', 'comentario' => 'Nadie me volvió a llamar',
    'enviada_en' => $cierre['fecha'] + 900, 'respondida_en' => $cierre['fecha'] + 4000, 'vence' => $cierre['fecha'] + 7 * 86400, 'contraste' => '{}'],
  ['id' => 2, 'panel' => 'inmobiliario', 'momento' => 'cierre', 'id_registro' => 100, 'fecha' => $cierre['fecha'], 'estado' => 'enviada'],
  ['id' => 3, 'panel' => 'comercial', 'momento' => 'postergacion', 'id_registro' => 101, 'fecha' => $pausa['fecha'] + 9999, 'estado' => 'enviada'],
];
$par = CalidadAtencion::emparejar([$cierre, $pausa], $enc);
check('empareja la del panel comercial', 1, $par[7]['id'] ?? null);
check('no empareja con otra hora', false, isset($par[8]));

// Fila del contrato con cartera
$f = CalidadAtencion::fila($cierre, $par[7], 12, 'Ana', false, $ahora);
check('fila: evento único', 'cierre:7', $f['evento']);
check('fila: acuse', true, $f['acuse']);
check('fila: sin comentario si no es gerencia', false, isset($f['comentario']));
check('fila: contraste', ['resultado' => 'difiere', 'motivo' => 'coincide'], $f['contraste']);
check('fila: categoría del motivo', 'atencion', $f['registro']['categoria']);
check('fila gerencia trae comentario', 'Nadie me volvió a llamar', CalidadAtencion::fila($cierre, $par[7], 12, 'Ana', true, $ahora)['comentario'] ?? null);
$sin = CalidadAtencion::fila($pausa, null, 12, 'Ana', true, $ahora);
check('sin encuesta = omitida', ['omitida', false, true, 'no_creada'], [$sin['estado'], $sin['acuse'], $sin['sin_encuesta'], $sin['motivo_sin_encuesta']]);

// Meses con datos: desde el primer cierre guardado y hasta el mes actual
check('meses con datos', [12], CalidadAtencion::mesesConDatos(2026, 1, 12, $ts('2026-12-21 09:00:00'), $ahora));
check('año sin datos', [], CalidadAtencion::mesesConDatos(2025, 1, 12, $ts('2026-12-21 09:00:00'), $ahora));
check('sin cierres guardados', [], CalidadAtencion::mesesConDatos(2026, 1, 12, null, $ahora));
check('arriendo incluye arriendo o venta', true, CalidadAtencion::temaEntra('Arriendo o venta', 'Arriendo'));
check('venta no entra en arriendo', false, CalidadAtencion::temaEntra('Venta', 'Arriendo'));

// Fila agregada (Gestión): sin tarea, sin comentario
$a = CalidadAtencion::filaAgregada($enc[0] + ['audiencia' => 'cliente', 'id_empleado' => '12'], $ahora);
check('agregada sin tarea ni comentario', [false, false, 1], [isset($a['id_registro']), isset($a['comentario']), $a['com']]);
check('agregada: días a la respuesta', round(3100 / 86400, 2), $a['dr']);

// Configuración guardada del panel
$cfg = CalidadAtencion::configuracion(json_encode(['modo' => 'activa', 'minimo' => 5, 'desde' => $ts('2026-12-21 08:00:00'), 'momentos' => ['cierre' => ['activo' => true]]]), 'comercial');
check('configuración: modo y mínimo', ['activa', null, 5], [$cfg['modo'], $cfg['prueba_con'], $cfg['minimo']]);
check('configuración: un momento nuevo nace apagado', ['cierre' => true, 'postergacion' => false], $cfg['momentos']);
check('configuración por defecto: en prueba con el 1', ['prueba', '1', 10], array_values(array_intersect_key(CalidadAtencion::configuracion(null, 'inmobiliario'), ['modo' => 1, 'prueba_con' => 1, 'minimo' => 1])));

// Evento del reporte de motivos: con la encuesta, sin número de tarea
$e = MotivosCierre::evento($cierre + ['tema' => 'Arriendo', 'motivo_fuente' => 'cliente', 'canal' => 'WhatsApp', 'soporte_tipo' => 'ninguno', 'revision' => 'pendiente', 'ofrecido' => 'si',
  'inmobiliaria' => '', 'intentos' => 0, 'no_contactar' => 0], $par[7], 12, [], $ahora);
check('evento sin tarea', false, isset($e['tarea']) || isset($e['id_tarea']));
check('evento por confirmar con encuesta respondida', [1, 'respondida', 2, 'difiere'], [$e['confirmar'], $e['encuesta']['est'], $e['encuesta']['nota'], $e['encuesta']['c']['resultado']]);

// Validador de cartera (si está al lado)
$cartera = __DIR__ . '/../../../cartera/app/Services/ServiceQuality.php';
if (is_file($cartera)) {
  require_once $cartera;
  $filas = [CalidadAtencion::fila($cierre, $par[7], 12, 'Ana', true, $ahora), $sin];
  $d = ['success' => true, 'completo' => true, 'tema' => 'Arriendo', 'year' => 2026, 'month_from' => 12, 'month_to' => 12, 'total' => 2, 'meses_con_datos' => [12], 'filas' => $filas];
  $d = json_decode(json_encode($d), true); // como llega por la red
  try {
    $r = \App\Services\ServiceQuality::aggregate($d, 'Arriendo', 2026, 12, 12, 0, true);
    check('cartera: eventos', 2, $r['total']['events']);
    check('cartera: respondidas', 1, $r['total']['answered']);
    check('cartera: difiere', 1, $r['total']['diff']);
    check('cartera: por revisar', 1, $r['total']['todo']);
    check('cartera: omitidas', 1, $r['total']['omitted']);
    echo "Validado con ServiceQuality de cartera.\n";
  } catch (Throwable $ex) {
    $fallas++;
    fwrite(STDERR, 'FALLA cartera rechaza la respuesta: ' . $ex->getMessage() . "\n");
  }
} else {
  echo "Cartera no está al lado: no se valida con su código.\n";
}

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "CalidadAtencionTest: todo bien\n";
