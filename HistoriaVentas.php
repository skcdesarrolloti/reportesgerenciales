<?php
// HistoriaVentas.php - Qué se hizo con cada inmueble de venta antes de que lo vendiera otro o se retirara (SKC 3.2.2B). Solo lectura.
//
//   GET reportes/ventas/historia?year=&month_from=&month_to=&clase=&ref=&incluir_eventos=
//
// Junta lo que ya se guarda, sin otra cuenta: el caso (VentasConciliadas), su publicación (CaptacionesEventos), las cifras del
// informe al propietario (CifrasPropietario) desde que empezó esa publicación y desde el 1 de enero, quién lo tuvo, dónde se vio y,
// con incluir_eventos=1, cada gestión de la cotización a la visita. Solo gerencia.
//
// Un cero solo es cero si había registro desde antes: si el registro empezó después o quedó algo sin resolver, sale lo observado como
// mínimo y por qué. Que no haya registro no prueba que no se haya hecho. docs/historia-antes-del-retiro.md

require_once __DIR__ . '/NegociosCerrados.php';
require_once __DIR__ . '/PromocionInmueble.php';

class HistoriaVentas
{
  const VERSION = 1;
  const LIMITE = 200;
  const CLASES = ['externa', 'pendiente', 'no_vendido', 'anulada'];
  const GRUPOS = ['sin_actividad', 'solo_interes', 'cotizacion_sin_visita', 'con_visita'];
  /** Sin saber cuándo empezó la publicación, se mira desde el 1 de enero de tres años antes, como Gestión Financiera. */
  const ANIOS_ATRAS = 3;
  const DESPUES = 90;
  const METRICAS = ['leads', 'cotizaciones', 'visitas', 'toques'];
  const EVENTOS = ['tarea_creada', 'cotizacion_enviada', 'respuesta_efectiva', 'intento_humano', 'llamada_saliente', 'cita_creada', 'cita_reprogramada', 'cita_cancelada', 'cita_incumplida', 'visita_realizada', 'oferta_compra', 'venta_confirmada', 'cierre_registrado'];

  // ======================================================================
  //  Reglas (sin base de datos; tests/HistoriaVentasTest.php)
  // ======================================================================

  /** En qué quedó, con lo que se alcanzó a ver: lo observado es un mínimo. */
  public static function grupo(array $cifras): string
  {
    $n = fn(string $k) => $cifras[$k] ?? ($cifras['calidad'][$k]['observadas'] ?? 0);
    return $n('visitas') > 0 ? 'con_visita' : ($n('cotizaciones') > 0 ? 'cotizacion_sin_visita' : ($n('leads') > 0 ? 'solo_interes' : 'sin_actividad'));
  }

  /**
   * Cada cifra con lo que se puede asegurar. completo: el número es ese (un cero es cero). parcial: hubo por lo menos «observado».
   * sin_registro: esa cifra no se guardaba en todo el período.
   */
  public static function metricas(array $cifras, array $fiable, int $a, int $b): array
  {
    $out = [];
    foreach (self::METRICAS as $k) {
      $desde = $fiable[$k] ?? null;
      $q = $cifras['calidad'][$k] ?? [];
      $visto = $cifras[$k] ?? ($q['observadas'] ?? 0);
      if ($desde === null || $desde > $b) { $out[$k] = ['estado' => 'sin_registro', 'valor' => null, 'observado' => $visto ?: null, 'fiable_desde' => $desde !== null ? date('Y-m-d', $desde) : null, 'razon' => 'Todavía no se guardaba']; continue; }
      $razon = implode('. ', array_filter([$desde > $a ? 'El registro empezó después que la publicación' : null, $q['motivo'] ?? null]));
      $out[$k] = ['estado' => $razon === '' ? 'completo' : 'parcial', 'valor' => $razon === '' ? $visto : null, 'observado' => $visto, 'fiable_desde' => date('Y-m-d', $desde), 'razon' => $razon ?: null];
    }
    return $out;
  }

  /**
   * Quién lo tuvo, por tramos. Un traslado dice a quién pasó, no de quién: antes del primero no se sabe. Si al retirarlo lo tenía otra
   * persona y no hay un traslado que lo explique, queda dicho. Nunca se completa con quien lo tiene hoy.
   * @param array $h {captador: ?string, traslados: [{ts, id_empleado, nombre}], retiro: ?{ts, id_empleado}}
   */
  public static function responsables(array $h, ?int $inicio, int $fin, array $vigentes): array
  {
    $iso = fn(?int $x) => $x !== null ? DemandaArriendo::iso($x) : null;
    $tramo = fn(?string $id, ?int $d, ?int $z, string $origen, ?string $nota = null) => ['id_empleado' => $id, 'rol' => 'consultor', 'desde' => $iso($d), 'hasta' => $iso($z), 'origen' => $origen,
      'vigente_hoy' => $id === null ? null : ($vigentes[$id] ?? null), 'nota' => $nota];
    $tr = array_values(array_filter($h['traslados'] ?? [], fn($x) => $x['ts'] <= $fin));
    usort($tr, fn($x, $y) => $x['ts'] <=> $y['ts']);
    $retiro = $h['retiro']['id_empleado'] ?? null;
    if (!$tr) return $retiro !== null ? [$tramo($retiro, null, $fin, 'registro_del_retiro', 'No hay traslados registrados: no se sabe desde cuándo lo tenía')] : [];
    $out = [$tramo(null, $inicio, $tr[0]['ts'], 'sin_registro', 'El traslado no dice quién lo tenía antes')];
    foreach ($tr as $n => $x) $out[] = $tramo($x['id_empleado'], $x['ts'], $tr[$n + 1]['ts'] ?? $fin, 'traslado', $x['id_empleado'] === null ? 'El nombre del traslado no corresponde a un funcionario' : null);
    $ultimo = $out[count($out) - 1];
    if ($retiro !== null && $ultimo['id_empleado'] !== $retiro) {
      $out[count($out) - 1]['hasta'] = null;
      $out[] = $tramo($retiro, null, $fin, 'registro_del_retiro', 'Al retirarlo lo tenía otra persona y no hay un traslado que lo explique');
    }
    // Lo que terminó antes de esta publicación no es de este ciclo.
    return array_values(array_filter($out, fn($x) => $inicio === null || $x['hasta'] === null || $x['hasta'] >= $iso($inicio)));
  }

  /** Días en que se vio en algún portal: dos portales el mismo día son un día. $tramos: [{desde, hasta|null}] */
  public static function diasVisibles(array $tramos, int $a, int $b): int
  {
    $dias = [];
    foreach ($tramos as $x) for ($d = max($a, $x['desde']), $f = min($b, $x['hasta'] ?? $b); $d <= $f; $d += 86400) $dias[date('Y-m-d', $d)] = true;
    return count($dias);
  }

  /** Un evento de una tarea, sin textos ni personas. $codigo: el inmueble del caso; $pedido: el que consultó ese cliente. */
  public static function evento(array $e, int $tarea, int $busqueda, string $codigo, string $pedido): array
  {
    $d = (array) $e['detalle'];
    $inm = array_map('strval', $d['inmuebles'] ?? []);
    return ['id_evento' => $e['id'], 'tipo' => $e['tipo'], 'fecha' => $e['ts'] !== null ? DemandaArriendo::iso($e['ts']) : null, 'precision' => $e['tipo_hora'] ?? null, 'id_tarea' => $tarea, 'id_busqueda' => $busqueda,
      'gestor' => ($e['actor']['tipo'] ?? '') === 'funcionario' ? ($e['actor']['id_empleado'] ?? null) : null, 'automatico' => (bool) ($e['automatico'] ?? false), 'canal' => $e['canal'] ?? null,
      // Pidió otro inmueble y se le ofreció este: es una alternativa, no un interesado de este anuncio.
      'relacion' => $pedido === $codigo ? 'pidio_este' : ($pedido === '' ? 'sin_inmueble_pedido' : 'alternativa'),
      'refs' => array_map(fn($c) => OfertaCobertura::ref($c), $inm), 'incluye_este' => $inm ? in_array($codigo, $inm, true) : ($pedido === $codigo ? true : null),
      'envio_confirmado' => $d['envio_confirmado'] ?? null, 'cita' => isset($d['cita']) ? (int) $d['cita'] : null, 'inmueble_segun' => $d['inmuebles_fuente'] ?? null];
  }

  /**
   * Las visitas, una sola vez: las que cuentan en las cifras (el calendario o el reporte de la visita) reemplazan a la cita del
   * calendario, que pudo quedar sin marcar. $visitas: las de CifrasPropietario, con id cal:{cita} o his:….
   */
  public static function conVisitas(array $eventos, array $visitas, int $a, int $b, string $codigo): array
  {
    $hechas = [];
    foreach ($visitas as $v) if ($v['hecha'] && $v['ts'] !== null && $v['ts'] >= $a && $v['ts'] <= $b) $hechas[$v['id']] = $v;
    $out = array_values(array_filter($eventos, fn($e) => !(in_array($e['tipo'], ['visita_realizada', 'cita_incumplida'], true) && $e['cita'] !== null && isset($hechas['cal:' . $e['cita']]))));
    $porTarea = array_column($eventos, null, 'id_tarea');
    foreach ($hechas as $id => $v) {
      $t = isset($v['tarea']) ? (int) $v['tarea'] : null;
      $out[] = ['id_evento' => $id . (strpos($id, 'cal:') === 0 ? ':visita' : ''), 'tipo' => 'visita_realizada', 'fecha' => DemandaArriendo::iso($v['ts']), 'precision' => 'inferida', 'id_tarea' => $t, 'id_busqueda' => $porTarea[$t]['id_busqueda'] ?? $t, 'gestor' => null, 'automatico' => false, 'canal' => strpos($id, 'cal:') === 0 ? 'calendario' : 'reporte_de_la_visita',
        'relacion' => $porTarea[$t]['relacion'] ?? null, 'refs' => $v['seguro'] ? [OfertaCobertura::ref($codigo)] : [], 'incluye_este' => $v['seguro'] ? true : null, 'envio_confirmado' => null, 'cita' => strpos($id, 'cal:') === 0 ? (int) substr($id, 4) : null, 'inmueble_segun' => $v['seguro'] ? 'reporte_de_la_visita' : 'varios_posibles', '_ts' => $v['ts']];
    }
    return $out;
  }

  /** Del envío a la visita, contando personas y no mensajes. $eventos: los de evento(). */
  public static function embudo(array $eventos): array
  {
    $t = fn(callable $si) => count(array_unique(array_column(array_filter($eventos, $si), 'id_busqueda')));
    $este = fn($e) => $e['incluye_este'] === true;
    $cot = fn($e) => $e['tipo'] === 'cotizacion_enviada' && $este($e) && $e['envio_confirmado'] !== false;
    return ['busquedas_que_lo_pidieron' => $t(fn($e) => $e['tipo'] === 'tarea_creada' && $e['relacion'] === 'pidio_este'),
      'busquedas_cotizadas' => $t($cot), 'cotizadas_que_lo_pidieron' => $t(fn($e) => $cot($e) && $e['relacion'] === 'pidio_este'), 'cotizadas_como_alternativa' => $t(fn($e) => $cot($e) && $e['relacion'] === 'alternativa'),
      'cotizadas_sin_inmueble_pedido' => $t(fn($e) => $cot($e) && $e['relacion'] === 'sin_inmueble_pedido'), 'envios' => count(array_filter($eventos, $cot)), 'envios_sin_prueba' => count(array_filter($eventos, fn($e) => $cot($e) && $e['envio_confirmado'] === null)),
      'citas' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'cita_creada' && $este($e))), 'citas_canceladas' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'cita_cancelada' && $este($e))),
      'citas_sin_marcar' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'cita_incumplida' && $este($e))), 'visitas' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'visita_realizada' && $este($e))),
      'visitas_sin_saber_cual' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'visita_realizada' && $e['incluye_este'] === null)), 'visitas_a_otro_inmueble' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'visita_realizada' && $e['incluye_este'] === false)), 'ofertas' => count(array_filter($eventos, fn($e) => $e['tipo'] === 'oferta_compra'))];
  }

  /** Por qué se perdió: solo si alguien lo confirmó. Saber quién vendió no dice por qué no lo vendimos. */
  public static function causa(array $caso, ?array $revision): array
  {
    $como = ['propietario' => 'venta_directa', 'otra' => 'venta_de_otra_inmobiliaria'][$caso['vendedor'] ?? ''] ?? ($caso['clase'] === 'no_vendido' ? 'no_se_vendio' : ($caso['clase'] === 'anulada' ? 'venta_anulada' : null));
    return ['como_termino' => $como, 'segun' => $revision !== null ? 'revision_de_comercial' : ($como !== null ? 'motivo_del_retiro' : null), 'fecha' => (int) ($revision['fecha'] ?? 0) > 0 ? DemandaArriendo::iso((int) $revision['fecha']) : null,
      'causa' => null, 'causa_estado' => 'sin_determinar'];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/ventas/historia */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    if (($alcance['rol'] ?? '') !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'La historia de las ventas solo la ve gerencia.'], 403);
    $error = function (string $m) { json(['success' => false, 'error' => true, 'message' => $m], 400); };
    $lista = fn(string $k) => array_values(array_filter(array_map('trim', explode(',', (string) param($k, ''))), fn($x) => $x !== ''));
    $clases = $lista('clase') ?: ['externa'];
    if (array_diff($clases, self::CLASES)) $error('clase: ' . implode(', ', self::CLASES) . '.');
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $m1 = max(1, min(12, (int) param('month_from', 1) ?: 1));
    $m2 = max($m1, min(12, (int) param('month_to', 12) ?: 12));
    $z = new DateTimeZone(OfertaCobertura::ZONA);
    $ini = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $m1), $z))->getTimestamp();
    $fin = min(time(), (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $m2), $z))->modify('+1 month')->getTimestamp() - 1);
    $refs = array_flip($lista('ref'));
    $conEventos = in_array(strtolower((string) param('incluir_eventos', '0')), ['1', 'si', 'true'], true);
    $db = db();
    $casos = array_values(array_filter(VentasConciliadas::casos($db, $ini, $fin), fn($c) => in_array($c['clase'], $clases, true) && $c['codigo'] !== '' && (!$refs || isset($refs[OfertaCobertura::ref($c['codigo'])]))));
    // El mismo inmueble puede salir por su tarea y por su retiro: una ficha por caso, la de la fecha más reciente.
    $porCodigo = [];
    foreach ($casos as $c) $porCodigo[$c['codigo']] = $c;
    $casos = array_values($porCodigo);
    usort($casos, fn($a, $b) => [$a['fecha_ts'], $a['id_caso']] <=> [$b['fecha_ts'], $b['id_caso']]);
    $filas = self::construir($db, $casos, $year, $conEventos);
    $limite = max(1, min(self::LIMITE, (int) param('limit', self::LIMITE) ?: self::LIMITE));
    $desde = max(0, (int) param('cursor', 0));
    $soloVenta = array_values(array_filter($filas, fn($f) => $f['modalidad'] === 'venta'));
    $codigo = OfertaCobertura::puedeVerCodigo();
    $pagina = array_map(function ($f) use ($codigo) { $c = $f['_codigo']; unset($f['_codigo']); return $codigo ? $f + ['codigo_inmueble' => $c] : $f; }, array_slice($filas, $desde, $limite));
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()), 'filters' => ['year' => $year, 'month_from' => $m1, 'month_to' => $m2, 'clase' => $clases, 'ref' => array_keys($refs) ?: null, 'incluir_eventos' => $conEventos, 'rol' => 'gerencia'],
      'resumen' => ['casos' => count($filas), 'solo_venta' => self::resumen($soloVenta), 'todos' => self::resumen($filas)],
      'paginacion' => ['total' => count($filas), 'limit' => $limite, 'siguiente_cursor' => $desde + $limite < count($filas) ? (string) ($desde + $limite) : null], 'casos' => $pagina, 'meta' => self::meta()]);
  }

  /** Cuántos hay de cada grupo, desde enero y desde que empezó la publicación, y cómo se movieron. Una ficha en un solo grupo. */
  public static function resumen(array $filas): array
  {
    $cero = array_fill_keys(self::GRUPOS, 0);
    $out = ['casos' => count($filas), 'anual' => $cero, 'ciclo' => $cero, 'de_anual_a_ciclo' => array_fill_keys(self::GRUPOS, $cero), 'por_vendedor' => [], 'inicio_conocido' => 0, 'mas_de_180_dias' => $cero];
    foreach ($filas as $f) {
      $out['anual'][$f['anual']['grupo']]++;
      $out['ciclo'][$f['ciclo']['grupo']]++;
      $out['de_anual_a_ciclo'][$f['anual']['grupo']][$f['ciclo']['grupo']]++;
      $v = $f['vendedor'] ?? 'por_confirmar';
      $out['por_vendedor'][$v] = ($out['por_vendedor'][$v] ?? 0) + 1;
      if ($f['publicacion']['inicio'] !== null) $out['inicio_conocido']++;
      if (($f['publicacion']['dias_publicado'] ?? 0) > 180) $out['mas_de_180_dias'][$f['ciclo']['grupo']]++;
    }
    $out['por_vendedor'] = $out['por_vendedor'] ?: new stdClass();
    return $out;
  }

  public static function meta(): array
  {
    return [
      'caso' => 'Un inmueble vendido por otro, por confirmar, no vendido o con la venta anulada: los de ventas_por_conciliar de reportes/negocios/cerrados, por su fecha de retiro. Uno por inmueble.',
      'ciclo' => 'Desde que empezó la publicación que terminó hasta el retiro, aunque haya empezado años antes. Si no se sabe cuándo empezó, desde el 1 de enero de tres años antes, y lo observado es un mínimo.',
      'anual' => 'Desde el 1 de enero del año del retiro: la vista de siempre, para comparar.',
      'metricas' => 'completo: el valor es ese y un cero es cero. parcial: hubo por lo menos «observado»; razon dice por qué no se puede asegurar. sin_registro: aún no se guardaba. Una bitácora ausente no es una falta del consultor/a.',
      'responsables' => 'El panel guarda a quién se trasladó, no de quién. id_empleado de ventas_por_conciliar es quien lo tenía al retirarlo (o, si no quedó, quien lo retiró). Se conservan los identificadores de quienes ya no están; vigente_hoy = null si ese número no existe en funcionarios. El captador, quien gestionó cada evento (gestor) y quien lo retiró van por aparte.',
      'promocion' => 'Página web, portales, destacados y avisos en fachada por aparte. Los portales se leen todos los días desde el 21-dic-2026: antes no hay cómo saber dónde se vio (sin_registro) y no se reconstruye con el estado de hoy. No hay impresiones, vistas ni contactos por anuncio en esa fuente.',
      'eventos' => 'Con incluir_eventos=1. Una cotización con varios inmuebles es un envío a una persona. relacion = alternativa: ese cliente pidió otro inmueble y se le ofreció este; explica cotizaciones sin interesados del anuncio. envio_confirmado = null: no hay prueba de que saliera.',
      'precio' => 'El de la ficha al retirarlo, si se puede comprobar, y sus cambios desde el 21-dic-2026. El precio en que lo vendió otro no se conoce: siempre null.',
      'causa' => 'como_termino dice quién vendió. causa queda sin_determinar hasta que alguien la confirme con su soporte: ni la venta directa ni el retiro prueban por qué no lo vendimos.',
      'privacidad' => 'Solo gerencia. Sin nombres, teléfonos, direcciones, textos ni anexos.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function construir(mysqli $db, array $casos, int $year, bool $conEventos): array
  {
    if (!$casos) return [];
    $codigos = array_flip(array_column($casos, 'codigo'));
    $hist = [];
    foreach (CaptacionesEventos::cargar($db) as $i) if (isset($codigos[$i['codigo']])) $hist[$i['codigo']] = ['i' => $i, 'eventos' => CaptacionesEventos::deInmueble($i)];
    $enero = (new DateTimeImmutable("{$year}-01-01", new DateTimeZone(OfertaCobertura::ZONA)))->getTimestamp();
    $atras = (new DateTimeImmutable(($year - self::ANIOS_ATRAS) . '-01-01', new DateTimeZone(OfertaCobertura::ZONA)))->getTimestamp();
    $min = $enero;
    $max = 0;
    foreach ($casos as &$c) {
      $h = $hist[$c['codigo']] ?? ['i' => ['intervalos' => []], 'eventos' => []];
      $c['publicacion'] = VentasConciliadas::publicacion($h['i']['intervalos'], $h['eventos'], $c['fecha_ts']);
      $c['a'] = $c['publicacion']['inicio'] !== null ? strtotime($c['publicacion']['inicio']) : $atras;
      $c['b'] = $c['publicacion']['fin'] !== null ? strtotime($c['publicacion']['fin']) : $c['fecha_ts'];
      $min = min($min, $c['a']);
      $max = max($max, $c['b'] + self::DESPUES * 86400);
    }
    unset($c);
    $hechos = CifrasPropietario::cargar($db, $min, min(time(), $max), array_map('strval', array_keys($codigos)));
    $prom = PromocionInmueble::eventos($db, $min, min(time(), $max));
    $extra = self::extras($db, array_map('strval', array_keys($codigos)));
    $revisiones = VentasConciliadas::revisiones($db);
    $tareas = [];
    foreach ($casos as $c) $tareas[$c['codigo']] = self::tareasDe($hechos['inmuebles'][$c['codigo']] ?? []);
    $cron = $conEventos ? self::cronologias($db, array_keys(array_replace([], ...array_values($tareas)))) : [];
    $out = [];
    foreach ($casos as $c) {
      $i = $hist[$c['codigo']]['i'] ?? [];
      $e = $hechos['inmuebles'][$c['codigo']] ?? [];
      $ciclo = CifrasPropietario::cifras($e, $c['a'], $c['b'], $hechos['fiable']);
      $anual = CifrasPropietario::cifras($e, $enero, $c['b'], $hechos['fiable']);
      $siguiente = min(array_merge([$c['b'] + self::DESPUES * 86400], array_filter(array_map(fn($x) => $x['inicio'], $i['intervalos'] ?? []), fn($x) => $x !== null && $x > $c['b'])));
      $luego = CifrasPropietario::cifras($e, $c['b'] + 1, $siguiente);
      $x = $extra[$c['codigo']] ?? [];
      $f = ['_codigo' => $c['codigo'], 'id_caso' => $c['id_caso'][0] === 'i' ? 'i:' . OfertaCobertura::ref($c['codigo']) : $c['id_caso'], 'ref' => OfertaCobertura::ref($c['codigo']), 'operacion' => 'venta', 'modalidad' => $i['modalidad'] ?? null, 'clase' => $c['clase'], 'vendedor' => $c['vendedor'],
        'fecha_retiro' => DemandaArriendo::iso($c['fecha_ts']), 'fecha_rige' => $c['fecha_rige'], 'publicacion' => $c['publicacion'],
        'perfil' => ['tipo' => $i['actual']['tipo'] ?? null, 'barrio' => $i['actual']['barrio'] ?? null, 'clave_barrio' => $i['actual']['clave'] ?? null, 'estrato' => $i['actual']['estrato'] ?? null, 'segun' => 'ficha_de_hoy'],
        'ciclo' => ['desde' => date('Y-m-d', $c['a']), 'hasta' => date('Y-m-d', $c['b']), 'inicio_comprobado' => $c['publicacion']['inicio'] !== null, 'grupo' => self::grupo($ciclo), 'metricas' => self::metricas($ciclo, $hechos['fiable'], $c['a'], $c['b'])],
        'anual' => ['desde' => date('Y-m-d', $enero), 'hasta' => date('Y-m-d', $c['b']), 'grupo' => self::grupo($anual), 'metricas' => self::metricas($anual, $hechos['fiable'], $enero, $c['b'])],
        'despues_del_retiro' => ['hasta' => date('Y-m-d', $siguiente), 'leads' => $luego['leads'] ?? $luego['calidad']['leads']['observadas'] ?? 0, 'cotizaciones' => $luego['cotizaciones'] ?? $luego['calidad']['cotizaciones']['observadas'] ?? 0, 'visitas' => $luego['visitas'] ?? $luego['calidad']['visitas']['observadas'] ?? 0],
        'responsables' => self::responsables(['traslados' => $x['traslados'] ?? [], 'retiro' => ($x['retiro'] ?? null) ?: ($c['id_empleado'] !== '' ? ['ts' => $c['fecha_ts'], 'id_empleado' => $c['id_empleado']] : null)], $c['publicacion']['inicio'] !== null ? $c['a'] : null, $c['b'], $extra['_vigentes']),
        'captador' => $x['captador'] ?? null, 'retirado_por' => $x['retirado_por'] ?? null,
        'promocion' => self::promocion($c, $prom[$c['codigo']] ?? [], $x, $extra['_portales_desde']),
        'precio' => self::precio($x, $c['b'], $extra['_cambios_desde']), 'perdida' => self::causa($c, $revisiones[$c['id_caso']] ?? null)];
      if ($conEventos) {
        $lista = [];
        foreach (array_keys($tareas[$c['codigo']]) as $id) foreach ($cron[$id]['eventos'] ?? [] as $v) {
          if (!in_array($v['tipo'], self::EVENTOS, true) || ($v['ts'] !== null && ($v['ts'] < $c['a'] || $v['ts'] > $c['b']))) continue;
          $lista[] = self::evento($v, $id, $cron[$id]['busqueda'], (string) $c['codigo'], $cron[$id]['pedido']) + ['_ts' => $v['ts'] ?? PHP_INT_MAX];
        }
        $lista = self::conVisitas($lista, $e['visitas'] ?? [], $c['a'], $c['b'], (string) $c['codigo']);
        usort($lista, fn($p, $q) => [$p['_ts'], $p['id_evento']] <=> [$q['_ts'], $q['id_evento']]);
        $f['embudo'] = self::embudo($lista);
        $f['eventos'] = array_map(fn($v) => array_diff_key($v, ['_ts' => 1]), $lista);
      }
      $out[] = $f;
    }
    return $out;
  }

  /** Dónde se vio en esa publicación. Cada medio por aparte y con desde cuándo se registra. */
  private static function promocion(array $c, array $e, array $x, ?int $portalesDesde): array
  {
    $en = fn(array $l) => array_values(array_filter($l, fn($t) => $t >= $c['a'] && $t <= $c['b']));
    $fechas = function (array $l) { sort($l); return array_values(array_unique(array_map(fn($t) => date('Y-m-d', $t), $l))); };
    $vistos = PromocionInmueble::portalesDelCiclo($e['portales'] ?? [], $c['a'], $c['b']);
    $estado = $portalesDesde === null || $portalesDesde > $c['b'] ? 'sin_registro' : ($portalesDesde > $c['a'] ? 'parcial' : 'completo');
    $cambios = array_values(array_filter($x['cambios'] ?? [], fn($k) => $k['ts'] >= $c['a'] && $k['ts'] <= $c['b']));
    return ['pagina_web' => ['desde' => $c['publicacion']['inicio'], 'hasta' => $c['publicacion']['fin'], 'dias' => $c['publicacion']['dias_publicado']],
      'portales' => ['estado' => $estado, 'fiable_desde' => $portalesDesde !== null ? date('Y-m-d', $portalesDesde) : null, 'detalle' => $estado === 'sin_registro' ? null : $vistos,
        'dias_visibles' => $estado === 'sin_registro' ? null : self::diasVisibles(array_filter($e['portales'] ?? [], fn($p) => $p['desde'] !== null), $c['a'], $c['b']), 'razon' => $estado === 'sin_registro' ? 'La lectura diaria de los portales empezó después' : ($estado === 'parcial' ? 'Solo desde que empezó la lectura diaria' : null)],
      'destacados' => ['fechas' => $fechas($en($x['destacados'] ?? [])), 'nota' => 'Día en que se destacó; el registro no dice hasta cuándo'],
      'aviso_en_fachada' => ['colocaciones_y_retoques' => $fechas($en($x['avisos'] ?? []))],
      'contenido' => ['actualizaciones' => count($cambios), 'ultima' => $cambios ? date('Y-m-d', max(array_column($cambios, 'ts'))) : null, 'de_fotos' => count(array_filter($cambios, fn($k) => $k['de'] === 'fotos')), 'de_precio' => count(array_filter($cambios, fn($k) => $k['de'] === 'precio'))]];
  }

  private static function precio(array $x, int $retiro, ?int $desde): array
  {
    [$v, $sabe] = OfertaCompatible::valorEn(['cambios' => ['precio_venta' => $x['precios'] ?? []], 'ficha_actualizada' => $x['ficha_modificada'] ?? null], 'precio_venta', $x['precio_hoy'] ?? null, $retiro - 60, $desde);
    return ['moneda' => 'COP', 'oferta_al_retirarlo' => $sabe ? OfertaCobertura::numero($v) : null, 'razon' => $sabe ? null : 'La ficha cambió después y el historial de precios empezó más tarde',
      'cambios' => array_map(fn($c) => ['fecha' => DemandaArriendo::iso($c['ts']), 'anterior' => OfertaCobertura::numero($c['anterior']), 'nuevo' => OfertaCobertura::numero($c['nuevo'])], array_values(array_filter($x['precios'] ?? [], fn($c) => $c['ts'] <= $retiro))), 'precio_en_que_se_vendio' => null];
  }

  /** Tareas que tocaron ese inmueble. */
  private static function tareasDe(array $e): array
  {
    $out = [];
    foreach (['interesados', 'cotizaciones', 'toques', 'visitas'] as $k) foreach ($e[$k] ?? [] as $x) if (!empty($x['tarea'])) $out[(int) $x['tarea']] = true;
    return $out;
  }

  private static function cronologias(mysqli $db, array $ids): array
  {
    if (!$ids) return [];
    $out = [];
    $temas = [];
    foreach (DemandaArriendo::cronologiasDe($db, $ids) as $id => $x) {
      if ($x['ticket'] === null) continue;
      $c = trim((string) ($x['ticket']['id_inmueble'] ?? ''));
      $out[(int) $id] = ['eventos' => $x['eventos'], 'pedido' => ctype_digit($c) && (int) $c > 0 ? $c : '', 'busqueda' => (int) $id];
    }
    foreach (CalidadAtencion::q($db, 'SELECT _ID, fecha, cct_created, tema_ayuda, estado_comercial, celular_solicitante, celular_wsp, id_cliente, correo_solicitante FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', array_map('intval', array_keys($out) ?: [0])) . ')') as $t) $temas[DemandaArriendo::clave((string) $t['tema_ayuda']) === 'venta' ? 'VENTA' : 'ARRIENDO'][] = $t;
    foreach ($temas as $tema => $l) foreach (DemandaArriendo::origenes($db, $tema, $l) as $id => $o) if (isset($out[(int) $id])) $out[(int) $id]['busqueda'] = (int) $o;
    return $out;
  }

  /** Traslados, retiro, captador, destacados, avisos, cambios de contenido y precio de esos inmuebles. */
  private static function extras(mysqli $db, array $codigos): array
  {
    $p = DB_PREFIX;
    $en = implode(',', array_map(fn($c) => "'" . $db->real_escape_string($c) . "'", $codigos));
    $q = fn(string $sql) => CalidadAtencion::q($db, $sql);
    $ts = fn(array $r) => CaptacionesEventos::fecha($r['fecha']) ?? DemandaArriendo::ts($r['cct_created'] ?? null);
    $clave = fn(string $n) => preg_replace('/\s+/', ' ', DemandaArriendo::clave($n));
    $out = ['_vigentes' => [], '_portales_desde' => null, '_cambios_desde' => null];
    $porNombre = [];
    foreach ($q("SELECT TRIM(id_empleado) AS id, nombre, activo FROM {$p}jet_cct_funcionarios WHERE TRIM(COALESCE(id_empleado, '')) NOT IN ('', '0') ORDER BY activo = 'Si'") as $r) { $out['_vigentes'][$r['id']] = DemandaArriendo::clave((string) $r['activo']) === 'si'; $porNombre[$clave((string) $r['nombre'])] = (string) $r['id']; }
    foreach ($q("SELECT TRIM(CAST(id_inmueble AS CHAR)) AS c, tipo_reporte AS tipo, TRIM(COALESCE(id_empleado, '')) AS id, fecha, cct_created, LEFT(COALESCE(observacion, ''), 200) AS obs FROM {$p}jet_cct_historial_del_inmueble
      WHERE TRIM(CAST(id_inmueble AS CHAR)) IN ({$en}) AND tipo_reporte IN ('Traslado', 'Captacion', 'Captación', 'Destacado', 'Retoque', 'Aviso', 'Colocación de Aviso Nuevo') ORDER BY _ID") as $r) {
      $t = $ts($r);
      if ($t === null) continue;
      if ($r['tipo'] === 'Traslado' && preg_match('/trasladado a (.+?)\.?$/u', trim($r['obs']), $m)) $out[$r['c']]['traslados'][] = ['ts' => $t, 'id_empleado' => $porNombre[$clave($m[1])] ?? null];
      elseif (stripos($r['tipo'], 'Captaci') === 0) $out[$r['c']]['captador'] = $out[$r['c']]['captador'] ?? ($r['id'] !== '' && $r['id'] !== '0' ? $r['id'] : null);
      elseif ($r['tipo'] === 'Destacado' && stripos($r['obs'], 'destacado para') + stripos($r['obs'], 'destacado por') > 0) $out[$r['c']]['destacados'][] = $t;
      elseif (in_array($r['tipo'], ['Retoque', 'Aviso', 'Colocación de Aviso Nuevo'], true)) $out[$r['c']]['avisos'][] = $t;
    }
    foreach ($q("SELECT TRIM(CAST(id_inmueble AS CHAR)) AS c, TRIM(COALESCE(id_empleado_dueno, '')) AS dueno, TRIM(COALESCE(id_empleado, '')) AS quien, fecha + 0 AS fecha FROM {$p}jet_cct_despublicaciones WHERE TRIM(CAST(id_inmueble AS CHAR)) IN ({$en}) AND estado = 'Vendido' ORDER BY fecha") as $r) {
      $out[$r['c']]['retiro'] = $r['dueno'] !== '' && $r['dueno'] !== '0' ? ['ts' => (int) $r['fecha'], 'id_empleado' => $r['dueno']] : null;
      $out[$r['c']]['retirado_por'] = $r['quien'] ?: null;
    }
    foreach ($q("SELECT TRIM(CAST(id_inmueble AS CHAR)) AS c, fecha, cct_created, observacion_actualizacion AS obs FROM {$p}jet_cct_actualizaciones WHERE TRIM(CAST(id_inmueble AS CHAR)) IN ({$en})") as $r) {
      $k = DemandaArriendo::clave((string) $r['obs']);
      if (($t = $ts($r)) !== null) $out[$r['c']]['cambios'][] = ['ts' => $t, 'de' => strpos($k, 'foto') !== false ? 'fotos' : (strpos($k, 'precio') !== false ? 'precio' : 'otro')];
    }
    foreach ($q("SELECT TRIM(CAST(codigo AS CHAR)) AS c, precio_venta, cct_modified FROM {$p}jet_cct_inmuebles WHERE TRIM(CAST(codigo AS CHAR)) IN ({$en}) ORDER BY _ID") as $r) { $out[$r['c']]['precio_hoy'] = $r['precio_venta']; $out[$r['c']]['ficha_modificada'] = DemandaArriendo::ts($r['cct_modified']); }
    $t = $p . OfertaCompatible::CAMBIOS;
    if (CalidadAtencion::existe($db, $t)) {
      $out['_cambios_desde'] = (int) ($q("SELECT MIN(fecha) AS f FROM `{$t}`")[0]['f'] ?? 0) ?: null;
      foreach ($q("SELECT codigo AS c, anterior, nuevo, fecha FROM `{$t}` WHERE codigo IN ({$en}) AND campo = 'precio_venta' ORDER BY fecha, id") as $r) $out[$r['c']]['precios'][] = ['ts' => (int) $r['fecha'], 'anterior' => trim((string) $r['anterior']), 'nuevo' => trim((string) $r['nuevo'])];
    }
    if (CalidadAtencion::existe($db, 'portal_catalog_readings')) {
      $f = $q("SELECT MIN(finished_at) AS f FROM portal_catalog_readings WHERE environment = 'production' AND status IN ('ok', 'partial')")[0]['f'] ?? null;
      $out['_portales_desde'] = $f ? (strtotime($f . ' UTC') ?: null) : null;
    }
    return $out;
  }
}
