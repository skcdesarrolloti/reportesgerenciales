<?php
require_once __DIR__ . '/../FuncionariosReporteConfig.php';
define('DB_PREFIX', 'test_');

class TestRows
{
  public $num_rows;
  private $rows;
  public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
  public function fetch_assoc() { return array_shift($this->rows); }
}
class TestStatement
{
  private $db;
  private $mode;
  private $ids;
  public function __construct($db) { $this->db = $db; }
  public function bind_param($types, &$mode, &$ids) { $this->mode = &$mode; $this->ids = &$ids; }
  public function execute() {
    if ($this->db->failWrite) return false;
    $this->db->row = ['mode' => $this->mode, 'ids_json' => $this->ids];
    return true;
  }
  public function close() {}
}
class TestDatabase
{
  public $exists = false;
  public $row = null;
  public $failWrite = false;
  public function real_escape_string($s) { return addslashes($s); }
  public function query($sql) {
    if (strpos($sql, 'SHOW TABLES') === 0) return new TestRows($this->exists ? [['table' => 'test']] : []);
    if (strpos($sql, 'CREATE TABLE') === 0) { $this->exists = true; return true; }
    if (strpos($sql, 'SELECT mode') === 0) return new TestRows($this->row ? [$this->row] : []);
    if (strpos($sql, 'SELECT COALESCE') === 0) return new TestRows([['id' => '9'], ['id' => '5']]);
    throw new RuntimeException('Unexpected query');
  }
  public function prepare($sql) { return new TestStatement($this); }
}
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function throws($fn, $type) {
  try { $fn(); } catch (Throwable $e) { check($e instanceof $type, 'Wrong exception'); return; }
  throw new RuntimeException('Expected exception');
}
$db = new TestDatabase();
check(FuncionariosReporteConfig::read($db) === ['mode' => 'all', 'ids' => []], 'First use shows all active employees');
check(!$db->exists, 'GET must not create tables');
$selection = ['mode' => 'selected', 'ids' => [9, ' 5 ', '9']];
FuncionariosReporteConfig::save($db, $selection);
check(FuncionariosReporteConfig::read($db) === ['mode' => 'selected', 'ids' => ['9', '5']], 'Selections survive a new read');
$oldRow = $db->row;
foreach ([['mode' => 'selected', 'ids' => ['999']], ['mode' => 'all'], ['mode' => 'invalid', 'ids' => []], ['mode' => 'selected', 'ids' => [[]]], ['mode' => 'selected', 'ids' => ['9 OR 1=1']]] as $bad) {
  throws(function () use ($db, $bad) { FuncionariosReporteConfig::save($db, $bad); }, InvalidArgumentException::class);
  check($db->row === $oldRow, 'Invalid input must preserve saved configuration');
}
FuncionariosReporteConfig::save($db, ['mode' => 'selected', 'ids' => []]);
check(FuncionariosReporteConfig::read($db) === ['mode' => 'selected', 'ids' => []], 'An empty selection must not fall back to all');
$db->failWrite = true;
throws(function () use ($db) { FuncionariosReporteConfig::save($db, ['mode' => 'all', 'ids' => []]); }, RuntimeException::class);
check(FuncionariosReporteConfig::read($db)['mode'] === 'selected', 'Failed saves preserve old selection');
$db->row['ids_json'] = 'invalid JSON';
throws(function () use ($db) { FuncionariosReporteConfig::read($db); }, InvalidArgumentException::class);
echo "OK: configuration validation, read/write, empty selections and failures (isolated DB double).\n";
