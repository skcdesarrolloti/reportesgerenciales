<?php
// ReferidosVerificados.php - Qué aliado recomendó cada caso que llegó por referido. Lo usa reportes/mercadeo/origenes.
//
// El medio «Referido» no dice quién recomendó. Eso lo anota el panel comercial en wp_scm_task_referrals
// (src/Commercial/Medios/TaskReferrals.php) con su soporte, y lo verifica otra persona: solo se agregan filas y vale la última
// de cada tarea. Aquí no se deduce nada por nombre, teléfono, barrio ni por quién invitó a quién al Club PPH. Un cambio de
// columnas, de estados o de la numeración de papeles (1 a 18, la de 5.2 en Gestión Financiera) va en los dos proyectos.

require_once __DIR__ . '/DemandaArriendo.php';

class ReferidosVerificados
{
  const TABLA = 'scm_task_referrals';
  const ORIGEN = 'referido';
  const ESTADOS = ['verificado', 'por_verificar', 'en_conflicto', 'sin_evidencia'];
  const DEL_PANEL = ['verificado' => 'verificado', 'registrado' => 'por_verificar', 'conflicto' => 'en_conflicto'];
  const RESULTADO = ['Captacion' => 'captadas', 'Venta' => 'vendidas', 'Arriendo' => 'entregadas'];
  const LIMITE = 500;

  /**
   * Una fila por caso con origen Referido. $casos: los de MediosOrigen con 'caso', 'tareas', 'inmueble' y 'fecha'. Si una
   * tarea trajo varios inmuebles es un solo caso; su resultado cuenta si alguno lo tuvo. $marcas: [id_ticket => última fila].
   * Dos tareas del mismo caso con aliados distintos quedan en conflicto: no se elige uno.
   */
  public static function filas(array $casos, array $marcas, string $tema): array
  {
    $clave = self::RESULTADO[$tema];
    $out = [];
    foreach ($casos as $x) {
      if (($x['origen']['codigo'] ?? null) !== self::ORIGEN) continue;
      $id = (int) $x['caso'];
      $logro = (bool) ($x['resultados'][$clave] ?? false);
      if (isset($out[$id])) {
        // El inmueble que dio el resultado manda sobre el que no.
        if ($logro && !$out[$id]['resultado']) $out[$id]['inmueble'] = $x['inmueble'];
        $out[$id]['resultado'] = $out[$id]['resultado'] || $logro;
        $out[$id]['unidades']++;
        $out[$id]['unidades_con_resultado'] += $logro ? 1 : 0;
        continue;
      }
      $suyas = array_values(array_filter(array_map(fn($t) => $marcas[(int) $t] ?? null, $x['tareas']), fn($m) => $m !== null && isset(self::DEL_PANEL[$m['estado']])));
      $m = null;
      foreach ($suyas as $s) if ($m === null || (int) $s['id'] > (int) $m['id']) $m = $s;
      $estado = $m === null ? 'sin_evidencia' : (count(array_unique(array_map(fn($s) => (int) $s['id_pph'], $suyas))) > 1 ? 'en_conflicto' : self::DEL_PANEL[$m['estado']]);
      if ($estado === 'verificado' && ((int) $m['id_pph'] < 1 || (int) $m['actor'] < 1 || (int) $m['actor'] > 18)) $estado = 'en_conflicto';
      $out[$id] = ['caso' => $id, 'mes' => $x['mes'], 'tareas' => array_map('intval', $x['tareas']), 'inmueble' => $x['inmueble'], 'operacion' => strtolower($tema), 'resultado' => $logro, 'unidades' => 1, 'unidades_con_resultado' => $logro ? 1 : 0,
        'estado' => $estado, 'aliado' => $m !== null ? (int) $m['id_pph'] : null, 'actor' => $m !== null ? (int) $m['actor'] : null,
        'recomendado' => $m['recomendado'] ?? null, 'soporte' => $m['soporte'] ?? null, 'revisado' => $m !== null ? DemandaArriendo::iso((int) $m['fecha']) : null, 'recaptacion' => $x['recaptacion'] ?? null];
    }
    ksort($out);
    return array_values($out);
  }

  /** Lo que lee Gestión Financiera (5.9). null si nadie ha revisado un caso del período: no es lo mismo que cero. */
  public static function verificados(array $filas): ?array
  {
    if (!array_filter($filas, fn($f) => $f['estado'] !== 'sin_evidencia')) return null;
    return array_values(array_map(fn($f) => ['caso' => $f['caso'], 'aliado' => $f['aliado'], 'actor' => $f['actor'], 'inmueble' => $f['inmueble'], 'resultado' => $f['resultado'], 'estado' => 'verificado'],
      array_filter($filas, fn($f) => $f['estado'] === 'verificado')));
  }

  /** Cuadre: los cuatro estados suman los casos y los resultados. */
  public static function conciliacion(array $filas): array
  {
    $cero = ['casos' => 0, 'con_resultado' => 0, 'unidades' => 0, 'unidades_con_resultado' => 0];
    $total = $cero;
    $por = array_fill_keys(self::ESTADOS, $cero);
    $meses = $aliados = [];
    foreach ($filas as $f) {
      foreach (['casos' => 1, 'con_resultado' => $f['resultado'] ? 1 : 0, 'unidades' => $f['unidades'], 'unidades_con_resultado' => $f['unidades_con_resultado']] as $k => $n) {
        $total[$k] += $n;
        $por[$f['estado']][$k] += $n;
      }
      $meses[$f['mes']] = $meses[$f['mes']] ?? ['mes' => $f['mes'], 'con_resultado' => 0, 'verificados' => 0];
      if ($f['resultado']) {
        $meses[$f['mes']]['con_resultado']++;
        if ($f['estado'] === 'verificado') $meses[$f['mes']]['verificados']++;
      }
      if ($f['estado'] === 'verificado') $aliados[$f['aliado']] = ($aliados[$f['aliado']] ?? 0) + 1;
    }
    ksort($meses);
    return ['total' => $total, 'por_estado' => $por, 'por_mes' => array_values($meses), 'aliados' => count($aliados), 'aliados_que_repiten' => count(array_filter($aliados, fn($n) => $n > 1)),
      // Sin resultados no hay porcentaje.
      'verificados_pct' => $total['con_resultado'] > 0 ? round(100 * $por['verificado']['con_resultado'] / $total['con_resultado'], 1) : null];
  }

  /** Última fila de cada tarea: [id_ticket => fila]. */
  public static function marcas(mysqli $db, array $ids): array
  {
    $t = DB_PREFIX . self::TABLA;
    if ($db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'")->num_rows === 0) return [];
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_filter(array_map('intval', $ids)))), 1000) as $lote) {
      $r = $db->query("SELECT id, id_ticket, id_pph, actor, recomendado, soporte, estado, fecha FROM `{$t}` WHERE id_ticket IN (" . implode(',', $lote) . ') ORDER BY id');
      while ($f = $r->fetch_assoc()) $out[(int) $f['id_ticket']] = $f;
    }
    return $out;
  }

  /** Lo que agrega a la respuesta de reportes/mercadeo/origenes. */
  public static function bloque(mysqli $db, array $casos, string $tema, bool $detalle, int $pagina, int $limite): array
  {
    $ref = array_filter($casos, fn($x) => ($x['origen']['codigo'] ?? null) === self::ORIGEN);
    $filas = self::filas($ref, $ref ? self::marcas($db, array_merge([], ...array_values(array_column($ref, 'tareas')))) : [], $tema);
    $out = ['referidos_conciliacion' => self::conciliacion($filas)];
    $v = self::verificados($filas);
    if ($v !== null) $out['referidos_verificados'] = $v;
    if ($detalle) $out['referidos_detalle'] = ['total' => count($filas), 'pagina' => $pagina, 'limite' => $limite, 'filas' => self::conLlamada($db, array_slice($filas, ($pagina - 1) * $limite, $limite))];
    return $out;
  }

  /** La llamada de la primera tarea, para poder ir al registro. */
  private static function conLlamada(mysqli $db, array $filas): array
  {
    if (!$filas) return [];
    $llamada = [];
    $r = $db->query('SELECT _ID, id_llamada FROM ' . DB_PREFIX . 'jet_cct_tickets WHERE _ID IN (' . implode(',', array_map(fn($f) => $f['tareas'][0] ?? $f['caso'], $filas)) . ')');
    while ($f = $r->fetch_assoc()) $llamada[(int) $f['_ID']] = (int) trim((string) $f['id_llamada']) ?: null;
    return array_map(fn($f) => $f + ['llamada' => $llamada[$f['tareas'][0] ?? $f['caso']] ?? null], $filas);
  }
}
