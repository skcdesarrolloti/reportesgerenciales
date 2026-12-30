<?php
// DemandaRequisitos.php - Lo que busca cada cliente según la «Ficha del cliente» del panel comercial, y cuánto se conoce
// de cada búsqueda. Solo lectura; no conecta a la base (la carga la hace DemandaArriendo).
//
// Fuente: wp_scm_client_requirements (SCM\Commercial\Requirements\ClientRequirements del panel comercial). Cada cambio es
// una fila nueva: id_ticket, campo, estado, valor (JSON o vacío), id_empleado, fecha. La vigente es la última de cada campo.
// Estados: obligatorio, deseable y confirmado (un hecho, no una preferencia) traen valor; sin_preferencia, no_aplica y
// por_confirmar no (nunca cero). ESPECIALES no son datos de lo que busca: ver NecesidadesDemanda y Calificacion.
//
// La ficha gana a lo que dicen la tarea y la llamada. En un traslado, lo que ya se confirmó en la tarea anterior de la misma
// búsqueda se hereda, salvo lo que la nueva haya cambiado.

class DemandaRequisitos
{
  const TABLA = 'scm_client_requirements';
  const CON_VALOR = ['obligatorio', 'deseable', 'confirmado'];
  const ESPECIALES = ['operacion', 'necesidad', 'excepcion', 'calificacion'];
  /** Plazo de compra => días. Copia de ClientRequirements::PURCHASE_TERMS: mantener ambas iguales. */
  const PLAZOS_COMPRA = ['Lo antes posible' => 0, 'En un mes' => 30, 'En tres meses' => 90, 'En seis meses' => 180, 'En un año o más' => 365];

  /** Campos nuevos de demanda: null mientras el cliente no los haya confirmado. */
  const VACIOS = ['banos' => null, 'parqueaderos' => null, 'area_m2_minima' => null, 'area_m2_maxima' => null, 'amoblado' => null,
    'caracteristicas_especiales' => null, 'urgencia_dias' => null, 'plazo_compra' => null, 'forma_pago' => null, 'financiacion_preaprobada' => null,
    'flexibilidad_presupuesto' => null, 'tope_flexible_cop' => null, 'finalidad_compra' => null, 'finalidad_compra_detalle' => null, 'sector_economico' => null, 'area_clase' => null];

  /** Características que se miden: clave => [nombre, tema (vacío = los dos), campos de la ficha]. */
  const MEDIDAS = [
    'tipo' => ['Tipo de inmueble', '', ['tipo_inmueble']],
    'barrio' => ['Barrio', '', ['barrios']],
    'presupuesto' => ['Presupuesto', '', ['presupuesto']],
    'destinacion' => ['Destinación', '', ['destinacion']],
    'urgencia' => ['Cuándo lo necesita', '', ['fecha_mudanza', 'plazo_compra']],
    'habitaciones' => ['Habitaciones', '', ['habitaciones']],
    'banos' => ['Baños', '', ['banos']],
    'parqueaderos' => ['Parqueaderos', '', ['parqueaderos']],
    'area' => ['Área', '', ['area']],
    'estrato' => ['Estrato', '', ['estratos']],
    'amoblado' => ['Amoblado', '', ['amoblado']],
    'caracteristicas' => ['Características', '', ['caracteristicas']],
    'forma_pago' => ['Forma de pago', 'Venta', ['forma_pago']],
    'finalidad' => ['Para qué compra', 'Venta', ['finalidad_compra']],
    'flexibilidad' => ['Si puede ampliar el presupuesto', '', ['flexibilidad_presupuesto']],
    'sector' => ['Sector económico', '', ['sector_economico']],
  ];

  /**
   * Ficha vigente de cada tarea: [id_ticket => [campo => ['estado', 'valor', 'ts']]]. $filas en orden de id.
   * $corte: solo lo registrado hasta ese momento.
   */
  public static function vigentes(array $filas, ?int $corte = null): array
  {
    $out = [];
    foreach ($filas as $f) {
      $ts = (int) $f['fecha'];
      if ($corte !== null && $ts > $corte) continue;
      // Al pasar de comprar a arrendar (o al revés) el presupuesto se pregunta otra vez: el de compra no es un canon.
      if ($f['campo'] === 'operacion') unset($out[(int) $f['id_ticket']]['presupuesto'], $out[(int) $f['id_ticket']]['flexibilidad_presupuesto']);
      // De la calificación vale la primera vez.
      if ($f['campo'] === 'calificacion' && isset($out[(int) $f['id_ticket']]['calificacion'])) continue;
      $valor = trim((string) $f['valor']) !== '' ? json_decode((string) $f['valor'], true) : null;
      $out[(int) $f['id_ticket']][(string) $f['campo']] = ['estado' => (string) $f['estado'], 'valor' => $valor, 'ts' => $ts] + (isset($f['id_empleado']) ? ['quien' => (string) $f['id_empleado']] : []);
    }
    return $out;
  }

  /**
   * Lo primero que el cliente confirmó de cada campo en una cadena de tareas (OfertaCompatible). Lo que cambió después no
   * cuenta: puede haberlo cambiado porque no había oferta. $filas en orden de id; $cadena: cadena().
   */
  public static function iniciales(array $cadena, array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      if (!in_array((int) $f['id_ticket'], $cadena, true) || isset($out[$f['campo']]) || $f['estado'] === 'por_confirmar') continue;
      $out[(string) $f['campo']] = ['estado' => (string) $f['estado'], 'valor' => trim((string) $f['valor']) !== '' ? json_decode((string) $f['valor'], true) : null, 'ts' => (int) $f['fecha']];
    }
    return $out;
  }

  /** Tareas de la misma búsqueda, de la primera a esta (traslados). $busquedas: DemandaArriendo::busquedas. */
  public static function cadena(int $id, array $busquedas): array
  {
    $cadena = [$id];
    while (($id = (int) ($busquedas[$id]['anterior'] ?? 0)) > 0 && !in_array($id, $cadena, true)) array_unshift($cadena, $id);
    return $cadena;
  }

  /** Ficha acumulada de una cadena de tareas: gana lo último que se dijo de cada campo. */
  public static function acumulada(array $cadena, array $vigentes): array
  {
    $out = [];
    foreach ($cadena as $id) {
      foreach ($vigentes[$id] ?? [] as $campo => $d) if (!isset($out[$campo]) || $d['ts'] >= $out[$campo]['ts']) $out[$campo] = $d;
    }
    return $out;
  }

  /** La demanda de una búsqueda con lo que el cliente confirmó en su ficha. $ficha: acumulada(). */
  public static function aplicar(array $d, array $ficha, ?int $creada, string $tema): array
  {
    $d += self::VACIOS;
    if (($d['mudanza_inmediata'] ?? null) === true) $d['urgencia_dias'] = 0;
    $ficha = array_diff_key($ficha, array_flip(self::ESPECIALES));
    if (!$ficha) return $d;
    $v = fn(string $c) => in_array($ficha[$c]['estado'] ?? '', self::CON_VALOR, true) ? $ficha[$c]['valor'] : null;
    $da = fn(string $c, string $estado) => ($ficha[$c]['estado'] ?? '') === $estado;

    // Marcado «por confirmar» en la ficha: lo que dijera la tarea ya no se da por dicho.
    if ($da('tipo_inmueble', 'por_confirmar')) $d['tipo_inmueble'] = null;
    if ($da('destinacion', 'por_confirmar')) $d['destinacion'] = null;
    if ($da('finalidad_compra', 'por_confirmar')) $d['finalidad_compra'] = 'por_confirmar';
    if ($da('barrios', 'por_confirmar')) $d = ['barrios' => [], 'barrios_pedidos' => [], 'barrios_pedidos_claves' => [], 'preferencia_barrio' => 'no_registrada', 'barrio_principal' => null, 'barrios_alternativos' => []] + $d;
    if ($da('presupuesto', 'por_confirmar')) $d = ['tiene_presupuesto' => null, 'tiene_presupuesto_fuente' => null, 'presupuesto_faltante' => 'por_confirmar', 'registro_presupuesto' => null,'canon_tope' => null, 'canon_tope_fuente' => null, 'canon_minimo' => null, 'canon_incluye_administracion' => null, 'canon_incluye_administracion_estado' => null, 'precio_compra_maximo' => null, 'precio_compra_minimo' => null] + $d;
    if (is_string($v('tipo_inmueble'))) $d['tipo_inmueble'] = $v('tipo_inmueble');
    elseif ($da('tipo_inmueble', 'sin_preferencia')) $d['tipo_inmueble'] = null;
    if (is_string($v('destinacion'))) $d['destinacion'] = $v('destinacion');
    if (is_array($v('barrios')) || $da('barrios', 'sin_preferencia')) {
      $barrios = array_values(array_filter((array) $v('barrios'), 'is_string'));
      $d['barrios'] = $d['barrios_pedidos'] = $barrios;
      $d['barrios_pedidos_claves'] = array_values(array_unique(array_map([OfertaCobertura::class, 'claveBarrio'], $barrios)));
      $d['preferencia_barrio'] = $barrios ? 'expresada' : 'sin_preferencia';
      if (!in_array($d['barrio_principal'] ?? null, $barrios, true)) $d['barrio_principal'] = null;
      $d['barrios_alternativos'] = array_values(array_filter($barrios, fn($b) => $b !== $d['barrio_principal']));
    }
    if (is_array($p = $v('presupuesto')) && (int) ($p['max'] ?? 0) > 0) {
      // Lo que se confirmó después ya no es lo que registró quien tomó la llamada, salvo que sea el mismo valor.
      if (($d['canon_tope'] ?? null) !== (int) $p['max'] && is_array($d['registro_presupuesto'] ?? null)) $d['registro_presupuesto']['conciliado'] = false;
      $d['tiene_presupuesto'] = true;
      $d['tiene_presupuesto_fuente'] = 'ficha_del_cliente';
      $d['presupuesto_faltante'] = null;
      $d['canon_tope'] = (int) $p['max'];
      $d['canon_tope_fuente'] = 'ficha_del_cliente';
      $d['canon_tope_descartado'] = null;
      $d['canon_minimo'] = (int) ($p['min'] ?? 0) > 0 ? (int) $p['min'] : null;
      $d['canon_incluye_administracion'] = ['Si' => true, 'No' => false][$p['administracion'] ?? ''] ?? null;
      $d['canon_incluye_administracion_estado'] = $tema === 'Venta' ? null : (['Si' => 'si', 'No' => 'no', 'No sabe' => 'no_sabe'][$p['administracion'] ?? ''] ?? null);
      if ($tema === 'Venta') { $d['precio_compra_maximo'] = $d['canon_tope']; $d['precio_compra_minimo'] = $d['canon_minimo']; }
    }
    foreach (['habitaciones', 'banos', 'parqueaderos'] as $c) if (is_int($v($c))) $d[$c] = $v($c);
    if (is_array($a = $v('area'))) {
      $d['area_m2_minima'] = isset($a['min']) ? (int) $a['min'] : null;
      $d['area_m2_maxima'] = isset($a['max']) ? (int) $a['max'] : null;
      $d['area_m2'] = $d['area_m2_minima'] !== null && $d['area_m2_minima'] === $d['area_m2_maxima'] ? $d['area_m2_minima'] : null;
    }
    if (is_array($a)) $d['area_clase'] = isset($a['clase']) ? mb_strtolower((string) $a['clase'], 'UTF-8') : null;
    if (is_array($x = $v('flexibilidad_presupuesto'))) {
      $d['flexibilidad_presupuesto'] = ($x['respuesta'] ?? '') === 'Ampliable' ? 'ampliable' : 'fijo';
      $d['tope_flexible_cop'] = $d['flexibilidad_presupuesto'] === 'ampliable' && (int) ($x['tope'] ?? 0) > 0 ? (int) $x['tope'] : null;
    } elseif ($da('flexibilidad_presupuesto', 'por_confirmar')) $d['flexibilidad_presupuesto'] = 'por_confirmar';
    if ($tema === 'Venta' && is_string($x = $v('finalidad_compra'))) $d = self::finalidad($x) + $d;
    if (is_array($x = $v('sector_economico'))) $d['sector_economico'] = ['codigo' => $x['codigo'] ?? null, 'nombre' => (string) ($x['nombre'] ?? ''), 'detalle' => $x['detalle'] ?? null];
    if (is_array($v('estratos'))) $d['estratos_aceptados'] = array_values(array_map('intval', $v('estratos')));
    if ($v('amoblado') !== null) $d['amoblado'] = $v('amoblado') === 'Si';
    elseif ($da('amoblado', 'sin_preferencia')) $d['amoblado'] = 'indiferente';
    if (is_array($v('caracteristicas'))) $d['caracteristicas_especiales'] = array_values(array_filter($v('caracteristicas'), 'is_string'));
    if (is_string($f = $v('fecha_mudanza')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) {
      $zona = new DateTimeZone(DemandaArriendo::ZONA);
      $d['fecha_mudanza'] = $f;
      if ($creada !== null) {
        $desde = (new DateTimeImmutable('@' . $creada))->setTimezone($zona)->setTime(0, 0);
        $d['urgencia_dias'] = max(0, (int) $desde->diff(new DateTimeImmutable($f, $zona))->format('%r%a'));
        $d['mudanza_inmediata'] = $d['urgencia_dias'] === 0;
        $d['mudanza_inmediata_origen'] = 'ficha_del_cliente';
      }
    }
    if (is_string($pl = $v('plazo_compra')) && isset(self::PLAZOS_COMPRA[$pl])) {
      $d['plazo_compra'] = $pl;
      // El plazo se cuenta desde que el cliente lo dijo; urgencia_dias, desde que se creó la tarea.
      $d['urgencia_dias'] = self::PLAZOS_COMPRA[$pl] === 0 ? 0 : self::PLAZOS_COMPRA[$pl] + ($creada !== null ? max(0, intdiv($ficha['plazo_compra']['ts'] - $creada, 86400)) : 0);
    }
    if (is_string($v('forma_pago'))) $d['forma_pago'] = $v('forma_pago');
    if ($v('financiacion_preaprobada') !== null) $d['financiacion_preaprobada'] = $v('financiacion_preaprobada') === 'Si';

    $campos = [];
    $por = [];
    foreach ($ficha as $campo => $x) {
      $campos[$campo] = ['estado' => $x['estado'], 'fecha' => DemandaArriendo::iso($x['ts'])];
      if ($x['estado'] === 'por_confirmar') $por[] = $campo;
    }
    ksort($campos);
    sort($por);
    $d['confirmacion'] = ['fuente' => 'ficha_del_cliente', 'actualizada_en' => DemandaArriendo::iso(max(array_column($ficha, 'ts'))), 'campos' => $campos, 'por_confirmar' => $por];
    return $d;
  }

  /** Para qué compra, con su código. El detalle solo sale cuando no es una de las tres conocidas. */
  public static function finalidad(string $texto): array
  {
    $codigo = Calificacion::finalidad($texto);
    return ['finalidad_compra' => $codigo, 'finalidad_compra_detalle' => $codigo === 'otra' ? mb_substr($texto, 0, 80) : null];
  }

  /**
   * De dónde se conoce una característica de una búsqueda y sus valores: declarado (lo dijo el cliente: ficha, tarea o
   * llamada), indicio (el texto de la solicitud), anuncio (el inmueble por el que preguntó) o sin_dato. Que le dé igual o que
   * no aplique también es una respuesta. @return array{0:string,1:array}
   */
  public static function medir(string $medida, array $d, array $ficha, string $tema): array
  {
    foreach (self::MEDIDAS[$medida][2] as $campo) {
      if (($ficha[$campo]['estado'] ?? '') === 'sin_preferencia') return ['declarado', ['Le da igual']];
      if (($ficha[$campo]['estado'] ?? '') === 'no_aplica') return ['declarado', ['No aplica']];
    }
    // Todo lo que la ficha dice de esa característica es que falta confirmarlo.
    $dichos = array_filter(array_map(fn($c) => $ficha[$c]['estado'] ?? null, self::MEDIDAS[$medida][2]));
    $porConfirmar = $dichos && !array_diff($dichos, ['por_confirmar']);
    $si = fn($x) => $x === null ? [] : [$x];
    $area = fn($x) => $x === null ? null : ($x < 50 ? 'Menos de 50 m²' : ($x < 80 ? '50 a 79 m²' : ($x < 120 ? '80 a 119 m²' : ($x < 200 ? '120 a 199 m²' : '200 m² o más'))));
    $u = $d['urgencia_dias'] ?? null;
    $declarado = [
      'tipo' => fn() => $si($d['tipo_inmueble'] ?? null),
      'barrio' => fn() => ($d['preferencia_barrio'] ?? '') === 'sin_preferencia' ? ['Le da igual'] : ($d['barrios_pedidos'] ?? []),
      'presupuesto' => fn() => $si(self::rango($d['canon_tope'] ?? null, $tema)),
      // Con anuncio, la destinación de la tarea es la del inmueble consultado: solo cuenta si está en la ficha.
      'destinacion' => fn() => ($d['origen_busqueda'] ?? '') === 'independiente' || isset($ficha['destinacion']) ? $si($d['destinacion'] ?? null) : [],
      'urgencia' => fn() => $u !== null ? [$u === 0 ? 'Inmediata' : ($u <= 30 ? 'Hasta 30 días' : ($u <= 90 ? '31 a 90 días' : 'Más de 90 días'))] : (($d['mudanza_inmediata'] ?? null) === false ? ['Más adelante'] : []),
      'habitaciones' => fn() => $si(isset($d['habitaciones']) ? ($d['habitaciones'] >= 4 ? '4 o más' : (string) $d['habitaciones']) : null),
      'banos' => fn() => $si(isset($d['banos']) ? ($d['banos'] >= 4 ? '4 o más' : (string) $d['banos']) : null),
      'parqueaderos' => fn() => $si(isset($d['parqueaderos']) ? ($d['parqueaderos'] >= 3 ? '3 o más' : (string) $d['parqueaderos']) : null),
      'area' => fn() => $si($area($d['area_m2_minima'] ?? $d['area_m2_maxima'] ?? null)),
      'estrato' => fn() => array_map(fn($e) => 'Estrato ' . $e, $d['estratos_aceptados'] ?? []),
      'amoblado' => fn() => is_bool($d['amoblado'] ?? null) ? [$d['amoblado'] ? 'Amoblado' : 'Sin amoblar'] : [],
      'caracteristicas' => fn() => $d['caracteristicas_especiales'] ?? [],
      'forma_pago' => fn() => $si($d['forma_pago'] ?? null),
      'finalidad' => fn() => $si(Calificacion::reglas()['finalidades_nombres'][$d['finalidad_compra'] ?? ''] ?? null),
      'flexibilidad' => fn() => $si(['fijo' => 'No, es fijo', 'ampliable' => 'Sí, tiene un tope ampliado'][$d['flexibilidad_presupuesto'] ?? ''] ?? null),
      'sector' => fn() => $si(isset($d['sector_economico']) ? $d['sector_economico']['nombre'] : null),
    ][$medida]();
    if ($porConfirmar) $declarado = [];
    if ($declarado) return ['declarado', array_values(array_unique($declarado))];
    $indicio = [];
    foreach ($d['extraidos_de_texto'] ?? [] as $e) {
      if ($medida === 'barrio' && $e['campo'] === 'barrio_pedido') $indicio[] = (string) $e['valor'];
      if ($medida === 'presupuesto' && $e['campo'] === 'canon_tope') $indicio[] = self::rango((int) $e['valor'], $tema);
    }
    if ($indicio) return ['indicio', array_values(array_unique($indicio))];
    if ($medida === 'tipo' && ($d['tipo_inmueble_consultado'] ?? null) !== null) return ['anuncio', [$d['tipo_inmueble_consultado']]];
    if ($medida === 'barrio' && ($d['barrio_inmueble_consultado'] ?? null) !== null) return ['anuncio', [$d['barrio_inmueble_consultado']]];
    return ['sin_dato', []];
  }

  private static function rango(?int $valor, string $tema): ?string
  {
    if ($valor === null || $valor <= 0) return null;
    $cortes = $tema === 'Venta' ? [200, 350, 500, 800, 1200] : [1, 1.5, 2, 3, 5];
    $m = fn($x) => str_replace('.', ',', (string) $x);
    $antes = null;
    foreach ($cortes as $c) {
      if ($valor <= $c * 1000000) return $antes === null ? 'Hasta $' . $m($c) . ' millones' : 'Más de $' . $m($antes) . ' a $' . $m($c) . ' millones';
      $antes = $c;
    }
    return 'Más de $' . $m($antes) . ' millones';
  }

  /**
   * Cobertura por característica y mes, y qué piden las búsquedas. Cada búsqueda cuenta una vez por característica
   * (declarado + indicio + anuncio + sin_dato = búsquedas); si acepta varios valores, suma en cada uno, así que los valores
   * no se suman entre sí. $busquedas: [['mes' => AAAA-MM, 'demanda' => aplicar(), 'ficha' => acumulada()]].
   */
  public static function caracterizar(array $busquedas, string $tema): array
  {
    $out = [];
    $regla = array_flip(Calificacion::MEDIDA);
    foreach (self::MEDIDAS as $clave => [$nombre, $solo]) {
      if ($solo !== '' && $solo !== $tema) continue;
      $fuentes = ['declarado' => 0, 'indicio' => 0, 'anuncio' => 0, 'sin_dato' => 0];
      $meses = [];
      $valores = [];
      $noAplican = $sinDefinir = 0;
      foreach ($busquedas as $b) {
        [$fuente, $lista] = self::medir($clave, $b['demanda'], $b['ficha'], $tema);
        // Según las reglas de calificación: una bodega no tiene habitaciones y a una vivienda no se le pregunta el sector.
        $aplica = array_key_exists($regla[$clave], $b['atributos'] ?? []) ? $b['atributos'][$regla[$clave]]['aplica'] : true;
        if ($fuente !== 'declarado' && $aplica === false) $noAplican++;
        if ($fuente !== 'declarado' && $aplica === null) $sinDefinir++;
        $fuentes[$fuente]++;
        $meses[$b['mes']] = $meses[$b['mes']] ?? ['busquedas' => 0, 'declarado' => 0];
        $meses[$b['mes']]['busquedas']++;
        if ($fuente === 'declarado') $meses[$b['mes']]['declarado']++;
        foreach ($lista as $x) {
          $valores[$x] = $valores[$x] ?? ['declarado' => 0, 'indicio' => 0, 'anuncio' => 0];
          $valores[$x][$fuente]++;
        }
      }
      ksort($meses);
      $filas = [];
      foreach ($valores as $valor => $n) $filas[] = ['valor' => (string) $valor, 'busquedas' => array_sum($n)] + $n;
      usort($filas, fn($a, $b) => [$b['declarado'], $b['busquedas'], $a['valor']] <=> [$a['declarado'], $a['busquedas'], $b['valor']]);
      $total = count($busquedas);
      $out[] = ['clave' => $clave, 'nombre' => $nombre] + $fuentes + [
        'cobertura_pct' => $total ? round($fuentes['declarado'] / $total * 100, 1) : null,
        'no_aplican' => $noAplican, 'sin_definir' => $sinDefinir, 'aplicables' => $total - $noAplican - $sinDefinir,
        'cobertura_aplicables_pct' => $total - $noAplican - $sinDefinir > 0 ? round($fuentes['declarado'] / ($total - $noAplican - $sinDefinir) * 100, 1) : null,
        'por_mes' => array_map(fn($m, $x) => ['mes' => $m] + $x + ['cobertura_pct' => round($x['declarado'] / $x['busquedas'] * 100, 1)], array_keys($meses), $meses),
        'valores' => array_slice($filas, 0, 40), 'valores_total' => count($filas),
      ];
    }
    return $out;
  }
}
