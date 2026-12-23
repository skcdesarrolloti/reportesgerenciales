<?php
// tools/api_registrar.php - Registra una versión de la API en api_contrato.json.
//
//   php tools/api_registrar.php "qué cambió"        registra los cambios del código
//   php tools/api_registrar.php --ver               solo muestra qué cambió, sin guardar
//   php tools/api_registrar.php --respuesta "…"     las rutas son las mismas, pero una respuesta trae campos nuevos: versión menor
//
// Calcula la versión sola: mayor si se quitó una ruta, un parámetro o un método
// (puede romper a cartera o al frontend), menor si se agregó algo, parche si no.
// Después de registrar hay que subir api_contrato.json al hosting junto con el código.
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
require_once __DIR__ . '/../ApiCatalogo.php';

$args = array_slice($argv, 1);
$soloVer = in_array('--ver', $args, true);
$respuesta = in_array('--respuesta', $args, true);
$resumen = trim(implode(' ', array_filter($args, fn($a) => !in_array($a, ['--ver', '--respuesta'], true))));

$rutas = ApiCatalogo::rutas();
$forma = ApiCatalogo::forma($rutas);
$huella = ApiCatalogo::huella($rutas);
$contrato = ApiCatalogo::contratoRegistrado();
$dif = ApiCatalogo::diferencias($contrato['rutas'] ?? [], $forma);
$primera = empty($contrato['rutas']);
$nueva = $primera ? '1.0.0' : ApiCatalogo::siguienteVersion((string) ($contrato['version'] ?? '0.0.0'), $dif);
if ($primera) $dif = ['agregadas' => [], 'quitadas' => [], 'cambiadas' => []];

echo "Versión registrada: {$contrato['version']} (huella " . ($contrato['huella'] ?: '—') . ")\n";
echo "Código actual:      huella {$huella}, " . count($rutas) . " rutas\n";
$igual = $huella === ($contrato['huella'] ?? '');
if ($igual && $respuesta) {
  // La huella solo mira rutas y parámetros: un campo nuevo en la respuesta no la cambia, pero sí es una versión.
  [$may, $men] = array_map('intval', explode('.', (string) $contrato['version']));
  $nueva = $may . '.' . ($men + 1) . '.0';
} elseif ($igual) {
  echo "No hay cambios sin registrar.\n";
  exit(0);
}
foreach ($dif['agregadas'] as $r) echo "  + {$r}\n";
foreach ($dif['quitadas'] as $r) echo "  - {$r}   (rompe a quien la use)\n";
foreach ($dif['cambiadas'] as $r => $c) {
  if (!empty($c['parametros_nuevos'])) echo "  ~ {$r}: parámetros nuevos " . implode(', ', $c['parametros_nuevos']) . "\n";
  if (!empty($c['parametros_quitados'])) echo "  ~ {$r}: parámetros quitados " . implode(', ', $c['parametros_quitados']) . "   (rompe a quien los envíe)\n";
  if (!empty($c['metodos'])) echo "  ~ {$r}: métodos " . implode('/', $c['metodos']['antes']) . ' → ' . implode('/', $c['metodos']['ahora']) . "\n";
}
$afectadas = [];
foreach (ApiCatalogo::CONSUMIDORES as $sistema => $lista) {
  foreach ($lista as $r) {
    if (in_array($r, $dif['quitadas'], true) || isset($dif['cambiadas'][$r])) $afectadas[] = "{$sistema}: {$r}";
  }
}
if ($afectadas) echo "\nATENCIÓN, cambia rutas que usan otros sistemas:\n  " . implode("\n  ", $afectadas) . "\n";
echo "\nVersión nueva: {$nueva}\n";
if ($soloVer) exit(0);
if ($resumen === '') {
  fwrite(STDERR, "\nFalta la descripción: php tools/api_registrar.php \"qué cambió\"\n");
  exit(1);
}

$historial = $contrato['historial'] ?? [];
array_unshift($historial, [
  'version' => $nueva,
  'fecha' => date('Y-m-d'),
  'huella' => $huella,
  'resumen' => $resumen,
  'detalle' => $dif,
]);
$salida = [
  'version' => $nueva,
  'fecha' => date('Y-m-d'),
  'huella' => $huella,
  'historial' => $historial,
  'rutas' => $forma,
];
file_put_contents(ApiCatalogo::CONTRATO, json_encode($salida, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo "Registrada la versión {$nueva} en api_contrato.json.\n";
