<?php
// php tests/ClubPphFichaTest.php - Padrón del Club PPH y qué falta en sus fichas (sin base de datos).
date_default_timezone_set('America/Bogota');
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require_once __DIR__ . '/../helpers.php';
require __DIR__ . '/../ClubPphFicha.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$C = 'ClubPphFicha';

// ---- Los mismos casos que prueba el panel
foreach ($C::reglas()['casos'] as $c) {
  $f = $c['ficha'];
  $f['cumpleanos'] = $f['cumpleanos'] === '' ? '0' : (string) strtotime($f['cumpleanos'] . ' 00:00:00');
  // En el archivo, la respuesta lleva el dato que confirmó; guardada va su huella.
  $dijo = array_map(fn($x) => [$x[0], $x[1] === '' ? '' : $C::huella($x[1])], $c['respuestas'] ?? []);
  $r = $C::evaluar($f, strtotime($c['hoy'] . ' 10:00:00'), $dijo);
  ok($c['caso'], [$r['faltan'], $r['motivo'], array_intersect_key($r['campos'], $c['estados']) == $c['estados']], [$c['faltan'], $c['motivo'], true]);
}
$panel = __DIR__ . '/../../../control-servicios-comerciales/resources/club-pph/ficha.json';
if (is_file($panel)) ok('las reglas son las del panel', file_get_contents($panel) === file_get_contents($C::ARCHIVO), true);

// ---- Padrón
$ahora = strtotime('2026-12-26 10:00:00');
$n = 0;
$ficha = function (array $x = []) use (&$n) {
  $n++;
  return $x + ['cct_status' => 'publish', 'fecha' => (string) strtotime('2026-05-01'), 'nombre' => 'Persona Reservada ' . $n, 'cargo' => 'Portero', 'telefono' => '30055500' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'indicativo' => '+57', 'correo' => "reservado{$n}@example.test", 'documento' => '0', 'sexo' => 'Masculino',
    'cumpleanos' => (string) strtotime('1990-03-15'), 'barrio_residencia' => 'Ternera', 'municipio' => 'Cartagena', 'nombre_copropiedad' => 'Edificio Mar', 'barrio_copropiedad' => 'Manga', 'activo' => 'Si', 'tiene_tarjeta' => 'Si', 'informacion_completa' => 'No'];
};
$barrios = [['id' => 9, 'barrio' => 'Manga'], ['id' => 26, 'barrio' => 'Castillogrande'], ['id' => 127, 'barrio' => 'Ternera'], ['id' => 208, 'barrio' => 'Parque Heredia']];
$fichas = [];
for ($i = 0; $i < 10; $i++) $fichas[] = $ficha(['cumpleanos' => $i < 5 ? '0' : ($i < 7 ? (string) strtotime('1961-05-02') : (string) strtotime('1990-03-15')), 'tiene_tarjeta' => $i < 5 ? 'No' : 'Si']);
for ($i = 0; $i < 6; $i++) $fichas[] = $ficha(['nombre_copropiedad' => 'Conjunto Candil Parque Heredia', 'barrio_copropiedad' => $i < 5 ? 'Ternera' : 'Parque Heredia']);
for ($i = 0; $i < 6; $i++) $fichas[] = $ficha(['nombre_copropiedad' => 'Torre ' . ($i % 2), 'barrio_copropiedad' => $i % 2 ? 'Castillo Grande' : 'Castillogrande', 'telefono' => $i < 2 ? '3009990000' : '300888000' . $i]);
for ($i = 0; $i < 5; $i++) $fichas[] = $ficha(['cargo' => 'Familiar', 'nombre_copropiedad' => '', 'barrio_copropiedad' => '', 'documento' => $i < 3 ? '11223344' : ($i === 3 ? '99887766' : '0'), 'activo' => 'No']);
$dec = [['clave' => 'conjunto candil parque heredia', 'decision' => 'ubicar', 'id_barrio' => '127'], ['clave' => 'conjunto candil parque heredia', 'decision' => 'ubicar', 'id_barrio' => '208']];
$r = $C::resumen($fichas, $barrios, $dec, [], $ahora);
$por = fn(array $x) => array_column($x['items'], 'fichas', 'nombre');
ok('fichas, activas e inactivas', [$r['padron']['fichas'], $r['padron']['activas'], $r['padron']['inactivas']], [27, 22, 5]);
ok('barrio de trabajo: la última decisión y las dos formas de Castillogrande', $por($r['padron']['por_barrio_trabajo']), ['Manga' => 10, 'Castillogrande' => 6, 'Parque Heredia' => 6]);
ok('a los familiares no les aplica', [$r['padron']['por_barrio_trabajo']['no_aplican'], $r['padron']['por_barrio_trabajo']['sin_asignar']], [5, 0]);
ok('residencia aparte del trabajo', $por($r['padron']['por_barrio_residencia']), ['Ternera' => 27]);
ok('sin decisiones, un barrio con una sola ficha no se muestra solo', $C::resumen($fichas, $barrios, [], [], $ahora)['padron']['por_barrio_trabajo']['grupos_pequenos']['grupos'], 2);
ok('deshacer una decisión la quita', $C::vigentes(array_merge($dec, [['clave' => 'conjunto candil parque heredia', 'decision' => 'revertir', 'id_barrio' => '0']])), []);
ok('conjuntos chicos juntos', [$por($r['padron']['por_conjunto']), $r['padron']['por_conjunto']['grupos_pequenos']['grupos'], $r['padron']['por_conjunto']['grupos_pequenos']['fichas']], [['Edificio Mar' => 10, 'Conjunto Candil Parque Heredia' => 6], 2, 6]);
ok('identidad: solo el documento une, y un grupo de 1 a 4 sale null', $r['padron']['identidad'], ['afiliaciones' => 27, 'personas_unicas_resueltas' => null, 'duplicados_por_documento' => null, 'identidad_por_verificar' => 23, 'telefonos_repetidos' => ['telefonos' => null, 'fichas' => null]]);
$q = $r['calidad'];
ok('alertas', [$q['con_alerta'], $q['sin_alerta'], $q['por_motivo']['falta_un_dato_indispensable'], $q['por_motivo']['solo_campos_sin_respuesta']], [5, 22, 0, 5]);
ok('faltantes a la vez, sin sumar dos veces', $q['faltantes_simultaneos']['items'], [['campos' => ['cumpleanos'], 'fichas' => 5]]);
ok('la tarjeta no causa la alerta', $q['tarjeta_fisica'], ['entregada' => 22, 'sin_entregar' => 5, 'sin_entregar_y_sin_alerta' => 0]);
ok('la marca de antes y lo que el listado ocultaba', [$q['marca_anterior']['con_marca'], $q['marca_anterior']['sin_cumpleanos'], $q['marca_anterior']['sin_cumpleanos_en_el_listado']], [27, 5, 7]);
$campo = array_column($q['por_campo'], null, 'campo');
ok('el correo no causa alerta y nada está confirmado todavía', [$campo['correo']['causa_alerta'], $campo['correo']['sin_verificar'], $campo['correo']['confirmado']], [false, 27, 0]);

// ---- Dos consultas: por texto y por barrio
$x = $C::resumen($fichas, $barrios, $dec, ['texto' => 'Parque Heredia'], $ahora);
ok('por texto: conjunto o barrio', $x['padron']['fichas'], 6);
ok('por barrio oficial', $C::resumen($fichas, $barrios, $dec, ['barrio_id' => 26], $ahora)['padron']['fichas'], 6);
ok('por barrio donde viven', $C::resumen($fichas, $barrios, $dec, ['barrio_id' => 9, 'territorio' => 'residencia'], $ahora)['padron']['fichas'], 0);
ok('un nombre no se puede buscar', $C::resumen($fichas, $barrios, $dec, ['texto' => 'Persona Reservada 1'], $ahora)['padron']['fichas'], 0);
ok('grupo muy chico: ni el total', $C::resumen(array_slice($fichas, 0, 3), $barrios, [], [], $ahora)['padron']['fichas'], null);
ok('quienes entraron después no cuentan', $C::resumen(array_merge($fichas, [$ficha(['fecha' => (string) strtotime('2026-12-27')])]), $barrios, $dec, ['alta_hasta' => $ahora], $ahora)['padron']['fichas'], 27);
$uno = $C::resumen(array_merge(array_slice($fichas, 0, 5), [$ficha(['activo' => 'No'])]), $barrios, [], [], $ahora)['padron'];
ok('lo que se sabría por resta tampoco sale', [$uno['fichas'], $uno['activas'], $uno['inactivas']], [6, null, null]);
$uno = array_column($C::resumen(array_merge(array_slice($fichas, 0, 9), [$ficha(['telefono' => '12'])]), $barrios, [], [], $ahora)['calidad']['por_campo'], null, 'campo')['telefono'];
ok('ni restando los otros estados de un campo', [$uno['ausente'], $uno['formato_invalido'], $uno['sin_verificar']], [0, null, null]);
ok('sin datos personales', preg_match('/Reservada|reservado|300555|3009990000|11223344/', json_encode($r)), 0);
ok('del período, lo chico junto', $C::juntarPequenos([['barrio' => 'Manga', 'total' => '9'], ['barrio' => 'A', 'total' => '1'], ['barrio' => 'B', 'total' => '2']], 'barrio'), [['barrio' => 'Manga', 'total' => '9'], ['barrio' => 'Otros con menos de 5', 'total' => '3', 'grupos' => 2]]);

echo $fallas ? "\n{$fallas} falla(s)\n" : "Todo bien\n";
exit($fallas ? 1 : 0);
