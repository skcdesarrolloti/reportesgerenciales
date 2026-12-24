<?php
// NecesidadesDemanda.php - Dos cosas que el panel guarda en scm_client_requirements y que no son un dato de lo que busca:
//
// - necesidad: esta tarea y otra del mismo cliente son la misma necesidad (arrendaría o compraría). Cada operación conserva su
//   tarea, su presupuesto y su id_busqueda; id_necesidad es la raíz común, para contarla una sola vez al consolidar.
// - operacion: el cliente cambió de arrendar a comprar o al revés, y cuándo. Un corte anterior (ficha_al) conserva lo que
//   buscaba entonces.
//
// Una publicación en arriendo y venta nunca crea una necesidad: solo lo que el equipo marcó en el panel.

class NecesidadesDemanda
{
  // Reglas (sin base de datos; tests/CalificacionTest.php)

  /** Vínculos vigentes [[tarea, otra]] de las filas en orden de id: por tarea vale la última. */
  public static function vinculos(array $filas, ?int $corte = null): array
  {
    $ult = [];
    foreach ($filas as $f) if ($f['campo'] === 'necesidad' && ($corte === null || (int) $f['fecha'] <= $corte)) $ult[(int) $f['id_ticket']] = $f['estado'] === 'confirmado' ? (int) json_decode((string) $f['valor'], true) : 0;
    $out = [];
    foreach ($ult as $a => $b) if ($b > 0) $out[] = [$a, $b];
    return $out;
  }

  /** Raíz de cada búsqueda unida: [id_busqueda => la menor de las unidas]. $origen: tarea => id_busqueda. */
  public static function raices(array $vinculos, array $origen): array
  {
    $padre = [];
    $raiz = function (int $x) use (&$padre) { while (($padre[$x] ?? $x) !== $x) $x = $padre[$x]; return $x; };
    foreach ($vinculos as [$a, $b]) {
      $a = $origen[$a] ?? $a; $b = $origen[$b] ?? $b;
      $padre += [$a => $a, $b => $b];
      [$x, $y] = [$raiz($a), $raiz($b)];
      $padre[max($x, $y)] = min($x, $y);
    }
    $out = [];
    foreach (array_keys($padre) as $x) $out[$x] = $raiz($x);
    return $out;
  }

  /** Cambios de operación de cada tarea: [_ID => [['ts', 'de', 'a']]]. */
  public static function cambios(array $filas): array
  {
    $out = [];
    foreach ($filas as $f) {
      if ($f['campo'] !== 'operacion' || !is_array($v = json_decode((string) $f['valor'], true))) continue;
      $out[(int) $f['id_ticket']][] = ['ts' => (int) $f['fecha'], 'de' => (string) ($v['de'] ?? ''), 'a' => (string) ($v['a'] ?? '')];
    }
    return $out;
  }

  /** Lo que buscaba en ese momento, según sus cambios. */
  public static function operacionAl(string $hoy, array $cambios, ?int $corte): string
  {
    if ($corte !== null) foreach ($cambios as $c) if ($c['ts'] > $corte) return $c['de'];
    return $hoy;
  }

  /** Para la fila: lo que pidió primero, lo que busca al corte y sus cambios. */
  public static function operacion(string $hoy, array $cambios, ?int $corte): array
  {
    return ['solicitada' => $cambios ? $cambios[0]['de'] : $hoy, 'vigente' => $hoy, 'al_corte' => self::operacionAl($hoy, $cambios, $corte),
      'cambios' => array_map(fn($c) => ['fecha' => DemandaArriendo::iso($c['ts']), 'de' => $c['de'], 'a' => $c['a']], $cambios)];
  }

  /** Necesidades de las dos operaciones, contando una sola vez las unidas. $lineas: ['Arriendo' => [id_busqueda…], 'Venta' => […]]. */
  public static function consolidar(array $lineas, array $raices): array
  {
    $r = array_map(fn($ids) => array_flip(array_map(fn($x) => $raices[$x] ?? $x, $ids)), $lineas);
    $ambas = count(array_intersect_key($r['Arriendo'], $r['Venta']));
    return ['arriendo' => count($r['Arriendo']), 'venta' => count($r['Venta']), 'en_ambas' => $ambas, 'unicas' => count($r['Arriendo']) + count($r['Venta']) - $ambas];
  }

  public static function idNecesidad(int $raiz): string
  {
    return 'n_' . substr(hash_hmac('sha256', 'necesidad:' . $raiz, DemandaArriendo::secretoSeudonimo()), 0, 16);
  }

  // Lectura (la hace DemandaArriendo, que tiene las consultas)

  /** Tareas que a ese corte eran de esta operación y hoy no, y al revés: ['entran' => ids, 'salen' => ids]. */
  public static function movidas(array $cambios, string $tema, int $corte): array
  {
    $out = ['entran' => [], 'salen' => []];
    foreach ($cambios as $id => $lista) {
      $antes = null;
      foreach ($lista as $c) if ($c['ts'] > $corte) { $antes = $c['de']; break; }
      if ($antes === null) continue;
      $ahora = $lista[count($lista) - 1]['a'];
      if ($antes === $tema && $ahora !== $tema) $out['entran'][] = $id;
      if ($antes !== $tema && $ahora === $tema) $out['salen'][] = $id;
    }
    return $out;
  }
}
