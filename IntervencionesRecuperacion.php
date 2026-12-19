<?php
// IntervencionesRecuperacion.php - Intervenciones efectivas de recuperación de búsquedas sin respuesta (Arriendo y Venta).
//
// Una intervención es una acción de recuperación que el supervisor o una IA autorizada EFECTUÓ sobre una búsqueda sin
// respuesta: llamó, escribió, reasignó, agendó, envió una propuesta o hizo un seguimiento. Un aviso preventivo o una
// simulación no cuentan. La registra el sistema donde ocurre la acción (el panel comercial), con el token de la API:
//
//   POST reportes/tickets/intervenciones/registrar   registra una intervención (idempotente por id_evento)
//   GET  reportes/tickets/intervenciones             lista las registradas, verificadas o no (auditoría)
//
// Reportes la verifica contra su evidencia: el registro de la acción en la misma tarea (historial, nota, llamada,
// seguimiento, cotización o cita), con su fecha a menos de TOLERANCIA_SEGUNDOS y, si es un supervisor, del mismo
// funcionario. Solo las verificadas cuentan:
//   - Arriendo: evento intervencion_sin_respuesta en reportes/tickets/conversion/eventos (DemandaArriendo).
//   - Venta: recuperacion_mensual en reportes/tickets con tema Venta (ReporteTickets::estadisticas).
// La búsqueda original se conserva en transferencias (id_busqueda: la primera tarea de la cadena de traslados).
// Nunca guarda datos de contacto ni textos: IDs, fechas y tipos.

require_once __DIR__ . '/DemandaArriendo.php';

class IntervencionesRecuperacion
{
  const TEMAS = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];
  const ACCIONES = ['llamada', 'mensaje', 'reasignacion', 'cita', 'propuesta', 'seguimiento'];
  const ACTORES = ['supervisor', 'ia'];
  const NO_CUENTAN = ['aviso', 'aviso_preventivo', 'preventivo', 'simulacion', 'simulada', 'prueba'];

  // Evidencia: tipo => [tabla (con prefijo salvo el calendario), columna id, columna tarea, columnas de fecha, columna actor].
  const EVIDENCIAS = [
    'historial' => ['jet_cct_historial_del_ticket', '_ID', 'id_ticket', ['fecha', 'cct_created'], 'id_empleado'],
    'nota' => ['jet_cct_notas_ticket', '_ID', 'id_ticket', ['fecha', 'cct_created'], 'id_empleado'],
    'llamada' => ['jet_cct_log_llamadas', '_ID', 'id_ticket', ['fecha'], 'id_funcionario'],
    'seguimiento' => ['jet_cct_seguimiento_ticket', '_ID', 'id_ticket', ['fecha', 'cct_created'], 'id_coordinador'],
    'cotizacion' => ['jet_cct_cotizacion_inmuebles', '_ID', 'id_ticket', ['fecha', 'cct_created'], 'id_empleado'],
    'cita' => ['calendario_actividades', 'id', 'id_ticket', ['creado_en'], 'id_empleado'],
  ];

  // La evidencia debe estar registrada a lo sumo a esta distancia (segundos) de la fecha de la intervención.
  const TOLERANCIA_SEGUNDOS = 900;
  // Una intervención no puede venir del futuro (margen por relojes desfasados).
  const MARGEN_FUTURO = 300;

  const ESTADOS_EXCLUIDOS = ['captado', 'recaptado', 'duplicado'];
  const ESTADOS_LOGRADOS = ['entregado', 'vendido'];

  public static function tabla(): string
  {
    return DB_PREFIX . 'rg_intervenciones_recuperacion';
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** POST reportes/tickets/intervenciones */
  public static function registrar()
  {
    $quien = class_exists('ApiClaves') ? ApiClaves::identificar($_SERVER) : ['tipo' => 'anonimo', 'sistema' => ''];
    if ($quien['tipo'] !== 'token') {
      json(['success' => false, 'error' => true,
        'message' => 'Registrar una intervención pide el token de la API (cabecera X-Reportes-Token) del sistema donde se efectuó la acción.'], 401);
    }
    $body = json_body();
    if (!$body) $body = $_POST;
    $ahora = time();
    $v = self::validarPedido(is_array($body) ? $body : [], $ahora, self::agentesIa());
    if ($v['errores']) {
      json(['success' => false, 'error' => true, 'message' => 'La intervención no se registró.', 'errores' => $v['errores']], 422);
    }
    $p = $v['datos'];
    $db = db();
    $tarea = self::tarea($db, $p['id_tarea']);
    if (!$tarea) json(['success' => false, 'error' => true, 'message' => 'La tarea ' . $p['id_tarea'] . ' no existe.'], 404);
    $errores = self::validarTarea($tarea, $p);
    if ($p['actor']['tipo'] === 'supervisor' && !self::funcionarioExiste($db, $p['actor']['id_empleado'])) {
      $errores['actor.id_empleado'] = 'El funcionario ' . $p['actor']['id_empleado'] . ' no existe.';
    }
    if ($errores) json(['success' => false, 'error' => true, 'message' => 'La intervención no se registró.', 'errores' => $errores], 422);

    self::asegurarTabla($db);
    $t = self::tabla();
    $previa = self::q($db, "SELECT * FROM `{$t}` WHERE id_evento = '" . $db->real_escape_string($p['id_evento']) . "' LIMIT 1");
    if ($previa) {
      $r = $previa[0];
      $igual = (int) $r['id_tarea'] === $p['id_tarea'] && (int) $r['fecha_ts'] === $p['fecha_ts']
        && $r['actor_tipo'] === $p['actor']['tipo'] && $r['actor_id'] === $p['actor']['id'];
      if (!$igual) {
        json(['success' => false, 'error' => true, 'message' => 'Ya existe otra intervención con id_evento ' . $p['id_evento'] . '.'], 409);
      }
      json(['success' => true, 'registrada' => false, 'ya_existia' => true, 'intervencion' => self::publica($r)]);
    }

    $evidencia = self::evidencia($db, $p['evidencia']['tipo'], $p['evidencia']['id']);
    $ver = self::verificar($evidencia, $p);
    $tema = self::TEMAS[DemandaArriendo::clave((string) $tarea['tema_ayuda'])];
    $busqueda = DemandaArriendo::busquedaOriginal($db, $tema, $tarea);
    $resp = trim((string) ($tarea['id_empleado'] ?? ''));
    $fila = [
      'id_evento' => $p['id_evento'], 'tema' => $tema, 'id_tarea' => $p['id_tarea'], 'id_busqueda' => $busqueda,
      'fecha_ts' => $p['fecha_ts'], 'fecha_iso' => $p['fecha_iso'], 'precision_fecha' => $p['precision'],
      'actor_tipo' => $p['actor']['tipo'], 'actor_id' => $p['actor']['id'],
      'responsable_id' => $resp !== '' && $resp !== '0' ? $resp : null,
      'accion' => $p['accion'], 'evidencia_tipo' => $p['evidencia']['tipo'], 'evidencia_id' => $p['evidencia']['id'],
      'evidencia_ts' => $ver['evidencia_ts'], 'verificada' => $ver['verificada'] ? 1 : 0, 'motivo_no_verificada' => $ver['motivo'],
      'sistema' => mb_substr((string) ($quien['sistema'] ?? ''), 0, 40), 'registrada_en' => date('Y-m-d H:i:s', $ahora),
    ];
    $cols = implode(', ', array_map(fn($c) => "`{$c}`", array_keys($fila)));
    $vals = implode(', ', array_map(fn($x) => $x === null ? 'NULL' : "'" . $db->real_escape_string((string) $x) . "'", $fila));
    if (!$db->query("INSERT INTO `{$t}` ({$cols}) VALUES ({$vals})")) {
      json(['success' => false, 'error' => true, 'message' => 'No se pudo guardar la intervención.', 'detail' => $db->error], 500);
    }
    json(['success' => true, 'registrada' => true, 'verificada' => $ver['verificada'], 'intervencion' => self::publica($fila)], 201);
  }

  /** GET reportes/tickets/intervenciones */
  public static function listar()
  {
    $alcance = DemandaArriendo::alcance();
    $db = db();
    $t = self::tabla();
    $base = ['success' => true, 'version' => 1, 'generado' => DemandaArriendo::iso(time())];
    if (!self::existe($db, $t)) {
      json($base + ['estado' => 'sin_registro', 'nota' => 'Aún no se ha registrado ninguna intervención.', 'intervenciones' => [],
        'resumen' => ['total' => 0, 'verificadas' => 0, 'no_verificadas' => 0, 'por_motivo' => new stdClass()]]);
    }
    $c = ['1=1'];
    $tema = DemandaArriendo::clave((string) param('tema', ''));
    if ($tema !== '') {
      if (!isset(self::TEMAS[$tema])) json(['success' => false, 'error' => true, 'message' => 'tema debe ser Arriendo o Venta.'], 400);
      $c[] = "tema = '" . self::TEMAS[$tema] . "'";
    }
    $year = (int) param('year', 0);
    $month = (int) param('month', 0);
    if ($year > 0) {
      $desde = sprintf('%04d-%02d-01 00:00:00', $year, $month >= 1 && $month <= 12 ? $month : 1);
      $hasta = $month >= 1 && $month <= 12 ? "{$desde} +1 month" : sprintf('%04d-01-01 00:00:00', $year + 1);
      $c[] = 'fecha_ts >= ' . strtotime($desde) . ' AND fecha_ts < ' . strtotime($hasta);
    }
    foreach (['id_tarea', 'id_busqueda'] as $k) {
      $ids = array_values(array_filter(array_map('intval', explode(',', (string) param($k, '')))));
      if ($ids) $c[] = "{$k} IN (" . implode(',', $ids) . ')';
    }
    $ver = trim((string) param('verificada', ''));
    if ($ver === '1' || $ver === '0') $c[] = 'verificada = ' . (int) $ver;
    $ids = array_values(array_filter($alcance['ids'] ?? [], fn($i) => $i !== 'sin_asignar' && $i !== ''));
    $resp = [];
    if ($ids) $resp[] = "responsable_id IN ('" . implode("','", array_map([$db, 'real_escape_string'], $ids)) . "')";
    if (in_array('sin_asignar', $alcance['ids'] ?? [], true)) $resp[] = 'responsable_id IS NULL';
    if ($resp) $c[] = '(' . implode(' OR ', $resp) . ')';
    $filas = self::q($db, "SELECT * FROM `{$t}` WHERE " . implode(' AND ', $c) . ' ORDER BY fecha_ts ASC, id ASC LIMIT 5000');
    $motivos = [];
    $verificadas = 0;
    foreach ($filas as $r) {
      if ((int) $r['verificada'] === 1) $verificadas++;
      else $motivos[$r['motivo_no_verificada'] ?? 'sin_motivo'] = ($motivos[$r['motivo_no_verificada'] ?? 'sin_motivo'] ?? 0) + 1;
    }
    json($base + [
      'estado' => $verificadas > 0 ? 'con_datos' : 'pendiente',
      'filters' => ['tema' => $tema !== '' ? self::TEMAS[$tema] : null, 'year' => $year ?: null, 'month' => $month ?: null, 'rol' => $alcance['rol'] ?? null],
      'resumen' => ['total' => count($filas), 'verificadas' => $verificadas, 'no_verificadas' => count($filas) - $verificadas,
        'por_motivo' => $motivos ?: new stdClass()],
      'intervenciones' => array_map([self::class, 'publica'], $filas),
      'meta' => self::meta(),
    ]);
  }

  // ======================================================================
  //  Lecturas para otros informes
  // ======================================================================

  /** Intervenciones verificadas de unas tareas: [id_tarea => [fila, …]]. Sin la tabla, vacío. */
  public static function deTareas(mysqli $db, array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $t = self::tabla();
    if (!$ids || !self::existe($db, $t)) return [];
    $out = [];
    foreach (self::q($db, "SELECT * FROM `{$t}` WHERE verificada = 1 AND id_tarea IN (" . implode(',', $ids) . ') ORDER BY fecha_ts, id') as $r) {
      $out[(int) $r['id_tarea']][] = $r;
    }
    return $out;
  }

  /** Inicio del mes en curso (hora de Bogotá): los meses anteriores están cerrados. */
  public static function corteMesesCerrados(int $ahora): int
  {
    return (new DateTimeImmutable('@' . $ahora))->setTimezone(new DateTimeZone(DemandaArriendo::ZONA))
      ->modify('first day of this month')->setTime(0, 0, 0)->getTimestamp();
  }

  /**
   * Serie recuperacion_mensual de reportes/tickets con tema Venta. $tareasPeriodo: las filas del período ya filtradas
   * (_ID, estado_comercial); $porFuncionario: el por_funcionario de la misma respuesta (los nombres se copian de ahí).
   * Devuelve ['estado' => sin_registro|pendiente|con_datos, 'filas' => [...]|null, 'meta' => …].
   */
  public static function recuperacionVenta(mysqli $db, array $tareasPeriodo, array $porFuncionario, int $ahora): array
  {
    $corte = self::corteMesesCerrados($ahora);
    $t = self::tabla();
    if (!self::existe($db, $t)) return ['estado' => 'sin_registro', 'filas' => null, 'corte' => DemandaArriendo::iso($corte)];
    $periodo = [];
    foreach ($tareasPeriodo as $r) $periodo[(int) $r['_ID']] = true;
    if (!$periodo) return ['estado' => 'pendiente', 'filas' => null, 'corte' => DemandaArriendo::iso($corte)];

    $int = [];
    foreach (array_chunk(array_keys($periodo), 1000) as $lote) {
      foreach (self::q($db, "SELECT id_evento, id_tarea, id_busqueda, fecha_ts FROM `{$t}`
        WHERE verificada = 1 AND tema = 'Venta' AND fecha_ts < {$corte} AND id_tarea IN (" . implode(',', $lote) . ')') as $r) {
        $int[] = ['id_evento' => $r['id_evento'], 'id_tarea' => (int) $r['id_tarea'], 'id_busqueda' => (int) $r['id_busqueda'], 'ts' => (int) $r['fecha_ts']];
      }
    }
    if (!$int) return ['estado' => 'pendiente', 'filas' => null, 'corte' => DemandaArriendo::iso($corte)];

    // Tareas de cada búsqueda (traslados incluidos, aunque sean de otro período) para buscar la venta.
    $p = DB_PREFIX;
    $base = array_values(array_unique(array_merge(array_column($int, 'id_tarea'), array_column($int, 'id_busqueda'))));
    $filas = self::q($db, "SELECT p._ID, p.fecha, p.cct_created, p.estado_comercial, TRIM(COALESCE(p.id_empleado, '')) AS id_empleado,
        p.celular_solicitante, p.celular_wsp, p.id_cliente, p.correo_solicitante, COALESCE(f.nombre, p.nombre_empleado, 'Sin nombre') AS funcionario
      FROM {$p}jet_cct_tickets p
      LEFT JOIN {$p}jet_cct_funcionarios f ON f.id_empleado COLLATE utf8mb4_unicode_520_ci = p.id_empleado COLLATE utf8mb4_unicode_520_ci
      WHERE p._ID IN (" . implode(',', $base) . ')');
    $tareas = [];
    foreach ($filas as $r) $tareas[(int) $r['_ID']] = $tareas[(int) $r['_ID']] ?? $r;
    $origenes = DemandaArriendo::origenes($db, 'Venta', array_values($tareas));
    $nombres = self::nombresPorFuncionario($porFuncionario);
    $info = [];
    foreach ($origenes as $id => $origen) $info[$id] = ['origen' => $origen];
    foreach ($tareas as $id => $r) {
      $k = DemandaArriendo::clave((string) $r['funcionario']);
      $info[$id] = ($info[$id] ?? []) + [
        'funcionario' => $nombres[$k] ?? trim((string) $r['funcionario']),
        'id_empleado' => $r['id_empleado'] !== '' && $r['id_empleado'] !== '0' ? $r['id_empleado'] : null,
        'estado_comercial' => (string) $r['estado_comercial'],
      ];
    }

    $ventas = [];
    $vend = "{$p}jet_cct_inmuebles_vendidos";
    $miembros = array_keys($info);
    if ($miembros && self::existe($db, $vend)) {
      foreach (self::q($db, "SELECT TRIM(v.id__ticket) AS tid, v.fecha, v.cct_created FROM {$vend} v
        WHERE TRIM(v.id__ticket) IN ('" . implode("','", $miembros) . "')") as $r) {
        $ventas[] = ['id_tarea' => (int) $r['tid'], 'confirmada' => DemandaArriendo::ts($r['cct_created']) ?? DemandaArriendo::ts($r['fecha']),
          'fecha_venta' => DemandaArriendo::ts($r['fecha'])];
      }
    }
    $r = self::recuperacionMensual($int, $info, $ventas, $corte);
    return ['estado' => $r['filas'] ? 'con_datos' : 'pendiente', 'filas' => $r['filas'] ?: null, 'corte' => DemandaArriendo::iso($corte),
      'excluidas' => $r['excluidas'], 'cuadra' => $r['cuadra']];
  }

  /** Nombre normalizado => nombre tal como sale en por_funcionario. */
  private static function nombresPorFuncionario(array $porFuncionario): array
  {
    $out = [];
    foreach ($porFuncionario as $r) {
      $n = (string) ($r['funcionario'] ?? $r['categoria'] ?? '');
      $out[DemandaArriendo::clave($n)] = $out[DemandaArriendo::clave($n)] ?? $n;
    }
    return $out;
  }

  // ======================================================================
  //  Reglas (sin base de datos; tests/IntervencionesRecuperacionTest.php)
  // ======================================================================

  /**
   * Recuperación mensual de búsquedas de venta. Una búsqueda cuenta una vez, en el mes de su primera intervención
   * verificada (antes del corte) y con el responsable vigente de la tarea donde se hizo. vendida: venta registrada en
   * una tarea de la misma búsqueda, confirmada después de la intervención y antes del corte, con fecha de venta desde
   * el día de la intervención. Una búsqueda con una venta anterior a la intervención no cuenta, ni las tareas
   * captadas, recaptadas o duplicadas.
   *
   * @param array $intervenciones [['id_evento', 'id_tarea', 'id_busqueda', 'ts']]
   * @param array $tareas [id => ['origen' => ?int, 'funcionario' => ?string, 'id_empleado' => ?string, 'estado_comercial' => ?string]]
   * @param array $ventas [['id_tarea', 'confirmada' => ?int, 'fecha_venta' => ?int]]
   */
  public static function recuperacionMensual(array $intervenciones, array $tareas, array $ventas, int $corte): array
  {
    $excluidas = ['estado_excluido' => 0, 'venta_anterior' => 0];
    $primera = [];
    $excluidaPor = [];
    foreach ($intervenciones as $i) {
      if ($i['ts'] >= $corte) continue;
      $b = (int) ($i['id_busqueda'] ?: $i['id_tarea']);
      $estado = DemandaArriendo::clave((string) ($tareas[$i['id_tarea']]['estado_comercial'] ?? ''));
      if (in_array($estado, self::ESTADOS_EXCLUIDOS, true)) { $excluidaPor[$b] = true; continue; }
      if (!isset($primera[$b]) || [$i['ts'], (string) $i['id_evento']] < [$primera[$b]['ts'], (string) $primera[$b]['id_evento']]) $primera[$b] = $i;
    }
    foreach (array_keys($excluidaPor) as $b) if (!isset($primera[$b])) $excluidas['estado_excluido']++;

    $miembros = [];
    foreach ($tareas as $id => $t) if (isset($t['origen'])) $miembros[(int) $t['origen']][(int) $id] = true;
    foreach ($intervenciones as $i) $miembros[(int) ($i['id_busqueda'] ?: $i['id_tarea'])][(int) $i['id_tarea']] = true;
    $ventasPor = [];
    foreach ($ventas as $v) $ventasPor[(int) $v['id_tarea']][] = $v;
    $dia = fn(int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(DemandaArriendo::ZONA))->format('Y-m-d');
    $mes = fn(int $ts) => substr($dia($ts), 0, 7);

    $cons = [];
    $pers = [];
    ksort($primera);
    foreach ($primera as $b => $i) {
      $ids = array_keys(($miembros[$b] ?? []) + [$b => true]);
      $anterior = false;
      $vendida = false;
      foreach ($ids as $id) foreach ($ventasPor[$id] ?? [] as $v) {
        $conf = $v['confirmada'];
        $fv = $v['fecha_venta'] ?? $conf;
        if ($conf === null) continue;
        if ($conf <= $i['ts'] || ($fv !== null && $dia($fv) < $dia($i['ts']))) { $anterior = true; continue; }
        if ($conf < $corte) $vendida = true;
      }
      if ($anterior) { $excluidas['venta_anterior']++; continue; }
      $m = $mes($i['ts']);
      $t = $tareas[$i['id_tarea']] ?? [];
      $nombre = trim((string) ($t['funcionario'] ?? '')) ?: 'Sin nombre';
      $cons[$m] = $cons[$m] ?? ['intervenidas' => 0, 'vendidas' => 0];
      $cons[$m]['intervenidas']++;
      $cons[$m]['vendidas'] += (int) $vendida;
      $k = $m . '|' . $nombre;
      $pers[$k] = $pers[$k] ?? ['mes' => $m, 'funcionario' => $nombre, 'ids' => [], 'intervenidas' => 0, 'vendidas' => 0];
      $pers[$k]['intervenidas']++;
      $pers[$k]['vendidas'] += (int) $vendida;
      if (!empty($t['id_empleado'])) $pers[$k]['ids'][(string) $t['id_empleado']] = true;
    }
    ksort($cons);
    ksort($pers);
    $filas = [];
    $cuadra = true;
    foreach ($cons as $m => $c) {
      $filas[] = ['mes' => $m, 'funcionario' => null, 'id_empleado' => null, 'intervenidas' => $c['intervenidas'], 'vendidas' => $c['vendidas']];
      $suma = [0, 0];
      foreach ($pers as $p) {
        if ($p['mes'] !== $m) continue;
        $suma[0] += $p['intervenidas'];
        $suma[1] += $p['vendidas'];
        $filas[] = ['mes' => $m, 'funcionario' => $p['funcionario'], 'id_empleado' => count($p['ids']) === 1 ? (string) array_key_first($p['ids']) : null,
          'intervenidas' => $p['intervenidas'], 'vendidas' => $p['vendidas']];
      }
      $cuadra = $cuadra && $suma === [$c['intervenidas'], $c['vendidas']];
    }
    return ['filas' => $filas, 'excluidas' => $excluidas, 'cuadra' => $cuadra];
  }

  /**
   * Valida el cuerpo del POST. Devuelve ['errores' => [campo => mensaje], 'datos' => …].
   * $agentesIa: nombres de las IA autorizadas (REPORTES_AGENTES_IA).
   */
  public static function validarPedido(array $b, int $ahora, array $agentesIa): array
  {
    $e = [];
    foreach (['simulacion', 'simulada', 'preventivo', 'prueba'] as $k) {
      if (!empty($b[$k]) && $b[$k] !== 'false' && $b[$k] !== '0') $e['tipo'] = 'Un aviso preventivo o una simulación no es una intervención efectiva.';
    }
    foreach (['tipo', 'naturaleza'] as $k) {
      if (isset($b[$k]) && in_array(DemandaArriendo::clave((string) $b[$k]), self::NO_CUENTAN, true)) {
        $e['tipo'] = 'Un aviso preventivo o una simulación no es una intervención efectiva.';
      }
    }
    $idEvento = trim((string) ($b['id_evento'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9:_.\-]{5,79}$/', $idEvento)) $e['id_evento'] = 'id_evento: de 6 a 80 caracteres (letras, números, : _ . -), único por intervención.';
    $idTarea = (int) ($b['id_tarea'] ?? 0);
    if ($idTarea <= 0) $e['id_tarea'] = 'id_tarea: la tarea donde se efectuó la acción.';

    $fechaIso = trim((string) ($b['fecha'] ?? ''));
    $fechaTs = null;
    $precision = null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $fechaIso, $m)) {
      $e['fecha'] = 'fecha: ISO 8601 con hora y zona (por ejemplo 2027-02-03T10:15:00-05:00).';
    } else {
      try {
        $fechaTs = (new DateTimeImmutable($fechaIso))->getTimestamp();
        $precision = !empty($m[1]) ? 'segundo' : 'minuto';
        if ($fechaTs > $ahora + self::MARGEN_FUTURO) $e['fecha'] = 'fecha: la intervención no puede ser futura.';
      } catch (Exception $ex) {
        $e['fecha'] = 'fecha: no es una fecha válida.';
      }
    }

    $actor = is_array($b['actor'] ?? null) ? $b['actor'] : [];
    $tipoActor = DemandaArriendo::clave((string) ($actor['tipo'] ?? ''));
    $idActor = null;
    if (!in_array($tipoActor, self::ACTORES, true)) {
      $e['actor.tipo'] = 'actor.tipo: supervisor o ia.';
    } elseif ($tipoActor === 'supervisor') {
      $idActor = trim((string) ($actor['id_empleado'] ?? ''));
      if (!ctype_digit($idActor) || (int) $idActor <= 0) $e['actor.id_empleado'] = 'actor.id_empleado: el supervisor que efectuó la acción.';
    } else {
      $idActor = trim((string) ($actor['agente'] ?? ''));
      $autorizados = array_map([DemandaArriendo::class, 'clave'], $agentesIa);
      if (!$autorizados) $e['actor.agente'] = 'No hay ninguna IA autorizada (REPORTES_AGENTES_IA en config.php).';
      elseif (!in_array(DemandaArriendo::clave($idActor), $autorizados, true)) $e['actor.agente'] = 'actor.agente: la IA no está autorizada.';
    }

    $accion = DemandaArriendo::clave((string) ($b['accion'] ?? ''));
    if (!in_array($accion, self::ACCIONES, true)) $e['accion'] = 'accion: ' . implode(', ', self::ACCIONES) . '.';

    $ev = is_array($b['evidencia'] ?? null) ? $b['evidencia'] : [];
    $tipoEv = DemandaArriendo::clave((string) ($ev['tipo'] ?? ''));
    $idEv = trim((string) ($ev['id'] ?? ''));
    if (!isset(self::EVIDENCIAS[$tipoEv])) $e['evidencia.tipo'] = 'evidencia.tipo: ' . implode(', ', array_keys(self::EVIDENCIAS)) . '.';
    if (!ctype_digit($idEv) || (int) $idEv <= 0) $e['evidencia.id'] = 'evidencia.id: el ID del registro de la acción.';

    return ['errores' => $e, 'datos' => $e ? null : [
      'id_evento' => $idEvento, 'id_tarea' => $idTarea, 'fecha_iso' => $fechaIso, 'fecha_ts' => $fechaTs, 'precision' => $precision,
      'actor' => ['tipo' => $tipoActor, 'id' => $idActor, 'id_empleado' => $tipoActor === 'supervisor' ? $idActor : null],
      'accion' => $accion, 'evidencia' => ['tipo' => $tipoEv, 'id' => $idEv],
    ]];
  }

  /** La tarea admite una intervención: tema Arriendo o Venta, no excluida, no lograda y creada antes. */
  public static function validarTarea(array $tarea, array $p): array
  {
    $e = [];
    if (!isset(self::TEMAS[DemandaArriendo::clave((string) ($tarea['tema_ayuda'] ?? ''))])) {
      $e['id_tarea'] = 'La tarea no es de Arriendo ni de Venta.';
    }
    $estado = DemandaArriendo::clave((string) ($tarea['estado_comercial'] ?? ''));
    if (in_array($estado, self::ESTADOS_EXCLUIDOS, true)) $e['id_tarea'] = 'La tarea está ' . $tarea['estado_comercial'] . ': no es una búsqueda.';
    if (in_array($estado, self::ESTADOS_LOGRADOS, true)) $e['id_tarea'] = 'La búsqueda ya terminó en ' . $tarea['estado_comercial'] . ': no hay nada que recuperar.';
    $creada = DemandaArriendo::ts($tarea['fecha'] ?? null) ?? DemandaArriendo::ts($tarea['cct_created'] ?? null);
    if ($creada !== null && $p['fecha_ts'] !== null && $p['fecha_ts'] < $creada - self::TOLERANCIA_SEGUNDOS) {
      $e['fecha'] = 'La intervención es anterior a la creación de la tarea.';
    }
    return $e;
  }

  /**
   * ¿La evidencia prueba la intervención? $ev: ['id_tarea', 'ts', 'actor'] del registro, o null si no existe.
   * @return array{verificada: bool, motivo: ?string, evidencia_ts: ?int}
   */
  public static function verificar(?array $ev, array $p): array
  {
    $no = fn(string $m, ?int $ts = null) => ['verificada' => false, 'motivo' => $m, 'evidencia_ts' => $ts];
    if ($ev === null) return $no('evidencia_no_encontrada');
    if ((int) $ev['id_tarea'] !== (int) $p['id_tarea']) return $no('evidencia_de_otra_tarea', $ev['ts']);
    if ($ev['ts'] === null) return $no('evidencia_sin_fecha');
    $zona = new DateTimeZone(DemandaArriendo::ZONA);
    $dia = fn(int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone($zona)->format('Y-m-d');
    $cerca = DemandaArriendo::soloFecha($ev['ts'])
      ? $dia($ev['ts']) === $dia($p['fecha_ts'])
      : abs($ev['ts'] - $p['fecha_ts']) <= self::TOLERANCIA_SEGUNDOS;
    if (!$cerca) return $no('evidencia_en_otra_fecha', $ev['ts']);
    $actorEv = trim((string) ($ev['actor'] ?? ''));
    if ($p['actor']['tipo'] === 'supervisor' && $actorEv !== '' && $actorEv !== '0' && $actorEv !== $p['actor']['id']) {
      return $no('evidencia_de_otro_funcionario', $ev['ts']);
    }
    return ['verificada' => true, 'motivo' => null, 'evidencia_ts' => $ev['ts']];
  }

  /** Lo que sale de una fila guardada: sin textos ni datos de contacto. */
  public static function publica(array $r): array
  {
    $ts = isset($r['fecha_ts']) ? (int) $r['fecha_ts'] : null;
    $actor = $r['actor_tipo'] === 'supervisor'
      ? ['tipo' => 'supervisor', 'id_empleado' => (string) $r['actor_id']]
      : ['tipo' => 'ia', 'agente' => (string) $r['actor_id']];
    return [
      'id_evento' => (string) $r['id_evento'],
      'tema' => (string) $r['tema'],
      'id_tarea' => (int) $r['id_tarea'],
      'id_busqueda' => (int) $r['id_busqueda'],
      'fecha' => $ts !== null ? DemandaArriendo::iso($ts) : null,
      'fecha_recibida' => (string) $r['fecha_iso'],
      'precision' => (string) $r['precision_fecha'],
      'actor' => $actor,
      'responsable' => ($r['responsable_id'] ?? null) !== null ? ['id_empleado' => (string) $r['responsable_id']] : null,
      'accion' => (string) $r['accion'],
      'evidencia' => ['tipo' => (string) $r['evidencia_tipo'], 'id' => (string) $r['evidencia_id'],
        'fecha' => ($r['evidencia_ts'] ?? null) !== null ? DemandaArriendo::iso((int) $r['evidencia_ts']) : null],
      'verificada' => (int) $r['verificada'] === 1,
      'motivo_no_verificada' => $r['motivo_no_verificada'] ?? null,
      'sistema' => ($r['sistema'] ?? '') !== '' ? (string) $r['sistema'] : null,
      'registrada_en' => isset($r['registrada_en']) ? DemandaArriendo::iso(strtotime((string) $r['registrada_en'])) : null,
    ];
  }

  public static function meta(): array
  {
    return [
      'definicion' => 'Acción de recuperación que el supervisor o una IA autorizada efectuó sobre una búsqueda sin respuesta. Un aviso preventivo o una simulación no cuentan.',
      'verificacion' => 'Cuenta solo si su evidencia (historial, nota, llamada, seguimiento, cotización o cita) es de la misma tarea, con fecha a menos de '
        . (self::TOLERANCIA_SEGUNDOS / 60) . ' minutos (el mismo día si el registro solo guardó la fecha) y, si es un supervisor, del mismo funcionario.',
      'id_busqueda' => 'La búsqueda original: la primera tarea de la cadena de traslados, al registrar.',
      'responsable' => 'Responsable de la tarea al registrar la intervención.',
      'privacidad' => 'Sin teléfonos, correos, documentos, nombres del cliente ni textos.',
    ];
  }

  // ======================================================================
  //  Base de datos
  // ======================================================================

  private static function agentesIa(): array
  {
    $raw = defined('REPORTES_AGENTES_IA') ? REPORTES_AGENTES_IA : (getenv('REPORTES_AGENTES_IA') ?: '');
    if (is_array($raw)) return array_values(array_filter(array_map('trim', $raw)));
    return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
  }

  private static function tarea(mysqli $db, int $id): ?array
  {
    $r = self::q($db, 'SELECT _ID, fecha, cct_created, tema_ayuda, estado, estado_comercial, id_empleado, celular_solicitante, celular_wsp,
      id_cliente, correo_solicitante FROM ' . DB_PREFIX . "jet_cct_tickets WHERE _ID = {$id} LIMIT 1");
    return $r[0] ?? null;
  }

  private static function funcionarioExiste(mysqli $db, string $id): bool
  {
    return (bool) self::q($db, 'SELECT 1 FROM ' . DB_PREFIX . "jet_cct_funcionarios WHERE TRIM(id_empleado) = '" . $db->real_escape_string($id) . "' LIMIT 1");
  }

  /** El registro de la evidencia: ['id_tarea', 'ts', 'actor'] o null. */
  private static function evidencia(mysqli $db, string $tipo, string $id): ?array
  {
    [$tabla, $colId, $colTarea, $fechas, $colActor] = self::EVIDENCIAS[$tipo];
    if ($tabla !== 'calendario_actividades') $tabla = DB_PREFIX . $tabla;
    if (!self::existe($db, $tabla)) return null;
    $cols = self::columnas($db, $tabla);
    $sel = ["`{$colTarea}` AS id_tarea"];
    foreach ($fechas as $i => $c) $sel[] = isset($cols[$c]) ? "`{$c}` AS f{$i}" : "NULL AS f{$i}";
    $sel[] = isset($cols[$colActor]) ? "`{$colActor}` AS actor" : 'NULL AS actor';
    $r = self::q($db, 'SELECT ' . implode(', ', $sel) . " FROM `{$tabla}` WHERE `{$colId}` = " . (int) $id . ' LIMIT 1');
    if (!$r) return null;
    $ts = null;
    foreach (array_keys($fechas) as $i) if ($ts === null) $ts = DemandaArriendo::ts($r[0]["f{$i}"] ?? null);
    return ['id_tarea' => (int) trim((string) $r[0]['id_tarea']), 'ts' => $ts, 'actor' => $r[0]['actor']];
  }

  private static function asegurarTabla(mysqli $db): void
  {
    $t = self::tabla();
    $ok = $db->query("CREATE TABLE IF NOT EXISTS `{$t}` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `id_evento` VARCHAR(80) NOT NULL,
      `tema` VARCHAR(10) NOT NULL,
      `id_tarea` BIGINT NOT NULL,
      `id_busqueda` BIGINT NOT NULL,
      `fecha_ts` BIGINT NOT NULL,
      `fecha_iso` VARCHAR(40) NOT NULL,
      `precision_fecha` VARCHAR(8) NOT NULL,
      `actor_tipo` VARCHAR(12) NOT NULL,
      `actor_id` VARCHAR(60) NOT NULL,
      `responsable_id` VARCHAR(40) NULL,
      `accion` VARCHAR(20) NOT NULL,
      `evidencia_tipo` VARCHAR(20) NOT NULL,
      `evidencia_id` VARCHAR(40) NOT NULL,
      `evidencia_ts` BIGINT NULL,
      `verificada` TINYINT(1) NOT NULL DEFAULT 0,
      `motivo_no_verificada` VARCHAR(40) NULL,
      `sistema` VARCHAR(40) NULL,
      `registrada_en` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uq_id_evento` (`id_evento`),
      KEY `ix_tarea` (`id_tarea`),
      KEY `ix_busqueda` (`id_busqueda`),
      KEY `ix_tema_fecha` (`tema`, `fecha_ts`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    if (!$ok) json(['success' => false, 'error' => true, 'message' => 'No se pudo crear la tabla de intervenciones.', 'detail' => $db->error], 500);
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando intervenciones', 'detail' => $db->error], 500);
    return $res === true ? [] : fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function columnas(mysqli $db, string $tabla): array
  {
    $out = [];
    $r = $db->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $tabla) . '`');
    if ($r) while ($c = $r->fetch_assoc()) $out[$c['Field']] = true;
    return $out;
  }
}
