<?php

class ReporteFinanciero
{
  private const INTEREST_ACCOUNT_CODE = '42100502';
  private const BREACH_ACCOUNT_CODE = '42100501';

  public static function resumen(): void
  {
    $year = (int)param('year', date('Y'));
    if ($year < 2000 || $year > ((int)date('Y') + 1)) {
      json(['error' => true, 'message' => 'El año solicitado no es válido.'], 422);
    }

    // Primero la API de cartera (mismas consultas, sin sus credenciales de base de datos).
    // Sin clave o si falla, se lee su base de datos como antes.
    $avisoCartera = null;
    if (class_exists('CarteraApi') && CarteraApi::configurada()) {
      try {
        json(self::desdeCarteraApi($year));
      } catch (Throwable $e) {
        $avisoCartera = 'API de cartera no disponible (' . $e->getMessage() . '); se leyó su base de datos.';
      }
    }

    $connection = self::connectFinanzasDb();
    if ($connection === null) {
      json([
        'error' => true,
        'message' => 'No fue posible conectar con la base de datos de Finanzas.',
        'hint' => 'Configure FINANZAS_DB_HOST, FINANZAS_DB_USER, FINANZAS_DB_PASS y FINANZAS_DB_NAME en el servidor de Reportes.',
      ], 503);
    }

    /** @var mysqli $db */
    $db = $connection['db'];

    try {
      $credits = self::creditRows($db, $year);
      $income = self::incomeRows($db, $year, self::INTEREST_ACCOUNT_CODE);
      $incomeCatalog = self::accountCatalog($db, self::INTEREST_ACCOUNT_CODE);
      $breachIncome = self::incomeRows($db, $year, self::BREACH_ACCOUNT_CODE);
      $breachCatalog = self::accountCatalog($db, self::BREACH_ACCOUNT_CODE);

      json(($avisoCartera ? ['aviso_cartera_api' => $avisoCartera] : []) + self::armar($year, [
        'credits' => $credits,
        'credits_updated_at' => self::latestUpdate($db, 'finanzas_otros_indicadores_mensual'),
        'income' => $income,
        'income_label' => $incomeCatalog['nombre'] ?? null,
        'breach_income' => $breachIncome,
        'breach_label' => $breachCatalog['nombre'] ?? null,
        'accounts_updated_at' => self::latestUpdate($db, 'cuentas_proyeccion_mensual'),
        'connection_source' => $connection['source'],
      ]));
    } catch (Throwable $e) {
      error_log('[ReporteFinanciero] ' . $e->getMessage());
      json(['error' => true, 'message' => 'No fue posible consultar el informe financiero.'], 500);
    } finally {
      $db->close();
    }
  }

  /** Lee las mismas cifras de la API de cartera (ruta financiero/resumen). */
  public static function desdeCarteraApi(int $year): array
  {
    $r = CarteraApi::get('financiero/resumen', [
      'anio' => $year,
      'cuentas' => self::INTEREST_ACCOUNT_CODE . ',' . self::BREACH_ACCOUNT_CODE,
    ]);
    $cuentas = is_array($r['cuentas'] ?? null) ? $r['cuentas'] : [];
    $interes = $cuentas[self::INTEREST_ACCOUNT_CODE] ?? null;
    $incumplimiento = $cuentas[self::BREACH_ACCOUNT_CODE] ?? null;
    if (!is_array($r['creditos'] ?? null) || !is_array($interes['filas'] ?? null) || !is_array($incumplimiento['filas'] ?? null)) {
      throw new RuntimeException('respuesta incompleta');
    }
    return self::armar($year, [
      'credits' => self::numericRows($r['creditos']),
      'credits_updated_at' => $r['creditos_actualizado'] ?? null,
      'income' => self::numericRows($interes['filas']),
      'income_label' => $interes['nombre'] ?? null,
      'breach_income' => self::numericRows($incumplimiento['filas']),
      'breach_label' => $incumplimiento['nombre'] ?? null,
      'accounts_updated_at' => $r['cuentas_actualizado'] ?? null,
      'connection_source' => 'cartera_api',
    ]);
  }

  /** Respuesta de reportes/financiero, igual venga de la API o de la base de datos de cartera. */
  public static function armar(int $year, array $d): array
  {
    return [
      'success' => true,
      'error' => false,
      'year' => $year,
      'previous_year' => $year - 1,
      'credits' => [
        'label' => 'Créditos colocados',
        'source' => 'finanzas_otros_indicadores_mensual',
        'area_id' => 3,
        'updated_at' => $d['credits_updated_at'],
        'monthly' => $d['credits'],
      ],
      'income' => [
        'label' => 'Ingresos por colocaciones de créditos',
        'account_code' => self::INTEREST_ACCOUNT_CODE,
        'account_label' => 'Intereses remuneratorios',
        'catalog_label' => $d['income_label'],
        'source' => 'cuentas_proyeccion_mensual',
        'area_id' => 1,
        'updated_at' => $d['accounts_updated_at'],
        'monthly' => $d['income'],
      ],
      'breach_income' => [
        'label' => 'Ingresos por incumplimiento de contrato',
        'account_code' => self::BREACH_ACCOUNT_CODE,
        'account_label' => 'Incumplimiento de contratos',
        'catalog_label' => $d['breach_label'],
        'source' => 'cuentas_proyeccion_mensual',
        'area_id' => 1,
        'updated_at' => $d['accounts_updated_at'],
        'monthly' => $d['breach_income'],
      ],
      'connection_source' => $d['connection_source'],
    ];
  }

  private static function creditRows(mysqli $db, int $year): array
  {
    $sql = "
      SELECT
        periodo_anio AS year,
        periodo_mes AS month,
        SUM(CASE WHEN UPPER(indicador) LIKE '%EN NUMERO%' THEN presupuesto ELSE 0 END) AS budget_count,
        SUM(CASE WHEN UPPER(indicador) LIKE '%EN NUMERO%' THEN resultado ELSE 0 END) AS placed_count,
        SUM(CASE WHEN UPPER(indicador) LIKE '%EN VALORES%' THEN presupuesto ELSE 0 END) AS budget_value,
        SUM(CASE WHEN UPPER(indicador) LIKE '%EN VALORES%' THEN resultado ELSE 0 END) AS placed_value
      FROM finanzas_otros_indicadores_mensual
      WHERE area_id = 3
        AND periodo_anio IN (?, ?)
        AND (
          UPPER(indicador) LIKE '%PRESTAM%PROPIET%'
          OR UPPER(indicador) LIKE '%CREDIT%PROPIET%'
        )
      GROUP BY periodo_anio, periodo_mes
      ORDER BY periodo_anio, periodo_mes";
    $previous = $year - 1;
    $stmt = $db->prepare($sql);
    $stmt->bind_param('ii', $year, $previous);
    $stmt->execute();
    return self::numericRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
  }

  private static function incomeRows(mysqli $db, int $year, string $accountCode): array
  {
    $sql = "
      SELECT
        p.anio AS year,
        p.mes AS month,
        SUM(p.presupuesto) AS budget,
        SUM(p.resultado) AS income
      FROM cuentas_proyeccion_mensual p
      INNER JOIN cuentas_catalogo c ON c.id = p.catalogo_id
      WHERE c.area_id = 1
        AND REPLACE(REPLACE(c.cuenta_aux, '.', ''), ' ', '') = ?
        AND p.anio IN (?, ?)
      GROUP BY p.anio, p.mes
      ORDER BY p.anio, p.mes";
    $account = $accountCode;
    $previous = $year - 1;
    $stmt = $db->prepare($sql);
    $stmt->bind_param('sii', $account, $year, $previous);
    $stmt->execute();
    return self::numericRows($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
  }

  private static function accountCatalog(mysqli $db, string $accountCode): array
  {
    $account = $accountCode;
    $stmt = $db->prepare("SELECT nombre FROM cuentas_catalogo WHERE area_id = 1 AND REPLACE(REPLACE(cuenta_aux, '.', ''), ' ', '') = ? LIMIT 1");
    $stmt->bind_param('s', $account);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: [];
  }

  private static function numericRows(array $rows): array
  {
    foreach ($rows as &$row) {
      foreach ($row as $key => $value) {
        if ($key === 'year' || $key === 'month') $row[$key] = (int)$value;
        elseif (is_numeric($value)) $row[$key] = (float)$value;
      }
    }
    unset($row);
    return $rows;
  }

  private static function latestUpdate(mysqli $db, string $table): ?string
  {
    $allowed = ['finanzas_otros_indicadores_mensual', 'cuentas_proyeccion_mensual'];
    if (!in_array($table, $allowed, true)) return null;
    $result = $db->query("SELECT MAX(updated_at) AS updated_at FROM {$table}");
    $row = $result ? $result->fetch_assoc() : null;
    return !empty($row['updated_at']) ? (string)$row['updated_at'] : null;
  }

  private static function connectFinanzasDb(): ?array
  {
    $candidates = [];
    $seen = [];
    $add = static function (array $cfg, string $source) use (&$candidates, &$seen): void {
      $host = trim((string)($cfg['host'] ?? ''));
      $user = trim((string)($cfg['user'] ?? ''));
      $name = trim((string)($cfg['name'] ?? ''));
      $port = max(1, (int)($cfg['port'] ?? 3306));
      if ($host === '' || $user === '' || $name === '') return;
      $key = "{$host}|{$user}|{$name}|{$port}";
      if (isset($seen[$key])) return;
      $seen[$key] = true;
      $candidates[] = [
        'host' => $host,
        'user' => $user,
        'pass' => (string)($cfg['pass'] ?? ''),
        'name' => $name,
        'port' => $port,
        'source' => $source,
      ];
    };

    // Configuración explícita del backend de Reportes (config.php).
    // Esta opción facilita el despliegue en hosting compartido, donde no
    // siempre es posible declarar variables de entorno.
    $add([
      'host' => defined('FINANZAS_DB_HOST') ? FINANZAS_DB_HOST : '',
      'user' => defined('FINANZAS_DB_USER') ? FINANZAS_DB_USER : '',
      'pass' => defined('FINANZAS_DB_PASS') ? FINANZAS_DB_PASS : '',
      'name' => defined('FINANZAS_DB_NAME') ? FINANZAS_DB_NAME : '',
      'port' => defined('FINANZAS_DB_PORT') ? FINANZAS_DB_PORT : 3306,
    ], 'config_php_finanzas');

    $add([
      'host' => getenv('FINANZAS_DB_HOST') ?: '',
      'user' => getenv('FINANZAS_DB_USER') ?: '',
      'pass' => getenv('FINANZAS_DB_PASS') ?: '',
      'name' => getenv('FINANZAS_DB_NAME') ?: '',
      'port' => getenv('FINANZAS_DB_PORT') ?: 3306,
    ], 'env_finanzas');

    $add([
      'host' => getenv('CARTERA_DB_HOST') ?: '',
      'user' => getenv('CARTERA_DB_USER') ?: '',
      'pass' => getenv('CARTERA_DB_PASS') ?: '',
      'name' => getenv('CARTERA_DB_NAME') ?: '',
      'port' => getenv('CARTERA_DB_PORT') ?: 3306,
    ], 'env_cartera');

    foreach ([__DIR__ . '/../finanzas/db.md', __DIR__ . '/../../finanzas/db.md'] as $path) {
      if (!is_readable($path)) continue;
      $pairs = [];
      foreach (preg_split('/\R/', (string)file_get_contents($path)) as $line) {
        if (strpos($line, '=') === false) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key !== '') $pairs[strtolower($key)] = $value;
      }
      $add([
        'host' => $pairs['host'] ?? '',
        'user' => $pairs['user'] ?? '',
        'pass' => $pairs['pass'] ?? '',
        'name' => $pairs['db'] ?? '',
        'port' => $pairs['port'] ?? 3306,
      ], 'finanzas_db_file');
    }

    mysqli_report(MYSQLI_REPORT_OFF);
    foreach ($candidates as $cfg) {
      $db = mysqli_init();
      if (!$db instanceof mysqli) continue;
      mysqli_options($db, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
      if (@$db->real_connect($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name'], $cfg['port'])) {
        $db->set_charset('utf8mb4');
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return ['db' => $db, 'source' => $cfg['source']];
      }
      $db->close();
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return null;
  }
}
