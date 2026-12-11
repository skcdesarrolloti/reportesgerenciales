<?php
// Este archivo es cargado por index.php vía require_once
// No necesita headers ni require propios - index.php ya los maneja

/**
 * ReportePendientesActualizacion
 * Calcula inmuebles pendientes de actualizar (Vencidos + Alerta)
 * IDÉNTICO a la lógica del plugin Gestor Maestro de Inmuebles V34.2
 */
class ReportePendientesActualizacion
{
  /**
   * Calcula max/min días según tipo de negocio
   * @param string $tipo_negocio
   * @return array ['max' => int, 'min' => int]
   */
  private static function obtenerLimitesXTipo($tipo_negocio)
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
   * Calcula el estado de un inmueble (OK, Alerta, Vencido)
   * @param int $dias_transcurridos
   * @param array $limites ['max' => int, 'min' => int]
   * @return array ['estado' => string, 'dias' => int]
   */
  private static function calcularEstado($dias, $limites)
  {
    $estado = 'OK';
    if ($dias >= $limites['max']) {
      $estado = 'Vencido';
    } elseif ($dias >= $limites['min']) {
      $estado = 'Alerta';
    }
    return ['estado' => $estado, 'dias' => $dias];
  }

  /**
   * Obtiene estadísticas de inmuebles pendientes
   * GET: /ReportePendientesActualizacion?action=estadisticas&filtros[]=...
   */
  public static function estadisticas()
  {
    $db = db();
    $hoy = time();

    // Parámetros de filtro
    $id_empleado = param('id_empleado', null);
    $tipo_negocio = param('tipo_negocio', null);
    $estado_filtro = param('estado', null); // 'Vencido', 'Alerta', 'OK'

    $tabla = DB_PREFIX . 'jet_cct_inmuebles';

    // Verificar que existe la tabla
    $check = $db->query("SHOW TABLES LIKE '$tabla'");
    if (!$check || $check->num_rows === 0) {
      json(["error" => true, "message" => "Tabla de inmuebles no existe"], 404);
    }

    // Query base: solo inmuebles públicos con nombre del funcionario
    $tabla_func = DB_PREFIX . 'jet_cct_funcionarios';
    $sql = "SELECT 
                    i._ID,
                    i.codigo,
                    i.tipo_negocio,
                    i.estado,
                    i.fecha_actualizacion,
                    i.fecha_publicacion,
                    i.id_funcionario,
                    i.propietario,
                    i.barrio,
                    i.direccion,
                    COALESCE(f.nombre, i.id_funcionario) as funcionario_nombre
                FROM $tabla i
                LEFT JOIN $tabla_func f ON f.id_empleado = i.id_funcionario
                WHERE i.estado = 'Publico'";

    // Filtro por empleado
    if ($id_empleado !== null && $id_empleado !== '') {
      $id_emp_esc = $db->real_escape_string($id_empleado);
      $sql .= " AND id_funcionario = '$id_emp_esc'";
    }

    // Filtro por tipo negocio (opcional)
    if ($tipo_negocio !== null && $tipo_negocio !== '') {
      $tipo_esc = $db->real_escape_string($tipo_negocio);
      if ($tipo_negocio === 'Arriendo') {
        $sql .= " AND tipo_negocio LIKE '%Arriendo%' AND tipo_negocio NOT LIKE '%Venta%'";
      } elseif ($tipo_negocio === 'Venta') {
        $sql .= " AND tipo_negocio LIKE '%Venta%' AND tipo_negocio NOT LIKE '%Arriendo%'";
      } elseif ($tipo_negocio === 'Mixto') {
        $sql .= " AND tipo_negocio LIKE '%Arriendo%' AND tipo_negocio LIKE '%Venta%'";
      }
    }

    $result = $db->query($sql);
    if (!$result) {
      json(["error" => true, "detail" => $db->error], 500);
    }

    $inmuebles = [];
    while ($row = $result->fetch_assoc()) {
      $inmuebles[] = $row;
    }

    // Procesar inmuebles y calcular estados
    $stats = [
      'ok' => 0,
      'alerta' => 0,
      'vencido' => 0,
      'total' => count($inmuebles)
    ];

    $detalles = []; // Listado con detalle de cada inmueble

    foreach ($inmuebles as $inm) {
      // Fecha más reciente (actualización o publicación)
      $fecha_ref = ($inm['fecha_actualizacion'] > 0)
        ? $inm['fecha_actualizacion']
        : $inm['fecha_publicacion'];

      if (empty($fecha_ref)) {
        continue; // Sin fecha válida
      }

      // Calcular días
      $dias = floor(($hoy - (int)$fecha_ref) / 86400);

      // Obtener límites según tipo
      $limites = self::obtenerLimitesXTipo($inm['tipo_negocio']);

      // Calcular estado
      $calc = self::calcularEstado($dias, $limites);
      $estado = $calc['estado'];

      // Contar en estadísticas
      if ($estado === 'OK') {
        $stats['ok']++;
      } elseif ($estado === 'Alerta') {
        $stats['alerta']++;
      } elseif ($estado === 'Vencido') {
        $stats['vencido']++;
      }

      // Si hay filtro de estado, solo incluir si coincide
      if ($estado_filtro && $estado !== $estado_filtro) {
        continue;
      }

      // Agregar detalle
      $detalles[] = [
        'codigo' => $inm['codigo'] ?: $inm['_ID'],
        'inmueble_id' => $inm['_ID'],
        'tipo_negocio' => $inm['tipo_negocio'],
        'estado' => $estado,
        'dias' => $dias,
        'dias_max' => $limites['max'],
        'dias_min' => $limites['min'],
        'funcionario_id' => $inm['id_funcionario'],
        'funcionario_nombre' => $inm['funcionario_nombre'],
        'propietario' => $inm['propietario'] ?: 'Sin registrar',
        'barrio' => $inm['barrio'] ?: 'Sin dato',
        'direccion' => $inm['direccion'] ?: 'Sin dato',
        'fecha_referencia' => date('Y-m-d', $fecha_ref),
      ];
    }

    // Resumen por empleado
    $resumen_empleados = [];
    foreach ($detalles as $det) {
      if ($estado_filtro && $det['estado'] !== $estado_filtro) {
        continue;
      }
      $emp_id = $det['funcionario_id'];
      if (!isset($resumen_empleados[$emp_id])) {
        $resumen_empleados[$emp_id] = [
          'funcionario_id' => $emp_id,
          'funcionario_nombre' => $det['funcionario_nombre'],
          'ok' => 0,
          'alerta' => 0,
          'vencido' => 0,
          'total' => 0
        ];
      }
      $resumen_empleados[$emp_id]['total']++;
      if ($det['estado'] === 'OK') {
        $resumen_empleados[$emp_id]['ok']++;
      } elseif ($det['estado'] === 'Alerta') {
        $resumen_empleados[$emp_id]['alerta']++;
      } elseif ($det['estado'] === 'Vencido') {
        $resumen_empleados[$emp_id]['vencido']++;
      }
    }

    // Resumen por tipo de negocio
    $resumen_tipos = [];
    foreach ($detalles as $det) {
      if ($estado_filtro && $det['estado'] !== $estado_filtro) {
        continue;
      }
      $tipo = $det['tipo_negocio'] ?: 'Sin dato';
      if (!isset($resumen_tipos[$tipo])) {
        $resumen_tipos[$tipo] = [
          'tipo' => $tipo,
          'ok' => 0,
          'alerta' => 0,
          'vencido' => 0,
          'total' => 0
        ];
      }
      $resumen_tipos[$tipo]['total']++;
      if ($det['estado'] === 'OK') {
        $resumen_tipos[$tipo]['ok']++;
      } elseif ($det['estado'] === 'Alerta') {
        $resumen_tipos[$tipo]['alerta']++;
      } elseif ($det['estado'] === 'Vencido') {
        $resumen_tipos[$tipo]['vencido']++;
      }
    }

    json([
      "success" => true,
      "estadisticas" => $stats,
      "resumen_pendientes_totales" => [
        "alerta" => $stats['alerta'],
        "vencido" => $stats['vencido'],
        "total_pendientes" => $stats['alerta'] + $stats['vencido']
      ],
      "detalles" => $detalles,
      "resumen_empleados" => array_values($resumen_empleados),
      "resumen_tipos" => array_values($resumen_tipos)
    ]);
  }

  /**
   * Obtiene lista de inmuebles con un estado específico
   * GET: /ReportePendientesActualizacion?action=listar&estado=Vencido
   */
  public static function listar()
  {
    $estado_filtro = param('estado', 'Vencido'); // Vencido, Alerta, OK
    $id_empleado = param('id_empleado', null);
    $limit = (int)param('limit', 50);
    $offset = (int)param('offset', 0);

    $db = db();
    $hoy = time();
    $tabla = DB_PREFIX . 'jet_cct_inmuebles';

    // Query base
    $sql = "SELECT * FROM $tabla WHERE estado = 'Publico'";
    if ($id_empleado) {
      $id_esc = $db->real_escape_string($id_empleado);
      $sql .= " AND id_funcionario = '$id_esc'";
    }

    $result = $db->query($sql);
    if (!$result) {
      json(["error" => true, "detail" => $db->error], 500);
    }

    $inmuebles_filtrados = [];
    while ($row = $result->fetch_assoc()) {
      $fecha_ref = ($row['fecha_actualizacion'] > 0)
        ? $row['fecha_actualizacion']
        : $row['fecha_publicacion'];

      if (empty($fecha_ref)) continue;

      $dias = floor(($hoy - (int)$fecha_ref) / 86400);
      $limites = self::obtenerLimitesXTipo($row['tipo_negocio']);
      $calc = self::calcularEstado($dias, $limites);

      if ($calc['estado'] === $estado_filtro) {
        $inmuebles_filtrados[] = [
          'codigo' => $row['codigo'] ?: $row['_ID'],
          'inmueble_id' => $row['_ID'],
          'tipo_negocio' => $row['tipo_negocio'],
          'estado' => $calc['estado'],
          'dias' => $dias,
          'dias_max' => $limites['max'],
          'funcionario_id' => $row['id_funcionario'],
          'propietario' => $row['propietario'],
          'barrio' => $row['barrio'],
          'direccion' => $row['direccion']
        ];
      }
    }

    $total = count($inmuebles_filtrados);
    $pagina = array_slice($inmuebles_filtrados, $offset, $limit);

    json([
      "success" => true,
      "estado" => $estado_filtro,
      "total" => $total,
      "limit" => $limit,
      "offset" => $offset,
      "data" => $pagina
    ]);
  }
}
