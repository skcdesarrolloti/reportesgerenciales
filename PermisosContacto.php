<?php
// PermisosContacto.php - Si a una persona se le puede escribir, para qué y por dónde. Copia de las reglas del panel comercial
// (src/Commercial/Contact: ContactPermissions, ContactRestrictions y MagazinePreference): un cambio va en los dos.
//
//   - Autorización: una fila de wp_scm_contact_permissions con prueba que valga, para ese medio y esa finalidad, y solo para el
//     celular o el correo que quedó en ella. Los permisos «permite_*» de las listas nacen en «sí» y no prueban nada.
//   - Restricción: una fila de wp_scm_contact_restrictions que nadie ha quitado, por celular, correo o documento. Manda siempre.
// Un contrato, una deuda o una relación pasada no autorizan nada.

class PermisosContacto
{
  const CANALES = ['whatsapp', 'email', 'sms', 'llamada'];
  const FINALIDADES = ['referidos' => 'Pedirle referidos', 'ofertas' => 'Ofertas y promociones', 'esencia' => 'Revista Esencia Inmobiliaria'];
  // Clase de cada motivo de ContactRestrictions::REASONS.
  const CLASES = ['no_publicidad' => 'publicidad', 'revoca' => 'publicidad', 'supresion' => 'todo', 'equivocado' => 'destino', 'ahora_no' => 'pausa', 'sin_respuesta' => 'pausa', 'duda' => 'todo', 'fallecio' => 'todo', 'especial' => 'todo'];
  // Pruebas que valen si gerencia no ha cambiado Permisos de publicidad (ContactPolicy::DEFAULTS).
  const PRUEBAS = ['escrito', 'formulario', 'correo', 'mensaje', 'grabacion'];

  // ---- Datos comparables

  public static function telefono($v): string
  {
    $d = (string) preg_replace('/\D+/', '', (string) $v);
    return strlen($d) >= 7 ? substr($d, -10) : '';
  }

  public static function correo($v): string
  {
    $c = mb_strtolower(trim((string) $v), 'UTF-8');
    return filter_var($c, FILTER_VALIDATE_EMAIL) !== false ? $c : '';
  }

  public static function documento($v): string
  {
    $d = (string) preg_replace('/\D+/', '', (string) $v);
    return strlen($d) >= 5 && strlen($d) <= 15 ? $d : '';
  }

  public static function lista($v): array
  {
    return array_values(array_filter(explode(',', (string) $v), 'strlen'));
  }

  // ---- Filas vigentes

  /** Filas vigentes por cada dato. $quita: acción que deja otra fila sin valor; $de: columna con el id de esa otra. */
  private static function indice(array $filas, string $quita, string $de, array $columnas): array
  {
    $sin = [];
    foreach ($filas as $f) if ($f['accion'] === $quita) $sin[(int) $f[$de]] = true;
    $i = array_fill_keys($columnas, []);
    foreach ($filas as $f) {
      if ($f['accion'] === $quita || isset($sin[(int) $f['id']])) continue;
      foreach ($columnas as $c) foreach (self::lista($f[$c]) as $v) $i[$c][$v][] = $f;
    }
    return $i;
  }

  public static function permisos(array $filas): array
  {
    return self::indice($filas, 'anula', 'id_autorizacion', ['celulares', 'correos']);
  }

  public static function frenos(array $filas): array
  {
    return self::indice($filas, 'levantar', 'id_restriccion', ['celulares', 'correos', 'documentos']);
  }

  /** Restricciones de una persona: id => [fila, por qué dato coincide]. */
  public static function deLaPersona(array $celulares, array $correos, array $documentos, array $frenos): array
  {
    $out = [];
    foreach (['celulares' => $celulares, 'correos' => $correos, 'documentos' => $documentos] as $c => $valores) {
      foreach ($valores as $v) foreach ($v === '' ? [] : ($frenos[$c][$v] ?? []) as $r) { $out[$r['id']] = $out[$r['id']] ?? ['fila' => $r, 'por' => []]; $out[$r['id']]['por'][$c] = $c; }
    }
    ksort($out);
    return $out;
  }

  /** Lo que impide ese medio para esa finalidad: ['motivo', 'clase', 'total'] o null (ContactRestrictions::against). */
  public static function freno(array $restricciones, string $canal, string $finalidad): ?array
  {
    $freno = null;
    foreach ($restricciones as $r) {
      $x = $r['fila'];
      $clase = self::CLASES[$x['motivo']] ?? 'todo';
      if ($clase === 'destino' && !in_array($canal === 'email' ? 'correos' : 'celulares', $r['por'], true)) continue;
      if (in_array($clase, ['publicidad', 'pausa'], true) && (($x['canales'] !== '' && !in_array($canal, self::lista($x['canales']), true)) || ($x['finalidades'] !== '' && !in_array($finalidad, self::lista($x['finalidades']), true)))) continue;
      $total = in_array($clase, ['todo', 'destino'], true);
      if ($freno === null || ($total && !$freno['total'])) $freno = ['motivo' => $x['motivo'], 'clase' => $clase, 'total' => $total];
    }
    return $freno;
  }

  /**
   * Por dónde aceptó esa finalidad: ['dijo' => medios que aceptó, 'enviable' => los que sirven con el dato que quedó en la prueba].
   * La revista «impresa» se acepta, pero no autoriza a enviarla por un mensaje.
   */
  public static function acepto(array $celulares, array $correos, string $finalidad, array $permisos, array $pruebas): array
  {
    $dijo = $enviable = [];
    foreach (['celulares' => $celulares, 'correos' => $correos] as $c => $valores) {
      foreach ($valores as $v) foreach ($v === '' ? [] : ($permisos[$c][$v] ?? []) as $p) {
        if (!in_array($p['prueba'], $pruebas, true) || !in_array($finalidad, self::lista($p['finalidades']), true)) continue;
        foreach (self::lista($p['canales']) as $canal) {
          if (!array_filter($canal === 'email' ? $correos : $celulares)) continue;
          $dijo[$canal] = true;
          if (($canal === 'email') === ($c === 'correos') && !($finalidad === 'esencia' && ($p['formato'] ?? '') === 'impresa')) $enviable[$canal] = true;
        }
      }
    }
    return ['dijo' => $dijo, 'enviable' => $enviable];
  }

  // ---- Lectura

  /** Las pruebas que valen, de Permisos de publicidad del panel. */
  public static function pruebas(string $valor): array
  {
    $g = json_decode($valor, true);
    $p = is_array($g) ? ($g['commercial_contact_policy']['pruebas'] ?? null) : null;
    return is_array($p) ? array_values(array_diff(array_filter($p, 'is_string'), ['verbal'])) : self::PRUEBAS;
  }

  /** @return array{permisos:array, restricciones:array, pruebas:array, disponible:bool} filas crudas; disponible false si el panel aún no crea sus tablas */
  public static function leer(mysqli $db): array
  {
    $lee = function (string $tabla, string $columnas) use ($db): ?array {
      $t = DB_PREFIX . $tabla;
      $r = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($t) . "'");
      if (!$r || $r->num_rows === 0) return null;
      $r = $db->query("SELECT {$columnas} FROM `{$t}` ORDER BY id");
      if (!$r) throw new RuntimeException('No se pudieron leer los permisos de contacto.');
      return fetch_all_assoc($r);
    };
    $permisos = $lee('scm_contact_permissions', '*');
    $restricciones = $lee('scm_contact_restrictions', 'id, accion, id_restriccion, motivo, canales, finalidades, celulares, correos, documentos');
    $c = $db->query('SELECT valor FROM `' . DB_PREFIX . "jet_cct_confi_sistema` WHERE funcion = 'control_servicios_comerciales_config' ORDER BY _ID LIMIT 1");
    return ['permisos' => $permisos ?? [], 'restricciones' => $restricciones ?? [], 'pruebas' => self::pruebas($c ? (string) (fetch_all_assoc($c)[0]['valor'] ?? '') : ''), 'disponible' => $permisos !== null && $restricciones !== null];
  }
}
