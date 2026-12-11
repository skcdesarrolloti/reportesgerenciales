<?php

/**
 * Sincroniza el post meta `id-ticket` de los inmuebles de WordPress con el CCT
 * wp_jet_cct_inmuebles, relacionando wp_postmeta.post_id = inmuebles.codigo.
 *
 * Uso manual:
 *   php SyncInmueblesTickets.php
 *
 * Ejemplo de cron cada 15 minutos:
 *   0,15,30,45 * * * * /usr/bin/php /ruta/reportesgerenciales/SyncInmueblesTickets.php >> /ruta/logs/inmuebles-tickets.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode([
    'error' => true,
    'message' => 'Este proceso solo puede ejecutarse desde la linea de comandos.',
  ], JSON_UNESCAPED_UNICODE);
  exit;
}

require_once __DIR__ . '/config.php';

$db = db();
$table = DB_PREFIX . 'jet_cct_inmuebles';
$postmeta = DB_PREFIX . 'postmeta';

$columnExists = $db->query(
  "SELECT COUNT(*) AS total
   FROM INFORMATION_SCHEMA.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = '{$table}'
     AND COLUMN_NAME = 'id_ticket'"
)->fetch_assoc();

if ((int) ($columnExists['total'] ?? 0) === 0) {
  $db->query("ALTER TABLE {$table} ADD COLUMN id_ticket VARCHAR(50) NULL AFTER codigo");
}

$indexExists = $db->query(
  "SELECT COUNT(*) AS total
   FROM INFORMATION_SCHEMA.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = '{$table}'
     AND INDEX_NAME = 'idx_inmuebles_id_ticket'"
)->fetch_assoc();

if ((int) ($indexExists['total'] ?? 0) === 0) {
  $db->query("ALTER TABLE {$table} ADD INDEX idx_inmuebles_id_ticket (id_ticket)");
}

try {
  $db->begin_transaction();

  // Usa el post meta mas reciente si alguna publicacion llega a tener mas de uno.
  $db->query(
    "UPDATE {$table} i
     JOIN (
       SELECT pm.post_id, TRIM(pm.meta_value) AS id_ticket
       FROM {$postmeta} pm
       JOIN (
         SELECT post_id, MAX(meta_id) AS meta_id
         FROM {$postmeta}
         WHERE meta_key = 'id-ticket'
         GROUP BY post_id
       ) latest ON latest.meta_id = pm.meta_id
       WHERE TRIM(COALESCE(pm.meta_value, '')) <> ''
         AND TRIM(pm.meta_value) <> '0'
     ) source ON BINARY TRIM(i.codigo) = BINARY CAST(source.post_id AS CHAR)
     SET i.id_ticket = source.id_ticket
     WHERE i.id_ticket IS NULL
        OR TRIM(i.id_ticket) = ''
        OR BINARY TRIM(i.id_ticket) <> BINARY source.id_ticket"
  );
  $updated = $db->affected_rows;

  // La columna es un espejo del post meta: elimina valores que ya no existen
  // en la fuente, sin convertir el valor especial 0 en un ticket valido.
  $db->query(
    "UPDATE {$table} i
     LEFT JOIN (
       SELECT DISTINCT pm.post_id
       FROM {$postmeta} pm
       WHERE pm.meta_key = 'id-ticket'
         AND TRIM(COALESCE(pm.meta_value, '')) <> ''
         AND TRIM(pm.meta_value) <> '0'
     ) source ON BINARY TRIM(i.codigo) = BINARY CAST(source.post_id AS CHAR)
     SET i.id_ticket = NULL
     WHERE TRIM(COALESCE(i.id_ticket, '')) <> ''
       AND source.post_id IS NULL"
  );
  $cleared = $db->affected_rows;

  $db->commit();
} catch (Throwable $e) {
  $db->rollback();
  fwrite(STDERR, json_encode([
    'success' => false,
    'message' => 'No se pudo sincronizar id_ticket.',
    'detail' => $e->getMessage(),
  ], JSON_UNESCAPED_UNICODE) . PHP_EOL);
  exit(1);
}

$stats = $db->query(
  "SELECT
     COUNT(*) AS total_inmuebles,
     SUM(TRIM(COALESCE(id_ticket, '')) <> '') AS inmuebles_con_ticket,
     COUNT(DISTINCT NULLIF(TRIM(id_ticket), '')) AS tickets_distintos
   FROM {$table}"
)->fetch_assoc();

echo json_encode([
  'success' => true,
  'updated' => $updated,
  'cleared' => $cleared,
  'total_inmuebles' => (int) ($stats['total_inmuebles'] ?? 0),
  'inmuebles_con_ticket' => (int) ($stats['inmuebles_con_ticket'] ?? 0),
  'tickets_distintos' => (int) ($stats['tickets_distintos'] ?? 0),
  'synced_at' => date(DATE_ATOM),
], JSON_UNESCAPED_UNICODE) . PHP_EOL;
