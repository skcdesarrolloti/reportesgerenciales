<?php
define('DB_PREFIX', 'test_');
require_once __DIR__ . '/../TicketsSla.php';

function check($nombre, $esperado, $real)
{
  if ($esperado !== $real) {
    fwrite(STDERR, "FALLA {$nombre}: esperado " . json_encode($esperado) . ', real ' . json_encode($real) . "\n");
    exit(1);
  }
}

class TestResult
{
  public $num_rows;
  private $row;
  public function __construct($row) { $this->row = $row; $this->num_rows = $row ? 1 : 0; }
  public function fetch_assoc() { return $this->row; }
}

class TestDb extends mysqli
{
  public $valor;
  public function __construct($valor) { $this->valor = $valor; }
  #[\ReturnTypeWillChange]
  public function real_escape_string($texto) { return $texto; }
  #[\ReturnTypeWillChange]
  public function query($sql, $mode = MYSQLI_STORE_RESULT)
  {
    if (strpos($sql, 'SHOW TABLES') === 0) return new TestResult(['x' => 1]);
    return new TestResult($this->valor === null ? null : ['valor' => $this->valor]);
  }
}

$limites = ['mantenimiento' => 9, 'preventiva' => 4];
check('mantenimiento', 9, TicketsSla::limiteCaso('Reparaciones necesarias', $limites));
check('acentos', 9, TicketsSla::limiteCaso('Mejoras útiles', $limites));
check('preventiva', 4, TicketsSla::limiteCaso('Revisión preventiva', $limites));
check('otro tema', null, TicketsSla::limiteCaso('Servicio publico critico', $limites));

check('valores por defecto', ['mantenimiento' => 7, 'preventiva' => 5], TicketsSla::limitesCasos(new TestDb(null)));
$guardado = json_encode(['version' => 1, 'settings' => ['admin_due_calendar_days' => [
  'casos_mantenimiento_actualizacion_dias' => 12,
  'casos_preventiva_actualizacion_dias' => 3,
]]]);
check('lee Configurar Vencimientos', ['mantenimiento' => 12, 'preventiva' => 3], TicketsSla::limitesCasos(new TestDb($guardado)));

echo "OK\n";
