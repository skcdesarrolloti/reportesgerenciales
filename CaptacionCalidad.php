<?php
// CaptacionCalidad.php - Con qué calidad entró cada captación nueva y cómo pasó las validaciones antes de publicarse (SKC 3.1.6).
// Solo lectura.
//
//   GET reportes/captaciones/calidad
//   al_evento.calidad_inicial de reportes/captaciones/eventos
//
// El panel comercial guarda la foto del inmueble al publicarlo por primera vez (wp_scm_captation_entries) y lo que evaluó cada área
// (wp_scm_captation_quality): las dos solo agregan filas y vale la última (src/Commercial/Quality/CaptationQuality.php). Los criterios
// están en captacion_calidad.json, copia igual de resources/captaciones/calidad.json. Un cambio de reglas, de columnas o de valores va
// en los dos. Las validaciones salen de wp_scm_property_checks, wp_scm_property_price_reviews y wp_scm_price_exceptions.
//
// Lo que no se guardó ese día no se reconstruye con la ficha de hoy: sale sin_registro y el mes queda sin resultado, nunca en cero.
// docs/calidad-de-la-captacion.md

require_once __DIR__ . '/CaptacionesEventos.php';

class CaptacionCalidad
{
  const VERSION = 1;
  const LIMITE = 500;
  const ENTRADAS = 'scm_captation_entries';
  const EVALUACIONES = 'scm_captation_quality';
  const VALIDACIONES = 'scm_property_checks';
  const REVISIONES = 'scm_property_price_reviews';
  const EXCEPCIONES = 'scm_price_exceptions';
  const CAMBIOS = 'scm_property_changes';
  /** Datos de la ficha que se informan al corregirlos: sin textos, direcciones ni personas. */
  const CAMPOS = ['precio_arriendo', 'precio_venta', 'precio_admin', 'area_construida', 'area_privada', 'area_terreno', 'barrio', 'tipo_inmueble', 'tipo_negocio', 'destinacion', 'estrato', 'habitaciones', 'banos', 'parqueadero', 'amoblado'];
  /** La foto se toma al publicar: con esto alcanza para saber de qué publicación es. */
  const MARGEN = 86400;

  // ======================================================================
  //  Reglas (sin base de datos; tests/CaptacionCalidadTest.php)
  // ======================================================================

  public static function reglas(): array
  {
    static $r = null;
    if ($r === null) $r = json_decode(file_get_contents(__DIR__ . '/captacion_calidad.json'), true);
    return $r;
  }

  /** $resultados: criterio => si | no | pendiente. Un pendiente no deja aprobar aunque los demás sumen el mínimo. */
  public static function puntaje(array $resultados): array
  {
    $puntos = 0;
    $pendientes = [];
    foreach (self::reglas()['criterios'] as $k => $c) {
      $v = $resultados[$k] ?? 'pendiente';
      if ($v === 'si') $puntos += $c['puntos'];
      elseif ($v !== 'no') $pendientes[] = $k;
    }
    return ['puntos' => $puntos, 'pendientes' => $pendientes, 'aprobada' => !$pendientes && $puntos >= self::reglas()['minimo']];
  }

  /** Lo evaluado de una operación. $filas: criterio => su última fila. Sin el texto ni el archivo: el soporte se pide por id_evidencia. */
  public static function deOperacion(array $filas): array
  {
    $criterios = [];
    foreach (self::reglas()['criterios'] as $k => $c) {
      $f = $filas[$k] ?? null;
      $estado = $f !== null && in_array($f['resultado'], ['si', 'no'], true) ? $f['resultado'] : 'pendiente';
      $criterios[$k] = ['estado' => $estado, 'puntos' => $estado === 'si' ? $c['puntos'] : ($estado === 'no' ? 0 : null), 'puntos_maximos' => $c['puntos'], 'area' => $c['area'],
        'evaluador' => $f !== null ? ((string) $f['id_empleado'] ?: null) : null, 'fecha' => $f !== null ? DemandaArriendo::iso((int) $f['fecha']) : null,
        'id_evidencia' => $f !== null ? (int) $f['id'] : null, 'con_soporte' => $f !== null && trim((string) $f['soporte']) !== '', 'version_criterios' => $f !== null ? (int) $f['version'] : null];
    }
    return self::puntaje(array_map(fn($c) => $c['estado'], $criterios)) + ['criterios' => $criterios];
  }

  /** La foto de un ciclo: la que se guardó al publicarlo por primera vez. */
  public static function entradaDe(array $entradas, ?int $publicada): ?array
  {
    if ($publicada === null) return null;
    foreach ($entradas as $e) if (abs((int) $e['fecha'] - $publicada) <= self::MARGEN) return $e;
    return null;
  }

  /**
   * Las captaciones de un inmueble, una por ciclo. $eventos: CaptacionesEventos::deInmueble. Entran las nuevas que se publicaron;
   * las demás salen con su causa, para que la base se pueda conciliar.
   */
  public static function casos(array $i, array $eventos, array $entradas, array $evaluaciones): array
  {
    $out = [];
    foreach ($eventos as $e) {
      if ($e['tipo'] !== 'captada') continue;
      $pub = null;
      $anulada = false;
      foreach ($eventos as $x) {
        if ($x['id_ciclo'] === $e['id_ciclo'] && $pub === null && in_array($x['tipo'], ['publicada', 'reactivada'], true)) $pub = $x['ts'];
        if ($x['tipo'] === 'anulada') $anulada = true;
      }
      $causa = $e['condicion'] !== 'nuevo' ? 'recaptacion' : ($pub === null ? ($anulada ? 'anulada' : 'sin_publicar') : ($e['ts'] === null ? 'sin_fecha' : null));
      $foto = $causa === null ? self::entradaDe($entradas, $pub) : null;
      $lineas = $foto !== null ? explode(',', (string) $foto['operaciones']) : (['arriendo' => ['arriendo'], 'venta' => ['venta'], 'mixta' => ['arriendo', 'venta']][$i['modalidad'] ?? ''] ?? []);
      $caso = ['ref' => $i['ref'], 'id_ciclo' => $e['id_ciclo'], 'id_captacion' => $e['id_captacion'], 'id_evento' => $e['id_evento'], 'ts' => $e['ts'], 'publicada' => $pub, 'excluida' => $causa,
        'id_entrada' => $foto !== null ? (int) $foto['id'] : null, 'captador' => $foto !== null ? ((string) $foto['id_consultor'] ?: null) : ($i['responsable'] ?? null), 'editor' => $foto !== null ? ((string) $foto['id_editor'] ?: null) : null, 'operaciones' => []];
      foreach ($lineas as $l) $caso['operaciones'][$l] = $foto !== null ? ['registro' => 'completo'] + self::deOperacion($evaluaciones[(int) $foto['id']][$l] ?? []) : ['registro' => 'sin_registro'] + self::deOperacion([]);
      $out[] = $caso;
    }
    return $out;
  }

  /**
   * El indicador: aprobadas ÷ captaciones nuevas válidas, por mes de captación, por línea y en conjunto (una mixta cuenta una vez y
   * aprueba solo si aprueban las dos). Los pendientes siguen en la base. Si de alguna no se guardó cómo entró, el mes no tiene resultado.
   */
  public static function resumen(array $casos): array
  {
    $cero = ['validas' => 0, 'sin_registro' => 0, 'evaluadas' => 0, 'aprobadas' => 0, 'evaluadas_captacion' => 0, 'evaluadas_mercadeo' => 0];
    $meses = [];
    $excluidas = [];
    $areas = [];
    foreach (self::reglas()['criterios'] as $k => $c) $areas[$c['area']][] = $k;
    foreach ($casos as $c) {
      if ($c['excluida'] !== null) { $excluidas[$c['excluida']] = ($excluidas[$c['excluida']] ?? 0) + 1; continue; }
      $mes = (new DateTimeImmutable('@' . $c['ts']))->setTimezone(new DateTimeZone(OfertaCobertura::ZONA))->format('Y-m');
      $meses[$mes] = $meses[$mes] ?? ['arriendo' => $cero, 'venta' => $cero, 'conjunto' => $cero];
      $todas = ['registro' => true, 'evaluadas' => true, 'aprobadas' => true, 'evaluadas_captacion' => true, 'evaluadas_mercadeo' => true];
      foreach ($c['operaciones'] as $l => $o) {
        $si = ['registro' => $o['registro'] === 'completo', 'evaluadas' => !$o['pendientes'], 'aprobadas' => $o['aprobada'], 'evaluadas_captacion' => !array_intersect($areas['captacion'], $o['pendientes']), 'evaluadas_mercadeo' => !array_intersect($areas['mercadeo'], $o['pendientes'])];
        self::sumar($meses[$mes][$l], $si);
        foreach ($si as $k => $v) $todas[$k] = $todas[$k] && $v;
      }
      if ($c['operaciones']) self::sumar($meses[$mes]['conjunto'], $todas);
    }
    ksort($meses);
    ksort($excluidas);
    $total = ['arriendo' => $cero, 'venta' => $cero, 'conjunto' => $cero];
    foreach ($meses as $m) foreach ($m as $l => $n) foreach ($n as $k => $v) $total[$l][$k] += $v;
    $cierre = fn(array $m) => array_map([self::class, 'indicador'], $m);
    return ['por_mes' => array_map($cierre, $meses) ?: new stdClass(), 'total' => $cierre($total), 'excluidas' => $excluidas ?: new stdClass()];
  }

  private static function sumar(array &$n, array $si): void
  {
    $n['validas']++;
    if (!$si['registro']) $n['sin_registro']++;
    foreach (['evaluadas', 'aprobadas', 'evaluadas_captacion', 'evaluadas_mercadeo'] as $k) if ($si[$k]) $n[$k]++;
  }

  public static function indicador(array $n): array
  {
    $falta = $n['validas'] === 0 ? 'sin_base' : ($n['sin_registro'] > 0 ? 'sin_registro_de_entrada' : null);
    $pct = fn(int $x) => $falta === null ? round(100 * $x / $n['validas'], 2) : null;
    return $n + ['cumplimiento' => $pct($n['aprobadas']), 'cobertura' => $pct($n['evaluadas']), 'cobertura_captacion' => $pct($n['evaluadas_captacion']), 'cobertura_mercadeo' => $pct($n['evaluadas_mercadeo']), 'motivo_sin_resultado' => $falta];
  }

  /**
   * Cómo pasó las validaciones antes de publicarse por primera vez. $filas: intentos de publicar de ese inmueble; $precios: revisiones de
   * precio con su excepción; $cambios: lo que se corrigió en la ficha. null si el inmueble se publicó sin que se le revisaran los datos.
   */
  public static function validacion(array $filas, array $precios, array $cambios, int $publicada): ?array
  {
    $hasta = $publicada + 60;
    $filas = array_values(array_filter($filas, fn($f) => $f['operacion'] === 'publicar' && (int) $f['fecha'] <= $hasta));
    $precios = array_values(array_filter($precios, fn($p) => $p['creado'] !== null && $p['creado'] <= $hasta));
    if (!$filas && !$precios) return null;
    $intentos = $reglas = [];
    foreach ($filas as $f) {
      $avisos = json_decode((string) $f['avisos'], true) ?: [];
      $dichas = json_decode((string) $f['respuestas'], true) ?: [];
      $intentos[] = ['id' => (int) $f['id'], 'momento' => $f['momento'], 'fecha' => DemandaArriendo::iso((int) $f['fecha']), 'editor' => (string) $f['id_empleado'] ?: null, 'version_reglas' => (int) $f['version'], 'frenado' => (int) $f['bloqueado'] === 1,
        'incidencias' => array_map(fn($a) => ['regla' => (string) ($a['codigo'] ?? ''), 'nivel' => (string) ($a['nivel'] ?? ''), 'campos' => array_values((array) ($a['campos'] ?? [])), 'confirmada' => isset($dichas[$a['codigo'] ?? ''])], $avisos)];
      if ((int) $f['bloqueado'] === 1) foreach ($avisos as $a) $reglas[(string) ($a['codigo'] ?? '')] = ($reglas[(string) ($a['codigo'] ?? '')] ?? 0) + 1;
    }
    $frenos = array_merge(array_map(fn($f) => (int) $f['fecha'], array_filter($filas, fn($f) => (int) $f['bloqueado'] === 1)), array_column($precios, 'creado'));
    $primero = $frenos ? min($frenos) : null;
    return ['primer_intento_correcto' => !$frenos, 'intentos_frenados' => count($frenos), 'horas_hasta_publicar' => $primero !== null ? round(max(0, $publicada - $primero) / 3600, 1) : null, 'reincidencias' => array_keys(array_filter($reglas, fn($n) => $n > 1)),
      'intentos' => $intentos, 'precio' => array_map(fn($p) => array_diff_key($p, ['creado' => 1]) + ['fecha' => DemandaArriendo::iso($p['creado'])], $precios),
      'correcciones' => $primero === null ? [] : array_values(array_map(fn($c) => ['campo' => $c['campo'], 'anterior' => $c['anterior'], 'corregido' => $c['nuevo'], 'editor' => (string) $c['id_empleado'] ?: null, 'fecha' => DemandaArriendo::iso((int) $c['fecha'])],
        array_filter($cambios, fn($c) => in_array($c['campo'], self::CAMPOS, true) && (int) $c['fecha'] >= $primero && (int) $c['fecha'] <= $hasta)))];
  }

  /** Cuántas entraron bien a la primera y qué falla más. Solo las que pasaron por las validaciones. */
  public static function resumenValidacion(array $casos): array
  {
    $con = array_values(array_filter($casos, fn($c) => $c['excluida'] === null && !empty($c['validacion'])));
    $bien = count(array_filter($con, fn($c) => $c['validacion']['primer_intento_correcto']));
    $reglas = [];
    $horas = [];
    foreach ($con as $c) {
      foreach ($c['validacion']['intentos'] as $i) foreach ($i['incidencias'] as $x) $reglas[$x['regla']][$c['id_ciclo']] = true;
      if ($c['validacion']['horas_hasta_publicar'] !== null) $horas[] = $c['validacion']['horas_hasta_publicar'];
    }
    $reglas = array_map('count', $reglas);
    arsort($reglas);
    sort($horas);
    $n = count($horas);
    return ['revisadas' => count($con), 'primer_intento_correcto' => $bien, 'porcentaje' => $con ? round(100 * $bien / count($con), 2) : null, 'con_reincidencia' => count(array_filter($con, fn($c) => (bool) $c['validacion']['reincidencias'])),
      'mediana_horas_hasta_publicar' => $n ? round(($horas[intdiv($n - 1, 2)] + $horas[intdiv($n, 2)]) / 2, 1) : null, 'captaciones_por_regla' => $reglas ?: new stdClass()];
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET reportes/captaciones/calidad */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    $error = function (string $m) { json(['success' => false, 'error' => true, 'message' => $m], 400); };
    $fecha = function (string $k, string $hora, ?int $d) use ($error) {
      $v = trim((string) param($k, ''));
      if ($v === '') return $d;
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $error("{$k}: AAAA-MM-DD.");
      return (new DateTimeImmutable($v . $hora, new DateTimeZone(OfertaCobertura::ZONA)))->getTimestamp();
    };
    $desde = $fecha('desde', ' 00:00:00', (new DateTimeImmutable(self::reglas()['desde'], new DateTimeZone(OfertaCobertura::ZONA)))->getTimestamp());
    $hasta = $fecha('hasta', ' 23:59:59', null);
    $db = db();
    $ids = $alcance['ids'] ?? [];
    $entradas = self::entradas($db);
    $evaluaciones = self::evaluaciones($db);
    $casos = $codigos = [];
    foreach (CaptacionesEventos::cargar($db) as $i) {
      foreach (self::casos($i, CaptacionesEventos::deInmueble($i), $entradas[$i['codigo']] ?? [], $evaluaciones) as $c) {
        if ($c['ts'] !== null && ($c['ts'] < $desde || ($hasta !== null && $c['ts'] > $hasta))) continue;
        if ($ids && !in_array((string) ($c['captador'] ?? 'sin_asignar'), $ids, true)) continue;
        if ($c['ts'] === null && $c['excluida'] !== 'sin_fecha') continue;
        $casos[] = $c;
        $codigos[$c['id_ciclo']] = $i['codigo'];
      }
    }
    $val = self::validaciones($db, array_values(array_unique($codigos)));
    foreach ($casos as &$c) $c['validacion'] = $c['excluida'] === null ? self::validacion($val['intentos'][$codigos[$c['id_ciclo']]] ?? [], $val['precios'][$codigos[$c['id_ciclo']]] ?? [], $val['cambios'][$codigos[$c['id_ciclo']]] ?? [], (int) $c['publicada']) : null;
    unset($c);
    $validas = array_values(array_filter($casos, fn($c) => $c['excluida'] === null));
    usort($validas, fn($a, $b) => [$a['ts'], $a['id_evento']] <=> [$b['ts'], $b['id_evento']]);
    $limite = (int) param('limit', self::LIMITE);
    $pag = CaptacionesEventos::pagina($validas, trim((string) param('cursor', '')), max(1, min(self::LIMITE, $limite ?: self::LIMITE)));
    $primera = null;
    foreach ($entradas as $l) foreach ($l as $e) $primera = $primera === null ? (int) $e['fecha'] : min($primera, (int) $e['fecha']);
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()),
      'filters' => ['desde' => DemandaArriendo::iso($desde), 'hasta' => $hasta !== null ? DemandaArriendo::iso($hasta) : null, 'rol' => $alcance['rol']],
      'criterios' => self::reglas(), 'registro_desde' => $primera !== null ? DemandaArriendo::iso($primera) : null,
      'calidad' => self::resumen($casos), 'validacion_publicacion' => self::resumenValidacion($casos),
      'paginacion' => $pag['paginacion'], 'captaciones' => array_map([self::class, 'salida'], $pag['filas']), 'meta' => self::meta()]);
  }

  public static function salida(array $c): array
  {
    $c['fecha'] = DemandaArriendo::iso((int) $c['ts']);
    $c['fecha_publicacion'] = DemandaArriendo::iso((int) $c['publicada']);
    unset($c['ts'], $c['publicada'], $c['excluida']);
    $c['validacion_publicacion'] = $c['validacion'] ?? null;
    unset($c['validacion']);
    return $c;
  }

  /** calidad_inicial para cada evento captada de esa página: id_evento => operaciones. $eventos: con _inmueble. */
  public static function paraEventos(mysqli $db, array $eventos): array
  {
    $captadas = array_filter($eventos, fn($e) => $e['tipo'] === 'captada');
    if (!$captadas) return [];
    $entradas = self::entradas($db);
    $evaluaciones = self::evaluaciones($db);
    $out = $hechos = [];
    foreach ($captadas as $e) {
      $i = $e['_inmueble'];
      $hechos[$i['codigo']] = $hechos[$i['codigo']] ?? self::casos($i, CaptacionesEventos::deInmueble($i), $entradas[$i['codigo']] ?? [], $evaluaciones);
      foreach ($hechos[$i['codigo']] as $c) if ($c['id_evento'] === $e['id_evento']) $out[$e['id_evento']] = ['aplica' => $c['excluida'] === null, 'motivo' => $c['excluida'], 'id_entrada' => $c['id_entrada'], 'operaciones' => $c['excluida'] === null ? $c['operaciones'] : null];
    }
    return $out;
  }

  public static function meta(): array
  {
    return [
      'base' => 'Captaciones nuevas publicadas, en el mes de su fecha_captacion: la condicion «nuevo» de reportes/captaciones/eventos. No entran recaptaciones, códigos anulados ni las que no se han publicado (excluidas, con su causa).',
      'aprobada' => 'Los cinco criterios evaluados y el mínimo de puntos. Un pendiente sigue en la base y no deja aprobar.',
      'sin_registro' => 'El panel no guardó cómo entró (se publicó antes de que existiera el registro o por fuera del panel). No se reconstruye con la ficha de hoy: el mes sale sin resultado, con su motivo.',
      'evidencia' => 'id_evidencia identifica la evaluación en el panel. El texto y el archivo no salen: pueden tener datos personales.',
      'metas' => 'Las guarda Gestión Financiera; aquí no van.',
      'validacion' => 'Intentos de publicar antes de la primera publicación: datos que no cuadraban (wp_scm_property_checks) y precio fuera del rango. null = se publicó sin esas validaciones, que están en prueba.',
      'editor' => 'Quien hizo ese cambio o ese intento. No es necesariamente quien captó el inmueble (captador).',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function entradas(mysqli $db): array
  {
    $t = DB_PREFIX . self::ENTRADAS;
    $out = [];
    if (CalidadAtencion::existe($db, $t)) foreach (CalidadAtencion::q($db, "SELECT id, codigo, operaciones, id_consultor, id_editor, fecha FROM `{$t}` ORDER BY id") as $f) $out[(string) $f['codigo']][] = $f;
    return $out;
  }

  private static function evaluaciones(mysqli $db): array
  {
    $t = DB_PREFIX . self::EVALUACIONES;
    $out = [];
    if (CalidadAtencion::existe($db, $t)) foreach (CalidadAtencion::q($db, "SELECT id, entrada_id, operacion, criterio, resultado, soporte, version, id_empleado, fecha FROM `{$t}` ORDER BY id") as $f) $out[(int) $f['entrada_id']][(string) $f['operacion']][(string) $f['criterio']] = $f;
    return $out;
  }

  /** @return array{intentos:array,precios:array,cambios:array} por código */
  private static function validaciones(mysqli $db, array $codigos): array
  {
    $p = DB_PREFIX;
    $out = ['intentos' => [], 'precios' => [], 'cambios' => []];
    if (!$codigos) return $out;
    $en = implode(',', array_map(fn($c) => "'" . $db->real_escape_string((string) $c) . "'", $codigos));
    if (CalidadAtencion::existe($db, $p . self::VALIDACIONES)) foreach (CalidadAtencion::q($db, "SELECT * FROM `{$p}" . self::VALIDACIONES . "` WHERE codigo IN ({$en}) ORDER BY id") as $f) $out['intentos'][(string) $f['codigo']][] = $f;
    if (CalidadAtencion::existe($db, $p . self::CAMBIOS)) foreach (CalidadAtencion::q($db, "SELECT codigo, campo, anterior, nuevo, id_empleado, fecha FROM `{$p}" . self::CAMBIOS . "` WHERE codigo IN ({$en}) ORDER BY id") as $f) $out['cambios'][(string) $f['codigo']][] = $f;
    $exc = [];
    if (CalidadAtencion::existe($db, $p . self::EXCEPCIONES)) foreach (CalidadAtencion::q($db, "SELECT id, revision_id, accion, vigente_hasta, id_empleado, fecha FROM `{$p}" . self::EXCEPCIONES . "` WHERE codigo IN ({$en}) ORDER BY id") as $f) $exc[(int) $f['revision_id']][] = $f;
    if (CalidadAtencion::existe($db, $p . self::REVISIONES)) {
      foreach (CalidadAtencion::q($db, "SELECT id, codigo, variacion, estado, intentos, creado, revisado_por, datos FROM `{$p}" . self::REVISIONES . "` WHERE codigo IN ({$en}) ORDER BY id") as $f) {
        $out['precios'][(string) $f['codigo']][] = self::revision($f, $exc[(int) $f['id']] ?? []);
      }
    }
    return $out;
  }

  /** Una revisión de precio, sin los inmuebles con que se comparó. */
  public static function revision(array $f, array $excepciones): array
  {
    $d = json_decode((string) $f['datos'], true) ?: [];
    $ultima = $excepciones ? end($excepciones) : null;
    return ['id_revision' => (int) $f['id'], 'creado' => DemandaArriendo::ts((string) $f['creado']), 'estado' => (string) $f['estado'], 'intentos' => (int) $f['intentos'], 'revisor' => (string) $f['revisado_por'] ?: null,
      'area_m2' => isset($d['area']) ? (float) $d['area'] : null, 'base_area' => $d['area_label'] ?? null, 'limite' => isset($d['limit']) ? (float) $d['limit'] : null,
      'por_operacion' => array_map(fn($m) => ['operacion' => mb_strtolower((string) $m['modo'], 'UTF-8'), 'precio' => (float) $m['precio'], 'valor_m2' => round((float) $m['m2'], 2), 'variacion' => !empty($m['enough']) ? (float) $m['variation'] : null, 'fuera' => !empty($m['atypical']),
        'referencia_m2' => !empty($m['enough']) ? (float) ($m['stats']['mean'] ?? 0) : null, 'muestra' => (int) ($m['stats']['n'] ?? 0), 'por_ruta' => strpos((string) ($m['scope'] ?? ''), 'la ruta ') === 0], $d['modes'] ?? []),
      'excepcion' => $ultima !== null ? ['id_evidencia' => (int) $excepciones[0]['id'], 'estado' => (string) $ultima['accion'], 'decidio' => $ultima['accion'] !== 'solicitud' ? (string) $ultima['id_empleado'] : null, 'vigente_hasta' => (int) $ultima['vigente_hasta'] > 0 ? DemandaArriendo::iso((int) $ultima['vigente_hasta']) : null] : null];
  }
}
