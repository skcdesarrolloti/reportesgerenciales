<?php
// DescartesLlamadas.php - Qué pasó con cada llamada de arriendo o venta: tarea, pendiente, descarte validado o histórico sin causa.
// Solo lectura.
//
//   control_descartes de llamadas/estadisticas (agregado, sin datos por persona atendida)
//   GET reportes/llamadas/descartes  el mismo control con corte, comparación con otro corte y, para gerencia, el detalle por ID
//
// El panel comercial guarda cada cambio en wp_scm_call_discards (src/Commercial/Calls/CallDiscards.php): solo agrega filas y vale la
// última. Las causas están en descartes_catalogo.json, copia igual de resources/llamadas/descartes.json. Un cambio de estados, de
// columnas o de causas va en los dos.
//
// Recibidas = con tarea + pendientes + validados + históricos. A un histórico nunca se le pone causa. docs/descartes-de-llamadas.md

require_once __DIR__ . '/DemandaArriendo.php';

class DescartesLlamadas
{
  const VERSION = 1;
  const TABLA = 'scm_call_discards';
  const TEMAS = ['arriendo' => ['Arriendo', 'Arriendo o venta'], 'venta' => ['Venta', 'Arriendo o venta']];
  const ESTADOS = ['con_tarea', 'pendiente', 'validado', 'historico'];
  const LIMITE = 500;
  const BASE_PEQUENA = 10;
  const SIN_ASIGNAR = 'sin_asignar';

  // ======================================================================
  //  Reglas (sin base de datos; tests/DescartesLlamadasTest.php)
  // ======================================================================

  public static function catalogo(): array
  {
    static $c = null;
    if ($c === null) $c = json_decode(file_get_contents(__DIR__ . '/descartes_catalogo.json'), true);
    return $c;
  }

  /**
   * Cómo estaba una llamada al corte. $l: id, fecha, medio, tema, id_empleado, merece, tarea (existente) o null, tarea_fecha,
   * tarea_llamada. $filas: sus filas de scm_call_discards, por id. Una tarea o una fila posterior al corte no cuenta.
   */
  public static function clasificar(array $l, array $filas, int $corte): array
  {
    $f = null;
    foreach ($filas as $x) if ((int) $x['fecha'] <= $corte) $f = $x;
    // Una llamada ligada después a una tarea anterior no dice cuándo se ligó: la tarea cuenta si ya existía al corte.
    $tarea = !empty($l['tarea']) && ($l['tarea_fecha'] === null || (int) $l['tarea_fecha'] <= $corte) ? (int) $l['tarea'] : null;
    $merece = DemandaArriendo::clave((string) $l['merece']);
    $registro = $f !== null && $f['estado'] !== 'reabierto' ? (string) $f['estado'] : null;
    $estado = 'historico';
    if ($tarea !== null) $estado = 'con_tarea';
    // Al corte manda lo que decía el registro; merece_ticket no guarda su historia.
    elseif ($registro === 'validado') $estado = 'validado';
    elseif ($registro === 'pendiente' || $merece === 'si' || ($f !== null && $f['estado'] === 'reabierto')) $estado = 'pendiente';
    $vence = (int) ($f['vence'] ?? 0);
    $resuelta = (int) ($f['resuelta'] ?? 0);
    return [
      'id' => (int) $l['id'], 'fecha' => (int) $l['fecha'], 'medio' => trim((string) $l['medio']) ?: 'Sin medio', 'tema' => (string) $l['tema'],
      'id_empleado' => trim((string) $l['id_empleado']) !== '' && trim((string) $l['id_empleado']) !== '0' ? trim((string) $l['id_empleado']) : null,
      'estado' => $estado, 'tarea' => $tarea, 'vinculo' => $tarea === null ? null : ((int) $l['tarea_llamada'] === (int) $l['id'] ? 'creada' : 'vinculada'),
      'causa' => $f !== null && $estado !== 'historico' ? ($f['causa'] ?: null) : null, 'espera' => $estado === 'pendiente' ? ($registro !== null ? (string) $f['espera'] : 'tarea') : null,
      'secundarias' => $f !== null ? array_values(array_filter(explode(',', (string) $f['secundarias']))) : [], 'visita' => $f !== null && in_array($f['visita'], ['Si', 'No'], true) ? $f['visita'] === 'Si' : null,
      'version' => $f !== null ? (string) $f['version'] : null, 'origen_problema' => $f !== null ? (string) $f['origen'] : null, 'origen_confirmado' => $f !== null ? $f['origen_confirmado'] === 'Si' : null,
      'area' => $f !== null ? (string) $f['area'] : null, 'decide' => $f !== null ? ((string) $f['decide'] ?: null) : null, 'aprueba' => $f !== null ? ((string) $f['aprueba'] ?: null) : null,
      'vence' => $vence ?: null, 'resuelta' => $resuelta ?: null, 'correccion' => $vence === 0 ? null : ($resuelta > 0 ? ($resuelta <= $vence ? 'a_tiempo' : 'tarde') : ($vence <= $corte ? 'vencida' : 'en_plazo')),
      'registro' => $f !== null ? (int) $f['id'] : null, 'actualizado' => $f !== null ? (int) $f['fecha'] : null,
    ];
  }

  /** Fin del día hábil en que llegó: si llegó domingo o festivo, el del siguiente. */
  public static function finDelDia(int $ts): int
  {
    $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(DemandaArriendo::ZONA));
    while (!SkcColombiaBusinessCalendar::isBusinessDay($d->format('Y-m-d'))) $d = $d->modify('+1 day');
    return $d->setTime(23, 59, 59)->getTimestamp();
  }

  /** Los conteos de un grupo de llamadas ya clasificadas. */
  public static function contar(array $casos, int $corte): array
  {
    $n = array_fill_keys(['recibidas', 'con_tarea', 'tareas_creadas', 'tareas_vinculadas', 'pendientes', 'por_aprobar', 'descartes_validados', 'historicos_sin_causa', 'descartes_nuevos', 'descartes_sin_soporte',
      'pendientes_sin_responsable', 'visitas_solicitadas', 'visitas_sin_gestion', 'correcciones_exigibles', 'correcciones_a_tiempo', 'correcciones_vencidas', 'duplicados', 'pruebas'], 0);
    foreach ($casos as $c) {
      $n['recibidas']++;
      $cerrado = in_array($c['estado'], ['con_tarea', 'validado'], true);
      $n[['con_tarea' => 'con_tarea', 'pendiente' => 'pendientes', 'validado' => 'descartes_validados', 'historico' => 'historicos_sin_causa'][$c['estado']]]++;
      if ($c['estado'] === 'con_tarea') $n[$c['vinculo'] === 'creada' ? 'tareas_creadas' : 'tareas_vinculadas']++;
      if ($c['espera'] === 'aprobacion') $n['por_aprobar']++;
      // Nuevos: los que se quieren descartar con la regla nueva. Un obstáculo no es un descarte.
      if ($c['estado'] === 'validado' || in_array($c['espera'], ['datos', 'aprobacion'], true)) $n['descartes_nuevos']++;
      if ($c['espera'] === 'datos') $n['descartes_sin_soporte']++;
      if ($c['estado'] === 'pendiente' && $c['id_empleado'] === null && self::finDelDia($c['fecha']) <= $corte) $n['pendientes_sin_responsable']++;
      if ($c['visita'] === true) {
        $n['visitas_solicitadas']++;
        if (!$cerrado && self::finDelDia($c['fecha']) <= $corte) $n['visitas_sin_gestion']++;
      }
      if (in_array($c['correccion'], ['a_tiempo', 'tarde', 'vencida'], true) && $c['vence'] <= $corte) {
        $n['correcciones_exigibles']++;
        if ($c['correccion'] === 'a_tiempo') $n['correcciones_a_tiempo']++;
        if ($c['correccion'] === 'vencida') $n['correcciones_vencidas']++;
      }
      if ($c['estado'] === 'validado' && $c['causa'] === 'C01') $n['duplicados']++;
      if ($c['estado'] === 'validado' && $c['causa'] === 'C03') $n['pruebas']++;
    }
    return $n;
  }

  /** Las tasas de un grupo. null sin base: nunca cero. */
  public static function tasas(array $n): array
  {
    $pct = fn(int $a, int $b) => $b > 0 ? round(100 * $a / $b, 2) : null;
    return [
      'descarte_bruto' => $pct($n['descartes_validados'], $n['recibidas']),
      // La que se veía antes: todo lo que quedó sin tarea y sin gestión pendiente.
      'descarte_historico_observado' => $pct($n['descartes_validados'] + $n['historicos_sin_causa'], $n['recibidas']),
      'causa_documentada' => $pct($n['descartes_validados'], $n['descartes_nuevos']),
      'correcciones_a_tiempo' => $pct($n['correcciones_a_tiempo'], $n['correcciones_exigibles']),
      'base' => $n['recibidas'] === 0 ? 'sin_base' : ($n['recibidas'] < self::BASE_PEQUENA ? 'pequena' : 'suficiente'),
    ];
  }

  private static function grupo(array $casos, int $corte): array
  {
    $n = self::contar($casos, $corte);
    return $n + ['tasas' => self::tasas($n)];
  }

  /**
   * El control de unas llamadas: total, por mes de recepción, por consultor/a, por portal o medio y por causa.
   * @param array<string,string> $nombres id_empleado => nombre
   */
  public static function resumen(array $casos, int $corte, array $nombres = []): array
  {
    $zona = new DateTimeZone(DemandaArriendo::ZONA);
    $meses = $personas = $medios = $causas = [];
    foreach ($casos as $c) {
      $meses[(new DateTimeImmutable('@' . $c['fecha']))->setTimezone($zona)->format('Y-m')][] = $c;
      $personas[$c['id_empleado'] ?? self::SIN_ASIGNAR][] = $c;
      $medios[$c['medio']][] = $c;
      if ($c['causa'] !== null) {
        $k = $c['causa'];
        $causas[$k] = $causas[$k] ?? ['causa' => $k, 'nombre' => self::catalogo()['causas'][$k]['nombre'] ?? null, 'cierra' => !empty(self::catalogo()['causas'][$k]['cierra']), 'validados' => 0, 'pendientes' => 0, 'con_tarea' => 0, 'por_responsable' => []];
        $causas[$k][['validado' => 'validados', 'pendiente' => 'pendientes', 'con_tarea' => 'con_tarea'][$c['estado']]]++;
        $p = $c['id_empleado'] ?? self::SIN_ASIGNAR;
        $causas[$k]['por_responsable'][$p] = ($causas[$k]['por_responsable'][$p] ?? 0) + 1;
      }
    }
    ksort($meses);
    ksort($causas);
    $salida = function (array $grupos, string $campo) use ($corte) {
      $out = [];
      foreach ($grupos as $k => $g) $out[] = [$campo => (string) $k] + self::grupo($g, $corte);
      return $out;
    };
    $funcionarios = array_map(fn($g) => ['id_empleado' => $g['id_empleado'], 'nombre' => $g['id_empleado'] === self::SIN_ASIGNAR ? 'Sin asignar' : ($nombres[$g['id_empleado']] ?? 'Funcionario ' . $g['id_empleado'])] + $g, $salida($personas, 'id_empleado'));
    usort($funcionarios, fn($a, $b) => [$b['recibidas'], $a['id_empleado']] <=> [$a['recibidas'], $b['id_empleado']]);
    $porMedio = $salida($medios, 'medio');
    usort($porMedio, fn($a, $b) => [$b['recibidas'], $a['medio']] <=> [$a['recibidas'], $b['medio']]);
    return ['total' => self::grupo($casos, $corte), 'por_mes' => $salida($meses, 'mes'), 'por_funcionario' => $funcionarios, 'por_medio' => $porMedio,
      'por_causa' => array_map(fn($c) => ['por_responsable' => (object) $c['por_responsable']] + $c, array_values($causas))];
  }

  /**
   * Qué cambió entre dos cortes, por ID. $antes y $despues: llamadas clasificadas. Explica por qué dos lecturas no dan igual.
   * @return array{por_motivo:array,filas:array}
   */
  public static function diferencias(array $antes, array $despues): array
  {
    $a = array_column($antes, null, 'id');
    $filas = [];
    foreach ($despues as $d) {
      $x = $a[$d['id']] ?? null;
      if ($x === null) { $filas[] = ['id' => $d['id'], 'motivo' => 'registrada_despues', 'antes' => null, 'despues' => $d['estado'], 'tarea' => $d['tarea']]; continue; }
      if ($x['estado'] === $d['estado'] && $x['tarea'] === $d['tarea']) continue;
      $motivo = $d['tarea'] !== null && $x['tarea'] === null ? 'tarea_creada_despues' : ($d['estado'] === 'validado' ? 'descarte_validado_despues' : ($x['estado'] === 'validado' ? 'reabierta' : 'cambio_de_estado'));
      $filas[] = ['id' => $d['id'], 'motivo' => $motivo, 'antes' => $x['estado'], 'despues' => $d['estado'], 'tarea' => $d['tarea']];
    }
    $por = [];
    foreach ($filas as $f) $por[$f['motivo']] = ($por[$f['motivo']] ?? 0) + 1;
    ksort($por);
    return ['por_motivo' => $por ?: new stdClass(), 'filas' => $filas];
  }

  /**
   * Por qué la pantalla de Llamadas y la API no dan el mismo número de tareas o de merecedoras. Cada llamada puede estar en varias.
   * $filas: con merece, tarea, id_ticket (lo escrito en la llamada), tarea_llamada y fechas.
   */
  public static function discrepancias(array $filas): array
  {
    $zona = new DateTimeZone(DemandaArriendo::ZONA);
    $mes = fn(int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone($zona)->format('Y-m');
    $out = array_fill_keys(['tarea_sin_merecer', 'merece_sin_tarea', 'tarea_eliminada', 'misma_tarea', 'tarea_de_otro_mes', 'otra_operacion', 'otro_medio'], []);
    $vistas = [];
    foreach ($filas as $l) {
      $id = (int) $l['id'];
      $si = DemandaArriendo::clave((string) $l['merece']) === 'si';
      if (!empty($l['tarea'])) {
        if (!$si) $out['tarea_sin_merecer'][] = $id;
        if (isset($vistas[$l['tarea']])) $out['misma_tarea'][] = $id;
        $vistas[$l['tarea']] = true;
        if ($l['tarea_fecha'] !== null && $mes((int) $l['tarea_fecha']) !== $mes((int) $l['fecha'])) $out['tarea_de_otro_mes'][] = $id;
        if (DemandaArriendo::clave((string) $l['tarea_tema']) !== DemandaArriendo::clave((string) $l['tema'])) $out['otra_operacion'][] = $id;
        if (DemandaArriendo::clave((string) $l['tarea_medio']) !== DemandaArriendo::clave((string) $l['medio'])) $out['otro_medio'][] = $id;
      } elseif ((int) $l['id_ticket'] > 0) $out['tarea_eliminada'][] = $id;
      elseif ($si) $out['merece_sin_tarea'][] = $id;
    }
    return $out;
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Las llamadas de arriendo o venta de un rango, con su tarea si existe. $f: desde, hasta (unix), operacion, medio, ids */
  private static function llamadas(mysqli $db, array $f): array
  {
    $p = DB_PREFIX;
    $e = fn($v) => "'" . $db->real_escape_string((string) $v) . "'";
    $temas = $f['operacion'] !== null ? self::TEMAS[$f['operacion']] : ['Arriendo', 'Venta', 'Arriendo o venta'];
    // Con una sola operación no entran las mixtas, como en llamadas/estadisticas con motivo.
    if ($f['operacion'] !== null && empty($f['mixtas'])) $temas = [$temas[0]];
    $w = ['CAST(l.fecha AS UNSIGNED) BETWEEN ' . (int) $f['desde'] . ' AND ' . (int) $f['hasta'], 'l.tema_ayuda IN (' . implode(',', array_map($e, $temas)) . ')'];
    if ($f['medio'] !== null) $w[] = 'l.medio = ' . $e($f['medio']);
    if ($f['ids']) {
      $reales = array_values(array_filter($f['ids'], fn($i) => $i !== self::SIN_ASIGNAR));
      $o = $reales ? ['TRIM(l.id_empleado) IN (' . implode(',', array_map($e, $reales)) . ')'] : [];
      if (count($reales) !== count($f['ids'])) $o[] = "TRIM(COALESCE(l.id_empleado, '')) IN ('', '0')";
      $w[] = '(' . implode(' OR ', $o) . ')';
    }
    return CalidadAtencion::q($db, "SELECT l._ID AS id, CAST(l.fecha AS UNSIGNED) AS fecha, l.medio, l.tema_ayuda AS tema, l.id_empleado, l.merece_ticket AS merece, l.id_ticket, t._ID AS tarea, CAST(t.fecha AS UNSIGNED) AS tarea_fecha, t.id_llamada AS tarea_llamada, t.tema_ayuda AS tarea_tema, t.medio AS tarea_medio
      FROM {$p}jet_cct_cct_llamadas l LEFT JOIN {$p}jet_cct_tickets t ON t._ID = CAST(NULLIF(TRIM(l.id_ticket), '') AS UNSIGNED)
      WHERE " . implode(' AND ', $w) . ' ORDER BY l._ID');
  }

  /** @return array{filas:array<int,array>,desde:?int,hasta:?int} */
  private static function registros(mysqli $db, array $ids): array
  {
    $t = DB_PREFIX . self::TABLA;
    $out = ['filas' => [], 'desde' => null, 'hasta' => null];
    if (!CalidadAtencion::existe($db, $t)) return $out;
    $r = CalidadAtencion::q($db, "SELECT MIN(fecha) AS a, MAX(fecha) AS b FROM `{$t}`")[0] ?? [];
    $out['desde'] = isset($r['a']) ? (int) $r['a'] : null;
    $out['hasta'] = isset($r['b']) ? (int) $r['b'] : null;
    foreach (array_chunk($ids, 2000) as $lote) {
      foreach (CalidadAtencion::q($db, "SELECT id, id_llamada, version, estado, espera, causa, secundarias, visita, origen, origen_confirmado, area, vence, resuelta, decide, aprueba, fecha FROM `{$t}` WHERE id_llamada IN (" . implode(',', array_map('intval', $lote)) . ') ORDER BY id') as $f) $out['filas'][(int) $f['id_llamada']][] = $f;
    }
    return $out;
  }

  private static function nombres(mysqli $db): array
  {
    $out = [];
    foreach (CalidadAtencion::q($db, 'SELECT id_empleado, nombre FROM ' . DB_PREFIX . 'jet_cct_funcionarios') as $f) $out[trim((string) $f['id_empleado'])] = trim((string) $f['nombre']);
    return $out;
  }

  /** $f: también estado, causa y version. @return array{casos:array,crudas:array,registro:array} */
  private static function cargar(mysqli $db, array $f, int $corte): array
  {
    $crudas = self::llamadas($db, ['hasta' => min($f['hasta'], $corte)] + $f);
    $reg = self::registros($db, array_column($crudas, 'id'));
    $casos = array_map(fn($l) => self::clasificar($l, $reg['filas'][(int) $l['id']] ?? [], $corte), $crudas);
    return ['casos' => self::filtrar($casos, $f), 'crudas' => $crudas, 'registro' => $reg];
  }

  public static function filtrar(array $casos, array $f): array
  {
    return array_values(array_filter($casos, fn($c) => ($f['estado'] === null || $c['estado'] === $f['estado']) && ($f['causa'] === null || $c['causa'] === $f['causa']) && ($f['version'] === null || $c['version'] === $f['version'])));
  }

  /** estado, causa y version del pedido. */
  private static function filtrosDescarte(): array
  {
    $v = fn(string $k) => ($x = trim((string) param($k, ''))) !== '' ? $x : null;
    $f = ['estado' => $v('estado_descarte'), 'causa' => $v('causa') !== null ? strtoupper($v('causa')) : null, 'version' => $v('version_catalogo')];
    if ($f['estado'] !== null && !in_array($f['estado'], self::ESTADOS, true)) json(['success' => false, 'error' => true, 'message' => 'estado_descarte: ' . implode(', ', self::ESTADOS) . '.'], 400);
    if ($f['causa'] !== null && !isset(self::catalogo()['causas'][$f['causa']])) json(['success' => false, 'error' => true, 'message' => 'causa: ' . implode(', ', array_keys(self::catalogo()['causas'])) . '.'], 400);
    return $f;
  }

  private static function cobertura(array $x, int $corte): array
  {
    $con = count(array_filter($x['casos'], fn($c) => $c['registro'] !== null));
    return ['registro_desde' => $x['registro']['desde'] !== null ? DemandaArriendo::iso($x['registro']['desde']) : null, 'ultima_actualizacion' => $x['registro']['hasta'] !== null ? DemandaArriendo::iso(min($corte, $x['registro']['hasta'])) : null,
      'con_registro' => $con, 'sin_registro' => count($x['casos']) - $con, 'estado' => $x['registro']['desde'] === null ? 'sin_registro' : ($con === count($x['casos']) ? 'completa' : 'parcial')];
  }

  /**
   * control_descartes de llamadas/estadisticas, con sus mismos filtros. null si el pedido es de otro tema o usa un filtro que no aplica.
   * @param array $f desde, hasta (unix), motivo, medio, id_empleado
   */
  public static function control(mysqli $db, array $f): ?array
  {
    $tema = DemandaArriendo::clave((string) $f['motivo']);
    if ($tema !== '' && !isset(self::TEMAS[$tema])) return null;
    $ahora = time();
    $filtros = ['desde' => $f['desde'], 'hasta' => $f['hasta'], 'operacion' => $tema !== '' ? $tema : null, 'medio' => $f['medio'] !== '' ? $f['medio'] : null, 'ids' => $f['id_empleado'] !== '' ? [$f['id_empleado']] : []] + self::filtrosDescarte();
    $x = self::cargar($db, $filtros, $ahora);
    return ['version' => self::VERSION, 'version_catalogo' => self::catalogo()['version'], 'corte' => DemandaArriendo::iso($ahora), 'cobertura' => self::cobertura($x, $ahora)] + self::resumen($x['casos'], $ahora, self::nombres($db));
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/llamadas/descartes */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    $error = function (string $m, int $http = 400) { json(['success' => false, 'error' => true, 'message' => $m], $http); };
    $zona = new DateTimeZone(DemandaArriendo::ZONA);
    $dia = function (string $k, string $hora, int $d) use ($error, $zona) {
      $v = trim((string) param($k, ''));
      if ($v === '') return $d;
      $f = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v . $hora, $zona);
      if ($f === false || $f->format('Y-m-d') !== $v) $error("{$k}: AAAA-MM-DD.");
      return $f->getTimestamp();
    };
    $ahora = time();
    $desde = $dia('desde', ' 00:00:00', (new DateTimeImmutable(date('Y') . '-01-01', $zona))->getTimestamp());
    $hasta = $dia('hasta', ' 23:59:59', $ahora);
    if ($hasta < $desde) $error('hasta no puede ser anterior a desde.');
    $corte = min($ahora, $dia('corte', ' 23:59:59', $ahora));
    $comparar = $dia('comparar_corte', ' 23:59:59', 0);
    $operacion = DemandaArriendo::clave((string) param('operacion', ''));
    if ($operacion !== '' && !isset(self::TEMAS[$operacion])) $error('operacion: arriendo o venta.');
    $medio = trim((string) param('medio', ''));
    $si = fn(string $k) => in_array(DemandaArriendo::clave((string) param($k, '0')), ['1', 'si', 'true'], true);
    $detalle = $si('incluir_detalle');
    if ($detalle && $alcance['rol'] !== 'gerencia') $error('El detalle por ID es para gerencia.', 403);
    $db = db();
    $f = ['desde' => $desde, 'hasta' => $hasta, 'operacion' => $operacion ?: null, 'medio' => $medio !== '' ? $medio : null, 'ids' => $alcance['ids'] ?? [], 'mixtas' => $si('incluir_mixtas')] + self::filtrosDescarte();
    $x = self::cargar($db, $f, $corte);
    $dif = $comparar > 0 ? self::diferencias(self::cargar($db, $f, min($ahora, $comparar))['casos'], $x['casos']) : null;
    $disc = self::discrepancias($x['crudas']);
    $limite = max(1, min(self::LIMITE, (int) param('limit', self::LIMITE) ?: self::LIMITE));
    $cursor = max(0, (int) param('cursor', 0));
    $pagina = array_values(array_filter($x['casos'], fn($c) => $c['id'] > $cursor));
    $sigue = count($pagina) > $limite;
    $pagina = array_slice($pagina, 0, $limite);
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'corte' => DemandaArriendo::iso($corte),
      'filters' => ['desde' => DemandaArriendo::iso($desde), 'hasta' => DemandaArriendo::iso($hasta), 'operacion' => $f['operacion'], 'incluir_mixtas' => $f['mixtas'], 'medio' => $f['medio'], 'id_empleado' => $f['ids'], 'estado_descarte' => $f['estado'], 'causa' => $f['causa'], 'version_catalogo' => $f['version'], 'rol' => $alcance['rol']],
      'catalogo' => self::catalogo(), 'cobertura' => self::cobertura($x, $corte)] + self::resumen($x['casos'], $corte, self::nombres($db)) + [
      'discrepancias' => ['conteos' => array_map('count', $disc), 'ids' => $detalle ? $disc : null],
      'comparacion' => $dif === null ? null : ['corte_anterior' => DemandaArriendo::iso(min($ahora, $comparar)), 'cambios' => count($dif['filas']), 'por_motivo' => $dif['por_motivo'], 'filas' => $detalle ? array_slice($dif['filas'], 0, self::LIMITE) : null],
      'paginacion' => ['total' => count($x['casos']), 'limit' => $limite, 'cursor' => $cursor, 'siguiente_cursor' => $detalle && $sigue ? end($pagina)['id'] : null],
      'detalle' => $detalle ? array_map([self::class, 'salida'], $pagina) : null, 'meta' => self::meta()]);
  }

  /** Una llamada del detalle: solo identificadores y estados. Ni nombre, ni teléfono, ni correo, ni el texto del soporte. */
  public static function salida(array $c): array
  {
    foreach (['fecha', 'vence', 'resuelta', 'actualizado'] as $k) $c[$k] = $c[$k] !== null ? DemandaArriendo::iso($c[$k]) : null;
    return $c;
  }

  public static function meta(): array
  {
    return [
      'base' => 'Llamadas de arriendo y venta por su fecha de recepción en Bogotá, una vez cada ID. recibidas = con_tarea + pendientes + descartes_validados + historicos_sin_causa.',
      'historicos' => 'Marcadas «No merece tarea» antes de que se pidiera el motivo, o por alguien a quien todavía no se le pide. No tienen causa y no evalúan la obligación nueva.',
      'pendientes' => 'espera dice qué falta: tarea (merece tarea y no se ha creado), datos (motivo o soporte), aprobacion (otra persona) o gestion (un obstáculo A o V, que no cierra la búsqueda).',
      'descarte_bruto' => 'Validados ÷ recibidas. descarte_historico_observado suma los históricos: es la tasa que se veía antes. Con menos de ' . self::BASE_PEQUENA . ' recibidas, base = pequena; sin recibidas, null.',
      'causa_documentada' => 'Validados ÷ descartes nuevos (validados, más los que esperan soporte o aprobación).',
      'correcciones' => 'De las llamadas recibidas en el período, las acciones cuyo plazo ya venció al corte. a_tiempo ÷ exigibles.',
      'visitas_sin_gestion' => 'Pidió visita y al terminar el día hábil no tiene tarea ni un descarte aprobado. Solo se sabe si se registró el motivo: antes no se preguntaba.',
      'corte' => 'Con corte se leen las tareas y los motivos que ya existían ese día. merece_ticket, el medio y el responsable no guardan su historia: salen con su valor de hoy. Una llamada borrada no aparece en ninguna lectura.',
      'discrepancias' => 'Por qué dos pantallas no dan igual: tareas de llamadas marcadas «No», merecedoras sin tarea, tareas eliminadas, dos llamadas con la misma tarea y tareas de otro mes, otra operación u otro medio. Una llamada puede estar en varias.',
      'mixtas' => 'Con operacion no entran las de «Arriendo o venta», igual que llamadas/estadisticas con motivo. incluir_mixtas=1 las suma.',
    ];
  }
}
