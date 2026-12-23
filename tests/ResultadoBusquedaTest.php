<?php
// php tests/ResultadoBusquedaTest.php — resultado y causa de cada búsqueda (sin base de datos). Con cartera al lado, prueba su lector.
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../DemandaArriendo.php';

$fallas = 0;
function ok($cond, $nombre)
{
  global $fallas;
  echo ($cond ? 'ok   - ' : 'FALLA - ') . $nombre . "\n";
  if (!$cond) $fallas++;
}
$ts = fn($f) => (new DateTimeImmutable($f, new DateTimeZone('America/Bogota')))->getTimestamp();
$R = 'ResultadoBusqueda';
$ahora = $ts('2027-02-10 09:00');

// --- Códigos
$malos = [];
foreach (array_keys(MotivosCatalogo::MOTIVOS) as $m) if (!array_key_exists($m, $R::DE_MOTIVO) || ($R::DE_MOTIVO[$m] !== null && !in_array($R::DE_MOTIVO[$m], $R::CODIGOS, true))) $malos[] = $m;
ok($malos === [], 'cada motivo del panel tiene su código de Gestión Financiera: ' . implode(',', $malos));
$cod = fn($motivo) => $R::codigo($motivo, ($c = DemandaArriendo::causaCierre($motivo))['causa'], $c['subcausa']);
ok($cod('Presupuesto del cliente insuficiente') === 'precio' && $cod('Perdió interés por falta de seguimiento') === 'seguimiento' && $cod('El inmueble ya no está disponible') === 'desactualizado' && $cod('No consiguió codeudor') === 'requisitos', 'motivos de la lista');
ok($cod('Encontró otro inmueble') === 'competencia' && $cod('Se fue del país') === 'pendiente' && $cod('') === 'pendiente', 'uno escrito a mano se reconoce o queda pendiente');
ok($cod('Sin respuesta del cliente') === null && $cod('Negocio realizado') === null && $cod('Tarea duplicada') === null, 'silencio, negocio y duplicada no son causa de pérdida');

// --- El cierre
$cierre = function (string $motivo, ?string $inferida = null) {
  $c = DemandaArriendo::causaTarea($motivo, $inferida === null ? null : ['tipo' => 'inferida', 'categoria' => $inferida, 'evidencia' => ['campo' => 'x', 'evento' => 'h:1']]);
  return ['fecha' => null, 'motivo' => $motivo ?: null, 'causa' => $c['causa'], 'subcausa' => $c['subcausa'], 'tipo_causa' => $c['tipo'], 'causa_declarada' => $c['declarada'], 'causa_inferida' => $c['inferida']];
};
$n = 0;
$evento = function (array $x = []) use (&$n, $ts) { $n++; return ['id' => "cierre:{$n}", 'fila' => $x + ['id' => $n, 'accion' => 'cierre', 'resultado' => 'R05', 'motivo' => '', 'motivo_codigo' => '', 'motivo_fuente' => 'cliente', 'revision' => '', 'fecha' => $ts('2027-01-17'), 'no_contactar' => 0]]; };
$enc = fn($motivo, $x = []) => $x + ['id' => 5, 'estado' => 'respondida', 'nota' => 4, 'revisar' => 0, 'conclusion' => '', 'respondida_en' => $ts('2027-01-18 10:00'), 'respuesta' => json_encode(['motivo' => $motivo])];
$c = $R::cierre($cierre('Presupuesto del cliente insuficiente'), 9, $evento(['resultado' => 'R03']), $enc('precio'), $ahora);
ok($c['codigo_principal'] === 'precio' && $c['causas_secundarias'] === ['competencia'] && $c['causa_confirmada_cliente'] === 'precio' && substr($c['fecha_confirmacion'], 0, 10) === '2027-01-18' && $c['motivo_codigo'] === 'M05', 'causa principal, secundaria y confirmada por el cliente');
$c = $R::cierre($cierre('Presupuesto del cliente insuficiente'), 9, $evento(), $enc('requisitos'), $ahora);
ok($c['codigo_principal'] === 'precio' && $c['causa_confirmada_cliente'] === 'requisitos' && $c['respuesta_cliente']['coincide'] === false, 'confirmación contradictoria: se conserva lo declarado y lo que dijo el cliente');
ok($R::cierre($cierre('Se cansó de esperar'), 9, $evento(), $enc('servicio'), $ahora)['causa_confirmada_cliente'] === 'demora', '«La atención o el seguimiento» confirma la que ya estaba');
ok($R::cierre($cierre('Se cansó de esperar'), 9, $evento(), $enc('inventario'), $ahora)['causa_confirmada_cliente'] === null, 'una respuesta que junta varias causas no se adivina');
ok($R::cierre($cierre('Se cansó de esperar'), 9, $evento(), ['estado' => 'enviada', 'vence' => 0] + $enc('precio'), $ahora)['respuesta_cliente'] === null, 'sin responder la encuesta no hay confirmación');
ok($R::cierre($cierre('Motivo desconocido'), 9, $evento(['resultado' => 'R02']), null, $ahora)['codigo_principal'] === 'directa', 'si no se sabe por qué, queda con quién cerró');
$c = $R::cierre($cierre('Falta de respuesta del cliente'), 9, $evento(['resultado' => 'R06']), null, $ahora);
ok($c['sin_respuesta'] === true && $c['codigo_principal'] === null, 'silencio: indicador propio y sin causa');
$c = $R::cierre($cierre('', 'Desistido: No hubo acuerdo economico'), 9, null, null, $ahora);
ok($c['codigo_principal'] === null && $c['causa_inferida']['codigo_principal'] === 'precio' && $c['id_cierre'] === 'cierre:tarea-9', 'una inferida va solo en causa_inferida');
ok($R::cierre($cierre('', 'El cliente dejo de responder'), 9, null, null, $ahora)['sin_respuesta'] === null, 'un indicio de silencio no lo afirma');
ok($R::cierre($cierre(''), 9, null, null, $ahora)['codigo_principal'] === 'pendiente', 'sin motivo: pendiente');

// --- El resultado de la búsqueda completa
$t = fn($id, $estado, $x = []) => $x + ['_ID' => $id, 'estado' => 'Cerrado', 'estado_comercial' => $estado, 'motivo_cierre' => '', 'fecha_cierre' => $ts('2027-01-17'), 'fecha_retomar' => null];
$r = $R::resultado([$t(1, 'Trasladado'), $t(2, 'Desistido', ['motivo_cierre' => 'Mejor oferta económica'])], [2 => [$evento()]], null, $ahora);
ok($r['estado'] === 'perdida' && $r['id_tarea'] === 2 && substr($r['fecha_resultado'], 0, 10) === '2027-01-17' && $r['recuperable'] === null, 'cambio de consultor: manda la última tarea, y es una sola pérdida');
ok($R::resultado([$t(1, 'Desistido', ['motivo_cierre' => 'Sin respuesta del cliente'])], [], null, $ahora)['estado'] === 'sin_respuesta', 'silencio');
$r = $R::resultado([$t(1, 'Nuevo', ['estado' => 'En proceso'])], [1 => [$evento()]], null, $ahora);
ok($r['estado'] === 'abierta' && $r['reabierta'] === true && $r['id_cierre'] === null, 'reapertura: vuelve a estar abierta y lo dice');
$r = $R::resultado([$t(1, 'Desistido'), $t(2, 'Desistido')], [], ['ts' => $ts('2027-03-05')], $ts('2027-04-01'));
ok($r['estado'] === 'negocio' && $r['negocio_vinculado'] === true && substr($r['fecha_resultado'], 0, 10) === '2027-03-05', 'un negocio posterior al período prevalece sobre la pérdida');
$r = $R::resultado([$t(1, 'Postergado', ['estado' => 'Postergado', 'fecha_retomar' => $ts('2027-03-01 07:00')])], [], null, $ahora);
ok($r['estado'] === 'postergada' && substr($r['proxima_gestion'], 0, 10) === '2027-03-01' && $r['recuperable'] === null, 'postergada con su retoma, sin suponer que se recupera');
ok($R::resultado([$t(1, 'Desistido')], [1 => [$evento(['no_contactar' => 1])]], null, $ahora)['recuperable'] === false, 'pidió que no lo contacten: no es recuperable');
ok($R::resultado([$t(1, 'Entregado')], [], null, $ahora)['negocio_vinculado'] === false, 'entregada sin contrato vinculado: negocio, y se dice que falta el vínculo');
ok($R::resultado([$t(1, 'Vendido', ['_sin_venta' => 'pendiente'])], [], null, $ahora)['estado'] === 'por_aclarar' && $R::resultado([$t(1, 'Vendido', ['_sin_venta' => 'externa'])], [], null, $ahora)['estado'] === 'perdida', 'Vendido sin venta registrada: por aclarar, o perdida si compró por fuera');
$r = $R::resultado([$t(1, 'Vendido')], [], ['ts' => $ts('2026-08-31 12:00'), 'id' => 'venta:1'], $ahora);
ok($r['estado'] === 'negocio' && $r['id_negocio'] === 'venta:1' && substr($r['fecha_ejecucion'], 0, 10) === '2026-08-31', 'la venta con su clave y su fecha de ejecución, para poder cortar por fecha');
ok($R::cierre($cierre('Se cansó de esperar'), 9, $evento(['motivo_secundario' => 'Mejor oferta económica']), null, $ahora)['causas_secundarias'] === ['precio'], 'el otro motivo que influyó va como causa secundaria');
ok($R::resultado([$t(1, 'Duplicado')], [], null, $ahora)['estado'] === 'excluida', 'duplicada: fuera');

// --- El lector de Gestión Financiera
$cartera = __DIR__ . '/../../../cartera/app/autoload.php';
if (is_file($cartera)) {
  require_once $cartera;
  if (class_exists('App\Services\MarketUnmet')) {
    ok(array_diff($R::CODIGOS, array_keys(\App\Services\MarketUnmet::CAUSES)) === [], 'los códigos son los que lee MarketUnmet');
    $fila = fn($id, $c, $grupo = 'perdida') => ['id_busqueda' => (string) $id, 'creada' => '2027-01-05', 'estado' => ['grupo' => $grupo], 'demanda' => [], 'cierre' => $c];
    $s = \App\Services\MarketDemandProfile::profile([
      $fila(1, $R::cierre($cierre('Encontró otro inmueble'), 1, $evento(), null, $ahora)), $fila(2, $R::cierre($cierre('Presupuesto del cliente insuficiente'), 2, $evento(), $enc('requisitos'), $ahora)),
      $fila(3, $R::cierre($cierre('Sin respuesta del cliente'), 3, $evento(['resultado' => 'R06']), null, $ahora)), $fila(4, $R::cierre($cierre('', 'Desistido: Demora operativa'), 4, null, null, $ahora)),
    ], false)['unmet'];
    ok($s['states'] === ['lost' => 3, 'pending' => 1], 'su 2.3 cuenta 3 pérdidas y deja el silencio aparte');
    ok(array_keys($s['months']) == ['competencia', 'requisitos', 'demora'] && array_sum($s['sources']) === 3 && ($s['sources']['Inferida'] ?? 0) === 1, 'reconoce la causa y separa la inferida');
  }
}

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "ResultadoBusquedaTest: todo bien\n";
