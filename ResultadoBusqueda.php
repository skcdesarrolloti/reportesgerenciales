<?php
// ResultadoBusqueda.php - En qué terminó cada búsqueda y por qué, dentro de reportes/tickets/conversion/detalle (SKC 2.3).
//
// - filas[].resultado_busqueda: el resultado de la búsqueda completa HOY (con sus traslados), aunque el negocio o la reapertura
//   sean de otro mes. Es igual en todas las tareas de la búsqueda.
// - filas[].cierre: codigo_principal, causas_secundarias, causa_confirmada_cliente… con los códigos que lee Gestión Financiera
//   (MarketUnmet::CAUSES). Los del panel (M00-M26) se traducen aquí y también se entregan (motivo_codigo).
//
// Una causa inferida nunca sale como declarada, un silencio no es una pérdida, y solo se dice que el cliente confirmó una causa
// si respondió la encuesta de ese mismo cierre.

require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/CalidadAtencion.php';
require_once __DIR__ . '/ControlCierres.php';

class ResultadoBusqueda
{
  const CODIGOS = ['inventario', 'precio', 'ubicacion', 'caracteristicas', 'desactualizado', 'demora', 'seguimiento', 'competencia', 'directa', 'requisitos', 'desistimiento', 'pendiente'];
  /** Motivo del panel => código de Gestión Financiera. null = silencio: no es una causa de pérdida. */
  const DE_MOTIVO = [
    'M01' => 'inventario', 'M02' => 'inventario', 'M03' => 'caracteristicas', 'M04' => 'desactualizado', 'M05' => 'precio', 'M06' => 'precio', 'M07' => 'precio', 'M08' => 'demora', 'M09' => 'demora',
    'M10' => 'seguimiento', 'M11' => 'demora', 'M12' => 'demora', 'M13' => 'caracteristicas', 'M14' => 'inventario', 'M15' => 'requisitos', 'M16' => 'requisitos', 'M17' => 'requisitos', 'M18' => 'desistimiento',
    'M19' => 'desistimiento', 'M20' => 'desistimiento', 'M21' => null, 'M22' => null, 'M23' => 'ubicacion', 'M25' => 'requisitos', 'M26' => 'desistimiento',
  ];
  /** Para lo que no tiene código del panel: la causa que ya calculaba el detalle (causa:subcausa o causa). */
  const DE_CAUSA = [
    'falta_oferta:precio' => 'precio', 'falta_oferta:disponibilidad' => 'desactualizado', 'falta_oferta:zona' => 'ubicacion', 'falta_oferta:tipo' => 'inventario', 'falta_oferta:caracteristicas' => 'caracteristicas',
    'rechazo_oferta:precio' => 'precio', 'rechazo_oferta:caracteristicas' => 'caracteristicas', 'competencia' => 'competencia', 'requisitos' => 'requisitos', 'demora' => 'demora', 'otro:motivo_personal' => 'desistimiento',
  ];
  /** No explican una pérdida: silencio, negocio hecho o una tarea que sigue en otra. */
  const SIN_CODIGO = ['sin_respuesta', 'negocio_realizado', 'duplicada', 'traslado', 'otro_negocio'];
  /** Lo que respondió el cliente en la encuesta => [código si es claro, códigos que lo confirman]. */
  const DEL_CLIENTE = [
    'precio' => ['precio', ['precio']], 'requisitos' => ['requisitos', ['requisitos']], 'personal' => ['desistimiento', ['desistimiento']],
    'inventario' => [null, ['inventario', 'ubicacion', 'caracteristicas', 'desactualizado']], 'servicio' => [null, ['demora', 'seguimiento']], 'propietario' => [null, ['inventario']],
  ];

  // ======================================================================
  //  Reglas (sin base de datos; tests/ResultadoBusquedaTest.php)
  // ======================================================================

  /** Código de una causa a partir del motivo escrito y de la causa ya calculada. null = no es una causa de pérdida. */
  public static function codigo(?string $motivo, ?string $causa, ?string $subcausa = null): ?string
  {
    if (trim((string) $motivo) !== '') {
      $m = MotivosCatalogo::codigoMotivo((string) $motivo);
      if (array_key_exists($m, self::DE_MOTIVO)) return self::DE_MOTIVO[$m];
    }
    if (in_array((string) $causa, self::SIN_CODIGO, true)) return null;
    return self::DE_CAUSA[$causa . ':' . $subcausa] ?? self::DE_CAUSA[(string) $causa] ?? 'pendiente';
  }

  /** Lo que confirmó el cliente en la encuesta de ese cierre: [código|null, familia, coincide|null, fecha|null] o null si no respondió. */
  public static function confirmacion(?array $encuesta, ?string $principal, int $ahora): ?array
  {
    if ($encuesta === null || CalidadAtencion::estado($encuesta, $ahora) !== 'respondida') return null;
    $familia = CalidadAtencion::respuestas(CalidadAtencion::decodificar($encuesta['respuesta'] ?? ''))['motivo'] ?? null;
    if (!isset(self::DEL_CLIENTE[$familia])) return null;
    [$claro, $equivalen] = self::DEL_CLIENTE[$familia];
    // «La ubicación o las características» o «La atención o el seguimiento» juntan varias causas: solo confirman la que ya estaba.
    $coincide = $principal === null || $principal === 'pendiente' ? null : in_array($principal, $equivalen, true);
    $cuando = (int) ($encuesta['respondida_en'] ?? 0);
    return ['codigo' => $claro ?? ($coincide ? $principal : null), 'motivo' => $familia, 'coincide' => $coincide, 'fecha' => $cuando > 0 ? DemandaArriendo::iso($cuando) : null];
  }

  /**
   * Lo que se agrega al cierre de una tarea, sin tocar lo que ya traía.
   * @param array $cierre filas[].cierre
   * @param array|null $evento ControlCierres::eventos de ese cierre (null si no dejó fila)
   */
  public static function cierre(array $cierre, int $tarea, ?array $evento, ?array $encuesta, int $ahora): array
  {
    $tipo = $cierre['tipo_causa'] ?? 'desconocida';
    $fila = $evento['fila'] ?? null;
    $r = (string) ($fila['resultado'] ?? '');
    $d = $cierre['causa_declarada'] ?? null;
    $i = $cierre['causa_inferida'] ?? null;
    $principal = $d !== null ? self::codigo($d['motivo'] ?? null, $d['causa'] ?? null, $d['subcausa'] ?? null) : ($tipo === 'inferida' ? null : 'pendiente');
    if ($i !== null) $cierre['causa_inferida']['codigo_principal'] = self::codigo(null, $i['causa'] ?? null, $i['subcausa'] ?? null);
    // Con quién cerró dice qué pasó; es la causa principal solo si no se sabe el porqué.
    $por = ['R02' => 'directa', 'R03' => 'competencia'][$r] ?? null;
    if ($por !== null && $principal === 'pendiente') $principal = $por;
    $silencio = $r === 'R06' || ($d !== null && ($d['causa'] ?? '') === 'sin_respuesta');
    if (in_array($r, ['R01', 'A01', 'A02'], true) || $silencio) $principal = null;
    $c = self::confirmacion($encuesta, $principal, $ahora);
    $motivo = trim((string) ($d['motivo'] ?? $cierre['motivo'] ?? ''));
    return $cierre + [
      'id_cierre' => $evento['id'] ?? 'cierre:tarea-' . $tarea,
      'codigo_principal' => $principal,
      'motivo_codigo' => $motivo !== '' ? MotivosCatalogo::codigoMotivo($motivo) : null,
      'causas_secundarias' => array_values(array_unique(array_filter([$por !== $principal ? $por : null, trim((string) ($fila['motivo_secundario'] ?? '')) !== '' && ($s = self::codigo((string) $fila['motivo_secundario'], null)) !== $principal && $s !== 'pendiente' ? $s : null]))),
      'causa_dicha_por' => $fila !== null && (string) $fila['motivo_fuente'] !== '' ? (string) $fila['motivo_fuente'] : null,
      'causa_confirmada_cliente' => $c['codigo'] ?? null,
      'fecha_confirmacion' => ($c['codigo'] ?? null) !== null ? $c['fecha'] : null,
      'respuesta_cliente' => $c !== null ? ['motivo' => $c['motivo'], 'coincide' => $c['coincide'], 'fecha' => $c['fecha']] : null,
      'sin_respuesta' => $silencio ? true : ($tipo === 'inferida' && ($i['causa'] ?? '') === 'sin_respuesta' ? null : false),
    ];
  }

  /**
   * El resultado de la búsqueda completa.
   * @param array $tareas Las tareas de la búsqueda, de la primera a la última: [_ID, estado, estado_comercial, motivo_cierre, fecha_cierre, fecha_retomar]
   * @param array $eventos [_ID => ControlCierres::eventos de tipo cierre, en orden]
   * @param array|null $negocio ['ts' => unix|null] si hay contrato entregado o venta registrada de alguna de sus tareas
   */
  public static function resultado(array $tareas, array $eventos, ?array $negocio, int $ahora): array
  {
    $t = end($tareas);
    $id = (int) $t['_ID'];
    $estado = trim((string) $t['estado_comercial']);
    $cierres = $eventos[$id] ?? [];
    $ultimo = $cierres ? end($cierres) : null;
    $iso = fn($ts) => $ts !== null && (int) $ts > 0 ? DemandaArriendo::iso((int) $ts) : null;
    $out = ['estado' => 'abierta', 'fecha_corte' => $iso($ahora), 'fecha_resultado' => null, 'id_cierre' => null, 'id_tarea' => $id, 'negocio_vinculado' => $negocio !== null, 'id_negocio' => $negocio['id'] ?? null, 'fecha_ejecucion' => $iso($negocio['ts'] ?? null), 'reabierta' => false, 'recuperable' => null, 'proxima_gestion' => null];
    $ganada = null;
    // Que la tarea diga Vendido no prueba una venta nuestra: hace falta la venta registrada (VentasConciliadas).
    foreach ($tareas as $x) if (in_array(trim((string) $x['estado_comercial']), ['Entregado', 'Vendido'], true) && empty($x['_sin_venta'])) $ganada = $x;
    // Un negocio vinculado prevalece sobre una pérdida, aunque la tarea diga otra cosa.
    if ($negocio !== null || $ganada !== null) {
      $g = $ganada !== null ? (int) $ganada['_ID'] : $id;
      $e = !empty($eventos[$g]) ? end($eventos[$g]) : null;
      return ['estado' => 'negocio', 'fecha_resultado' => $iso($negocio['ts'] ?? ($e['fila']['fecha'] ?? $ganada['fecha_cierre'] ?? null)), 'id_cierre' => $ganada !== null ? $e['id'] ?? 'cierre:tarea-' . $g : null, 'id_tarea' => $g] + $out;
    }
    if (!DemandaArriendo::estaCerrada((string) ($t['estado'] ?? ''), $estado)) {
      $pausa = in_array($estado, MotivosCatalogo::POSTERGADOS, true);
      return ['estado' => $pausa ? 'postergada' : 'abierta', 'reabierta' => $ultimo !== null, 'proxima_gestion' => $pausa ? $iso($t['fecha_retomar'] ?? null) : null] + $out;
    }
    $motivo = trim((string) ($t['motivo_cierre'] ?? ''));
    $fila = $ultimo['fila'] ?? ['resultado' => ['Duplicado' => 'A01', 'Trasladado' => 'A02'][$estado] ?? '', 'motivo' => $motivo, 'motivo_codigo' => MotivosCatalogo::codigoMotivo($motivo), 'fecha' => $t['fecha_cierre'] ?? null, 'no_contactar' => 0];
    $r = ControlCierres::resultadoBusqueda($fila + ['sin_venta' => $t['_sin_venta'] ?? null], $estado);
    return ['estado' => ['silencio' => 'sin_respuesta', 'exito' => 'negocio', 'aparte' => $estado === 'Duplicado' ? 'excluida' : 'por_aclarar'][$r] ?? $r, 'fecha_resultado' => $iso($fila['fecha'] ?? null), 'id_cierre' => $ultimo['id'] ?? 'cierre:tarea-' . $id,
      'recuperable' => (int) ($fila['no_contactar'] ?? 0) === 1 ? false : null] + $out;
  }

  // ======================================================================
  //  Carga
  // ======================================================================

  /** Agrega resultado_busqueda y los campos del cierre a las filas del detalle. $busquedas: DemandaArriendo::busquedas. */
  public static function aplicar(mysqli $db, array $filas, array $busquedas, string $tema, int $ahora): array
  {
    if (!$filas) return $filas;
    $cadenas = [];
    foreach ($busquedas as $id => $b) $cadenas[(int) $b['origen']][] = (int) $id;
    $origenes = array_unique(array_map(fn($f) => (int) $f['id_busqueda'], $filas));
    $ids = array_column($filas, 'id');
    foreach ($origenes as $o) $ids = array_merge($ids, $cadenas[$o] ?? [$o]);
    $ids = array_values(array_unique(array_map('intval', $ids)));

    $p = DB_PREFIX;
    $t = "{$p}jet_cct_tickets";
    $cols = array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$t}`"), 'Field');
    $opc = fn($c) => in_array($c, $cols, true) ? "`{$c}`" : "NULL AS `{$c}`";
    $hayFilas = CalidadAtencion::existe($db, "{$p}scm_task_closures");
    $hayContratos = $tema !== 'Venta' && CalidadAtencion::existe($db, "{$p}jet_cct_contratos_arrendamiento");
    $hayVentas = $tema === 'Venta' && CalidadAtencion::existe($db, "{$p}jet_cct_inmuebles_vendidos");
    $tareas = $cerradas = $negocios = [];
    foreach (array_chunk($ids, 1000) as $lote) {
      $en = implode(',', $lote);
      $txt = "'" . implode("','", $lote) . "'";
      foreach (CalidadAtencion::q($db, "SELECT _ID, fecha, cct_created, estado, estado_comercial, {$opc('motivo_cierre')}, {$opc('fecha_cierre')}, {$opc('fecha_retomar')} FROM `{$t}` WHERE _ID IN ({$en})") as $r) {
        $r['_ts'] = DemandaArriendo::ts($r['fecha']) ?? DemandaArriendo::ts($r['cct_created']) ?? 0;
        $tareas[(int) $r['_ID']] = $r;
      }
      if ($hayFilas) foreach (CalidadAtencion::q($db, "SELECT * FROM `{$p}scm_task_closures` WHERE id_tarea IN ({$en}) AND accion IN ('cierre', 'postergacion') ORDER BY fecha, id") as $r) $cerradas[] = $r;
      if ($hayContratos) {
        $sin = "'" . implode("','", OfertaCobertura::CONTRATO_SIN_EFECTO) . "'";
        foreach (CalidadAtencion::q($db, "SELECT CAST(id_ticket_cliente AS UNSIGNED) AS id, MIN(fecha_entrega + 0) AS ts, MIN(_ID) AS negocio FROM `{$p}jet_cct_contratos_arrendamiento` WHERE TRIM(id_ticket_cliente) IN ({$txt}) AND fecha_entrega + 0 > 0 AND LOWER(TRIM(COALESCE(estado, ''))) NOT IN ({$sin}) GROUP BY 1") as $r) $negocios[(int) $r['id']] = ['ts' => (int) $r['ts'], 'id' => 'contrato:' . (int) $r['negocio']];
      }
      if ($hayVentas) foreach (CalidadAtencion::q($db, "SELECT CAST(id__ticket AS UNSIGNED) AS id, MAX(fecha + 0) AS ts, MAX(_ID) AS negocio FROM `{$p}jet_cct_inmuebles_vendidos` WHERE TRIM(id__ticket) IN ({$txt}) GROUP BY 1") as $r) $negocios[(int) $r['id']] = ['ts' => (int) $r['ts'], 'id' => 'venta:' . (int) $r['negocio']];
    }
    if ($hayVentas) foreach (VentasConciliadas::tareasSinVenta($db, array_keys(array_filter($tareas, fn($r) => trim((string) $r['estado_comercial']) === 'Vendido'))) as $id => $clase) $tareas[$id]['_sin_venta'] = $clase;
    $encuestas = CalidadAtencion::emparejar($cerradas, CalidadAtencion::encuestasDeTareas($db, array_column($cerradas, 'id_tarea')));
    $eventos = [];
    foreach (ControlCierres::eventos($cerradas, [], null) as $e) if ($e['fila']['accion'] === 'cierre') $eventos[(int) $e['fila']['id_tarea']][] = $e;

    $resultados = [];
    foreach ($origenes as $o) {
      $suyas = array_values(array_filter(array_map(fn($i) => $tareas[$i] ?? null, $cadenas[$o] ?? [$o])));
      if (!$suyas) continue;
      usort($suyas, fn($a, $b) => [$a['_ts'], (int) $a['_ID']] <=> [$b['_ts'], (int) $b['_ID']]);
      $negocio = null;
      foreach ($suyas as $x) $negocio = $negocios[(int) $x['_ID']] ?? $negocio;
      $resultados[$o] = self::resultado($suyas, $eventos, $negocio, $ahora);
    }
    foreach ($filas as &$f) {
      $res = $resultados[(int) $f['id_busqueda']] ?? null;
      // El vínculo por el estudio (tarea → estudio → contrato) ya lo trae la fila.
      if ($res !== null && $res['estado'] !== 'negocio' && (!empty($f['controles']['entrega_vinculada']) || !empty($f['controles']['venta_registrada']))) {
        $res = ['estado' => 'negocio', 'negocio_vinculado' => true, 'fecha_resultado' => $f['hitos']['entrega'] ?? null, 'proxima_gestion' => null, 'recuperable' => null] + $res;
        $resultados[(int) $f['id_busqueda']] = $res;
      }
      if ($res !== null && $res['estado'] === 'abierta' && $res['id_tarea'] === (int) $f['id']) $resultados[(int) $f['id_busqueda']]['proxima_gestion'] = $f['proxima_accion']['fecha_compromiso'] ?? null;
      if ($f['cierre'] !== null) {
        $e = !empty($eventos[(int) $f['id']]) ? end($eventos[(int) $f['id']]) : null;
        $f['cierre'] = self::cierre($f['cierre'], (int) $f['id'], $e, $e !== null ? $encuestas[(int) $e['fila']['id']] ?? null : null, $ahora);
      }
    }
    unset($f);
    foreach ($filas as &$f) $f['resultado_busqueda'] = $resultados[(int) $f['id_busqueda']] ?? null;
    unset($f);
    return $filas;
  }

  /** Desde cuándo se puede confiar en cada campo. null = todavía no hay ninguno. */
  public static function fiabilidad(mysqli $db, string $tema): array
  {
    $p = DB_PREFIX;
    $temas = "'" . implode("','", array_filter(MotivosCatalogo::TEMAS_COMERCIALES, fn($x) => ControlCierres::linea($x) === ($tema === 'Venta' ? 'venta' : 'arriendo'))) . "'";
    $min = function (string $tabla, string $campo, string $donde) use ($db, $p) {
      if (!CalidadAtencion::existe($db, $p . $tabla) || !in_array($campo, array_column(CalidadAtencion::q($db, "SHOW COLUMNS FROM `{$p}{$tabla}`"), 'Field'), true)) return null;
      $v = CalidadAtencion::q($db, "SELECT MIN({$campo} + 0) AS f FROM `{$p}{$tabla}` WHERE {$campo} + 0 > 0 AND {$donde}")[0]['f'] ?? null;
      return $v !== null ? DemandaArriendo::iso((int) $v) : null;
    };
    return ['codigo_principal' => $min('jet_cct_tickets', 'fecha_cierre', "tema_ayuda IN ({$temas})"), 'causa_dicha_por' => $min('scm_task_closures', 'fecha', "tema IN ({$temas}) AND motivo_fuente <> ''"),
      'causa_confirmada_cliente' => $tema === 'Venta' ? null : $min('scm_surveys', 'respondida_en', "panel = 'comercial' AND momento = 'cierre' AND estado = 'respondida'")];
  }
}
