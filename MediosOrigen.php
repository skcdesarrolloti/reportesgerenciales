<?php
// MediosOrigen.php - Qué dice cada medio (origen y canal) y de dónde llegan los clientes y los propietarios. Solo lectura.
//
//   GET reportes/mercadeo/medios      catálogo de medios con su origen, su canal, alias y vigencia
//   GET reportes/mercadeo/origenes    búsquedas o propietarios por origen y canal, por mes, con su resultado
//
// El medio que guarda el panel mezcla dos cosas: «Finca Raíz» dice dónde nos conocieron y «WhatsApp», por dónde escribieron.
// Aquí se separan sin cambiar ningún registro:
// - medios_equivalencias.json: lo que significa cada medio. Copia de resources/medios/equivalencias.json del panel comercial
//   (tests/MediosOrigenTest.php avisa si dejan de ser iguales).
// - wp_scm_medio_equivalences: lo que se corrigió en Configuración › Promoción › Medios (vale la última fila de cada medio).
// - wp_scm_task_origins: lo que se corrigió en una tarea, con soporte y motivo (vale la última).
// - portal_origins: el primer canal de cada búsqueda, que calcula el panel de portales con las llamadas y los contactos de
//   los portales (App\Services\Portals\PortalOrigins).
//
// Orden: corrección de la tarea, primer contacto confirmado y medio de la primera tarea. Si nada lo dice, por confirmar: no se
// supone. No mide qué trajo Mercadeo: campaña, estrategia y área no se registran.

require_once __DIR__ . '/DemandaArriendo.php';

class MediosOrigen
{
  const VERSION = 1;
  const CORRECCIONES_MEDIO = 'scm_medio_equivalences';
  const CORRECCIONES_TAREA = 'scm_task_origins';
  const FUENTES = ['correccion', 'primer_contacto', 'medio_de_la_tarea'];

  // ======================================================================
  //  Reglas (sin base de datos; tests/MediosOrigenTest.php)
  // ======================================================================

  public static function definicion(): array
  {
    static $d = null;
    return $d ?? ($d = json_decode((string) file_get_contents(__DIR__ . '/medios_equivalencias.json'), true));
  }

  /** Llave de comparación, como MedioResolver::key del panel: sin mayúsculas, tildes, espacios ni signos. */
  public static function llave(?string $s): string
  {
    return (string) preg_replace('/[^a-z0-9]+/', '', DemandaArriendo::clave((string) $s));
  }

  /**
   * Catálogo listo para consultar. $medios: filas de scm_medios (id, nombre, slug, aliases JSON, activo); $cambios: filas de
   * scm_medio_equivalences en orden de id. Un medio renombrado o unido conserva lo que significaba su nombre anterior (alias).
   */
  public static function catalogo(array $medios, array $cambios): array
  {
    $d = self::definicion();
    $base = [];
    foreach ($d['medios'] as $nombre => $x) $base[self::llave($nombre)] = [$nombre, $x];
    $corr = [];
    foreach ($cambios as $c) $corr[(string) $c['clave']] = $c;
    $significa = function (array $llaves) use ($base, $corr) {
      foreach ($llaves as $k) if (isset($corr[$k])) {
        return ['origen' => $corr[$k]['origen'] ?: null, 'canal' => $corr[$k]['canal'] ?: null, 'decision' => 'corregido', 'nota' => $corr[$k]['nota'] ?: null, 'desde' => (int) $corr[$k]['fecha']];
      }
      foreach ($llaves as $k) if (isset($base[$k])) {
        [$o, $c, $dec, $nota] = $base[$k][1];
        return ['origen' => $o, 'canal' => $c, 'decision' => $dec, 'nota' => $nota ?: null, 'desde' => null];
      }
      return ['origen' => null, 'canal' => null, 'decision' => 'por_validar', 'nota' => null, 'desde' => null];
    };
    $filas = $por = [];
    foreach ($medios as $m) {
      $alias = json_decode((string) ($m['aliases'] ?? '[]'), true);
      $alias = is_array($alias) ? array_values(array_map('strval', $alias)) : [];
      $fila = ['id' => (int) $m['id'], 'nombre' => (string) $m['nombre'], 'codigo' => (string) $m['slug'], 'alias' => $alias, 'activo' => (int) $m['activo'] === 1]
        + $significa(array_values(array_unique(array_map([self::class, 'llave'], array_merge([$m['nombre'], $m['slug']], $alias)))));
      $n = count($filas);
      $filas[] = $fila;
      // El nombre propio gana al alias de otro medio.
      $por[self::llave($fila['nombre'])] = $n;
    }
    foreach ($filas as $n => $f) foreach (array_merge([$f['codigo']], $f['alias']) as $a) $por += [self::llave($a) => $n];
    // Nombres que escriben otras aplicaciones y no están en la lista.
    foreach ($base as $k => [$nombre]) {
      if (isset($por[$k])) continue;
      $por[$k] = count($filas);
      $filas[] = ['id' => null, 'nombre' => $nombre, 'codigo' => null, 'alias' => [], 'activo' => false] + $significa([$k]);
    }
    return ['filas' => $filas, 'por' => $por];
  }

  /** Medio de la lista que corresponde a un texto guardado; null si está vacío. Un texto desconocido se devuelve igual. */
  public static function medio(array $cat, ?string $texto): ?array
  {
    $texto = trim((string) $texto);
    if ($texto === '') return null;
    $n = $cat['por'][self::llave($texto)] ?? null;
    return $n !== null ? $cat['filas'][$n] : ['id' => null, 'nombre' => $texto, 'codigo' => null, 'alias' => [], 'activo' => false, 'origen' => null, 'canal' => null, 'decision' => 'por_validar', 'nota' => null, 'desde' => null];
  }

  /**
   * Origen y canal de una búsqueda. $medio: el de su primera tarea; $primero: fila de portal_origins de esa tarea o null;
   * $correccion: la última de sus tareas o null.
   */
  public static function resolver(array $cat, ?string $medio, ?array $primero, ?array $correccion): array
  {
    $d = self::definicion();
    $m = self::medio($cat, $medio);
    $estado = $primero === null ? 'sin_calcular' : (['ambiguous' => 'sin_confirmar', 'pending' => 'sin_contacto'][$primero['status'] ?? ''] ?? 'confirmado');
    $p = $estado === 'confirmado' ? self::medio($cat, $primero['first_channel'] ?? null) : null;
    $asiste = [];
    foreach (json_decode((string) ($primero['assisting'] ?? ''), true) ?: [] as $a) {
      $x = self::medio($cat, is_string($a) ? $a : null);
      if ($x !== null && $x['nombre'] !== ($p['nombre'] ?? null)) $asiste[$x['nombre']] = true;
    }
    $elegir = function (string $campo) use ($correccion, $p, $m) {
      if ($correccion !== null) return [$correccion[$campo] ?: null, 'correccion'];
      if (($p[$campo] ?? null) !== null) return [$p[$campo], 'primer_contacto'];
      if (($m[$campo] ?? null) !== null) return [$m[$campo], 'medio_de_la_tarea'];
      return [null, null];
    };
    [$o, $fo] = $elegir('origen');
    [$c, $fc] = $elegir('canal');
    $fam = $o !== null ? ($d['origenes'][$o][1] ?? null) : null;
    return [
      'medio' => $m['nombre'] ?? null,
      'medio_primer_contacto' => $p['nombre'] ?? null,
      'primer_contacto' => ['estado' => $p === null && $estado === 'confirmado' ? 'sin_contacto' : $estado, 'asistencias' => array_keys($asiste)],
      'origen' => ['codigo' => $o, 'nombre' => $o !== null ? ($d['origenes'][$o][0] ?? $o) : null, 'familia' => $fam, 'fuente' => $fo],
      'canal_contacto' => ['codigo' => $c, 'nombre' => $c !== null ? ($d['canales'][$c] ?? $c) : null, 'fuente' => $fc],
    ];
  }

  /**
   * Cuadro por origen y por canal. $casos: [['mes', 'origen' => resolver()['origen'], 'canal' => …, 'medio', 'resultados' =>
   * [clave => bool]]]. Cada caso cuenta una vez; lo que no se sabe va en «por confirmar» con el medio que lo dejó así.
   */
  public static function resumen(array $casos): array
  {
    $origenes = $canales = $meses = $sin = [];
    $total = ['casos' => 0, 'con_origen' => 0, 'con_canal' => 0, 'corregidos' => 0, 'por_primer_contacto' => 0];
    $claves = $casos ? array_keys($casos[0]['resultados']) : [];
    $cero = ['casos' => 0] + array_fill_keys($claves, 0);
    $totalRes = array_fill_keys($claves, 0);
    foreach ($casos as $x) {
      $total['casos']++;
      $o = $x['origen']['codigo'];
      $c = $x['canal']['codigo'];
      $total['con_origen'] += $o !== null ? 1 : 0;
      $total['con_canal'] += $c !== null ? 1 : 0;
      $total['corregidos'] += $x['origen']['fuente'] === 'correccion' ? 1 : 0;
      $total['por_primer_contacto'] += $x['origen']['fuente'] === 'primer_contacto' ? 1 : 0;
      $ko = $o ?? '';
      $origenes[$ko] = $origenes[$ko] ?? ['codigo' => $o, 'nombre' => $x['origen']['nombre'] ?? 'Por confirmar', 'familia' => $x['origen']['familia']] + $cero;
      $origenes[$ko]['casos']++;
      foreach ($x['resultados'] as $k => $si) if ($si) { $origenes[$ko][$k]++; $totalRes[$k]++; }
      $kc = $c ?? '';
      $canales[$kc] = $canales[$kc] ?? ['codigo' => $c, 'nombre' => $x['canal']['nombre'] ?? 'Por confirmar', 'casos' => 0];
      $canales[$kc]['casos']++;
      $meses[$x['mes']] = $meses[$x['mes']] ?? ['mes' => $x['mes'], 'casos' => 0, 'con_origen' => 0, 'con_canal' => 0];
      $meses[$x['mes']]['casos']++;
      if ($o !== null) $meses[$x['mes']]['con_origen']++;
      if ($c !== null) $meses[$x['mes']]['con_canal']++;
      if ($o === null) $sin[$x['medio'] ?? 'Sin medio'] = ($sin[$x['medio'] ?? 'Sin medio'] ?? 0) + 1;
    }
    // Por confirmar siempre al final, aunque sea el mayor.
    $orden = fn($a, $b) => [$a['codigo'] === null, -$a['casos'], $a['nombre']] <=> [$b['codigo'] === null, -$b['casos'], $b['nombre']];
    usort($origenes, $orden);
    usort($canales, $orden);
    ksort($meses);
    arsort($sin);
    return ['total' => $total + $totalRes, 'origenes' => $origenes, 'canales' => $canales, 'por_mes' => array_values($meses),
      'por_confirmar' => array_map(fn($m, $n) => ['medio' => (string) $m, 'casos' => $n], array_keys($sin), $sin)];
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** GET reportes/mercadeo/medios */
  public static function medios()
  {
    DemandaArriendo::alcance();
    $db = db();
    $cat = self::cargar($db);
    $d = self::definicion();
    $nombre = fn(?string $o) => $o !== null ? ['codigo' => $o, 'nombre' => $d['origenes'][$o][0], 'familia' => $d['origenes'][$o][1]] : null;
    $medios = array_map(fn($m) => [
      'id' => $m['id'], 'nombre' => $m['nombre'], 'codigo' => $m['codigo'], 'utm' => $m['codigo'], 'alias' => $m['alias'], 'en_la_lista' => $m['id'] !== null, 'activo' => $m['activo'],
      'origen' => $nombre($m['origen']), 'canal' => $m['canal'] !== null ? ['codigo' => $m['canal'], 'nombre' => $d['canales'][$m['canal']]] : null,
      'decision' => $m['decision'], 'nota' => $m['nota'], 'corregido_en' => $m['desde'] !== null ? DemandaArriendo::iso($m['desde']) : null,
    ], $cat['filas']);
    json([
      'success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()), 'version_equivalencias' => $d['version'],
      'huella' => substr(hash('sha256', json_encode($medios, JSON_UNESCAPED_UNICODE)), 0, 16),
      'medios' => $medios,
      'origenes' => array_map(fn($k, $o) => ['codigo' => $k, 'nombre' => $o[0], 'familia' => $o[1]], array_keys($d['origenes']), $d['origenes']),
      'canales' => array_map(fn($k, $n) => ['codigo' => $k, 'nombre' => $n], array_keys($d['canales']), $d['canales']),
      'familias' => $d['familias'],
      'meta' => [
        'medio' => 'Lo que se guarda en llamadas, tareas, estudios, cierres y contratos. No cambia. Los inactivos siguen saliendo para leer lo histórico; en_la_lista = false son nombres que escriben otras aplicaciones.',
        'equivalencia' => 'origen y canal dicen cómo leer el medio. null = ese medio no lo dice. decision: conservar, homologar, historico, por_validar o corregido (en Configuración del panel comercial).',
        'pendiente' => ['estrategia, campaña y quién generó la oportunidad: el panel no los registra', 'distribución pagada u orgánica como dato propio (hoy solo en la nota)'],
      ],
    ]);
  }

  /** GET reportes/mercadeo/origenes */
  public static function origenes()
  {
    if (DemandaArriendo::alcance()['rol'] !== 'gerencia') {
      json(['success' => false, 'error' => true, 'message' => 'Este informe es para gerencia y mercadeo (token con rol gerencia o sesión de administrador).'], 403);
    }
    $db = db();
    $hoy = date('Y-m-d');
    $desde = trim((string) param('desde', '')) ?: date('Y') . '-01-01';
    $hasta = trim((string) param('hasta', '')) ?: $hoy;
    foreach ([$desde, $hasta] as $f) {
      $x = DateTimeImmutable::createFromFormat('!Y-m-d', $f);
      if (!$x || $x->format('Y-m-d') !== $f) json(['success' => false, 'error' => true, 'message' => 'desde y hasta van como AAAA-MM-DD.'], 400);
    }
    if ($hasta < $desde) json(['success' => false, 'error' => true, 'message' => 'hasta no puede ser anterior a desde.'], 400);
    $hasta = min($hasta, $hoy);
    $tema = ['' => 'Arriendo', 'arriendo' => 'Arriendo', 'venta' => 'Venta', 'captacion' => 'Captacion'][DemandaArriendo::clave((string) param('tema', 'Arriendo'))] ?? null;
    if ($tema === null) json(['success' => false, 'error' => true, 'message' => 'tema debe ser Arriendo, Venta o Captacion.'], 400);
    $cat = self::cargar($db);
    $casos = $tema === 'Captacion' ? self::casosCaptacion($db, $desde, $hasta) : self::casosBusqueda($db, $cat, $tema, $desde, $hasta);
    require_once __DIR__ . '/ReferidosVerificados.php';
    $referidos = ReferidosVerificados::bloque($db, $casos, $tema, (string) param('detalle', '') === 'referidos', max(1, (int) param('pagina', 1)), max(1, min(ReferidosVerificados::LIMITE, (int) param('limite', 200) ?: 200)));
    json([
      'success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso(time()),
      'filters' => ['tema' => $tema, 'desde' => $desde, 'hasta' => $hasta],
      'unidad' => $tema === 'Captacion' ? 'oportunidad de propietario' : 'búsqueda',
    ] + self::resumen($casos) + $referidos + [
      'meta' => [
        'unidad' => $tema === 'Captacion' ? 'Cada tarea de Captación o Recaptación, como en reportes/mercadeo/oportunidades (una por inmueble si la tarea tiene varios), por fecha de creación.'
          : 'Búsquedas por fecha de creación, sin captaciones ni duplicados: una tarea trasladada y la que la reemplaza son una.',
        'origen' => 'Dónde nos conocieron: la corrección de la tarea, el primer contacto confirmado o el medio de la primera tarea, en ese orden.',
        'canal' => 'Por dónde escribieron o llamaron. La mayoría de los medios no lo dicen: queda por confirmar.',
        'por_confirmar' => 'Medios que dejaron el origen sin saber. «WhatsApp» o «Correo» dicen el canal, no cómo nos conocieron.',
        'resultados' => $tema === 'Captacion' ? 'captadas incluye las publicadas. Sin las descartadas por repetidas o trasladadas.' : ($tema === 'Venta' ? 'vendidas: con la venta registrada en el inmueble.' : 'con_estudio y entregadas (con contrato vinculado): el mejor resultado de las tareas de la búsqueda.') . ' Las recientes todavía pueden tenerlo.',
        'referidos' => 'Quién recomendó lo anota el panel comercial y lo verifica otra persona. referidos_verificados: un caso, un aliado. Ausente = nadie ha revisado los de este período; vacío = se revisó y ninguno quedó comprobado. En referidos_conciliacion, casos cuenta tareas o búsquedas y unidades cuenta inmuebles: las unidades son las que cuadran con origenes[].',
        'mercadeo' => 'No dice qué trajo Mercadeo: campaña, estrategia y área no se registran.',
      ],
    ]);
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  public static function cargar(mysqli $db): array
  {
    $p = DB_PREFIX;
    $medios = self::existe($db, "{$p}scm_medios") ? self::q($db, "SELECT id, nombre, slug, aliases, activo FROM {$p}scm_medios ORDER BY orden, id") : [];
    $t = $p . self::CORRECCIONES_MEDIO;
    return self::catalogo($medios, self::existe($db, $t) ? self::q($db, "SELECT clave, origen, canal, nota, fecha FROM {$t} ORDER BY id") : []);
  }

  /** Última corrección de cada tarea: [id_ticket => fila]. */
  public static function correcciones(mysqli $db, array $ids): array
  {
    $t = DB_PREFIX . self::CORRECCIONES_TAREA;
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids || !self::existe($db, $t)) return [];
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (self::q($db, "SELECT id, id_ticket, origen, canal, fecha FROM {$t} WHERE id_ticket IN (" . implode(',', $lote) . ') ORDER BY id') as $r) $out[(int) $r['id_ticket']] = $r;
    }
    return $out;
  }

  /** Primer canal de cada tarea según el panel de portales: [ticket_id => fila]. */
  public static function primeros(mysqli $db, array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids || !self::existe($db, 'portal_origins')) return [];
    $out = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      foreach (self::q($db, 'SELECT ticket_id, first_channel, first_on, first_has_time, assisting, status FROM portal_origins WHERE ticket_id IN (' . implode(',', $lote) . ')') as $r) $out[(int) $r['ticket_id']] = $r;
    }
    return $out;
  }

  /**
   * Origen y canal de varias tareas, el mismo para todas las de una búsqueda: [_ID => resolver() + medio de esa tarea].
   * $filas: _ID y medio; $busquedas: DemandaArriendo::busquedas.
   */
  public static function deTareas(mysqli $db, array $cat, array $filas, array $busquedas): array
  {
    $cadenas = $todas = [];
    foreach ($filas as $t) foreach ($cadenas[(int) $t['_ID']] = DemandaRequisitos::cadena((int) $t['_ID'], $busquedas) as $x) $todas[$x] = true;
    $ids = array_keys($todas);
    $medio = [];
    foreach ($filas as $t) $medio[(int) $t['_ID']] = $t['medio'] ?? null;
    // La primera tarea de la búsqueda puede ser de otro período.
    $faltan = array_values(array_diff($ids, array_keys($medio)));
    foreach (array_chunk($faltan, 1000) as $lote) {
      foreach (self::q($db, 'SELECT _ID, medio FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', $lote) . ')') as $r) $medio[(int) $r['_ID']] = $r['medio'];
    }
    $primeros = self::primeros($db, array_map(fn($c) => $c[0], $cadenas));
    $corr = self::correcciones($db, $ids);
    $out = [];
    foreach ($cadenas as $id => $cadena) {
      $ultima = null;
      foreach ($cadena as $x) if (isset($corr[$x]) && ($ultima === null || (int) $corr[$x]['id'] > (int) $ultima['id'])) $ultima = $corr[$x];
      $r = self::resolver($cat, $medio[$cadena[0]] ?? null, $primeros[$cadena[0]] ?? null, $ultima);
      $r['medio'] = self::medio($cat, $medio[$id] ?? null)['nombre'] ?? null;
      $out[$id] = $r;
    }
    return $out;
  }

  private static function casosBusqueda(mysqli $db, array $cat, string $tema, string $desde, string $hasta): array
  {
    $u = DemandaArriendo::tareasDelPeriodo($db, $tema, $desde, $hasta);
    $origen = self::deTareas($db, $cat, $u['filas'], $u['busquedas']);
    $logro = $tema === 'Venta' ? 'vendidas' : 'entregadas';
    // Una compra no pasa por estudio de aseguradora.
    $cero = $tema === 'Venta' ? ['vendidas' => false] : ['con_estudio' => false, 'entregadas' => false];
    $b = [];
    foreach ($u['filas'] as $t) {
      $id = (int) $t['_ID'];
      $k = $u['busquedas'][$id]['origen'] ?? $id;
      $ts = DemandaArriendo::ts($t['fecha'] ?? null) ?? DemandaArriendo::ts($t['cct_created'] ?? null);
      if ($ts === null) continue;
      if (!isset($b[$k]) || $ts < $b[$k]['ts']) {
        $b[$k] = ['caso' => (int) $k, 'tareas' => $b[$k]['tareas'] ?? [], 'inmueble' => $b[$k]['inmueble'] ?? null, 'ts' => $ts, 'mes' => self::mes($ts), 'medio' => $origen[$id]['medio'], 'origen' => $origen[$id]['origen'], 'canal' => $origen[$id]['canal_contacto'], 'resultados' => $b[$k]['resultados'] ?? $cero];
      }
      if ($tema !== 'Venta' && (int) $t['estudios'] > 0) $b[$k]['resultados']['con_estudio'] = true;
      $b[$k]['tareas'] = array_values(array_unique(array_merge($b[$k]['tareas'], DemandaRequisitos::cadena($id, $u['busquedas']))));
      $inmueble = (int) trim((string) ($t['id_inmueble'] ?? ''));
      if ($inmueble > 0 && ($b[$k]['inmueble'] === null || (int) $t['vinculado'] === 1)) $b[$k]['inmueble'] = $inmueble;
      if ((int) $t['vinculado'] === 1) $b[$k]['resultados'][$logro] = true;
    }
    return array_values($b);
  }

  private static function casosCaptacion(mysqli $db, string $desde, string $hasta): array
  {
    require_once __DIR__ . '/MercadeoOportunidades.php';
    $out = [];
    foreach (MercadeoOportunidades::delPeriodo($db, $desde, $hasta) as $o) {
      $e = $o['gestion']['estado'];
      if ($e === 'descartada') continue;
      $p = $o['procedencia'];
      $id = (int) $o['id_ticket_captacion'];
      $out[] = ['caso' => $id, 'tareas' => [$id], 'inmueble' => (int) $o['ref'] ?: null, 'recaptacion' => $o['resultado']['tipo_captacion'] !== null ? $o['resultado']['tipo_captacion'] !== 'nueva' : null, 'mes' => self::mes($o['_ts']['creada_en']), 'medio' => $p['canal'], 'origen' => $p['origen'], 'canal' => $p['canal_contacto'],
        'resultados' => ['en_gestion' => in_array($e, ['en_gestion', 'pausada'], true), 'perdidas' => $e === 'perdida', 'captadas' => in_array($e, ['captada', 'publicada'], true), 'publicadas' => $e === 'publicada']];
    }
    return $out;
  }

  private static function mes(int $ts): string
  {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(DemandaArriendo::ZONA))->format('Y-m');
  }

  private static function existe(mysqli $db, string $tabla): bool
  {
    $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    return $r && $r->num_rows > 0;
  }

  private static function q(mysqli $db, string $sql): array
  {
    $res = $db->query($sql);
    if (!$res) json(['success' => false, 'error' => true, 'message' => 'Error consultando el origen de las tareas', 'detail' => $db->error], 500);
    return fetch_all_assoc($res);
  }
}
