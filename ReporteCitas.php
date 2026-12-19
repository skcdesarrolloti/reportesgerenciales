<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';
require_once __DIR__ . '/PlazosControlServicios.php';
require_once __DIR__ . '/ReporteCasos.php';

/**
 * GET reportes/citas?year=Y
 * Citas con cliente (tareas comerciales) y citas de caso (casos del panel inmobiliario) del año, por la fecha de la cita.
 *
 * Reglas (control-servicios-inmobiliarios y control-servicios-comerciales):
 * - Las citas viven en el calendario compartido `calendario_actividades` (sin prefijo de WordPress), con su categoría en
 *   `categorias_calendario`. Cita = evento ligado a un caso o tarea (`id_ticket` ≠ 0) que quedó en el historial de ese
 *   caso o tarea (`jet_cct_historial_del_ticket.id_evento`, como InternalAdminExternalEvents) o que el panel comercial
 *   marcó `meta_json.tipo = "cita"`. Los «Evento agendado: …» del panel comercial (elaborar contrato, buscar llaves) no
 *   son citas.
 * - Con cliente = la tarea es comercial (estado comercial y sin estado administrativo, InternalAdminExternalEvents::
 *   isCommercialTask); de caso = lo demás.
 * - Estado: «Si» (o realizada) = realizada; «Cancelado» = cancelada (solo el panel comercial); lo demás = pendiente.
 *   Atrasada = pendiente con el fin hace más de 2 días (la regla que bloquea al funcionario en los dos paneles).
 * - Trasladada = `fue_trasladado` (al mover una cita el panel la deja en «No» y marca el traslado).
 * - El panel no guarda cuándo se marcó realizada ni si el cliente no llegó.
 */
class ReporteCitas
{
  /** Días que una cita puede seguir sin cerrar antes de bloquear al funcionario (CalendarStore::BLOCK_GRACE_DAYS). */
  public const GRACIA_DIAS = 2;
  private const REALIZADA = ['si', 'realizada', 'realizado', 'finalizado', 'finalizada'];

  private static function filas(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) return [];
    $out = [];
    while ($row = $res->fetch_assoc()) $out[] = $row;
    return $out;
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $hay = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $hay[$c['Field']] = true;
    return $hay;
  }

  /** realizada | cancelada | pendiente */
  public static function estado(?string $estado): string
  {
    $k = ReporteCasos::clave($estado);
    if (in_array($k, self::REALIZADA, true)) return 'realizada';
    if (strpos($k, 'cancel') === 0) return 'cancelada';
    return 'pendiente';
  }

  /** ¿El panel comercial la marcó como cita en meta_json? */
  public static function metaEsCita(?string $meta): bool
  {
    if ($meta === null || trim($meta) === '') return false;
    $m = json_decode($meta, true);
    return is_array($m) && ReporteCasos::clave((string) ($m['tipo'] ?? '')) === 'cita';
  }

  /** Tarea comercial (cita con cliente): estado comercial y sin estado administrativo. */
  public static function esTareaComercial(?array $ticket): bool
  {
    return is_array($ticket)
      && trim((string) ($ticket['estado_comercial'] ?? '')) !== ''
      && trim((string) ($ticket['estado_administrativo'] ?? '')) === '';
  }

  /**
   * Una cita lista para el reporte, o null si no es del año.
   * @param array $e fila de calendario_actividades (fecha_inicio, fecha_fin, creado_en, estado, fue_trasladado, id_empleado, creado_por, id_categoria, origen_app)
   * @param array|null $t su caso o tarea (tema_ayuda, estado_comercial, estado_administrativo, creado = unix)
   */
  public static function cita(array $e, ?array $t, int $year, int $ahora): ?array
  {
    $ini = SkcColombiaBusinessCalendar::timestamp($e['fecha_inicio'] ?? null);
    if ($ini === null) return null;
    $zona = new DateTimeZone('America/Bogota');
    $d = (new DateTimeImmutable('@' . $ini))->setTimezone($zona);
    if ((int) $d->format('Y') !== $year) return null;
    $fin = SkcColombiaBusinessCalendar::timestamp($e['fecha_fin'] ?? null) ?? $ini;
    $creada = SkcColombiaBusinessCalendar::timestamp($e['creado_en'] ?? null);
    $est = self::estado($e['estado'] ?? '');
    $cliente = $t !== null ? self::esTareaComercial($t) : ReporteCasos::clave($e['origen_app'] ?? '') === 'control-servicios-comerciales';
    $tema = (string) ($t['tema_ayuda'] ?? '');
    $creadoCaso = isset($t['creado']) && $t['creado'] !== null ? (int) $t['creado'] : null;
    return [
      'm' => (int) $d->format('n'),
      'emp' => trim((string) ($e['id_empleado'] ?? '')),
      'cre' => trim((string) ($e['creado_por'] ?? '')),
      'tipo' => $cliente ? 'cliente' : 'caso',
      // Con cliente: el tema de la tarea (arriendo, venta, captación…); de caso: el grupo de Casos (mantenimiento, entregas…).
      'grupo' => $cliente ? (ReporteCasos::clave($tema) ?: 'sin_dato') : ($tema === '' ? 'sin_dato' : ReporteCasos::grupo($tema)),
      'cat' => (int) ($e['id_categoria'] ?? 0),
      'est' => $est,
      'tras' => ReporteCasos::clave($e['fue_trasladado'] ?? '') === 'si',
      'atr' => $est === 'pendiente' && $fin < $ahora - self::GRACIA_DIAS * 86400,
      'fut' => $ini > $ahora,
      // Días calendario: de agendarla a la cita y de crear el caso o la tarea a la cita.
      'ant' => PlazosControlServicios::diasCalendario($creada, $ini),
      'dc' => PlazosControlServicios::diasCalendario($creadoCaso, $ini),
      'min' => $fin > $ini ? (int) round(($fin - $ini) / 60) : 0,
    ];
  }

  public static function estadisticas(): void
  {
    $t0 = microtime(true);
    @set_time_limit(120);
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $ahora = time();
    $cal = 'calendario_actividades';
    $catT = 'categorias_calendario';
    if (!self::existe($db, $cal)) {
      json(['success' => true, 'year' => $year, 'version' => 1, 'calendario' => false, 'citas' => [], 'atrasadas_hoy' => [], 'categorias' => [], 'funcionarios' => []]);
      return;
    }

    // Eventos ligados a un caso o tarea que quedaron en su historial (menos los «Evento agendado» del panel comercial).
    $hist = DB_PREFIX . 'jet_cct_historial_del_ticket';
    $enHistorial = [];
    if (self::existe($db, $hist) && isset(self::columnas($db, $hist)['id_evento'])) {
      $res = $db->query("SELECT DISTINCT CAST(id_evento AS UNSIGNED) FROM `{$hist}`
        WHERE id_evento IS NOT NULL AND TRIM(CAST(id_evento AS CHAR)) NOT IN ('', '0')
          AND COALESCE(respuesta, '') NOT LIKE 'Evento agendado:%'", MYSQLI_USE_RESULT);
      if ($res) {
        while ($r = $res->fetch_row()) $enHistorial[(int) $r[0]] = true;
        $res->free();
      }
    }

    $hay = self::columnas($db, $cal);
    $col = fn ($c) => isset($hay[$c]) ? "`{$c}`" : "NULL AS `{$c}`";
    $desde = $db->real_escape_string(($year) . '-01-01 00:00:00');
    $hasta = $db->real_escape_string(($year + 1) . '-01-01 00:00:00');
    // Las del año y las pendientes de cualquier fecha (para las atrasadas de hoy).
    $eventos = self::filas($db, "SELECT id, id_ticket, fecha_inicio, fecha_fin, estado, id_empleado, {$col('creado_por')}, {$col('id_categoria')},
        {$col('origen_app')}, {$col('meta_json')}, {$col('creado_en')}, {$col('fue_trasladado')}
      FROM `{$cal}`
      WHERE TRIM(COALESCE(CAST(id_ticket AS CHAR), '')) NOT IN ('', '0')
        AND ((fecha_inicio >= '{$desde}' AND fecha_inicio < '{$hasta}') OR estado = 'No')");
    $eventos = array_values(array_filter($eventos, fn ($e) => isset($enHistorial[(int) $e['id']]) || self::metaEsCita($e['meta_json'] ?? null)));

    // Sus casos o tareas.
    $tickets = [];
    $ids = array_values(array_unique(array_map(fn ($e) => (int) $e['id_ticket'], $eventos)));
    $tT = DB_PREFIX . 'jet_cct_tickets';
    if ($ids && self::existe($db, $tT)) {
      $fechaUnix = "CASE WHEN TRIM(CAST(`fecha` AS CHAR)) REGEXP '^[0-9]{9,13}$'
        THEN IF(CAST(`fecha` AS UNSIGNED) > 9999999999, CAST(`fecha` AS UNSIGNED) DIV 1000, CAST(`fecha` AS UNSIGNED)) ELSE NULL END";
      foreach (array_chunk($ids, 800) as $parte) {
        $lista = implode(',', $parte);
        foreach (self::filas($db, "SELECT `_ID`, `tema_ayuda`, `estado_comercial`, `estado_administrativo`,
            COALESCE({$fechaUnix}, UNIX_TIMESTAMP(`cct_created`)) AS creado FROM `{$tT}` WHERE `_ID` IN ({$lista})") as $t) {
          $tickets[(int) $t['_ID']] = $t;
        }
      }
    }

    $citas = [];
    $atrasadas = [];
    foreach ($eventos as $e) {
      $t = $tickets[(int) $e['id_ticket']] ?? null;
      $c = self::cita($e, $t, $year, $ahora);
      if ($c !== null) $citas[] = $c;
      // Atrasadas hoy (de cualquier año): pendientes con el fin hace más de 2 días.
      $fin = SkcColombiaBusinessCalendar::timestamp($e['fecha_fin'] ?? null);
      if (self::estado($e['estado'] ?? '') === 'pendiente' && $fin !== null && $fin < $ahora - self::GRACIA_DIAS * 86400) {
        $emp = trim((string) $e['id_empleado']);
        $tipo = ($t !== null ? self::esTareaComercial($t) : ReporteCasos::clave($e['origen_app'] ?? '') === 'control-servicios-comerciales') ? 'cliente' : 'caso';
        $k = $emp . '|' . $tipo;
        if (!isset($atrasadas[$k])) $atrasadas[$k] = ['id' => $emp, 'tipo' => $tipo, 'total' => 0, 'dias_max' => 0];
        $atrasadas[$k]['total']++;
        $atrasadas[$k]['dias_max'] = max($atrasadas[$k]['dias_max'], (int) PlazosControlServicios::diasCalendario($fin, $ahora));
      }
    }

    $categorias = [];
    if (self::existe($db, $catT)) {
      foreach (self::filas($db, "SELECT id, nombre FROM `{$catT}`") as $c) $categorias[(string) $c['id']] = trim((string) $c['nombre']);
    }

    $emp = [];
    foreach ($citas as $c) foreach (['emp', 'cre'] as $k) if ($c[$k] !== '') $emp[$c[$k]] = true;
    foreach ($atrasadas as $a) if ($a['id'] !== '') $emp[$a['id']] = true;
    $funcionarios = [];
    if ($emp) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $lista = implode(',', array_map(fn ($i) => "'" . $db->real_escape_string((string) $i) . "'", array_keys($emp)));
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM `{$func}` WHERE TRIM(id_empleado) IN ({$lista}) GROUP BY TRIM(id_empleado)") as $f) {
        $funcionarios[] = ['id' => (string) $f['id'], 'nombre' => trim((string) $f['nombre'])];
      }
    }

    json([
      'success' => true,
      'year' => $year,
      'version' => 1,
      'calendario' => true,
      'citas' => $citas,
      'atrasadas_hoy' => array_values($atrasadas),
      'categorias' => $categorias,
      'funcionarios' => $funcionarios,
      'diagnostico' => ['eventos_leidos' => count($eventos), 'en_historial' => count($enHistorial), 'segundos' => round(microtime(true) - $t0, 2)],
    ]);
  }
}
