<?php
// php tests/ApiCatalogoTest.php — la documentación de la API y los contratos con cartera y el frontend.
//
// Falla si:
//   - una ruta de index.php no tiene descripción en ApiDescripciones.php (o sobra una);
//   - la API cambió y no se registró (php tools/api_registrar.php "qué cambió");
//   - cartera o el frontend llaman una ruta que ya no existe o con otro método;
//   - las listas de rutas compartidas no coinciden entre reportes y cartera.
// Las comprobaciones con cartera y el frontend se saltan si esos proyectos no están al lado.
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../CarteraApi.php';
require_once __DIR__ . '/../ApiCatalogo.php';
require_once __DIR__ . '/../ReporteFinanciero.php';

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

$index = (string) file_get_contents(__DIR__ . '/../index.php');
preg_match_all("/^  case '([^']+)':/m", $index, $mm);
$casos = $mm[1];
$rutas = ApiCatalogo::rutas();

// --- Lectura del router
ok(count($rutas) === count(array_unique($casos)), 'se leen todas las rutas de index.php (' . count($rutas) . ')');
ok($rutas['presupuestos/create']['metodos'] === ['POST'] && $rutas['presupuestos/create']['escribe'], 'presupuestos/create: solo POST y escribe datos');
ok($rutas['presupuestos/list']['metodos'] === ['GET'] && !$rutas['presupuestos/list']['escribe'], 'presupuestos/list: solo GET y no escribe');
ok(array_key_exists('year', $rutas['presupuestos/list']['parametros']), 'presupuestos/list lee year');
ok(array_key_exists('id_empleado', $rutas['presupuestos/create']['parametros']), 'presupuestos/create lee id_empleado del cuerpo');
ok(($rutas['reportes/estudios-aseguradoras']['parametros']['year'] ?? null) === "date('Y')", 'se lee el valor por defecto de param()');
ok(($rutas['reportes/despublicaciones']['fijos']['tipo'] ?? null) === 'despublicaciones' && !isset($rutas['reportes/despublicaciones']['parametros']['tipo']), 'un parámetro que fija la ruta no se pide al cliente');
ok(in_array('HistorialAPI::avisos', $rutas['historial']['manejadores'], true), 'se siguen las clases instanciadas en la ruta');
ok(!isset($rutas['compensacion/servicios-arrendatario-indicadores']['parametros']['cartera_db_pass']), 'Compensación ya no acepta credenciales de base de datos por parámetro');
ok(!isset($rutas['compensacion/servicios-arrendatario-indicadores']['parametros']['warning']), 'las asignaciones a la respuesta no se toman como parámetros');
foreach (['api/version', 'api/catalogo', 'api/docs'] as $r) ok(($rutas[$r]['metodos'] ?? null) === ['GET'], "{$r} existe (GET)");

// --- Descripciones
$textos = ApiCatalogo::descripciones();
$sinTexto = array_values(array_diff(array_keys($rutas), array_keys($textos)));
$sobran = array_values(array_diff(array_keys($textos), array_keys($rutas)));
ok(!$sinTexto, 'toda ruta tiene descripción en ApiDescripciones.php' . ($sinTexto ? ': faltan ' . implode(', ', $sinTexto) : ''));
ok(!$sobran, 'no hay descripciones de rutas que ya no existen' . ($sobran ? ': ' . implode(', ', $sobran) : ''));
foreach ($textos as $ruta => $t) {
  foreach (array_keys($t['parametros'] ?? []) as $p) {
    if (isset($rutas[$ruta]) && !array_key_exists($p, $rutas[$ruta]['parametros']) && !preg_match('/^mes_/', $p)) {
      echo "aviso - {$ruta}: se documenta «{$p}», pero el código no lo lee directamente\n";
    }
  }
}

// --- Versión registrada
$estado = ApiCatalogo::estado($rutas);
ok($estado['al_dia'], 'la API está registrada en api_contrato.json (versión ' . $estado['version'] . ')'
  . ($estado['al_dia'] ? '' : ". La API cambió (huella {$estado['huella']}): revisa con «php tools/api_registrar.php --ver» y registra con «php tools/api_registrar.php \"qué cambió\"»"));

// --- Versionado
$antes = ['a' => ['metodos' => ['GET'], 'parametros' => ['year']], 'b' => ['metodos' => ['GET'], 'parametros' => []]];
$mas = $antes + ['c' => ['metodos' => ['GET'], 'parametros' => []]];
ok(ApiCatalogo::siguienteVersion('1.2.3', ApiCatalogo::diferencias($antes, $mas)) === '1.3.0', 'agregar una ruta sube la versión menor');
ok(ApiCatalogo::siguienteVersion('1.2.3', ApiCatalogo::diferencias($antes, ['a' => $antes['a']])) === '2.0.0', 'quitar una ruta sube la versión mayor');
$sinYear = $antes;
$sinYear['a']['parametros'] = [];
ok(ApiCatalogo::siguienteVersion('1.2.3', ApiCatalogo::diferencias($antes, $sinYear)) === '2.0.0', 'quitar un parámetro sube la versión mayor');
$conMes = $antes;
$conMes['a']['parametros'][] = 'month';
ok(ApiCatalogo::siguienteVersion('1.2.3', ApiCatalogo::diferencias($antes, $conMes)) === '1.3.0', 'agregar un parámetro sube la versión menor');

// --- Rutas que usa cartera
foreach (ApiCatalogo::CONSUMIDORES['cartera'] as $r) ok(isset($rutas[$r]), "cartera usa {$r} y existe");
$carteraDir = __DIR__ . '/../../../cartera';
$clienteCartera = $carteraDir . '/app/Services/ReportesApi.php';
if (is_file($clienteCartera)) {
  $codigo = (string) file_get_contents($clienteCartera);
  preg_match('/const RUTAS\s*=\s*\[(.*?)\];/s', $codigo, $m);
  preg_match_all("/'([a-z0-9\/_-]+)'\s*=>\s*'([A-Z]+)'/", $m[1] ?? '', $pares, PREG_SET_ORDER);
  $deCartera = [];
  foreach ($pares as $p) $deCartera[$p[1]] = $p[2];
  $lista = ApiCatalogo::CONSUMIDORES['cartera'];
  sort($lista);
  $claves = array_keys($deCartera);
  sort($claves);
  ok($claves === $lista, 'ReportesApi::RUTAS de cartera coincide con ApiCatalogo::CONSUMIDORES[cartera]');
  foreach ($deCartera as $r => $metodo) ok(in_array($metodo, $rutas[$r]['metodos'] ?? [], true), "cartera llama {$metodo} {$r} y la ruta lo acepta");
} else {
  echo "salta - no está cartera al lado ({$clienteCartera})\n";
}
$servidorCartera = $carteraDir . '/app/Controllers/ReportesApiController.php';
if (is_file($servidorCartera)) {
  $codigo = (string) file_get_contents($servidorCartera);
  preg_match('/const RUTAS\s*=\s*\[(.*?)\];/s', $codigo, $m);
  preg_match_all("/'([a-z0-9\/_-]+)'\s*=>/", $m[1] ?? '', $mm);
  foreach (array_keys(CarteraApi::RUTAS) as $r) ok(in_array($r, $mm[1], true), "la API de cartera tiene la ruta {$r} que usa reportes");
} else {
  echo "salta - no está la API de cartera al lado ({$servidorCartera})\n";
}

// --- Rutas que llaman los paneles comercial e inmobiliario
foreach (ApiCatalogo::CONSUMIDORES_CARPETA as $sistema => $carpeta) {
  $dir = __DIR__ . '/../../../' . $carpeta;
  if (!is_dir($dir . '/src')) {
    echo "salta - no está {$carpeta} al lado\n";
    continue;
  }
  $usadas = [];
  foreach (['src', 'public', 'includes'] as $sub) {
    if (!is_dir("{$dir}/{$sub}")) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$dir}/{$sub}", FilesystemIterator::SKIP_DOTS)) as $archivo) {
      if ($archivo->getExtension() !== 'php') continue;
      if (preg_match_all("/'route'\s*=>\s*'([a-z0-9\/_-]+)'/", (string) file_get_contents($archivo->getPathname()), $mm)) {
        foreach ($mm[1] as $r) $usadas[$r] = true;
      }
    }
  }
  $usadas = array_keys($usadas);
  sort($usadas);
  $lista = ApiCatalogo::CONSUMIDORES[$sistema];
  sort($lista);
  ok($usadas === $lista, "ApiCatalogo::CONSUMIDORES[{$sistema}] coincide con lo que llama su código" . ($usadas === $lista ? '' : ': el código usa ' . implode(', ', $usadas)));
  foreach ($usadas as $r) ok(isset($rutas[$r]), "{$sistema} usa {$r} y existe");
}

// --- Rutas confirmadas para un consumidor que todavía no las llama
foreach (ApiCatalogo::CONSUMIDORES_PREVISTOS as $sistema => $lista) {
  foreach ($lista as $r) {
    ok(isset($rutas[$r]) && in_array('GET', $rutas[$r]['metodos'], true), "{$sistema} tiene confirmada GET {$r}");
    ok(empty($rutas[$r]['escribe']), "{$r} (prevista para {$sistema}) es de solo lectura");
  }
}

// --- Rutas que llama el frontend
$frontend = __DIR__ . '/../../frontend/src';
if (is_dir($frontend)) {
  $llamadas = [];
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($frontend, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $archivo) {
    if (!preg_match('/\.(js|jsx|ts|tsx)$/', $archivo->getFilename())) continue;
    $codigo = (string) file_get_contents($archivo->getPathname());
    if (preg_match_all('/route(?:=|:\s*["\'`])([a-z][a-z0-9\/_-]*[a-z0-9])/', $codigo, $mm)) {
      foreach ($mm[1] as $r) $llamadas[$r][] = basename($archivo->getPathname());
    }
  }
  $rotas = [];
  foreach ($llamadas as $r => $donde) if (!isset($rutas[$r])) $rotas[] = $r . ' (' . implode(', ', array_unique($donde)) . ')';
  ok(!$rotas, 'el frontend solo llama rutas que existen (' . count($llamadas) . ')' . ($rotas ? ': ' . implode('; ', $rotas) : ''));
} else {
  echo "salta - no está el frontend al lado\n";
}

// --- Cliente de la API de cartera (sin red)
CarteraApi::$transporte = function ($url, $cabeceras) {
  if (strpos($url, 'ruta=financiero%2Fresumen') === false) return [500, '{}'];
  return [200, json_encode([
    'ok' => true,
    'creditos' => [['year' => '2026', 'month' => '1', 'budget_count' => '3.00', 'placed_count' => '2.00', 'budget_value' => '10.50', 'placed_value' => '9.00']],
    'creditos_actualizado' => '2026-12-01 10:00:00',
    'cuentas' => [
      '42100502' => ['nombre' => 'Intereses', 'filas' => [['year' => '2026', 'month' => '1', 'budget' => '5', 'income' => '4.5']]],
      '42100501' => ['nombre' => 'Incumplimiento', 'filas' => []],
    ],
    'cuentas_actualizado' => '2026-12-02 10:00:00',
  ])];
};
$sinClave = false;
try { CarteraApi::get('financiero/resumen', ['anio' => 2026]); } catch (RuntimeException $e) { $sinClave = true; }
ok($sinClave, 'sin CARTERA_API_CLAVE no se llama a cartera (se usa la base de datos)');
define('CARTERA_API_CLAVE', 'clave-de-prueba');
$f = ReporteFinanciero::desdeCarteraApi(2026);
ok($f['connection_source'] === 'cartera_api' && $f['success'] === true && $f['error'] === false, 'reportes/financiero desde la API de cartera marca su origen');
ok($f['credits']['monthly'][0]['placed_value'] === 9.0 && $f['credits']['monthly'][0]['month'] === 1, 'las cifras de cartera llegan como números');
ok($f['income']['catalog_label'] === 'Intereses' && $f['breach_income']['monthly'] === [], 'cuentas de intereses e incumplimiento en su lugar');
$cabecera = null;
CarteraApi::$transporte = function ($url, $cabeceras) use (&$cabecera) { $cabecera = $cabeceras; return [401, '{"ok":false,"message":"Clave inválida."}']; };
$mensaje = '';
try { CarteraApi::get('compensacion/indicadores', ['anio' => 2026, 'mes' => 1]); } catch (RuntimeException $e) { $mensaje = $e->getMessage(); }
ok(in_array('X-Reportes-Clave: clave-de-prueba', $cabecera, true), 'la clave viaja en la cabecera X-Reportes-Clave');
ok(strpos($mensaje, '401') !== false && strpos($mensaje, 'Clave inválida') !== false, 'un rechazo de cartera se informa con su código y mensaje');
$malaRuta = false;
try { CarteraApi::get('otra/ruta'); } catch (InvalidArgumentException $e) { $malaRuta = true; }
ok($malaRuta, 'solo se llaman rutas de cartera documentadas en CarteraApi::RUTAS');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
