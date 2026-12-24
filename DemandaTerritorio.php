<?php
// DemandaTerritorio.php - En qué barrio está cada búsqueda (SKC 2.2.2). Solo lectura.
//
//   GET reportes/demanda/territorio     búsquedas únicas por territorio de MIDAS, y las que no se pueden ubicar con su motivo
//
// Es la única cuenta de demanda por barrio: la usan el Mapa de cobertura del panel comercial y Gestión Financiera (2.2.2).
// También la da por búsqueda reportes/tickets/conversion/detalle con incluir_ubicacion=1.
//
// Regla (la misma de MarketDemandProfile de Gestión Financiera): de cada búsqueda vale lo que declaró el cliente en su tarea
// más reciente; si no declaró, los barrios que nombra el texto; si tampoco, el del anuncio por el que preguntó. Una búsqueda
// con un solo territorio cuenta una vez en él; con varios, va en alternativas; sin ninguno, en sin zona. Dos nombres del
// mismo territorio son uno.
//
// Cada nombre se ubica, en orden, por: la decisión que tomó el equipo en el panel (scm_zone_equivalences), el nombre del
// territorio, un nombre equivalente (BarriosMapa) o, solo en los anuncios, el punto del inmueble si cae claramente en un
// territorio. Nunca por parecido. Lo demás queda pendiente con su estado: no tener polígono no es no tener demanda.

class DemandaTerritorio
{
  const DECISIONES = 'scm_zone_equivalences';
  /** Rangos del mapa, los mismos códigos de geoRange en Gestión Financiera. Se clasifica con enteros, sin redondear. */
  const BANDAS = ['unmatched' => 'Sin coincidencia', 'lt1' => 'Menos del 1 %', '1to3' => 'Del 1 % a menos del 3 %', 'gte3' => '3 % o más'];
  /** Nombres que abarcan varios barrios: no se asignan a ninguno. */
  const ZONAS_AMPLIAS = ['zona norte', 'zona sur', 'zona centro', 'zona industrial', 'zona turistica', 'zona suburbana', 'norte', 'sur', 'corregimientos', 'islas', 'zona insular'];
  const CODIGOS_DANE = ['turbaco' => '13836', 'turbana' => '13838', 'arjona' => '13052', 'clemencia' => '13222', 'santa catalina' => '13673', 'santa rosa' => '13683', 'mompox' => '13468', 'luruaco' => '08421'];
  const MOTIVOS = [
    'zona_amplia' => 'Abarca varios barrios: falta saber cuál', 'otro_municipio' => 'Está fuera de Cartagena: no tiene capa aquí', 'sector_pendiente' => 'No hay un territorio con ese nombre: falta revisarlo',
    'ambiguo' => 'Sus anuncios caen en territorios distintos', 'sin_geometria' => 'Se revisó y no tiene polígono en MIDAS',
  ];
  const VARIOS_MOTIVOS = 'No hay un territorio con ese nombre y a sus anuncios les falta una ubicación clara';
  /** Metros alrededor del punto: si alguno cae en otro territorio, está en el borde y no se asigna. */
  const BORDE_M = 20;

  // ======================================================================
  //  Reglas (sin base de datos; tests/DemandaTerritorioTest.php)
  // ======================================================================

  /** Territorios con su caja y sus polígonos: [codigo => ['nombre', 'tipo', 'localidad', 'caja', 'anillos']]. */
  public static function territorios(): array
  {
    static $t = null;
    if ($t !== null) return $t;
    $t = [];
    foreach (BarriosMapa::mapa()['features'] as $f) {
      $g = $f['geometry'];
      $partes = $g['type'] === 'MultiPolygon' ? $g['coordinates'] : [$g['coordinates']];
      $caja = [INF, INF, -INF, -INF];
      foreach ($partes as $p) foreach ($p[0] as [$x, $y]) $caja = [min($caja[0], $x), min($caja[1], $y), max($caja[2], $x), max($caja[3], $y)];
      $t[$f['properties']['codigo']] = ['nombre' => $f['properties']['nombre'], 'tipo' => $f['properties']['tipo'], 'localidad' => $f['properties']['localidad'] ?: null, 'caja' => $caja, 'anillos' => $partes];
    }
    return $t;
  }

  /** Territorio que contiene el punto, o null. */
  public static function enPunto(float $lat, float $lng): ?string
  {
    foreach (self::territorios() as $codigo => $t) {
      if ($lng < $t['caja'][0] || $lng > $t['caja'][2] || $lat < $t['caja'][1] || $lat > $t['caja'][3]) continue;
      foreach ($t['anillos'] as $p) {
        if (!self::dentro($lng, $lat, $p[0])) continue;
        foreach (array_slice($p, 1) as $hueco) if (self::dentro($lng, $lat, $hueco)) continue 2;
        return $codigo;
      }
    }
    return null;
  }

  private static function dentro(float $x, float $y, array $anillo): bool
  {
    $d = false;
    for ($i = 0, $n = count($anillo), $j = $n - 1; $i < $n; $j = $i++) {
      [$xi, $yi] = $anillo[$i];
      [$xj, $yj] = $anillo[$j];
      if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / (($yj - $yi) ?: 1e-12) + $xi) $d = !$d;
    }
    return $d;
  }

  /** El punto de un anuncio: [territorio o null, por qué no]. En el borde de dos territorios no se elige ninguno. */
  public static function punto($lat, $lng): array
  {
    $n = fn($v) => is_numeric($v = str_replace(',', '.', trim((string) $v))) ? (float) $v : null;
    [$lat, $lng] = [$n($lat), $n($lng)];
    if ($lat === null || $lng === null || $lat < 8 || $lat > 12.5 || $lng < -77.5 || $lng > -73.5) return [null, 'sin_coordenadas'];
    $c = self::enPunto($lat, $lng);
    if ($c === null) return [null, 'punto_fuera_del_mapa'];
    $dy = self::BORDE_M / 110540;
    $dx = self::BORDE_M / (111320 * cos(deg2rad($lat)));
    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1], [.7, .7], [-.7, .7], [.7, -.7], [-.7, -.7]] as [$a, $b]) {
      $o = self::enPunto($lat + $a * $dy, $lng + $b * $dx);
      if ($o !== null && $o !== $c) return [null, 'punto_en_el_borde'];
    }
    return [$c, null];
  }

  /** La decisión vigente de cada nombre, de las filas en orden de id: [nombre normalizado => fila]. Una revertida no cuenta. */
  public static function decisiones(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      $k = BarriosMapa::normalizar((string) $f['nombre']);
      if ($k === '') continue;
      if ($f['decision'] === 'revertida') { unset($out[$k]); continue; }
      if ($f['decision'] === 'barrio' && !isset(self::territorios()[$f['id_poligono']])) continue;
      $out[$k] = $f;
    }
    return $out;
  }

  /**
   * Dónde queda un nombre: estado, id_poligono (o null), municipio y motivo. $puntos: [lat, lng] de sus anuncios (solo si el
   * nombre viene de un anuncio); en una zona amplia el punto se informa aparte, sin asignarla.
   */
  public static function ubicar(string $nombre, array $decisiones = [], array $puntos = []): array
  {
    $k = BarriosMapa::normalizar($nombre);
    $r = fn(string $estado, ?string $id = null, ?string $motivo = null, array $mas = []) => $mas + ['estado' => $estado, 'id_poligono' => $id, 'motivo' => $motivo ?? (self::MOTIVOS[$estado] ?? null), 'municipio' => BarriosMapa::MUNICIPIO, 'observados' => []];
    $d = $decisiones[$k] ?? null;
    if ($d !== null && $d['decision'] === 'barrio') return $r('alias_aprobado', $d['id_poligono'], null, ['aprobado_en' => (int) $d['fecha']]);
    $vistos = $fallas = [];
    foreach ($puntos as [$lat, $lng]) {
      [$c, $por] = self::punto($lat, $lng);
      if ($c !== null) $vistos[$c] = true; else $fallas[$por] = true;
    }
    $vistos = array_keys($vistos);
    if ($d !== null) return $r($d['decision'], null, null, ['observados' => $d['decision'] === 'zona_amplia' ? $vistos : []] + ($d['decision'] === 'otro_municipio' ? ['municipio' => ['codigo_dane' => self::CODIGOS_DANE[BarriosMapa::normalizar((string) $d['municipio'])] ?? null, 'nombre' => trim((string) $d['municipio']) ?: null]] : []));
    if (in_array($k, BarriosMapa::OTROS_MUNICIPIOS, true)) return $r('otro_municipio', null, null, ['municipio' => ['codigo_dane' => self::CODIGOS_DANE[$k] ?? null, 'nombre' => mb_convert_case($nombre, MB_CASE_TITLE, 'UTF-8')]]);
    $p = BarriosMapa::poligono($nombre);
    if ($p !== null) return $r(['nombre' => 'coincidencia_exacta', 'equivalente' => 'alias_aprobado'][$p[1]] ?? 'aproximada', $p[0]);
    if (in_array($k, self::ZONAS_AMPLIAS, true)) return $r('zona_amplia', null, null, ['observados' => $vistos]);
    if (count($vistos) === 1 && !$fallas) return $r('observada', $vistos[0], null, ['observados' => $vistos]);
    if (count($vistos) > 1) return $r('ambiguo', null, null, ['observados' => $vistos]);
    $porque = ['punto_en_el_borde' => 'Su anuncio queda en el borde de dos territorios', 'punto_fuera_del_mapa' => 'Las coordenadas de su anuncio caen fuera del mapa', 'sin_coordenadas' => 'No hay un territorio con ese nombre y su anuncio no tiene coordenadas'];
    return $r('sector_pendiente', null, $fallas ? $porque[array_key_first($fallas)] : null);
  }

  /**
   * Lo que dice una búsqueda: sus lugares, de dónde salen y su tipo. $tareas: de la más antigua a la más nueva, cada una con
   * ['demanda' => DemandaRequisitos::aplicar(…), 'punto' => [lat, lng] o null]; $hasta: fin del período (AAAA-MM-DD).
   */
  public static function lugares(array $tareas, ?string $hasta = null): array
  {
    $ult = $tareas[count($tareas) - 1]['demanda'];
    $limpio = fn($v) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $v))), 0, 80, 'UTF-8');
    $sumar = function (array &$a, $v) use ($limpio) { $v = $limpio($v); if ($v !== '' && !is_numeric($v)) $a[OfertaCobertura::claveBarrio($v)] = $a[OfertaCobertura::claveBarrio($v)] ?? $v; };
    $dichos = $notas = $anuncios = $puntos = $tipos = [];
    foreach ($ult['barrios_pedidos'] ?? [] as $b) $sumar($dichos, $b);
    foreach ($tareas as $t) {
      $d = $t['demanda'];
      foreach ($d['extraidos_de_texto'] ?? [] as $e) {
        if ($e['campo'] !== 'barrio_pedido' || ($hasta !== null && $e['fecha'] !== null && substr($e['fecha'], 0, 7) > substr($hasta, 0, 7))) continue;
        $sumar($notas, $e['valor']);
      }
      if (($d['barrio_inmueble_consultado'] ?? null) !== null) {
        $sumar($anuncios, $d['barrio_inmueble_consultado']);
        $puntos[OfertaCobertura::claveBarrio($limpio($d['barrio_inmueble_consultado']))][] = $t['punto'] ?? [null, null];
      }
      if (($d['tipo_inmueble_consultado'] ?? null) !== null) $tipos[$d['tipo_inmueble_consultado']] = true;
    }
    if (($ult['tipo_inmueble'] ?? null) !== null) $tipos = [$ult['tipo_inmueble'] => true];
    $tipos = array_map('strval', array_keys($tipos));
    sort($tipos);
    $tipo = $tipos ? implode(' o ', $tipos) : null;
    if ($dichos) return ['fuente' => 'declarada', 'lugares' => $dichos, 'puntos' => [], 'tipo' => $tipo, 'preferencia' => 'expresada'];
    if (($ult['preferencia_barrio'] ?? '') === 'sin_preferencia') return ['fuente' => 'declarada', 'lugares' => [], 'puntos' => [], 'tipo' => $tipo, 'preferencia' => 'sin_preferencia'];
    if ($notas) return ['fuente' => 'notas', 'lugares' => $notas, 'puntos' => [], 'tipo' => $tipo, 'preferencia' => 'no_registrada'];
    return ['fuente' => $anuncios ? 'anuncio' : null, 'lugares' => $anuncios, 'puntos' => $puntos, 'tipo' => $tipo, 'preferencia' => 'no_registrada'];
  }

  /** Una búsqueda ya ubicada: clase (zona_unica, alternativas, sin_zona) y cada lugar con su estado. $x: lugares(). */
  public static function clasificar(array $x, array $decisiones = [], array $catalogo = []): array
  {
    $lugares = $destinos = [];
    foreach ($x['lugares'] as $clave => $nombre) {
      $u = self::ubicar($nombre, $decisiones, $x['puntos'][$clave] ?? []);
      $t = $u['id_poligono'] !== null ? self::territorios()[$u['id_poligono']] : null;
      $lugares[] = ['texto_original' => $nombre, 'clave' => (string) $clave, 'estado' => $u['estado'], 'motivo' => $u['motivo'], 'municipio' => $u['municipio'], 'tipo_territorial' => $t['tipo'] ?? ($u['estado'] === 'zona_amplia' ? 'Zona amplia' : ($u['estado'] === 'otro_municipio' ? 'Municipio' : null)),
        'barrio_ids' => $catalogo[$clave] ?? [], 'id_poligono' => $u['id_poligono'], 'barrio_oficial' => $t['nombre'] ?? null, 'observados' => $u['observados']];
      $destinos[$u['id_poligono'] ?? 'nombre:' . $clave] = true;
    }
    $n = count($destinos);
    return ['clase' => $n === 0 ? 'sin_zona' : ($n === 1 ? 'zona_unica' : 'alternativas'), 'fuente' => $x['fuente'], 'preferencia' => $x['preferencia'], 'tipo' => $x['tipo'], 'nombres' => count($x['lugares']), 'lugares' => $lugares, 'version_capa' => BarriosMapa::VERSION_MAPA];
  }

  /** Rango de una zona sobre la base, con enteros: 1 de 100 ya no es menos del 1 %. */
  public static function banda(int $busquedas, int $base): ?string
  {
    if ($busquedas <= 0 || $base <= 0) return null;
    return $busquedas * 100 < $base ? 'lt1' : ($busquedas * 100 < 3 * $base ? '1to3' : 'gte3');
  }

  /**
   * El agregado. $busquedas: [id => clasificar() + ['cerrada' => bool]]; $oferta: [id_poligono => inmuebles publicados hoy].
   * La base del porcentaje son todas las de zona única, también las que no se pueden dibujar.
   */
  public static function agregar(array $busquedas, array $oferta = []): array
  {
    $base = ['busquedas' => count($busquedas), 'zona_unica' => 0, 'ubicadas' => 0, 'pendientes' => 0, 'con_alternativas' => 0, 'sin_zona' => 0, 'sin_preferencia' => 0];
    $antes = ['zona_unica' => 0, 'con_alternativas' => 0];
    $cero = ['declarada' => 0, 'notas' => 0, 'anuncio' => 0];
    $por = $pend = $alt = $estados = $vistos = [];
    foreach ($busquedas as $b) {
      if ($b['nombres'] === 1) $antes['zona_unica']++; elseif ($b['nombres'] > 1) $antes['con_alternativas']++;
      if ($b['clase'] === 'sin_zona') { $base['sin_zona']++; if ($b['preferencia'] === 'sin_preferencia') $base['sin_preferencia']++; continue; }
      if ($b['clase'] === 'alternativas') {
        $base['con_alternativas']++;
        $n = array_values(array_unique(array_map(fn($l) => $l['barrio_oficial'] ?? $l['texto_original'], $b['lugares'])));
        sort($n);
        $k = implode('|', $n);
        $alt[$k] = $alt[$k] ?? ['lugares' => $n, 'busquedas' => 0];
        $alt[$k]['busquedas']++;
        foreach (array_unique(array_filter(array_column($b['lugares'], 'id_poligono'))) as $id) { $por[$id] = $por[$id] ?? self::fila($id); $por[$id]['en_alternativas']++; }
        continue;
      }
      $base['zona_unica']++;
      $l = $b['lugares'][0];
      if ($l['id_poligono'] === null) {
        $base['pendientes']++;
        $k = $l['clave'] . '|' . $l['estado'];
        $pend[$k] = $pend[$k] ?? ['nombre' => $l['texto_original'], 'clave' => $l['clave'], 'estado' => $l['estado'], 'motivo' => $l['motivo'], 'municipio' => $l['municipio'], 'barrio_ids' => $l['barrio_ids'], 'busquedas' => 0, 'fuentes' => $cero, 'observados' => []];
        if ($pend[$k]['motivo'] !== $l['motivo']) $pend[$k]['motivo'] = self::VARIOS_MOTIVOS;
        $pend[$k]['busquedas']++;
        $pend[$k]['fuentes'][$b['fuente']]++;
        foreach ($l['observados'] as $o) $pend[$k]['observados'][$o] = ['id_poligono' => $o, 'nombre' => self::territorios()[$o]['nombre']];
        continue;
      }
      $base['ubicadas']++;
      $id = $l['id_poligono'];
      $por[$id] = $por[$id] ?? self::fila($id);
      $f = &$por[$id];
      $f['busquedas']++;
      $f['fuentes'][$b['fuente']]++;
      $f['tipos'][$b['tipo'] ?? 'Sin dato'] = ($f['tipos'][$b['tipo'] ?? 'Sin dato'] ?? 0) + 1;
      if (!empty($b['cerrada'])) $f['cierres_vinculados']++;
      foreach ($b['lugares'] as $x) {
        $f['nombres'][$x['texto_original']] = $x['estado'];
        if ($x['estado'] === 'observada') $vistos[$x['clave']][$id] = ['id_poligono' => $id, 'nombre' => $f['nombre']];
      }
      // Si sus nombres se ubicaron de formas distintas, vale la más firme.
      $e = array_values(array_intersect(['coincidencia_exacta', 'alias_aprobado', 'aproximada', 'observada'], array_column($b['lugares'], 'estado')))[0];
      $estados[$e] = ($estados[$e] ?? 0) + 1;
      unset($f);
    }
    foreach ($oferta as $id => $n) { $por[$id] = $por[$id] ?? self::fila($id); $por[$id]['oferta_hoy'] = $n; }
    $bandas = array_map(fn($n) => ['nombre' => $n, 'zonas' => 0, 'busquedas' => 0], self::BANDAS);
    foreach ($por as &$f) {
      $f['participacion_pct'] = $base['zona_unica'] ? round($f['busquedas'] * 100 / $base['zona_unica'], 4) : null;
      $f['banda'] = self::banda($f['busquedas'], $base['zona_unica']);
      if ($f['banda'] !== null) { $bandas[$f['banda']]['zonas']++; $bandas[$f['banda']]['busquedas'] += $f['busquedas']; }
      arsort($f['tipos']);
      $f['tipos'] = array_map(fn($t, $n) => ['tipo' => (string) $t, 'busquedas' => $n], array_keys(array_slice($f['tipos'], 0, 5, true)), array_slice($f['tipos'], 0, 5, true));
      ksort($f['nombres']);
      $f['nombres'] = array_map(fn($t, $e) => ['texto_original' => (string) $t, 'estado' => $e], array_keys($f['nombres']), $f['nombres']);
    }
    unset($f);
    // Dónde cayeron los demás anuncios con ese mismo nombre: ayuda a decidir, pero no la ubica.
    foreach ($pend as &$p) $p['observados'] = array_values($p['observados'] + ($vistos[$p['clave']] ?? []));
    unset($p);
    usort($por, fn($a, $b) => [$b['busquedas'], $b['en_alternativas'], $a['nombre']] <=> [$a['busquedas'], $a['en_alternativas'], $b['nombre']]);
    usort($pend, fn($a, $b) => [$b['busquedas'], $a['nombre']] <=> [$a['busquedas'], $b['nombre']]);
    usort($alt, fn($a, $b) => [$b['busquedas'], $a['lugares']] <=> [$a['busquedas'], $b['lugares']]);
    $bandas['unmatched'] = ['nombre' => self::BANDAS['unmatched'], 'zonas' => count(array_unique(array_column($pend, 'clave'))), 'busquedas' => $base['pendientes']];
    $con = count(array_filter($por, fn($f) => $f['busquedas'] > 0));
    return ['base' => $base, 'antes_de_homologar' => $antes, 'ubicadas_por' => $estados ?: new stdClass(), 'bandas' => $bandas, 'territorios' => $por,
      'sin_demanda_identificada' => count(self::territorios()) - $con, 'pendientes' => $pend, 'alternativas' => array_slice($alt, 0, 60), 'alternativas_total' => count($alt)];
  }

  private static function fila(string $id): array
  {
    $t = self::territorios()[$id];
    return ['id_poligono' => $id, 'nombre' => $t['nombre'], 'tipo' => $t['tipo'], 'localidad' => $t['localidad'], 'busquedas' => 0, 'participacion_pct' => null, 'banda' => null, 'fuentes' => ['declarada' => 0, 'notas' => 0, 'anuncio' => 0],
      'en_alternativas' => 0, 'tipos' => [], 'nombres' => [], 'cierres_vinculados' => 0, 'oferta_hoy' => 0];
  }

  public static function meta(): array
  {
    return [
      'busqueda' => 'Cada búsqueda única cuenta una vez, con sus traslados. No son personas, tareas ni anuncios, y los meses no se suman entre sí: pida el rango completo.',
      'fuentes' => 'declarada: la dijo el cliente en su tarea más reciente. notas: el texto nombra el barrio y falta confirmarlo. anuncio: es el del inmueble por el que preguntó, no una preferencia. Vale la primera que haya, en ese orden.',
      'base' => 'busquedas = zona_unica + con_alternativas + sin_zona. zona_unica = ubicadas + pendientes, y es la base de participacion_pct. en_alternativas no se suma: esas búsquedas van en su propio grupo.',
      'estados' => 'coincidencia_exacta: el mismo nombre. alias_aprobado: otro nombre del mismo barrio, de la lista o aprobado por el equipo. aproximada: un sector de un barrio más grande. observada: por las coordenadas del anuncio. Pendientes: sector_pendiente, zona_amplia, otro_municipio, ambiguo y sin_geometria.',
      'antes_de_homologar' => 'Zonas contadas por su nombre, antes de juntar los que son el mismo territorio.',
      'oferta_hoy' => 'Inmuebles publicados hoy para esa operación (los de arriendo o venta cuentan en las dos). Es la oferta actual, no la del período: no la reste de las búsquedas.',
      'cierres_vinculados' => 'Búsquedas de ese territorio con contrato entregado (Arriendo) o venta registrada (Venta).',
      'tipo' => 'Con tipo=, la base son las búsquedas de ese tipo.',
      'privacidad' => 'Sin clientes, textos ni coordenadas.',
    ];
  }

  // ======================================================================
  //  Lectura
  // ======================================================================

  /** Decisiones del equipo sobre los nombres (panel comercial, ZoneEquivalences). */
  public static function leerDecisiones(mysqli $db): array
  {
    $t = DB_PREFIX . self::DECISIONES;
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
    if (!$r || $r->num_rows === 0) return [];
    $r = $db->query("SELECT id, nombre, municipio, decision, id_poligono, fuente, id_empleado, fecha FROM `{$t}` ORDER BY id");
    return self::decisiones($r ? fetch_all_assoc($r) : []);
  }

  /** Barrio y punto de los inmuebles consultados: [codigo => ['barrio', 'tipo_inmueble', 'punto']]. */
  public static function inmuebles(mysqli $db, array $codigos): array
  {
    $codigos = array_values(array_unique(array_filter(array_map('strval', $codigos), fn($c) => ctype_digit($c) && (int) $c > 0)));
    $out = [];
    foreach (array_chunk($codigos, 500) as $lote) {
      $r = $db->query("SELECT TRIM(codigo) AS codigo, barrio, tipo_inmueble, latitud, longitud FROM " . DB_PREFIX . "jet_cct_inmuebles WHERE TRIM(codigo) IN ('" . implode("','", $lote) . "') ORDER BY _ID");
      foreach ($r ? fetch_all_assoc($r) : [] as $i) $out[$i['codigo']] = ['barrio' => $i['barrio'], 'tipo_inmueble' => $i['tipo_inmueble'], 'punto' => [$i['latitud'], $i['longitud']]];
    }
    return $out;
  }

  /** Inmuebles publicados hoy en cada territorio, por operación. Por su punto o, si no tiene, por el nombre del barrio. */
  public static function ofertaHoy(mysqli $db, string $tema, array $decisiones): array
  {
    $r = $db->query("SELECT TRIM(codigo) AS codigo, estado, tipo_negocio, barrio, latitud, longitud FROM " . DB_PREFIX . "jet_cct_inmuebles WHERE LOWER(TRIM(COALESCE(estado, ''))) LIKE 'p%'");
    $vistos = $out = [];
    foreach ($r ? fetch_all_assoc($r) : [] as $i) {
      $m = OfertaCobertura::modalidad($i['tipo_negocio']);
      if (isset($vistos[$i['codigo']]) || !OfertaCobertura::esPublico((string) $i['estado']) || !in_array($m, [$tema === 'Venta' ? 'venta' : 'arriendo', 'mixta'], true)) continue;
      $vistos[$i['codigo']] = true;
      $num = fn($v) => is_numeric($v = str_replace(',', '.', trim((string) $v))) ? (float) $v : null;
      [$lat, $lng] = [$num($i['latitud']), $num($i['longitud'])];
      $id = ($lat !== null && $lng !== null ? self::enPunto($lat, $lng) : null) ?? self::ubicar((string) $i['barrio'], $decisiones)['id_poligono'];
      if ($id !== null) $out[$id] = ($out[$id] ?? 0) + 1;
    }
    return $out;
  }
}
