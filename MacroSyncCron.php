<?php

/**
 * Punto de entrada para la tarea programada de indicadores economicos.
 * Ejemplo de cron diario a las 03:00:
 * 0 3 * * * /usr/bin/php /ruta/reportesgerenciales/MacroSyncCron.php >> /ruta/logs/macro-sync.log 2>&1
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

require_once __DIR__ . '/MacroContexto.php';

MacroContexto::syncAll();
