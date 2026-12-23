<?php
// php tests/BarriosMapaTest.php — barrios oficiales con su polígono (sin base de datos). Compara con el panel comercial si está al lado.
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../BarriosMapa.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$mapa = BarriosMapa::mapa();
$ids = $malos = [];
foreach ($mapa['features'] as $f) {
  $ids[] = $f['properties']['codigo'];
  $g = $f['geometry'];
  if (!in_array($g['type'], ['Polygon', 'MultiPolygon'], true)) { $malos[] = $f['properties']['nombre']; continue; }
  foreach ($g['type'] === 'Polygon' ? [$g['coordinates']] : $g['coordinates'] as $poligono) foreach ($poligono as $anillo) {
    if (count($anillo) < 4 || $anillo[0] !== end($anillo)) $malos[] = $f['properties']['nombre'] . ' (anillo abierto)';
    foreach ($anillo as [$lon, $lat]) if ($lon < -76.3 || $lon > -75.2 || $lat < 9.9 || $lat > 10.9) { $malos[] = $f['properties']['nombre'] . " ({$lon}, {$lat})"; break; }
  }
}
ok(count($ids) === 205 && count(array_unique($ids)) === 205, '205 territorios con identificador único');
ok($malos === [], 'polígonos cerrados, en longitud y latitud, dentro de Cartagena: ' . implode('; ', array_slice($malos, 0, 3)));

ok((BarriosMapa::poligono('MANGA')[1] ?? null) === 'nombre' && BarriosMapa::poligono('Castillo Grande')[1] === 'equivalente' && BarriosMapa::poligono('Olaya')[1] === 'aproximada', 'mismo nombre, equivalente y aproximada');
ok(BarriosMapa::poligono('Castillo Grande')[0] === BarriosMapa::poligono('Castillogrande')[0], 'dos formas de escribirlo, un polígono');
ok(BarriosMapa::poligono('Barrio inventado') === null && BarriosMapa::poligono('') === null, 'sin correspondencia no se inventa');

$x = BarriosMapa::cruzar([['id' => 1, 'barrio' => 'Manga', 'ciudad' => 'Cartagena'], ['id' => 2, 'barrio' => 'Castillo grande', 'ciudad' => ''], ['id' => 3, 'barrio' => 'Castillogrande', 'ciudad' => 'Cartagena de Indias'],
  ['id' => 4, 'barrio' => 'Centro', 'ciudad' => 'Barranquilla'], ['id' => 5, 'barrio' => 'Zona norte', 'ciudad' => 'Cartagena'], ['id' => 6, 'barrio' => 'Turbaco', 'ciudad' => 'Cartagena'], ['id' => 7, 'barrio' => 'Zarabanda', 'ciudad' => 'Cartagena']]);
ok(array_column($x['sin_poligono'], 'motivo', 'id') === [4 => 'fuera_de_cartagena', 5 => 'sin_correspondencia', 6 => 'fuera_de_cartagena'], 'dice por qué no tienen polígono');
ok(array_column($x['por'][BarriosMapa::poligono('Castillogrande')[0]], 'id') === [2, 3] && array_column($x['aproximados'], 'id') === [7], 'un polígono con dos barrios del directorio, y los aproximados aparte');
foreach ($mapa['features'] as $f) if ($f['properties']['nombre'] === 'Manga') $manga = $f;
$f = BarriosMapa::feature($manga, $x['por'][$manga['properties']['codigo']], false);
ok($f['properties']['barrio_ids'] === [1] && $f['properties']['claves'] === ['manga'] && $f['geometry'] === null && $f['properties']['municipio']['codigo_dane'] === '13001', 'polígono con su barrio y sin geometría si no se pide');

$panel = __DIR__ . '/../../../control-servicios-comerciales/';
if (is_file($panel . 'public/assets/data/cartagena-barrios.geojson')) {
  ok(json_decode(file_get_contents($panel . 'public/assets/data/cartagena-barrios.geojson'), true) === $mapa, 'el mapa es el mismo del panel (si cambió, copiarlo a barrios_poligonos.geojson y subir VERSION_MAPA)');
  $php = file_get_contents($panel . 'src/Commercial/Tools/PropertyMapService.php');
  preg_match_all("/^    '([a-z0-9 ]+)' => '([a-z0-9 ]+)',$/m", substr($php, strpos($php, 'const ALIASES'), 2500), $m, PREG_SET_ORDER);
  $suyos = array_column($m, 2, 1);
  $mios = BarriosMapa::EQUIVALENTES + BarriosMapa::APROXIMADOS;
  ksort($suyos);
  ksort($mios);
  ok($suyos === $mios, 'los nombres equivalentes son los del panel');
}

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "BarriosMapaTest: todo bien\n";
