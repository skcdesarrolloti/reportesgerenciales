<?php
// DatosPorTipo.php - Terreno ofrecido de los lotes y datos que dependen del tipo de inmueble, para reportes/oferta/cobertura
// (SKC 3.1.9.5). Solo lectura.
//
// Los guarda el panel comercial (src/Commercial/PropertyData/PropertyTypeData.php) en wp_scm_property_land y
// wp_scm_property_type_data: solo agregan filas y vale la última. Un cambio de columnas o de valores va en los dos. El piso está en
// la ficha web; el ascensor y la entrada de camiones marcados en las características también cuentan. Lo que no se sabe sale null: nunca «no» ni cero.
// docs/lotes-y-datos-por-tipo.md

require_once __DIR__ . '/TerrenoOfrecido.php';

class DatosPorTipo
{
  const TERRENO = 'scm_property_land';
  const DATOS = 'scm_property_type_data';
  const CON_TERRENO = ['lote', 'casa lote', 'finca'];
  const MEDIDAS = ['frente_m', 'altura_m'];
  const SI_NO = ['acceso_carga', 'ascensor', 'administracion_incluida'];

  /** Agrega datos_tipo a los inmuebles de OfertaCobertura::cargar. */
  public static function completar(mysqli $db, array $inmuebles): array
  {
    $p = DB_PREFIX;
    $terreno = $datos = $pisos = [];
    if (CalidadAtencion::existe($db, $p . self::TERRENO)) foreach (CalidadAtencion::q($db, "SELECT * FROM `{$p}" . self::TERRENO . '` ORDER BY id') as $f) $terreno[(string) $f['codigo']][] = $f;
    if (CalidadAtencion::existe($db, $p . self::DATOS)) foreach (CalidadAtencion::q($db, "SELECT * FROM `{$p}" . self::DATOS . '` ORDER BY id') as $f) $datos[(string) $f['codigo']][(string) $f['campo']] = $f;
    foreach (CalidadAtencion::q($db, "SELECT post_id, meta_value FROM {$p}postmeta WHERE meta_key = 'piso' AND meta_value <> ''") as $f) $pisos[(string) $f['post_id']] = $f['meta_value'];
    $conjuntos = self::conjuntos($terreno);
    foreach ($inmuebles as &$i) $i['datos_tipo'] = self::deInmueble($i, $terreno[$i['codigo']] ?? [], $datos[$i['codigo']] ?? [], $pisos[$i['codigo']] ?? null, $conjuntos[$i['codigo']] ?? '');
    unset($i);
    return $inmuebles;
  }

  /** Lotes que van en el conjunto de otro: código => el que los lleva. */
  public static function conjuntos(array $terreno): array
  {
    $out = [];
    foreach ($terreno as $codigo => $filas) {
      $ultima = [];
      foreach ($filas as $f) $ultima[(string) $f['operacion']] = $f;
      foreach ($ultima as $f) if ((string) $f['alcance'] === 'conjunto') foreach (self::codigos($f['codigos']) as $c) if ($c !== (string) $codigo) $out[$c] = (string) $codigo;
    }
    return $out;
  }

  /** Lo que sale de un inmueble, sin su código ni el de los otros lotes: van como ref. */
  public static function deInmueble(array $i, array $filas, array $datos, $piso, string $conjuntoDe): array
  {
    $dia = fn($ts) => (int) $ts > 0 ? date('Y-m-d', (int) $ts) : null;
    $terreno = null;
    $r = null;
    if (self::tieneTerreno($i['tipo'] ?? null)) {
      $precios = [];
      if (($i['modalidad'] ?? '') !== 'venta') $precios['arriendo'] = $i['canon'] ?? null;
      if (($i['modalidad'] ?? '') !== 'arriendo') $precios['venta'] = $i['precio_venta'] ?? null;
      $area = self::medida($i['area_terreno'] ?? null);
      $r = TerrenoOfrecido::resolver($area, $precios, $filas, $conjuntoDe);
      $linea = fn($x) => ['estado' => $x['estado'], 'validado' => $x['estado'] === 'validado', 'area_ofrecida_m2' => $x['ofrecida'], 'alcance' => $x['alcance'], 'base_precio' => $x['base'],
        'fuente' => ($x['fila']['fuente'] ?? '') ?: null, 'fecha_validacion' => $x['estado'] === 'validado' ? $dia($x['fila']['fecha']) : null, 'version' => $x['fila'] !== null ? (int) $x['fila']['id'] : null,
        'vinculados' => $x['fila'] !== null ? array_map(fn($c) => OfertaCobertura::ref($c), self::codigos($x['fila']['codigos'])) : []];
      $terreno = ['estado' => $r['estado'], 'superficie_ficha_m2' => $area, 'conjunto_de' => $conjuntoDe !== '' ? OfertaCobertura::ref($conjuntoDe) : null, 'moneda' => 'COP',
        'por_operacion' => array_map($linea, $r['lineas'])];
    }
    $uno = $terreno !== null ? array_values($terreno['por_operacion'])[0] : null;
    $validado = $r !== null && $r['validado'];
    $na = [];
    $out = [
      'area_terreno_ofrecida_m2' => $r['ofrecida'] ?? null, 'terreno_validado' => $validado, 'area_terreno_total_m2' => $r['total'] ?? null,
      'alcance_oferta' => $r['alcance'] ?? null, 'base_precio' => $r['base'] ?? null,
      'fuente_terreno' => $validado ? $uno['fuente'] : null, 'fecha_validacion_terreno' => $validado ? $uno['fecha_validacion'] : null,
      'terreno' => $terreno,
      'piso' => ctype_digit(trim((string) $piso)) ? (int) trim((string) $piso) : null,
    ];
    foreach (self::MEDIDAS as $c) {
      $v = (string) ($datos[$c]['valor'] ?? '');
      if ($v === 'no_aplica') $na[$c] = (string) $datos[$c]['motivo'];
      $out[$c] = self::medida($v);
    }
    foreach (self::SI_NO as $c) {
      $v = (string) ($datos[$c]['valor'] ?? '');
      if ($v === 'no_aplica') $na[$c] = (string) $datos[$c]['motivo'];
      if ($v === '' && !empty($i[['ascensor' => 'ascensor_ficha', 'acceso_carga' => 'carga_ficha'][$c] ?? ''])) $v = 'Si';
      $out[$c] = ['Si' => true, 'No' => false][$v] ?? null;
    }
    return $out + ['no_aplica' => $na ?: new stdClass()];
  }

  /** Lotes, casas lote y fincas disponibles al corte. Un mixto está en las dos líneas y una vez en el total. */
  public static function resumen(array $inmuebles): array
  {
    $suyos = array_values(array_filter($inmuebles, fn($i) => $i['situacion'] === 'disponible' && ($i['datos_tipo']['terreno'] ?? null) !== null));
    $medir = function (array $lista) {
      $con = fn($f) => count(array_filter($lista, $f));
      $estados = array_count_values(array_map(fn($i) => $i['datos_tipo']['terreno']['estado'], $lista));
      return ['total' => count($lista), 'con_superficie_en_la_ficha' => $con(fn($i) => $i['datos_tipo']['terreno']['superficie_ficha_m2'] !== null), 'validados' => $con(fn($i) => $i['datos_tipo']['terreno_validado']),
        'con_area_construida_o_privada' => $con(fn($i) => $i['area'] !== null), 'por_estado' => $estados ?: new stdClass()];
    };
    $lotes = array_values(array_filter($suyos, fn($i) => DemandaArriendo::clave((string) $i['tipo']) === 'lote'));
    return ['todos' => $medir($suyos), 'lotes' => $medir($lotes) + ['arriendo' => $medir(array_values(array_filter($lotes, fn($i) => $i['modalidad'] !== 'venta'))), 'venta' => $medir(array_values(array_filter($lotes, fn($i) => $i['modalidad'] !== 'arriendo')))]];
  }

  public static function tieneTerreno($tipo): bool
  {
    return in_array(DemandaArriendo::clave((string) $tipo), self::CON_TERRENO, true);
  }

  /** «1.875», «1.875,5» y «1875.5», como en el panel (MarketStatsService::number). null si no hay o es cero. */
  public static function medida($raw): ?float
  {
    $s = str_replace(['$', ' ', "\u{00A0}"], '', trim((string) $raw));
    $c = strrpos($s, ',');
    $d = strrpos($s, '.');
    if ($c !== false && $d !== false) $s = $c > $d ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
    elseif ($c !== false) $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
    elseif ($d !== false && substr_count($s, '.') > 1) $s = str_replace('.', '', $s);
    return is_numeric($s) && (float) $s > 0 ? round((float) $s, 2) : null;
  }

  private static function codigos($v): array
  {
    return array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn($x) => $x !== ''));
  }
}
