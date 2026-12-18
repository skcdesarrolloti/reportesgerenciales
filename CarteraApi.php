<?php
// CarteraApi.php - Cliente de la API de cartera (Gestión Financiera) para reportes.
//
// Cartera publica en public/api/reportes/index.php las cifras que reportes necesita
// (presupuesto y resultado de sus indicadores mensuales). Antes reportes se
// conectaba directo a la base de datos de cartera; esa conexión queda como respaldo
// cuando la API no responde o no tiene clave.
//
// Configuración (config.php o variables de entorno), nunca en el repositorio:
//   CARTERA_API_URL   URL de la API (por defecto la de producción).
//   CARTERA_API_CLAVE Opcional. Si no está, se usa el token único REPORTES_API_TOKEN (en cartera: reportes_token).
//
// El contrato está en las dos puntas: RUTAS aquí y ReportesApiController::RUTAS en
// cartera. tests/ApiCatalogoTest.php los compara si los proyectos están lado a lado.

class CarteraApi
{
  const URL_DEFECTO = 'https://finanzas.skcinmobiliaria.com/public/api/reportes/index.php';

  // Ruta de cartera => quién la usa en reportes.
  const RUTAS = [
    'catalogo' => 'Documentación y versión de la API de cartera (sin clave).',
    'compensacion/indicadores' => 'compensacion/servicios-arrendatario-indicadores: presupuesto y resultado de facturación, recaudo, saldo de cartera e incumplimientos.',
    'financiero/resumen' => 'reportes/financiero: créditos a propietarios e ingresos por intereses e incumplimiento.',
  ];

  /** Transporte de pruebas: fn(string $url, array $cabeceras): [int $estado, string $cuerpo]. */
  public static $transporte = null;

  public static function url(): string
  {
    $url = defined('CARTERA_API_URL') ? (string) CARTERA_API_URL : (string) (getenv('CARTERA_API_URL') ?: '');
    return trim($url) !== '' ? trim($url) : self::URL_DEFECTO;
  }

  /** CARTERA_API_CLAVE si existe; si no, el token único de la API (REPORTES_API_TOKEN), que cartera también acepta. */
  public static function clave(): string
  {
    $clave = defined('CARTERA_API_CLAVE') ? (string) CARTERA_API_CLAVE : (string) (getenv('CARTERA_API_CLAVE') ?: '');
    if (trim($clave) === '') $clave = defined('REPORTES_API_TOKEN') ? (string) REPORTES_API_TOKEN : (string) (getenv('REPORTES_API_TOKEN') ?: '');
    return trim($clave);
  }

  public static function configurada(): bool
  {
    return self::clave() !== '';
  }

  /**
   * Consulta una ruta de cartera. Devuelve el JSON decodificado con ok=true.
   * Lanza RuntimeException si no hay clave, no responde o la respuesta no es válida.
   */
  public static function get(string $ruta, array $params = [], int $timeout = 15): array
  {
    if (!isset(self::RUTAS[$ruta])) throw new InvalidArgumentException("Ruta de cartera no documentada: {$ruta}");
    if ($ruta !== 'catalogo' && !self::configurada()) throw new RuntimeException('Falta CARTERA_API_CLAVE.');
    $url = self::url() . '?' . http_build_query(['ruta' => $ruta] + $params, '', '&', PHP_QUERY_RFC3986);
    $cabeceras = ['Accept: application/json'];
    if (self::configurada()) $cabeceras[] = 'X-Reportes-Clave: ' . self::clave();

    if (is_callable(self::$transporte)) {
      [$estado, $cuerpo] = (self::$transporte)($url, $cabeceras);
    } else {
      if (!function_exists('curl_init')) throw new RuntimeException('El servidor no tiene cURL.');
      $ch = curl_init($url);
      curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => $cabeceras,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
      ]);
      $cuerpo = curl_exec($ch);
      $estado = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
      $error = curl_error($ch);
      curl_close($ch);
      if ($cuerpo === false) throw new RuntimeException('Cartera no respondió: ' . $error);
    }
    $datos = json_decode((string) $cuerpo, true);
    if ((int) $estado !== 200 || !is_array($datos) || ($datos['ok'] ?? false) !== true) {
      $mensaje = is_array($datos) ? (string) ($datos['message'] ?? '') : '';
      throw new RuntimeException('Cartera respondió ' . (int) $estado . ($mensaje !== '' ? ": {$mensaje}" : '.'));
    }
    return $datos;
  }

  /** Datos para la documentación (sin la clave). */
  public static function documentacion(): array
  {
    return ['url' => self::url(), 'configurada' => self::configurada(), 'rutas' => self::RUTAS];
  }
}
