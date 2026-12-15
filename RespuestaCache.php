<?php
// RespuestaCache.php - Guarda unos minutos la respuesta JSON de los reportes lentos.
//
// Llamadas (~35 s) y Conversión de tareas (~25 s en un año completo) se arman con consultas pesadas.
// La primera vez se calcula y se guarda en cache/respuestas; mientras esté vigente se responde desde el
// archivo. Solo se guardan respuestas 200 con JSON válido y sin error. «Actualizar» de la pantalla envía
// sin_cache=1: se recalcula y se reemplaza lo guardado. La respuesta lleva X-Reporte-Cache: HIT, MISS o BYPASS.
class RespuestaCache
{
  /** Periodo que incluye el mes en curso (o reporte con datos hasta hoy): 15 minutos. */
  public const TTL_ABIERTO = 900;
  /** Periodo ya cerrado: 6 horas (lo de esas tareas aún puede moverse, pero despacio). */
  public const TTL_CERRADO = 21600;
  /** Parámetros que no cambian la respuesta. */
  private const IGNORADOS = ['route', 'r', 'sin_cache', '_'];

  /**
   * Responde desde la caché si hay una copia vigente (y termina), o deja preparado el guardado de la respuesta.
   * $soloDelPeriodo: la respuesta depende solo del periodo pedido; si es false se usa siempre TTL_ABIERTO.
   */
  public static function servir(string $route, bool $soloDelPeriodo = true): void
  {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    $dir = self::directorio();
    if ($dir === null) return;

    $archivo = $dir . '/' . self::clave($route, $_GET) . '.json';
    $ttl = $soloDelPeriodo ? self::ttl($_GET, (int) date('Y'), (int) date('n')) : self::TTL_ABIERTO;
    $sinCache = in_array((string) ($_GET['sin_cache'] ?? ''), ['1', 'true', 'si'], true);

    if (!$sinCache && is_file($archivo) && (time() - (int) @filemtime($archivo)) < $ttl) {
      $cuerpo = @file_get_contents($archivo);
      if (is_string($cuerpo) && $cuerpo !== '') {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Reporte-Cache: HIT');
        echo $cuerpo;
        exit;
      }
    }

    header('X-Reporte-Cache: ' . ($sinCache ? 'BYPASS' : 'MISS'));
    $acumulado = '';
    ob_start(function ($parte, $fase) use (&$acumulado, $archivo) {
      $acumulado .= $parte;
      if ($fase & PHP_OUTPUT_HANDLER_FINAL) {
        try {
          self::guardar($archivo, $acumulado, (int) http_response_code());
        } catch (Throwable $e) {
          error_log('[RespuestaCache] ' . $e->getMessage());
        }
      }
      return $parte;
    });
    if (mt_rand(1, 50) === 1) self::limpiar($dir);
  }

  /** Misma ruta y mismos parámetros (en cualquier orden) = mismo archivo. */
  public static function clave(string $route, array $get): string
  {
    foreach (self::IGNORADOS as $k) unset($get[$k]);
    ksort($get);
    return sha1($route . '|' . http_build_query($get));
  }

  /** Cerrado: año anterior, o año en curso con el último mes pedido antes del mes actual. */
  public static function ttl(array $get, int $anioActual, int $mesActual): int
  {
    $year = (int) ($get['year'] ?? $anioActual);
    $hasta = $get['month_to'] ?? $get['month'] ?? null;
    if ($year > 0 && $year < $anioActual) return self::TTL_CERRADO;
    if ($year === $anioActual && $hasta !== null && (int) $hasta >= 1 && (int) $hasta < $mesActual) {
      return self::TTL_CERRADO;
    }
    return self::TTL_ABIERTO;
  }

  /** Solo se guarda un 200 con JSON válido que no sea un error. */
  public static function esGuardable(string $cuerpo, int $estado): bool
  {
    if ($estado !== 200 || $cuerpo === '') return false;
    $datos = json_decode($cuerpo, true);
    if (!is_array($datos)) return false;
    if (!empty($datos['error'])) return false;
    if (array_key_exists('success', $datos) && $datos['success'] === false) return false;
    return true;
  }

  private static function guardar(string $archivo, string $cuerpo, int $estado): void
  {
    if (!self::esGuardable($cuerpo, $estado)) return;
    $tmp = $archivo . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $cuerpo, LOCK_EX) === false) return;
    if (!@rename($tmp, $archivo)) @unlink($tmp);
  }

  /** @var string Carpeta base (cache/ junto a este archivo); las pruebas la cambian por una temporal. */
  public static $base = __DIR__ . '/cache';

  private static function directorio(): ?string
  {
    $dir = self::$base . '/respuestas';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
    $htaccess = self::$base . '/.htaccess';
    if (!is_file($htaccess)) {
      @file_put_contents($htaccess, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
    }
    return is_writable($dir) ? $dir : null;
  }

  /** De vez en cuando borra lo vencido para que la carpeta no crezca. */
  private static function limpiar(string $dir): void
  {
    $limite = time() - self::TTL_CERRADO;
    foreach (glob($dir . '/*') ?: [] as $f) {
      if (@filemtime($f) < $limite) @unlink($f);
    }
  }
}
