<?php
// HorasComerciales.php - Horas de la jornada comercial entre dos momentos: lunes a viernes de 8 a 12 y de 2 a 6, sábados de 8 a
// 12, sin domingos ni festivos. Copia de la regla de Gestión Financiera (cartera, CommercialHours): mantener ambas iguales.
require_once __DIR__ . '/ColombiaBusinessCalendar.php';

class HorasComerciales
{
  const BOGOTA = 18000; // UTC-5, sin horario de verano

  /** Horas entre dos momentos (unix); null si falta uno o están al revés. */
  public static function entre(?int $desde, ?int $hasta): ?float
  {
    if (!$desde || !$hasta || $desde > $hasta) return null;
    $seg = 0;
    for ($dia = intdiv($desde - self::BOGOTA, 86400) * 86400 + self::BOGOTA; $dia < $hasta; $dia += 86400) {
      foreach (self::turnos($dia) as [$a, $b]) $seg += max(0, min($hasta, $dia + $b * 3600) - max($desde, $dia + $a * 3600));
    }
    return (float) ($seg / 3600);
  }

  private static function turnos(int $dia): array
  {
    $n = (int) gmdate('N', $dia);
    if ($n === 7 || isset(SkcColombiaBusinessCalendar::holidays((int) gmdate('Y', $dia))[gmdate('Y-m-d', $dia)])) return [];
    return $n === 6 ? [[8, 12]] : [[8, 12], [14, 18]];
  }
}
