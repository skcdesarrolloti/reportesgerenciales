<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';
require_once __DIR__ . '/PlazosControlServicios.php';

/**
 * GET reportes/reparacion?year=Y
 * Ciclo de reparación de Gestión contractual: de la cotización aprobada a sus órdenes de mantenimiento y al acta de
 * satisfacción firmada. Devuelve filas compactas del año; el navegador filtra por meses y persona.
 *
 * Reglas (control-servicios-inmobiliarios):
 * - Órdenes: wp_jet_cct_ordenes (publicadas). Estado Esperando respuesta → Aprobada o Desaprobada. La orden no guarda
 *   su fecha de respuesta: se toma del historial del caso («Se ha aprobado/desaprobado la orden … #id», con id_orden)
 *   y, si no está, de su última modificación. Plazo de respuesta: ordenes_sin_respuesta_dias (3 días calendario).
 * - Cotización aprobada: estado Aprobada o Finalizada, en el mes de su respuesta (fecha_respuesta o fecha). Costo =
 *   mano de obra + materiales + maquinaria + otros costos; ejecutado = suma de sus órdenes aprobadas.
 * - Actas de satisfacción: wp_scm_ticket_completion_acts (pending, signed, cancelled, archived) y las antiguas de
 *   wp_jet_cct_actas_de_satisfaccion que no pasaron al módulo nuevo (cuentan como firmadas). La firma cierra el caso.
 */
class ReporteReparacion
{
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

  /** Lista de columnas para el SELECT: las que existen; las demás como NULL con su alias. */
  private static function select(mysqli $db, string $tabla, array $columnas, string $alias = 't'): string
  {
    $hay = [];
    foreach (self::filas($db, "SHOW COLUMNS FROM `{$tabla}`") as $c) $hay[$c['Field']] = true;
    return implode(', ', array_map(fn ($c) => isset($hay[$c]) ? "{$alias}.`{$c}`" : "NULL AS `{$c}`", $columnas));
  }

  private static function ts($v): ?int
  {
    return SkcColombiaBusinessCalendar::timestamp($v);
  }

  private static function clave(?string $t): string
  {
    $t = mb_strtolower(trim((string) $t), 'UTF-8');
    return strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
  }

  /** pendiente | aprobada | desaprobada */
  public static function estadoOrden(?string $estado): string
  {
    $e = self::clave($estado);
    if ($e === 'aprobada') return 'aprobada';
    if ($e === 'desaprobada') return 'desaprobada';
    return 'pendiente';
  }

  /** Mano de obra, Materiales, Maquinaria u Otros costos. */
  public static function categoria(?string $c): string
  {
    $k = self::clave($c);
    if (strpos($k, 'mano') !== false || strpos($k, 'obra') !== false) return 'Mano de obra';
    if (strpos($k, 'material') !== false) return 'Materiales';
    if (strpos($k, 'maquin') !== false || strpos($k, 'equipo') !== false) return 'Maquinaria';
    return $k === '' ? 'Sin categoría' : 'Otros costos';
  }

  /**
   * Orden → fila compacta. $respuesta = unix de su respuesta (historial) o null.
   * at: a_tiempo / tarde (respondida dentro o fuera del plazo), vencida (esperando y ya pasó), en_plazo.
   */
  public static function orden(array $o, ?int $respuesta, int $plazo, int $ahora): ?array
  {
    $creada = self::ts($o['fecha'] ?? null) ?? self::ts($o['cct_created'] ?? null);
    if ($creada === null) return null;
    $estado = self::estadoOrden($o['estado'] ?? '');
    if ($estado !== 'pendiente' && $respuesta === null) $respuesta = self::ts($o['cct_modified'] ?? null);
    $dr = $estado === 'pendiente' ? null : PlazosControlServicios::diasCalendario($creada, $respuesta);
    $de = $estado === 'pendiente' ? PlazosControlServicios::diasCalendario($creada, $ahora) : null;
    if ($estado === 'pendiente') $at = $de > $plazo ? 'vencida' : 'en_plazo';
    else $at = $dr === null ? null : ($dr <= $plazo ? 'a_tiempo' : 'tarde');
    $f = (new DateTimeImmutable('@' . $creada))->setTimezone(new DateTimeZone('America/Bogota'));
    return [
      'id' => (int) ($o['_ID'] ?? 0),
      'y' => (int) $f->format('Y'),
      'm' => (int) $f->format('n'),
      'ts' => $creada,
      'cat' => self::categoria($o['categoria'] ?? ''),
      'est' => $estado,
      'valor' => round(PlazosControlServicios::numero($o['valor'] ?? 0)),
      'prov' => trim((string) ($o['id_proveedor'] ?? '')),
      'cot' => trim((string) ($o['id_cotizacion'] ?? '')),
      'tk' => trim((string) ($o['id_ticket'] ?? '')),
      'emp' => trim((string) ($o['id_empleado'] ?? '')),
      'p' => $plazo,
      'dr' => $dr,
      'de' => $de,
      'at' => $at,
    ];
  }

  /** Acta → estado normalizado: firmada, pendiente, anulada o archivada. */
  public static function estadoActa(?string $status): string
  {
    $s = self::clave($status);
    if ($s === 'signed') return 'firmada';
    if ($s === 'cancelled') return 'anulada';
    if ($s === 'archived') return 'archivada';
    return 'pendiente';
  }

  /**
   * El acta de satisfacción de un ciclo: la primera firmada desde su inicio (con un día de margen); si no hay, una
   * pendiente emitida desde entonces. Las actas anteriores del mismo caso son de otro arreglo y no cuentan.
   * @param list<array{estado:string,creada:?int,firmada:?int}> $actas
   */
  public static function actaDelCiclo(array $actas, int $inicio): ?array
  {
    $desde = $inicio - 86400;
    $firmadas = array_filter($actas, fn ($a) => $a['estado'] === 'firmada' && $a['firmada'] !== null && $a['firmada'] >= $desde);
    if ($firmadas) {
      usort($firmadas, fn ($a, $b) => $a['firmada'] <=> $b['firmada']);
      return $firmadas[0];
    }
    foreach ($actas as $a) if ($a['estado'] === 'pendiente' && ($a['creada'] ?? 0) >= $desde) return $a;
    return null;
  }

  public static function estadisticas(): void
  {
    $db = db();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $zona = new DateTimeZone('America/Bogota');
    $ahora = time();
    $desdeSql = ($year - 1) . '-01-01 00:00:00';
    $plazos = PlazosControlServicios::leer($db);
    $plazoOrden = (int) $plazos['ordenes_sin_respuesta_dias'];
    $publicado = fn ($a) => "LOWER(TRIM(COALESCE({$a}.`cct_status`, 'publish'))) IN ('publish', '')";
    $delAnio = function (?int $ts) use ($year, $zona): bool {
      return $ts !== null && (int) (new DateTimeImmutable('@' . $ts))->setTimezone($zona)->format('Y') === $year;
    };

    // ---------------------------------------------------------------- Órdenes
    $tOrd = DB_PREFIX . 'jet_cct_ordenes';
    $ordenesRaw = self::existe($db, $tOrd) ? self::filas($db, "
      SELECT " . self::select($db, $tOrd, ['_ID', 'fecha', 'cct_created', 'cct_modified', 'cct_status', 'estado', 'valor', 'categoria', 'id_proveedor', 'id_cotizacion', 'id_ticket', 'id_empleado'], 'o') . "
      FROM `{$tOrd}` o
      WHERE {$publicado('o')} AND (o.`cct_created` IS NULL OR o.`cct_created` >= '{$desdeSql}')
    ") : [];
    // Fecha de respuesta de cada orden: el registro del historial con su id_orden.
    $respuestas = [];
    $tHist = DB_PREFIX . 'jet_cct_historial_del_ticket';
    $ids = array_values(array_filter(array_map(fn ($o) => (int) $o['_ID'], $ordenesRaw)));
    if ($ids && self::existe($db, $tHist)) {
      $hayIdOrden = false;
      foreach (self::filas($db, "SHOW COLUMNS FROM `{$tHist}` LIKE 'id_orden'") as $c) $hayIdOrden = true;
      if ($hayIdOrden) {
        foreach (array_chunk($ids, 800) as $parte) {
          $lista = implode(',', $parte);
          foreach (self::filas($db, "
            SELECT CAST(h.id_orden AS UNSIGNED) AS id, h.fecha, h.cct_created FROM `{$tHist}` h
            WHERE CAST(h.id_orden AS UNSIGNED) IN ({$lista})
              AND (h.respuesta LIKE 'Se ha aprobado la orden%' OR h.respuesta LIKE 'Se ha desaprobado la orden%')
          ") as $r) {
            $t = self::ts($r['fecha'] ?? null) ?? self::ts($r['cct_created'] ?? null);
            $id = (int) $r['id'];
            if ($t !== null && (!isset($respuestas[$id]) || $t < $respuestas[$id])) $respuestas[$id] = $t;
          }
        }
      }
    }
    $ordenes = [];
    $porCotizacion = [];
    foreach ($ordenesRaw as $o) {
      $fila = self::orden($o, $respuestas[(int) $o['_ID']] ?? null, $plazoOrden, $ahora);
      if ($fila === null) continue;
      if ($fila['cot'] !== '') {
        $k = $fila['cot'];
        $porCotizacion[$k] = $porCotizacion[$k] ?? ['primera' => null, 'ordenado' => 0.0, 'ordenes' => 0];
        $porCotizacion[$k]['ordenes']++;
        if ($porCotizacion[$k]['primera'] === null || $fila['ts'] < $porCotizacion[$k]['primera']) $porCotizacion[$k]['primera'] = $fila['ts'];
        if ($fila['est'] === 'aprobada') $porCotizacion[$k]['ordenado'] += $fila['valor'];
      }
      if ($fila['y'] === $year) $ordenes[] = $fila;
    }

    // ---------------------------------------------------------------- Actas de satisfacción (por caso)
    $actas = [];
    $actasPorCaso = [];
    $marcar = function (string $tk, string $estado, ?int $creada, ?int $firmada) use (&$actasPorCaso) {
      if ($tk !== '') $actasPorCaso[$tk][] = ['estado' => $estado, 'creada' => $creada, 'firmada' => $firmada];
    };
    $tActas = DB_PREFIX . 'scm_ticket_completion_acts';
    $legadoMigrado = [];
    if (self::existe($db, $tActas)) {
      foreach (self::filas($db, "SELECT id, ticket_pk, legacy_act_id, status, created_at, signed_at, cancelled_at FROM `{$tActas}`") as $a) {
        if (!empty($a['legacy_act_id'])) $legadoMigrado[(int) $a['legacy_act_id']] = true;
        $creada = (int) $a['created_at'] ?: null;
        $firmada = (int) ($a['signed_at'] ?? 0) ?: null;
        $estado = self::estadoActa($a['status'] ?? '');
        $marcar((string) (int) $a['ticket_pk'], $estado, $creada, $firmada);
        if (!$delAnio($creada)) continue;
        $f = (new DateTimeImmutable('@' . $creada))->setTimezone($zona);
        $actas[] = [
          'id' => (int) $a['id'], 'm' => (int) $f->format('n'), 'st' => $estado, 'tk' => (string) (int) $a['ticket_pk'],
          'df' => $estado === 'firmada' ? PlazosControlServicios::diasCalendario($creada, $firmada) : null,
          'de' => $estado === 'pendiente' ? PlazosControlServicios::diasCalendario($creada, $ahora) : null,
          'legado' => false,
        ];
      }
    }
    $tLegado = DB_PREFIX . 'jet_cct_actas_de_satisfaccion';
    if (self::existe($db, $tLegado)) {
      foreach (self::filas($db, "SELECT " . self::select($db, $tLegado, ['_ID', 'fecha', 'cct_created', 'cct_status', 'id_ticket'], 'a') . " FROM `{$tLegado}` a WHERE {$publicado('a')}") as $a) {
        if (isset($legadoMigrado[(int) $a['_ID']])) continue;
        $firmada = self::ts($a['fecha'] ?? null) ?? self::ts($a['cct_created'] ?? null);
        $tk = trim((string) ($a['id_ticket'] ?? ''));
        $marcar($tk, 'firmada', $firmada, $firmada);
        if (!$delAnio($firmada)) continue;
        $f = (new DateTimeImmutable('@' . $firmada))->setTimezone($zona);
        $actas[] = ['id' => -(int) $a['_ID'], 'm' => (int) $f->format('n'), 'st' => 'firmada', 'tk' => $tk, 'df' => null, 'de' => null, 'legado' => true];
      }
    }

    // ---------------------------------------------------------------- Cotizaciones aprobadas del año
    $cotizaciones = [];
    $tCot = DB_PREFIX . 'jet_cct_cotizacion_mantenimiento';
    if (self::existe($db, $tCot)) {
      $rows = self::filas($db, "
        SELECT " . self::select($db, $tCot, ['_ID', 'fecha', 'fecha_respuesta', 'cct_created', 'cct_status', 'estado', 'id_ticket', 'id_empleado', 'total', 'total_admon', 'total_mano_obra', 'total_materiales', 'total_maquinarias', 'total_otros_costos'], 'q') . "
        FROM `{$tCot}` q
        WHERE {$publicado('q')} AND LOWER(TRIM(COALESCE(q.`estado`, ''))) IN ('aprobada', 'finalizada')
      ");
      foreach ($rows as $q) {
        $aprobada = self::ts($q['fecha_respuesta'] ?? null) ?? self::ts($q['fecha'] ?? null) ?? self::ts($q['cct_created'] ?? null);
        if (!$delAnio($aprobada)) continue;
        $id = (string) (int) $q['_ID'];
        $costo = 0.0;
        foreach (['total_mano_obra', 'total_materiales', 'total_maquinarias', 'total_otros_costos'] as $c) $costo += PlazosControlServicios::numero($q[$c] ?? 0);
        if ($costo <= 0) $costo = max(0.0, PlazosControlServicios::numero($q['total'] ?? 0) - PlazosControlServicios::numero($q['total_admon'] ?? 0));
        $ord = $porCotizacion[$id] ?? ['primera' => null, 'ordenado' => 0.0, 'ordenes' => 0];
        $tk = trim((string) ($q['id_ticket'] ?? ''));
        // La fecha de respuesta de la cotización a veces se registra después de sus órdenes (el panel la sugiere
        // con la primera orden): el ciclo empieza en la más temprana de las dos.
        $inicio = $ord['primera'] !== null ? min($aprobada, $ord['primera']) : $aprobada;
        $acta = self::actaDelCiclo($actasPorCaso[$tk] ?? [], $inicio);
        $f = (new DateTimeImmutable('@' . $aprobada))->setTimezone($zona);
        $cotizaciones[] = [
          'id' => (int) $id,
          'm' => (int) $f->format('n'),
          'tk' => $tk,
          'emp' => trim((string) ($q['id_empleado'] ?? '')),
          'costo' => round($costo),
          'ordenado' => round($ord['ordenado']),
          'nord' => (int) $ord['ordenes'],
          'd1' => $ord['primera'] === null ? null : PlazosControlServicios::diasCalendario($inicio, $ord['primera']),
          'acta' => $acta['estado'] ?? '',
          'dacta' => ($acta['estado'] ?? '') === 'firmada' ? PlazosControlServicios::diasCalendario($inicio, max($inicio, (int) $acta['firmada'])) : null,
        ];
      }
    }

    // ---------------------------------------------------------------- Nombres
    $provIds = array_values(array_unique(array_filter(array_map(fn ($o) => (int) $o['prov'], $ordenes))));
    $proveedores = [];
    $tProv = DB_PREFIX . 'jet_cct_proveedores';
    if ($provIds && self::existe($db, $tProv)) {
      foreach (self::filas($db, "SELECT _ID, proveedor FROM `{$tProv}` WHERE _ID IN (" . implode(',', $provIds) . ")") as $p) {
        $proveedores[] = ['id' => (string) (int) $p['_ID'], 'nombre' => trim((string) $p['proveedor'])];
      }
    }
    $empIds = array_values(array_unique(array_filter(array_merge(array_column($ordenes, 'emp'), array_column($cotizaciones, 'emp')))));
    $funcionarios = [];
    if ($empIds) {
      $func = DB_PREFIX . 'jet_cct_funcionarios';
      $lista = implode(',', array_map(fn ($i) => "'" . $db->real_escape_string($i) . "'", $empIds));
      foreach (self::filas($db, "SELECT TRIM(id_empleado) AS id, MAX(nombre) AS nombre FROM `{$func}` WHERE TRIM(id_empleado) IN ({$lista}) GROUP BY TRIM(id_empleado)") as $f) {
        $funcionarios[] = ['id' => (string) $f['id'], 'nombre' => trim((string) $f['nombre'])];
      }
    }

    foreach ($ordenes as &$o) unset($o['ts']);
    unset($o);
    json([
      'success' => true,
      'year' => $year,
      'version' => 2,
      'plazo_orden' => $plazoOrden,
      'ordenes' => $ordenes,
      'cotizaciones' => $cotizaciones,
      'actas' => $actas,
      'actas_modulo' => self::existe($db, $tActas),
      'proveedores' => $proveedores,
      'funcionarios' => $funcionarios,
    ]);
  }
}
