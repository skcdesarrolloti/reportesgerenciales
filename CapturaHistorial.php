<?php

/**
 * CapturaHistorial.php v2
 * Script ejecutado diariamente (cron job) para capturar snapshots con JSON por funcionario
 * 
 * Estructura:
 * - Una tabla: wp_jet_cct_historial_snapshot
 * - Un registro por (fecha, id_empleado) con datos_json consolidado
 * 
 * Uso: php CapturaHistorial.php
 * Cron: /usr/bin/php /home/u.../public_html/reportesgerenciales/CapturaHistorial.php
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/logs/historial.log');


require_once __DIR__ . '/config.php';
require_once __DIR__ . '/TicketsSla.php';
require_once __DIR__ . '/RevisionesCumplimiento.php';

class CapturaHistorial
{
  private $db;
  private $fecha_snapshot;
  private $tabla_snapshot;
  private $only_tickets;
  private $skip_tickets;
  private $only_avisos;
  private $only_actualizaciones;
  private $only_revisiones;
  private $only_casos;

  public function __construct(array $opts = [])
  {
    $fecha = isset($opts['fecha_snapshot']) ? trim((string)$opts['fecha_snapshot']) : '';
    if ($fecha !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || !SkcColombiaBusinessCalendar::parse($fecha))) {
      throw new InvalidArgumentException('Fecha snapshot invalida; use YYYY-MM-DD.');
    }
    $this->fecha_snapshot = $fecha !== '' ? $fecha : (new DateTimeImmutable('now', new DateTimeZone(SkcColombiaBusinessCalendar::TIMEZONE)))->format('Y-m-d');
    $this->db = db();
    $this->tabla_snapshot = DB_PREFIX . 'jet_cct_historial_snapshot';
    $this->only_tickets = !empty($opts['only_tickets']);
    $this->skip_tickets = !empty($opts['skip_tickets']);
    $this->only_avisos = !empty($opts['only_avisos']);
    $this->only_actualizaciones = !empty($opts['only_actualizaciones']);
    $this->only_revisiones = !empty($opts['only_revisiones']);
    $this->only_casos = !empty($opts['only_casos']);
  }

  /**
   * Obtiene todos los funcionarios activos
   */
  private function obtenerFuncionarios()
  {
    $sql = "SELECT id_empleado, nombre FROM " . DB_PREFIX . "jet_cct_funcionarios 
            WHERE activo = 'Si' ORDER BY nombre ASC";
    $res = $this->db->query($sql);

    $funcionarios = [];
    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $funcionarios[] = $row;
      }
    }
    return $funcionarios;
  }

  private function columnaExiste($tabla, $columna)
  {
    static $cache = [];
    $key = $tabla . '|' . $columna;
    if (isset($cache[$key])) {
      return $cache[$key];
    }

    $tablaEsc = $this->db->real_escape_string($tabla);
    $colEsc = $this->db->real_escape_string($columna);
    $res = $this->db->query("SHOW COLUMNS FROM `{$tablaEsc}` LIKE '{$colEsc}'");
    $ok = $res && $res->num_rows > 0;
    $cache[$key] = $ok;
    return $ok;
  }

  private function getConfInt($funcion, $default)
  {
    $tabla = DB_PREFIX . 'jet_cct_confi_sistema';
    $tablaEsc = $this->db->real_escape_string($tabla);
    $check = $this->db->query("SHOW TABLES LIKE '{$tablaEsc}'");
    if (!$check || $check->num_rows === 0) {
      return (int)$default;
    }

    $funcEsc = $this->db->real_escape_string($funcion);
    $res = $this->db->query("SELECT valor FROM {$tabla} WHERE funcion = '{$funcEsc}' LIMIT 1");
    if (!$res || $res->num_rows === 0) {
      return (int)$default;
    }

    $row = $res->fetch_assoc();
    if (!$row || !isset($row['valor']) || !is_numeric($row['valor'])) {
      return (int)$default;
    }

    return (int)$row['valor'];
  }

  private function tablaExiste($tabla)
  {
    $tablaEsc = $this->db->real_escape_string($tabla);
    $res = $this->db->query("SHOW TABLES LIKE '{$tablaEsc}'");
    return $res && $res->num_rows > 0;
  }

  private function obtenerTablaContratos()
  {
    $candidatas = [
      DB_PREFIX . 'jet_cct_contratos_arrendamiento',
      DB_PREFIX . 'jet_cct_contratos',
    ];

    foreach ($candidatas as $tabla) {
      if ($this->tablaExiste($tabla)) {
        return $tabla;
      }
    }

    return '';
  }

  private function resolverCampoEmpleadoContratos($tablaContratos)
  {
    foreach (['id_empleado', 'id_funcionario'] as $campo) {
      if ($this->columnaExiste($tablaContratos, $campo)) {
        return $campo;
      }
    }
    return '';
  }


  private function serieMesesVacia()
  {
    $out = [];
    for ($m = 1; $m <= 12; $m++) {
      $out[] = [
        'month' => $m,
        'total' => 0,
      ];
    }
    return $out;
  }

  private function parseUnixTs($valor)
  {
    if ($valor === null || $valor === '') {
      return 0;
    }
    if (is_numeric($valor)) {
      $ts = (int)$valor;
      // Soporta UNIX en milisegundos.
      if ($ts > 9999999999) {
        $ts = (int)floor($ts / 1000);
      }
      return $ts > 0 ? $ts : 0;
    }
    $ts = strtotime((string)$valor);
    return $ts === false ? 0 : (int)$ts;
  }

  private function sumarMesesUnixTs($ts, $meses)
  {
    $base = (int)$ts;
    $add = (int)$meses;
    if ($base <= 0 || $add <= 0) {
      return 0;
    }
    try {
      $dt = new DateTime('@' . $base);
      $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
      $dt->modify('+' . $add . ' months');
      return (int)$dt->getTimestamp();
    } catch (Exception $e) {
      return 0;
    }
  }

  private function primerTimestampPositivo(array $valores)
  {
    foreach ($valores as $valor) {
      $ts = $this->parseUnixTs($valor);
      if ($ts > 0) {
        return $ts;
      }
    }
    return 0;
  }

  private function avisosParsearFecha($valor)
  {
    if ($valor === null || $valor === '') {
      return 0;
    }
    if (is_numeric($valor)) {
      return (int)$valor;
    }
    $ts = strtotime((string)$valor);
    return $ts === false ? 0 : (int)$ts;
  }

  private function avisosGetDiasMax($tipo_negocio)
  {
    $tipo = strtolower(trim((string)$tipo_negocio));
    if (strpos($tipo, 'arriendo') !== false && strpos($tipo, 'venta') === false) {
      return $this->getConfInt('dia-retoque-arriendo', 45);
    }
    if (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
      return $this->getConfInt('dia-retoque-venta', 60);
    }
    return $this->getConfInt('dia-retoque-arriendo-venta', 70);
  }

  private function avisosGetDiasInstalacion()
  {
    return $this->getConfInt('dias-atraso-aviso-nuevo', 5);
  }

  private function avisosEsRetoque($presenta_aviso)
  {
    return $presenta_aviso === null || stripos((string)$presenta_aviso, 'No') === false;
  }

  private function avisosEsNuevo($presenta_aviso)
  {
    return $presenta_aviso === null
      || trim((string)$presenta_aviso) === ''
      || stripos((string)$presenta_aviso, 'No') !== false;
  }

  private function avisosCalcMantenimiento(array $row, $hoy)
  {
    $fecha_ts = 0;
    if (!empty($row['fecha_retoque'])) {
      $ts = $this->avisosParsearFecha($row['fecha_retoque']);
      if ($ts > 0) {
        $fecha_ts = $ts;
      }
    }
    if ($fecha_ts === 0 && !empty($row['fecha_aviso'])) {
      $ts = $this->avisosParsearFecha($row['fecha_aviso']);
      if ($ts > 0) {
        $fecha_ts = $ts;
      }
    }
    if ($fecha_ts === 0) {
      $fecha_ts = $hoy;
    }

    $max = $this->avisosGetDiasMax($row['tipo_negocio'] ?? '');
    $dias = (int) floor(($hoy - $fecha_ts) / 86400);
    $alerta = $max - 10;

    $estado = 'OK';
    if ($dias >= $max) {
      $estado = 'Vencido';
    } elseif ($dias >= $alerta) {
      $estado = 'Alerta';
    }

    return [
      'estado' => $estado,
      'dias' => $dias,
      'max' => $max,
    ];
  }

  private function avisosCalcInstalacion(array $row, $hoy)
  {
    $captacion_ts = $this->avisosParsearFecha($row['fecha_captacion'] ?? null);
    if ($captacion_ts === 0) {
      $captacion_ts = $this->avisosParsearFecha($row['cct_created'] ?? null);
    }
    if ($captacion_ts === 0) {
      $captacion_ts = $hoy;
    }

    $max = $this->avisosGetDiasInstalacion();
    $dias = (int) floor(($hoy - $captacion_ts) / 86400);
    $estado = ($dias > $max) ? 'Atrasado' : 'A Tiempo';

    return [
      'estado' => $estado,
      'dias' => $dias,
      'max' => $max,
    ];
  }

  /**
   * Captura datos de AVISOS para un empleado
   * Replica lÃ³gica del plugin Gestor de Avisos v19.
   */
  private function capturarAvisosEmpleado($id_empleado)
  {
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $hoy = time();

    $selFechaCaptacion = $this->columnaExiste($table_inm, 'fecha_captacion')
      ? "i.fecha_captacion"
      : "NULL AS fecha_captacion";
    if ($this->columnaExiste($table_inm, 'cct_created')) {
      $selCreated = "i.cct_created";
    } elseif ($this->columnaExiste($table_inm, 'created')) {
      $selCreated = "i.created AS cct_created";
    } else {
      $selCreated = "NULL AS cct_created";
    }

    $sql = "SELECT i.tipo_inmueble, i.tipo_negocio, i.presenta_aviso,
                   i.fecha_retoque, i.fecha_aviso,
                   {$selFechaCaptacion},
                   {$selCreated}
            FROM {$table_inm} i
            WHERE i.estado='Publico'
              AND i.desea_aviso LIKE '%Si%'
              AND i.id_funcionario = " . (int)$id_empleado;

    $res = $this->db->query($sql);

    $retoques = ['total' => 0, 'ok' => 0, 'alerta' => 0, 'vencido' => 0];
    $nuevosEstados = ['total' => 0, 'a_tiempo' => 0, 'atrasado' => 0];
    $total_deseados = 0;
    $nuevos_count = 0;

    $por_tipo_map = [];
    $por_categoria_map = [];
    $por_tipo_categoria_map = [];

    $initBucket = function ($tipo_inmueble, $categoria) {
      return [
        'tipo_inmueble' => $tipo_inmueble,
        'categoria' => $categoria,
        'total_deseados' => 0,
        'total_colocados' => 0,
        'total_pendientes' => 0,
        'porcentaje_cumple' => 0,
        'retoques' => ['total' => 0, 'ok' => 0, 'alerta' => 0, 'vencido' => 0],
        'nuevos' => 0,
        'nuevos_a_tiempo' => 0,
        'nuevos_atrasado' => 0,
      ];
    };

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $tipo_inmueble = isset($row['tipo_inmueble']) ? trim($row['tipo_inmueble']) : '';
        $categoria = isset($row['tipo_negocio']) ? trim($row['tipo_negocio']) : '';

        if ($tipo_inmueble === '') {
          $tipo_inmueble = 'Sin dato';
        }
        if ($categoria === '') {
          $categoria = 'Sin categoria';
        }

        if (!isset($por_tipo_map[$tipo_inmueble])) {
          $por_tipo_map[$tipo_inmueble] = $initBucket($tipo_inmueble, null);
        }
        if (!isset($por_categoria_map[$categoria])) {
          $por_categoria_map[$categoria] = $initBucket(null, $categoria);
        }

        $combo_key = $tipo_inmueble . '|' . $categoria;
        if (!isset($por_tipo_categoria_map[$combo_key])) {
          $por_tipo_categoria_map[$combo_key] = $initBucket($tipo_inmueble, $categoria);
        }

        $total_deseados++;
        $por_tipo_map[$tipo_inmueble]['total_deseados']++;
        $por_categoria_map[$categoria]['total_deseados']++;
        $por_tipo_categoria_map[$combo_key]['total_deseados']++;

        $presenta_aviso = array_key_exists('presenta_aviso', $row) ? $row['presenta_aviso'] : null;
        $esRetoque = $this->avisosEsRetoque($presenta_aviso);
        $esNuevo = $this->avisosEsNuevo($presenta_aviso);

        if ($esRetoque) {
          $calc = $this->avisosCalcMantenimiento($row, $hoy);
          $estado = $calc['estado'];

          $retoques['total']++;
          if ($estado === 'OK') {
            $retoques['ok']++;
          } elseif ($estado === 'Alerta') {
            $retoques['alerta']++;
          } elseif ($estado === 'Vencido') {
            $retoques['vencido']++;
          }

          $por_tipo_map[$tipo_inmueble]['total_colocados']++;
          $por_categoria_map[$categoria]['total_colocados']++;
          $por_tipo_categoria_map[$combo_key]['total_colocados']++;

          $por_tipo_map[$tipo_inmueble]['retoques']['total']++;
          $por_categoria_map[$categoria]['retoques']['total']++;
          $por_tipo_categoria_map[$combo_key]['retoques']['total']++;

          if ($estado === 'OK') {
            $por_tipo_map[$tipo_inmueble]['retoques']['ok']++;
            $por_categoria_map[$categoria]['retoques']['ok']++;
            $por_tipo_categoria_map[$combo_key]['retoques']['ok']++;
          } elseif ($estado === 'Alerta') {
            $por_tipo_map[$tipo_inmueble]['retoques']['alerta']++;
            $por_categoria_map[$categoria]['retoques']['alerta']++;
            $por_tipo_categoria_map[$combo_key]['retoques']['alerta']++;
          } elseif ($estado === 'Vencido') {
            $por_tipo_map[$tipo_inmueble]['retoques']['vencido']++;
            $por_categoria_map[$categoria]['retoques']['vencido']++;
            $por_tipo_categoria_map[$combo_key]['retoques']['vencido']++;
          }
        }

        if ($esNuevo) {
          $calcNuevo = $this->avisosCalcInstalacion($row, $hoy);
          $estadoNuevoKey = ($calcNuevo['estado'] === 'Atrasado') ? 'atrasado' : 'a_tiempo';

          $nuevos_count++;
          $nuevosEstados['total']++;
          $nuevosEstados[$estadoNuevoKey]++;

          $por_tipo_map[$tipo_inmueble]['nuevos']++;
          $por_categoria_map[$categoria]['nuevos']++;
          $por_tipo_categoria_map[$combo_key]['nuevos']++;

          if ($estadoNuevoKey === 'atrasado') {
            $por_tipo_map[$tipo_inmueble]['nuevos_atrasado']++;
            $por_categoria_map[$categoria]['nuevos_atrasado']++;
            $por_tipo_categoria_map[$combo_key]['nuevos_atrasado']++;
          } else {
            $por_tipo_map[$tipo_inmueble]['nuevos_a_tiempo']++;
            $por_categoria_map[$categoria]['nuevos_a_tiempo']++;
            $por_tipo_categoria_map[$combo_key]['nuevos_a_tiempo']++;
          }
        }
      }
    }

    $total_colocados = $retoques['total'];
    $total_pendientes = $total_deseados - $total_colocados;
    $porcentaje_total = $total_deseados > 0
      ? round(($total_colocados / $total_deseados) * 100, 1)
      : 0;

    $finalizarBuckets = function (&$bucket) {
      $bucket['total_pendientes'] = $bucket['total_deseados'] - $bucket['total_colocados'];
      $bucket['porcentaje_cumple'] = $bucket['total_deseados'] > 0
        ? round(($bucket['total_colocados'] / $bucket['total_deseados']) * 100, 1)
        : 0;
    };

    foreach ($por_tipo_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_tipo_map[$key] = $bucket;
    }
    foreach ($por_categoria_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_categoria_map[$key] = $bucket;
    }
    foreach ($por_tipo_categoria_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_tipo_categoria_map[$key] = $bucket;
    }

    return [
      'total_deseados' => $total_deseados,
      'total_colocados' => $total_colocados,
      'total_pendientes' => $total_pendientes,
      'porcentaje_cumple' => $porcentaje_total,
      'retoques' => $retoques,
      'nuevos' => $nuevos_count,
      'nuevos_estados' => $nuevosEstados,
      'por_tipo' => array_values($por_tipo_map),
      'por_categoria' => array_values($por_categoria_map),
      'por_tipo_categoria' => array_values($por_tipo_categoria_map),
    ];
  }

  /**
   * Obtiene lÃƒÂ­mites max/min dÃƒÂ­as segÃƒÂºn tipo_negocio
   * LÃƒÂ³gica idÃƒÂ©ntica a ReportePendientesActualizacion.php
   */
  private function obtenerLimitesXTipo($tipo_negocio)
  {
    $tipo = strtolower($tipo_negocio);
    $max = 90;
    $min = 80;

    if (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') === false) {
      $max = 120;
      $min = 110;
    } elseif (strpos($tipo, 'venta') !== false && strpos($tipo, 'arriendo') !== false) {
      $max = 110;
      $min = 100;
    }

    return ['max' => $max, 'min' => $min];
  }

  /**
   * Calcula estado de actualizaciÃƒÂ³n (OK, Alerta, Vencido)
   */
  private function calcularEstadoActualizacion($dias, $limites)
  {
    $estado = 'OK';
    if ($dias >= $limites['max']) {
      $estado = 'Vencido';
    } elseif ($dias >= $limites['min']) {
      $estado = 'Alerta';
    }
    return $estado;
  }

  /**
   * Captura datos de ACTUALIZACIONES para un empleado
   * Basado en inmuebles pÃƒÂºblicos (fecha_actualizacion vs fecha_publicacion)
   * LÃƒÂ³gica idÃƒÂ©ntica a ReportePendientesActualizacion.php
   */
  private function capturarActualizacionesEmpleado($id_empleado)
  {
    $table_inm = DB_PREFIX . 'jet_cct_inmuebles';
    $hoy = time();

    // Query: obtener todos los inmuebles pÃƒÂºblicos del empleado
    $sql = "SELECT 
              _ID,
              tipo_negocio,
              tipo_inmueble,
              fecha_actualizacion,
              fecha_publicacion
            FROM {$table_inm}
            WHERE estado = 'Publico'
            AND id_funcionario = " . (int)$id_empleado;

    $res = $this->db->query($sql);

    $total = 0;
    $ok = 0;
    $alerta = 0;
    $vencido = 0;

    $por_categoria_map = [];
    $por_tipo_map = [];
    $por_tipo_categoria_map = [];

    $initBucket = function ($tipo_inmueble, $categoria) {
      return [
        'tipo_inmueble' => $tipo_inmueble,
        'categoria' => $categoria,
        'total' => 0,
        'al_dia' => 0,
        'alerta' => 0,
        'vencido' => 0,
        'porcentaje_cumple' => 0,
      ];
    };

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $tipo_inmueble = isset($row['tipo_inmueble']) ? trim($row['tipo_inmueble']) : '';
        $categoria = isset($row['tipo_negocio']) ? trim($row['tipo_negocio']) : '';

        if ($tipo_inmueble === '') {
          $tipo_inmueble = 'Sin dato';
        }
        if ($categoria === '') {
          $categoria = 'Sin categoria';
        }

        if (!isset($por_tipo_map[$tipo_inmueble])) {
          $por_tipo_map[$tipo_inmueble] = $initBucket($tipo_inmueble, null);
        }
        if (!isset($por_categoria_map[$categoria])) {
          $por_categoria_map[$categoria] = $initBucket(null, $categoria);
        }

        $combo_key = $tipo_inmueble . '|' . $categoria;
        if (!isset($por_tipo_categoria_map[$combo_key])) {
          $por_tipo_categoria_map[$combo_key] = $initBucket($tipo_inmueble, $categoria);
        }

        // Fecha mÃƒÂ¡s reciente (actualizaciÃƒÂ³n o publicaciÃƒÂ³n)
        $fecha_ref = (!empty($row['fecha_actualizacion']) && (int)$row['fecha_actualizacion'] > 0)
          ? (int)$row['fecha_actualizacion']
          : (int)$row['fecha_publicacion'];

        if (empty($fecha_ref)) {
          continue;
        }

        // Calcular dÃƒÂ­as (igual a ReportePendientesActualizacion)
        $dias = floor(($hoy - $fecha_ref) / 86400);

        // Obtener lÃƒÂ­mites segÃƒÂºn tipo
        $limites = $this->obtenerLimitesXTipo($row['tipo_negocio']);

        // Calcular estado
        $estado = $this->calcularEstadoActualizacion($dias, $limites);

        $total++;
        if ($estado === 'OK') {
          $ok++;
        } elseif ($estado === 'Alerta') {
          $alerta++;
        } elseif ($estado === 'Vencido') {
          $vencido++;
        }

        $por_tipo_map[$tipo_inmueble]['total']++;
        $por_categoria_map[$categoria]['total']++;
        $por_tipo_categoria_map[$combo_key]['total']++;

        if ($estado === 'OK') {
          $por_tipo_map[$tipo_inmueble]['al_dia']++;
          $por_categoria_map[$categoria]['al_dia']++;
          $por_tipo_categoria_map[$combo_key]['al_dia']++;
        } elseif ($estado === 'Alerta') {
          $por_tipo_map[$tipo_inmueble]['alerta']++;
          $por_categoria_map[$categoria]['alerta']++;
          $por_tipo_categoria_map[$combo_key]['alerta']++;
        } elseif ($estado === 'Vencido') {
          $por_tipo_map[$tipo_inmueble]['vencido']++;
          $por_categoria_map[$categoria]['vencido']++;
          $por_tipo_categoria_map[$combo_key]['vencido']++;
        }
      }
    }

    $porcentaje_cumple = $total > 0 ? round(($ok / $total) * 100, 1) : 0;

    $finalizarBuckets = function (&$bucket) {
      $bucket['porcentaje_cumple'] = $bucket['total'] > 0
        ? round(($bucket['al_dia'] / $bucket['total']) * 100, 1)
        : 0;
    };

    foreach ($por_tipo_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_tipo_map[$key] = $bucket;
    }
    foreach ($por_categoria_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_categoria_map[$key] = $bucket;
    }
    foreach ($por_tipo_categoria_map as $key => $bucket) {
      $finalizarBuckets($bucket);
      $por_tipo_categoria_map[$key] = $bucket;
    }

    return [
      'total' => $total,
      'al_dia' => $ok,
      'alerta' => $alerta,
      'vencido' => $vencido,
      'porcentaje_cumple' => $porcentaje_cumple,
      'por_categoria' => array_values($por_categoria_map),
      'por_tipo' => array_values($por_tipo_map),
      'por_tipo_categoria' => array_values($por_tipo_categoria_map),
    ];
  }

  private function normalizarTextoTemaTicket($valor)
  {
    $texto = trim((string)$valor);
    if ($texto === '') {
      return '';
    }
    $lower = function_exists('mb_strtolower')
      ? mb_strtolower($texto, 'UTF-8')
      : strtolower($texto);
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $lower);
    $normalizado = $ascii !== false ? $ascii : $lower;
    $normalizado = preg_replace('/[^a-z0-9]+/u', ' ', $normalizado);
    $normalizado = preg_replace('/\s+/u', ' ', trim((string)$normalizado));
    return $normalizado;
  }

  private function canonizarTemaAyudaTicket($tema)
  {
    $norm = $this->normalizarTextoTemaTicket($tema);
    if ($norm === '') {
      return '';
    }

    $map = [
      // Administrativo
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

      // Mantenimiento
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

      // Entrega
      'entrega de inmuebles' => 'Entrega de inmuebles',
      'entrega de inmueble' => 'Entrega de inmuebles',
      'entrega inmueble' => 'Entrega de inmuebles',
      'entrega inmuebles' => 'Entrega de inmuebles',
      'entregas de inmuebles' => 'Entrega de inmuebles',

      // Recibo
      'recibo de inmuebles' => 'Recibo de inmuebles',
      'recibo de inmueble' => 'Recibo de inmuebles',
      'recibo inmueble' => 'Recibo de inmuebles',
      'recibo inmuebles' => 'Recibo de inmuebles',
      'recibos de inmuebles' => 'Recibo de inmuebles',

      // Preventivos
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

    if (isset($map[$norm])) {
      return $map[$norm];
    }
    return trim((string)$tema);
  }

  /**
   * Captura datos de TICKETS para un empleado
   * Basado en ReporteTickets y Control Tickets (SLA configurable por tema).
   */
  private function capturarTicketsEmpleado($id_empleado)
  {
    $table_tickets = DB_PREFIX . 'jet_cct_tickets';
    $hoy = SkcColombiaBusinessCalendar::timestamp($this->fecha_snapshot . ' 23:59:59');
    $year = (int)substr($this->fecha_snapshot, 0, 4);

    // Alinear con Control Tickets: backlog activo sin excluir temas ni limitar por anio.
    // La serie mensual conserva buckets del anio del snapshot solo para graficas.
    $refFechaExpr = "COALESCE(NULLIF(cct_modified, '0000-00-00 00:00:00'), cct_created)";

    $sql = "SELECT cct_created, cct_modified, tema_ayuda, estado, medio, departamento, estado_comercial, estado_administrativo
            FROM {$table_tickets}
            WHERE estado IN ('Nuevo', 'En proceso')
            AND id_empleado = " . (int)$id_empleado . "
            AND {$refFechaExpr} IS NOT NULL";

    $res = $this->db->query($sql);
    $slaConfig = TicketsSla::getConfig($this->db);
    $limitesCasos = TicketsSla::limitesCasos($this->db);

    $total = 0;
    $cumple = 0;
    $incumple = 0;

    $porTema = [];
    $porTemaCasos = [];
    $porEstado = [];
    $porMedio = [];
    $porDepartamento = [];
    $porEstadoCom = [];
    $porEstadoAdm = [];

    $serieMensual = array_fill(1, 12, 0);
    $serieAnualMap = [];

    $initBucket = function ($categoria) {
      return [
        'categoria' => $categoria,
        'total' => 0,
        'cumple' => 0,
        'incumple' => 0,
        'porcentaje_cumple' => 0,
        'porcentaje_incumple' => 0,
      ];
    };

    // Mantiene visibles en snapshot los temas usados por los cumplimientos
    // segmentados, aun cuando el conteo del corte sea 0.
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

    $addBucket = function (&$map, $categoria, $cumpleFlag) use ($initBucket) {
      $key = strtoupper(trim((string)$categoria));
      if ($key === '') {
        $key = 'SIN_DATO';
        $categoria = 'Sin dato';
      }
      if (!isset($map[$key])) {
        $map[$key] = $initBucket($categoria);
      }
      $map[$key]['total']++;
      if ($cumpleFlag) {
        $map[$key]['cumple']++;
      } else {
        $map[$key]['incumple']++;
      }
    };

    foreach ($temasBaseSnapshot as $temaBase) {
      $temaLabel = trim((string)$temaBase);
      if ($temaLabel === '') {
        continue;
      }
      $temaKey = function_exists('mb_strtoupper')
        ? mb_strtoupper($temaLabel, 'UTF-8')
        : strtoupper($temaLabel);
      if (!isset($porTema[$temaKey])) {
        $porTema[$temaKey] = $initBucket($temaLabel);
      }
    }

    if ($res && $res->num_rows > 0) {
      while ($row = $res->fetch_assoc()) {
        $tema_raw = isset($row['tema_ayuda']) ? trim((string)$row['tema_ayuda']) : '';
        $fecha_ref = TicketsSla::parseTicketAttentionTs($row);

        if (!$fecha_ref) {
          continue;
        }

        $dias = TicketsSla::elapsedBusinessDays($fecha_ref, $hoy);
        $sla = TicketsSla::calculateState($tema_raw, $dias, $slaConfig);
        $cumpleFlag = empty($sla['is_overdue']);
        $total++;
        if ($cumpleFlag) {
          $cumple++;
        } else {
          $incumple++;
        }

        $tema = $this->canonizarTemaAyudaTicket($tema_raw);
        $estado = isset($row['estado']) ? trim($row['estado']) : '';
        $medio = isset($row['medio']) ? trim($row['medio']) : '';
        $departamento = isset($row['departamento']) ? trim($row['departamento']) : '';
        $estado_com = isset($row['estado_comercial']) ? trim($row['estado_comercial']) : '';
        $estado_adm = isset($row['estado_administrativo']) ? trim($row['estado_administrativo']) : '';

        $addBucket($porTema, $tema !== '' ? $tema : 'Sin tema', $cumpleFlag);
        $limiteCaso = TicketsSla::limiteCaso($tema, $limitesCasos);
        if ($limiteCaso !== null) {
          $addBucket($porTemaCasos, $tema, $dias <= $limiteCaso);
        }
        $addBucket($porEstado, $estado !== '' ? $estado : 'Sin estado', $cumpleFlag);
        $addBucket($porMedio, $medio !== '' ? $medio : 'Sin medio', $cumpleFlag);
        $addBucket($porDepartamento, $departamento !== '' ? $departamento : 'Sin departamento', $cumpleFlag);
        $addBucket($porEstadoCom, $estado_com !== '' ? $estado_com : 'Sin estado', $cumpleFlag);
        $addBucket($porEstadoAdm, $estado_adm !== '' ? $estado_adm : 'Sin estado', $cumpleFlag);

        $refDate = SkcColombiaBusinessCalendar::parse($fecha_ref);
        $refYear = (int)$refDate->format('Y');
        $refMonth = (int)$refDate->format('n');
        if ($refYear === $year) {
          $serieMensual[$refMonth] = ($serieMensual[$refMonth] ?? 0) + 1;
        }
        if (!isset($serieAnualMap[$refYear])) {
          $serieAnualMap[$refYear] = 0;
        }
        $serieAnualMap[$refYear] += 1;
      }
    }

    $porcentaje_cumple = $total > 0 ? round(($cumple / $total) * 100, 1) : 0;
    $porcentaje_incumple = $total > 0 ? round(($incumple / $total) * 100, 1) : 0;

    $finalizarBuckets = function (&$map) {
      foreach ($map as $key => $bucket) {
        $totalBucket = $bucket['total'];
        $bucket['porcentaje_cumple'] = $totalBucket > 0
          ? round(($bucket['cumple'] / $totalBucket) * 100, 1)
          : 0;
        $bucket['porcentaje_incumple'] = $totalBucket > 0
          ? round(($bucket['incumple'] / $totalBucket) * 100, 1)
          : 0;
        $map[$key] = $bucket;
      }
    };

    $finalizarBuckets($porTema);
    $finalizarBuckets($porTemaCasos);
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
      $serieAnualArr[] = ['year' => (int)$yy, 'total' => $count];
    }

    return [
      'total' => $total,
      'cumple' => $cumple,
      'incumple' => $incumple,
      'porcentaje_cumple' => $porcentaje_cumple,
      'porcentaje_incumple' => $porcentaje_incumple,
      'por_tema' => array_values($porTema),
      'por_tema_casos' => array_values($porTemaCasos),
      'por_estado' => array_values($porEstado),
      'por_medio' => array_values($porMedio),
      'por_departamento' => array_values($porDepartamento),
      'por_estado_comercial' => array_values($porEstadoCom),
      'por_estado_administrativo' => array_values($porEstadoAdm),
      'sla_calendar' => SkcColombiaBusinessCalendar::metadata(),
      'dia_habil' => SkcColombiaBusinessCalendar::isBusinessDay($this->fecha_snapshot),
      'serie_mensual' => $serieMensualArr,
      'serie_anual' => $serieAnualArr,
    ];
  }

  /** Cuenta pendientes con las reglas de la app nativa (ver RevisionesCumplimiento). */
  private function contarPendientesRevisiones($tablaContratos)
  {
    $ahora = (int)strtotime($this->fecha_snapshot . ' 23:59:59');
    $columnas = [
      '_ID', 'contrato', 'id_inmueble', 'estado', 'fecha_entrega', 'inicio_contrato', 'fecha',
      'ultima_revision_preventiva', 'ultima_revision_servicios', 'proxima_revision_servicios',
      'mes_revision_servicios', 'servicios_publicos', 'luz', 'agua', 'gas',
    ];
    $selects = [];
    foreach ($columnas as $columna) {
      $selects[] = $this->columnaExiste($tablaContratos, $columna)
        ? "`{$columna}`"
        : "NULL AS `{$columna}`";
    }
    $res = $this->db->query(
      "SELECT " . implode(', ', $selects) . " FROM `{$tablaContratos}`
       WHERE LOWER(TRIM(COALESCE(estado, ''))) = 'entregado'"
    );
    if (!$res) {
      throw new RuntimeException('No se pudieron leer los contratos para pendientes: ' . $this->db->error);
    }
    $contratos = $res->fetch_all(MYSQLI_ASSOC);

    return RevisionesCumplimiento::contarPendientes(
      $contratos,
      RevisionesCumplimiento::fechasRecuperadas($contratos, $this->leerRevisionesServicios($contratos), $ahora),
      $ahora
    );
  }

  private function leerRevisionesServicios(array $contratos)
  {
    $ids = [];
    foreach ($contratos as $contrato) {
      if (RevisionesCumplimiento::timestamp($contrato['ultima_revision_servicios'] ?? null) === 0) {
        $ids[] = (int)$contrato['_ID'];
      }
    }
    if (!$ids) {
      return [];
    }
    $tabla = DB_PREFIX . 'jet_cct_revisiones_servicios';
    $res = $this->db->query(
      "SELECT id_contrato, id_inmueble, contrato, fecha, fecha_revision_luz, fecha_revision_agua, fecha_revision_gas
       FROM `{$tabla}`
       WHERE id_contrato IN (" . implode(',', $ids) . ") AND cct_status = 'publish'"
    );
    if (!$res) {
      throw new RuntimeException('No se pudieron leer las revisiones de servicios: ' . $this->db->error);
    }
    return $res->fetch_all(MYSQLI_ASSOC);
  }

  /**
   * Pendientes de revision para el snapshot. Son globales y se guardan en id_empleado=9.
   * Se recalculan a diario: el acumulado debe bajar a medida que se hacen revisiones.
   */
  private function capturarPendientesRevisionesEmpleado($tablaContratos, $id_empleado)
  {
    $aplica = (int)$id_empleado === 9;
    $base = [
      'version'                        => RevisionesCumplimiento::VERSION,
      'aplica'                         => $aplica,
      'fecha_corte'                    => null,
      'origen'                         => 'no_aplica',
      'pendientes_preventiva'          => 0,
      'pendientes_servicios'           => 0,
      'por_mes_preventiva'             => $this->serieMesesVacia(),
      'por_mes_servicios'              => $this->serieMesesVacia(),
      'por_mes_realizadas_preventiva'  => $this->serieMesesVacia(),
      'por_mes_realizadas_servicios'   => $this->serieMesesVacia(),
    ];

    if (!$aplica || $tablaContratos === '') {
      return $base;
    }

    return array_merge($base, $this->contarPendientesRevisiones($tablaContratos), [
      'fecha_corte' => $this->fecha_snapshot,
      'origen'      => 'calculo_diario',
    ]);
  }

  /**
   * Genera y guarda snapshot JSON para todos los funcionarios
   */
  public function ejecutar()
  {
    echo "\n" . str_repeat("=", 70) . "\n";
    echo "CAPTURA DE HISTORIAL v2 - " . date('Y-m-d H:i:s') . "\n";
    echo "Tabla: {$this->tabla_snapshot}\n";
    echo "Fecha snapshot objetivo: {$this->fecha_snapshot}\n";
    $modo = "completo";
    if ($this->only_tickets) $modo = "solo tickets";
    if ($this->skip_tickets) $modo = "sin tickets";
    if ($this->only_avisos) $modo = "solo avisos";
    if ($this->only_actualizaciones) $modo = "solo actualizaciones";
    if ($this->only_revisiones) $modo = "solo revisiones";
    if ($this->only_casos) $modo = "solo casos al dia";
    echo "Modo: {$modo}\n";
    echo str_repeat("=", 70) . "\n\n";

    $tablaContratos = $this->obtenerTablaContratos();
    $funcionarios = $this->obtenerFuncionarios();
    $count = 0;
    $errors = 0;

    if (empty($funcionarios)) {
      echo "Ã¢Å¡Â  No hay funcionarios activos.\n";
      return;
    }

    foreach ($funcionarios as $func) {
      $id_empleado = (int)$func['id_empleado'];
      $nombre = $func['nombre'];

      try {
        $tickets = $this->capturarTicketsEmpleado($id_empleado);
        $datos_json = [];

        if ($this->only_tickets) {
          $sqlPrev = "SELECT datos_json FROM {$this->tabla_snapshot}
                      WHERE fecha_snapshot = '" . $this->db->real_escape_string($this->fecha_snapshot) . "'
                        AND id_empleado = " . $id_empleado . "
                      LIMIT 1";
          $resPrev = $this->db->query($sqlPrev);
          $hasSnapshotPrevio = false;
          if ($resPrev && $resPrev->num_rows > 0) {
            $hasSnapshotPrevio = true;
            $prev = $resPrev->fetch_assoc();
            $decoded = json_decode((string)($prev['datos_json'] ?? ''), true);
            if (is_array($decoded)) {
              $datos_json = $decoded;
            }
          }
          if (!$hasSnapshotPrevio) {
            echo "[!] " . str_pad($nombre, 30) . " sin snapshot previo en {$this->fecha_snapshot}, omitido en modo solo tickets.\n";
            continue;
          }

          if (!isset($datos_json['funcionario']) || !is_array($datos_json['funcionario'])) {
            $datos_json['funcionario'] = ['id' => $id_empleado, 'nombre' => $nombre];
          } else {
            $datos_json['funcionario']['id'] = $id_empleado;
            $datos_json['funcionario']['nombre'] = $nombre;
          }

          $datos_json['tickets'] = $tickets;
          $datos_json['capturado_en'] = date('Y-m-d H:i:s');
        } elseif ($this->skip_tickets) {
          $sqlPrev = "SELECT datos_json FROM {$this->tabla_snapshot}
                      WHERE fecha_snapshot = '" . $this->db->real_escape_string($this->fecha_snapshot) . "'
                        AND id_empleado = " . $id_empleado . "
                      LIMIT 1";
          $resPrev = $this->db->query($sqlPrev);
          if ($resPrev && $resPrev->num_rows > 0) {
            $prev = $resPrev->fetch_assoc();
            $decoded = json_decode((string)($prev['datos_json'] ?? ''), true);
            if (is_array($decoded)) {
              $datos_json = $decoded;
            }
          }

          $avisos = $this->capturarAvisosEmpleado($id_empleado);
          $actualizaciones = $this->capturarActualizacionesEmpleado($id_empleado);
          $pendientesRevisiones = $this->capturarPendientesRevisionesEmpleado($tablaContratos, $id_empleado);

          if (!isset($datos_json['funcionario']) || !is_array($datos_json['funcionario'])) {
            $datos_json['funcionario'] = ['id' => $id_empleado, 'nombre' => $nombre];
          } else {
            $datos_json['funcionario']['id'] = $id_empleado;
            $datos_json['funcionario']['nombre'] = $nombre;
          }
          $datos_json['avisos'] = $avisos;
          $datos_json['actualizaciones'] = $actualizaciones;
          $datos_json['pendientes_revisiones'] = $pendientesRevisiones;
          // Mantener tickets existentes del snapshot; si no existen, conservar calculado.
          if (!isset($datos_json['tickets']) || !is_array($datos_json['tickets'])) {
            $datos_json['tickets'] = $tickets;
          }
          $datos_json['capturado_en'] = date('Y-m-d H:i:s');
        } elseif ($this->only_avisos || $this->only_actualizaciones || $this->only_revisiones || $this->only_casos) {
          $sqlPrev = "SELECT datos_json FROM {$this->tabla_snapshot}
                      WHERE fecha_snapshot = '" . $this->db->real_escape_string($this->fecha_snapshot) . "'
                        AND id_empleado = " . $id_empleado . "
                      LIMIT 1";
          $resPrev = $this->db->query($sqlPrev);
          $hasSnapshotPrevio = false;
          if ($resPrev && $resPrev->num_rows > 0) {
            $hasSnapshotPrevio = true;
            $prev = $resPrev->fetch_assoc();
            $decoded = json_decode((string)($prev['datos_json'] ?? ''), true);
            if (is_array($decoded)) {
              $datos_json = $decoded;
            }
          }
          if (!$hasSnapshotPrevio) {
            echo "[!] " . str_pad($nombre, 30) . " sin snapshot previo en {$this->fecha_snapshot}, omitido.\n";
            continue;
          }
          if (!isset($datos_json['funcionario']) || !is_array($datos_json['funcionario'])) {
            $datos_json['funcionario'] = ['id' => $id_empleado, 'nombre' => $nombre];
          } else {
            $datos_json['funcionario']['id'] = $id_empleado;
            $datos_json['funcionario']['nombre'] = $nombre;
          }
          if ($this->only_avisos) {
            $datos_json['avisos'] = $this->capturarAvisosEmpleado($id_empleado);
          }
          if ($this->only_actualizaciones) {
            $datos_json['actualizaciones'] = $this->capturarActualizacionesEmpleado($id_empleado);
          }
          if ($this->only_revisiones) {
            $datos_json['pendientes_revisiones'] = $this->capturarPendientesRevisionesEmpleado($tablaContratos, $id_empleado);
          }
          if ($this->only_casos && is_array($datos_json['tickets'] ?? null)) {
            // Solo el conteo de Casos al dia: el resto de tickets conserva lo capturado.
            $datos_json['tickets']['por_tema_casos'] = $tickets['por_tema_casos'];
          }
          $datos_json['capturado_en'] = date('Y-m-d H:i:s');
        } else {
          // Captura completa de bloques del snapshot
          $avisos = $this->capturarAvisosEmpleado($id_empleado);
          $actualizaciones = $this->capturarActualizacionesEmpleado($id_empleado);
          $pendientesRevisiones = $this->capturarPendientesRevisionesEmpleado($tablaContratos, $id_empleado);

          $datos_json = [
            'funcionario' => [
              'id' => $id_empleado,
              'nombre' => $nombre
            ],
            'avisos' => $avisos,
            'actualizaciones' => $actualizaciones,
            'tickets' => $tickets,
            'pendientes_revisiones' => $pendientesRevisiones,
            'capturado_en' => date('Y-m-d H:i:s')
          ];
        }

        $json_string = json_encode($datos_json, JSON_UNESCAPED_UNICODE);
        $json_escaped = $this->db->real_escape_string($json_string);

        // Insertar o actualizar
        $insert = "INSERT INTO {$this->tabla_snapshot} 
          (fecha_snapshot, id_empleado, datos_json)
          VALUES 
          ('" . $this->fecha_snapshot . "', 
           " . $id_empleado . ", 
           '" . $json_escaped . "')
          ON DUPLICATE KEY UPDATE 
            datos_json = '" . $json_escaped . "'";

        if ($this->db->query($insert)) {
          echo "[Ã¢Å“â€œ] " . str_pad($nombre, 30) . " (ID: $id_empleado)\n";
          $count++;
        } else {
          echo "[Ã¢Å“â€”] " . str_pad($nombre, 30) . " Error: " . $this->db->error . "\n";
          $errors++;
        }
      } catch (Exception $e) {
        echo "[Ã¢Å“â€”] " . str_pad($nombre, 30) . " Exception: " . $e->getMessage() . "\n";
        $errors++;
      }
    }

    echo "\n" . str_repeat("=", 70) . "\n";
    echo "RESULTADOS: $count insertados, $errors errores\n";
    echo str_repeat("=", 70) . "\n\n";
  }
}

// Ejecutar
$opts = [];
if (PHP_SAPI === 'cli' && isset($argv) && is_array($argv)) {
  foreach ($argv as $arg) {
    $argTxt = (string)$arg;
    if (strpos($argTxt, '--date=') === 0 || strpos($argTxt, '-date=') === 0) {
      $pos = strpos($argTxt, '=');
      $opts['fecha_snapshot'] = $pos !== false ? substr($argTxt, $pos + 1) : '';
    } elseif ($argTxt === '--only-tickets' || $argTxt === '-only-tickets') {
      $opts['only_tickets'] = true;
    } elseif ($argTxt === '--skip-tickets' || $argTxt === '-skip-tickets') {
      $opts['skip_tickets'] = true;
    } elseif ($argTxt === '--only-avisos' || $argTxt === '-only-avisos') {
      $opts['only_avisos'] = true;
    } elseif ($argTxt === '--only-actualizaciones' || $argTxt === '-only-actualizaciones') {
      $opts['only_actualizaciones'] = true;
    } elseif ($argTxt === '--only-revisiones' || $argTxt === '-only-revisiones') {
      $opts['only_revisiones'] = true;
    } elseif ($argTxt === '--only-casos' || $argTxt === '-only-casos') {
      $opts['only_casos'] = true;
    }
  }
}
$captura = new CapturaHistorial($opts);
$captura->ejecutar();

exit(0);
