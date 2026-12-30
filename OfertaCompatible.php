<?php
// OfertaCompatible.php - Qué inmuebles nuestros le servían a cada cliente el día que pidió. Solo lectura.
//
// Sale como oferta_al_solicitar en cada fila de reportes/tickets/conversion/detalle (la lee Gestión Financiera,
// MarketSearchAudit) y alimenta reportes/demanda/oferta. Ver docs/oferta-y-seguimiento.md.
//
// Compara lo que pidió el cliente con lo publicado y sin arrendar a la hora en que se creó la tarea:
// - Tipo, barrio y presupuesto siempre filtran. Los demás datos de la ficha, solo si son obligatorios.
// - Precio, administración y tipo de negocio, los de ese día: wp_scm_property_changes (PropertyChangeLog del panel) o el
//   valor de hoy si la ficha del inmueble no se ha tocado desde entonces.
// - Lo que no se sabe no cuenta como sí ni como no: si por eso no se puede responder, sale verificada = false y compatibles =
//   null con lo que faltó. Cero solo cuando se revisó todo el inventario y nada servía.

require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/HorasComerciales.php';

class OfertaCompatible
{
  const VERSION = '1';
  const CAMBIOS = 'scm_property_changes';
  /** Lo que hace falta para responder: sin uno de estos no hay cálculo. */
  const NECESARIOS = ['tipo_inmueble' => 'Tipo de inmueble', 'barrio' => 'Barrio', 'presupuesto' => 'Presupuesto'];

  // ======================================================================
  //  Lo que pidió el cliente
  // ======================================================================

  /**
   * Lo que se sabe que pidió. Primero la llamada que abrió la tarea (lo que dijo ese día), luego lo primero que confirmó en la
   * ficha y por último la tarea. No se usa lo que cambió después: un cliente que acepta otro barrio porque no había oferta no
   * lo pidió así. $ficha: DemandaRequisitos::iniciales. '*' = le da igual; null = no se sabe.
   */
  public static function requisitos(array $tarea, ?array $llamada, array $ficha, string $tema): array
  {
    $dato = function (string $c) use ($ficha) {
      $e = $ficha[$c]['estado'] ?? null;
      if (in_array($e, ['sin_preferencia', 'no_aplica'], true)) return '*';
      return in_array($e, DemandaRequisitos::CON_VALOR, true) ? $ficha[$c]['valor'] : null;
    };
    $codigo = trim((string) ($tarea['id_inmueble'] ?? ''));
    $anuncio = ctype_digit($codigo) && (int) $codigo > 0;
    $fuentes = [];
    $r = ['tipo' => null, 'barrios' => null, 'presupuesto' => null, 'obligatorios' => []];

    $r['tipo'] = $dato('tipo_inmueble');
    if ($r['tipo'] !== null) $fuentes['tipo_inmueble'] = 'ficha_del_cliente';
    elseif ((!$anuncio || DemandaArriendo::clave((string) (($tarea['busca_como_anuncio'] ?? '') ?: ($llamada['busca_como_anuncio'] ?? ''))) === 'si') && ($x = trim((string) ($tarea['tipo_inmueble'] ?? ''))) !== '') { $r['tipo'] = $x; $fuentes['tipo_inmueble'] = 'tarea'; }

    $lista = function (array $fila) use ($anuncio) {
      $p = DemandaArriendo::barriosPedidos($fila + ['id_inmueble' => $anuncio ? '1' : ''], null);
      return $p['barrios'] ?: ($p['preferencia'] === 'sin_preferencia' ? '*' : null);
    };
    $f = $dato('barrios');
    foreach (['llamada' => $llamada ? $lista(['barrio' => $llamada['barrio'] ?? '', 'barrios_pedidos' => $llamada['barrios_pedidos'] ?? '']) : null, 'ficha_del_cliente' => $f === [] ? null : $f,
      'tarea' => $lista(['barrio' => $tarea['barrio'] ?? '', 'barrios_pedidos' => $tarea['barrios_pedidos'] ?? ''])] as $fuente => $x) {
      if ($x === null) continue;
      $r['barrios'] = $x === '*' ? '*' : array_values(array_unique(array_map([OfertaCobertura::class, 'claveBarrio'], $x)));
      $fuentes['barrio'] = $fuente;
      break;
    }

    $rango = $tema === 'Venta' ? [DemandaArriendo::PRECIO_VENTA_MINIMO, DemandaArriendo::PRECIO_VENTA_MAXIMO] : [DemandaArriendo::CANON_MINIMO, DemandaArriendo::CANON_MAXIMO];
    $dinero = function (?array $fila) use ($rango) {
      $max = DemandaArriendo::numero($fila['presupuesto'] ?? null);
      if ($max === null || $max < $rango[0] || $max > $rango[1]) return null;
      $min = DemandaArriendo::numero($fila['presupuesto_minimo'] ?? null);
      return ['min' => $min !== null && $min > 0 && $min <= $max ? $min : null, 'max' => $max, 'administracion' => ['si' => true, 'no' => false][DemandaArriendo::clave((string) ($fila['incluye_administracion'] ?? ''))] ?? null];
    };
    $f = $dato('presupuesto');
    if (is_array($f)) $f = (int) ($f['max'] ?? 0) > 0 ? ['min' => (int) ($f['min'] ?? 0) ?: null, 'max' => (int) $f['max'], 'administracion' => ['Si' => true, 'No' => false][$f['administracion'] ?? ''] ?? null] : null;
    foreach (['llamada' => $dinero($llamada), 'ficha_del_cliente' => $f, 'tarea' => $dinero($tarea)] as $fuente => $x) {
      if ($x === null) continue;
      // La llamada no siempre dice si incluye la administración; lo que se confirmó después del mismo valor la completa.
      if ($fuente === 'llamada' && is_array($x) && $x['administracion'] === null && is_array($f) && $f['max'] === $x['max']) $x['administracion'] = $f['administracion'];
      $r['presupuesto'] = $x;
      $fuentes['presupuesto'] = $fuente;
      break;
    }

    foreach (['destinacion', 'habitaciones', 'banos', 'parqueaderos', 'area', 'estratos', 'amoblado', 'caracteristicas'] as $c) {
      if (($ficha[$c]['estado'] ?? '') === 'obligatorio' && $ficha[$c]['valor'] !== null) { $r['obligatorios'][$c] = $ficha[$c]['valor']; $fuentes[$c] = 'ficha_del_cliente'; }
    }
    $r['fuentes'] = $fuentes;
    $de = array_intersect_key($ficha, array_flip(array_map(fn($c) => $c === 'barrio' ? 'barrios' : $c, array_keys(array_filter($fuentes, fn($x) => $x === 'ficha_del_cliente')))));
    $r['confirmado_en'] = $de ? max(array_column($de, 'ts')) : null;
    return $r;
  }

  // ======================================================================
  //  El inventario de ese día
  // ======================================================================

  /** Valor de una columna del inmueble en un momento: [valor, ¿se sabe?]. $hoy: el valor actual. */
  public static function valorEn(array $i, string $campo, $hoy, int $ts, ?int $historialDesde): array
  {
    $conHistorial = $historialDesde !== null && $ts >= $historialDesde;
    foreach ($i['cambios'][$campo] ?? [] as $c) {
      if ($c['ts'] > $ts) return [$c['anterior'] !== '' ? $c['anterior'] : null, $conHistorial];
    }
    return [$hoy, $conHistorial || ($i['ficha_actualizada'] !== null && $i['ficha_actualizada'] <= $ts)];
  }

  /** ¿Le servía este inmueble? ['si'], ['no', motivo] o ['no_se_sabe', [lo que falta]]. No mira barrio, tipo ni publicación. */
  public static function sirve(array $r, array $i, int $ts, string $tema, ?int $historialDesde): array
  {
    $falta = [];
    if ($tema !== 'Venta' && ($c = OfertaCobertura::contratoAlCorte($i['contratos'] ?? [], $ts)) !== null) {
      // Un contrato sin fecha de recibo en un inmueble que se volvió a publicar después de entregarlo: pudo haber terminado.
      $otraVez = array_filter($i['intervalos'], fn($x) => $x['inicio'] !== null && $x['inicio'] > $c['entrega'] && $x['inicio'] <= $ts && ($x['fin'] === null || $x['fin'] > $ts));
      if ($c['recibo'] !== null || !$otraVez) return ['no', 'arrendado'];
      $falta[] = 'recibo_del_contrato';
    }
    $numero = fn($v) => OfertaCobertura::numero($v);
    if (is_array($r['presupuesto'])) {
      [$p, $sabe] = self::valorEn($i, $tema === 'Venta' ? 'precio_venta' : 'precio_arriendo', $tema === 'Venta' ? $i['precio_venta'] : $i['canon'], $ts, $historialDesde);
      $p = $numero($p);
      if (!$sabe) $falta[] = $tema === 'Venta' ? 'precio_historico' : 'canon_historico';
      elseif ($p === null) $falta[] = 'precio_del_inmueble';
      else {
        ['min' => $min, 'max' => $max, 'administracion' => $con] = $r['presupuesto'];
        $total = $p;
        if ($tema !== 'Venta') {
          [$a, $sabeA] = self::valorEn($i, 'precio_admin', $i['administracion'], $ts, $historialDesde);
          $total = $p + ($numero($a) ?? 0);
          if (!$sabeA && $con !== false) $falta[] = 'administracion_historica';
        }
        // Sin saber si el presupuesto incluye la administración, solo se responde cuando da lo mismo.
        $bajo = $con === false ? $p : $total;
        $alto = $con === true ? $total : $p;
        if ($alto > $max) return ['no', 'sobre_el_presupuesto'];
        if ($min !== null && $bajo < $min) return ['no', 'por_debajo_del_presupuesto'];
        if ($con === null && $tema !== 'Venta' && $total !== $p && ($total > $max || ($min !== null && $p < $min))) $falta[] = 'incluye_administracion';
      }
    }
    foreach ($r['obligatorios'] as $c => $v) {
      if (in_array($c, ['habitaciones', 'banos', 'parqueaderos'], true)) {
        if ($i[$c] === null) $falta[] = $c . '_del_inmueble';
        elseif ($i[$c] < (int) $v) return ['no', $c];
      } elseif ($c === 'area') {
        if ($i['area'] === null) $falta[] = 'area_del_inmueble';
        elseif ((isset($v['min']) && $i['area'] < $v['min']) || (isset($v['max']) && $i['area'] > $v['max'])) return ['no', 'area'];
      } elseif ($c === 'estratos') {
        $e = preg_match('/\d/', (string) $i['estrato'], $m) ? $m[0] : null;
        if ($e === null) $falta[] = 'estrato_del_inmueble';
        elseif (!in_array($e, array_map('strval', (array) $v), true)) return ['no', 'estrato'];
      } elseif ($c === 'amoblado') {
        if ($i['amoblado'] === null) $falta[] = 'amoblado_del_inmueble';
        elseif (DemandaArriendo::clave($i['amoblado']) !== DemandaArriendo::clave((string) $v)) return ['no', 'amoblado'];
      } elseif ($c === 'destinacion') {
        if ($i['destinacion'] === null) $falta[] = 'destinacion_del_inmueble';
        elseif (DemandaArriendo::clave($i['destinacion']) !== DemandaArriendo::clave((string) $v)) return ['no', 'destinacion'];
      } elseif ($c === 'caracteristicas') {
        // Que la ficha del inmueble no la nombre no prueba que no la tenga.
        foreach ((array) $v as $x) if (strpos($i['caracteristicas'] ?? '', DemandaArriendo::clave((string) $x)) === false) { $falta[] = 'caracteristicas_del_inmueble'; break; }
      }
    }
    return $falta ? ['no_se_sabe', $falta] : ['si'];
  }

  /** oferta_al_solicitar de una tarea. $inv: cargar(). */
  public static function evaluar(array $r, ?int $creada, string $tema, array $inv): array
  {
    $base = ['fecha' => $creada !== null ? substr(DemandaArriendo::iso($creada), 0, 10) : null, 'verificada' => false, 'compatibles' => null, 'corte' => $creada !== null ? DemandaArriendo::iso($creada) : null,
      'version' => self::VERSION, 'faltantes' => [], 'motivos_descarte' => new stdClass(), 'publicados_en_barrio_y_tipo' => null, 'por_comprobar' => 0,
      'requisitos' => ['fuentes' => $r['fuentes'] ?: new stdClass(), 'confirmado_en' => $r['confirmado_en'] !== null ? DemandaArriendo::iso($r['confirmado_en']) : null]];
    $faltan = [];
    if ($creada === null) $faltan[] = 'fecha_de_la_tarea';
    if ($r['tipo'] === null) $faltan[] = 'tipo_inmueble';
    if ($r['barrios'] === null) $faltan[] = 'barrio';
    if ($r['presupuesto'] === null) $faltan[] = 'presupuesto';
    if ($faltan) return ['faltantes' => $faltan] + $base;

    $modos = $tema === 'Venta' ? ['venta', 'mixta'] : ['arriendo', 'mixta'];
    $tipo = $r['tipo'] === '*' ? null : DemandaArriendo::clave((string) $r['tipo']);
    $si = $publicados = $dudas = 0;
    $motivos = $falta = [];
    $grupos = $r['barrios'] === '*' ? $inv['por_barrio'] : array_intersect_key($inv['por_barrio'], array_flip($r['barrios']));
    foreach ($grupos as $lista) foreach ($lista as $i) {
      if ($tipo !== null && DemandaArriendo::clave((string) $i['tipo']) !== $tipo) continue;
      [$negocio] = self::valorEn($i, 'tipo_negocio', null, $creada, $inv['historial_desde']);
      if (!in_array($negocio !== null ? OfertaCobertura::modalidad($negocio) : $i['modalidad'], $modos, true)) continue;
      $sit = OfertaCobertura::alCorte($i['intervalos'], $creada);
      if ($sit === 'no') continue;
      $x = self::sirve($r, $i, $creada, $tema, $inv['historial_desde']);
      if ($sit === 'disponible') $publicados++;
      if ($x[0] === 'no') { if ($sit === 'disponible') $motivos[$x[1]] = ($motivos[$x[1]] ?? 0) + 1; continue; }
      if ($x[0] === 'si' && $sit === 'disponible') { $si++; continue; }
      $dudas++;
      foreach (array_merge($x[1] ?? [], $sit === 'incierto' ? ['publicacion_historica'] : []) as $f) $falta[$f] = true;
    }
    // Con uno que servía ya hubo oferta; los que no se pudieron comprobar solo podrían sumar más.
    if ($si === 0 && !$dudas && !$inv['completo_desde']) $falta['inventario_historico'] = true;
    if ($si === 0 && !$dudas && $inv['completo_desde'] && $creada < $inv['completo_desde']) $falta['inventario_historico'] = true;
    $ok = $si > 0 || !$falta;
    arsort($motivos);
    $faltantes = array_keys($falta);
    sort($faltantes);
    return ['verificada' => $ok, 'compatibles' => $ok ? $si : null, 'faltantes' => $faltantes, 'motivos_descarte' => $motivos ?: new stdClass(), 'publicados_en_barrio_y_tipo' => $publicados, 'por_comprobar' => $dudas] + $base;
  }

  /** Inventario con su historia, por barrio. */
  public static function cargar(mysqli $db, int $ahora): array
  {
    $datos = OfertaCobertura::cargar($db, $ahora, $ahora, false);
    $p = DB_PREFIX;
    $cambios = [];
    $desde = null;
    if (self::existe($db, $p . self::CAMBIOS)) {
      foreach (self::q($db, "SELECT codigo, campo, anterior, nuevo, fecha FROM {$p}" . self::CAMBIOS . ' ORDER BY fecha, id') as $r) {
        $desde = $desde === null ? (int) $r['fecha'] : min($desde, (int) $r['fecha']);
        $cambios[(string) $r['codigo']][(string) $r['campo']][] = ['ts' => (int) $r['fecha'], 'anterior' => trim((string) $r['anterior'])];
      }
    }
    $texto = [];
    $cols = array_column(self::q($db, "SHOW COLUMNS FROM {$p}jet_cct_inmuebles"), 'Field');
    $listas = array_values(array_intersect(['interiores', 'exteriores', 'zonas_sociales', 'vigilancia', 'deposito'], $cols));
    if ($listas) {
      foreach (self::q($db, 'SELECT TRIM(CAST(codigo AS CHAR)) AS codigo, ' . implode(', ', $listas) . " FROM {$p}jet_cct_inmuebles") as $r) {
        $t = '';
        foreach (['interiores', 'exteriores', 'zonas_sociales'] as $c) $t .= ' ' . ($r[$c] ?? '');
        foreach (['vigilancia' => 'vigilancia', 'deposito' => 'deposito'] as $c => $nombre) if (DemandaArriendo::clave((string) ($r[$c] ?? '')) === 'si') $t .= ' ' . $nombre;
        $texto[$r['codigo']] = DemandaArriendo::clave($t);
      }
    }
    $por = [];
    foreach ($datos['inmuebles'] as $i) {
      $i['cambios'] = $cambios[$i['codigo']] ?? [];
      $i['caracteristicas'] = $texto[$i['codigo']] ?? '';
      $por[$i['clave_barrio']][] = $i;
    }
    $h = array_filter([$datos['historial_desde']['despublicaciones'] ?? null, $datos['historial_desde']['historial_del_inmueble'] ?? null], fn($v) => $v !== null);
    return ['por_barrio' => $por, 'historial_desde' => $desde, 'completo_desde' => $h ? min($h) : null];
  }

  // ======================================================================
  //  Cotización y seguimiento de una búsqueda
  // ======================================================================

  /** Plazos en horas de la jornada comercial (los de Gestión Financiera, MarketSearchAudit). */
  const PLAZO_COTIZAR = 2;
  const PLAZO_SEGUIR = 8;

  /**
   * ¿Se cotizó y se volvió a contactar a tiempo? $tareas: las de la búsqueda, de la primera a la última, cada una con
   * ['creada' => ts real|null, 'cotizaciones' => [ts real|null], 'intentos' => [ts], 'estudios' => [ts]].
   * cotizacion: a_tiempo, tarde, sin_hora o sin_cotizar. seguimiento: a_tiempo, tarde, estudio, sin_seguimiento o null (sin
   * cotización con hora, o aún en plazo).
   */
  public static function atencion(array $tareas, int $ahora): array
  {
    $inicio = $tareas[0]['creada'] ?? null;
    $junta = fn(string $c) => array_merge([], ...array_column($tareas, $c));
    $cot = $junta('cotizaciones');
    $con = array_filter($cot, fn($t) => $t !== null);
    if (!$cot) return ['cotizacion' => 'sin_cotizar', 'horas_cotizar' => null, 'seguimiento' => null, 'horas_seguir' => null];
    $q = $con ? min($con) : null;
    $h = HorasComerciales::entre($inicio, $q);
    $out = ['cotizacion' => $h === null ? 'sin_hora' : ($h <= self::PLAZO_COTIZAR ? 'a_tiempo' : 'tarde'), 'horas_cotizar' => $h, 'seguimiento' => null, 'horas_seguir' => null];
    if ($q === null) return $out;
    $est = array_filter($junta('estudios'), fn($t) => $t !== null);
    $fin = $est ? min($est) : null;
    $sig = array_filter($junta('intentos'), fn($t) => $t > $q && ($fin === null || $t < $fin));
    if ($sig) {
      $s = HorasComerciales::entre($q, min($sig));
      return ['seguimiento' => $s <= self::PLAZO_SEGUIR ? 'a_tiempo' : 'tarde', 'horas_seguir' => $s] + $out;
    }
    if ($fin !== null) return ['seguimiento' => 'estudio'] + $out;
    return ['seguimiento' => HorasComerciales::entre($q, $ahora) > self::PLAZO_SEGUIR ? 'sin_seguimiento' : null] + $out;
  }

  /** Cuadro de reportes/demanda/oferta. $casos: ver DemandaArriendo::ofertaYSeguimiento. */
  public static function resumen(array $casos): array
  {
    $cero = ['busquedas' => 0, 'con_oferta' => 0, 'sin_oferta' => 0, 'por_verificar' => 0, 'cotizadas' => 0, 'cotizadas_a_tiempo' => 0, 'cotizadas_con_hora' => 0,
      'con_seguimiento' => 0, 'seguidas_a_tiempo' => 0, 'por_seguir' => 0, 'cerradas' => 0];
    $total = $cero;
    $meses = $asesores = $faltan = $pedidos = $motivos = [];
    $porOferta = array_fill_keys(['con_oferta', 'sin_oferta', 'por_verificar'], ['busquedas' => 0, 'cerradas' => 0]);
    foreach ($casos as $c) {
      $o = $c['oferta'];
      $clase = !$o['verificada'] ? 'por_verificar' : ($o['compatibles'] > 0 ? 'con_oferta' : 'sin_oferta');
      $s = $c['atencion'];
      $suma = ['busquedas' => 1, $clase => 1, 'cotizadas' => (int) ($s['cotizacion'] !== 'sin_cotizar'), 'cotizadas_a_tiempo' => (int) ($s['cotizacion'] === 'a_tiempo'),
        'cotizadas_con_hora' => (int) in_array($s['cotizacion'], ['a_tiempo', 'tarde'], true), 'con_seguimiento' => (int) in_array($s['seguimiento'], ['a_tiempo', 'tarde'], true),
        'seguidas_a_tiempo' => (int) ($s['seguimiento'] === 'a_tiempo'), 'por_seguir' => (int) in_array($s['seguimiento'], ['a_tiempo', 'tarde', 'sin_seguimiento'], true), 'cerradas' => (int) $c['cerrada']];
      $meses[$c['mes']] = $meses[$c['mes']] ?? ['mes' => $c['mes']] + $cero;
      $a = (string) $c['id_empleado'];
      $asesores[$a] = $asesores[$a] ?? ['id_empleado' => $a, 'nombre' => $c['nombre']] + $cero;
      foreach ($suma as $k => $n) { $total[$k] += $n; $meses[$c['mes']][$k] += $n; $asesores[$a][$k] += $n; }
      $porOferta[$clase]['busquedas']++;
      $porOferta[$clase]['cerradas'] += (int) $c['cerrada'];
      if ($clase === 'por_verificar') foreach ($o['faltantes'] as $f) $faltan[$f] = ($faltan[$f] ?? 0) + 1;
      if ($clase === 'sin_oferta') {
        foreach ((array) $o['motivos_descarte'] as $m => $n) $motivos[$m] = ($motivos[$m] ?? 0) + 1;
        if ($o['publicados_en_barrio_y_tipo'] === 0) $motivos['nada_publicado'] = ($motivos['nada_publicado'] ?? 0) + 1;
        foreach ($c['pedido']['barrios'] as $b) {
          $k = $c['pedido']['tipo'] . '|' . $b;
          $pedidos[$k] = $pedidos[$k] ?? ['tipo' => $c['pedido']['tipo'], 'barrio' => $b, 'busquedas' => 0];
          $pedidos[$k]['busquedas']++;
        }
      }
    }
    ksort($meses);
    arsort($faltan);
    arsort($motivos);
    usort($pedidos, fn($a, $b) => [-$a['busquedas'], $a['barrio'], $a['tipo']] <=> [-$b['busquedas'], $b['barrio'], $b['tipo']]);
    usort($asesores, fn($a, $b) => [-$a['busquedas'], $a['nombre']] <=> [-$b['busquedas'], $b['nombre']]);
    $filas = fn(array $x, string $k) => array_map(fn($a, $n) => [$k => (string) $a, 'busquedas' => $n], array_keys($x), $x);
    return ['total' => $total, 'por_oferta' => $porOferta, 'por_mes' => array_values($meses), 'por_asesor' => $asesores, 'faltantes' => $filas($faltan, 'dato'),
      'motivos_sin_oferta' => $filas($motivos, 'motivo'), 'pedido_sin_oferta' => array_slice($pedidos, 0, 60)];
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando la oferta', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }
}
