<?php
// BarriosMapa.php - Barrios oficiales de Cartagena con su polígono y los barrios del directorio que les corresponden (SKC 2.4A.1).
//
//   GET barrios/poligonos?geometria=1&id=
//
// Los polígonos son los territorios 2025 de MIDAS (Alcaldía de Cartagena), en WGS84 (longitud, latitud): barrios, centros
// poblados y desarrollos urbanísticos. barrios_poligonos.geojson es COPIA de public/assets/data/cartagena-barrios.geojson del
// panel comercial (Mapa de cobertura), que lo genera con tools/build-cartagena-territorios.cjs; los nombres equivalentes son
// los de PropertyMapService::ALIASES. tests/BarriosMapaTest.php compara las dos copias cuando el panel está al lado.
//
// No trae clientes ni direcciones de inmuebles, y no inventa puntos: un barrio sin polígono sale en sin_poligono.

require_once __DIR__ . '/OfertaCobertura.php';

class BarriosMapa
{
  const ARCHIVO = __DIR__ . '/barrios_poligonos.geojson';
  /** Cambia cuando se vuelve a generar el archivo. */
  const VERSION_MAPA = '2026-12-16';
  const MUNICIPIO = ['codigo_dane' => '13001', 'nombre' => 'Cartagena de Indias'];

  /** El mismo barrio, escrito de otra forma => nombre del polígono. */
  const EQUIVALENTES = [
    'bosque' => 'el bosque', 'centro historico' => 'centro', 'ciudad amurallada' => 'centro', 'libano' => 'republica del libano', 'barrio espana' => 'espana', 'el rubi' => 'rubi',
    'el espinal' => 'espinal', 'juan 23' => 'juan xxiii', 'bicentenario' => 'ciudad bicentenario', 'simon bolivar' => 'urbanizacion simon bolivar', 'castillo grande' => 'castillogrande',
    'boca grande' => 'bocagrande', 'isla de baru' => 'baru', 'villa fany' => 'villa fanny',
  ];
  /** Un sector, o un barrio que MIDAS parte en varios => el polígono donde cae la mayoría. La correspondencia es aproximada. */
  const APROXIMADOS = [
    'veinte de julio' => 'veinte de julio sur', 'olaya' => 'olaya herrera comuna 5', 'once de noviembre' => 'olaya herrera comuna 5', 'villa olimpica' => 'olaya herrera comuna 5',
    'la magdalena' => 'olaya herrera comuna 6', 'zarabanda' => 'olaya herrera comuna 6',
  ];

  /** Municipios que el directorio guarda como si fueran barrios de Cartagena. */
  const OTROS_MUNICIPIOS = ['turbaco', 'turbana', 'arjona', 'clemencia', 'santa catalina', 'santa rosa', 'mompox', 'luruaco'];

  // ======================================================================
  //  Reglas (sin base de datos; tests/BarriosMapaTest.php)
  // ======================================================================

  /** Igual que PropertyMapService::normalize del panel. */
  public static function normalizar(string $v): string
  {
    $v = strtr(mb_strtolower(trim($v), 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $v));
  }

  /** @return array{features:array, attribution:string} */
  public static function mapa(): array
  {
    static $mapa = null;
    if ($mapa === null) {
      $mapa = is_file(self::ARCHIVO) ? json_decode((string) file_get_contents(self::ARCHIVO), true) : null;
      if (!is_array($mapa) || empty($mapa['features'])) throw new RuntimeException('Falta barrios_poligonos.geojson en el servidor.');
    }
    return $mapa;
  }

  /** Polígono de un barrio por su nombre: [id_poligono, correspondencia (nombre, equivalente o aproximada)] o null. */
  public static function poligono(string $barrio): ?array
  {
    static $por = null;
    if ($por === null) {
      $por = [];
      foreach (self::mapa()['features'] as $f) $por[self::normalizar($f['properties']['nombre'])] = $por[self::normalizar($f['properties']['nombre'])] ?? $f['properties']['codigo'];
    }
    $k = self::normalizar(strip_tags($barrio));
    if ($k === '') return null;
    if (isset($por[$k])) return [$por[$k], 'nombre'];
    if (isset(self::EQUIVALENTES[$k], $por[self::EQUIVALENTES[$k]])) return [$por[self::EQUIVALENTES[$k]], 'equivalente'];
    if (isset(self::APROXIMADOS[$k], $por[self::APROXIMADOS[$k]])) return [$por[self::APROXIMADOS[$k]], 'aproximada'];
    return null;
  }

  private static function deCartagena(string $ciudad): bool
  {
    $c = self::normalizar($ciudad);
    return $c === '' || strpos($c, 'cartagena') === 0;
  }

  /**
   * Cruza el directorio con el mapa.
   * @param array $directorio [['id', 'barrio', 'ciudad']]
   * @param array $decisiones DemandaTerritorio::leerDecisiones(): lo que el equipo aprobó en el panel para un nombre
   * @return array{por:array, sin_poligono:array, aproximados:array}
   */
  public static function cruzar(array $directorio, array $decisiones = []): array
  {
    $por = $sin = $aprox = [];
    $vistos = [];
    foreach ($directorio as $b) {
      $fila = ['id' => (int) $b['id'], 'barrio' => (string) $b['barrio'], 'clave' => OfertaCobertura::claveBarrio((string) $b['barrio']), 'ciudad' => trim((string) ($b['ciudad'] ?? '')) ?: null];
      $d = $decisiones[self::normalizar($fila['barrio'])] ?? null;
      $vistos[self::normalizar($fila['barrio'])] = true;
      if ($d !== null && $d['decision'] === 'barrio') { $por[$d['id_poligono']][] = $fila + ['correspondencia' => 'aprobada']; continue; }
      if ($d !== null) { $sin[] = $fila + ['motivo' => $d['decision'] === 'otro_municipio' ? 'fuera_de_cartagena' : $d['decision']]; continue; }
      if (!self::deCartagena((string) ($b['ciudad'] ?? '')) || in_array(self::normalizar($fila['barrio']), self::OTROS_MUNICIPIOS, true)) { $sin[] = $fila + ['motivo' => 'fuera_de_cartagena']; continue; }
      $p = self::poligono($fila['barrio']);
      if ($p === null) { $sin[] = $fila + ['motivo' => in_array(self::normalizar($fila['barrio']), DemandaTerritorio::ZONAS_AMPLIAS, true) ? 'zona_amplia' : 'sin_correspondencia']; continue; }
      $por[$p[0]][] = $fila + ['correspondencia' => $p[1]];
      if ($p[1] === 'aproximada') $aprox[] = $fila + ['id_poligono' => $p[0]];
    }
    // Nombres aprobados que no están en el directorio (salen de anuncios o de notas).
    foreach ($decisiones as $k => $d) if ($d['decision'] === 'barrio' && !isset($vistos[$k])) $por[$d['id_poligono']][] = ['id' => null, 'barrio' => (string) $d['nombre'], 'clave' => OfertaCobertura::claveBarrio((string) $d['nombre']), 'ciudad' => null, 'correspondencia' => 'aprobada'];
    return ['por' => $por, 'sin_poligono' => $sin, 'aproximados' => $aprox];
  }

  /** Feature con la geometría siempre como MultiPolygon o Polygon válido y sus barrios del directorio. */
  public static function feature(array $f, array $barrios, bool $geometria): array
  {
    $p = $f['properties'];
    return [
      'type' => 'Feature', 'id' => $p['codigo'],
      'properties' => ['id_poligono' => $p['codigo'], 'nombre' => $p['nombre'], 'tipo' => $p['tipo'], 'municipio' => self::MUNICIPIO, 'localidad' => $p['localidad'] ?: null, 'ucg' => $p['ucg'] ?: null,
        'viviendas' => $p['viviendas'], 'hogares' => $p['hogares'], 'personas' => $p['personas'],
        'barrio_ids' => array_values(array_unique(array_filter(array_column($barrios, 'id'), fn($i) => $i !== null))), 'claves' => array_values(array_unique(array_column($barrios, 'clave'))),
        'correspondencias' => array_map(fn($b) => ['id' => $b['id'], 'barrio' => $b['barrio'], 'correspondencia' => $b['correspondencia']], $barrios)],
      'geometry' => $geometria ? $f['geometry'] : null,
    ];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET barrios/poligonos */
  public static function reporte(): void
  {
    $db = db();
    $t = DB_PREFIX . 'jet_cct_barrios';
    $r = $db->query("SELECT _ID AS id, TRIM(barrio) AS barrio, TRIM(COALESCE(ciudad, '')) AS ciudad FROM `{$t}` WHERE TRIM(COALESCE(barrio, '')) <> '' ORDER BY barrio, _ID");
    if (!$r) json(['success' => false, 'error' => true, 'message' => 'Error consultando el directorio de barrios'], 500);
    $x = self::cruzar(fetch_all_assoc($r), DemandaTerritorio::leerDecisiones($db));
    $con = !in_array(strtolower(trim((string) param('geometria', '1'))), ['0', 'no', 'false'], true);
    $ids = array_filter(array_map('trim', explode(',', (string) param('id', ''))), fn($v) => $v !== '');
    $features = [];
    $sinDirectorio = 0;
    foreach (self::mapa()['features'] as $f) {
      $c = $f['properties']['codigo'];
      if (empty($x['por'][$c])) $sinDirectorio++;
      if ($ids && !in_array($c, $ids, true)) continue;
      $features[] = self::feature($f, $x['por'][$c] ?? [], $con);
    }
    json([
      'type' => 'FeatureCollection', 'success' => true, 'version' => self::VERSION_MAPA, 'generado' => DemandaArriendo::iso(time()),
      'fuente' => ['nombre' => 'MIDAS, Alcaldía de Cartagena (Secretaría de Planeación): división político-administrativa', 'url' => 'https://midas.cartagena.gov.co', 'vigencia' => '2025',
        'poblacion' => 'DANE, Censo Nacional de Población y Vivienda 2018, sumado por manzana', 'atribucion' => self::mapa()['attribution'] ?? null],
      'sistema' => ['codigo' => 'EPSG:4326', 'nombre' => 'WGS84', 'orden' => 'longitud, latitud', 'simplificacion_m' => 2],
      'municipio' => self::MUNICIPIO,
      'resumen' => ['poligonos' => count(self::mapa()['features']), 'poligonos_sin_barrio_en_el_directorio' => $sinDirectorio, 'barrios_del_directorio' => array_sum(array_map('count', $x['por'])) + count($x['sin_poligono']),
        'con_poligono' => array_sum(array_map('count', $x['por'])), 'correspondencia_aproximada' => count($x['aproximados']), 'sin_poligono' => count($x['sin_poligono'])],
      'sin_poligono' => $x['sin_poligono'], 'aproximados' => $x['aproximados'],
      'features' => $features,
      'meta' => [
        'id_poligono' => 'Identificador del territorio en MIDAS (gid) con el prefijo de su capa: b barrio, cp centro poblado, du desarrollo urbanístico. Es el mismo del Mapa de cobertura del panel comercial.',
        'barrio_ids' => 'Los _ID del directorio (barrios/listar?detalle=1) que caen en ese polígono. Puede haber varios, o ninguno.',
        'correspondencia' => 'nombre = el mismo; equivalente = el mismo barrio escrito de otra forma; aprobada = lo decidió el equipo en el panel comercial (con id null si el nombre no está en el directorio); aproximada = un sector, o un barrio que MIDAS parte en varios: no la use para conteos exactos por polígono.',
        'sin_poligono' => 'sin_correspondencia = no hay un territorio con ese nombre; zona_amplia = abarca varios barrios; sin_geometria = se revisó y no tiene polígono; fuera_de_cartagena = es otro municipio, aunque el directorio lo guarde como barrio. No se les asigna un punto ni un polígono.',
        'jurisdiccion' => 'Solo Cartagena. Turbaco, Arjona y los demás municipios no tienen capa aquí.',
        'privacidad' => 'Sin clientes ni direcciones de inmuebles.',
      ],
    ]);
  }
}
