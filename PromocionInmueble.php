<?php
// PromocionInmueble.php - Promoción de los inmuebles y sus propietarios. Solo lectura.
//
//   GET reportes/oferta/promocion     renovaciones y retiros por mes de vencimiento y por consultor/a, y avisos a propietarios
//
// También completa `promocion` de cada inmueble en reportes/oferta/cobertura (metricas): qué pasó con él en su ciclo, para el
// informe al propietario de Gestión Financiera. Lo que no se puede comprobar sale null, nunca cero.
// Los avisos los guarda el panel comercial en wp_scm_owner_notices (src/Commercial/OwnerNotices/OwnerNotices.php); la aprobación de
// Mercadeo, en wp_scm_owner_approvals, y la revisión de días después, en wp_scm_owner_reviews (fase 14).
// docs/promocion-propietarios.md

require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/CifrasPropietario.php';

class PromocionInmueble
{
  const VERSION = 1;
  const AVISOS = 'scm_owner_notices';
  const APROBACIONES = 'scm_owner_approvals';
  const REVISIONES = 'scm_owner_reviews';
  // Retiros porque el inmueble se arrendó o se vendió; los demás son inmuebles que se perdieron.
  const NEGOCIO = ['arrendado', 'vendido'];
  // Un ciclo que empieza a menos de esto del anterior es la misma renovación registrada dos veces.
  const MISMA_RENOVACION = 86400;

  // ======================================================================
  //  Métricas del ciclo de cada inmueble (reportes/oferta/cobertura)
  // ======================================================================

  /**
   * Ventana de un inmueble: desde el inicio del ciclo o de la ventana pedida, el mayor, hasta el corte o el cierre del
   * ciclo. La misma regla de Gestión Financiera (InventoryStrategy::age): si no hay un solo intervalo vigente con fecha de
   * inicio, cuenta desde el inicio de la ventana.
   * @return array{0:int,1:int}
   */
  public static function ventana(array $i, int $desde, int $corte): array
  {
    $dia = fn(int $ts) => date('Y-m-d', $ts);
    $vigentes = $cerrados = [];
    foreach ($i['intervalos'] as $x) {
      if ($x['inicio'] === null || !empty($x['fin_desconocido']) || $x['inicio'] > $corte) continue;
      if ($x['fin'] !== null ? $dia($x['fin']) > $dia($corte) : $x['vigente']) $vigentes[] = $x;
      elseif ($x['fin'] !== null && $x['fin'] >= $desde) $cerrados[] = $x;
    }
    if (count($vigentes) === 1) return [max($desde, strtotime($dia($vigentes[0]['inicio']) . ' 00:00:00')), $corte];
    if ($i['publico_hoy'] || $i['situacion'] === 'disponible' || !$cerrados) return [$desde, $corte];
    $ultimo = $cerrados[count($cerrados) - 1];
    return [max($desde, strtotime($dia($ultimo['inicio']) . ' 00:00:00')), strtotime($dia($ultimo['fin']) . ' 23:59:59')];
  }

  /**
   * Lo que pasó con el inmueble en su ventana. $e: sus eventos, cada uno con ts:
   *   cifras (los hechos de CifrasPropietario::cargar), estudios [{ts, id}],
   *   estudios_sin_inmueble [{ts}] (de tareas que lo consultaron o cotizaron), ofertas [{ts, id}], retoques [{ts}], ventas [{ts}],
   *   portales [{portal, desde, hasta, primera}] (no llevan ts: son intervalos).
   */
  public static function resumenCiclo(array $i, array $e, int $desde, int $corte, array $fiable = []): array
  {
    [$a, $b] = self::ventana($i, $desde, $corte);
    $en = fn(string $k) => array_values(array_filter($e[$k] ?? [], fn($x) => $x['ts'] !== null && $x['ts'] >= $a && $x['ts'] <= $b));
    $fechas = function (array $lista) { $d = array_map(fn($x) => date('Y-m-d', $x['ts']), $lista); sort($d); return $d; };
    // Sin registro completo, un cero no se puede asegurar.
    $osea = fn(int $n) => $n > 0 ? $n : null;
    $estudios = $en('estudios');
    $ofertas = $en('ofertas');
    $contratos = array_filter($i['contratos'] ?? [], function ($c) use ($a, $b) {
      foreach (OfertaCobertura::CONTRATO_SIN_EFECTO as $x) if (strpos(DemandaArriendo::clave((string) ($c['estado'] ?? '')), $x) === 0) return false;
      $ts = $c['fecha'] ?? $c['entrega'] ?? null;
      return $ts !== null && $ts >= $a && $ts <= $b;
    });
    $ventas = count($en('ventas'));
    $cifras = CifrasPropietario::cifras($e['cifras'] ?? [], $a, $b, $fiable);
    $vigente = array_values(array_filter($i['intervalos'], fn($x) => $x['vigente']))[0] ?? ($i['intervalos'] ? $i['intervalos'][count($i['intervalos']) - 1] : null);
    $portales = self::portalesDelCiclo($e['portales'] ?? [], $a, $b);
    return [
      'ciclo_id' => $i['ciclo_id'] ?? null, 'inicio_ciclo' => ($vigente['inicio'] ?? null) !== null ? date('Y-m-d', $vigente['inicio']) : null,
      'desde' => date('Y-m-d', $a), 'hasta' => date('Y-m-d', $b),
      // Los vistos en la lectura diaria. null = ninguno comprobado: Finca Raíz no siempre entrega todo su listado.
      'portales' => $portales ? array_values(array_unique(array_column($portales, 'portal'))) : null,
      'portales_detalle' => $portales,
    ] + $cifras + [
      'estudios' => count($estudios) > 0 || !$en('estudios_sin_inmueble') ? count($estudios) : null,
      'estudios_fechas' => $fechas($estudios),
      'ofertas' => $osea(count($ofertas)),
      'ofertas_fechas' => $fechas($ofertas),
      'retoques' => count($en('retoques')),
      'cierres_arriendo' => count($contratos),
      'cierres_venta' => $ventas > 0 || $i['publico_hoy'] ? $ventas : null,
      'contratos' => count($contratos) + $ventas > 0 || $i['publico_hoy'] || $i['modalidad'] === 'arriendo' ? count($contratos) + $ventas : null,
      // Los activos hoy según la ficha, no los que tuvo en el ciclo.
      'destacados' => $i['destacados'] ?? null,
    ];
  }

  /**
   * En qué portales se vio el inmueble entre dos fechas, una vez por portal aunque tenga varios anuncios, con su alta y su baja.
   * alta null = ya estaba en la primera lectura del portal: se publicó antes y no se sabe cuándo. baja null = sigue visible.
   */
  public static function portalesDelCiclo(array $vistos, int $a, int $b): array
  {
    $por = [];
    foreach ($vistos as $v) {
      if ($v['desde'] === null || $v['desde'] > $b || ($v['hasta'] !== null && $v['hasta'] < $a)) continue;
      $x = $por[$v['portal']] ?? null;
      $por[$v['portal']] = $x === null ? $v : ['portal' => $v['portal'], 'desde' => min($x['desde'], $v['desde']), 'primera' => $x['primera'] || $v['primera'],
        'hasta' => $x['hasta'] === null || $v['hasta'] === null ? null : max($x['hasta'], $v['hasta'])];
    }
    ksort($por);
    return array_values(array_map(fn($x) => ['portal' => $x['portal'], 'alta' => $x['primera'] ? null : date('Y-m-d', $x['desde']), 'visto_desde' => date('Y-m-d', $x['desde']), 'baja' => $x['hasta'] !== null ? date('Y-m-d', $x['hasta']) : null], $por));
  }

  /** Eventos de cada inmueble en [desde, hasta]: codigo => los de resumenCiclo. */
  public static function eventos(mysqli $db, int $desde, int $hasta): array
  {
    $p = DB_PREFIX;
    $out = [];
    $deTarea = [];
    $ts = fn($r) => DemandaArriendo::ts($r['fecha'] ?? null) ?? DemandaArriendo::ts($r['cct_created'] ?? null);
    $rango = fn(string $alias = '') => "{$alias}cct_created BETWEEN '" . date('Y-m-d H:i:s', $desde - 2 * 86400) . "' AND '" . date('Y-m-d H:i:s', $hasta + 2 * 86400) . "'";
    foreach (self::q($db, "SELECT _ID, TRIM(CAST(id_inmueble AS CHAR)) AS codigo
      FROM {$p}jet_cct_tickets WHERE UPPER(TRIM(COALESCE(tema_ayuda, ''))) IN ('ARRIENDO', 'VENTA') AND TRIM(COALESCE(id_inmueble, '')) NOT IN ('', '0') AND " . $rango()) as $r) {
      $deTarea[(int) $r['_ID']][$r['codigo']] = true;
    }
    if (self::existe($db, "{$p}jet_cct_cotizacion_inmuebles")) {
      $cols = array_column(self::q($db, "SHOW COLUMNS FROM {$p}jet_cct_cotizacion_inmuebles"), 'Field');
      $envio = in_array('envio_correo', $cols, true) && in_array('envio_whatsapp', $cols, true) ? ', envio_correo, envio_whatsapp' : '';
      foreach (self::q($db, "SELECT _ID, id_ticket, fecha, cct_created, inmuebles{$envio} FROM {$p}jet_cct_cotizacion_inmuebles WHERE " . $rango()) as $r) {
        if (DemandaArriendo::envioCotizacion($r)['envio_confirmado'] === false) continue;
        foreach (DemandaArriendo::inmueblesCotizacion($r['inmuebles']) as $codigo) {
          $deTarea[(int) $r['id_ticket']][$codigo] = true;
        }
      }
    }
    if (self::existe($db, "{$p}jet_cct_estudios_aseguradoras")) {
      foreach (self::q($db, "SELECT _ID, TRIM(CAST(COALESCE(id_inmueble, '') AS CHAR)) AS codigo, id_ticket, fecha, cct_created FROM {$p}jet_cct_estudios_aseguradoras WHERE " . $rango()) as $r) {
        if ($r['codigo'] !== '' && $r['codigo'] !== '0') $out[$r['codigo']]['estudios'][] = ['ts' => $ts($r), 'id' => (int) $r['_ID']];
        else foreach (array_keys($deTarea[(int) $r['id_ticket']] ?? []) as $codigo) $out[$codigo]['estudios_sin_inmueble'][] = ['ts' => $ts($r)];
      }
    }
    if (self::existe($db, "{$p}scm_purchase_offers")) {
      foreach (self::q($db, "SELECT id_oferta, codigo, fecha FROM {$p}scm_purchase_offers WHERE paso = 'presentada' AND fecha BETWEEN {$desde} AND {$hasta}") as $r) $out[$r['codigo']]['ofertas'][] = ['ts' => (int) $r['fecha'], 'id' => (int) $r['id_oferta']];
    }
    if (self::existe($db, "{$p}jet_cct_retoques")) {
      foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created FROM {$p}jet_cct_retoques WHERE tipo_aviso = 'Retoque' AND " . $rango()) as $r) $out[$r['codigo']]['retoques'][] = ['ts' => $ts($r)];
    }
    // Anuncios que mostró cada portal en su lectura diaria (panel de portales, desde el 21-dic-2026). Sus horas están en UTC.
    if (self::existe($db, 'portal_catalog_listings') && self::existe($db, 'portal_catalog_readings')) {
      require_once __DIR__ . '/ReportePortales.php';
      $utc = fn($v) => $v !== null && $v !== '' ? (strtotime($v . ' UTC') ?: null) : null;
      $primera = [];
      foreach (self::q($db, "SELECT portal, MIN(finished_at) AS f FROM portal_catalog_readings WHERE environment = 'production' AND status IN ('ok', 'partial') GROUP BY portal") as $r) $primera[$r['portal']] = $utc($r['f']);
      foreach (self::q($db, "SELECT portal, TRIM(code) AS codigo, first_seen_at, removed_at FROM portal_catalog_listings WHERE environment = 'production' AND TRIM(COALESCE(code, '')) <> ''") as $r) {
        $visto = $utc($r['first_seen_at']);
        $out[$r['codigo']]['portales'][] = ['portal' => ReportePortales::PORTALES[$r['portal']]['nombre'] ?? $r['portal'], 'desde' => $visto, 'hasta' => $utc($r['removed_at']),
          'primera' => $visto !== null && isset($primera[$r['portal']]) && $visto <= $primera[$r['portal']] + 3600];
      }
    }
    if (self::existe($db, "{$p}jet_cct_inmuebles_vendidos")) {
      foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created FROM {$p}jet_cct_inmuebles_vendidos WHERE " . $rango()) as $r) $out[$r['codigo']]['ventas'][] = ['ts' => $ts($r)];
    }
    return $out;
  }

  /** Agrega `ciclo` y `aviso` a los inmuebles de OfertaCobertura::cargar. */
  public static function completar(mysqli $db, array $inmuebles, int $desde, int $corte): array
  {
    $eventos = self::eventos($db, $desde, $corte);
    $cifras = CifrasPropietario::cargar($db, $desde, $corte);
    foreach ($cifras['inmuebles'] as $codigo => $x) $eventos[$codigo]['cifras'] = $x;
    $ciclos = CifrasPropietario::ciclos($db, $corte);
    $consultores = CifrasPropietario::consultores($db);
    $avisos = [];
    foreach (self::avisos($db) as $a) $avisos[$a['codigo']] = $a;
    $aprobaciones = $revisiones = [];
    foreach (self::aprobaciones($db) as $a) $aprobaciones[$a['codigo']] = $a;
    foreach (self::revisiones($db) as $a) $revisiones[$a['codigo']] = $a;
    foreach ($inmuebles as &$i) {
      $i['ciclo_id'] = $ciclos[$i['codigo']] ?? null;
      // Quien lo tiene hoy, no quien hizo cada gestión. null = la ficha no tiene consultor/a.
      $emp = $i['id_funcionario'] ?? '';
      $i['consultor'] = in_array($emp, ['', '0'], true) ? null : ($consultores[$emp] ?? ['id' => $emp, 'nombre' => null, 'vigente' => false]);
      $i['ciclo'] = self::resumenCiclo($i, $eventos[$i['codigo']] ?? [], $desde, $corte, $cifras['fiable']);
      $i['aviso'] = isset($avisos[$i['codigo']]) ? self::avisoPublico($avisos[$i['codigo']]) : null;
      $i['aprobacion'] = isset($aprobaciones[$i['codigo']]) ? self::aprobacionPublica($aprobaciones[$i['codigo']]) : null;
      $i['revision'] = isset($revisiones[$i['codigo']]) ? self::revisionPublica($revisiones[$i['codigo']]) : null;
    }
    unset($i);
    return $inmuebles;
  }

  /** El último aviso al propietario, sin nombres, teléfonos ni lo que escribió. */
  public static function avisoPublico(array $a): array
  {
    $iso = fn($ts) => (int) $ts > 0 ? DemandaArriendo::iso((int) $ts) : null;
    return ['enviado' => $iso($a['enviado']), 'canales' => array_values(array_filter([(int) $a['correo'] === 1 ? 'correo' : null, (int) $a['whatsapp'] === 1 ? 'whatsapp' : null])),
      'vencia' => date('Y-m-d', (int) $a['vence']), 'respondido' => $iso($a['respondido']), 'respuesta' => $a['respuesta'] ?: null,
      'respondio' => (int) $a['respondido'] > 0 ? ($a['respondio_por'] === '' ? 'propietario' : 'equipo') : null, 'cierre' => $a['cierre'] ?: null, 'cerrado' => $iso($a['cerrado'])];
  }

  /** La aprobación del último informe, sin quién la pidió ni quién la decidió. */
  public static function aprobacionPublica(array $a): array
  {
    $iso = fn($ts) => (int) $ts > 0 ? DemandaArriendo::iso((int) $ts) : null;
    return ['estado' => $a['estado'], 'version' => (int) $a['version'], 'preparado' => $iso($a['pedido']), 'decidido' => $iso($a['decidido']), 'enviado' => $iso($a['enviado']), 'vencia' => date('Y-m-d', (int) $a['vence'])];
  }

  /** La revisión de días después del último informe que salió. */
  public static function revisionPublica(array $r): array
  {
    $iso = fn($ts) => (int) $ts > 0 ? DemandaArriendo::iso((int) $ts) : null;
    return ['estado' => $r['estado'], 'informe_enviado' => $iso($r['enviado']), 'vence' => date('Y-m-d', (int) $r['vence']), 'resultado' => $r['resultado'] ?: null, 'motivo' => $r['motivo'] ?: null, 'cerrada' => $iso($r['cerrada'])];
  }

  private static function aprobaciones(mysqli $db): array
  {
    $t = DB_PREFIX . self::APROBACIONES;
    return self::existe($db, $t) ? self::q($db, "SELECT codigo, vence, id_empleado, version, estado, pedido, decidido, enviado FROM {$t} WHERE prueba = 0 ORDER BY base, id") : [];
  }

  private static function revisiones(mysqli $db): array
  {
    $t = DB_PREFIX . self::REVISIONES;
    return self::existe($db, $t) ? self::q($db, "SELECT codigo, id_empleado, enviado, vence, estado, resultado, motivo, cerrada FROM {$t} WHERE prueba = 0 ORDER BY enviado, id") : [];
  }

  /**
   * Aprobaciones por mes en que se preparó el informe y revisiones por mes en que tocaban. Una anulada no es una devuelta: ya
   * no hacía falta escribirle al propietario.
   */
  public static function control(array $aprobaciones, array $revisiones, string $desde, string $hasta, int $ahora): array
  {
    $en = fn(int $ts) => date('Y-m', $ts) >= $desde && date('Y-m', $ts) <= $hasta;
    $a = ['preparados' => 0, 'por_aprobar' => 0, 'aprobados' => 0, 'devueltos' => 0, 'anulados' => 0];
    foreach ($aprobaciones as $x) {
      if (!$en((int) $x['pedido'])) continue;
      $a['preparados']++;
      $a[['pendiente' => 'por_aprobar', 'aprobado' => 'aprobados', 'enviado' => 'aprobados', 'devuelto' => 'devueltos'][$x['estado']] ?? 'anulados']++;
    }
    $r = ['programadas' => 0, 'pendientes' => 0, 'atrasadas' => 0, 'hechas' => 0, 'canceladas' => 0, 'sustituidas' => 0, 'resultados' => []];
    foreach ($revisiones as $x) {
      if (!$en((int) $x['vence'])) continue;
      $r['programadas']++;
      $r[['pendiente' => 'pendientes', 'hecha' => 'hechas', 'sustituida' => 'sustituidas'][$x['estado']] ?? 'canceladas']++;
      // Atrasadas: las pendientes cuyo día ya pasó.
      if ($x['estado'] === 'pendiente' && date('Y-m-d', (int) $x['vence']) < date('Y-m-d', $ahora)) $r['atrasadas']++;
      if ($x['resultado'] !== '') $r['resultados'][$x['resultado']] = ($r['resultados'][$x['resultado']] ?? 0) + 1;
    }
    $r['resultados'] = $r['resultados'] ?: new stdClass();
    return ['aprobaciones' => $a, 'revisiones' => $r];
  }

  /** Avisos reales (sin los de prueba), del más antiguo al más reciente. */
  private static function avisos(mysqli $db): array
  {
    $t = DB_PREFIX . self::AVISOS;
    if (!self::existe($db, $t)) return [];
    // La calificación existe desde el informe de promoción (fase 9 del panel).
    $nota = in_array('nota', array_column(self::q($db, "SHOW COLUMNS FROM {$t}"), 'Field'), true) ? 'nota' : '0 AS nota';
    return self::q($db, "SELECT grupo, codigo, vence, id_empleado, enviado, correo, whatsapp, respuesta, respondido, respondio_por, cierre, cerrado, {$nota} FROM {$t} WHERE prueba = 0 ORDER BY enviado, id");
  }

  // ======================================================================
  //  Renovaciones y retiros (reportes/oferta/promocion)
  // ======================================================================

  /**
   * En qué terminó cada vencimiento de un inmueble. $renovaciones: cuándo se publicó o se actualizó; $retiros:
   * [{ts, motivo}]. Un vencimiento por mes: si se actualizó varias veces, el último de ese mes. Solo los que ya llegaron.
   * @return array<string,array{resultado:string,vence:int,fin:?int,motivo:?string}> 'AAAA-MM' => a_tiempo, tarde, retirado o sin_renovar
   */
  public static function vencimientos(array $renovaciones, array $retiros, int $plazoDias, int $ahora): array
  {
    sort($renovaciones);
    $inicios = [];
    foreach ($renovaciones as $r) {
      if ($inicios && $r - $inicios[count($inicios) - 1] < self::MISMA_RENOVACION) $inicios[count($inicios) - 1] = $r;
      else $inicios[] = $r;
    }
    usort($retiros, fn($a, $b) => $a['ts'] <=> $b['ts']);
    $out = [];
    foreach ($inicios as $k => $inicio) {
      $vence = $inicio + $plazoDias * 86400;
      if ($vence > $ahora) continue;
      $sigue = $inicios[$k + 1] ?? null;
      $retiro = null;
      foreach ($retiros as $x) if ($x['ts'] >= $inicio && ($sigue === null || $x['ts'] <= $sigue)) { $retiro = $x; break; }
      if ($retiro !== null) $fila = ['resultado' => 'retirado', 'fin' => $retiro['ts'], 'motivo' => $retiro['motivo']];
      elseif ($sigue !== null) $fila = ['resultado' => $sigue <= $vence ? 'a_tiempo' : 'tarde', 'fin' => $sigue, 'motivo' => null];
      else $fila = ['resultado' => 'sin_renovar', 'fin' => null, 'motivo' => null];
      $out[date('Y-m', $vence)] = $fila + ['vence' => $vence];
    }
    return $out;
  }

  private static function cero(): array
  {
    return ['vencimientos' => 0, 'a_tiempo' => 0, 'tarde' => 0, 'sin_renovar' => 0, 'arrendado_o_vendido' => 0, 'retirado' => 0];
  }

  /** Suma un vencimiento a un grupo. */
  private static function sumar(array &$g, array $v): void
  {
    $g['vencimientos']++;
    $k = $v['resultado'] !== 'retirado' ? $v['resultado'] : (in_array(DemandaArriendo::clave((string) $v['motivo']), self::NEGOCIO, true) ? 'arrendado_o_vendido' : 'retirado');
    $g[$k]++;
  }

  /**
   * @param array $inmuebles [{codigo, id_empleado, nombre, vencimientos (vencimientos())}]
   * @param array $avisos filas de avisos()
   */
  public static function resumen(array $inmuebles, array $avisos, string $desde, string $hasta): array
  {
    $total = self::cero();
    $meses = $consultores = $motivos = [];
    foreach ($inmuebles as $i) {
      foreach ($i['vencimientos'] as $mes => $v) {
        if ($mes < $desde || $mes > $hasta) continue;
        $meses[$mes] = $meses[$mes] ?? ['mes' => $mes] + self::cero();
        $e = (string) $i['id_empleado'];
        $consultores[$e] = $consultores[$e] ?? ['id_empleado' => $e, 'nombre' => $i['nombre']] + self::cero();
        self::sumar($total, $v);
        self::sumar($meses[$mes], $v);
        self::sumar($consultores[$e], $v);
        if ($v['resultado'] === 'retirado') { $m = trim((string) $v['motivo']) ?: 'Sin motivo'; $motivos[$m] = ($motivos[$m] ?? 0) + 1; }
      }
    }
    ksort($meses);
    arsort($motivos);
    usort($consultores, fn($a, $b) => [-$a['vencimientos'], $a['nombre']] <=> [-$b['vencimientos'], $b['nombre']]);
    $a = ['mensajes' => [], 'inmuebles' => 0, 'respondieron' => 0, 'desde_el_enlace' => 0, 'renovados' => 0, 'retirados' => 0, 'abiertos' => 0, 'respuestas' => [], 'calificaciones' => []];
    foreach ($avisos as $x) {
      $mes = date('Y-m', (int) $x['enviado']);
      if ($mes < $desde || $mes > $hasta) continue;
      $a['mensajes'][$x['grupo']] = true;
      $a['inmuebles']++;
      // Una nota por mensaje, aunque lleve varios inmuebles.
      if ((int) ($x['nota'] ?? 0) > 0) $a['calificaciones'][(int) $x['nota']] = ($a['calificaciones'][(int) $x['nota']] ?? 0) + 1;
      if ((int) $x['respondido'] > 0) {
        $a['respondieron']++;
        if ($x['respondio_por'] === '') $a['desde_el_enlace']++;
        $a['respuestas'][$x['respuesta']] = ($a['respuestas'][$x['respuesta']] ?? 0) + 1;
      }
      $a[['renovado' => 'renovados', 'retirado' => 'retirados'][$x['cierre']] ?? 'abiertos']++;
    }
    $a['mensajes'] = count($a['mensajes']);
    $a['respuestas'] = $a['respuestas'] ?: new stdClass();
    $a['calificaciones'] = $a['calificaciones'] ?: new stdClass();
    return ['total' => $total, 'por_mes' => array_values($meses), 'por_consultor' => $consultores,
      'motivos_retiro' => array_map(fn($m, $n) => ['motivo' => (string) $m, 'inmuebles' => $n], array_keys($motivos), $motivos), 'avisos' => $a];
  }

  /** GET reportes/oferta/promocion */
  public static function promocion()
  {
    $db = db();
    $alcance = DemandaArriendo::alcance();
    $ahora = time();
    $anio = (int) param('year', date('Y', $ahora));
    $m1 = (int) param('month_from', 1);
    $m2 = (int) param('month_to', 12);
    if ($anio < 2024 || $anio > 2100 || $m1 < 1 || $m2 > 12 || $m1 > $m2) json(['success' => false, 'error' => true, 'message' => 'year desde 2024 (antes no hay historial de actualizaciones); month_from y month_to de 1 a 12.'], 400);
    $modalidad = trim((string) param('tipo_negocio', ''));
    $modo = $modalidad !== '' ? OfertaCobertura::modalidad($modalidad) : null;
    if ($modalidad !== '' && $modo === null) json(['success' => false, 'error' => true, 'message' => 'tipo_negocio: Arriendo, Venta o Arriendo/Venta.'], 400);
    $desde = sprintf('%04d-%02d', $anio, $m1);
    $hasta = min(date('Y-m', $ahora), sprintf('%04d-%02d', $anio, $m2));

    $p = DB_PREFIX;
    $datos = OfertaCobertura::cargar($db, $ahora, $ahora, false);
    $quien = [];
    foreach (self::q($db, "SELECT TRIM(CAST(i.codigo AS CHAR)) AS codigo, TRIM(CAST(i.id_funcionario AS CHAR)) AS id FROM {$p}jet_cct_inmuebles i ORDER BY i._ID") as $r) $quien[$r['codigo']] = $r['id'];
    $nombres = [];
    foreach (self::q($db, "SELECT TRIM(id_empleado) AS id, nombre FROM {$p}jet_cct_funcionarios") as $r) $nombres[$r['id']] = trim((string) $r['nombre']);
    $renovaciones = [];
    foreach (self::q($db, "SELECT TRIM(CAST(id_inmueble AS CHAR)) AS codigo, fecha, cct_created FROM {$p}jet_cct_historial_del_inmueble WHERE tipo_reporte IN ('Actualizado', 'Publicado', 'Publicado nuevamente')") as $r) {
      $ts = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']);
      if ($ts !== null) $renovaciones[$r['codigo']][] = $ts;
    }
    $lista = [];
    $clave = ['arriendo' => 'Arriendo', 'venta' => 'Venta', 'mixta' => 'Arriendo/Venta'];
    foreach ($datos['inmuebles'] as $i) {
      $emp = ($quien[$i['codigo']] ?? '') ?: 'sin_asignar';
      if ($modo !== null && $i['modalidad'] !== $modo) continue;
      if ($alcance['ids'] && !in_array($emp, array_map('strval', $alcance['ids']), true)) continue;
      $r = $renovaciones[$i['codigo']] ?? [];
      // La fecha de la ficha: cubre lo que se actualizó sin dejar historial.
      if ($i['publico_hoy'] && ($i['validacion']['validado'] ?? null) !== null) $r[] = $i['validacion']['validado'];
      $retiros = [];
      foreach ($i['intervalos'] as $x) if ($x['fin'] !== null) $retiros[] = ['ts' => $x['fin'], 'motivo' => $x['motivo_fin']];
      $v = self::vencimientos($r, $retiros, PlazosActualizacion::limites($clave[$i['modalidad']], $datos['plazos'])['max'], $ahora);
      // Ya no es público y no quedó el retiro: no se sabe cuándo salió, así que su último vencimiento no se juzga.
      if (!$i['publico_hoy']) $v = array_filter($v, fn($x) => $x['resultado'] !== 'sin_renovar');
      if ($v) $lista[] = ['codigo' => $i['codigo'], 'id_empleado' => $emp, 'nombre' => $nombres[$emp] ?? ($emp === 'sin_asignar' ? 'Sin asignar' : null), 'vencimientos' => $v];
    }
    $suyos = fn(array $filas) => array_filter($filas, fn($a) => !$alcance['ids'] || in_array((string) $a['id_empleado'], array_map('strval', $alcance['ids']), true));
    $resumen = self::resumen($lista, $suyos(self::avisos($db)), $desde, $hasta) + self::control($suyos(self::aprobaciones($db)), $suyos(self::revisiones($db)), $desde, sprintf('%04d-%02d', $anio, $m2), $ahora);
    // Quien atiende los inmuebles no ve cómo lo calificaron, igual que en las encuestas de atención.
    if (($alcance['rol'] ?? '') !== 'gerencia') $resumen['avisos']['calificaciones'] = null;
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'filters' => ['year' => $anio, 'month_from' => $m1, 'month_to' => $m2, 'tipo_negocio' => $modo],
      'plazos_dias' => ['arriendo' => $datos['plazos']['arriendo'], 'venta' => $datos['plazos']['venta'], 'mixta' => $datos['plazos']['arriendo_venta']]]
      + $resumen + [
      'meta' => [
        'vencimiento' => 'Cada vez que un inmueble se publica o se actualiza empieza un plazo. Cuenta en el mes en que se cumple, una vez por inmueble y mes, y solo si ya se cumplió.',
        'resultado' => 'a_tiempo: se actualizó antes de vencer. tarde: después. sin_renovar: sigue público y vencido. arrendado_o_vendido: salió porque se hizo el negocio. retirado: salió por otra razón (desistido, ocupado, vetado).',
        'plazos' => 'Se usan los plazos de hoy de la Configuración del panel para todo el período.',
        'consultor' => 'El consultor/a que tiene hoy el inmueble.',
        'avisos' => 'Por fecha de envío, sin los de prueba. Un aviso sin respuesta no es una renovación: renovados cuenta los que se actualizaron en el panel.',
        'aprobaciones' => 'Mercadeo aprueba cada informe antes de que le llegue al propietario. Por el mes en que se preparó. anulados: ya no hacía falta enviarlo.',
        'revisiones' => 'Días después de que el informe salió, el equipo mira cómo va el inmueble. Por el mes en que toca. Preparar o aprobar un informe no crea la revisión; solo su envío.',
      ]]);
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando la promoción de los inmuebles', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }
}
