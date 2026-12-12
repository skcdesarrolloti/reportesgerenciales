<?php
/**
 * Revisa si la procedencia del inmueble captado coincide con el medio de su tarea de
 * captacion y, si se pide, corrige las que se contradicen.
 *
 * El inmueble guarda la procedencia a mano (jet_cct_inmuebles.procedencia y el meta
 * `procedencia` del post); la tarea guarda el medio por donde llego el contacto. No son
 * la misma lista: la procedencia ademas dice QUIEN trajo el inmueble (Inmobiliaria,
 * Captadores, Referido propietario...). Por eso cada inmueble se clasifica:
 *
 *   igual            mismo medio (sin importar mayusculas, tildes ni nombres equivalentes)
 *   compatible       la procedencia dice quien lo refirio (es mas especifica): no se toca
 *   sin equivalente  el medio de la tarea no es un medio de captacion (Por actualizacion,
 *                    Propietario, Precaptacion...): no se toca
 *   distinto         se contradicen: se propone poner el medio de la tarea
 *
 * La tarea es la de captacion o recaptacion mas reciente ligada al inmueble
 * (VinculoTareaInmueble). Los inmuebles sin tarea de captacion no se tocan.
 *
 * Uso (desde la linea de comandos, en el servidor):
 *   php CorregirMedioCaptacion.php                    revisa y escribe un CSV, no cambia nada
 *   php CorregirMedioCaptacion.php --desde=2025-01-01
 *   php CorregirMedioCaptacion.php --aplicar          corrige solo las "distinto"
 *
 * Al aplicar escribe jet_cct_inmuebles.procedencia y el meta `procedencia` del post
 * (post_id = codigo), solo si la procedencia sigue siendo la que se reviso, y deja en
 * el CSV lo que habia antes.
 */

require_once __DIR__ . '/VinculoTareaInmueble.php';

class CorregirMedioCaptacion
{
  /** Procedencias que dicen quien trajo el inmueble: se respetan frente a cualquier medio. */
  const QUIEN = ['inmobiliaria', 'captadores', 'administradores', 'referido propietario', 'referido inquilino', 'club pph', 'recaptacion'];

  /** Medios de la tarea que no son un canal de captacion: no se usan para corregir. */
  const SIN_EQUIVALENTE = ['', 'por actualizacion', 'propietario', 'precaptacion', 'retencion de contrato', 'portal arrendatario'];

  /** Nombres equivalentes (clave normalizada => grupo). */
  const GRUPOS = [
    'whatsapp' => 'whatsapp', 'chat' => 'whatsapp', 'estado whatsapp' => 'whatsapp', 'whatsapp cliente' => 'whatsapp',
    'sitio web' => 'web', 'internet' => 'web', 'pagina web' => 'web',
    'por ruta' => 'ruta', 'ruta' => 'ruta',
    'finca raiz' => 'finca raiz',
    'instagram' => 'redes', 'facebook' => 'redes', 'redes sociales' => 'redes',
  ];

  /** Forma de escribir el medio de la tarea como procedencia (como ya existe en la lista). */
  const ESCRITURA = ['sitio web' => 'Sitio web', 'ruta' => 'Por ruta', 'finca raiz' => 'Finca Raiz', 'whatsapp cliente' => 'Whatsapp'];

  public static function normalizar(?string $v): string
  {
    $v = mb_strtolower(trim((string) $v), 'UTF-8');
    $v = strtr($v, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return preg_replace('/\s+/', ' ', $v);
  }

  private static function grupo(string $n): string
  {
    return self::GRUPOS[$n] ?? $n;
  }

  /**
   * @return array{tipo:string, propuesta:string}
   */
  public static function clasificar(?string $procedencia, ?string $medio): array
  {
    $p = self::normalizar($procedencia);
    $m = self::normalizar($medio);
    if (in_array($m, self::SIN_EQUIVALENTE, true)) return ['tipo' => 'sin equivalente', 'propuesta' => ''];
    if ($p !== '' && self::grupo($p) === self::grupo($m)) return ['tipo' => 'igual', 'propuesta' => ''];
    if (in_array($p, self::QUIEN, true)) return ['tipo' => 'compatible', 'propuesta' => ''];
    return ['tipo' => 'distinto', 'propuesta' => self::ESCRITURA[$m] ?? trim((string) $medio)];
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
foreach ($_GET ?? [] as $k => $v) $opts[strtolower(ltrim((string) $k, '-'))] = $v === '' ? true : $v;

echo "CorregirMedioCaptacion: comparando procedencia del inmueble con el medio de su tarea...\n";
require_once __DIR__ . '/config.php';

$desde = (string) ($opts['desde'] ?? '2025-01-01');
$aplicar = array_key_exists('aplicar', $opts);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) { fwrite(STDERR, "--desde debe ser AAAA-MM-DD\n"); exit(1); }

$db = db();
$px = DB_PREFIX;
$vinculos = VinculoTareaInmueble::derivada($db);
if (!$vinculos) { fwrite(STDERR, "No hay vinculos tarea -> inmueble en esta base.\n"); exit(1); }

$rs = $db->query("
  SELECT x.iid, x.codigo, x.fecha, x.procedencia, t._ID AS tarea, t.medio
  FROM (
    SELECT i._ID AS iid, TRIM(i.`codigo`) AS codigo, DATE(FROM_UNIXTIME(i.fecha_captacion)) AS fecha, i.procedencia, MAX(t._ID) AS tid
    FROM `{$px}jet_cct_inmuebles` i
    JOIN {$vinculos} v ON v.inmueble_id = i._ID
    JOIN `{$px}jet_cct_tickets` t ON (" . VinculoTareaInmueble::ref('CAST(t._ID AS CHAR)') . " = v.ref
         OR (TRIM(COALESCE(t.id_ticket, '')) NOT IN ('', '0') AND " . VinculoTareaInmueble::ref('t.id_ticket') . " = v.ref))
    WHERE i.fecha_captacion >= UNIX_TIMESTAMP('{$desde}')
      AND LOWER(TRIM(t.tema_ayuda)) IN ('captacion', 'captación', 'recaptacion', 'recaptación')
    GROUP BY i._ID, i.codigo, i.fecha_captacion, i.procedencia
  ) x JOIN `{$px}jet_cct_tickets` t ON t._ID = x.tid
  ORDER BY x.fecha");
if (!$rs) { fwrite(STDERR, $db->error . "\n"); exit(1); }
$filas = $rs->fetch_all(MYSQLI_ASSOC);

$sello = date('Ymd-His');
$csv = __DIR__ . "/corregir-medio-captacion-{$sello}.csv";
$fh = fopen($csv, 'w');
fputcsv($fh, ['codigo', 'inmueble_id', 'fecha_captacion', 'tarea', 'procedencia_antes', 'medio_tarea', 'tipo', 'procedencia_propuesta', 'meta_antes', 'aplicada']);

$resumen = [];
$aplicadas = 0;
if ($aplicar) $db->begin_transaction();
try {
  foreach ($filas as $f) {
    $c = CorregirMedioCaptacion::clasificar($f['procedencia'], $f['medio']);
    $resumen[$c['tipo']] = ($resumen[$c['tipo']] ?? 0) + 1;
    $code = ctype_digit((string) $f['codigo']) ? (int) $f['codigo'] : 0;
    $metaAntes = '';
    $ok = false;
    if ($c['tipo'] === 'distinto' && $c['propuesta'] !== '') {
      if ($code > 0) {
        $r = $db->query("SELECT meta_value FROM `{$px}postmeta` WHERE post_id = {$code} AND meta_key = 'procedencia' ORDER BY meta_id DESC LIMIT 1")->fetch_row();
        $metaAntes = $r ? (string) $r[0] : '';
      }
      if ($aplicar) {
        $nuevo = $db->real_escape_string($c['propuesta']);
        $antes = $db->real_escape_string((string) $f['procedencia']);
        $db->query("UPDATE `{$px}jet_cct_inmuebles` SET procedencia = '{$nuevo}' WHERE _ID = " . (int) $f['iid'] . " AND COALESCE(procedencia, '') = '{$antes}'");
        $ok = $db->affected_rows > 0;
        if ($ok && $code > 0) {
          $db->query("UPDATE `{$px}postmeta` SET meta_value = '{$nuevo}' WHERE post_id = {$code} AND meta_key = 'procedencia'");
        }
        if ($ok) $aplicadas++;
      }
    }
    fputcsv($fh, [$f['codigo'], $f['iid'], $f['fecha'], $f['tarea'], $f['procedencia'], $f['medio'], $c['tipo'], $c['propuesta'], $metaAntes, $ok ? 'si' : 'no']);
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
  'inmuebles_con_tarea_de_captacion' => count($filas),
  'por_tipo' => $resumen,
  'aplicadas' => $aplicadas,
  'csv' => basename($csv),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
