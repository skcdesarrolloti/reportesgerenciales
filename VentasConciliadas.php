<?php
// VentasConciliadas.php - De quién fue cada venta: nuestra, de otro o por confirmar (SKC 2.2.3). Solo lectura.
//
// Una venta es nuestra si está en jet_cct_inmuebles_vendidos (lo que cuentan las metas); está confirmada si además tiene su
// soporte. Que una tarea o un inmueble digan Vendido no lo prueba. Las respuestas las guarda el panel comercial en
// wp_scm_sale_reviews (src/Commercial/Sales/SaleReviews.php): las mismas claves y las mismas reglas van en los dos.
//   v{_ID}     venta registrada        t{tarea}   tarea Vendido sin venta        i{código}  inmueble Vendido sin venta

require_once __DIR__ . '/CalidadAtencion.php';

class VentasConciliadas
{
  const REVISIONES = 'scm_sale_reviews';
  const VENDEDORES = ['propietario', 'otra', 'desconocido'];
  const MISMO_FINAL = 30 * 86400;

  /** [clave => fila], o [] si el panel todavía no tiene la lista. */
  public static function revisiones(mysqli $db): array
  {
    $t = DB_PREFIX . self::REVISIONES;
    return CalidadAtencion::existe($db, $t) ? array_column(CalidadAtencion::q($db, "SELECT clave, clase, codigo, id_tarea, id_venta, vendedor, soporte, fecha FROM `{$t}`"), null, 'clave') : [];
  }

  /** Quién vendió según el motivo de la despublicación; '' si dice que fuimos nosotros o no se sabe. */
  public static function vendedor(string $motivo): string
  {
    $s = strtr(mb_strtolower($motivo, 'UTF-8'), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
    if (strpos($s, 'nosotros') !== false) return '';
    if (strpos($s, 'direct') !== false) return 'propietario';
    return preg_match('/otr[oa] (inmobiliari|agencia)/', $s) ? 'otra' : '';
  }

  /** Lo que se sabe de una venta registrada. */
  public static function deVenta(int $venta, array $revisiones): array
  {
    $r = $revisiones['v' . $venta] ?? null;
    $soporte = trim((string) ($r['soporte'] ?? '')) !== '';
    return ['intermediacion' => 'propia', 'confirmada' => $soporte, 'pendiente' => $soporte ? null : 'sin_soporte'];
  }

  /** De quién fue lo que dice Vendido sin venta registrada: externa, no_vendido, anulada o pendiente. */
  public static function sinVenta(?array $revision, string $motivo = ''): array
  {
    $clase = (string) ($revision['clase'] ?? '');
    if (in_array($clase, ['externa', 'no_vendido', 'anulada'], true)) return ['clase' => $clase, 'vendedor' => (string) $revision['vendedor'] ?: null];
    $v = $revision === null ? self::vendedor($motivo) : '';
    return $v !== '' ? ['clase' => 'externa', 'vendedor' => $v] : ['clase' => 'pendiente', 'vendedor' => null];
  }

  /**
   * La publicación que terminó con esa venta: la última que empezó o terminó antes de esa fecha. Volver a publicar sin haberlo
   * retirado es la misma; volver después de un retiro es otra, y no se le suman los días de la anterior.
   * @param array $intervalos OfertaCobertura::intervalos, en orden @param array $eventos CaptacionesEventos::deInmueble
   */
  public static function publicacion(array $intervalos, array $eventos, int $fecha): array
  {
    $i = null;
    $vendido = fn($x) => stripos((string) ($x['motivo_fin'] ?? ''), 'vendid') === 0;
    foreach ($intervalos as $x) {
      if (($x['inicio'] ?? $x['fin'] ?? PHP_INT_MAX) > $fecha + 2 * 86400) continue;
      // Marcado Vendido otra vez a los pocos días, sin volver a publicarlo: es el mismo final, no una publicación sin inicio.
      if ($i !== null && $x['inicio'] === null && $vendido($x) && $vendido($i) && $i['fin'] !== null && $x['fin'] - $i['fin'] <= self::MISMO_FINAL) continue;
      $i = $x;
    }
    $nada = ['estado' => 'por_confirmar', 'motivo' => 'sin_publicacion', 'id_ciclo' => null, 'id_publicacion' => null, 'inicio' => null, 'fin' => null, 'motivo_fin' => null, 'dias_publicado' => null];
    if ($i === null) return $nada;
    $p = null;
    // La ficha y el historial anotan la misma publicación con horas distintas: vale el evento más cercano de ese día.
    foreach ($eventos as $e) {
      if ($i['inicio'] === null || $e['ts'] === null || !in_array($e['tipo'], ['publicada', 'reactivada'], true) || abs($e['ts'] - $i['inicio']) > 86400) continue;
      if ($p === null || abs($e['ts'] - $i['inicio']) < abs($p['ts'] - $i['inicio'])) $p = $e;
    }
    $fin = $i['fin'] ?? null;
    $motivo = $i['inicio'] === null ? 'inicio_desconocido' : ($fin !== null && !$vendido($i) ? 'se_retiro_por_otro_motivo' : null);
    return ['estado' => $motivo === null ? 'vinculada' : 'por_confirmar', 'motivo' => $motivo, 'id_ciclo' => $p['id_ciclo'] ?? null, 'id_publicacion' => $p['id_evento'] ?? null,
      'inicio' => $i['inicio'] !== null ? DemandaArriendo::iso($i['inicio']) : null, 'fin' => $fin !== null ? DemandaArriendo::iso($fin) : null, 'motivo_fin' => $i['motivo_fin'],
      'dias_publicado' => $i['inicio'] !== null ? max(0, intdiv(($fin ?? $fecha) - $i['inicio'], 86400)) : null];
  }

  /** Lo que no cuadra con que sea una venta. No reclasifica: solo avisa para que Comercial lo revise. */
  public static function conflictos(array $c): array
  {
    $out = [];
    if (DemandaArriendo::clave((string) ($c['modalidad'] ?? '')) === 'arriendo') $out[] = 'la_ficha_es_solo_de_arriendo';
    if (preg_match('/arr[ie]+nd|alquil/iu', (string) ($c['texto'] ?? ''))) $out[] = 'el_motivo_habla_de_arriendo';
    return $out;
  }

  /** Por qué sigue pendiente; null si ya se sabe de quién fue. */
  public static function motivoPendiente(array $c): ?string
  {
    if ($c['clase'] !== 'pendiente') return null;
    if ($c['id_tarea'] !== null) return 'tarea_vendida_sin_venta_ni_soporte';
    return stripos((string) ($c['texto'] ?? ''), 'nosotros') !== false ? 'dice_que_la_vendimos_y_no_esta_registrada' : 'no_dice_quien_la_vendio';
  }

  /**
   * Tareas de venta y inmuebles que dicen Vendido sin una venta registrada, y las ventas anuladas, en ese período.
   * @return array [{id_caso, clase, vendedor, razon, fecha_ts, fecha_rige, id_tarea, codigo, id_empleado, modalidad, texto}]
   */
  public static function casos(mysqli $db, int $ini, int $fin): array
  {
    $p = DB_PREFIX;
    $q = fn(string $sql) => CalidadAtencion::q($db, $sql);
    $rev = self::revisiones($db);
    $tv = "{$p}jet_cct_inmuebles_vendidos";
    if (!CalidadAtencion::existe($db, $tv)) return [];
    $conTarea = $conCodigo = [];
    foreach ($q("SELECT TRIM(COALESCE(id__ticket, '')) AS t, TRIM(CAST(id_inmueble AS CHAR)) AS c FROM `{$tv}`") as $v) { if ((int) $v['t'] > 0) $conTarea[(int) $v['t']] = true; $conCodigo[$v['c']] = true; }
    $out = $visto = [];
    $modalidad = array_column($q("SELECT TRIM(CAST(codigo AS CHAR)) AS c, MAX(TRIM(COALESCE(tipo_negocio, ''))) AS m FROM `{$p}jet_cct_inmuebles` WHERE TRIM(estado) IN ('Vendido', 'Vendida') GROUP BY 1"), 'm', 'c');
    $cols = array_column($q("SHOW COLUMNS FROM `{$p}jet_cct_tickets`"), 'Field');
    $cierre = in_array('fecha_cierre', $cols, true) ? 'COALESCE(fecha_cierre, 0) + 0' : '0';
    foreach ($q("SELECT _ID, id_inmueble, TRIM(CAST(id_empleado AS CHAR)) AS id_empleado, {$cierre} AS cierre, COALESCE(fecha_actualizacion, 0) + 0 AS act FROM `{$p}jet_cct_tickets` WHERE tema_ayuda IN ('Venta', 'Arriendo o venta', 'Arriendo y venta') AND TRIM(estado_comercial) = 'Vendido'") as $t) {
      if (isset($conTarea[(int) $t['_ID']])) continue;
      $codigo = trim((string) $t['id_inmueble'], " \t\n\r\0\x0B\"[]");
      if ($codigo !== '') $visto[$codigo] = true;
      $out[] = ['id_caso' => 't' . $t['_ID'], 'razon' => 'tarea_vendida_sin_venta_registrada', 'fecha_ts' => (int) $t['cierre'] ?: (int) $t['act'], 'fecha_rige' => (int) $t['cierre'] > 0 ? 'cierre_de_la_tarea' : 'ultima_actualizacion_de_la_tarea', 'modalidad' => $modalidad[$codigo] ?? null, 'texto' => '', 'id_tarea' => (int) $t['_ID'], 'codigo' => $codigo, 'id_empleado' => $t['id_empleado']] + self::sinVenta($rev['t' . $t['_ID']] ?? null);
    }
    if (CalidadAtencion::existe($db, "{$p}jet_cct_despublicaciones")) {
      $ultima = [];
      foreach ($q("SELECT TRIM(CAST(d.id_inmueble AS CHAR)) AS codigo, d.fecha + 0 AS fecha, d.observacion_despublicacion AS motivo, TRIM(COALESCE(d.id_empleado_dueno, d.id_empleado, '')) AS id_empleado, i.estado
        FROM `{$p}jet_cct_despublicaciones` d JOIN `{$p}jet_cct_inmuebles` i ON TRIM(CAST(i.codigo AS CHAR)) = TRIM(CAST(d.id_inmueble AS CHAR)) WHERE d.estado = 'Vendido' AND TRIM(i.estado) IN ('Vendido', 'Vendida') ORDER BY d.fecha") as $d) $ultima[$d['codigo']] = $d;
      foreach ($ultima as $codigo => $d) {
        if (isset($visto[$codigo]) || isset($conCodigo[$codigo])) continue;
        $out[] = ['id_caso' => 'i' . $codigo, 'razon' => 'inmueble_vendido_sin_venta_registrada', 'fecha_ts' => (int) $d['fecha'], 'fecha_rige' => 'despublicacion', 'modalidad' => $modalidad[$codigo] ?? null, 'texto' => (string) $d['motivo'], 'id_tarea' => null, 'codigo' => (string) $codigo, 'id_empleado' => $d['id_empleado']] + self::sinVenta($rev['i' . $codigo] ?? null, (string) $d['motivo']);
      }
    }
    $out = array_values(array_filter($out, fn($x) => $x['fecha_ts'] >= $ini && $x['fecha_ts'] <= $fin));
    usort($out, fn($a, $b) => [$a['fecha_ts'], $a['id_caso']] <=> [$b['fecha_ts'], $b['id_caso']]);
    return $out;
  }

  /** Cuántas hay de cada clase. Las ventas válidas son las propias: confirmadas más por confirmar. */
  public static function resumen(array $ventas, array $casos): array
  {
    $n = fn(string $clase) => count(array_filter($casos, fn($c) => $c['clase'] === $clase));
    $ok = count(array_filter($ventas, fn($v) => $v['confirmada'] ?? false));
    $con = count(array_filter($ventas, fn($v) => ($v['atribucion']['origen']['codigo'] ?? null) !== null));
    $valor = fn(array $filas) => array_sum(array_map(fn($v) => (int) ($v['precio_venta'] ?? 0), $filas));
    return ['propias' => count($ventas), 'propias_confirmadas' => $ok, 'propias_por_confirmar' => count($ventas) - $ok, 'valor_propias' => $valor($ventas), 'con_origen' => $con, 'sin_origen' => count($ventas) - $con,
      'valor_con_origen' => $valor(array_filter($ventas, fn($v) => ($v['atribucion']['origen']['codigo'] ?? null) !== null)), 'externas' => $n('externa'), 'pendientes' => $n('pendiente'), 'no_vendidas' => $n('no_vendido'), 'anuladas' => $n('anulada')];
  }

  /** Tareas con estado Vendido que no tienen venta registrada: [_ID => clase]. */
  public static function tareasSinVenta(mysqli $db, array $ids): array
  {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $tv = DB_PREFIX . 'jet_cct_inmuebles_vendidos';
    if (!$ids || !CalidadAtencion::existe($db, $tv)) return [];
    $con = [];
    foreach (array_chunk($ids, 1000) as $lote) foreach (CalidadAtencion::q($db, "SELECT TRIM(id__ticket) AS t FROM `{$tv}` WHERE TRIM(id__ticket) IN ('" . implode("','", $lote) . "')") as $r) $con[(int) $r['t']] = true;
    $rev = self::revisiones($db);
    $out = [];
    foreach ($ids as $id) if (!isset($con[$id])) $out[$id] = self::sinVenta($rev['t' . $id] ?? null)['clase'];
    return $out;
  }
}
