<?php
// php tests/RespuestaCacheTest.php — caché de respuestas de los reportes lentos (Llamadas, Conversión).
require_once __DIR__ . '/../RespuestaCache.php';

$fallas = 0;
function ok($cond, $msg)
{
  global $fallas;
  if ($cond) {
    echo "ok   - {$msg}\n";
  } else {
    $fallas++;
    echo "FALLA - {$msg}\n";
  }
}

// --- Clave: mismos parámetros en otro orden = misma clave; sin_cache y route no cuentan.
$a = RespuestaCache::clave('reportes/tickets/conversion', ['route' => 'x', 'year' => '2026', 'month_from' => '1', 'month_to' => '12']);
$b = RespuestaCache::clave('reportes/tickets/conversion', ['month_to' => '12', 'year' => '2026', 'month_from' => '1', 'sin_cache' => '1']);
ok($a === $b, 'la clave no depende del orden ni de sin_cache/route');
ok($a !== RespuestaCache::clave('reportes/tickets/conversion', ['year' => '2026', 'month_from' => '1', 'month_to' => '12', 'id_empleado' => '1508']), 'otro funcionario es otra clave');
ok($a !== RespuestaCache::clave('llamadas/estadisticas', ['year' => '2026', 'month_from' => '1', 'month_to' => '12']), 'otra ruta es otra clave');

// --- Vigencia (hoy = diciembre de 2026).
$abierto = RespuestaCache::TTL_ABIERTO;
$cerrado = RespuestaCache::TTL_CERRADO;
ok(RespuestaCache::ttl(['year' => '2025', 'month_from' => '1', 'month_to' => '12'], 2026, 12) === $cerrado, 'un año anterior está cerrado');
ok(RespuestaCache::ttl(['year' => '2026', 'month_from' => '1', 'month_to' => '12'], 2026, 12) === $abierto, 'el año completo en curso incluye el mes actual');
ok(RespuestaCache::ttl(['year' => '2026', 'month_from' => '1', 'month_to' => '11'], 2026, 12) === $cerrado, 'enero a noviembre ya está cerrado en diciembre');
ok(RespuestaCache::ttl(['year' => '2026', 'month' => '12'], 2026, 12) === $abierto, 'el mes actual está abierto');
ok(RespuestaCache::ttl(['year' => '2026'], 2026, 12) === $abierto, 'sin meses en el año en curso: abierto');
ok(RespuestaCache::ttl(['year' => '2027'], 2026, 12) === $abierto, 'un año futuro: abierto');

// --- Qué se guarda.
ok(RespuestaCache::esGuardable('{"success":true,"data":{"total":3}}', 200), 'un 200 con JSON se guarda');
ok(!RespuestaCache::esGuardable('{"error":true,"detail":"x"}', 200), 'un error no se guarda');
ok(!RespuestaCache::esGuardable('{"success":false}', 200), 'success=false no se guarda');
ok(!RespuestaCache::esGuardable('{"totales":{}}', 500), 'un 500 no se guarda');
ok(!RespuestaCache::esGuardable("Warning: algo\n{\"totales\":{}}", 200), 'JSON con avisos de PHP mezclados no se guarda');

// --- De punta a punta: dos procesos PHP. El primero calcula y guarda; el segundo responde desde el archivo.
$base = sys_get_temp_dir() . '/rc-test-' . getmypid();
$script = $base . '-req.php';
$lib = var_export(realpath(__DIR__ . '/../RespuestaCache.php'), true);
$baseExport = var_export($base, true);
file_put_contents($script, <<<PHP
<?php
require {$lib};
RespuestaCache::\$base = {$baseExport};
\$_SERVER['REQUEST_METHOD'] = 'GET';
parse_str(\$argv[1], \$_GET);
RespuestaCache::servir('reportes/tickets/conversion');
http_response_code(200);
echo json_encode(['calculado' => \$argv[2]]);
exit;
PHP);
$php = escapeshellarg(PHP_BINARY);
$correr = function ($query, $valor) use ($php, $script) {
  return shell_exec($php . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($query) . ' ' . escapeshellarg($valor));
};
$q = 'year=2026&month_from=1&month_to=12';
ok($correr($q, 'primero') === '{"calculado":"primero"}', 'la primera lectura se calcula');
ok($correr($q, 'segundo') === '{"calculado":"primero"}', 'la segunda lectura sale de la caché');
ok($correr($q . '&sin_cache=1', 'tercero') === '{"calculado":"tercero"}', 'sin_cache=1 recalcula');
ok($correr($q, 'cuarto') === '{"calculado":"tercero"}', 'y deja guardado lo recalculado');
ok($correr('year=2026&month_from=1&month_to=12&id_empleado=1508', 'quinto') === '{"calculado":"quinto"}', 'otros parámetros no usan esa copia');
ok(is_file($base . '/.htaccess'), 'la carpeta de caché queda cerrada al público');

foreach (array_merge(glob($base . '/respuestas/*') ?: [], [$base . '/.htaccess']) as $f) @unlink($f);
@rmdir($base . '/respuestas');
@rmdir($base);
@unlink($script);

echo $fallas ? "\n{$fallas} falla(s)\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
