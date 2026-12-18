<?php
// tools/api_accesos.php - Quién llamó a la API en los últimos días (registro de ApiClaves.php).
//
//   php tools/api_accesos.php        últimos 7 días
//   php tools/api_accesos.php 14     últimos 14 días
//
// Sirve para decidir cuándo pasar REPORTES_API_MODO a exigir_escritura o exigir:
// muestra cada ruta llamada sin token ni sesión, con la IP y el navegador o programa.
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../ApiClaves.php';
if (is_file(__DIR__ . '/../config.php')) require_once __DIR__ . '/../config.php';

$dias = max(1, (int) ($argv[1] ?? 7));
$r = ApiClaves::resumen($dias, true);
echo "Modo: {$r['modo']} · últimos {$dias} días\n";
echo 'Sistemas con token: ' . ($r['sistemas_con_token'] ? implode(', ', $r['sistemas_con_token']) : 'ninguno') . "\n\n";
if (!$r['por_sistema']) {
  echo "Sin llamadas registradas" . ($r['modo'] === 'abierta' ? ' (modo abierta: no se registra).' : '.') . "\n";
  exit(0);
}
echo "Llamadas por quién llama:\n";
foreach ($r['por_sistema'] as $sistema => $n) printf("  %8d  %s\n", $n, $sistema);
echo "\nSin token ni sesión, por ruta:\n";
foreach ($r['anonimas'] as $ruta => $d) {
  printf("  %8d  %s\n", $d['llamadas'], $ruta);
  foreach (array_slice($d['origenes'], 0, 5) as $o) echo "            {$o}\n";
}
echo "\nEscrituras sin token: {$r['escrituras_anonimas']} · rechazadas: {$r['rechazadas']}\n";
echo $r['escrituras_anonimas'] ? "Aún no conviene pasar a exigir_escritura: hay escrituras sin token o sesión.\n" : "Ninguna escritura sin token: se puede pasar a exigir_escritura.\n";
