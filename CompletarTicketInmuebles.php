<?php
/**
 * Completa la tarea (id-ticket) de los inmuebles captados que quedaron sin ella.
 *
 * Solo toma inmuebles nuevos (tipo_captacion = Nueva) desde --desde que no tienen
 * vinculo en ninguna fuente (VinculoTareaInmueble: id_ticket del CCT, meta
 * id-ticket, tarea o historial del inmueble) y propone la tarea con estas pistas:
 *
 *   alta  tarea   la tarea apunta al inmueble (jet_cct_tickets.id_inmueble = codigo
 *                 o id_inmueble_data = _ID)
 *   alta  hist    el historial de la tarea menciona el inmueble
 *                 (jet_cct_historial_del_ticket.id_inmueble = codigo)
 *   media prop    unica tarea de captacion del mismo propietario creada hasta
 *                 --dias dias antes de la captacion
 *
 * Si una pista da mas de una tarea, el inmueble queda como "ambiguo" y no se toca.
 *
 * Uso (desde la linea de comandos, en el servidor):
 *   php CompletarTicketInmuebles.php                      revisa y escribe un CSV, no cambia nada
 *   php CompletarTicketInmuebles.php --desde=2026-08-01 --dias=120
 *   php CompletarTicketInmuebles.php --aplicar            escribe solo las de confianza alta
 *   php CompletarTicketInmuebles.php --aplicar --incluir-propietario   tambien las de confianza media
 *
 * Al aplicar escribe el meta `id-ticket` del post (como el formulario de WordPress)
 * y jet_cct_inmuebles.id_ticket, y deja un CSV de respaldo con lo que habia antes.
 */

require_once __DIR__ . '/VinculoTareaInmueble.php';

class CompletarTicketInmuebles
{
  /**
   * Propuestas para inmuebles sin tarea.
   * @param array $inmuebles [_ID, codigo, id_propietario, fecha (Y-m-d)]
   * @param array $tareas    [_ID, fecha (Y-m-d), id_propietario, id_inmueble, id_inmueble_data, captacion (bool)]
   * @param array $historial [id_ticket, id_inmueble]
   * @return array [codigo, inmueble_id, fecha, tarea, pista, confianza, candidatas]
   */
  public static function proponer(array $inmuebles, array $tareas, array $historial, int $dias = 120): array
  {
    $porCodigo = [];
    $porData = [];
    $porPropietario = [];
    $existe = [];
    foreach ($tareas as $t) {
      $id = (string) (int) ($t['_ID'] ?? 0);
      if ($id === '0') continue;
      $existe[$id] = true;
      $cod = trim((string) ($t['id_inmueble'] ?? ''));
      if ($cod !== '' && $cod !== '0') $porCodigo[$cod][$id] = true;
      $data = (int) ($t['id_inmueble_data'] ?? 0);
      if ($data > 0) $porData[(string) $data][$id] = true;
      $prop = (int) ($t['id_propietario'] ?? 0);
      if ($prop > 0 && !empty($t['captacion']) && !empty($t['fecha'])) $porPropietario[(string) $prop][] = ['id' => $id, 'fecha' => (string) $t['fecha']];
    }
    $porHistorial = [];
    foreach ($historial as $h) {
      $id = (string) (int) ($h['id_ticket'] ?? 0);
      $cod = trim((string) ($h['id_inmueble'] ?? ''));
      if ($id !== '0' && $cod !== '' && isset($existe[$id])) $porHistorial[$cod][$id] = true;
    }

    $out = [];
    foreach ($inmuebles as $i) {
      $codigo = trim((string) ($i['codigo'] ?? ''));
      $fecha = (string) ($i['fecha'] ?? '');
      $base = ['codigo' => $codigo, 'inmueble_id' => (int) ($i['_ID'] ?? 0), 'fecha' => $fecha];
      $alta = ($porCodigo[$codigo] ?? []) + ($porData[(string) (int) ($i['_ID'] ?? 0)] ?? []);
      $pista = 'tarea';
      if (!$alta) { $alta = $porHistorial[$codigo] ?? []; $pista = 'hist'; }
      if ($alta) {
        $ids = array_keys($alta);
        $out[] = $base + (count($ids) === 1
          ? ['tarea' => (string) $ids[0], 'pista' => $pista, 'confianza' => 'alta', 'candidatas' => '']
          : ['tarea' => '', 'pista' => $pista, 'confianza' => 'ambiguo', 'candidatas' => implode(' ', $ids)]);
        continue;
      }
      $prop = (string) (int) ($i['id_propietario'] ?? 0);
      $cands = [];
      if ($prop !== '0' && $fecha !== '') {
        $min = date('Y-m-d', strtotime($fecha . " -{$dias} days"));
        foreach ($porPropietario[$prop] ?? [] as $t) if ($t['fecha'] <= $fecha && $t['fecha'] >= $min) $cands[$t['id']] = true;
      }
      $ids = array_keys($cands);
      if (count($ids) === 1) $out[] = $base + ['tarea' => (string) $ids[0], 'pista' => 'prop', 'confianza' => 'media', 'candidatas' => ''];
      elseif ($ids) $out[] = $base + ['tarea' => '', 'pista' => 'prop', 'confianza' => 'ambiguo', 'candidatas' => implode(' ', $ids)];
      else $out[] = $base + ['tarea' => '', 'pista' => '', 'confianza' => 'sin pista', 'candidatas' => ''];
    }
    return $out;
  }

  /** true si la propuesta se aplica con estas opciones. */
  public static function seAplica(array $p, bool $incluirPropietario): bool
  {
    return $p['tarea'] !== '' && ($p['confianza'] === 'alta' || ($incluirPropietario && $p['confianza'] === 'media'));
  }
}

// Solo corre cuando es el archivo ejecutado (no al incluirlo en las pruebas). El `php` de
// algunos hostings es la version CGI y no la CLI: por eso no se exige PHP_SAPI = cli,
// pero si se bloquea cualquier peticion web.
if ((get_included_files()[0] ?? '') !== __FILE__) return;
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['HTTP_HOST'])) {
  if (!headers_sent()) http_response_code(403);
  echo "Este proceso solo se ejecuta desde la linea de comandos.\n";
  exit;
}

/** Opciones --clave=valor o --bandera, desde argv (CLI) o desde la consulta (php-cgi). */
function opcionesCompletarTicket(): array
{
  $out = [];
  foreach (array_slice($_SERVER['argv'] ?? $GLOBALS['argv'] ?? [], 1) as $arg) {
    if (!preg_match('/^-{0,2}([a-z-]+)(?:=(.*))?$/i', (string) $arg, $m)) continue;
    $out[strtolower($m[1])] = $m[2] ?? true;
  }
  foreach ($_GET ?? [] as $k => $v) $out[strtolower(ltrim((string) $k, '-'))] = $v === '' ? true : $v;
  return $out;
}

echo "CompletarTicketInmuebles: revisando inmuebles sin tarea...\n";

require_once __DIR__ . '/config.php';

$opts = opcionesCompletarTicket();
$desde = (string) ($opts['desde'] ?? '2026-08-01');
$dias = (int) ($opts['dias'] ?? 120);
$aplicar = array_key_exists('aplicar', $opts);
$incluirProp = array_key_exists('incluir-propietario', $opts);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) { fwrite(STDERR, "--desde debe ser AAAA-MM-DD\n"); exit(1); }

$db = db();
$px = DB_PREFIX;
$cols = function (string $tabla) use ($db): array {
  $out = [];
  try { $rs = $db->query("SHOW COLUMNS FROM `{$tabla}`"); while ($rs && ($c = $rs->fetch_assoc())) $out[] = $c['Field']; } catch (\Throwable $e) {}
  return $out;
};
$fecha = function (string $col): string {
  return "DATE(CASE WHEN {$col} REGEXP '^[0-9]+\$' AND CAST({$col} AS UNSIGNED) > 0 THEN FROM_UNIXTIME(CASE WHEN CAST({$col} AS UNSIGNED) >= 1000000000000 THEN CAST({$col} AS UNSIGNED) / 1000 ELSE CAST({$col} AS UNSIGNED) END)"
    . " ELSE STR_TO_DATE(LEFT({$col}, 10), '%Y-%m-%d') END)";
};
$uno = function (string $sql) use ($db): string {
  $r = $db->query($sql)->fetch_row();
  return $r ? (string) $r[0] : '';
};
$filas = function (string $sql) use ($db): array {
  $rs = $db->query($sql);
  if (!$rs) throw new \RuntimeException($db->error);
  return $rs->fetch_all(MYSQLI_ASSOC);
};

$ci = $cols("{$px}jet_cct_inmuebles");
$ct = $cols("{$px}jet_cct_tickets");
$ch = $cols("{$px}jet_cct_historial_del_ticket");
$fechaI = $fecha(in_array('fecha_publicacion', $ci, true) ? 'i.`fecha_publicacion`' : 'i.`cct_created`');
$nueva = in_array('tipo_captacion', $ci, true) ? "AND UPPER(TRIM(COALESCE(i.`tipo_captacion`, ''))) = 'NUEVA'" : '';
$propI = in_array('id_propietario', $ci, true) ? 'i.`id_propietario`' : "''";
$vinculos = VinculoTareaInmueble::derivada($db);
$sinVinculo = $vinculos ? "AND i._ID NOT IN (SELECT v.inmueble_id FROM {$vinculos} v)" : '';

$inmuebles = $filas("
  SELECT x.* FROM (
    SELECT i._ID, TRIM(i.`codigo`) AS codigo, {$propI} AS id_propietario, {$fechaI} AS fecha
    FROM `{$px}jet_cct_inmuebles` i
    WHERE TRIM(COALESCE(i.`codigo`, '')) REGEXP '^[0-9]+\$' {$nueva} {$sinVinculo}
  ) x WHERE x.fecha >= '{$desde}'
");

$colT = fn($c) => in_array($c, $ct, true) ? "t.`{$c}`" : "''";
$fechaT = $fecha(in_array('fecha', $ct, true) ? 't.`fecha`' : 't.`cct_created`');
$tareas = $filas("
  SELECT t._ID, {$fechaT} AS fecha, {$colT('id_propietario')} AS id_propietario, {$colT('id_inmueble')} AS id_inmueble,
         {$colT('id_inmueble_data')} AS id_inmueble_data,
         CASE WHEN UPPER(TRIM(COALESCE({$colT('tema_ayuda')}, ''))) IN ('CAPTACION', 'CAPTACIÓN') THEN 1 ELSE 0 END AS captacion
  FROM `{$px}jet_cct_tickets` t
  WHERE {$fechaT} >= DATE_SUB('{$desde}', INTERVAL " . max($dias, 365) . " DAY)
");
$historial = (in_array('id_ticket', $ch, true) && in_array('id_inmueble', $ch, true))
  ? $filas("SELECT TRIM(h.`id_ticket`) AS id_ticket, TRIM(h.`id_inmueble`) AS id_inmueble FROM `{$px}jet_cct_historial_del_ticket` h WHERE TRIM(COALESCE(h.`id_inmueble`, '')) REGEXP '^[0-9]+\$'")
  : [];

$propuestas = CompletarTicketInmuebles::proponer($inmuebles, $tareas, $historial, $dias);
$sello = date('Ymd-His');
$csv = __DIR__ . "/completar-ticket-inmuebles-{$sello}.csv";
$fh = fopen($csv, 'w');
fputcsv($fh, ['codigo', 'inmueble_id', 'fecha', 'tarea', 'pista', 'confianza', 'candidatas', 'se_aplica', 'id_ticket_antes', 'meta_antes']);

$resumen = [];
$aplicadas = 0;
if ($aplicar) $db->begin_transaction();
try {
  foreach ($propuestas as $p) {
    $resumen[$p['confianza']] = ($resumen[$p['confianza']] ?? 0) + 1;
    $va = CompletarTicketInmuebles::seAplica($p, $incluirProp);
    $antes = ['', ''];
    if ($va) {
      $code = (int) $p['codigo'];
      $antes = [
        $uno("SELECT id_ticket FROM `{$px}jet_cct_inmuebles` WHERE _ID = " . (int) $p['inmueble_id']),
        $uno("SELECT meta_value FROM `{$px}postmeta` WHERE post_id = {$code} AND meta_key = 'id-ticket' ORDER BY meta_id DESC LIMIT 1"),
      ];
      if ($aplicar) {
        $tarea = (int) $p['tarea'];
        $db->query("UPDATE `{$px}jet_cct_inmuebles` SET id_ticket = '{$tarea}' WHERE _ID = " . (int) $p['inmueble_id'] . " AND TRIM(COALESCE(id_ticket, '')) IN ('', '0')");
        $hay = (int) $uno("SELECT COUNT(*) FROM `{$px}postmeta` WHERE post_id = {$code} AND meta_key = 'id-ticket'");
        if ($hay > 0) $db->query("UPDATE `{$px}postmeta` SET meta_value = '{$tarea}' WHERE post_id = {$code} AND meta_key = 'id-ticket' AND TRIM(COALESCE(meta_value, '')) IN ('', '0')");
        else $db->query("INSERT INTO `{$px}postmeta` (post_id, meta_key, meta_value) VALUES ({$code}, 'id-ticket', '{$tarea}')");
        $aplicadas++;
      }
    }
    fputcsv($fh, [$p['codigo'], $p['inmueble_id'], $p['fecha'], $p['tarea'], $p['pista'], $p['confianza'], $p['candidatas'], $va ? 'si' : 'no', $antes[0], $antes[1]]);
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
  'desde' => $desde,
  'inmuebles_sin_tarea' => count($propuestas),
  'por_confianza' => $resumen,
  'aplicadas' => $aplicadas,
  'csv' => basename($csv),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
