<?php
/**
 * Completa el barrio de los contratos de arrendamiento que lo tienen vacio, con el barrio de su inmueble.
 *
 * El contrato guarda el barrio a mano (jet_cct_contratos_arrendamiento.barrio) y en dic. 2026 habia
 * 120 contratos sin barrio (71 de los recibidos en 2024): salen «Sin dato» en Desocupaciones, Colocaciones
 * y Ocupaciones vs desocupaciones. Su inmueble casi siempre lo tiene. El inmueble se busca igual que en el
 * resto de reportes: primero por id_inmueble_data (= _ID del inmueble) y si no, por id_inmueble (= codigo).
 *
 *   desde inmueble   el contrato no tiene barrio y su inmueble si: se propone el del inmueble
 *   manual           ni el contrato ni el inmueble tienen barrio: hay que ponerlo a mano (sale en el CSV)
 * Los contratos que ya tienen barrio no se tocan.
 *
 * Uso (desde la linea de comandos, en el servidor):
 *   php CorregirBarrioContratos.php             revisa y escribe un CSV, no cambia nada
 *   php CorregirBarrioContratos.php --aplicar   completa los «desde inmueble»
 *
 * Al aplicar escribe jet_cct_contratos_arrendamiento.barrio solo si sigue vacio.
 */
class CorregirBarrioContratos
{
  /**
   * @return array{tipo:string, propuesta:string}
   */
  public static function clasificar(?string $barrioContrato, ?string $barrioPorData, ?string $barrioPorCodigo): array
  {
    if (self::limpio($barrioContrato) !== '') return ['tipo' => 'con barrio', 'propuesta' => ''];
    foreach ([$barrioPorData, $barrioPorCodigo] as $b) {
      if (self::limpio($b) !== '') return ['tipo' => 'desde inmueble', 'propuesta' => self::limpio($b)];
    }
    return ['tipo' => 'manual', 'propuesta' => ''];
  }

  /** '' para vacio, NULL o «Sin dato». */
  public static function limpio(?string $v): string
  {
    $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
    return in_array(mb_strtolower($v, 'UTF-8'), ['', 'null', 'sin dato'], true) ? '' : $v;
  }
}

// Desde aqui, solo al ejecutarlo directamente por linea de comandos (no al incluirlo en pruebas).
if ((get_included_files()[0] ?? '') !== __FILE__) return;
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['HTTP_HOST'])) {
  if (!headers_sent()) http_response_code(403);
  echo "Este proceso solo se ejecuta desde la linea de comandos.\n";
  exit;
}

$opts = [];
foreach (array_slice($_SERVER['argv'] ?? $GLOBALS['argv'] ?? [], 1) as $arg) {
  if (preg_match('/^-{0,2}([a-z-]+)(?:=(.*))?$/i', (string) $arg, $m)) $opts[strtolower($m[1])] = $m[2] ?? true;
}
$aplicar = array_key_exists('aplicar', $opts);

echo "CorregirBarrioContratos: buscando contratos sin barrio...\n";
require_once __DIR__ . '/config.php';
$db = db();
$px = DB_PREFIX;

$rs = $db->query("
  SELECT c._ID AS id, c.contrato, c.estado, c.direccion, c.barrio,
    DATE(FROM_UNIXTIME(NULLIF(c.fecha_entrega, 0))) AS entrega,
    DATE(FROM_UNIXTIME(NULLIF(c.fecha_recibo, 0))) AS recibo,
    c.id_inmueble_data, c.id_inmueble,
    (SELECT i.barrio FROM `{$px}jet_cct_inmuebles` i WHERE CAST(i._ID AS CHAR) = TRIM(c.id_inmueble_data) LIMIT 1) AS barrio_data,
    (SELECT i.barrio FROM `{$px}jet_cct_inmuebles` i WHERE TRIM(i.codigo) = TRIM(c.id_inmueble) AND TRIM(c.id_inmueble) <> '' ORDER BY i._ID DESC LIMIT 1) AS barrio_codigo
  FROM `{$px}jet_cct_contratos_arrendamiento` c
  WHERE TRIM(COALESCE(c.barrio, '')) IN ('', 'Sin dato')
  ORDER BY c._ID");
if (!$rs) { fwrite(STDERR, $db->error . "\n"); exit(1); }
$filas = $rs->fetch_all(MYSQLI_ASSOC);

$csv = __DIR__ . '/corregir-barrio-contratos-' . date('Ymd-His') . '.csv';
$fh = fopen($csv, 'w');
fputcsv($fh, ['contrato_id', 'contrato', 'estado', 'entrega', 'recibo', 'direccion', 'id_inmueble_data', 'id_inmueble', 'barrio_antes', 'tipo', 'barrio_propuesto', 'aplicado']);

$resumen = [];
$aplicados = 0;
if ($aplicar) $db->begin_transaction();
try {
  foreach ($filas as $f) {
    $c = CorregirBarrioContratos::clasificar($f['barrio'], $f['barrio_data'], $f['barrio_codigo']);
    $resumen[$c['tipo']] = ($resumen[$c['tipo']] ?? 0) + 1;
    $ok = false;
    if ($aplicar && $c['tipo'] === 'desde inmueble') {
      $nuevo = $db->real_escape_string($c['propuesta']);
      $db->query("UPDATE `{$px}jet_cct_contratos_arrendamiento` SET barrio = '{$nuevo}'
        WHERE _ID = " . (int) $f['id'] . " AND TRIM(COALESCE(barrio, '')) IN ('', 'Sin dato')");
      $ok = $db->affected_rows > 0;
      if ($ok) $aplicados++;
    }
    fputcsv($fh, [$f['id'], $f['contrato'], $f['estado'], $f['entrega'], $f['recibo'], $f['direccion'], $f['id_inmueble_data'], $f['id_inmueble'], $f['barrio'], $c['tipo'], $c['propuesta'], $ok ? 'si' : 'no']);
  }
  if ($aplicar) $db->commit();
} catch (\Throwable $e) {
  if ($aplicar) $db->rollback();
  fclose($fh);
  fwrite(STDERR, "Error, no se cambio nada: {$e->getMessage()}\n");
  exit(1);
}
fclose($fh);

echo json_encode([
  'modo' => $aplicar ? 'aplicar' : 'revision (no se cambio nada)',
  'contratos_sin_barrio' => count($filas),
  'por_tipo' => $resumen,
  'aplicados' => $aplicados,
  'csv' => basename($csv),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
