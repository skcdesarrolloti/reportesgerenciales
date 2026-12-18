<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';
require_once __DIR__ . '/PlazosControlServicios.php';
require_once __DIR__ . '/ReporteCasos.php';

/**
 * GET reportes/retencion?year=Y
 * Retención y término contractual de Gestión contractual: solicitudes de terminación y de no prórroga del contrato y
 * casos de retención creados en el año, con su respuesta, su término legal y qué pasó con el contrato.
 *
 * Reglas (control-servicios-inmobiliarios):
 * - Solicitudes: casos (wp_jet_cct_tickets) con tema «Terminacion de contrato», «No prorroga de contrato» o «Retencion
 *   de contrato». La terminación tiene además su fila en wp_jet_cct_solicitudes_terminacion_contrato (motivo, término
 *   con que se respondió y fecha de respuesta en carta_archivo).
 * - Respondida: estado o estado administrativo en los estados de respuesta del panel (ContractRequestReopenService::
 *   ANSWERED_STATES). Fecha de respuesta: la del acta de respuesta (carta_archivo.fecha_respuesta, terminación) o la
 *   primera gestión de un funcionario en el historial (como Casos); si no hay, la última actualización.
 *   Plazo: terminacion_contrato_dias y no_prorroga_contrato_dias (3 días calendario desde la solicitud).
 * - Término: la solicitud está dentro de término si llega a más tardar 3 meses antes del fin del contrato
 *   (HandlesTicketWorkflowActions::contractTerminationTermInfo). En la terminación manda el término con que se respondió.
 * - Resultado: el estado del contrato hoy (wp_jet_cct_contratos_arrendamiento). Recibido, desocupado o desistido = salió;
 *   Entregado con el fin ya pasado = retenido (sigue); Entregado con el fin por venir = por definir.
 */
class ReporteRetencion
{
  public const RESPONDIDA = ['respondida', 'respondido', 'dentro de termino', 'fuera de termino', 'cerrada', 'cerrado', 'finalizada', 'finalizado'];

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

  private static function select(mysqli $db, string $tabla, array $columnas, string $alias): string
  {
    $hay = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $hay[$c['Field']] = true;
    return implode(', ', array_map(fn ($c) => isset($hay[$c]) ? "{$alias}.`{$c}`" : "NULL AS `{$c}`", $columnas));
  }

  public static function clave(?string $t): string
  {
    $t = mb_strtolower(trim((string) $t), 'UTF-8');
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/\s+/', ' ', $t));
  }

  /** terminacion | no_prorroga | retencion | null */
  public static function tipo(?string $tema): ?string
  {
    $k = self::clave($tema);
    if ($k === 'terminacion de contrato') return 'terminacion';
    if ($k === 'no prorroga de contrato') return 'no_prorroga';
    if ($k === 'retencion de contrato') return 'retencion';
    return null;
  }

  /** salio | retenido | por_definir | sin_contrato */
  public static function resultado(?array $contrato, int $ahora): string
  {
    if ($contrato === null) return 'sin_contrato';
    $e = self::clave($contrato['estado'] ?? '');
    if (strpos($e, 'recibido') !== false || strpos($e, 'desocup') !== false || strpos($e, 'desist') !== false) return 'salio';
    $fin = SkcColombiaBusinessCalendar::timestamp($contrato['fin_contrato'] ?? null);
    if (strpos($e, 'entregado') !== false && $fin !== null && $fin < $ahora) return 'retenido';
    return 'por_definir';
  }

  /** dentro | fuera | '' (sin fin de contrato): a más tardar 3 meses antes del fin. */
  public static function termino(int $solicitud, ?int $fin): string
  {
    if ($fin === null) return '';
    $zona = new DateTimeZone('America/Bogota');
    $limite = (new DateTimeImmutable('@' . $fin))->setTimezone($zona)->modify('-3 months')->format('Y-m-d');
    return (new DateTimeImmutable('@' . $solicitud))->setTimezone($zona)->format('Y-m-d') <= $limite ? 'dentro' : 'fuera';
  }

  /** Tasa de administración en % ("10", "10%", 0.1 → 10). */
  public static function tasa($v): float
  {
    $t = PlazosControlServicios::numero($v);
    return $t > 0 && $t <= 1 ? $t * 100 : $t;
  }

  /** Caso + su solicitud de terminación + su contrato → fila compacta. */
  public static function solicitud(array $t, ?array $sol, ?array $contrato, array $plazos, int $ahora, array $gestiones = []): ?array
  {
    $tipo = self::tipo($t['tema_ayuda'] ?? '');
    if ($tipo === null) return null;
    $creada = SkcColombiaBusinessCalendar::timestamp($sol['fecha'] ?? null)
      ?? SkcColombiaBusinessCalendar::timestamp($t['fecha'] ?? null)
      ?? SkcColombiaBusinessCalendar::timestamp($t['cct_created'] ?? null);
    if ($creada === null) return null;
    $zona = new DateTimeZone('America/Bogota');
    $f = (new DateTimeImmutable('@' . $creada))->setTimezone($zona);

    $estSol = self::clave($sol['estado'] ?? '');
    $respondida = in_array(self::clave($t['estado'] ?? ''), self::RESPONDIDA, true)
      || in_array(self::clave($t['estado_administrativo'] ?? ''), self::RESPONDIDA, true)
      || in_array($estSol, self::RESPONDIDA, true);
    $respuesta = null;
    if ($respondida) {
      $carta = @unserialize((string) ($sol['carta_archivo'] ?? ''), ['allowed_classes' => false]);
      if (is_array($carta)) $respuesta = SkcColombiaBusinessCalendar::timestamp($carta['fecha_respuesta'] ?? null);
      // Primera gestión de un funcionario después de crear la solicitud (sin los registros automáticos de la creación).
      $g = array_values(array_filter(array_map('intval', $gestiones), fn ($x) => $x > $creada + 120));
      sort($g);
      $respuesta = $respuesta ?? ($g[0] ?? null) ?? SkcColombiaBusinessCalendar::timestamp($t['fecha_actualizacion'] ?? null) ?? SkcColombiaBusinessCalendar::timestamp($t['cct_modified'] ?? null);
    }
    $plazo = $tipo === 'terminacion' ? $plazos['terminacion_contrato_dias'] : ($tipo === 'no_prorroga' ? $plazos['no_prorroga_contrato_dias'] : null);
    $dr = $respondida ? PlazosControlServicios::diasCalendario($creada, $respuesta) : null;
    $de = $respondida ? null : PlazosControlServicios::diasCalendario($creada, $ahora);
    $at = null;
    if ($plazo !== null) {
      if ($respondida) $at = $dr === null ? null : ($dr <= $plazo ? 'a_tiempo' : 'tarde');
      else $at = $de > $plazo ? 'vencida' : 'en_plazo';
    }

    $fin = $contrato ? SkcColombiaBusinessCalendar::timestamp($contrato['fin_contrato'] ?? null) : null;
    $termino = $tipo === 'retencion' ? '' : self::termino($creada, $fin);
    if ($tipo === 'terminacion' && $estSol === 'dentro de termino') $termino = 'dentro';
    if ($tipo === 'terminacion' && $estSol === 'fuera de termino') $termino = 'fuera';
    $canon = $contrato ? PlazosControlServicios::numero($contrato['valor_canon'] ?? 0) : 0.0;
    $tasa = $contrato ? self::tasa($contrato['tasa_administracion'] ?? 0) : 0.0;
    $creador = self::clave($t['creador_por'] ?? '');

    return [
      'id' => (int) ($t['_ID'] ?? 0),
      'y' => (int) $f->format('Y'),
      'm' => (int) $f->format('n'),
      'tipo' => $tipo,
      'o' => $creador === '' ? 'sin_dato' : ($creador === 'funcionario' ? 'app' : 'guardian'),
      'emp' => trim((string) ($t['id_empleado'] ?? '')),
      'resp' => $respondida,
      'p' => $plazo,
      'dr' => $dr,
      'de' => $de,
      'at' => $at,
      'termino' => $termino,
      'resultado' => self::resultado($contrato, $ahora),
      'canon' => round($canon),
      'comision' => round($canon * $tasa / 100),
      'motivo' => trim((string) ($sol['motivo'] ?? '')),
      'fin' => $fin === null ? '' : (new DateTimeImmutable('@' . $fin))->setTimezone($zona)->format('Y-m'),
    ];
  }

  public static function estadisticas(): void
  {
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $ahora = time();
    $plazos = PlazosControlServicios::leer($db);
    $desde = ($year - 1) . '-01-01 00:00:00';

    $tTk = DB_PREFIX . 'jet_cct_tickets';
    $tickets = self::filas($db, "
      SELECT " . self::select($db, $tTk, ['_ID', 'id_ticket', 'fecha', 'cct_created', 'fecha_actualizacion', 'cct_modified', 'estado', 'estado_administrativo', 'tema_ayuda', 'id_empleado', 'id_contrato', 'contrato', 'creador_por'], 't') . "
      FROM `{$tTk}` t
      WHERE LOWER(TRIM(COALESCE(t.`cct_status`, 'publish'))) = 'publish'
        AND (t.`cct_created` IS NULL OR t.`cct_created` >= '{$desde}')
        AND LOWER(TRIM(COALESCE(t.`tema_ayuda`, ''))) IN ('terminacion de contrato', 'terminación de contrato', 'no prorroga de contrato', 'no prórroga de contrato', 'retencion de contrato', 'retención de contrato')
    ");

    // Solicitudes de terminación por caso (_ID o id_ticket del caso).
    $solicitudes = [];
    $tSol = DB_PREFIX . 'jet_cct_solicitudes_terminacion_contrato';
    if (self::existe($db, $tSol)) {
      foreach (self::filas($db, "SELECT " . self::select($db, $tSol, ['_ID', 'id_ticket', 'fecha', 'estado', 'motivo', 'carta_archivo', 'cct_status'], 's') . " FROM `{$tSol}` s WHERE LOWER(TRIM(COALESCE(s.`cct_status`, 'publish'))) = 'publish'") as $s) {
        $k = trim((string) ($s['id_ticket'] ?? ''));
        if ($k !== '') $solicitudes[$k] = $s;
      }
    }

    // Contratos por _ID y por número.
    $contratos = [];
    $refs = [];
    foreach ($tickets as $t) foreach (['id_contrato', 'contrato'] as $c) {
      $v = trim((string) ($t[$c] ?? ''));
      if ($v !== '') $refs[$v] = true;
    }
    $tCon = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    if ($refs && self::existe($db, $tCon)) {
      foreach (array_chunk(array_keys($refs), 500) as $parte) {
        $lista = implode(',', array_map(fn ($v) => "'" . $db->real_escape_string((string) $v) . "'", $parte));
        foreach (self::filas($db, "SELECT " . self::select($db, $tCon, ['_ID', 'contrato', 'estado', 'fin_contrato', 'valor_canon', 'tasa_administracion'], 'c') . " FROM `{$tCon}` c WHERE CAST(c.`_ID` AS CHAR) IN ({$lista}) OR TRIM(c.`contrato`) IN ({$lista})") as $c) {
          $contratos['id:' . (int) $c['_ID']] = $c;
          if (trim((string) $c['contrato']) !== '') $contratos['num:' . trim((string) $c['contrato'])] = $c;
        }
      }
    }

    $gestiones = ReporteCasos::gestiones($db, array_column($tickets, '_ID'));
    $filas = [];
    foreach ($tickets as $t) {
      $sol = $solicitudes[(string) (int) $t['_ID']] ?? $solicitudes[trim((string) ($t['id_ticket'] ?? ''))] ?? null;
      $idC = trim((string) ($t['id_contrato'] ?? ''));
      $num = trim((string) ($t['contrato'] ?? ''));
      $contrato = ($idC !== '' ? ($contratos['id:' . (int) $idC] ?? $contratos['num:' . $idC] ?? null) : null) ?? ($num !== '' ? ($contratos['num:' . $num] ?? null) : null);
      $fila = self::solicitud($t, $sol, $contrato, $plazos, $ahora, $gestiones[(int) $t['_ID']] ?? []);
      if ($fila !== null && $fila['y'] === $year) $filas[] = $fila;
    }

    $empIds = array_values(array_unique(array_filter(array_column($filas, 'emp'))));
    $funcionarios = [];
    if ($empIds) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $lista = implode(',', array_map(fn ($i) => "'" . $db->real_escape_string($i) . "'", $empIds));
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM `{$func}` WHERE TRIM(id_empleado) IN ({$lista}) GROUP BY TRIM(id_empleado)") as $f) {
        $funcionarios[] = ['id' => (string) $f['id'], 'nombre' => trim((string) $f['nombre'])];
      }
    }

    json([
      'success' => true,
      'year' => $year,
      'version' => 2,
      'plazos' => ['terminacion' => $plazos['terminacion_contrato_dias'], 'no_prorroga' => $plazos['no_prorroga_contrato_dias']],
      'solicitudes' => $filas,
      'funcionarios' => $funcionarios,
    ]);
  }
}
