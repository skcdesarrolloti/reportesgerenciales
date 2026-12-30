<?php
// CampanasMercadeo.php - De qué campaña llegó cada cliente, cuánto costó y en qué terminó. Solo lectura, solo gerencia.
//
//   GET reportes/mercadeo/campanas     oportunidades, calificadas, asistencias, negocios y gasto por campaña y por medio
//
// Reglas aprobadas por gerencia (decisiones de atribución, 2026-12-24):
// - Una oportunidad por necesidad: la búsqueda (con sus traslados y la otra operación si el equipo la unió) o, del propietario,
//   el inmueble y su intención. Volver a escribir, por el portal que sea, es otra interacción de la misma oportunidad.
// - Cuenta para el primer contacto que se puede comprobar, por la fecha en que ocurrió y no por la de cuando se escribió. Los
//   demás son asistencias. Si solo se sabe el medio, la campaña queda sin identificar: nunca se deduce del nombre del portal.
// - Un negocio cuenta una vez. Por mes de origen y por mes de cierre van aparte.
// - El gasto es el que tiene soporte. Asignado + sin usar + por asignar = total. Sin base, el indicador es null con su motivo.
//
// Lee del panel comercial wp_scm_mkt_campaigns, wp_scm_mkt_pieces, wp_scm_mkt_costs y wp_scm_mkt_events (src/Commercial/Attribution): un cambio de
// columnas o de valores va en los dos.

require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/MediosOrigen.php';
require_once __DIR__ . '/MercadeoOportunidades.php';
require_once __DIR__ . '/NegociosCerrados.php';

class CampanasMercadeo
{
  const VERSION = 1;
  const REGLAS = ['version' => 1, 'desde' => '2026-12-24'];
  const PUBLICOS = ['propietario' => 'Propietarios', 'arrendatario' => 'Arrendatarios', 'comprador' => 'Compradores'];
  const GRUPOS = [
    'pagada' => ['Campaña pagada', 'Se sabe por cuál campaña llegaron'],
    'organica' => ['Campaña sin pauta', 'Se sabe por cuál campaña llegaron'],
    'sin_campana' => ['Solo se sabe el medio', 'No se puede decir si fue pagado o no'],
    'desconocido' => ['No se sabe dónde nos conocieron', 'Solo se sabe por dónde escribieron, o nada'],
    'revision' => ['Por revisar', 'Dos primeros contactos que no cuadran'],
  ];
  const VENTANAS = ['arriendo' => [30, 60, 90], 'venta' => [30, 60, 90, 180, 365]];
  /** Días con los que se mide la efectividad de una campaña. */
  const MADUREZ = ['arriendo' => 90, 'venta' => 180];

  // ======================================================================
  //  Reglas (sin base de datos; tests/CampanasMercadeoTest.php)
  // ======================================================================

  /**
   * De dónde llegó una oportunidad. $medio: su primer contacto conocido ['nombre', 'codigo', 'ts', 'con_hora', 'conocido' => se
   * sabe dónde nos conoció, 'dudoso', 'asistencias' => [nombres]]. $eventos: contactos con campaña [['campana', 'ts']]. $campanas:
   * [id => ['tipo', 'medios' => [MediosOrigen::llave => nombre]]].
   */
  public static function atribuir(array $medio, array $eventos, array $campanas): array
  {
    $asisten = array_fill_keys($medio['asistencias'], true);
    $eventos = array_values(array_filter($eventos, fn($e) => isset($campanas[$e['campana']])));
    usort($eventos, fn($a, $b) => [$a['ts'], $a['campana']] <=> [$b['ts'], $b['campana']]);
    $todas = array_values(array_unique(array_column($eventos, 'campana')));
    $sale = function (string $grupo, ?string $campana, ?string $nombre) use (&$asisten, $todas, $eventos) {
      unset($asisten[$nombre ?? '']);
      // La publicación solo se dice si el primer contacto por esa campaña trae una sola.
      $piezas = $campana === null ? [] : array_values(array_unique(array_filter(array_map(fn($e) => $e['campana'] === $campana && $e['ts'] === $eventos[0]['ts'] ? (string) ($e['pieza'] ?? '') : '', $eventos))));
      return ['grupo' => $grupo, 'campana' => $campana, 'pieza' => count($piezas) === 1 ? $piezas[0] : null, 'medio' => $nombre, 'asistencias_medio' => array_map('strval', array_keys($asisten)), 'asistencias_campana' => array_values(array_diff($todas, [$campana]))];
    };
    $sinCampana = fn() => $medio['dudoso'] ? $sale('revision', null, null) : $sale($medio['conocido'] ? 'sin_campana' : 'desconocido', null, $medio['nombre']);
    if (!$eventos) return $sinCampana();
    $primeras = array_values(array_unique(array_column(array_filter($eventos, fn($e) => $e['ts'] === $eventos[0]['ts']), 'campana')));
    if (count($primeras) > 1) return $sale('revision', null, null);
    $c = $eventos[0];
    $suyos = $campanas[$c['campana']]['medios'];
    $dia = fn(int $ts) => intdiv($ts - 5 * 3600, 86400);
    $delMedio = $medio['codigo'] !== null && isset($suyos[$medio['codigo']]);
    // Mismo día y mismo medio, o sin hora para compararlos: es el mismo contacto. El primer contacto que calcula el panel de
    // portales trae solo el día (con_hora: lo decidió por la hora), así que ese día gana él, salvo que sea el medio de la campaña.
    $gana = $medio['ts'] === null || $dia($c['ts']) < $dia($medio['ts']) || ($dia($c['ts']) === $dia($medio['ts']) && (!$medio['con_hora'] || $delMedio || $c['ts'] <= $medio['ts']));
    if (!$gana) return $sinCampana();
    $nombre = $delMedio ? $medio['nombre'] : (count($suyos) === 1 ? (string) reset($suyos) : ($medio['conocido'] ? null : $medio['nombre']));
    if ($medio['nombre'] !== null && $medio['nombre'] !== $nombre && $medio['conocido']) $asisten[$medio['nombre']] = true;
    return $sale($campanas[$c['campana']]['tipo'], $c['campana'], $nombre);
  }

  /** Un valor o por qué no se puede calcular. */
  public static function razon($arriba, $abajo, string $motivo, float $factor = 1, int $decimales = 0): array
  {
    return $arriba === null || !$abajo ? ['valor' => null, 'motivo' => $motivo] : ['valor' => $decimales ? round($arriba * $factor / $abajo, $decimales) : (int) round($arriba * $factor / $abajo), 'motivo' => null];
  }

  /** $gasto: lo asignado con soporte o null si no hay. $m: medir(). */
  public static function indicadores(array $m, ?int $gasto): array
  {
    $sinGasto = 'Falta el gasto con soporte';
    return [
      'eficacia' => ['valor' => null, 'motivo' => 'No hay una meta aprobada de calificadas'],
      'costo_por_calificada' => self::razon($gasto, $m['calificadas'], $gasto === null ? $sinGasto : 'No hay calificadas'),
      'costo_por_cierre' => self::razon($gasto, $m['cierres'], $gasto === null ? $sinGasto : 'No hay negocios'),
      'efectividad' => $m['efectividad'],
      'productividad' => self::razon($gasto === null ? null : $m['cierres'], $gasto, $gasto === null ? $sinGasto : 'El gasto está en cero', 1000000, 2) + ['unidad' => 'negocios por millón invertido'],
      'rentabilidad' => ['valor' => null, 'motivo' => 'Falta el ingreso neto de SKC por negocio'],
    ];
  }

  /**
   * Cuenta oportunidades. Cada una: ['calificada' => bool, 'excepcion' => bool, 'calificada_ts', 'cierre' => ['id_negocio', 'ts',
   * 'linea']|null, 'lineas' => ['arriendo'|'venta'], 'asistencias' => int].
   */
  public static function medir(array $ops, int $ahora): array
  {
    $cal = array_filter($ops, fn($o) => $o['calificada']);
    $maduras = $conCierre = 0;
    foreach ($cal as $o) {
      $dias = max(array_map(fn($l) => self::MADUREZ[$l], $o['lineas']));
      if ($o['calificada_ts'] + $dias * 86400 > $ahora) continue;
      $maduras++;
      if ($o['cierre'] !== null && $o['cierre']['ts'] <= $o['calificada_ts'] + $dias * 86400) $conCierre++;
    }
    return [
      'oportunidades' => count($ops), 'calificadas' => count($cal), 'con_excepcion' => count(array_filter($ops, fn($o) => !$o['calificada'] && $o['excepcion'])),
      // Un negocio que une al propietario con el comprador es uno solo.
      'cierres' => count(array_unique(array_filter(array_map(fn($o) => $o['cierre']['id_negocio'] ?? null, $ops)))),
      'efectividad' => self::razon($conCierre, $maduras, 'Todavía no se cumplen los días para medirlas', 100, 1) + ['maduras' => $maduras, 'con_cierre' => $conCierre],
    ];
  }

  /** Las calificadas que ya cumplieron cada plazo y cuántas cerraron dentro de él. Una de arriendo o compra va en las dos líneas. */
  public static function cohortes(array $ops, array $lineas, int $ahora): array
  {
    $out = [];
    foreach ($lineas as $l) foreach (self::VENTANAS[$l] as $dias) {
      $x = ['linea' => $l, 'dias' => $dias, 'maduras' => 0, 'cierres' => 0, 'sin_completar' => 0];
      foreach ($ops as $o) {
        if (!$o['calificada'] || !in_array($l, $o['lineas'], true)) continue;
        $limite = $o['calificada_ts'] + $dias * 86400;
        if ($limite > $ahora) { $x['sin_completar']++; continue; }
        $x['maduras']++;
        if ($o['cierre'] !== null && $o['cierre']['linea'] === $l && $o['cierre']['ts'] <= $limite) $x['cierres']++;
      }
      $out[] = $x + ['efectividad' => self::razon($x['cierres'], $x['maduras'], 'Ninguna ha cumplido los días', 100, 1)];
    }
    return $out;
  }

  /** Reparto de una línea de gasto, igual que CampaignCosts::split del panel. */
  public static function repartir(array $c): array
  {
    $v = (int) $c['valor'];
    if ((string) $c['campana'] === '') return ['asignado' => 0, 'ocioso' => 0, 'pendiente' => $v];
    $d = (int) $c['dias_contratados'];
    $a = $d > 0 ? (int) round($v * min($d, (int) $c['dias_usados']) / $d) : $v;
    return ['asignado' => $a, 'ocioso' => $v - $a, 'pendiente' => 0];
  }

  /**
   * Gasto del período. Una línea compartida por arriendo y venta, o por varios públicos, no se puede partir sin un reparto con
   * soporte: con esos filtros va en compartido y no entra en los costos por cliente.
   * @return array{0:array,1:array<string,array>} total y por campaña
   */
  public static function gasto(array $costos, array $campanas, string $linea, string $publico): array
  {
    $cero = ['total' => 0, 'ejecutado' => 0, 'ajustes' => 0, 'asignado' => 0, 'ocioso' => 0, 'pendiente' => 0, 'compartido' => 0];
    $tot = $cero;
    $por = [];
    foreach ($costos as $c) {
      $id = (string) $c['campana'];
      if ($linea !== '' && $c['linea'] !== $linea && $c['linea'] !== 'todas') continue;
      if ($publico !== '' && $id !== '' && !in_array($publico, $campanas[$id]['audiencias'] ?? [], true)) continue;
      // Lo que no tiene campaña sigue por asignar, sea de la línea que sea.
      $comun = $id !== '' && (($linea !== '' && $c['linea'] === 'todas') || ($publico !== '' && count($campanas[$id]['audiencias'] ?? []) !== 1));
      $suma = ['total' => (int) $c['valor'], $c['tipo'] === 'ajuste' ? 'ajustes' : 'ejecutado' => (int) $c['valor']] + ($comun ? ['compartido' => (int) $c['valor']] : self::repartir($c));
      if ($id !== '') $por[$id] = $por[$id] ?? $cero;
      foreach ($suma as $k => $v) {
        $tot[$k] += $v;
        if ($id !== '') $por[$id][$k] += $v;
      }
    }
    return [$tot, $por];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/mercadeo/campanas */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    if (($alcance['rol'] ?? '') !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'El resultado de las campañas solo lo ve gerencia.'], 403);
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $desde = max(1, min(12, (int) param('month_from', 1) ?: 1));
    $hasta = max(1, min(12, (int) param('month_to', 12) ?: 12));
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
    $linea = strtolower(trim((string) param('linea', '')));
    $publico = strtolower(trim((string) param('publico', '')));
    if ($linea !== '' && !isset(self::VENTANAS[$linea])) json(['success' => false, 'error' => true, 'message' => 'linea: arriendo o venta.'], 400);
    if ($publico !== '' && !isset(self::PUBLICOS[$publico])) json(['success' => false, 'error' => true, 'message' => 'publico: ' . implode(', ', array_keys(self::PUBLICOS)) . '.'], 400);
    $medio = trim((string) param('medio', ''));
    $campana = trim((string) param('campana', ''));
    RespuestaCache::servir('reportes/mercadeo/campanas', false);

    $db = db();
    $ahora = time();
    $z = new DateTimeZone(CalidadAtencion::ZONA);
    $a = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $desde), $z);
    $b = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $hasta), $z))->modify('+1 month')->modify('-1 second');
    $cat = MediosOrigen::cargar($db);
    $campanas = self::campanas($db, $cat);
    $eventos = self::eventos($db);
    $lineas = $linea !== '' ? [$linea] : array_keys(self::VENTANAS);

    $negocios = array_values(array_filter(NegociosCerrados::delPeriodo($db, $a->getTimestamp(), $ahora, $lineas), fn($n) => $n['fecha_ts'] >= $a->getTimestamp()));
    $todas = [];
    if ($publico !== 'propietario') $todas = self::deClientes($db, $a, $b, array_values(array_filter($lineas, fn($l) => $publico === '' || ($publico === 'comprador') === ($l === 'venta'))), $negocios, $ahora);
    if ($publico === '' || $publico === 'propietario') $todas = array_merge($todas, self::dePropietarios($db, $a, $b, $linea, $negocios));
    $ops = self::conOrigen($db, $cat, $todas, $eventos, $campanas);
    $clave = MediosOrigen::llave($medio);
    $entra = fn($o) => ($campana === '' || $o['campana'] === $campana) && ($clave === '' || MediosOrigen::llave($o['medio']) === $clave);
    // Las asistencias se cuentan antes de filtrar: una campaña ayuda en oportunidades que llegaron por otro lado.
    $ayudas = ['campana' => [], 'medio' => []];
    foreach ($ops as $o) foreach ($ayudas as $k => $_) foreach ($o['asistencias_' . $k] as $x) $ayudas[$k][$x] = ($ayudas[$k][$x] ?? 0) + 1;
    $ops = array_values(array_filter($ops, $entra));

    $costos = self::filas($db, 'scm_mkt_costs', "mes BETWEEN '" . $a->format('Y-m') . "' AND '" . $b->format('Y-m') . "' AND anulado = 0" . ($campana !== '' ? " AND campana = '" . $db->real_escape_string($campana) . "'" : ''));
    if ($clave !== '') $costos = array_values(array_filter($costos, fn($c) => MediosOrigen::llave((string) $c['medio']) === $clave || MediosOrigen::llave(MediosOrigen::medio($cat, (string) $c['medio'])['nombre'] ?? '') === $clave));
    [$gasto, $gastoPor] = self::gasto($costos, $campanas, $linea, $publico);

    $por = $porMedio = $porGrupo = $porMes = $porPublico = [];
    foreach ($ops as $o) {
      if ($o['campana'] !== null) $por[$o['campana']][] = $o;
      $porMedio[$o['medio'] ?? ''][] = $o;
      $porGrupo[$o['grupo']][] = $o;
      $porMes[MercadeoOportunidades::mes($o['creada'])][] = $o;
      $porPublico[$o['publico']][] = $o;
    }
    $filasCampana = [];
    foreach ($campanas as $id => $c) {
      if (($campana !== '' && $id !== $campana) || (!isset($por[$id]) && !isset($gastoPor[$id]) && !isset($ayudas['campana'][$id]))) continue;
      $m = self::medir($por[$id] ?? [], $ahora);
      $g = $gastoPor[$id] ?? null;
      $filasCampana[] = ['campana' => $id, 'nombre' => $c['nombre'], 'tipo' => $c['tipo'], 'linea' => $c['linea'], 'version_catalogo' => $c['version'], 'inversion_aprobada' => $c['presupuesto'] ?: null] + $m
        + ['asistencias' => $ayudas['campana'][$id] ?? 0, 'gasto' => $g, 'indicadores' => self::indicadores($m, $g !== null && $g['asignado'] !== 0 ? $g['asignado'] : null)];
    }
    usort($filasCampana, fn($x, $y) => [$y['oportunidades'], $x['campana']] <=> [$x['oportunidades'], $y['campana']]);
    $filasMedio = [];
    foreach ($porMedio + array_fill_keys($campana === '' && $clave === '' ? array_map('strval', array_keys($ayudas['medio'])) : [], []) as $nombre => $x) $filasMedio[] = ['nombre' => $nombre !== '' ? (string) $nombre : 'Por confirmar'] + self::medir($x, $ahora) + ['asistencias' => $ayudas['medio'][$nombre] ?? 0];
    usort($filasMedio, fn($x, $y) => [$y['oportunidades'], $x['nombre']] <=> [$x['oportunidades'], $y['nombre']]);
    ksort($porMes);
    // Publicación exacta (utm_content o «Pieza …» en el mensaje): la última versión de cada una.
    $piezas = array_column(self::filas($db, 'scm_mkt_pieces', '1 = 1'), null, 'codigo');
    $porPieza = [];
    foreach ($ops as $o) if ($o['pieza'] !== null) $porPieza[$o['pieza']][] = $o;
    $filasPieza = [];
    foreach ($porPieza as $codigo => $x) $filasPieza[] = ['pieza' => (string) $codigo, 'campana' => $campanas[$x[0]['campana']]['nombre'] ?? $x[0]['campana'], 'red' => $piezas[$codigo]['red'] ?? null, 'formato' => $piezas[$codigo]['formato'] ?? null] + self::medir($x, $ahora);
    usort($filasPieza, fn($x, $y) => [$y['oportunidades'], $x['pieza']] <=> [$x['oportunidades'], $y['pieza']]);

    // Negocios cerrados en esos meses, vengan de cuando vengan.
    $cerrados = array_values(array_filter($negocios, fn($n) => $n['fecha_ts'] <= $b->getTimestamp()));
    $cierreMes = [];
    if ($publico !== 'propietario') {
      $suyos = array_map(fn($n) => ['tareas' => array_values(array_unique(array_filter([$n['id_busqueda'], $n['id_tarea']]))), 'negocio' => $n], array_values(array_filter($cerrados, fn($n) => $publico === '' || ($publico === 'comprador') === ($n['linea'] === 'venta'))));
      foreach (self::conOrigen($db, $cat, $suyos, $eventos, $campanas) as $n) if ($entra($n)) $cierreMes[MercadeoOportunidades::mes($n['negocio']['fecha_ts'])][$n['negocio']['id_negocio']] = $n['campana'] !== null;
    }
    ksort($cierreMes);

    $m = self::medir($ops, $ahora);
    $conSoporte = $costos && $gasto['asignado'] !== 0 ? $gasto['asignado'] : null;
    $cuenta = fn(string $g) => count($porGrupo[$g] ?? []);
    $avisos = [];
    if (!$campanas) $avisos[] = 'Todavía no hay campañas registradas en el panel: solo se puede contar por medio.';
    if (!$costos) $avisos[] = 'No hay gasto con soporte en este período: por eso faltan los costos por cliente.';
    if ($gasto['compartido'] > 0) $avisos[] = 'Hay gasto compartido con otra línea u otro público que no se puede partir sin un reparto con soporte.';
    if ($cuenta('revision') > 0) $avisos[] = 'Hay oportunidades con dos primeros contactos que no cuadran: se corrigen en la tarea, en «Origen y canal».';
    $avisos[] = 'Que un cliente llegara por una campaña no prueba que sin ella no habría llegado.';
    json([
      'success' => true, 'version' => self::VERSION, 'reglas' => self::REGLAS, 'generado' => DemandaArriendo::iso($ahora), 'corte' => DemandaArriendo::iso(min($ahora, $b->getTimestamp())),
      'filters' => ['year' => $year, 'month_from' => $desde, 'month_to' => $hasta, 'linea' => $linea ?: null, 'publico' => $publico ?: null, 'medio' => $medio ?: null, 'campana' => $campana ?: null, 'rol' => 'gerencia'],
      'totales' => $m + ['incompletas' => $m['oportunidades'] - $m['calificadas'] - $m['con_excepcion'], 'asistencias' => array_sum(array_map(fn($o) => count($o['asistencias_medio']) + count($o['asistencias_campana']), $ops)), 'indicadores' => self::indicadores($m, $conSoporte)],
      'por_publico' => array_map(fn($p, $x) => ['publico' => $p] + self::medir($x, $ahora), array_keys($porPublico), array_values($porPublico)),
      'campanas' => $filasCampana,
      'publicaciones' => $filasPieza,
      'grupos' => array_map(fn($g, $t) => ['grupo' => $g, 'nombre' => $t[0], 'nota' => $t[1]] + self::medir($porGrupo[$g] ?? [], $ahora), array_keys(self::GRUPOS), self::GRUPOS),
      'medios' => $filasMedio,
      'por_mes_origen' => array_map(fn($mes, $x) => ['mes' => $mes] + self::medir($x, $ahora), array_keys($porMes), array_values($porMes)),
      'por_mes_cierre' => $publico === 'propietario' ? null : array_map(fn($mes, $x) => ['mes' => $mes, 'cierres' => count($x), 'con_campana' => count(array_filter($x))], array_keys($cierreMes), array_values($cierreMes)),
      'cohortes' => self::cohortes($ops, $lineas, $ahora),
      'gasto' => $gasto + ['documentos' => count(array_unique(array_column($costos, 'documento')))],
      'cobertura' => ['con_campana' => $cuenta('pagada') + $cuenta('organica'), 'sin_campana' => $cuenta('sin_campana'), 'desconocido' => $cuenta('desconocido'), 'por_revisar' => $cuenta('revision'),
        'con_campana_pct' => self::razon($cuenta('pagada') + $cuenta('organica'), count($ops), 'No hay oportunidades', 100, 1)['valor']],
      'avisos' => $avisos,
      'fiable_desde' => ['campanas' => self::REGLAS['desde'], 'calificacion' => Calificacion::FIABLE_DESDE],
      'meta' => self::meta(),
    ]);
  }

  public static function meta(): array
  {
    return [
      'oportunidad' => 'Cliente: la necesidad (búsqueda con sus traslados y, si el equipo las unió, la otra operación), por la fecha de su primera tarea. Propietario: el inmueble y su intención; sin inmueble ligado, la tarea. Una sola aunque escriba por varios medios. No se unen por tener el mismo teléfono.',
      'origen' => 'El primer contacto que se puede comprobar, por la fecha en que ocurrió. Los demás son asistencias. sin_campana: se sabe el medio pero no la campaña. revision: dos primeros contactos que no cuadran.',
      'calificada' => 'Regla de gerencia: contacto, zona o flexibilidad, presupuesto, plazo, responsable y próximo paso con fecha. Se conserva la primera vez que lo estuvo. con_excepcion va aparte y no entra en los indicadores. Propietarios: inmueble identificable y para qué lo ofrece; la autorización no se registra.',
      'cierres' => 'Negocios distintos por id_negocio (reportes/negocios/cerrados). Los públicos no se suman: un negocio puede tener propietario y comprador nuestros.',
      'gasto' => 'Pesos con soporte por documento y línea, sin anulados, del mes de la factura. asignado + ocioso + pendiente + compartido = total. Los costos por cliente usan lo asignado, no la capacidad sin usar.',
      'indicadores' => 'valor null = no se puede calcular; motivo dice por qué. efectividad: calificadas con negocio dentro del plazo ÷ calificadas que ya lo cumplieron (90 días arriendo, 180 venta).',
      'meses' => 'por_mes_origen: el mes en que llegó el cliente. por_mes_cierre: el mes del negocio, venga de cuando venga. No se suman entre sí.',
      'privacidad' => 'Solo agregados y solo gerencia: sin nombres, teléfonos, textos ni tareas.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function filas(mysqli $db, string $tabla, string $donde): array
  {
    $t = DB_PREFIX . $tabla;
    return CalidadAtencion::existe($db, $t) ? CalidadAtencion::q($db, "SELECT * FROM `{$t}` WHERE {$donde} ORDER BY id") : [];
  }

  /** La última versión de cada campaña: [id => fila]. */
  private static function campanas(mysqli $db, array $cat): array
  {
    $out = [];
    foreach (self::filas($db, 'scm_mkt_campaigns', '1 = 1') as $c) {
      $medios = [];
      foreach (json_decode((string) $c['medios'], true) ?: [] as $s) $medios[MediosOrigen::llave($n = MediosOrigen::medio($cat, (string) $s)['nombre'] ?? (string) $s)] = $n;
      $out[(string) $c['campana']] = ['nombre' => (string) $c['nombre'], 'tipo' => $c['tipo'] === 'pagada' ? 'pagada' : 'organica', 'linea' => (string) $c['linea'], 'medios' => $medios,
        'audiencias' => json_decode((string) $c['audiencias'], true) ?: [], 'presupuesto' => (int) $c['presupuesto'], 'version' => ($out[(string) $c['campana']]['version'] ?? 0) + 1];
    }
    return $out;
  }

  /** Contactos con campaña, por tarea: [id_ticket => [['campana', 'ts']]]. Los de una llamada valen para la tarea que tenga hoy. */
  private static function eventos(mysqli $db): array
  {
    $filas = self::filas($db, 'scm_mkt_events', 'anulado = 0');
    $llamadas = array_values(array_unique(array_filter(array_map(fn($e) => (int) $e['id_llamada'], $filas))));
    $tarea = [];
    foreach (array_chunk($llamadas, 1000) as $lote) {
      $n = implode(',', $lote);
      foreach (CalidadAtencion::q($db, 'SELECT _ID, id_llamada FROM ' . DB_PREFIX . "jet_cct_tickets WHERE TRIM(id_llamada) IN ('" . implode("','", $lote) . "')") as $t) $tarea[(int) trim((string) $t['id_llamada'])] = (int) $t['_ID'];
      foreach (CalidadAtencion::q($db, 'SELECT _ID, id_ticket FROM ' . DB_PREFIX . "jet_cct_cct_llamadas WHERE _ID IN ({$n})") as $l) if ((int) trim((string) $l['id_ticket']) > 0) $tarea[(int) $l['_ID']] = (int) trim((string) $l['id_ticket']);
    }
    $out = [];
    foreach ($filas as $e) {
      $id = (int) $e['id_ticket'] ?: ($tarea[(int) $e['id_llamada']] ?? 0);
      if ($id > 0) $out[$id][] = ['campana' => (string) $e['campana'], 'pieza' => (string) ($e['pieza'] ?? ''), 'ts' => (int) $e['ocurrido']];
    }
    return $out;
  }

  /** Una oportunidad por necesidad de quien busca en arriendo o para comprar. */
  private static function deClientes(mysqli $db, DateTimeImmutable $a, DateTimeImmutable $b, array $lineas, array $negocios, int $ahora): array
  {
    $porBusqueda = [];
    foreach ($negocios as $n) if ($n['id_busqueda'] !== null) $porBusqueda[(int) $n['id_busqueda']][] = $n;
    $out = [];
    foreach (DemandaArriendo::necesidadesDelPeriodo($db, array_map(fn($l) => $l === 'venta' ? 'Venta' : 'Arriendo', $lineas), $a->format('Y-m-d'), $b->format('Y-m-d'), $ahora) as $raiz => $x) {
      $cierre = null;
      foreach ($x['busquedas'] as $k) foreach ($porBusqueda[$k] ?? [] as $n) if ($cierre === null || $n['fecha_ts'] < $cierre['ts']) $cierre = ['id_negocio' => $n['id_negocio'], 'ts' => $n['fecha_ts'], 'linea' => $n['linea']];
      $out[] = ['publico' => count($x['lineas']) > 1 ? 'mixto' : ($x['lineas'][0] === 'venta' ? 'comprador' : 'arrendatario'), 'lineas' => $x['lineas'], 'tareas' => $x['tareas'], 'creada' => $x['creada'],
        'calificada' => $x['calificada'], 'excepcion' => $x['excepcion'], 'calificada_ts' => $x['calificada_ts'], 'cierre' => $cierre];
    }
    return $out;
  }

  /** Una oportunidad por inmueble e intención de cada propietario; una mixta no se cuenta dos veces. */
  private static function dePropietarios(mysqli $db, DateTimeImmutable $a, DateTimeImmutable $b, string $linea, array $negocios): array
  {
    $porRef = $grupos = [];
    foreach ($negocios as $n) if ($n['ref'] !== null) $porRef[$n['ref']][] = $n;
    $ops = array_values(array_filter(MercadeoOportunidades::delPeriodo($db, $a->format('Y-m-d'), $b->format('Y-m-d')), fn($o) => $o['gestion']['estado'] !== 'descartada' && ($linea === '' || MercadeoOportunidades::entraLinea($o['modalidad'], $linea))));
    $mixtas = [];
    foreach ($ops as $o) if ($o['ref'] !== null && $o['modalidad'] === 'mixta') $mixtas[$o['ref']] = true;
    foreach ($ops as $o) $grupos[$o['ref'] !== null ? $o['ref'] . '|' . (isset($mixtas[$o['ref']]) ? '' : $o['modalidad']) : $o['id_oportunidad']][] = $o;
    $out = [];
    foreach ($grupos as $g) {
      usort($g, fn($x, $y) => [$x['_ts']['creada_en'], $x['id_ticket_captacion']] <=> [$y['_ts']['creada_en'], $y['id_ticket_captacion']]);
      $creada = $g[0]['_ts']['creada_en'];
      $modalidades = array_unique(array_column($g, 'modalidad'));
      $lineas = in_array('mixta', $modalidades, true) ? ['arriendo', 'venta'] : (in_array('venta', $modalidades, true) ? ['venta'] : ['arriendo']);
      if ($linea !== '') $lineas = [$linea];
      $cierre = null;
      foreach ($porRef[$g[0]['ref'] ?? ''] ?? [] as $n) if (in_array($n['linea'], $lineas, true) && $n['fecha_ts'] >= $creada && ($cierre === null || $n['fecha_ts'] < $cierre['ts'])) $cierre = ['id_negocio' => $n['id_negocio'], 'ts' => $n['fecha_ts'], 'linea' => $n['linea']];
      $cal = array_filter(array_map(fn($o) => $o['_ts']['calificada_en'] ?? null, $g));
      $out[] = ['publico' => 'propietario', 'lineas' => $lineas, 'tareas' => array_values(array_unique(array_column($g, 'id_ticket_captacion'))), 'creada' => $creada, 'calificada' => (bool) $cal, 'excepcion' => false, 'calificada_ts' => $cal ? min($cal) : $creada, 'cierre' => $cierre];
    }
    return $out;
  }

  /** Agrega a cada caso su grupo, su campaña, su medio y sus asistencias. tareas[0] es la primera. */
  private static function conOrigen(mysqli $db, array $cat, array $casos, array $eventos, array $campanas): array
  {
    $ids = array_values(array_unique(array_filter(array_map(fn($c) => (int) ($c['tareas'][0] ?? 0), $casos))));
    $filas = [];
    foreach (array_chunk($ids, 1000) as $lote) foreach (CalidadAtencion::q($db, 'SELECT _ID, medio, fecha, cct_created FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', $lote) . ')') as $t) $filas[(int) $t['_ID']] = $t;
    $origen = MediosOrigen::deTareas($db, $cat, array_values($filas), []);
    $corregidas = MediosOrigen::correcciones($db, array_merge([], ...array_column($casos, 'tareas')));
    $primeros = MediosOrigen::primeros($db, $ids);
    foreach ($casos as &$c) {
      $id = (int) ($c['tareas'][0] ?? 0);
      $o = $origen[$id] ?? null;
      $ultima = null;
      foreach ($c['tareas'] as $t) if (isset($corregidas[$t]) && ($ultima === null || (int) $corregidas[$t]['id'] > (int) $ultima['id'])) $ultima = $corregidas[$t];
      $corregido = $ultima !== null && $ultima['origen'] ? (MediosOrigen::definicion()['origenes'][$ultima['origen']][0] ?? null) : null;
      $nombre = $corregido ?? $o['medio_primer_contacto'] ?? $o['medio'] ?? null;
      $creada = isset($filas[$id]) ? DemandaArriendo::cuando($filas[$id]['fecha'] ?? null, $filas[$id]['cct_created'] ?? null)[0] : null;
      $p = $primeros[$id] ?? null;
      $exacto = ($o['primer_contacto']['estado'] ?? '') === 'confirmado' && !empty($p['first_on']) ? (new DateTimeImmutable((string) $p['first_on'], new DateTimeZone(CalidadAtencion::ZONA)))->getTimestamp() : null;
      $medio = ['nombre' => $nombre, 'codigo' => $nombre !== null ? MediosOrigen::llave($nombre) : null, 'ts' => $exacto ?? $creada, 'con_hora' => $exacto !== null ? !empty($p['first_has_time']) : $creada !== null && !DemandaArriendo::soloFecha($creada),
        'conocido' => $corregido !== null || ($o['origen']['codigo'] ?? null) !== null, 'dudoso' => $corregido === null && ($o['primer_contacto']['estado'] ?? '') === 'sin_confirmar', 'asistencias' => $o['primer_contacto']['asistencias'] ?? []];
      $c += self::atribuir($medio, array_merge([], ...array_map(fn($t) => $eventos[$t] ?? [], $c['tareas'])), $campanas);
    }
    unset($c);
    return $casos;
  }
}
