<?php
declare(strict_types=1);

/**
 * AuxServiciosLiquidacion.php
 *
 * Liquidacion dinamica de incentivos mensuales para auxiliares de servicios
 * inmobiliarias (cargo 3) por dos conceptos:
 *   1. Avisos
 *   2. Precaptaciones
 *
 * La unidad de pago se calcula en tiempo real con la configuracion vigente
 * en wp_jet_cct_confi_sistema. NO se persisten valores unitarios quemados.
 *
 *   valor_unitario = valor_transporte / (factor_seguridad - ajuste) / factor_prestacional
 *
 * El ajuste se obtiene de una escala por rangos de cumplimiento global de la
 * empresa. Si el cumplimiento es < 50% o el ajuste es null, el valor unitario
 * es 0.
 *
 * El "cumplimiento" que se envia a la escala es:
 *   cumplimiento_avisos       = (raw_pct_avisos  / umbral_avisos)  * 100
 *   cumplimiento_precapt      = (raw_pct_precap   / umbral_precapt) * 100
 * Asi, 100% = "se cumplio la meta/umbral".
 *
 * Datos de entrada por funcionario y mes (los trae el backend automaticamente):
 *   - cantidad_avisos_funcionario
 *   - cantidad_precaptaciones_funcionario
 *   - tasa_global_avisos_empresa (raw %)
 *   - tasa_global_precaptaciones_empresa (raw %)
 *
 * Configuracion desde wp_jet_cct_confi_sistema (siempre vigente):
 *   - factor_seguridad_aux_servicios
 *   - valor_transporte_aux_servicios
 *   - factor_prestacional_aux_servicios
 *   - umbral_avisos_aux_servicios (default 90 = % tipico para avisos)
 *   - umbral_precaptaciones_aux_servicios (default 100 = meta explicita)
 *
 * Endpoints:
 *   GET  /index.php?route=compensacion/aux-servicios-configuracion
 *   GET  /index.php?route=compensacion/aux-servicios-escalas
 *   GET  /index.php?route=compensacion/aux-servicios-liquidacion&funcionario_id=X&mes_num=N&year=Y
 *   POST /index.php?route=compensacion/aux-servicios-liquidacion
 *        body JSON: { id_empleado, year, mes_num, mes_abrev,
 *                     cantidad_avisos, cantidad_precaptaciones,
 *                     tasa_global_avisos_empresa, tasa_global_precaptaciones_empresa,
 *                     total_avisos, total_precaptaciones, total_pagar,
 *                     valor_unitario_aviso, valor_unitario_precaptacion,
 *                     configuracion_usada }
 */
class AuxServiciosLiquidacion
{
  public const PERFIL = 'aux_servicio_inmobiliarias';
  public const TASA_GLOBAL_MINIMA = 50.0; // Por debajo de 50% no hay pago

  // Defaults para los nuevos parametros de BD
  public const UMBRAL_AVISOS_DEFAULT   = 90.0;
  public const UMBRAL_PRECAPT_DEFAULT  = 100.0;

  // -----------------------------------------------------------------
  //  Escalas dinamicas (rangos de cumplimiento -> ajuste)
  // -----------------------------------------------------------------
  public static function getEscalaAvisos(): array
  {
    return [
      ['desde' => 0,    'hasta' => 49.99,   'ajuste' => null],
      ['desde' => 50,   'hasta' => 54.99,   'ajuste' => 0.00],
      ['desde' => 55,   'hasta' => 59.99,   'ajuste' => 0.10],
      ['desde' => 60,   'hasta' => 64.99,   'ajuste' => 0.20],
      ['desde' => 65,   'hasta' => 69.99,   'ajuste' => 0.30],
      ['desde' => 70,   'hasta' => 74.99,   'ajuste' => 0.40],
      ['desde' => 75,   'hasta' => 79.99,   'ajuste' => 0.50],
      ['desde' => 80,   'hasta' => 84.99,   'ajuste' => 0.60],
      ['desde' => 85,   'hasta' => 89.99,   'ajuste' => 0.70],
      ['desde' => 90,   'hasta' => 94.99,   'ajuste' => 0.80],
      ['desde' => 95,   'hasta' => 99.99,   'ajuste' => 0.90],
      ['desde' => 100,  'hasta' => 104.99,  'ajuste' => 1.00],
      ['desde' => 105,  'hasta' => 109.99,  'ajuste' => 1.01],
      ['desde' => 110,  'hasta' => 114.99,  'ajuste' => 1.02],
      ['desde' => 115,  'hasta' => 119.99,  'ajuste' => 1.03],
      ['desde' => 120,  'hasta' => 124.99,  'ajuste' => 1.04],
      ['desde' => 125,  'hasta' => 129.99,  'ajuste' => 1.05],
      ['desde' => 130,  'hasta' => 134.99,  'ajuste' => 1.06],
      ['desde' => 135,  'hasta' => 139.99,  'ajuste' => 1.07],
      ['desde' => 140,  'hasta' => 144.99,  'ajuste' => 1.08],
      ['desde' => 145,  'hasta' => 149.99,  'ajuste' => 1.09],
      ['desde' => 150,  'hasta' => 200.99,  'ajuste' => 1.10],
      ['desde' => 200.99, 'hasta' => 999999, 'ajuste' => 1.11],
    ];
  }

  public static function getEscalaPrecaptaciones(): array
  {
    return [
      ['desde' => 0,    'hasta' => 49.99,   'ajuste' => null],
      ['desde' => 50,   'hasta' => 54.99,   'ajuste' => 0.10],
      ['desde' => 55,   'hasta' => 59.99,   'ajuste' => 0.20],
      ['desde' => 60,   'hasta' => 64.99,   'ajuste' => 0.28],
      ['desde' => 65,   'hasta' => 69.99,   'ajuste' => 0.36],
      ['desde' => 70,   'hasta' => 74.99,   'ajuste' => 0.44],
      ['desde' => 75,   'hasta' => 79.99,   'ajuste' => 0.52],
      ['desde' => 80,   'hasta' => 84.99,   'ajuste' => 0.60],
      ['desde' => 85,   'hasta' => 89.99,   'ajuste' => 0.68],
      ['desde' => 90,   'hasta' => 94.99,   'ajuste' => 0.76],
      ['desde' => 95,   'hasta' => 99.99,   'ajuste' => 0.84],
      ['desde' => 100,  'hasta' => 104.99,  'ajuste' => 0.92],
      ['desde' => 105,  'hasta' => 109.99,  'ajuste' => 1.00],
      ['desde' => 110,  'hasta' => 114.99,  'ajuste' => 1.08],
      ['desde' => 115,  'hasta' => 119.99,  'ajuste' => 1.16],
      ['desde' => 120,  'hasta' => 124.99,  'ajuste' => 1.24],
      ['desde' => 125,  'hasta' => 129.99,  'ajuste' => 1.32],
      ['desde' => 130,  'hasta' => 134.99,  'ajuste' => 1.40],
      ['desde' => 135,  'hasta' => 139.99,  'ajuste' => 1.48],
      ['desde' => 140,  'hasta' => 144.99,  'ajuste' => 1.56],
      ['desde' => 145,  'hasta' => 149.99,  'ajuste' => 1.64],
      ['desde' => 150,  'hasta' => 200.99,  'ajuste' => 1.72],
      ['desde' => 200.99, 'hasta' => 999999, 'ajuste' => 1.80],
    ];
  }

  // -----------------------------------------------------------------
  //  1. obtenerConfiguracionAuxServicios()
  //  Lee wp_jet_cct_confi_sistema. Si no existe la clave, usa el default.
  // -----------------------------------------------------------------
  public static function obtenerConfiguracionAuxServicios(): array
  {
    $db = db();
    $tbl = DB_PREFIX . 'jet_cct_confi_sistema';
    $keys = [
      'factor_seguridad_aux_servicios'           => 'factor_seguridad',
      'valor_transporte_avisos_servicios'        => 'valor_transporte_avisos',
      'valor_transporte_precaptaciones_servicios'=> 'valor_transporte_precaptaciones',
      'factor_prestacional_aux_servicios'        => 'factor_prestacional',
      'umbral_avisos_aux_servicios'              => 'umbral_avisos',
      'umbral_precaptaciones_aux_servicios'      => 'umbral_precaptaciones',
    ];
    $defaults = [
      'factor_seguridad'           => null,
      'valor_transporte_avisos'    => null,
      'valor_transporte_precaptaciones' => null,
      'factor_prestacional'        => null,
      'umbral_avisos'              => self::UMBRAL_AVISOS_DEFAULT,
      'umbral_precaptaciones'      => self::UMBRAL_PRECAPT_DEFAULT,
    ];
    $out = $defaults;
    $out['origen'] = [];
    $out['vigente'] = true;

    // Verifica que la tabla exista
    $check = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tbl) . "'");
    if (!$check || $check->num_rows === 0) {
      $out['vigente'] = false;
      return $out;
    }

    $list = "'" . implode("','", array_keys($keys)) . "'";
    $sql  = "SELECT funcion, valor FROM {$tbl} WHERE funcion IN ({$list})";
    $res  = $db->query($sql);
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $funcion = (string)($row['funcion'] ?? '');
        $valorRaw = (string)($row['valor'] ?? '');
        $mappedKey = $keys[$funcion] ?? null;
        if ($mappedKey === null) continue;

        $out['origen'][$mappedKey] = [
          'funcion'  => $funcion,
          'valor_raw'=> $valorRaw,
        ];
        // Los umbrales son siempre % (0..100); los factores son numeros libres
        if ($mappedKey === 'umbral_avisos' || $mappedKey === 'umbral_precaptaciones') {
          $num = self::toDecimalLoose($valorRaw);
          if ($num !== null && $num > 0) $out[$mappedKey] = $num;
        } else {
          $num = self::toDecimalLoose($valorRaw);
          if ($num !== null) $out[$mappedKey] = $num;
        }
      }
    }
    return $out;
  }

  // -----------------------------------------------------------------
  //  2. calcularValorUnitario()
  //  tasaCumplimiento viene como el CUMPLIMIENTO ya normalizado (%).
  // -----------------------------------------------------------------
  public static function calcularValorUnitario(
    $tasaCumplimiento,
    array $escala,
    $valorTransporte,
    $factorSeguridad,
    $factorPrestacional
  ): float {
    $tasaNorm = self::normalizarTasa($tasaCumplimiento);
    $valorT  = (float) $valorTransporte;
    $factorS = (float) $factorSeguridad;
    $factorP = (float) $factorPrestacional;

    if ($valorT <= 0 || $factorS <= 0 || $factorP <= 0) return 0.0;
    if ($tasaNorm < self::TASA_GLOBAL_MINIMA) return 0.0;

    $ajuste = self::buscarAjuste($tasaNorm, $escala);
    if ($ajuste === null) return 0.0;

    $denominador = $factorS - $ajuste;
    if ($denominador <= 0) return 0.0;

    return round($valorT / $denominador / $factorP, 4);
  }

  // -----------------------------------------------------------------
  //  Enriquece una escala con el valor unitario por rango.
  // -----------------------------------------------------------------
  private static function enriquecerEscalaConValorUnitario(
    array $escala,
    $valorTransporte,
    $factorSeguridad,
    $factorPrestacional
  ): array {
    $out = [];
    foreach ($escala as $rango) {
      $rango['valor_unitario'] = self::calcularValorUnitario(
        0, $rango, // usamos 0 y luego el ajuste del rango para calcular vu "puro"
        $valorTransporte,
        $factorSeguridad,
        $factorPrestacional
      );
      // calcularValorUnitario con tasa=0 devuelve 0; lo calculamos a partir del ajuste directo:
      $ajuste = $rango['ajuste'] ?? null;
      $rango['valor_unitario'] = 0.0;
      if ($ajuste !== null) {
        $den = (float)$factorSeguridad - (float)$ajuste;
        if ($valorTransporte > 0 && $factorPrestacional > 0 && $den > 0) {
          $rango['valor_unitario'] = round(
            (float)$valorTransporte / $den / (float)$factorPrestacional,
            2
          );
        }
      }
      $out[] = $rango;
    }
    return $out;
  }

  // -----------------------------------------------------------------
  //  3. liquidarAuxiliarServicios()
  // -----------------------------------------------------------------
  public static function liquidarAuxiliarServicios(
    string $funcionarioId,
    int $mesNum,
    int $year
  ): array {
    $funcionarioId = trim($funcionarioId);
    if ($funcionarioId === '' || $mesNum < 1 || $mesNum > 12) {
      return [
        'success' => false,
        'message' => 'Parametros invalidos (funcionario_id, mes_num 1-12, year)',
      ];
    }

    $config = self::obtenerConfiguracionAuxServicios();

    $umbralAvisos   = (float)$config['umbral_avisos'];
    $umbralPrecapt  = (float)$config['umbral_precaptaciones'];

    $escalaA = self::getEscalaAvisos();
    $escalaP = self::getEscalaPrecaptaciones();

    $cantidadAvisos = self::obtenerCantidadAvisosFuncionario($funcionarioId, $mesNum, $year);
    $cantidadPre    = self::obtenerCantidadPrecaptacionesFuncionario($funcionarioId, $mesNum, $year);

    // Tasas crudas (raw %) globales de la empresa
    $rawTasaAvisos  = self::obtenerTasaGlobalAvisosEmpresa($mesNum, $year);
    $rawTasaPrecapt = self::obtenerTasaGlobalPrecaptacionesEmpresa($mesNum, $year);

    // Cumplimiento (score) = raw / umbral * 100
    $cumplAvisos  = $umbralAvisos  > 0 ? ($rawTasaAvisos  / $umbralAvisos)  * 100.0 : 0.0;
    $cumplPrecapt = $umbralPrecapt > 0 ? ($rawTasaPrecapt / $umbralPrecapt) * 100.0 : 0.0;

    $valorUAvisos  = self::calcularValorUnitario(
      $cumplAvisos, $escalaA,
      $config['valor_transporte_avisos'], $config['factor_seguridad'], $config['factor_prestacional']
    );
    $valorUPrecap  = self::calcularValorUnitario(
      $cumplPrecapt, $escalaP,
      $config['valor_transporte_precaptaciones'], $config['factor_seguridad'], $config['factor_prestacional']
    );

    $totalAvisos  = round($cantidadAvisos * $valorUAvisos, 2);
    $totalPre     = round($cantidadPre   * $valorUPrecap, 2);
    $totalPagar   = round($totalAvisos + $totalPre, 2);

    $rangoAvisos   = self::resolverRango($cumplAvisos,  $escalaA);
    $rangoPre      = self::resolverRango($cumplPrecapt, $escalaP);

    $escalasEnriquecidas = [
      'avisos' => self::enriquecerEscalaConValorUnitario(
        $escalaA,
        $config['valor_transporte_avisos'],
        $config['factor_seguridad'],
        $config['factor_prestacional']
      ),
      'precaptaciones' => self::enriquecerEscalaConValorUnitario(
        $escalaP,
        $config['valor_transporte_precaptaciones'],
        $config['factor_seguridad'],
        $config['factor_prestacional']
      ),
    ];

    return [
      'success' => true,
      'funcionario_id' => $funcionarioId,
      'mes' => [
        'mes_num'  => $mesNum,
        'mes_abrev'=> self::mesAbrev($mesNum),
        'year'     => $year,
      ],
      'cantidad_avisos_funcionario'         => $cantidadAvisos,
      'tasa_global_avisos_empresa'          => round($rawTasaAvisos, 2),
      'umbral_avisos'                       => $umbralAvisos,
      'cumplimiento_avisos'                 => round($cumplAvisos, 2),
      'rango_avisos'                        => $rangoAvisos,
      'valor_unitario_aviso'                => $valorUAvisos,
      'total_avisos'                        => $totalAvisos,
      'cantidad_precaptaciones_funcionario' => $cantidadPre,
      'tasa_global_precaptaciones_empresa'  => round($rawTasaPrecapt, 2),
      'umbral_precaptaciones'               => $umbralPrecapt,
      'cumplimiento_precaptaciones'        => round($cumplPrecapt, 2),
      'rango_precaptaciones'                => $rangoPre,
      'valor_unitario_precaptacion'         => $valorUPrecap,
      'total_precaptaciones'                => $totalPre,
      'total_pagar'                         => $totalPagar,
      'configuracion_usada'                 => [
        'factor_seguridad'           => $config['factor_seguridad'],
        'valor_transporte_avisos'    => $config['valor_transporte_avisos'],
        'valor_transporte_precaptaciones'=> $config['valor_transporte_precaptaciones'],
        'factor_prestacional'        => $config['factor_prestacional'],
        'umbral_avisos'              => $umbralAvisos,
        'umbral_precaptaciones'      => $umbralPrecapt,
        'origen'                     => $config['origen'],
        'vigente'                    => $config['vigente'],
      ],
      'escalas' => $escalasEnriquecidas,
    ];
  }

  // ===============================================================
  //  ENDPOINTS HTTP
  // ===============================================================
  public static function getConfiguracion(): void
  {
    $cfg = self::obtenerConfiguracionAuxServicios();
    json([
      'success' => true,
      'configuracion' => $cfg,
    ]);
  }

  public static function getEscalas(): void
  {
    $cfg = self::obtenerConfiguracionAuxServicios();
    $escalas = [
      'avisos' => self::enriquecerEscalaConValorUnitario(
        self::getEscalaAvisos(),
        $cfg['valor_transporte_avisos'],
        $cfg['factor_seguridad'],
        $cfg['factor_prestacional']
      ),
      'precaptaciones' => self::enriquecerEscalaConValorUnitario(
        self::getEscalaPrecaptaciones(),
        $cfg['valor_transporte_precaptaciones'],
        $cfg['factor_seguridad'],
        $cfg['factor_prestacional']
      ),
    ];
    json([
      'success' => true,
      'configuracion' => $cfg,
      'escalas' => $escalas,
    ]);
  }

  public static function liquidar(): void
  {
    $funcionarioId = trim((string) param('funcionario_id', ''));
    $mesNum        = (int) param('mes_num', 0);
    $year          = (int) param('year', (int) date('Y'));

    if ($funcionarioId === '' || $mesNum < 1 || $mesNum > 12) {
      json([
        'success' => false,
        'message' => 'funcionario_id, mes_num (1-12) y year son obligatorios',
      ], 400);
      return;
    }

    $res = self::liquidarAuxiliarServicios($funcionarioId, $mesNum, $year);
    if (!($res['success'] ?? false)) {
      json($res, 400);
      return;
    }
    json($res);
  }

  public static function saveLiquidacion(): void
  {
    $body       = json_body();
    $idEmpleado = trim((string)($body['id_empleado'] ?? ''));
    $perfil     = self::PERFIL;
    $year       = (int)($body['year'] ?? date('Y'));
    $mesNum     = (int)($body['mes_num'] ?? 0);
    $mesAbrev   = trim((string)($body['mes_abrev'] ?? self::mesAbrev($mesNum)));

    if ($idEmpleado === '' || $mesNum < 1 || $mesNum > 12) {
      json(['success' => false, 'message' => 'Parametros invalidos'], 400);
      return;
    }

    $payload = [
      'id_empleado'     => $idEmpleado,
      'perfil'          => $perfil,
      'year'            => $year,
      'mes_num'         => $mesNum,
      'mes_abrev'       => $mesAbrev,
      'total_avisos'    => (float)($body['total_avisos']     ?? 0),
      'total_precapt'   => (float)($body['total_precaptaciones'] ?? 0),
      'total_pagar'     => (float)($body['total_pagar']      ?? 0),
      'valor_u_avisos'  => (float)($body['valor_unitario_aviso']       ?? 0),
      'valor_u_precapt' => (float)($body['valor_unitario_precaptacion']?? 0),
      'cant_avisos'     => (int)  ($body['cantidad_avisos_funcionario']   ?? 0),
      'cant_precapt'    => (int)  ($body['cantidad_precaptaciones_funcionario'] ?? 0),
      'tasa_avisos'     => (float)($body['tasa_global_avisos_empresa']    ?? 0),
      'tasa_precapt'    => (float)($body['tasa_global_precaptaciones_empresa'] ?? 0),
      'cumpl_avisos'    => (float)($body['cumplimiento_avisos']    ?? 0),
      'cumpl_precapt'   => (float)($body['cumplimiento_precaptaciones'] ?? 0),
      'config'          => $body['configuracion_usada'] ?? null,
    ];

    self::ensureLiquidacionTable();
    $tbl = DB_PREFIX . 'jet_cct_aux_servicios_liquidacion';

    $db = db();
    $pdfBase64Raw = trim((string)($body['pdf_base64'] ?? ''));
    if (strpos($pdfBase64Raw, ',') !== false) {
      $parts = explode(',', $pdfBase64Raw, 2);
      $pdfBase64Raw = trim($parts[1] ?? '');
    }
    $pdfBinary = $pdfBase64Raw !== '' ? base64_decode($pdfBase64Raw, true) : false;
    $hasPdf = is_string($pdfBinary) && substr($pdfBinary, 0, 4) === '%PDF';
    $pdfBase64Sql = $hasPdf ? "'" . $db->real_escape_string(base64_encode($pdfBinary)) . "'" : "NULL";
    $pdfFilenameRaw = trim((string)($body['pdf_filename'] ?? 'liquidacion_aux_servicios.pdf'));
    $pdfFilenameRaw = preg_replace('/[^A-Za-z0-9._-]+/', '_', $pdfFilenameRaw);
    if ($pdfFilenameRaw === '' || !preg_match('/\.pdf$/i', $pdfFilenameRaw)) {
      $pdfFilenameRaw = 'liquidacion_aux_servicios.pdf';
    }
    $pdfFilenameSql = $hasPdf ? "'" . $db->real_escape_string($pdfFilenameRaw) . "'" : "NULL";
    $pdfMimeSql = $hasPdf ? "'application/pdf'" : "NULL";
    $pdfGeneradoSql = $hasPdf ? "NOW()" : "NULL";
    $jsonSnapshot = $db->real_escape_string(
      json_encode($payload, JSON_UNESCAPED_UNICODE)
    );
    $idSafe  = $db->real_escape_string($idEmpleado);
    $perfilS = $db->real_escape_string($perfil);
    $mesAbrS  = $db->real_escape_string($mesAbrev);

    $sql = "INSERT INTO `{$tbl}`
              (`id_empleado`, `perfil`, `year`, `mes_num`, `mes_abrev`,
               `cantidad_avisos`, `cantidad_precaptaciones`,
               `tasa_global_avisos`, `tasa_global_precaptaciones`,
               `cumplimiento_avisos`, `cumplimiento_precaptaciones`,
               `valor_unitario_aviso`, `valor_unitario_precaptacion`,
               `total_avisos`, `total_precaptaciones`, `total_pagar`,
               `snapshot`, `pdf_filename`, `pdf_mime`, `pdf_base64`, `pdf_generado_en`, `guardado_en`)
            VALUES
              ('{$idSafe}', '{$perfilS}', {$year}, {$mesNum}, '{$mesAbrS}',
               {$payload['cant_avisos']}, {$payload['cant_precapt']},
               {$payload['tasa_avisos']}, {$payload['tasa_precapt']},
               {$payload['cumpl_avisos']}, {$payload['cumpl_precapt']},
               {$payload['valor_u_avisos']}, {$payload['valor_u_precapt']},
               {$payload['total_avisos']}, {$payload['total_precapt']}, {$payload['total_pagar']},
               '{$jsonSnapshot}', {$pdfFilenameSql}, {$pdfMimeSql}, {$pdfBase64Sql}, {$pdfGeneradoSql}, NOW())
            ON DUPLICATE KEY UPDATE
              `mes_abrev`                    = VALUES(`mes_abrev`),
              `cantidad_avisos`              = VALUES(`cantidad_avisos`),
              `cantidad_precaptaciones`      = VALUES(`cantidad_precaptaciones`),
              `tasa_global_avisos`           = VALUES(`tasa_global_avisos`),
              `tasa_global_precaptaciones`   = VALUES(`tasa_global_precaptaciones`),
              `cumplimiento_avisos`          = VALUES(`cumplimiento_avisos`),
              `cumplimiento_precaptaciones`  = VALUES(`cumplimiento_precaptaciones`),
              `valor_unitario_aviso`         = VALUES(`valor_unitario_aviso`),
              `valor_unitario_precaptacion`  = VALUES(`valor_unitario_precaptacion`),
              `total_avisos`                 = VALUES(`total_avisos`),
              `total_precaptaciones`         = VALUES(`total_precaptaciones`),
              `total_pagar`                  = VALUES(`total_pagar`),
              `snapshot`                     = VALUES(`snapshot`),
              `pdf_filename`                 = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_filename`, VALUES(`pdf_filename`)),
              `pdf_mime`                     = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_mime`, VALUES(`pdf_mime`)),
              `pdf_base64`                   = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_base64`, VALUES(`pdf_base64`)),
              `pdf_generado_en`              = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_generado_en`, VALUES(`pdf_generado_en`)),
              `guardado_en`                  = NOW()";

    if (!$db->query($sql)) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    // Migracion liviana: agregar columnas nuevas si la tabla ya existia
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `cumplimiento_avisos` DECIMAL(10,4) DEFAULT 0 AFTER `tasa_global_avisos`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `cumplimiento_precaptaciones` DECIMAL(10,4) DEFAULT 0 AFTER `tasa_global_precaptaciones`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_filename` VARCHAR(255) DEFAULT NULL AFTER `snapshot`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_mime` VARCHAR(100) DEFAULT NULL AFTER `pdf_filename`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_base64` LONGTEXT DEFAULT NULL AFTER `pdf_mime`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_generado_en` DATETIME DEFAULT NULL AFTER `pdf_base64`");

    json([
      'success' => true,
      'id_empleado' => $idEmpleado,
      'perfil' => $perfil,
      'year' => $year,
      'mes_num' => $mesNum,
    ]);
  }

  // ===============================================================
  //  HELPERS PRIVADOS
  // ===============================================================
  public static function getHistorial(): void
  {
    $funcionarioId = trim((string) param('funcionario_id', ''));
    $year = (int) param('year', 0);
    if ($funcionarioId === '') {
      json(['success' => false, 'message' => 'funcionario_id requerido'], 400);
      return;
    }

    self::ensureLiquidacionTable();
    $db = db();
    $tbl = DB_PREFIX . 'jet_cct_aux_servicios_liquidacion';
    $idSafe = $db->real_escape_string($funcionarioId);
    $perfilSafe = $db->real_escape_string(self::PERFIL);
    $where = "WHERE `id_empleado` = '{$idSafe}' AND `perfil` = '{$perfilSafe}'";
    if ($year > 0) {
      $where .= " AND `year` = {$year}";
    }

    $res = $db->query(
      "SELECT `id`, `year`, `mes_num`, `mes_abrev`,
              `cantidad_avisos`, `cantidad_precaptaciones`,
              `total_avisos`, `total_precaptaciones`, `total_pagar`,
              `pdf_filename`, `pdf_generado_en`,
              CASE WHEN `pdf_base64` IS NOT NULL AND `pdf_base64` <> '' THEN 1 ELSE 0 END AS `has_pdf`,
              `guardado_en`
       FROM `{$tbl}` {$where}
       ORDER BY `year` DESC, `mes_num` DESC
       LIMIT 24"
    );
    if (!$res) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    $rows = [];
    while ($row = $res->fetch_assoc()) {
      $row['cantidad_avisos'] = (int)($row['cantidad_avisos'] ?? 0);
      $row['cantidad_precaptaciones'] = (int)($row['cantidad_precaptaciones'] ?? 0);
      $row['total_avisos'] = (float)($row['total_avisos'] ?? 0);
      $row['total_precaptaciones'] = (float)($row['total_precaptaciones'] ?? 0);
      $row['total_pagar'] = (float)($row['total_pagar'] ?? 0);
      $row['has_pdf'] = (int)($row['has_pdf'] ?? 0) === 1;
      $rows[] = $row;
    }

    json(['success' => true, 'historial' => $rows]);
  }

  public static function servePdf(): void
  {
    self::ensureLiquidacionTable();
    $db = db();
    $tbl = DB_PREFIX . 'jet_cct_aux_servicios_liquidacion';

    $id = (int) param('id', 0);
    if ($id > 0) {
      $where = "`id` = {$id}";
    } else {
      $funcionarioId = trim((string) param('funcionario_id', ''));
      $year = (int) param('year', 0);
      $mesNum = (int) param('mes_num', 0);
      if ($funcionarioId === '' || $year <= 0 || $mesNum < 1 || $mesNum > 12) {
        json(['success' => false, 'message' => 'Parametros invalidos para consultar PDF'], 400);
        return;
      }
      $idSafe = $db->real_escape_string($funcionarioId);
      $perfilSafe = $db->real_escape_string(self::PERFIL);
      $where = "`id_empleado` = '{$idSafe}' AND `perfil` = '{$perfilSafe}' AND `year` = {$year} AND `mes_num` = {$mesNum}";
    }

    $res = $db->query(
      "SELECT `pdf_filename`, `pdf_base64`
       FROM `{$tbl}`
       WHERE {$where}
       LIMIT 1"
    );
    if (!$res) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }
    $row = $res->fetch_assoc();
    if (!$row || trim((string)($row['pdf_base64'] ?? '')) === '') {
      json(['success' => false, 'message' => 'PDF no encontrado'], 404);
      return;
    }

    $binary = base64_decode((string)$row['pdf_base64'], true);
    if (!is_string($binary) || substr($binary, 0, 4) !== '%PDF') {
      json(['success' => false, 'message' => 'PDF almacenado invalido'], 500);
      return;
    }

    $filename = trim((string)($row['pdf_filename'] ?? 'liquidacion_aux_servicios.pdf'));
    $filename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
    if ($filename === '' || !preg_match('/\.pdf$/i', $filename)) {
      $filename = 'liquidacion_aux_servicios.pdf';
    }

    while (ob_get_level() > 0) {
      ob_end_clean();
    }
    http_response_code(200);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($binary));
    echo $binary;
    exit;
  }

  private static function ensureLiquidacionTable(): void
  {
    $db = db();
    $tbl = DB_PREFIX . 'jet_cct_aux_servicios_liquidacion';
    $db->query(
      "CREATE TABLE IF NOT EXISTS `{$tbl}` (
        `id`                          INT AUTO_INCREMENT PRIMARY KEY,
        `id_empleado`                 VARCHAR(100) NOT NULL,
        `perfil`                      VARCHAR(100) NOT NULL,
        `year`                        INT NOT NULL,
        `mes_num`                     INT NOT NULL,
        `mes_abrev`                   VARCHAR(10) NOT NULL,
        `cantidad_avisos`             INT DEFAULT 0,
        `cantidad_precaptaciones`     INT DEFAULT 0,
        `tasa_global_avisos`          DECIMAL(10,4) DEFAULT 0,
        `tasa_global_precaptaciones`  DECIMAL(10,4) DEFAULT 0,
        `cumplimiento_avisos`         DECIMAL(10,4) DEFAULT 0,
        `cumplimiento_precaptaciones` DECIMAL(10,4) DEFAULT 0,
        `valor_unitario_aviso`        DECIMAL(18,4) DEFAULT 0,
        `valor_unitario_precaptacion` DECIMAL(18,4) DEFAULT 0,
        `total_avisos`                DECIMAL(18,2) DEFAULT 0,
        `total_precaptaciones`        DECIMAL(18,2) DEFAULT 0,
        `total_pagar`                 DECIMAL(18,2) DEFAULT 0,
        `snapshot`                    LONGTEXT,
        `pdf_filename`                VARCHAR(255) DEFAULT NULL,
        `pdf_mime`                    VARCHAR(100) DEFAULT NULL,
        `pdf_base64`                  LONGTEXT DEFAULT NULL,
        `pdf_generado_en`             DATETIME DEFAULT NULL,
        `guardado_en`                 DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_emp_perfil_mes` (`id_empleado`, `perfil`, `year`, `mes_num`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
    );
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `cumplimiento_avisos` DECIMAL(10,4) DEFAULT 0 AFTER `tasa_global_avisos`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `cumplimiento_precaptaciones` DECIMAL(10,4) DEFAULT 0 AFTER `tasa_global_precaptaciones`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_filename` VARCHAR(255) DEFAULT NULL AFTER `snapshot`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_mime` VARCHAR(100) DEFAULT NULL AFTER `pdf_filename`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_base64` LONGTEXT DEFAULT NULL AFTER `pdf_mime`");
    @$db->query("ALTER TABLE `{$tbl}` ADD COLUMN `pdf_generado_en` DATETIME DEFAULT NULL AFTER `pdf_base64`");
  }

  private static function toDecimalLoose($value): ?float
  {
    if ($value === null) return null;
    $txt = trim((string) $value);
    if ($txt === '') return null;
    $txt = str_replace([' ', ','], ['', '.'], $txt);
    if (!is_numeric($txt)) return null;
    return (float) $txt;
  }

  private static function normalizarTasa($tasa): float
  {
    $n = (float) $tasa;
    if (!is_finite($n)) return 0.0;
    if ($n > 0 && $n <= 1) {
      $n = $n * 100;
    }
    return round($n, 4);
  }

  private static function buscarAjuste(float $tasa, array $escala)
  {
    foreach ($escala as $rango) {
      $desde = (float)($rango['desde'] ?? 0);
      $hasta = (float)($rango['hasta'] ?? 0);
      if ($tasa >= $desde && $tasa <= $hasta) {
        return $rango['ajuste'] ?? null;
      }
    }
    return null;
  }

  private static function resolverRango(float $tasa, array $escala): array
  {
    foreach ($escala as $rango) {
      $desde = (float)($rango['desde'] ?? 0);
      $hasta = (float)($rango['hasta'] ?? 0);
      if ($tasa >= $desde && $tasa <= $hasta) {
        return [
          'desde'  => $desde,
          'hasta'  => $hasta,
          'ajuste' => $rango['ajuste'] ?? null,
          'activo' => true,
        ];
      }
    }
    return [
      'desde' => null,
      'hasta' => null,
      'ajuste' => null,
      'activo' => false,
    ];
  }

  private static function obtenerCantidadAvisosFuncionario(
    string $funcionarioId, int $mesNum, int $year
  ): int {
    $db = db();
    $tblRet = DB_PREFIX . 'jet_cct_retoques';
    $idSafe = $db->real_escape_string($funcionarioId);
    $mesNumSql = max(1, min(12, (int) $mesNum));
    $yearNumSql = (int) $year;

    // Filtra por fecha de la captura del retoque; cae a cct_created si 'fecha' viene vacio.
    $sql = "SELECT COUNT(*) AS total
            FROM {$tblRet}
            WHERE `id_empleado` = '{$idSafe}'
              AND `pego_aviso` LIKE 'Si%'
              AND (
                (`fecha` IS NOT NULL
                   AND MONTH(FROM_UNIXTIME(`fecha`)) = {$mesNumSql}
                   AND YEAR(FROM_UNIXTIME(`fecha`))  = {$yearNumSql})
                OR (`fecha` IS NULL AND `cct_modified` IS NOT NULL
                    AND MONTH(`cct_modified`) = {$mesNumSql}
                    AND YEAR(`cct_modified`)  = {$yearNumSql})
              )";
    $res = $db->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_assoc();
    return (int)($row['total'] ?? 0);
  }

  private static function obtenerCantidadPrecaptacionesFuncionario(
    string $funcionarioId, int $mesNum, int $year
  ): int {
    $db = db();
    $tblPre = DB_PREFIX . 'jet_cct_precaptaciones';
    $idSafe = $db->real_escape_string($funcionarioId);
    $mesNumSql = max(1, min(12, (int) $mesNum));
    $yearNumSql = (int) $year;

    $sql = "SELECT COUNT(*) AS total
            FROM {$tblPre}
            WHERE `id_empleado` = '{$idSafe}'
              AND `fecha` IS NOT NULL
              AND MONTH(FROM_UNIXTIME(`fecha`)) = {$mesNumSql}
              AND YEAR(FROM_UNIXTIME(`fecha`))  = {$yearNumSql}";
    $res = $db->query($sql);
    if (!$res) return 0;
    $row = $res->fetch_assoc();
    return (int)($row['total'] ?? 0);
  }

  // -----------------------------------------------------------------
  //  Tasa global avisos: usa el snapshot diario de wp_jet_cct_historial_snapshot
  //  tomando la ULTIMA captura del mes y agregando todos los empleados
  //  (mismo origen que usa la pestaña Resultado compensacion - Promocion).
  //  Si no hay snapshot del mes, cae a calculo en vivo sobre
  //  wp_jet_cct_inmuebles / wp_jet_cct_retoques.
  // -----------------------------------------------------------------
  private static function obtenerTasaGlobalAvisosEmpresa(int $mesNum, int $year): float
  {
    $db = db();
    $mesNumSql = max(1, min(12, (int) $mesNum));
    $yearNumSql = (int) $year;

    $tblSnap = DB_PREFIX . 'jet_cct_historial_snapshot';
    $tblInm  = DB_PREFIX . 'jet_cct_inmuebles';
    $tblRet  = DB_PREFIX . 'jet_cct_retoques';

    // 1) Intentar con snapshot
    $check = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tblSnap) . "'");
    if ($check && $check->num_rows > 0) {
      $mesIni = sprintf('%04d-%02d-01', $yearNumSql, $mesNumSql);
      $mesFin = date('Y-m-t', strtotime($mesIni));
      $sqlSnap = "
        SELECT
          COALESCE(SUM(CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`datos_json`, '$.avisos.total_colocados')), '') AS UNSIGNED)), 0) AS total_colocados,
          COALESCE(SUM(CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`datos_json`, '$.avisos.total_deseados')),  '') AS UNSIGNED)), 0) AS total_deseados
        FROM `{$tblSnap}`
        WHERE `fecha_snapshot` = (
          SELECT MAX(`fecha_snapshot`) FROM `{$tblSnap}`
          WHERE `fecha_snapshot` BETWEEN '{$mesIni}' AND '{$mesFin}'
        )
      ";
      $res = $db->query($sqlSnap);
      if ($res) {
        $row = $res->fetch_assoc();
        $colocados = (int)($row['total_colocados'] ?? 0);
        $deseados  = (int)($row['total_deseados']  ?? 0);
        if ($deseados > 0) {
          return ($colocados / $deseados) * 100.0;
        }
      }
    }

    // 2) Fallback en vivo
    $sqlDeseados = "SELECT COUNT(*) AS total
                    FROM {$tblInm}
                    WHERE `estado` = 'Publico'
                      AND `desea_aviso` LIKE '%Si%'
                      AND `fecha_publicacion` IS NOT NULL
                      AND MONTH(FROM_UNIXTIME(`fecha_publicacion`)) = {$mesNumSql}
                      AND YEAR(FROM_UNIXTIME(`fecha_publicacion`))  = {$yearNumSql}";
    $resDeseados = $db->query($sqlDeseados);
    $deseados = (int)(($resDeseados ? $resDeseados->fetch_assoc()['total'] : 0) ?? 0);

    $sqlColocados = "SELECT COUNT(*) AS total
                     FROM {$tblRet}
                     WHERE `pego_aviso` LIKE 'Si%'
                       AND `fecha` IS NOT NULL
                       AND MONTH(FROM_UNIXTIME(`fecha`)) = {$mesNumSql}
                       AND YEAR(FROM_UNIXTIME(`fecha`))  = {$yearNumSql}";
    $resColocados = $db->query($sqlColocados);
    $colocados = (int)(($resColocados ? $resColocados->fetch_assoc()['total'] : 0) ?? 0);

    if ($deseados <= 0) return 0.0;
    return ($colocados / $deseados) * 100.0;
  }

  // -----------------------------------------------------------------
  //  Tasa global precaptaciones: el snapshot no tiene precaptaciones,
  //  se calcula en vivo = count(precaptaciones del mes) / sum(meta del mes).
  // -----------------------------------------------------------------
  private static function obtenerTasaGlobalPrecaptacionesEmpresa(int $mesNum, int $year): float
  {
    $db = db();
    $mesNumSql = max(1, min(12, (int) $mesNum));
    $yearNumSql = (int) $year;

    $tblPre  = DB_PREFIX . 'jet_cct_precaptaciones';
    $tblPpto = DB_PREFIX . 'jet_cct_presupuestos';

    $sqlEjec = "SELECT COUNT(*) AS total
                FROM {$tblPre}
                WHERE `fecha` IS NOT NULL
                  AND MONTH(FROM_UNIXTIME(`fecha`)) = {$mesNumSql}
                  AND YEAR(FROM_UNIXTIME(`fecha`))  = {$yearNumSql}";
    $resEjec = $db->query($sqlEjec);
    $ejecutado = (int)(($resEjec ? $resEjec->fetch_assoc()['total'] : 0) ?? 0);

    $sqlMeta = "SELECT COALESCE(SUM(`cantidad`), 0) AS total
                FROM {$tblPpto}
                WHERE `tipo_presupuesto` = 'Precaptaciones'
                  AND `year` = {$yearNumSql}
                  AND `month` = {$mesNumSql}";
    $resMeta = $db->query($sqlMeta);
    $meta = (float)(($resMeta ? $resMeta->fetch_assoc()['total'] : 0) ?? 0);

    if ($meta <= 0) return 0.0;
    return ($ejecutado / $meta) * 100.0;
  }

  private static function mesAbrev(int $mesNum): string
  {
    $map = [
      1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr',
      5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Ago',
      9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic',
    ];
    return $map[(int) $mesNum] ?? 'Ene';
  }
}
