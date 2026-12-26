<?php
// RecuperacionMercadeo.php - Ingreso de SKC por negocios que Mercadeo recuperó (documento SKC 2.3B).
//
//   GET  reportes/tickets/control-cierres              lineas[].total.recuperacion_mercadeo (solo el agregado)
//   GET  reportes/negocios/recaudos                    qué negocios recuperados debe conciliar Gestión Financiera y qué falta
//   POST reportes/negocios/recaudos/registrar          Gestión Financiera entrega los cobros de esos negocios (con el token)
//
// Un negocio es recuperado solo si se puede comprobar toda la cadena, en este orden:
//   cierre perdido o postergación (wp_scm_task_closures) → intervención de Mercadeo con su soporte (wp_scm_marketing_recoveries,
//   panel comercial) → la búsqueda se reactivó → contrato entregado o venta registrada de la misma línea.
// Una retoma sin intervención, la que vuelve sola en su fecha o la que hizo su propio responsable no es recuperación.
//
// El dinero es lo cobrado que le queda a SKC, sin impuestos ni valores de terceros, y lo entrega Gestión Financiera por
// identificador de negocio: aquí no se calcula con el canon, el precio ni el presupuesto.
// Solo hay cifra («conciliado») con el registro de Mercadeo y los cobros completos hasta el corte. Si algo falta, el estado es
// pendiente o parcial con su razón, y los importes van en null. Cero solo si se concilió y no hubo cobros.
//
// Las reglas de lo que guarda Mercadeo están en el panel (src/Commercial/Recovery/MarketingRecoveries.php): un cambio de columnas o
// de valores va en los dos.

require_once __DIR__ . '/ControlCierres.php';
require_once __DIR__ . '/IntervencionesRecuperacion.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/VentasConciliadas.php';

class RecuperacionMercadeo
{
  const VERSION = 1;
  const MONEDA = 'COP';
  /** Días que tiene la búsqueda para reactivarse después de la intervención. Criterio nuestro, por confirmar con gerencia. */
  const VENTANA_DIAS = 90;
  /** Lo que se cobra en cada línea. */
  const CONCEPTOS = ['arriendo' => 'honorarios_administracion', 'venta' => 'comision_venta'];
  const PREFIJOS = ['arriendo' => 'contrato', 'venta' => 'venta'];
  const TIPOS = ['cobro', 'devolucion', 'anulacion'];
  const MAXIMO_MOVIMIENTOS = 2000;

  // ======================================================================
  //  Reglas (sin base de datos; tests/RecuperacionMercadeoTest.php)
  // ======================================================================

  public static function dia(int $ts): string
  {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(CalidadAtencion::ZONA))->format('Y-m-d');
  }

  private static function abierto(string $estado): bool
  {
    $e = trim($estado);
    return $e !== '' && !in_array($e, MotivosCatalogo::CERRADOS, true) && !in_array($e, MotivosCatalogo::POSTERGADOS, true);
  }

  /** ¿Esa fila de wp_scm_task_closures dejó la búsqueda perdida o en pausa? (no si arrendó con nosotros o sigue en otra tarea) */
  public static function esPerdida(array $fila): bool
  {
    if ($fila['accion'] === 'postergacion') return true;
    return $fila['accion'] === 'cierre' && !in_array((string) $fila['resultado'], array_merge(['R01'], MotivosCatalogo::ENLAZADOS), true);
  }

  /** Desde cuándo está activo para todo el equipo el registro de Mercadeo; null si está en prueba, apagado o sin usar. */
  public static function inicio(array $filas): ?int
  {
    $alcances = array_values(array_filter($filas, fn($f) => $f['accion'] === 'alcance'));
    usort($alcances, fn($a, $b) => (int) $a['id'] <=> (int) $b['id']);
    $u = $alcances ? end($alcances) : null;
    return $u !== null && $u['alcance'] === 'activa' ? (int) $u['creado_en'] : null;
  }

  /** Intervenciones vigentes: las registradas que no se anularon. */
  public static function vigentes(array $filas): array
  {
    $anuladas = [];
    foreach ($filas as $f) if ($f['accion'] === 'anulacion') $anuladas[(int) $f['id_anula']] = true;
    return array_values(array_filter($filas, fn($f) => $f['accion'] === 'registro' && !isset($anuladas[(int) $f['id']])));
  }

  /**
   * En qué terminó una intervención: recuperado, en_curso, descartado o por_aclarar (hay negocio y falta un enlace).
   * @param array $i Fila de wp_scm_marketing_recoveries, con linea y verificada (null si su soporte la prueba; si no, el motivo)
   * @param array $x cierres: filas de wp_scm_task_closures de las tareas del cliente; cambios: [{id_tarea, ts, a, automatico}];
   *   tareas: [_ID => {ts, linea, estado}] del mismo cliente; negocios: [{id_negocio, id_tarea, ts, id_empleado}] de esa línea;
   *   ajenas: [_ID => true] tareas «Vendido» que se sabe que no vendimos nosotros
   * @return array{resultado:string, razon:?string, perdida:?array, reactivacion:?array, negocio:?array}
   */
  public static function cadena(array $i, array $x, int $ahora): array
  {
    $tarea = (int) $i['id_tarea'];
    $ts = (int) $i['fecha'];
    $out = ['resultado' => 'descartado', 'razon' => null, 'perdida' => null, 'reactivacion' => null, 'negocio' => null];
    $fin = function (string $r, ?string $razon) use (&$out) { return ['resultado' => $r, 'razon' => $razon] + $out; };
    if (($i['verificada'] ?? null) !== null) return $fin('descartado', $i['verificada']);

    $perdida = null;
    foreach ($x['cierres'] as $c) {
      if ((int) $c['id_tarea'] !== $tarea || !self::esPerdida($c) || (int) $c['fecha'] > $ts) continue;
      if ($perdida === null || [(int) $c['fecha'], (int) $c['id']] > [(int) $perdida['fecha'], (int) $perdida['id']]) $perdida = $c;
    }
    if ($perdida === null) return $fin('descartado', 'sin_perdida_anterior');
    $out['perdida'] = ['id_evento' => $perdida['accion'] . ':' . (int) $perdida['id'], 'tipo' => $perdida['accion'], 'fecha_ts' => (int) $perdida['fecha']];
    if (trim((string) $perdida['id_empleado']) !== '' && trim((string) $perdida['id_empleado']) === trim((string) $i['id_empleado'])) return $fin('descartado', 'la_hizo_su_responsable');

    // Tareas del mismo cliente y línea que nacieron después de perderse: si vuelve a llamar, llega por otra tarea.
    $nuevas = array_filter($x['tareas'], fn($t, $id) => (int) $id !== $tarea && $t['linea'] === $i['linea'] && $t['ts'] > (int) $perdida['fecha'] && trim($t['estado']) !== 'Duplicado', ARRAY_FILTER_USE_BOTH);
    $vueltas = [];
    foreach ($x['cambios'] as $c) if ((int) $c['id_tarea'] === $tarea && $c['ts'] > (int) $perdida['fecha'] && self::abierto((string) $c['a'])) $vueltas[] = ['ts' => $c['ts'], 'id_tarea' => $tarea, 'automatico' => (bool) $c['automatico']];
    foreach ($nuevas as $id => $t) $vueltas[] = ['ts' => $t['ts'], 'id_tarea' => (int) $id, 'automatico' => false];
    usort($vueltas, fn($a, $b) => [$a['ts'], $a['id_tarea']] <=> [$b['ts'], $b['id_tarea']]);
    if ($vueltas && $vueltas[0]['ts'] <= $ts) return $fin('descartado', 'ya_estaba_activa');

    $suyas = [$tarea => true] + array_fill_keys(array_map('intval', array_keys($nuevas)), true);
    $negocios = array_values(array_filter($x['negocios'], fn($n) => isset($suyas[(int) $n['id_tarea']])));
    usort($negocios, fn($a, $b) => [$a['ts'], $a['id_negocio']] <=> [$b['ts'], $b['id_negocio']]);
    foreach ($negocios as $n) if (self::dia($n['ts']) < self::dia($ts)) return $fin('descartado', 'negocio_anterior');

    $vuelta = $vueltas[0] ?? null;
    if ($vuelta === null) {
      if ($negocios) return $fin('por_aclarar', 'sin_reactivacion_registrada');
      if (self::ganada($x, [$tarea])) return $fin('por_aclarar', 'sin_negocio_enlazado');
      return $ahora - $ts > self::VENTANA_DIAS * 86400 ? $fin('descartado', 'no_se_reactivo') : $fin('en_curso', 'sin_reactivar');
    }
    $out['reactivacion'] = ['fecha_ts' => $vuelta['ts'], 'id_tarea' => $vuelta['id_tarea']];
    if ($vuelta['automatico']) return $fin('descartado', 'retoma_ordinaria');
    if ($vuelta['ts'] - $ts > self::VENTANA_DIAS * 86400) return $fin('descartado', 'fuera_de_plazo');

    $negocio = null;
    foreach ($negocios as $n) if ($negocio === null && self::dia($n['ts']) >= self::dia($vuelta['ts'])) $negocio = $n;
    // Si se volvió a perder, lo que la recuperó después fue otra cosa.
    foreach ($x['cierres'] as $c) {
      if (isset($suyas[(int) $c['id_tarea']]) && $c['accion'] === 'cierre' && self::esPerdida($c) && (int) $c['fecha'] > $vuelta['ts']
        && ($negocio === null || self::dia((int) $c['fecha']) < self::dia($negocio['ts']))) return $fin('descartado', 'se_perdio_otra_vez');
    }
    if ($negocio === null) return self::ganada($x, array_keys($suyas)) ? $fin('por_aclarar', 'sin_negocio_enlazado') : $fin('en_curso', 'sin_negocio');
    $out['negocio'] = $negocio;
    return $fin('recuperado', null);
  }

  /** ¿Alguna de esas tareas dice Entregado o Vendido? No cuentan las ventas que se sabe que no son nuestras. */
  private static function ganada(array $x, array $ids): bool
  {
    foreach ($ids as $id) if (in_array(trim((string) ($x['tareas'][$id]['estado'] ?? '')), ['Entregado', 'Vendido'], true) && !isset($x['ajenas'][$id])) return true;
    return false;
  }

  /** Los negocios recuperados, cada uno una vez aunque tenga varias tareas o intervenciones: vale la primera. */
  public static function unicos(array $cadenas): array
  {
    $out = [];
    usort($cadenas, fn($a, $b) => [$a['fecha_ts'], $a['id_intervencion']] <=> [$b['fecha_ts'], $b['id_intervencion']]);
    foreach ($cadenas as $c) if ($c['resultado'] === 'recuperado') $out[$c['negocio']['id_negocio']] = $out[$c['negocio']['id_negocio']] ?? $c;
    return $out;
  }

  /** ¿Esos cortes cubren todos los días entre dos fechas (AAAA-MM-DD)? */
  public static function cubre(array $cortes, string $desde, string $hasta): bool
  {
    usort($cortes, fn($a, $b) => [$a['desde'], $a['hasta']] <=> [$b['desde'], $b['hasta']]);
    $falta = $desde;
    foreach ($cortes as $c) {
      if ($falta > $hasta) break;
      if ($c['desde'] <= $falta && $c['hasta'] >= $falta) $falta = (new DateTimeImmutable($c['hasta']))->modify('+1 day')->format('Y-m-d');
    }
    return $falta > $hasta;
  }

  /** Hasta qué día quedó cubierto sin saltos desde una fecha; null si ni ese día. */
  public static function cubiertoHasta(array $cortes, string $desde): ?string
  {
    usort($cortes, fn($a, $b) => [$a['desde'], $a['hasta']] <=> [$b['desde'], $b['hasta']]);
    $falta = $desde;
    foreach ($cortes as $c) if ($c['desde'] <= $falta && $c['hasta'] >= $falta) $falta = (new DateTimeImmutable($c['hasta']))->modify('+1 day')->format('Y-m-d');
    return $falta === $desde ? null : (new DateTimeImmutable($falta))->modify('-1 day')->format('Y-m-d');
  }

  private static function centavos($v): int
  {
    return (int) round((float) $v * 100);
  }

  /** Pesos con centavos solo si los hay. */
  private static function pesos(int $centavos)
  {
    return $centavos % 100 === 0 ? intdiv($centavos, 100) : $centavos / 100;
  }

  /**
   * recuperacion_mercadeo de una línea y un período.
   * @param int|null $inicio self::inicio
   * @param array $cadenas Las de esa línea, con fecha_ts e id_intervencion
   * @param array $cortes [{desde, hasta, negocios[]}] de Gestión Financiera para esa línea
   * @param array $movimientos [{id_movimiento, linea_concepto, id_negocio, concepto, tipo, ajusta, ts, ingreso_propio}], también los de otros períodos
   */
  public static function bloque(string $linea, bool $permitido, ?int $inicio, array $cadenas, array $cortes, array $movimientos, int $ini, int $fin, int $ahora): array
  {
    $mesAbierto = IntervencionesRecuperacion::corteMesesCerrados($ahora);
    $corte = min($fin, $mesAbierto - 1);
    $a = self::dia($ini);
    $b = self::dia($corte);
    $sin = fn(string $estado, string $razon) => ['estado' => $estado, 'moneda' => self::MONEDA, 'negocios' => null, 'ingreso_cop' => null, 'razon' => $razon, 'cobertura' => ['corte' => $corte >= $ini ? $b : null,
      'comercial_desde' => $permitido && $inicio !== null ? DemandaArriendo::iso($inicio) : null, 'financiera_hasta' => $permitido ? self::cubiertoHasta($cortes, $a) : null]];
    if (!$permitido) return $sin('pendiente', 'sin_permiso');
    if ($inicio === null) return $sin('pendiente', 'registro_de_mercadeo_sin_activar');
    if ($corte < $ini) return $sin('pendiente', 'periodo_abierto');
    if ($inicio > $corte) return $sin('pendiente', 'antes_del_registro_de_mercadeo');
    if (self::dia($inicio) > $a) return $sin('parcial', 'antes_del_registro_de_mercadeo');
    if (self::cubiertoHasta($cortes, $a) === null) return $sin('pendiente', 'sin_recaudos_de_financiera');
    if (!self::cubre($cortes, $a, $b)) return $sin('parcial', 'recaudos_incompletos');
    foreach ($cadenas as $c) if ($c['resultado'] === 'por_aclarar' && $c['fecha_ts'] <= $corte) return $sin('parcial', 'negocios_por_enlazar');

    $negocios = array_filter(self::unicos($cadenas), fn($c) => $c['negocio']['ts'] <= $corte);
    foreach ($negocios as $id => $c) {
      $suyos = array_values(array_filter($cortes, fn($x) => in_array($id, $x['negocios'], true)));
      if (!self::cubre($suyos, max($a, self::dia($c['negocio']['ts'])), $b)) return $sin('parcial', 'negocios_sin_conciliar');
    }
    // Solo cuenta lo cobrado desde el negocio y desde que hay registro. Devolver algo que no contó tampoco resta.
    $cuenta = fn($m) => isset($negocios[$m['id_negocio']]) && $m['concepto'] === self::CONCEPTOS[$linea] && $m['ts'] >= $inicio && self::dia($m['ts']) >= self::dia($negocios[$m['id_negocio']]['negocio']['ts']);
    $cobros = [];
    foreach ($movimientos as $m) if ($m['tipo'] === 'cobro' && $cuenta($m)) $cobros[$m['id_movimiento'] . '|' . $m['linea_concepto']] = true;
    $vistos = [];
    $conCobro = [];
    $suma = 0;
    foreach ($movimientos as $m) {
      $k = $m['id_movimiento'] . '|' . $m['linea_concepto'];
      if ($m['ts'] < $ini || $m['ts'] > $corte || isset($vistos[$k]) || !$cuenta($m)) continue;
      if ($m['tipo'] !== 'cobro' && !isset($cobros[$m['ajusta'] . '|' . $m['linea_concepto']])) continue;
      $vistos[$k] = true;
      $conCobro[$m['id_negocio']] = true;
      $suma += self::centavos($m['ingreso_propio']);
    }
    return ['estado' => 'conciliado', 'negocios' => count($conCobro), 'ingreso_cop' => self::pesos($suma), 'razon' => null] + $sin('conciliado', '');
  }

  /**
   * Valida lo que envía Gestión Financiera.
   * @param array $previos [id_movimiento|linea_concepto => fila guardada] de los movimientos y de los que se ajustan
   * @param array $ajustado [id_movimiento|linea_concepto => centavos ya devueltos]
   * @return array{errores:array, conflicto:bool, datos:?array, nuevos:array}
   */
  public static function validarCorte(array $b, int $ahora, array $previos = [], array $ajustado = []): array
  {
    $e = [];
    $conflicto = false;
    $texto = fn($v) => is_scalar($v) ? trim((string) $v) : '';
    $id = $texto($b['id_corte'] ?? '');
    if (!preg_match('/^[A-Za-z0-9:_.\-]{6,80}$/', $id)) $e['id_corte'] = 'id_corte: de 6 a 80 letras, números o : _ . -';
    $linea = strtolower($texto($b['linea'] ?? ''));
    if (!isset(self::CONCEPTOS[$linea])) $e['linea'] = 'linea debe ser arriendo o venta.';
    $fecha = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto($v)) && ($d = DateTimeImmutable::createFromFormat('!Y-m-d', $texto($v))) && $d->format('Y-m-d') === $texto($v) ? $texto($v) : null;
    $desde = $fecha($b['desde'] ?? '');
    $hasta = $fecha($b['hasta'] ?? '');
    if ($desde === null || $hasta === null || $desde > $hasta) $e['periodo'] = 'desde y hasta deben ser fechas AAAA-MM-DD en orden.';
    elseif ($hasta > self::dia($ahora)) $e['periodo'] = 'No se puede conciliar un día que no ha llegado.';
    $negocios = is_array($b['negocios'] ?? null) ? array_values(array_unique(array_map($texto, $b['negocios']))) : null;
    if ($negocios === null) $e['negocios'] = 'Envíe la lista de negocios conciliados; vacía si no hay ninguno.';
    elseif (!isset($e['linea'])) foreach ($negocios as $n) if (!preg_match('/^' . self::PREFIJOS[$linea] . ':[1-9]\d*$/', $n)) $e['negocios'] = "{$n} no es un negocio de {$linea}: se espera " . self::PREFIJOS[$linea] . ':<número>.';
    $lista = $b['movimientos'] ?? null;
    if (!is_array($lista)) $e['movimientos'] = 'Envíe la lista de movimientos; vacía si no hubo.';
    elseif (count($lista) > self::MAXIMO_MOVIMIENTOS) $e['movimientos'] = 'Máximo ' . self::MAXIMO_MOVIMIENTOS . ' movimientos por envío.';
    if ($e) return ['errores' => $e, 'conflicto' => false, 'datos' => null, 'nuevos' => []];

    $nuevos = [];
    $todos = $previos;
    foreach (array_values($lista) as $n => $m) {
      $mal = function (string $que) use (&$e, $n) { $e["movimientos[{$n}]"] = $que; };
      if (!is_array($m)) { $mal('Cada movimiento es un objeto.'); continue; }
      $f = ['id_movimiento' => $texto($m['id_movimiento'] ?? ''), 'linea_concepto' => $texto($m['linea_concepto'] ?? '1'), 'id_negocio' => $texto($m['id_negocio'] ?? ''), 'concepto' => $texto($m['concepto'] ?? ''),
        'tipo' => $texto($m['tipo'] ?? ''), 'ajusta' => $texto($m['ajusta'] ?? ''), 'motivo' => mb_substr($texto($m['motivo'] ?? ''), 0, 250, 'UTF-8')];
      $k = $f['id_movimiento'] . '|' . $f['linea_concepto'];
      $iso = $texto($m['fecha'] ?? '');
      $cuando = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+\-]\d{2}:\d{2})$/', $iso) ? strtotime($iso) : false;
      if (!preg_match('/^[A-Za-z0-9:_.\-]{1,80}$/', $f['id_movimiento']) || !preg_match('/^[A-Za-z0-9:_.\-]{1,40}$/', $f['linea_concepto'])) { $mal('Falta id_movimiento o linea_concepto.'); continue; }
      if (isset($nuevos[$k])) { $mal("El movimiento {$k} viene dos veces."); continue; }
      if (!in_array($f['id_negocio'], $negocios, true)) { $mal('id_negocio debe estar en la lista de negocios del envío.'); continue; }
      if ($f['concepto'] !== self::CONCEPTOS[$linea]) { $mal("En {$linea} solo cuenta el concepto " . self::CONCEPTOS[$linea] . '.'); continue; }
      if ($cuando === false) { $mal('fecha con hora y zona: 2027-02-03T10:15:00-05:00.'); continue; }
      if (self::dia($cuando) < $desde || self::dia($cuando) > $hasta) { $mal('La fecha está fuera del período del envío.'); continue; }
      if (!in_array($f['tipo'], self::TIPOS, true)) { $mal('tipo debe ser cobro, devolucion o anulacion.'); continue; }
      foreach (['ingreso_propio_cop', 'impuestos_cop', 'terceros_cop'] as $c) if (!is_int($m[$c] ?? null) && !is_float($m[$c] ?? null)) { $mal("{$c} es un número; 0 si no hay."); continue 2; }
      $propio = self::centavos($m['ingreso_propio_cop']);
      if ($f['tipo'] === 'cobro' ? $propio <= 0 : $propio >= 0) { $mal('Un cobro es positivo; una devolución o una anulación, negativa.'); continue; }
      $f += ['ts' => $cuando, 'ingreso_propio' => $propio / 100, 'impuestos' => self::centavos($m['impuestos_cop']) / 100, 'terceros' => self::centavos($m['terceros_cop']) / 100];
      if (isset($previos[$k])) {
        $p = $previos[$k];
        $igual = $p['id_negocio'] === $f['id_negocio'] && $p['concepto'] === $f['concepto'] && $p['tipo'] === $f['tipo'] && (int) $p['ts'] === $cuando && self::centavos($p['ingreso_propio']) === $propio && (string) $p['ajusta'] === $f['ajusta'];
        if (!$igual) { $conflicto = true; $mal("El movimiento {$k} ya se registró con otros datos: corríjalo con una anulación."); }
        continue;
      }
      if ($f['tipo'] !== 'cobro' && ($f['ajusta'] === '' || $f['motivo'] === '')) { $mal('Un ajuste lleva ajusta (el id_movimiento del cobro) y motivo.'); continue; }
      $nuevos[$k] = $f;
      $todos[$k] = $f;
    }
    // Un cobro no se puede devolver dos veces: lo ajustado nunca pasa de lo cobrado.
    foreach ($nuevos as $k => $f) {
      if ($f['tipo'] === 'cobro') continue;
      $o = $f['ajusta'] . '|' . $f['linea_concepto'];
      $original = $todos[$o] ?? null;
      if ($original === null || $original['tipo'] !== 'cobro' || $original['id_negocio'] !== $f['id_negocio']) { $e["movimientos[{$k}]"] = "No existe el cobro {$o} de ese negocio."; continue; }
      if ($f['ts'] < (int) $original['ts']) { $e["movimientos[{$k}]"] = 'El ajuste es anterior al cobro.'; continue; }
      $ajustado[$o] = ($ajustado[$o] ?? 0) - self::centavos($f['ingreso_propio']);
      if ($ajustado[$o] > self::centavos($original['ingreso_propio'])) $e["movimientos[{$k}]"] = "El cobro {$o} ya se había ajustado: la devolución pasa de lo cobrado.";
    }
    return ['errores' => $e, 'conflicto' => $conflicto, 'datos' => $e ? null : ['id_corte' => $id, 'linea' => $linea, 'desde' => $desde, 'hasta' => $hasta, 'negocios' => $negocios], 'nuevos' => $e ? [] : $nuevos];
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** Lo que se agrega a cada línea de reportes/tickets/control-cierres: [linea => recuperacion_mercadeo]. */
  public static function paraControl(mysqli $db, array $lineas, bool $permitido, array $ids, int $ini, int $fin, int $ahora): array
  {
    $h = $permitido ? self::hechos($db, $ahora) : null;
    $out = [];
    foreach ($lineas as $l) {
      $suyas = $h === null ? [] : array_values(array_filter($h['cadenas'], fn($c) => $c['linea'] === $l && (!$ids || in_array((string) ($c['negocio']['id_empleado'] ?? $c['responsable']), $ids, true))));
      $out[$l] = self::bloque($l, $permitido, $h['inicio'] ?? null, $suyas, $h['cortes'][$l] ?? [], $h['movimientos'][$l] ?? [], $ini, $fin, $ahora);
    }
    return $out;
  }

  /** GET reportes/negocios/recaudos */
  public static function listar(): void
  {
    $alcance = DemandaArriendo::alcance();
    if (($alcance['rol'] ?? '') !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'Los negocios recuperados y sus cobros solo los ve gerencia.'], 403);
    $pedida = strtolower(trim((string) param('linea', '')));
    if ($pedida !== '' && !isset(self::CONCEPTOS[$pedida])) json(['success' => false, 'error' => true, 'message' => 'linea debe ser arriendo o venta.'], 400);
    $db = db();
    $ahora = time();
    $h = self::hechos($db, $ahora);
    $iso = fn(?int $t) => $t === null ? null : DemandaArriendo::iso($t);
    $codigo = OfertaCobertura::puedeVerCodigo();
    $salida = [];
    foreach ($pedida !== '' ? [$pedida] : array_keys(self::CONCEPTOS) as $l) {
      $suyas = array_values(array_filter($h['cadenas'], fn($c) => $c['linea'] === $l));
      $cortes = $h['cortes'][$l] ?? [];
      $negocios = [];
      foreach (self::unicos($suyas) as $id => $c) {
        $movs = array_values(array_filter($h['movimientos'][$l] ?? [], fn($m) => $m['id_negocio'] === $id));
        $negocios[] = ['id_negocio' => $id, 'fecha_negocio' => $iso($c['negocio']['ts']), 'id_tarea' => (int) $c['negocio']['id_tarea'], 'id_tarea_perdida' => $c['id_tarea'], 'id_empleado' => $c['negocio']['id_empleado'] ?: null,
          'perdida' => ['id_evento' => $c['perdida']['id_evento'], 'tipo' => $c['perdida']['tipo'], 'fecha' => $iso($c['perdida']['fecha_ts'])],
          'intervencion' => ['id' => $c['id_intervencion'], 'fecha' => $iso($c['fecha_ts']), 'id_empleado' => $c['actor'], 'accion' => $c['gestion'], 'evidencia' => $c['evidencia']],
          'reactivacion' => ['fecha' => $iso($c['reactivacion']['fecha_ts']), 'id_tarea' => $c['reactivacion']['id_tarea']],
          'conciliar_desde' => self::dia($c['negocio']['ts']), 'conciliado_hasta' => self::cubiertoHasta(array_values(array_filter($cortes, fn($x) => in_array($id, $x['negocios'], true))), self::dia($c['negocio']['ts'])),
          'movimientos' => count($movs), 'ingreso_cop' => $movs ? self::pesos(array_sum(array_map(fn($m) => self::centavos($m['ingreso_propio']), $movs))) : null]
          + ($codigo ? ['codigo_inmueble' => $c['negocio']['codigo'] ?: null] : []);
      }
      $razones = [];
      foreach ($suyas as $c) if ($c['resultado'] !== 'recuperado') $razones[$c['resultado']][$c['razon']] = ($razones[$c['resultado']][$c['razon']] ?? 0) + 1;
      $salida[] = ['linea' => $l, 'concepto' => self::CONCEPTOS[$l], 'intervenciones' => count($suyas), 'negocios' => $negocios, 'sin_negocio' => $razones ?: new stdClass(),
        'por_aclarar' => array_values(array_map(fn($c) => ['id_intervencion' => $c['id_intervencion'], 'id_tarea' => $c['id_tarea'], 'razon' => $c['razon']], array_filter($suyas, fn($c) => $c['resultado'] === 'por_aclarar'))),
        'cortes' => array_map(fn($c) => ['id_corte' => $c['id_corte'], 'desde' => $c['desde'], 'hasta' => $c['hasta'], 'negocios' => count($c['negocios'])], $cortes)];
    }
    json(['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'registro_de_mercadeo_desde' => $iso($h['inicio']), 'moneda' => self::MONEDA, 'lineas' => $salida, 'meta' => self::meta()]);
  }

  /** POST reportes/negocios/recaudos/registrar */
  public static function registrar(): void
  {
    $quien = class_exists('ApiClaves') ? ApiClaves::identificar($_SERVER) : ['tipo' => 'anonimo', 'sistema' => ''];
    if ($quien['tipo'] !== 'token') json(['success' => false, 'error' => true, 'message' => 'Registrar cobros pide el token de la API (cabecera X-Reportes-Token).'], 401);
    $body = json_body();
    $body = is_array($body) ? $body : [];
    $db = db();
    self::asegurarTablas($db);
    [$tc, $tm] = [self::tabla('cortes'), self::tabla('movimientos')];
    $e = fn($v) => "'" . $db->real_escape_string((string) $v) . "'";
    $db->begin_transaction();
    // Un envío a la vez: dos iguales al tiempo no pueden pasar los dos la revisión.
    $candado = CalidadAtencion::q($db, "SELECT GET_LOCK('" . DB_PREFIX . "rg_recaudos', 10) AS ok")[0]['ok'] ?? 0;
    if ((int) $candado !== 1) json(['success' => false, 'error' => true, 'message' => 'Hay otro envío en curso. Intente de nuevo.'], 503);
    $ids = [];
    foreach (is_array($body['movimientos'] ?? null) ? array_slice($body['movimientos'], 0, self::MAXIMO_MOVIMIENTOS) : [] as $m) {
      foreach (['id_movimiento', 'ajusta'] as $c) if (is_array($m) && is_scalar($m[$c] ?? null) && trim((string) $m[$c]) !== '') $ids[trim((string) $m[$c])] = true;
    }
    $previos = [];
    $ajustado = [];
    if ($ids) {
      $en = implode(',', array_map($e, array_keys($ids)));
      foreach (CalidadAtencion::q($db, "SELECT id_movimiento, linea_concepto, id_negocio, concepto, tipo, fecha_ts AS ts, ingreso_propio, ajusta FROM `{$tm}` WHERE id_movimiento IN ({$en}) OR ajusta IN ({$en})") as $r) {
        $previos[$r['id_movimiento'] . '|' . $r['linea_concepto']] = $r;
        if ($r['tipo'] !== 'cobro') $ajustado[$r['ajusta'] . '|' . $r['linea_concepto']] = ($ajustado[$r['ajusta'] . '|' . $r['linea_concepto']] ?? 0) - self::centavos($r['ingreso_propio']);
      }
    }
    $v = self::validarCorte($body, time(), $previos, $ajustado);
    if (!$v['errores']) foreach (self::inexistentes($db, $v['datos']['linea'], $v['datos']['negocios']) as $n) $v['errores']['negocios'] = "El negocio {$n} no existe.";
    if ($v['errores']) json(['success' => false, 'error' => true, 'message' => 'No se registró ningún cobro.', 'errores' => $v['errores']], $v['conflicto'] ? 409 : 422);
    $d = $v['datos'];
    sort($d['negocios']);
    $negocios = json_encode($d['negocios']);
    $previo = CalidadAtencion::q($db, "SELECT linea, desde, hasta, negocios FROM `{$tc}` WHERE id_corte = {$e($d['id_corte'])} LIMIT 1")[0] ?? null;
    if ($previo !== null && [$previo['linea'], $previo['desde'], $previo['hasta'], $previo['negocios']] !== [$d['linea'], $d['desde'], $d['hasta'], $negocios]) json(['success' => false, 'error' => true, 'message' => "Ya existe otro envío con id_corte {$d['id_corte']}."], 409);
    $sistema = $e(mb_substr((string) ($quien['sistema'] ?? ''), 0, 40));
    $hoy = $e(date('Y-m-d H:i:s'));
    $ok = $previo !== null || $db->query("INSERT INTO `{$tc}` (id_corte, linea, desde, hasta, negocios, sistema, registrado_en) VALUES ({$e($d['id_corte'])}, {$e($d['linea'])}, {$e($d['desde'])}, {$e($d['hasta'])}, {$e($negocios)}, {$sistema}, {$hoy})");
    foreach ($v['nuevos'] as $m) {
      $ok = $ok && $db->query("INSERT INTO `{$tm}` (id_movimiento, linea_concepto, id_corte, linea, id_negocio, concepto, tipo, fecha_ts, ingreso_propio, impuestos, terceros, ajusta, motivo, sistema, registrado_en) VALUES ({$e($m['id_movimiento'])}, {$e($m['linea_concepto'])}, "
        . "{$e($d['id_corte'])}, {$e($d['linea'])}, {$e($m['id_negocio'])}, {$e($m['concepto'])}, {$e($m['tipo'])}, " . (int) $m['ts'] . ", {$e(number_format($m['ingreso_propio'], 2, '.', ''))}, {$e(number_format($m['impuestos'], 2, '.', ''))}, {$e(number_format($m['terceros'], 2, '.', ''))}, {$e($m['ajusta'])}, {$e($m['motivo'])}, {$sistema}, {$hoy})");
    }
    if (!$ok) {
      $detalle = $db->error;
      $db->rollback();
      json(['success' => false, 'error' => true, 'message' => 'No se pudieron guardar los cobros.', 'detail' => $detalle], 500);
    }
    $db->commit();
    json(['success' => true, 'id_corte' => $d['id_corte'], 'ya_existia' => $previo !== null, 'movimientos_nuevos' => count($v['nuevos']), 'movimientos_repetidos' => count($body['movimientos']) - count($v['nuevos'])], $previo === null ? 201 : 200);
  }

  public static function meta(): array
  {
    return [
      'recuperado' => 'Búsqueda perdida o postergada, intervención de Mercadeo con soporte en la tarea, reactivación hasta ' . self::VENTANA_DIAS . ' días después y contrato entregado o venta registrada de la misma línea. Cada negocio cuenta una vez.',
      'no_cuenta' => 'La retoma sin intervención, la que volvió sola en su fecha, la que hizo el responsable de la tarea y la que se volvió a perder antes del negocio.',
      'ingreso' => 'Lo cobrado que le queda a SKC, por la fecha del cobro en Bogotá, sin impuestos ni valores de terceros y con las devoluciones en su fecha. Lo entrega Gestión Financiera; no se calcula con el canon ni con el precio.',
      'estado' => 'conciliado: registro de Mercadeo y cobros completos hasta el corte (el último mes cerrado del período). pendiente o parcial: falta algo, los importes van en null y razon dice qué.',
      'privacidad' => 'Sin nombres, teléfonos ni textos. El código del inmueble solo sale para gerencia, para ubicar el contrato en contabilidad.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  private static function tabla(string $cual): string
  {
    return DB_PREFIX . 'rg_recaudos_' . $cual;
  }

  /** @return array{inicio:?int, cadenas:array, cortes:array, movimientos:array} */
  private static function hechos(mysqli $db, int $ahora): array
  {
    $out = ['inicio' => null, 'cadenas' => [], 'cortes' => [], 'movimientos' => []];
    $t = DB_PREFIX . 'scm_marketing_recoveries';
    if (!CalidadAtencion::existe($db, $t)) return $out;
    $filas = CalidadAtencion::q($db, "SELECT * FROM `{$t}` ORDER BY id");
    $out['inicio'] = self::inicio($filas);
    $out['cadenas'] = self::cadenas($db, self::vigentes($filas), $ahora);
    if (!CalidadAtencion::existe($db, self::tabla('cortes'))) return $out;
    foreach (CalidadAtencion::q($db, 'SELECT id_corte, linea, desde, hasta, negocios FROM `' . self::tabla('cortes') . '` ORDER BY desde, hasta, id') as $r) $out['cortes'][$r['linea']][] = ['negocios' => json_decode((string) $r['negocios'], true) ?: []] + $r;
    foreach (CalidadAtencion::q($db, 'SELECT id_movimiento, linea_concepto, linea, id_negocio, concepto, tipo, ajusta, fecha_ts AS ts, ingreso_propio FROM `' . self::tabla('movimientos') . '` ORDER BY fecha_ts, id') as $r) $out['movimientos'][$r['linea']][] = ['ts' => (int) $r['ts']] + $r;
    return $out;
  }

  private static function cadenas(mysqli $db, array $vigentes, int $ahora): array
  {
    if (!$vigentes) return [];
    $p = DB_PREFIX;
    $tk = "{$p}jet_cct_tickets";
    $campos = '_ID, fecha, cct_created, tema_ayuda, TRIM(estado_comercial) AS estado_comercial, TRIM(CAST(id_empleado AS CHAR)) AS id_empleado, celular_solicitante, celular_wsp, id_cliente, correo_solicitante';
    $en = fn(array $ids) => implode(',', array_map('intval', $ids));
    $tareas = [];
    foreach (CalidadAtencion::q($db, "SELECT {$campos} FROM `{$tk}` WHERE _ID IN (" . $en(array_column($vigentes, 'id_tarea')) . ')') as $r) $tareas[(int) $r['_ID']] = $r;
    // Las demás tareas de esos clientes: quien vuelve a llamar abre otra.
    $claves = array_filter(array_unique(array_map(fn($r) => (string) DemandaArriendo::claveContacto($r), $tareas)));
    $desde = min(array_map(fn($f) => (int) $f['fecha'], $vigentes)) - 400 * 86400;
    $porCliente = [];
    if ($claves) foreach (CalidadAtencion::q($db, "SELECT {$campos} FROM `{$tk}` WHERE cct_created >= '" . date('Y-m-d H:i:s', $desde) . "' OR _ID IN (" . $en(array_keys($tareas)) . ')') as $r) {
      $k = DemandaArriendo::claveContacto($r);
      if ($k !== null && in_array($k, $claves, true)) $porCliente[$k][(int) $r['_ID']] = $r;
    }
    $de = fn(array $r) => ['ts' => DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']) ?? 0, 'linea' => ControlCierres::linea((string) $r['tema_ayuda']), 'estado' => (string) $r['estado_comercial']];
    $ids = array_keys($tareas);
    foreach ($porCliente as $lista) $ids = array_merge($ids, array_keys($lista));
    $ids = array_values(array_unique($ids));

    $cierres = [];
    if (CalidadAtencion::existe($db, "{$p}scm_task_closures")) foreach (CalidadAtencion::q($db, "SELECT id, id_tarea, accion, resultado, id_empleado, fecha FROM `{$p}scm_task_closures` WHERE id_tarea IN (" . $en($ids) . ') ORDER BY fecha, id') as $r) $cierres[(int) $r['id_tarea']][] = $r;
    $cambios = [];
    foreach ([["{$p}jet_cct_notas_ticket", 'observacion'], ["{$p}jet_cct_historial_del_ticket", 'respuesta']] as [$tabla, $col]) {
      if (!CalidadAtencion::existe($db, $tabla)) continue;
      foreach (CalidadAtencion::q($db, "SELECT id_ticket, fecha, cct_created, LEFT(`{$col}`, 400) AS texto FROM `{$tabla}` WHERE TRIM(id_ticket) IN ('" . implode("','", $ids) . "') AND (`{$col}` LIKE '%Estado comercial actualizado de %' OR `{$col}` LIKE 'La tarea volvi%')") as $r) {
        $texto = html_entity_decode((string) $r['texto'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $ts = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']);
        if ($ts === null) continue;
        $id = (int) trim((string) $r['id_ticket']);
        if (preg_match('/Estado comercial actualizado de "[^"]*" a "([^"]*)"/u', $texto, $m)) $cambios[$id][] = ['id_tarea' => $id, 'ts' => $ts, 'a' => $m[1], 'automatico' => false];
        elseif (preg_match('/^La tarea volvió a "([^"]*)"/u', $texto, $m)) $cambios[$id][] = ['id_tarea' => $id, 'ts' => $ts, 'a' => $m[1], 'automatico' => true];
      }
    }
    $negocios = self::negocios($db, $ids);
    $vendidas = array_filter($ids, fn($id) => (self::fila($id, $tareas, $porCliente)['estado_comercial'] ?? '') === 'Vendido');
    $ajenas = array_filter(VentasConciliadas::tareasSinVenta($db, $vendidas), fn($c) => $c !== 'pendiente');

    $out = [];
    foreach ($vigentes as $f) {
      $id = (int) $f['id_tarea'];
      $t = $tareas[$id] ?? null;
      $linea = $t !== null ? ControlCierres::linea((string) $t['tema_ayuda']) : null;
      if ($linea === null) continue;
      $k = DemandaArriendo::claveContacto($t);
      $suyas = [$id => $t] + ($k !== null ? $porCliente[$k] ?? [] : []);
      $sus = array_map('intval', array_keys($suyas));
      $junta = fn(array $por) => array_merge([], ...array_values(array_intersect_key($por, array_flip($sus))));
      $ev = in_array($f['evidencia_tipo'], ['nota', 'historial', 'cotizacion'], true) ? IntervencionesRecuperacion::evidencia($db, (string) $f['evidencia_tipo'], (string) $f['evidencia_id']) : null;
      $prueba = IntervencionesRecuperacion::verificar($ev, ['id_tarea' => $id, 'fecha_ts' => (int) $f['fecha'], 'actor' => ['tipo' => 'supervisor', 'id' => trim((string) $f['id_empleado'])]]);
      $c = self::cadena(['linea' => $linea, 'verificada' => $prueba['verificada'] ? null : $prueba['motivo']] + $f, ['cierres' => $junta($cierres), 'cambios' => $junta($cambios), 'tareas' => array_map($de, $suyas),
        'negocios' => array_values(array_filter($junta($negocios), fn($n) => $n['linea'] === $linea)), 'ajenas' => $ajenas], $ahora);
      $out[] = $c + ['linea' => $linea, 'id_intervencion' => (int) $f['id'], 'id_tarea' => $id, 'fecha_ts' => (int) $f['fecha'], 'actor' => trim((string) $f['id_empleado']), 'gestion' => (string) $f['gestion'],
        'evidencia' => ['tipo' => (string) $f['evidencia_tipo'], 'id' => (string) $f['evidencia_id']], 'responsable' => $t['id_empleado']];
    }
    return $out;
  }

  private static function fila(int $id, array $tareas, array $porCliente): array
  {
    if (isset($tareas[$id])) return $tareas[$id];
    foreach ($porCliente as $lista) if (isset($lista[$id])) return $lista[$id];
    return [];
  }

  /** Contratos entregados y ventas registradas de esas tareas, con las claves de reportes/negocios/cerrados. */
  private static function negocios(mysqli $db, array $ids): array
  {
    $p = DB_PREFIX;
    $en = "'" . implode("','", array_map('intval', $ids)) . "'";
    $out = [];
    $sinEfecto = "'" . implode("','", OfertaCobertura::CONTRATO_SIN_EFECTO) . "'";
    foreach (CalidadAtencion::q($db, "SELECT _ID, TRIM(id_ticket_cliente) AS tarea, fecha_entrega + 0 AS ts, TRIM(CAST(id_empleado AS CHAR)) AS id_empleado, TRIM(CAST(id_inmueble AS CHAR)) AS codigo
      FROM `{$p}jet_cct_contratos_arrendamiento` WHERE TRIM(id_ticket_cliente) IN ({$en}) AND fecha_entrega + 0 > 0 AND fecha_entrega + 0 <= " . time() . " AND LOWER(TRIM(COALESCE(estado, ''))) NOT IN ({$sinEfecto}) ORDER BY _ID") as $r) {
      $out[(int) $r['tarea']][] = ['id_negocio' => 'contrato:' . (int) $r['_ID'], 'linea' => 'arriendo', 'id_tarea' => (int) $r['tarea'], 'ts' => (int) $r['ts'], 'id_empleado' => $r['id_empleado'], 'codigo' => $r['codigo']];
    }
    if (!CalidadAtencion::existe($db, "{$p}jet_cct_inmuebles_vendidos")) return $out;
    // La misma venta registrada dos veces es una: vale la última (NegociosCerrados).
    $ventas = [];
    foreach (CalidadAtencion::q($db, "SELECT _ID, TRIM(id__ticket) AS tarea, fecha + 0 AS ts, TRIM(CAST(id_empleado AS CHAR)) AS id_empleado, TRIM(CAST(id_inmueble AS CHAR)) AS codigo
      FROM `{$p}jet_cct_inmuebles_vendidos` WHERE TRIM(id__ticket) IN ({$en}) ORDER BY _ID") as $r) $ventas[$r['codigo'] . '|' . $r['tarea']] = $r;
    foreach ($ventas as $r) $out[(int) $r['tarea']][] = ['id_negocio' => 'venta:' . (int) $r['_ID'], 'linea' => 'venta', 'id_tarea' => (int) $r['tarea'], 'ts' => (int) $r['ts'], 'id_empleado' => $r['id_empleado'], 'codigo' => $r['codigo']];
    return $out;
  }

  private static function inexistentes(mysqli $db, string $linea, array $negocios): array
  {
    if (!$negocios) return [];
    $tabla = DB_PREFIX . ($linea === 'venta' ? 'jet_cct_inmuebles_vendidos' : 'jet_cct_contratos_arrendamiento');
    $ids = [];
    foreach ($negocios as $n) $ids[(int) substr($n, strpos($n, ':') + 1)] = $n;
    foreach (CalidadAtencion::q($db, "SELECT _ID FROM `{$tabla}` WHERE _ID IN (" . implode(',', array_keys($ids)) . ')') as $r) unset($ids[(int) $r['_ID']]);
    return array_values($ids);
  }

  private static function asegurarTablas(mysqli $db): void
  {
    $ok = $db->query('CREATE TABLE IF NOT EXISTS `' . self::tabla('cortes') . "` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `id_corte` VARCHAR(80) NOT NULL,
      `linea` VARCHAR(10) NOT NULL,
      `desde` DATE NOT NULL,
      `hasta` DATE NOT NULL,
      `negocios` LONGTEXT NOT NULL,
      `sistema` VARCHAR(40) NOT NULL DEFAULT '',
      `registrado_en` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `corte` (`id_corte`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci") && $db->query('CREATE TABLE IF NOT EXISTS `' . self::tabla('movimientos') . "` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `id_movimiento` VARCHAR(80) NOT NULL,
      `linea_concepto` VARCHAR(40) NOT NULL,
      `id_corte` VARCHAR(80) NOT NULL,
      `linea` VARCHAR(10) NOT NULL,
      `id_negocio` VARCHAR(40) NOT NULL,
      `concepto` VARCHAR(40) NOT NULL,
      `tipo` VARCHAR(12) NOT NULL,
      `fecha_ts` BIGINT NOT NULL,
      `ingreso_propio` DECIMAL(18,2) NOT NULL,
      `impuestos` DECIMAL(18,2) NOT NULL DEFAULT 0,
      `terceros` DECIMAL(18,2) NOT NULL DEFAULT 0,
      `ajusta` VARCHAR(80) NOT NULL DEFAULT '',
      `motivo` VARCHAR(250) NOT NULL DEFAULT '',
      `sistema` VARCHAR(40) NOT NULL DEFAULT '',
      `registrado_en` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `movimiento` (`id_movimiento`, `linea_concepto`),
      KEY `negocio` (`id_negocio`, `fecha_ts`),
      KEY `ajusta` (`ajusta`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
    if (!$ok) json(['success' => false, 'error' => true, 'message' => 'No se pudieron crear las tablas de cobros.', 'detail' => $db->error], 500);
  }
}
