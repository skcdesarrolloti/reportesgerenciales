<?php
// Calificacion.php - Cuándo una búsqueda está calificada: se sabe lo necesario según la operación, el tipo de inmueble y la
// destinación. Solo lectura y sin base de datos.
//
// Las reglas, su versión y sus casos de prueba están en calificacion_reglas.json, copia igual de
// resources/calificacion/reglas.json del panel comercial, que las aplica en src/Commercial/Requirements/Qualification.php:
// un cambio va en los dos (tests/CalificacionTest.php los compara).

class Calificacion
{
  const CON_VALOR = ['obligatorio', 'deseable', 'confirmado'];
  /** Dato de la regla => medida de DemandaRequisitos::MEDIDAS que dice si se conoce por la tarea o la llamada. */
  const MEDIDA = ['tipo_inmueble' => 'tipo', 'destinacion' => 'destinacion', 'barrios' => 'barrio', 'presupuesto' => 'presupuesto', 'cuando' => 'urgencia', 'forma_pago' => 'forma_pago', 'finalidad_compra' => 'finalidad',
    'sector_economico' => 'sector', 'habitaciones' => 'habitaciones', 'area' => 'area', 'flexibilidad_presupuesto' => 'flexibilidad', 'banos' => 'banos', 'parqueaderos' => 'parqueaderos', 'estratos' => 'estrato', 'amoblado' => 'amoblado', 'caracteristicas' => 'caracteristicas'];
  /** Desde cuándo se pregunta cada dato en el panel; antes de esa fecha, que falte no dice nada del cliente. */
  const FIABLE_DESDE = ['tipo_inmueble' => '2026-12-22', 'destinacion' => '2026-12-22', 'barrios' => '2026-12-22', 'presupuesto' => '2026-12-22', 'cuando' => '2027-01-01', 'forma_pago' => '2026-12-22', 'financiacion_preaprobada' => '2026-12-22',
    'habitaciones' => '2026-12-22', 'banos' => '2026-12-22', 'parqueaderos' => '2026-12-22', 'area' => '2026-12-22', 'estratos' => '2026-12-22', 'amoblado' => '2026-12-22', 'caracteristicas' => '2026-12-22',
    'flexibilidad_presupuesto' => '2026-12-23', 'finalidad_compra' => '2026-12-23', 'sector_economico' => '2026-12-23'];
  const PRIORIDAD = ['obligatorio' => 'indispensable', 'deseable' => 'negociable', 'sin_preferencia' => 'sin_preferencia'];

  public static function reglas(): array
  {
    static $r = null;
    return $r ?? ($r = json_decode((string) file_get_contents(__DIR__ . '/calificacion_reglas.json'), true));
  }

  /** La versión que regía en ese momento (la primera, para lo anterior). */
  public static function version(int $ts): array
  {
    $v = self::reglas()['versiones'][0];
    foreach (self::reglas()['versiones'] as $x) if (self::desde($x) <= $ts) $v = $x;
    return $v;
  }

  public static function desde(array $version): int
  {
    return (new DateTimeImmutable($version['desde'] . ' 00:00:00', new DateTimeZone('America/Bogota')))->getTimestamp();
  }

  /** vivienda_propia, inversion, uso_propio_comercial u otra. $texto: lo elegido en el panel o ya el código. */
  public static function finalidad(string $texto): string
  {
    $r = self::reglas();
    return $r['finalidades'][$texto] ?? (isset($r['finalidades_nombres'][$texto]) ? $texto : 'otra');
  }

  /**
   * $datos: campo => ['estado', 'valor']; $excepto: lo que dejó pasar una excepción autorizada.
   * @return array{estado:string,pendientes:array,completa:bool,campos:array}
   */
  public static function evaluar(string $operacion, array $datos, array $excepto, array $version): array
  {
    $campos = $pendientes = [];
    $completa = true;
    foreach ($version['campos'] as $k => $regla) {
      $aplica = self::aplica($regla, $operacion, $datos);
      $necesario = $aplica === true && (!empty($regla['necesario']) || (!empty($regla['necesario_comercial']) && self::comercial($datos) === true));
      $respondido = $k === 'operacion' ? $operacion !== '' : self::respondido($regla['de'] ?? [$k], $datos, $necesario, !empty($regla['con_valor']));
      $campos[$k] = ['aplica' => $aplica, 'necesario' => $necesario, 'respondido' => $respondido];
      if ($aplica === true && !$respondido) $completa = false;
      if ($necesario && !$respondido) $pendientes[] = $k;
    }
    $estado = !$pendientes ? 'calificada' : (!array_diff($pendientes, $excepto) ? 'calificada_con_excepcion' : 'pendiente');
    return ['estado' => $estado, 'pendientes' => $pendientes, 'completa' => $completa, 'campos' => $campos];
  }

  /** true, false o null si todavía no se sabe si ese dato se pregunta. */
  private static function aplica(array $regla, string $operacion, array $datos): ?bool
  {
    $c = [];
    if (!empty($regla['abierta'])) $c[] = ($datos['abierta']['valor'] ?? true) === true;
    if (isset($regla['operacion'])) $c[] = $operacion === '' ? null : $operacion === $regla['operacion'];
    $tipo = self::valor('tipo_inmueble', $datos);
    if (isset($regla['tipos'])) $c[] = $tipo === null ? null : in_array($tipo, $regla['tipos'], true);
    if (isset($regla['no_tipos'])) $c[] = $tipo === null ? null : !in_array($tipo, $regla['no_tipos'], true);
    if (!empty($regla['comercial'])) $c[] = self::comercial($datos);
    $para = $operacion === 'Venta' ? self::valor('finalidad_compra', $datos) : null;
    if (isset($regla['sin_finalidad']) && $para !== null) $c[] = !in_array(self::finalidad((string) $para), $regla['sin_finalidad'], true);
    return in_array(false, $c, true) ? false : (in_array(null, $c, true) ? null : true);
  }

  private static function comercial(array $datos): ?bool
  {
    $d = self::valor('destinacion', $datos);
    return $d === null ? null : in_array($d, self::reglas()['comerciales'], true);
  }

  private static function valor(string $k, array $datos)
  {
    return in_array($datos[$k]['estado'] ?? '', self::CON_VALOR, true) ? $datos[$k]['valor'] : null;
  }

  private static function respondido(array $claves, array $datos, bool $necesario, bool $conValor): bool
  {
    foreach ($claves as $k) {
      $e = $datos[$k]['estado'] ?? '';
      if (self::valor($k, $datos) !== null || ($e === 'sin_preferencia' && !$conValor) || ($e === 'no_aplica' && !$necesario)) return true;
    }
    return false;
  }

  /**
   * Lo que se sabe de cada dato: la ficha y, si no dice nada, lo que el cliente dijo en la tarea o en la llamada. Lo del
   * anuncio y lo que solo se deduce del texto no cuentan. $d: DemandaRequisitos::aplicar(); $ficha: acumulada().
   */
  public static function conocidos(array $d, array $ficha, string $tema, ?int $creada): array
  {
    $datos = [];
    foreach ($ficha as $k => $x) if (!in_array($k, DemandaRequisitos::ESPECIALES, true)) $datos[$k] = $x;
    foreach (['tipo_inmueble' => $d['tipo_inmueble'] ?? null, 'destinacion' => $d['destinacion'] ?? null, 'barrios' => true, 'presupuesto' => true, 'finalidad_compra' => $d['finalidad_compra'] ?? null, 'cuando' => true] as $k => $valor) {
      $de = $k === 'cuando' ? 'fecha_mudanza' : $k;
      if (isset($datos[$de]) || ($k === 'cuando' && isset($datos['plazo_compra']))) continue;
      if (DemandaRequisitos::medir(self::MEDIDA[$k], $d, $ficha, $tema)[0] === 'declarado') $datos[$de] = ['estado' => $k === 'barrios' && ($d['preferencia_barrio'] ?? '') === 'sin_preferencia' ? 'sin_preferencia' : 'confirmado', 'valor' => $valor, 'ts' => $creada, 'de_tarea' => true];
    }
    return $datos;
  }

  /** $gestion: ['contacto' => bool, 'responsable' => bool, 'proxima_accion' => bool, 'abierta' => bool]. La fecha en que el panel la vio calificada por
   * primera vez (campo calificacion) se conserva aunque después cambie algo.
   * La calificación de una búsqueda y, de cada dato, si aplica, qué tan importante es, si se confirmó, de dónde sale y cuándo.
   */
  public static function de(array $d, array $ficha, string $tema, ?int $creada, int $corte, array $gestion = []): array
  {
    $datos = self::conocidos($d, $ficha, $tema, $creada);
    // Lo que no dice el cliente sino la tarea: si se le puede contactar, quién responde y si hay un próximo paso con fecha.
    foreach ($gestion as $k => $si) if ($si || $k === 'abierta') $datos[$k] = ['estado' => 'confirmado', 'valor' => $si, 'ts' => $creada, 'de_tarea' => true];
    $version = self::version($corte);
    $ex = $ficha['excepcion'] ?? null;
    $r = self::evaluar($tema, $datos, is_array($ex['valor'] ?? null) ? (array) ($ex['valor']['campos'] ?? []) : [], $version);
    $iso = fn($ts) => $ts !== null && $ts > 0 ? DemandaArriendo::iso((int) $ts) : null;
    $inicio = self::desde($version);
    $atributos = $pend = $listos = [];
    foreach ($version['campos'] as $k => $regla) {
      if ($k === 'operacion') continue;
      $c = $r['campos'][$k];
      $x = null;
      foreach ($regla['de'] ?? [$k] as $f) if (isset($datos[$f]) && ($x === null || !in_array($x['estado'], self::CON_VALOR, true))) $x = $datos[$f];
      $fuente = $x !== null ? (!empty($x['de_tarea']) ? 'tarea_o_llamada' : 'ficha_del_cliente') : null;
      $estado = $x !== null ? (in_array($x['estado'], self::CON_VALOR, true) ? 'confirmado' : $x['estado']) : 'sin_dato';
      if ($x === null && isset(self::MEDIDA[$k])) {
        $m = DemandaRequisitos::medir(self::MEDIDA[$k], $d, $ficha, $tema)[0];
        // Lo del anuncio y lo del texto se dicen aparte: nadie lo ha confirmado con el cliente.
        if (in_array($m, ['anuncio', 'indicio'], true)) { $fuente = $m === 'anuncio' ? 'anuncio' : 'texto'; $estado = 'por_confirmar'; }
      }
      if ($c['aplica'] === false) { $estado = 'no_aplica'; $fuente = 'reglas'; $x = null; }
      $atributos[$k] = ['aplica' => $c['aplica'], 'necesario' => $c['necesario'], 'estado' => $estado, 'prioridad' => self::PRIORIDAD[$x['estado'] ?? ''] ?? null, 'fuente' => $fuente,
        'fecha' => $iso($x['ts'] ?? ($fuente === 'anuncio' || $fuente === 'texto' ? $creada : null))];
      if ($c['necesario']) {
        $ts = max((int) $creada, ...array_map(fn($f) => (int) ($datos[$f]['ts'] ?? 0), $regla['de'] ?? [$k]));
        if ($c['respondido']) $listos[] = $ts; else $pend[] = max($ts, $inicio);
      }
    }
    return ['atributos' => $atributos, 'calificacion' => [
      'estado' => $r['estado'], 'completa' => $r['completa'], 'version_reglas' => $version['version'], 'reglas_desde' => $version['desde'], 'campos_pendientes' => $r['pendientes'],
      'pendiente_desde' => $pend ? $iso(min($pend)) : null, 'calificada_desde' => !$r['pendientes'] && $listos ? $iso(max($listos)) : null, 'calificada_en' => $iso($ficha['calificacion']['ts'] ?? null),
      'excepcion' => $r['estado'] === 'calificada_con_excepcion' ? ['fecha' => $iso($ex['ts'] ?? null), 'id_empleado' => ($ex['quien'] ?? '') !== '' ? (string) $ex['quien'] : null] : null,
    ]];
  }

  /**
   * Búsquedas calificadas, con excepción y pendientes (suman el total), y completas, en el período y por mes; y qué dato falta
   * más. $busquedas: [['mes' => AAAA-MM, 'calificacion' => de()['calificacion']]].
   */
  public static function resumen(array $busquedas): array
  {
    $cero = ['busquedas' => 0, 'calificadas' => 0, 'con_excepcion' => 0, 'pendientes' => 0, 'completas' => 0];
    $total = $cero;
    $meses = $faltan = [];
    $clave = ['calificada' => 'calificadas', 'calificada_con_excepcion' => 'con_excepcion', 'pendiente' => 'pendientes'];
    foreach ($busquedas as $b) {
      $c = $b['calificacion'];
      $m = $meses[$b['mes']] ?? $cero;
      foreach (['busquedas', $clave[$c['estado']]] as $k) { $total[$k]++; $m[$k]++; }
      if ($c['completa']) { $total['completas']++; $m['completas']++; }
      $meses[$b['mes']] = $m;
      foreach ($c['campos_pendientes'] as $k) $faltan[$k] = ($faltan[$k] ?? 0) + 1;
    }
    ksort($meses);
    arsort($faltan);
    $campos = self::version(PHP_INT_MAX)['campos'];
    return $total + ['por_mes' => array_map(fn($m, $x) => ['mes' => $m] + $x, array_keys($meses), $meses),
      'faltantes' => array_map(fn($k, $n) => ['campo' => $k, 'nombre' => $campos[$k]['nombre'] ?? $k, 'busquedas' => $n], array_keys($faltan), $faltan)];
  }
}
