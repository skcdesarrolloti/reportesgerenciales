<?php
// php tests/MercadeoOportunidadesTest.php — oportunidades de propietarios (sin base de datos).
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../ColombiaBusinessCalendar.php';
require_once __DIR__ . '/../DemandaArriendo.php';
require_once __DIR__ . '/../MercadeoOportunidades.php';

$fallas = 0;
function check($nombre, $esperado, $real)
{
  global $fallas;
  if ($esperado !== $real) {
    $fallas++;
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', real ' . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n");
  }
}
$ts = fn(string $f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$corte = $ts('2026-11-30 23:59:59');
$sec = str_repeat('k', 32);

// Estado al corte
check('publicada', 'publicada', MercadeoOportunidades::estado('Captado', $ts('2026-01-10'), $ts('2026-01-12'), $corte));
check('captada sin publicar', 'captada', MercadeoOportunidades::estado('Captado', $ts('2026-01-10'), null, $corte));
check('publicación después del corte no cuenta', 'captada', MercadeoOportunidades::estado('Captado', $ts('2026-11-20'), $ts('2026-12-05'), $corte));
check('Captado sin ficha ligada', 'captada', MercadeoOportunidades::estado('Captado', null, null, $corte));
check('repetida = descartada', 'descartada', MercadeoOportunidades::estado('Duplicado', null, null, $corte));
check('desistida = perdida', 'perdida', MercadeoOportunidades::estado('Desistido', null, null, $corte));
check('postergada = pausada', 'pausada', MercadeoOportunidades::estado('Postergado', null, null, $corte));
check('abierta', 'en_gestion', MercadeoOportunidades::estado('En proceso', null, null, $corte));

// Línea: la mixta entra en las dos, la desconocida solo en todas
check('mixta en arriendo', true, MercadeoOportunidades::entraLinea('mixta', 'arriendo'));
check('venta no en arriendo', false, MercadeoOportunidades::entraLinea('venta', 'arriendo'));
check('desconocida solo en todas', [false, true], [MercadeoOportunidades::entraLinea(null, 'venta'), MercadeoOportunidades::entraLinea(null, 'todas')]);

// Canal y propietario
check('canal', 'sitio_web', MercadeoOportunidades::canal(' Sitio Web '));
check('sin canal', null, MercadeoOportunidades::canal(''));
$p1 = MercadeoOportunidades::propietario(['celular_solicitante' => '+57 300 123 4567'], $sec);
check('mismo propietario por celular', $p1, MercadeoOportunidades::propietario(['celular_wsp' => '3001234567'], $sec));
check('seudónimo sin el número', false, strpos((string) $p1, '3001234567') !== false);
check('sin contacto', null, MercadeoOportunidades::propietario([], $sec));

// Una tarea perdida sin inmueble
$t = ['_ID' => 500, 'fecha' => (string) $ts('2026-03-02 09:00:00'), 'tema_ayuda' => 'Captacion', 'medio' => 'Referido', 'estado_comercial' => 'Desistido', 'id_empleado' => '12',
  'tipo_inmueble' => 'Apartamento', 'barrio' => 'El Prado', 'uso' => '', 'precio' => '1500000.00', 'motivo_cierre' => 'El propietario desistió', 'celular_solicitante' => '3001234567', 'fecha_actualizacion' => (string) $ts('2026-03-10')];
$o = MercadeoOportunidades::deTarea($t, [], [77], $corte, $sec, [])[0];
check('id estable', 'OP-T500', $o['id_oportunidad']);
check('perdida con motivo y categoría', ['perdida', 'M14', 'inmueble'], [$o['gestion']['estado'], $o['gestion']['motivo_perdida']['codigo'], $o['gestion']['motivo_perdida']['categoria']]);
check('sin modalidad: incompleta', ['incompleta', ['modalidad']], [$o['calificacion']['estado'], $o['calificacion']['faltan']]);
check('sin modalidad: sin fuente', null, $o['modalidad_fuente']);
$mod = fn(array $x) => MercadeoOportunidades::modalidadOfrecida($x);
check('modalidad de la columna del panel', ['mixta', 'tarea'], $mod(['modalidad_oferta' => 'Arriendo o venta', '_texto_oferta' => 'Ofrece su inmueble para vender.']));
check('modalidad del texto de la tarea', ['mixta', 'texto_de_la_tarea'], $mod(['_texto_oferta' => 'Ofrece su inmueble para arrendar o vender: Casa']));
check('modalidad del texto de la llamada', ['venta', 'texto_de_la_llamada'], $mod(['_texto_oferta_llamada' => 'Ofrece su inmueble para vender.']));
check('modalidad de la precaptación', ['arriendo', 'precaptacion'], $mod(['_categoria_precaptacion' => 'Arriendo']));
check('sin dato no se supone', [null, null], $mod(['destinacion' => 'Vivienda', 'uso' => 'Residencial']));
$oV = MercadeoOportunidades::deTarea(['destinacion' => 'Venta', 'precio' => '320000000'] + $t, [], [], $corte, $sec, [])[0];
check('precaptación antigua: la modalidad estaba en destinación', ['venta', 'precaptacion', null, null, 320000000, 'calificada'], [$oV['modalidad'], $oV['modalidad_fuente'], $oV['necesidad']['destinacion'], $oV['necesidad']['canon'], $oV['necesidad']['precio_venta'], $oV['calificacion']['estado']]);
check('sin atribuir a Mercadeo', 'sin_atribuir', $o['procedencia']['area_generadora']);
check('precaptación', 77, $o['id_precaptacion']);
check('canon de la tarea', 1500000, $o['necesidad']['canon']);
check('no se publican datos personales', false, strpos(json_encode($o), '3001234567') !== false);

// Una tarea con inmueble captado y publicado (eventos reales del armado de CaptacionesEventos)
$i = ['codigo' => 'X1', 'ref' => 'i_abc', 'modalidad' => 'arriendo', 'actual' => ['barrio' => 'El Prado', 'tipo' => 'Apartamento', 'estrato' => '4'],
  'tareas' => [['id' => 600, 'canal' => 'Sitio Web', 'creada' => $ts('2026-05-01 08:00'), 'fuente' => 'x', 'precaptaciones' => []]],
  'hechos' => [['tipo' => 'captada', 'id' => 'cap:i1', 'ts' => $ts('2026-05-20 10:00'), 'fuente' => 'f', 'modificado' => null, 'ticket' => '600'],
    ['tipo' => 'publicacion', 'id' => 'pub:i1', 'ts' => $ts('2026-05-25 10:00'), 'fuente' => 'f', 'modificado' => null]]];
$ev = CaptacionesEventos::deInmueble($i);
$t2 = ['_ID' => 600, 'fecha' => (string) $ts('2026-05-01 08:00'), 'tema_ayuda' => 'Captacion', 'medio' => 'Sitio Web', 'estado_comercial' => 'Captado', 'id_empleado' => '12',
  'tipo_inmueble' => '', 'barrio' => '', 'uso' => '', 'precio' => '', 'celular_solicitante' => '3009998888'];
$o2 = MercadeoOportunidades::deTarea($t2, [[$i, $ev]], [], $corte, $sec, [])[0];
check('publicada con ref e id_captacion', ['publicada', 'i_abc', 'cap:i1'], [$o2['gestion']['estado'], $o2['ref'], $o2['resultado']['id_captacion']]);
check('días a captación y a publicación', [19.1, 5.0], [$o2['resultado']['dias_a_captacion'], $o2['resultado']['dias_a_publicacion']]);
check('modalidad de la ficha y calificada', ['arriendo', 'ficha_del_inmueble', 'calificada'], [$o2['modalidad'], $o2['modalidad_fuente'], $o2['calificacion']['estado']]);
check('calificada_en = creación', $o2['gestion']['creada_en'], $o2['gestion']['calificada_en']);
check('estrato de la ficha', '4', $o2['necesidad']['estrato']);
$o2b = MercadeoOportunidades::deTarea($t2, [[$i, $ev]], [], $corte, $sec, [])[0];
check('versión estable', $o2['version'], $o2b['version']);
$o2c = MercadeoOportunidades::deTarea($t2, [[$i, $ev]], [], $ts('2026-05-22 00:00'), $sec, [])[0];
check('al corte anterior a la publicación: captada', 'captada', $o2c['gestion']['estado']);
check('cambia la versión si cambia el resultado', true, $o2c['version'] !== $o2['version']);

// Dos inmuebles en una tarea = dos oportunidades, la primera conserva el id
$i2 = $i; $i2['codigo'] = 'X2'; $i2['ref'] = 'i_def';
$i2['hechos'] = [['tipo' => 'captada', 'id' => 'cap:i2', 'ts' => $ts('2026-06-20 10:00'), 'fuente' => 'f', 'modificado' => null, 'ticket' => '600']];
$dos = MercadeoOportunidades::deTarea($t2, [[$i2, CaptacionesEventos::deInmueble($i2)], [$i, $ev]], [], $corte, $sec, []);
check('dos oportunidades', ['OP-T600', 'OP-T600-i_def'], array_column($dos, 'id_oportunidad'));
check('mismo propietario', $dos[0]['id_propietario'], $dos[1]['id_propietario']);

// Cuadro de control: cohorte por mes de calificación, conversión solo con plazo cumplido, ejecución aparte
$ops = [$o, $o2, $dos[1]];
$r = MercadeoOportunidades::resumen($ops, $corte, 'calificada_en');
check('total oportunidades', 3, $r['total']['oportunidades']);
check('propietarios distintos', 2, $r['total']['propietarios_distintos']);
check('perdidas, captadas, publicadas', [1, 2, 1], [$r['total']['perdidas'], $r['total']['captadas'], $r['total']['publicadas']]);
check('conversión a 30 días', ['captadas' => 1, 'observables' => 2], $r['total']['conversion_30']);
check('la incompleta va sin fecha de calificación', true, in_array('sin_fecha', array_column($r['cohorte'], 'mes'), true));
check('ejecución por mes del hecho', ['2026-05', '2026-06'], array_values(array_unique(array_column($r['ejecucion'], 'mes'))));
$cob = MercadeoOportunidades::cobertura($ops);
check('cobertura de canal', 100.0, $cob['canal']['porcentaje']);
check('campaña nunca', [0.0, null], [$cob['id_campana']['porcentaje'], $cob['id_campana']['fiable_desde']]);
check('motivo de pérdida solo en perdidas', 1, $cob['motivo_perdida']['aplica']);

// Paginación estable
$p = MercadeoOportunidades::pagina($ops, 'creada_en', '', 2);
check('página 1', 2, count($p['filas']));
$p2 = MercadeoOportunidades::pagina($ops, 'creada_en', $p['siguiente_cursor'], 2);
check('página 2 sin repetir', 1, count($p2['filas']));
check('fin', null, $p2['siguiente_cursor']);

// Ejemplos: perdida y captada sin publicar
$x = MercadeoOportunidades::ejemplos(array_merge($ops, [$o2c]));
check('ejemplos', ['OP-T500', 'OP-T600-i_def'], [$x['perdida']['id_oportunidad'] ?? null, $x['captada_sin_publicar']['id_oportunidad'] ?? null]);
check('ejemplo sin campos internos', false, isset($x['perdida']['_ts']));

// La meta cuenta solo las nuevas; una recaptación o una captada sin inmueble no suman
check('nueva cuenta para la meta', ['nueva', true, false], [$o2['resultado']['tipo_captacion'], $o2['resultado']['cuenta_para_la_meta'], $o2['conciliacion']['pendiente']]);
$iR = $i; $iR['ref'] = 'i_rec'; $iR['hechos'][0]['recaptacion'] = true;
$oR = MercadeoOportunidades::deTarea(['estado_comercial' => 'Recaptado'] + $t2, [[$iR, CaptacionesEventos::deInmueble($iR)]], [], $corte, $sec, [])[0];
check('recaptación aparte', ['recaptacion', false], [$oR['resultado']['tipo_captacion'], $oR['resultado']['cuenta_para_la_meta']]);
$oS = MercadeoOportunidades::deTarea(['estado' => 'Cerrado', '_ref_mensaje' => 'i_pista'] + $t2, [], [], $corte, $sec, [])[0];
check('captada sin inmueble: no se da por nueva', [null, null, ['captada_sin_inmueble'], 'i_pista'], [$oS['resultado']['tipo_captacion'], $oS['resultado']['cuenta_para_la_meta'], $oS['conciliacion']['motivos'], $oS['conciliacion']['ref_sugerida']]);
$rM = MercadeoOportunidades::resumen([$o, $o2, $oR, $oS], $corte, 'creada_en')['total'];
check('nuevas + recaptaciones + sin comprobar = captadas', [3, 1, 1, 1, 1], [$rM['captadas'], $rM['captadas_nuevas'], $rM['recaptaciones'], $rM['captadas_sin_comprobar'], $rM['por_conciliar']]);
$eM = MercadeoOportunidades::resumen([$o2, $oR], $corte, 'creada_en')['ejecucion'][0];
check('ejecución separada', [2, 1, 1], [$eM['captaciones'], $eM['nuevas'], $eM['recaptaciones']]);
$iA = $i; $iA['hechos'][0] = ['ts' => $ts('2026-04-20 10:00'), 'ticket' => null] + $iA['hechos'][0]; $iA['tareas'] = [];
$oA = MercadeoOportunidades::deTarea($t2, [[$iA, CaptacionesEventos::deInmueble($iA)]], [], $corte, $sec, [])[0];
check('código adelantado: captada antes de la tarea y publicada después', ['publicada', true, 0.0, false], [$oA['gestion']['estado'], $oA['resultado']['cuenta_para_la_meta'], (float) $oA['resultado']['dias_a_captacion'], $oA['conciliacion']['pendiente']]);
$iA['hechos'][0]['ts'] = $ts('2025-10-01 10:00');
$oA = MercadeoOportunidades::deTarea($t2, [[$iA, CaptacionesEventos::deInmueble($iA)]], [], $corte, $sec, [])[0];
check('captada mucho antes: queda por conciliar', ['fecha_de_captacion_no_coincide'], $oA['conciliacion']['motivos']);
// Conciliación
$con = fn(array $x, $r, $e, $c, $p = null) => MercadeoOportunidades::conciliacion($x, $r, $e, $c, $p)['motivos'];
check('el inmueble se captó antes de la tarea', ['fecha_de_captacion_no_coincide'], $con(['estado_comercial' => 'Captado', 'estado' => 'Cerrado'], ['ref' => 'x'], 'captada', null));
check('publicada y la tarea dice otra cosa', ['publicada_y_la_tarea_dice_otra_cosa'], $con(['estado_comercial' => 'Contactado', 'estado' => 'Cerrado'], ['ref' => 'x'], 'publicada', 5, 6));
check('captada y por publicar no es una contradicción', [], $con(['estado_comercial' => 'Por publicar', 'estado' => 'Abierto'], ['ref' => 'x'], 'captada', 5));
check('estados que no coinciden', ['estados_que_no_coinciden'], $con(['estado_comercial' => 'Contactado', 'estado' => 'Cerrado'], null, 'en_gestion', null));
check('desistida y cerrada cuadra', [], $con(['estado_comercial' => 'Desistido', 'estado' => 'Cerrado'], null, 'perdida', null));
check('repetida sin la otra tarea', ['repetida_sin_la_otra_tarea'], $con(['estado_comercial' => 'Duplicado', 'estado' => 'Cerrado'], null, 'descartada', null));
$oD = MercadeoOportunidades::deTarea(['estado_comercial' => 'Duplicado', 'estado' => 'Cerrado', '_tarea_relacionada' => 777] + $t2, [], [], $corte, $sec, [])[0];
check('la original de una repetida', ['OP-T777', []], [$oD['control']['id_canonico'], $oD['conciliacion']['motivos']]);
check('código del mensaje', ['91371'], MercadeoOportunidades::codigosPublicados('Su Inmueble C&oacute;digo <b> 91371 </b> ha sido publicado en la p&aacute;gina'));
check('un código sin publicar no es pista', [], MercadeoOportunidades::codigosPublicados('la información del inmueble 91371.'));
check('por revisar', [true, false, false], [MercadeoOportunidades::porRevisar($oS), MercadeoOportunidades::porRevisar($o2), MercadeoOportunidades::porRevisar($o)]);
// Próxima acción
$hoy = $ts('2026-12-01 08:00');
$pa = fn(array $x, string $e = 'en_gestion') => MercadeoOportunidades::proximaAccion($x, $e, $hoy);
check('sin próximo paso', null, $pa([]));
check('cerrada no tiene próximo paso', null, $pa(['fecha_retomar' => (string) $hoy], 'perdida'));
check('retomar con lo que se hará', ['retomar', false, 'Llamarla'], [($q = $pa(['fecha_retomar' => (string) $ts('2026-12-10'), '_proxima_accion' => 'Llamarla', '_citas' => [$ts('2026-12-05')]], 'pausada'))['tipo'], $q['vencida'], $q['texto']]);
check('la próxima cita, no la que ya pasó', DemandaArriendo::iso($ts('2026-12-05')), $pa(['_citas' => [$ts('2026-11-05'), $ts('2026-12-08'), $ts('2026-12-05')]])['fecha']);
check('una cita que ya pasó sale vencida', true, $pa(['_citas' => [$ts('2026-11-05')]])['vencida']);

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "MercadeoOportunidadesTest: todo bien\n";
