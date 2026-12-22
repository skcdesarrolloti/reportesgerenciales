<?php
// php tests/MediosOrigenTest.php - Reglas de MediosOrigen (sin base de datos).
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'wp_');
require __DIR__ . '/../MediosOrigen.php';

$fallas = 0;
function ok(string $que, $real, $esperado): void
{
  global $fallas;
  if ($real === $esperado) return;
  $fallas++;
  echo "FALLA {$que}\n  esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n  real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}

// La copia del panel comercial, si está al lado, es igual.
$panel = __DIR__ . '/../../../control-servicios-comerciales/resources/medios/equivalencias.json';
if (is_file($panel)) ok('equivalencias iguales a las del panel comercial', json_decode(file_get_contents($panel), true), MediosOrigen::definicion());

$medio = fn($id, $n, $slug, $alias = [], $activo = 1) => ['id' => $id, 'nombre' => $n, 'slug' => $slug, 'aliases' => json_encode($alias), 'activo' => $activo];
$lista = [
  $medio(1, 'Finca Raíz', 'finca-raiz', ['fincaraiz']), $medio(2, 'WhatsApp', 'whatsapp'), $medio(3, 'Referidos', 'referidos', ['Referido']),
  $medio(4, 'Publicidad', 'publicidad'), $medio(5, 'Metro Cuadrado', 'metro-cuadrado', [], 0), $medio(6, 'Instagram', 'instagram', ['ig']), $medio(7, 'Valla nueva', 'valla-nueva'),
];
$cambio = fn($clave, $o, $c, $f) => ['clave' => $clave, 'origen' => $o, 'canal' => $c, 'nota' => 'Porque sí', 'fecha' => $f];
$cat = MediosOrigen::catalogo($lista, [$cambio('publicidad', 'google', '', 1790000000), $cambio('publicidad', 'facebook', '', 1790000100)]);
$de = fn($t) => array_values(array_intersect_key(MediosOrigen::medio($cat, $t) ?? [], array_flip(['nombre', 'origen', 'canal', 'decision'])));
ok('un portal es un origen', $de('FINCA RAIZ'), ['Finca Raíz', 'finca_raiz', null, 'conservar']);
ok('código del panel de portales', $de('fincaraiz')[0], 'Finca Raíz');
ok('WhatsApp es un canal', $de('whatsapp'), ['WhatsApp', null, 'whatsapp', 'homologar']);
ok('renombrado conserva lo que significaba', $de('Referidos'), ['Referidos', 'referido', null, 'conservar']);
ok('vale la última corrección', $de('Publicidad'), ['Publicidad', 'facebook', null, 'corregido']);
ok('inactivo se sigue leyendo', $de('Metro Cuadrado'), ['Metro Cuadrado', 'metro_cuadrado', null, 'historico']);
ok('de otra aplicación', $de('WhatsApp IA'), ['WhatsApp IA', null, 'whatsapp', 'por_validar']);
ok('nuevo sin equivalencia', $de('Valla nueva'), ['Valla nueva', null, null, 'por_validar']);
ok('desconocido no se pierde', $de('Radio'), ['Radio', null, null, 'por_validar']);
ok('vacío', MediosOrigen::medio($cat, '  '), null);

$r = fn($m, $p = null, $c = null) => MediosOrigen::resolver($cat, $m, $p, $c);
$corto = fn($x) => [$x['medio'], $x['medio_primer_contacto'], $x['primer_contacto']['estado'], $x['origen']['codigo'], $x['origen']['fuente'], $x['canal_contacto']['codigo'], $x['canal_contacto']['fuente']];
$primero = fn($canal, $estado, $asiste = []) => ['first_channel' => $canal, 'status' => $estado, 'assisting' => json_encode($asiste)];
ok('solo el medio', $corto($r('Finca Raíz')), ['Finca Raíz', null, 'sin_calcular', 'finca_raiz', 'medio_de_la_tarea', null, null]);
$x = $r('WhatsApp', $primero('fincaraiz', 'confirmed', ['WhatsApp', 'Instagram', 'fincaraiz']));
ok('primer contacto dice el origen y la tarea el canal', $corto($x), ['WhatsApp', 'Finca Raíz', 'confirmado', 'finca_raiz', 'primer_contacto', 'whatsapp', 'medio_de_la_tarea']);
ok('asistencias sin repetir el primero', $x['primer_contacto']['asistencias'], ['WhatsApp', 'Instagram']);
ok('nombre y familia', [$x['origen']['nombre'], $x['origen']['familia'], $x['canal_contacto']['nombre']], ['Finca Raíz', 'portal', 'WhatsApp']);
ok('sin confirmar no se usa', $corto($r('WhatsApp', $primero('fincaraiz', 'ambiguous'))), ['WhatsApp', null, 'sin_confirmar', null, null, 'whatsapp', 'medio_de_la_tarea']);
ok('sin eventos el panel repite el medio: no es primer contacto', $corto($r('Instagram', $primero('Instagram', 'pending'))), ['Instagram', null, 'sin_contacto', 'instagram', 'medio_de_la_tarea', null, null]);
ok('manda la corrección, también para dejarlo por confirmar', $corto($r('Finca Raíz', $primero('fincaraiz', 'confirmed'), ['origen' => '', 'canal' => 'correo'])), ['Finca Raíz', 'Finca Raíz', 'confirmado', null, 'correccion', 'correo', 'correccion']);
ok('sin medio', $corto($r(null)), [null, null, 'sin_calcular', null, null, null, null]);

$caso = fn($mes, $m, $estudio, $entregada) => ['mes' => $mes, 'medio' => $m, 'origen' => $r($m)['origen'], 'canal' => $r($m)['canal_contacto'], 'resultados' => ['con_estudio' => $estudio, 'entregadas' => $entregada]];
$s = MediosOrigen::resumen([$caso('2026-02', 'WhatsApp', true, false), $caso('2026-01', 'WhatsApp', false, false), $caso('2026-01', 'Finca Raíz', true, true)]);
ok('total', $s['total'], ['casos' => 3, 'con_origen' => 1, 'con_canal' => 2, 'corregidos' => 0, 'por_primer_contacto' => 0, 'con_estudio' => 2, 'entregadas' => 1]);
ok('por confirmar al final', array_map(fn($o) => [$o['nombre'], $o['casos'], $o['entregadas']], $s['origenes']), [['Finca Raíz', 1, 1], ['Por confirmar', 2, 0]]);
ok('canales suman lo mismo', array_sum(array_column($s['canales'], 'casos')), 3);
ok('meses en orden', $s['por_mes'], [['mes' => '2026-01', 'casos' => 2, 'con_origen' => 1, 'con_canal' => 1], ['mes' => '2026-02', 'casos' => 1, 'con_origen' => 0, 'con_canal' => 1]]);
ok('qué medio deja sin origen', $s['por_confirmar'], [['medio' => 'WhatsApp', 'casos' => 2]]);
ok('sin casos', MediosOrigen::resumen([])['origenes'], []);

echo $fallas ? "{$fallas} fallas\n" : "OK\n";
exit($fallas ? 1 : 0);
