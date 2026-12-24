<?php
// php tests/DemandaTerritorioTest.php — en qué territorio está cada búsqueda y sus rangos (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$T = 'DemandaTerritorio';
$id = fn($n) => BarriosMapa::poligono($n)[0];
// Un punto claramente dentro de un barrio: el centro de una rejilla que no quede en el borde.
$dentro = function (string $n) use ($T, $id) {
  $c = $T::territorios()[$id($n)]['caja'];
  for ($i = 1; $i < 20; $i++) for ($j = 1; $j < 20; $j++) { $p = [$c[1] + ($c[3] - $c[1]) * $i / 20, $c[0] + ($c[2] - $c[0]) * $j / 20]; if ($T::punto(...$p)[0] === $id($n)) return $p; }
};
$manga = $dentro('Manga');
$crespo = $dentro('Crespo');

// Ubicar un nombre
ok(count($T::territorios()) === 205 && $T::enPunto(...$manga) === $id('Manga'), 'el punto cae en su barrio');
ok($T::ubicar('Manga')['estado'] === 'coincidencia_exacta' && $T::ubicar('Bosque')['id_poligono'] === $id('El Bosque') && $T::ubicar('Bosque')['estado'] === 'alias_aprobado', 'Bosque es El Bosque, no Alto Bosque ni Nuevo Bosque');
ok($T::ubicar('Juan 23')['id_poligono'] === $id('Juan XXIII') && $T::ubicar('Olaya')['estado'] === 'aproximada', 'Juan 23 es Juan XXIII; Olaya es aproximado');
$x = $T::ubicar('Turbaco');
ok($x['estado'] === 'otro_municipio' && $x['municipio']['codigo_dane'] === '13836' && $x['id_poligono'] === null, 'Turbaco es otro municipio');
ok($T::ubicar('Pradera')['estado'] === 'sector_pendiente' && $T::ubicar('Pradera')['id_poligono'] === null, 'Pradera no se cambia por El Prado');
ok($T::ubicar('Paseo Bolivar')['id_poligono'] === null, 'Paseo Bolívar no se cambia por Piedra de Bolívar');
$x = $T::ubicar('Paseo Bolivar', [], [$manga]);
ok($x['estado'] === 'observada' && $x['id_poligono'] === $id('Manga'), 'con el punto de su anuncio, el territorio donde cae');
ok($T::ubicar('Cielo mar', [], [$manga, $crespo])['estado'] === 'ambiguo', 'dos anuncios en territorios distintos: ambiguo');
ok($T::ubicar('Cielo mar', [], [[null, null]])['estado'] === 'sector_pendiente' && strpos($T::ubicar('Cielo mar', [], [[null, null]])['motivo'], 'coordenadas') !== false, 'sin coordenadas queda pendiente y dice por qué');
$x = $T::ubicar('Zona norte', [], [$crespo]);
ok($x['estado'] === 'zona_amplia' && $x['id_poligono'] === null && $x['observados'] === [$id('Crespo')], 'la zona amplia no se asigna; el barrio del anuncio va aparte');
$borde = null;
foreach ($T::territorios()[$id('Manga')]['anillos'][0][0] as [$lng, $lat]) if (($p = $T::punto($lat + 0.00001, $lng))[1] === 'punto_en_el_borde' || ($p = $T::punto($lat, $lng + 0.00001))[1] === 'punto_en_el_borde') { $borde = $p; break; }
ok($borde === null || $borde[0] === null, 'en el borde de dos territorios no se elige ninguno');
ok($T::punto('10,42', '-75,53')[1] !== 'sin_coordenadas' && $T::punto('0', '0')[1] === 'sin_coordenadas', 'coma decimal y coordenadas en cero');

// Decisiones del equipo
$d = fn($n, $dec, $p = '', $m = '') => ['nombre' => $n, 'municipio' => $m, 'decision' => $dec, 'id_poligono' => $p, 'fuente' => 'ficha', 'id_empleado' => '1', 'fecha' => '1800000000'];
$dec = $T::decisiones([$d('Pradera', 'barrio', $id('Manga')), $d('Villa Grande', 'otro_municipio', '', 'Turbaco'), $d('Contadora', 'barrio', $id('Crespo')), $d('CONTADORA', 'revertida'), $d('Otro', 'barrio', 'no-existe')]);
ok($T::ubicar('pradera', $dec)['estado'] === 'alias_aprobado' && $T::ubicar('pradera', $dec)['id_poligono'] === $id('Manga'), 'lo aprobado se aplica');
ok($T::ubicar('Villa grande', $dec)['municipio'] === ['codigo_dane' => '13836', 'nombre' => 'Turbaco'], 'aprobado como otro municipio');
ok($T::ubicar('Contadora', $dec)['estado'] === 'sector_pendiente' && !isset($dec['otro']), 'revertida deja de aplicarse; un polígono que no existe no se acepta');

// Qué dice cada búsqueda
$dem = fn($x) => $x + ['barrios_pedidos' => [], 'preferencia_barrio' => 'no_registrada', 'extraidos_de_texto' => [], 'tipo_inmueble' => null, 'tipo_inmueble_consultado' => null, 'barrio_inmueble_consultado' => null];
$nota = fn($b, $f = '2026-01-10') => ['campo' => 'barrio_pedido', 'valor' => $b, 'fecha' => $f];
$anuncio = $dem(['barrio_inmueble_consultado' => 'Manga', 'tipo_inmueble_consultado' => 'Casa']);
$l = $T::lugares([['demanda' => $anuncio, 'punto' => $manga], ['demanda' => $dem(['barrios_pedidos' => ['Crespo'], 'tipo_inmueble' => 'Apartamento']), 'punto' => null]], '2026-01-31');
ok($l['fuente'] === 'declarada' && $l['lugares'] === ['crespo' => 'Crespo'] && $l['tipo'] === 'Apartamento', 'lo declarado gana al anuncio');
$l = $T::lugares([['demanda' => ['extraidos_de_texto' => [$nota('Manga'), $nota('Pie de la Popa', '2026-03-01')]] + $anuncio, 'punto' => $crespo]], '2026-01-31');
ok($l['fuente'] === 'notas' && $l['lugares'] === ['manga' => 'Manga'] && $l['puntos'] === [], 'las notas ganan al anuncio y no cuentan las posteriores al período');
ok($T::lugares([['demanda' => ['preferencia_barrio' => 'sin_preferencia'] + $anuncio, 'punto' => $manga]])['lugares'] === [], 'le sirve cualquiera: sin zona');
$c = $T::clasificar($T::lugares([['demanda' => $anuncio, 'punto' => $manga], ['demanda' => $anuncio, 'punto' => $manga]]));
ok($c['clase'] === 'zona_unica' && count($c['lugares']) === 1 && $c['fuente'] === 'anuncio', 'dos tareas con el mismo anuncio: una búsqueda en un barrio');
$c = $T::clasificar(['fuente' => 'declarada', 'lugares' => ['bosque' => 'Bosque', 'el bosque' => 'El Bosque'], 'puntos' => [], 'tipo' => null, 'preferencia' => 'expresada']);
ok($c['clase'] === 'zona_unica' && $c['nombres'] === 2, 'dos nombres del mismo barrio son uno');

// Rangos con enteros
ok($T::banda(1, 101) === 'lt1' && $T::banda(1, 100) === '1to3' && $T::banda(3, 100) === 'gte3' && $T::banda(2, 100) === '1to3' && $T::banda(29, 1000) === '1to3', 'límites exactos de 1 % y 3 %');
ok($T::banda(0, 100) === null && $T::banda(5, 0) === null, 'sin búsquedas o con base cero no hay rango');

// Agregado
$b = function ($lugares, $fuente = 'declarada', $cerrada = false, $tipo = 'Casa') use ($T, $dec) {
  $k = []; foreach ($lugares as $n) $k[OfertaCobertura::claveBarrio($n)] = $n;
  return $T::clasificar(['fuente' => $fuente, 'lugares' => $k, 'puntos' => [], 'tipo' => $tipo, 'preferencia' => $lugares ? 'expresada' : 'sin_preferencia'], $dec) + ['cerrada' => $cerrada];
};
$bs = [1 => $b(['Manga'], 'declarada', true), 2 => $b(['Manga'], 'notas'), 3 => $b(['Pradera'], 'notas'), 4 => $b(['Bosque'], 'anuncio'), 5 => $b(['Turbaco'], 'anuncio'), 6 => $b(['Turbaco'], 'notas'), 7 => $b(['Manga', 'Crespo']), 8 => $b([])];
$a = $T::agregar($bs, [$id('Crespo') => 4]);
ok($a['base'] === ['busquedas' => 8, 'zona_unica' => 6, 'ubicadas' => 4, 'pendientes' => 2, 'con_alternativas' => 1, 'sin_zona' => 1, 'sin_preferencia' => 1], 'la base cuadra: zona única + alternativas + sin zona');
$por = array_column($a['territorios'], null, 'id_poligono');
ok($por[$id('Manga')]['busquedas'] === 3 && $por[$id('Manga')]['cierres_vinculados'] === 1 && $por[$id('Manga')]['en_alternativas'] === 1 && $por[$id('Manga')]['participacion_pct'] === 50.0, 'Manga suma lo aprobado y no lo de las alternativas');
ok($por[$id('Crespo')]['busquedas'] === 0 && $por[$id('Crespo')]['oferta_hoy'] === 4 && $por[$id('Crespo')]['banda'] === null, 'un barrio con oferta y sin demanda no entra en ningún rango');
ok(array_sum(array_column($a['bandas'], 'busquedas')) === 6 && $a['bandas']['unmatched'] === ['nombre' => 'Sin coincidencia', 'zonas' => 1, 'busquedas' => 2], 'los rangos y los pendientes suman la base');
ok($a['pendientes'][0]['nombre'] === 'Turbaco' && $a['pendientes'][0]['fuentes'] === ['declarada' => 0, 'notas' => 1, 'anuncio' => 1], 'los pendientes dicen de dónde salen');
ok(json_encode($T::agregar($bs)) === json_encode($T::agregar($bs)) && $T::agregar([])['base']['zona_unica'] === 0, 'repetir da lo mismo y sin búsquedas no falla');
ok($a['sin_demanda_identificada'] === 203, 'polígonos sin demanda identificada');

$an = fn($p) => $T::clasificar(['fuente' => 'anuncio', 'lugares' => ['cielo mar' => 'Cielo mar'], 'puntos' => ['cielo mar' => [$p]], 'tipo' => null, 'preferencia' => 'no_registrada']);
$a = $T::agregar([1 => $an($crespo), 2 => $an([null, null]), 3 => $an(['11,9', '-74,0'])]);
ok(count($a['pendientes']) === 1 && $a['pendientes'][0]['busquedas'] === 2 && $a['pendientes'][0]['motivo'] === $T::VARIOS_MOTIVOS && $a['pendientes'][0]['observados'] === [['id_poligono' => $id('Crespo'), 'nombre' => 'Crespo']] && $a['base']['ubicadas'] === 1, 'un nombre pendiente sale una vez y dice dónde cayeron sus otros anuncios');

// El directorio toma lo aprobado (Gestión Financiera ya lee esas correspondencias)
$x = BarriosMapa::cruzar([['id' => 1, 'barrio' => 'Pradera', 'ciudad' => 'Cartagena'], ['id' => 2, 'barrio' => 'Zona norte', 'ciudad' => 'Cartagena']], $dec + $T::decisiones([$d('Cielo mar', 'barrio', $id('Crespo'))]));
ok($x['por'][$id('Manga')][0]['correspondencia'] === 'aprobada' && $x['por'][$id('Crespo')][0]['id'] === null && $x['sin_poligono'][0]['motivo'] === 'zona_amplia', 'barrios/poligonos entrega los nombres aprobados');

// Buscar barrios en el texto: más rápido y con el mismo resultado
$cat = ['Manga', 'Centro', 'El Bosque', 'Pie de la Popa', 'Bosque', 'Sur'];
ok(array_column(DemandaArriendo::extraerBarrios('Busca en el barrio Manga o por el BOSQUE; no en mangas', $cat), 'valor') === ['Manga', 'El Bosque', 'Bosque'], 'barrios nombrados en el texto');
ok(array_column(DemandaArriendo::extraerBarrios('Vive en (Bocagrande), le sirve pie de la popa/manga. ¿Centro? supercentro', ['Centro', 'Pie de la Popa', 'Manga', 'Bocagrande', 'Popa', 'Gran']), 'valor') === ['Centro', 'Pie de la Popa', 'Manga', 'Bocagrande', 'Popa'], 'en el orden del catálogo y junto a signos');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
