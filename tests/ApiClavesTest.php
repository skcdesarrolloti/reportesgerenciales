<?php
// php tests/ApiClavesTest.php — tokens de la API: quién llama, qué se exige en cada modo y el registro.
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../ApiClaves.php';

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

$tCartera = str_repeat('c', 40);
$tPanel = str_repeat('p', 40);
define('REPORTES_API_TOKENS', "cartera={$tCartera}, panel comercial = {$tPanel},corto=abc");
define('REPORTES_ENLACE_SECRET', str_repeat('s', 40));
$tUnico = str_repeat('u', 48);
define('REPORTES_API_TOKEN', $tUnico);

ok(ApiClaves::tokens() === ['servidor' => $tUnico, 'cartera' => $tCartera, 'panel comercial' => $tPanel], 'token único más la lista antigua; se ignoran los de menos de 32 caracteres');
ok(ApiClaves::identificar(['HTTP_X_REPORTES_TOKEN' => $tUnico, 'HTTP_X_REPORTES_CLIENTE' => 'panel inmobiliario']) === ['tipo' => 'token', 'sistema' => 'panel inmobiliario'], 'con el token único, el registro usa el nombre de X-Reportes-Cliente');
ok(ApiClaves::identificar(['HTTP_X_REPORTES_TOKEN' => $tUnico])['sistema'] === 'servidor', 'sin nombre de cliente se anota «servidor»');
ok(ApiClaves::identificar(['HTTP_X_REPORTES_TOKEN' => 'x', 'HTTP_X_REPORTES_CLIENTE' => 'cartera'])['tipo'] === 'anonimo', 'el nombre de cliente sin token no identifica');
ok(ApiClaves::modoEfectivo() === 'registrar', 'modo efectivo por defecto');
$guion = tempnam(sys_get_temp_dir(), 'apiclaves') . '.php';
file_put_contents($guion, '<?php require ' . var_export(realpath(__DIR__ . '/../ApiClaves.php'), true) . '; define("REPORTES_API_MODO", "exigir"); echo ApiClaves::modo(), "/", ApiClaves::modoEfectivo();');
$salida = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($guion)));
@unlink($guion);
ok($salida === 'exigir/registrar', 'sin REPORTES_ENLACE_SECRET, exigir queda como registrar (el navegador no tendría sesión)');
ok(ApiClaves::modo() === 'registrar', 'sin REPORTES_API_MODO el modo es registrar (no exige nada)');

// --- Quién llama
ok(ApiClaves::identificar(['HTTP_X_REPORTES_TOKEN' => $tCartera]) === ['tipo' => 'token', 'sistema' => 'cartera'], 'token en X-Reportes-Token');
ok(ApiClaves::identificar(['HTTP_AUTHORIZATION' => "Bearer {$tPanel}"])['sistema'] === 'panel comercial', 'token en Authorization: Bearer');
ok(ApiClaves::identificar(['HTTP_X_REPORTES_TOKEN' => $tCartera . 'x'])['tipo'] === 'anonimo', 'un token distinto no identifica');
$sesion = AccesoFirma::sesion('1508', REPORTES_ENLACE_SECRET);
ok(ApiClaves::identificar(['HTTP_AUTHORIZATION' => "Bearer {$sesion}"]) === ['tipo' => 'sesion', 'sistema' => 'navegador con sesión'], 'la sesión de acceso por cargo identifica al navegador');
ok(ApiClaves::identificar(['HTTP_AUTHORIZATION' => 'Bearer ' . AccesoFirma::sesion('1508', 'otro-secreto-de-cuarenta-caracteres-xxxxx')])['tipo'] === 'anonimo', 'una sesión firmada con otro secreto no sirve');
ok(ApiClaves::identificar(['HTTP_ORIGIN' => 'https://reportes.example.com'])['sistema'] === 'sin identificar (reportes.example.com)', 'sin token se anota el origen');

// --- Qué se exige
$anon = ['tipo' => 'anonimo', 'sistema' => 'sin identificar'];
$token = ['tipo' => 'token', 'sistema' => 'cartera'];
foreach (['abierta', 'registrar'] as $m) {
  ok(!ApiClaves::rechazar($m, 'presupuestos/delete', 'POST', $anon), "modo {$m}: no rechaza nada");
}
ok(ApiClaves::rechazar('exigir_escritura', 'presupuestos/create', 'POST', $anon), 'exigir_escritura: un POST sin token se rechaza');
ok(!ApiClaves::rechazar('exigir_escritura', 'presupuestos/list', 'GET', $anon), 'exigir_escritura: las consultas siguen abiertas (vistas embed)');
ok(ApiClaves::rechazar('exigir_escritura', 'compensacion/regenerar-snapshot-tickets', 'GET', $anon), 'exigir_escritura: regenerar-snapshot cuenta como escritura aunque sea GET');
ok(!ApiClaves::rechazar('exigir_escritura', 'presupuestos/create', 'POST', $token), 'exigir_escritura: con token sí escribe');
ok(ApiClaves::rechazar('exigir', 'presupuestos/list', 'GET', $anon), 'exigir: una consulta sin token se rechaza');
foreach (ApiClaves::LIBRES as $libre) ok(!ApiClaves::rechazar('exigir', $libre, 'POST', $anon), "exigir: {$libre} sigue libre");
ok(!ApiClaves::rechazar('exigir', 'presupuestos/list', 'OPTIONS', $anon), 'OPTIONS (CORS) nunca se rechaza');

// --- Registro y resumen
$dir = sys_get_temp_dir() . '/api_accesos_test_' . getmypid();
ApiClaves::$carpeta = $dir;
$_SERVER = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_USER_AGENT' => "curl/8\tx", 'HTTP_X_REPORTES_TOKEN' => $tCartera];
ApiClaves::verificar('presupuestos/list', 'GET');
$_SERVER = ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_USER_AGENT' => 'Mozilla', 'HTTP_ORIGIN' => 'https://x.example'];
ApiClaves::verificar('presupuestos/list', 'GET');
ApiClaves::verificar('presupuestos/create', 'POST');
@mkdir($dir, 0775, true);
touch($dir . '/' . date('Y-m-d', strtotime('-30 days')) . '.log');
$r = ApiClaves::resumen(7, true);
ok($r['por_sistema'] === ['sin identificar (x.example)' => 2, 'cartera' => 1], 'el resumen cuenta llamadas por sistema');
ok($r['escrituras_anonimas'] === 1 && isset($r['anonimas']['POST presupuestos/create (escribe)']), 'el resumen separa las escrituras sin token');
ok(in_array('sin identificar (x.example) · 10.0.0.2 · Mozilla', $r['anonimas']['GET presupuestos/list']['origenes'], true), 'el detalle trae IP y navegador');
ok(!isset(ApiClaves::resumen(7, false)['anonimas']['GET presupuestos/list']['origenes']), 'sin detalle no se exponen IPs');
$linea = file($dir . '/' . date('Y-m-d') . '.log')[0];
ok(substr_count($linea, "\t") === 6, 'las tabulaciones del navegador no rompen el registro');
// Un archivo nuevo del día purga los de más de 14 días.
foreach (glob($dir . '/' . date('Y-m-d') . '.log') as $f) unlink($f);
ApiClaves::verificar('presupuestos/list', 'GET');
ok(!is_file($dir . '/' . date('Y-m-d', strtotime('-30 days')) . '.log'), 'se borran los registros de más de 14 días');
foreach (glob($dir . '/*') as $f) unlink($f);
@rmdir($dir);

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
