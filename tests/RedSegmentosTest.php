<?php
// php tests/RedSegmentosTest.php - La regla de un segmento y a quién encuentra (sin base de datos).
date_default_timezone_set('America/Bogota');
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
error_reporting(E_ALL);
set_error_handler(function ($n, $m, $f, $l) { throw new ErrorException($m, 0, $n, $f, $l); });
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../ColombiaBusinessCalendar.php';
require_once __DIR__ . '/../BarriosMapa.php';
require __DIR__ . '/../RedSegmentos.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
$S = 'RedSegmentos';
$corte = strtotime('2026-12-28 18:00');
$barrios = [9 => 'Manga', 26 => 'Castillogrande'];
$rutas = [1 => 'Ruta 1', 2 => 'Ruta 2'];
$regla = function (array $p) use ($S, $barrios, $rutas): array { [$r, $e] = $S::regla($p, $barrios, $rutas, ['Apartamento', 'Casa']); if ($e !== null) throw new RuntimeException($e); return $r; };
$error = fn(array $p) => $S::regla($p, $barrios, $rutas, ['Apartamento', 'Casa'])[1];

// ---- La regla
ok('lo que no se pide no aparece', $regla(['segmentos' => '8, 4,4']), ['segmentos' => [4, 8], 'periodo' => 'anio', 'finalidad' => 'referidos']);
foreach ([[['segmentos' => ''], 'Elige al menos un grupo.'], [['segmentos' => '18'], 'segmentos son los números del 1 al 17.'], [['segmentos' => '4', 'barrios' => '99'], 'Uno de los barrios ya no está en el directorio.'], [['segmentos' => '4', 'tipos' => 'Castillo'], 'tipo de inmueble: «Castillo» no está en el catálogo.'],
  [['segmentos' => '4', 'edificio' => 'mar'], 'Escribe al menos cuatro letras del conjunto o edificio.'], [['segmentos' => '4', 'valor_min' => '100'], 'Di si el valor es canon, venta o presupuesto.'], [['segmentos' => '4', 'valor_de' => 'canon', 'valor_min' => '200', 'valor_max' => '200'], 'El valor mínimo debe ser menor que el máximo.'],
  [['segmentos' => '4', 'area_min' => '1.5'], 'El área va en números enteros, sin puntos.'], [['segmentos' => '4', 'recencia' => '7'], 'recencia debe ser 30, 90, 180, 365 días.'], [['segmentos' => '4', 'linea' => 'otra'], 'linea debe ser arriendo, venta, mixta.'], [['segmentos' => ['4']], 'Elige al menos un grupo.']] as [$p, $e]) ok('rechaza ' . json_encode($p), $error($p), $e);
ok('desde cuándo', array_map(fn($p) => date('Y-m-d', $S::desde($p, $corte)), ['anio', 'dias_30']), ['2026-01-01', '2026-11-29']);

// ---- Dos inmuebles de una misma dueña: Manga barato y Castillogrande caro
$ts = fn(string $d) => (string) strtotime($d . ' 10:00');
$ficha = fn(int $id, string $doc, string $cel) => ['_ID' => (string) $id, 'tipo_persona' => 'Natural', 'documento' => $doc, 'documento_juridico' => '', 'indicativo' => '57', 'celular' => $cel, 'correo' => "f{$id}@example.test"];
$inm = fn(int $id, string $estado, string $barrio, int $dueno, array $x = []) => $x + ['_ID' => (string) $id, 'codigo' => (string) (80000 + $id), 'estado' => $estado, 'barrio' => $barrio, 'id_propietario' => (string) $dueno, 'fecha_captacion' => $ts('2025-03-01'), 'id_ticket' => '0', 'tipo_negocio' => 'Arriendo', 'tipo_inmueble' => 'Apartamento', 'destinacion' => 'Vivienda', 'estrato' => '4', 'area_construida' => '80', 'area_privada' => '', 'precio_arriendo' => '2000000', 'precio_venta' => '', 'copropiedad' => 'Edificio Mar Azul'];
$llamada = fn(int $id, string $tema, string $cel, string $dia, array $x = []) => $x + ['_ID' => (string) $id, 'fecha' => $ts($dia), 'cct_created' => '', 'id_ticket' => '', 'id_inmueble' => '', 'id_pph' => '', 'indicativo' => '57', 'celular' => $cel, 'celular_wsp' => '', 'email' => '', 'tema_ayuda' => $tema, 'presupuesto' => ''];
$t = ['arrendatarios' => [], 'codeudores' => [], 'contratos' => [], 'mandatos' => [], 'retiros' => [], 'tareas' => [], 'precaptaciones' => [], 'revisiones' => [], 'voluntarios' => [], 'funcionarios' => [], 'decisiones' => [], 'barrios' => [['id' => 9, 'barrio' => 'Manga'], ['id' => 26, 'barrio' => 'Castillogrande']],
  'propietarios' => [$ficha(1, '45678911', '3001110001'), $ficha(2, '45678912', '3001110002'), $ficha(3, '45678913', '3001110003')],
  'inmuebles' => [$inm(1, 'Publico', 'Manga', 1), $inm(2, 'Publico', 'Castillogrande', 1, ['precio_arriendo' => '9000000', 'estrato' => '6']), $inm(3, 'Publico', 'Manga', 2, ['precio_arriendo' => '', 'estrato' => '01-04-0616']), $inm(4, 'Vendido', 'Manga', 1), $inm(5, 'Vendido', 'Manga', 3, ['tipo_negocio' => 'Venta', 'precio_venta' => '300000000'])],
  'llamadas' => [$llamada(1, 'Arriendo', '3007770001', '2026-12-20', ['id_inmueble' => '80002', 'presupuesto' => '8000000']), $llamada(2, 'Arriendo', '3007770002', '2026-02-20', ['id_inmueble' => '80001']), $llamada(3, 'Venta', '3007770003', '2026-12-21')],
  'aliados' => [['_ID' => '1', 'fecha' => $ts('2026-02-01'), 'cargo' => 'Portero', 'documento' => '', 'indicativo' => '57', 'telefono' => '3008880001', 'correo' => '', 'nombre_copropiedad' => 'Mar Azul', 'barrio_copropiedad' => 'Manga', 'activo' => 'Si', 'total_referidos' => '2'], ['_ID' => '2', 'fecha' => $ts('2026-02-01'), 'cargo' => 'Portero', 'documento' => '', 'indicativo' => '57', 'telefono' => '', 'correo' => 'p2@example.test', 'nombre_copropiedad' => 'Torre Sol', 'barrio_copropiedad' => 'Castillogrande', 'activo' => 'Si', 'total_referidos' => '0']]];
$x = RedReferidos::armar($t, $corte);
$nada = ['permisos' => [], 'restricciones' => [], 'pruebas' => PermisosContacto::PRUEBAS, 'disponible' => true];
$ve = fn(array $p, ?array $c = null, bool $exacto = true) => $S::consultar($x, $regla($p), $c ?? $nada, [9 => 1, 26 => 2], $corte, $exacto);
$n = fn(array $p) => $ve($p)['seleccion']['identidades'];

ok('los grupos se unen sin repetir', [$n(['segmentos' => '4']), $n(['segmentos' => '4,8']), $n(['segmentos' => '4,16'])], [2, 3, 4]);
ok('no junta el barrio de un inmueble con el canon de otro', [$n(['segmentos' => '4', 'barrios' => '9', 'valor_de' => 'canon', 'valor_min' => '5000000']), $n(['segmentos' => '4', 'barrios' => '26', 'valor_de' => 'canon', 'valor_min' => '5000000'])], [0, 1]);
ok('el mínimo entra y el máximo no', [$n(['segmentos' => '4', 'valor_de' => 'canon', 'valor_min' => '2000000', 'valor_max' => '2000001']), $n(['segmentos' => '4', 'valor_de' => 'canon', 'valor_max' => '2000000'])], [1, 0]);
ok('ex se mira en toda la empresa', [$n(['segmentos' => '8', 'barrios' => '9']), $ve(['segmentos' => '8'])['por_segmento'][0]['nombre']], [1, 'Expropietarios']);
$r = $ve(['segmentos' => '4', 'estratos' => '4', 'barrios' => '9']);
ok('a quien le falta el dato no entra, y se dice', [$r['seleccion']['identidades'], array_column($r['sin_dato'], 'identidades', 'condicion')], [1, ['barrios' => 0, 'estratos' => 1]]);
ok('la ruta es la del barrio', [$n(['segmentos' => '4', 'rutas' => '2']), $n(['segmentos' => '16', 'rutas' => '1'])], [1, 1]);
ok('conjunto: de la ficha o del aliado', $n(['segmentos' => '4,16', 'edificio' => 'mar azul']), 3);
ok('negocio, tipo y uso', [$n(['segmentos' => '4', 'linea' => 'venta']), $n(['segmentos' => '8', 'linea' => 'venta', 'tipos' => 'Apartamento,Casa', 'destinaciones' => 'vivienda'])], [0, 1]);
ok('interés: el anuncio por el que preguntó y su presupuesto aparte del canon', [$n(['segmentos' => '1', 'barrios' => '26', 'relacion' => 'anuncio']), $n(['segmentos' => '1', 'valor_de' => 'presupuesto', 'valor_min' => '8000000']), $n(['segmentos' => '1', 'valor_de' => 'canon', 'valor_max' => '3000000'])], [1, 1, 1]);
ok('recencia', [$n(['segmentos' => '1']), $n(['segmentos' => '1', 'recencia' => '30'])], [3, 2]);
ok('historial', [$n(['segmentos' => '16', 'historial' => 'refirio']), $n(['segmentos' => '4', 'historial' => 'con_negocio']), $n(['segmentos' => '4', 'historial' => 'sin_negocio'])], [1, 0, 2]);
ok('canal', [$n(['segmentos' => '16', 'canal' => 'whatsapp']), $n(['segmentos' => '16', 'canal' => 'email'])], [1, 1]);
$si = ['permisos' => [['id' => '1', 'accion' => 'autoriza', 'id_autorizacion' => '0', 'canales' => 'whatsapp', 'finalidades' => 'referidos', 'formato' => '', 'prueba' => 'mensaje', 'celulares' => '3001110001', 'correos' => '']]] + $nada;
ok('habilitados, con la finalidad de la regla', [$ve(['segmentos' => '4'], $si)['seleccion']['habilitados_unicos'], $ve(['segmentos' => '4', 'finalidad' => 'ofertas'], $si)['seleccion']['habilitados_unicos']], [1, 0]);

// ---- Lo pendiente y la protección
ok('un grupo sin fuente no es cero', [$ve(['segmentos' => '7'])['estado'], $ve(['segmentos' => '7'])['seleccion'], $ve(['segmentos' => '4,7'])['estado'], $ve(['segmentos' => '4,7'])['por_segmento'][1]['identidades']], ['pendiente', null, 'parcial', null]);
$r = $ve(['segmentos' => '4', 'estratos' => '4'], null, false);
ok('sin sesión, menos de cinco no se muestra', [$r['seleccion']['identidades'], $r['por_segmento'][0]['identidades'], $r['sin_dato'][0]['identidades']], [null, null, null]);
ok('sin datos personales', preg_match('/300\d{7}|example\.test|4567891\d/', json_encode($ve(['segmentos' => '1,4,8,16']))), 0);
echo $fallas ? "{$fallas} fallas\n" : "RedSegmentosTest OK\n";
exit($fallas ? 1 : 0);
