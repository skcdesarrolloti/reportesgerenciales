<?php
// AccesoFirma.php - Firma y verificación de los enlaces y sesiones de Reportes gerenciales (sin base de datos).
//
// Un token es base64url(json) . "." . base64url(hmac_sha256(base64url(json), secreto)).
// - Enlace: lo firma el panel (comercial o inmobiliario) al dar clic en «Reportes gerenciales»: {t:"enlace", id, exp}
//   y vence en minutos. Solo dice quién es; el cargo se busca en la base al entrar (no se confía en el enlace).
// - Sesión: la entrega Reportes al aceptar un enlace: {t:"sesion", id, exp}, dura unas horas.
// El secreto es REPORTES_ENLACE_SECRET (constante en config.php o variable de entorno), el mismo en los paneles.

class AccesoFirma
{
  const DURACION_ENLACE = 600; // 10 minutos
  const DURACION_SESION = 43200; // 12 horas

  public static function secreto()
  {
    $valor = defined('REPORTES_ENLACE_SECRET') ? (string) REPORTES_ENLACE_SECRET : (string) (getenv('REPORTES_ENLACE_SECRET') ?: '');
    $valor = trim($valor);
    // Un secreto corto o el de la plantilla no sirve: el acceso queda apagado (todo visible, como antes).
    return (strlen($valor) >= 32 && stripos($valor, 'CAMBIAR') === false) ? $valor : '';
  }

  public static function b64($texto)
  {
    return rtrim(strtr(base64_encode($texto), '+/', '-_'), '=');
  }

  public static function deB64($texto)
  {
    $texto = strtr((string) $texto, '-_', '+/');
    $resto = strlen($texto) % 4;
    if ($resto) $texto .= str_repeat('=', 4 - $resto);
    $out = base64_decode($texto, true);
    return $out === false ? '' : $out;
  }

  /** Firma un contenido. */
  public static function firmar(array $contenido, $secreto)
  {
    $cuerpo = self::b64(json_encode($contenido, JSON_UNESCAPED_UNICODE));
    return $cuerpo . '.' . self::b64(hash_hmac('sha256', $cuerpo, $secreto, true));
  }

  /**
   * Verifica un token del tipo esperado («enlace» o «sesion»). Devuelve el contenido o null si la firma no coincide,
   * venció, es de otro tipo o no trae id.
   */
  public static function verificar($token, $tipo, $secreto, $ahora = null)
  {
    $ahora = $ahora === null ? time() : (int) $ahora;
    if ($secreto === '' || !is_string($token) || substr_count($token, '.') !== 1) return null;
    list($cuerpo, $firma) = explode('.', $token, 2);
    $esperada = self::b64(hash_hmac('sha256', $cuerpo, $secreto, true));
    if (!hash_equals($esperada, $firma)) return null;
    $datos = json_decode(self::deB64($cuerpo), true);
    if (!is_array($datos)) return null;
    if (($datos['t'] ?? '') !== $tipo) return null;
    if ((int) ($datos['exp'] ?? 0) < $ahora) return null;
    $id = trim((string) ($datos['id'] ?? ''));
    if ($id === '' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) return null;
    $datos['id'] = $id;
    return $datos;
  }

  public static function enlace($idEmpleado, $secreto, $ahora = null)
  {
    $ahora = $ahora === null ? time() : (int) $ahora;
    return self::firmar(['t' => 'enlace', 'id' => (string) $idEmpleado, 'exp' => $ahora + self::DURACION_ENLACE, 'n' => bin2hex(random_bytes(6))], $secreto);
  }

  public static function sesion($idEmpleado, $secreto, $ahora = null)
  {
    $ahora = $ahora === null ? time() : (int) $ahora;
    return self::firmar(['t' => 'sesion', 'id' => (string) $idEmpleado, 'exp' => $ahora + self::DURACION_SESION], $secreto);
  }

  /** Limpia la lista de secciones y rutas que puede ver un cargo (ids de sección del menú o rutas que empiezan por /). */
  public static function limpiarClaves($claves)
  {
    if (!is_array($claves)) return [];
    $out = [];
    foreach ($claves as $c) {
      $c = trim((string) $c);
      if ($c === '' || strlen($c) > 120) continue;
      if (!preg_match('#^(/[A-Za-z0-9/_-]*|[a-z][a-z0-9_-]*)$#', $c)) continue;
      $out[$c] = true;
    }
    return array_keys($out);
  }

  /** Lista de ids de empleado administradores escrita en config (REPORTES_ACCESO_ADMINS = "1443,3"). */
  public static function adminsConfig()
  {
    $raw = defined('REPORTES_ACCESO_ADMINS') ? (string) REPORTES_ACCESO_ADMINS : (string) (getenv('REPORTES_ACCESO_ADMINS') ?: '');
    return array_values(array_filter(array_map('trim', explode(',', $raw)), function ($x) { return $x !== ''; }));
  }
}
