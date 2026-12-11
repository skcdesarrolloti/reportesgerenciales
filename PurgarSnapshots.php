<?php

/**
 * Depura snapshots diarios de meses vencidos. Sin parametros solo muestra lo que haria.
 *   php PurgarSnapshots.php            simula
 *   php PurgarSnapshots.php --aplicar  copia al respaldo y elimina
 */

if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/SnapshotRetencion.php';

$aplicar = in_array('--aplicar', $argv, true);
$db = db();
$tabla = DB_PREFIX . 'jet_cct_historial_snapshot';
$respaldo = $tabla . '_respaldo';

$res = $db->query("SELECT DISTINCT fecha_snapshot FROM `{$tabla}`");
if (!$res) {
  fwrite(STDERR, "No se pudieron leer las fechas: {$db->error}\n");
  exit(1);
}
$fechas = array_column($res->fetch_all(MYSQLI_ASSOC), 'fecha_snapshot');
$hoy = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d');
$plan = SnapshotRetencion::clasificar($fechas, $hoy);

echo ($aplicar ? 'APLICAR' : 'SIMULACION') . ": se depuran meses anteriores a " . SnapshotRetencion::limite($hoy) . "\n";
$eliminar = [];
foreach ($plan as $mes => $dias) {
  printf("%s conserva %s | elimina %d dias\n", $mes, implode(', ', $dias['conservar']), count($dias['eliminar']));
  $eliminar = array_merge($eliminar, $dias['eliminar']);
}
if (!$eliminar) {
  echo "No hay dias por eliminar.\n";
  exit(0);
}

$lista = "'" . implode("','", array_map([$db, 'real_escape_string'], $eliminar)) . "'";
$filas = (int)$db->query("SELECT COUNT(*) AS n FROM `{$tabla}` WHERE fecha_snapshot IN ({$lista})")->fetch_assoc()['n'];
echo count($eliminar) . " dias, {$filas} filas por eliminar.\n";
if (!$aplicar) {
  echo "No se elimino nada. Usa --aplicar para ejecutar.\n";
  exit(0);
}

$detener = function ($mensaje) use ($db) {
  $db->rollback();
  fwrite(STDERR, "{$mensaje}: {$db->error}\nNo se elimino nada.\n");
  exit(1);
};

if (!$db->query("CREATE TABLE IF NOT EXISTS `{$respaldo}` LIKE `{$tabla}`")) {
  fwrite(STDERR, "No se pudo crear el respaldo: {$db->error}\nNo se elimino nada.\n");
  exit(1);
}
$db->begin_transaction();
$columnas = 'fecha_snapshot, id_empleado, datos_json, created_at';
if (!$db->query("INSERT IGNORE INTO `{$respaldo}` ({$columnas}) SELECT {$columnas} FROM `{$tabla}` WHERE fecha_snapshot IN ({$lista})")) {
  $detener('Fallo el respaldo');
}
$copiadas = (int)$db->query("SELECT COUNT(*) AS n FROM `{$respaldo}` WHERE fecha_snapshot IN ({$lista})")->fetch_assoc()['n'];
if ($copiadas !== $filas) {
  $detener("El respaldo tiene {$copiadas} filas de {$filas}");
}
if (!$db->query("DELETE FROM `{$tabla}` WHERE fecha_snapshot IN ({$lista})") || $db->affected_rows !== $filas) {
  $detener('Fallo la eliminacion');
}
$db->commit();
echo "Listo: {$filas} filas eliminadas y guardadas en {$respaldo}.\n";
