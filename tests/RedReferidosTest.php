<?php
// php tests/RedReferidosTest.php - Quién es la misma persona, sus vínculos, los 17 segmentos y los permisos (sin base de datos).
date_default_timezone_set('America/Bogota');
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
error_reporting(E_ALL);
set_error_handler(function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../ColombiaBusinessCalendar.php';
require_once __DIR__ . '/../BarriosMapa.php';
require __DIR__ . '/../RedReferidos.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$R = 'RedReferidos';
$corte = strtotime('2026-12-26 18:00');
$ts = fn(string $d) => (string) strtotime($d . ' 10:00');
$ficha = fn(int $id, string $doc, string $cel, array $x = []) => $x + ['_ID' => (string) $id, 'tipo_persona' => 'Natural', 'documento' => $doc, 'documento_juridico' => '', 'indicativo' => '+57', 'celular' => $cel, 'correo' => "f{$id}@example.test"];
$contrato = function (int $id, array $x) { $b = ['_ID' => (string) $id, 'estado' => 'Entregado', 'fecha_entrega' => '', 'fecha_recibo' => '', 'id_inmueble' => '', 'id_inmueble_data' => '', 'barrio' => '', 'id_ticket_cliente' => '', 'nit_copropiedad' => '', 'id_arrendatario' => '', 'arrendatario' => '', 'documento_arrendatario' => '', 'celular_arrendatario' => '', 'correo_arrendatario' => ''];
  foreach (['', '_2', '_3', '_4', '_5', '_6', '_7', '_8'] as $n) foreach (['id_propietario', 'propietario', 'documento_propietario', 'celular_propietario', 'correo_propietario'] as $c) $b[$c . $n] = '';
  foreach ([1, 2, 3, 4] as $n) foreach (['codeudor', 'documento_codeudor', 'celular_codeudor', 'correo_codeudor'] as $c) $b["{$c}_{$n}"] = null;
  return $x + $b; };
$inm = fn(int $id, string $estado, string $barrio, $dueno, array $x = []) => $x + ['_ID' => (string) $id, 'codigo' => (string) (80000 + $id), 'estado' => $estado, 'barrio' => $barrio, 'id_propietario' => (string) $dueno, 'fecha_captacion' => $GLOBALS['ts']('2025-03-01'), 'id_ticket' => '0', 'tipo_negocio' => 'Arriendo'];
$llamada = fn(int $id, string $tema, string $cel, array $x = []) => $x + ['_ID' => (string) $id, 'fecha' => $GLOBALS['ts']('2026-05-10'), 'cct_created' => '2026-05-10 10:00:00', 'id_ticket' => '', 'id_inmueble' => '', 'id_pph' => '', 'indicativo' => '57', 'celular' => $cel, 'celular_wsp' => '', 'email' => '', 'tema_ayuda' => $tema, 'presupuesto' => ''];
$tarea = fn(int $id, string $tema, string $cel, array $x = []) => $x + ['_ID' => (string) $id, 'fecha' => $GLOBALS['ts']('2026-05-10'), 'cct_created' => '', 'tema_ayuda' => $tema, 'id_inmueble' => '', 'indicativo' => '57', 'celular_solicitante' => $cel, 'celular_wsp' => '', 'correo_solicitante' => '', 'presupuesto' => ''];
$aliado = fn(int $id, string $doc, string $cel, array $x = []) => $x + ['_ID' => (string) $id, 'fecha' => $GLOBALS['ts']('2026-02-01'), 'cargo' => 'Portero', 'documento' => $doc, 'indicativo' => '+57', 'telefono' => $cel, 'correo' => '', 'nombre_copropiedad' => 'Edificio Mar', 'barrio_copropiedad' => 'Manga', 'activo' => 'Si'];
$vacio = ['propietarios' => [], 'arrendatarios' => [], 'codeudores' => [], 'contratos' => [], 'mandatos' => [], 'inmuebles' => [], 'retiros' => [], 'llamadas' => [], 'tareas' => [], 'precaptaciones' => [], 'aliados' => [], 'revisiones' => [], 'voluntarios' => [], 'funcionarios' => [], 'decisiones' => [],
  'barrios' => [['id' => 9, 'barrio' => 'Manga'], ['id' => 26, 'barrio' => 'Castillogrande'], ['id' => 208, 'barrio' => 'Parque Heredia']]];
$filtro = ['barrios' => [], 'universo' => '', 'rol' => '', 'vigencia' => '', 'relacion' => '', 'linea' => '', 'canal' => '', 'finalidad' => 'referidos', 'desde' => strtotime('2026-01-01'), 'hasta' => $corte];
$nada = ['permisos' => [], 'restricciones' => [], 'pruebas' => PermisosContacto::PRUEBAS, 'disponible' => true];
$mira = fn(array $t, array $f = [], ?array $c = null, bool $exacto = true) => $R::resumen($R::armar($t + $vacio, $corte), $f + $filtro, $c ?? $nada, $exacto);
$seg = fn(array $r) => array_column($r['segmentos'], null, 'numero');

// ---- Datos comparables
ok('un documento de relleno no identifica a nadie', [$R::cedula('1.234.567'), $R::cedula('11111111'), $R::cedula('123'), $R::cedula('45.678.912')], ['', '', '', '45678912']);
ok('el NIT, con o sin dígito de verificación', [$R::nit('900.123.456-7'), $R::nit('900123456')], ['900123456', '900123456']);
ok('celular', [$R::celular('+57 300 111 2233'), $R::celular('6056641234'), $R::celular('30011'), $R::celular('786 555 1234', '+1')], ['3001112233', '', '', '7865551234']);

// ---- Dueño de dos inmuebles y exarrendatario en otro barrio: una persona, con sus dos papeles
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001')], 'arrendatarios' => [$ficha(7, '45.678.912', '3001110001')],
  'inmuebles' => [$inm(1, 'Publico', 'Manga', 1), $inm(2, 'Vendido', 'Manga', 1), $inm(3, 'Publico', 'Castillo Grande', 99)],
  'contratos' => [$contrato(5, ['estado' => 'Recibido', 'fecha_entrega' => $ts('2024-01-10'), 'fecha_recibo' => $ts('2025-06-30'), 'id_inmueble_data' => '3', 'id_arrendatario' => '7', 'documento_arrendatario' => '45678912'])]];
$r = $mira($t);
ok('una sola persona en la unión', [$r['union']['identidades'], $r['union']['personas_resueltas'], $r['union']['por_verificar']], [1, 1, 0]);
ok('en cada barrio cuenta, y el total no se suma', array_column($r['por_barrio'], 'identidades', 'nombre'), ['Manga' => 1, 'Castillogrande' => 1]);
ok('conserva el vínculo vigente y el anterior', [$seg($r)[4]['identidades'], $seg($r)[8]['identidades'], $seg($r)[8]['tambien_vigentes'], $seg($r)[9]['identidades'], $seg($r)[5]['identidades']], [1, 0, 1, 1, 0]);
ok('inmuebles con y sin vínculo', [$r['inventario']['inmuebles_unicos'], $r['inventario']['inmuebles_con_vinculo'], $r['inventario']['inmuebles_sin_vinculo']], [3, 3, 0]);
ok('la selección conjunta de barrios', $mira($t, ['barrios' => [9, 26]])['union']['identidades'], 1);

// ---- Dos personas con el mismo celular
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001'), $ficha(2, '45678913', '3001110001')], 'inmuebles' => [$inm(1, 'Publico', 'Manga', 1), $inm(2, 'Publico', 'Manga', 2)]];
$r = $mira($t);
ok('un celular compartido no une a nadie, pero se avisa', [$r['union']['identidades'], $r['union']['posibles_repetidos'], $r['union']['destinos']['celulares_unicos'], $r['union']['destinos']['celulares_compartidos']], [2, 1, 1, 1]);
$si = fn(int $id, string $cel, array $x = []) => $x + ['id' => (string) $id, 'accion' => 'autoriza', 'id_autorizacion' => '0', 'canales' => 'whatsapp', 'finalidades' => 'referidos', 'formato' => '', 'prueba' => 'mensaje', 'celulares' => $cel, 'correos' => ''];
$r = $mira($t, [], ['permisos' => [$si(1, '3001110001')]] + $nada);
ok('y con él nadie queda habilitado', [$r['union']['habilitados_unicos'], $r['union']['motivos']], [0, ['destino_compartido' => 2]]);

// ---- Permisos: con prueba, por finalidad, y la baja manda
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001'), $ficha(2, '45678913', '3001110002'), $ficha(3, '45678914', '')], 'inmuebles' => [$inm(1, 'Publico', 'Manga', 1), $inm(2, 'Publico', 'Manga', 2), $inm(3, 'Publico', 'Manga', 3)]];
$t['propietarios'][2]['correo'] = 'no tiene';
$baja = ['id' => '1', 'accion' => 'restriccion', 'id_restriccion' => '0', 'motivo' => 'revoca', 'canales' => '', 'finalidades' => '', 'celulares' => '3001110001', 'correos' => '', 'documentos' => ''];
$c = ['permisos' => [$si(1, '3001110001'), $si(2, '3001110002', ['prueba' => 'verbal'])]] + $nada;
$u = $mira($t, [], $c)['union'];
ok('solo quien tiene prueba', [$u['habilitados_unicos'], $u['habilitados_por_canal'], $u['permisos_desconocidos'], $u['motivos']], [1, ['whatsapp' => 1, 'email' => 0, 'sms' => 0, 'llamada' => 0], 1, ['sin_autorizacion_probada' => 1, 'sin_canal' => 1]]);
ok('aceptar que le pidan referidos no es aceptar ofertas', $mira($t, ['finalidad' => 'ofertas'], $c)['union']['habilitados_unicos'], 0);
$u = $mira($t, [], ['restricciones' => [$baja]] + $c)['union'];
ok('una revocación manda', [$u['habilitados_unicos'], $u['excluidos'], $u['motivos']['dijo_que_no']], [0, 1, 1]);
ok('las cuentas de canales cuadran', $u['con_algun_canal'], $u['con_celular'] + $u['con_correo'] - $u['con_ambos']);
ok('el correo «no tiene» no es un canal', $u['sin_canal'], 1);

// ---- Codeudor: aparte del titular y sin autorización por el contrato
$t = ['arrendatarios' => [$ficha(7, '45678912', '3001110001')], 'inmuebles' => [$inm(1, 'Arrendado', 'Manga', 99)], 'codeudores' => [['_ID' => '3', 'id_contrato' => '5', 'documento' => '55667788', 'indicativo' => '57', 'celular' => '3001110005', 'correo' => 'cod@example.test']],
  'contratos' => [$contrato(5, ['fecha_entrega' => $ts('2026-02-10'), 'id_inmueble_data' => '1', 'id_arrendatario' => '7', 'codeudor_1' => 'Alguien', 'documento_codeudor_1' => '55.667.788', 'celular_codeudor_1' => '3001110005'])]];
$r = $mira($t);
ok('el codeudor de la ficha y el del contrato son uno', [$seg($r)[6]['identidades'], $seg($r)[6]['habilitados_unicos'], $seg($r)[5]['identidades'], $r['union']['identidades']], [1, 0, 1, 2]);
ok('nuevos en el período', [$seg($r)[13]['identidades'], $seg($r)[14]['identidades'], $seg($r)[13]['retornos']], [1, 1, 0]);
$t['contratos'][] = $contrato(4, ['estado' => 'Recibido', 'fecha_entrega' => $ts('2023-02-10'), 'fecha_recibo' => $ts('2024-02-10'), 'id_arrendatario' => '7']);
ok('quien vuelve no es nuevo', [$seg($mira($t))[13]['identidades'], $seg($mira($t))[13]['retornos']], [0, 1]);

// ---- Contratos: fechas
$k = fn(array $x) => $R::contrato($contrato(1, $x), $corte);
ok('recibido sin fecha: sin confirmar', $k(['estado' => 'Recibido', 'fecha_entrega' => $ts('2024-01-10')])[0], 'sin_confirmar');
ok('abierto con fecha de recibo: sin confirmar', $k(['fecha_entrega' => $ts('2024-01-10'), 'fecha_recibo' => $ts('2025-01-10')])[0], 'sin_confirmar');
ok('recibido después del corte: vigente ese día', $k(['estado' => 'Recibido', 'fecha_entrega' => $ts('2024-01-10'), 'fecha_recibo' => $ts('2026-12-27')])[0], 'vigente');
ok('desistido, por entregar o entregado después: no cuenta', [$k(['estado' => 'Desistido']), $k(['estado' => 'Por entregar']), $k(['fecha_entrega' => $ts('2026-12-30')])], [null, null, null]);

// ---- Fichas: arrendado sin contrato nuestro no se sabe; una venta no dice quién compró
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001'), $ficha(2, '45678913', '3001110002')], 'inmuebles' => [$inm(1, 'Arrendado', 'Manga', 1), $inm(2, 'Vendido', 'Manga', 2)], 'retiros' => ['80002' => strtotime('2026-08-01')]];
$r = $mira($t);
ok('activos, sin confirmar y anteriores', [$seg($r)[4]['identidades'], $seg($r)[4]['sin_confirmar'], $seg($r)[8]['identidades'], $seg($r)[8]['por_salida']], [0, 1, 1, ['salida_administracion' => 0, 'venta' => 1, 'retiro' => 0]]);

// ---- Mandato con dos titulares; el usufructuario no es propietario
$m = ['_ID' => '1', 'estado' => 'Enviado', 'fecha' => $ts('2026-03-01'), 'fecha_firma' => '', 'id_inmueble' => '80001', 'codigo_inmueble' => ''];
foreach (range(1, 6) as $n) $m += ["calidad_{$n}" => '', "documento_{$n}" => '', "nit_{$n}" => '', "celular_{$n}" => '', "correo_{$n}" => ''];
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001')], 'inmuebles' => [$inm(1, 'Publico', 'Manga', 1)], 'mandatos' => [['documento_1' => '45678912', 'documento_2' => '45678999', 'calidad_2' => 'Propietario pleno', 'documento_3' => '45670000', 'calidad_3' => 'Usufructuario'] + $m]];
ok('titulares del mandato', $seg($mira($t))[4]['identidades'], 2);

// ---- Una persona con tres llamadas, dos portales, un contrato y una afiliación
$t = ['arrendatarios' => [$ficha(7, '45678912', '3001110001')], 'inmuebles' => [$inm(1, 'Arrendado', 'Manga', 99), $inm(2, 'Publico', 'Castillogrande', 99)],
  'llamadas' => [$llamada(1, 'Arriendo', '300 111 0001', ['id_inmueble' => '80001', 'id_ticket' => '50']), $llamada(2, 'Arriendo', '3001110001', ['id_inmueble' => '80002']), $llamada(3, 'Venta', '+573001110001'), $llamada(4, 'Arriendo', '3009990000'), $llamada(5, 'Arriendo', '')],
  'tareas' => [$tarea(50, 'Arriendo', '3001110001', ['id_inmueble' => '80001'])], 'aliados' => [$aliado(1, '45678912', '3001110001'), $aliado(2, '', '3002220000'), $aliado(3, '', '3002220001', ['cargo' => 'Conserje', 'activo' => 'No'])],
  'contratos' => [$contrato(5, ['fecha_entrega' => $ts('2026-06-10'), 'id_inmueble_data' => '1', 'id_arrendatario' => '7', 'id_ticket_cliente' => '50'])]];
$r = $mira($t);
$cruces = [];
foreach ($r['intersecciones'] as $x) $cruces[implode('+', $x['universos'])] = $x['identidades'];
ksort($cruces);
ok('cuenta una vez en la empresa', $cruces, ['aliados' => 2, 'inmuebles+llamadas+aliados' => 1, 'llamadas' => 1]);
ok('llamadas por ID, con y sin tarea', [$r['llamadas']['unicas'], $r['llamadas']['con_tarea'], $r['llamadas']['sin_tarea'], $r['llamadas']['sin_destino'], $r['llamadas']['contactos']], [5, 1, 4, 1, 2]);
ok('clientes: un interesado sin tarea entra, sin ser arrendatario ni autorizado', [$seg($r)[1]['identidades'], $seg($r)[1]['por_verificar'], $seg($r)[1]['habilitados_unicos'], $seg($r)[5]['identidades']], [2, 1, 0, 1]);
ok('porteros y otros cargos por separado', [$seg($r)[16]['identidades'], $seg($r)[16]['fichas'], $seg($r)[16]['otros_cargos_activos']], [2, 2, 0]);
ok('reconocido por su tarea, su celular no está compartido', $mira($t, ['universo' => 'inmuebles'], ['permisos' => [$si(1, '3001110001')]] + $nada)['union']['habilitados_unicos'], 1);
$t['contratos'][0]['id_ticket_cliente'] = '';
ok('sin el vínculo por ID, el mismo celular no basta', [$mira($t)['union']['identidades'], $mira($t)['union']['posibles_repetidos']], [5, 1]);
$t['contratos'][0]['id_ticket_cliente'] = '50';
$t['arrendatarios'][0]['celular'] = '3005556677';
$t['aliados'][0]['telefono'] = '3005556677';
ok('y con el vínculo por ID, si el dato no coincide, tampoco', $mira($t)['union']['identidades'], 5);
ok('las llamadas no salen por barrio', $mira($t, ['barrios' => [9]])['llamadas'], null);
ok('barrio del anuncio aparte del contrato', array_column($mira($t)['por_barrio'], 'por_relacion', 'nombre')['Castillogrande'], ['inmueble' => 0, 'anuncio' => 1, 'copropiedad' => 0]);

// ---- Empresa con dos representantes
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001', ['tipo_persona' => 'Juridica', 'documento_juridico' => '900.123.456-7']), $ficha(2, '45678913', '3001110002', ['tipo_persona' => 'Juridica', 'documento_juridico' => '900123456'])], 'inmuebles' => [$inm(1, 'Publico', 'Manga', 1), $inm(2, 'Publico', 'Manga', 2)]];
$u = $mira($t)['union'];
ok('una organización, dos representantes', [$u['identidades'], $u['organizaciones'], $u['personas_resueltas'], $u['representantes_de_empresas']], [1, 1, 0, 2]);

// ---- Futuros propietarios, voluntarios y el celular de un funcionario
$prec = ['_ID' => '1', 'fecha' => $ts('2026-04-01'), 'cct_created' => '', 'tipo_contacto' => 'Propietario', 'indicativo' => '', 'celular' => '3004440001', 'telefono' => '', 'correo' => '', 'barrio' => 'Manga'];
$vol = fn(int $id, string $s, string $p, string $tipo = 'Usuario voluntario') => ['_ID' => (string) $id, 'fecha' => $ts('2026-04-01'), 'cct_created' => '', 'tipo_actor' => $tipo, 'suscrito' => $s, 'politica' => $p, 'indicativo' => '57', 'celular' => '300555000' . $id, 'correo' => "v{$id}@example.test"];
$t = ['propietarios' => [$ficha(1, '45678912', '3001110001')], 'inmuebles' => [$inm(1, 'Publico', 'Manga', 1, ['id_ticket' => '60'])], 'tareas' => [$tarea(60, 'Captacion', '3001110001'), $tarea(61, 'Captacion', '3004440002')], 'precaptaciones' => [$prec, ['_ID' => '2', 'tipo_contacto' => 'Portero', 'celular' => '3004440003'] + $prec],
  'voluntarios' => [$vol(1, 'Si', 'Si'), $vol(2, 'Si', 'No'), $vol(3, 'No', 'Si'), $vol(4, 'Si', 'Si', 'Cliente')], 'llamadas' => [$llamada(1, 'Arriendo', '3007770000')], 'funcionarios' => [['_ID' => '1', 'celular' => '300 777 0000', 'correo' => 'f@example.test']]];
$r = $mira($t);
ok('futuros propietarios: sin los que ya lo son ni los porteros', [$seg($r)[2]['identidades'], $seg($r)[2]['ya_son_propietarios'], $seg($r)[2]['en_el_periodo']], [2, 1, 2]);
ok('voluntarios: inscritos y con la política aceptada', [$seg($r)[3]['identidades'], $seg($r)[3]['sin_aceptar_la_politica'], $seg($r)[3]['dados_de_baja']], [1, 1, 1]);
ok('el celular de un funcionario no es de un cliente', [$seg($r)[1]['identidades'], $r['llamadas']['sin_destino']], [0, 1]);

// ---- Lo que no se puede saber, y la protección
ok('son 17, y lo que no tiene fuente queda pendiente', [count($r['segmentos']), array_column(array_filter($r['segmentos'], fn($s) => $s['estado'] === 'pendiente'), 'numero'), $seg($r)[7]['identidades']], [17, [7, 11, 15, 17], null]);
$x = $mira($t, [], null, false);
ok('sin sesión, menos de cinco no se muestra', [$seg($x)[3]['identidades'], $seg($x)[2]['ya_son_propietarios'], $x['union']['personas_resueltas']], [null, null, null]);
ok('sin datos personales', preg_match('/300\d{7}|example\.test|4567891\d/', json_encode($r)), 0);
echo $fallas ? "{$fallas} fallas\n" : "RedReferidosTest OK\n";
exit($fallas ? 1 : 0);
