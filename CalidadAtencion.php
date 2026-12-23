<?php
// CalidadAtencion.php - Encuestas de atención de los dos paneles y su contraste con lo que se registró. Solo lectura.
//
//   GET reportes/tickets/calidad   cada cierre o postergación de una tarea comercial con su encuesta (contrato de cartera,
//                                  app/Services/ServiceQuality.php). Pide token o sesión: trae lo que respondió el cliente.
//   GET reportes/encuestas         todas las encuestas del año de los dos paneles, agregables, sin número de tarea o caso,
//                                  sin comentarios ni datos del cliente (Gestión de validación y calificación).
//
// Fuentes (las crean los paneles, ver control-servicios-comerciales/docs/encuesta-de-calidad.md):
// - wp_scm_surveys: una fila por encuesta (panel, momento, id_registro = tarea o caso, audiencia, id_empleado, fecha del
//   evento, estado pendiente|procesando|enviada|respondida|omitida, enviada_en, vence, respondida_en, nota 1-5, respuesta,
//   comentario, interno = lo que se registró al capturarla, contraste, revisar, conclusión de quien revisa).
// - wp_scm_task_closures: cada cierre y postergación de una tarea de arriendo con códigos fijos (MotivosCatalogo).
// - Configuración de cada panel: fila encuestas_atencion_{panel} de wp_jet_cct_confi_sistema (modo, prueba, desde, mínimo).
//
// Reglas que se conservan del panel: no responder es «sin respuesta», nunca satisfacción; la nota de una persona solo se
// muestra con el mínimo de respuestas del panel; quien atendió no ve el comentario del cliente (aquí solo sale con rol
// gerencia en reportes/tickets/calidad).

require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/DemandaArriendo.php';

class CalidadAtencion
{
  const VERSION = 1;
  const ZONA = 'America/Bogota';
  const PANELES = ['comercial' => 'Comercial', 'inmobiliario' => 'Inmobiliario'];
  /** Momento => [panel, nombre]. */
  const MOMENTOS = [
    'cierre' => ['comercial', 'Se cierra una tarea de arriendo'],
    'postergacion' => ['comercial', 'Se posterga una tarea de arriendo'],
    'caso' => ['inmobiliario', 'Se cierra un caso'],
    'entrega' => ['inmobiliario', 'Se entrega un inmueble'],
    'recibo' => ['inmobiliario', 'Se recibe un inmueble'],
  ];
  const AUDIENCIAS = ['cliente' => 'Cliente', 'propietario' => 'Propietario', 'arrendatario' => 'Arrendatario', 'copropiedad' => 'Copropiedad', 'tercero' => 'Tercero'];
  const NOTAS = ['5' => 'Excelente', '4' => 'Buena', '3' => 'Regular', '2' => 'Mala', '1' => 'Muy mala'];
  const RESULTADOS_CLIENTE = [
    'skc' => 'Arrendé con SKC SuCasa', 'directo' => 'Arrendé directamente con el propietario', 'otra' => 'Arrendé con otra inmobiliaria', 'externo' => 'Arrendé por otro medio',
    'busca' => 'Sigo buscando', 'pausa' => 'Aplacé la búsqueda', 'desiste' => 'Dejé de buscar', 'desconocido' => 'Prefiero no responder',
  ];
  const MOTIVOS_CLIENTE = [
    'precio' => 'El precio o las condiciones económicas', 'inventario' => 'La ubicación o las características de los inmuebles', 'requisitos' => 'Los documentos o los requisitos',
    'servicio' => 'La atención o el seguimiento', 'personal' => 'Una decisión personal o un cambio de fecha', 'propietario' => 'Una decisión del propietario', 'otro' => 'Otro motivo', 'desconocido' => 'Prefiero no responder',
  ];
  const INFLUENCIA = ['positiva' => 'A favor', 'neutral' => 'No influyó', 'negativa' => 'En contra', 'na' => 'No sé o prefiero no responder'];
  const CONCLUSIONES = ['corroborada' => 'Sí hubo una falla nuestra', 'descartada' => 'No hubo falla', 'inconclusa' => 'No se puede saber'];
  const PREGUNTAS = ['nota' => 'Atención', 'respuesta' => 'Respondimos a tiempo', 'resuelto' => 'Se resolvió', 'claridad' => 'Explicamos el proceso', 'resultado' => 'Cómo va su búsqueda',
    'pausa' => 'Acordó la pausa', 'motivo' => 'Qué influyó más', 'opciones' => 'Opciones acordes', 'seguimiento' => 'Estuvimos pendientes', 'influencia' => 'Cómo influyó la atención'];
  /** Respuestas de opción fija que se envían (las propias de cada panel, x0 y x1, se cuentan aparte). */
  const CLAVES_RESPUESTA = ['respuesta', 'resuelto', 'claridad', 'resultado', 'pausa', 'motivo', 'opciones', 'seguimiento', 'influencia', 'x0', 'x1'];
  /** Estados que entiende cartera (ServiceQuality::aggregate). */
  const ESTADOS = ['pendiente', 'procesando', 'omitida', 'encolada', 'respondida', 'vencida', 'revisar_envio'];
  /** Una encuesta tomada para enviar hace más de esto sin terminar: hay que revisar el envío. */
  const ENVIO_TRABADO = 3600;
  /** Cierre y encuesta se guardan con la misma hora; se acepta este margen. */
  const MARGEN_EMPAREJAR = 300;

  // ======================================================================
  //  Reglas (sin base de datos; tests/CalidadAtencionTest.php)
  // ======================================================================

  /** Estado de la encuesta en el vocabulario de la API. enviada = encolada (salió y espera respuesta) o vencida. */
  public static function estado(array $s, int $ahora): string
  {
    $e = (string) ($s['estado'] ?? '');
    if ($e === 'respondida') return 'respondida';
    if ($e === 'enviada') return (int) ($s['vence'] ?? 0) > 0 && (int) $s['vence'] <= $ahora ? 'vencida' : 'encolada';
    if ($e === 'procesando') return $ahora - (int) ($s['fecha'] ?? 0) > self::ENVIO_TRABADO + 600 ? 'revisar_envio' : 'procesando';
    if ($e === 'omitida') return 'omitida';
    return 'pendiente';
  }

  /** ¿Le llegó al cliente? Solo si salió por algún canal. */
  public static function acuse(string $estado): bool
  {
    return in_array($estado, ['encolada', 'respondida', 'vencida'], true);
  }

  /** JSON guardado → arreglo (vacío si no es válido). */
  public static function decodificar($json): array
  {
    if (is_array($json)) return $json;
    $v = json_decode((string) $json, true);
    return is_array($v) ? $v : [];
  }

  /** Respuestas del cliente con solo las claves conocidas y valores de texto (la nota va aparte). */
  public static function respuestas(array $r): array
  {
    $out = [];
    foreach (self::CLAVES_RESPUESTA as $k) if (isset($r[$k]) && is_scalar($r[$k])) $out[$k] = (string) $r[$k];
    return $out;
  }

  /**
   * Lo que se registró, en el vocabulario de la encuesta. Si la encuesta existe se usa lo congelado al capturarla; si no,
   * se calcula del cierre como lo haría el panel (QualitySurvey::capture). pausa vacía = na (no aplica en un cierre).
   */
  public static function interno(?array $encuesta, array $cierre): array
  {
    $i = $encuesta ? self::decodificar($encuesta['interno'] ?? '') : [];
    $pausa = ($cierre['accion'] ?? '') === 'postergacion';
    $base = [
      'resultado' => $pausa ? 'pausa' : MotivosCatalogo::resultadoEncuesta((string) ($cierre['resultado'] ?? '')),
      'motivo' => $pausa ? 'desconocido' : MotivosCatalogo::familia((string) ($cierre['motivo_codigo'] ?? '')),
      'pausa' => $pausa ? ((string) ($cierre['pausa_acordada'] ?? '') ?: 'desconocido') : 'na',
    ];
    $out = [];
    foreach (['resultado', 'motivo', 'pausa'] as $k) {
      $v = isset($i[$k]) && is_scalar($i[$k]) && (string) $i[$k] !== '' ? (string) $i[$k] : $base[$k];
      $out[$k] = $v;
    }
    $out['alertas'] = (int) ($i['alertas'] ?? 0);
    return $out;
  }

  /**
   * Encuesta de cada cierre o postergación: la del mismo panel comercial, la misma tarea y el mismo momento, guardada a la
   * vez (dentro de MARGEN_EMPAREJAR). Cada encuesta se usa una sola vez. @return array<int,array> id del cierre => encuesta
   */
  public static function emparejar(array $cierres, array $encuestas): array
  {
    $por = [];
    foreach ($encuestas as $s) {
      if (($s['panel'] ?? '') !== 'comercial') continue;
      $por[(int) $s['id_registro'] . '|' . $s['momento']][] = $s;
    }
    $usadas = [];
    $out = [];
    foreach ($cierres as $c) {
      $mejor = null;
      foreach ($por[(int) $c['id_tarea'] . '|' . $c['accion']] ?? [] as $s) {
        if (isset($usadas[(int) $s['id']])) continue;
        $dif = abs((int) $s['fecha'] - (int) $c['fecha']);
        if ($dif > self::MARGEN_EMPAREJAR) continue;
        if ($mejor === null || $dif < abs((int) $mejor['fecha'] - (int) $c['fecha'])) $mejor = $s;
      }
      if ($mejor !== null) {
        $usadas[(int) $mejor['id']] = true;
        $out[(int) $c['id']] = $mejor;
      }
    }
    return $out;
  }

  /** Contraste de la respuesta con lo registrado: coincide, difiere o sin_base (alguno no lo sabe). */
  public static function contraste(array $cliente, array $interno, string $accion): array
  {
    $out = [];
    foreach (array_merge(['resultado', 'motivo'], $accion === 'postergacion' ? ['pausa'] : []) as $k) {
      $a = $cliente[$k] ?? null;
      $b = $interno[$k] ?? null;
      $out[$k] = in_array($a, [null, '', 'desconocido', 'na'], true) || in_array($b, [null, '', 'desconocido', 'na'], true) ? 'sin_base' : ($a === $b ? 'coincide' : 'difiere');
    }
    return $out;
  }

  /**
   * Una fila de reportes/tickets/calidad: el evento (cierre o postergación) con su encuesta, en el formato que valida
   * cartera. Sin encuesta queda omitida con sin_encuesta = true y su motivo.
   */
  public static function fila(array $c, ?array $s, int $mes, string $nombre, bool $gerencia, int $ahora): array
  {
    $estado = $s ? self::estado($s, $ahora) : 'omitida';
    $emp = trim((string) ($c['id_empleado'] ?? ''));
    $interno = self::interno($s, $c);
    $f = [
      'mes' => $mes, 'id_empleado' => ctype_digit($emp) ? (int) $emp : 0, 'funcionario' => $nombre,
      'evento' => $c['accion'] . ':' . (int) $c['id'], 'accion' => (string) $c['accion'], 'id_tarea' => (int) $c['id_tarea'],
      'fecha' => DemandaArriendo::iso((int) $c['fecha']),
      'estado' => $estado, 'acuse' => self::acuse($estado),
      'sin_encuesta' => $s === null,
      'motivo_sin_encuesta' => $s === null ? ((int) ($c['no_contactar'] ?? 0) === 1 ? 'no_contactar' : 'no_creada') : null,
      'interno' => $interno,
      'registro' => [
        'resultado_codigo' => (string) ($c['resultado'] ?? '') ?: null,
        'resultado' => MotivosCatalogo::resultado((string) ($c['resultado'] ?? ''), (string) ($c['tema'] ?? '')),
        'motivo' => trim((string) ($c['motivo'] ?? '')) ?: null,
        'motivo_codigo' => (string) ($c['motivo_codigo'] ?? '') ?: null,
        'categoria' => MotivosCatalogo::categoria($c['accion'] === 'postergacion' ? 'postergacion' : 'desistimiento', (string) ($c['motivo'] ?? '')),
        'motivo_fuente' => (string) ($c['motivo_fuente'] ?? '') ?: null,
        'soporte' => (string) ($c['soporte_tipo'] ?? '') ?: null,
        'por_confirmar' => (string) ($c['revision'] ?? '') === 'pendiente',
        'pausa_acordada' => (string) ($c['pausa_acordada'] ?? '') ?: null,
      ],
      'revisar' => $s ? (int) ($s['revisar'] ?? 0) === 1 : false,
      'revisada' => $s ? trim((string) ($s['conclusion'] ?? '')) !== '' : false,
      'conclusion' => $s && trim((string) ($s['conclusion'] ?? '')) !== '' ? (string) $s['conclusion'] : null,
      'nota' => null, 'cliente' => null, 'contraste' => null,
      'enviada_en' => $s && (int) ($s['enviada_en'] ?? 0) > 0 ? DemandaArriendo::iso((int) $s['enviada_en']) : null,
      'respondida_en' => $s && (int) ($s['respondida_en'] ?? 0) > 0 ? DemandaArriendo::iso((int) $s['respondida_en']) : null,
    ];
    if ($estado === 'respondida') {
      $cliente = self::respuestas(self::decodificar($s['respuesta'] ?? ''));
      $f['nota'] = (int) $s['nota'];
      $f['cliente'] = $cliente;
      $f['contraste'] = self::contraste($cliente, $interno, (string) $c['accion']);
      if ($gerencia && trim((string) ($s['comentario'] ?? '')) !== '') $f['comentario'] = (string) $s['comentario'];
    }
    return $f;
  }

  /** Mes (1-12) y año en Bogotá de un unix. */
  public static function mes(int $ts): array
  {
    $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(self::ZONA));
    return [(int) $d->format('Y'), (int) $d->format('n')];
  }

  /**
   * Meses del rango que tienen registro: desde el mes del primer cierre guardado (antes no existía el dato: no es cero) y,
   * en el año en curso, hasta el mes actual.
   */
  public static function mesesConDatos(int $year, int $desde, int $hasta, ?int $primero, int $ahora): array
  {
    if ($primero === null) return [];
    [$ya, $ma] = self::mes($ahora);
    [$yp, $mp] = self::mes($primero);
    $out = [];
    for ($m = $desde; $m <= $hasta; $m++) {
      if ($year < $yp || ($year === $yp && $m < $mp)) continue;
      if ($year > $ya || ($year === $ya && $m > $ma)) continue;
      $out[] = $m;
    }
    return $out;
  }

  /** ¿Ese tema entra en el pedido? Arriendo incluye «Arriendo o venta», como el cierre del panel. */
  public static function temaEntra(string $temaTarea, string $temaPedido): bool
  {
    $pedido = MotivosCatalogo::negocio($temaPedido);
    $tarea = MotivosCatalogo::negocio($temaTarea);
    if ($pedido === 'arriendo') return in_array($tarea, ['arriendo', 'arriendo_venta'], true);
    if ($pedido === 'venta') return in_array($tarea, ['venta', 'arriendo_venta'], true);
    return $pedido === $tarea;
  }

  /** Una encuesta agregable para reportes/encuestas (sin tarea, caso, persona ni comentario). */
  public static function filaAgregada(array $s, int $ahora): array
  {
    [, $m] = self::mes((int) $s['fecha']);
    $estado = self::estado($s, $ahora);
    $f = ['m' => $m, 'panel' => (string) $s['panel'], 'mom' => (string) $s['momento'], 'aud' => (string) $s['audiencia'], 'emp' => trim((string) $s['id_empleado']),
      'est' => $estado, 'nota' => null, 'r' => null, 'c' => null, 'rev' => (int) ($s['revisar'] ?? 0) === 1 ? 1 : 0,
      'con' => trim((string) ($s['conclusion'] ?? '')) ?: null, 'dr' => null, 'com' => trim((string) ($s['comentario'] ?? '')) !== '' ? 1 : 0];
    if ($estado === 'respondida') {
      $f['nota'] = (int) $s['nota'];
      $f['r'] = self::respuestas(self::decodificar($s['respuesta'] ?? ''));
      $c = self::decodificar($s['contraste'] ?? '');
      $f['c'] = $c ?: null;
      if ((int) ($s['enviada_en'] ?? 0) > 0 && (int) ($s['respondida_en'] ?? 0) >= (int) $s['enviada_en']) {
        $f['dr'] = round(((int) $s['respondida_en'] - (int) $s['enviada_en']) / 86400, 2);
      }
    }
    return $f;
  }

  /** Configuración de la encuesta de un panel tal como la guarda (SurveySettings::load). */
  public static function configuracion(?string $crudo, string $panel): array
  {
    $g = self::decodificar($crudo ?? '');
    $momentos = [];
    foreach (self::MOMENTOS as $k => [$dueno]) {
      if ($dueno !== $panel) continue;
      $propio = is_array($g['momentos'][$k] ?? null) ? $g['momentos'][$k] : [];
      $momentos[$k] = (bool) ($propio['activo'] ?? !isset($g['momentos']));
    }
    $modo = in_array($g['modo'] ?? '', ['apagada', 'prueba', 'activa'], true) ? (string) $g['modo'] : 'prueba';
    $prueba = trim((string) ($g['prueba'] ?? '')) ?: '1';
    return ['modo' => $modo, 'prueba_con' => $modo === 'prueba' ? $prueba : null, 'desde' => (int) ($g['desde'] ?? 0) > 0 ? DemandaArriendo::iso((int) $g['desde']) : null,
      'minimo' => max(1, (int) ($g['minimo'] ?? 10)), 'momentos' => $momentos];
  }

  public static function catalogo(): array
  {
    $mom = [];
    foreach (self::MOMENTOS as $k => [$p, $n]) $mom[$k] = ['panel' => $p, 'nombre' => $n];
    return ['paneles' => self::PANELES, 'momentos' => $mom, 'audiencias' => self::AUDIENCIAS, 'notas' => self::NOTAS, 'resultados' => self::RESULTADOS_CLIENTE,
      'motivos' => self::MOTIVOS_CLIENTE, 'influencia' => self::INFLUENCIA, 'conclusiones' => self::CONCLUSIONES, 'preguntas' => self::PREGUNTAS,
      'estados' => ['pendiente' => 'Lista para enviar', 'procesando' => 'Enviándose', 'omitida' => 'No se envió', 'encolada' => 'Enviada, sin respuesta aún',
        'respondida' => 'Respondida', 'vencida' => 'Venció sin respuesta', 'revisar_envio' => 'Envío trabado']];
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET reportes/tickets/calidad?tema=Arriendo&year=&month_from=&month_to=&id_empleado=&rol= */
  public static function calidadTareas(): void
  {
    $alcance = DemandaArriendo::alcance();
    $db = db();
    $ahora = time();
    $tema = trim((string) param('tema', 'Arriendo')) ?: 'Arriendo';
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $desde = max(1, min(12, (int) param('month_from', 1) ?: 1));
    $hasta = max(1, min(12, (int) param('month_to', 12) ?: 12));
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
    $ids = array_values(array_filter($alcance['ids'] ?? [], fn($i) => $i !== '' && $i !== 'sin_asignar'));
    $gerencia = ($alcance['rol'] ?? '') === 'gerencia';

    $tc = DB_PREFIX . 'scm_task_closures';
    $base = ['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'tema' => $tema, 'year' => $year, 'month_from' => $desde, 'month_to' => $hasta,
      'rol' => $alcance['rol'] ?? null, 'id_empleado' => $ids ? (count($ids) === 1 ? (int) $ids[0] : $ids) : null];
    if (!self::existe($db, $tc)) {
      json($base + ['completo' => false, 'aviso' => 'El panel comercial aún no ha guardado cierres con motivo (tabla scm_task_closures).', 'total' => 0, 'filas' => [], 'meses_con_datos' => []]);
    }
    // Las ventas sin el formulario nuevo también dejan fila, pero sin qué pasó: solo las usa ControlCierres.
    $primero = self::q($db, "SELECT MIN(fecha) AS f FROM `{$tc}`")[0]['f'] ?? null;
    $primero = $primero !== null ? (int) $primero : null;
    $zona = new DateTimeZone(self::ZONA);
    $ini = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $desde), $zona))->getTimestamp();
    $fin = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $hasta), $zona))->modify('+1 month')->getTimestamp() - 1;
    $donde = "c.fecha BETWEEN {$ini} AND {$fin} AND c.accion IN ('cierre', 'postergacion') AND c.resultado NOT IN ('A01', 'A02') AND (c.resultado <> '' OR c.pausa_acordada <> '')";
    if ($ids) $donde .= " AND TRIM(c.id_empleado) IN ('" . implode("','", array_map([$db, 'real_escape_string'], $ids)) . "')";
    $cierres = [];
    foreach (self::q($db, "SELECT c.* FROM `{$tc}` c WHERE {$donde} ORDER BY c.fecha, c.id") as $c) {
      if (self::temaEntra((string) $c['tema'], $tema)) $cierres[] = $c;
    }
    $encuestas = self::encuestasDeTareas($db, array_column($cierres, 'id_tarea'));
    $par = self::emparejar($cierres, $encuestas);
    $nombres = self::nombres($db);
    $filas = [];
    foreach ($cierres as $c) {
      [, $m] = self::mes((int) $c['fecha']);
      $emp = trim((string) $c['id_empleado']);
      $filas[] = self::fila($c, $par[(int) $c['id']] ?? null, $m, $nombres[$emp] ?? ($emp !== '' ? 'Funcionario ' . $emp : 'Sin asignar'), $gerencia, $ahora);
    }
    json($base + [
      'completo' => true,
      'total' => count($filas),
      'meses_con_datos' => self::mesesConDatos($year, $desde, $hasta, $primero, $ahora),
      'datos_desde' => $primero !== null ? DemandaArriendo::iso($primero) : null,
      'configuracion' => self::configuracion(self::valorConfig($db, 'encuestas_atencion_comercial'), 'comercial'),
      'filas' => $filas,
      'meta' => [
        'evento' => 'Un cierre o una postergación de una tarea del tema pedido (Arriendo incluye «Arriendo o venta»), guardado con su motivo en el panel comercial. No entran las repetidas ni las que siguen en otra tarea (A01, A02) ni las entregas que cierra el acta sin el formulario.',
        'estado' => 'omitida = no se envió (o no se creó: sin_encuesta, por ejemplo apagada o en prueba con otra persona); encolada = salió y espera respuesta; vencida = pasaron 7 días sin respuesta; revisar_envio = quedó tomada para enviar sin terminar.',
        'interno' => 'Lo que se registró, congelado al crear la encuesta (o calculado del cierre si no hay encuesta), en el vocabulario de la respuesta del cliente.',
        'privacidad' => 'Sin datos de contacto del cliente. El comentario solo sale con rol gerencia. Con rol consultor solo lo propio.',
        'meses_con_datos' => 'Meses del rango desde el primer cierre guardado; antes no existía el dato (no es cero).',
      ],
    ]);
  }

  /** GET reportes/encuestas?year= */
  public static function encuestas(): void
  {
    $db = db();
    $ahora = time();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $ts = DB_PREFIX . 'scm_surveys';
    $config = [];
    foreach (array_keys(self::PANELES) as $p) $config[$p] = self::configuracion(self::valorConfig($db, 'encuestas_atencion_' . $p), $p);
    $base = ['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'year' => $year, 'configuracion' => $config, 'catalogo' => self::catalogo()];
    if (!self::existe($db, $ts)) {
      json($base + ['existe' => false, 'datos_desde' => null, 'encuestas' => [], 'funcionarios' => new stdClass()]);
    }
    $zona = new DateTimeZone(self::ZONA);
    $ini = (new DateTimeImmutable("{$year}-01-01 00:00:00", $zona))->getTimestamp();
    $fin = (new DateTimeImmutable(($year + 1) . '-01-01 00:00:00', $zona))->getTimestamp() - 1;
    $primero = self::q($db, "SELECT MIN(fecha) AS f FROM `{$ts}`")[0]['f'] ?? null;
    $filas = [];
    $emps = [];
    foreach (self::q($db, "SELECT panel, momento, audiencia, id_empleado, fecha, estado, enviada_en, vence, respondida_en, nota, respuesta, comentario, contraste, revisar, conclusion
      FROM `{$ts}` WHERE fecha BETWEEN {$ini} AND {$fin} ORDER BY fecha, id") as $s) {
      $f = self::filaAgregada($s, $ahora);
      $filas[] = $f;
      if ($f['emp'] !== '') $emps[$f['emp']] = true;
    }
    $nombres = self::nombres($db);
    $func = [];
    foreach (array_keys($emps) as $e) $func[$e] = $nombres[$e] ?? 'Funcionario ' . $e;
    json($base + ['existe' => true, 'datos_desde' => $primero !== null ? DemandaArriendo::iso((int) $primero) : null, 'encuestas' => $filas, 'funcionarios' => $func ?: new stdClass()]);
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Encuestas del panel comercial de esas tareas (cierre y postergación). */
  public static function encuestasDeTareas(mysqli $db, array $tareas): array
  {
    $ts = DB_PREFIX . 'scm_surveys';
    $tareas = array_values(array_unique(array_filter(array_map('intval', $tareas))));
    if (!$tareas || !self::existe($db, $ts)) return [];
    $out = [];
    foreach (array_chunk($tareas, 1000) as $lote) {
      foreach (self::q($db, "SELECT * FROM `{$ts}` WHERE panel = 'comercial' AND momento IN ('cierre', 'postergacion') AND id_registro IN (" . implode(',', $lote) . ')') as $s) $out[] = $s;
    }
    return $out;
  }

  public static function valorConfig(mysqli $db, string $funcion): ?string
  {
    $t = DB_PREFIX . 'jet_cct_confi_sistema';
    if (!self::existe($db, $t)) return null;
    $r = self::q($db, "SELECT valor FROM `{$t}` WHERE funcion = '" . $db->real_escape_string($funcion) . "' ORDER BY _ID DESC LIMIT 1");
    return $r ? (string) $r[0]['valor'] : null;
  }

  public static function nombres(mysqli $db): array
  {
    $out = [];
    foreach (self::q($db, 'SELECT id_empleado, nombre FROM `' . DB_PREFIX . 'jet_cct_funcionarios`') as $f) $out[trim((string) $f['id_empleado'])] = trim((string) $f['nombre']);
    return $out;
  }

  public static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando las encuestas de atención', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  public static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }
}
