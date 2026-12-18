<?php
require_once __DIR__ . '/TicketsSla.php';

/**
 * GET reportes/casos?year=Y
 * Casos de Gestión contractual (todo lo que no es tarea comercial) creados en el año, cada uno con sus tiempos ya
 * calculados en días hábiles (lunes a sábado sin festivos, como el panel), y la foto de los casos abiertos hoy.
 *
 * Reglas (control-servicios-inmobiliarios):
 * - Tabla wp_jet_cct_tickets, registros publicados. Creación = `fecha` (unix) o `cct_created`.
 * - Origen: creador_por = Funcionario → creado en la app (panel); Propietario, Arrendatario, Copropiedad o Cliente →
 *   Guardian (WhatsApp) o el portal web, que usan el mismo servicio; vacío → casos antiguos (JetForm).
 * - Magnitud: magnitud_caso (critico, alto, medio, bajo; vacía = sin clasificar; casi solo en mantenimiento).
 * - Gestión: cada registro de un funcionario en wp_jet_cct_historial_del_ticket (respuestas, revisiones, actas,
 *   inventarios, recordatorios…), sin los automáticos de creación («PQR creado desde portal», «Caso administrativo
 *   creado», el del servicio público crítico). Primera respuesta = la primera gestión. Los casos no guardan fecha
 *   de cierre: la de un caso cerrado es su última actualización (fecha_actualizacion o cct_modified), como
 *   Métricas › Casos del panel.
 * - Tiempo máximo de cada tema: el de vencimientos de tareas y casos (TicketsSla, overdue_after, días hábiles) es
 *   lo más que puede pasar un caso SIN GESTIÓN (el «Al día / Atrasado» del panel), no un plazo para cerrarlo.
 *   A tiempo = cerrado sin pasar nunca su tiempo máximo sin gestión; tarde = lo pasó en algún tramo; vencido =
 *   abierto y hoy lleva más de su tiempo máximo sin gestión ni modificación (como el panel: cuenta la última
 *   modificación del caso); en plazo = abierto, al día y sin tramos tarde; espera = postergado o esperando a un
 *   tercero (el panel lo saca de la gestión activa): no se juzga.
 */
class ReporteCasos
{
  /** Temas de las tareas de Gestión comercial: no son casos. */
  public const TEMAS_COMERCIALES = [
    'arriendo', 'venta', 'arriendo o venta', 'arriendo y venta', 'avaluo', 'actualizacion', 'captacion', 'recaptacion', 'retoque',
  ];

  /** Grupo de cada tema (clave normalizada). Lo que no está aquí va a «otros». */
  public const GRUPOS = [
    'mantenimiento' => [
      'reparaciones necesarias', 'reparaciones locativas', 'mejoras utiles', 'reparaciones voluntarias',
      'reparaciones antes de la entrega', 'reparaciones antes del recibo',
    ],
    'preventiva' => ['revision preventiva'],
    'entregas' => ['entrega de inmuebles', 'recibo de inmuebles'],
    'contractual' => [
      'solicitud contractual', 'solicitudes contractuales', 'retencion de contrato', 'no prorroga de contrato', 'terminacion de contrato',
    ],
    'servicios' => ['solicitud de servicios publicos', 'servicio publico critico'],
    'juridico' => ['procesos juridicos', 'proceso juridico'],
    'contable' => ['contable y tributaria', 'certificaciones tributarias'],
  ];

  private const CERRADOS = ['cerrado', 'resuelto', 'finalizado', 'desistido'];
  private const EN_ESPERA = ['postergado', 'en espera de respuesta'];
  private const MAGNITUDES = ['critico', 'alto', 'medio', 'bajo'];
  /** Segundos tras la creación en que un registro del historial es parte de crearla, no una gestión. */
  private const MARGEN_CREACION = 120;
  /** Registros del historial leídos (diagnóstico). */
  private static int $registrosHistorial = 0;

  public static function clave(?string $texto): string
  {
    $t = mb_strtolower(trim((string) $texto), 'UTF-8');
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/\s+/', ' ', $t));
  }

  public static function esComercial(?string $tema): bool
  {
    return in_array(self::clave($tema), self::TEMAS_COMERCIALES, true);
  }

  public static function grupo(?string $tema): string
  {
    $k = self::clave($tema);
    foreach (self::GRUPOS as $grupo => $temas) {
      if (in_array($k, $temas, true)) return $grupo;
      // Variantes con texto adicional («Revisión preventiva 2026», «Reparaciones necesarias urgentes»…).
      foreach ($temas as $t) if (strpos($k, $t) === 0) return $grupo;
    }
    return 'otros';
  }

  /** app (creado por un funcionario en el panel), guardian (Guardian o portal web) o sin_dato (casos antiguos). */
  public static function origen(?string $creadorPor): string
  {
    $k = self::clave($creadorPor);
    if ($k === '') return 'sin_dato';
    return $k === 'funcionario' ? 'app' : 'guardian';
  }

  /** abierto, espera (postergado o esperando respuesta de un tercero) o cerrado. */
  public static function estado(?string $estado, ?string $administrativo): string
  {
    $e = self::clave($estado);
    $a = self::clave($administrativo);
    if (in_array($e, self::CERRADOS, true) || in_array($a, self::CERRADOS, true)) return 'cerrado';
    if (in_array($e, self::EN_ESPERA, true) || in_array($a, self::EN_ESPERA, true)) return 'espera';
    return 'abierto';
  }

  public static function magnitud(?string $m): string
  {
    $k = self::clave($m);
    return in_array($k, self::MAGNITUDES, true) ? $k : '';
  }

  /** Unix de un campo (unix en s o ms, o fecha de texto en hora de Bogotá); null si no sirve. */
  public static function ts($valor): ?int
  {
    return SkcColombiaBusinessCalendar::timestamp($valor);
  }

  /** Como ts(), pero los unix (s o ms) se leen sin crear objetos de fecha: el historial tiene muchos registros. */
  public static function tsRapido($valor): ?int
  {
    if (is_int($valor)) $s = (string) $valor;
    else $s = trim((string) $valor);
    if ($s !== '' && strlen($s) <= 13 && ctype_digit($s)) {
      $n = (int) $s;
      if ($n >= 1000000000000) $n = intdiv($n, 1000);
      return $n > 0 ? $n : null;
    }
    return self::ts($valor);
  }

  /**
   * Tramo más largo sin gestión, en días hábiles. Solo se calcula en los tramos que pueden ganar: los días hábiles
   * nunca superan los días calendario completos del tramo (así no se recorre el calendario por cada registro).
   */
  public static function tramoMasLargo(array $puntos): int
  {
    $tramos = [];
    for ($i = 1; $i < count($puntos); $i++) if ($puntos[$i] > $puntos[$i - 1]) $tramos[] = [$puntos[$i - 1], $puntos[$i]];
    usort($tramos, fn ($a, $b) => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
    $max = 0;
    foreach ($tramos as [$a, $b]) {
      if (intdiv($b - $a, 86400) <= $max) break;
      $max = max($max, SkcColombiaBusinessCalendar::elapsedDays($a, $b));
    }
    return $max;
  }

  /**
   * Un caso → fila compacta con sus tiempos. $gestiones = unix de los registros de funcionarios en su historial
   * (sin los automáticos de creación), en cualquier orden.
   * Campos: id, m (mes de creación), y (año), tema, g (grupo), o (origen), q (quién lo creó), mag, e (estado),
   * emp (responsable), p (tiempo máximo sin gestión, días hábiles), dr (días a la primera respuesta), ds (días a la
   * solución), da (días que lleva abierto, solo abiertos), sg (máximo de días hábiles seguidos sin gestión),
   * ug (días desde la última gestión, solo abiertos), at (a_tiempo | tarde | vencido | en_plazo).
   */
  public static function caso(array $row, array $gestiones, array $config, ?int $ahora = null): ?array
  {
    $creado = self::ts($row['fecha'] ?? null) ?? self::ts($row['cct_created'] ?? null);
    if ($creado === null) return null;
    $ahora = $ahora ?? time();
    $tema = trim((string) ($row['tema_ayuda'] ?? ''));
    $estado = self::estado($row['estado'] ?? '', $row['estado_administrativo'] ?? '');
    $plazo = (int) TicketsSla::calculateState($tema, 0, $config)['due_days'];
    $fecha = (new DateTimeImmutable('@' . $creado))->setTimezone(new DateTimeZone('America/Bogota'));

    $cierre = null;
    if ($estado === 'cerrado') {
      $cierre = self::ts($row['fecha_actualizacion'] ?? null) ?? self::ts($row['cct_modified'] ?? null);
      if ($cierre !== null && $cierre < $creado) $cierre = null;
    }
    $fin = $estado === 'cerrado' ? $cierre : $ahora;
    // Gestiones reales: después de la creación (los registros automáticos de creación quedan en el mismo minuto).
    $g = array_values(array_filter(array_map('intval', $gestiones), fn ($t) => $t > $creado + self::MARGEN_CREACION && ($fin === null || $t <= $fin)));
    sort($g);
    $primera = $g[0] ?? ($cierre ?? null);
    $dr = $primera === null ? null : SkcColombiaBusinessCalendar::elapsedDays($creado, $primera);
    $ds = $cierre === null ? null : SkcColombiaBusinessCalendar::elapsedDays($creado, $cierre);
    $da = $estado === 'cerrado' ? null : SkcColombiaBusinessCalendar::elapsedDays($creado, $ahora);

    // Tramos sin gestión: creación → gestiones → cierre (o hoy, si sigue abierto). En los abiertos, la última
    // modificación del caso también cuenta como gestión, como el «Al día / Atrasado» del panel (CaseUpdateStatus:
    // días desde cct_modified); de los cerrados no hay registro de sus modificaciones intermedias.
    $sg = null;
    $ug = null;
    if ($fin !== null) {
      $puntos = array_merge([$creado], $g);
      if ($estado !== 'cerrado') {
        $modificado = self::ts($row['fecha_actualizacion'] ?? null) ?? self::ts($row['cct_modified'] ?? null);
        if ($modificado !== null && $modificado > $creado && $modificado <= $ahora) $puntos[] = $modificado;
        sort($puntos);
        $ug = SkcColombiaBusinessCalendar::elapsedDays(end($puntos), $ahora);
      }
      $puntos[] = $fin;
      $sg = self::tramoMasLargo($puntos);
    }

    if ($estado === 'cerrado') {
      $at = $sg === null ? null : ($sg <= $plazo ? 'a_tiempo' : 'tarde');
    } elseif ($estado === 'espera') {
      // Postergado o esperando a un tercero: el panel lo saca de la gestión activa y no lo marca atrasado.
      $at = 'espera';
    } elseif ($ug > $plazo) {
      $at = 'vencido';
    } else {
      // Abierto y hoy al día: si antes pasó su tiempo máximo sin gestión ya fue atendido tarde; si no, aún no se juzga.
      $at = $sg > $plazo ? 'tarde' : 'en_plazo';
    }

    return [
      'id' => (int) ($row['_ID'] ?? 0),
      'y' => (int) $fecha->format('Y'),
      'm' => (int) $fecha->format('n'),
      'tema' => $tema === '' ? 'Sin tema' : $tema,
      'g' => self::grupo($tema),
      'o' => self::origen($row['creador_por'] ?? ''),
      'q' => trim((string) ($row['creador_por'] ?? '')),
      'mag' => self::magnitud($row['magnitud_caso'] ?? ''),
      'e' => $estado,
      'emp' => trim((string) ($row['id_empleado'] ?? '')),
      'p' => $plazo,
      'dr' => $dr,
      'ds' => $ds,
      'da' => $da,
      'sg' => $sg,
      'ug' => $ug,
      'at' => $at,
    ];
  }

  /** Foto de los casos abiertos hoy (de cualquier año), con los más antiguos. */
  public static function abiertosHoy(array $casos): array
  {
    $foto = ['total' => 0, 'abiertos' => 0, 'espera' => 0, 'vencidos' => 0, 'sin_respuesta' => 0, 'mas_30' => 0, 'por_grupo' => [], 'por_funcionario' => []];
    $lista = [];
    foreach ($casos as $c) {
      if ($c['e'] === 'cerrado') continue;
      $foto['total']++;
      $foto[$c['e'] === 'espera' ? 'espera' : 'abiertos']++;
      $vencido = $c['at'] === 'vencido' ? 1 : 0;
      $sinResp = $c['dr'] === null ? 1 : 0;
      $foto['vencidos'] += $vencido;
      $foto['sin_respuesta'] += $sinResp;
      $foto['mas_30'] += $c['da'] > 30 ? 1 : 0;
      foreach ([['por_grupo', $c['g']], ['por_funcionario', $c['emp']]] as [$campo, $k]) {
        if (!isset($foto[$campo][$k])) $foto[$campo][$k] = ['total' => 0, 'vencidos' => 0, 'sin_respuesta' => 0, 'dias' => 0];
        $foto[$campo][$k]['total']++;
        $foto[$campo][$k]['vencidos'] += $vencido;
        $foto[$campo][$k]['sin_respuesta'] += $sinResp;
        $foto[$campo][$k]['dias'] += (int) $c['da'];
      }
      $lista[] = $c;
    }
    usort($lista, fn ($a, $b) => $b['da'] <=> $a['da']);
    $foto['mas_antiguos'] = array_slice($lista, 0, 30);
    foreach (['por_grupo', 'por_funcionario'] as $campo) {
      $foto[$campo] = array_map(fn ($k, $v) => ['id' => (string) $k] + $v, array_keys($foto[$campo]), array_values($foto[$campo]));
    }
    return $foto;
  }

  private static function filas(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) return [];
    $out = [];
    while ($row = $res->fetch_assoc()) $out[] = $row;
    return $out;
  }

  /**
   * Gestiones de funcionarios por caso (_ID → [unix…]): registros del historial con funcionario, sin el «PQR creado
   * desde portal» de Guardian/portal (solo observación) ni el «Caso administrativo creado: …». Los demás registros
   * automáticos de creación (p. ej. servicio público crítico) se descartan en caso() por quedar en el mismo minuto.
   */
  public static function gestiones(mysqli $db, array $ids): array
  {
    $hist = DB_PREFIX . 'jet_cct_historial_del_ticket';
    $existe = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($hist) . "'");
    if (!$existe || $existe->num_rows === 0 || !$ids) return [];
    $out = [];
    $cols = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$hist}`") as $c) $cols[$c['Field']] = true;
    $publicado = isset($cols['cct_status']) ? "AND LOWER(TRIM(COALESCE(h.cct_status, 'publish'))) = 'publish'" : '';
    $sinPortal = isset($cols['observacion']) ? "AND NOT (COALESCE(h.respuesta, '') = '' AND COALESCE(h.observacion, '') LIKE 'PQR creado desde portal%')" : '';
    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 800) as $parte) {
      $lista = implode(',', $parte);
      // Sin buffer: fila por fila (el historial puede tener cientos de miles de registros).
      $res = $db->query("
        SELECT CAST(h.id_ticket AS UNSIGNED) AS id, h.fecha, h.cct_created
        FROM `{$hist}` h
        WHERE CAST(h.id_ticket AS UNSIGNED) IN ({$lista})
          {$publicado}
          AND TRIM(COALESCE(h.id_empleado, '')) <> ''
          AND CAST(COALESCE(h.cct_author_id, 0) AS UNSIGNED) <> 0
          AND COALESCE(h.respuesta, '') NOT LIKE 'Caso administrativo creado:%'
          {$sinPortal}
      ", MYSQLI_USE_RESULT);
      if (!$res) continue;
      while ($r = $res->fetch_row()) {
        $ts = self::tsRapido($r[1] ?? null) ?? self::tsRapido($r[2] ?? null);
        if ($ts !== null) $out[(int) $r[0]][] = $ts;
        self::$registrosHistorial++;
      }
      $res->free();
    }
    return $out;
  }

  public static function estadisticas(): void
  {
    $t0 = microtime(true);
    @set_time_limit(120);
    // Si algo fatal pasa (memoria, tiempo), que la respuesta lo diga en vez de un 500 vacío.
    register_shutdown_function(function () use ($t0) {
      $e = error_get_last();
      if (!$e || !in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_USER_ERROR], true)) return;
      if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
      }
      echo json_encode(['error' => true, 'ruta' => 'reportes/casos', 'message' => $e['message'], 'file' => basename((string) $e['file']), 'line' => $e['line'], 'memoria_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'segundos' => round(microtime(true) - $t0, 2), 'registros_historial' => self::$registrosHistorial]);
    });
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $tabla = DB_PREFIX . 'jet_cct_tickets';
    $cols = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $cols[$c['Field']] = true;
    $campo = fn ($c) => isset($cols[$c]) ? "t.`{$c}`" : "NULL";

    $zona = new DateTimeZone('America/Bogota');
    $desde = (new DateTimeImmutable("{$year}-01-01 00:00:00", $zona))->getTimestamp();
    $hasta = (new DateTimeImmutable(($year + 1) . "-01-01 00:00:00", $zona))->getTimestamp();
    $fechaUnix = "CASE WHEN TRIM(CAST(t.`fecha` AS CHAR)) REGEXP '^[0-9]{9,13}$'
      THEN IF(CAST(t.`fecha` AS UNSIGNED) > 9999999999, CAST(t.`fecha` AS UNSIGNED) DIV 1000, CAST(t.`fecha` AS UNSIGNED)) ELSE NULL END";
    $creadoUnix = "COALESCE({$fechaUnix}, UNIX_TIMESTAMP(t.`cct_created`))";
    $cerrado = "(LOWER(TRIM(COALESCE(t.`estado`, ''))) IN ('cerrado','resuelto','finalizado','desistido')
      OR LOWER(TRIM(COALESCE(t.`estado_administrativo`, ''))) IN ('cerrado','resuelto','finalizado','desistido'))";

    // Los del año (por fecha de creación) y los abiertos de cualquier año (para la foto de hoy).
    $rows = self::filas($db, "
      SELECT t.`_ID`, t.`fecha`, t.`cct_created`, t.`fecha_actualizacion`, t.`cct_modified`, t.`estado`,
        t.`estado_administrativo`, t.`tema_ayuda`, t.`id_empleado`, {$campo('creador_por')} AS creador_por,
        {$campo('magnitud_caso')} AS magnitud_caso
      FROM `{$tabla}` t
      WHERE LOWER(TRIM(COALESCE(t.`cct_status`, 'publish'))) = 'publish'
        AND ((({$creadoUnix}) >= {$desde} AND ({$creadoUnix}) < {$hasta}) OR NOT {$cerrado})
    ");
    $rows = array_values(array_filter($rows, fn ($r) => !self::esComercial($r['tema_ayuda'] ?? '')));
    $gestiones = self::gestiones($db, array_column($rows, '_ID'));
    $config = TicketsSla::getConfig($db);
    $ahora = time();

    $delAnio = [];
    $abiertos = [];
    foreach ($rows as $r) {
      $c = self::caso($r, $gestiones[(int) $r['_ID']] ?? [], $config, $ahora);
      if ($c === null) continue;
      if ($c['y'] === $year) $delAnio[] = $c;
      if ($c['e'] !== 'cerrado') $abiertos[] = $c;
    }

    $ids = array_values(array_unique(array_filter(array_merge(array_column($delAnio, 'emp'), array_column($abiertos, 'emp')))));
    $funcionarios = [];
    if ($ids) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $lista = implode(',', array_map(fn ($i) => "'" . $db->real_escape_string($i) . "'", $ids));
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM `{$func}` WHERE TRIM(id_empleado) IN ({$lista}) GROUP BY TRIM(id_empleado)") as $f) {
        $funcionarios[] = ['id' => (string) $f['id'], 'nombre' => trim((string) $f['nombre'])];
      }
    }

    json([
      'success' => true,
      'year' => $year,
      'version' => 2,
      'calendario' => 'Días hábiles: lunes a sábado sin festivos de Colombia (días completos de 24 h).',
      'casos' => $delAnio,
      'abiertos_hoy' => self::abiertosHoy($abiertos),
      'funcionarios' => $funcionarios,
      'plazos' => $config['topics'] ?? [],
      'diagnostico' => ['segundos' => round(microtime(true) - $t0, 2), 'memoria_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'registros_historial' => self::$registrosHistorial],
    ]);
  }
}
