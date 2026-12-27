<?php
// CifrasPropietario.php - Las cifras del informe al propietario, por inmueble y ciclo. Solo lectura.
//
// Completa inmuebles[].promocion en reportes/oferta/cobertura: leads, toques, cotizaciones, visitas, llamadas, casos y su
// calidad. Responde a «API de promoción para informes a propietarios» (fase 8). docs/informe-propietario.md
//
// Una cifra sale como número solo si se puede asegurar. Si algo quedó en duda sale null, y lo que sí se vio va en
// calidad.<cifra>.observadas. Lo que pasó en una tarea se asigna a un inmueble solo si lo nombra o si es el único de la tarea.

require_once __DIR__ . '/DemandaArriendo.php';

class CifrasPropietario
{
  const TEMAS = "('ARRIENDO', 'VENTA')";
  // Tareas de propietarios con el tema equivocado: no son interesados.
  const NO_SON_CLIENTES = ['captado', 'recaptado'];
  // El reporte de una visita se escribe después de la cita: el 98 % de los de 2026, a más tardar a los cinco días.
  const DIAS_REPORTE = 5;

  // ======================================================================
  //  Reglas (sin base de datos; tests/CifrasPropietarioTest.php)
  // ======================================================================

  /**
   * Reparte los hechos de una tarea entre sus inmuebles.
   * @param array $t {id, codigo (el que consultó), ts, claves[] (identidad), postergada, interesado}
   * @param array $eventos cronología de la tarea (DemandaArriendo::cronologia)
   * @param array $conMensaje cotizaciones publicadas en la tarea del cliente: [id => true]
   * @param array $reportadas visitas del historial del inmueble con esta tarea: [{ts, codigo}]
   * @return array codigo => {interesados, casos, cotizaciones, visitas, toques}
   */
  public static function deTarea(array $t, array $eventos, array $conMensaje = [], array $reportadas = []): array
  {
    $out = [];
    $todos = $t['codigo'] !== '' ? [$t['codigo'] => true] : [];
    foreach ($eventos as $e) {
      if (!in_array($e['tipo'], ['cotizacion_enviada', 'visita_realizada', 'cita_incumplida'], true)) continue;
      foreach (((array) $e['detalle'])['inmuebles'] ?? [] as $c) $todos[(string) $c] = true;
    }
    foreach ($reportadas as $r) $todos[$r['codigo']] = true;
    $todos = array_map('strval', array_keys($todos));

    if ($t['codigo'] !== '' && $t['interesado']) {
      $out[$t['codigo']]['interesados'][] = ['ts' => $t['ts'], 'claves' => $t['claves'], 'tarea' => $t['id']];
      $out[$t['codigo']]['casos'][] = ['ts' => $t['ts'], 'postergada' => $t['postergada']];
    }
    // Lo que se le había cotizado a esa hora: lo de después no pudo ser lo que se mostró.
    $cotizadosA = function (?int $ts) use ($eventos, $t) {
      $c = $t['codigo'] !== '' ? [$t['codigo']] : [];
      foreach ($eventos as $e) if ($e['tipo'] === 'cotizacion_enviada' && ($ts === null || $e['ts'] === null || $e['ts'] <= $ts + 86400)) $c = array_merge($c, ((array) $e['detalle'])['inmuebles'] ?? []);
      return array_values(array_unique(array_map('strval', $c)));
    };
    $sesiones = [];
    $visitas = [];
    foreach ($eventos as $e) {
      $d = (array) $e['detalle'];
      if ($e['tipo'] === 'cotizacion_enviada') {
        $id = (int) substr($e['id'], 4);
        // Salió si lo dice la cola o si quedó publicada en la tarea del cliente; no salió si todos sus envíos fallaron.
        $salio = $d['envio_confirmado'] ?? null;
        if ($salio === null && isset($conMensaje[$id])) $salio = true;
        foreach ($d['inmuebles'] ?? [] as $c) $out[(string) $c]['cotizaciones'][] = ['ts' => $e['ts'], 'tarea' => $t['id'], 'salio' => $salio];
      } elseif ($e['tipo'] === 'respuesta_efectiva' && $e['ts'] !== null) {
        // Una conversación: la misma tarea, el mismo canal y el mismo día.
        $k = $t['id'] . '|' . DemandaArriendo::clave((string) $e['canal']) . '|' . date('Y-m-d', $e['ts']);
        $sesiones[$k] = min($sesiones[$k] ?? $e['ts'], $e['ts']);
      } elseif ($e['tipo'] === 'visita_realizada' || $e['tipo'] === 'cita_incumplida') {
        $visitas[] = ['ts' => $e['ts'], 'id' => 'cal:' . ($d['cita'] ?? $e['id']), 'tarea' => $t['id'], 'hecha' => $e['tipo'] === 'visita_realizada',
          'mostrados' => ($d['inmuebles_fuente'] ?? null) === 'reporte_de_la_visita' ? $d['inmuebles'] : [], 'candidatos' => ($d['inmuebles'] ?? []) ?: $cotizadosA($e['ts'])];
      }
    }
    foreach ($sesiones as $k => $ts) {
      foreach ($todos as $c) $out[$c]['toques'][] = ['ts' => $ts, 'id' => $k, 'tarea' => $t['id'], 'seguro' => count($todos) === 1];
    }
    // El reporte de la visita dice el inmueble: va con la cita más reciente que tuvo antes y que aún no tiene ese inmueble.
    $sueltas = $reportadas;
    usort($sueltas, fn($x, $y) => $x['ts'] <=> $y['ts']);
    usort($visitas, fn($x, $y) => $y['ts'] <=> $x['ts']);
    foreach ($sueltas as $n => $r) {
      foreach ($visitas as $k => $v) {
        // Un día de holgura: el reporte puede llevar la hora en UTC o escribirse durante la cita.
        if ($v['ts'] === null || $r['ts'] < $v['ts'] - 86400 || $r['ts'] > $v['ts'] + self::DIAS_REPORTE * 86400 || in_array($r['codigo'], $v['mostrados'])) continue;
        $visitas[$k]['mostrados'][] = $r['codigo'];
        $visitas[$k]['hecha'] = true;
        unset($sueltas[$n]);
        break;
      }
    }
    foreach ($visitas as $v) {
      $dice = array_map('strval', array_values(array_unique($v['mostrados'])));
      $quienes = $dice ?: array_map('strval', array_values(array_unique($v['candidatos'])));
      foreach ($quienes as $c) $out[$c]['visitas'][] = ['ts' => $v['ts'], 'id' => $v['id'], 'tarea' => $v['tarea'], 'hecha' => $v['hecha'], 'seguro' => $dice || count($quienes) === 1];
    }
    foreach ($sueltas as $r) $out[$r['codigo']]['visitas'][] = ['ts' => $r['ts'], 'id' => 'his:' . $t['id'] . '|' . date('Y-m-d', $r['ts']), 'tarea' => $t['id'], 'hecha' => true, 'seguro' => true];
    return $out;
  }

  /**
   * Personas distintas: dos registros son de la misma si comparten celular, cliente o, sin ellos, correo.
   * @param array $registros [{claves[], tarea?}]
   * @return array{personas:array<int,array<int,true>>,sin_identificar:int} personas: las tareas de cada una
   */
  public static function personas(array $registros): array
  {
    $padre = [];
    $raiz = function (string $x) use (&$padre) {
      while (($padre[$x] ?? $x) !== $x) $x = $padre[$x];
      return $x;
    };
    $sin = 0;
    foreach ($registros as $r) {
      if (!$r['claves']) { $sin++; continue; }
      foreach ($r['claves'] as $k) {
        $padre[$k] = $padre[$k] ?? $k;
        $padre[$raiz($k)] = $raiz($r['claves'][0]);
      }
    }
    $p = [];
    foreach ($registros as $r) {
      if (!$r['claves']) continue;
      $k = $raiz($r['claves'][0]);
      $p[$k] = $p[$k] ?? [];
      if (!empty($r['tarea'])) $p[$k][(int) $r['tarea']] = true;
    }
    return ['personas' => array_values($p), 'sin_identificar' => $sin];
  }

  /** Con qué se reconoce a alguien: celular y cliente; el correo solo si no hay nada más. */
  public static function claves(?string ...$datos): array
  {
    [$cel, $wsp, $cliente, $correo] = array_pad($datos, 4, null);
    $out = [];
    foreach ([$cel, $wsp] as $c) {
      $d = preg_replace('/\D+/', '', (string) $c);
      if (strlen($d) >= 7) $out['tel:' . substr($d, -10)] = true;
    }
    if (ctype_digit(trim((string) $cliente)) && (int) $cliente > 0) $out['cli:' . (int) $cliente] = true;
    $correo = strtolower(trim((string) $correo));
    if (!$out && filter_var($correo, FILTER_VALIDATE_EMAIL)) $out['mail:' . $correo] = true;
    return array_keys($out);
  }

  /**
   * Las cifras de un inmueble entre $a y $b.
   * @param array $e {interesados, llamadas, casos, cotizaciones, visitas, toques}
   * @param array $fiable cifra => desde cuándo se mide (unix o null)
   */
  public static function cifras(array $e, int $a, int $b, array $fiable = []): array
  {
    $en = fn(string $k) => array_values(array_filter($e[$k] ?? [], fn($x) => $x['ts'] !== null && $x['ts'] >= $a && $x['ts'] <= $b));
    $dia = fn($ts) => $ts !== null ? date('Y-m-d', $ts) : null;
    $calidad = [];
    // Un número completo, o null con lo que se vio y por qué no se puede asegurar.
    $dar = function (string $k, int $n, int $dudas, ?string $motivo, array $mas = []) use (&$calidad, $fiable, $dia) {
      $base = ['estado' => $motivo === null ? 'completo' : 'parcial', 'fiable_desde' => $dia($fiable[$k] ?? null), 'sin_resolver' => $dudas];
      $calidad[$k] = $base + ($motivo === null ? [] : ['motivo' => $motivo, 'observadas' => $n]) + $mas;
      return $motivo === null ? $n : null;
    };

    $llamadas = $en('llamadas');
    $interes = array_merge($en('interesados'), $llamadas);
    $p = self::personas($interes);
    $leads = $dar('leads', count($p['personas']), $p['sin_identificar'], $p['sin_identificar'] ? 'Hay registros sin celular, cliente ni correo: no se sabe si son otra persona' : null, ['sin_identificar' => $p['sin_identificar']]);

    // La misma propuesta corregida o reenviada cuenta una vez, en su primer envío.
    $propuestas = [];
    foreach ($e['cotizaciones'] ?? [] as $c) if ($c['salio'] !== false && $c['ts'] !== null) $propuestas[$c['tarea']][] = $c;
    $enviadas = $dudas = 0;
    foreach ($propuestas as $lista) {
      $si = array_column(array_filter($lista, fn($c) => $c['salio'] === true), 'ts');
      if ($si) { if (min($si) >= $a && min($si) <= $b) $enviadas++; }
      elseif (array_filter($lista, fn($c) => $c['ts'] >= $a && $c['ts'] <= $b)) $dudas++;
    }
    $cotizaciones = $dar('cotizaciones', $enviadas, $dudas, $dudas ? 'Hay cotizaciones sin prueba de que salieran' : null);

    $hechas = $porConfirmar = $sinInmueble = [];
    foreach ($en('visitas') as $v) {
      if (!$v['hecha']) $porConfirmar[$v['id']] = true;
      elseif (!$v['seguro']) $sinInmueble[$v['id']] = true;
      else $hechas[$v['id']] = true;
    }
    $motivo = implode('. ', array_filter([$sinInmueble ? 'Hay visitas de una tarea con varios inmuebles que no dicen cuál se mostró' : null, $porConfirmar ? 'Hay citas que pasaron sin marcar si se hicieron' : null]));
    $visitas = $dar('visitas', count($hechas), count($sinInmueble) + count($porConfirmar), $motivo ?: null);

    // Los contactos hechos por fuera del panel no dejan rastro: solo hay certeza si cada interesado tiene al menos uno.
    $t = $en('toques');
    $gestion = $enviadas + $dudas + count($hechas) + count($sinInmueble) > 0;
    $seguros = array_unique(array_column(array_filter($t, fn($x) => $x['seguro']), 'id'));
    $dudosos = array_unique(array_column(array_filter($t, fn($x) => !$x['seguro']), 'id'));
    $conToque = array_fill_keys(array_column($t, 'tarea'), true);
    $faltan = count(array_filter($p['personas'], fn($tareas) => !array_intersect_key($tareas, $conToque))) + $p['sin_identificar'];
    $antes = ($interes || $gestion) && ($fiable['toques'] ?? null) !== null && $a < $fiable['toques'];
    $motivo = implode('. ', array_filter([$faltan ? 'Hay interesados sin un contacto con respuesta registrado; pudo hacerse por fuera del panel' : null,
      !$faltan && !$t && $gestion ? 'Se cotizó o se mostró y no hay un contacto con respuesta registrado; pudo hacerse por fuera del panel' : null,
      $dudosos ? 'Hay contactos de una tarea con varios inmuebles' : null, $antes ? 'El registro de contactos empezó después del inicio del período' : null]));
    $toques = $dar('toques', count($seguros), count($dudosos), $motivo ?: null, ['interesados_sin_contacto' => $faltan]);

    $casos = $en('casos');
    $calidad['llamadas'] = ['estado' => 'completo', 'fiable_desde' => $dia($fiable['leads'] ?? null), 'sin_resolver' => 0];
    return ['leads' => $leads, 'toques' => $toques, 'cotizaciones' => $cotizaciones, 'visitas' => $visitas, 'llamadas' => count($llamadas),
      'casos' => count($casos), 'postergados' => count(array_filter($casos, fn($c) => $c['postergada'])), 'calidad' => $calidad];
  }

  /** El id del corte: el mismo mientras no cambie ningún dato. */
  public static function idCorte(string $fecha, array $inmuebles): string
  {
    // Lo que cambia solo con el paso del día no cuenta como un corte distinto dentro del mismo día.
    return 'corte-' . str_replace('-', '', substr($fecha, 0, 10)) . '-' . substr(hash('sha256', json_encode($inmuebles, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 10);
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /**
   * Hechos de cada inmueble con actividad entre $desde y $hasta, y desde cuándo se mide cada cifra.
   * @param array|null $codigos Solo esos inmuebles: lee únicamente las tareas que los tocaron (null = todos)
   * @return array{inmuebles:array<string,array>,fiable:array<string,?int>}
   */
  public static function cargar(mysqli $db, int $desde, int $hasta, ?array $codigos = null): array
  {
    $p = DB_PREFIX;
    $ts = fn($r) => DemandaArriendo::ts($r['fecha'] ?? null) ?? DemandaArriendo::ts($r['cct_created'] ?? null);
    // Un margen de dos días: cct_created va en UTC y fecha en la hora del panel.
    $d1 = date('Y-m-d H:i:s', $desde - 2 * 86400);
    $d2 = date('Y-m-d H:i:s', $hasta + 2 * 86400);
    $propios = self::telefonosPropios($db);
    $out = [];
    $solo = $codigos !== null ? array_fill_keys(array_map('strval', $codigos), true) : null;
    $en = $solo !== null ? "('" . implode("','", array_map([$db, 'real_escape_string'], array_map('strval', array_keys($solo)))) . "')" : '';
    if ($solo === []) return ['inmuebles' => [], 'fiable' => self::fiableDesde($db)];

    // Visitas que dicen su inmueble: el reporte con que se cerraron. También anotan así el trayecto y la visita de captación.
    $reportadas = [];
    foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, TRIM(COALESCE(id_ticket, '')) AS tarea, fecha, cct_created, LEFT(COALESCE(observacion, ''), 120) AS obs
      FROM {$p}jet_cct_historial_del_inmueble WHERE tipo_reporte = 'Visita' AND cct_created BETWEEN '{$d1}' AND '{$d2}'") as $r) {
      $t = $ts($r);
      if ($t === null || !ctype_digit($r['codigo']) || (int) $r['codigo'] === 0 || preg_match('/transporte|captaci[oó]n/iu', $r['obs'])) continue;
      if ($solo !== null && !isset($solo[$r['codigo']])) continue;
      if (ctype_digit($r['tarea']) && (int) $r['tarea'] > 0) $reportadas[(int) $r['tarea']][] = ['ts' => $t, 'codigo' => $r['codigo']];
      else $out[$r['codigo']]['visitas'][] = ['ts' => $t, 'id' => 'his:' . date('Y-m-d', $t), 'hecha' => true, 'seguro' => true];
    }

    // Tareas de clientes con algo en el período: creadas, movidas, cotizadas o con cita.
    $ids = [];
    $num = fn($v) => ctype_digit(trim((string) $v)) && (int) $v > 0;
    if ($solo !== null) $ids = self::tareasDe($db, $solo, $en, $d1, $d2);
    else foreach (self::q($db, "SELECT _ID AS id FROM {$p}jet_cct_tickets WHERE UPPER(TRIM(COALESCE(tema_ayuda, ''))) IN " . self::TEMAS . " AND (cct_created BETWEEN '{$d1}' AND '{$d2}' OR cct_modified >= '{$d1}')") as $r) $ids[(int) $r['id']] = true;
    if ($solo === null) foreach (self::q($db, "SELECT DISTINCT TRIM(id_ticket) AS id FROM {$p}jet_cct_cotizacion_inmuebles WHERE cct_created BETWEEN '{$d1}' AND '{$d2}'") as $r) if ($num($r['id'])) $ids[(int) $r['id']] = true;
    if ($solo === null && self::existe($db, 'calendario_actividades')) {
      foreach (self::q($db, "SELECT DISTINCT id_ticket AS id FROM calendario_actividades WHERE id_ticket > 0 AND fecha_inicio BETWEEN '{$d1}' AND '{$d2}'") as $r) $ids[(int) $r['id']] = true;
    }
    $ids += $reportadas;
    foreach (DemandaArriendo::cronologiasDe($db, array_keys($ids)) as $id => $x) {
      $t = $x['ticket'];
      if ($t === null || !in_array(DemandaArriendo::clave((string) $t['tema_ayuda']), ['arriendo', 'venta'], true)) continue;
      $claves = self::claves($t['celular_solicitante'] ?? null, $t['celular_wsp'] ?? null, $t['id_cliente'] ?? null, $t['correo_solicitante'] ?? null);
      $codigo = trim((string) ($t['id_inmueble'] ?? ''));
      $codigo = $num($codigo) ? $codigo : '';
      $com = DemandaArriendo::clave((string) ($t['estado_comercial'] ?? ''));
      $mensajes = [];
      foreach ($x['historial'] as $h) if ($num($h['id_cotizacion_comercial'] ?? '')) $mensajes[(int) $h['id_cotizacion_comercial']] = true;
      $eventos = array_filter($x['eventos'], fn($e) => !isset($x['trayectos'][(int) (((array) $e['detalle'])['cita'] ?? 0)]));
      $hechos = self::deTarea(['id' => $id, 'codigo' => $codigo, 'ts' => $ts($t), 'claves' => $claves, 'postergada' => $com === 'postergado',
        'interesado' => !in_array($com, self::NO_SON_CLIENTES, true) && !array_intersect($claves, $propios)], $eventos, $mensajes, $reportadas[$id] ?? []);
      foreach ($hechos as $c => $listas) foreach ($listas as $k => $filas) foreach ($filas as $f) if ($solo === null || isset($solo[(string) $c])) $out[(string) $c][$k][] = $f;
    }

    // Registros de llamada de clientes. Uno que viene de un portal o de WhatsApp también queda aquí.
    foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, TRIM(COALESCE(id_ticket, '')) AS tarea, fecha, cct_created, celular, celular_wsp, id_cliente, email
      FROM {$p}jet_cct_cct_llamadas WHERE UPPER(TRIM(COALESCE(tema_ayuda, ''))) IN " . self::TEMAS . " AND TRIM(COALESCE(id_inmueble, '')) NOT IN ('', '0')" . ($solo !== null ? " AND TRIM(CAST(id_inmueble AS CHAR)) IN {$en}" : '') . " AND cct_created BETWEEN '{$d1}' AND '{$d2}'") as $r) {
      $claves = self::claves($r['celular'], $r['celular_wsp'], $r['id_cliente'], $r['email']);
      if (array_intersect($claves, $propios)) continue;
      $out[$r['codigo']]['llamadas'][] = ['ts' => $ts($r), 'claves' => $claves, 'tarea' => $num($r['tarea']) ? (int) $r['tarea'] : null];
    }
    return ['inmuebles' => $out, 'fiable' => self::fiableDesde($db)];
  }

  /** Tareas que consultaron, cotizaron o agendaron alguno de esos inmuebles. */
  private static function tareasDe(mysqli $db, array $solo, string $en, string $d1, string $d2): array
  {
    $p = DB_PREFIX;
    $ids = [];
    foreach (self::q($db, "SELECT _ID AS id FROM {$p}jet_cct_tickets WHERE TRIM(CAST(id_inmueble AS CHAR)) IN {$en}") as $r) $ids[(int) $r['id']] = true;
    foreach (self::q($db, "SELECT id_ticket AS id, inmuebles FROM {$p}jet_cct_cotizacion_inmuebles WHERE cct_created BETWEEN '{$d1}' AND '{$d2}'") as $r) {
      if ((int) $r['id'] > 0) foreach (DemandaArriendo::inmueblesCotizacion($r['inmuebles']) as $c) if (isset($solo[$c])) $ids[(int) $r['id']] = true;
    }
    if (self::existe($db, 'calendario_actividades')) {
      foreach (self::q($db, "SELECT id_ticket AS id, meta_json FROM calendario_actividades WHERE id_ticket > 0 AND meta_json LIKE '%inmueble%' AND fecha_inicio BETWEEN '{$d1}' AND '{$d2}'") as $r) {
        if (preg_match_all('/\d{3,}/', (string) $r['meta_json'], $m)) foreach ($m[0] as $c) if (isset($solo[$c])) $ids[(int) $r['id']] = true;
      }
    }
    return $ids;
  }

  /** Desde cuándo hay registro de cada cifra. */
  private static function fiableDesde(mysqli $db): array
  {
    $p = DB_PREFIX;
    $uno = function (string $sql) use ($db) { $v = self::q($db, $sql)[0]['f'] ?? null; return DemandaArriendo::ts($v); };
    $min = function (?int ...$v) { $v = array_filter($v, fn($x) => $x !== null && $x > 0); return $v ? min($v) : null; };
    return [
      'leads' => $uno("SELECT MIN(cct_created) AS f FROM {$p}jet_cct_cct_llamadas WHERE cct_created > '2000-01-01'"),
      'cotizaciones' => $uno("SELECT MIN(cct_created) AS f FROM {$p}jet_cct_cotizacion_inmuebles WHERE cct_created > '2000-01-01'"),
      'visitas' => $min($uno("SELECT MIN(cct_created) AS f FROM {$p}jet_cct_historial_del_inmueble WHERE tipo_reporte = 'Visita' AND cct_created > '2000-01-01'"),
        self::existe($db, 'calendario_actividades') ? $uno("SELECT MIN(fecha_inicio) AS f FROM calendario_actividades WHERE fecha_inicio > '2000-01-01'") : null),
      // Registrar gestión en la tarea: antes, un contacto por teléfono o WhatsApp no quedaba en ninguna parte.
      'toques' => self::existe($db, "{$p}jet_cct_notas_ticket") ? $uno("SELECT MIN(cct_created) AS f FROM {$p}jet_cct_notas_ticket WHERE observacion LIKE 'Gestión registrada: %'") : null,
    ];
  }

  /** Celulares del equipo: una consulta desde ellos es interna o de prueba. */
  private static function telefonosPropios(mysqli $db): array
  {
    $out = [];
    foreach (self::q($db, 'SELECT celular FROM ' . DB_PREFIX . "jet_cct_funcionarios WHERE TRIM(COALESCE(celular, '')) <> ''") as $r) foreach (self::claves($r['celular']) as $k) $out[] = $k;
    return array_values(array_unique($out));
  }

  /** Consultor/a de hoy: id_empleado => {id, nombre, vigente}. */
  public static function consultores(mysqli $db): array
  {
    $out = [];
    foreach (self::q($db, 'SELECT TRIM(id_empleado) AS id, nombre, activo FROM ' . DB_PREFIX . "jet_cct_funcionarios WHERE TRIM(COALESCE(id_empleado, '')) NOT IN ('', '0') ORDER BY activo = 'Si'") as $r) {
      $out[$r['id']] = ['id' => $r['id'], 'nombre' => trim((string) $r['nombre']), 'vigente' => DemandaArriendo::clave((string) $r['activo']) === 'si'];
    }
    return $out;
  }

  /** El ciclo de cada inmueble al corte: el id_ciclo de reportes/captaciones/eventos. */
  public static function ciclos(mysqli $db, int $corte): array
  {
    require_once __DIR__ . '/CaptacionesEventos.php';
    $out = [];
    foreach (CaptacionesEventos::cargar($db) as $codigo => $i) {
      foreach (CaptacionesEventos::deInmueble($i) as $e) if ($e['ts'] === null || $e['ts'] <= $corte) $out[(string) $codigo] = $e['id_ciclo'];
    }
    return $out;
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando las cifras del informe al propietario', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }
}
