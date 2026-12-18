<?php
// ApiClaves.php - Token de la API de reportes: quién llama y, si se activa, qué se exige.
//
// UN SOLO TOKEN para todos los servidores que llaman (cartera, panel comercial, panel inmobiliario),
// en config.php:  define('REPORTES_API_TOKEN', '...');   (mínimo 32 caracteres)
// Cada sistema pone ese mismo valor en su configuración y lo envía en la cabecera X-Reportes-Token,
// junto con X-Reportes-Cliente (su nombre, solo para el registro). El mismo token sirve también para que
// reportes consulte la API de cartera (CarteraApi.php).
// (Sigue aceptándose la lista antigua REPORTES_API_TOKENS «nombre=token,…», por si ya se configuró.)
//
// El navegador no lleva token (cualquiera lo vería): usa la sesión de acceso por cargo, que se obtiene con
// el enlace firmado del panel (REPORTES_ENLACE_SECRET). Las vistas ?embed=1 también: el sistema que las
// incrusta firma la URL igual que el enlace normal (&acceso=…, ver frontend/docs/acceso-enlace-firmado.md).
//
// Modo, en config.php: define('REPORTES_API_MODO', '...');
//   abierta           Como antes: no se exige ni se registra nada.
//   registrar         (por defecto) No se exige nada, pero se anota quién llama a cada ruta.
//   exigir_escritura  Crear, cambiar o borrar (POST, y las rutas regenerar-snapshot) pide token o sesión.
//   exigir            Todo pide token o sesión, también las consultas y las vistas embed (firmadas).
// Sin REPORTES_ENLACE_SECRET el navegador no puede tener sesión: los modos exigir* quedan como «registrar»
// para no bloquear el frontend, y la documentación lo advierte.
//
// Nunca se exige en: OPTIONS, api/version, api/catalogo, api/docs, acceso/enlace, acceso/estado
// y funcionarios/others-apps/login (tiene su propia clave).
// Registro: cache/api_accesos/AAAA-MM-DD.log (14 días). Resumen: php tools/api_accesos.php o api/docs.

require_once __DIR__ . '/AccesoFirma.php';

class ApiClaves
{
  const MODOS = ['abierta', 'registrar', 'exigir_escritura', 'exigir'];
  const LIBRES = ['api/version', 'api/catalogo', 'api/docs', 'acceso/enlace', 'acceso/estado', 'funcionarios/others-apps/login'];
  const DIAS_REGISTRO = 14;

  /** Modo configurado en REPORTES_API_MODO. */
  public static function modo(): string
  {
    $m = defined('REPORTES_API_MODO') ? (string) REPORTES_API_MODO : (string) (getenv('REPORTES_API_MODO') ?: '');
    $m = strtolower(trim($m));
    return in_array($m, self::MODOS, true) ? $m : 'registrar';
  }

  /** Modo que se aplica: sin clave de firma (REPORTES_ENLACE_SECRET) no se exige nada al navegador. */
  public static function modoEfectivo(): string
  {
    $m = self::modo();
    if (in_array($m, ['exigir_escritura', 'exigir'], true) && AccesoFirma::secreto() === '') return 'registrar';
    return $m;
  }

  /** El token único (REPORTES_API_TOKEN), o '' si no hay uno de 32 caracteres o más. */
  public static function token(): string
  {
    $t = defined('REPORTES_API_TOKEN') ? (string) REPORTES_API_TOKEN : (string) (getenv('REPORTES_API_TOKEN') ?: '');
    $t = trim($t);
    return strlen($t) >= 32 ? $t : '';
  }

  /** Tokens válidos: [nombre => token]. El único se llama «servidor»; se suman los de la lista antigua. */
  public static function tokens(): array
  {
    $pares = self::token() !== '' ? ['servidor' => self::token()] : [];
    $raw = defined('REPORTES_API_TOKENS') ? REPORTES_API_TOKENS : (getenv('REPORTES_API_TOKENS') ?: '');
    if (is_array($raw)) $pares += $raw;
    elseif (is_string($raw)) {
      foreach (explode(',', $raw) as $parte) {
        if (strpos($parte, '=') === false) continue;
        [$nombre, $token] = array_map('trim', explode('=', $parte, 2));
        if ($nombre !== '' && !isset($pares[$nombre])) $pares[$nombre] = $token;
      }
    }
    return array_filter($pares, fn($t) => is_string($t) && strlen(trim($t)) >= 32);
  }

  /** Quién hace el pedido: ['tipo' => token|sesion|anonimo, 'sistema' => texto]. */
  public static function identificar(array $server): array
  {
    $dado = trim((string) ($server['HTTP_X_REPORTES_TOKEN'] ?? ''));
    $bearer = '';
    $auth = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($auth, 'Bearer ') === 0) $bearer = trim(substr($auth, 7));
    $cliente = preg_replace('/[^A-Za-z0-9 ._-]/', '', substr(trim((string) ($server['HTTP_X_REPORTES_CLIENTE'] ?? '')), 0, 40));
    foreach (self::tokens() as $nombre => $token) {
      foreach ([$dado, $bearer] as $candidato) {
        if ($candidato !== '' && hash_equals($token, $candidato)) {
          return ['tipo' => 'token', 'sistema' => $cliente !== '' ? $cliente : (string) $nombre];
        }
      }
    }
    if ($bearer !== '' && class_exists('AccesoFirma')) {
      $secreto = AccesoFirma::secreto();
      $datos = $secreto !== '' ? AccesoFirma::verificar($bearer, 'sesion', $secreto) : null;
      if ($datos) return ['tipo' => 'sesion', 'sistema' => 'navegador con sesión'];
    }
    $origen = (string) ($server['HTTP_ORIGIN'] ?? $server['HTTP_REFERER'] ?? '');
    $host = $origen !== '' ? (string) parse_url($origen, PHP_URL_HOST) : '';
    return ['tipo' => 'anonimo', 'sistema' => $host !== '' ? "sin identificar ({$host})" : 'sin identificar'];
  }

  public static function esEscritura(string $ruta, string $metodo): bool
  {
    return $metodo !== 'GET' || strpos($ruta, 'compensacion/regenerar-snapshot') === 0;
  }

  /** ¿Se rechaza este pedido? */
  public static function rechazar(string $modo, string $ruta, string $metodo, array $quien): bool
  {
    if ($metodo === 'OPTIONS' || in_array($ruta, self::LIBRES, true) || $quien['tipo'] !== 'anonimo') return false;
    if ($modo === 'exigir') return true;
    if ($modo === 'exigir_escritura') return self::esEscritura($ruta, $metodo);
    return false;
  }

  /** Se llama en index.php antes de atender la ruta. Corta con 401 si el modo lo exige. */
  public static function verificar(string $ruta, string $metodo): void
  {
    $modo = self::modoEfectivo();
    if ($modo === 'abierta') return;
    $quien = self::identificar($_SERVER);
    $rechazado = self::rechazar($modo, $ruta, $metodo, $quien);
    self::anotar($ruta, $metodo, $quien, $rechazado);
    if ($rechazado) {
      json([
        'success' => false,
        'error' => true,
        'message' => 'Esta ruta pide el token de la API (cabecera X-Reportes-Token) o una sesión de Reportes gerenciales. Ver ?route=api/docs.',
      ], 401);
    }
  }

  /** Carpeta del registro (las pruebas la cambian). */
  public static $carpeta = null;

  public static function carpeta(): string
  {
    return self::$carpeta ?? __DIR__ . '/cache/api_accesos';
  }

  protected static function anotar(string $ruta, string $metodo, array $quien, bool $rechazado): void
  {
    $dir = self::carpeta();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return;
    $archivo = $dir . '/' . date('Y-m-d') . '.log';
    if (!is_file($archivo)) self::purgar($dir);
    $limpio = fn($v) => str_replace(["\t", "\n", "\r"], ' ', (string) $v);
    $linea = implode("\t", [
      date('H:i:s'),
      $limpio($quien['sistema']),
      $metodo,
      $limpio($ruta),
      $limpio($_SERVER['REMOTE_ADDR'] ?? ''),
      $limpio(substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 80)),
      $rechazado ? 'rechazado' : 'ok',
    ]) . "\n";
    @file_put_contents($archivo, $linea, FILE_APPEND | LOCK_EX);
  }

  protected static function purgar(string $dir): void
  {
    $limite = date('Y-m-d', strtotime('-' . self::DIAS_REGISTRO . ' days'));
    foreach (glob($dir . '/*.log') ?: [] as $f) {
      if (basename($f, '.log') < $limite) @unlink($f);
    }
  }

  /**
   * Resumen de los últimos días: llamadas por sistema y, de las anónimas, por ruta y método.
   * Con $detalle agrega IP y navegador de las anónimas (solo para la consola, no para la web).
   */
  public static function resumen(int $dias = 7, bool $detalle = false): array
  {
    $porSistema = [];
    $anonimas = [];
    $rechazadas = 0;
    $desde = date('Y-m-d', strtotime('-' . max(0, $dias - 1) . ' days'));
    foreach (glob(self::carpeta() . '/*.log') ?: [] as $f) {
      if (basename($f, '.log') < $desde) continue;
      foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linea) {
        $c = explode("\t", $linea);
        if (count($c) < 7) continue;
        [, $sistema, $metodo, $ruta, $ip, $ua, $estado] = $c;
        $porSistema[$sistema] = ($porSistema[$sistema] ?? 0) + 1;
        if ($estado === 'rechazado') $rechazadas++;
        if (strpos($sistema, 'sin identificar') === 0) {
          $clave = "{$metodo} {$ruta}" . (self::esEscritura($ruta, $metodo) ? ' (escribe)' : '');
          $anonimas[$clave]['llamadas'] = ($anonimas[$clave]['llamadas'] ?? 0) + 1;
          if ($detalle) $anonimas[$clave]['origenes']["{$sistema} · {$ip} · {$ua}"] = true;
        }
      }
    }
    arsort($porSistema);
    uasort($anonimas, fn($a, $b) => $b['llamadas'] <=> $a['llamadas']);
    if ($detalle) foreach ($anonimas as &$a) $a['origenes'] = array_keys($a['origenes'] ?? []);
    unset($a);
    $escriturasAnonimas = array_sum(array_map(fn($k, $v) => strpos($k, ' (escribe)') !== false ? $v['llamadas'] : 0, array_keys($anonimas), $anonimas));
    return [
      'modo' => self::modo(),
      'modo_efectivo' => self::modoEfectivo(),
      'firma_configurada' => AccesoFirma::secreto() !== '',
      'token_configurado' => self::token() !== '',
      'dias' => $dias,
      'sistemas_con_token' => array_keys(self::tokens()),
      'por_sistema' => $porSistema,
      'anonimas' => $anonimas,
      'escrituras_anonimas' => $escriturasAnonimas,
      'rechazadas' => $rechazadas,
    ];
  }
}
