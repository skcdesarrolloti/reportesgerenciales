<?php
// AvisosFachada.php - Avisos en fachada: directorio de rutas, listado al corte y rendimiento (SKC 2.4.1 y Fachadas 02). Solo lectura.
//
//   GET barrios/listar?detalle=1                         directorio con su ruta, sus coordenadas y las rutas (directorio())
//   GET reportes/avisos-en-fachada/listar?detalle=1      cada aviso al corte, con sus identificadores y qué le falta
//   GET reportes/avisos-en-fachada/rendimiento           llamadas, búsquedas, negocios y días puestos por mes, línea, ruta y barrio
//
// Reglas:
// - La ruta maestra es la del barrio (ruta_asignada) y la ejecutada la del inmueble o la que tenía el aviso ese día.
// - Qué aviso vio el cliente lo dice la persona en la llamada (panel comercial, CallSigns). Nunca se deduce por el barrio ni por el
//   inmueble consultado: eso va aparte, en «provisional».
// - Un negocio cuenta para el aviso solo si fue el primer contacto comprobado de su búsqueda (MediosOrigen). Una llamada posterior es
//   asistencia. Los totales se cuentan otra vez, sin sumar filas: una modalidad mixta va en las dos líneas y una vez en el total.
// - Lo que falta es null con su motivo, nunca cero.
//
// Lee del panel comercial wp_scm_sign_periods (SignPeriods), wp_scm_call_signs (CallSigns), wp_scm_sign_incidents (SignControl) y
// wp_scm_route_changes (RouteChanges): un cambio de columnas o de valores va en los dos. El estado del aviso es el de SignState.

require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/MediosOrigen.php';
require_once __DIR__ . '/NegociosCerrados.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/BarriosMapa.php';
require_once __DIR__ . '/DemandaTerritorio.php';

class AvisosFachada
{
  const VERSION = 1;
  /** Plazos de confi_sistema y su valor si no están. */
  const PLAZOS = ['dias-atraso-aviso-nuevo' => 5, 'dia-retoque-arriendo' => 45, 'dia-retoque-venta' => 60, 'dia-retoque-arriendo-venta' => 70];
  const DIAS_ALERTA = 10;
  const LINEAS = ['arriendo' => ['arriendo'], 'venta' => ['venta'], 'mixta' => ['arriendo', 'venta']];
  /** Con menos búsquedas con su aviso conocido, la productividad por ruta o barrio no se puede leer. */
  const COBERTURA_MINIMA = 80;
  const AVISO_DESDE = '2026-12-26';
  /** Lo que sale del historial de los avisos (scm_sign_periods). */
  const DEL_HISTORIAL = ['avisos_instalados_al_corte', 'dias_expuestos', 'retoques_exigibles', 'retoques_a_tiempo', 'instalaciones_exigibles', 'instalaciones_a_tiempo', 'pendientes_mapa', 'tramos_sin_fecha', 'por_confirmar', 'p_llamadas', 'p_busquedas', 'p_cierres'];

  // ======================================================================
  //  Reglas (sin base de datos; tests/AvisosFachadaTest.php)
  // ======================================================================

  /** Día de Bogotá como número: restar dos da los días entre ellos. */
  public static function dia(int $ts): int
  {
    return intdiv($ts - 18000, 86400);
  }

  private static function fecha(?int $ts): ?string
  {
    return $ts !== null && $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(CalidadAtencion::ZONA))->format('Y-m-d') : null;
  }

  public static function plazoRetoque(?string $modalidad, array $plazos): int
  {
    return $plazos[['arriendo' => 'dia-retoque-arriendo', 'venta' => 'dia-retoque-venta'][$modalidad ?? ''] ?? 'dia-retoque-arriendo-venta'];
  }

  /** Estado del aviso, igual que SignState::evaluate del panel. $f: presenta_aviso, tipo_negocio, fecha_retoque, fecha_aviso, fecha_captacion, cct_created. */
  public static function estado(array $f, array $plazos, int $ahora): array
  {
    $puesto = strpos(DemandaArriendo::clave((string) ($f['presenta_aviso'] ?? '')), 'si') !== false;
    $desde = DemandaArriendo::ts($f[$puesto ? 'fecha_retoque' : 'fecha_captacion'] ?? null) ?? DemandaArriendo::ts($f[$puesto ? 'fecha_aviso' : 'cct_created'] ?? null);
    $dias = $desde !== null ? max(0, intdiv($ahora - $desde, 86400)) : 0;
    $max = $puesto ? self::plazoRetoque(OfertaCobertura::modalidad($f['tipo_negocio'] ?? ''), $plazos) : $plazos['dias-atraso-aviso-nuevo'];
    if (!$puesto) $e = $dias > $max ? 'instalacion_atrasada' : 'por_instalar';
    elseif ($desde === null) $e = 'sin_fecha';
    else $e = $dias >= $max ? 'retoque_vencido' : ($dias >= max(0, $max - self::DIAS_ALERTA) ? 'retoque_por_vencer' : 'al_dia');
    return ['estado' => $e, 'instalado' => $puesto, 'dias' => $desde !== null ? $dias : null, 'plazo' => $max, 'desde' => $desde, 'vence' => $desde !== null ? $desde + $max * 86400 : null];
  }

  /**
   * El directorio de barrios con su ruta y las rutas con sus barrios. $cambios: filas de scm_route_changes en orden; $decisiones:
   * DemandaTerritorio::leerDecisiones().
   */
  public static function directorio(array $barrios, array $rutas, array $cambios, array $decisiones = []): array
  {
    $porNombre = [];
    foreach ($rutas as $r) $porNombre[trim((string) $r['ruta'])] = (int) $r['_ID'];
    $desde = $fuera = $responsable = [];
    foreach ($cambios as $c) {
      $b = (int) $c['id_barrio'];
      if ($c['tipo'] === 'inicial') $desde[$b] = null;
      if ($c['tipo'] === 'ruta') { if ((int) $c['id_ruta'] !== (int) $c['id_ruta_antes']) $desde[$b] = (int) $c['fecha']; if ((int) $c['id_ruta'] > 0) unset($fuera[$b]); }
      if ($c['tipo'] === 'cobertura') { if (!empty((json_decode((string) $c['datos'], true) ?: [])['fuera'])) $fuera[$b] = true; else unset($fuera[$b]); }
      if ($c['tipo'] === 'responsable') $responsable[(int) $c['id_ruta']] = ['id' => trim((string) ((json_decode((string) $c['datos'], true) ?: [])['despues'] ?? '')) ?: null, 'desde' => (int) $c['fecha']];
    }
    $items = [];
    $n = array_fill_keys(array_values($porNombre), 0);
    foreach ($barrios as $b) {
      $id = (int) $b['_ID'];
      $ruta = $porNombre[trim((string) ($b['ruta_asignada'] ?? ''))] ?? null;
      if ($ruta !== null) $n[$ruta]++;
      $lat = self::numero($b['latitud'] ?? null);
      $lng = self::numero($b['longitud'] ?? null);
      // Un punto fuera de la región es un error de digitación del catálogo: no se entrega como ubicación.
      $ok = $lat !== null && $lng !== null && $lat > 8 && $lat < 12.5 && $lng > -77.5 && $lng < -73.5;
      $cartagena = strpos(BarriosMapa::normalizar((string) ($b['ciudad'] ?? '')), 'cartagena') === 0;
      $p = $cartagena ? BarriosMapa::poligono((string) $b['barrio']) : null;
      $d = $decisiones[BarriosMapa::normalizar((string) $b['barrio'])] ?? null;
      if ($d !== null) $p = $d['decision'] === 'barrio' ? [$d['id_poligono'], 'aprobada'] : null;
      $items[$id] = [
        'municipio_id' => $cartagena ? BarriosMapa::MUNICIPIO['codigo_dane'] : null, 'id_poligono' => $p[0] ?? null, 'correspondencia_poligono' => $p[1] ?? null,
        'coordenadas' => $ok ? ['lat' => $lat, 'lng' => $lng, 'fuente' => 'catalogo_barrios'] : null,
        'ruta_maestra_id' => $ruta, 'ruta_maestra' => $ruta !== null ? trim((string) $b['ruta_asignada']) : null, 'ruta_desde' => $ruta !== null ? self::fecha($desde[$id] ?? null) : null, 'fuera_de_cobertura' => isset($fuera[$id]),
      ];
    }
    $salen = [];
    foreach ($rutas as $r) $salen[] = ['ruta_id' => (int) $r['_ID'], 'nombre' => trim((string) $r['ruta']), 'barrios' => $n[(int) $r['_ID']] ?? 0, 'responsable_id' => $responsable[(int) $r['_ID']]['id'] ?? null, 'responsable_desde' => !empty($responsable[(int) $r['_ID']]['id']) ? self::fecha($responsable[(int) $r['_ID']]['desde']) : null];
    usort($salen, fn($a, $b) => strnatcasecmp($a['nombre'], $b['nombre']));
    $ultimo = $cambios ? end($cambios) : null;
    return ['barrios' => $items, 'rutas' => $salen, 'version' => ['id' => $ultimo !== null ? (int) $ultimo['id'] : 0, 'fecha' => $ultimo !== null ? DemandaArriendo::iso((int) $ultimo['fecha']) : null], 'historial_desde' => $cambios ? self::fecha((int) $cambios[0]['fecha']) : null];
  }

  private static function numero($v): ?float
  {
    $v = str_replace(',', '.', trim((string) $v));
    return is_numeric($v) ? (float) $v : null;
  }

  /** El tramo de un aviso que estaba puesto en un momento. $tramos: filas de scm_sign_periods de un código, en orden. */
  public static function tramoEn(array $tramos, int $ts): ?array
  {
    foreach (array_reverse($tramos) as $t) if ((int) $t['desde'] <= $ts && ((int) $t['hasta'] === 0 || (int) $t['hasta'] > $ts)) return $t;
    return null;
  }

  /**
   * Días que un tramo estuvo puesto en cada mes, dentro de [$ini, $fin] (el día final no cuenta si es el del retiro). Dos tramos
   * seguidos no repiten el día del cambio.
   * @return array [AAAA-MM => días]
   */
  public static function diasPorMes(array $t, int $ini, int $fin): array
  {
    $a = max(self::dia((int) $t['desde']), self::dia($ini));
    $b = min((int) $t['hasta'] === 0 ? PHP_INT_MAX : self::dia((int) $t['hasta']), self::dia($fin) + 1);
    $out = [];
    while ($a < $b) {
      $f = new DateTimeImmutable('@' . ($a * 86400));
      $sigue = min($b, intdiv($f->modify('first day of next month')->setTime(0, 0)->getTimestamp(), 86400));
      $out[$f->format('Y-m')] = $sigue - $a;
      $a = $sigue;
    }
    return $out;
  }

  /**
   * Retoques que vencían en el período y cuáles se hicieron a tiempo. Cada vez que alguien lo dejó puesto empieza un plazo; si el
   * aviso se quitó antes de cumplirlo, ese retoque ya no era exigible. Los que siguen vencidos también cuentan.
   * @param array $visitas [ts…] en orden @param array $tramos del mismo código
   * @return array [['vence' => ts, 'a_tiempo' => bool, 'tramo' => fila]]
   */
  public static function retoques(array $visitas, array $tramos, array $plazos, int $ini, int $fin, int $ahora): array
  {
    $out = [];
    foreach ($visitas as $i => $v) {
      $t = self::tramoEn($tramos, $v) ?? ($tramos[0] ?? null);
      if ($t === null) continue;
      $vence = $v + self::plazoRetoque(['arriendo_venta' => 'mixta'][$t['negocio']] ?? $t['negocio'], $plazos) * 86400;
      if ($vence < $ini || $vence > $fin || self::dia($vence) > self::dia($ahora)) continue;
      $sigue = $visitas[$i + 1] ?? null;
      $hecho = $sigue !== null && self::dia($sigue) <= self::dia($vence);
      $en = self::tramoEn($tramos, $vence);
      if (!$hecho && $en === null) continue;
      // El que vence hoy todavía se puede hacer.
      if (!$hecho && self::dia($vence) === self::dia($ahora)) continue;
      $out[] = ['vence' => $vence, 'a_tiempo' => $hecho, 'tramo' => $en ?? $t];
    }
    return $out;
  }

  /**
   * La instalación de un aviso: cuándo vencía y si se puso a tiempo. null si no se puede saber o no vencía en el período.
   * @param ?int $captado @param ?int $puesto primer aviso nuevo registrado @param bool $pendiente hoy lo quiere y no está puesto
   */
  public static function instalacion(?int $captado, ?int $puesto, bool $pendiente, int $plazo, int $ini, int $fin, int $ahora): ?array
  {
    if ($captado === null || ($puesto === null && !$pendiente)) return null;
    $vence = $captado + $plazo * 86400;
    if ($vence < $ini || $vence > $fin) return null;
    $hecho = $puesto !== null && self::dia($puesto) <= self::dia($vence);
    if (!$hecho && self::dia($vence) >= self::dia($ahora)) return null;
    return ['vence' => $vence, 'a_tiempo' => $hecho];
  }

  /**
   * Qué tanto se sabe de que una búsqueda llegó por un aviso. $origen: MediosOrigen::resolver().
   * @return ?string primer_contacto (comprobado o corregido con soporte), provisional (solo lo dice el medio de su tarea) o null
   */
  public static function lectura(array $origen): ?string
  {
    if (($origen['origen']['codigo'] ?? null) !== 'aviso') return null;
    return in_array($origen['origen']['fuente'], ['correccion', 'primer_contacto'], true) ? 'primer_contacto' : 'provisional';
  }

  /** fachada o senuelo, por el nombre del medio. */
  public static function clase(?string $medio): string
  {
    return strpos(MediosOrigen::llave($medio), 'senuelo') !== false ? 'senuelo' : 'fachada';
  }

  /**
   * Las medidas de un grupo de hechos. Cada hecho: ['m' => medida, 'id' => lo que se cuenta una vez, 'n' => cuánto suma].
   * $falta: medidas sin fuente => motivo; salen null.
   */
  public static function medir(array $hechos, array $falta = [], ?string $sinProductividad = null): array
  {
    $v = [];
    foreach ($hechos as $h) $v[$h['m']][$h['id']] = $h['n'] ?? 1;
    $suma = fn(string $m) => array_key_exists($m, $falta) ? null : array_sum($v[$m] ?? []);
    $pct = fn(?int $si, ?int $de, string $motivo) => $si === null || !$de ? ['valor' => null, 'motivo' => $motivo] : ['valor' => round($si * 100 / $de, 1), 'motivo' => null];
    $x = [];
    foreach (['llamadas', 'llamadas_sin_codigo', 'busquedas_primer_contacto', 'busquedas_provisionales', 'busquedas_ultima_tarea', 'busquedas_con_cierre', 'negocios_unicos_atribuidos', 'avisos_instalados_al_corte', 'dias_expuestos',
      'instalaciones_exigibles', 'instalaciones_a_tiempo', 'retoques_exigibles', 'retoques_a_tiempo', 'pendientes_mapa'] as $m) $x[$m] = $suma($m);
    $sinFecha = $suma('tramos_sin_fecha');
    $porConfirmar = $suma('por_confirmar');
    $x['exposicion'] = $x['dias_expuestos'] === null ? ['cobertura' => 'sin_fuente', 'tramos_sin_fecha' => null, 'avisos_por_confirmar' => null] : ['cobertura' => $sinFecha + $porConfirmar > 0 ? 'parcial' : 'completa', 'tramos_sin_fecha' => $sinFecha, 'avisos_por_confirmar' => $porConfirmar];
    $motivo = $falta['dias_expuestos'] ?? $sinProductividad;
    $x['productividad'] = $motivo !== null || !$x['dias_expuestos'] ? ['valor' => null, 'motivo' => $motivo ?? 'No hay días de aviso puesto'] : ['valor' => round($x['busquedas_primer_contacto'] * 100 / $x['dias_expuestos'], 2), 'motivo' => null];
    $x['puntualidad_instalacion'] = $pct($x['instalaciones_a_tiempo'], $x['instalaciones_exigibles'], $falta['instalaciones_exigibles'] ?? 'Ninguna vencía en el período');
    $x['puntualidad_retoque'] = $pct($x['retoques_a_tiempo'], $x['retoques_exigibles'], $falta['retoques_exigibles'] ?? 'Ninguno vencía en el período');
    $x['provisional'] = ['llamadas' => $suma('p_llamadas'), 'busquedas' => $suma('p_busquedas'), 'busquedas_con_cierre' => $suma('p_cierres')];
    return $x;
  }

  /**
   * Las medidas de un mes: los avisos puestos son los del final del mes, y un mes anterior al historial de los avisos no tiene
   * cero días, sino que no se sabe. $primero: cuándo empieza el historial.
   */
  public static function delMes(array $hechos, string $mes, ?int $primero, array $falta = [], ?string $sinProductividad = null): array
  {
    $empieza = $primero !== null ? (string) self::fecha($primero) : null;
    if (!$falta && $empieza !== null && $mes < substr($empieza, 0, 7)) $falta = array_fill_keys(self::DEL_HISTORIAL, 'El historial de los avisos empieza el ' . $empieza);
    // Al terminar el mes, no al corte.
    $hechos = array_merge(array_filter($hechos, fn($h) => $h['m'] !== 'por_confirmar'), array_map(fn($h) => ['m' => 'por_confirmar'] + $h, array_filter($hechos, fn($h) => $h['m'] === 'por_confirmar_fin_de_mes')));
    $x = self::medir($hechos, $falta, $sinProductividad ?? ($empieza !== null && $mes === substr($empieza, 0, 7) ? 'El historial de los avisos empieza ese mes, el ' . $empieza : null));
    $x['avisos_instalados_al_corte'] = isset($falta['avisos_instalados_al_corte']) ? null : count(array_unique(array_column(array_filter($hechos, fn($h) => $h['m'] === 'puestos_fin_de_mes'), 'id')));
    return array_diff_key($x, ['pendientes_mapa' => 1]);
  }

  /** Reparte los hechos por una dimensión. Un hecho de dos líneas va en las dos. @return array [clave => hechos] */
  public static function por(array $hechos, string $dimension): array
  {
    $out = [];
    foreach ($hechos as $h) foreach ((array) ($h[$dimension] ?? null) ?: [''] as $k) $out[(string) $k][] = $h;
    return $out;
  }

  // ======================================================================
  //  Rutas
  // ======================================================================

  /** Las rutas y lo que se sabe de cada barrio, para barrios/listar?detalle=1. */
  public static function delDirectorio(mysqli $db): array
  {
    $d = self::cargarDirectorio($db);
    $personas = self::personas($db);
    foreach ($d['rutas'] as &$r) $r += ['estado' => 'activa', 'responsable' => $personas[$r['responsable_id']]['nombre'] ?? null, 'responsable_activo' => $r['responsable_id'] !== null ? ($personas[$r['responsable_id']]['activo'] ?? false) : null];
    unset($r);
    return $d;
  }

  /** GET reportes/avisos-en-fachada/listar?detalle=1 */
  public static function listar(): void
  {
    $alcance = DemandaArriendo::alcance();
    $linea = self::pideLinea((string) param('linea', ''));
    $rutaId = (int) param('ruta_id', 0);
    $barrioId = (int) param('barrio_id', 0);
    $pedido = strtolower(trim((string) param('estado', '')));
    $sinDefinir = in_array(strtolower(trim((string) param('sin_definir', '0'))), ['1', 'si', 'true'], true);
    $limite = max(1, min(1000, (int) param('limit', 500) ?: 500));
    $salto = max(0, (int) param('offset', 0));
    $db = db();
    $ahora = time();
    $plazos = self::plazos($db);
    $dir = self::delDirectorio($db);
    $rutas = array_column($dir['rutas'], null, 'ruta_id');
    $porNombre = array_column($dir['rutas'], 'ruta_id', 'nombre');
    $barrios = self::indiceBarrios($db);
    $tramos = self::tramos($db);
    $casos = self::incidencias($db);
    $todas = [];
    $excluidos = ['no_quieren_aviso' => 0, 'sin_definir' => 0];
    foreach (self::inmuebles($db, true) as $i) {
      $quiere = DemandaArriendo::clave((string) $i['desea_aviso']);
      $lleva = strpos($quiere, 'si') !== false;
      if (!$lleva) {
        $excluidos[$quiere === '' ? 'sin_definir' : 'no_quieren_aviso']++;
        if (!$sinDefinir || $quiere !== '') continue;
      }
      // Lo de una persona, solo si la consulta es de una persona: Mercadeo y Gerencia ven todos los pendientes.
      if ($alcance['rol'] !== 'gerencia' && !in_array(trim((string) $i['id_funcionario']), $alcance['ids'], true)) continue;
      $modalidad = OfertaCobertura::modalidad($i['tipo_negocio']);
      if ($linea !== '' && !in_array($linea, self::LINEAS[$modalidad ?? ''] ?? [], true)) continue;
      $b = self::barrioDe($barrios, (string) $i['barrio'], (string) $i['ciudad']);
      $maestra = $b !== null ? $dir['barrios'][$b]['ruta_maestra_id'] : null;
      $ejecutada = $porNombre[trim((string) $i['ruta'])] ?? null;
      if (($rutaId > 0 && $ejecutada !== $rutaId) || ($barrioId > 0 && $b !== $barrioId)) continue;
      $codigo = trim((string) $i['codigo']);
      $e = $lleva ? self::estado($i, $plazos, $ahora) : ['estado' => 'sin_definir', 'instalado' => false, 'dias' => null, 'plazo' => null, 'desde' => null, 'vence' => null];
      if ($pedido !== '' && $e['estado'] !== $pedido) continue;
      $suyos = $tramos['por'][$codigo] ?? [];
      $actual = $suyos && (int) end($suyos)['hasta'] === 0 ? end($suyos) : null;
      $primero = null;
      if ($actual !== null) foreach ($suyos as $t) if ((int) $t['ciclo'] === (int) $actual['ciclo']) { $primero = $t; break; }
      $falta = [];
      if ($lleva) {
        if (in_array($e['estado'], ['instalacion_atrasada', 'retoque_vencido', 'sin_fecha'], true)) $falta[] = $e['estado'];
        if ($b === null) $falta[] = 'sin_barrio';
        elseif ($maestra === null) $falta[] = $dir['barrios'][$b]['fuera_de_cobertura'] ? 'fuera_de_cobertura' : 'sin_ruta_maestra';
        if ($ejecutada === null) $falta[] = 'sin_ruta_operativa';
        elseif ($maestra !== null && $maestra !== $ejecutada) $falta[] = 'ruta_distinta';
        if ($ejecutada !== null && $rutas[$ejecutada]['responsable_id'] === null) $falta[] = 'ruta_sin_responsable';
        elseif ($ejecutada !== null && !$rutas[$ejecutada]['responsable_activo']) $falta[] = 'responsable_inactivo';
      }
      $todas[] = [
        'aviso_id' => $actual !== null ? $codigo . '-' . (int) $actual['ciclo'] : null, 'tramo_id' => $actual !== null ? (int) $actual['id'] : null, 'inmueble_id' => (int) $i['_ID'], 'codigo' => $codigo, 'tipo_inmueble' => trim((string) $i['tipo_inmueble']) ?: null, 'modalidad' => $modalidad,
        'barrio' => trim((string) $i['barrio']) ?: null, 'barrio_id' => $b, 'id_poligono' => $b !== null ? $dir['barrios'][$b]['id_poligono'] : null,
        'ruta_operativa_id' => $ejecutada, 'ruta_operativa' => $ejecutada !== null ? $rutas[$ejecutada]['nombre'] : null, 'ruta_maestra_id' => $maestra, 'ruta_maestra' => $maestra !== null ? $rutas[$maestra]['nombre'] : null,
        'responsable_id' => $ejecutada !== null ? $rutas[$ejecutada]['responsable_id'] : null, 'responsable_desde' => $ejecutada !== null ? $rutas[$ejecutada]['responsable_desde'] : null, 'consultor_id' => trim((string) $i['id_funcionario']) ?: null,
        'estado' => $e['estado'], 'dias' => $e['dias'], 'plazo' => $e['plazo'], 'vence' => self::fecha($e['vence']),
        'fecha_solicitud' => self::fecha(DemandaArriendo::ts($i['fecha_captacion']) ?? DemandaArriendo::ts($i['cct_created'])), 'fecha_asignacion' => null,
        'fecha_instalacion' => $primero !== null && (int) $primero['desde_fiable'] === 1 ? self::fecha((int) $primero['desde']) : null, 'ultima_evidencia' => $e['instalado'] ? self::fecha($e['desde']) : null, 'fecha_retiro' => null,
        'pendientes' => $falta, 'motivo_excepcion' => $casos[$codigo] ?? null,
      ];
    }
    usort($todas, fn($x, $y) => (int) $x['codigo'] <=> (int) $y['codigo']);
    $cuenta = array_count_values(array_column($todas, 'estado'));
    json([
      'success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'corte' => self::fecha($ahora), 'zona' => CalidadAtencion::ZONA, 'version_catalogo' => $dir['version'],
      'filters' => ['linea' => $linea ?: null, 'ruta_id' => $rutaId ?: null, 'barrio_id' => $barrioId ?: null, 'estado' => $pedido ?: null, 'sin_definir' => $sinDefinir, 'rol' => $alcance['rol']],
      'total' => count($todas), 'codigos_unicos' => count(array_unique(array_column($todas, 'codigo'))), 'limit' => $limite, 'offset' => $salto, 'siguiente' => $salto + $limite < count($todas) ? $salto + $limite : null,
      'por_estado' => $cuenta ?: new stdClass(), 'excluidos' => $excluidos, 'data' => array_slice($todas, $salto, $limite),
      'meta' => [
        'poblacion' => 'Inmuebles publicados cuyo propietario quiere aviso, uno por código. Con sin_definir=1, también los que no lo dicen (estado sin_definir). Los demás van contados en excluidos.',
        'rutas' => 'ruta_operativa: la del inmueble, que es la que se recorre. ruta_maestra: la de su barrio en el catálogo. Pueden ser distintas a propósito: motivo_excepcion dice por qué.',
        'responsable' => 'responsable_id responde por la ruta. consultor_id es quien tiene el inmueble; es lo que la versión sin detalle llama funcionario.',
        'fechas' => 'fecha_solicitud: la captación (no se registra cuándo se pidió el aviso). fecha_asignacion y fecha_retiro van null: no se registra a quién se le asigna y un aviso retirado sale del listado (ver rendimiento). fecha_instalacion null: no se sabe cuándo se puso.',
        'pendientes' => 'instalacion_atrasada, retoque_vencido, sin_fecha, sin_barrio, sin_ruta_maestra, fuera_de_cobertura, sin_ruta_operativa, ruta_distinta, ruta_sin_responsable, responsable_inactivo.',
        'privacidad' => 'Sin direcciones, teléfonos, clientes ni comentarios de clientes.',
      ],
    ]);
  }

  /** GET reportes/avisos-en-fachada/rendimiento */
  public static function rendimiento(): void
  {
    $alcance = DemandaArriendo::alcance();
    if ($alcance['rol'] !== 'gerencia') json(['success' => false, 'error' => true, 'message' => 'El rendimiento de los avisos solo lo ve gerencia.'], 403);
    $z = new DateTimeZone(CalidadAtencion::ZONA);
    $hoy = (new DateTimeImmutable('now', $z))->format('Y-m-d');
    $desde = self::pideFecha((string) param('desde', ''), substr($hoy, 0, 4) . '-01-01');
    $hasta = self::pideFecha((string) param('hasta', ''), $hoy);
    if ($desde > $hasta) json(['success' => false, 'error' => true, 'message' => 'desde debe ser antes de hasta.'], 400);
    $linea = self::pideLinea((string) param('operacion', ''));
    $rutaId = (int) param('ruta_id', 0);
    $barrioId = (int) param('barrio_id', 0);
    $ceros = in_array(strtolower(trim((string) param('incluir_ceros', '0'))), ['1', 'si', 'true'], true);
    $detalle = in_array(strtolower(trim((string) param('detalle', '0'))), ['1', 'si', 'true'], true);
    RespuestaCache::servir('reportes/avisos-en-fachada/rendimiento', false);

    $db = db();
    $ahora = time();
    $ini = (new DateTimeImmutable($desde . ' 00:00:00', $z))->getTimestamp();
    $fin = (new DateTimeImmutable($hasta . ' 23:59:59', $z))->getTimestamp();
    $dir = self::delDirectorio($db);
    $indice = self::indiceBarrios($db);
    $tramos = self::tramos($db);
    $lineas = $linea !== '' ? [$linea] : ['arriendo', 'venta'];
    [$hechos, $extra, $falta] = self::hechos($db, $dir, $indice, $tramos, $ini, $fin, $ahora, $lineas, $linea);
    if ($rutaId > 0) $hechos = array_values(array_filter($hechos, fn($h) => (string) $h['ruta'] === (string) $rutaId));
    if ($barrioId > 0) $hechos = array_values(array_filter($hechos, fn($h) => (string) $h['barrio'] === (string) $barrioId));

    $antes = $tramos['primero'] !== null && self::dia($ini) < self::dia($tramos['primero']) ? 'El historial de los avisos empieza el ' . self::fecha($tramos['primero']) . ', después del inicio del período' : null;
    $total = self::medir($hechos, $falta, $antes);
    if ($antes !== null) $total['exposicion']['cobertura'] = 'parcial';
    $conAviso = count(array_unique(array_column(array_filter($hechos, fn($h) => $h['m'] === 'busquedas_primer_contacto' && $h['ruta'] !== 'sin_codigo'), 'id')));
    $cobertura = $total['busquedas_primer_contacto'] > 0 ? round($conAviso * 100 / $total['busquedas_primer_contacto'], 1) : null;
    $corto = $cobertura === null || $cobertura < self::COBERTURA_MINIMA ? 'Solo se sabe qué aviso vieron ' . $conAviso . ' de ' . $total['busquedas_primer_contacto'] . ' búsquedas' : null;
    $motivos = ['sin_codigo' => 'No se anotó qué aviso vio', 'por_comprobar' => 'Se anotó el aviso, pero no consta que estuviera puesto ese día', 'sin_ruta' => 'El aviso no tenía ruta', 'sin_barrio' => 'El barrio no está en el directorio'];
    $filas = function (string $dim, array $nombres, bool $porAviso) use ($hechos, $falta, $corto, $antes, $motivos, $ceros) {
      $g = self::por($hechos, $dim);
      if ($ceros) $g += array_fill_keys(array_map('strval', array_keys($nombres)), []);
      $out = [];
      foreach ($g as $k => $x) $out[] = (isset($nombres[$k]) ? $nombres[$k] : [$dim . '_id' => null, 'nombre' => null, 'motivo' => (string) $k, 'nota' => $motivos[$k] ?? null]) + self::medir($x, $falta, $porAviso ? $corto ?? $antes : null);
      return $out;
    };
    $nRutas = $nBarrios = [];
    foreach ($dir['rutas'] as $r) $nRutas[$r['ruta_id']] = ['ruta_id' => $r['ruta_id'], 'nombre' => $r['nombre'], 'responsable_id' => $r['responsable_id']];
    foreach ($indice['filas'] as $id => $b) $nBarrios[$id] = ['barrio_id' => $id, 'nombre' => $b['barrio'], 'clave' => $b['clave'], 'id_poligono' => $dir['barrios'][$id]['id_poligono'], 'ruta_maestra_id' => $dir['barrios'][$id]['ruta_maestra_id']];
    $porRuta = $filas('ruta', $nRutas, true);
    usort($porRuta, fn($a, $b) => [$a['ruta_id'] === null, 0] <=> [$b['ruta_id'] === null, 0] ?: strnatcasecmp((string) $a['nombre'], (string) $b['nombre']));
    $porBarrio = $filas('barrio', $nBarrios, true);
    usort($porBarrio, fn($a, $b) => [$b['dias_expuestos'] ?? 0, (string) $a['nombre']] <=> [$a['dias_expuestos'] ?? 0, (string) $b['nombre']]);
    $meses = $porMes = [];
    for ($m = new DateTimeImmutable(substr($desde, 0, 7) . '-01', $z); $m->format('Y-m') <= substr($hasta, 0, 7); $m = $m->modify('+1 month')) $meses[] = $m->format('Y-m');
    $gm = self::por($hechos, 'mes');
    foreach ($meses as $m) $porMes[] = ['mes' => $m, 'completo' => $m . '-01' >= $desde && (new DateTimeImmutable($m . '-01', $z))->modify('last day of this month')->format('Y-m-d') <= min($hasta, (new DateTimeImmutable('yesterday', $z))->format('Y-m-d'))] + self::delMes($gm[$m] ?? [], $m, $tramos['primero'], $falta);
    $gl = self::por($hechos, 'linea');
    $porLinea = [];
    foreach (['arriendo', 'venta', 'mixta', 'captacion', 'otra'] as $l) if (isset($gl[$l]) && ($linea === '' || in_array($l, [$linea, 'mixta'], true))) $porLinea[] = ['linea' => $l] + self::medir($gl[$l], $falta, $antes);
    $porClase = [];
    foreach (self::por(array_values(array_filter($hechos, fn($h) => isset($h['clase']))), 'clase') as $c => $x) $porClase[] = ['origen' => $c, 'nombre' => $c === 'senuelo' ? 'Aviso señuelo' : 'Aviso en fachada'] + array_intersect_key(self::medir($x, $falta), array_flip(['llamadas', 'llamadas_sin_codigo', 'busquedas_primer_contacto', 'busquedas_provisionales', 'busquedas_ultima_tarea', 'busquedas_con_cierre', 'negocios_unicos_atribuidos']));
    $cruce = [];
    if ($detalle) {
      $g = [];
      foreach ($hechos as $h) foreach ((array) $h['linea'] as $l) $g[implode('|', [$h['mes'] ?? '', $l, $h['ruta'], $h['barrio']])][] = $h;
      ksort($g);
      foreach ($g as $k => $x) {
        [$m, $l, $r, $b] = explode('|', $k);
        $cruce[] = ['mes' => $m ?: null, 'linea' => $l, 'ruta_id' => isset($nRutas[$r]) ? (int) $r : null, 'motivo_ruta' => isset($nRutas[$r]) ? null : $r, 'barrio_id' => isset($nBarrios[$b]) ? (int) $b : null, 'motivo_barrio' => isset($nBarrios[$b]) ? null : $b] + array_diff_key(self::delMes($x, $m, $tramos['primero'], $falta, $corto), ['productividad' => 1]);
      }
    }
    $avisos = [];
    if ($cobertura === null || $cobertura < self::COBERTURA_MINIMA) $avisos[] = 'Todavía no se puede comparar cuántos clientes trae cada ruta: ' . lcfirst($corto) . '. Se anota en la llamada desde el 26 de diciembre de 2026.';
    if ($falta) $avisos[] = 'El panel comercial todavía no ha armado el historial de los avisos: por eso faltan los días y los plazos.';
    if ($total['exposicion']['avisos_por_confirmar'] > 0) $avisos[] = $total['exposicion']['avisos_por_confirmar'] . ' avisos podían estar puestos en esa fecha, pero no consta desde cuándo: no están entre los ' . $total['avisos_instalados_al_corte'] . ' instalados.';
    if ($antes !== null) $avisos[] = $antes . ': los días puestos y los plazos solo cuentan desde entonces.';
    if ($extra['ventas_sin_vinculo'] > 0) $avisos[] = 'Hay ventas sin su búsqueda: no se puede decir por dónde llegó el comprador.';
    json([
      'success' => true, 'version' => self::VERSION, 'generado' => DemandaArriendo::iso($ahora), 'zona' => CalidadAtencion::ZONA, 'fecha_corte' => self::fecha(min($ahora, $fin)), 'version_catalogo' => $dir['version'],
      'filters' => ['desde' => $desde, 'hasta' => $hasta, 'operacion' => $linea ?: null, 'ruta_id' => $rutaId ?: null, 'barrio_id' => $barrioId ?: null, 'incluir_ceros' => $ceros, 'detalle' => $detalle, 'rol' => 'gerencia'],
      'meses_completos' => array_values(array_column(array_filter($porMes, fn($m) => $m['completo']), 'mes')),
      'total' => $total, 'por_mes' => $porMes, 'por_linea' => $porLinea, 'por_ruta' => $porRuta, 'por_barrio' => $porBarrio, 'por_origen' => $porClase, 'cruce' => $detalle ? $cruce : null,
      'por_mes_cierre' => $rutaId > 0 || $barrioId > 0 ? null : $extra['por_mes_cierre'], 'ventas_sin_vinculo' => $extra['ventas_sin_vinculo'],
      'cobertura' => ['busquedas_con_aviso_conocido' => $conAviso, 'busquedas_con_aviso_conocido_pct' => $cobertura, 'minimo_para_comparar_pct' => self::COBERTURA_MINIMA],
      'fiable_desde' => ['aviso_que_vio' => self::AVISO_DESDE, 'dias_expuestos' => self::fecha($tramos['primero']), 'ruta_maestra' => $dir['historial_desde'], 'primer_contacto' => 'Lo calcula el panel de portales por tarea: ver reportes/portales/origen'],
      'avisos' => $avisos, 'meta' => self::meta(),
    ]);
  }

  public static function meta(): array
  {
    return [
      'totales' => 'total se vuelve a contar: no es la suma de las filas. Un aviso de arriendo o venta va en las dos líneas y una vez en el total; una llamada que pidió las dos cosas va en la línea mixta.',
      'llamadas' => 'Por la fecha en que ocurrieron, con medio Aviso o Aviso señuelo. En por_ruta y por_barrio van a la ruta y al barrio del aviso que vio el cliente ese día; si no se anotó, a la fila sin_codigo.',
      'busquedas' => 'Búsquedas únicas con tareas en el período, por la fecha de la primera. busquedas_primer_contacto: el aviso fue el primer contacto comprobado, o se corrigió con soporte. busquedas_provisionales: solo lo dice el medio de su primera tarea. busquedas_ultima_tarea: el medio de la última. Son tres lecturas independientes: no se suman.',
      'cierres' => 'busquedas_con_cierre: de las de primer contacto, las que ya tienen un negocio, aunque sea en otro inmueble. negocios_unicos_atribuidos: esos negocios, una vez cada uno. por_mes_cierre: negocios ejecutados en cada mes, vengan de cuando vengan.',
      'provisional' => 'Sin aviso anotado, pero el inmueble por el que preguntó tenía aviso puesto ese día. No prueba que sea el que vio: ya está contado en sin_codigo y no se suma.',
      'dias_expuestos' => 'Días con el aviso puesto, uno por código y día, repartidos por la ruta, el barrio y el negocio que tenía entonces. El día del retiro no cuenta. exposicion.cobertura parcial: hay tramos que ya estaban puestos o se quitaron sin que conste el día. exposicion.avisos_por_confirmar: avisos que se vieron puestos después de ese corte sin que conste desde cuándo; podían estar puestos y no están contados.',
      'plazos' => 'Retoques e instalaciones que vencían en el período, incluidos los que siguen vencidos. A tiempo: hechos el día del plazo o antes. Un retoque no se exige si el aviso se quitó antes. Los plazos son los de hoy.',
      'productividad' => 'Búsquedas de primer contacto por cada 100 días puestos. valor null = no se puede calcular; motivo dice por qué.',
      'avisos_instalados_al_corte' => 'Códigos con aviso puesto en fecha_corte. En por_mes y en cruce, al terminar el mes.',
      'pendientes_mapa' => 'Avisos puestos al corte cuyo barrio no tiene polígono en barrios/poligonos.',
      'privacidad' => 'Solo agregados y solo gerencia: sin nombres, teléfonos, direcciones ni códigos.',
    ];
  }

  private static function pideLinea(string $v): string
  {
    $v = strtolower(trim($v));
    if ($v !== '' && !in_array($v, ['arriendo', 'venta'], true)) json(['success' => false, 'error' => true, 'message' => 'La línea es arriendo o venta.'], 400);
    return $v;
  }

  private static function pideFecha(string $v, string $defecto): string
  {
    if (trim($v) === '') return $defecto;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', trim($v));
    if ($d === false || $d->format('Y-m-d') !== trim($v)) json(['success' => false, 'error' => true, 'message' => 'Las fechas van como AAAA-MM-DD.'], 400);
    return trim($v);
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /**
   * Todo lo que se cuenta, un hecho por medida: ['m', 'id', 'n', 'mes', 'linea', 'ruta', 'barrio', 'clase'].
   * @return array{0:array, 1:array, 2:array} hechos, lo que va aparte y lo que falta (medida => motivo)
   */
  private static function hechos(mysqli $db, array $dir, array $indice, array $tramos, int $ini, int $fin, int $ahora, array $lineas, string $linea): array
  {
    $rutaId = array_column($dir['rutas'], 'ruta_id', 'nombre');
    $mes = fn(int $ts) => substr((string) self::fecha($ts), 0, 7);
    $entra = fn(array $suyas) => $linea === '' || in_array($linea, $suyas, true);
    $lugar = function (?string $ruta, ?string $barrio) use ($rutaId, $indice) {
      return ['ruta' => $rutaId[trim((string) $ruta)] ?? 'sin_ruta', 'barrio' => self::barrioDe($indice, (string) $barrio, 'Cartagena') ?? 'sin_barrio'];
    };
    $h = [];
    $falta = [];

    // ---- Lo que estuvo puesto
    $corte = min($ahora, $fin);
    $plazos = self::plazos($db);
    if ($tramos['primero'] === null) $falta = array_fill_keys(self::DEL_HISTORIAL, 'El panel comercial todavía no ha armado el historial de los avisos');
    $negocio = fn(array $t) => ['arriendo_venta' => ['arriendo', 'venta'], 'arriendo' => ['arriendo'], 'venta' => ['venta']][$t['negocio']] ?? ['otra'];
    $finDeMes = [];
    for ($d = (new DateTimeImmutable('@' . $ini))->setTimezone(new DateTimeZone(CalidadAtencion::ZONA))->modify('first day of this month')->setTime(0, 0); $d->getTimestamp() <= $corte; $d = $d->modify('+1 month')) $finDeMes[$d->format('Y-m')] = min($corte, $d->modify('+1 month')->getTimestamp() - 1);
    [$visitas, $nuevos] = $tramos['primero'] !== null ? self::visitas($db, $ahora) : [[], []];
    foreach ($tramos['por'] as $codigo => $suyos) {
      // Lo primero que consta no es cuándo se puso: antes de eso podía estar puesto y no se sabe.
      if ((int) $suyos[0]['desde_fiable'] === 0 && $entra($negocio($suyos[0]))) {
        $x = ['id' => $codigo, 'linea' => $negocio($suyos[0])] + $lugar($suyos[0]['ruta'], $suyos[0]['barrio']);
        foreach ($finDeMes as $m => $en) if ((int) $suyos[0]['desde'] > $en) $h[] = ['m' => 'por_confirmar_fin_de_mes', 'mes' => $m] + $x;
        if ((int) $suyos[0]['desde'] > $corte) $h[] = ['m' => 'por_confirmar', 'mes' => $mes($corte)] + $x;
      }
      foreach ($suyos as $t) {
        $l = $negocio($t);
        if (!$entra($l)) continue;
        $x = ['linea' => $l] + $lugar($t['ruta'], $t['barrio']);
        $dias = self::diasPorMes($t, $ini, $corte);
        foreach ($dias as $m => $n) $h[] = ['m' => 'dias_expuestos', 'id' => $t['id'] . '|' . $m, 'n' => $n, 'mes' => $m] + $x;
        if ($dias && (((int) $t['desde_fiable'] === 0 && (int) $t['desde'] > $ini) || ((int) $t['hasta'] > 0 && (int) $t['hasta_fiable'] === 0 && (int) $t['hasta'] <= $corte))) $h[] = ['m' => 'tramos_sin_fecha', 'id' => $t['id'], 'mes' => array_key_first($dias)] + $x;
        foreach ($finDeMes as $m => $en) if ((int) $t['desde'] <= $en && ((int) $t['hasta'] === 0 || (int) $t['hasta'] > $en)) $h[] = ['m' => 'puestos_fin_de_mes', 'id' => $codigo, 'mes' => $m] + $x;
        if ((int) $t['desde'] <= $corte && ((int) $t['hasta'] === 0 || (int) $t['hasta'] > $corte)) {
          $h[] = ['m' => 'avisos_instalados_al_corte', 'id' => $codigo, 'mes' => $mes($corte)] + $x;
          if ($x['barrio'] === 'sin_barrio' || $dir['barrios'][$x['barrio']]['id_poligono'] === null) $h[] = ['m' => 'pendientes_mapa', 'id' => $codigo, 'mes' => $mes($corte)] + $x;
        }
      }
      foreach (self::retoques($visitas[$codigo] ?? [], $suyos, $plazos, $ini, $fin, $ahora) as $n => $r) {
        $l = $negocio($r['tramo']);
        if (!$entra($l)) continue;
        $x = ['id' => $codigo . '|' . $r['vence'] . '|' . $n, 'mes' => $mes($r['vence']), 'linea' => $l] + $lugar($r['tramo']['ruta'], $r['tramo']['barrio']);
        $h[] = ['m' => 'retoques_exigibles'] + $x;
        if ($r['a_tiempo']) $h[] = ['m' => 'retoques_a_tiempo'] + $x;
      }
    }
    if ($tramos['primero'] !== null) foreach (self::inmuebles($db, false) as $i) {
      $codigo = trim((string) $i['codigo']);
      $pendiente = $i['_publico'] && strpos(DemandaArriendo::clave((string) $i['desea_aviso']), 'si') !== false && strpos(DemandaArriendo::clave((string) $i['presenta_aviso']), 'si') === false;
      $x = self::instalacion(DemandaArriendo::ts($i['fecha_captacion']) ?? ($pendiente ? DemandaArriendo::ts($i['cct_created']) : null), $nuevos[$codigo] ?? null, $pendiente, $plazos['dias-atraso-aviso-nuevo'], $ini, $fin, $ahora);
      $l = self::LINEAS[OfertaCobertura::modalidad($i['tipo_negocio']) ?? ''] ?? ['otra'];
      if ($x === null || !$entra($l)) continue;
      $t = isset($nuevos[$codigo]) ? self::tramoEn($tramos['por'][$codigo] ?? [], $nuevos[$codigo]) : null;
      $f = ['id' => $codigo, 'mes' => $mes($x['vence']), 'linea' => $l] + $lugar($t['ruta'] ?? $i['ruta'], $t['barrio'] ?? $i['barrio']);
      $h[] = ['m' => 'instalaciones_exigibles'] + $f;
      if ($x['a_tiempo']) $h[] = ['m' => 'instalaciones_a_tiempo'] + $f;
    }

    // ---- Llamadas de aviso
    $cat = MediosOrigen::cargar($db);
    $esAviso = fn($medio) => (MediosOrigen::medio($cat, $medio)['origen'] ?? null) === 'aviso';
    $temas = ['arriendo' => 'arriendo', 'venta' => 'venta', 'arriendo o venta' => 'mixta', 'captacion' => 'captacion', 'recaptacion' => 'captacion'];
    $llamadas = [];
    foreach (CalidadAtencion::q($db, 'SELECT _ID, fecha, cct_created, medio, tema_ayuda, id_inmueble, id_ticket FROM ' . DB_PREFIX . "jet_cct_cct_llamadas WHERE TRIM(COALESCE(medio, '')) <> ''") as $c) if ($esAviso($c['medio'])) $llamadas[(int) $c['_ID']] = $c + ['_ts' => DemandaArriendo::cuando($c['fecha'], $c['cct_created'])[0]];
    $marcas = self::marcas($db, array_keys($llamadas));
    // Dónde estaba el aviso que vio; si no se anotó, sin_codigo, y aparte el del inmueble por el que preguntó.
    $donde = function (array $c) use ($marcas, $lugar, $tramos) {
      $m = $marcas[(int) $c['_ID']] ?? null;
      if ($m !== null && $m['estado'] === 'confirmado') return [$lugar($m['ruta'], $m['barrio']), null];
      if ($m !== null && $m['estado'] === 'por_comprobar') return [['ruta' => 'por_comprobar', 'barrio' => $lugar('', $m['barrio'])['barrio']], null];
      $t = $c['_ts'] !== null ? self::tramoEn($tramos['por'][trim((string) $c['id_inmueble'])] ?? [], $c['_ts']) : null;
      return [['ruta' => 'sin_codigo', 'barrio' => 'sin_codigo'], $t !== null ? $lugar($t['ruta'], $t['barrio']) : null];
    };
    $deTarea = [];
    foreach ($llamadas as $id => $c) {
      if ((int) trim((string) $c['id_ticket']) > 0 && $c['_ts'] !== null) $deTarea[(int) trim((string) $c['id_ticket'])][] = $c;
      if ($c['_ts'] === null || $c['_ts'] < $ini || $c['_ts'] > $fin) continue;
      $l = $temas[DemandaArriendo::clave((string) $c['tema_ayuda'])] ?? 'otra';
      $suyas = self::LINEAS[$l] ?? [$l];
      if (!$entra($suyas)) continue;
      [$x, $p] = $donde($c);
      $f = ['id' => $id, 'mes' => $mes($c['_ts']), 'linea' => $l, 'clase' => self::clase($c['medio'])];
      $h[] = ['m' => 'llamadas'] + $f + $x;
      if ($x['ruta'] === 'sin_codigo') $h[] = ['m' => 'llamadas_sin_codigo'] + $f + $x;
      if ($p !== null) $h[] = ['m' => 'p_llamadas'] + $f + $p;
    }

    // ---- Búsquedas y negocios
    $negocios = NegociosCerrados::delPeriodo($db, $ini, $ahora, $lineas);
    $porBusqueda = [];
    foreach ($negocios as $n) if ($n['id_busqueda'] !== null) $porBusqueda[(int) $n['id_busqueda']][] = $n;
    $lecturas = [];
    foreach ($lineas as $l) {
      $u = DemandaArriendo::tareasDelPeriodo($db, $l === 'venta' ? 'Venta' : 'Arriendo', (string) self::fecha($ini), (string) self::fecha($fin));
      $origen = MediosOrigen::deTareas($db, $cat, $u['filas'], $u['busquedas']);
      $b = [];
      foreach ($u['filas'] as $t) {
        $ts = DemandaArriendo::cuando($t['fecha'] ?? null, $t['cct_created'] ?? null)[0];
        if ($ts !== null) $b[(int) ($u['busquedas'][(int) $t['_ID']]['origen'] ?? $t['_ID'])][] = ['id' => (int) $t['_ID'], 'ts' => $ts, 'medio' => $t['medio'] ?? null];
      }
      foreach ($b as $k => $tareas) {
        usort($tareas, fn($x, $y) => [$x['ts'], $x['id']] <=> [$y['ts'], $y['id']]);
        $o = $origen[$tareas[0]['id']];
        $lee = self::lectura($o);
        $ultima = $esAviso(end($tareas)['medio']);
        if ($lee === null && !$ultima) continue;
        $lecturas[$k] = $lee;
        $suyas = array_merge([], ...array_map(fn($t) => $deTarea[$t['id']] ?? [], array_merge([['id' => $k]], $tareas)));
        usort($suyas, fn($x, $y) => [$x['_ts'], $x['_ID']] <=> [$y['_ts'], $y['_ID']]);
        $x = ['ruta' => 'sin_codigo', 'barrio' => 'sin_codigo'];
        $p = null;
        foreach ($suyas as $c) { [$a, $q] = $donde($c); $p = $p ?? $q; if ($a['ruta'] !== 'sin_codigo') { $x = $a; $p = null; break; } }
        $f = ['id' => $l . '|' . $k, 'mes' => $mes($tareas[0]['ts']), 'linea' => $l, 'clase' => self::clase($lee === 'primer_contacto' ? ($o['medio_primer_contacto'] ?? $o['medio']) : ($o['medio'] ?? end($tareas)['medio']))];
        if ($ultima) $h[] = ['m' => 'busquedas_ultima_tarea'] + $f + $x;
        if ($lee === null) continue;
        $h[] = ['m' => $lee === 'primer_contacto' ? 'busquedas_primer_contacto' : 'busquedas_provisionales'] + $f + $x;
        if ($lee !== 'primer_contacto') continue;
        if ($p !== null) $h[] = ['m' => 'p_busquedas'] + $f + $p;
        if (empty($porBusqueda[$k])) continue;
        $h[] = ['m' => 'busquedas_con_cierre'] + $f + $x;
        if ($p !== null) $h[] = ['m' => 'p_cierres'] + $f + $p;
        foreach ($porBusqueda[$k] as $n) $h[] = ['m' => 'negocios_unicos_atribuidos', 'id' => $n['id_negocio']] + $f + $x;
      }
    }

    // ---- Negocios ejecutados en cada mes. El origen de los que vienen de antes del período se lee de su propia búsqueda.
    $enPeriodo = array_values(array_filter($negocios, fn($n) => $n['fecha_ts'] >= $ini && $n['fecha_ts'] <= $fin));
    $faltan = array_values(array_unique(array_filter(array_map(fn($n) => (int) $n['id_busqueda'], $enPeriodo), fn($k) => $k > 0 && !array_key_exists($k, $lecturas))));
    foreach (array_chunk($faltan, 1000) as $lote) {
      $t = CalidadAtencion::q($db, 'SELECT _ID, medio FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', $lote) . ')');
      foreach (MediosOrigen::deTareas($db, $cat, $t, []) as $k => $o) $lecturas[$k] = self::lectura($o);
    }
    $cierres = [];
    foreach ($enPeriodo as $n) {
      $c = &$cierres[$mes($n['fecha_ts'])][$n['linea']];
      $c = $c ?? ['negocios' => 0, 'por_aviso' => 0];
      $c['negocios']++;
      if (($lecturas[(int) $n['id_busqueda']] ?? null) === 'primer_contacto') $c['por_aviso']++;
      unset($c);
    }
    ksort($cierres);
    $porMesCierre = [];
    foreach ($cierres as $m => $x) foreach ($x as $l => $c) $porMesCierre[] = ['mes' => $m, 'linea' => $l] + $c;
    return [$h, ['por_mes_cierre' => $porMesCierre, 'ventas_sin_vinculo' => count(array_filter($enPeriodo, fn($n) => $n['linea'] === 'venta' && $n['id_busqueda'] === null))], $falta];
  }

  private static function plazos(mysqli $db): array
  {
    $out = self::PLAZOS;
    foreach (CalidadAtencion::q($db, 'SELECT funcion, valor FROM ' . DB_PREFIX . "jet_cct_confi_sistema WHERE funcion IN ('" . implode("','", array_keys(self::PLAZOS)) . "') ORDER BY _ID") as $r) $out[trim((string) $r['funcion'])] = is_numeric($r['valor']) ? (int) $r['valor'] : self::PLAZOS[trim((string) $r['funcion'])];
    return $out;
  }

  private static function filas(mysqli $db, string $tabla, string $resto = ''): array
  {
    $t = DB_PREFIX . $tabla;
    return CalidadAtencion::existe($db, $t) ? CalidadAtencion::q($db, "SELECT * FROM `{$t}` {$resto}") : [];
  }

  private static function cargarDirectorio(mysqli $db): array
  {
    return self::directorio(self::barrios($db), self::filas($db, 'jet_cct_rutas', "WHERE TRIM(COALESCE(ruta, '')) <> '' ORDER BY _ID"), self::filas($db, 'scm_route_changes', 'ORDER BY id'), DemandaTerritorio::leerDecisiones($db));
  }

  private static function barrios(mysqli $db): array
  {
    return self::filas($db, 'jet_cct_barrios', "WHERE TRIM(COALESCE(barrio, '')) <> '' ORDER BY barrio, _ID");
  }

  /** Los barrios por su nombre exacto y por su clave, para encontrar el de un inmueble. */
  private static function indiceBarrios(mysqli $db): array
  {
    $out = ['filas' => [], 'exacto' => [], 'clave' => []];
    foreach (self::barrios($db) as $b) {
      $id = (int) $b['_ID'];
      $out['filas'][$id] = ['barrio' => trim((string) $b['barrio']), 'clave' => OfertaCobertura::claveBarrio((string) $b['barrio']), 'ciudad' => BarriosMapa::normalizar((string) $b['ciudad'])];
      $out['exacto'][mb_strtolower(trim((string) $b['barrio']), 'UTF-8')][] = $id;
      $out['clave'][BarriosMapa::normalizar((string) $b['barrio'])][] = $id;
    }
    return $out;
  }

  /** Líbano y Libano son dos registros: primero el nombre idéntico, después sin tildes y, si hay varios, el de su ciudad. */
  public static function barrioDe(array $indice, string $barrio, string $ciudad): ?int
  {
    $ids = $indice['exacto'][mb_strtolower(trim($barrio), 'UTF-8')] ?? $indice['clave'][BarriosMapa::normalizar($barrio)] ?? [];
    foreach (count($ids) > 1 ? $ids : [] as $id) if ($indice['filas'][$id]['ciudad'] === BarriosMapa::normalizar($ciudad)) return $id;
    return $ids[0] ?? null;
  }

  private static function personas(mysqli $db): array
  {
    $out = [];
    foreach (CalidadAtencion::q($db, 'SELECT id_empleado, nombre, activo FROM ' . DB_PREFIX . 'jet_cct_funcionarios') as $f) $out[trim((string) $f['id_empleado'])] = ['nombre' => trim((string) $f['nombre']), 'activo' => trim((string) $f['activo']) === 'Si'];
    return $out;
  }

  private static function inmuebles(mysqli $db, bool $publicos): array
  {
    $out = [];
    foreach (CalidadAtencion::q($db, 'SELECT _ID, codigo, estado, tipo_inmueble, tipo_negocio, barrio, ciudad, ruta, id_funcionario, desea_aviso, presenta_aviso, fecha_retoque, fecha_aviso, fecha_captacion, cct_created FROM ' . DB_PREFIX . "jet_cct_inmuebles WHERE TRIM(COALESCE(codigo, '')) <> ''"
      . ($publicos ? " AND TRIM(estado) IN ('Publico', 'Publicado')" : '')) as $i) $out[trim((string) $i['codigo'])] = $i + ['_publico' => in_array(DemandaArriendo::clave((string) $i['estado']), ['publico', 'publicado'], true)];
    return $out;
  }

  /** @return array{por:array, primero:?int} Los tramos de cada código, en orden, y desde cuándo hay; primero null = sin historial. */
  private static function tramos(mysqli $db): array
  {
    $por = [];
    $primero = null;
    foreach (self::filas($db, 'scm_sign_periods', 'ORDER BY desde, id') as $t) {
      $por[trim((string) $t['codigo'])][] = $t;
      $primero = min($primero ?? PHP_INT_MAX, (int) $t['desde']);
    }
    return ['por' => $por, 'primero' => $primero];
  }

  /** @return array{0:array, 1:array} [código => cuándo lo dejaron puesto], [código => primer aviso nuevo] */
  private static function visitas(mysqli $db, int $ahora): array
  {
    $visitas = $nuevos = [];
    foreach (CalidadAtencion::q($db, 'SELECT id_inmueble, tipo_aviso, pego_aviso, fecha FROM ' . DB_PREFIX . 'jet_cct_retoques ORDER BY fecha + 0, _ID') as $r) {
      $ts = DemandaArriendo::ts($r['fecha']);
      if ($ts === null || $ts > $ahora || trim((string) $r['pego_aviso']) === 'No') continue;
      $c = trim((string) $r['id_inmueble']);
      // Dos registros del mismo día son una sola visita.
      if (!isset($visitas[$c]) || self::dia(end($visitas[$c])) !== self::dia($ts)) $visitas[$c][] = $ts;
      if (trim((string) $r['tipo_aviso']) === 'Nuevo') $nuevos[$c] = $nuevos[$c] ?? $ts;
    }
    return [$visitas, $nuevos];
  }

  /** Lo último que se anotó de cada llamada: [id_llamada => fila]. */
  private static function marcas(mysqli $db, array $ids): array
  {
    $out = [];
    foreach (self::filas($db, 'scm_call_signs', 'ORDER BY id') as $m) if ($m['estado'] !== 'anulado') $out[(int) $m['id_llamada']] = $m; else unset($out[(int) $m['id_llamada']]);
    return array_intersect_key($out, array_flip($ids));
  }

  /** Por qué un inmueble va por otra ruta, si alguien lo aceptó: [código => motivo]. */
  private static function incidencias(mysqli $db): array
  {
    $out = [];
    foreach (self::filas($db, 'scm_sign_incidents', "WHERE estado = 'aceptada' ORDER BY id") as $i) $out[trim((string) $i['codigo'])] = trim((string) $i['nota']) ?: null;
    return $out;
  }
}
