<?php
// ControlCierres.php - Control mensual de cierres y retomas, y pérdidas con causa sustentada (documento SKC 2.3A). Solo lectura.
//
//   GET reportes/tickets/control-cierres?linea=&year=&month_from=&month_to=&id_empleado=&rol=&incluir_eventos=&ejemplos=
//
// Cuenta EVENTOS de wp_scm_task_closures (panel comercial, TaskClosures), no la foto de la tarea: cada cierre y cada
// postergación una sola vez, con su fecha en Bogotá.
// - Corregir la fecha de retoma, o volver a postergar el mismo día una tarea que seguía postergada, es la misma
//   postergación en otra revisión. Otra postergación después es otro evento.
// - Un cierre sobre una tarea que ya estaba cerrada es una réplica del anterior: queda uno, con lo último registrado.
// - Las tareas que se cerraron sin dejar fila (acta de entrega, venta registrada o antes de que existiera el registro) entran
//   con la fecha y el motivo de la tarea, solo desde que el panel pide el motivo.
// - Repetidas y trasladadas (A01, A02) van aparte: no son un cierre de la búsqueda.
//
// Tres clases de retoma: acordada con el cliente (con su soporte), interna (pausa nuestra) y reintento (sin haber hablado con él).
// La causa que dijo el cliente necesita su soporte: un mensaje, una gestión, un archivo o la encuesta.
//
// Lo que no se puede comprobar es «pendiente» (null), nunca cero ni cumplido.

require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/CalidadAtencion.php';
require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/VentasConciliadas.php';
require_once __DIR__ . '/RecuperacionMercadeo.php';

class ControlCierres
{
  const VERSION = 1;
  const LINEAS = ['arriendo' => 'Arriendo', 'venta' => 'Venta'];
  const META_CIERRES = 100;
  const META_RETOMAS = 100;
  /** Máximo de pérdidas únicas sin causa sustentada. */
  const MAXIMO_SIN_CAUSA = 5;
  const PERDIDAS = ['R02', 'R03', 'R04', 'R05', 'R07'];
  /** Dicen que desistió, no por qué. */
  const GENERICOS = ['El cliente desistió', 'Arrendatario desistio'];
  /** No contestó o los datos estaban mal: silencio, no pérdida. */
  const SILENCIOS = ['M21', 'M22'];
  /** Lo que respondió quien postergó => clase de retoma. */
  const RETOMAS = ['si' => 'acordada', 'no' => 'interna', 'desconocido' => 'reintento'];
  /** Un cierre de la tarea y su fila se guardan a la vez. */
  const MARGEN = 86400;

  // ======================================================================
  //  Reglas (sin base de datos; tests/ControlCierresTest.php)
  // ======================================================================

  /** Línea de una tarea: «Arriendo o venta» va en arriendo, como en el cierre del panel. */
  public static function linea(string $tema): ?string
  {
    return ['arriendo' => 'arriendo', 'arriendo_venta' => 'arriendo', 'venta' => 'venta'][MotivosCatalogo::negocio($tema)] ?? null;
  }

  private static function cerrado(string $estado): bool
  {
    return in_array(trim($estado), MotivosCatalogo::CERRADOS, true);
  }

  private static function siNo($v): bool
  {
    return in_array(strtolower(trim((string) $v)), ['1', 'si', 'sí', 'true'], true);
  }

  private static function dia(int $ts): string
  {
    return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(CalidadAtencion::ZONA))->format('Y-m-d');
  }

  /**
   * Eventos únicos vigentes: junta las filas de cada tarea y agrega los cierres que no dejaron fila.
   * @param array $filas wp_scm_task_closures por fecha e id
   * @param array $tareas [_ID => tarea] con _cierre (unix del cierre o null)
   * @param int|null $motivoDesde Desde cuándo pide motivo el panel
   */
  public static function eventos(array $filas, array $tareas, ?int $motivoDesde): array
  {
    $por = [];
    foreach ($filas as $f) if (self::linea((string) $f['tema']) !== null) $por[(int) $f['id_tarea']][] = $f;
    $out = [];
    foreach ($por as $id => $lista) {
      usort($lista, fn($a, $b) => [(int) $a['fecha'], (int) $a['id']] <=> [(int) $b['fecha'], (int) $b['id']]);
      $ultimo = null;
      foreach ($lista as $f) {
        $previo = trim((string) $f['estado_previo']);
        $mismo = $ultimo !== null && $ultimo['fila']['accion'] === $f['accion'] && ($f['accion'] === 'cierre' ? self::cerrado($previo)
          : in_array($previo, MotivosCatalogo::POSTERGADOS, true) && self::dia((int) $ultimo['fila']['fecha']) === self::dia((int) $f['fecha']));
        $version = max(1, (int) ($f['version'] ?? 1));
        if ($mismo) {
          $ultimo['fila'] = ['fecha' => $ultimo['fila']['fecha']] + $f;
          $ultimo['revision'] += $version;
          $ultimo['replicas']++;
          continue;
        }
        if ($ultimo !== null) $out[] = $ultimo;
        $ultimo = ['id' => $f['accion'] . ':' . (int) $f['id'], 'fila' => $f, 'revision' => $version, 'replicas' => 0, 'fuente' => (string) $f['resultado'] !== '' || (string) $f['pausa_acordada'] !== '' ? 'formulario' : 'cierre_simple'];
      }
      if ($ultimo !== null) $out[] = $ultimo;
    }
    $cierres = [];
    foreach ($out as $e) if ($e['fila']['accion'] === 'cierre') $cierres[(int) $e['fila']['id_tarea']][] = (int) $e['fila']['fecha'];
    foreach ($tareas as $id => $t) {
      $f = $t['_cierre'] ?? null;
      if ($f === null || $motivoDesde === null || $f < $motivoDesde || !self::cerrado((string) $t['estado_comercial']) || self::linea((string) $t['tema_ayuda']) === null) continue;
      // Con fila: el mismo cierre. La fecha de la tarea puede moverse después (una nota, una edición), nunca antes.
      if (array_filter($cierres[$id] ?? [], fn($c) => $f >= $c - self::MARGEN)) continue;
      $estado = trim((string) $t['estado_comercial']);
      $motivo = trim((string) ($t['motivo_cierre'] ?? ''));
      $res = ['Entregado' => 'R01', 'Vendido' => isset($t['_sin_venta']) ? '' : 'R01', 'Duplicado' => 'A01', 'Trasladado' => 'A02'][$estado] ?? '';
      $out[] = ['id' => 'cierre:tarea-' . (int) $id, 'revision' => 1, 'replicas' => 0, 'fuente' => ['Entregado' => 'acta_entrega', 'Vendido' => 'venta_registrada'][$estado] ?? 'tarea', 'inferida' => (bool) ($t['_inferida'] ?? false), 'fila' => [
        'accion' => 'cierre', 'id' => 0, 'id_tarea' => (int) $id, 'fecha' => $f, 'tema' => $t['tema_ayuda'], 'id_empleado' => $t['id_empleado'], 'resultado' => $res, 'motivo' => $motivo,
        'motivo_codigo' => $res !== '' ? '' : MotivosCatalogo::codigoMotivo($motivo), 'motivo_fuente' => '', 'soporte_tipo' => '', 'soporte_id' => '', 'revision' => '', 'pausa_acordada' => '', 'fecha_retomar' => 0, 'estado_previo' => '', 'sin_venta' => $t['_sin_venta'] ?? null]];
    }
    usort($out, fn($a, $b) => [(int) $a['fila']['fecha'], $a['id']] <=> [(int) $b['fila']['fecha'], $b['id']]);
    return $out;
  }

  public static function aparte(array $fila): bool
  {
    return in_array((string) $fila['resultado'], MotivosCatalogo::ENLAZADOS, true);
  }

  /** ¿El cierre tiene un motivo que registró el equipo? [cumple, por qué no] */
  public static function motivoValido(array $fila): array
  {
    if ((string) $fila['resultado'] === 'R01') return [true, null];
    $motivo = trim((string) $fila['motivo']);
    if ($motivo === '') return [false, 'sin_motivo'];
    if (MotivosCatalogo::esOtro($motivo)) return [false, 'otro_sin_escribir'];
    $codigo = (string) $fila['motivo_codigo'] ?: MotivosCatalogo::codigoMotivo($motivo);
    return $codigo === MotivosCatalogo::DESCONOCIDO ? [false, 'motivo_desconocido'] : [true, null];
  }

  /** ¿La fecha de retoma es posterior al evento y se sabe si se acordó? null = no se puede comprobar. [cumple, por qué no] */
  public static function retomaValida(array $fila): array
  {
    $retoma = (int) $fila['fecha_retomar'];
    if ($retoma <= 0) return [false, 'sin_fecha'];
    if (self::dia($retoma) <= self::dia((int) $fila['fecha'])) return [false, 'no_es_posterior'];
    switch ((string) $fila['pausa_acordada']) {
      // Una fecha acordada se acredita con el mensaje, la gestión o el archivo. Antes de la fase 15 del panel no se pedía.
      case 'si': $s = (string) ($fila['soporte_tipo'] ?? ''); return $s === '' ? [null, 'no_se_pidio_el_soporte'] : ($s === 'ninguno' ? [false, 'acuerdo_sin_soporte'] : [true, null]);
      case 'no': return [true, null];
      case 'desconocido': return [false, 'sin_hablar_con_el_cliente'];
      default: return [null, 'no_se_registro_el_acuerdo'];
    }
  }

  /** Cumplen de cuántos. Sin eventos = sin base; con alguno sin comprobar = pendiente. */
  public static function medida(array $marcas, bool $cubierto = true): array
  {
    $si = count(array_filter($marcas, fn($m) => $m === true));
    $duda = count(array_filter($marcas, fn($m) => $m === null));
    $n = count($marcas);
    $estado = !$cubierto || $duda > 0 ? 'pendiente' : ($n === 0 ? 'sin_base' : 'con_datos');
    return ['total' => $n, 'cumplen' => $si, 'no_cumplen' => $n - $si - $duda, 'por_comprobar' => $duda, 'porcentaje' => $estado === 'con_datos' ? round($si * 100 / $n, 1) : null, 'estado' => $estado];
  }

  /** En qué terminó la búsqueda según su último cierre: exito, perdida, silencio, por_aclarar o aparte. */
  public static function resultadoBusqueda(array $fila, string $estado): string
  {
    $r = (string) $fila['resultado'];
    if (self::aparte($fila)) return 'aparte';
    if ($r === 'R01') return 'exito';
    if (in_array($r, self::PERDIDAS, true)) return 'perdida';
    if ($r === 'R06') return 'silencio';
    if ($r === 'R08') return 'por_aclarar';
    // Dice Vendido y no hay una venta nuestra registrada: compró por fuera o falta aclararlo (VentasConciliadas).
    if ($estado === 'Vendido' && !empty($fila['sin_venta'])) return $fila['sin_venta'] === 'externa' ? 'perdida' : 'por_aclarar';
    // Sin el formulario: lo dice el estado y, si no, el motivo.
    if (in_array($estado, ['Entregado', 'Vendido'], true)) return 'exito';
    $codigo = (string) $fila['motivo_codigo'] ?: MotivosCatalogo::codigoMotivo((string) $fila['motivo']);
    if (in_array($codigo, self::SILENCIOS, true)) return 'silencio';
    if (in_array($estado, ['Desistido', 'Rechazado'], true)) return 'perdida';
    return isset(MotivosCatalogo::MOTIVOS[$codigo]) ? 'perdida' : 'por_aclarar';
  }

  /**
   * ¿La causa principal de una pérdida está sustentada? Lo está si es concreta y la dijo el cliente o la aseguradora, con
   * su soporte, o si el cliente la confirmó en la encuesta. null = se cerró sin preguntar quién lo dijo o con qué se sabe. [cumple, por qué no, evidencia]
   */
  public static function causaSustentada(array $fila, ?array $encuesta, int $ahora): array
  {
    $motivo = trim((string) $fila['motivo']);
    $codigo = (string) $fila['motivo_codigo'] ?: MotivosCatalogo::codigoMotivo($motivo);
    if ($motivo === '' || $codigo === MotivosCatalogo::DESCONOCIDO) return [false, 'sin_motivo', null];
    if ($codigo === MotivosCatalogo::OTRO || in_array(MotivosCatalogo::clave($motivo), array_map(['MotivosCatalogo', 'clave'], self::GENERICOS), true)) return [false, 'motivo_generico', null];
    if ((string) $fila['revision'] === 'pendiente') return [false, 'por_confirmar', null];
    if ($encuesta !== null && CalidadAtencion::estado($encuesta, $ahora) === 'respondida') {
      $prueba = ['tipo' => 'encuesta', 'id' => 'encuesta:' . (int) $encuesta['id']];
      // La conclusión de quien revisa dice si hubo una falla nuestra, no cuál fue la causa: solo quita lo pendiente.
      $revisada = trim((string) ($encuesta['conclusion'] ?? '')) !== '';
      $c = CalidadAtencion::contraste(CalidadAtencion::respuestas(CalidadAtencion::decodificar($encuesta['respuesta'] ?? '')), CalidadAtencion::interno($encuesta, $fila), 'cierre');
      if (!$revisada && in_array('difiere', [$c['resultado'], $c['motivo']], true)) return [false, 'contradiccion_pendiente', $prueba];
      if ($c['motivo'] === 'difiere') return [false, 'el_cliente_dijo_otra_causa', $prueba];
      if ($c['motivo'] === 'coincide') return [true, null, $prueba];
    }
    $fuente = (string) $fila['motivo_fuente'];
    if (in_array($fuente, ['cliente', 'aseguradora'], true)) {
      $tipo = (string) $fila['soporte_tipo'];
      if ($tipo === '') return [null, 'no_se_pidio_el_soporte', null];
      if ($tipo === 'ninguno') return [false, 'lo_dijo_sin_soporte', null];
      return [true, null, ['tipo' => $tipo, 'id' => (string) $fila['soporte_id'] !== '' ? $tipo . ':' . $fila['soporte_id'] : null]];
    }
    return $fuente === 'consultor' ? [false, 'es_lo_que_cree_el_equipo', null] : [null, 'sin_fuente', null];
  }

  /**
   * El último desenlace de cada búsqueda al corte.
   * @param array $eventos self::eventos
   * @param array $tareas [_ID => tarea]
   * @param array $busquedas DemandaArriendo::busquedas
   * @param array $encuestas id de la fila => encuesta
   * @return array{desenlaces:array,abiertas:array} abiertas[linea] = búsquedas que hoy siguen abiertas y cuántas se habían cerrado
   */
  public static function desenlaces(array $eventos, array $tareas, array $busquedas, array $encuestas, int $ahora): array
  {
    $origen = fn(int $id) => (int) ($busquedas[$id]['origen'] ?? $id);
    $miembros = [];
    foreach ($tareas as $id => $t) if (self::linea((string) $t['tema_ayuda']) !== null) $miembros[$origen((int) $id)][] = (int) $id;
    $cierres = [];
    foreach ($eventos as $e) if ($e['fila']['accion'] === 'cierre') $cierres[(int) $e['fila']['id_tarea']] = $e;
    $out = [];
    $abiertas = array_fill_keys(array_keys(self::LINEAS), ['pendientes' => 0, 'postergadas' => 0, 'reabiertas' => 0]);
    foreach ($miembros as $b => $ids) {
      // Manda la última tarea de la cadena de traslados.
      usort($ids, fn($x, $y) => [(int) $tareas[$x]['_ts'], $x] <=> [(int) $tareas[$y]['_ts'], $y]);
      $id = end($ids);
      $t = $tareas[$id];
      $linea = self::linea((string) $t['tema_ayuda']);
      $estado = trim((string) $t['estado_comercial']);
      if (!self::cerrado($estado)) {
        $abiertas[$linea]['pendientes']++;
        if (in_array($estado, MotivosCatalogo::POSTERGADOS, true)) $abiertas[$linea]['postergadas']++;
        if (isset($cierres[$id])) $abiertas[$linea]['reabiertas']++;
        continue;
      }
      if (!isset($cierres[$id])) continue;
      $f = $cierres[$id]['fila'];
      $res = self::resultadoBusqueda($f, $estado);
      if ($res === 'aparte') continue;
      $d = ['id_busqueda' => $b, 'id_tarea' => $id, 'id_evento' => $cierres[$id]['id'], 'linea' => $linea, 'id_empleado' => trim((string) $f['id_empleado']), 'fecha_ts' => (int) $f['fecha'], 'resultado_busqueda' => $res,
        'codigo_principal' => null, 'motivo' => null, 'categoria' => null, 'causa_sustentada' => null, 'razon' => null, 'evidencia' => null];
      if ($res === 'perdida') {
        [$si, $razon, $prueba] = self::causaSustentada($f, $encuestas[(int) $f['id']] ?? null, $ahora);
        $motivo = trim((string) $f['motivo']);
        $d = ['codigo_principal' => (string) $f['motivo_codigo'] ?: MotivosCatalogo::codigoMotivo($motivo), 'motivo' => $motivo ?: null, 'categoria' => MotivosCatalogo::categoria('desistimiento', $motivo),
          'causa_sustentada' => $si, 'razon' => $razon, 'evidencia' => $prueba] + $d;
      }
      $out[] = $d;
    }
    usort($out, fn($a, $b) => [$a['fecha_ts'], $a['id_busqueda']] <=> [$b['fecha_ts'], $b['id_busqueda']]);
    return ['desenlaces' => $out, 'abiertas' => $abiertas];
  }

  /** Pérdidas únicas y cuántas no tienen causa sustentada. Con alguna por comprobar queda pendiente. */
  public static function perdidas(array $desenlaces, bool $cubierto = true): array
  {
    $n = array_fill_keys(['exito', 'perdida', 'silencio', 'por_aclarar'], 0);
    foreach ($desenlaces as $d) $n[$d['resultado_busqueda']]++;
    $malas = array_filter($desenlaces, fn($d) => $d['resultado_busqueda'] === 'perdida' && $d['causa_sustentada'] !== true);
    $sin = array_filter($malas, fn($d) => $d['causa_sustentada'] === false);
    $duda = count($malas) - count($sin);
    $estado = !$cubierto || $duda > 0 ? 'pendiente' : ($n['perdida'] > 0 ? 'con_datos' : 'sin_base');
    $razones = array_count_values(array_column($malas, 'razon'));
    arsort($razones);
    return ['perdidas' => $n['perdida'], 'sin_causa_sustentada' => count($sin), 'por_comprobar' => $duda, 'porcentaje_sin_causa' => $estado === 'con_datos' ? round(count($sin) * 100 / $n['perdida'], 1) : null,
      'estado' => $estado, 'razones' => $razones ?: new stdClass(), 'exitos' => $n['exito'], 'silencios' => $n['silencio'], 'por_aclarar' => $n['por_aclarar']];
  }

  /**
   * Pérdidas de todo el período: solo desde que se pregunta quién dijo el motivo, porque antes no hay cómo sustentar una causa.
   * Los éxitos, los silencios y lo que falta aclarar no dependen de eso y se cuentan completos.
   */
  public static function perdidasDelTotal(array $desenlaces, ?int $fuente): array
  {
    $medibles = $fuente === null ? $desenlaces : array_values(array_filter($desenlaces, fn($x) => $x['fecha_ts'] >= $fuente));
    return array_intersect_key(self::perdidas($desenlaces), ['exitos' => 1, 'silencios' => 1, 'por_aclarar' => 1]) + self::perdidas($medibles, $fuente !== null);
  }

  /** Un evento como sale en la API: sin nombres, teléfonos ni textos del cliente. */
  public static function filaEvento(array $e, array $busquedas): array
  {
    $f = $e['fila'];
    $pausa = $f['accion'] === 'postergacion';
    [$cumple, $razon] = $pausa ? self::retomaValida($f) : self::motivoValido($f);
    $motivo = trim((string) $f['motivo']);
    return [
      'id_evento' => $e['id'], 'linea' => self::linea((string) $f['tema']), 'id_busqueda' => (int) ($busquedas[(int) $f['id_tarea']]['origen'] ?? $f['id_tarea']), 'id_tarea' => (int) $f['id_tarea'],
      'tipo' => $pausa ? 'postergacion' : 'cierre', 'fecha' => DemandaArriendo::iso((int) $f['fecha']), 'fecha_inferida' => $e['inferida'] ?? false, 'id_empleado' => trim((string) $f['id_empleado']) ?: null,
      'anulado' => false, 'revision_vigente' => $e['revision'], 'replicas' => $e['replicas'], 'aparte' => self::aparte($f), 'fuente' => $e['fuente'],
      'resultado_codigo' => (string) $f['resultado'] ?: null, 'motivo' => $motivo ?: null,
      'motivo_codigo' => (string) $f['motivo_codigo'] ?: ($motivo === '' || (string) $f['resultado'] === 'R01' || self::aparte($f) ? null : ($pausa ? MotivosCatalogo::codigoPausa($motivo) : MotivosCatalogo::codigoMotivo($motivo))),
      'motivo_valido' => $pausa ? null : $cumple,
      'fecha_retoma' => $pausa && (int) $f['fecha_retomar'] > 0 ? DemandaArriendo::iso((int) $f['fecha_retomar']) : null,
      'pausa_acordada' => $pausa ? ((string) $f['pausa_acordada'] ?: null) : null,
      'clase_retoma' => $pausa ? (self::RETOMAS[(string) $f['pausa_acordada']] ?? null) : null,
      'soporte' => in_array((string) ($f['soporte_tipo'] ?? ''), ['', 'ninguno'], true) ? null : (string) $f['soporte_tipo'],
      'registrado_por' => trim((string) ($f['autor'] ?? '')) ?: null,
      'motivo_secundario' => trim((string) ($f['motivo_secundario'] ?? '')) ?: null,
      'fecha_retoma_valida' => $pausa ? $cumple : null, 'razon' => $razon,
    ];
  }

  /** Las retomas por clase: cada una con su base. Un reintento programa trabajo y no se mide como acuerdo. */
  public static function porClase(array $pausas, bool $cubierto): array
  {
    $de = fn(?string $clase) => array_values(array_filter($pausas, fn($e) => $e['clase_retoma'] === $clase));
    return ['acordada' => self::medida(array_column($de('acordada'), 'fecha_retoma_valida'), $cubierto), 'interna' => self::medida(array_column($de('interna'), 'fecha_retoma_valida'), $cubierto), 'reintento' => ['total' => count($de('reintento'))], 'sin_clase' => ['total' => count($de(null))]];
  }

  /**
   * Resumen de unos eventos y desenlaces (una línea, un mes o todo el período).
   * Los tres últimos: si en todo ese tiempo ya se guardaba el motivo, cada postergación y quién dijo el motivo.
   */
  public static function resumen(array $eventos, array $desenlaces, bool $cierresCubiertos = true, bool $pausasCubiertas = true, bool $causasCubiertas = true): array
  {
    $c = array_filter($eventos, fn($e) => $e['tipo'] === 'cierre' && !$e['aparte']);
    $p = array_filter($eventos, fn($e) => $e['tipo'] === 'postergacion');
    return [
      'cierres' => self::medida(array_column($c, 'motivo_valido'), $cierresCubiertos) + ['aparte' => count(array_filter($eventos, fn($e) => $e['aparte']))],
      'postergaciones' => self::medida(array_column($p, 'fecha_retoma_valida'), $pausasCubiertas) + ['por_clase' => self::porClase($p, $pausasCubiertas)],
      'perdidas' => self::perdidas($desenlaces, $causasCubiertas),
    ];
  }

  // ======================================================================
  //  Ruta
  // ======================================================================

  /** GET reportes/tickets/control-cierres */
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
    $ids = array_values(array_filter($alcance['ids'] ?? [], fn($i) => $i !== '' && $i !== 'sin_asignar'));
    $zona = new DateTimeZone(CalidadAtencion::ZONA);
    $ini = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $desde), $zona))->getTimestamp();
    $fin = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $hasta), $zona))->modify('+1 month')->getTimestamp() - 1;

    $p = DB_PREFIX;
    $tc = "{$p}scm_task_closures";
    $hay = CalidadAtencion::existe($db, $tc);
    $filas = $hay ? CalidadAtencion::q($db, "SELECT * FROM `{$tc}` WHERE accion IN ('cierre', 'postergacion') ORDER BY fecha, id") : [];
    $registro = array_fill_keys(array_keys(self::LINEAS), null);
    foreach ($filas as $f) if (($l = self::linea((string) $f['tema'])) !== null) $registro[$l] = $registro[$l] ?? (int) $f['fecha'];

    $tareas = self::tareas($db, $ini, $filas);
    $motivoDesde = null;
    foreach ($tareas as $t) if ((int) ($t['fecha_cierre'] ?? 0) > 0 && ($motivoDesde === null || (int) $t['fecha_cierre'] < $motivoDesde)) $motivoDesde = (int) $t['fecha_cierre'];
    $busquedas = DemandaArriendo::busquedas(array_values($tareas));
    $crudos = self::eventos($filas, $tareas, $motivoDesde);
    $encuestas = CalidadAtencion::emparejar($filas, CalidadAtencion::encuestasDeTareas($db, array_column($filas, 'id_tarea')));
    $d = self::desenlaces($crudos, $tareas, $busquedas, $encuestas, $ahora);

    $suyo = fn($emp) => !$ids || in_array((string) $emp, $ids, true);
    $eventos = [];
    foreach ($crudos as $e) {
      $ts = (int) $e['fila']['fecha'];
      if ($ts < $ini || $ts > $fin) continue;
      $x = self::filaEvento($e, $busquedas);
      if (in_array($x['linea'], $lineas, true) && $suyo($x['id_empleado'] ?? '')) $eventos[] = $x + ['_m' => CalidadAtencion::mes($ts)[1]];
    }
    $desenlaces = array_values(array_filter($d['desenlaces'], fn($x) => $x['fecha_ts'] >= $ini && $x['fecha_ts'] <= $fin && in_array($x['linea'], $lineas, true) && $suyo($x['id_empleado'])));

    // Dinero y negocios recuperados por Mercadeo: solo gerencia (RecuperacionMercadeo).
    $recuperado = RecuperacionMercadeo::paraControl($db, $lineas, ($alcance['rol'] ?? '') === 'gerencia', $ids, $ini, $fin, $ahora);
    $salida = [];
    foreach ($lineas as $l) {
      $ev = array_values(array_filter($eventos, fn($e) => $e['linea'] === $l));
      $de = array_values(array_filter($desenlaces, fn($x) => $x['linea'] === $l));
      $fuente = self::primera($filas, $l, 'motivo_fuente');
      $acuerdo = self::primera($filas, $l, 'pausa_acordada');
      $iso = fn($t) => $t !== null ? DemandaArriendo::iso($t) : null;
      $meses = [];
      for ($m = $desde; $m <= $hasta; $m++) {
        $mi = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $m), $zona))->getTimestamp();
        $mf = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $m), $zona))->modify('+1 month')->getTimestamp() - 1;
        if ($mi > $ahora) break;
        $cubreC = $motivoDesde !== null && $motivoDesde <= $mi;
        $cubreP = $registro[$l] !== null && $registro[$l] <= $mi;
        $cubreF = $fuente !== null && $fuente <= $mi;
        $r = self::resumen(array_values(array_filter($ev, fn($e) => $e['_m'] === $m)), array_values(array_filter($de, fn($x) => $x['fecha_ts'] >= $mi && $x['fecha_ts'] <= $mf)), $cubreC, $cubreP, $cubreF);
        // Un mes que empezó sin registro solo se puede leer desde el día en que empezó.
        $meses[] = ['mes' => sprintf('%04d-%02d', $year, $m), 'cierres_desde' => !$cubreC && $motivoDesde !== null && $motivoDesde <= $mf ? DemandaArriendo::iso($motivoDesde) : null,
          'postergaciones_desde' => !$cubreP && $registro[$l] !== null && $registro[$l] <= $mf ? DemandaArriendo::iso($registro[$l]) : null] + $r;
      }
      $salida[] = ['linea' => $l, 'nombre' => self::LINEAS[$l],
        'fiable_desde' => ['motivo_de_cierre' => $motivoDesde !== null ? DemandaArriendo::iso($motivoDesde) : null, 'eventos' => $registro[$l] !== null ? DemandaArriendo::iso($registro[$l]) : null,
          'fuente_del_motivo' => $iso($fuente), 'acuerdo_de_la_pausa' => $iso($acuerdo)],
        'total' => ['perdidas' => self::perdidasDelTotal($de, $fuente)] + self::resumen($ev, $de) + ['recuperacion_mercadeo' => $recuperado[$l]], 'por_mes' => $meses, 'hoy' => $ids ? null : $d['abiertas'][$l]];
    }
    $limpio = fn($e) => array_diff_key($e, ['_m' => 1]);
    $verDesenlace = fn($x) => ['fecha_desenlace' => DemandaArriendo::iso($x['fecha_ts'])] + array_diff_key($x, ['fecha_ts' => 1]);
    $base = ['success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'filters' => ['linea' => $pedida ?: null, 'year' => $year, 'month_from' => $desde, 'month_to' => $hasta, 'id_empleado' => $ids ?: null, 'rol' => $alcance['rol'] ?? null],
      'metas' => ['cierres_con_motivo' => self::META_CIERRES, 'postergaciones_con_fecha' => self::META_RETOMAS, 'maximo_perdidas_sin_causa' => self::MAXIMO_SIN_CAUSA], 'lineas' => $salida];
    if (self::siNo(param('ejemplos', '0'))) {
      $ej = [];
      foreach ($lineas as $l) {
        foreach (['cierre', 'postergacion'] as $tipo) $ej[$l][$tipo] = ($x = array_values(array_filter($eventos, fn($e) => $e['linea'] === $l && $e['tipo'] === $tipo))) ? $limpio(end($x)) : null;
        $ej[$l]['perdida'] = ($x = array_values(array_filter($desenlaces, fn($e) => $e['linea'] === $l && $e['resultado_busqueda'] === 'perdida'))) ? $verDesenlace(end($x)) : null;
      }
      json($base + ['ejemplos' => $ej, 'meta' => self::meta()]);
    }
    if (self::siNo(param('incluir_eventos', '1'))) $base += ['eventos' => array_map($limpio, $eventos), 'desenlaces' => array_map($verDesenlace, $desenlaces)];
    json($base + ['meta' => self::meta()]);
  }

  public static function meta(): array
  {
    return [
      'evento' => 'Un cierre o una postergación. Corregir la fecha de retoma, o postergar otra vez el mismo día una tarea que seguía postergada, conserva id_evento y sube revision_vigente; otra postergación después es otro evento. Un cierre sobre una tarea ya cerrada es una réplica y no suma. El panel no anula eventos (anulado siempre es false): una tarea que se reabre conserva su cierre y sale en hoy.reabiertas.',
      'cierres' => 'cumplen = cierres con un motivo concreto que registró el equipo. No cumplen los que no tienen motivo, los de «Motivo desconocido» y «Otro» sin escribir. Ninguna inferencia automática cuenta. Repetidas y trasladadas van en aparte.',
      'postergaciones' => 'cumplen = la fecha de retoma es posterior al día del evento y se acordó con el cliente con un soporte, o es una pausa nuestra con su motivo y quien la registró. Un reintento (no se ha podido hablar con el cliente) no acredita un acuerdo y no cumple. Sin ese dato, o si se acordó antes de que el panel pidiera el soporte, queda por_comprobar. por_clase las trae separadas, cada una con su base.',
      'fecha_inferida' => 'true = la entrega o la venta cerró la tarea sin guardar la hora: se usa su última actividad.',
      'estado' => 'con_datos, sin_base (no hubo eventos) o pendiente (falta cobertura: el registro empezó después o hay eventos por comprobar). Con sin_base y pendiente el porcentaje es null, nunca cero.',
      'perdidas' => 'Búsquedas únicas cuyo último desenlace es una pérdida (id_busqueda = la primera tarea de la cadena de traslados), por la fecha de ese desenlace y con el estado de hoy. Causa sustentada: motivo concreto que dijo el cliente, con un mensaje, una gestión o un archivo que lo muestre, que confirmó en la encuesta o que dio la aseguradora. No lo es lo que cree el equipo, un motivo genérico, uno por confirmar ni uno que el cliente contradijo. Si se cerró sin preguntar quién lo dijo o con qué se sabe queda por_comprobar. motivo_secundario va aparte y no cambia la causa principal. Una tarea Vendido sin venta nuestra registrada no es un éxito: es pérdida si compró por fuera, o por_aclarar. El total va desde fiable_desde.fuente_del_motivo.',
      'aparte_de_las_perdidas' => 'exitos, silencios (no contestó o los datos estaban mal) y por_aclarar no entran en el denominador. hoy = búsquedas que siguen abiertas, postergadas y reabiertas en este momento.',
      'arriendo_o_venta' => 'Las tareas de «Arriendo o venta» van en arriendo, como en el cierre del panel.',
      'recuperacion_mercadeo' => 'Solo en el total y solo para gerencia. ' . RecuperacionMercadeo::meta()['recuperado'] . ' ' . RecuperacionMercadeo::meta()['ingreso'] . ' ' . RecuperacionMercadeo::meta()['estado'],
      'privacidad' => 'Sin nombres, teléfonos ni textos escritos al cliente.',
    ];
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Desde cuándo existe ese dato en esa línea. */
  private static function primera(array $filas, string $linea, string $campo): ?int
  {
    foreach ($filas as $f) if (trim((string) $f[$campo]) !== '' && self::linea((string) $f['tema']) === $linea) return (int) $f['fecha'];
    return null;
  }

  /** Tareas de arriendo y venta creadas desde el año anterior al período, abiertas, o con un cierre o postergación guardado. */
  private static function tareas(mysqli $db, int $ini, array $filas): array
  {
    $t = DB_PREFIX . 'jet_cct_tickets';
    $cols = array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$t}`"), 'Field');
    $opc = fn($c) => in_array($c, $cols, true) ? "t.`{$c}`" : "NULL AS `{$c}`";
    $temas = "'" . implode("','", array_filter(MotivosCatalogo::TEMAS_COMERCIALES, fn($x) => self::linea($x) !== null)) . "'";
    $cerrados = "'" . implode("','", MotivosCatalogo::CERRADOS) . "'";
    $limite = $ini - 366 * 86400;
    $con = array_values(array_unique(array_map('intval', array_column($filas, 'id_tarea'))));
    $o = $con ? ' OR t._ID IN (' . implode(',', $con) . ')' : '';
    $cierre = in_array('fecha_cierre', $cols, true) ? 'COALESCE(t.fecha_cierre, 0) + 0' : '0';
    $out = [];
    foreach (CalidadAtencion::q($db, "SELECT t._ID, t.fecha, t.cct_created, t.fecha_actualizacion, t.tema_ayuda, TRIM(t.estado_comercial) AS estado_comercial, TRIM(CAST(t.id_empleado AS CHAR)) AS id_empleado,
        t.celular_solicitante, t.celular_wsp, t.id_cliente, t.correo_solicitante, {$opc('motivo_cierre')}, {$opc('fecha_cierre')}
      FROM `{$t}` t WHERE t.tema_ayuda IN ({$temas}) AND (t.cct_created >= '" . date('Y-m-d H:i:s', $limite) . "' OR TRIM(t.estado_comercial) NOT IN ({$cerrados}) OR {$cierre} >= {$ini}{$o})") as $r) {
      $r['_ts'] = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']) ?? 0;
      $f = (int) ($r['fecha_cierre'] ?? 0);
      // El acta de entrega y la venta pueden cerrar sin fecha_cierre: se usa su última actividad. Otra cerrada sin esa fecha es de
      // antes de que el panel la guardara, y no se sabe cuándo se cerró.
      $r['_inferida'] = $f <= 0;
      $r['_cierre'] = $f > 0 ? $f : (in_array($r['estado_comercial'], ['Entregado', 'Vendido'], true) && (int) $r['fecha_actualizacion'] > 0 ? (int) $r['fecha_actualizacion'] : null);
      $out[(int) $r['_ID']] = $r;
    }
    $vendidas = array_keys(array_filter($out, fn($r) => $r['estado_comercial'] === 'Vendido'));
    foreach (VentasConciliadas::tareasSinVenta($db, $vendidas) as $id => $clase) $out[$id]['_sin_venta'] = $clase;
    return $out;
  }
}
