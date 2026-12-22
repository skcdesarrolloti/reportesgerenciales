<?php
/**
 * Plazos de actualización de los inmuebles publicados (días para alerta y vencimiento), los mismos del panel comercial:
 * Configuración › Inmuebles › Actualizaciones (wp_jet_cct_confi_sistema, funcion = 'control_servicios_comerciales_config',
 * clave commercial_property_update_limits). Copia de CommercialSettingsService::propertyUpdateLimits y
 * PropertyUpdateState (src/Commercial del panel comercial): mantener ambas iguales.
 *
 * Un inmueble vencido sigue publicado, pero el panel no deja cotizarlo hasta actualizarlo.
 */
class PlazosActualizacion
{
  const CONFIG_PANEL = 'control_servicios_comerciales_config';
  const CLAVE = 'commercial_property_update_limits';
  const POR_DEFECTO = [
    'arriendo' => ['alerta' => 80, 'vencido' => 90],
    'venta' => ['alerta' => 110, 'vencido' => 120],
    'arriendo_venta' => ['alerta' => 100, 'vencido' => 110],
  ];

  /** @var array|null Una lectura por petición. */
  private static $leidos = null;

  /** @return array<string,array{alerta:int,vencido:int}> */
  public static function leer(mysqli $db): array
  {
    if (self::$leidos !== null) return self::$leidos;
    $tabla = DB_PREFIX . 'jet_cct_confi_sistema';
    $existe = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    $res = $existe && $existe->num_rows > 0 ? $db->query("SELECT valor FROM `{$tabla}` WHERE funcion = '" . self::CONFIG_PANEL . "' LIMIT 1") : false;
    $fila = $res ? $res->fetch_assoc() : null;
    return self::$leidos = self::desdeJson((string) ($fila['valor'] ?? ''));
  }

  /** @return array<string,array{alerta:int,vencido:int}> */
  public static function desdeJson(string $json): array
  {
    $doc = json_decode($json, true);
    $conf = is_array($doc) ? ($doc['settings'] ?? $doc) : [];
    $guardados = is_array($conf) && is_array($conf[self::CLAVE] ?? null) ? $conf[self::CLAVE] : [];
    $plazos = [];
    foreach (self::POR_DEFECTO as $tipo => $defecto) {
      $fila = is_array($guardados[$tipo] ?? null) ? $guardados[$tipo] : [];
      $vencido = max(1, (int) ($fila['vencido'] ?? $defecto['vencido']));
      $plazos[$tipo] = ['alerta' => max(0, min($vencido, (int) ($fila['alerta'] ?? $defecto['alerta']))), 'vencido' => $vencido];
    }
    return $plazos;
  }

  /** Plazo del tipo de negocio, con los nombres de los informes. @return array{max:int,min:int} */
  public static function limites($tipoNegocio, array $plazos): array
  {
    $tipo = mb_strtolower((string) $tipoNegocio, 'UTF-8');
    $venta = strpos($tipo, 'venta') !== false;
    $clave = $venta ? (strpos($tipo, 'arriendo') !== false ? 'arriendo_venta' : 'venta') : 'arriendo';
    return ['max' => $plazos[$clave]['vencido'], 'min' => $plazos[$clave]['alerta']];
  }

  /**
   * Estado oficial de un inmueble público. La fecha que cuenta es la última actualización; sin ella, la publicación; y
   * solo si faltan las dos, la última edición de la ficha, que no es una validación (validado queda en null).
   * @param array{fecha_actualizacion?:?int, fecha_publicacion?:?int, modificado?:?int, creado?:?int} $fechas Unix.
   * @return array{validado:?int, origen:?string, vence:?int, dias:int, estado:string}
   */
  public static function estado($tipoNegocio, array $fechas, array $plazos, int $ahora): array
  {
    $origenes = ['fecha_actualizacion' => 'actualizacion', 'fecha_publicacion' => 'publicacion', 'modificado' => null, 'creado' => null];
    $base = null;
    $origen = null;
    foreach ($origenes as $k => $nombre) {
      if (($fechas[$k] ?? null) !== null && $fechas[$k] > 0) { $base = (int) $fechas[$k]; $origen = $nombre; break; }
    }
    $l = self::limites($tipoNegocio, $plazos);
    $dias = $base !== null ? max(0, (int) floor(($ahora - $base) / 86400)) : 0;
    return [
      'validado' => $origen !== null ? $base : null,
      'origen' => $origen,
      'vence' => $base !== null ? $base + $l['max'] * 86400 : null,
      'dias' => $dias,
      'estado' => $dias >= $l['max'] ? 'vencido' : ($dias >= $l['min'] ? 'alerta' : 'al_dia'),
    ];
  }
}
