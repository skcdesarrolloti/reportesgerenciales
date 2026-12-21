<?php
// php tests/OfertaCoberturaTest.php — cobertura histórica de la oferta y demanda por barrio (sin base de datos).
date_default_timezone_set('America/Bogota');
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../OfertaCobertura.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => SkcColombiaBusinessCalendar::timestamp($f);
$OC = 'OfertaCobertura';
$nov = $ts('2026-11-30 23:59:59');
$dic = $ts('2026-12-31 23:59:59');

// --- Claves y modalidades
ok($OC::claveBarrio('Castillo Grande') === 'castillogrande' && $OC::claveBarrio(' Castillogrande ') === 'castillogrande', 'Castillo Grande y Castillogrande son el mismo barrio');
ok($OC::claveBarrio('Manga') === 'manga' && $OC::claveBarrio('El  Cabrero') === 'el cabrero', 'clave sin mayúsculas ni espacios de más');
ok($OC::modalidad('Arriendo') === 'arriendo' && $OC::modalidad('Venta') === 'venta', 'arriendo y venta');
ok($OC::modalidad('Arriendo/Venta') === 'mixta' && $OC::modalidad('Arriendo y Venta') === 'mixta' && $OC::modalidad('Arriendo-Venta') === 'mixta', 'la modalidad mixta es una sola');
ok($OC::modalidad('Permuta') === null, 'otra modalidad no cuenta');

// --- Eventos del historial del inmueble
ok($OC::eventoHistorial('Publicado', 'El inmueble ha sido publicado.')['tipo'] === 'publicacion', 'Publicado = publicación');
ok($OC::eventoHistorial('Despublicado', 'El inmueble ha sido despublicado como Arrendado. Motivo: x.') === ['tipo' => 'retiro', 'motivo' => 'Arrendado'], 'Despublicado = retiro con su estado');
ok($OC::eventoHistorial('Cambio de estado', 'Cambio de estado del inmueble: "Publico" → "Ocupado".') === ['tipo' => 'retiro', 'motivo' => 'Ocupado'], 'cambio a Ocupado = retiro');
ok($OC::eventoHistorial('Cambio de estado', 'Cambio de estado del inmueble: "Ocupado" → "Publico".')['tipo'] === 'publicacion', 'cambio a Público = publicación');
ok($OC::eventoHistorial('Destacado', 'x') === null, 'otro reporte no es evento');

// --- Intervalos y situación al corte
$ret = fn($f, $m = 'Arrendado', $fuente = 'despublicaciones') => ['ts' => $ts($f), 'tipo' => 'retiro', 'motivo' => $m, 'fuente' => $fuente];
$pub = fn($f, $fuente = 'historial_del_inmueble') => ['ts' => $ts($f), 'tipo' => 'publicacion', 'motivo' => null, 'fuente' => $fuente];
// Publicado en marzo, retirado el 10 de diciembre (ya no es público).
$i1 = $OC::intervalos($ts('2026-03-01 09:00:00'), [$ret('2026-12-10 10:00:00')], 'Arrendado');
ok(count($i1) === 1 && $i1[0]['fin'] === $ts('2026-12-10 10:00:00'), 'un intervalo de marzo al 10 de diciembre');
ok($OC::alCorte($i1, $nov) === 'disponible', 'retirado en diciembre: aparece en noviembre');
ok($OC::alCorte($i1, $dic) === 'no', 'retirado en diciembre: no aparece a fin de diciembre');
// El mismo retiro en despublicaciones y en el historial: uno solo.
$i2 = $OC::intervalos($ts('2026-03-01 09:00:00'), [$ret('2026-12-10 10:00:00'), $ret('2026-12-10 10:00:05', 'Arrendado', 'historial_del_inmueble')], 'Arrendado');
ok(count($i2) === 1, 'un retiro registrado dos veces es uno');
// Republicado después del corte: fecha_publicacion = enero, pero estuvo publicado de marzo a diciembre.
$i3 = $OC::intervalos($ts('2027-01-05 09:00:00'), [$pub('2026-03-01 09:00:00'), $ret('2026-12-10 10:00:00')], 'Publico');
ok(count($i3) === 2 && $OC::alCorte($i3, $nov) === 'disponible', 'republicado después del corte: estaba publicado en noviembre');
// Retiro sin publicación conocida antes: inicio desconocido.
$i4 = $OC::intervalos(null, [$ret('2026-12-10 10:00:00')], 'Arrendado');
ok($i4[0]['inicio'] === null && $OC::alCorte($i4, $nov) === 'incierto', 'sin fecha de publicación: incierto, no cero');
// Público hoy, publicado antes del corte y sin retiros: disponible.
$i5 = $OC::intervalos($ts('2026-10-01 09:00:00'), [], 'Publico');
ok($i5[0]['vigente'] && $OC::alCorte($i5, $nov) === 'disponible', 'publicado y vigente');
ok($OC::alCorte($i5, $ts('2026-09-30 23:59:59')) === 'no', 'publicado después del corte: no');
// Ya no es público y no hay registro del retiro: fin desconocido.
$i6 = $OC::intervalos($ts('2026-10-01 09:00:00'), [], 'Ocupado');
ok($i6[0]['fin_desconocido'] && $OC::alCorte($i6, $nov) === 'incierto', 'retiro sin registro: incierto');
// Público hoy sin fecha de publicación tras un retiro posterior al corte: no se sabe si estaba en noviembre.
$i7 = $OC::intervalos(null, [$pub('2026-01-01 09:00:00'), $ret('2026-06-01 10:00:00')], 'Publico');
ok($OC::alCorte($i7, $nov) === 'incierto', 'republicado sin fecha: incierto');

// --- Contrato al corte (fecha de contrato y de entrega por separado)
$c = ['id' => 1, 'fecha' => $ts('2026-10-20 10:00:00'), 'inicio' => $ts('2026-11-01 00:00:00'), 'fin' => $ts('2027-10-31 00:00:00'),
  'entrega' => $ts('2026-11-03 10:00:00'), 'recibo' => null, 'estado' => 'Entregado'];
ok($OC::contratoAlCorte([$c], $nov)['id'] === 1, 'entregado antes del corte y no recibido: arrendado');
ok($OC::contratoAlCorte([$c], $ts('2026-11-02 23:59:59')) === null, 'firmado pero no entregado: aún no arrendado');
ok($OC::contratoAlCorte([['recibo' => $ts('2026-11-20 00:00:00')] + $c], $nov) === null, 'recibido antes del corte: ya no arrendado');
ok($OC::contratoAlCorte([['estado' => 'Desistido'] + $c], $nov) === null, 'contrato desistido no ocupa');

// --- Días publicados
$d = $OC::diasPublicado($i1, $ts('2026-11-01 00:00:00'), $nov);
ok($d['dias'] === 30.0 && !$d['incierto'], 'noviembre completo publicado: 30 días');
ok($OC::diasPublicado($i4, $ts('2026-11-01 00:00:00'), $nov) === ['dias' => null, 'incierto' => true], 'sin inicio conocido: días inciertos y null, nunca cero');

// --- Ocupación y muestra mínima del mapa
ok($OC::ocupacion(3, 1) === 25.0 && $OC::ocupacion(0, 0) === null, 'ocupación = arrendados / (publicados + arrendados); sin inmuebles, null');
ok($OC::muestraMinima(2085) === 17, 'Pie de la Popa (2.085 viviendas) pide 17 inmuebles al 90 % con 20 %');

// --- Agregado por barrio: mixta una vez, arrendados, retirados después del corte y conciliación con reportes/oferta
$inm = function (array $x) {
  return $x + ['ref' => 'i_x', 'barrio' => 'Manga', 'clave_barrio' => 'manga', 'tipo' => 'Apartamento', 'modalidad' => 'arriendo', 'estado_actual' => 'Publico',
    'publico_hoy' => true, 'fecha_publicacion' => null, 'intervalos' => [], 'situacion' => 'disponible', 'contrato' => null, 'canon' => 2000000,
    'precio_venta' => null, 'administracion' => 300000, 'area' => 70.0, 'habitaciones' => 2, 'dias_publicado' => ['dias' => 30.0, 'incierto' => false],
    'consultas' => ['unicas' => 1, 'tareas' => 1, 'por_canal' => []]];
};
$lista = [
  $inm(['fecha_publicacion' => $ts('2026-05-01 00:00:00')]),                                                  // en oferta y en cobertura
  $inm(['modalidad' => 'mixta', 'fecha_publicacion' => $ts('2026-06-01 00:00:00')]),                          // mixta: una vez
  $inm(['publico_hoy' => false, 'estado_actual' => 'Arrendado', 'fecha_publicacion' => $ts('2026-03-01 00:00:00')]), // retirado en diciembre
  $inm(['fecha_publicacion' => $ts('2027-01-05 00:00:00')]),                                                  // republicado después del corte
  $inm(['situacion' => 'no', 'contrato' => ['id' => 9], 'fecha_publicacion' => null, 'publico_hoy' => false]), // arrendado
  $inm(['situacion' => 'incierto', 'barrio' => 'Castillo Grande', 'clave_barrio' => 'castillogrande', 'publico_hoy' => false]),
];
$a = $OC::agregar($lista, ['manga' => [12]], $nov);
$manga = $a['por_barrio'][0];
ok($manga['clave'] === 'manga' && $manga['barrio_ids'] === [12], 'barrio con su identificador del catálogo');
ok($manga['publicados'] === ['arriendo' => 3, 'mixta' => 1, 'venta' => 0, 'total' => 4], 'publicados al corte por modalidad (mixta una vez)');
ok($manga['arrendados'] === 1 && $manga['ocupacion_pct'] === 20.0, 'arrendados y ocupación del barrio');
ok($a['totales']['inciertos'] === 1, 'los inciertos se informan aparte');
ok($a['conciliacion_oferta']['reportes_oferta'] === 2 && $a['conciliacion_oferta']['cobertura'] === 4, 'reportes/oferta ve 2; la cobertura 4');
ok($a['conciliacion_oferta']['retirados_despues_del_corte'] === 1 && $a['conciliacion_oferta']['republicados_despues_del_corte'] === 1, 'la diferencia se explica');
ok($manga['canon']['mediana'] === 2000000.0 && $manga['canon']['con_dato'] === 4, 'canon de los publicados al corte');
$pub1 = $OC::publico($lista[0]);
ok(!isset($pub1['codigo']) && $pub1['ref'] === 'i_x', 'el inmueble sale seudonimizado');

// --- Demanda: solo requisitos del cliente
$dd = fn($t, $ll = null) => DemandaArriendo::demanda($t + ['_ID' => 1], $ll, [], ['555' => ['barrio' => 'Manga', 'tipo_inmueble' => 'Casa']], ['Manga', 'Crespo', 'Bocagrande'], null);
$anuncio = $dd(['id_inmueble' => '555', 'barrio' => 'Manga', 'tipo_inmueble' => 'Casa', 'precio' => '2500000', '_texto_descripcion' => 'Pregunta por la casa en el barrio Manga del anuncio']);
ok($anuncio['origen_busqueda'] === 'anuncio' && $anuncio['tipo_inmueble'] === null && $anuncio['tipo_inmueble_consultado'] === 'Casa', 'desde un anuncio: el tipo es del anuncio, no del cliente');
ok($anuncio['barrios_pedidos'] === [] && $anuncio['barrio_inmueble_consultado'] === 'Manga', 'desde un anuncio: su barrio no es preferencia');
ok(!in_array('barrio_pedido', array_column($anuncio['extraidos_de_texto'], 'campo'), true), 'una nota que solo nombra el anuncio no es preferencia');
ok($anuncio['canon_tope'] === null && $anuncio['canon_tope_descartado']['fuente'] === 'tickets.precio', 'el precio del anuncio no es el tope del cliente');
$indep = $dd(['barrio' => 'Manga, Crespo', 'tipo_inmueble' => 'Apartamento', 'presupuesto' => '2.000.000']);
ok($indep['origen_busqueda'] === 'independiente' && $indep['preferencia_barrio'] === 'expresada' && $indep['barrios_pedidos_claves'] === ['manga', 'crespo'], 'independiente con dos barrios');
ok($indep['canon_tope'] === 2000000 && $indep['tipo_inmueble'] === 'Apartamento', 'tope y tipo del cliente');
$sin = $dd(['barrio' => 'Cualquiera', 'tipo_inmueble' => 'Apartamento']);
ok($sin['preferencia_barrio'] === 'sin_preferencia' && $sin['barrios_pedidos'] === [], 'cualquiera = sin preferencia, no un barrio');
ok($dd([])['preferencia_barrio'] === 'no_registrada', 'sin dato: no registrada');
ok($indep['habitaciones'] === null && $indep['barrios_alternativos'] === ['Crespo'], 'lo que el panel no registra sale null; el segundo barrio es alternativo');

// --- Demanda por barrio: dos barrios suman uno en cada barrio y uno en el consolidado
$tareas = [
  1 => DemandaArriendo::barriosPedidos(['barrio' => 'Manga, Crespo'], null),
  2 => DemandaArriendo::barriosPedidos(['barrio' => 'Manga'], null),
  3 => DemandaArriendo::barriosPedidos(['barrio' => 'Castillo Grande'], null), // traslado de 4: la misma búsqueda
  4 => DemandaArriendo::barriosPedidos(['barrio' => 'Castillogrande'], null),
  5 => DemandaArriendo::barriosPedidos(['barrio' => 'Indiferente'], null),
  6 => DemandaArriendo::barriosPedidos(['id_inmueble' => '555', 'barrio' => 'Manga'], null),
  7 => DemandaArriendo::barriosPedidos([], ['barrio' => '']),
];
$bus = [3 => ['origen' => 4], 4 => ['origen' => 4]];
$dpb = DemandaArriendo::demandaPorBarrio($tareas, $bus);
$cuenta = [];
foreach ($dpb['barrios'] as $b) $cuenta[$b['clave']] = $b['busquedas'];
ok($dpb['busquedas'] === 6 && $dpb['con_barrio'] === 3, '6 búsquedas; 3 con barrio (la de dos barrios cuenta una)');
ok($cuenta === ['manga' => 2, 'castillogrande' => 1, 'crespo' => 1], 'cada barrio cuenta la búsqueda una vez; el traslado no duplica');
ok($dpb['sin_preferencia'] === 1 && $dpb['desde_anuncio'] === 1 && $dpb['sin_dato'] === 1, 'sin preferencia, desde anuncio y sin dato aparte');

// --- Oferta compatible al solicitar
$indice = ['manga' => [
  ['modalidad' => 'arriendo', 'tipo' => 'Apartamento', 'intervalos' => $i1, 'canon' => 1800000, 'precio_venta' => null],
  ['modalidad' => 'mixta', 'tipo' => 'Apartamento', 'intervalos' => $i5, 'canon' => 2500000, 'precio_venta' => 400000000],
  ['modalidad' => 'venta', 'tipo' => 'Apartamento', 'intervalos' => $i5, 'canon' => null, 'precio_venta' => 300000000],
  ['modalidad' => 'arriendo', 'tipo' => 'Casa', 'intervalos' => $i5, 'canon' => 1000000, 'precio_venta' => null],
  ['modalidad' => 'arriendo', 'tipo' => 'Apartamento', 'intervalos' => $i4, 'canon' => 1500000, 'precio_venta' => null],
]];
$oc = DemandaArriendo::ofertaCompatible($indep, $ts('2026-11-15 10:00:00'), 'Arriendo', $indice);
ok($oc['estado'] === 'calculado' && $oc['disponibles'] === 2 && $oc['inciertos'] === 1, 'dos compatibles al solicitar (arriendo y mixta), uno incierto');
ok($oc['dentro_del_tope'] === 1 && $oc['precio_minimo'] === 1800000, 'uno dentro del tope; precio mínimo disponible');
ok(DemandaArriendo::ofertaCompatible($sin, $ts('2026-11-15 10:00:00'), 'Arriendo', $indice)['estado'] === 'pendiente', 'sin barrio pedido: pendiente, nunca cero');
ok(DemandaArriendo::ofertaCompatible(['tipo_inmueble' => null] + $indep, $ts('2026-11-15 10:00:00'), 'Arriendo', $indice)['disponibles'] === null, 'sin tipo pedido: pendiente');
$conOf = DemandaArriendo::conOferta($indep, $ts('2026-11-15 10:00:00'), 'Arriendo', $indice);
ok($conOf['inventario_compatible_al_buscar'] === 1 && $conOf['precio_minimo_disponible'] === 1800000, 'la demanda trae el inventario compatible y el precio mínimo');
ok(DemandaArriendo::conOferta($indep, null, 'Arriendo', null)['oferta_compatible_al_solicitar'] === null, 'sin incluir_oferta: null');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
