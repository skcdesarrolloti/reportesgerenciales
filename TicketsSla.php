<?php
require_once __DIR__ . '/ColombiaBusinessCalendar.php';

class TicketsSla
{
  private const CONFIG_KEY = 'control_tickets_sla_config';
  // Lo administra Control de Servicios Inmobiliarios en Configurar Vencimientos.
  private const CONTROL_CONFIG_KEY = 'control_servicios_config';
  // MAINTENANCE_TOPICS de Control de Servicios Inmobiliarios.
  private const TEMAS_MANTENIMIENTO = [
    'reparaciones necesarias',
    'reparaciones locativas',
    'mejoras utiles',
    'reparaciones voluntarias',
    'reparaciones antes de la entrega',
    'reparaciones antes del recibo',
  ];

  public static function defaultConfig(): array
  {
    return [
      'version' => 1,
      'topics' => [
        'Avaluo' => ['warning_from' => 4, 'overdue_after' => 5],
        'Avalúo' => ['warning_from' => 4, 'overdue_after' => 5],
        'Actualizacion' => ['warning_from' => 4, 'overdue_after' => 5],
        'Actualización' => ['warning_from' => 4, 'overdue_after' => 5],
        'Captacion' => ['warning_from' => 6, 'overdue_after' => 7],
        'Captación' => ['warning_from' => 6, 'overdue_after' => 7],
        'Recaptacion' => ['warning_from' => 6, 'overdue_after' => 7],
        'Recaptación' => ['warning_from' => 6, 'overdue_after' => 7],
        'Arriendo' => ['warning_from' => 2, 'overdue_after' => 2],
        'Venta' => ['warning_from' => 2, 'overdue_after' => 2],
        'Arriendo o venta' => ['warning_from' => 2, 'overdue_after' => 2],
        'Arriendo y venta' => ['warning_from' => 2, 'overdue_after' => 2],
        'Entrega de inmuebles' => ['warning_from' => 2, 'overdue_after' => 2],
        'Revision preventiva' => ['warning_from' => 8, 'overdue_after' => 10],
        'Revisión preventiva' => ['warning_from' => 8, 'overdue_after' => 10],
        'Recibo de inmuebles' => ['warning_from' => 2, 'overdue_after' => 2],
        'Reparaciones necesarias' => ['warning_from' => 4, 'overdue_after' => 4],
        'Reparaciones locativas' => ['warning_from' => 6, 'overdue_after' => 6],
        'Mejoras utiles' => ['warning_from' => 9, 'overdue_after' => 10],
        'Mejoras útiles' => ['warning_from' => 9, 'overdue_after' => 10],
        'Reparaciones voluntarias' => ['warning_from' => 11, 'overdue_after' => 12],
        'Contable y tributaria' => ['warning_from' => 8, 'overdue_after' => 10],
        'Certificaciones tributarias' => ['warning_from' => 4, 'overdue_after' => 5],
        'Procesos juridicos' => ['warning_from' => 13, 'overdue_after' => 15],
        'Procesos jurídicos' => ['warning_from' => 13, 'overdue_after' => 15],
        'Solicitud contractual' => ['warning_from' => 4, 'overdue_after' => 4],
        'Solicitud de servicios publicos' => ['warning_from' => 5, 'overdue_after' => 5],
        'Solicitud de servicios públicos' => ['warning_from' => 5, 'overdue_after' => 5],
        'Ruta' => ['warning_from' => 2, 'overdue_after' => 2],
        'Retoque' => ['warning_from' => 7, 'overdue_after' => 8],
        'Otros servicios' => ['warning_from' => 5, 'overdue_after' => 5],
        'Retencion de contrato' => ['warning_from' => 4, 'overdue_after' => 4],
        'Retención de contrato' => ['warning_from' => 4, 'overdue_after' => 4],
        'Reparaciones antes de la entrega' => ['warning_from' => 3, 'overdue_after' => 3],
        'Reparaciones antes del recibo' => ['warning_from' => 3, 'overdue_after' => 3],
      ],
    ];
  }

  public static function getConfig(mysqli $db): array
  {
    $raw = self::getSystemConfigValue($db, self::CONFIG_KEY);
    if ($raw === '') {
      return self::defaultConfig();
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
      return self::defaultConfig();
    }
    return self::normalizeConfig($decoded);
  }

  /** @return array{mantenimiento:int,preventiva:int} dias habiles maximos sin modificar el caso */
  public static function limitesCasos(mysqli $db): array
  {
    $config = json_decode(self::getSystemConfigValue($db, self::CONTROL_CONFIG_KEY), true);
    $settings = is_array($config) ? ($config['settings'] ?? $config) : [];
    $dias = is_array($settings) ? ($settings['admin_due_calendar_days'] ?? []) : [];
    return [
      'mantenimiento' => max(1, (int)($dias['casos_mantenimiento_actualizacion_dias'] ?? 7)),
      'preventiva' => max(1, (int)($dias['casos_preventiva_actualizacion_dias'] ?? 5)),
    ];
  }

  /** Limite de la categoria del tema; null si el tema no es de mantenimiento ni preventivo. */
  public static function limiteCaso(string $topic, array $limites): ?int
  {
    $tema = self::normalizeTopic($topic);
    if (in_array($tema, self::TEMAS_MANTENIMIENTO, true)) return (int)$limites['mantenimiento'];
    return strpos($tema, 'revision preventiva') === 0 ? (int)$limites['preventiva'] : null;
  }

  public static function calculateState(string $topic, int $days, ?array $config = null): array
  {
    $config = $config ?: self::defaultConfig();
    $rule = self::findRule($topic, $config);
    $days = max(0, $days);
    $due = max(1, (int)($rule['overdue_after'] ?? 5));
    $warning = max(0, min($due, (int)($rule['warning_from'] ?? $due)));
    if ($days <= $due) {
      $status = 'al_dia';
      $label = 'Al día';
      $priority = 1;
    } else {
      $status = 'atrasado';
      $label = 'Atrasado';
      $priority = 2;
    }

    return [
      'status' => $status,
      'label' => $label,
      'priority' => $priority,
      'is_overdue' => $status === 'atrasado',
      'days' => $days,
      'warning_from' => $warning,
      'due_days' => $due,
      'percent' => min(999, (int)floor(($days / $due) * 100)),
    ];
  }

  public static function parseTicketAttentionTs(array $row): ?int
  {
    return SkcColombiaBusinessCalendar::timestamp($row['cct_modified'] ?? null)
      ?? SkcColombiaBusinessCalendar::timestamp($row['cct_created'] ?? null);
  }

  public static function elapsedBusinessDays($from, $to = null): int
  {
    return SkcColombiaBusinessCalendar::elapsedDays($from, $to);
  }

  private static function getSystemConfigValue(mysqli $db, string $key): string
  {
    $table = DB_PREFIX . 'jet_cct_confi_sistema';
    $tableEsc = $db->real_escape_string($table);
    $exists = $db->query("SHOW TABLES LIKE '{$tableEsc}'");
    if (!$exists || $exists->num_rows === 0) {
      return '';
    }

    $keyEsc = $db->real_escape_string($key);
    $res = $db->query("SELECT valor FROM `{$table}` WHERE funcion = '{$keyEsc}' ORDER BY _ID DESC LIMIT 1");
    if (!$res || $res->num_rows === 0) {
      return '';
    }

    $row = $res->fetch_assoc();
    return is_array($row) ? (string)($row['valor'] ?? '') : '';
  }

  private static function normalizeConfig(array $config): array
  {
    $default = self::defaultConfig();
    $topics = [];
    foreach (($config['topics'] ?? []) as $topic => $rule) {
      $topic = trim((string)$topic);
      if ($topic === '' || !is_array($rule)) continue;
      $due = max(1, (int)($rule['overdue_after'] ?? 5));
      $warning = max(0, (int)($rule['warning_from'] ?? $due));
      $topics[$topic] = [
        'warning_from' => min($warning, $due),
        'overdue_after' => $due,
      ];
    }

    return [
      'version' => 1,
      'topics' => $topics ?: $default['topics'],
    ];
  }

  private static function findRule(string $topic, array $config): array
  {
    $needle = self::normalizeTopic($topic);
    foreach (($config['topics'] ?? []) as $configuredTopic => $rule) {
      if (self::normalizeTopic((string)$configuredTopic) === $needle) {
        return is_array($rule) ? $rule : ['warning_from' => 4, 'overdue_after' => 5];
      }
    }

    return ['warning_from' => 4, 'overdue_after' => 5];
  }

  private static function normalizeTopic(string $topic): string
  {
    $topic = strtolower(trim($topic));
    $topic = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'], ['a', 'e', 'i', 'o', 'u', 'u', 'n'], $topic);
    $topic = preg_replace('/\s+/', ' ', $topic);
    $topic = str_replace(' arriendo y venta', ' arriendo o venta', ' ' . $topic);
    return trim((string)$topic);
  }
}
