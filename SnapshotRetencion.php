<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';

/**
 * En meses vencidos solo se conservan el primer dia, el ultimo y el ultimo dia habil
 * (Tickets busca su corte en dias habiles). El mes en curso y el anterior quedan completos.
 */
class SnapshotRetencion
{
  /** @return string Primer dia del mes anterior: lo anterior a esta fecha se puede depurar. */
  public static function limite(string $hoy): string
  {
    return (new DateTimeImmutable($hoy))->modify('first day of previous month')->format('Y-m-d');
  }

  /** @param array $fechas fechas Y-m-d con snapshot, en cualquier orden */
  public static function clasificar(array $fechas, string $hoy): array
  {
    $limite = self::limite($hoy);
    $meses = [];
    foreach ($fechas as $fecha) {
      if ($fecha < $limite) $meses[substr($fecha, 0, 7)][] = $fecha;
    }
    ksort($meses);

    $resultado = [];
    foreach ($meses as $mes => $delMes) {
      sort($delMes);
      $conservar = [$delMes[0], $delMes[count($delMes) - 1]];
      foreach (array_reverse($delMes) as $fecha) {
        if (SkcColombiaBusinessCalendar::isBusinessDay($fecha)) {
          $conservar[] = $fecha;
          break;
        }
      }
      $conservar = array_values(array_unique($conservar));
      sort($conservar);
      $resultado[$mes] = [
        'conservar' => $conservar,
        'eliminar' => array_values(array_diff($delMes, $conservar)),
      ];
    }
    return $resultado;
  }
}
