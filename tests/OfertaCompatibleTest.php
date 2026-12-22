<?php
// php tests/OfertaCompatibleTest.php - Reglas de OfertaCompatible, HorasComerciales y lo nuevo de la cronología (sin base).
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require __DIR__ . '/../DemandaArriendo.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$ts = fn(string $f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();

// --- Lo que pidió ---
$ficha = fn(array $x) => array_map(fn($v) => ['estado' => $v[0], 'valor' => $v[1], 'ts' => $ts('2027-01-13 10:00:00')], $x);
$r = OfertaCompatible::requisitos(['id_inmueble' => '', 'tipo_inmueble' => 'Apartamento', 'barrios_pedidos' => 'Manga, Crespo', 'presupuesto' => '3.000.000'], ['barrios_pedidos' => 'Manga', 'presupuesto' => '2.500.000'], [], 'Arriendo');
ok('manda la llamada: lo de después no cuenta', [$r['barrios'], $r['presupuesto'], $r['fuentes']], [['manga'], ['min' => null, 'max' => 2500000, 'administracion' => null], ['tipo_inmueble' => 'tarea', 'barrio' => 'llamada', 'presupuesto' => 'llamada']]);
$r = OfertaCompatible::requisitos(['id_inmueble' => '900', 'tipo_inmueble' => 'Casa', 'barrio' => 'Manga', 'precio' => '2000000'], null, [], 'Arriendo');
ok('el anuncio no dice lo que pide', [$r['tipo'], $r['barrios'], $r['presupuesto']], [null, null, null]);
$r = OfertaCompatible::requisitos(['id_inmueble' => '900'], null, $ficha(['tipo_inmueble' => ['deseable', 'Casa'], 'barrios' => ['sin_preferencia', null], 'presupuesto' => ['obligatorio', ['min' => 1000000, 'max' => 2000000, 'administracion' => 'Si']],
  'habitaciones' => ['obligatorio', 3], 'banos' => ['deseable', 2]]), 'Arriendo');
ok('la ficha: solo lo obligatorio filtra', [$r['tipo'], $r['barrios'], $r['presupuesto']['administracion'], $r['obligatorios']], ['Casa', '*', true, ['habitaciones' => 3]]);
$filas = [['id_ticket' => 1, 'campo' => 'barrios', 'estado' => 'por_confirmar', 'valor' => '', 'fecha' => 1], ['id_ticket' => 1, 'campo' => 'barrios', 'estado' => 'deseable', 'valor' => '["Manga"]', 'fecha' => 2], ['id_ticket' => 1, 'campo' => 'barrios', 'estado' => 'deseable', 'valor' => '["Crespo"]', 'fecha' => 3], ['id_ticket' => 9, 'campo' => 'banos', 'estado' => 'deseable', 'valor' => '2', 'fecha' => 1]];
ok('lo primero que confirmó', DemandaRequisitos::iniciales([1], $filas), ['barrios' => ['estado' => 'deseable', 'valor' => ['Manga'], 'ts' => 2]]);

// --- El inventario ---
$pedido = $ts('2027-01-12 09:12:00');
$inm = fn(array $x = []) => $x + ['codigo' => '1', 'tipo' => 'Apartamento', 'modalidad' => 'arriendo', 'intervalos' => [['inicio' => $ts('2026-12-30 08:00:00'), 'fin' => null, 'vigente' => true, 'motivo_fin' => null]], 'contratos' => [], 'canon' => 2000000,
  'precio_venta' => null, 'administracion' => 300000, 'area' => 70.0, 'habitaciones' => 3, 'banos' => 2, 'parqueaderos' => 1, 'estrato' => '4', 'amoblado' => 'No', 'destinacion' => 'Vivienda', 'ficha_actualizada' => $ts('2026-12-30 08:00:00'), 'cambios' => [], 'caracteristicas' => ' ascensor balcon'];
$inv = fn(array $por, ?int $desde = null) => ['por_barrio' => $por, 'historial_desde' => $desde, 'completo_desde' => $ts('2024-01-01 00:00:00')];
$req = fn(array $x = []) => $x + ['tipo' => 'apartamento', 'barrios' => ['manga', 'crespo'], 'presupuesto' => ['min' => null, 'max' => 2500000, 'administracion' => true], 'obligatorios' => [], 'fuentes' => [], 'confirmado_en' => null];
$corto = fn(array $o) => [$o['verificada'], $o['compatibles'], $o['faltantes'], (array) $o['motivos_descarte']];
$eval = fn(array $q, array $por, ?int $desde = null) => $corto(OfertaCompatible::evaluar($q, $pedido, 'Arriendo', $inv($por, $desde)));
$o = OfertaCompatible::evaluar($req(), $pedido, 'Arriendo', $inv(['manga' => [$inm()]]));
ok('contrato con Gestión Financiera', [$o['fecha'], $o['verificada'], $o['compatibles'], $o['corte'], $o['version']], ['2027-01-12', true, 1, '2027-01-12T09:12:00-05:00', '1']);
ok('dos barrios, un inmueble', $eval($req(), ['manga' => [$inm()], 'bocagrande' => [$inm(['codigo' => '2'])]]), [true, 1, [], []]);
ok('fuera del tope con base completa: cero', $eval($req(['presupuesto' => ['min' => null, 'max' => 2200000, 'administracion' => true]]), ['manga' => [$inm()]]), [true, 0, [], ['sobre_el_presupuesto' => 1]]);
ok('sin precio histórico: pendiente', $eval($req(), ['manga' => [$inm(['ficha_actualizada' => $ts('2027-02-01 00:00:00')])]]), [false, null, ['canon_historico'], []]);
$cambio = ['precio_arriendo' => [['ts' => $ts('2027-01-20 00:00:00'), 'anterior' => '3000000']]];
ok('vale el precio de ese día', $eval($req(), ['manga' => [$inm(['cambios' => $cambio, 'ficha_actualizada' => $ts('2027-01-20 00:00:00')])]], $ts('2027-01-01 00:00:00')), [true, 0, [], ['sobre_el_presupuesto' => 1]]);
ok('uno sirve y otro no se sabe: hubo oferta', $eval($req(), ['manga' => [$inm(), $inm(['codigo' => '2', 'ficha_actualizada' => $ts('2027-02-01 00:00:00')])]]), [true, 1, ['canon_historico'], []]);
ok('sin saber si incluye administración y cambia la respuesta', $eval($req(['presupuesto' => ['min' => null, 'max' => 2100000, 'administracion' => null]]), ['manga' => [$inm()]]), [false, null, ['incluye_administracion'], []]);
ok('sin saberlo, pero da igual', $eval($req(['presupuesto' => ['min' => null, 'max' => 2500000, 'administracion' => null]]), ['manga' => [$inm()]]), [true, 1, [], []]);
ok('sin la administración', $eval($req(['presupuesto' => ['min' => null, 'max' => 2000000, 'administracion' => false]]), ['manga' => [$inm()]]), [true, 1, [], []]);
$contrato = fn($recibo) => [['entrega' => $ts('2026-06-01 00:00:00'), 'recibo' => $recibo, 'estado' => 'Entregado', 'id' => 1]];
ok('arrendado no cuenta', $eval($req(), ['manga' => [$inm(['contratos' => $contrato($ts('2027-03-01 00:00:00'))])]]), [true, 0, [], ['arrendado' => 1]]);
ok('contrato sin recibo y publicado otra vez: por comprobar', $eval($req(), ['manga' => [$inm(['contratos' => $contrato(null)])]]), [false, null, ['recibo_del_contrato'], []]);
ok('contrato ya recibido', $eval($req(), ['manga' => [$inm(['contratos' => $contrato($ts('2026-12-15 00:00:00'))])]]), [true, 1, [], []]);
ok('publicado después: no estaba', $eval($req(), ['manga' => [$inm(['intervalos' => [['inicio' => $ts('2027-01-12 10:00:00'), 'fin' => null, 'vigente' => true]]])]]), [true, 0, [], []]);
ok('publicación incierta', $eval($req(), ['manga' => [$inm(['intervalos' => [['inicio' => null, 'fin' => $ts('2027-02-01 00:00:00'), 'vigente' => false]]])]]), [false, null, ['publicacion_historica'], []]);
ok('solo venta no sirve para arriendo; mixto sí', $eval($req(), ['manga' => [$inm(['modalidad' => 'venta']), $inm(['codigo' => '2', 'modalidad' => 'mixta'])]]), [true, 1, [], []]);
ok('obligatorios', $eval($req(['obligatorios' => ['habitaciones' => 4]]), ['manga' => [$inm()]]), [true, 0, [], ['habitaciones' => 1]]);
ok('dato del inmueble sin llenar', $eval($req(['obligatorios' => ['banos' => 2]]), ['manga' => [$inm(['banos' => null])]]), [false, null, ['banos_del_inmueble'], []]);
ok('características, estrato, amoblado y área', $eval($req(['obligatorios' => ['caracteristicas' => ['Ascensor', 'Balcón'], 'estratos' => ['4', '5'], 'amoblado' => 'No', 'area' => ['min' => 60, 'max' => null], 'destinacion' => 'Vivienda']]), ['manga' => [$inm()]]), [true, 1, [], []]);
ok('que no la nombre no prueba que no la tenga', $eval($req(['obligatorios' => ['caracteristicas' => ['Piscina']]]), ['manga' => [$inm()]]), [false, null, ['caracteristicas_del_inmueble'], []]);
ok('falta el presupuesto', $eval($req(['presupuesto' => null]), ['manga' => [$inm()]]), [false, null, ['presupuesto'], []]);
ok('le da igual todo', $eval($req(['tipo' => '*', 'barrios' => '*', 'presupuesto' => '*']), ['manga' => [$inm()], 'crespo' => [$inm(['codigo' => '2', 'tipo' => 'Casa'])]]), [true, 2, [], []]);
ok('antes del historial no hay cero', $corto(OfertaCompatible::evaluar($req(), $ts('2023-05-01 00:00:00'), 'Arriendo', $inv(['manga' => []]))), [false, null, ['inventario_historico'], []]);

// --- Horas de la jornada y atención ---
$h = fn($a, $b) => HorasComerciales::entre($ts($a), $ts($b));
ok('almuerzo no cuenta', $h('2027-01-13 11:00:00', '2027-01-13 15:00:00'), 2.0);
ok('de viernes a lunes, con sábado', $h('2027-01-15 17:00:00', '2027-01-18 09:00:00'), 6.0);
ok('festivo no cuenta (Reyes, lunes 11)', $h('2027-01-09 11:00:00', '2027-01-12 09:00:00'), 2.0);
ok('al revés', $h('2027-01-13 11:00:00', '2027-01-13 10:00:00'), null);
$t = fn($cot, $int = [], $est = []) => [['creada' => $ts('2027-01-13 08:00:00'), 'cotizaciones' => array_map(fn($x) => $x ? $ts($x) : null, $cot), 'intentos' => array_map($ts, $int), 'estudios' => array_map($ts, $est)]];
$at = function (array $x) use ($ts) { $a = OfertaCompatible::atencion($x, $ts('2027-01-20 08:00:00')); return [$a['cotizacion'], $a['seguimiento']]; };
ok('a tiempo las dos', $at($t(['2027-01-13 10:00:00'], ['2027-01-13 09:00:00', '2027-01-14 10:00:00'])), ['a_tiempo', 'a_tiempo']);
ok('tarde las dos', $at($t(['2027-01-13 11:00:00'], ['2027-01-15 11:00:00'])), ['tarde', 'tarde']);
ok('estudio antes de volver a contactar', $at($t(['2027-01-13 09:00:00'], ['2027-01-15 11:00:00'], ['2027-01-14 09:00:00'])), ['a_tiempo', 'estudio']);
ok('nadie volvió a contactar', $at($t(['2027-01-13 09:00:00'])), ['a_tiempo', 'sin_seguimiento']);
ok('aún en plazo', $at($t(['2027-01-19 15:00:00'])), ['tarde', null]);
ok('sin hora y sin cotizar', [$at($t([null])), $at($t([]))], [['sin_hora', null], ['sin_cotizar', null]]);

// --- Cronología: gestiones, visitas, ofertas y cotización que no salió ---
$nota = fn($id, $texto) => ['_ID' => $id, 'fecha' => $ts('2027-01-13 10:00:00') + $id, 'cct_created' => null, 'id_empleado' => '7', 'nombre' => 'X', 'texto' => $texto, '_nota' => true];
$x = ['ticket' => ['_ID' => 5, 'fecha' => $ts('2027-01-13 08:00:00'), 'id_empleado' => '7'], 'notas' => [$nota(1, 'Gestión registrada: WhatsApp · El cliente respondió. Quiere verlo'), $nota(2, 'Gestión registrada: Llamada · No respondió.'), $nota(3, 'Sin oferta compatible: busca casa (el cliente ya fue informado)'), $nota(4, 'Nota cualquiera')],
  'cotizaciones' => [['_ID' => 1, 'fecha' => $ts('2027-01-13 09:00:00'), 'inmuebles' => '9001', 'envio_correo' => 'No', 'envio_whatsapp' => 'No'], ['_ID' => 2, 'fecha' => $ts('2027-01-13 09:30:00'), 'inmuebles' => '9001', 'envio_correo' => 'Si', 'envio_whatsapp' => 'No']],
  'citas' => [['id' => 8, 'fecha_inicio' => '2027-01-14 09:00:00', 'fecha_fin' => '2027-01-14 10:00:00', 'creado_en' => '2027-01-13 11:00:00', 'estado' => 'Si', 'meta_json' => '{"inmuebles":["9001","9002"]}', '_mostrados' => DemandaArriendo::inmueblesMostrados('9001', 'Les gustó · Inmuebles mostrados: #9001, #9003 · Zona')]],
  'ofertas' => [['id' => 3, 'id_oferta' => 3, 'codigo' => '9001', 'paso' => 'presentada', 'valor' => 300000000, 'id_empleado' => '7', 'fecha' => $ts('2027-01-15 00:00:00')]]];
$ev = DemandaArriendo::cronologia(['_ID' => 5], $x, $ts('2027-02-01 00:00:00'));
$por = array_column($ev, null, 'id');
ok('WhatsApp registrado es un intento con su canal', [$por['n:1']['tipo'], $por['n:1']['canal'], $por['n:1:efectiva']['tipo'], $por['n:1:efectiva']['actor']], ['intento_humano', 'whatsapp', 'respuesta_efectiva', ['tipo' => 'cliente']]);
ok('llamada registrada', [$por['n:2']['tipo'], isset($por['n:2:efectiva']), $por['n:3']['detalle']['gestion'], isset($por['n:4'])], ['llamada_saliente', false, 'sin_oferta_informada', false]);
ok('la visita dice qué se mostró', [$por['cal:8:visita']['detalle']['inmuebles'], $por['cal:8:visita']['detalle']['inmuebles_fuente']], [['9001', '9003'], 'reporte_de_la_visita']);
ok('solo el que no se había cotizado', DemandaArriendo::cotizacionAntesDeVisita($ev)['visitas_sin_cotizacion_previa'], [['evento' => 'cal:8:visita', 'inmueble' => '9003']]);
$hitos = DemandaArriendo::hitosDetalle($ev, 'Venta');
ok('la cotización que no salió no es el hito', $hitos['primera_cotizacion']['evento'], 'cot:2');
ok('oferta de compra: hito con el día', [$hitos['oferta']['evento'], $por['ofe:3']['precision'], $por['ofe:3']['detalle']['valor']], ['ofe:3', 'dia', 300000000]);
ok('inmueble de un reporte viejo', [DemandaArriendo::inmueblesMostrados('9001', 'Bien'), DemandaArriendo::inmueblesMostrados('', 'Bien')], [['9001'], []]);

// --- Resumen ---
$caso = fn($v, $n, $cot, $seg, $c, $falta = []) => ['mes' => '2027-01', 'oferta' => ['verificada' => $v, 'compatibles' => $n, 'faltantes' => $falta, 'motivos_descarte' => [], 'publicados_en_barrio_y_tipo' => 0], 'atencion' => ['cotizacion' => $cot, 'seguimiento' => $seg], 'cerrada' => $c, 'id_empleado' => '7', 'nombre' => 'Ana', 'pedido' => ['tipo' => 'Casa', 'barrios' => ['Manga']]];
$s = OfertaCompatible::resumen([$caso(true, 2, 'a_tiempo', 'a_tiempo', true), $caso(true, 0, 'sin_cotizar', null, false), $caso(false, null, 'tarde', 'sin_seguimiento', false, ['presupuesto'])]);
ok('total', $s['total'], ['busquedas' => 3, 'con_oferta' => 1, 'sin_oferta' => 1, 'por_verificar' => 1, 'cotizadas' => 2, 'cotizadas_a_tiempo' => 1, 'cotizadas_con_hora' => 2, 'con_seguimiento' => 1, 'seguidas_a_tiempo' => 1, 'por_seguir' => 2, 'cerradas' => 1]);
ok('lo que no había y lo que falta', [$s['pedido_sin_oferta'], $s['motivos_sin_oferta'], $s['faltantes']], [[['tipo' => 'Casa', 'barrio' => 'Manga', 'busquedas' => 1]], [['motivo' => 'nada_publicado', 'busquedas' => 1]], [['dato' => 'presupuesto', 'busquedas' => 1]]]);

echo $fallas ? "{$fallas} fallas\n" : "OK\n";
exit($fallas ? 1 : 0);
