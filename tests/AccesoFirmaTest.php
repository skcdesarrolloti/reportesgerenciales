<?php
// php tests/AccesoFirmaTest.php — enlaces y sesiones firmados de Reportes gerenciales.
require_once __DIR__ . '/../AccesoFirma.php';

$fallas = 0;
function ok($cond, $msg)
{
  global $fallas;
  if ($cond) {
    echo "ok   - {$msg}\n";
  } else {
    $fallas++;
    echo "FALLA - {$msg}\n";
  }
}

$secreto = str_repeat('a1b2c3d4', 5);
$ahora = 1_800_000_000;

$enlace = AccesoFirma::enlace('1508', $secreto, $ahora);
$d = AccesoFirma::verificar($enlace, 'enlace', $secreto, $ahora + 60);
ok($d && $d['id'] === '1508', 'un enlace recién firmado es válido y trae el id_empleado');
ok(AccesoFirma::verificar($enlace, 'enlace', $secreto, $ahora + AccesoFirma::DURACION_ENLACE + 1) === null, 'el enlace vence a los 10 minutos');
ok(AccesoFirma::verificar($enlace, 'sesion', $secreto, $ahora) === null, 'un enlace no sirve como sesión');
ok(AccesoFirma::verificar($enlace, 'enlace', str_repeat('x', 40), $ahora) === null, 'con otro secreto no es válido');

// Cambiar el id dentro del enlace rompe la firma.
list($cuerpo, $firma) = explode('.', $enlace);
$datos = json_decode(AccesoFirma::deB64($cuerpo), true);
$datos['id'] = '1';
$falso = AccesoFirma::b64(json_encode($datos)) . '.' . $firma;
ok(AccesoFirma::verificar($falso, 'enlace', $secreto, $ahora) === null, 'no se puede cambiar el id sin el secreto');

$sesion = AccesoFirma::sesion('1508', $secreto, $ahora);
ok((AccesoFirma::verificar($sesion, 'sesion', $secreto, $ahora + 3600)['id'] ?? '') === '1508', 'la sesión es válida varias horas');
ok(AccesoFirma::verificar($sesion, 'sesion', $secreto, $ahora + AccesoFirma::DURACION_SESION + 1) === null, 'la sesión vence a las 12 horas');
ok(AccesoFirma::verificar('basura', 'sesion', $secreto, $ahora) === null, 'un texto cualquiera no es sesión');
ok(AccesoFirma::verificar($sesion, 'sesion', '', $ahora) === null, 'sin secreto nada es válido');

ok(AccesoFirma::limpiarClaves(['gestion', '/gestion/comercial', 'gestion', '<script>', 'DROP TABLE', '/presupuestos/consolidado']) === ['gestion', '/gestion/comercial', '/presupuestos/consolidado'], 'las claves se limpian y no se repiten');
ok(AccesoFirma::limpiarClaves('no-es-lista') === [], 'claves que no son lista quedan vacías');

echo $fallas ? "\n{$fallas} fallas\n" : "\nTodo bien\n";
exit($fallas ? 1 : 0);
