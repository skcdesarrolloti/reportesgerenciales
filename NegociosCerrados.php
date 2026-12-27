<?php
// NegociosCerrados.php - Contratos entregados y ventas cerradas con su valor real por m² (SKC 2.4B.1). Solo lectura.
//
//   GET reportes/negocios/cerrados?linea=&year=&month_from=&month_to=&id_empleado=&rol=&incluir_negocios=&ejemplos=
//
// Una fila por negocio: contrato de arrendamiento entregado (jet_cct_contratos_arrendamiento, sin los desistidos) o venta
// registrada (jet_cct_inmuebles_vendidos). Los valores son los del cierre, no los de la ficha ni los del contrato de hoy:
// - Canon y administración: los de la hoja de cierre; si no están, los del mandato firmado. El contrato se reescribe con cada
//   incremento anual, así que solo se usa si aún no ha cumplido un año.
// - Área: la construida del mandato firmado. En venta, la de la ficha en la fecha de la venta, si el historial de cambios del
//   panel (scm_property_changes) permite saberla.
// - Amoblado: lo que dice el inventario de entrega de ese contrato (jet_cct_inventario), nunca la ficha de hoy, el precio ni las fotos.
// - Lo que no se sabe al cierre va en null. La ficha de hoy se entrega aparte (…_ficha_hoy) y nunca entra en el valor por m².

require_once __DIR__ . '/BarriosMapa.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/OfertaCompatible.php';
require_once __DIR__ . '/CalidadAtencion.php';
require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/MediosOrigen.php';
require_once __DIR__ . '/VentasConciliadas.php';
require_once __DIR__ . '/CaptacionesEventos.php';

class NegociosCerrados
{
  const VERSION = 1;
  const LINEAS = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];
  const CANON_MAXIMO = 50000000;
  const AREA_MAXIMA = 20000;
  /** Con menos negocios, la mediana de un grupo es orientativa. */
  const MUESTRA = 5;
  const AREA_DEFINICION = 'area_construida';

  // ======================================================================
  //  Reglas (sin base de datos; tests/NegociosCerradosTest.php)
  // ======================================================================

  /** Área en m². «1.250» son mil doscientos cincuenta; «57,6» y «57.6», cincuenta y siete con seis. */
  public static function area($raw): ?float
  {
    $s = str_replace([' ', 'm²', 'm2', 'M2'], '', trim((string) $raw));
    if (preg_match('/^\d{1,3}[.,]\d{3}$/', $s)) $s = str_replace(['.', ','], '', $s);
    $s = str_replace(',', '.', $s);
    if (!is_numeric($s) || (float) $s <= 0 || (float) $s > self::AREA_MAXIMA) return null;
    return round((float) $s, 2);
  }

  /** Canon y administración pactados: [canon, administración|null, fuente|null]. */
  public static function canonPactado(array $x, int $entrega, int $ahora): array
  {
    $valido = fn($v) => ($n = OfertaCobertura::numero($v)) !== null && $n <= self::CANON_MAXIMO ? $n : null;
    foreach ([['hoja_de_cierre', $x['hoja_canon'] ?? null, $x['hoja_admin'] ?? null], ['mandato', $x['mandato_canon'] ?? null, $x['mandato_admin'] ?? null],
      ['contrato', $ahora - $entrega < 330 * 86400 && (int) ($x['incremento'] ?? 0) <= 0 ? $x['contrato_canon'] ?? null : null, $x['contrato_admin'] ?? null]] as [$fuente, $canon, $admin]) {
      if (($c = $valido($canon)) === null) continue;
      return [$c, self::administracion($admin), $fuente];
    }
    return [null, null, null];
  }

  /** 0 = el negocio no la tiene («No aplica» o 0); null = no se escribió. */
  public static function administracion($raw): ?int
  {
    $s = trim((string) $raw);
    if ($s === '') return null;
    return OfertaCobertura::numero($s) ?? 0;
  }

  /** Mediana y cuartiles de una lista. */
  public static function cuantil(array $v, float $q): ?float
  {
    $v = array_values(array_filter($v, fn($x) => $x !== null));
    if (!$v) return null;
    sort($v);
    $p = (count($v) - 1) * $q;
    $i = (int) floor($p);
    return $v[$i] + (($v[$i + 1] ?? $v[$i]) - $v[$i]) * ($p - $i);
  }

  private static function redondo(?float $v): ?int
  {
    return $v === null ? null : (int) round($v);
  }

  /** Lo que se dice de un grupo de negocios. */
  public static function medir(array $filas): array
  {
    $m2 = array_column($filas, 'valor_m2');
    $n = count(array_filter($m2, fn($v) => $v !== null));
    $dias = array_column($filas, 'dias_desde_solicitud');
    return ['negocios' => count($filas), 'observaciones' => $n, 'mediana_m2' => self::redondo(self::cuantil($m2, 0.5)), 'cuartil_1_m2' => self::redondo(self::cuantil($m2, 0.25)), 'cuartil_3_m2' => self::redondo(self::cuantil($m2, 0.75)),
      'muestra_suficiente' => $n >= self::MUESTRA, 'mediana_canon' => self::redondo(self::cuantil(array_column($filas, 'canon_mensual'), 0.5)), 'mediana_precio_venta' => self::redondo(self::cuantil(array_column($filas, 'precio_venta'), 0.5)),
      'mediana_dias_desde_solicitud' => self::redondo(self::cuantil($dias, 0.5)), 'con_dias' => count(array_filter($dias, fn($v) => $v !== null))];
  }

  /** Grupos por unas columnas, de más a menos observaciones. */
  public static function agrupar(array $filas, array $columnas): array
  {
    $g = [];
    foreach ($filas as $f) {
      $clave = array_intersect_key($f, array_flip($columnas));
      $k = json_encode($clave, JSON_UNESCAPED_UNICODE);
      $g[$k] = $g[$k] ?? ['clave' => $clave, 'filas' => []];
      $g[$k]['filas'][] = $f;
    }
    $out = array_map(fn($x) => $x['clave'] + self::medir($x['filas']), array_values($g));
    usort($out, fn($a, $b) => [$b['observaciones'], $b['negocios'], json_encode($a)] <=> [$a['observaciones'], $a['negocios'], json_encode($b)]);
    return $out;
  }

  /** Por barrio: los escritos de dos formas van juntos (mismo polígono o misma clave), con la forma más usada. */
  public static function porBarrio(array $filas): array
  {
    $g = [];
    foreach ($filas as $f) $g[$f['id_poligono'] ?? 'clave:' . $f['clave_barrio']][] = $f;
    $out = [];
    foreach ($g as $x) {
      $nombres = array_count_values(array_filter(array_column($x, 'barrio')));
      arsort($nombres);
      $nombre = array_key_first($nombres);
      $out[] = ['barrio' => $nombre !== null ? (string) $nombre : null, 'clave_barrio' => $nombre !== null ? OfertaCobertura::claveBarrio((string) $nombre) : null, 'id_poligono' => $x[0]['id_poligono']] + self::medir($x) + ['amoblamiento' => self::gruposAmoblado($x)];
    }
    usort($out, fn($a, $b) => [$b['observaciones'], $b['negocios'], (string) $a['barrio']] <=> [$a['observaciones'], $a['negocios'], (string) $b['barrio']]);
    return $out;
  }

  /**
   * Si se entregó amoblado: true, false, 'parcial' o null, con qué se sabe. En arriendo manda el inventario de entrega del mismo
   * contrato; si dice amoblado y no lista ni un mueble, o al revés, se contradice y queda por confirmar. Sin inventario, o en venta,
   * solo sirve la ficha de ese día si el historial de cambios la prueba.
   * @param string|null $ficha Si | No | null: la ficha en la fecha del negocio, si se puede comprobar
   */
  public static function amoblamiento(array $x, bool $venta, ?string $ficha): array
  {
    $dar = fn($v, ?string $fuente, ?int $fecha, ?string $motivo, ?string $id = null) => ['amoblado' => $v, 'amoblamiento_estado' => $v === null ? 'por_confirmar' : 'confirmado', 'amoblamiento_fuente' => $fuente,
      'amoblamiento_fecha' => $fecha ? DemandaArriendo::iso($fecha) : null, 'amoblamiento_evidencia' => $id, 'motivo_pendiente' => $motivo];
    $deFicha = fn(string $motivo) => $ficha !== null ? $dar($ficha === 'Si', 'ficha_al_cierre', (int) $x['ejecucion'], null) : $dar(null, null, null, $motivo);
    if ($venta) return $deFicha('venta_sin_comprobar');
    $id = (int) ($x['inventario'] ?? 0);
    if ($id <= 0) return $deFicha('sin_inventario_de_entrega');
    $fecha = DemandaArriendo::ts($x['inventario_fecha'] ?? null);
    $no = fn(string $motivo) => $dar(null, 'inventario_de_entrega', $fecha, $motivo, 'inventario:' . $id);
    if ((int) ($x['inventario_contrato'] ?? 0) !== (int) $x['id']) return $no('inventario_de_otro_contrato');
    $v = ['amoblado' => true, 'no amoblado' => false, 'sin amoblar' => false, 'semiamoblado' => 'parcial', 'parcial' => 'parcial'][DemandaArriendo::clave((string) ($x['inventario_categoria'] ?? ''))] ?? null;
    if ($v === null) return $no('inventario_sin_categoria');
    if (isset($x['inventario_muebles']) && ($v === false) === ((int) $x['inventario_muebles'] > 0)) return $no('inventario_contradictorio');
    return $dar($v, 'inventario_de_entrega', $fecha, null, 'inventario:' . $id);
  }

  /** Cada negocio en un solo grupo. */
  public static function gruposAmoblado(array $filas): array
  {
    $g = ['amoblado' => 0, 'sin_amoblar' => 0, 'parcial' => 0, 'sin_confirmar' => 0];
    foreach ($filas as $f) $g[($f['amoblado'] ?? null) === true ? 'amoblado' : (($f['amoblado'] ?? null) === false ? 'sin_amoblar' : (($f['amoblado'] ?? null) === 'parcial' ? 'parcial' : 'sin_confirmar'))]++;
    return $g;
  }

  /** Cuántos negocios tienen cada dato al cierre, por mes. */
  public static function cobertura(array $filas): array
  {
    $con = fn($c) => count(array_filter($filas, fn($f) => $f[$c] !== null));
    $fuentes = array_count_values(array_filter(array_column($filas, 'area_fuente')));
    return ['negocios' => count($filas), 'con_valor' => count(array_filter($filas, fn($f) => $f['canon_mensual'] !== null || $f['precio_venta'] !== null)), 'con_area' => $con('area_m2'), 'con_valor_m2' => $con('valor_m2'),
      'con_estrato' => $con('estrato'), 'con_amoblado' => $con('amoblado'), 'amoblamiento' => self::gruposAmoblado($filas), 'con_barrio' => $con('barrio'), 'con_busqueda' => $con('id_busqueda'), 'area_por_fuente' => $fuentes ?: new stdClass()];
  }

  private static function texto($v): ?string
  {
    $s = trim((string) preg_replace('/\s+/u', ' ', (string) $v));
    return $s === '' || in_array(mb_strtolower($s, 'UTF-8'), ['null', 'sin dato'], true) ? null : $s;
  }

  /** Días entre dos momentos; null si falta uno o el orden no tiene sentido. */
  public static function dias(?int $desde, int $hasta): ?int
  {
    if ($desde === null || $desde <= 0) return null;
    $z = new DateTimeZone(CalidadAtencion::ZONA);
    $d = fn(int $t) => (new DateTimeImmutable('@' . $t))->setTimezone($z)->setTime(0, 0);
    $n = (int) $d($desde)->diff($d($hasta))->format('%r%a');
    return $n < 0 || $n > 730 ? null : $n;
  }

  /**
   * Un negocio con sus datos al cierre.
   * @param array $x Fila cruda (contrato o venta) con su hoja de cierre, mandato, inmueble y tarea
   * @param array $cambios campo => [['ts', 'anterior']] del inmueble
   */
  public static function negocio(array $x, string $linea, array $cambios, ?int $historialDesde, int $ahora): array
  {
    $ts = (int) $x['ejecucion'];
    $i = ['cambios' => $cambios, 'ficha_actualizada' => isset($x['ficha_modificada']) ? DemandaArriendo::ts($x['ficha_modificada']) : null];
    $al = function (string $campo, $hoy) use ($i, $ts, $historialDesde) {
      [$v, $sabe] = OfertaCompatible::valorEn($i, $campo, $hoy, $ts, $historialDesde);
      return $sabe ? $v : null;
    };
    $venta = $linea === 'venta';
    $areaMandato = $venta ? null : self::area($x['mandato_area'] ?? null);
    $area = $areaMandato ?? self::area($al('area_construida', $x['ficha_area'] ?? null));
    [$canon, $admin, $fuente] = $venta ? [null, null, null] : self::canonPactado($x, $ts, $ahora);
    $precio = $venta ? OfertaCobertura::numero($x['valor'] ?? null) : null;
    $valor = $venta ? $precio : $canon;
    $barrio = self::texto($x['barrio'] ?? null) ?? self::texto($x['ficha_barrio'] ?? null);
    $poligono = $barrio !== null ? BarriosMapa::poligono($barrio) : null;
    $codigo = trim((string) ($x['codigo'] ?? ''));
    [$ofertado, $sabeOfertado] = OfertaCompatible::valorEn($i, 'precio_venta', $x['ficha_precio_venta'] ?? null, $ts - 60, $historialDesde);
    return [
      'id_negocio' => ($venta ? 'venta:' : 'contrato:') . (int) $x['id'], 'linea' => $linea, 'estado' => self::texto($x['estado'] ?? null), 'fecha_ts' => $ts,
      'id_tarea' => (int) ($x['id_tarea'] ?? 0) ?: null, 'id_busqueda' => null, 'ref' => $codigo !== '' ? OfertaCobertura::ref($codigo) : null, 'id_empleado' => self::texto($x['id_empleado'] ?? null),
      'barrio' => $barrio, 'clave_barrio' => $barrio !== null ? OfertaCobertura::claveBarrio($barrio) : null, 'id_poligono' => $poligono[0] ?? null,
      'tipo' => self::texto($x['tipo'] ?? null), 'destinacion' => self::texto($x['destinacion'] ?? null),
      'estrato' => self::texto($x['mandato_estrato'] ?? null) ?? self::texto($x['contrato_estrato'] ?? null) ?? self::texto($al('estrato', $x['ficha_estrato'] ?? null)),
      'amoblado_ficha_hoy' => OfertaCobertura::siNo($x['ficha_amoblado'] ?? null),
      'area_m2' => $area, 'area_definicion' => $area !== null ? self::AREA_DEFINICION : null, 'area_fuente' => $area === null ? null : ($areaMandato !== null ? 'mandato_firmado' : 'ficha_al_cierre'), 'area_ficha_hoy' => self::area($x['ficha_area'] ?? null),
      'canon_mensual' => $canon, 'administracion' => $admin, 'canon_fuente' => $fuente, 'cobra_iva' => $venta ? null : (DemandaArriendo::clave((string) ($x['iva'] ?? '')) === 'si' ? true : (trim((string) ($x['iva'] ?? '')) !== '' ? false : null)),
      // El precio que tenía publicado justo antes: al marcarla vendida el panel lo cambia por el pactado.
      'precio_ofertado' => $venta && $sabeOfertado ? OfertaCobertura::numero($ofertado) : null,
      'precio_venta' => $precio, 'valor_m2' => $area !== null && $valor !== null ? (int) round($valor / $area) : null,
      'dias_desde_solicitud' => self::dias(isset($x['tarea_fecha']) ? DemandaArriendo::ts($x['tarea_fecha']) : null, $ts),
      'dias_desde_publicacion' => self::dias(isset($x['publicacion']) ? DemandaArriendo::ts($x['publicacion']) : null, $ts),
    ] + self::amoblamiento($x, $venta, OfertaCobertura::siNo($al('amoblado', $x['ficha_amoblado'] ?? null)));
  }

  /** Lo que no se pudo saber de un negocio, para que ninguno desaparezca de los totales sin explicación. */
  public static function faltantes(array $f): array
  {
    $out = [];
    if (($f['linea'] === 'venta' ? $f['precio_venta'] : $f['canon_mensual']) === null) $out[] = 'sin_valor';
    if ($f['area_m2'] === null) $out[] = $f['area_ficha_hoy'] === null ? 'sin_area' : 'area_del_cierre_sin_comprobar';
    if ($f['id_tarea'] === null) $out[] = 'sin_tarea';
    if ($f['barrio'] === null) $out[] = 'sin_barrio';
    elseif ($f['id_poligono'] === null) $out[] = 'barrio_fuera_del_mapa';
    if ($f['amoblado'] === null) $out[] = 'amoblado_sin_confirmar';
    if ($f['linea'] === 'venta') {
      if (!($f['confirmada'] ?? false)) $out[] = 'sin_soporte';
      if (($f['atribucion']['origen']['codigo'] ?? null) === null) $out[] = 'sin_origen';
    }
    return $out;
  }

  /** De dónde llegó el cliente de cada negocio: el primer contacto de su búsqueda, aunque la tarea se haya trasladado. */
  private static function atribuir(mysqli $db, array $filas): array
  {
    $ids = array_values(array_unique(array_filter(array_merge(array_column($filas, 'id_busqueda'), array_column($filas, 'id_tarea')))));
    if (!$ids) return array_map(fn($f) => $f + ['atribucion' => null], $filas);
    $tareas = CalidadAtencion::q($db, 'SELECT _ID, medio FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', array_map('intval', $ids)) . ')');
    $o = MediosOrigen::deTareas($db, MediosOrigen::cargar($db), $tareas, []);
    foreach ($filas as &$f) {
      $suya = $o[(int) $f['id_tarea']] ?? null;
      // Una corrección hecha en la última tarea vale para toda la búsqueda.
      $x = ($suya['origen']['fuente'] ?? null) === 'correccion' ? $suya : ($o[(int) $f['id_busqueda']] ?? $suya);
      $f['atribucion'] = $x === null ? null : ['origen' => $x['origen'], 'canal_contacto' => $x['canal_contacto'], 'primer_contacto' => $x['primer_contacto'], 'campana' => null];
    }
    unset($f);
    return $filas;
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/negocios/cerrados */
  public static function reporte(): void
  {
    $alcance = DemandaArriendo::alcance();
    $db = db();
    $ahora = time();
    $year = max(2000, min(2100, (int) param('year', date('Y'))));
    $desde = max(1, min(12, (int) param('month_from', 1) ?: 1));
    $hasta = max(1, min(12, (int) param('month_to', 12) ?: 12));
    if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
    $pedida = strtolower(trim((string) param('linea', '')));
    $lineas = isset(self::LINEAS[$pedida]) ? [$pedida] : array_keys(self::LINEAS);
    $z = new DateTimeZone(CalidadAtencion::ZONA);
    $ini = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $desde), $z))->getTimestamp();
    $fin = min($ahora, (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $hasta), $z))->modify('+1 month')->getTimestamp() - 1);
    $ids = array_values(array_filter($alcance['ids'] ?? [], fn($i) => $i !== '' && $i !== 'sin_asignar'));
    $filas = array_values(array_filter(self::cargar($db, $ini, $fin, $lineas, $ahora), fn($f) => !$ids || in_array((string) $f['id_empleado'], $ids, true)));
    $codigo = OfertaCobertura::puedeVerCodigo();
    $casos = in_array('venta', $lineas, true) ? array_values(array_filter(VentasConciliadas::casos($db, $ini, $fin), fn($c) => !$ids || in_array((string) $c['id_empleado'], $ids, true))) : [];
    $revisiones = $casos || $filas ? VentasConciliadas::revisiones($db) : [];
    $filas = self::atribuir($db, $filas);
    foreach ($filas as &$f) {
      $f['id_ejecucion'] = (int) substr($f['id_negocio'], strpos($f['id_negocio'], ':') + 1);
      $f['id_cierre'] = $f['id_tarea'] !== null ? 'cierre:tarea-' . $f['id_tarea'] : null;
      if ($f['linea'] === 'venta') $f = VentasConciliadas::deVenta($f['id_ejecucion'], $revisiones) + $f;
      $f['datos_faltantes'] = self::faltantes($f);
      if ($codigo) $f['codigo_inmueble'] = $f['_codigo'] !== '' ? $f['_codigo'] : null;
      unset($f['_codigo']);
    }
    unset($f);

    // Los tipos que hubo en el período, para el filtro, antes de aplicarlo.
    $tipos = [];
    foreach ($filas as $f) if ($f['tipo'] !== null) $tipos[$f['linea']][$f['tipo']] = ($tipos[$f['linea']][$f['tipo']] ?? 0) + 1;
    foreach ($tipos as &$x) { arsort($x); $x = array_map('strval', array_keys($x)); }
    unset($x);
    $tipo = DemandaArriendo::clave((string) param('tipo', ''));
    if ($tipo !== '') $filas = array_values(array_filter($filas, fn($f) => DemandaArriendo::clave((string) $f['tipo']) === $tipo));

    $salida = [];
    foreach ($lineas as $l) {
      $suyas = array_values(array_filter($filas, fn($f) => $f['linea'] === $l));
      $meses = [];
      foreach ($suyas as $f) $meses[(new DateTimeImmutable('@' . $f['fecha_ts']))->setTimezone($z)->format('Y-m')][] = $f;
      ksort($meses);
      $porMes = [];
      foreach ($meses as $m => $x) $porMes[] = ['mes' => $m] + self::medir($x) + ['cobertura' => self::cobertura($x)];
      $salida[] = ['linea' => $l, 'nombre' => self::LINEAS[$l], 'total' => self::medir($suyas) + ['cobertura' => self::cobertura($suyas)], 'por_mes' => $porMes,
        'por_tipo' => self::agrupar($suyas, ['tipo']), 'por_tipo_estrato_amoblado' => self::agrupar($suyas, ['tipo', 'estrato', 'amoblado']), 'por_barrio' => self::porBarrio($suyas), 'tipos' => $tipos[$l] ?? []] + ($l === 'venta' ? ['conciliacion' => VentasConciliadas::resumen($suyas, $casos)] : []);
    }
    $ver = fn($f) => ['id_negocio' => $f['id_negocio'], 'linea' => $f['linea'], 'fecha_ejecucion' => DemandaArriendo::iso($f['fecha_ts'])] + array_diff_key($f, ['fecha_ts' => 1]);
    $base = ['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'filters' => ['linea' => $pedida ?: null, 'tipo' => $tipo !== '' ? trim((string) param('tipo', '')) : null, 'year' => $year, 'month_from' => $desde, 'month_to' => $hasta, 'id_empleado' => $ids ?: null, 'rol' => $alcance['rol'] ?? null],
      'lineas' => $salida];
    $si = fn($v) => in_array(strtolower(trim((string) $v)), ['1', 'si', 'sí', 'true'], true);
    if ($si(param('ejemplos', '0'))) {
      $ej = [];
      foreach ($lineas as $l) { $x = array_values(array_filter($filas, fn($f) => $f['linea'] === $l && $f['valor_m2'] !== null)) ?: array_values(array_filter($filas, fn($f) => $f['linea'] === $l)); $ej[$l] = $x ? $ver(end($x)) : null; }
      json($base + ['ejemplos' => $ej, 'meta' => self::meta()]);
    }
    if ($si(param('incluir_negocios', '1'))) {
      // Con incluir_publicacion=1 cada venta dice qué publicación terminó. Pesa más: lee la historia de todos los inmuebles.
      $historia = $si(param('incluir_publicacion', '0')) && in_array('venta', $lineas, true) ? self::historias($db, array_merge(array_column($casos, 'codigo'), array_column(array_filter($filas, fn($f) => $f['linea'] === 'venta'), 'ref'))) : null;
      if ($historia !== null) $filas = self::conPublicacion($filas, $historia);
      $base['negocios'] = array_map($ver, $filas);
      // No son ventas nuestras: van aparte y no entran en ningún total.
      $base['ventas_por_conciliar'] = array_map(fn($c) => ['id_caso' => $codigo || $c['id_caso'][0] !== 'i' ? $c['id_caso'] : 'i:' . OfertaCobertura::ref($c['codigo']), 'clase' => $c['clase'], 'vendedor' => $c['vendedor'], 'razon' => $c['razon'],
        'fecha' => DemandaArriendo::iso($c['fecha_ts']), 'fecha_rige' => $c['fecha_rige'], 'motivo_pendiente' => VentasConciliadas::motivoPendiente($c), 'conflictos' => VentasConciliadas::conflictos($c), 'id_tarea' => $c['id_tarea'], 'ref' => $c['codigo'] !== '' ? OfertaCobertura::ref($c['codigo']) : null, 'id_empleado' => $c['id_empleado'] ?: null]
        + ($historia !== null ? ['publicacion' => VentasConciliadas::publicacion($historia[OfertaCobertura::ref($c['codigo'])]['intervalos'] ?? [], $historia[OfertaCobertura::ref($c['codigo'])]['eventos'] ?? [], $c['fecha_ts'])] : []) + ($codigo ? ['codigo_inmueble' => $c['codigo'] ?: null] : []), $casos);
    }
    json($base + ['meta' => self::meta()]);
  }

  /** Publicaciones y eventos de esos inmuebles, por ref. $claves: refs o códigos. */
  private static function historias(mysqli $db, array $claves): array
  {
    $claves = array_flip(array_map('strval', array_filter($claves, fn($c) => $c !== null && $c !== '')));
    $out = [];
    if ($claves) foreach (CaptacionesEventos::cargar($db) as $i) if (isset($claves[$i['ref']]) || isset($claves[$i['codigo']])) $out[$i['ref']] = ['intervalos' => $i['intervalos'], 'eventos' => CaptacionesEventos::deInmueble($i)];
    return $out;
  }

  /** A cada venta, su publicación. Dos ventas de la misma publicación no pueden ser las dos: quedan por confirmar. */
  public static function conPublicacion(array $filas, array $historia): array
  {
    $veces = [];
    foreach ($filas as &$f) {
      if ($f['linea'] !== 'venta') continue;
      $f['publicacion'] = VentasConciliadas::publicacion($historia[$f['ref']]['intervalos'] ?? [], $historia[$f['ref']]['eventos'] ?? [], $f['fecha_ts']);
      if ($f['publicacion']['id_publicacion'] !== null) $veces[$f['publicacion']['id_publicacion'] . $f['ref']][] = $f['id_negocio'];
    }
    unset($f);
    foreach ($filas as &$f) if ($f['linea'] === 'venta' && count($veces[$f['publicacion']['id_publicacion'] . $f['ref']] ?? []) > 1) $f['publicacion'] = ['estado' => 'por_confirmar', 'motivo' => 'varias_ventas_en_la_misma_publicacion'] + $f['publicacion'];
    return $filas;
  }

  public static function meta(): array
  {
    return [
      'negocio' => 'Un contrato de arrendamiento entregado (por su fecha de entrega) o una venta registrada (por su fecha). No entran los desistidos ni los que están por entregar. Un inmueble arrendado dos veces en el año son dos negocios; sus anuncios no lo repiten.',
      'id_negocio' => 'Clave común: es el id_negocio de ejecucion/mensual (tipo Numero de negocios) y de resultado_busqueda en reportes/tickets/conversion/detalle. id_ejecucion es el _ID de la fila que cuentan las metas. Una venta cuenta una vez aunque tenga varias tareas.',
      'ventas' => 'intermediacion = propia: está registrada como venta nuestra y cuenta en las metas. confirmada = tiene promesa o escritura. ventas_por_conciliar son las que dicen Vendido sin venta registrada (pendiente), las que vendió el propietario u otra inmobiliaria (externa), las que no se vendieron y las anuladas: no suman en ningún total.',
      'publicacion' => 'Con incluir_publicacion=1, la publicación que terminó con esa venta (id_ciclo e id_publicacion de reportes/captaciones/eventos). Volver a publicar sin retirar es la misma; volver después de un retiro es otra. por_confirmar con su motivo si no se sabe cuándo empezó, si se retiró por otra cosa o si hay dos ventas en ella: no se inventan días.',
      'precio_ofertado' => 'El precio publicado justo antes de la venta, solo si el historial del panel (desde el 21-dic-2026) lo prueba. precio_venta es el pactado.',
      'fecha_rige' => 'Las ventas cuentan por la fecha de la venta registrada; en ventas_por_conciliar, la de cierre de la tarea o la de despublicación. conflictos solo avisa (la ficha es de arriendo o el motivo habla de arriendo): no cambia la clase.',
      'busqueda' => 'id_busqueda sale de la tarea de esa venta. Sin tarea es null: esas ventas no prueban conversión de compradores.',
      'atribucion' => 'El primer contacto de la búsqueda del cliente, aunque la tarea se haya trasladado; los demás medios son asistencias. WhatsApp es canal, no origen. Sin evidencia el origen es null. campana sale null hasta que se registren las campañas.',
      'datos_faltantes' => 'Por qué falta un dato. El negocio cuenta igual en los totales.',
      'canon' => 'canon_mensual es el pactado, sin administración y sin IVA: el de la hoja de cierre o el del mandato. No es el del contrato de hoy, que cambia con cada incremento anual. canon_fuente dice de dónde salió.',
      'administracion' => '0 = el negocio no la tiene; null = no se escribió.',
      'area' => 'Área construida en m². Arriendo: la del mandato firmado. Venta: la de la ficha en la fecha de la venta, solo si se puede comprobar. area_ficha_hoy es la de hoy y no entra en valor_m2.',
      'amoblado' => 'true, false, parcial o null, como se entregó. En arriendo sale del inventario de entrega de ese contrato (amoblamiento_evidencia); si el inventario se contradice o no está, null con motivo_pendiente. En venta, solo si el historial de la ficha lo prueba (desde el 21-dic-2026). amoblado_ficha_hoy es la de hoy y nunca lo reemplaza. false es «sin amoblar»; null es «no se sabe».',
      'medianas' => 'Se comparan por mediana dentro del período pedido. observaciones = negocios con área y valor válidos. muestra_suficiente = 5 o más.',
      'dias' => 'dias_desde_solicitud: de la creación de la tarea del cliente al cierre. dias_desde_publicacion: de la última publicación del inmueble al cierre. null si falta la fecha o pasan de dos años.',
      'mapa' => 'id_poligono es el de barrios/poligonos.',
      'privacidad' => 'Sin nombres, teléfonos, direcciones ni código del inmueble: ref es el mismo seudónimo de reportes/oferta/cobertura. codigo_inmueble solo sale para gerencia.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function columnas(mysqli $db, string $tabla): array
  {
    return CalidadAtencion::existe($db, $tabla) ? array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$tabla}`"), 'Field') : [];
  }

  /** Los mismos negocios para otros informes, sin su código. */
  public static function delPeriodo(mysqli $db, int $ini, int $fin, array $lineas): array
  {
    return array_map(fn($f) => array_diff_key($f, ['_codigo' => 1]), self::cargar($db, $ini, $fin, $lineas, time()));
  }

  private static function cargar(mysqli $db, int $ini, int $fin, array $lineas, int $ahora): array
  {
    $p = DB_PREFIX;
    [$ti, $tc, $th, $tm, $tv, $tk, $te] = array_map(fn($t) => $p . 'jet_cct_' . $t, ['inmuebles', 'contratos_arrendamiento', 'cierres', 'contrato_mandato', 'inmuebles_vendidos', 'tickets', 'inventario']);
    $de = fn(string $alias, array $cols, string $c, string $como) => (in_array($c, $cols, true) ? "{$alias}.`{$c}`" : 'NULL') . " AS `{$como}`";
    $ci = self::columnas($db, $ti);
    $ficha = implode(', ', [$de('i', $ci, 'area_construida', 'ficha_area'), $de('i', $ci, 'estrato', 'ficha_estrato'), $de('i', $ci, 'amoblado', 'ficha_amoblado'), $de('i', $ci, 'barrio', 'ficha_barrio'), $de('i', $ci, 'precio_venta', 'ficha_precio_venta'), $de('i', $ci, 'fecha_publicacion', 'publicacion'), $de('i', $ci, 'cct_modified', 'ficha_modificada')]);
    $crudos = [];
    if (in_array('arriendo', $lineas, true)) {
      $cc = self::columnas($db, $tc);
      $ch = self::columnas($db, $th);
      $cm = self::columnas($db, $tm);
      $ce = in_array('id_inventario', $cc, true) ? self::columnas($db, $te) : [];
      // Cuántos espacios del inventario listan muebles: para saber si la categoría se contradice.
      $muebles = array_filter($ce, fn($c) => substr($c, -8) === '_muebles');
      $cuantos = $muebles ? '(' . implode(' + ', array_map(fn($c) => "(TRIM(COALESCE(e.`{$c}`, '')) NOT IN ('', 'a:0:{}'))", $muebles)) . ')' : 'NULL';
      $sinEfecto = "'" . implode("','", OfertaCobertura::CONTRATO_SIN_EFECTO) . "'";
      foreach (CalidadAtencion::q($db, "SELECT c._ID AS id, c.fecha_entrega + 0 AS ejecucion, c.estado, TRIM(CAST(c.id_inmueble AS CHAR)) AS codigo, TRIM(CAST(c.id_empleado AS CHAR)) AS id_empleado,
          {$de('c', $cc, 'id_ticket_cliente', 'id_tarea')}, {$de('c', $cc, 'barrio', 'barrio')}, {$de('c', $cc, 'tipo_inmueble', 'tipo')}, {$de('c', $cc, 'destinacion_inmueble', 'destinacion')}, {$de('c', $cc, 'estrato', 'contrato_estrato')},
          c.valor_canon AS contrato_canon, {$de('c', $cc, 'valor_administracion', 'contrato_admin')}, {$de('c', $cc, 'fecha_incremento_canon', 'incremento')},
          {$de('h', $ch, 'valor_canon', 'hoja_canon')}, {$de('h', $ch, 'valor_administracion', 'hoja_admin')}, {$de('h', $ch, 'incluye_iva', 'iva')},
          {$de('e', $ce, '_ID', 'inventario')}, {$de('e', $ce, 'categoria_inventario', 'inventario_categoria')}, {$de('e', $ce, 'id_contrato', 'inventario_contrato')}, {$de('e', $ce, 'fecha', 'inventario_fecha')}, {$cuantos} AS inventario_muebles,
          {$de('m', $cm, 'precio', 'mandato_canon')}, {$de('m', $cm, 'administracion', 'mandato_admin')}, {$de('m', $cm, 'area_construida', 'mandato_area')}, {$de('m', $cm, 'estrato', 'mandato_estrato')}, {$ficha}
        FROM `{$tc}` c" . ($ch && in_array('id_cierre', $cc, true) ? " LEFT JOIN `{$th}` h ON h._ID = CAST(c.id_cierre AS UNSIGNED) AND CAST(c.id_cierre AS UNSIGNED) > 0" : " LEFT JOIN (SELECT NULL AS _ID) h ON 1 = 0")
        . ($cm && in_array('id_contrato_mandato', $cc, true) ? " LEFT JOIN `{$tm}` m ON m._ID = CAST(c.id_contrato_mandato AS UNSIGNED) AND CAST(c.id_contrato_mandato AS UNSIGNED) > 0" : " LEFT JOIN (SELECT NULL AS _ID) m ON 1 = 0")
        . ($ce ? " LEFT JOIN `{$te}` e ON e._ID = CAST(c.id_inventario AS UNSIGNED) AND CAST(c.id_inventario AS UNSIGNED) > 0" : '')
        . " LEFT JOIN `{$ti}` i ON i._ID = CAST(c.id_inmueble_data AS UNSIGNED) AND CAST(c.id_inmueble_data AS UNSIGNED) > 0
        WHERE c.fecha_entrega + 0 BETWEEN {$ini} AND {$fin} AND LOWER(TRIM(COALESCE(c.estado, ''))) NOT IN ({$sinEfecto}) ORDER BY ejecucion, id") as $r) $crudos[] = ['arriendo', $r];
    }
    if (in_array('venta', $lineas, true) && CalidadAtencion::existe($db, $tv)) {
      foreach (CalidadAtencion::q($db, "SELECT v._ID AS id, v.fecha + 0 AS ejecucion, 'Vendido' AS estado, TRIM(CAST(v.id_inmueble AS CHAR)) AS codigo, TRIM(CAST(v.id_empleado AS CHAR)) AS id_empleado, v.id__ticket AS id_tarea, NULL AS barrio,
          v.tipo_inmueble AS tipo, v.destinacion, v.valor, {$ficha} FROM `{$tv}` v LEFT JOIN `{$ti}` i ON i._ID = (SELECT MAX(j._ID) FROM `{$ti}` j WHERE TRIM(CAST(j.codigo AS CHAR)) = TRIM(CAST(v.id_inmueble AS CHAR)))
        WHERE v.fecha + 0 BETWEEN {$ini} AND {$fin} ORDER BY ejecucion, id") as $r) $crudos[] = ['venta', $r];
    }
    // La misma venta registrada dos veces (mismo inmueble y tarea) es una: vale la última.
    $unicos = [];
    foreach ($crudos as [$l, $r]) $unicos[$l === 'venta' ? 'v|' . $r['codigo'] . '|' . trim((string) $r['id_tarea']) : 'c|' . $r['id']] = [$l, $r];

    $tareas = array_values(array_unique(array_filter(array_map(fn($x) => (int) trim((string) $x[1]['id_tarea']), $unicos))));
    $porTarea = [];
    $origen = [];
    if ($tareas) {
      foreach (CalidadAtencion::q($db, "SELECT _ID, fecha, cct_created, tema_ayuda, estado_comercial, celular_solicitante, celular_wsp, id_cliente, correo_solicitante FROM `{$tk}` WHERE _ID IN (" . implode(',', $tareas) . ')') as $t) $porTarea[(int) $t['_ID']] = $t;
      $temas = [];
      foreach ($porTarea as $t) $temas[DemandaArriendo::clave((string) $t['tema_ayuda']) === 'venta' ? 'VENTA' : 'ARRIENDO'][] = $t;
      foreach ($temas as $tema => $lista) $origen += DemandaArriendo::origenes($db, $tema, $lista);
    }
    $codigos = array_values(array_unique(array_filter(array_map(fn($x) => $x[1]['codigo'], $unicos), fn($c) => $c !== '')));
    [$cambios, $historial] = self::cambios($db, $codigos);
    $out = [];
    foreach ($unicos as [$l, $r]) {
      $t = $porTarea[(int) trim((string) $r['id_tarea'])] ?? null;
      $r['id_tarea'] = $t !== null ? (int) $t['_ID'] : 0;
      $r['tarea_fecha'] = $t['fecha'] ?? null;
      $f = self::negocio($r, $l, $cambios[$r['codigo']] ?? [], $historial, $ahora);
      if ($t !== null) $f['id_busqueda'] = (int) ($origen[(int) $t['_ID']] ?? $t['_ID']);
      $f['_codigo'] = trim((string) $r['codigo']);
      $out[] = $f;
    }
    usort($out, fn($a, $b) => [$a['fecha_ts'], $a['id_negocio']] <=> [$b['fecha_ts'], $b['id_negocio']]);
    return $out;
  }

  /** Cambios de área, estrato, amoblado y precio de venta de esos inmuebles y desde cuándo hay historial. */
  private static function cambios(mysqli $db, array $codigos): array
  {
    $t = DB_PREFIX . OfertaCompatible::CAMBIOS;
    if (!CalidadAtencion::existe($db, $t)) return [[], null];
    $desde = CalidadAtencion::q($db, "SELECT MIN(fecha) AS f FROM `{$t}`")[0]['f'] ?? null;
    $out = [];
    foreach (array_chunk($codigos, 500) as $lote) {
      $en = "'" . implode("','", array_map([$db, 'real_escape_string'], $lote)) . "'";
      foreach (CalidadAtencion::q($db, "SELECT codigo, campo, anterior, fecha FROM `{$t}` WHERE codigo IN ({$en}) AND campo IN ('area_construida', 'estrato', 'amoblado', 'precio_venta') ORDER BY fecha, id") as $r) {
        $out[(string) $r['codigo']][(string) $r['campo']][] = ['ts' => (int) $r['fecha'], 'anterior' => trim((string) $r['anterior'])];
      }
    }
    return [$out, $desde !== null ? (int) $desde : null];
  }
}
