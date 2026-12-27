<?php
// TerrenoOfrecido.php - Qué terreno corresponde al precio de un lote y si está validado (SKC 3.1.9.5). Sin base de datos.
//
// Es la misma regla del panel comercial (src/Commercial/PropertyData/LandState.php) y las dos cumplen terreno_casos.json, copia de
// resources/inmuebles/terreno-casos.json: un cambio va en los dos. El área de la ficha nunca se da por ofrecida, y lo validado
// deja de valer si después cambia esa área o el precio de la línea.

class TerrenoOfrecido
{
  const LINEAS = ['arriendo', 'venta'];

  /** Área y precios con los que se validó. */
  public static function huella(?float $area, array $precios): string
  {
    $p = fn($v) => (float) $v > 0 ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : '-';
    return $p($area) . '|' . $p($precios['arriendo'] ?? null) . '|' . $p($precios['venta'] ?? null);
  }

  /**
   * @param array $precios arriendo y venta: solo las líneas que ofrece
   * @param array $filas de lo más viejo a lo más nuevo: operacion ('' = las dos), total, ofrecida, alcance, base, estado, huella
   * @param string $conjuntoDe código del lote que lo lleva en su conjunto
   */
  public static function resolver(?float $area, array $precios, array $filas, string $conjuntoDe = ''): array
  {
    $n = fn($v) => is_numeric($v) && (float) $v > 0 ? round((float) $v, 2) : null;
    $lineas = array_keys(array_filter(array_intersect_key($precios, array_flip(self::LINEAS)), fn($v) => (float) $v > 0)) ?: array_keys($precios) ?: ['venta'];
    $hoy = explode('|', self::huella($area, $precios));
    $out = [];
    foreach ($lineas as $l) {
      $suyas = array_values(array_filter($filas, fn($f) => in_array((string) $f['operacion'], ['', $l], true)));
      $f = $suyas ? $suyas[count($suyas) - 1] : null;
      if ($f === null) {
        $out[$l] = ['estado' => $conjuntoDe !== '' ? 'en_conjunto' : ((float) $area > 0 ? 'sin_declarar' : 'sin_superficie'), 'total' => null, 'ofrecida' => null, 'alcance' => 'por_confirmar', 'base' => 'por_confirmar', 'fila' => null];
        continue;
      }
      $antes = explode('|', (string) $f['huella']) + ['', '', ''];
      $k = $l === 'arriendo' ? 1 : 2;
      $estado = (string) $f['estado'] !== 'validado' ? 'por_validar' : ($antes[0] === $hoy[0] && $antes[$k] === $hoy[$k] ? 'validado' : 'cambio');
      $out[$l] = ['estado' => $estado, 'total' => $n($f['total'] ?? null), 'ofrecida' => $n($f['ofrecida'] ?? null), 'alcance' => (string) $f['alcance'], 'base' => (string) $f['base'], 'fila' => $f];
    }
    $uno = $out[$lineas[0]];
    foreach ($out as $x) {
      if ([$x['ofrecida'], $x['alcance'], $x['base']] !== [$uno['ofrecida'], $uno['alcance'], $uno['base']]) {
        return ['estado' => 'distinto_por_operacion', 'validado' => false, 'total' => $uno['total'], 'ofrecida' => null, 'alcance' => 'por_confirmar', 'base' => 'por_confirmar', 'fila' => null, 'lineas' => $out];
      }
      if ($x['estado'] !== 'validado' && $uno['estado'] === 'validado') $uno = $x;
    }
    return ['estado' => $uno['estado'], 'validado' => $uno['estado'] === 'validado'] + $uno + ['lineas' => $out];
  }
}
