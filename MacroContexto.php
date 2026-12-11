<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class MacroContexto
{
  protected static function excludedIndicatorCodes()
  {
    return [
      'PIB_NOMINAL_USD_COL',
    ];
  }

  protected static function applyIndicatorExclusions($db, $areaId)
  {
    $areaId = (int)$areaId;
    if ($areaId <= 0) return;

    $codes = self::excludedIndicatorCodes();
    if (count($codes) === 0) return;

    $table = self::indicadoresTable();
    if (!self::isTablePresent($db, $table)) return;

    $parts = [];
    foreach ($codes as $c) {
      $parts[] = "'" . $db->real_escape_string((string)$c) . "'";
    }
    if (count($parts) === 0) return;
    $in = implode(',', $parts);
    $db->query("UPDATE `{$table}` SET `activo` = 0 WHERE `area_id` = {$areaId} AND `codigo` IN ({$in})");
  }

  protected static function areasTable()
  {
    return DB_PREFIX . 'jet_cct_areas_presupuesto';
  }

  protected static function indicadoresTable()
  {
    return 'macro_indicadores';
  }

  protected static function valoresTable()
  {
    return 'macro_indicadores_valores';
  }

  protected static function isTablePresent($db, $table)
  {
    $esc = $db->real_escape_string((string)$table);
    $res = $db->query("SHOW TABLES LIKE '{$esc}'");
    return ($res instanceof mysqli_result) && $res->num_rows > 0;
  }

  protected static function columnExists($db, $table, $column)
  {
    $tbl = $db->real_escape_string((string)$table);
    $col = $db->real_escape_string((string)$column);
    $res = $db->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
    return ($res instanceof mysqli_result) && $res->num_rows > 0;
  }

  protected static function tableIdColumn($db, $table)
  {
    if (self::columnExists($db, $table, 'id')) return 'id';
    if (self::columnExists($db, $table, '_ID')) return '_ID';
    return 'id';
  }

  protected static function normalizePeriodicidad($value)
  {
    $txt = strtolower(trim((string)$value));
    if ($txt === 'trimestral' || $txt === 'anual' || $txt === 'mensual') {
      return $txt;
    }
    return 'mensual';
  }

  protected static function computePeriodoOrden($anio, $mes, $trimestre, $periodicidad)
  {
    $y = (int)$anio;
    $m = (int)$mes;
    $q = (int)$trimestre;
    $p = self::normalizePeriodicidad($periodicidad);

    if ($p === 'mensual') {
      if ($m < 1 || $m > 12) $m = 1;
      return ($y * 100) + $m;
    }
    if ($p === 'trimestral') {
      if ($q < 1 || $q > 4) $q = 1;
      return ($y * 10) + $q;
    }
    return $y;
  }

  protected static function buildPeriodoLabel($anio, $mes, $trimestre, $periodicidad)
  {
    $y = (int)$anio;
    $m = (int)$mes;
    $q = (int)$trimestre;
    $p = self::normalizePeriodicidad($periodicidad);

    if ($p === 'mensual' && $m >= 1 && $m <= 12) {
      return sprintf('%04d-%02d', $y, $m);
    }
    if ($p === 'trimestral' && $q >= 1 && $q <= 4) {
      return sprintf('%04d T%d', $y, $q);
    }
    return (string)$y;
  }

  protected static function toNullableFloat($value)
  {
    if ($value === null) return null;
    if ($value === '') return null;
    if (is_string($value)) {
      $value = trim($value);
      if ($value === '') return null;
      $value = str_replace(',', '.', $value);
    }
    if (!is_numeric($value)) return null;
    return (float)$value;
  }

  protected static function normalizeAlertTone($value)
  {
    $tone = strtolower(trim((string)$value));
    if (in_array($tone, ['success', 'warning', 'danger', 'secondary'], true)) {
      return $tone;
    }
    return 'secondary';
  }

  protected static function averageRecentValues($rowsDesc, $size = 4)
  {
    $size = (int)$size;
    if ($size <= 0) $size = 4;
    $picked = [];
    foreach ($rowsDesc as $row) {
      $value = self::toNullableFloat($row['valor'] ?? null);
      if ($value === null) continue;
      $picked[] = $value;
      if (count($picked) >= $size) break;
    }
    if (count($picked) === 0) return null;
    return array_sum($picked) / count($picked);
  }

  protected static function academicGuideByCode($indicator, $execTexts)
  {
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $periodicidad = self::normalizePeriodicidad((string)($indicator['periodicidad'] ?? 'mensual'));
    $unidad = strtolower(trim((string)($indicator['unidad'] ?? '')));
    $notas = trim((string)($indicator['notas'] ?? ''));
    $def = trim((string)($execTexts['definicion'] ?? ''));

    $guide = [
      'que_mide' => $notas !== '' ? $notas : ($def !== '' ? $def : 'Indicador macroeconomico del tablero.'),
      'regla' => '',
      'alert_text' => '',
    ];

    switch ($code) {
      case 'PIB_CONS_INMO':
        $guide['que_mide'] = 'Variacion anual trimestral del PIB combinado de construccion y actividades inmobiliarias.';
        $guide['regla'] = 'Interpreta junto con tendencia de 4 trimestres: >0 y acelerando = expansion; >0 y desacelerando = perdida de traccion; <0 = contraccion sectorial.';
        $guide['alert_text'] = 'Alerta si acumula 2 trimestres de deterioro o pasa a terreno negativo.';
        break;
      case 'PIB_TOTAL_REAL':
        $guide['que_mide'] = 'Crecimiento real anual de la economia colombiana.';
        $guide['regla'] = 'Lectura estructural anual: >3% dinamico, 1%-3% moderado, <1% debil. Cruza con empleo y tasas para estimar demanda inmobiliaria.';
        $guide['alert_text'] = 'Vigilancia si cae por debajo de 2%; alerta si entra cerca de 0 o negativo.';
        break;
      case 'PIB_NOMINAL_USD_COL':
        $guide['que_mide'] = 'Tamano anual de la economia en USD corrientes.';
        $guide['regla'] = 'Usalo para escala de mercado y comparabilidad internacional, no como señal coyuntural aislada. Evalua crecimiento de varios anos.';
        $guide['alert_text'] = 'Alerta si presenta caidas consecutivas en USD que reduzcan capacidad agregada de demanda.';
        break;
      case 'INFLACION_IPC':
      case 'INFLACION_IPC_TRIM':
        $guide['que_mide'] = 'Ritmo de crecimiento de precios al consumidor (inflacion).';
        $guide['regla'] = 'Inflacion persistente alta reduce ingreso real y capacidad de compra; desinflacion sostenida mejora accesibilidad si no deteriora empleo.';
        $guide['alert_text'] = 'Vigilancia con inflacion alta persistente; alerta cuando sube junto con tasas y desaceleracion.';
        break;
      case 'IPC_INDICE_TRIM':
        $guide['que_mide'] = 'Nivel del indice de precios (no variacion).';
        $guide['regla'] = 'Interpretar direccion y pendiente del indice; para coyuntura usa su variacion anual/trimestral.';
        $guide['alert_text'] = 'Alerta si acelera de forma abrupta frente a su propia tendencia reciente.';
        break;
      case 'TASA_BANREP':
        $guide['que_mide'] = 'Tasa de politica monetaria que influye en costo de credito y liquidez.';
        $guide['regla'] = 'Subidas prolongadas suelen enfriar demanda financiada; recortes sostenidos tienden a mejorar absorcion y cierres.';
        $guide['alert_text'] = 'Alerta si se mantiene alta por varios cortes y coincide con debilidad comercial.';
        break;
      case 'ICC_CONSUMIDOR':
        $guide['que_mide'] = 'Confianza del consumidor sobre situacion presente y expectativas.';
        $guide['regla'] = 'Confianza al alza apoya intencion de compra; caida persistente sugiere mayor cautela y ciclos de cierre mas largos.';
        $guide['alert_text'] = 'Vigilancia si cae varios cortes consecutivos.';
        break;
      case 'TASA_DESEMPLEO':
        $guide['que_mide'] = 'Porcentaje de fuerza laboral desocupada.';
        $guide['regla'] = 'Desempleo al alza reduce demanda efectiva y aumenta sensibilidad a precio/financiacion; desempleo a la baja mejora absorcion.';
        $guide['alert_text'] = 'Alerta en deterioro sostenido del mercado laboral.';
        break;
      case 'RIESGO_PAIS':
        $guide['que_mide'] = 'Spread de riesgo soberano frente a referencia de EE.UU. en puntos basicos.';
        $guide['regla'] = 'Spread alto encarece costo de capital y eleva cautela de inversion; spread bajando mejora condiciones financieras.';
        $guide['alert_text'] = 'Regla practica: <400 pb favorable, 400-700 pb vigilancia, >700 pb alerta.';
        break;
      case 'REMESAS_RECIBIDAS_COL':
      case 'REMESAS_VALOR_USD_COL':
        $guide['que_mide'] = 'Flujo de remesas hacia hogares colombianos (peso relativo o valor absoluto).';
        $guide['regla'] = 'Crecimiento sostenido de remesas suele fortalecer liquidez de hogares y soporte de demanda inmobiliaria.';
        $guide['alert_text'] = 'Vigilancia si disminuye en varios periodos seguidos.';
        break;
      case 'IED_NETA_COL':
        $guide['que_mide'] = 'Inversion extranjera directa neta como porcentaje del PIB.';
        $guide['regla'] = 'IED alta suele asociarse con mayor confianza macro y dinamica de inversion; IED debil eleva cautela de expansion.';
        $guide['alert_text'] = 'Alerta cuando cae de forma sostenida o entra en niveles historicamente bajos.';
        break;
      case 'IPVN':
        $guide['que_mide'] = 'Variacion del precio de vivienda nueva.';
        $guide['regla'] = 'Aceleracion sostenida refleja presion de precios; desaceleracion abre espacio de absorcion pero puede indicar menor dinamica de demanda.';
        $guide['alert_text'] = 'Vigilancia si desacelera con caida de licencias y ventas.';
        break;
      case 'IPVU':
        $guide['que_mide'] = 'Variacion del precio de vivienda usada.';
        $guide['regla'] = 'Compara con IPVN para detectar rotacion entre mercado nuevo y usado. Diferenciales altos pueden cambiar estrategia comercial.';
        $guide['alert_text'] = 'Alerta si presenta deterioro persistente de valoracion.';
        break;
      case 'VACANCIA':
      case 'VACANCIA_TUR_CART':
        $guide['que_mide'] = 'Porcentaje de oferta disponible sin ocupacion efectiva.';
        $guide['regla'] = 'Vacancia al alza implica menor absorcion y mayor presion en precio/plazo; vacancia a la baja mejora ocupacion y flujo.';
        $guide['alert_text'] = 'Alerta si sube varios periodos consecutivos.';
        break;
      case 'TIEMPO_PROM_ARRIENDO':
      case 'TIEMPO_PROM_VENTA':
        $guide['que_mide'] = 'Tiempo promedio de comercializacion hasta cierre.';
        $guide['regla'] = 'Dias al alza indican friccion de precio, producto o canal; dias a la baja muestran mejor ajuste comercial.';
        $guide['alert_text'] = 'Vigilancia si el tiempo supera su promedio reciente por varios cortes.';
        break;
      case 'LICENCIAS':
        $guide['que_mide'] = 'Metros cuadrados aprobados en licencias de construccion, como proxy de oferta futura.';
        $guide['regla'] = 'Mayor licenciamiento anticipa mas inventario a futuro; menor licenciamiento puede restringir oferta en siguientes periodos.';
        $guide['alert_text'] = 'Alerta si cae fuerte junto con deterioro de costos y demanda.';
        break;
      case 'COSTO_MATERIALES':
      case 'COSTO_TOTAL_EDIF_CART':
      case 'COSTO_TOTAL_EDIF_CART_LOCAL':
      case 'COSTO_CEMENTO_CART':
      case 'COSTO_ACERO_CORR_CART':
      case 'COSTO_CONCRETO_CART':
      case 'COSTO_MANO_OBRA_CART':
        $guide['que_mide'] = 'Presion de costos de construccion total o por componente clave.';
        $guide['regla'] = 'Costos en aceleracion reducen margen potencial y exigen ajuste de presupuesto/precio; desaceleracion puede abrir ventana de margen.';
        $guide['alert_text'] = 'Alerta cuando la variacion supera tendencia y no hay traslado a precio final.';
        break;
      case 'COMP_VIV_TUR_CART':
        $guide['que_mide'] = 'Indice de traccion del segmento de vivienda turistica.';
        $guide['regla'] = 'Indice al alza sugiere mejor demanda de corta estancia; caidas persistentes requieren prudencia en expansion y pricing.';
        $guide['alert_text'] = 'Vigilancia si cae varios periodos y coincide con mayor vacancia turistica.';
        break;
      case 'ACCESIBILIDAD_VIVIENDA':
        $guide['que_mide'] = 'Relacion entre ingreso de hogares y costo de acceso a vivienda.';
        $guide['regla'] = 'Mejora de accesibilidad amplifica universo de compradores; deterioro exige mayor precision en ticket, producto y financiacion.';
        $guide['alert_text'] = 'Alerta cuando empeora en tendencia y coincide con tasas altas.';
        break;
      case 'DESIGUALDAD_INGRESOS_CART':
        $guide['que_mide'] = 'Desigualdad de ingresos (Gini) para lectura estructural de demanda solvente.';
        $guide['regla'] = 'Mayor desigualdad reduce profundidad de mercado; menor desigualdad fortalece base potencial de compradores.';
        $guide['alert_text'] = 'Vigilancia cuando sube de forma persistente.';
        break;
      case 'DEFICIT_HABITACIONAL_CART':
        $guide['que_mide'] = 'Proporcion de hogares con deficit habitacional.';
        $guide['regla'] = 'Deficit alto indica necesidad estructural, pero la conversion comercial depende de ingreso, credito y localizacion.';
        $guide['alert_text'] = 'No leer aislado: cruza siempre con accesibilidad y empleo.';
        break;
      case 'SATISFACCION_VIVIENDA_CART':
        $guide['que_mide'] = 'Proxy de satisfaccion residencial.';
        $guide['regla'] = 'Caidas sostenidas pueden anticipar mayor movilidad y rotacion de demanda; mejoras apoyan permanencia.';
        $guide['alert_text'] = 'Vigilancia si cae junto con deterioro de vacancia o tiempos de cierre.';
        break;
      case 'VENTAS_VIVIENDAS_CART':
        $guide['que_mide'] = 'Proxy de ventas financiadas y dinamica comercial de vivienda.';
        $guide['regla'] = 'Aceleracion de ventas confirma traccion de mercado; desaceleracion exige revisar mezcla, ticket y estrategia de canal.';
        $guide['alert_text'] = 'Alerta si hay caidas consecutivas en un entorno de tasas altas.';
        break;
      case 'CREDITOS_HIPOTECARIOS':
      case 'CARTERA_CREDITO_HIPOTECARIO':
      case 'CRECIMIENTO_CARTERA_HIPOTECARIA':
      case 'MOROSIDAD_HIPOTECARIA':
      case 'INCREMENTO_MOROSIDAD_HIPOTECARIA':
      case 'TASA_INTERES_HIPOTECARIA':
      case 'REDUCCION_TASAS_HIPOTECARIAS':
        $guide['que_mide'] = 'Condiciones de financiamiento hipotecario: profundidad, costo y riesgo de cartera.';
        $guide['regla'] = 'Evalua en conjunto crecimiento de cartera, morosidad y tasa: credito sano acelera cierres; deterioro de riesgo frena originacion.';
        $guide['alert_text'] = 'Alerta cuando suben morosidad y tasas al mismo tiempo.';
        break;
      case 'MEDIDAS_GUB_VIVIENDA':
        $guide['que_mide'] = 'Intensidad de medidas publicas de apoyo al sector vivienda.';
        $guide['regla'] = 'Mayor impulso regulatorio/subsidios puede elevar demanda en segmentos objetivo; reduccion del impulso resta soporte exogeno.';
        $guide['alert_text'] = 'Vigilancia en cambios normativos o retiro de incentivos.';
        break;
      case 'HERRAMIENTAS_MACRO':
        $guide['que_mide'] = 'Panel operativo para convertir lectura macro en decisiones y tareas accionables.';
        $guide['regla'] = 'No se interpreta como serie economica; se usa para priorizar acciones segun riesgo y tendencia de indicadores base.';
        $guide['alert_text'] = 'Requiere actualizacion periodica de supuestos y seguimiento de cumplimiento.';
        break;
      default:
        $guide['regla'] = 'Interpreta direccion, magnitud y persistencia del cambio; valida contra su tendencia y no con un unico dato.';
        if (str_contains($unidad, '%')) {
          $guide['regla'] .= ' En porcentajes, cada punto equivale a 1 punto porcentual.';
        } elseif (str_contains($unidad, 'indice')) {
          $guide['regla'] .= ' En indices, prioriza trayectoria y cambios relativos.';
        }
        if ($periodicidad === 'mensual') {
          $guide['regla'] .= ' En serie mensual, confirma direccion con al menos 3 cortes.';
        } elseif ($periodicidad === 'trimestral') {
          $guide['regla'] .= ' En serie trimestral, compara contra el mismo trimestre del ano previo.';
        } else {
          $guide['regla'] .= ' En serie anual, privilegia lectura estructural.';
        }
        $guide['alert_text'] = 'Vigilancia si el dato se aparta de su promedio reciente de forma persistente.';
        break;
    }

    return $guide;
  }

  protected static function buildAcademicPayload($indicator, $rowsDesc)
  {
    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $name = trim((string)($indicator['nombre'] ?? ''));
    $periodicidad = self::normalizePeriodicidad((string)($indicator['periodicidad'] ?? 'mensual'));
    $unidad = trim((string)($indicator['unidad'] ?? ''));

    $latest = null;
    $prev = null;
    foreach ($rowsDesc as $row) {
      $value = self::toNullableFloat($row['valor'] ?? null);
      if ($value === null) continue;
      if ($latest === null) {
        $latest = $value;
      } elseif ($prev === null) {
        $prev = $value;
        break;
      }
    }
    $delta = ($latest !== null && $prev !== null) ? ($latest - $prev) : null;
    $avgRecent = self::averageRecentValues($rowsDesc, 4);

    $execTexts = [
      'definicion' => $name !== '' ? $name : 'Indicador macroeconomico.',
      'incidencia' => 'Este indicador afecta expectativas, costo de capital y velocidad de absorcion del mercado inmobiliario.',
    ];
    $academic = [
      'que_mide' => 'Mide el comportamiento de la variable en su serie oficial y permite compararla contra su propio historial.',
      'lectura' => 'Sin dato cargado aun para lectura academica.',
      'regla' => 'Regla practica: interpreta el ultimo dato junto con el cambio reciente y la tendencia, no de forma aislada.',
      'alert_tone' => 'secondary',
      'alert_title' => 'Vigilancia',
      'alert_text' => '',
    ];

    try {
      self::loadLegacySyncLib();

      if (function_exists('indicatorExecutiveTexts')) {
        $tmpExec = indicatorExecutiveTexts($code, $name);
        if (is_array($tmpExec)) {
          if (isset($tmpExec['definicion'])) $execTexts['definicion'] = (string)$tmpExec['definicion'];
          if (isset($tmpExec['incidencia'])) $execTexts['incidencia'] = (string)$tmpExec['incidencia'];
        }
      }

      if (function_exists('indicatorAcademicExecutiveSummary')) {
        $tmpAcademic = indicatorAcademicExecutiveSummary(
          $code,
          $periodicidad,
          $unidad,
          $latest,
          $delta,
          $avgRecent
        );
        if (is_array($tmpAcademic)) {
          foreach (['que_mide', 'lectura', 'regla', 'alert_tone', 'alert_title', 'alert_text'] as $key) {
            if (array_key_exists($key, $tmpAcademic)) {
              $academic[$key] = (string)$tmpAcademic[$key];
            }
          }
        }
      }
    } catch (Throwable $e) {
      // Fallback silencioso para no bloquear modulo por falla en helper academico.
    }

    $guide = self::academicGuideByCode($indicator, $execTexts);
    $queMideGeneric = stripos((string)$academic['que_mide'], 'Mide el comportamiento de la variable en su serie oficial') !== false;
    if ($queMideGeneric || trim((string)$academic['que_mide']) === '') {
      $academic['que_mide'] = (string)($guide['que_mide'] ?? $academic['que_mide']);
    }
    $reglaGeneric = stripos((string)$academic['regla'], 'interpreta el ultimo dato junto con el cambio reciente y la tendencia') !== false;
    if ($reglaGeneric || trim((string)$academic['regla']) === '') {
      $academic['regla'] = (string)($guide['regla'] ?? $academic['regla']);
    }
    $alertGeneric = trim((string)($academic['alert_text'] ?? '')) === '' || stripos((string)$academic['alert_text'], 'Revisar junto con tendencia y contexto de mercado') !== false;
    if ($alertGeneric && trim((string)($guide['alert_text'] ?? '')) !== '') {
      $academic['alert_text'] = (string)$guide['alert_text'];
    }

    $customDef = trim((string)($indicator['definicion_ejecutiva'] ?? ''));
    if ($customDef !== '') $execTexts['definicion'] = $customDef;

    $customInc = trim((string)($indicator['incidencia_inmobiliaria'] ?? ''));
    if ($customInc !== '') $execTexts['incidencia'] = $customInc;

    $customQueMide = trim((string)($indicator['academico_que_mide'] ?? ''));
    if ($customQueMide !== '') $academic['que_mide'] = $customQueMide;

    $customRegla = trim((string)($indicator['academico_regla_practica'] ?? ''));
    if ($customRegla !== '') $academic['regla'] = $customRegla;

    $customAlertTitle = trim((string)($indicator['academico_alerta_titulo'] ?? ''));
    if ($customAlertTitle !== '') $academic['alert_title'] = $customAlertTitle;

    $customAlertTone = trim((string)($indicator['academico_alerta_tono'] ?? ''));
    if ($customAlertTone !== '') $academic['alert_tone'] = self::normalizeAlertTone($customAlertTone);

    $customAlertText = trim((string)($indicator['academico_alerta_texto'] ?? ''));
    if ($customAlertText !== '') $academic['alert_text'] = $customAlertText;

    return [
      'exec_texts' => $execTexts,
      'academic' => $academic,
      'stats' => [
        'latest_value' => $latest,
        'previous_value' => $prev,
        'change_recent' => $delta,
        'average_recent' => $avgRecent,
      ],
    ];
  }

  protected static function ensureSchema($db)
  {
    $tableIndicadores = self::indicadoresTable();
    $tableValores = self::valoresTable();
    $hasIndicadores = self::isTablePresent($db, $tableIndicadores);
    $hasValores = self::isTablePresent($db, $tableValores);

    $sqlIndicadores = "
      CREATE TABLE IF NOT EXISTS `{$tableIndicadores}` (
        `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        `area_id` BIGINT(20) UNSIGNED NOT NULL,
        `codigo` VARCHAR(64) NOT NULL,
        `nombre` VARCHAR(180) NOT NULL,
        `categoria` VARCHAR(120) NOT NULL DEFAULT 'Macroeconomia',
        `periodicidad` ENUM('mensual','trimestral','anual') NOT NULL DEFAULT 'mensual',
        `unidad` VARCHAR(60) NULL,
        `fuente_nombre` VARCHAR(200) NULL,
        `fuente_url` VARCHAR(500) NULL,
        `fuente_tipo` ENUM('manual','json','regex','dane_pib_xlsx','dane_ipvn_xlsx','dane_elic_xlsx','dane_icoced_xlsx','dane_fivi_mun_xlsx','fred_csv','banrep_dataserie') NOT NULL DEFAULT 'manual',
        `json_rows_path` VARCHAR(200) NULL,
        `json_value_path` VARCHAR(200) NULL,
        `json_date_path` VARCHAR(200) NULL,
        `regex_valor` VARCHAR(200) NULL,
        `regex_fecha` VARCHAR(200) NULL,
        `notas` TEXT NULL,
        `definicion_ejecutiva` TEXT NULL,
        `incidencia_inmobiliaria` TEXT NULL,
        `academico_que_mide` TEXT NULL,
        `academico_regla_practica` TEXT NULL,
        `academico_alerta_titulo` VARCHAR(120) NULL,
        `academico_alerta_tono` VARCHAR(20) NULL,
        `academico_alerta_texto` TEXT NULL,
        `orden_vis` INT NOT NULL DEFAULT 0,
        `activo` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_macro_indicator_area_code` (`area_id`,`codigo`),
        KEY `idx_macro_indicator_area` (`area_id`,`categoria`,`orden_vis`),
        KEY `idx_macro_indicator_active` (`area_id`,`activo`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";

    $sqlValores = "
      CREATE TABLE IF NOT EXISTS `{$tableValores}` (
        `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        `indicador_id` BIGINT(20) UNSIGNED NOT NULL,
        `periodo_anio` SMALLINT NOT NULL,
        `periodo_mes` TINYINT NOT NULL DEFAULT 0,
        `periodo_trimestre` TINYINT NOT NULL DEFAULT 0,
        `periodo_orden` INT NOT NULL DEFAULT 0,
        `valor` DECIMAL(20,6) NOT NULL DEFAULT 0,
        `fecha_referencia` DATE NULL,
        `fuente_url` VARCHAR(500) NULL,
        `fuente_detalle` VARCHAR(200) NULL,
        `observaciones` VARCHAR(300) NULL,
        `observado_en` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_macro_period` (`indicador_id`,`periodo_anio`,`periodo_mes`,`periodo_trimestre`),
        KEY `idx_macro_valor_order` (`indicador_id`,`periodo_orden`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";

    if (!$hasIndicadores) {
      if (!$db->query($sqlIndicadores)) {
        json([
          'error' => true,
          'message' => 'No fue posible crear tabla macro_indicadores',
          'detail' => $db->error,
        ], 500);
      }
    }

    if (!$hasValores) {
      if (!$db->query($sqlValores)) {
        json([
          'error' => true,
          'message' => 'No fue posible crear tabla macro_indicadores_valores',
          'detail' => $db->error,
        ], 500);
      }
    }

    // Compatibilidad con despliegues previos que crearon tablas con _ID.
    try {
      if (self::columnExists($db, $tableIndicadores, '_ID') && !self::columnExists($db, $tableIndicadores, 'id')) {
        $db->query("ALTER TABLE `{$tableIndicadores}` CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT");
      }
    } catch (Throwable $e) {
      // No bloquear por falta de permisos ALTER.
    }

    try {
      if (self::columnExists($db, $tableValores, '_ID') && !self::columnExists($db, $tableValores, 'id')) {
        $db->query("ALTER TABLE `{$tableValores}` CHANGE COLUMN `_ID` `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT");
      }
    } catch (Throwable $e) {
      // No bloquear por falta de permisos ALTER.
    }

    $academicColumns = [
      'definicion_ejecutiva' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `definicion_ejecutiva` TEXT NULL AFTER `notas`",
      'incidencia_inmobiliaria' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `incidencia_inmobiliaria` TEXT NULL AFTER `definicion_ejecutiva`",
      'academico_que_mide' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `academico_que_mide` TEXT NULL AFTER `incidencia_inmobiliaria`",
      'academico_regla_practica' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `academico_regla_practica` TEXT NULL AFTER `academico_que_mide`",
      'academico_alerta_titulo' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `academico_alerta_titulo` VARCHAR(120) NULL AFTER `academico_regla_practica`",
      'academico_alerta_tono' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `academico_alerta_tono` VARCHAR(20) NULL AFTER `academico_alerta_titulo`",
      'academico_alerta_texto' => "ALTER TABLE `{$tableIndicadores}` ADD COLUMN `academico_alerta_texto` TEXT NULL AFTER `academico_alerta_tono`",
    ];
    foreach ($academicColumns as $col => $alterSql) {
      if (!self::columnExists($db, $tableIndicadores, $col)) {
        if (!$db->query($alterSql)) {
          json([
            'error' => true,
            'message' => "No fue posible crear columna {$col} en macro_indicadores.",
            'detail' => $db->error,
          ], 500);
        }
      }
    }
  }

  protected static function resolveAreaEconomicaId($db, $allowCreate = false)
  {
    $areasTable = self::areasTable();
    if (!self::isTablePresent($db, $areasTable)) {
      return 0;
    }

    $requestedAreaId = (int)param('area_id', 0);
    if ($requestedAreaId > 0) {
      $sqlById = "SELECT `_ID` FROM `{$areasTable}` WHERE `_ID` = {$requestedAreaId} LIMIT 1";
      $resById = $db->query($sqlById);
      if ($resById instanceof mysqli_result && ($rowById = $resById->fetch_assoc())) {
        return (int)$rowById['_ID'];
      }
    }

    $areaNombre = trim((string)clean_text(param('area_nombre', 'Gestion Economica')));
    if ($areaNombre === '') {
      $areaNombre = 'Gestion Economica';
    }
    $escName = $db->real_escape_string($areaNombre);
    $sqlExact = "SELECT `_ID` FROM `{$areasTable}`
                 WHERE LOWER(TRIM(nombre_area)) = LOWER(TRIM('{$escName}'))
                 LIMIT 1";
    $resExact = $db->query($sqlExact);
    if ($resExact instanceof mysqli_result && ($rowExact = $resExact->fetch_assoc())) {
      return (int)$rowExact['_ID'];
    }

    $sqlLike = "SELECT `_ID` FROM `{$areasTable}`
                WHERE LOWER(nombre_area) LIKE '%econom%'
                ORDER BY `_ID` ASC
                LIMIT 1";
    $resLike = $db->query($sqlLike);
    if ($resLike instanceof mysqli_result && ($rowLike = $resLike->fetch_assoc())) {
      return (int)$rowLike['_ID'];
    }

    if ($allowCreate) {
      $escCreate = $db->real_escape_string($areaNombre);
      $sqlCreate = "INSERT INTO `{$areasTable}` (`nombre_area`) VALUES ('{$escCreate}')";
      if ($db->query($sqlCreate)) {
        return (int)$db->insert_id;
      }
    }

    return 0;
  }

  protected static function getSeedRows()
  {
    return [
      ['PIB_CONS_INMO', 'PIB sector construccion e inmobiliario (variacion anual combinada)', '1. Indicadores Economicos', 'trimestral', '% YoY', 'DANE - Cuentas nacionales trimestrales', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/cuentas-nacionales/cuentas-nacionales-trimestrales', 'dane_pib_xlsx', '', '', '', '', '', 'Mide el pulso conjunto de construccion e inmobiliarias frente al mismo trimestre del ano anterior.', 10],
      ['PIB_TOTAL_REAL', 'PIB real variacion anual (complementario)', '1. Indicadores Economicos', 'anual', '%', 'Banco Mundial (complementario)', 'https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.KD.ZG?format=json&per_page=70', 'json', '1', 'value', 'date', '', '', 'Crecimiento anual del PIB real del pais, para contraste macro con el PIB sectorial.', 20],
      ['PIB_NOMINAL_USD_COL', 'PIB nominal Colombia (valor absoluto)', '1. Indicadores Economicos', 'anual', 'USD corrientes', 'Banco Mundial - PIB nominal (USD corrientes)', 'https://api.worldbank.org/v2/country/COL/indicator/NY.GDP.MKTP.CD?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Tamano absoluto anual del PIB de Colombia en USD corrientes.', 21],
      ['INFLACION_IPC_TRIM', 'IPC (variacion anual trimestral)', '1. Indicadores Economicos', 'trimestral', '% YoY', 'FRED/OECD - CPI Colombia (trimestral)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01GYQ', 'fred_csv', '', '', '', '', '', 'Indicador unificado de IPC para lectura coyuntural.', 30],
      ['IPC_INDICE_TRIM', 'IPC nivel (indice trimestral)', '1. Indicadores Economicos', 'trimestral', 'Indice 2015=100', 'FRED/OECD - CPI Colombia (indice trimestral)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCPALTT01IXOBQ', 'fred_csv', '', '', '', '', '', 'Nivel del indice de precios al consumidor.', 31],
      ['INFLACION_IPC', 'Inflacion anual (IPC) - complemento', '1. Indicadores Economicos', 'anual', '%', 'Banco Mundial (proxy configurable)', 'https://api.worldbank.org/v2/country/COL/indicator/FP.CPI.TOTL.ZG?format=json&per_page=70', 'json', '1', 'value', 'date', '', '', 'Inflacion anual de referencia para contexto de precios.', 32],
      ['TASA_BANREP', 'Tasa de politica monetaria (BanRep)', '1. Indicadores Economicos', 'mensual', '% EA', 'Banco de la Republica - DataSerie oficial', 'https://totoro.banrep.gov.co/estadisticas-economicas/', 'banrep_dataserie', 'maincontent:datacatalogopadre:34:datacatalogohijo:120:indicadorId', '59-1', 'change_points', '', '', 'Serie de decisiones de tasa de intervencion.', 40],
      ['ICC_CONSUMIDOR', 'Indice de confianza del consumidor', '1. Indicadores Economicos', 'mensual', 'Indice', 'FRED/OECD - Consumer Confidence Index (Colombia)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLCSCICP02STSAM', 'fred_csv', '', '', '', '', '', 'Percepcion de los hogares sobre situacion economica.', 50],
      ['TASA_DESEMPLEO', 'Tasa de desempleo', '1. Indicadores Economicos', 'mensual', '%', 'FRED/OECD - Unemployment Rate (Colombia)', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLLRHUTTTTSTSAM', 'fred_csv', '', '', '', '', '', 'Porcentaje de fuerza laboral desocupada.', 60],
      ['RIESGO_PAIS', 'Riesgo pais (spread COL-US 10Y, proxy)', '1. Indicadores Economicos', 'mensual', 'pb', 'FRED/OECD - Spread soberano Colombia vs USA 10Y', 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=COLIRLTLT01STM', 'fred_csv', 'COLIRLTLT01STM', 'IRLTLT01USM156N', 'spread_country_us_pb', '', '', 'Proxy tecnico de riesgo pais.', 70],
      ['REMESAS_RECIBIDAS_COL', 'Remesas recibidas en Colombia (% PIB)', '1. Indicadores Economicos', 'anual', '% PIB', 'Banco Mundial - Remesas recibidas (% del PIB)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.DT.GD.ZS?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Peso de remesas sobre el PIB.', 80],
      ['REMESAS_VALOR_USD_COL', 'Remesas recibidas en Colombia (valor absoluto)', '1. Indicadores Economicos', 'anual', 'USD corrientes', 'Banco Mundial - Remesas recibidas (USD corrientes)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.TRF.PWKR.CD.DT?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Valor absoluto anual de remesas recibidas.', 81],
      ['IED_NETA_COL', 'Inversion extranjera directa neta (Colombia)', '1. Indicadores Economicos', 'anual', '% PIB', 'Banco Mundial - IED neta (% del PIB)', 'https://api.worldbank.org/v2/country/COL/indicator/BX.KLT.DINV.WD.GD.ZS?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Flujo neto de inversion extranjera directa.', 90],
      ['IPVN', 'Indice de precios de vivienda nueva (IPVN)', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '% trimestral', 'DANE - IPVN', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-precios-de-vivienda-nueva-ipvn/indice-de-precios-de-vivienda-nueva', 'dane_ipvn_xlsx', '', '', '', '', '', 'Variacion trimestral del IPVN total.', 210],
      ['IPVU', 'Indice de precios de vivienda usada (IPVU)', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '% trimestral', 'Banco de la Republica - IPVU', 'https://totoro.banrep.gov.co/estadisticas-economicas/', 'banrep_dataserie', 'maincontent:datacatalogopadre:14:datacatalogohijo:1:indicadorId', '56-12', 'quarterly_qoq_pct', '', '', 'Variacion trimestral del IPVU.', 220],
      ['VACANCIA', 'Tasa de vacancia', '2. Indicadores del Mercado Inmobiliario', 'trimestral', '%', 'Fuente interna / mercado', '', 'manual', '', '', '', '', '', 'Tasa de vacancia inmobiliaria.', 240],
      ['TIEMPO_PROM_ARRIENDO', 'Tiempo promedio de arriendo', '2. Indicadores del Mercado Inmobiliario', 'mensual', 'dias', 'Fuente interna + benchmark', '', 'manual', '', '', '', '', '', 'Dias promedio desde publicacion hasta contrato.', 243],
      ['TIEMPO_PROM_VENTA', 'Tiempo promedio de venta', '2. Indicadores del Mercado Inmobiliario', 'mensual', 'dias', 'Fuente interna + benchmark', '', 'manual', '', '', '', '', '', 'Dias promedio desde publicacion hasta cierre.', 244],
      ['LICENCIAS', 'Licencias de construccion (ELIC nacional + Cartagena)', '3. Indicadores del Mercado de la Construccion', 'mensual', 'm2', 'DANE - ELIC', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/licencias-de-construccion', 'manual', '', '', '', '', '', 'Serie mensual de licencias de construccion.', 310],
      ['COSTO_MATERIALES', 'Costo de materiales de construccion (capa Cartagena)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual de materiales para Cartagena.', 320],
      ['COSTO_TOTAL_EDIF_CART', 'Costo integral de edificacion', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Indicador integral de costos de edificacion.', 330],
      ['COSTO_TOTAL_EDIF_CART_LOCAL', 'Costo total de edificacion (Cartagena, capa local)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Serie local de costo total para Cartagena.', 331],
      ['COSTO_CEMENTO_CART', 'Costo de cemento (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual de costo de cemento.', 340],
      ['COSTO_ACERO_CORR_CART', 'Costo de acero corrugado (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual de costo de acero corrugado.', 350],
      ['COSTO_CONCRETO_CART', 'Costo de concreto comun (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual de costo de concreto.', 360],
      ['COSTO_MANO_OBRA_CART', 'Costo de mano de obra (Cartagena, variacion anual)', '3. Indicadores del Mercado de la Construccion', 'mensual', '% YoY', 'DANE - ICOCED', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/construccion/indice-de-costos-de-la-construccion-de-edificaciones-icoced/historicos-indice-de-costos-de-la-construccion-de-edificaciones-icoced', 'manual', '', '', '', '', '', 'Variacion anual de mano de obra en Cartagena.', 370],
      ['VACANCIA_TUR_CART', 'Tasa de vacancia turistica (Cartagena)', '4. Indicadores del Mercado de Estancias Cortas', 'mensual', '%', 'Observatorio Turismo Cartagena', 'https://d.cartagena.nadiaplatform.com/api/v1/chart/77/data/', 'json', 'result.0.data', 'Numero', 'fecha', '', '', 'Vacancia turistica estimada en Cartagena.', 410],
      ['COMP_VIV_TUR_CART', 'Comportamiento de vivienda turistica (indice base 100)', '4. Indicadores del Mercado de Estancias Cortas', 'mensual', 'Indice base 100', 'Observatorio Turismo Cartagena', 'https://d.cartagena.nadiaplatform.com/api/v1/chart/58/data/', 'json', 'result.0.data', 'Numero', 'fecha', '', '', 'Indice de demanda turistica en Cartagena.', 420],
      ['ACCESIBILIDAD_VIVIENDA', 'Indice de accesibilidad a la vivienda', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'Indice', 'Banco de la Republica / DANE', 'https://www.banrep.gov.co/es/estadisticas', 'manual', '', '', '', '', '', 'Relacion entre ingreso de hogares y costo de vivienda.', 510],
      ['DESIGUALDAD_INGRESOS_CART', 'Desigualdad de ingresos (indicador Gini nacional)', '5. Indicadores Financieros y de Accesibilidad', 'anual', 'Indice (0-100)', 'Banco Mundial - Gini nacional', 'https://api.worldbank.org/v2/country/COL/indicator/SI.POV.GINI?format=json&per_page=90', 'json', '1', 'value', 'date', '', '', 'Desigualdad de ingresos a nivel nacional.', 511],
      ['DEFICIT_HABITACIONAL_CART', 'Deficit habitacional', '5. Indicadores Financieros y de Accesibilidad', 'anual', '% hogares', 'DANE - ECV (Cuadro 10)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv', 'manual', '', '', '', '', '', 'Deficit habitacional nacional.', 512],
      ['SATISFACCION_VIVIENDA_CART', 'Satisfaccion con la vivienda', '5. Indicadores Financieros y de Accesibilidad', 'anual', '% hogares', 'DANE - ECV (Cuadro 34)', 'https://www.dane.gov.co/index.php/estadisticas-por-tema/pobreza-y-condiciones-de-vida/encuesta-nacional-de-calidad-de-vida-ecv', 'manual', '', '', '', '', '', 'Proxy de satisfaccion residencial.', 513],
      ['VENTAS_VIVIENDAS_CART', 'Ventas de viviendas (indicador nacional + benchmark territorial)', '5. Indicadores Financieros y de Accesibilidad', 'anual', 'Viviendas', 'DANE - FIVI', 'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda', 'manual', '', '', '', '', '', 'Proxy anual de ventas con FIVI.', 514],
      ['CREDITOS_HIPOTECARIOS', 'Comportamiento de creditos hipotecarios', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'COP corrientes', 'DANE - FIVI', 'https://www.dane.gov.co/index.php/estadisticas-por-tema-2/construccion/financiacion-de-vivienda/financiacion-de-vivienda', 'manual', '', '', '', '', '', 'Panel de creditos hipotecarios.', 520],
      ['CARTERA_CREDITO_HIPOTECARIO', 'Cartera de credito hipotecario', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'COP corrientes', 'Superfinanciera / BanRep', 'https://www.superfinanciera.gov.co/', 'manual', '', '', '', '', '', 'Saldo vigente de cartera hipotecaria.', 521],
      ['CRECIMIENTO_CARTERA_HIPOTECARIA', 'Crecimiento de la cartera hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '% YoY', 'Derivado de cartera hipotecaria', '', 'manual', '', '', '', '', '', 'Variacion anual de cartera hipotecaria.', 522],
      ['MOROSIDAD_HIPOTECARIA', 'Tasa de morosidad hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '%', 'Superfinanciera', 'https://www.superfinanciera.gov.co/', 'manual', '', '', '', '', '', 'Porcentaje de cartera hipotecaria vencida.', 523],
      ['INCREMENTO_MOROSIDAD_HIPOTECARIA', 'Incremento en la morosidad hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'pp', 'Derivado de tasa de morosidad', '', 'manual', '', '', '', '', '', 'Cambio mensual de morosidad en puntos porcentuales.', 524],
      ['TASA_INTERES_HIPOTECARIA', 'Tasa de interes hipotecaria', '5. Indicadores Financieros y de Accesibilidad', 'mensual', '% EA', 'BanRep / Superfinanciera', 'https://www.banrep.gov.co/es/estadisticas', 'manual', '', '', '', '', '', 'Costo financiero de credito de vivienda.', 525],
      ['REDUCCION_TASAS_HIPOTECARIAS', 'Reduccion de tasas hipotecarias', '5. Indicadores Financieros y de Accesibilidad', 'mensual', 'pp', 'Derivado de tasa de interes hipotecaria', '', 'manual', '', '', '', '', '', 'Magnitud del recorte de tasas.', 526],
      ['MEDIDAS_GUB_VIVIENDA', 'Medidas gubernamentales de impulso a vivienda', '5. Indicadores Financieros y de Accesibilidad', 'trimestral', 'Indice (0-100)', 'MinVivienda / CONPES', 'https://www.minvivienda.gov.co/', 'manual', '', '', '', '', '', 'Indice interno de impulso gubernamental.', 527],
      ['HERRAMIENTAS_MACRO', 'Herramientas de decision (accion, riesgo y tareas)', '6. Herramientas', 'anual', 'Panel', 'Sistema SKC', '', 'manual', '', '', '', '', '', 'Centro operativo para traducir lectura macro en accion.', 610],
    ];
  }

  protected static function seedIndicadores($db, $areaId)
  {
    $table = self::indicadoresTable();
    $rows = self::getSeedRows();

    $sql = "INSERT INTO `{$table}`
      (`area_id`,`codigo`,`nombre`,`categoria`,`periodicidad`,`unidad`,`fuente_nombre`,`fuente_url`,`fuente_tipo`,`json_rows_path`,`json_value_path`,`json_date_path`,`regex_valor`,`regex_fecha`,`notas`,`orden_vis`,`activo`)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, ?,1)
      ON DUPLICATE KEY UPDATE
        `nombre` = VALUES(`nombre`),
        `categoria` = VALUES(`categoria`),
        `periodicidad` = VALUES(`periodicidad`),
        `unidad` = VALUES(`unidad`),
        `fuente_nombre` = VALUES(`fuente_nombre`),
        `fuente_url` = VALUES(`fuente_url`),
        `fuente_tipo` = VALUES(`fuente_tipo`),
        `json_rows_path` = VALUES(`json_rows_path`),
        `json_value_path` = VALUES(`json_value_path`),
        `json_date_path` = VALUES(`json_date_path`),
        `regex_valor` = VALUES(`regex_valor`),
        `regex_fecha` = VALUES(`regex_fecha`),
        `notas` = VALUES(`notas`),
        `orden_vis` = VALUES(`orden_vis`),
        `activo` = 1";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
      json([
        'error' => true,
        'message' => 'No fue posible preparar seed de indicadores',
        'detail' => $db->error,
      ], 500);
    }

    $inserted = 0;
    $updated = 0;
    $unchanged = 0;

    foreach ($rows as $r) {
      $codigo = (string)$r[0];
      $nombre = (string)$r[1];
      $categoria = (string)$r[2];
      $periodicidad = self::normalizePeriodicidad($r[3]);
      $unidad = (string)$r[4];
      $fuenteNombre = (string)$r[5];
      $fuenteUrl = (string)$r[6];
      $fuenteTipo = (string)$r[7];
      $jsonRows = (string)$r[8];
      $jsonValue = (string)$r[9];
      $jsonDate = (string)$r[10];
      $regexValor = (string)$r[11];
      $regexFecha = (string)$r[12];
      $notas = (string)$r[13];
      $orden = (int)$r[14];

      $stmt->bind_param(
        'issssssssssssssi',
        $areaId,
        $codigo,
        $nombre,
        $categoria,
        $periodicidad,
        $unidad,
        $fuenteNombre,
        $fuenteUrl,
        $fuenteTipo,
        $jsonRows,
        $jsonValue,
        $jsonDate,
        $regexValor,
        $regexFecha,
        $notas,
        $orden
      );

      if (!$stmt->execute()) {
        continue;
      }

      $aff = (int)$stmt->affected_rows;
      if ($aff === 1) $inserted++;
      elseif ($aff === 2) $updated++;
      else $unchanged++;
    }

    $stmt->close();
    self::applyIndicatorExclusions($db, $areaId);

    return [
      'inserted' => $inserted,
      'updated' => $updated,
      'unchanged' => $unchanged,
      'total' => count($rows),
    ];
  }

  public static function schemaStatus()
  {
    $db = db();
    $tableIndicadores = self::indicadoresTable();
    $tableValores = self::valoresTable();

    $hasIndicadores = self::isTablePresent($db, $tableIndicadores);
    $hasValores = self::isTablePresent($db, $tableValores);
    $needsSetup = !($hasIndicadores && $hasValores);

    $areaId = self::resolveAreaEconomicaId($db, false);
    $areaNombre = null;
    if ($areaId > 0) {
      $areasTable = self::areasTable();
      $sqlArea = "SELECT `nombre_area` FROM `{$areasTable}` WHERE `_ID` = {$areaId} LIMIT 1";
      $resArea = $db->query($sqlArea);
      if ($resArea instanceof mysqli_result && ($rowArea = $resArea->fetch_assoc())) {
        $areaNombre = (string)($rowArea['nombre_area'] ?? '');
      }
    }

    $indicadoresCount = 0;
    if (!$needsSetup && $areaId > 0) {
      $sqlCount = "SELECT COUNT(*) AS c FROM `{$tableIndicadores}` WHERE `area_id` = {$areaId}";
      $resCount = $db->query($sqlCount);
      if ($resCount instanceof mysqli_result && ($rowCount = $resCount->fetch_assoc())) {
        $indicadoresCount = (int)($rowCount['c'] ?? 0);
      }
    }

    json([
      'success' => true,
      'schema' => [
        'indicadores_table' => $tableIndicadores,
        'valores_table' => $tableValores,
        'has_indicadores_table' => $hasIndicadores,
        'has_valores_table' => $hasValores,
        'needs_setup' => $needsSetup,
      ],
      'area' => [
        'id' => $areaId > 0 ? $areaId : null,
        'nombre' => $areaNombre,
      ],
      'indicadores_count' => $indicadoresCount,
    ]);
  }

  public static function schemaSetup()
  {
    $db = db();
    self::ensureSchema($db);

    $areaId = self::resolveAreaEconomicaId($db, true);
    if ($areaId <= 0) {
      json([
        'error' => true,
        'message' => 'No se pudo resolver o crear el area Gestion Economica.',
      ], 400);
    }

    // Usa la semilla real del modulo legado para conservar la misma configuracion de cartera.
    $seed = self::runLegacySeed($db, $areaId);
    json([
      'success' => true,
      'message' => 'Modulo macro inicializado correctamente.',
      'area_id' => $areaId,
      'seed' => $seed,
    ]);
  }

  public static function seed()
  {
    $db = db();
    self::ensureSchema($db);

    $areaId = self::resolveAreaEconomicaId($db, true);
    if ($areaId <= 0) {
      json([
        'error' => true,
        'message' => 'No se pudo resolver area para seed macro.',
      ], 400);
    }

    $seed = self::runLegacySeed($db, $areaId);
    json([
      'success' => true,
      'area_id' => $areaId,
      'seed' => $seed,
    ]);
  }

  public static function listarIndicadores()
  {
    $db = db();
    self::ensureSchema($db);
    if (!self::isTablePresent($db, self::indicadoresTable())) {
      json([
        'success' => true,
        'indicadores' => [],
        'message' => 'Tablas macro no creadas. Ejecuta setup.',
        'needs_setup' => true,
      ]);
    }

    $areaId = self::resolveAreaEconomicaId($db, false);
    if ($areaId <= 0) {
      json([
        'error' => true,
        'message' => 'No se encontro area economica. Crea el area o envia area_id.',
      ], 400);
    }
    self::applyIndicatorExclusions($db, $areaId);

    $includeInactive = (int)param('include_inactive', 0) === 1;
    $tableIndicadores = self::indicadoresTable();
    $tableValores = self::valoresTable();
    $idColI = self::tableIdColumn($db, $tableIndicadores);
    $idColV = self::tableIdColumn($db, $tableValores);
    $updatedColV = self::columnExists($db, $tableValores, 'updated_at')
      ? 'updated_at'
      : (self::columnExists($db, $tableValores, 'created_at') ? 'created_at' : $idColV);
    $whereActive = $includeInactive ? '' : ' AND i.activo = 1 ';
    $excludedWhere = '';
    $excludedCodes = self::excludedIndicatorCodes();
    if (count($excludedCodes) > 0) {
      $parts = [];
      foreach ($excludedCodes as $c) {
        $parts[] = "'" . $db->real_escape_string((string)$c) . "'";
      }
      if (count($parts) > 0) {
        $excludedWhere = ' AND i.codigo NOT IN (' . implode(',', $parts) . ') ';
      }
    }

    $latestJoin = '';
    if (self::isTablePresent($db, $tableValores)) {
      $latestJoin = "
        LEFT JOIN `{$tableValores}` v
          ON v.`{$idColV}` = (
            SELECT vx.`{$idColV}`
            FROM `{$tableValores}` vx
            WHERE vx.indicador_id = i.`{$idColI}`
            ORDER BY vx.periodo_orden DESC, vx.`{$idColV}` DESC
            LIMIT 1
          )";
    }

    $sql = "
      SELECT
        i.*,
        i.`{$idColI}` AS id,
        v.valor AS ultimo_valor,
        v.periodo_anio AS ultimo_anio,
        v.periodo_mes AS ultimo_mes,
        v.periodo_trimestre AS ultimo_trimestre,
        v.`{$updatedColV}` AS ultimo_update
      FROM `{$tableIndicadores}` i
      {$latestJoin}
      WHERE i.area_id = {$areaId}
      {$whereActive}
      {$excludedWhere}
      ORDER BY i.categoria ASC, i.orden_vis ASC, i.nombre ASC
    ";
    $res = $db->query($sql);
    if (!$res) {
      json([
        'error' => true,
        'message' => 'No fue posible consultar indicadores macro.',
        'detail' => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);
    foreach ($rows as &$row) {
      $periodicidad = self::normalizePeriodicidad((string)($row['periodicidad'] ?? 'mensual'));
      $row['periodo_label'] = self::buildPeriodoLabel(
        (int)($row['ultimo_anio'] ?? 0),
        (int)($row['ultimo_mes'] ?? 0),
        (int)($row['ultimo_trimestre'] ?? 0),
        $periodicidad
      );
    }
    unset($row);

    json([
      'success' => true,
      'area_id' => $areaId,
      'indicadores' => $rows,
    ]);
  }

  public static function listarValores()
  {
    $db = db();
    self::ensureSchema($db);
    if (!self::isTablePresent($db, self::valoresTable())) {
      json([
        'success' => true,
        'valores' => [],
        'needs_setup' => true,
      ]);
    }

    $indicadorId = (int)param('indicador_id', 0);
    if ($indicadorId <= 0) {
      json([
        'error' => true,
        'message' => 'Falta parametro indicador_id.',
      ], 400);
    }

    $limit = (int)param('limit', 120);
    if ($limit <= 0) $limit = 120;
    if ($limit > 500) $limit = 500;

    $indicator = null;
    $tableIndicadores = self::indicadoresTable();
    if (self::isTablePresent($db, $tableIndicadores)) {
      $idColI = self::tableIdColumn($db, $tableIndicadores);
      $sqlInd = "SELECT *, `{$idColI}` AS id
                 FROM `{$tableIndicadores}`
                 WHERE `{$idColI}` = {$indicadorId}
                 LIMIT 1";
      $resInd = $db->query($sqlInd);
      if ($resInd instanceof mysqli_result) {
        $indicator = $resInd->fetch_assoc() ?: null;
      }
    }

    $tableValores = self::valoresTable();
    $idColV = self::tableIdColumn($db, $tableValores);
    $sql = "
      SELECT *
      FROM `{$tableValores}`
      WHERE indicador_id = {$indicadorId}
      ORDER BY periodo_orden DESC, `{$idColV}` DESC
      LIMIT {$limit}
    ";
    $res = $db->query($sql);
    if (!$res) {
      json([
        'error' => true,
        'message' => 'No fue posible consultar historial del indicador.',
        'detail' => $db->error,
      ], 500);
    }

    $rows = fetch_all_assoc($res);
    $academicPayload = self::buildAcademicPayload(is_array($indicator) ? $indicator : [], $rows);

    json([
      'success' => true,
      'valores' => $rows,
      'indicador' => is_array($indicator) ? $indicator : null,
      'exec_texts' => $academicPayload['exec_texts'],
      'academic' => $academicPayload['academic'],
      'stats' => $academicPayload['stats'],
    ]);
  }

  public static function upsertValor()
  {
    $db = db();
    self::ensureSchema($db);

    $indicadorId = (int)param('indicador_id', 0);
    if ($indicadorId <= 0) {
      json([
        'error' => true,
        'message' => 'Falta parametro indicador_id.',
      ], 400);
    }

    $tableIndicadores = self::indicadoresTable();
    $idColI = self::tableIdColumn($db, $tableIndicadores);
    $sqlInd = "SELECT `{$idColI}` AS id, periodicidad FROM `{$tableIndicadores}` WHERE `{$idColI}` = {$indicadorId} LIMIT 1";
    $resInd = $db->query($sqlInd);
    if (!($resInd instanceof mysqli_result) || !($rowInd = $resInd->fetch_assoc())) {
      json([
        'error' => true,
        'message' => 'Indicador no encontrado.',
      ], 404);
    }

    $periodicidad = self::normalizePeriodicidad((string)($rowInd['periodicidad'] ?? 'mensual'));
    $anio = (int)param('periodo_anio', 0);
    $mes = (int)param('periodo_mes', 0);
    $trimestre = (int)param('periodo_trimestre', 0);

    if ($anio < 1900 || $anio > 2100) {
      json([
        'error' => true,
        'message' => 'periodo_anio invalido.',
      ], 400);
    }

    if ($periodicidad === 'mensual') {
      if ($mes < 1 || $mes > 12) {
        json([
          'error' => true,
          'message' => 'periodo_mes invalido para periodicidad mensual.',
        ], 400);
      }
      $trimestre = 0;
    } elseif ($periodicidad === 'trimestral') {
      if ($trimestre < 1 || $trimestre > 4) {
        if ($mes >= 1 && $mes <= 12) {
          $trimestre = (int)ceil($mes / 3);
        } else {
          json([
            'error' => true,
            'message' => 'periodo_trimestre invalido para periodicidad trimestral.',
          ], 400);
        }
      }
      $mes = 0;
    } else {
      $mes = 0;
      $trimestre = 0;
    }

    $valorRaw = param('valor', null);
    $valor = to_float($valorRaw);
    if ($valor === null || !is_numeric($valor)) {
      json([
        'error' => true,
        'message' => 'El valor numerico es obligatorio.',
      ], 400);
    }

    $fuenteUrl = trim((string)clean_text(param('fuente_url', '')));
    $fuenteDetalle = trim((string)clean_text(param('fuente_detalle', '')));
    $observaciones = trim((string)clean_text(param('observaciones', '')));
    $periodoOrden = self::computePeriodoOrden($anio, $mes, $trimestre, $periodicidad);

    $tableValores = self::valoresTable();
    $touchCol = '';
    if (self::columnExists($db, $tableValores, 'updated_at')) {
      $touchCol = '`updated_at` = CURRENT_TIMESTAMP';
    } elseif (self::columnExists($db, $tableValores, 'observado_en')) {
      $touchCol = '`observado_en` = NOW()';
    }

    $touchSql = $touchCol !== '' ? ",\n        {$touchCol}" : '';
    $sql = "INSERT INTO `{$tableValores}`
      (`indicador_id`,`periodo_anio`,`periodo_mes`,`periodo_trimestre`,`periodo_orden`,`valor`,`fuente_url`,`fuente_detalle`,`observaciones`)
      VALUES (?,?,?,?,?,?,?,?,?)
      ON DUPLICATE KEY UPDATE
        `periodo_orden` = VALUES(`periodo_orden`),
        `valor` = VALUES(`valor`),
        `fuente_url` = VALUES(`fuente_url`),
        `fuente_detalle` = VALUES(`fuente_detalle`),
        `observaciones` = VALUES(`observaciones`){$touchSql}";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
      json([
        'error' => true,
        'message' => 'No fue posible preparar la escritura del dato.',
        'detail' => $db->error,
      ], 500);
    }

    $stmt->bind_param(
      'iiiiidsss',
      $indicadorId,
      $anio,
      $mes,
      $trimestre,
      $periodoOrden,
      $valor,
      $fuenteUrl,
      $fuenteDetalle,
      $observaciones
    );

    if (!$stmt->execute()) {
      $detail = $stmt->error;
      $stmt->close();
      json([
        'error' => true,
        'message' => 'No fue posible guardar el dato.',
        'detail' => $detail,
      ], 500);
    }

    $stmt->close();

    json([
      'success' => true,
      'message' => 'Dato guardado correctamente.',
      'payload' => [
        'indicador_id' => $indicadorId,
        'periodo_anio' => $anio,
        'periodo_mes' => $mes,
        'periodo_trimestre' => $trimestre,
        'periodo_orden' => $periodoOrden,
        'valor' => (float)$valor,
      ],
    ]);
  }

  public static function actualizarIndicador()
  {
    $db = db();
    self::ensureSchema($db);

    $indicadorId = (int)param('indicator_id', 0);
    if ($indicadorId <= 0) {
      $indicadorId = (int)param('indicador_id', 0);
    }
    if ($indicadorId <= 0) {
      json([
        'error' => true,
        'message' => 'Falta indicator_id para actualizar contenido academico.',
      ], 400);
    }

    $tableIndicadores = self::indicadoresTable();
    $idColI = self::tableIdColumn($db, $tableIndicadores);
    $sqlExists = "SELECT `{$idColI}` AS id FROM `{$tableIndicadores}` WHERE `{$idColI}` = {$indicadorId} LIMIT 1";
    $resExists = $db->query($sqlExists);
    if (!($resExists instanceof mysqli_result) || !($resExists->fetch_assoc())) {
      json([
        'error' => true,
        'message' => 'Indicador no encontrado para actualizar contenido academico.',
      ], 404);
    }

    $pickText = function ($key, $maxLen = 0) {
      $val = trim((string)clean_text(param($key, '')));
      if ($maxLen > 0 && strlen($val) > $maxLen) {
        $val = substr($val, 0, $maxLen);
      }
      return $val;
    };

    $payload = [
      'definicion_ejecutiva' => $pickText('definicion_ejecutiva'),
      'incidencia_inmobiliaria' => $pickText('incidencia_inmobiliaria'),
      'academico_que_mide' => $pickText('academico_que_mide'),
      'academico_regla_practica' => $pickText('academico_regla_practica'),
      'academico_alerta_titulo' => $pickText('academico_alerta_titulo', 120),
      'academico_alerta_tono' => $pickText('academico_alerta_tono', 20),
      'academico_alerta_texto' => $pickText('academico_alerta_texto'),
    ];

    $payload['academico_alerta_tono'] = $payload['academico_alerta_tono'] === ''
      ? ''
      : self::normalizeAlertTone($payload['academico_alerta_tono']);

    $sets = [];
    foreach ($payload as $col => $val) {
      if (!self::columnExists($db, $tableIndicadores, $col)) continue;
      if ($val === '') {
        $sets[] = "`{$col}` = NULL";
      } else {
        $escVal = $db->real_escape_string($val);
        $sets[] = "`{$col}` = '{$escVal}'";
      }
    }

    if (self::columnExists($db, $tableIndicadores, 'updated_at')) {
      $sets[] = "`updated_at` = CURRENT_TIMESTAMP";
    }

    if (count($sets) === 0) {
      json([
        'error' => true,
        'message' => 'No se encontraron columnas academicas para actualizar.',
      ], 400);
    }

    $sqlUpdate = "UPDATE `{$tableIndicadores}` SET " . implode(', ', $sets) . " WHERE `{$idColI}` = {$indicadorId} LIMIT 1";
    if (!$db->query($sqlUpdate)) {
      json([
        'error' => true,
        'message' => 'No fue posible actualizar contenido academico del indicador.',
        'detail' => $db->error,
      ], 500);
    }

    $sqlGet = "SELECT *, `{$idColI}` AS id FROM `{$tableIndicadores}` WHERE `{$idColI}` = {$indicadorId} LIMIT 1";
    $resGet = $db->query($sqlGet);
    $row = ($resGet instanceof mysqli_result) ? ($resGet->fetch_assoc() ?: null) : null;

    json([
      'success' => true,
      'message' => 'Contenido academico actualizado.',
      'indicador' => $row,
    ]);
  }

  protected static function loadLegacySyncLib()
  {
    if (!defined('MACRO_CONTEXT_LIB_ONLY')) {
      define('MACRO_CONTEXT_LIB_ONLY', true);
    }
    require_once __DIR__ . '/macro_contexto.php';
  }

  protected static function prepareLegacyRuntime($db)
  {
    static $ready = false;
    if ($ready) return;

    self::loadLegacySyncLib();

    if (function_exists('ensureMacroTables')) {
      ensureMacroTables($db);
    }
    if (function_exists('ensureMacroIdColumns')) {
      ensureMacroIdColumns($db);
    }

    $ready = true;
  }

  protected static function runLegacySeed($db, $areaId)
  {
    self::prepareLegacyRuntime($db);

    if (function_exists('seedAreaTwoIndicators')) {
      $inserted = (int)seedAreaTwoIndicators($db, (int)$areaId);
      self::applyIndicatorExclusions($db, (int)$areaId);
      return [
        'mode' => 'legacy',
        'inserted' => $inserted,
        'updated' => null,
        'unchanged' => null,
      ];
    }

    $fallback = self::seedIndicadores($db, (int)$areaId);
    self::applyIndicatorExclusions($db, (int)$areaId);
    $fallback['mode'] = 'fallback';
    return $fallback;
  }

  protected static function existingColumns($db, $table, $columns)
  {
    $valid = [];
    foreach ($columns as $col) {
      if (self::columnExists($db, $table, (string)$col)) {
        $valid[] = (string)$col;
      }
    }
    return $valid;
  }

  protected static function resolveAreaByKeyword($db, $keyword)
  {
    $areasTable = self::areasTable();
    if (!self::isTablePresent($db, $areasTable)) return 0;
    $kw = strtolower(trim((string)$keyword));
    if ($kw === '') return 0;
    $esc = $db->real_escape_string($kw);

    $sqlExact = "SELECT `_ID` FROM `{$areasTable}`
                 WHERE LOWER(TRIM(nombre_area)) = '{$esc}'
                 LIMIT 1";
    $resExact = $db->query($sqlExact);
    if ($resExact instanceof mysqli_result && ($row = $resExact->fetch_assoc())) {
      return (int)($row['_ID'] ?? 0);
    }

    $sqlLike = "SELECT `_ID` FROM `{$areasTable}`
                WHERE LOWER(nombre_area) LIKE '%{$esc}%'
                ORDER BY `_ID` ASC
                LIMIT 1";
    $resLike = $db->query($sqlLike);
    if ($resLike instanceof mysqli_result && ($row = $resLike->fetch_assoc())) {
      return (int)($row['_ID'] ?? 0);
    }
    return 0;
  }

  protected static function areaNombreById($db, $areaId)
  {
    $areasTable = self::areasTable();
    $areaId = (int)$areaId;
    if ($areaId <= 0 || !self::isTablePresent($db, $areasTable)) return '';
    $sql = "SELECT `nombre_area` FROM `{$areasTable}` WHERE `_ID` = {$areaId} LIMIT 1";
    $res = $db->query($sql);
    if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
      return (string)($row['nombre_area'] ?? '');
    }
    return '';
  }

  protected static function countIndicatorsInArea($db, $areaId)
  {
    $areaId = (int)$areaId;
    if ($areaId <= 0) return 0;
    $table = self::indicadoresTable();
    if (!self::isTablePresent($db, $table)) return 0;
    $sql = "SELECT COUNT(*) AS c FROM `{$table}` WHERE area_id = {$areaId}";
    $res = $db->query($sql);
    if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
      return (int)($row['c'] ?? 0);
    }
    return 0;
  }

  protected static function sqlLiteral($db, $value)
  {
    if ($value === null) return 'NULL';
    if (is_bool($value)) return $value ? '1' : '0';
    if (is_int($value) || is_float($value)) return (string)$value;
    return "'" . $db->real_escape_string((string)$value) . "'";
  }

  protected static function connectLegacyDb()
  {
    $candidates = [];
    $seen = [];
    $addCandidate = function ($cfg) use (&$candidates, &$seen) {
      $host = trim((string)($cfg['host'] ?? ''));
      $user = trim((string)($cfg['user'] ?? ''));
      $name = trim((string)($cfg['name'] ?? ''));
      $port = (int)($cfg['port'] ?? 3306);
      if ($host === '' || $user === '' || $name === '') return;
      $key = "{$host}|{$user}|{$name}|{$port}";
      if (isset($seen[$key])) return;
      $seen[$key] = true;
      $candidates[] = [
        'host' => $host,
        'user' => $user,
        'pass' => (string)($cfg['pass'] ?? ''),
        'name' => $name,
        'port' => $port > 0 ? $port : 3306,
      ];
    };

    $paramCfg = [
      'host' => (string)param('legacy_db_host', ''),
      'user' => (string)param('legacy_db_user', ''),
      'pass' => (string)param('legacy_db_pass', ''),
      'name' => (string)param('legacy_db_name', ''),
      'port' => (int)param('legacy_db_port', 3306),
    ];
    $addCandidate($paramCfg);

    $envCfg = [
      'host' => getenv('LEGACY_DB_HOST') !== false ? (string)getenv('LEGACY_DB_HOST') : '',
      'user' => getenv('LEGACY_DB_USER') !== false ? (string)getenv('LEGACY_DB_USER') : '',
      'pass' => getenv('LEGACY_DB_PASS') !== false ? (string)getenv('LEGACY_DB_PASS') : '',
      'name' => getenv('LEGACY_DB_NAME') !== false ? (string)getenv('LEGACY_DB_NAME') : '',
      'port' => (int)(getenv('LEGACY_DB_PORT') !== false ? getenv('LEGACY_DB_PORT') : 3306),
    ];
    $addCandidate($envCfg);

    // Intento 1: usuario actual en DB legacy por nombre conocido.
    $addCandidate([
      'host' => DB_HOST,
      'user' => DB_USER,
      'pass' => DB_PASS,
      'name' => 'u350704768_gestion_skc',
      'port' => 3306,
    ]);

    // Intento 2: credenciales por defecto de la app legacy cartera.
    $addCandidate([
      'host' => 'localhost',
      'user' => (defined('LEGACY_DB_USER') ? LEGACY_DB_USER : ''),
      'pass' => (defined('LEGACY_DB_PASS') ? LEGACY_DB_PASS : ''),
      'name' => (defined('LEGACY_DB_NAME') ? LEGACY_DB_NAME : ''),
      'port' => 3306,
    ]);

    mysqli_report(MYSQLI_REPORT_OFF);
    $lastError = 'Sin detalles';
    foreach ($candidates as $cfg) {
      $test = mysqli_init();
      if (!$test instanceof mysqli) continue;
      @mysqli_options($test, MYSQLI_OPT_CONNECT_TIMEOUT, 8);
      if (defined('MYSQLI_OPT_READ_TIMEOUT')) {
        @mysqli_options($test, MYSQLI_OPT_READ_TIMEOUT, 12);
      }
      $ok = @$test->real_connect(
        (string)$cfg['host'],
        (string)$cfg['user'],
        (string)$cfg['pass'],
        (string)$cfg['name'],
        (int)$cfg['port']
      );
      if ($ok) {
        $test->set_charset('utf8mb4');
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return [
          'db' => $test,
          'config' => $cfg,
        ];
      }
      $lastError = mysqli_connect_error() ?: ($test->connect_error ?: $lastError);
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    throw new RuntimeException('No fue posible conectar a la BD legacy de cartera. Error: ' . $lastError);
  }

  protected static function resolveLegacyAreaInfo($legacyDb)
  {
    $requestedId = (int)param('source_area_id', 0);
    $requestedName = trim((string)param('source_area_nombre', 'Gestion Economica'));
    if ($requestedName === '') $requestedName = 'Gestion Economica';
    $escReq = $legacyDb->real_escape_string(strtolower($requestedName));

    if (self::isTablePresent($legacyDb, 'areas')) {
      if ($requestedId > 0) {
        $sql = "SELECT id, nombre FROM areas WHERE id = {$requestedId} LIMIT 1";
        $res = $legacyDb->query($sql);
        if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
          return [
            'id' => (int)($row['id'] ?? 0),
            'nombre' => (string)($row['nombre'] ?? ''),
            'schema' => 'areas',
          ];
        }
      }

      $sqlExact = "SELECT id, nombre
                   FROM areas
                   WHERE LOWER(TRIM(nombre)) = '{$escReq}'
                   LIMIT 1";
      $resExact = $legacyDb->query($sqlExact);
      if ($resExact instanceof mysqli_result && ($row = $resExact->fetch_assoc())) {
        return [
          'id' => (int)($row['id'] ?? 0),
          'nombre' => (string)($row['nombre'] ?? ''),
          'schema' => 'areas',
        ];
      }

      $sqlLike = "SELECT id, nombre
                  FROM areas
                  WHERE LOWER(nombre) LIKE '%econom%'
                  ORDER BY id ASC
                  LIMIT 1";
      $resLike = $legacyDb->query($sqlLike);
      if ($resLike instanceof mysqli_result && ($row = $resLike->fetch_assoc())) {
        return [
          'id' => (int)($row['id'] ?? 0),
          'nombre' => (string)($row['nombre'] ?? ''),
          'schema' => 'areas',
        ];
      }
    }

    $wpAreas = self::areasTable();
    if (self::isTablePresent($legacyDb, $wpAreas)) {
      if ($requestedId > 0) {
        $sql = "SELECT `_ID`, `nombre_area` FROM `{$wpAreas}` WHERE `_ID` = {$requestedId} LIMIT 1";
        $res = $legacyDb->query($sql);
        if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
          return [
            'id' => (int)($row['_ID'] ?? 0),
            'nombre' => (string)($row['nombre_area'] ?? ''),
            'schema' => 'wp',
          ];
        }
      }
      $sqlLike = "SELECT `_ID`, `nombre_area`
                  FROM `{$wpAreas}`
                  WHERE LOWER(nombre_area) LIKE '%econom%'
                  ORDER BY `_ID` ASC
                  LIMIT 1";
      $resLike = $legacyDb->query($sqlLike);
      if ($resLike instanceof mysqli_result && ($row = $resLike->fetch_assoc())) {
        return [
          'id' => (int)($row['_ID'] ?? 0),
          'nombre' => (string)($row['nombre_area'] ?? ''),
          'schema' => 'wp',
        ];
      }
    }

    throw new RuntimeException('No se pudo resolver el area economica en BD legacy.');
  }

  protected static function copyIndicatorBasedTableFromExternal($targetDb, $sourceDb, $table, $columns, $sourceAreaId, $sourceIdCol, $targetByCode)
  {
    if (!self::isTablePresent($sourceDb, $table) || !self::isTablePresent($targetDb, $table)) {
      return ['table' => $table, 'rows' => 0];
    }
    if (!self::isTablePresent($sourceDb, self::indicadoresTable())) {
      return ['table' => $table, 'rows' => 0];
    }

    $sourceCols = self::existingColumns($sourceDb, $table, $columns);
    $targetCols = self::existingColumns($targetDb, $table, $columns);
    $cols = array_values(array_intersect($sourceCols, $targetCols));
    if (count($cols) === 0) {
      return ['table' => $table, 'rows' => 0];
    }

    $selectCols = [];
    foreach ($cols as $col) {
      $selectCols[] = "t.`{$col}` AS `{$col}`";
    }
    $selectSql = implode(", ", $selectCols);
    $sql = "SELECT i.`codigo` AS codigo, {$selectSql}
            FROM `{$table}` t
            INNER JOIN `" . self::indicadoresTable() . "` i
              ON i.`{$sourceIdCol}` = t.`indicador_id`
            WHERE i.`area_id` = " . (int)$sourceAreaId;
    $res = $sourceDb->query($sql);
    if (!($res instanceof mysqli_result)) {
      return ['table' => $table, 'rows' => 0];
    }

    $rows = 0;
    while ($row = $res->fetch_assoc()) {
      $code = strtoupper(trim((string)($row['codigo'] ?? '')));
      $targetId = (int)($targetByCode[$code] ?? 0);
      if ($targetId <= 0) continue;

      $insertCols = ['`indicador_id`'];
      $insertVals = [(string)$targetId];
      $updateCols = [];
      foreach ($cols as $col) {
        $insertCols[] = "`{$col}`";
        $insertVals[] = self::sqlLiteral($targetDb, $row[$col] ?? null);
        $updateCols[] = "`{$col}` = VALUES(`{$col}`)";
      }
      $sqlIns = "INSERT INTO `{$table}` (" . implode(',', $insertCols) . ")
                 VALUES (" . implode(',', $insertVals) . ")
                 ON DUPLICATE KEY UPDATE " . implode(", ", $updateCols);
      if ($targetDb->query($sqlIns)) {
        $rows += max(0, (int)$targetDb->affected_rows);
      }
    }

    return ['table' => $table, 'rows' => $rows];
  }

  protected static function copyEstanciasAreaDataFromExternal($targetDb, $sourceDb, $sourceAreaId, $targetAreaId)
  {
    $result = [
      'plantilla_rows' => 0,
      'politica_rows' => 0,
    ];

    $tablePlantilla = 'macro_estancias_cortas_plantilla';
    if (self::isTablePresent($sourceDb, $tablePlantilla) && self::isTablePresent($targetDb, $tablePlantilla)) {
      $srcCols = self::existingColumns($sourceDb, $tablePlantilla, [
        'segmento_nombre',
        'barrio',
        'estrato',
        'tipo_inmueble',
        'habitaciones',
        'temporada',
        'tarifa_neta_noche',
        'ocupacion_esperada_pct',
        'costo_fijo_mensual',
        'costo_variable_pct',
        'comision_plataforma_pct',
        'noches_mes_base',
        'orden_vis',
        'notas',
        'activo',
      ]);
      $dstCols = self::existingColumns($targetDb, $tablePlantilla, [
        'segmento_nombre',
        'barrio',
        'estrato',
        'tipo_inmueble',
        'habitaciones',
        'temporada',
        'tarifa_neta_noche',
        'ocupacion_esperada_pct',
        'costo_fijo_mensual',
        'costo_variable_pct',
        'comision_plataforma_pct',
        'noches_mes_base',
        'orden_vis',
        'notas',
        'activo',
      ]);
      $cols = array_values(array_intersect($srcCols, $dstCols));
      if (count($cols) > 0) {
        $targetDb->query("DELETE FROM `{$tablePlantilla}` WHERE area_id = " . (int)$targetAreaId);
        $selectCols = [];
        foreach ($cols as $col) {
          $selectCols[] = "`{$col}`";
        }
        $sql = "SELECT " . implode(',', $selectCols) . "
                FROM `{$tablePlantilla}`
                WHERE area_id = " . (int)$sourceAreaId;
        $res = $sourceDb->query($sql);
        if ($res instanceof mysqli_result) {
          while ($row = $res->fetch_assoc()) {
            $insertCols = ['`area_id`'];
            $insertVals = [(string)(int)$targetAreaId];
            foreach ($cols as $col) {
              $insertCols[] = "`{$col}`";
              $insertVals[] = self::sqlLiteral($targetDb, $row[$col] ?? null);
            }
            $sqlIns = "INSERT INTO `{$tablePlantilla}` (" . implode(',', $insertCols) . ")
                       VALUES (" . implode(',', $insertVals) . ")";
            if ($targetDb->query($sqlIns)) {
              $result['plantilla_rows'] += max(0, (int)$targetDb->affected_rows);
            }
          }
        }
      }
    }

    $tablePolitica = 'macro_estancias_cortas_politica';
    if (self::isTablePresent($sourceDb, $tablePolitica) && self::isTablePresent($targetDb, $tablePolitica)) {
      $srcCols = self::existingColumns($sourceDb, $tablePolitica, [
        'margen_entrar_min_pct',
        'margen_piloto_min_pct',
        'equilibrio_entrar_max_pct',
        'equilibrio_piloto_max_pct',
        'buffer_entrar_min_pp',
        'buffer_piloto_min_pp',
        'stress_tarifa_drop_pct',
        'stress_ocupacion_drop_pp',
        'stress_margen_min_pct',
        'notas',
      ]);
      $dstCols = self::existingColumns($targetDb, $tablePolitica, [
        'margen_entrar_min_pct',
        'margen_piloto_min_pct',
        'equilibrio_entrar_max_pct',
        'equilibrio_piloto_max_pct',
        'buffer_entrar_min_pp',
        'buffer_piloto_min_pp',
        'stress_tarifa_drop_pct',
        'stress_ocupacion_drop_pp',
        'stress_margen_min_pct',
        'notas',
      ]);
      $cols = array_values(array_intersect($srcCols, $dstCols));
      if (count($cols) > 0) {
        $sql = "SELECT " . implode(',', array_map(fn($c) => "`{$c}`", $cols)) . "
                FROM `{$tablePolitica}`
                WHERE area_id = " . (int)$sourceAreaId . "
                LIMIT 1";
        $res = $sourceDb->query($sql);
        if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
          $insertCols = ['`area_id`'];
          $insertVals = [(string)(int)$targetAreaId];
          $updates = [];
          foreach ($cols as $col) {
            $insertCols[] = "`{$col}`";
            $insertVals[] = self::sqlLiteral($targetDb, $row[$col] ?? null);
            $updates[] = "`{$col}` = VALUES(`{$col}`)";
          }
          $sqlIns = "INSERT INTO `{$tablePolitica}` (" . implode(',', $insertCols) . ")
                     VALUES (" . implode(',', $insertVals) . ")
                     ON DUPLICATE KEY UPDATE " . implode(", ", $updates);
          if ($targetDb->query($sqlIns)) {
            $result['politica_rows'] = max(0, (int)$targetDb->affected_rows);
          }
        }
      }
    }

    return $result;
  }

  protected static function migrateAreaDataFromExternal($targetDb, $sourceDb, $sourceAreaId, $targetAreaId)
  {
    $tableIndicadores = self::indicadoresTable();
    $tableValores = self::valoresTable();
    if (!self::isTablePresent($sourceDb, $tableIndicadores) || !self::isTablePresent($sourceDb, $tableValores)) {
      throw new RuntimeException('BD legacy no contiene tablas macro_indicadores/macro_indicadores_valores.');
    }

    $sourceIdCol = self::tableIdColumn($sourceDb, $tableIndicadores);
    $targetIdCol = self::tableIdColumn($targetDb, $tableIndicadores);

    $srcIndicatorCols = self::existingColumns($sourceDb, $tableIndicadores, [
      'codigo',
      'nombre',
      'categoria',
      'periodicidad',
      'unidad',
      'fuente_nombre',
      'fuente_url',
      'fuente_tipo',
      'json_rows_path',
      'json_value_path',
      'json_date_path',
      'regex_valor',
      'regex_fecha',
      'notas',
      'orden_vis',
      'activo',
    ]);
    $dstIndicatorCols = self::existingColumns($targetDb, $tableIndicadores, [
      'codigo',
      'nombre',
      'categoria',
      'periodicidad',
      'unidad',
      'fuente_nombre',
      'fuente_url',
      'fuente_tipo',
      'json_rows_path',
      'json_value_path',
      'json_date_path',
      'regex_valor',
      'regex_fecha',
      'notas',
      'orden_vis',
      'activo',
    ]);
    $indicatorCols = array_values(array_intersect($srcIndicatorCols, $dstIndicatorCols));
    if (!in_array('codigo', $indicatorCols, true)) {
      throw new RuntimeException('No se puede mapear indicadores por codigo entre BD legacy y destino.');
    }

    $selCols = [];
    foreach ($indicatorCols as $col) {
      $selCols[] = "`{$col}`";
    }
    $sqlSrcIndicators = "SELECT `{$sourceIdCol}` AS source_id, " . implode(',', $selCols) . "
                         FROM `{$tableIndicadores}`
                         WHERE area_id = " . (int)$sourceAreaId;
    $resSrcIndicators = $sourceDb->query($sqlSrcIndicators);
    if (!($resSrcIndicators instanceof mysqli_result)) {
      throw new RuntimeException('No se pudo consultar indicadores en legacy: ' . $sourceDb->error);
    }
    $sourceIndicators = fetch_all_assoc($resSrcIndicators);

    foreach ($sourceIndicators as $row) {
      $insertCols = ['`area_id`'];
      $insertVals = [(string)(int)$targetAreaId];
      $updates = [];
      foreach ($indicatorCols as $col) {
        $insertCols[] = "`{$col}`";
        $insertVals[] = self::sqlLiteral($targetDb, $row[$col] ?? null);
        if ($col !== 'codigo') {
          $updates[] = "`{$col}` = VALUES(`{$col}`)";
        }
      }
      $sqlIns = "INSERT INTO `{$tableIndicadores}` (" . implode(',', $insertCols) . ")
                 VALUES (" . implode(',', $insertVals) . ")
                 ON DUPLICATE KEY UPDATE " . implode(", ", $updates);
      $targetDb->query($sqlIns);
    }

    $resTarget = $targetDb->query(
      "SELECT `{$targetIdCol}` AS id, `codigo`
       FROM `{$tableIndicadores}`
       WHERE area_id = " . (int)$targetAreaId
    );
    if (!($resTarget instanceof mysqli_result)) {
      throw new RuntimeException('No se pudo mapear indicadores destino: ' . $targetDb->error);
    }
    $targetByCode = [];
    foreach (fetch_all_assoc($resTarget) as $row) {
      $code = strtoupper(trim((string)($row['codigo'] ?? '')));
      if ($code === '') continue;
      $targetByCode[$code] = (int)($row['id'] ?? 0);
    }

    $sourceToTargetMap = [];
    foreach ($sourceIndicators as $row) {
      $srcId = (int)($row['source_id'] ?? 0);
      $code = strtoupper(trim((string)($row['codigo'] ?? '')));
      $targetId = (int)($targetByCode[$code] ?? 0);
      if ($srcId > 0 && $targetId > 0) {
        $sourceToTargetMap[$srcId] = $targetId;
      }
    }

    $srcValueCols = self::existingColumns($sourceDb, $tableValores, [
      'periodo_anio',
      'periodo_mes',
      'periodo_trimestre',
      'periodo_orden',
      'valor',
      'fecha_referencia',
      'fuente_url',
      'fuente_detalle',
      'observaciones',
      'observado_en',
    ]);
    $dstValueCols = self::existingColumns($targetDb, $tableValores, [
      'periodo_anio',
      'periodo_mes',
      'periodo_trimestre',
      'periodo_orden',
      'valor',
      'fecha_referencia',
      'fuente_url',
      'fuente_detalle',
      'observaciones',
      'observado_en',
    ]);
    $valueCols = array_values(array_intersect($srcValueCols, $dstValueCols));

    $copiedValues = 0;
    if (count($sourceToTargetMap) > 0 && count($valueCols) >= 5) {
      $selValueCols = [];
      foreach ($valueCols as $col) {
        $selValueCols[] = "v.`{$col}` AS `{$col}`";
      }
      $sqlSrcValues = "SELECT i.`codigo` AS codigo, " . implode(',', $selValueCols) . "
                       FROM `{$tableValores}` v
                       INNER JOIN `{$tableIndicadores}` i
                         ON i.`{$sourceIdCol}` = v.`indicador_id`
                       WHERE i.`area_id` = " . (int)$sourceAreaId;
      $resSrcValues = $sourceDb->query($sqlSrcValues);
      if ($resSrcValues instanceof mysqli_result) {
        while ($row = $resSrcValues->fetch_assoc()) {
          $code = strtoupper(trim((string)($row['codigo'] ?? '')));
          $targetId = (int)($targetByCode[$code] ?? 0);
          if ($targetId <= 0) continue;

          $insertCols = ['`indicador_id`'];
          $insertVals = [(string)$targetId];
          $updates = [];
          foreach ($valueCols as $col) {
            $insertCols[] = "`{$col}`";
            $insertVals[] = self::sqlLiteral($targetDb, $row[$col] ?? null);
            $updates[] = "`{$col}` = VALUES(`{$col}`)";
          }
          if (self::columnExists($targetDb, $tableValores, 'updated_at')) {
            $updates[] = "`updated_at` = CURRENT_TIMESTAMP";
          } elseif (self::columnExists($targetDb, $tableValores, 'observado_en') && !in_array('observado_en', $valueCols, true)) {
            $updates[] = "`observado_en` = NOW()";
          }
          $sqlIns = "INSERT INTO `{$tableValores}` (" . implode(',', $insertCols) . ")
                     VALUES (" . implode(',', $insertVals) . ")
                     ON DUPLICATE KEY UPDATE " . implode(", ", $updates);
          if ($targetDb->query($sqlIns)) {
            $copiedValues += max(0, (int)$targetDb->affected_rows);
          }
        }
      }
    }

    $auxCopy = [
      self::copyIndicatorBasedTableFromExternal(
        $targetDb,
        $sourceDb,
        'macro_licencias_mensual',
        [
          'periodo_anio',
          'periodo_mes',
          'scope_code',
          'scope_nombre',
          'm2_total',
          'lic_total',
          'm2_obj_nuevo',
          'm2_obj_modificacion',
          'lic_obj_nuevo',
          'lic_obj_modificacion',
          'm2_modal_nueva',
          'm2_modal_ampliacion',
          'lic_modal_nueva',
          'lic_modal_ampliacion',
        ],
        (int)$sourceAreaId,
        (string)$sourceIdCol,
        $targetByCode
      ),
      self::copyIndicatorBasedTableFromExternal(
        $targetDb,
        $sourceDb,
        'macro_construccion_ciclo_anual',
        [
          'periodo_anio',
          'serie_code',
          'serie_nombre',
          'grupo_code',
          'valor',
          'calidad_tag',
          'calidad_detalle',
          'fuente_url',
          'observaciones',
        ],
        (int)$sourceAreaId,
        (string)$sourceIdCol,
        $targetByCode
      ),
      self::copyIndicatorBasedTableFromExternal(
        $targetDb,
        $sourceDb,
        'macro_accesibilidad_ciudad_anual',
        [
          'periodo_anio',
          'scope_code',
          'scope_nombre',
          'valor',
          'observaciones',
        ],
        (int)$sourceAreaId,
        (string)$sourceIdCol,
        $targetByCode
      ),
    ];

    $estancias = self::copyEstanciasAreaDataFromExternal($targetDb, $sourceDb, (int)$sourceAreaId, (int)$targetAreaId);

    return [
      'source_area_id' => (int)$sourceAreaId,
      'target_area_id' => (int)$targetAreaId,
      'indicators_source' => count($sourceIndicators),
      'indicators_mapped' => count($sourceToTargetMap),
      'values_copied' => $copiedValues,
      'aux_tables' => $auxCopy,
      'estancias' => $estancias,
    ];
  }

  protected static function copyIndicatorBasedTable($db, $table, $columns, $sourceToTargetMap)
  {
    if (!self::isTablePresent($db, $table) || !is_array($sourceToTargetMap) || count($sourceToTargetMap) === 0) {
      return ['table' => $table, 'rows' => 0];
    }

    $cols = self::existingColumns($db, $table, $columns);
    if (count($cols) === 0) {
      return ['table' => $table, 'rows' => 0];
    }

    $colSql = '`' . implode('`,`', $cols) . '`';
    $updates = [];
    foreach ($cols as $col) {
      $updates[] = "`{$col}` = VALUES(`{$col}`)";
    }
    $updateSql = implode(",\n                ", $updates);
    $rows = 0;

    foreach ($sourceToTargetMap as $sourceId => $targetId) {
      $sourceId = (int)$sourceId;
      $targetId = (int)$targetId;
      if ($sourceId <= 0 || $targetId <= 0) continue;

      $sql = "INSERT INTO `{$table}` (`indicador_id`, {$colSql})
              SELECT {$targetId}, {$colSql}
              FROM `{$table}`
              WHERE `indicador_id` = {$sourceId}
              ON DUPLICATE KEY UPDATE
                {$updateSql}";
      if ($db->query($sql)) {
        $rows += max(0, (int)$db->affected_rows);
      }
    }

    return ['table' => $table, 'rows' => $rows];
  }

  protected static function copyEstanciasAreaData($db, $sourceAreaId, $targetAreaId)
  {
    $sourceAreaId = (int)$sourceAreaId;
    $targetAreaId = (int)$targetAreaId;
    $result = [
      'plantilla_rows' => 0,
      'politica_rows' => 0,
    ];

    if ($sourceAreaId <= 0 || $targetAreaId <= 0) return $result;

    $tablePlantilla = 'macro_estancias_cortas_plantilla';
    if (self::isTablePresent($db, $tablePlantilla)) {
      $cols = self::existingColumns($db, $tablePlantilla, [
        'segmento_nombre',
        'barrio',
        'estrato',
        'tipo_inmueble',
        'habitaciones',
        'temporada',
        'tarifa_neta_noche',
        'ocupacion_esperada_pct',
        'costo_fijo_mensual',
        'costo_variable_pct',
        'comision_plataforma_pct',
        'noches_mes_base',
        'orden_vis',
        'notas',
        'activo',
      ]);
      if (count($cols) > 0) {
        $colSql = '`' . implode('`,`', $cols) . '`';
        $db->query("DELETE FROM `{$tablePlantilla}` WHERE `area_id` = {$targetAreaId}");
        $sql = "INSERT INTO `{$tablePlantilla}` (`area_id`, {$colSql})
                SELECT {$targetAreaId}, {$colSql}
                FROM `{$tablePlantilla}`
                WHERE `area_id` = {$sourceAreaId}";
        if ($db->query($sql)) {
          $result['plantilla_rows'] = max(0, (int)$db->affected_rows);
        }
      }
    }

    $tablePolitica = 'macro_estancias_cortas_politica';
    if (self::isTablePresent($db, $tablePolitica)) {
      $cols = self::existingColumns($db, $tablePolitica, [
        'margen_entrar_min_pct',
        'margen_piloto_min_pct',
        'equilibrio_entrar_max_pct',
        'equilibrio_piloto_max_pct',
        'buffer_entrar_min_pp',
        'buffer_piloto_min_pp',
        'stress_tarifa_drop_pct',
        'stress_ocupacion_drop_pp',
        'stress_margen_min_pct',
        'notas',
      ]);
      if (count($cols) > 0) {
        $colSql = '`' . implode('`,`', $cols) . '`';
        $updates = [];
        foreach ($cols as $col) {
          $updates[] = "`{$col}` = VALUES(`{$col}`)";
        }
        $updateSql = implode(",\n                  ", $updates);
        $sql = "INSERT INTO `{$tablePolitica}` (`area_id`, {$colSql})
                SELECT {$targetAreaId}, {$colSql}
                FROM `{$tablePolitica}`
                WHERE `area_id` = {$sourceAreaId}
                LIMIT 1
                ON DUPLICATE KEY UPDATE
                  {$updateSql}";
        if ($db->query($sql)) {
          $result['politica_rows'] = max(0, (int)$db->affected_rows);
        }
      }
    }

    return $result;
  }

  protected static function migrateAreaData($db, $sourceAreaId, $targetAreaId)
  {
    $sourceAreaId = (int)$sourceAreaId;
    $targetAreaId = (int)$targetAreaId;
    if ($sourceAreaId <= 0 || $targetAreaId <= 0) {
      throw new RuntimeException('IDs de areas invalidos para migracion.');
    }

    $tableIndicadores = self::indicadoresTable();
    $tableValores = self::valoresTable();
    $idColI = self::tableIdColumn($db, $tableIndicadores);

    $indicatorCols = self::existingColumns($db, $tableIndicadores, [
      'codigo',
      'nombre',
      'categoria',
      'periodicidad',
      'unidad',
      'fuente_nombre',
      'fuente_url',
      'fuente_tipo',
      'json_rows_path',
      'json_value_path',
      'json_date_path',
      'regex_valor',
      'regex_fecha',
      'notas',
      'orden_vis',
      'activo',
    ]);
    if (!in_array('codigo', $indicatorCols, true)) {
      throw new RuntimeException('La tabla macro_indicadores no tiene columna codigo.');
    }

    $colSql = '`' . implode('`,`', $indicatorCols) . '`';
    $updates = [];
    foreach ($indicatorCols as $col) {
      if ($col === 'codigo') continue;
      $updates[] = "`{$col}` = VALUES(`{$col}`)";
    }
    $updateSql = implode(",\n            ", $updates);
    $sqlIndicators = "INSERT INTO `{$tableIndicadores}` (`area_id`, {$colSql})
                      SELECT {$targetAreaId}, {$colSql}
                      FROM `{$tableIndicadores}`
                      WHERE `area_id` = {$sourceAreaId}
                      ON DUPLICATE KEY UPDATE
                        {$updateSql}";
    if (!$db->query($sqlIndicators)) {
      throw new RuntimeException('No se pudo copiar configuracion de indicadores: ' . $db->error);
    }

    $sqlSource = "SELECT `{$idColI}` AS id, `codigo`
                  FROM `{$tableIndicadores}`
                  WHERE `area_id` = {$sourceAreaId}";
    $resSource = $db->query($sqlSource);
    if (!($resSource instanceof mysqli_result)) {
      throw new RuntimeException('No se pudo leer indicadores origen: ' . $db->error);
    }
    $sourceRows = fetch_all_assoc($resSource);

    $sqlTarget = "SELECT `{$idColI}` AS id, `codigo`
                  FROM `{$tableIndicadores}`
                  WHERE `area_id` = {$targetAreaId}";
    $resTarget = $db->query($sqlTarget);
    if (!($resTarget instanceof mysqli_result)) {
      throw new RuntimeException('No se pudo leer indicadores destino: ' . $db->error);
    }
    $targetRows = fetch_all_assoc($resTarget);

    $targetByCode = [];
    foreach ($targetRows as $r) {
      $code = strtoupper(trim((string)($r['codigo'] ?? '')));
      if ($code === '') continue;
      $targetByCode[$code] = (int)($r['id'] ?? 0);
    }

    $sourceToTargetMap = [];
    foreach ($sourceRows as $r) {
      $code = strtoupper(trim((string)($r['codigo'] ?? '')));
      $sourceId = (int)($r['id'] ?? 0);
      $targetId = (int)($targetByCode[$code] ?? 0);
      if ($sourceId > 0 && $targetId > 0) {
        $sourceToTargetMap[$sourceId] = $targetId;
      }
    }

    $valueCols = self::existingColumns($db, $tableValores, [
      'periodo_anio',
      'periodo_mes',
      'periodo_trimestre',
      'periodo_orden',
      'valor',
      'fecha_referencia',
      'fuente_url',
      'fuente_detalle',
      'observaciones',
      'observado_en',
    ]);
    $copiedValues = 0;
    if (count($sourceToTargetMap) > 0 && count($valueCols) >= 5) {
      $valueColSql = '`' . implode('`,`', $valueCols) . '`';
      $valueUpdates = [];
      foreach ($valueCols as $col) {
        $valueUpdates[] = "`{$col}` = VALUES(`{$col}`)";
      }
      if (self::columnExists($db, $tableValores, 'updated_at')) {
        $valueUpdates[] = "`updated_at` = CURRENT_TIMESTAMP";
      } elseif (self::columnExists($db, $tableValores, 'observado_en') && !in_array('observado_en', $valueCols, true)) {
        $valueUpdates[] = "`observado_en` = NOW()";
      }
      $valueUpdateSql = implode(",\n              ", $valueUpdates);

      foreach ($sourceToTargetMap as $sourceIndicatorId => $targetIndicatorId) {
        $sourceIndicatorId = (int)$sourceIndicatorId;
        $targetIndicatorId = (int)$targetIndicatorId;
        if ($sourceIndicatorId <= 0 || $targetIndicatorId <= 0) continue;

        $sqlValues = "INSERT INTO `{$tableValores}` (`indicador_id`, {$valueColSql})
                      SELECT {$targetIndicatorId}, {$valueColSql}
                      FROM `{$tableValores}`
                      WHERE `indicador_id` = {$sourceIndicatorId}
                      ON DUPLICATE KEY UPDATE
                        {$valueUpdateSql}";
        if ($db->query($sqlValues)) {
          $copiedValues += max(0, (int)$db->affected_rows);
        }
      }
    }

    $auxCopy = [
      self::copyIndicatorBasedTable($db, 'macro_licencias_mensual', [
        'periodo_anio',
        'periodo_mes',
        'scope_code',
        'scope_nombre',
        'm2_total',
        'lic_total',
        'm2_obj_nuevo',
        'm2_obj_modificacion',
        'lic_obj_nuevo',
        'lic_obj_modificacion',
        'm2_modal_nueva',
        'm2_modal_ampliacion',
        'lic_modal_nueva',
        'lic_modal_ampliacion',
      ], $sourceToTargetMap),
      self::copyIndicatorBasedTable($db, 'macro_construccion_ciclo_anual', [
        'periodo_anio',
        'serie_code',
        'serie_nombre',
        'grupo_code',
        'valor',
        'calidad_tag',
        'calidad_detalle',
        'fuente_url',
        'observaciones',
      ], $sourceToTargetMap),
      self::copyIndicatorBasedTable($db, 'macro_accesibilidad_ciudad_anual', [
        'periodo_anio',
        'scope_code',
        'scope_nombre',
        'valor',
        'observaciones',
      ], $sourceToTargetMap),
    ];

    $estancias = self::copyEstanciasAreaData($db, $sourceAreaId, $targetAreaId);

    return [
      'source_area_id' => $sourceAreaId,
      'target_area_id' => $targetAreaId,
      'indicators_source' => count($sourceRows),
      'indicators_mapped' => count($sourceToTargetMap),
      'values_copied' => $copiedValues,
      'aux_tables' => $auxCopy,
      'estancias' => $estancias,
    ];
  }

  public static function migrateFromCartera()
  {
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    try {
      $db = db();
      self::prepareLegacyRuntime($db);
      self::ensureSchema($db);

      $targetAreaId = self::resolveAreaEconomicaId($db, false);
      if ($targetAreaId <= 0) {
        json([
          'error' => true,
          'message' => 'No se pudo resolver area destino (Gestion Economica).',
        ], 400);
      }

      $sourceAreaId = (int)param('source_area_id', 0);
      $localTried = [];
      if ($sourceAreaId > 0) {
        $localTried[] = $sourceAreaId;
      }
      $candidateEconomica = self::resolveAreaByKeyword($db, 'econom');
      if ($candidateEconomica > 0) $localTried[] = $candidateEconomica;
      $candidateCartera = self::resolveAreaByKeyword($db, 'cartera');
      if ($candidateCartera > 0) $localTried[] = $candidateCartera;
      $localTried = array_values(array_unique(array_map('intval', $localTried)));

      $pickedLocalSource = 0;
      $pickedLocalIndicators = 0;
      foreach ($localTried as $candidateId) {
        if ($candidateId <= 0 || $candidateId === $targetAreaId) continue;
        $count = self::countIndicatorsInArea($db, $candidateId);
        if ($count > 0) {
          $pickedLocalSource = $candidateId;
          $pickedLocalIndicators = $count;
          break;
        }
      }

      if ($pickedLocalSource > 0) {
        $result = self::migrateAreaData($db, $pickedLocalSource, $targetAreaId);
        $result['source_area_nombre'] = self::areaNombreById($db, $pickedLocalSource);
        $result['target_area_nombre'] = self::areaNombreById($db, $targetAreaId);
        $result['source_mode'] = 'local_same_db';
        $result['source_indicators_before'] = $pickedLocalIndicators;

        json([
          'success' => true,
          'message' => 'Migracion local completada.',
          'payload' => $result,
        ]);
      }

      // Fallback: traer desde BD legacy de cartera (donde hoy funciona el modulo completo).
      $legacy = self::connectLegacyDb();
      $legacyDb = $legacy['db'];
      $legacyCfg = $legacy['config'];
      $legacyArea = self::resolveLegacyAreaInfo($legacyDb);
      $result = self::migrateAreaDataFromExternal($db, $legacyDb, (int)$legacyArea['id'], $targetAreaId);
      $result['source_area_nombre'] = (string)($legacyArea['nombre'] ?? '');
      $result['target_area_nombre'] = self::areaNombreById($db, $targetAreaId);
      $result['source_mode'] = 'external_legacy_db';
      $result['source_db'] = [
        'host' => (string)($legacyCfg['host'] ?? ''),
        'name' => (string)($legacyCfg['name'] ?? ''),
        'port' => (int)($legacyCfg['port'] ?? 3306),
      ];
      $result['local_candidates_tried'] = $localTried;
      $result['local_target_area_id'] = $targetAreaId;
      $legacyDb->close();

      json([
        'success' => true,
        'message' => 'Migracion desde BD legacy completada.',
        'payload' => $result,
      ]);
    } catch (Throwable $e) {
      json([
        'error' => true,
        'message' => 'Fallo migracion desde Cartera.',
        'detail' => $e->getMessage(),
      ], 500);
    }
  }

  protected static function fetchIndicatorForArea($db, $areaId, $indicatorId = 0, $codigo = '')
  {
    $tableIndicadores = self::indicadoresTable();
    $idCol = self::tableIdColumn($db, $tableIndicadores);
    $areaId = (int)$areaId;
    $indicatorId = (int)$indicatorId;
    $codigo = strtoupper(trim((string)$codigo));

    if ($indicatorId > 0) {
      $sql = "SELECT *, `{$idCol}` AS id
              FROM `{$tableIndicadores}`
              WHERE `{$idCol}` = {$indicatorId} AND area_id = {$areaId}
              LIMIT 1";
      $res = $db->query($sql);
      if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        if (is_array($row)) return $row;
      }
    }

    if ($codigo !== '') {
      $escCode = $db->real_escape_string($codigo);
      $sql = "SELECT *, `{$idCol}` AS id
              FROM `{$tableIndicadores}`
              WHERE codigo = '{$escCode}' AND area_id = {$areaId}
              LIMIT 1";
      $res = $db->query($sql);
      if ($res instanceof mysqli_result) {
        $row = $res->fetch_assoc();
        if (is_array($row)) return $row;
      }
    }

    return null;
  }

  protected static function executeLegacySync($db, $areaId, $indicator)
  {
    self::prepareLegacyRuntime($db);

    $code = strtoupper(trim((string)($indicator['codigo'] ?? '')));
    $sourceType = strtolower(trim((string)($indicator['fuente_tipo'] ?? 'manual')));
    $indicatorId = (int)($indicator['id'] ?? 0);

    $register = function ($state, $detail, $sync = [], $errDetail = null) use ($db, $indicator) {
      if (function_exists('registerMacroSyncAttempt')) {
        registerMacroSyncAttempt(
          $db,
          $indicator,
          'api_sync',
          (string)$state,
          (string)$detail,
          $errDetail !== null ? (string)$errDetail : null,
          function_exists('resolveSyncDirectUrl') ? resolveSyncDirectUrl($indicator, is_array($sync) ? $sync : []) : (string)($indicator['fuente_url'] ?? ''),
          is_array($sync) ? (string)($sync['latest_label'] ?? '') : '',
          is_array($sync) ? (int)($sync['inserted'] ?? 0) : 0,
          is_array($sync) ? (int)($sync['updated'] ?? 0) : 0,
          is_array($sync) ? (int)($sync['unchanged'] ?? 0) : 0
        );
      }
    };

    $touchObserved = function ($sync = []) use ($db, $indicatorId, $indicator) {
      if ($indicatorId <= 0 || !function_exists('touchLatestIndicatorObserved')) return;
      $url = is_array($sync) ? (string)($sync['source_url_direct'] ?? ($sync['xlsx_url'] ?? ($sync['data_url'] ?? ($indicator['fuente_url'] ?? '')))) : (string)($indicator['fuente_url'] ?? '');
      touchLatestIndicatorObserved($db, $indicatorId, $url);
    };

    // Indicadores de benchmark por ciudades (flujo cartera).
    if (function_exists('shouldSyncAccessibilityFromBenchmark') && shouldSyncAccessibilityFromBenchmark($code, $sourceType)) {
      $bench = null;
      if ($code === 'DEFICIT_HABITACIONAL_CART' && function_exists('syncDaneEcvDeficitAnnualBenchmark')) {
        $bench = syncDaneEcvDeficitAnnualBenchmark($db, $indicator, 20);
      } elseif ($code === 'SATISFACCION_VIVIENDA_CART' && function_exists('syncDaneEcvSatisfaccionAnnualBenchmark')) {
        $bench = syncDaneEcvSatisfaccionAnnualBenchmark($db, $indicator, 10);
      } elseif ($code === 'VENTAS_VIVIENDAS_CART' && function_exists('syncDaneFiviMunicipalVentasAnnualBenchmark')) {
        $bench = syncDaneFiviMunicipalVentasAnnualBenchmark($db, $indicator, 6);
      }
      if (function_exists('syncAccessibilityCityBenchmarkCartagenaSeries')) {
        $sync = syncAccessibilityCityBenchmarkCartagenaSeries($db, $indicator);
        $touchObserved($sync);
        $state = (bool)($sync['has_primary_scope_rows'] ?? ($sync['has_cartagena_rows'] ?? false)) ? 'ok' : 'warning';
        $detail = 'Benchmark ciudades sincronizado.';
        if (is_array($bench)) {
          $detail .= ' Filas benchmark: ' . (int)($bench['benchmark_rows'] ?? 0) . '.';
        }
        $register($state, $detail, $sync);
        return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
      }
    }

    if ($code === 'ACCESIBILIDAD_VIVIENDA' && function_exists('syncAccessibilityHousingIndicator')) {
      $sync = syncAccessibilityHousingIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'Indice de accesibilidad sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if (function_exists('getDerivedIndicatorSyncSpec')) {
      $spec = getDerivedIndicatorSyncSpec($code);
      if (is_array($spec)) {
        try {
          $sync = syncDerivedIndicatorFromBase($db, (int)$areaId, $indicator, (string)$spec['base_code'], (string)$spec['mode']);
          $touchObserved($sync);
          $changes = (int)($sync['inserted'] ?? 0) + (int)($sync['updated'] ?? 0);
          $state = $changes > 0 ? 'ok' : 'warning';
          $detail = 'Indicador derivado sincronizado.';
          $register($state, $detail, $sync);
          return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
        } catch (Throwable $e) {
          if (function_exists('isDerivedInsufficientDataMessage') && isDerivedInsufficientDataMessage($e->getMessage())) {
            $state = 'warning';
            $detail = 'Derivado pendiente por datos base insuficientes.';
            $register($state, $detail, [], $e->getMessage());
            return ['status' => $state, 'detail' => $detail, 'sync' => []];
          }
          throw $e;
        }
      }
    }

    if ($sourceType === 'manual') {
      $state = 'warning';
      $detail = 'Indicador manual: no aplica sincronizacion automatica.';
      $register($state, $detail, []);
      return ['status' => $state, 'detail' => $detail, 'sync' => []];
    }

    if ($sourceType === 'dane_fivi_mun_xlsx' && function_exists('syncDaneFiviMunicipalCreditosIndicator')) {
      $sync = syncDaneFiviMunicipalCreditosIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'DANE FIVI municipal sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'dane_pib_xlsx' && function_exists('syncDanePibSectorIndicator')) {
      $sync = syncDanePibSectorIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'DANE PIB sectorial sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'dane_ipvn_xlsx' && function_exists('syncDaneIpvnIndicator')) {
      $sync = syncDaneIpvnIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'DANE IPVN sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'dane_elic_xlsx' && function_exists('syncDaneElicLicenciasIndicator')) {
      $sync = syncDaneElicLicenciasIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'DANE ELIC sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'dane_icoced_xlsx' && function_exists('syncDaneIcocedIndicator')) {
      $sync = syncDaneIcocedIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'DANE ICOCED sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'json' && function_exists('syncJsonIndicatorSeries')) {
      $sync = syncJsonIndicatorSeries($db, $indicator);
      if (function_exists('isIpcCityBenchmarkCode') && isIpcCityBenchmarkCode($code) && function_exists('syncDaneIpcCityAnnualBenchmark')) {
        syncDaneIpcCityAnnualBenchmark($db, $indicator, 8);
      }
      if ($code === 'DESIGUALDAD_INGRESOS_CART' && function_exists('syncDanePmGiniCityAnnualBenchmark')) {
        syncDanePmGiniCityAnnualBenchmark($db, $indicator, 20);
      }
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'Fuente JSON sincronizada.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'fred_csv' && function_exists('syncFredCsvIndicatorSeries')) {
      if ($code === 'RIESGO_PAIS' && function_exists('syncCountryRiskSpreadIndicator')) {
        $sync = syncCountryRiskSpreadIndicator($db, $indicator);
      } else {
        $sync = syncFredCsvIndicatorSeries($db, $indicator);
      }
      if ($code === 'INFLACION_IPC_TRIM') {
        $ipcBase = self::fetchIndicatorForArea($db, $areaId, 0, 'IPC_INDICE_TRIM');
        if (is_array($ipcBase) && strtolower(trim((string)($ipcBase['fuente_tipo'] ?? ''))) === 'fred_csv') {
          syncFredCsvIndicatorSeries($db, $ipcBase);
        }
      }
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'Fuente FRED CSV sincronizada.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if ($sourceType === 'banrep_dataserie' && function_exists('syncBanrepDataSerieIndicator')) {
      $sync = syncBanrepDataSerieIndicator($db, $indicator);
      $touchObserved($sync);
      $state = (bool)($sync['has_new_period'] ?? false) ? 'ok' : 'warning';
      $detail = 'BanRep DataSerie sincronizado.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    if (function_exists('extractAutoValue') && function_exists('parsePeriodGuess') && function_exists('upsertMacroValue')) {
      $auto = extractAutoValue($indicator);
      $periodicity = (string)($indicator['periodicidad'] ?? 'mensual');
      [$year, $month, $quarter] = parsePeriodGuess($periodicity, (string)($auto['period'] ?? ''), (string)($auto['date'] ?? ''));
      $value = (float)$auto['value'];
      upsertMacroValue(
        $db,
        $indicatorId,
        $periodicity,
        $year,
        $month,
        $quarter,
        $value,
        is_string($auto['date'] ?? null) ? (string)$auto['date'] : null,
        trim((string)($indicator['fuente_url'] ?? '')),
        'Actualizacion automatica',
        'Actualizado desde fuente web'
      );
      $sync = [
        'inserted' => 0,
        'updated' => 1,
        'unchanged' => 0,
        'latest_label' => function_exists('periodLabel') ? periodLabel($year, $month, $quarter, $periodicity) : (string)$year,
        'has_new_period' => true,
      ];
      $touchObserved($sync);
      $state = 'ok';
      $detail = 'Sincronizacion extractiva completada.';
      $register($state, $detail, $sync);
      return ['status' => $state, 'detail' => $detail, 'sync' => $sync];
    }

    $state = 'warning';
    $detail = 'Tipo de fuente no soportado para sincronizacion.';
    $register($state, $detail, []);
    return ['status' => $state, 'detail' => $detail, 'sync' => []];
  }

  public static function syncIndicator()
  {
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    try {
      $db = db();
      self::prepareLegacyRuntime($db);

      $areaId = self::resolveAreaEconomicaId($db, false);
      if ($areaId <= 0) {
        json(['error' => true, 'message' => 'No se pudo resolver area economica para sincronizar.'], 400);
      }

      $indicatorId = (int)param('indicator_id', 0);
      $codigo = (string)param('codigo', '');
      $indicator = self::fetchIndicatorForArea($db, $areaId, $indicatorId, $codigo);
      if (!is_array($indicator)) {
        json(['error' => true, 'message' => 'Indicador no encontrado para sincronizar.'], 404);
      }

      $result = self::executeLegacySync($db, $areaId, $indicator);
      json([
        'success' => true,
        'area_id' => $areaId,
        'indicator_id' => (int)($indicator['id'] ?? 0),
        'codigo' => (string)($indicator['codigo'] ?? ''),
        'nombre' => (string)($indicator['nombre'] ?? ''),
        'status' => (string)($result['status'] ?? 'ok'),
        'detail' => (string)($result['detail'] ?? ''),
        'sync' => is_array($result['sync'] ?? null) ? $result['sync'] : [],
      ]);
    } catch (Throwable $e) {
      json([
        'error' => true,
        'message' => 'Error al sincronizar indicador.',
        'detail' => $e->getMessage(),
      ], 500);
    }
  }

  public static function syncAll()
  {
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    try {
      $db = db();
      self::prepareLegacyRuntime($db);

      $areaId = self::resolveAreaEconomicaId($db, false);
      if ($areaId <= 0) {
        json(['error' => true, 'message' => 'No se pudo resolver area economica para sincronizacion masiva.'], 400);
      }

      $tableIndicadores = self::indicadoresTable();
      $idCol = self::tableIdColumn($db, $tableIndicadores);
      $sql = "SELECT *, `{$idCol}` AS id
              FROM `{$tableIndicadores}`
              WHERE area_id = {$areaId} AND activo = 1
              ORDER BY orden_vis ASC, nombre ASC";
      $res = $db->query($sql);
      if (!($res instanceof mysqli_result)) {
        json([
          'error' => true,
          'message' => 'No se pudo consultar indicadores para sincronizacion masiva.',
          'detail' => $db->error,
        ], 500);
      }

      $rows = fetch_all_assoc($res);
      $results = [];
      $ok = 0;
      $warning = 0;
      $errors = 0;

      foreach ($rows as $indicator) {
        try {
          $result = self::executeLegacySync($db, $areaId, $indicator);
          $state = (string)($result['status'] ?? 'ok');
          if ($state === 'ok') $ok++;
          elseif ($state === 'warning') $warning++;
          else $errors++;
          $results[] = [
            'indicator_id' => (int)($indicator['id'] ?? 0),
            'codigo' => (string)($indicator['codigo'] ?? ''),
            'nombre' => (string)($indicator['nombre'] ?? ''),
            'status' => $state,
            'detail' => (string)($result['detail'] ?? ''),
            'sync' => is_array($result['sync'] ?? null) ? $result['sync'] : [],
          ];
        } catch (Throwable $e) {
          $errors++;
          $results[] = [
            'indicator_id' => (int)($indicator['id'] ?? 0),
            'codigo' => (string)($indicator['codigo'] ?? ''),
            'nombre' => (string)($indicator['nombre'] ?? ''),
            'status' => 'error',
            'detail' => $e->getMessage(),
            'sync' => [],
          ];
        }
      }

      json([
        'success' => true,
        'area_id' => $areaId,
        'summary' => [
          'total' => count($rows),
          'ok' => $ok,
          'warning' => $warning,
          'error' => $errors,
        ],
        'results' => $results,
      ]);
    } catch (Throwable $e) {
      json([
        'error' => true,
        'message' => 'Error no controlado en sincronizacion masiva.',
        'detail' => $e->getMessage(),
      ], 500);
    }
  }
}
