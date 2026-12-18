<?php
/**
 * Plazos operativos del panel inmobiliario (control-servicios-inmobiliarios › Configurar vencimientos):
 * wp_jet_cct_confi_sistema, funcion = 'control_servicios_config', JSON {"settings":{"admin_due_calendar_days":{…}}}.
 * Los valores por defecto son los del panel (HandlesTicketWorkflowActions::adminDueSettings). Días calendario.
 */
class PlazosControlServicios
{
  public const POR_DEFECTO = [
    'ordenes_sin_respuesta_dias' => 3,
    'terminacion_contrato_dias' => 3,
    'no_prorroga_contrato_dias' => 3,
    'cotizaciones_sin_enviar_dias' => 3,
    'cotizaciones_sin_respuesta_dias' => 10,
  ];

  /** @return array<string,int> */
  public static function leer(mysqli $db): array
  {
    $plazos = self::POR_DEFECTO;
    $tabla = DB_PREFIX . 'jet_cct_confi_sistema';
    $existe = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    if (!$existe || $existe->num_rows === 0) return $plazos;
    $res = $db->query("SELECT valor FROM `{$tabla}` WHERE funcion = 'control_servicios_config' ORDER BY _ID DESC LIMIT 1");
    $fila = $res ? $res->fetch_assoc() : null;
    return self::desdeJson(is_array($fila) ? (string) ($fila['valor'] ?? '') : '');
  }

  /** @return array<string,int> */
  public static function desdeJson(string $json): array
  {
    $plazos = self::POR_DEFECTO;
    $config = json_decode($json, true);
    $settings = is_array($config) ? ($config['settings'] ?? $config) : [];
    $dias = is_array($settings) ? ($settings['admin_due_calendar_days'] ?? []) : [];
    if (!is_array($dias)) return $plazos;
    foreach ($plazos as $clave => $defecto) {
      if (isset($dias[$clave]) && is_numeric($dias[$clave])) $plazos[$clave] = max(0, (int) $dias[$clave]);
    }
    return $plazos;
  }

  /** Días calendario entre dos instantes, por fecha en Bogotá (el mismo día = 0); null si falta alguno o va al revés. */
  public static function diasCalendario(?int $desde, ?int $hasta): ?int
  {
    if ($desde === null || $hasta === null || $hasta < $desde) return null;
    $zona = new DateTimeZone('America/Bogota');
    $a = (new DateTimeImmutable('@' . $desde))->setTimezone($zona)->setTime(0, 0);
    $b = (new DateTimeImmutable('@' . $hasta))->setTimezone($zona)->setTime(0, 0);
    return (int) $a->diff($b)->days;
  }

  /** Número de un campo de dinero guardado como texto ("1.250.000", "1250000.00", 1250000). */
  public static function numero($valor): float
  {
    if ($valor === null || $valor === '') return 0.0;
    if (is_int($valor) || is_float($valor)) return (float) $valor;
    $t = preg_replace('/[^0-9,.\-]/', '', (string) $valor) ?? '';
    if ($t === '' || $t === '-') return 0.0;
    // "1.250" o "1.250.000" son miles (en pesos no hay centavos con tres cifras).
    if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $t)) return (float) str_replace('.', '', $t);
    if (preg_match('/^-?\d+(\.\d+)?$/', $t)) return (float) $t;
    // Separadores de miles con punto y decimales con coma (formato colombiano).
    $t = str_replace('.', '', $t);
    return (float) str_replace(',', '.', $t);
  }
}
