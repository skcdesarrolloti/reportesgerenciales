<?php
require_once __DIR__ . '/../PresupuestosAnuales.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

$meses = array_fill(1, 12, 0);
$meses[1] = 500; $meses[6] = 520; $meses[11] = 540;

// Oferta inmobiliaria (cantidad) es saldo: el año vale lo del último mes con meta.
check('oferta es saldo', true, PresupuestosAnuales::esTipoSaldo('Oferta Inmobiliaria', 'cantidad'));
check('oferta con tildes/espacios', true, PresupuestosAnuales::esTipoSaldo('  oferta  inmobiliaria ', 'cantidad'));
check('oferta en valor no es saldo', false, PresupuestosAnuales::esTipoSaldo('Oferta inmobiliaria', 'valor'));
check('total oferta = ultimo mes', 540.0, PresupuestosAnuales::totalAnual($meses, 'Oferta inmobiliaria', 'cantidad'));

// Metas en %: promedio de los meses con meta.
check('efectividad es porcentaje', true, PresupuestosAnuales::esTipoPorcentaje('Efectividad de precaptación'));
check('efectividad sin tilde', true, PresupuestosAnuales::esTipoPorcentaje('Efectividad de precaptacion'));
check('precaptaciones no es %', false, PresupuestosAnuales::esTipoPorcentaje('Precaptaciones'));
check('total % = promedio', 520.0, PresupuestosAnuales::totalAnual($meses, 'Efectividad de precaptación', 'cantidad'));
check('total % sin metas = 0', 0, PresupuestosAnuales::totalAnual(array_fill(1, 12, 0), 'Efectividad de precaptación', 'cantidad'));

// El resto se suma.
check('captaciones se suma', 1560.0, (float) PresupuestosAnuales::totalAnual($meses, 'Captaciones', 'cantidad'));
check('oferta en valor se suma', 1560.0, (float) PresupuestosAnuales::totalAnual($meses, 'Oferta inmobiliaria', 'valor'));

echo "OK\n";
