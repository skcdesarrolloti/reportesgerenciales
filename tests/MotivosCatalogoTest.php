<?php
// php tests/MotivosCatalogoTest.php — códigos y categorías de los motivos (sin base de datos). Si el panel comercial está
// en la carpeta de al lado, comprueba que la copia de sus listas siga igual.
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../MotivosCatalogo.php';
require_once __DIR__ . '/../MotivosCierre.php';

$fallas = 0;
function check($nombre, $esperado, $real)
{
  global $fallas;
  if ($esperado !== $real) {
    $fallas++;
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', real ' . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n");
  }
}

// Códigos
check('motivo exacto', 'M05', MotivosCatalogo::codigoMotivo('No le alcanzaba el presupuesto'));
check('sinónimo sin tildes ni mayúsculas', 'M08', MotivosCatalogo::codigoMotivo('  se CANSÓ de esperar '));
check('texto de WordPress', 'M17', MotivosCatalogo::codigoMotivo('No aprobado por aseguradora'));
check('vacío = desconocido', 'M00', MotivosCatalogo::codigoMotivo(''));
check('motivo desconocido', 'M00', MotivosCatalogo::codigoMotivo('Motivo desconocido'));
check('escrito con Otro', 'M24', MotivosCatalogo::codigoMotivo('Se fue del país'));
check('pausa', 'P07', MotivosCatalogo::codigoPausa('Está buscando codeudor'));
check('pausa con otro texto del mismo código', 'P10', MotivosCatalogo::codigoPausa('Esperando aprobación interna'));
check('pausa escrita', 'P15', MotivosCatalogo::codigoPausa('Viaje largo'));

// Categorías
check('categoría automática', 'precio', MotivosCatalogo::categoria('desistimiento', 'Mejor oferta económica'));
check('lo que pasó va en Excepción', 'otros', MotivosCatalogo::categoria('cierre', 'Inmueble vendido'));
check('Otro va en Excepción', 'otros', MotivosCatalogo::categoria('cierre', 'Otro'));
check('sin motivo no tiene categoría', null, MotivosCatalogo::categoria('cierre', ''));
check('pausa por código', 'requisitos', MotivosCatalogo::categoria('postergacion', 'Esperando documentos del cliente'));
check('aprobación interna depende de nosotros', 'atencion', MotivosCatalogo::categoria('postergacion', 'Esperando aprobación interna'));
$eleg = MotivosCatalogo::elegidas(['desistimiento' => ['sefuedelpais' => 'personal', 'otro' => 'xx'], 'postergacion' => ['viajelargo' => 'interno'], 'cierre' => ['algo' => 'cliente']]);
check('elegida a mano manda', 'personal', MotivosCatalogo::categoria('desistimiento', 'Se fue del país', $eleg));
check('categoría inválida se ignora', false, isset($eleg['desistimiento']['otro']));
check('categoría anterior de postergación se traduce', 'atencion', $eleg['postergacion']['viajelargo']);
check('categoría anterior se traduce', 'personal', $eleg['cierre']['algo']);

// Negocio y familia (para comparar con la encuesta)
check('arriendo', 'arriendo', MotivosCatalogo::negocio('Arriendo'));
check('arriendo y venta', 'arriendo_venta', MotivosCatalogo::negocio('Arriendo y venta'));
check('captación', 'otros', MotivosCatalogo::negocio('Captacion'));
check('familia atención = servicio', 'servicio', MotivosCatalogo::familia('M10'));
check('familia problemas del inmueble = inventario', 'inventario', MotivosCatalogo::familia('M13'));
check('familia propietario', 'propietario', MotivosCatalogo::familia('M14'));
check('familia otro', 'otro', MotivosCatalogo::familia('M24'));
check('familia desconocida', 'desconocido', MotivosCatalogo::familia('M00'));
check('resultado de la encuesta', 'directo', MotivosCatalogo::resultadoEncuesta('R02'));
check('rechazo no dice qué decidió', 'desconocido', MotivosCatalogo::resultadoEncuesta('R07'));

// Reporte: filas agregables
$f = MotivosCierre::filaCierre(['tema_ayuda' => 'Arriendo', 'estado_comercial' => 'Desistido', 'id_empleado' => '12', 'motivo_cierre' => 'Se cansó de esperar', '_por_actividad' => 0], 3, []);
check('fila de cierre', ['m' => 3, 'emp' => '12', 'neg' => 'arriendo', 'tema' => 'Arriendo', 'est' => 'Desistido', 'mot' => 'Se cansó de esperar', 'cod' => 'M08', 'cat' => 'atencion', 'pa' => 0, 'n' => 1], $f);
check('agrupar suma iguales', [['a' => 1, 'n' => 3], ['a' => 2, 'n' => 1]], MotivosCierre::agrupar([['a' => 1, 'n' => 1], ['a' => 2, 'n' => 1], ['a' => 1, 'n' => 2]]));

// La copia sigue igual al panel comercial (si está al lado).
$panel = __DIR__ . '/../../../control-servicios-comerciales/src/Commercial/Closures/';
if (is_file($panel . 'ClosureCatalog.php')) {
  $cc = file_get_contents($panel . 'ClosureCatalog.php');
  preg_match_all("/'(M\d\d)' => \['(\w+)', '([^']+)'/u", $cc, $m, PREG_SET_ORDER);
  $panelMot = [];
  foreach ($m as $x) $panelMot[$x[1]] = [$x[2], $x[3]];
  $mio = array_map(fn($v) => [$v[0], $v[1]], MotivosCatalogo::MOTIVOS);
  check('motivos iguales al panel', $panelMot, $mio);
  preg_match_all("/'(P\d\d)' => \[([^\]]+)\]/u", substr($cc, strpos($cc, 'const PAUSES')), $m, PREG_SET_ORDER);
  $panelP = [];
  foreach ($m as $x) { preg_match_all("/'([^']+)'/u", $x[2], $t); $panelP[$x[1]] = $t[1]; }
  check('pausas iguales al panel', $panelP, MotivosCatalogo::PAUSAS);
  $venta = strpos($cc, 'const SALE_RESULTS');
  preg_match_all("/'(R\d\d)' => \['(Comp[^']+|[^']+comprar)'/u", substr($cc, (int) $venta), $m, PREG_SET_ORDER);
  check('resultados de venta iguales al panel', array_diff_key(MotivosCatalogo::RESULTADOS_VENTA, ['R01' => 1]), array_column($m, 2, 1));
  preg_match_all("/'([RA]\d\d)' => \['([^']+)', '([^']+)'/u", substr($cc, 0, (int) $venta), $m, PREG_SET_ORDER);
  $panelR = [];
  foreach ($m as $x) $panelR[$x[1]] = [$x[2], $x[3]];
  check('resultados iguales al panel', $panelR, MotivosCatalogo::RESULTADOS);
  $rc = file_get_contents($panel . 'ReasonCategories.php');
  preg_match_all("/'(P\d\d)' => '(\w+)'/u", $rc, $m, PREG_SET_ORDER);
  $panelPC = [];
  foreach ($m as $x) $panelPC[$x[1]] = $x[2];
  check('categorías de pausa iguales al panel', $panelPC, MotivosCatalogo::PAUSA_CATEGORIA);
  echo "Comparado con el panel comercial.\n";
} else {
  echo "Panel comercial no está al lado: no se comparan las listas.\n";
}

if ($fallas) { echo "{$fallas} fallas\n"; exit(1); }
echo "MotivosCatalogoTest: todo bien\n";
