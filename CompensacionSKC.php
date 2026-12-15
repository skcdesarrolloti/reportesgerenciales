<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Ejecucion.php';
require_once __DIR__ . '/TicketsSla.php';
require_once __DIR__ . '/RevisionesCumplimiento.php';

/**
 * CompensacionSKC.php
 * IntegraciÃƒÂ³n del motor de cÃƒÂ¡lculo SKC (Sistema de CompensaciÃƒÂ³n de Consultores)
 * dentro del backend de Reportes Gerenciales.
 *
 * Rutas:
 *   POST compensacion/calcular        Ã¢â€ â€™ calcula compensaciÃƒÂ³n vÃƒÂ­a engine SKC
 *   GET  compensacion/datos-consultor Ã¢â€ â€™ carga presupuestos + resultados CRM desde DB
 */
class CompensacionSKC
{
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // Mapeo tipo_presupuesto (BD) Ã¢â€ â€™ clave frontend
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  private static $TIPO_A_SKC = [
    // colocaciÃƒÂ³n en valores
    'colocacion_valores'           => 'ppto_coloc_val_mes',
    'valores'                      => 'ppto_coloc_val_mes',
    'colocacion en valores'        => 'ppto_coloc_val_mes',
    'colocaciones en valores'      => 'ppto_coloc_val_mes',
    'colocaciones'                 => 'ppto_coloc_val_mes',
    'colocacion valores'           => 'ppto_coloc_val_mes',
    'colocacion en valores mes'    => 'ppto_coloc_val_mes',
    // captaciones
    'captaciones'                  => 'ppto_captaciones_cant',
    'captacion'                    => 'ppto_captaciones_cant',
    'captaciones efectivas'        => 'ppto_captaciones_cant',
    // precaptaciones
    'precaptaciones'               => 'ppto_precaptaciones',
    'precaptacion'                 => 'ppto_precaptaciones',
    'pre-captaciones'              => 'ppto_precaptaciones',
    // avisos
    'avisos'                       => 'ppto_avisos',
    'avisos nuevos'                => 'ppto_avisos',
    'avisos nuevos colocados'      => 'ppto_avisos',
    // actualizaciones
    'actualizaciones'              => 'ppto_actualizaciones',
    'tasa de actualizaciones'      => 'ppto_actualizaciones',
    'actualizaciones inmuebles'    => 'ppto_actualizaciones',
    // nÃƒÂºmero de negocios
    'num_negocios'                 => 'ppto_num_negocios',
    'negocios'                     => 'ppto_num_negocios',
    'numero de negocios'           => 'ppto_num_negocios',
    'numero de negocios colocados' => 'ppto_num_negocios',
    '# negocios'                   => 'ppto_num_negocios',
    'numero de negocios (contratos)' => 'ppto_num_negocios',
    // estudios aseguradoras / oferta
    'oferta'                       => 'ppto_oferta',
    'oferta inmobiliaria'          => 'ppto_oferta',
    'estudios a la aseguradora'    => 'ppto_oferta',
    'estudios aseguradora'         => 'ppto_oferta',
    'estudios aseguradoras'        => 'ppto_oferta',
    '# estudios aseguradoras'      => 'ppto_oferta',
    // club PPH / VinculaciÃƒÂ³n
    'pph'                          => 'ppto_pph',
    'club_pph'                     => 'ppto_pph',
    'club pph'                     => 'ppto_pph',
    'vinculacion pph'              => 'ppto_pph',
    'club pph vinculacion'         => 'ppto_pph',
    // pre-captaciones + PPH combinado
    'precapt_pph'                  => 'ppto_precapt_pph',
    'precaptaciones_pph'           => 'ppto_precapt_pph',
    'precaptaciones pph'           => 'ppto_precapt_pph',
    'precaptaciones y club pph'    => 'ppto_precapt_pph',
  ];

  // Compatibilidad legacy: fuente(key) -> claves histÃƒÂ³ricas de payload.
  private static $FUENTE_A_LEGACY = [
    'negocios_valor'    => ['ppto' => 'ppto_coloc_val_mes',      'real' => 'res_coloc_val_mes'],
    'negocios_cantidad' => ['ppto' => 'ppto_num_negocios',       'real' => 'res_num_negocios'],
    'captaciones'       => ['ppto' => 'ppto_captaciones_cant',   'real' => 'res_capt_efectivas'],
    'precaptaciones'    => ['ppto' => 'ppto_precaptaciones',     'real' => 'res_precaptaciones'],
    'club_pph'          => ['ppto' => 'ppto_pph',                'real' => 'res_pph'],
    'estudios'          => ['ppto' => 'ppto_oferta',             'real' => 'res_oferta'],
    'estudios_valor'    => ['ppto' => 'ppto_oferta',             'real' => 'res_oferta'],
    'actualizaciones'   => ['ppto' => 'ppto_actualizaciones',    'real' => 'res_actualizaciones'],
  ];

  // Nombres de meses en espaÃƒÂ±ol (abreviados) Ã¢â€ â€™ nÃƒÂºmero
  private static $MESES_ABREV = [
    'ene' => 1,
    'feb' => 2,
    'mar' => 3,
    'abr' => 4,
    'may' => 5,
    'jun' => 6,
    'jul' => 7,
    'ago' => 8,
    'sep' => 9,
    'oct' => 10,
    'nov' => 11,
    'dic' => 12,
    'enero' => 1,
    'febrero' => 2,
    'marzo' => 3,
    'abril' => 4,
    'mayo' => 5,
    'junio' => 6,
    'julio' => 7,
    'agosto' => 8,
    'septiembre' => 9,
    'octubre' => 10,
    'noviembre' => 11,
    'diciembre' => 12,
  ];

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // POST compensacion/calcular
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function calcular(): void
  {
    // Leer body JSON o form-urlencoded desde php://input
    $body = [];
    $raw  = file_get_contents('php://input');
    if ($raw !== false && strlen($raw) > 0) {
      $decoded = json_decode($raw, true);
      if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $body = $decoded;
      } else {
        parse_str($raw, $body);
      }
    }

    // Mezclar GET + POST + body (body tiene prioridad)
    $request = array_merge($_GET, $_POST, $body);

    // Forzar formato JSON Ã¢â‚¬â€ el motor SKC lo necesita para devolver array
    $request['format'] = 'json';

    // Resolver directorio SKC (hermano del directorio actual)
    $skcDir = realpath(__DIR__ . '/../skc');
    if ($skcDir === false || !is_dir($skcDir)) {
      json([
        'ok'    => false,
        'error' => 'Directorio SKC no encontrado. Ruta esperada: ' . __DIR__ . '/../skc',
      ], 500);
      return;
    }

    // Cargar dependencias del motor SKC
    // Orden importante: ResponseCapture primero (define respond()), luego Calculator
    $responseCapturePath = $skcDir . '/app/Support/ResponseCapture.php';
    $calculatorPath      = $skcDir . '/app/Models/CompensationCalculator.php';

    if (!file_exists($responseCapturePath) || !file_exists($calculatorPath)) {
      json([
        'ok'    => false,
        'error' => 'Archivos del motor SKC no encontrados.',
        'skc_dir' => $skcDir,
      ], 500);
      return;
    }

    require_once $responseCapturePath;
    require_once $calculatorPath;

    // Llamar directamente al Calculator (evita el Controller que hace echo/header)
    try {
      $calculator = new CompensationCalculator();
      $result     = $calculator->calculate($request);
    } catch (Throwable $e) {
      json([
        'ok'     => false,
        'error'  => 'Error interno en el motor SKC: ' . $e->getMessage(),
        'file'   => basename($e->getFile()),
        'line'   => $e->getLine(),
      ], 500);
      return;
    }

    $statusCode = (int)($result['status'] ?? 200);
    $payload    = is_array($result['payload'] ?? null)
      ? $result['payload']
      : ['ok' => false, 'error' => 'Respuesta invÃƒÂ¡lida del motor SKC.'];

    json($payload, $statusCode);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/datos-consultor
  //   ?id_empleado=X&mes=Ene&year=2026&nombre_funcionario=...
  //
  // Devuelve presupuestos y resultados CRM pre-mapeados a las
  // claves que espera el motor SKC.
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function datosFuncionario(): void
  {
    $db          = db();
    $idRaw       = trim((string) param('id_empleado', ''));  // _ID del funcionario
    $mesParam    = strtolower(trim((string) param('mes', 'ene')));
    $year        = (int) param('year', (int) date('Y'));
    $nombreParam = trim((string) param('nombre_funcionario', ''));

    $mesNum    = self::$MESES_ABREV[$mesParam] ?? 1;
    $safeIdRaw = $db->real_escape_string($idRaw);
    $debugInfo = [];

    // Ã¢â€â‚¬Ã¢â€â‚¬ 0. ResoluciÃƒÂ³n de id_empleado (TEXT) y nombre desde _ID Ã¢â€â‚¬
    // El frontend envÃƒÂ­a _ID (PK bigint). Las tablas de datos usan
    // el campo TEXT id_empleado de wp_jet_cct_funcionarios.
    $tableFuncs   = DB_PREFIX . 'jet_cct_funcionarios';
    $idEmpleado   = $idRaw;   // fallback: usar _ID si no se encuentra el campo TEXT
    $nombreConsultor = $nombreParam;

    $rFunc = $db->query(
      "SELECT `id_empleado`, `nombre` FROM `{$tableFuncs}`
       WHERE `_ID` = {$safeIdRaw} LIMIT 1"
    );
    if ($rFunc && ($fRow = $rFunc->fetch_assoc())) {
      if (!empty($fRow['id_empleado'])) {
        $idEmpleado = (string)$fRow['id_empleado'];
      }
      if ($nombreConsultor === '' && !empty($fRow['nombre'])) {
        $nombreConsultor = (string)$fRow['nombre'];
      }
    }
    $safeId = $db->real_escape_string($idEmpleado);
    $debugInfo['_ID_recibido']  = $idRaw;
    $debugInfo['id_empleado_resuelto'] = $idEmpleado;

    // Ã¢â€â‚¬Ã¢â€â‚¬ 1. PRESUPUESTOS mensual por empleado Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $tablePresupuestos = DB_PREFIX . 'jet_cct_presupuestos';
    $pptosMap  = [];
    $pptosRaw  = [];

    // Tipos que tienen dos filas (cantidad + valor) y mapean a claves SKC distintas.
    // Formato: tipo_key => [ tipo_valor => skcKey ]
    $dualMap = [
      'numero de negocios'             => ['valor' => 'ppto_coloc_val_mes', 'cantidad' => 'ppto_num_negocios'],
      'numero de negocios colocados'   => ['valor' => 'ppto_coloc_val_mes', 'cantidad' => 'ppto_num_negocios'],
      'numero de negocios (contratos)' => ['valor' => 'ppto_coloc_val_mes', 'cantidad' => 'ppto_num_negocios'],
      'negocios'                       => ['valor' => 'ppto_coloc_val_mes', 'cantidad' => 'ppto_num_negocios'],
      '# negocios'                     => ['valor' => 'ppto_coloc_val_mes', 'cantidad' => 'ppto_num_negocios'],
      // Estudios: solo la fila de cantidad importa (# estudios, no valor en pesos)
      'estudios a la aseguradora'      => ['cantidad' => 'ppto_oferta'],
      'estudios aseguradora'           => ['cantidad' => 'ppto_oferta'],
      'estudios aseguradoras'          => ['cantidad' => 'ppto_oferta'],
      '# estudios aseguradoras'        => ['cantidad' => 'ppto_oferta'],
    ];

    $sqlPptos = "SELECT tipo_presupuesto, tipo_valor, cantidad, amount
      FROM `{$tablePresupuestos}`
      WHERE `id_empleado` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
        AND `year`  = {$year}
        AND `month` = {$mesNum}";

    $resPptos = $db->query($sqlPptos);
    if ($resPptos) {
      while ($row = $resPptos->fetch_assoc()) {
        $tipoRaw  = (string)($row['tipo_presupuesto'] ?? '');
        $tipoKey  = strtolower(trim($tipoRaw));
        $tipoValR = strtolower(trim((string)($row['tipo_valor'] ?? 'cantidad')));
        $pptosRaw[] = $tipoRaw;

        // Ã‚Â¿Tiene mapeo dual (cantidad vs valor separados)?
        if (isset($dualMap[$tipoKey])) {
          $skcKey = $dualMap[$tipoKey][$tipoValR] ?? null;
          if ($skcKey === null) continue; // tipo_valor no mapeado Ã¢â€ â€™ ignorar
          $valor = ($tipoValR === 'valor') ? (float)$row['amount'] : (float)$row['cantidad'];
          $pptosMap[$skcKey] = $valor;
          continue;
        }

        // Mapeo simple por tipo_presupuesto
        $skcKey = self::$TIPO_A_SKC[$tipoKey] ?? null;
        if ($skcKey === null) continue;
        $valor = ($tipoValR === 'valor') ? (float)$row['amount'] : (float)$row['cantidad'];
        $pptosMap[$skcKey] = $valor;
      }
    }
    $debugInfo['ppto_sql']      = $sqlPptos;
    $debugInfo['ppto_tipos_bd'] = $pptosRaw;
    $debugInfo['ppto_error']    = $db->error ?: null;

    // Ã¢â€â‚¬Ã¢â€â‚¬ 2. RESULTADOS REALES (mismas tablas que Ejecucion.php) Ã¢â€â‚¬
    $resultados     = [];
    $resultDebug    = [];

    // 2a. Colocaciones en valores + # negocios Ã¢â€ â€™ jet_cct_contratos_arrendamiento
    $tableContratos = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    if (self::tableExists($db, $tableContratos)) {
      $colsC    = self::getColumns($db, $tableContratos);
      $idFieldC = in_array('id_empleado', $colsC) ? 'id_empleado' : 'id_funcionario';
      $dateColC = in_array('fecha_entrega', $colsC) ? 'fecha_entrega'
        : (in_array('fecha', $colsC) ? 'fecha' : null);
      if ($dateColC) {
        $unixC  = self::isUnixColumn($db, $tableContratos, $dateColC);
        $mExprC = $unixC ? "MONTH(FROM_UNIXTIME(`{$dateColC}`))" : "MONTH(`{$dateColC}`)";
        $yExprC = $unixC ? "YEAR(FROM_UNIXTIME(`{$dateColC}`))"  : "YEAR(`{$dateColC}`)";
        $hasAdmin  = in_array('valor_administracion', $colsC);
        $valorExpr = $hasAdmin
          ? '(CAST(COALESCE(`valor_canon`,0) AS DECIMAL(18,2)) + CAST(COALESCE(`valor_administracion`,0) AS DECIMAL(18,2)))'
          : 'CAST(COALESCE(`valor_canon`,0) AS DECIMAL(18,2))';
        $sqlC = "SELECT COALESCE(SUM({$valorExpr}),0) AS total_valor, COUNT(*) AS total_count
          FROM `{$tableContratos}`
          WHERE `{$idFieldC}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExprC} = {$mesNum}
            AND {$yExprC} = {$year}";
        $resC = $db->query($sqlC);
        if ($resC) {
          $rowC = $resC->fetch_assoc();
          $resultados['res_coloc_val_mes'] = (float)($rowC['total_valor'] ?? 0);
          $resultados['res_num_negocios']  = (float)($rowC['total_count'] ?? 0);
          $resultDebug['contratos']        = $rowC;
          $resultDebug['contratos_sql']    = $sqlC;
        } else {
          $resultDebug['contratos_error'] = $db->error;
        }
      }
    } else {
      $resultDebug['contratos'] = 'tabla no existe';
    }

    // 2b. Captaciones + Avisos nuevos Ã¢â€ â€™ jet_cct_inmuebles (igual que Ejecucion::Captaciones)
    //     fecha_publicacion es UNIX timestamp (confirmado por Ejecucion.php usando FROM_UNIXTIME)
    $tableInmuebles = DB_PREFIX . 'jet_cct_inmuebles';
    if (self::tableExists($db, $tableInmuebles)) {
      $colsI    = self::getColumns($db, $tableInmuebles);
      $idFieldI = in_array('id_funcionario', $colsI) ? 'id_funcionario' : 'id_empleado';
      if (in_array('fecha_publicacion', $colsI)) {
        $unixI  = self::isUnixColumn($db, $tableInmuebles, 'fecha_publicacion');
        $mExprI = $unixI ? 'MONTH(FROM_UNIXTIME(`fecha_publicacion`))' : 'MONTH(`fecha_publicacion`)';
        $yExprI = $unixI ? 'YEAR(FROM_UNIXTIME(`fecha_publicacion`))'  : 'YEAR(`fecha_publicacion`)';

        // Captaciones efectivas: filtrar por tipo_captacion='nueva' (igual que Ejecucion.php)
        // Si la columna no existe, usar tipo_negocio LIKE como fallback
        $hasTipoCapt = in_array('tipo_captacion', $colsI);
        $filtroCapt  = $hasTipoCapt
          ? " AND LOWER(COALESCE(`tipo_captacion`,'')) = 'nueva'"
          : " AND LOWER(COALESCE(`tipo_negocio`,'')) LIKE '%captac%' AND LOWER(COALESCE(`tipo_negocio`,'')) NOT LIKE '%precaptac%'";
        $sqlCapt = "SELECT COUNT(*) AS total FROM `{$tableInmuebles}`
          WHERE `{$idFieldI}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExprI} = {$mesNum}
            AND {$yExprI} = {$year}{$filtroCapt}";
        $resCapt = $db->query($sqlCapt);
        if ($resCapt) {
          $resultados['res_capt_efectivas'] = (float)($resCapt->fetch_assoc()['total'] ?? 0);
        }

        // Avisos nuevos: inmuebles que NO son captaciones ni precaptaciones
        $filtroAvisos = in_array('tipo_negocio', $colsI)
          ? " AND LOWER(COALESCE(`tipo_negocio`,'')) NOT LIKE '%captac%'" : '';
        $sqlAvisos = "SELECT COUNT(*) AS total FROM `{$tableInmuebles}`
          WHERE `{$idFieldI}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExprI} = {$mesNum}
            AND {$yExprI} = {$year}{$filtroAvisos}";
        $resAvisos = $db->query($sqlAvisos);
        if ($resAvisos) {
          $resultados['res_avisos_nuevos'] = (float)($resAvisos->fetch_assoc()['total'] ?? 0);
        }
        $resultDebug['inmuebles_capt_sql'] = $sqlCapt;
        $resultDebug['inmuebles_avisos_sql'] = $sqlAvisos;
      }
    } else {
      $resultDebug['inmuebles'] = 'tabla no existe';
    }

    // 2c. Precaptaciones Ã¢â€ â€™ jet_cct_precaptaciones (igual que Ejecucion::Precaptaciones)
    //     fecha puede ser UNIX timestamp (int) o DATE
    $tablePrecapt = DB_PREFIX . 'jet_cct_precaptaciones';
    if (self::tableExists($db, $tablePrecapt)) {
      $colsPre    = self::getColumns($db, $tablePrecapt);
      $idFieldPre = in_array('id_empleado', $colsPre) ? 'id_empleado' : 'id_funcionario';
      if (in_array('fecha', $colsPre)) {
        $useUnix = self::isUnixColumn($db, $tablePrecapt, 'fecha');
        $mExpr   = $useUnix ? 'MONTH(FROM_UNIXTIME(`fecha`))' : 'MONTH(`fecha`)';
        $yExpr   = $useUnix ? 'YEAR(FROM_UNIXTIME(`fecha`))'  : 'YEAR(`fecha`)';
        $sqlPre  = "SELECT COUNT(*) AS total FROM `{$tablePrecapt}`
          WHERE `{$idFieldPre}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExpr} = {$mesNum}
            AND {$yExpr} = {$year}";
        $resPre = $db->query($sqlPre);
        if ($resPre) {
          $resultados['res_precaptaciones'] = (float)($resPre->fetch_assoc()['total'] ?? 0);
        }
        $resultDebug['precapt_sql'] = $sqlPre;
      }
    } else {
      $resultDebug['precaptaciones'] = 'tabla no existe';
    }

    // 2d. Club PPH Ã¢â€ â€™ jet_cct_club_pph (igual que Ejecucion::Club PPH)
    $tablePph = DB_PREFIX . 'jet_cct_club_pph';
    if (self::tableExists($db, $tablePph)) {
      $colsPph    = self::getColumns($db, $tablePph);
      $idFieldPph = in_array('id_empleado', $colsPph) ? 'id_empleado' : 'id_funcionario';
      if (in_array('fecha', $colsPph)) {
        $useUnix = self::isUnixColumn($db, $tablePph, 'fecha');
        $mExpr   = $useUnix ? 'MONTH(FROM_UNIXTIME(`fecha`))' : 'MONTH(`fecha`)';
        $yExpr   = $useUnix ? 'YEAR(FROM_UNIXTIME(`fecha`))'  : 'YEAR(`fecha`)';
        $sqlPph  = "SELECT COUNT(*) AS total FROM `{$tablePph}`
          WHERE `{$idFieldPph}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExpr} = {$mesNum}
            AND {$yExpr} = {$year}";
        $resPph = $db->query($sqlPph);
        if ($resPph) {
          $resultados['res_pph'] = (float)($resPph->fetch_assoc()['total'] ?? 0);
        }
        $resultDebug['pph_sql'] = $sqlPph;
      }
    } else {
      $resultDebug['pph'] = 'tabla no existe';
    }

    // 2e. Estudios aseguradoras Ã¢â€ â€™ jet_cct_estudios_aseguradoras
    $tableEst = DB_PREFIX . 'jet_cct_estudios_aseguradoras';
    if (self::tableExists($db, $tableEst)) {
      $colsEst    = self::getColumns($db, $tableEst);
      $idFieldEst = in_array('id_empleado', $colsEst) ? 'id_empleado' : 'id_funcionario';
      if (in_array('fecha', $colsEst)) {
        $useUnix = self::isUnixColumn($db, $tableEst, 'fecha');
        $mExpr   = $useUnix ? 'MONTH(FROM_UNIXTIME(`fecha`))' : 'MONTH(`fecha`)';
        $yExpr   = $useUnix ? 'YEAR(FROM_UNIXTIME(`fecha`))'  : 'YEAR(`fecha`)';
        $sqlEst  = "SELECT COUNT(*) AS total FROM `{$tableEst}`
          WHERE `{$idFieldEst}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExpr} = {$mesNum}
            AND {$yExpr} = {$year}";
        $resEst = $db->query($sqlEst);
        if ($resEst) {
          $resultados['res_oferta'] = (float)($resEst->fetch_assoc()['total'] ?? 0);
        }
      }
    }

    // 2f. Actualizaciones Ã¢â€ â€™ jet_cct_actualizaciones (id_funcionario, fecha puede ser DATE o UNIX)
    $tableAct = DB_PREFIX . 'jet_cct_actualizaciones';
    if (self::tableExists($db, $tableAct)) {
      $colsAct    = self::getColumns($db, $tableAct);
      $idFieldAct = in_array('id_funcionario', $colsAct) ? 'id_funcionario' : 'id_empleado';
      if (in_array('fecha', $colsAct)) {
        $unixAct  = self::isUnixColumn($db, $tableAct, 'fecha');
        $mExprAct = $unixAct ? 'MONTH(FROM_UNIXTIME(`fecha`))' : 'MONTH(`fecha`)';
        $yExprAct = $unixAct ? 'YEAR(FROM_UNIXTIME(`fecha`))'  : 'YEAR(`fecha`)';
        $sqlAct = "SELECT COUNT(*) AS total FROM `{$tableAct}`
          WHERE `{$idFieldAct}` COLLATE utf8mb4_unicode_520_ci = '{$safeId}'
            AND {$mExprAct} = {$mesNum}
            AND {$yExprAct} = {$year}";
        $resAct = $db->query($sqlAct);
        if ($resAct) {
          $resultados['res_actualizaciones'] = (float)($resAct->fetch_assoc()['total'] ?? 0);
        }
        $resultDebug['act_sql'] = $sqlAct;
      }
    } else {
      $resultDebug['actualizaciones'] = 'tabla no existe';
    }

    // 3) UnificaciÃƒÂ³n con configuraciÃƒÂ³n global (__fuentes + Ejecucion::mensualTipoData)
    //    Si existen fuentes configuradas, se sobreescriben las claves legacy equivalentes.
    $calcCfg = self::calcularDesdeFuentesConfig($db, $idEmpleado, $mesNum, $year);
    if (!empty($calcCfg['presupuestos']) && is_array($calcCfg['presupuestos'])) {
      foreach ($calcCfg['presupuestos'] as $k => $v) {
        $pptosMap[$k] = (float) $v;
      }
    }
    if (!empty($calcCfg['resultados']) && is_array($calcCfg['resultados'])) {
      foreach ($calcCfg['resultados'] as $k => $v) {
        $resultados[$k] = (float) $v;
      }
    }
    $debugInfo['fuentes_config'] = $calcCfg['debug'] ?? [];

    json([
      'success'          => true,
      'id_empleado'      => $idEmpleado,
      'nombre_consultor' => $nombreConsultor,
      'mes'              => self::mesNumAAbrev($mesNum),
      'mes_num'          => $mesNum,
      'year'             => $year,
      'presupuestos'     => $pptosMap,
      'resultados'       => array_filter($resultados, fn($v) => $v !== null),
      'fuentes'          => $calcCfg['fuentes'] ?? [],
      'debug'            => array_merge($debugInfo, ['resultados' => $resultDebug]),
    ]);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ helpers privados Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬

  /**
   * Cuenta registros en una tabla con filtros alternativos (OR).
   * Retorna null si la tabla no existe o no se puede consultar.
   */
  private static function contarRegistros(
    \mysqli $db,
    string  $table,
    int     $idEmpleado,
    int     $mes,
    int     $year,
    array   $extraFilters,  // condiciones OR adicionales
    string  $campoFuncionario = 'id_funcionario',
    string  $campoFecha       = 'fecha_publicacion'
  ): ?float {
    if (!self::tableExists($db, $table)) return null;

    // Verificar columnas disponibles
    $cols = self::getColumns($db, $table);
    if (!in_array($campoFuncionario, $cols) || !in_array($campoFecha, $cols)) {
      return null;
    }

    $where = [
      "`{$campoFuncionario}` = {$idEmpleado}",
      "MONTH(`{$campoFecha}`) = {$mes}",
      "YEAR(`{$campoFecha}`)  = {$year}",
    ];

    if (count($extraFilters) > 0) {
      $orPart = implode(' OR ', $extraFilters);
      $where[] = "({$orPart})";
    }

    $sql = "SELECT COUNT(*) AS total FROM `{$table}` WHERE " . implode(' AND ', $where);
    $res = $db->query($sql);
    if (!$res) return null;

    $row = $res->fetch_assoc();
    return isset($row['total']) ? (float)$row['total'] : null;
  }

  private static function tableExists(\mysqli $db, string $table): bool
  {
    $esc = $db->real_escape_string($table);
    $res = $db->query("SHOW TABLES LIKE '{$esc}'");
    return $res !== false && $res->num_rows > 0;
  }

  private static function getColumns(\mysqli $db, string $table): array
  {
    $cols = [];
    $res  = $db->query("SHOW COLUMNS FROM `{$table}`");
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $cols[] = $row['Field'];
      }
    }
    return $cols;
  }

  /**
   * Detecta si una columna es UNIX timestamp (int/bigint) vs DATE/DATETIME.
   * Devuelve true si debe usarse FROM_UNIXTIME().
   */
  private static function isUnixColumn(\mysqli $db, string $table, string $col): bool
  {
    $escCol = $db->real_escape_string($col);
    $res    = $db->query("SHOW COLUMNS FROM `{$table}` LIKE '{$escCol}'");
    if (!$res) return true; // asumir unix por defecto
    $info   = $res->fetch_assoc();
    $type   = strtolower($info['Type'] ?? '');
    return strpos($type, 'date') === false && strpos($type, 'time') === false;
  }

  private static function normalizeTipoKey(string $value): string
  {
    $txt = trim($value);
    if ($txt === '') return '';
    if (function_exists('iconv')) {
      $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $txt);
      if (is_string($ascii) && $ascii !== '') $txt = $ascii;
    }
    $txt = strtolower($txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim((string) $txt);
  }

  private static function toBool($value, bool $default = false): bool
  {
    if (is_bool($value)) return $value;
    $raw = strtolower(trim((string) $value));
    if ($raw === '') return $default;
    if (in_array($raw, ['1', 'true', 'si', 'yes', 'on', 'activo'], true)) return true;
    if (in_array($raw, ['0', 'false', 'no', 'off', 'inactivo'], true)) return false;
    return $default;
  }

  private static function loadConfigPerfil(\mysqli $db, string $perfil)
  {
    self::ensureConfigTable($db);
    $table = DB_PREFIX . 'jet_cct_compensacion_config';
    $safePerfil = $db->real_escape_string($perfil);
    $sql = "SELECT `variables` FROM `{$table}` WHERE `perfil` = '{$safePerfil}' LIMIT 1";
    $res = $db->query($sql);
    if (!$res) return null;
    $row = $res->fetch_assoc();
    if (!$row || !isset($row['variables'])) return null;
    $decoded = json_decode((string) $row['variables'], true);
    return is_array($decoded) ? $decoded : null;
  }

  private static function resolveLegacyKeys(string $fuenteKey, string $tipo, string $tipoValor): array
  {
    $fuenteKeyNorm = strtolower(trim($fuenteKey));
    if ($fuenteKeyNorm !== '' && isset(self::$FUENTE_A_LEGACY[$fuenteKeyNorm])) {
      return self::$FUENTE_A_LEGACY[$fuenteKeyNorm];
    }

    $tipoKey = self::normalizeTipoKey($tipo);
    $pptoKey = self::$TIPO_A_SKC[$tipoKey] ?? null;
    $realKey = null;

    if ($tipoKey === 'numero de negocios') {
      $realKey = ($tipoValor === 'valor') ? 'res_coloc_val_mes' : 'res_num_negocios';
    } elseif ($tipoKey === 'captaciones') {
      $realKey = 'res_capt_efectivas';
    } elseif ($tipoKey === 'precaptaciones') {
      $realKey = 'res_precaptaciones';
    } elseif ($tipoKey === 'club pph') {
      $realKey = 'res_pph';
    } elseif ($tipoKey === 'estudios a la aseguradora') {
      $realKey = 'res_oferta';
    } elseif ($tipoKey === 'actualizaciones') {
      $realKey = 'res_actualizaciones';
    } elseif ($tipoKey === 'tareas asignadas en arriendo') {
      $realKey = 'res_tareas_arriendo';
    } elseif ($tipoKey === 'tareas asignadas en ventas') {
      $realKey = 'res_tareas_ventas';
    } elseif ($tipoKey === 'oferta inmobiliaria') {
      $realKey = 'res_oferta_inmobiliaria';
    }

    return ['ppto' => $pptoKey, 'real' => $realKey];
  }

  private static function calcularDesdeFuentesConfig(\mysqli $db, string $idEmpleado, int $mesNum, int $year): array
  {
    $fuentesRaw = self::loadConfigPerfil($db, '__fuentes');
    if (is_array($fuentesRaw) && isset($fuentesRaw['items']) && is_array($fuentesRaw['items'])) {
      $fuentes = $fuentesRaw['items'];
    } else {
      $fuentes = is_array($fuentesRaw) ? $fuentesRaw : [];
    }

    $presupuestos = [];
    $resultados = [];
    $fuentesOut = [];
    $debug = [
      'fuentes_total' => count($fuentes),
      'fuentes_aplicadas' => [],
      'fuentes_omitidas' => [],
      'errores' => [],
    ];

    foreach ($fuentes as $row) {
      if (!is_array($row)) continue;

      $fuenteKey = trim((string) ($row['key'] ?? ''));
      $tipo = trim((string) ($row['ejecTipo'] ?? ''));
      $historialTipo = trim((string) ($row['historialTipo'] ?? ''));

      if ($fuenteKey === '' || $tipo === '') {
        $debug['fuentes_omitidas'][] = [
          'key' => $fuenteKey,
          'motivo' => 'sin key o sin ejecTipo',
        ];
        continue;
      }
      if ($historialTipo !== '') {
        $debug['fuentes_omitidas'][] = [
          'key' => $fuenteKey,
          'motivo' => 'fuente historial',
        ];
        continue;
      }

      $tipoValorRaw = strtolower(trim((string) ($row['ejecTipoValor'] ?? '')));
      $tipoValor = ($tipoValorRaw === 'valor' || $tipoValorRaw === 'cantidad') ? $tipoValorRaw : '';
      $useAcumulado = self::toBool($row['useAcumulado'] ?? false, false);

      $calc = Ejecucion::mensualTipoData($year, $tipo, $tipoValor, $idEmpleado, false, false);
      if (!(is_array($calc) && !empty($calc['success']) && !empty($calc['payload']))) {
        $debug['errores'][] = [
          'key' => $fuenteKey,
          'tipo' => $tipo,
          'tipo_valor' => $tipoValor,
          'detail' => $calc,
        ];
        continue;
      }

      $items = is_array($calc['payload']['items'] ?? null) ? $calc['payload']['items'] : [];
      $meta = 0.0;
      $real = 0.0;

      if ($useAcumulado) {
        foreach ($items as $it) {
          $month = (int) ($it['month'] ?? 0);
          if ($month < 1 || $month > $mesNum) continue;
          $meta += (float) ($it['meta'] ?? 0);
          $real += (float) ($it['ejecutado'] ?? 0);
        }
      } else {
        foreach ($items as $it) {
          $month = (int) ($it['month'] ?? 0);
          if ($month !== $mesNum) continue;
          $meta = (float) ($it['meta'] ?? 0);
          $real = (float) ($it['ejecutado'] ?? 0);
          break;
        }
      }

      $fuentesOut[$fuenteKey] = [
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor !== '' ? $tipoValor : 'cantidad',
        'use_acumulado' => $useAcumulado,
        'meta' => $meta,
        'real' => $real,
      ];

      $legacy = self::resolveLegacyKeys($fuenteKey, $tipo, $tipoValor);
      $pptoKey = $legacy['ppto'] ?? null;
      $realKey = $legacy['real'] ?? null;

      if (is_string($pptoKey) && $pptoKey !== '') {
        $presupuestos[$pptoKey] = $meta;
      }
      if (is_string($realKey) && $realKey !== '') {
        $resultados[$realKey] = $real;
      }

      $debug['fuentes_aplicadas'][] = [
        'key' => $fuenteKey,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
        'use_acumulado' => $useAcumulado,
        'meta' => $meta,
        'real' => $real,
        'legacy_keys' => $legacy,
      ];
    }

    return [
      'presupuestos' => $presupuestos,
      'resultados' => $resultados,
      'fuentes' => $fuentesOut,
      'debug' => $debug,
    ];
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/variables?perfil=consultor
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function getVariables(): void
  {
    $db     = db();
    $perfil = trim((string) param('perfil', 'consultor'));
    $safePerfil = $db->real_escape_string($perfil);
    $table  = DB_PREFIX . 'jet_cct_compensacion_config';

    self::ensureConfigTable($db);

    $res = $db->query(
      "SELECT `variables` FROM `{$table}` WHERE `perfil` = '{$safePerfil}' LIMIT 1"
    );

    if ($res && ($row = $res->fetch_assoc()) && !empty($row['variables'])) {
      $vars = json_decode($row['variables'], true);
      json(['success' => true, 'perfil' => $perfil, 'variables' => $vars]);
    } else {
      json(['success' => true, 'perfil' => $perfil, 'variables' => null]);
    }
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // POST compensacion/variables
  // body JSON: { perfil: string, variables: array }
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function saveVariables(): void
  {
    $db   = db();
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw ?: '', true) ?? [];

    $perfil    = trim((string)($body['perfil'] ?? ''));
    $variables = $body['variables'] ?? null;

    if ($perfil === '' || !is_array($variables)) {
      json(['success' => false, 'message' => 'ParÃƒÂ¡metros invÃƒÂ¡lidos'], 400);
      return;
    }

    self::ensureConfigTable($db);

    $table      = DB_PREFIX . 'jet_cct_compensacion_config';
    $safePerfil = $db->real_escape_string($perfil);
    $safeVars   = $db->real_escape_string(json_encode($variables, JSON_UNESCAPED_UNICODE));

    $sql = "INSERT INTO `{$table}` (`perfil`, `variables`, `updated_at`)
            VALUES ('{$safePerfil}', '{$safeVars}', NOW())
            ON DUPLICATE KEY UPDATE
              `variables`  = VALUES(`variables`),
              `updated_at` = NOW()";

    if (!$db->query($sql)) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    json(['success' => true, 'perfil' => $perfil]);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // POST compensacion/resultado
  //   body JSON: { id_empleado, perfil, year, mes_num, mes_abrev,
  //               base_colocacion, tasa_final, tasa_bruta, castigo,
  //               valor_compensar, minutos_tardanza, variables }
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function saveResultado(): void
  {
    $db   = db();
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw ?: '', true) ?? [];

    $idEmpleado  = trim((string)($body['id_empleado'] ?? ''));
    $perfil      = trim((string)($body['perfil']      ?? 'consultor'));
    $year        = (int)($body['year']    ?? date('Y'));
    $mesNum      = (int)($body['mes_num'] ?? 1);
    $mesAbrev    = $db->real_escape_string(trim((string)($body['mes_abrev'] ?? 'Ene')));
    $base        = (float)($body['base_colocacion'] ?? 0);
    $devoluciones = (float)($body['devoluciones_terceros'] ?? 0);
    $tasaFinal   = (float)($body['tasa_final']      ?? 0);
    $tasaBruta   = (float)($body['tasa_bruta']      ?? 0);
    $castigo     = (float)($body['castigo']         ?? 0);
    $valorComp   = (float)($body['valor_compensar'] ?? 0);
    $valorNeto   = (float)($body['valor_neto_pago'] ?? 0);
    $valorProv   = (float)($body['valor_provision_prestaciones'] ?? 0);
    $minutos     = (int)($body['minutos_tardanza']  ?? 0);
    $varsJson    = $db->real_escape_string(
      json_encode($body['variables'] ?? [], JSON_UNESCAPED_UNICODE)
    );
    $prestJson   = $db->real_escape_string(
      json_encode($body['prestaciones_desglose'] ?? [], JSON_UNESCAPED_UNICODE)
    );
    $pdfBase64Raw = trim((string)($body['pdf_base64'] ?? ''));
    if (strpos($pdfBase64Raw, ',') !== false) {
      $parts = explode(',', $pdfBase64Raw, 2);
      $pdfBase64Raw = trim($parts[1] ?? '');
    }
    $pdfBinary = $pdfBase64Raw !== '' ? base64_decode($pdfBase64Raw, true) : false;
    $hasPdf = is_string($pdfBinary) && substr($pdfBinary, 0, 4) === '%PDF';
    $pdfBase64Sql = $hasPdf ? "'" . $db->real_escape_string(base64_encode($pdfBinary)) . "'" : "NULL";
    $pdfFilenameRaw = trim((string)($body['pdf_filename'] ?? 'compensacion.pdf'));
    $pdfFilenameRaw = preg_replace('/[^A-Za-z0-9._-]+/', '_', $pdfFilenameRaw);
    if ($pdfFilenameRaw === '' || !preg_match('/\.pdf$/i', $pdfFilenameRaw)) {
      $pdfFilenameRaw = 'compensacion.pdf';
    }
    $pdfFilenameSql = $hasPdf ? "'" . $db->real_escape_string($pdfFilenameRaw) . "'" : "NULL";
    $pdfMimeSql = $hasPdf ? "'application/pdf'" : "NULL";
    $pdfMejoraSql = $hasPdf
      ? "'" . $db->real_escape_string(trim((string)($body['pdf_mejora_texto'] ?? ''))) . "'"
      : "NULL";
    $pdfGeneradoSql = $hasPdf ? "NOW()" : "NULL";

    if ($idEmpleado === '' || $perfil === '') {
      json(['success' => false, 'message' => 'ParÃƒÂ¡metros invÃƒÂ¡lidos'], 400);
      return;
    }

    self::ensureResultadosTable($db);
    $table      = DB_PREFIX . 'jet_cct_compensacion_resultados';
    $safeId     = $db->real_escape_string($idEmpleado);
    $safePerfil = $db->real_escape_string($perfil);

    $sql = "INSERT INTO `{$table}`
              (`id_empleado`, `perfil`, `year`, `mes_num`, `mes_abrev`,
               `base_colocacion`, `devoluciones_terceros`, `tasa_final`, `tasa_bruta`, `castigo`,
               `valor_compensar`, `valor_neto_pago`, `valor_provision_prestaciones`,
               `prestaciones_desglose`, `minutos_tardanza`, `variables_snapshot`,
               `pdf_filename`, `pdf_mime`, `pdf_base64`, `pdf_mejora_texto`, `pdf_generado_en`,
               `guardado_en`)
            VALUES
              ('{$safeId}', '{$safePerfil}', {$year}, {$mesNum}, '{$mesAbrev}',
               {$base}, {$devoluciones}, {$tasaFinal}, {$tasaBruta}, {$castigo},
               {$valorComp}, {$valorNeto}, {$valorProv},
               '{$prestJson}', {$minutos}, '{$varsJson}',
               {$pdfFilenameSql}, {$pdfMimeSql}, {$pdfBase64Sql}, {$pdfMejoraSql}, {$pdfGeneradoSql},
               NOW())
            ON DUPLICATE KEY UPDATE
              `mes_abrev`                    = VALUES(`mes_abrev`),
              `base_colocacion`              = VALUES(`base_colocacion`),
              `devoluciones_terceros`        = VALUES(`devoluciones_terceros`),
              `tasa_final`                   = VALUES(`tasa_final`),
              `tasa_bruta`                   = VALUES(`tasa_bruta`),
              `castigo`                      = VALUES(`castigo`),
              `valor_compensar`              = VALUES(`valor_compensar`),
              `valor_neto_pago`              = VALUES(`valor_neto_pago`),
              `valor_provision_prestaciones` = VALUES(`valor_provision_prestaciones`),
              `prestaciones_desglose`        = VALUES(`prestaciones_desglose`),
              `minutos_tardanza`             = VALUES(`minutos_tardanza`),
              `variables_snapshot`           = VALUES(`variables_snapshot`),
              `pdf_filename`                  = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_filename`, VALUES(`pdf_filename`)),
              `pdf_mime`                      = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_mime`, VALUES(`pdf_mime`)),
              `pdf_base64`                    = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_base64`, VALUES(`pdf_base64`)),
              `pdf_mejora_texto`              = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_mejora_texto`, VALUES(`pdf_mejora_texto`)),
              `pdf_generado_en`               = IF(VALUES(`pdf_base64`) IS NULL OR VALUES(`pdf_base64`) = '', `pdf_generado_en`, VALUES(`pdf_generado_en`)),
              `guardado_en`                  = NOW()";

    if (!$db->query($sql)) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    json([
      'success'    => true,
      'id_empleado' => $idEmpleado,
      'perfil'     => $perfil,
      'year'       => $year,
      'mes_num'    => $mesNum
    ]);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/historial
  //   ?id_empleado=X&perfil=Y&year=Z  (year=0 Ã¢â€ â€™ todos)
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function getHistorial(): void
  {
    $db         = db();
    $idEmpleado = trim((string) param('id_empleado', ''));
    $perfil     = trim((string) param('perfil', 'consultor'));
    $year       = (int) param('year', 0);
    if ($idEmpleado === '') {
      json(['success' => false, 'message' => 'id_empleado requerido'], 400);
      return;
    }

    self::ensureResultadosTable($db);
    $table      = DB_PREFIX . 'jet_cct_compensacion_resultados';
    $safeId     = $db->real_escape_string($idEmpleado);
    $safePerfil = $db->real_escape_string($perfil);

    $where = "WHERE `id_empleado` = '{$safeId}' AND `perfil` = '{$safePerfil}'";
    if ($year > 0) {
      $where .= " AND `year` = {$year}";
    }

    $res = $db->query(
      "SELECT `id`, `year`, `mes_num`, `mes_abrev`,
              `base_colocacion`, `devoluciones_terceros`, `tasa_final`, `tasa_bruta`, `castigo`,
              `valor_compensar`, `valor_neto_pago`, `valor_provision_prestaciones`,
              `prestaciones_desglose`, `minutos_tardanza`, `variables_snapshot`,
              `pdf_filename`, `pdf_generado_en`,
              CASE WHEN `pdf_base64` IS NOT NULL AND `pdf_base64` <> '' THEN 1 ELSE 0 END AS `has_pdf`,
              `guardado_en`
       FROM `{$table}` {$where}
       ORDER BY `year` DESC, `mes_num` DESC
       LIMIT 24"
    );

    if (!$res) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    $rows = [];
    while ($row = $res->fetch_assoc()) {
      $row['base_colocacion']        = (float)$row['base_colocacion'];
      $row['devoluciones_terceros']  = isset($row['devoluciones_terceros']) ? (float)$row['devoluciones_terceros'] : 0.0;
      $row['tasa_final']             = (float)$row['tasa_final'];
      $row['tasa_bruta']             = (float)$row['tasa_bruta'];
      $row['castigo']                = (float)$row['castigo'];
      $row['valor_compensar']        = (float)$row['valor_compensar'];
      $row['valor_neto_pago']        = isset($row['valor_neto_pago']) ? (float)$row['valor_neto_pago'] : 0.0;
      $row['valor_provision_prestaciones'] = isset($row['valor_provision_prestaciones']) ? (float)$row['valor_provision_prestaciones'] : 0.0;
      $row['prestaciones_desglose']  = json_decode($row['prestaciones_desglose'] ?? '[]', true);
      $row['minutos_tardanza']       = (int)$row['minutos_tardanza'];
      $row['variables']              = json_decode($row['variables_snapshot'] ?? '[]', true);
      $row['has_pdf']                = (int)($row['has_pdf'] ?? 0) === 1;
      unset($row['variables_snapshot']);
      $rows[] = $row;
    }

    json(['success' => true, 'historial' => $rows]);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // Crea la tabla de resultados si no existe (y migra columnas nuevas)
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function serveResultadoPdf(): void
  {
    $db = db();
    self::ensureResultadosTable($db);
    $table = DB_PREFIX . 'jet_cct_compensacion_resultados';

    $id = (int) param('id', 0);
    if ($id > 0) {
      $where = "`id` = {$id}";
    } else {
      $idEmpleado = trim((string) param('id_empleado', ''));
      $perfil = trim((string) param('perfil', 'consultor'));
      $year = (int) param('year', 0);
      $mesNum = (int) param('mes_num', 0);
      if ($idEmpleado === '' || $perfil === '' || $year <= 0 || $mesNum < 1 || $mesNum > 12) {
        json(['success' => false, 'message' => 'Parametros invalidos para consultar PDF'], 400);
        return;
      }
      $safeId = $db->real_escape_string($idEmpleado);
      $safePerfil = $db->real_escape_string($perfil);
      $where = "`id_empleado` = '{$safeId}' AND `perfil` = '{$safePerfil}' AND `year` = {$year} AND `mes_num` = {$mesNum}";
    }

    $res = $db->query(
      "SELECT `pdf_filename`, `pdf_base64`
       FROM `{$table}`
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

    $filename = trim((string)($row['pdf_filename'] ?? 'compensacion.pdf'));
    $filename = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
    if ($filename === '' || !preg_match('/\.pdf$/i', $filename)) {
      $filename = 'compensacion.pdf';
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

  // GET compensacion/informe-anual?year=Y[&perfil=P][&mes_num=M]
  // GET compensacion/resumen?year=Y&mes_num=M  (mismo origen, un solo mes)
  // Devuelve las compensaciones guardadas de todos los funcionarios del año
  // (sin el PDF), con el nombre del funcionario. El consolidado se arma en el
  // frontend (utils/compensacionAnual.js).
  public static function getInformeAnual(): void
  {
    $db     = db();
    $year   = (int) param('year', (int) date('Y'));
    $mesNum = (int) param('mes_num', 0);
    $perfil = trim((string) param('perfil', ''));
    if ($year < 2000 || $year > 2100) {
      json(['success' => false, 'message' => 'Año inválido'], 400);
      return;
    }

    self::ensureResultadosTable($db);
    $table = DB_PREFIX . 'jet_cct_compensacion_resultados';
    $where = "WHERE `year` = {$year}";
    if ($mesNum >= 1 && $mesNum <= 12) {
      $where .= " AND `mes_num` = {$mesNum}";
    }
    if ($perfil !== '') {
      $where .= " AND `perfil` = '" . $db->real_escape_string($perfil) . "'";
    }

    $res = $db->query(
      "SELECT `id`, `id_empleado`, `perfil`, `year`, `mes_num`, `mes_abrev`,
              `base_colocacion`, `devoluciones_terceros`, `tasa_final`, `tasa_bruta`, `castigo`,
              `valor_compensar`, `valor_neto_pago`, `valor_provision_prestaciones`,
              `prestaciones_desglose`, `minutos_tardanza`,
              CASE WHEN `pdf_base64` IS NOT NULL AND `pdf_base64` <> '' THEN 1 ELSE 0 END AS `has_pdf`,
              `guardado_en`
       FROM `{$table}` {$where}
       ORDER BY `mes_num` ASC, `perfil` ASC, `id_empleado` ASC"
    );
    if (!$res) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    $rows = [];
    $ids = [];
    while ($row = $res->fetch_assoc()) {
      foreach ([
        'base_colocacion', 'devoluciones_terceros', 'tasa_final', 'tasa_bruta', 'castigo',
        'valor_compensar', 'valor_neto_pago', 'valor_provision_prestaciones',
      ] as $campo) {
        $row[$campo] = (float) ($row[$campo] ?? 0);
      }
      $row['id']               = (int) $row['id'];
      $row['year']             = (int) $row['year'];
      $row['mes_num']          = (int) $row['mes_num'];
      $row['minutos_tardanza'] = (int) ($row['minutos_tardanza'] ?? 0);
      $row['has_pdf']          = (int) ($row['has_pdf'] ?? 0) === 1;
      $row['prestaciones_desglose'] = json_decode($row['prestaciones_desglose'] ?? '[]', true) ?: [];
      $rows[] = $row;
      $ids[(string) $row['id_empleado']] = true;
    }

    // Nombres y cargos en una consulta aparte (evita choques de collation en un JOIN)
    $nombres = [];
    $tablaFunc = DB_PREFIX . 'jet_cct_funcionarios';
    if ($ids && self::tableExists($db, $tablaFunc)) {
      $lista = implode(',', array_map(
        static fn($id) => "'" . $db->real_escape_string((string) $id) . "'",
        array_keys($ids)
      ));
      $resF = $db->query("SELECT `id_empleado`, `nombre`, `rol`, `activo` FROM `{$tablaFunc}` WHERE `id_empleado` IN ({$lista})");
      if ($resF) {
        while ($f = $resF->fetch_assoc()) {
          $nombres[trim((string) $f['id_empleado'])] = [
            'nombre' => trim((string) ($f['nombre'] ?? '')),
            'rol'    => trim((string) ($f['rol'] ?? '')),
            'activo' => trim((string) ($f['activo'] ?? '')),
          ];
        }
      }
    }
    foreach ($rows as &$row) {
      $info = $nombres[trim((string) $row['id_empleado'])] ?? null;
      $row['nombre'] = $info['nombre'] ?? '';
      $row['rol']    = $info['rol'] ?? '';
      $row['activo'] = $info['activo'] ?? '';
    }
    unset($row);

    json([
      'success'    => true,
      'year'       => $year,
      'mes_num'    => $mesNum ?: null,
      'resultados' => $rows,
    ]);
  }

  private static function ensureResultadosTable(\mysqli $db): void
  {
    $table = DB_PREFIX . 'jet_cct_compensacion_resultados';
    $db->query(
      "CREATE TABLE IF NOT EXISTS `{$table}` (
        `id`                           INT AUTO_INCREMENT PRIMARY KEY,
        `id_empleado`                  VARCHAR(100) NOT NULL,
        `perfil`                       VARCHAR(100) NOT NULL,
        `year`                         INT NOT NULL,
        `mes_num`                      INT NOT NULL,
        `mes_abrev`                    VARCHAR(10) NOT NULL,
        `base_colocacion`              DECIMAL(18,2) DEFAULT 0,
        `devoluciones_terceros`        DECIMAL(18,2) DEFAULT 0,
        `tasa_final`                   DECIMAL(10,8) DEFAULT 0,
        `tasa_bruta`                   DECIMAL(10,8) DEFAULT 0,
        `castigo`                      DECIMAL(10,8) DEFAULT 0,
        `valor_compensar`              DECIMAL(18,2) DEFAULT 0,
        `valor_neto_pago`              DECIMAL(18,2) DEFAULT 0,
        `valor_provision_prestaciones` DECIMAL(18,2) DEFAULT 0,
        `prestaciones_desglose`        LONGTEXT DEFAULT NULL,
        `minutos_tardanza`             INT DEFAULT 0,
        `variables_snapshot`           LONGTEXT,
        `pdf_filename`                 VARCHAR(255) DEFAULT NULL,
        `pdf_mime`                     VARCHAR(100) DEFAULT NULL,
        `pdf_base64`                   LONGTEXT DEFAULT NULL,
        `pdf_mejora_texto`             LONGTEXT DEFAULT NULL,
        `pdf_generado_en`              DATETIME DEFAULT NULL,
        `guardado_en`                  DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_emp_perfil_mes` (`id_empleado`, `perfil`, `year`, `mes_num`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
    );
    // MigraciÃƒÂ³n: agregar columnas nuevas si la tabla ya existÃƒÂ­a sin ellas
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `valor_neto_pago`              DECIMAL(18,2) DEFAULT 0 AFTER `valor_compensar`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `valor_provision_prestaciones` DECIMAL(18,2) DEFAULT 0 AFTER `valor_neto_pago`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `prestaciones_desglose`        LONGTEXT DEFAULT NULL  AFTER `valor_provision_prestaciones`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `devoluciones_terceros`        DECIMAL(18,2) DEFAULT 0 AFTER `base_colocacion`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `pdf_filename`                 VARCHAR(255) DEFAULT NULL AFTER `variables_snapshot`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `pdf_mime`                     VARCHAR(100) DEFAULT NULL AFTER `pdf_filename`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `pdf_base64`                   LONGTEXT DEFAULT NULL AFTER `pdf_mime`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `pdf_mejora_texto`             LONGTEXT DEFAULT NULL AFTER `pdf_base64`");
    @$db->query("ALTER TABLE `{$table}` ADD COLUMN `pdf_generado_en`              DATETIME DEFAULT NULL AFTER `pdf_mejora_texto`");
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // Crea la tabla de configuraciÃƒÂ³n si no existe
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  private static function ensureConfigTable(\mysqli $db): void
  {
    $table = DB_PREFIX . 'jet_cct_compensacion_config';
    $db->query(
      "CREATE TABLE IF NOT EXISTS `{$table}` (
        `id`         INT AUTO_INCREMENT PRIMARY KEY,
        `perfil`     VARCHAR(100) NOT NULL,
        `variables`  LONGTEXT NOT NULL,
        `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_perfil` (`perfil`)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci"
    );
  }

  private static function normalizeTabla1ProfileAliases(array $tabla1): array
  {
    $aliases = [
      'servicios_arrendamiento' => 'servicios_arrendatario',
      'servicios_arrendatarios' => 'servicios_arrendatario',
      'servicios_al_arrendatario' => 'servicios_arrendatario',
      'servicios_al_arrendamiento' => 'servicios_arrendatario',
    ];

    $map = $tabla1['por_id_cargo'] ?? null;
    if (!is_array($map)) return $tabla1;

    $normalized = [];
    foreach ($map as $perfilRaw => $cargos) {
      if (!is_array($cargos)) continue;
      $perfilKey = strtolower(trim((string) $perfilRaw));
      $perfil = $aliases[$perfilKey] ?? $perfilKey;
      if ($perfil === '') continue;
      if (!isset($normalized[$perfil]) || !is_array($normalized[$perfil])) {
        $normalized[$perfil] = [];
      }
      foreach ($cargos as $cargoId => $cfg) {
        $normalized[$perfil][(string)$cargoId] = $cfg;
      }
    }

    $tabla1['por_id_cargo'] = $normalized;
    return $tabla1;
  }

  private static function forceTablaPromocion(array $tabla1): array
  {
    // Mantener solo normalizacion de alias de perfiles.
    // Las tablas de tasa se generan dinamicamente en frontend.
    return self::normalizeTabla1ProfileAliases($tabla1);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/parametros
  // Devuelve la configuraciÃƒÂ³n global del modelo:
  //   tabla1: { directa: [{desde,tasa},...], inversa: [{desde,tasa},...] }
  //   prestaciones: [{key,label,pct,cuando},...]
  //   techos: { default_por_perfil: {...}, por_cargo: {...} }
  //   fuentes: [{ key,label,ejecTipo,ejecTipoValor,historialTipo,historialThreshold,useAcumulado }, ...]
  //   visibilidad_tipos: [{ tipo, showInEmpresa, showInFuncionario, rolesPermitidos, cargosPermitidos, idsCargoPermitidos }, ...]
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function getParametros(): void
  {
    $db    = db();
    $table = DB_PREFIX . 'jet_cct_compensacion_config';
    self::ensureConfigTable($db);

    $result = [];
    $res = $db->query(
      "SELECT `perfil`, `variables` FROM `{$table}`
       WHERE `perfil` IN ('__prestaciones', '__techos', '__fuentes')"
    );
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $data = json_decode($row['variables'] ?? '{}', true);
        if ($row['perfil'] === '__prestaciones') {
          $result['prestaciones'] = $data;
        } elseif ($row['perfil'] === '__techos') {
          $result['techos'] = $data;
        } elseif ($row['perfil'] === '__fuentes') {
          $result['fuentes'] = $data;
        }
      }
    }
    $result['visibilidad_tipos'] = Ejecucion::visibilidadTiposData($db);
    json(['success' => true] + $result);
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // POST compensacion/parametros
  // body JSON: { tabla1?: { directa, inversa }, prestaciones?: [...], techos?: {...}, fuentes?: [...], visibilidad_tipos?: [...] }
  // Cualquier subconjunto es vÃƒÂ¡lido (upsert independiente por clave).
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  public static function saveParametros(): void
  {
    $db   = db();
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw ?: '', true) ?? [];

    if (empty($body)) {
      json(['success' => false, 'message' => 'Cuerpo vacÃƒÂ­o'], 400);
      return;
    }

    self::ensureConfigTable($db);
    $table = DB_PREFIX . 'jet_cct_compensacion_config';

    $saved = [];
    $toSave = [];

    if (isset($body['prestaciones']) && is_array($body['prestaciones'])) {
      $toSave['__prestaciones'] = $body['prestaciones'];
    }
    if (isset($body['techos']) && is_array($body['techos'])) {
      $toSave['__techos'] = $body['techos'];
    }
    if (isset($body['fuentes']) && is_array($body['fuentes'])) {
      $toSave['__fuentes'] = $body['fuentes'];
    }
    $ignored = [];
    if (array_key_exists('tabla1', $body)) {
      $ignored[] = '__tabla1';
    }
    if (array_key_exists('visibilidad_tipos', $body)) {
      $ignored[] = '__visibilidad_tipos';
    }

    if (empty($toSave)) {
      json([
        'success' => true,
        'guardado' => [],
        'ignorados' => $ignored,
      ]);
      return;
    }

    foreach ($toSave as $perfil => $data) {
      $safePerfil = $db->real_escape_string($perfil);
      $safeData   = $db->real_escape_string(json_encode($data, JSON_UNESCAPED_UNICODE));
      $sql = "INSERT INTO `{$table}` (`perfil`, `variables`, `updated_at`)
              VALUES ('{$safePerfil}', '{$safeData}', NOW())
              ON DUPLICATE KEY UPDATE
                `variables`  = VALUES(`variables`),
                `updated_at` = NOW()";
      if ($db->query($sql)) {
        $saved[] = $perfil;
      } else {
        json(['success' => false, 'message' => $db->error, 'perfil' => $perfil], 500);
        return;
      }
    }

    json([
      'success' => true,
      'guardado' => $saved,
      'ignorados' => $ignored,
    ]);
  }

  // ────────────────────────────────────────────────────────────────────────────
  // GET compensacion/revisiones-stats?mes_num=N&year=Y
  //   Devuelve cumplimiento mes a mes y acumulado de revisiones preventiva + servicios:
  //   realizadas desde las tablas de revisiones y pendientes desde el snapshot.
  // ────────────────────────────────────────────────────────────────────────────
  public static function getRevisionesStats(): void
  {
    $db     = db();
    $mesNum = (int) param('mes_num', (int) date('n'));
    $year   = (int) param('year', (int) date('Y'));

    if ($mesNum < 1 || $mesNum > 12) {
      json(['success' => false, 'message' => 'mes_num inválido'], 400);
      return;
    }

    $revisionesPreventiva = self::leerRevisiones($db, DB_PREFIX . 'jet_cct_revision_preventiva');
    // En servicios publicos solo cuentan las revisiones durante la ocupacion.
    $revisionesServicios = self::leerRevisiones(
      $db,
      DB_PREFIX . 'jet_cct_revisiones_servicios',
      "WHERE LOWER(TRIM(COALESCE(`tipo`, ''))) = 'durante la ocupacion'"
    );

    // Pendientes globales: se guardan en el snapshot mas reciente de id_empleado=9.
    $pendientes = [];
    $tablaSnap = DB_PREFIX . 'jet_cct_historial_snapshot';
    $resSnap = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tablaSnap) . "'");
    if ($resSnap && $resSnap->num_rows > 0) {
      $snapRow = $db->query(
        "SELECT datos_json FROM `{$tablaSnap}`
         WHERE id_empleado = 9
           AND YEAR(fecha_snapshot) = {$year}
         ORDER BY fecha_snapshot DESC
         LIMIT 1"
      );
      if ($snapRow && ($snap = $snapRow->fetch_assoc())) {
        $json = json_decode($snap['datos_json'], true);
        if (is_array($json['pendientes_revisiones'] ?? null)) {
          $pendientes = $json['pendientes_revisiones'];
        }
      }
    }

    json(array_merge(
      ['success' => true, 'mes_num' => $mesNum, 'year' => $year],
      RevisionesCumplimiento::resumen($pendientes, $revisionesPreventiva, $revisionesServicios, $mesNum, $year)
    ));
  }

  /** Incluye anios anteriores: el vencimiento sale de la revision previa del contrato. */
  private static function leerRevisiones(mysqli $db, string $tabla, string $filtro = ''): array
  {
    $existe = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($tabla) . "'");
    if (!$existe || $existe->num_rows === 0) return [];
    $res = $db->query("SELECT `id_contrato`, `fecha` FROM `{$tabla}` {$filtro}");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
  }

  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/base-real
  //
  // Calcula la base real de compensaciÃƒÂ³n de un empleado para un mes/aÃƒÂ±o:
  //
  //   base_calculo_mes = ÃŽÂ£(canon + valor_administracion)
  //   base_real        = ÃŽÂ£(base_calculo Ãƒâ€” tasa/100)      Ã¢â€ Â admin mensual de contratos del mes
  //                    + ÃŽÂ£(base_calculo Ãƒâ€” derechos/100)  Ã¢â€ Â derechos de todos los contratos del mes
  //
  // Filtro principal: fecha_entrega en el mes/aÃƒÂ±o solicitado (igual que ejecuciÃƒÂ³n)
  //   estado LIKE '%entregado%'
  //   AND MONTH(FROM_UNIXTIME(fecha_entrega)) = mes
  //   AND YEAR(FROM_UNIXTIME(fecha_entrega))  = year
  //
  // AdemÃƒÂ¡s retorna:
  //   detalle_real  (tasas/meses/valores calculados desde contratos del mes)
  //   detalle_ideal (modelo fijo Hoja6: 10% admin, 20% derechos, 12 meses)
  //   afectacion    = 1 - (total_real_anio / total_esperado_anio)
  //
  // Retorna desglose por contrato en contratos[] y resumen en detalle_ideal.
  // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
  // GET compensacion/servicios-arrendatario-indicadores
  // Trae indicadores base de cartera para variables 1..7
  // del perfil "servicios_arrendatario".
  public static function serviciosArrendatarioIndicadores(): void
  {
    $db = db();
    $areaRaw = trim((string) param('area_id', ''));
    $areaSolicitada = (is_numeric($areaRaw) && (int) $areaRaw > 0)
      ? (int) $areaRaw
      : null;
    $year = (int) param('year', (int) date('Y'));
    $mesNum = (int) param('mes_num', (int) date('n'));

    if ($year < 2000 || $mesNum < 1 || $mesNum > 12) {
      json([
        'success' => false,
        'message' => 'Parametros invalidos: year y mes_num (1-12).',
      ], 400);
      return;
    }

    $table = 'finanzas_otros_indicadores_mensual';
    $zeroPayload = static function (?int $areaAplicada = null) use ($year, $mesNum, $table, $areaSolicitada): array {
      return [
        'success' => true,
        'area_id' => $areaAplicada,
        'area_id_solicitada' => $areaSolicitada,
        'year' => $year,
        'mes_num' => $mesNum,
        'source_table' => $table,
        'indicadores' => [
          'facturacion_total' => ['presupuesto' => 0.0, 'resultado' => 0.0],
          'recaudo_total' => ['presupuesto' => 0.0, 'resultado' => 0.0],
          'saldo_cartera_fin_mes' => ['presupuesto' => 0.0, 'resultado' => 0.0],
          'recaudo_primera_fecha' => ['presupuesto' => 0.0, 'resultado' => 0.0],
          'incumplimiento_contratos' => ['presupuesto' => 0.0, 'resultado' => 0.0],
        ],
        'ratios' => [
          'efectividad_recaudo_total_pct' => 0.0,
          'saldo_cartera_facturacion_pct' => 0.0,
          'efectividad_recaudo_primera_fecha_pct' => 0.0,
        ],
      ];
    };

    // Fuente oficial para este flujo: base de datos.
    // Se consulta primero BD de cartera (si hay credenciales) y luego fallback a tabla local.
    // No se consume API externa para evitar inconsistencias entre entornos.
    $apiWarning = '';
    $apiAttempts = [];

    $localTableExists = self::tableExists($db, $table);

    $fetchRows = static function (?int $areaId = null) use ($db, $table, $year, $mesNum, $localTableExists): array {
      if (!$localTableExists) {
        return [];
      }
      $whereArea = $areaId !== null ? " AND s.area_id = ?" : "";
      $sql = "
        SELECT src.indicador, SUM(src.presupuesto) AS presupuesto, SUM(src.resultado) AS resultado
        FROM (
          SELECT t.area_id, t.indicador, t.presupuesto, t.resultado
          FROM `{$table}` t
          INNER JOIN (
            SELECT
              s.area_id,
              UPPER(TRIM(s.indicador)) AS indicador_key,
              COALESCE(s.funcionario_id, 0) AS funcionario_key,
              MAX(s.id) AS keep_id
            FROM `{$table}` s
            WHERE s.periodo_anio = ?
              AND s.periodo_mes = ?
              {$whereArea}
            GROUP BY s.area_id, UPPER(TRIM(s.indicador)), COALESCE(s.funcionario_id, 0)
          ) latest ON latest.keep_id = t.id
        ) src
        GROUP BY src.indicador
      ";
      $stmt = $db->prepare($sql);
      if ($stmt === false) {
        return [];
      }
      if ($areaId !== null) {
        $stmt->bind_param('iii', $year, $mesNum, $areaId);
      } else {
        $stmt->bind_param('ii', $year, $mesNum);
      }

      if (!$stmt->execute()) {
        $stmt->close();
        return [];
      }
      $res = $stmt->get_result();
      $rows = [];
      if ($res) {
        while ($row = $res->fetch_assoc()) {
          $rows[] = $row;
        }
        $res->free();
      }
      $stmt->close();
      return $rows;
    };

    $normalize = static function (string $value): string {
      $txt = trim($value);
      if ($txt === '') return '';
      if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $txt);
        if (is_string($ascii) && $ascii !== '') {
          $txt = $ascii;
        }
      }
      $txt = strtoupper($txt);
      $txt = preg_replace('/[^A-Z0-9 ]+/', ' ', $txt) ?? '';
      $txt = preg_replace('/\s+/', ' ', $txt) ?? '';
      return trim($txt);
    };
    $normalizeTokens = static function (array $tokens) use ($normalize): array {
      $out = [];
      foreach ($tokens as $token) {
        $norm = $normalize((string) $token);
        if ($norm !== '') {
          $out[] = $norm;
        }
      }
      return $out;
    };
    $matchesAny = static function (string $haystack, array $tokens): bool {
      if ($haystack === '' || empty($tokens)) return false;
      foreach ($tokens as $token) {
        if ($token !== '' && strpos($haystack, $token) !== false) {
          return true;
        }
      }
      return false;
    };
    $num = static function ($value): float {
      return is_numeric($value) ? (float) $value : 0.0;
    };
    $ratioPct = static function (float $n, float $d): float {
      return abs($d) > 0.000001 ? (($n / $d) * 100.0) : 0.0;
    };

    $tokensFactTotal = $normalizeTokens([
      'VALOR FACTURADO EN EL MES',
      'FACTURADO EN EL MES',
      'FACTURACION TOTAL',
    ]);
    $tokensFactArrend = $normalizeTokens([
      'FACTURACION ARRENDATARIOS',
      'FACTURACION ARRENDATARIO',
    ]);
    $tokensFactNuevos = $normalizeTokens([
      'FACTURACION NUEVOS NEGOCIOS',
      'FACTURACION NEGOCIOS NUEVOS',
    ]);
    $tokensFactComponentes = $normalizeTokens([
      'FACTURACION ARRENDATARIOS',
      'FACTURACION NUEVOS NEGOCIOS',
    ]);
    $tokensRecaudoTotal = $normalizeTokens([
      'RECAUDOS TOTALES',
      'RECAUDO TOTAL',
      'RECAUDO TOTAL',
    ]);
    $tokensSaldo = $normalizeTokens([
      'SALDOS DE CARTERA',
      'SALDO DE CARTERA',
      'SALDO CARTERA',
    ]);
    $tokensPrimeraFecha = $normalizeTokens([
      'RECAUDOS PRIMERA FECHA',
      'RECAUDO PRIMERA FECHA',
    ]);
    $tokensIncumplimiento = $normalizeTokens([
      'INCUMPLIMIENTO DE CONTRATOS',
      'INCUMPLIMIENTO DE CONTRATO',
      'INCUMPLIMIENTO CONTRATOS',
      'INCUMPLIMIENTO CONTRATO',
    ]);
    $tokensRatioEfectividad = $normalizeTokens([
      'EFECTIVIDAD DEL RECAUDO TOTAL',
      'EFECTIVIDAD RECAUDO TOTAL',
    ]);
    $tokensRatioSaldoFact = $normalizeTokens([
      'SALDO DE CARTERA FACTURACION',
      'SALDO CARTERA FACTURACION',
      'SALDO DE CARTERA SOBRE FACTURACION',
    ]);
    $tokensRatioPrimeraFecha = $normalizeTokens([
      'EFECTIVIDAD DEL RECAUDO PRIMERA FECHA',
      'EFECTIVIDAD RECAUDO PRIMERA FECHA',
    ]);

    $buildMetrics = static function (array $rows) use (
      $normalize,
      $num,
      $ratioPct,
      $matchesAny,
      $tokensFactTotal,
      $tokensFactArrend,
      $tokensFactNuevos,
      $tokensFactComponentes,
      $tokensRecaudoTotal,
      $tokensSaldo,
      $tokensPrimeraFecha,
      $tokensIncumplimiento,
      $tokensRatioEfectividad,
      $tokensRatioSaldoFact,
      $tokensRatioPrimeraFecha
    ): array {
      $fact = [
        'total_presupuesto' => 0.0,
        'total_resultado' => 0.0,
        'total_found' => false,
        'arr_presupuesto' => 0.0,
        'arr_resultado' => 0.0,
        'arr_found' => false,
        'nuevos_presupuesto' => 0.0,
        'nuevos_resultado' => 0.0,
        'nuevos_found' => false,
        'components_presupuesto' => 0.0,
        'components_resultado' => 0.0,
      ];
      $recaudoTotal = ['presupuesto' => 0.0, 'resultado' => 0.0];
      $saldoCartera = ['presupuesto' => 0.0, 'resultado' => 0.0];
      $recaudoPrimera = ['presupuesto' => 0.0, 'resultado' => 0.0];
      $incumplimiento = ['presupuesto' => 0.0, 'resultado' => 0.0];

      $ratioDirectoEfectividad = null;
      $ratioDirectoSaldoFact = null;
      $ratioDirectoPrimeraFecha = null;

      foreach ($rows as $row) {
        $indicator = $normalize((string) ($row['indicador'] ?? ''));
        if ($indicator === '') continue;

        $presupuesto = $num($row['presupuesto'] ?? 0);
        $resultado = $num($row['resultado'] ?? 0);

        if ($matchesAny($indicator, $tokensFactTotal)) {
          $fact['total_presupuesto'] += $presupuesto;
          $fact['total_resultado'] += $resultado;
          $fact['total_found'] = true;
        } elseif ($matchesAny($indicator, $tokensFactArrend)) {
          $fact['arr_presupuesto'] += $presupuesto;
          $fact['arr_resultado'] += $resultado;
          $fact['arr_found'] = true;
          $fact['components_presupuesto'] += $presupuesto;
          $fact['components_resultado'] += $resultado;
        } elseif ($matchesAny($indicator, $tokensFactNuevos)) {
          $fact['nuevos_presupuesto'] += $presupuesto;
          $fact['nuevos_resultado'] += $resultado;
          $fact['nuevos_found'] = true;
          $fact['components_presupuesto'] += $presupuesto;
          $fact['components_resultado'] += $resultado;
        } elseif ($matchesAny($indicator, $tokensFactComponentes)) {
          $fact['components_presupuesto'] += $presupuesto;
          $fact['components_resultado'] += $resultado;
        }

        if ($matchesAny($indicator, $tokensRecaudoTotal)) {
          $recaudoTotal['presupuesto'] += $presupuesto;
          $recaudoTotal['resultado'] += $resultado;
        }
        if ($matchesAny($indicator, $tokensSaldo)) {
          $saldoCartera['presupuesto'] += $presupuesto;
          $saldoCartera['resultado'] += $resultado;
        }
        if ($matchesAny($indicator, $tokensPrimeraFecha)) {
          $recaudoPrimera['presupuesto'] += $presupuesto;
          $recaudoPrimera['resultado'] += $resultado;
        }
        if ($matchesAny($indicator, $tokensIncumplimiento)) {
          $incumplimiento['presupuesto'] += $presupuesto;
          $incumplimiento['resultado'] += $resultado;
        }

        if ($matchesAny($indicator, $tokensRatioEfectividad)) {
          $ratioDirectoEfectividad = $resultado;
        }
        if ($matchesAny($indicator, $tokensRatioSaldoFact)) {
          $ratioDirectoSaldoFact = $resultado;
        }
        if ($matchesAny($indicator, $tokensRatioPrimeraFecha)) {
          $ratioDirectoPrimeraFecha = $resultado;
        }
      }

      if ($fact['total_found']) {
        $factPresupuesto = (float) $fact['total_presupuesto'];
        $factResultado = (float) $fact['total_resultado'];
      } elseif ($fact['arr_found']) {
        $factPresupuesto = (float) $fact['arr_presupuesto'];
        $factResultado = (float) $fact['arr_resultado'];
      } elseif ($fact['nuevos_found']) {
        $factPresupuesto = (float) $fact['nuevos_presupuesto'];
        $factResultado = (float) $fact['nuevos_resultado'];
      } else {
        $factPresupuesto = (float) $fact['components_presupuesto'];
        $factResultado = (float) $fact['components_resultado'];
      }

      $efectividadRecaudoTotal = $ratioPct((float) $recaudoTotal['resultado'], $factResultado);
      $saldoSobreFacturacion = $ratioPct((float) $saldoCartera['resultado'], $factResultado);
      $efectividadPrimeraFecha = $ratioPct((float) $recaudoPrimera['resultado'], (float) $recaudoPrimera['presupuesto']);

      if (($efectividadRecaudoTotal === 0.0 || !is_finite($efectividadRecaudoTotal)) && is_numeric($ratioDirectoEfectividad)) {
        $efectividadRecaudoTotal = (float) $ratioDirectoEfectividad;
      }
      if (($saldoSobreFacturacion === 0.0 || !is_finite($saldoSobreFacturacion)) && is_numeric($ratioDirectoSaldoFact)) {
        $saldoSobreFacturacion = (float) $ratioDirectoSaldoFact;
      }
      if (($efectividadPrimeraFecha === 0.0 || !is_finite($efectividadPrimeraFecha)) && is_numeric($ratioDirectoPrimeraFecha)) {
        $efectividadPrimeraFecha = (float) $ratioDirectoPrimeraFecha;
      }

      $coverage = 0;
      if (abs($factPresupuesto) > 0.000001 || abs($factResultado) > 0.000001) $coverage++;
      if (abs((float) $recaudoTotal['presupuesto']) > 0.000001 || abs((float) $recaudoTotal['resultado']) > 0.000001) $coverage++;
      if (abs((float) $saldoCartera['presupuesto']) > 0.000001 || abs((float) $saldoCartera['resultado']) > 0.000001) $coverage++;
      if (abs((float) $recaudoPrimera['presupuesto']) > 0.000001 || abs((float) $recaudoPrimera['resultado']) > 0.000001 || is_numeric($ratioDirectoPrimeraFecha)) $coverage++;
      if (abs((float) $incumplimiento['presupuesto']) > 0.000001 || abs((float) $incumplimiento['resultado']) > 0.000001) $coverage++;

      return [
        'coverage' => $coverage,
        'indicadores' => [
          'facturacion_total' => [
            'presupuesto' => round($factPresupuesto, 2),
            'resultado' => round($factResultado, 2),
          ],
          'recaudo_total' => [
            'presupuesto' => round((float) $recaudoTotal['presupuesto'], 2),
            'resultado' => round((float) $recaudoTotal['resultado'], 2),
          ],
          'saldo_cartera_fin_mes' => [
            'presupuesto' => round((float) $saldoCartera['presupuesto'], 2),
            'resultado' => round((float) $saldoCartera['resultado'], 2),
          ],
          'recaudo_primera_fecha' => [
            'presupuesto' => round((float) $recaudoPrimera['presupuesto'], 2),
            'resultado' => round((float) $recaudoPrimera['resultado'], 2),
          ],
          'incumplimiento_contratos' => [
            'presupuesto' => round((float) $incumplimiento['presupuesto'], 2),
            'resultado' => round((float) $incumplimiento['resultado'], 2),
          ],
        ],
        'ratios' => [
          'efectividad_recaudo_total_pct' => round($efectividadRecaudoTotal, 4),
          'saldo_cartera_facturacion_pct' => round($saldoSobreFacturacion, 4),
          'efectividad_recaudo_primera_fecha_pct' => round($efectividadPrimeraFecha, 4),
        ],
      ];
    };

    $rows = [];
    $areaAplicada = null;
    $origen = 'all_areas';
    $sourceWarning = $apiWarning;

    // 1) Prioridad: BD de cartera (fuente oficial de los modulos de recaudos).
    // Si falla o no hay datos, se usa fallback a la tabla local de este backend.
    try {
      $legacyInfo = self::connectServiciosCarteraDb($table);
      if (is_array($legacyInfo) && (($legacyInfo['db'] ?? null) instanceof \mysqli)) {
        /** @var \mysqli $legacyDb */
        $legacyDb = $legacyInfo['db'];
        $legacySource = (string)($legacyInfo['source'] ?? 'cartera_db');

        $fetchRowsLegacy = static function (?int $areaId = null) use ($legacyDb, $table, $year, $mesNum): array {
          $whereArea = $areaId !== null ? " AND s.area_id = ?" : "";
          $sql = "
            SELECT src.indicador, SUM(src.presupuesto) AS presupuesto, SUM(src.resultado) AS resultado
            FROM (
              SELECT t.area_id, t.indicador, t.presupuesto, t.resultado
              FROM `{$table}` t
              INNER JOIN (
                SELECT
                  s.area_id,
                  UPPER(TRIM(s.indicador)) AS indicador_key,
                  COALESCE(s.funcionario_id, 0) AS funcionario_key,
                  MAX(s.id) AS keep_id
                FROM `{$table}` s
                WHERE s.periodo_anio = ?
                  AND s.periodo_mes = ?
                  {$whereArea}
                GROUP BY s.area_id, UPPER(TRIM(s.indicador)), COALESCE(s.funcionario_id, 0)
              ) latest ON latest.keep_id = t.id
            ) src
            GROUP BY src.indicador
          ";
          $stmt = $legacyDb->prepare($sql);
          if ($stmt === false) {
            return [];
          }
          if ($areaId !== null) {
            $stmt->bind_param('iii', $year, $mesNum, $areaId);
          } else {
            $stmt->bind_param('ii', $year, $mesNum);
          }

          if (!$stmt->execute()) {
            $stmt->close();
            return [];
          }

          $res = $stmt->get_result();
          $out = [];
          if ($res) {
            while ($row = $res->fetch_assoc()) {
              $out[] = $row;
            }
            $res->free();
          }
          $stmt->close();
          return $out;
        };

        if ($areaSolicitada !== null && $areaSolicitada > 0) {
          $rows = $fetchRowsLegacy($areaSolicitada);
          if (!empty($rows)) {
            $areaAplicada = $areaSolicitada;
            $origen = $legacySource . '_area';
          }
        }

        if (empty($rows) && $areaSolicitada === null) {
          $bestArea = null;
          $bestRows = [];
          $bestCoverage = -1;
          $bestResultado = -1.0;
          $bestCount = -1;

          $sqlAreas = "SELECT DISTINCT area_id FROM `{$table}` WHERE periodo_anio = ? AND periodo_mes = ? AND area_id > 0";
          $stmtAreas = $legacyDb->prepare($sqlAreas);
          if ($stmtAreas) {
            $stmtAreas->bind_param('ii', $year, $mesNum);
            if ($stmtAreas->execute()) {
              $resAreas = $stmtAreas->get_result();
              if ($resAreas) {
                while ($a = $resAreas->fetch_assoc()) {
                  $candArea = isset($a['area_id']) ? (int)$a['area_id'] : 0;
                  if ($candArea <= 0) continue;
                  $candRows = $fetchRowsLegacy($candArea);
                  if (empty($candRows)) continue;
                  $candMetrics = $buildMetrics($candRows);
                  $coverage = (int)($candMetrics['coverage'] ?? 0);
                  $candResultado = 0.0;
                  if (isset($candMetrics['indicadores']) && is_array($candMetrics['indicadores'])) {
                    foreach ($candMetrics['indicadores'] as $rowMetric) {
                      if (!is_array($rowMetric)) continue;
                      $candResultado += (float)($rowMetric['resultado'] ?? 0.0);
                    }
                  }
                  $countRows = count($candRows);
                  if (
                    $coverage > $bestCoverage ||
                    (
                      $coverage === $bestCoverage &&
                      (
                        $candResultado > $bestResultado ||
                        ($candResultado === $bestResultado && $countRows > $bestCount)
                      )
                    )
                  ) {
                    $bestCoverage = $coverage;
                    $bestResultado = $candResultado;
                    $bestCount = $countRows;
                    $bestArea = $candArea;
                    $bestRows = $candRows;
                  }
                }
                $resAreas->free();
              }
            }
            $stmtAreas->close();
          }

          if ($bestArea !== null && !empty($bestRows)) {
            $rows = $bestRows;
            $areaAplicada = $bestArea;
            $origen = $legacySource . '_area_auto';
          }
        }

        if (empty($rows)) {
          $rows = $fetchRowsLegacy(null);
          if (!empty($rows)) {
            $areaAplicada = null;
            $origen = $legacySource . '_all_areas';
          }
        }

        $legacyDb->close();
      } else {
        $sourceWarning = trim(($sourceWarning !== '' ? ($sourceWarning . ' ') : '') . 'No se pudo inicializar conexion a BD de cartera.');
      }
    } catch (\Throwable $e) {
      $sourceWarning = trim(($sourceWarning !== '' ? ($sourceWarning . ' ') : '') . 'Fallo conexion BD cartera: ' . $e->getMessage());
    }

    if ($areaSolicitada !== null && empty($rows)) {
      $rows = $fetchRows($areaSolicitada);
      if (!empty($rows)) {
        $areaAplicada = $areaSolicitada;
        $origen = 'area_solicitada';
      }
    }

    if ($localTableExists && empty($rows) && $areaSolicitada === null) {
      $bestArea = null;
      $bestRows = [];
      $bestCoverage = -1;
      $bestResultado = -1.0;
      $bestCount = -1;

      $sqlAreas = "SELECT DISTINCT area_id FROM `{$table}` WHERE periodo_anio = ? AND periodo_mes = ? AND area_id > 0";
      $stmtAreas = $db->prepare($sqlAreas);
      if ($stmtAreas) {
        $stmtAreas->bind_param('ii', $year, $mesNum);
        if ($stmtAreas->execute()) {
          $resAreas = $stmtAreas->get_result();
          if ($resAreas) {
            while ($a = $resAreas->fetch_assoc()) {
              $candArea = isset($a['area_id']) ? (int) $a['area_id'] : 0;
              if ($candArea <= 0) continue;
              $candRows = $fetchRows($candArea);
              if (empty($candRows)) continue;
              $candMetrics = $buildMetrics($candRows);
              $coverage = (int) ($candMetrics['coverage'] ?? 0);
              $candResultado = 0.0;
              if (isset($candMetrics['indicadores']) && is_array($candMetrics['indicadores'])) {
                foreach ($candMetrics['indicadores'] as $rowMetric) {
                  if (!is_array($rowMetric)) continue;
                  $candResultado += (float)($rowMetric['resultado'] ?? 0.0);
                }
              }
              $countRows = count($candRows);
              if (
                $coverage > $bestCoverage ||
                (
                  $coverage === $bestCoverage &&
                  (
                    $candResultado > $bestResultado ||
                    ($candResultado === $bestResultado && $countRows > $bestCount)
                  )
                )
              ) {
                $bestCoverage = $coverage;
                $bestResultado = $candResultado;
                $bestCount = $countRows;
                $bestArea = $candArea;
                $bestRows = $candRows;
              }
            }
            $resAreas->free();
          }
        }
        $stmtAreas->close();
      }

      if ($bestArea !== null && !empty($bestRows)) {
        $rows = $bestRows;
        $areaAplicada = $bestArea;
        $origen = 'area_auto';
      }
    }

    if ($localTableExists && empty($rows)) {
      $rows = $fetchRows($areaAplicada);
    }
    if ($localTableExists && empty($rows)) {
      $rows = $fetchRows(null);
      if (!empty($rows)) {
        $origen = 'all_areas';
        $areaAplicada = null;
      }
    }

    if (empty($rows)) {
      $payload = $zeroPayload($areaAplicada);
      $payload['origen_datos'] = $origen;
      if (!$localTableExists) {
        $sourceWarning = trim(($sourceWarning !== '' ? ($sourceWarning . ' ') : '') . "No existe la tabla {$table} en reportes.");
      }
      if ($sourceWarning !== '') {
        $payload['warning'] = $sourceWarning;
      }
      if (!empty($apiAttempts)) {
        $payload['api_attempts'] = $apiAttempts;
      }
      json($payload);
      return;
    }

    $metrics = $buildMetrics($rows);

    // Fallback defensivo: en algunos periodos historicos el cargue mensual
    // trae presupuesto poblado pero resultado en 0 para todos los indicadores
    // base de recaudos. En ese caso, usar presupuesto como resultado para
    // evitar falsos ceros en compensacion.
    $coreKeys = [
      'facturacion_total',
      'recaudo_total',
      'saldo_cartera_fin_mes',
      'recaudo_primera_fecha',
      'incumplimiento_contratos',
    ];
    $corePresupuesto = 0.0;
    $coreResultado = 0.0;
    foreach ($coreKeys as $key) {
      $row = (array)($metrics['indicadores'][$key] ?? []);
      $corePresupuesto += (float)($row['presupuesto'] ?? 0.0);
      $coreResultado += (float)($row['resultado'] ?? 0.0);
    }
    $aplicoFallbackResultadoDesdePresupuesto = false;
    $allowPresupuestoFallback =
      strtolower(trim((string)(getenv('COMP_SERVICIOS_ALLOW_PRESUP_FALLBACK') ?: '0'))) === '1';
    $detectoResultadosEnCeroConPresupuesto =
      abs($corePresupuesto) > 0.000001 && abs($coreResultado) <= 0.000001;

    if ($allowPresupuestoFallback && $detectoResultadosEnCeroConPresupuesto) {
      $aplicoFallbackResultadoDesdePresupuesto = true;
      foreach ($coreKeys as $key) {
        if (!isset($metrics['indicadores'][$key]) || !is_array($metrics['indicadores'][$key])) {
          continue;
        }
        $metrics['indicadores'][$key]['resultado'] = (float)($metrics['indicadores'][$key]['presupuesto'] ?? 0.0);
      }

      $factResultado = (float)($metrics['indicadores']['facturacion_total']['resultado'] ?? 0.0);
      $recaudoResultado = (float)($metrics['indicadores']['recaudo_total']['resultado'] ?? 0.0);
      $saldoResultado = (float)($metrics['indicadores']['saldo_cartera_fin_mes']['resultado'] ?? 0.0);
      $recaudoPrimeraPres = (float)($metrics['indicadores']['recaudo_primera_fecha']['presupuesto'] ?? 0.0);
      $recaudoPrimeraRes = (float)($metrics['indicadores']['recaudo_primera_fecha']['resultado'] ?? 0.0);

      $metrics['ratios']['efectividad_recaudo_total_pct'] = round($ratioPct($recaudoResultado, $factResultado), 4);
      $metrics['ratios']['saldo_cartera_facturacion_pct'] = round($ratioPct($saldoResultado, $factResultado), 4);
      $metrics['ratios']['efectividad_recaudo_primera_fecha_pct'] = round($ratioPct($recaudoPrimeraRes, $recaudoPrimeraPres), 4);
    }
    $payload = $zeroPayload($areaAplicada);
    $payload['origen_datos'] = $origen;
    $payload['coverage_score'] = (int) ($metrics['coverage'] ?? 0);
    $payload['indicadores'] = $metrics['indicadores'] ?? $payload['indicadores'];
    $payload['ratios'] = $metrics['ratios'] ?? $payload['ratios'];
    if ($detectoResultadosEnCeroConPresupuesto && !$aplicoFallbackResultadoDesdePresupuesto) {
      $sourceWarning = trim(($sourceWarning !== '' ? ($sourceWarning . ' ') : '') . 'La fuente trae resultados en 0 para los indicadores base del mes; se conserva resultado=0 (sin copiar presupuesto).');
    }
    if (!empty($aplicoFallbackResultadoDesdePresupuesto)) {
      $payload['resultado_fallback_desde_presupuesto'] = true;
    }
    if ($sourceWarning !== '') {
      $payload['warning'] = $sourceWarning;
    }
    if (!empty($apiAttempts)) {
      $payload['api_attempts'] = $apiAttempts;
    }
    json($payload);
  }

  public static function baseRealConsultor(): void
  {
    $db = db();
    $idEmpleadoRaw = clean_text(param('id_empleado', ''));
    $mesNum = (int) param('mes', 0);
    $year = (int) param('year', 0);

    if ($mesNum < 1 || $mesNum > 12 || $year < 2000) {
      json(['error' => true, 'message' => 'Parametros invalidos: se requieren mes (1-12) y year'], 400);
      return;
    }

    $idEmpleadoNorm = trim((string) $idEmpleadoRaw);
    $globalMode = ($idEmpleadoNorm === '' || strtolower($idEmpleadoNorm) === 'global' || $idEmpleadoNorm === '0');
    $idCandidates = [];

    if (!$globalMode) {
      $idCandidates = [(string) $idEmpleadoRaw];
      $tableFuncs = DB_PREFIX . 'jet_cct_funcionarios';
      if (self::tableExists($db, $tableFuncs)) {
        $funcCols = self::getColumns($db, $tableFuncs);
        $selectFuncCols = [];
        foreach (['_ID', 'id_empleado', 'id_usuario', 'user_id', 'wp_user_id'] as $funcCol) {
          if (in_array($funcCol, $funcCols, true)) {
            $selectFuncCols[] = "`{$funcCol}`";
          }
        }
        if (empty($selectFuncCols)) {
          $selectFuncCols = ['`_ID`', '`id_empleado`'];
        }
        $selectFuncSql = implode(', ', array_values(array_unique($selectFuncCols)));
        $safeRaw = $db->real_escape_string((string) $idEmpleadoRaw);
        $resFunc = $db->query(
          "SELECT {$selectFuncSql}
             FROM `{$tableFuncs}`
             WHERE `id_empleado` COLLATE utf8mb4_unicode_520_ci = '{$safeRaw}'
             LIMIT 1"
        );

        if (
          (!$resFunc || $resFunc->num_rows === 0)
          && preg_match('/^\d+$/', (string) $idEmpleadoRaw)
        ) {
          $idNum = (int) $idEmpleadoRaw;
          $resFunc = $db->query("SELECT {$selectFuncSql} FROM `{$tableFuncs}` WHERE `_ID` = {$idNum} LIMIT 1");
        }

        if ($resFunc && ($funcRow = $resFunc->fetch_assoc())) {
          foreach (['id_empleado', '_ID', 'id_usuario', 'user_id', 'wp_user_id'] as $funcCol) {
            if (!empty($funcRow[$funcCol])) {
              $idCandidates[] = (string) $funcRow[$funcCol];
            }
          }
        }
      }

      $idCandidates = array_values(array_unique(array_filter(array_map(function ($v) {
        return trim((string) $v);
      }, $idCandidates), function ($v) {
        return $v !== '';
      })));

      if (empty($idCandidates)) {
        json(['error' => true, 'message' => 'No se pudo resolver id_empleado'], 400);
        return;
      }
    }

    $table = DB_PREFIX . 'jet_cct_contratos_arrendamiento';
    if (!self::tableExists($db, $table)) {
      json(['error' => true, 'message' => 'Tabla de contratos no encontrada'], 500);
      return;
    }

    $cols = self::getColumns($db, $table);
    $idWhere = '1=1';
    if (!$globalMode) {
      $idFilterFields = [];
      if (in_array('id_empleado', $cols, true)) {
        $idFilterFields[] = 'id_empleado';
      }
      if (in_array('id_funcionario', $cols, true)) {
        $idFilterFields[] = 'id_funcionario';
      }
      if (empty($idFilterFields)) {
        $idFilterFields[] = 'id_empleado';
      }

      $idWhereParts = [];
      foreach ($idFilterFields as $idField) {
        foreach ($idCandidates as $idVal) {
          $safeIdVal = $db->real_escape_string($idVal);
          $idWhereParts[] = "TRIM(CAST(`{$idField}` AS CHAR)) = '{$safeIdVal}'";
        }
      }
      if (!empty($idWhereParts)) {
        $idWhere = '(' . implode(' OR ', $idWhereParts) . ')';
      }
    }

    $firstDayTs = mktime(0, 0, 0, $mesNum, 1, $year);
    $lastDayTs = mktime(23, 59, 59, $mesNum, (int) date('t', $firstDayTs), $year);

    $hasValorAdministracion = in_array('valor_administracion', $cols, true);
    $valorAdministracionSql = $hasValorAdministracion
      ? "COALESCE(valor_administracion, '0') AS valor_administracion_raw,"
      : "'0' AS valor_administracion_raw,";

    $buildDateColumnExpr = function (string $field): string {
      return "CASE
        WHEN TRIM(CAST(`{$field}` AS CHAR)) REGEXP '^[0-9]+$'
             AND CAST(TRIM(CAST(`{$field}` AS CHAR)) AS UNSIGNED) > 0
          THEN FROM_UNIXTIME(
            CASE
              WHEN CAST(TRIM(CAST(`{$field}` AS CHAR)) AS UNSIGNED) >= 1000000000000
                THEN CAST(TRIM(CAST(`{$field}` AS CHAR)) AS UNSIGNED) / 1000
              ELSE CAST(TRIM(CAST(`{$field}` AS CHAR)) AS UNSIGNED)
            END
          )
        ELSE NULLIF(
          NULLIF(TRIM(CAST(`{$field}` AS CHAR)), '0000-00-00 00:00:00'),
          '0000-00-00'
        )
      END";
    };

    $fechaEntregaCandidates = [
      'fecha_entrega',
      'fecha_contrato',
      'fecha_negocio',
      'fecha',
      'cct_created',
    ];
    $fechaEntregaParts = [];
    foreach ($fechaEntregaCandidates as $dateField) {
      if (in_array($dateField, $cols, true)) {
        $fechaEntregaParts[] = $buildDateColumnExpr($dateField);
      }
    }
    if (empty($fechaEntregaParts)) {
      $fechaEntregaParts[] = 'NULL';
    }
    $fechaEntregaExpr = count($fechaEntregaParts) === 1
      ? $fechaEntregaParts[0]
      : 'COALESCE(' . implode(', ', $fechaEntregaParts) . ')';

    $sql = "
      SELECT
        _ID,
        contrato,
        direccion,
        arrendatario,
        COALESCE(valor_canon,            '0') AS valor_canon_raw,
        {$valorAdministracionSql}
        COALESCE(tasa_administracion,    '0') AS tasa_raw,
        COALESCE(derechos_inmobiliarios, '0') AS derechos_raw,
        COALESCE(meses_contrato,         '12') AS meses_raw,
        inicio_contrato,
        fin_contrato,
        {$fechaEntregaExpr} AS fecha_entrega_resuelta,
        fecha_entrega,
        estado
      FROM `{$table}`
      WHERE {$idWhere}
        AND {$fechaEntregaExpr} IS NOT NULL
        AND MONTH({$fechaEntregaExpr}) = {$mesNum}
        AND YEAR({$fechaEntregaExpr})  = {$year}
      ORDER BY {$fechaEntregaExpr} ASC
    ";

    $res = $db->query($sql);
    if (!$res) {
      json(['error' => true, 'message' => $db->error, 'sql' => $sql], 500);
      return;
    }

    $norm = function (string $raw): float {
      $v = trim($raw);
      if ($v === '') return 0.0;

      $v = str_replace(["\xc2\xa0", ' '], '', $v);
      $v = preg_replace('/[^\d,.\-]/', '', $v) ?? '';
      if ($v === '' || $v === '-') return 0.0;

      $hasComma = strpos($v, ',') !== false;
      $hasDot = strpos($v, '.') !== false;

      if ($hasComma && $hasDot) {
        $lastComma = strrpos($v, ',');
        $lastDot = strrpos($v, '.');
        if ($lastComma > $lastDot) {
          $v = str_replace('.', '', $v);
          $v = str_replace(',', '.', $v);
        } else {
          $v = str_replace(',', '', $v);
        }
        return (float) $v;
      }

      if ($hasDot) {
        if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $v)) {
          $v = str_replace('.', '', $v);
        }
        return (float) $v;
      }

      if ($hasComma) {
        if (preg_match('/^-?\d{1,3}(,\d{3})+$/', $v)) {
          $v = str_replace(',', '', $v);
        } else {
          $v = str_replace(',', '.', $v);
        }
        return (float) $v;
      }

      return (float) $v;
    };

    $toDateYmd = function ($raw): ?string {
      $txt = trim((string) ($raw ?? ''));
      if ($txt === '') return null;
      if (preg_match('/^\d{4}-\d{2}-\d{2}/', $txt)) {
        return substr($txt, 0, 10);
      }
      if (preg_match('/^\d+$/', $txt)) {
        $rawNum = (float) $txt;
        if ($rawNum <= 0) return null;
        $ts = ($rawNum >= 1000000000000) ? (int) floor($rawNum / 1000) : (int) $rawNum;
        if ($ts <= 0) return null;
        return date('Y-m-d', $ts);
      }
      $parsed = strtotime($txt);
      return ($parsed !== false) ? date('Y-m-d', $parsed) : null;
    };

    $contratos = [];
    $sumaAdmin = 0.0;
    $sumaDerechos = 0.0;
    $sumaCanon = 0.0;
    $sumaColocacionTotal = 0.0;
    $sumaBaseCalculoMeses = 0.0;
    $contratosCapados12 = 0;
    $desocupaciones = [];
    $desocupacionesTotalMes = 0.0;

    while ($row = $res->fetch_assoc()) {
      $canon = $norm((string) ($row['valor_canon_raw'] ?? '0'));
      $valorAdm = $norm((string) ($row['valor_administracion_raw'] ?? '0'));
      $valorColTotal = round($canon + $valorAdm, 2);
      $baseCalculoContrato = $valorColTotal;
      $tasa = $norm((string) ($row['tasa_raw'] ?? '0'));
      $derechos = $norm((string) ($row['derechos_raw'] ?? '0'));
      $mesesOriginal = $norm((string) ($row['meses_raw'] ?? '12'));
      if ($mesesOriginal <= 0) $mesesOriginal = 12;
      $mesesCalculo = min($mesesOriginal, 12.0);
      if ($mesesOriginal > 12) {
        $contratosCapados12++;
      }
      $porcMesesIdeal = round(($mesesCalculo / 12.0) * 100.0, 2);

      $adminMensual = round($baseCalculoContrato * $tasa / 100.0, 2);
      $derechosContrato = round($baseCalculoContrato * $derechos / 100.0, 2);
      $adminAnualIdeal = round($adminMensual * $mesesCalculo, 2);
      $derechosAnualIdeal = $derechosContrato;
      $ingresoAnualIdeal = round($adminAnualIdeal + $derechosAnualIdeal, 2);

      $sumaAdmin += $adminMensual;
      $sumaDerechos += $derechosContrato;
      $sumaCanon += $canon;
      $sumaColocacionTotal += $valorColTotal;
      $sumaBaseCalculoMeses += ($baseCalculoContrato * $mesesCalculo);

      $contratos[] = [
        '_ID' => (int) ($row['_ID'] ?? 0),
        'contrato' => $row['contrato'] ?? '',
        'direccion' => $row['direccion'] ?? '',
        'arrendatario' => $row['arrendatario'] ?? '',
        'canon' => $canon,
        'valor_administracion' => $valorAdm,
        'valor_colocacion_total' => $valorColTotal,
        'base_calculo' => $baseCalculoContrato,
        'tasa' => $tasa,
        'derechos' => $derechos,
        'derechos_pct' => $derechos,
        'meses' => $mesesCalculo,
        'meses_contrato' => $mesesOriginal,
        'meses_calculo' => $mesesCalculo,
        'porc_meses_ideal' => $porcMesesIdeal,
        'admin_mensual' => $adminMensual,
        'derechos_contrato' => $derechosContrato,
        'ingreso_total' => round($adminMensual + $derechosContrato, 2),
        'ingreso_anual_canon' => $adminAnualIdeal,
        'ingreso_anual_derechos' => $derechosAnualIdeal,
        'ingreso_anual_total' => $ingresoAnualIdeal,
        'fecha_entrega' => $toDateYmd($row['fecha_entrega_resuelta'] ?? ($row['fecha_entrega'] ?? null)),
        'inicio_contrato' => $toDateYmd($row['inicio_contrato'] ?? null),
        'fin_contrato' => $toDateYmd($row['fin_contrato'] ?? null),
      ];
    }

    if (in_array('fecha_recibo', $cols, true)) {
      $fechaReciboExpr = "CASE
        WHEN TRIM(CAST(`fecha_recibo` AS CHAR)) REGEXP '^[0-9]+$'
             AND CAST(TRIM(CAST(`fecha_recibo` AS CHAR)) AS UNSIGNED) > 0
          THEN FROM_UNIXTIME(
            CASE
              WHEN CAST(TRIM(CAST(`fecha_recibo` AS CHAR)) AS UNSIGNED) >= 1000000000000
                THEN CAST(TRIM(CAST(`fecha_recibo` AS CHAR)) AS UNSIGNED) / 1000
              ELSE CAST(TRIM(CAST(`fecha_recibo` AS CHAR)) AS UNSIGNED)
            END
          )
        ELSE NULLIF(
          NULLIF(TRIM(CAST(`fecha_recibo` AS CHAR)), '0000-00-00 00:00:00'),
          '0000-00-00'
        )
      END";

      $sqlDesocup = "
        SELECT
          _ID,
          contrato,
          direccion,
          arrendatario,
          COALESCE(valor_canon,            '0') AS valor_canon_raw,
          {$valorAdministracionSql}
          inicio_contrato,
          fin_contrato,
          fecha_recibo,
          estado
        FROM `{$table}`
        WHERE {$idWhere}
          AND LOWER(TRIM(COALESCE(estado, ''))) LIKE '%recibido%'
          AND {$fechaReciboExpr} IS NOT NULL
          AND MONTH({$fechaReciboExpr}) = {$mesNum}
          AND YEAR({$fechaReciboExpr})  = {$year}
        ORDER BY {$fechaReciboExpr} ASC
      ";

      $resDesocup = $db->query($sqlDesocup);
      if ($resDesocup) {
        while ($row = $resDesocup->fetch_assoc()) {
          $canon = $norm((string) ($row['valor_canon_raw'] ?? '0'));
          $valorAdm = $norm((string) ($row['valor_administracion_raw'] ?? '0'));
          $valorTotal = round($canon + $valorAdm, 2);

          $desocupacionesTotalMes += $valorTotal;
          $desocupaciones[] = [
            '_ID' => (int) ($row['_ID'] ?? 0),
            'contrato' => $row['contrato'] ?? '',
            'direccion' => $row['direccion'] ?? '',
            'arrendatario' => $row['arrendatario'] ?? '',
            'canon' => $canon,
            'valor_administracion' => $valorAdm,
            'valor_colocacion_total' => $valorTotal,
            'base_calculo' => $valorTotal,
            'estado' => $row['estado'] ?? '',
            'fecha_recibo' => $toDateYmd($row['fecha_recibo'] ?? null),
            'inicio_contrato' => $toDateYmd($row['inicio_contrato'] ?? null),
            'fin_contrato' => $toDateYmd($row['fin_contrato'] ?? null),
          ];
        }
      }
    }

    $numContratos = count($contratos);
    $numDesocupaciones = count($desocupaciones);
    $canonTotal = round($sumaCanon, 2);
    $colocacionTotalMes = round($sumaColocacionTotal, 2);
    $baseCalculoTotalMes = $colocacionTotalMes;
    $diferenciaColocacion = round($colocacionTotalMes - $canonTotal, 2);

    $tasaRealAdmon = $baseCalculoTotalMes > 0 ? round(($sumaAdmin / $baseCalculoTotalMes) * 100.0, 2) : 0.0;
    $tasaRealDerechos = $baseCalculoTotalMes > 0 ? round(($sumaDerechos / $baseCalculoTotalMes) * 100.0, 2) : 0.0;
    $mesesRealProm = $baseCalculoTotalMes > 0 ? round($sumaBaseCalculoMeses / $baseCalculoTotalMes, 2) : 0.0;
    $porcMesesReal = round(($mesesRealProm / 12.0) * 100.0, 2);

    $vrRealAnioCanon = round($baseCalculoTotalMes * ($tasaRealAdmon / 100.0) * $mesesRealProm, 2);
    $vrRealAnioDerechos = round($baseCalculoTotalMes * ($tasaRealDerechos / 100.0), 2);
    $totalRealAnio = round($vrRealAnioCanon + $vrRealAnioDerechos, 2);

    $tasaIdealAdmon = 10.0;
    $tasaIdealDerechos = 20.0;
    $mesesIdeal = 12.0;
    $porcMesesIdeal = 100.0;
    $vrRecibidoAnioCanon = round($baseCalculoTotalMes * ($tasaIdealAdmon / 100.0) * $mesesIdeal, 2);
    $vrRecibidoAnioDerechos = round($baseCalculoTotalMes * ($tasaIdealDerechos / 100.0), 2);
    $totalEsperadoAnio = round($vrRecibidoAnioCanon + $vrRecibidoAnioDerechos, 2);

    $afectacion = $totalEsperadoAnio > 0
      ? round((1.0 - ($totalRealAnio / $totalEsperadoAnio)) * 100.0, 2)
      : 0.0;
    $vrAValorarBaseCanon = round($baseCalculoTotalMes * (1.0 - ($afectacion / 100.0)), 2);
    $vrAValorarBaseReal = round($baseCalculoTotalMes * (1.0 - ($afectacion / 100.0)), 2);
    $vrAValorar = $vrAValorarBaseReal;

    json([
      'base_real' => round($sumaAdmin + $sumaDerechos, 2),
      'admin_mensual' => round($sumaAdmin, 2),
      'derechos_mes' => round($sumaDerechos, 2),
      'canon_total' => $canonTotal,
      'base_calculo_total_mes' => $baseCalculoTotalMes,
      'produccion' => $baseCalculoTotalMes,
      'colocacion_total_mes' => $colocacionTotalMes,
      'diferencia_colocacion_vs_canon' => $diferenciaColocacion,
      'total_esperado_anio' => $totalEsperadoAnio,
      'total_real_anio' => $totalRealAnio,
      'afectacion' => $afectacion,
      'vr_a_valorar_base_canon' => $vrAValorarBaseCanon,
      'vr_a_valorar_base_real' => $vrAValorarBaseReal,
      'vr_a_valorar' => $vrAValorar,
      'num_contratos' => $numContratos,
      'contratos' => $contratos,
      'num_desocupaciones' => $numDesocupaciones,
      'desocupaciones_total_mes' => round($desocupacionesTotalMes, 2),
      'desocupaciones' => $desocupaciones,
      'detalle_real' => [
        'tasa_real_admon' => $tasaRealAdmon,
        'tasa_real_derechos' => $tasaRealDerechos,
        'meses_real' => $mesesRealProm,
        'porc_meses_real' => $porcMesesReal,
        'vr_real_anio_canon' => $vrRealAnioCanon,
        'vr_real_anio_derechos' => $vrRealAnioDerechos,
        'total_real_anio' => $totalRealAnio,
        'vr_a_valorar_base_real' => $vrAValorarBaseReal,
      ],
      'detalle_ideal' => [
        'valor_total_canon_mes' => $baseCalculoTotalMes,
        'valor_total_canon_bruto_mes' => $canonTotal,
        'valor_total_colocaciones_mes' => $baseCalculoTotalMes,
        'diferencia_colocacion_vs_canon' => $diferenciaColocacion,
        'tasa_ideal_admon' => $tasaIdealAdmon,
        'tasa_ideal_derechos' => $tasaIdealDerechos,
        'meses_ideal' => $mesesIdeal,
        'porc_meses_ideal' => $porcMesesIdeal,
        'vr_recibido_anio_canon' => $vrRecibidoAnioCanon,
        'vr_recibido_anio_derechos' => $vrRecibidoAnioDerechos,
        'total_esperado_anio' => $totalEsperadoAnio,
        'tasa_real_admon' => $tasaRealAdmon,
        'tasa_real_derechos' => $tasaRealDerechos,
        'meses_real' => $mesesRealProm,
        'porc_meses_real' => $porcMesesReal,
        'vr_real_anio_canon' => $vrRealAnioCanon,
        'vr_real_anio_derechos' => $vrRealAnioDerechos,
        'total_real_anio' => $totalRealAnio,
        'afectacion' => $afectacion,
        'vr_a_valorar_base_canon' => $vrAValorarBaseCanon,
        'vr_a_valorar_base_real' => $vrAValorarBaseReal,
        'vr_a_valorar' => $vrAValorar,
        'contratos_capados_12' => $contratosCapados12,
      ],
      'mes' => $mesNum,
      'year' => $year,
      'scope' => $globalMode ? 'global' : 'empleado',
      'id_empleado' => $globalMode ? '' : (string) $idEmpleadoRaw,
      'id_empleado_resuelto' => $idCandidates,
      'rango' => [
        'inicio' => date('Y-m-d', $firstDayTs),
        'fin' => date('Y-m-d', $lastDayTs),
      ],
    ]);
  }

  public static function regenerarSnapshotTickets(): void
  {
    $expectedKey = trim((string)(
      getenv('REPORTES_GERENCIALES_SHARED_KEY')
      ?: getenv('OTHERS_APPS_SHARED_KEY')
      ?: ''
    ));
    if ($expectedKey !== '') {
      $providedKey = trim((string)(
        ($_SERVER['HTTP_X_REPORTES_SHARED_KEY'] ?? '')
        ?: ($_SERVER['HTTP_X_OTHERS_APPS_KEY'] ?? '')
        ?: param('shared_key', '')
      ));
      if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        json([
          'success' => false,
          'message' => 'No autorizado.',
        ], 401);
        return;
      }
    }

    $fecha = trim((string)param('fecha', ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      json([
        'success' => false,
        'message' => 'Parametro fecha invalido. Use YYYY-MM-DD.',
      ], 400);
      return;
    }
    $hoy = date('Y-m-d');
    $forcePast = (string)param('force', '0') === '1';
    if ($fecha < $hoy && !$forcePast) {
      json([
        'success' => false,
        'message' => 'No se regeneran snapshots de tickets anteriores a hoy. Esas fotos conservan la metodologia historica.',
        'fecha' => $fecha,
        'cutover' => $hoy,
        'hint' => 'Agregue force=1 si realmente desea recalcular el bloque tickets de una fecha historica.',
      ], 409);
      return;
    }

    $idEmpleadoParam = trim((string)param('id_empleado', ''));
    $idEmpleado = (is_numeric($idEmpleadoParam) && (int)$idEmpleadoParam > 0)
      ? (int)$idEmpleadoParam
      : null;

    $db = db();
    $tablaSnap = DB_PREFIX . 'jet_cct_historial_snapshot';
    $tablaEsc = $db->real_escape_string($tablaSnap);
    $exists = $db->query("SHOW TABLES LIKE '{$tablaEsc}'");
    if (!$exists || (int)$exists->num_rows === 0) {
      json([
        'success' => false,
        'message' => 'Tabla de snapshot no encontrada.',
        'tabla' => $tablaSnap,
      ], 500);
      return;
    }

    $whereId = $idEmpleado !== null ? " AND id_empleado = {$idEmpleado}" : '';
    $sqlRows = "SELECT id_empleado, datos_json FROM `{$tablaSnap}` WHERE fecha_snapshot = '" . $db->real_escape_string($fecha) . "'{$whereId}";
    $resRows = $db->query($sqlRows);
    if (!$resRows) {
      json(['success' => false, 'message' => $db->error], 500);
      return;
    }

    $total = 0;
    $updated = 0;
    $failed = 0;
    $skipped = 0;
    $detalles = [];

    while ($row = $resRows->fetch_assoc()) {
      $total++;
      $idEmp = (int)($row['id_empleado'] ?? 0);
      if ($idEmp <= 0) {
        $skipped++;
        $detalles[] = ['id_empleado' => $idEmp, 'status' => 'omitido', 'motivo' => 'id_empleado invalido'];
        continue;
      }

      $payload = json_decode((string)($row['datos_json'] ?? ''), true);
      if (!is_array($payload)) {
        $skipped++;
        $detalles[] = ['id_empleado' => $idEmp, 'status' => 'omitido', 'motivo' => 'datos_json invalido'];
        continue;
      }

      $nombre = trim((string)($payload['funcionario']['nombre'] ?? ''));
      if ($nombre === '') {
        $nombre = self::resolveNombreFuncionarioById($db, $idEmp);
      }
      if ($nombre === '') {
        $nombre = "ID {$idEmp}";
      }

      $tickets = self::buildTicketsSnapshotByFecha($db, $idEmp, $fecha);
      $payload['funcionario'] = [
        'id' => $idEmp,
        'nombre' => $nombre,
      ];
      $payload['tickets'] = $tickets;
      $payload['capturado_en'] = date('Y-m-d H:i:s');

      $jsonString = json_encode($payload, JSON_UNESCAPED_UNICODE);
      if (!is_string($jsonString) || $jsonString === '') {
        $failed++;
        $detalles[] = ['id_empleado' => $idEmp, 'status' => 'error', 'motivo' => 'error serializando JSON'];
        continue;
      }
      $jsonEsc = $db->real_escape_string($jsonString);
      $sqlUpd = "UPDATE `{$tablaSnap}` SET datos_json = '{$jsonEsc}' WHERE fecha_snapshot = '" . $db->real_escape_string($fecha) . "' AND id_empleado = {$idEmp} LIMIT 1";
      if ($db->query($sqlUpd)) {
        $updated++;
        $detalles[] = ['id_empleado' => $idEmp, 'status' => 'actualizado'];
      } else {
        $failed++;
        $detalles[] = ['id_empleado' => $idEmp, 'status' => 'error', 'motivo' => $db->error];
      }
    }

    json([
      'success' => true,
      'fecha' => $fecha,
      'id_empleado' => $idEmpleado,
      'total_encontrados' => $total,
      'actualizados' => $updated,
      'omitidos' => $skipped,
      'errores' => $failed,
      'detalles' => $detalles,
    ]);
  }

  public static function regenerarSnapshotOperativo(): void
  {
    $expectedKey = trim((string)(
      getenv('REPORTES_GERENCIALES_SHARED_KEY')
      ?: getenv('OTHERS_APPS_SHARED_KEY')
      ?: ''
    ));
    if ($expectedKey !== '') {
      $providedKey = trim((string)(
        ($_SERVER['HTTP_X_REPORTES_SHARED_KEY'] ?? '')
        ?: ($_SERVER['HTTP_X_OTHERS_APPS_KEY'] ?? '')
        ?: param('shared_key', '')
      ));
      if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        json(['success' => false, 'message' => 'No autorizado.'], 401);
        return;
      }
    }

    $fecha = trim((string)param('fecha', ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      json([
        'success' => false,
        'message' => 'Parametro fecha invalido. Use YYYY-MM-DD.',
      ], 400);
      return;
    }

    $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
    $script = __DIR__ . '/CapturaHistorial.php';
    if (!file_exists($script)) {
      json(['success' => false, 'message' => 'Script CapturaHistorial.php no encontrado.'], 500);
      return;
    }

    $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($script)
      . ' --date=' . escapeshellarg($fecha) . ' --skip-tickets';

    $output = [];
    $exitCode = 1;
    @exec($cmd . ' 2>&1', $output, $exitCode);

    json([
      'success' => $exitCode === 0,
      'fecha' => $fecha,
      'modo' => 'sin_tickets',
      'exit_code' => $exitCode,
      'command' => $cmd,
      'output' => $output,
      'message' => $exitCode === 0
        ? 'Snapshot regenerado (avisos, retoques, actualizaciones y revisiones).'
        : 'Fallo la ejecucion del regenerador.',
    ], $exitCode === 0 ? 200 : 500);
  }

  private static function ejecutarRegeneradorPorModo(string $fecha, string $flag, string $modo): array
  {
    $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
    $script = __DIR__ . '/CapturaHistorial.php';
    if (!file_exists($script)) {
      return [
        'success' => false,
        'status' => 500,
        'payload' => ['success' => false, 'message' => 'Script CapturaHistorial.php no encontrado.'],
      ];
    }
    $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($script)
      . ' --date=' . escapeshellarg($fecha) . ' ' . $flag;
    $output = [];
    $exitCode = 1;
    @exec($cmd . ' 2>&1', $output, $exitCode);
    return [
      'success' => $exitCode === 0,
      'status' => $exitCode === 0 ? 200 : 500,
      'payload' => [
        'success' => $exitCode === 0,
        'fecha' => $fecha,
        'modo' => $modo,
        'exit_code' => $exitCode,
        'command' => $cmd,
        'output' => $output,
      ],
    ];
  }

  private static function validarRegeneracionSimple(): ?array
  {
    $expectedKey = trim((string)(
      getenv('REPORTES_GERENCIALES_SHARED_KEY')
      ?: getenv('OTHERS_APPS_SHARED_KEY')
      ?: ''
    ));
    if ($expectedKey !== '') {
      $providedKey = trim((string)(
        ($_SERVER['HTTP_X_REPORTES_SHARED_KEY'] ?? '')
        ?: ($_SERVER['HTTP_X_OTHERS_APPS_KEY'] ?? '')
        ?: param('shared_key', '')
      ));
      if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        return ['ok' => false, 'status' => 401, 'message' => 'No autorizado.'];
      }
    }

    $fecha = trim((string)param('fecha', ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
      return [
        'ok' => false,
        'status' => 400,
        'message' => 'Parametro fecha invalido. Use YYYY-MM-DD.',
      ];
    }
    return ['ok' => true, 'fecha' => $fecha];
  }

  public static function regenerarSnapshotAvisos(): void
  {
    $valid = self::validarRegeneracionSimple();
    if (!$valid || empty($valid['ok'])) {
      json(['success' => false, 'message' => $valid['message'] ?? 'Solicitud invalida.'], (int)($valid['status'] ?? 400));
      return;
    }
    $run = self::ejecutarRegeneradorPorModo((string)$valid['fecha'], '--only-avisos', 'solo_avisos');
    json($run['payload'], (int)$run['status']);
  }

  public static function regenerarSnapshotActualizaciones(): void
  {
    $valid = self::validarRegeneracionSimple();
    if (!$valid || empty($valid['ok'])) {
      json(['success' => false, 'message' => $valid['message'] ?? 'Solicitud invalida.'], (int)($valid['status'] ?? 400));
      return;
    }
    $run = self::ejecutarRegeneradorPorModo((string)$valid['fecha'], '--only-actualizaciones', 'solo_actualizaciones');
    json($run['payload'], (int)$run['status']);
  }

  public static function regenerarSnapshotRevisiones(): void
  {
    $valid = self::validarRegeneracionSimple();
    if (!$valid || empty($valid['ok'])) {
      json(['success' => false, 'message' => $valid['message'] ?? 'Solicitud invalida.'], (int)($valid['status'] ?? 400));
      return;
    }
    $run = self::ejecutarRegeneradorPorModo((string)$valid['fecha'], '--only-revisiones', 'solo_revisiones');
    json($run['payload'], (int)$run['status']);
  }

  private static function resolveNombreFuncionarioById(mysqli $db, int $idEmpleado): string
  {
    $tablaFunc = DB_PREFIX . 'jet_cct_funcionarios';
    $tablaEsc = $db->real_escape_string($tablaFunc);
    $exists = $db->query("SHOW TABLES LIKE '{$tablaEsc}'");
    if (!$exists || (int)$exists->num_rows === 0) {
      return '';
    }
    $res = $db->query("SELECT nombre FROM `{$tablaFunc}` WHERE id_empleado = {$idEmpleado} LIMIT 1");
    if (!$res || (int)$res->num_rows === 0) {
      return '';
    }
    $row = $res->fetch_assoc();
    return trim((string)($row['nombre'] ?? ''));
  }

  private static function normalizarTextoTemaTicketLocal(string $valor): string
  {
    $texto = trim($valor);
    if ($texto === '') return '';
    $lower = function_exists('mb_strtolower') ? mb_strtolower($texto, 'UTF-8') : strtolower($texto);
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $lower);
    $normalizado = $ascii !== false ? $ascii : $lower;
    $normalizado = preg_replace('/[^a-z0-9]+/u', ' ', $normalizado);
    return trim((string)preg_replace('/\s+/u', ' ', (string)$normalizado));
  }

  private static function canonizarTemaAyudaTicketLocal(string $tema): string
  {
    $norm = self::normalizarTextoTemaTicketLocal($tema);
    if ($norm === '') return '';
    $map = [
      'procesos juridicos' => 'Procesos juridicos',
      'proceso juridico' => 'Procesos juridicos',
      'proceso juridicos' => 'Procesos juridicos',
      'procesos juridico' => 'Procesos juridicos',
      'solicitud contractual' => 'Solicitud contractual',
      'solicitudes contractuales' => 'Solicitud contractual',
      'solicitud de servicios publicos' => 'Solicitud de servicios publicos',
      'solicitud de servicio publico' => 'Solicitud de servicios publicos',
      'solicitud servicios publicos' => 'Solicitud de servicios publicos',
      'solicitud servicio publico' => 'Solicitud de servicios publicos',
      'retencion de contrato' => 'Retencion de contrato',
      'retencion contractual' => 'Retencion de contrato',
      'retencion contrato' => 'Retencion de contrato',
      'reparaciones necesarias' => 'Reparaciones necesarias',
      'reparacion necesaria' => 'Reparaciones necesarias',
      'reparaciones locativas' => 'Reparaciones locativas',
      'reparacion locativa' => 'Reparaciones locativas',
      'mejoras utiles' => 'Mejoras utiles',
      'mejora util' => 'Mejoras utiles',
      'reparaciones voluntarias' => 'Reparaciones voluntarias',
      'reparacion voluntaria' => 'Reparaciones voluntarias',
      'reparaciones antes de la entrega' => 'Reparaciones antes de la entrega',
      'reparacion antes de la entrega' => 'Reparaciones antes de la entrega',
      'reparaciones antes entrega' => 'Reparaciones antes de la entrega',
      'reparacion antes entrega' => 'Reparaciones antes de la entrega',
      'entrega de inmuebles' => 'Entrega de inmuebles',
      'entrega de inmueble' => 'Entrega de inmuebles',
      'entrega inmueble' => 'Entrega de inmuebles',
      'entrega inmuebles' => 'Entrega de inmuebles',
      'entregas de inmuebles' => 'Entrega de inmuebles',
      'recibo de inmuebles' => 'Recibo de inmuebles',
      'recibo de inmueble' => 'Recibo de inmuebles',
      'recibo inmueble' => 'Recibo de inmuebles',
      'recibo inmuebles' => 'Recibo de inmuebles',
      'recibos de inmuebles' => 'Recibo de inmuebles',
      'revision preventiva' => 'Revision preventiva',
      'revisiones preventivas' => 'Revision preventiva',
      'revisiones preventiva' => 'Revision preventiva',
      'revision preventivo' => 'Revision preventiva',
      'revisiones preventivo' => 'Revision preventiva',
      'revision preventiva de inmuebles' => 'Revision preventiva',
      'revision preventiva de inmueble' => 'Revision preventiva',
      'revisiones preventivas de inmuebles' => 'Revision preventiva',
      'revisiones preventivas de inmueble' => 'Revision preventiva',
    ];
    return $map[$norm] ?? trim($tema);
  }

  private static function buildTicketsSnapshotByFecha(mysqli $db, int $idEmpleado, string $fechaSnapshot): array
  {
    $tableTickets = DB_PREFIX . 'jet_cct_tickets';
    $hoy = SkcColombiaBusinessCalendar::timestamp($fechaSnapshot . ' 23:59:59');
    if ($hoy === null) {
      throw new InvalidArgumentException('Fecha snapshot invalida; use YYYY-MM-DD.');
    }
    $refFechaExpr = "COALESCE(NULLIF(cct_modified, '0000-00-00 00:00:00'), cct_created)";

    $sql = "SELECT cct_created, cct_modified, tema_ayuda, estado, medio, departamento, estado_comercial, estado_administrativo
            FROM `{$tableTickets}`
            WHERE estado IN ('Nuevo', 'En proceso')
              AND id_empleado = {$idEmpleado}
              AND {$refFechaExpr} IS NOT NULL";
    $res = $db->query($sql);
    $slaConfig = TicketsSla::getConfig($db);

    $total = 0;
    $cumple = 0;
    $incumple = 0;
    $porTema = [];
    $porEstado = [];
    $porMedio = [];
    $porDepartamento = [];
    $porEstadoCom = [];
    $porEstadoAdm = [];
    $serieMensual = array_fill(1, 12, 0);
    $serieAnualMap = [];

    $initBucket = static function (string $categoria): array {
      return [
        'categoria' => $categoria,
        'total' => 0,
        'cumple' => 0,
        'incumple' => 0,
        'porcentaje_cumple' => 0,
        'porcentaje_incumple' => 0,
      ];
    };
    $addBucket = static function (array &$map, string $categoria, bool $cumpleFlag) use ($initBucket): void {
      $key = strtoupper(trim($categoria));
      if ($key === '') {
        $key = 'SIN_DATO';
        $categoria = 'Sin dato';
      }
      if (!isset($map[$key])) {
        $map[$key] = $initBucket($categoria);
      }
      $map[$key]['total']++;
      if ($cumpleFlag) $map[$key]['cumple']++;
      else $map[$key]['incumple']++;
    };

    $temasBaseSnapshot = [
      'Procesos juridicos',
      'Solicitud contractual',
      'Solicitud de servicios publicos',
      'Retencion de contrato',
      'Reparaciones necesarias',
      'Reparaciones locativas',
      'Mejoras utiles',
      'Reparaciones voluntarias',
      'Reparaciones antes de la entrega',
      'Entrega de inmuebles',
      'Recibo de inmuebles',
      'Revision preventiva',
    ];
    foreach ($temasBaseSnapshot as $temaBase) {
      $temaLabel = trim((string)$temaBase);
      if ($temaLabel === '') continue;
      $temaKey = function_exists('mb_strtoupper') ? mb_strtoupper($temaLabel, 'UTF-8') : strtoupper($temaLabel);
      if (!isset($porTema[$temaKey])) {
        $porTema[$temaKey] = $initBucket($temaLabel);
      }
    }

    if ($res) {
      while ($row = $res->fetch_assoc()) {
        $temaRaw = trim((string)($row['tema_ayuda'] ?? ''));
        $fechaRef = TicketsSla::parseTicketAttentionTs($row);
        if (!$fechaRef) continue;

        $dias = TicketsSla::elapsedBusinessDays($fechaRef, $hoy);
        $sla = TicketsSla::calculateState($temaRaw, $dias, $slaConfig);
        $cumpleFlag = empty($sla['is_overdue']);
        $total++;
        if ($cumpleFlag) $cumple++;
        else $incumple++;

        $tema = self::canonizarTemaAyudaTicketLocal($temaRaw);
        $estado = trim((string)($row['estado'] ?? ''));
        $medio = trim((string)($row['medio'] ?? ''));
        $departamento = trim((string)($row['departamento'] ?? ''));
        $estadoCom = trim((string)($row['estado_comercial'] ?? ''));
        $estadoAdm = trim((string)($row['estado_administrativo'] ?? ''));

        $addBucket($porTema, $tema !== '' ? $tema : 'Sin tema', $cumpleFlag);
        $addBucket($porEstado, $estado !== '' ? $estado : 'Sin estado', $cumpleFlag);
        $addBucket($porMedio, $medio !== '' ? $medio : 'Sin medio', $cumpleFlag);
        $addBucket($porDepartamento, $departamento !== '' ? $departamento : 'Sin departamento', $cumpleFlag);
        $addBucket($porEstadoCom, $estadoCom !== '' ? $estadoCom : 'Sin estado', $cumpleFlag);
        $addBucket($porEstadoAdm, $estadoAdm !== '' ? $estadoAdm : 'Sin estado', $cumpleFlag);

        $refDate = SkcColombiaBusinessCalendar::parse($fechaRef);
        $refYear = (int)$refDate->format('Y');
        $refMonth = (int)$refDate->format('n');
        $targetYear = (int)substr($fechaSnapshot, 0, 4);
        if ($refYear === $targetYear) {
          $serieMensual[$refMonth] = ($serieMensual[$refMonth] ?? 0) + 1;
        }
        if (!isset($serieAnualMap[$refYear])) {
          $serieAnualMap[$refYear] = 0;
        }
        $serieAnualMap[$refYear] += 1;
      }
    }

    $finalizarBuckets = static function (array &$map): void {
      foreach ($map as $key => $bucket) {
        $t = (int)($bucket['total'] ?? 0);
        $bucket['porcentaje_cumple'] = $t > 0 ? round(((int)$bucket['cumple'] / $t) * 100, 1) : 0;
        $bucket['porcentaje_incumple'] = $t > 0 ? round(((int)$bucket['incumple'] / $t) * 100, 1) : 0;
        $map[$key] = $bucket;
      }
    };
    $finalizarBuckets($porTema);
    $finalizarBuckets($porEstado);
    $finalizarBuckets($porMedio);
    $finalizarBuckets($porDepartamento);
    $finalizarBuckets($porEstadoCom);
    $finalizarBuckets($porEstadoAdm);

    $serieMensualArr = [];
    for ($m = 1; $m <= 12; $m++) {
      $serieMensualArr[] = ['month' => $m, 'total' => $serieMensual[$m] ?? 0];
    }
    ksort($serieAnualMap);
    $serieAnualArr = [];
    foreach ($serieAnualMap as $yy => $count) {
      $serieAnualArr[] = ['year' => (int)$yy, 'total' => (int)$count];
    }

    return [
      'total' => $total,
      'cumple' => $cumple,
      'incumple' => $incumple,
      'porcentaje_cumple' => $total > 0 ? round(($cumple / $total) * 100, 1) : 0,
      'porcentaje_incumple' => $total > 0 ? round(($incumple / $total) * 100, 1) : 0,
      'por_tema' => array_values($porTema),
      'por_estado' => array_values($porEstado),
      'por_medio' => array_values($porMedio),
      'por_departamento' => array_values($porDepartamento),
      'por_estado_comercial' => array_values($porEstadoCom),
      'por_estado_administrativo' => array_values($porEstadoAdm),
      'sla_calendar' => SkcColombiaBusinessCalendar::metadata(),
      'dia_habil' => SkcColombiaBusinessCalendar::isBusinessDay($fechaSnapshot),
      'serie_mensual' => $serieMensualArr,
      'serie_anual' => $serieAnualArr,
    ];
  }

  private static function fetchServiciosArrendatarioFromCarteraApi(int $year, int $mesNum, ?int $areaId): ?array
  {
    $bases = [];
    $seen = [];
    $addBase = static function (string $url) use (&$bases, &$seen): void {
      $u = trim($url);
      if ($u === '') return;
      if (isset($seen[$u])) return;
      $seen[$u] = true;
      $bases[] = $u;
    };

    $addBase((string)(getenv('CARTERA_SERVICIOS_API_URL') ?: ''));
    $addBase((string)(getenv('REPORTES_CARTERA_SERVICIOS_API_URL') ?: ''));

    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
      $addBase('https://' . $host . '/finanzas/public/api/recaudos/compensacion-servicios');
      $addBase('https://' . $host . '/public/api/recaudos/compensacion-servicios');
    }

    $addBase('https://finanzas.skcinmobiliaria.com/public/api/recaudos/compensacion-servicios');
    $addBase('https://skcinmobiliaria.com/finanzas/public/api/recaudos/compensacion-servicios');

    if ($bases === []) {
      return null;
    }

    $params = [
      'anio' => $year,
      'mes_num' => $mesNum,
    ];
    if ($areaId !== null && $areaId > 0) {
      $params['area_id'] = $areaId;
    }
    $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

    $headers = [
      'Accept: application/json',
      'X-Requested-With: XMLHttpRequest',
    ];
    $sharedKey = trim((string)(
      getenv('REPORTES_GERENCIALES_SHARED_KEY')
      ?: getenv('CARTERA_SERVICE_SHARED_KEY')
      ?: getenv('OTHERS_APPS_SHARED_KEY')
      ?: ''
    ));
    if ($sharedKey !== '') {
      $headers[] = 'X-Others-Apps-Key: ' . $sharedKey;
      $headers[] = 'X-Reportes-Shared-Key: ' . $sharedKey;
    }

    $attempts = [];
    foreach ($bases as $base) {
      $url = $base . (strpos($base, '?') === false ? '?' : '&') . $query;
      $res = self::httpGetJson($url, $headers);

      $data = is_array($res['data'] ?? null) ? $res['data'] : null;
      $status = (int)($res['status'] ?? 0);
      $snippet = trim((string)($res['snippet'] ?? ''));
      $attempts[] = [
        'url' => $url,
        'status' => $status,
        'ok_json' => is_array($data),
        'snippet' => $snippet,
      ];

      if (!is_array($data)) {
        continue;
      }

      if (array_key_exists('ok', $data) && !array_key_exists('success', $data)) {
        $data['success'] = (bool)$data['ok'];
      }
      if (!empty($data['success'])) {
        $data['endpoint'] = $url;
        if (!isset($data['source'])) {
          $data['source'] = 'cartera_recaudos_api';
        }
        return $data;
      }
    }

    return [
      'success' => false,
      'warning' => 'No se pudo consumir API de cartera para servicios arrendatario.',
      'attempts' => $attempts,
    ];
  }

  private static function httpGetJson(string $url, array $headers = []): array
  {
    $timeout = 20;
    if (function_exists('curl_init')) {
      $ch = curl_init($url);
      curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Reportes-Gerenciales-Backend/CompensacionSKC',
      ]);
      $raw = curl_exec($ch);
      $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
      curl_close($ch);
      if (!is_string($raw)) {
        return ['status' => $status, 'data' => null, 'snippet' => ''];
      }
      $snippet = substr(trim($raw), 0, 220);
      return [
        'status' => $status,
        'data' => self::decodeJsonLenient($raw),
        'snippet' => $snippet,
      ];
    }

    $ctx = stream_context_create([
      'http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers) . "\r\n",
        'timeout' => $timeout,
        'ignore_errors' => true,
      ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string)$http_response_header[0], $m) === 1) {
      $status = (int)$m[1];
    }
    if (!is_string($raw)) {
      return ['status' => $status, 'data' => null, 'snippet' => ''];
    }
    $snippet = substr(trim($raw), 0, 220);
    return [
      'status' => $status,
      'data' => self::decodeJsonLenient($raw),
      'snippet' => $snippet,
    ];
  }

  private static function decodeJsonLenient(string $raw): ?array
  {
    $text = trim($raw);
    if ($text === '') return null;
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
      $text = substr($text, 3);
    }
    $decoded = json_decode($text, true);
    if (is_array($decoded)) return $decoded;

    $first = strpos($text, '{');
    $last = strrpos($text, '}');
    if ($first === false || $last === false || $last <= $first) {
      return null;
    }
    $candidate = substr($text, $first, ($last - $first + 1));
    $decoded = json_decode($candidate, true);
    return is_array($decoded) ? $decoded : null;
  }

  private static function connectServiciosCarteraDb(string $requiredTable = ''): ?array
  {
    $defaultDbName = trim((string)(getenv('CARTERA_DB_NAME') ?: ''));
    if ($defaultDbName === '') {
      $defaultDbName = 'u350704768_gestion_skc';
    }

    $candidates = [];
    $seen = [];
    $addCandidate = static function (array $cfg, string $source) use (&$candidates, &$seen): void {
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
        'source' => $source,
      ];
    };

    // Prioridad 1: credenciales del proyecto finanzas (db.md).
    $finanzasDbMd = __DIR__ . '/../finanzas/db.md';
    if (is_file($finanzasDbMd) && is_readable($finanzasDbMd)) {
      $raw = @file_get_contents($finanzasDbMd);
      if (is_string($raw) && trim($raw) !== '') {
        $pairs = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
          $txt = trim((string)$line);
          if ($txt === '' || strpos($txt, '=') === false) continue;
          [$k, $v] = array_map('trim', explode('=', $txt, 2));
          if ($k === '') continue;
          $pairs[strtolower($k)] = $v;
        }
        $addCandidate([
          'host' => (string)($pairs['host'] ?? ''),
          'user' => (string)($pairs['user'] ?? ''),
          'pass' => (string)($pairs['pass'] ?? ''),
          'name' => (string)($pairs['db'] ?? ''),
          'port' => (int)($pairs['port'] ?? 3306),
        ], 'finanzas_db_md');
      }
    }

    $addCandidate([
      'host' => getenv('CARTERA_DB_HOST') !== false ? (string)getenv('CARTERA_DB_HOST') : '',
      'user' => getenv('CARTERA_DB_USER') !== false ? (string)getenv('CARTERA_DB_USER') : '',
      'pass' => getenv('CARTERA_DB_PASS') !== false ? (string)getenv('CARTERA_DB_PASS') : '',
      'name' => getenv('CARTERA_DB_NAME') !== false ? (string)getenv('CARTERA_DB_NAME') : '',
      'port' => (int)(getenv('CARTERA_DB_PORT') !== false ? getenv('CARTERA_DB_PORT') : 3306),
    ], 'env_cartera');

    $addCandidate([
      'host' => getenv('LEGACY_DB_HOST') !== false ? (string)getenv('LEGACY_DB_HOST') : '',
      'user' => getenv('LEGACY_DB_USER') !== false ? (string)getenv('LEGACY_DB_USER') : '',
      'pass' => getenv('LEGACY_DB_PASS') !== false ? (string)getenv('LEGACY_DB_PASS') : '',
      'name' => getenv('LEGACY_DB_NAME') !== false ? (string)getenv('LEGACY_DB_NAME') : '',
      'port' => (int)(getenv('LEGACY_DB_PORT') !== false ? getenv('LEGACY_DB_PORT') : 3306),
    ], 'env_legacy');

    $addCandidate([
      'host' => (string)param('cartera_db_host', ''),
      'user' => (string)param('cartera_db_user', ''),
      'pass' => (string)param('cartera_db_pass', ''),
      'name' => (string)param('cartera_db_name', ''),
      'port' => (int)param('cartera_db_port', 3306),
    ], 'request_params');

    $addCandidate([
      'host' => (defined('FINANZAS_MD_DB_HOST') ? FINANZAS_MD_DB_HOST : ''),
      'user' => (defined('FINANZAS_MD_DB_USER') ? FINANZAS_MD_DB_USER : ''),
      'pass' => (defined('FINANZAS_MD_DB_PASS') ? FINANZAS_MD_DB_PASS : ''),
      'name' => (defined('FINANZAS_MD_DB_NAME') ? FINANZAS_MD_DB_NAME : ''),
      'port' => 3306,
    ], 'finanzas_db_md_hardcoded');

    $addCandidate([
      'host' => DB_HOST,
      'user' => DB_USER,
      'pass' => DB_PASS,
      'name' => $defaultDbName,
      'port' => 3306,
    ], 'same_host_same_user');

    $addCandidate([
      'host' => (defined('CARTERA_DB_HOST') ? CARTERA_DB_HOST : ''),
      'user' => (defined('CARTERA_DB_USER') ? CARTERA_DB_USER : ''),
      'pass' => (defined('CARTERA_DB_PASS') ? CARTERA_DB_PASS : ''),
      'name' => (defined('CARTERA_DB_NAME') ? CARTERA_DB_NAME : ''),
      'port' => 3306,
    ], 'cartera_default');

    $addCandidate([
      'host' => (defined('CARTERA_IPV4_DB_HOST') ? CARTERA_IPV4_DB_HOST : ''),
      'user' => (defined('CARTERA_IPV4_DB_USER') ? CARTERA_IPV4_DB_USER : ''),
      'pass' => (defined('CARTERA_IPV4_DB_PASS') ? CARTERA_IPV4_DB_PASS : ''),
      'name' => (defined('CARTERA_IPV4_DB_NAME') ? CARTERA_IPV4_DB_NAME : ''),
      'port' => 3306,
    ], 'cartera_default_ipv4');

    mysqli_report(MYSQLI_REPORT_OFF);
    foreach ($candidates as $cfg) {
      $test = mysqli_init();
      if (!$test instanceof \mysqli) {
        continue;
      }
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
        if ($requiredTable !== '') {
          $tableEsc = $test->real_escape_string($requiredTable);
          $tableRes = @$test->query("SHOW TABLES LIKE '{$tableEsc}'");
          $hasTable = $tableRes !== false && (int)$tableRes->num_rows > 0;
          if (!$hasTable) {
            $test->close();
            continue;
          }
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return [
          'db' => $test,
          'source' => (string)($cfg['source'] ?? 'unknown'),
          'config' => $cfg,
        ];
      }
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    return null;
  }

  private static function mesNumAAbrev(int $mes): string
  {
    $abrevs = [
      1 => 'Ene',
      2 => 'Feb',
      3 => 'Mar',
      4 => 'Abr',
      5 => 'May',
      6 => 'Jun',
      7 => 'Jul',
      8 => 'Ago',
      9 => 'Sep',
      10 => 'Oct',
      11 => 'Nov',
      12 => 'Dic',
    ];
    return $abrevs[$mes] ?? 'Ene';
  }
}
