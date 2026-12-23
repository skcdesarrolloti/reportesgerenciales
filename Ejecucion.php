<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// CORS headers MUST come first
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

class Ejecucion
{
  /**
   * ConfiguraciÃƒÂ³n por tipo de actividad
   * - area / tipo_presupuesto: cÃƒÂ³mo estÃƒÂ¡ guardado en wp_jet_cct_presupuestos_anuales
   * - tabla_op: CCT operativa (sin prefijo)
   * - date_col: campo UNIX timestamp en la CCT
   * - id_field: campo que enlaza con funcionarios
   * - sucursal_field: campo de sucursal (ajusta si en tus tablas se llama distinto)
   */
  protected static $tipos = [
    // ==========================================
    // PRECAPTACIONES
    // ==========================================
    'Precaptaciones' => [
      'area'             => 'Consolidado empresa',
      'tipo_presupuesto' => 'Precaptaciones',
      'tabla_op'         => 'jet_cct_precaptaciones',
      'date_col'         => 'fecha',          // UNIX Ã¢Å“â€
      'id_field'         => 'id_empleado',    // Ã¢Å“â€ funciona
      'sucursal_field'   => 'sucursal',       // Ã¢Å“â€ existe
    ],

    // ==========================================
    // CAPTACIONES (INMUEBLES)
    // ==========================================
    'Captaciones' => [
      'area'             => 'Consolidado empresa',
      'tipo_presupuesto' => 'Captaciones',
      'tabla_op'         => 'jet_cct_inmuebles',
      'date_col'         => 'fecha_publicacion',  // Ã¢Å“â€ CORRECTO
      'id_field'         => 'id_funcionario',     // Ã¢Å“â€ confirmado
      'categoria_field'  => 'tipo_negocio',
      'sucursal_field'   => null,                 // Ã¢ÂÅ’ ignorar sucursal
    ],

    // ==========================================
    // CLUB PPH
    // ==========================================
    'Club PPH' => [
      'area'             => 'Consolidado empresa',
      'tipo_presupuesto' => 'Club PPH',
      'tabla_op'         => 'jet_cct_club_pph',
      'date_col'         => 'fecha',              // Ã¢Å“â€ UNIX correcto
      'id_field'         => 'id_empleado',        // Ã¢Å“â€ confirmado
      'sucursal_field'   => null,                 // Ã¢ÂÅ’ ignorar sucursal
    ],

    // ==========================================
    // MIEMBROS VINCULADOS AL CLUB PPH (por fecha_fondo)
    // ==========================================
    'Numero de Miembros Vinculados al Fondo PPH' => [
      'area'             => 'Consolidado empresa',
      'tipo_presupuesto' => 'Numero de Miembros Vinculados',
      'tipo_presupuesto_id' => ['51'],
      'tipo_presupuesto_aliases' => [
        'Numero de Miembros Vinculados al Fondo PPH',
        'NÃºmero de Miembros Vinculados al Fondo PPH',
        'Numero de Miembros Vinculados al Club PPH',
      ],
      'tabla_op'         => 'jet_cct_club_pph',
      'date_col'         => 'fecha_fondo',
      'id_field'         => 'id_empleado',
      // Este indicador se reporta global (sin filtro por funcionario).
      'ignore_empleado_filter' => true,
      'sucursal_field'   => null,
      'fixed_filters'    => [
        'pertenece_fondo' => ['Si', 'SÃ­'],
      ],
      // Evita contar filas sin fecha_fondo valida.
      'extra_where_sql'  => "(
        (
          p.`fecha_fondo` REGEXP '^[0-9]+$'
          AND CAST(p.`fecha_fondo` AS UNSIGNED) > 0
        )
        OR (
          p.`fecha_fondo` IS NOT NULL
          AND TRIM(CAST(p.`fecha_fondo` AS CHAR)) <> ''
          AND p.`fecha_fondo` <> '0000-00-00 00:00:00'
        )
      )",
    ],

    // ==========================================
    // ESTUDIOS A LA ASEGURADORA
    // ==========================================
    'Estudios a la aseguradora' => [
      'area'             => 'Arrendamientos',
      'tipo_presupuesto' => 'Estudios a la aseguradora',
      'tabla_op'         => 'jet_cct_estudios_aseguradoras',
      'date_col'         => 'fecha',
      'id_field'         => 'id_empleado',
      'sucursal_field'   => 'sucursal',
      'valor_field'      => 'valor',
    ],

    // ==========================================
    // NUMERO DE NEGOCIOS (CONTRATOS)
    // ==========================================
    'Numero de negocios' => [
      'area'             => 'Arrendamientos',
      'areas_presupuesto' => ['Arrendamientos', 'Arrendamiento', 'Arriendo'],
      'tipo_presupuesto' => 'Numero de negocios',
      'tipo_presupuesto_aliases_cantidad' => [
        'Numero de negocios colocados',
        'Numero de negocios (contratos)',
      ],
      'tipo_presupuesto_valor' => 'Valores de negocios',
      'tipo_presupuesto_aliases_valor' => [
        'Numero de negocios',
        'Valor de negocios',
        'Valore de negocios',
      ],
      'tabla_op'         => 'jet_cct_contratos_arrendamiento',
      // Usa la fecha real de entrega del contrato
      'date_col'         => 'fecha_entrega',
      'id_field'         => 'id_empleado',
      'sucursal_field'   => 'sucursal',
      // Valor = canon + administraciÃƒÂ³n (si existe)
      'valor_field'      => 'valor_canon',
      'valor_sum_fields' => ['valor_canon', 'valor_administracion'],
    ],

    // ==========================================
    // ACTUALIZACIONES
    // ==========================================
    'Actualizacion' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Actualizacion',
      'tipo_presupuesto_aliases' => ['Actualizaciones'],
      'tabla_op'                 => 'jet_cct_actualizaciones',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'sucursal_field'           => null,
    ],

    // ==========================================
    // AVISOS NUEVOS
    // ==========================================
    'Avisos nuevos' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Avisos nuevos',
      'tipo_presupuesto_aliases' => ['Aviso nuevo', 'Avisos Nuevos'],
      'tabla_op'                 => 'jet_cct_retoques',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'sucursal_field'           => null,
      'fixed_filters'            => [
        'tipo_aviso' => ['nuevo', 'nuevos', 'Nuevo', 'Nuevos'],
      ],
    ],

    // ==========================================
    // AVISOS RETOQUES
    // ==========================================
    'Avisos retoques' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Avisos retoques',
      'tipo_presupuesto_aliases' => ['Avisos Retoques', 'Aviso retoque', 'Avisos retoque'],
      'tabla_op'                 => 'jet_cct_retoques',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'sucursal_field'           => null,
      'fixed_filters'            => [
        'tipo_aviso' => ['retoque', 'retoques', 'Retoque', 'Retoques'],
      ],
    ],

    // ==========================================
    // TAREAS ASIGNADAS EN ARRIENDO (TICKETS)
    // ==========================================
    'Tareas Asignadas en Arriendo' => [
      'area'                     => 'Arrendamientos',
      'areas_presupuesto'        => ['Arrendamientos', 'Arrendamiento', 'Arriendo'],
      'tipo_presupuesto'         => 'Tareas Asignadas en Colocacion',
      'tipo_presupuesto_aliases' => [
        'Tareas Asignadas en Colocacion',
        'Tareas Asignadas en colocacion',
        'Tareas asignadas en colocacion',
        'Tareas asignadas en colocaciÃ³n',
        'Tareas Asignadas en Arriendo',
        'Tareas Asignadas en arriendo',
        'Tareas asignadas en arriendo',
      ],
      'tabla_op'                 => 'jet_cct_tickets',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_filter_fields'         => ['id_creador', 'cct_author_id', 'id_empleado'],
      'id_filter_required_cargos' => ['9', '10'],
      'sucursal_field'           => 'sucursal',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Arriendo'],
        'estado' => ['Nuevo', 'En proceso', 'Proceso', 'Cerrado', 'Postergado'],
      ],
    ],

    // ==========================================
    // TAREAS ASIGNADAS EN VENTAS (TICKETS)
    // ==========================================
    'Tareas Asignadas en Ventas' => [
      'area'                     => 'Ventas',
      'areas_presupuesto'        => ['Ventas', 'Venta'],
      'tipo_presupuesto'         => 'Tareas Asignadas en Colocacion',
      'tipo_presupuesto_aliases' => [
        'Tareas Asignadas en Colocacion',
        'Tareas Asignadas en colocacion',
        'Tareas asignadas en colocacion',
        'Tareas asignadas en colocaciÃ³n',
        'Tareas Asignadas en Ventas',
        'Tareas Asignadas en ventas',
        'Tareas asignadas en ventas',
      ],
      'tabla_op'                 => 'jet_cct_tickets',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_filter_fields'         => ['id_creador', 'cct_author_id', 'id_empleado'],
      'id_filter_required_cargos' => ['9', '10'],
      'sucursal_field'           => 'sucursal',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Venta'],
        'estado' => ['Nuevo', 'En proceso', 'Proceso', 'Cerrado', 'Postergado'],
      ],
    ],

    // ==========================================
    // SEGUIMIENTOS DE TICKETS REALIZADOS
    // ==========================================
    'Seguimientos de tickets realizados' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Seguimientos de tickets realizados',
      'tipo_presupuesto_aliases' => [
        'Seguimientos de tickets',
        'Seguimiento de tickets',
      ],
      'tabla_op'                 => 'jet_cct_seguimiento_ticket',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_filter_fields'         => ['id_coordinador'],
      'sucursal_field'           => null,
    ],

    // ==========================================
    // OFERTA INMOBILIARIA (INMUEBLES PUBLICOS)
    // ==========================================
    'Oferta Inmobiliaria' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Oferta Inmobiliaria',
      'tipo_presupuesto_aliases' => ['Oferta inmobiliaria', 'oferta inmobiliaria'],
      'tabla_op'                 => 'jet_cct_inmuebles',
      'date_col'                 => 'fecha_publicacion',
      'id_field'                 => 'id_funcionario',
      'sucursal_field'           => null,
      'fixed_filters'            => [
        'estado' => 'Publico',
      ],
    ],

    // ==========================================
    // REVISIONES PREVENTIVAS (GLOBAL CARGO 7)
    // ==========================================
    'Revisiones preventivas' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Revisiones preventivas',
      'tipo_presupuesto_aliases' => [
        'Revision preventiva',
        'Revisiones preventiva',
        'Revision preventiva de inmuebles',
        'Revision preventiva de inmueble',
      ],
      'tabla_op'                 => 'jet_cct_revision_preventiva',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
    ],
    // ==========================================
    // COTIZACIONES DE MANTENIMIENTO
    // ==========================================
    'Cotizaciones de mantenimiento' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Cotizaciones de mantenimiento',
      'tipo_presupuesto_aliases' => [
        'Cotizacion de mantenimiento',
        'Cotizaciones mantenimiento',
      ],
      'tabla_op'                 => 'jet_cct_cotizacion_mantenimiento',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
      'valor_field'              => 'total',
    ],
    // ==========================================
    // CARTAS DE AUMENTO
    // ==========================================
    'Cartas de aumento' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Cartas de aumento',
      'tipo_presupuesto_aliases' => [
        'Carta de aumento',
        'Cartas aumento',
      ],
      'tabla_op'                 => 'jet_cct_cartas_aumento',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tipo_carta' => ['op' => 'eq', 'value' => 'Aumento de canon'],
      ],
    ],

    // Tipo interno para conversion:
    // tickets creados en el mes con tema_ayuda de revision preventiva.
    'Tickets revision preventiva (creados)' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Tickets revision preventiva (creados)',
      'tipo_presupuesto_aliases' => [
        'Tickets revision preventiva',
        'Tickets revisiones preventivas',
      ],
      'tabla_op'                 => 'jet_cct_tickets',
      'date_col'                 => 'cct_created',
      'date_expr'                => "NULLIF(p.`cct_created`, '0000-00-00 00:00:00')",
      'id_field'                 => 'id_empleado',
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => null,
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Revision preventiva'],
      ],
    ],
    // Tipo interno para ver pendientes (estado Nuevo) de revision preventiva.
    'Tickets revision preventiva (pendientes)' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Tickets revision preventiva (pendientes)',
      'tipo_presupuesto_aliases' => [
        'Tickets revision preventiva pendientes',
        'Tickets revisiones preventivas pendientes',
      ],
      'tabla_op'                 => 'jet_cct_tickets',
      'date_col'                 => 'cct_created',
      'date_expr'                => "NULLIF(p.`cct_created`, '0000-00-00 00:00:00')",
      'id_field'                 => 'id_empleado',
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => null,
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Revision preventiva'],
      ],
      // Pendiente preventivo:
      // - estado ticket = Nuevo
      // - o estado_administrativo = Por inspeccionar (con/sin typo historico)
      'extra_where_sql'          => "(
        LOWER(TRIM(COALESCE(p.estado, ''))) = 'nuevo'
        OR LOWER(TRIM(COALESCE(p.estado_administrativo, ''))) LIKE '%por inspeccionar%'
        OR LOWER(TRIM(COALESCE(p.estado_administrativo, ''))) LIKE '%por inspecccionar%'
      )",
    ],

    // ==========================================
    // REVISIONES DE SERVICIOS PUBLICOS (SPLIT)
    // ==========================================
    'Revisiones de servicios publicos antes de la entrega' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Revisiones de servicios publicos antes de la entrega',
      'tipo_presupuesto_aliases' => [
        'Revision de servicios publicos antes de la entrega',
        'Revisiones servicios publicos antes de la entrega',
        'Servicios publicos antes de la entrega',
      ],
      'tabla_op'                 => 'jet_cct_revisiones_servicios',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'contrato' => ['op' => 'eq', 'value' => 'Contrato sin entregar'],
      ],
    ],
    'Revisiones de servicios publicos activos' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Revisiones de servicios publicos activos',
      'tipo_presupuesto_aliases' => [
        'Revision de servicios publicos activos',
        'Revisiones servicios publicos activos',
        'Servicios publicos activos',
      ],
      'tabla_op'                 => 'jet_cct_revisiones_servicios',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'contrato' => ['op' => 'neq', 'value' => 'Contrato sin entregar'],
      ],
    ],
    // Legacy (compatibilidad)
    'Revisiones de servicios publicos' => [
      'area'                     => 'Arrendamientos',
      'tipo_presupuesto'         => 'Revisiones de servicios publicos',
      'tipo_presupuesto_aliases' => [
        'Revision de servicios publicos',
        'Revisiones servicios publicos',
        'Servicios publicos',
      ],
      'tabla_op'                 => 'jet_cct_revisiones_servicios',
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
    ],
    // ==========================================
    // NUMERO DE LLAMADAS RECIBIDAS EN ARRIENDO
    // ==========================================
    'Numero de llamadas recibidas en Arriendo' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Numero de llamadas recibidas en Arriendo',
      'tipo_presupuesto_aliases' => [
        'Numero de llamadas recibidas en Arriendo',
        'Llamadas recibidas en Arriendo',
      ],
      // Mismo origen que el modulo /llamadas.
      'tabla_op'                 => 'jet_cct_cct_llamadas',
      'tabla_op_alternas'        => [
        'jet_cct_llamadas',
      ],
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      // Indicador total: no filtrar por funcionario seleccionado.
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => null,
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Arriendo'],
      ],
    ],

    // ==========================================
    // NUMERO DE LLAMADAS RECIBIDAS EN VENTA
    // ==========================================
    'Numero de llamadas recibidas en Venta' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Numero de llamadas recibidas en Venta',
      'tipo_presupuesto_aliases' => [
        'Numero de llamadas recibidas en Venta',
        'Llamadas recibidas en Venta',
      ],
      // Mismo origen que el modulo /llamadas.
      'tabla_op'                 => 'jet_cct_cct_llamadas',
      'tabla_op_alternas'        => [
        'jet_cct_llamadas',
      ],
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      // Indicador total: no filtrar por funcionario seleccionado.
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => null,
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Venta'],
      ],
    ],

    // ==========================================
    // NUMERO DE LLAMADAS RECIBIDAS EN CAPTACION
    // ==========================================
    'Numero de llamadas recibidas en Captacion' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Numero de llamadas recibidas en Captacion',
      'tipo_presupuesto_aliases' => [
        'Numero de llamadas recibidas en Captacion',
        'Llamadas recibidas en Captacion',
      ],
      // Mismo origen que el modulo /llamadas.
      'tabla_op'                 => 'jet_cct_cct_llamadas',
      'tabla_op_alternas'        => [
        'jet_cct_llamadas',
      ],
      'date_col'                 => 'fecha',
      'id_field'                 => 'id_empleado',
      'id_field_alternas'        => ['id_funcionario'],
      // Indicador total: no filtrar por funcionario seleccionado.
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => null,
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'tema_ayuda' => ['op' => 'eq', 'value' => 'Captacion'],
      ],
    ],

    // ==========================================
    // DESOCUPACIONES DEL MES (FECHA RECIBO)
    // ==========================================
    'Desocupaciones del Mes en Valores' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Desocupaciones del Mes en Valores',
      'tipo_presupuesto_aliases' => ['Desocupaciones del Mes en valores'],
      'tabla_op'                 => 'jet_cct_contratos_arrendamiento',
      'date_col'                 => 'fecha_recibo',
      // fecha_recibo viene en UNIX; si llega en milisegundos, se normaliza a segundos.
      'date_expr'                => "CASE
        WHEN TRIM(CAST(p.`fecha_recibo` AS CHAR)) REGEXP '^[0-9]+$'
             AND CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) > 0
          THEN FROM_UNIXTIME(
            CASE
              WHEN CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) >= 1000000000000
                THEN CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) / 1000
              ELSE CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED)
            END
          )
        ELSE NULLIF(
          NULLIF(TRIM(CAST(p.`fecha_recibo` AS CHAR)), '0000-00-00 00:00:00'),
          '0000-00-00'
        )
      END",
      'id_field'                 => 'id_empleado',
      // Este indicador es global (sin dueño): no filtrar por funcionario.
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'valor',
      'valor_field'              => 'valor_canon',
      'valor_sum_fields'         => ['valor_canon', 'valor_administracion'],
      'fixed_filters'            => [
        'estado' => ['op' => 'eq', 'value' => 'recibido'],
      ],
    ],

    'Desocupaciones del Mes en Numeros' => [
      'area'                     => 'Consolidado empresa',
      'tipo_presupuesto'         => 'Desocupaciones del Mes en Numeros',
      'tipo_presupuesto_aliases' => [
        'Desocupaciones del Mes en NÃºmeros',
        'Desocupaciones del Mes en NÃƒÆ’Ã‚Âºmeros',
      ],
      'tabla_op'                 => 'jet_cct_contratos_arrendamiento',
      'date_col'                 => 'fecha_recibo',
      // fecha_recibo viene en UNIX; si llega en milisegundos, se normaliza a segundos.
      'date_expr'                => "CASE
        WHEN TRIM(CAST(p.`fecha_recibo` AS CHAR)) REGEXP '^[0-9]+$'
             AND CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) > 0
          THEN FROM_UNIXTIME(
            CASE
              WHEN CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) >= 1000000000000
                THEN CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED) / 1000
              ELSE CAST(TRIM(CAST(p.`fecha_recibo` AS CHAR)) AS UNSIGNED)
            END
          )
        ELSE NULLIF(
          NULLIF(TRIM(CAST(p.`fecha_recibo` AS CHAR)), '0000-00-00 00:00:00'),
          '0000-00-00'
        )
      END",
      'id_field'                 => 'id_empleado',
      // Este indicador es global (sin dueño): no filtrar por funcionario.
      'ignore_empleado_filter'   => true,
      'sucursal_field'           => 'sucursal',
      'tipo_valor_fijo'          => 'cantidad',
      'fixed_filters'            => [
        'estado' => ['op' => 'eq', 'value' => 'recibido'],
      ],
    ],
  ];

  protected static $tableColumnsCache = [];
  protected static $resolvedTiposCache = null;

  protected static function runtimeTiposOverridesEnabled()
  {
    // ConfiguraciÃ³n de tipos deshabilitada: solo hardcode.
    return false;
  }

  protected static function tableCompConfig()
  {
    return DB_PREFIX . 'jet_cct_compensacion_config';
  }

  protected static function ensureCompConfigTable($db)
  {
    $table = self::tableCompConfig();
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

  protected static function parseBool($value, $default = true)
  {
    if (is_bool($value)) {
      return $value;
    }
    $raw = strtolower(trim((string) $value));
    if ($raw === '') {
      return (bool) $default;
    }
    if (in_array($raw, ['0', 'false', 'no', 'off', 'inactivo'], true)) {
      return false;
    }
    if (in_array($raw, ['1', 'true', 'si', 'yes', 'on', 'activo'], true)) {
      return true;
    }
    return (bool) $default;
  }

  protected static function normalizeStringList($value)
  {
    if (!is_array($value) && !is_string($value)) {
      return [];
    }

    $source = $value;
    if (is_string($value)) {
      $source = explode(',', $value);
    }

    $items = [];
    foreach ($source as $item) {
      $txt = trim((string) $item);
      if ($txt !== '') {
        $items[] = $txt;
      }
    }

    return array_values(array_unique($items));
  }

  protected static function normalizeTipoKey($value)
  {
    $txt = trim((string) $value);
    if ($txt === '') {
      return '';
    }

    if (function_exists('iconv')) {
      $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $txt);
      if (is_string($ascii) && $ascii !== '') {
        $txt = $ascii;
      }
    }

    $txt = strtolower($txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim((string) $txt);
  }

  protected static function normalizeCompareValue($value)
  {
    $txt = trim((string) $value);
    if ($txt === '') {
      return '';
    }
    if (function_exists('iconv')) {
      $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $txt);
      if (is_string($ascii) && $ascii !== '') {
        $txt = $ascii;
      }
    }
    return strtolower($txt);
  }

  protected static function buildInsensitiveEqualsSql($leftExpr, $rightValue, $db)
  {
    $normalized = self::normalizeCompareValue($rightValue);
    $esc = $db->real_escape_string($normalized);
    return "LOWER(TRIM(CAST(COALESCE({$leftExpr}, '') AS CHAR))) = '{$esc}'";
  }

  protected static function buildInsensitiveFieldEqualsSql($leftExpr, $rightExpr)
  {
    return "LOWER(TRIM(CAST(COALESCE({$leftExpr}, '') AS CHAR))) = LOWER(TRIM(CAST(COALESCE({$rightExpr}, '') AS CHAR)))";
  }

  protected static function canonicalTipoName($value)
  {
    $tipoRaw = trim((string) $value);
    if ($tipoRaw === '') {
      return '';
    }

    $key = self::normalizeTipoKey($tipoRaw);
    if ($key === '') {
      return '';
    }

    if (strpos($key, 'numero de miembros vinculados') === 0) {
      return 'Numero de Miembros Vinculados';
    }
    if (strpos($key, 'numero de negocios') === 0) {
      return 'Numero de negocios';
    }
    if (strpos($key, 'estudios a la aseguradora') === 0) {
      return 'Estudios a la aseguradora';
    }
    if (
      strpos($key, 'seguimientos de tickets') === 0 ||
      strpos($key, 'seguimiento de tickets') === 0
    ) {
      return 'Seguimientos de tickets realizados';
    }
    if (strpos($key, 'actualizacion') === 0) {
      return 'Actualizacion';
    }
    if (strpos($key, 'avisos nuevos') === 0 || strpos($key, 'aviso nuevo') === 0) {
      return 'Avisos nuevos';
    }
    if (strpos($key, 'avisos retoques') === 0 || strpos($key, 'aviso retoque') === 0) {
      return 'Avisos retoques';
    }
    if (
      strpos($key, 'revisiones preventivas') === 0 ||
      strpos($key, 'revision preventiva') === 0 ||
      strpos($key, 'revisiones preventiva') === 0
    ) {
      return 'Revisiones preventivas';
    }
    if (
      strpos($key, 'cotizaciones de mantenimiento') === 0 ||
      strpos($key, 'cotizacion de mantenimiento') === 0 ||
      strpos($key, 'cotizaciones mantenimiento') === 0
    ) {
      return 'Cotizaciones de mantenimiento';
    }
    if (
      strpos($key, 'cartas de aumento') === 0 ||
      strpos($key, 'carta de aumento') === 0 ||
      strpos($key, 'cartas aumento') === 0
    ) {
      return 'Cartas de aumento';
    }
    if (
      strpos($key, 'revisiones de servicios publicos antes de la entrega') === 0 ||
      strpos($key, 'revision de servicios publicos antes de la entrega') === 0 ||
      strpos($key, 'revisiones servicios publicos antes de la entrega') === 0
    ) {
      return 'Revisiones de servicios publicos antes de la entrega';
    }
    if (
      strpos($key, 'revisiones de servicios publicos activos') === 0 ||
      strpos($key, 'revision de servicios publicos activos') === 0 ||
      strpos($key, 'revisiones servicios publicos activos') === 0
    ) {
      return 'Revisiones de servicios publicos activos';
    }
    if (
      strpos($key, 'revisiones de servicios publicos') === 0 ||
      strpos($key, 'revision de servicios publicos') === 0 ||
      strpos($key, 'revisiones servicios publicos') === 0
    ) {
      return 'Revisiones de servicios publicos';
    }
    if (
      strpos($key, 'numero de llamadas recibidas en arriendo') === 0 ||
      strpos($key, 'llamadas recibidas en arriendo') === 0
    ) {
      return 'Numero de llamadas recibidas en Arriendo';
    }
    if (
      strpos($key, 'numero de llamadas recibidas en venta') === 0 ||
      strpos($key, 'llamadas recibidas en venta') === 0
    ) {
      return 'Numero de llamadas recibidas en Venta';
    }
    if (
      strpos($key, 'numero de llamadas recibidas en captacion') === 0 ||
      strpos($key, 'llamadas recibidas en captacion') === 0
    ) {
      return 'Numero de llamadas recibidas en Captacion';
    }
    if (
      strpos($key, 'numero de llamadas recibidas') === 0 ||
      strpos($key, 'numero de llamadas') === 0 ||
      strpos($key, 'llamadas recibidas') === 0
    ) {
      return 'Numero de llamadas recibidas en Arriendo';
    }
    if (strpos($key, 'tareas asignadas en arriendo') === 0) {
      return 'Tareas Asignadas en Arriendo';
    }
    if (strpos($key, 'tareas asignadas en ventas') === 0) {
      return 'Tareas Asignadas en Ventas';
    }
    if (
      strpos($key, 'valor de negocios') === 0 ||
      strpos($key, 'valores de negocios') === 0 ||
      strpos($key, 'valore de negocios') === 0
    ) {
      return 'Numero de negocios';
    }
    if (strpos($key, 'desocupaciones del mes en numeros') === 0 || strpos($key, 'desocupacones del mes en numeros') === 0) {
      return 'Desocupaciones del Mes en Numeros';
    }
    if (strpos($key, 'desocupaciones del mes en valores') === 0 || strpos($key, 'desocupacones del mes en valores') === 0) {
      return 'Desocupaciones del Mes en Valores';
    }

    $map = [
      'numero de miembros vinculados al club pph' => 'Numero de Miembros Vinculados',
      'numero de miembros vinculados al fondo pph' => 'Numero de Miembros Vinculados',
      'numero de negocios colocados' => 'Numero de negocios',
      'numero de negocios (contratos)' => 'Numero de negocios',
      'valor de negocios' => 'Numero de negocios',
      'valores de negocios' => 'Numero de negocios',
      'valore de negocios' => 'Numero de negocios',
      'estudios aseguradora' => 'Estudios a la aseguradora',
      'estudios aseguradoras' => 'Estudios a la aseguradora',
      'actualizacion' => 'Actualizacion',
      'actualizaciones' => 'Actualizacion',
      'avisos nuevos' => 'Avisos nuevos',
      'aviso nuevo' => 'Avisos nuevos',
      'avisos retoques' => 'Avisos retoques',
      'aviso retoque' => 'Avisos retoques',
      'avisos retoque' => 'Avisos retoques',
      'revisiones preventivas' => 'Revisiones preventivas',
      'revisiones preventiva' => 'Revisiones preventivas',
      'revision preventiva' => 'Revisiones preventivas',
      'revision preventiva de inmuebles' => 'Revisiones preventivas',
      'revision preventiva de inmueble' => 'Revisiones preventivas',
      'cotizaciones de mantenimiento' => 'Cotizaciones de mantenimiento',
      'cotizacion de mantenimiento' => 'Cotizaciones de mantenimiento',
      'cotizaciones mantenimiento' => 'Cotizaciones de mantenimiento',
      'cartas de aumento' => 'Cartas de aumento',
      'carta de aumento' => 'Cartas de aumento',
      'cartas aumento' => 'Cartas de aumento',
      'revisiones de servicios publicos antes de la entrega' => 'Revisiones de servicios publicos antes de la entrega',
      'revision de servicios publicos antes de la entrega' => 'Revisiones de servicios publicos antes de la entrega',
      'revisiones servicios publicos antes de la entrega' => 'Revisiones de servicios publicos antes de la entrega',
      'servicios publicos antes de la entrega' => 'Revisiones de servicios publicos antes de la entrega',
      'revisiones de servicios publicos activos' => 'Revisiones de servicios publicos activos',
      'revision de servicios publicos activos' => 'Revisiones de servicios publicos activos',
      'revisiones servicios publicos activos' => 'Revisiones de servicios publicos activos',
      'servicios publicos activos' => 'Revisiones de servicios publicos activos',
      'revisiones de servicios publicos' => 'Revisiones de servicios publicos',
      'revision de servicios publicos' => 'Revisiones de servicios publicos',
      'revisiones servicios publicos' => 'Revisiones de servicios publicos',
      'servicios publicos' => 'Revisiones de servicios publicos',
      'numero de llamadas recibidas en arriendo' => 'Numero de llamadas recibidas en Arriendo',
      'llamadas recibidas en arriendo' => 'Numero de llamadas recibidas en Arriendo',
      'numero de llamadas recibidas en venta' => 'Numero de llamadas recibidas en Venta',
      'llamadas recibidas en venta' => 'Numero de llamadas recibidas en Venta',
      'numero de llamadas recibidas en captacion' => 'Numero de llamadas recibidas en Captacion',
      'llamadas recibidas en captacion' => 'Numero de llamadas recibidas en Captacion',
      'numero de llamadas recibidas' => 'Numero de llamadas recibidas en Arriendo',
      'nÃºmero de llamadas recibidas' => 'Numero de llamadas recibidas en Arriendo',
      'numero de llamadas' => 'Numero de llamadas recibidas en Arriendo',
      'llamadas recibidas' => 'Numero de llamadas recibidas en Arriendo',
      'tareas asignadas en arriendo' => 'Tareas Asignadas en Arriendo',
      'tareas asignadas en ventas' => 'Tareas Asignadas en Ventas',
      'seguimientos de tickets realizados' => 'Seguimientos de tickets realizados',
      'seguimientos de tickets' => 'Seguimientos de tickets realizados',
      'seguimiento de tickets' => 'Seguimientos de tickets realizados',
      'desocupaciones del mes en numeros' => 'Desocupaciones del Mes en Numeros',
      'desocupacones del mes en numeros' => 'Desocupaciones del Mes en Numeros',
      'desocupaciones del mes en valores' => 'Desocupaciones del Mes en Valores',
      'desocupacones del mes en valores' => 'Desocupaciones del Mes en Valores',
    ];

    return $map[$key] ?? $tipoRaw;
  }

  protected static function tableExists($db, $table)
  {
    $esc = $db->real_escape_string($table);
    $res = $db->query("SHOW TABLES LIKE '{$esc}'");
    return $res && $res->num_rows > 0;
  }

  protected static function loadTiposConfigData($db)
  {
    $empty = [
      'items' => [],
      'has_saved' => false,
      'strict' => false,
      'mode' => 'fallback',
    ];

    $table = self::tableCompConfig();
    if (!self::tableExists($db, $table)) {
      return $empty;
    }

    $perfil = $db->real_escape_string('__ejecucion_tipos');
    $sql = "SELECT `variables` FROM `{$table}` WHERE `perfil` = '{$perfil}' LIMIT 1";
    $res = $db->query($sql);
    if (!$res) {
      return $empty;
    }
    $row = $res->fetch_assoc();
    if (!$row || empty($row['variables'])) {
      return $empty;
    }

    $decoded = json_decode((string) $row['variables'], true);
    if (!is_array($decoded)) {
      return $empty;
    }

    if (isset($decoded['items']) && is_array($decoded['items'])) {
      $modeRaw = strtolower(trim((string) ($decoded['mode'] ?? 'saved_only')));
      $strict = !in_array($modeRaw, ['fallback', 'merge', 'legacy'], true);
      return [
        'items' => $decoded['items'],
        'has_saved' => true,
        'strict' => $strict,
        'mode' => $strict ? 'saved_only' : 'fallback',
      ];
    }

    // Compatibilidad: array directo guardado desde configuraciÃ³n global.
    return [
      'items' => $decoded,
      'has_saved' => true,
      'strict' => true,
      'mode' => 'saved_only',
    ];
  }

  protected static function loadTiposOverrides($db)
  {
    $data = self::loadTiposConfigData($db);
    return $data['items'];
  }

  protected static function sanitizeExtraWhere($raw)
  {
    $sql = trim((string) $raw);
    if ($sql === '') {
      return '';
    }
    if (preg_match('/;|--|\/\*|\*\//', $sql)) {
      return '';
    }
    if (stripos($sql, 'where ') === 0) {
      $sql = trim(substr($sql, 6));
    }
    return $sql;
  }

  protected static function normalizeOverrideRow($raw)
  {
    if (!is_array($raw)) {
      return null;
    }

    $tipo = self::canonicalTipoName($raw['tipo'] ?? ($raw['label'] ?? ''));
    if ($tipo === '') {
      return null;
    }

    $row = ['tipo' => $tipo];

    $scalarKeys = [
      'area',
      'tipo_presupuesto',
      'tipo_presupuesto_cantidad',
      'tipo_presupuesto_valor',
      'tipo_presupuesto_id',
      'tabla_op',
      'date_col',
      'date_expr',
      'id_field',
      'sucursal_field',
      'categoria_field',
      'valor_field',
      'meta_field_cantidad',
      'meta_field_valor',
    ];
    foreach ($scalarKeys as $key) {
      if (!array_key_exists($key, $raw)) {
        continue;
      }
      if ($raw[$key] === null) {
        $row[$key] = null;
        continue;
      }
      $row[$key] = trim((string) $raw[$key]);
    }

    if (array_key_exists('tipo_presupuesto_aliases', $raw)) {
      $row['tipo_presupuesto_aliases'] = self::normalizeStringList($raw['tipo_presupuesto_aliases']);
    }
    if (array_key_exists('tipo_presupuesto_aliases_cantidad', $raw)) {
      $row['tipo_presupuesto_aliases_cantidad'] = self::normalizeStringList($raw['tipo_presupuesto_aliases_cantidad']);
    }
    if (array_key_exists('tipo_presupuesto_aliases_valor', $raw)) {
      $row['tipo_presupuesto_aliases_valor'] = self::normalizeStringList($raw['tipo_presupuesto_aliases_valor']);
    }
    if (array_key_exists('areas_presupuesto', $raw)) {
      $row['areas_presupuesto'] = self::normalizeStringList($raw['areas_presupuesto']);
    }
    if (array_key_exists('tabla_op_alternas', $raw)) {
      $row['tabla_op_alternas'] = self::normalizeStringList($raw['tabla_op_alternas']);
    }
    if (array_key_exists('date_col_alternas', $raw)) {
      $row['date_col_alternas'] = self::normalizeStringList($raw['date_col_alternas']);
    }
    if (array_key_exists('id_field_alternas', $raw)) {
      $row['id_field_alternas'] = self::normalizeStringList($raw['id_field_alternas']);
    }
    if (array_key_exists('id_filter_fields', $raw)) {
      $row['id_filter_fields'] = self::normalizeStringList($raw['id_filter_fields']);
    }
    if (array_key_exists('valor_field_alternas', $raw)) {
      $row['valor_field_alternas'] = self::normalizeStringList($raw['valor_field_alternas']);
    }
    if (array_key_exists('meta_field_cantidad_candidates', $raw)) {
      $row['meta_field_cantidad_candidates'] = self::normalizeStringList($raw['meta_field_cantidad_candidates']);
    }
    if (array_key_exists('meta_field_valor_candidates', $raw)) {
      $row['meta_field_valor_candidates'] = self::normalizeStringList($raw['meta_field_valor_candidates']);
    }
    if (array_key_exists('valor_sum_fields', $raw)) {
      $row['valor_sum_fields'] = self::normalizeStringList($raw['valor_sum_fields']);
    }
    if (array_key_exists('fixed_filters', $raw) && is_array($raw['fixed_filters'])) {
      $row['fixed_filters'] = $raw['fixed_filters'];
    }

    if (array_key_exists('query_where', $raw)) {
      $row['query_where'] = self::sanitizeExtraWhere($raw['query_where']);
    }
    if (array_key_exists('extra_where_sql', $raw)) {
      $row['extra_where_sql'] = self::sanitizeExtraWhere($raw['extra_where_sql']);
    }
    if (array_key_exists('enabled', $raw)) {
      $row['enabled'] = self::parseBool($raw['enabled'], true);
    }

    return $row;
  }

  protected static function resolvedTiposMap($db)
  {
    if (is_array(self::$resolvedTiposCache)) {
      return self::$resolvedTiposCache;
    }

    $useSavedOverrides = self::runtimeTiposOverridesEnabled();
    $savedConfig = $useSavedOverrides
      ? self::loadTiposConfigData($db)
      : [
        'items' => [],
        'has_saved' => false,
        'strict' => false,
        'mode' => 'hardcoded_only',
      ];
    $strictSaved = $useSavedOverrides
      && !empty($savedConfig['items'])
      && self::parseBool($savedConfig['strict'] ?? false, false);

    $resolved = [];
    if (!$strictSaved) {
      foreach (self::$tipos as $tipo => $cfg) {
        $cfg['tipo'] = $tipo;
        $cfg['enabled'] = true;
        $cfg['_origen'] = 'hardcode';
        $resolved[$tipo] = $cfg;
      }
    }

    $overrides = $savedConfig['items'];
    foreach ($overrides as $tipoKey => $rawRow) {
      if (is_array($rawRow) && !isset($rawRow['tipo']) && is_string($tipoKey) && $tipoKey !== '') {
        $rawRow['tipo'] = $tipoKey;
      }
      $row = self::normalizeOverrideRow($rawRow);
      if (!$row) {
        continue;
      }

      $tipo = $row['tipo'];
      $base = $resolved[$tipo] ?? [];
      if ($strictSaved && isset(self::$tipos[$tipo])) {
        // En modo estricto, completar faltantes desde la definiciÃ³n base conocida.
        $base = self::$tipos[$tipo];
      }
      $base['tipo'] = $tipo;
      if (!array_key_exists('enabled', $base)) {
        $base['enabled'] = true;
      }
      unset($row['tipo']);

      foreach ($row as $key => $value) {
        $base[$key] = $value;
      }

      $base['_origen'] = $strictSaved
        ? (isset(self::$tipos[$tipo]) ? 'config' : 'custom')
        : (isset(self::$tipos[$tipo]) ? 'override' : 'custom');
      $resolved[$tipo] = $base;
    }

    if ($strictSaved && empty($resolved)) {
      foreach (self::$tipos as $tipo => $cfg) {
        $cfg['tipo'] = $tipo;
        $cfg['enabled'] = true;
        $cfg['_origen'] = 'hardcode';
        $resolved[$tipo] = $cfg;
      }
    }

    self::$resolvedTiposCache = $resolved;
    return self::$resolvedTiposCache;
  }

  /**
   * CatÃ¡logo seguro de tipos soportados por ejecuciÃ³n.
   * Se usa en frontend para evitar "tipo" libre no configurado.
   */
  public static function catalogoTipos()
  {
    $db = db();
    $full = self::parseBool(param('full', '0'), false);
    $includeDisabled = self::parseBool(param('include_disabled', '0'), false);
    $items = [];
    foreach (self::resolvedTiposMap($db) as $tipo => $cfg) {
      if (!$includeDisabled && array_key_exists('enabled', $cfg) && !$cfg['enabled']) {
        continue;
      }

      $permiteValor = !empty($cfg['valor_field']) || !empty($cfg['valor_sum_fields']);
      if (!$permiteValor) {
        $tipoNorm = self::normalizeTipoKey($tipo);
        if ($tipoNorm === 'numero de negocios' || $tipoNorm === 'estudios a la aseguradora') {
          $permiteValor = true;
        }
      }
      $item = [
        'tipo'             => $tipo,
        'label'            => $tipo,
        'area'             => (string) ($cfg['area'] ?? ''),
        'tipo_presupuesto' => (string) ($cfg['tipo_presupuesto'] ?? ''),
        'permite_cantidad' => true,
        'permite_valor'    => (bool) $permiteValor,
        'enabled'          => self::parseBool($cfg['enabled'] ?? true, true),
        'origen'           => (string) ($cfg['_origen'] ?? 'hardcode'),
      ];

      if ($full) {
        $item['config'] = $cfg;
      }

      $items[] = $item;
    }

    usort($items, function ($a, $b) {
      return strcasecmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
    });

    json([
      'success' => true,
      'items'   => $items,
    ]);
  }

  /**
   * GET ejecucion/tipos-config
   * Devuelve catÃ¡logo hardcodeado y resoluciÃ³n efectiva.
   */
  public static function configTipos()
  {
    $db = db();
    $effective = array_values(self::resolvedTiposMap($db));
    $defaults = [];
    foreach (self::$tipos as $tipo => $cfg) {
      $defaults[] = ['tipo' => $tipo] + $cfg;
    }
    usort($defaults, function ($a, $b) {
      return strcasecmp((string) ($a['tipo'] ?? ''), (string) ($b['tipo'] ?? ''));
    });
    usort($effective, function ($a, $b) {
      return strcasecmp((string) ($a['tipo'] ?? ''), (string) ($b['tipo'] ?? ''));
    });

    json([
      'success' => true,
      'defaults' => $defaults,
      'overrides' => [],
      'effective' => $effective,
      'mode' => 'hardcoded_only',
      'runtime_use_saved' => false,
      'using_saved_only' => false,
      'has_saved_config' => false,
    ]);
  }

  public static function visibilidadTiposData($db = null)
  {
    $dbRef = $db ?: db();
    $items = [];
    foreach (self::resolvedTiposMap($dbRef) as $tipo => $cfg) {
      if (array_key_exists('enabled', $cfg) && !self::parseBool($cfg['enabled'], true)) {
        continue;
      }

      $tipoNorm = self::normalizeTipoKey($tipo);
      // Tipos internos solo para calculos/auxiliares de dashboard.
      if (
        $tipoNorm === 'tickets revision preventiva (creados)' ||
        $tipoNorm === 'tickets revision preventiva (pendientes)'
      ) {
        continue;
      }
      $item = [
        'tipo' => $tipo,
        'showInEmpresa' => true,
        'showInFuncionario' => true,
      ];

      if (
        $tipoNorm !== 'numero de negocios' &&
        $tipoNorm !== 'estudios a la aseguradora' &&
        $tipoNorm !== 'cotizaciones de mantenimiento'
      ) {
        $permiteValor = !empty($cfg['valor_field']) || !empty($cfg['valor_sum_fields']);
        $item['tipoValorFijo'] = $permiteValor ? 'valor' : 'cantidad';
      }

      if ($tipoNorm === 'seguimientos de tickets realizados') {
        $item['idsCargoPermitidos'] = ['1', '6'];
      }
      if ($tipoNorm === 'avisos retoques') {
        $item['idsCargoPermitidos'] = ['6'];
      }
      if (strpos($tipoNorm, 'numero de llamadas recibidas en ') === 0) {
        $item['idsCargoPermitidos'] = ['1', '6'];
      }
      if ($tipoNorm === 'revisiones de servicios publicos') {
        $item['idsCargoPermitidos'] = ['7'];
      }
      if (
        $tipoNorm === 'revisiones de servicios publicos antes de la entrega' ||
        $tipoNorm === 'revisiones de servicios publicos activos'
      ) {
        $item['idsCargoPermitidos'] = ['7'];
      }
      if ($tipoNorm === 'revisiones preventivas') {
        $item['idsCargoPermitidos'] = ['7'];
      }
      if ($tipoNorm === 'cotizaciones de mantenimiento') {
        $item['idsCargoPermitidos'] = ['7'];
        $item['tipoValorFijo'] = 'cantidad';
      }
      if ($tipoNorm === 'cartas de aumento') {
        $item['idsCargoPermitidos'] = ['7'];
        $item['tipoValorFijo'] = 'cantidad';
      }

      $items[] = $item;
    }

    $savedMap = [];
    $table = self::tableCompConfig();
    if (self::tableExists($dbRef, $table)) {
      $perfil = $dbRef->real_escape_string('__visibilidad_tipos');
      $res = $dbRef->query("SELECT `variables` FROM `{$table}` WHERE `perfil` = '{$perfil}' LIMIT 1");
      if ($res && ($row = $res->fetch_assoc()) && isset($row['variables'])) {
        $decoded = json_decode((string) $row['variables'], true);
        $savedItems = [];
        if (is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])) {
          $savedItems = $decoded['items'];
        } elseif (is_array($decoded)) {
          $savedItems = $decoded;
        }
        foreach ($savedItems as $rawItem) {
          if (!is_array($rawItem)) {
            continue;
          }
          $tipo = self::canonicalTipoName($rawItem['tipo'] ?? ($rawItem['label'] ?? ''));
          if ($tipo === '') {
            continue;
          }
          $tipoNorm = self::normalizeTipoKey($tipo);
          if ($tipoNorm === '') {
            continue;
          }
          $savedMap[$tipoNorm] = [
            'tipo' => $tipo,
            'showInEmpresa' => self::parseBool($rawItem['showInEmpresa'] ?? true, true),
            'showInFuncionario' => self::parseBool($rawItem['showInFuncionario'] ?? true, true),
            'tipoValorFijo' => in_array(strtolower(trim((string) ($rawItem['tipoValorFijo'] ?? ''))), ['cantidad', 'valor'], true)
              ? strtolower(trim((string) $rawItem['tipoValorFijo']))
              : null,
            'rolesPermitidos' => self::normalizeStringList($rawItem['rolesPermitidos'] ?? []),
            'cargosPermitidos' => self::normalizeStringList($rawItem['cargosPermitidos'] ?? []),
            'idsCargoPermitidos' => self::normalizeStringList($rawItem['idsCargoPermitidos'] ?? []),
          ];
        }
      }
    }

    if (!empty($savedMap)) {
      $merged = [];
      foreach ($items as $item) {
        $tipoNorm = self::normalizeTipoKey($item['tipo'] ?? '');
        if ($tipoNorm !== '' && isset($savedMap[$tipoNorm])) {
          $saved = $savedMap[$tipoNorm];
          $next = $item;
          $next['showInEmpresa'] = $saved['showInEmpresa'];
          $next['showInFuncionario'] = $saved['showInFuncionario'];
          if ($saved['tipoValorFijo'] !== null) {
            $next['tipoValorFijo'] = $saved['tipoValorFijo'];
          }
          $next['rolesPermitidos'] = $saved['rolesPermitidos'];
          $next['cargosPermitidos'] = $saved['cargosPermitidos'];
          $next['idsCargoPermitidos'] = $saved['idsCargoPermitidos'];
          $merged[] = $next;
          unset($savedMap[$tipoNorm]);
          continue;
        }
        $merged[] = $item;
      }
      foreach ($savedMap as $saved) {
        $extra = [
          'tipo' => $saved['tipo'],
          'showInEmpresa' => $saved['showInEmpresa'],
          'showInFuncionario' => $saved['showInFuncionario'],
          'rolesPermitidos' => $saved['rolesPermitidos'],
          'cargosPermitidos' => $saved['cargosPermitidos'],
          'idsCargoPermitidos' => $saved['idsCargoPermitidos'],
        ];
        if ($saved['tipoValorFijo'] !== null) {
          $extra['tipoValorFijo'] = $saved['tipoValorFijo'];
        }
        $merged[] = $extra;
      }
      $items = $merged;
    }

    foreach ($items as &$item) {
      $tipoNorm = self::normalizeTipoKey($item['tipo'] ?? '');
      if ($tipoNorm === 'avisos retoques') {
        $item['idsCargoPermitidos'] = ['6'];
      }
      if (strpos($tipoNorm, 'numero de llamadas recibidas en ') === 0) {
        $item['tipoValorFijo'] = 'cantidad';
        $item['idsCargoPermitidos'] = ['1', '6'];
      }
      if ($tipoNorm === 'revisiones de servicios publicos') {
        $item['tipoValorFijo'] = 'cantidad';
        $item['idsCargoPermitidos'] = ['7'];
      }
      if (
        $tipoNorm === 'revisiones de servicios publicos antes de la entrega' ||
        $tipoNorm === 'revisiones de servicios publicos activos'
      ) {
        $item['tipoValorFijo'] = 'cantidad';
        $item['idsCargoPermitidos'] = ['7'];
      }
      if ($tipoNorm === 'revisiones preventivas') {
        $item['tipoValorFijo'] = 'cantidad';
        $item['idsCargoPermitidos'] = ['7'];
      }
    }
    unset($item);

    usort($items, function ($a, $b) {
      return strcasecmp((string) ($a['tipo'] ?? ''), (string) ($b['tipo'] ?? ''));
    });

    return $items;
  }

  public static function visibilidadTipos()
  {
    json([
      'success' => true,
      'items' => self::visibilidadTiposData(db()),
      'origen' => 'db_or_hardcode',
    ]);
  }

  /**
   * POST ejecucion/tipos-config/save
   */
  public static function saveConfigTipos()
  {
    $db = db();
    self::ensureCompConfigTable($db);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw ?: '', true);
    if (!is_array($body)) {
      $body = [];
    }
    $items = [];
    if (isset($body['items']) && is_array($body['items'])) {
      $items = $body['items'];
    } elseif (is_array($body)) {
      $isList = true;
      $expectedKey = 0;
      foreach ($body as $key => $_unused) {
        if ((int) $key !== $expectedKey) {
          $isList = false;
          break;
        }
        $expectedKey++;
      }
      if ($isList) {
        $items = $body;
      }
    }

    $sanitized = [];
    foreach ($items as $row) {
      if (!is_array($row)) {
        continue;
      }
      $tipo = self::canonicalTipoName($row['tipo'] ?? ($row['label'] ?? ''));
      if ($tipo === '') {
        continue;
      }
      $item = [
        'tipo' => $tipo,
        'showInEmpresa' => self::parseBool($row['showInEmpresa'] ?? true, true),
        'showInFuncionario' => self::parseBool($row['showInFuncionario'] ?? true, true),
        'rolesPermitidos' => self::normalizeStringList($row['rolesPermitidos'] ?? []),
        'cargosPermitidos' => self::normalizeStringList($row['cargosPermitidos'] ?? []),
        'idsCargoPermitidos' => self::normalizeStringList($row['idsCargoPermitidos'] ?? []),
      ];
      $tipoValorFijo = strtolower(trim((string) ($row['tipoValorFijo'] ?? '')));
      if (in_array($tipoValorFijo, ['cantidad', 'valor'], true)) {
        $item['tipoValorFijo'] = $tipoValorFijo;
      }
      $sanitized[] = $item;
    }

    $payload = [
      'items' => array_values($sanitized),
      'saved_at' => date('c'),
    ];
    $table = self::tableCompConfig();
    $safePerfil = $db->real_escape_string('__visibilidad_tipos');
    $safeVars = $db->real_escape_string(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sql = "INSERT INTO `{$table}` (`perfil`, `variables`, `updated_at`)
            VALUES ('{$safePerfil}', '{$safeVars}', NOW())
            ON DUPLICATE KEY UPDATE
              `variables` = VALUES(`variables`),
              `updated_at` = NOW()";
    if (!$db->query($sql)) {
      json([
        'success' => false,
        'message' => $db->error,
      ], 500);
      return;
    }

    json([
      'success' => true,
      'items' => self::visibilidadTiposData($db),
      'origen' => 'db',
    ]);
  }


  protected static function tablePresAnual()
  {
    return DB_PREFIX . 'jet_cct_presupuestos_anuales';
  }

  protected static function tablePresDetalle()
  {
    return DB_PREFIX . 'jet_cct_presupuestos';
  }

  protected static function hasValue($value)
  {
    return !($value === null || $value === '');
  }

  protected static function getTableColumns($db, $table)
  {
    if (isset(self::$tableColumnsCache[$table])) {
      return self::$tableColumnsCache[$table];
    }

    $cols = [];
    $res = $db->query("SHOW COLUMNS FROM {$table}");
    if ($res) {
      while ($row = $res->fetch_assoc()) {
        if (!empty($row['Field'])) {
          $cols[] = $row['Field'];
        }
      }
    }

    self::$tableColumnsCache[$table] = $cols;
    return $cols;
  }

  protected static function hasColumn($db, $table, $column)
  {
    if (!self::hasValue($column)) {
      return false;
    }
    $cols = self::getTableColumns($db, $table);
    return in_array($column, $cols, true);
  }

  protected static function buildPreferredTextColumnExpr($db, $table, $alias, $candidates)
  {
    $fields = self::normalizeStringList($candidates);
    foreach ($fields as $field) {
      if (self::hasColumn($db, $table, $field)) {
        return "TRIM(COALESCE({$alias}.`{$field}`, ''))";
      }
    }
    return "''";
  }

  protected static function filterValorSourceForTable($db, $table, $source)
  {
    if (!self::hasValue($table)) {
      return $source;
    }

    if (is_array($source)) {
      $fields = [];
      foreach (self::normalizeStringList($source) as $field) {
        if (self::hasColumn($db, $table, $field)) {
          $fields[] = $field;
        }
      }
      return !empty($fields) ? $fields : null;
    }

    $field = trim((string) $source);
    if ($field === '') {
      return null;
    }

    return self::hasColumn($db, $table, $field) ? $field : null;
  }

  protected static function buildSafeValorExpr($db, $table, $source, $alias = 'p', $default = 'NULL')
  {
    $filtered = self::filterValorSourceForTable($db, $table, $source);
    if (!self::hasValorSource($filtered)) {
      return $default;
    }
    return self::buildValorExpr($filtered, $alias);
  }

  protected static function buildFirstExistingValorExpr($db, $table, $alias, $candidates, $default = 'NULL')
  {
    $fields = self::normalizeStringList($candidates);
    foreach ($fields as $field) {
      if (self::hasColumn($db, $table, $field)) {
        return self::buildValorExpr($field, $alias);
      }
    }
    return $default;
  }

  protected static function buildCategoriaFilterSql($db, $cfg, $alias = 'p')
  {
    $categoria = clean_text(param('categoria', null));
    if (!self::hasValue($categoria)) {
      return '';
    }

    $field = $cfg['categoria_field'] ?? '';
    if (!self::hasValue($field)) {
      return '';
    }

    $table = $cfg['tabla_op_full'] ?? '';
    if (!self::hasValue($table) || !self::hasColumn($db, $table, $field)) {
      return '';
    }

    $catEsc = $db->real_escape_string($categoria);
    return " AND UPPER(TRIM(COALESCE({$alias}.`{$field}`, ''))) = UPPER(TRIM('{$catEsc}'))";
  }

  protected static function buildTipoCaptacionFilterSql($db, $cfg, $alias = 'p')
  {
    $tipoPresupuesto = (string) ($cfg['tipo_presupuesto'] ?? '');
    if (strcasecmp($tipoPresupuesto, 'Captaciones') !== 0) {
      return '';
    }

    $table = $cfg['tabla_op_full'] ?? '';
    if (!self::hasValue($table) || !self::hasColumn($db, $table, 'tipo_captacion')) {
      return '';
    }

    return " AND LOWER(COALESCE({$alias}.`tipo_captacion`, '')) = 'nueva'";
  }

  protected static function buildTipoPresupuestoFilterSql($db, $cfg, $field = 'tipo_presupuesto')
  {
    $base = (string) ($cfg['tipo_presupuesto'] ?? '');
    $tipos = self::normalizeStringList($base);
    if (empty($tipos) && self::hasValue($base)) {
      $tipos = [trim($base)];
    }

    $aliases = $cfg['tipo_presupuesto_aliases'] ?? [];
    if (is_array($aliases)) {
      foreach ($aliases as $a) {
        $a = trim((string) $a);
        if ($a !== '') $tipos[] = $a;
      }
    }

    $tipos = array_values(array_unique(array_filter(array_map('trim', $tipos))));
    if (empty($tipos)) {
      return '';
    }

    $conds = [];
    foreach ($tipos as $tipo) {
      $conds[] = self::buildInsensitiveEqualsSql($field, $tipo, $db);
    }
    return ' AND (' . implode(' OR ', $conds) . ')';
  }

  protected static function normalizeTipoPresupuestoIds($cfg)
  {
    $idsRaw = $cfg['tipo_presupuesto_id'] ?? null;
    $ids = self::normalizeStringList($idsRaw);
    if (empty($ids) && self::hasValue($idsRaw)) {
      $ids = [trim((string) $idsRaw)];
    }

    $ids = array_values(array_unique(array_filter(array_map(function ($v) {
      $txt = trim((string) $v);
      return preg_match('/^[0-9]+$/', $txt) ? $txt : '';
    }, $ids))));

    return $ids;
  }

  protected static function buildTipoPresupuestoIdFilterSql($db, $cfg, $table)
  {
    $ids = self::normalizeTipoPresupuestoIds($cfg);
    if (empty($ids)) {
      return '';
    }

    $candidateFields = ['id_tipo', 'tipo_id', 'id_tipo_presupuesto'];
    $idField = '';
    foreach ($candidateFields as $field) {
      if (self::hasColumn($db, $table, $field)) {
        $idField = $field;
        break;
      }
    }
    if ($idField === '') {
      return '';
    }

    return " AND `{$idField}` IN (" . implode(',', $ids) . ")";
  }

  protected static function buildAreaFilterSql($db, $cfg, $field = 'area')
  {
    $areas = [];

    if (array_key_exists('areas_presupuesto', $cfg)) {
      $areas = self::normalizeStringList($cfg['areas_presupuesto']);
    }

    if (empty($areas) && self::hasValue($cfg['area'] ?? null)) {
      $areas = self::normalizeStringList((string) $cfg['area']);
      if (empty($areas)) {
        $areas = [trim((string) $cfg['area'])];
      }
    }

    $areas = array_values(array_unique(array_filter(array_map('trim', $areas))));
    if (empty($areas)) {
      return '';
    }

    $conds = [];
    foreach ($areas as $area) {
      $conds[] = self::buildInsensitiveEqualsSql($field, $area, $db);
    }

    return ' AND (' . implode(' OR ', $conds) . ')';
  }

  protected static function normalizeRequestedArea($area)
  {
    $value = clean_text($area);
    if (!self::hasValue($value)) {
      return '';
    }
    return trim((string) $value);
  }

  protected static function requestedAreaAliases($requestedArea)
  {
    $area = self::normalizeRequestedArea($requestedArea);
    if ($area === '') {
      return [];
    }

    $areaNorm = self::normalizeTipoKey($area);
    if (in_array($areaNorm, ['arrendamiento', 'arrendamientos', 'arriendo', 'arriendos'], true)) {
      return ['Arrendamientos', 'Arrendamiento', 'Arriendo', 'Arriendos'];
    }
    if (in_array($areaNorm, ['venta', 'ventas'], true)) {
      return ['Ventas', 'Venta'];
    }

    return [$area];
  }

  protected static function buildRequestedAreaFilterSql($db, $requestedArea, $field = 'area')
  {
    $areas = self::requestedAreaAliases($requestedArea);
    if (empty($areas)) {
      return '';
    }

    $conds = [];
    foreach ($areas as $area) {
      $conds[] = self::buildInsensitiveEqualsSql($field, $area, $db);
    }
    return ' AND (' . implode(' OR ', $conds) . ')';
  }

  protected static function buildOperacionAreaFilterSql($db, $cfg, $requestedArea, $alias = 'p')
  {
    $areas = self::requestedAreaAliases($requestedArea);
    if (empty($areas)) {
      return '';
    }

    $table = $cfg['tabla_op_full'] ?? '';
    if (!self::hasValue($table)) {
      return '';
    }

    $candidateFields = ['area', 'area_presupuesto'];
    foreach ($candidateFields as $field) {
      if (self::hasColumn($db, $table, $field)) {
        $conds = [];
        foreach ($areas as $area) {
          $conds[] = self::buildInsensitiveEqualsSql("{$alias}.`{$field}`", $area, $db);
        }
        return " AND (" . implode(' OR ', $conds) . ")";
      }
    }

    return '';
  }

  protected static function ignoreEmpleadoFilter($cfg)
  {
    return self::parseBool($cfg['ignore_empleado_filter'] ?? false, false);
  }

  protected static function buildFixedFiltersSql($db, $cfg, $alias = 'p')
  {
    $filters = $cfg['fixed_filters'] ?? null;
    if (!is_array($filters) || empty($filters)) {
      return '';
    }

    $table = $cfg['tabla_op_full'] ?? '';
    if (!self::hasValue($table)) {
      return '';
    }

    $parts = [];
    foreach ($filters as $field => $rule) {
      $fieldNorm = self::normalizeTipoKey($field);
      $isTemaAyuda = $fieldNorm === 'tema_ayuda';
      $isContratoEstado = in_array($fieldNorm, ['contrato', 'estado_contrato'], true);
      $isEstadoTicket = in_array($fieldNorm, ['estado_ticket', 'estado_tickets', 'estado ticket', 'estado tickets'], true);
      if ($isTemaAyuda) {
        // En llamadas, el origen puede variar (tema_ayuda/motivo/uso/canal).
        $col = self::buildPreferredTextColumnExpr(
          $db,
          $table,
          $alias,
          ['tema_ayuda', 'motivo', 'uso', 'canal', 'tipo_llamada', 'tipo']
        );
        if ($col === "''") {
          continue;
        }
      } elseif ($isContratoEstado) {
        $col = self::buildPreferredTextColumnExpr(
          $db,
          $table,
          $alias,
          ['contrato', 'estado_contrato', 'estado_del_contrato']
        );
        if ($col === "''") {
          continue;
        }
      } elseif ($isEstadoTicket) {
        $col = self::buildPreferredTextColumnExpr(
          $db,
          $table,
          $alias,
          ['estado_tickets', 'estado_ticket', 'estado', 'status', 'cct_status']
        );
        if ($col === "''") {
          continue;
        }
      } else {
        if (!self::hasColumn($db, $table, $field)) {
          continue;
        }
        $col = "COALESCE({$alias}.`{$field}`, '')";
      }

      // Regla con operador explicito
      if (is_array($rule) && isset($rule['op'])) {
        $op = strtolower(trim((string) $rule['op']));
        $val = (string) ($rule['value'] ?? '');
        if ($val === '') {
          continue;
        }
        if ($op === 'like') {
          if ($isTemaAyuda) {
            $temaSql = self::buildTemaAyudaLikeSql($db, $col, [$val]);
            if ($temaSql !== '') {
              $parts[] = $temaSql;
            }
            continue;
          }
          $vEsc = $db->real_escape_string(strtolower($val));
          $parts[] = "LOWER({$col}) LIKE '{$vEsc}'";
          continue;
        }
        if ($op === 'eq') {
          if ($isTemaAyuda) {
            $temaSql = self::buildTemaAyudaLikeSql($db, $col, [$val]);
            if ($temaSql !== '') {
              $parts[] = $temaSql;
            }
            continue;
          }
          $vEsc = $db->real_escape_string($val);
          $parts[] = "UPPER(TRIM({$col})) = UPPER(TRIM('{$vEsc}'))";
          continue;
        }
        if (in_array($op, ['neq', 'ne', 'not_eq', '<>'], true)) {
          if ($isTemaAyuda) {
            $temaSql = self::buildTemaAyudaLikeSql($db, $col, [$val]);
            if ($temaSql !== '') {
              $parts[] = "NOT ({$temaSql})";
            }
            continue;
          }
          $vEsc = $db->real_escape_string($val);
          $parts[] = "UPPER(TRIM({$col})) <> UPPER(TRIM('{$vEsc}'))";
          continue;
        }
      }

      // Regla array simple: IN case-insensitive
      if (is_array($rule)) {
        $vals = [];
        foreach ($rule as $v) {
          if (!self::hasValue($v)) continue;
          $vals[] = trim((string) $v);
        }
        if (empty($vals)) {
          continue;
        }

        if ($isTemaAyuda) {
          $temaSql = self::buildTemaAyudaLikeSql($db, $col, $vals);
          if ($temaSql !== '') {
            $parts[] = $temaSql;
          }
          continue;
        }

        $valsEscaped = array_map(function ($vRaw) use ($db) {
          return "'" . $db->real_escape_string($vRaw) . "'";
        }, $vals);
        $parts[] = "UPPER(TRIM({$col})) IN (" . implode(',', array_map(function ($v) {
          return "UPPER(TRIM({$v}))";
        }, $valsEscaped)) . ")";
        continue;
      }

      // Regla escalar: igualdad case-insensitive
      if (self::hasValue($rule)) {
        if ($isTemaAyuda) {
          $temaSql = self::buildTemaAyudaLikeSql($db, $col, [$rule]);
          if ($temaSql !== '') {
            $parts[] = $temaSql;
          }
          continue;
        }
        $vEsc = $db->real_escape_string((string) $rule);
        $parts[] = "UPPER(TRIM({$col})) = UPPER(TRIM('{$vEsc}'))";
      }
    }

    if (empty($parts)) {
      return '';
    }
    return ' AND ' . implode(' AND ', $parts);
  }

  protected static function temaAyudaTokens($values)
  {
    $tokens = [];
    $list = is_array($values) ? $values : [$values];
    foreach ($list as $raw) {
      $txt = trim((string) $raw);
      if ($txt === '') {
        continue;
      }
      $norm = self::normalizeTipoKey($txt);
      if ($norm === '') {
        continue;
      }

      $tokens[] = $norm;
      if (strpos($norm, 'venta') !== false || strpos($norm, 'oferta') !== false) {
        $tokens[] = 'venta';
        $tokens[] = 'oferta';
      }
      if (strpos($norm, 'arriendo') !== false || strpos($norm, 'arrend') !== false) {
        $tokens[] = 'arriendo';
      }
    }

    return array_values(array_unique(array_filter($tokens)));
  }

  protected static function buildTemaAyudaLikeSql($db, $col, $values)
  {
    $tokens = self::temaAyudaTokens($values);
    if (empty($tokens)) {
      return '';
    }

    $likes = [];
    foreach ($tokens as $token) {
      $esc = $db->real_escape_string($token);
      $likes[] = "LOWER({$col}) LIKE '%{$esc}%'";
    }
    if (empty($likes)) {
      return '';
    }

    return '(' . implode(' OR ', $likes) . ')';
  }

  protected static function buildExtraWhereSql($cfg)
  {
    $raw = '';
    if (self::hasValue($cfg['extra_where_sql'] ?? null)) {
      $raw = (string) $cfg['extra_where_sql'];
    } elseif (self::hasValue($cfg['query_where'] ?? null)) {
      $raw = (string) $cfg['query_where'];
    }

    $sanitized = self::sanitizeExtraWhere($raw);
    if ($sanitized === '') {
      return '';
    }

    return " AND ({$sanitized})";
  }

  protected static function buildEmpleadoFilterSql($db, $cfg, $idEmpleado, $alias = 'p')
  {
    if (self::ignoreEmpleadoFilter($cfg)) {
      return '';
    }

    if (!self::hasValue($idEmpleado)) {
      return '';
    }

    $table = $cfg['tabla_op_full'] ?? '';
    if (!self::hasValue($table)) {
      return '';
    }

    $requiredCargos = self::normalizeStringList($cfg['id_filter_required_cargos'] ?? []);
    if (!empty($requiredCargos)) {
      $funcRow = self::resolveFuncionarioByAnyId($db, (string) $idEmpleado);
      $cargoId = trim((string) ($funcRow['id_cargo'] ?? ''));
      if ($cargoId === '' || !in_array($cargoId, $requiredCargos, true)) {
        return '';
      }
    }

    $idValues = self::resolveEmpleadoFilterValues($db, (string) $idEmpleado);
    if (empty($idValues)) {
      return '';
    }

    $candidateFields = [];

    $preferredFields = self::normalizeStringList($cfg['id_filter_fields'] ?? []);
    foreach ($preferredFields as $field) {
      if (self::hasColumn($db, $table, $field)) {
        $candidateFields[] = $field;
      }
    }

    // Si el tipo define id_filter_fields, respetar SOLO esos campos.
    // Evita duplicidades por coincidencias indirectas (ej: cct_author_id).
    $hasPreferred = !empty($candidateFields);
    if (!$hasPreferred) {
      $idField = trim((string) ($cfg['id_field'] ?? ''));
      if (self::hasValue($idField) && self::hasColumn($db, $table, $idField)) {
        $candidateFields[] = $idField;
      }

      foreach (['id_empleado', 'id_creador', 'cct_author_id'] as $field) {
        if (self::hasColumn($db, $table, $field)) {
          $candidateFields[] = $field;
        }
      }
    }

    $candidateFields = array_values(array_unique(array_filter($candidateFields)));
    if (empty($candidateFields)) {
      return '';
    }

    // Cuando el filtro es por coordinador (o si se fuerza explÃ­citamente por config),
    // usar solo el id canÃ³nico para evitar cruces por IDs alternos.
    $forceCanonicalEmpleado = self::parseBool($cfg['force_canonical_id_filter'] ?? false, false);
    if (
      count($candidateFields) === 1 &&
      (
        $candidateFields[0] === 'id_coordinador' ||
        (($candidateFields[0] === 'id_empleado' || $candidateFields[0] === 'id_funcionario') && $forceCanonicalEmpleado)
      )
    ) {
      $row = self::resolveFuncionarioByAnyId($db, (string) $idEmpleado);
      $primaryId = trim((string) ($row['id_empleado'] ?? $idEmpleado));
      if ($primaryId === '') {
        return '';
      }
      $idValues = [$primaryId];
    }

    $parts = [];
    foreach ($candidateFields as $field) {
      foreach ($idValues as $idValue) {
        $parts[] = self::buildInsensitiveEqualsSql("{$alias}.`{$field}`", $idValue, $db);
      }
    }

    return ' AND (' . implode(' OR ', $parts) . ')';
  }

  protected static function resolveEmpleadoFilterValues($db, $idEmpleado)
  {
    $raw = trim((string) $idEmpleado);
    if ($raw === '') {
      return [];
    }

    $values = [$raw];
    $row = self::resolveFuncionarioByAnyId($db, $raw);
    if (is_array($row)) {
      foreach (['id_empleado', '_ID', 'id_usuario', 'user_id', 'wp_user_id'] as $col) {
        if (!array_key_exists($col, $row)) {
          continue;
        }
        $val = trim((string) $row[$col]);
        if ($val !== '') {
          $values[] = $val;
        }
      }
    }

    return array_values(array_unique(array_filter($values)));
  }

  protected static function resolveFuncionarioByAnyId($db, $idEmpleado)
  {
    $raw = trim((string) $idEmpleado);
    if ($raw === '') {
      return null;
    }

    $table = DB_PREFIX . 'jet_cct_funcionarios';
    if (!self::tableExists($db, $table)) {
      return null;
    }

    $selectCols = [];
    foreach ([
      'id_empleado',
      '_ID',
      'id_usuario',
      'user_id',
      'wp_user_id',
      'id_cargo',
      'gestion',
      'cargo',
      'nombre_cargo',
    ] as $col) {
      if (self::hasColumn($db, $table, $col)) {
        $selectCols[] = $col;
      }
    }
    if (empty($selectCols)) {
      foreach (['id_empleado', '_ID'] as $fallbackCol) {
        if (self::hasColumn($db, $table, $fallbackCol)) {
          $selectCols[] = $fallbackCol;
        }
      }
      if (empty($selectCols)) {
        return null;
      }
    }

    $selectSql = implode(', ', array_map(function ($c) {
      return "`{$c}`";
    }, $selectCols));

    // Priorizar coincidencia por id_empleado para evitar ambigÃ¼edad cuando
    // existe un _ID igual al id_empleado de otro funcionario.
    foreach (['id_empleado', '_ID'] as $lookupCol) {
      if (!self::hasColumn($db, $table, $lookupCol)) {
        continue;
      }
      $whereSql = self::buildInsensitiveEqualsSql("`{$lookupCol}`", $raw, $db);
      $sql = "SELECT {$selectSql} FROM {$table} WHERE {$whereSql} LIMIT 1";
      $res = $db->query($sql);
      if (!$res) {
        continue;
      }
      $row = $res->fetch_assoc();
      if (is_array($row)) {
        return $row;
      }
    }

    return null;
  }

  protected static function buildDateExprSql($cfg, $alias = 'p')
  {
    $rawExpr = trim((string) ($cfg['date_expr'] ?? ''));
    if ($rawExpr !== '') {
      return $rawExpr;
    }
    $dateCol = (string) ($cfg['date_col'] ?? '');
    if (!self::hasValue($dateCol)) {
      return 'NULL';
    }
    $col = "{$alias}.`{$dateCol}`";
    return "CASE
      WHEN {$col} REGEXP '^[0-9]+$' AND CAST({$col} AS UNSIGNED) > 0
        THEN FROM_UNIXTIME(CAST({$col} AS UNSIGNED))
      ELSE NULLIF({$col}, '0000-00-00 00:00:00')
    END";
  }

  protected static function buildLegacyTipoPresupuestoAliases($baseTipo, $tipoValor)
  {
    $base = trim((string) $baseTipo);
    if ($base === '') {
      return [];
    }

    $list = [];
    if ($tipoValor === 'valor') {
      $list = [
        "{$base} (VALOR)",
        "{$base} (Valor)",
        "{$base} Valor",
      ];
    } elseif ($tipoValor === 'cantidad') {
      $list = [
        $base,
        "{$base} (CANTIDAD)",
        "{$base} (Cantidad)",
        "{$base} Cantidad",
      ];
    }

    return array_values(array_unique(array_filter(array_map('trim', $list))));
  }

  protected static function withLegacyTipoPresupuesto($cfg, $tipoValor)
  {
    $base = (string) ($cfg['tipo_presupuesto'] ?? '');
    $aliases = self::normalizeStringList($cfg['tipo_presupuesto_aliases'] ?? []);
    $legacy = self::buildLegacyTipoPresupuestoAliases($base, $tipoValor);

    $cfg['tipo_presupuesto_aliases'] = array_values(
      array_unique(array_filter(array_merge($aliases, $legacy)))
    );

    return $cfg;
  }

  protected static function withTipoValorPresupuesto($cfg, $tipoValor)
  {
    if (!empty($cfg['_tipo_valor_presupuesto_aplicado'])) {
      return $cfg;
    }

    $tipoValor = self::normalizeTipoValor($tipoValor);
    if ($tipoValor === '') {
      return $cfg;
    }

    $baseKey = $tipoValor === 'valor'
      ? 'tipo_presupuesto_valor'
      : 'tipo_presupuesto_cantidad';
    $aliasKey = $tipoValor === 'valor'
      ? 'tipo_presupuesto_aliases_valor'
      : 'tipo_presupuesto_aliases_cantidad';

    if (self::hasValue($cfg[$baseKey] ?? null)) {
      $cfg['tipo_presupuesto'] = trim((string) $cfg[$baseKey]);
    }

    if (array_key_exists($aliasKey, $cfg)) {
      $cfg['tipo_presupuesto_aliases'] = self::normalizeStringList($cfg[$aliasKey]);
    }

    $cfg['_tipo_valor_presupuesto_aplicado'] = true;
    return $cfg;
  }

  protected static function buildMetaNumericExpr($field)
  {
    $col = "`{$field}`";
    return "CAST(REPLACE(COALESCE(NULLIF(CAST({$col} AS CHAR), ''), '0'), ',', '.') AS DECIMAL(18,2))";
  }

  protected static function buildMetaValueExpr($db, $table, $cfg, $tipoValor)
  {
    $tipoValor = self::normalizeTipoValor($tipoValor);
    $defaultField = $tipoValor === 'valor' ? 'amount' : 'cantidad';
    $fieldKey = $tipoValor === 'valor' ? 'meta_field_valor' : 'meta_field_cantidad';
    $candidatesKey = $tipoValor === 'valor'
      ? 'meta_field_valor_candidates'
      : 'meta_field_cantidad_candidates';

    $candidates = self::normalizeStringList($cfg[$candidatesKey] ?? []);
    if (empty($candidates) && self::hasValue($cfg[$fieldKey] ?? null)) {
      $candidates = [trim((string) $cfg[$fieldKey])];
    }
    if (empty($candidates)) {
      $candidates = [$defaultField];
    }

    $parts = [];
    foreach ($candidates as $field) {
      if (!self::hasColumn($db, $table, $field)) {
        continue;
      }
      $parts[] = self::buildMetaNumericExpr($field);
    }

    if (empty($parts)) {
      return self::buildMetaNumericExpr($defaultField);
    }

    if ($tipoValor !== 'valor' || count($parts) === 1) {
      return $parts[0];
    }

    $fallbackParts = [];
    foreach ($parts as $idx => $expr) {
      $fallbackParts[] = $idx === count($parts) - 1
        ? $expr
        : "NULLIF({$expr}, 0)";
    }

    return 'COALESCE(' . implode(', ', $fallbackParts) . ', 0)';
  }

  protected static function queryMetaByMonth($db, $table, $year, $cfg, $tipoValor, $idEmpleado, $applyAreaFilter = true, $applyEmpleadoFilter = false, &$debugSqls = null, $applyTipoValorFilter = true, $requestedArea = null)
  {
    $cfg = self::withTipoValorPresupuesto($cfg, $tipoValor);
    $metaExpr = self::buildMetaValueExpr($db, $table, $cfg, $tipoValor);

    $tipoValorSql = '';
    if ($applyTipoValorFilter && $tipoValor !== '') {
      $tipoValorSql = " AND tipo_valor = '" . $db->real_escape_string($tipoValor) . "'";
    }

    $areaSql = '';
    if ($applyAreaFilter) {
      $areaSql = self::buildAreaFilterSql($db, $cfg, 'area');
    }
    $requestedAreaSql = self::buildRequestedAreaFilterSql($db, $requestedArea, 'area');

    $empleadoSql = '';
    if ($applyEmpleadoFilter && self::hasValue($idEmpleado)) {
      $empleadoSql = " AND " . self::buildInsensitiveEqualsSql('id_empleado', $idEmpleado, $db);
    }
    $tipoPresIds = self::normalizeTipoPresupuestoIds($cfg);
    $tipoPresIdSql = self::buildTipoPresupuestoIdFilterSql($db, $cfg, $table);
    $tipoPresSql = !empty($tipoPresIds)
      // Modo estricto: si se define tipo_presupuesto_id, no usar fallback por nombre.
      ? ($tipoPresIdSql !== '' ? $tipoPresIdSql : ' AND 1=0')
      : self::buildTipoPresupuestoFilterSql($db, $cfg, 'tipo_presupuesto');

    $sql = "
            SELECT month, SUM({$metaExpr}) AS meta
            FROM {$table}
            WHERE year = {$year}
              {$areaSql}
              {$requestedAreaSql}
              {$tipoPresSql}
              {$tipoValorSql}
              {$empleadoSql}
            GROUP BY month
            ORDER BY month ASC
        ";

    if (is_array($debugSqls)) {
      $debugSqls[] = [
        'table' => $table,
        'sql' => $sql,
        'apply_area_filter' => (bool) $applyAreaFilter,
        'apply_empleado_filter' => (bool) $applyEmpleadoFilter,
        'apply_tipo_valor_filter' => (bool) $applyTipoValorFilter,
        'tipo_valor' => $tipoValor,
        'id_empleado' => $idEmpleado,
        'requested_area' => self::normalizeRequestedArea($requestedArea),
        'meta_expr' => $metaExpr,
      ];
    }

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error"  => true,
        "detail" => $db->error,
        "query"  => $sql,
      ], 500);
    }

    $meta = [];
    while ($row = $res->fetch_assoc()) {
      $meta[(int) $row['month']] = (float) $row['meta'];
    }

    return $meta;
  }

  protected static function queryMetaByMonthWithLegacyFallback($db, $table, $year, $cfg, $tipoValor, $idEmpleado, $applyAreaFilter = true, $applyEmpleadoFilter = false, &$debugSqls = null, $requestedArea = null)
  {
    $meta = self::queryMetaByMonth(
      $db,
      $table,
      $year,
      $cfg,
      $tipoValor,
      $idEmpleado,
      $applyAreaFilter,
      $applyEmpleadoFilter,
      $debugSqls,
      true,
      $requestedArea
    );

    // Compatibilidad legacy:
    // si no hay tipo_valor guardado, intentar con aliases tipo "(CANTIDAD)/(VALOR)".
    if (!empty($meta) || $tipoValor === '') {
      return $meta;
    }

    $legacyCfg = self::withLegacyTipoPresupuesto(
      self::withTipoValorPresupuesto($cfg, $tipoValor),
      $tipoValor
    );
    return self::queryMetaByMonth(
      $db,
      $table,
      $year,
      $legacyCfg,
      $tipoValor,
      $idEmpleado,
      $applyAreaFilter,
      $applyEmpleadoFilter,
      $debugSqls,
      false,
      $requestedArea
    );
  }

  protected static function fetchMetaByMonth($db, $year, $cfg, $tipoValor, $idEmpleado, &$debugSqls = null, $requestedArea = null)
  {
    $applyEmpleado = self::hasValue($idEmpleado) && !self::ignoreEmpleadoFilter($cfg);

    // Caso filtrado por funcionario: usar presupuesto detallado (tabla mensual con id_empleado).
    if ($applyEmpleado) {
      // Priorizar filtro por ÃƒÂ¡rea para evitar mezclar presupuestos de otras ÃƒÂ¡reas.
      $meta = self::queryMetaByMonthWithLegacyFallback(
        $db,
        self::tablePresDetalle(),
        $year,
        $cfg,
        $tipoValor,
        $idEmpleado,
        true,
        true,
        $debugSqls,
        $requestedArea
      );

      // Fallback defensivo para configuraciones legacy de "Consolidado empresa"
      // donde el detalle no trae el ÃƒÂ¡rea consolidada.
      if (
        empty($meta) &&
        strcasecmp((string) ($cfg['area'] ?? ''), 'Consolidado empresa') === 0
      ) {
        $meta = self::queryMetaByMonthWithLegacyFallback(
          $db,
          self::tablePresDetalle(),
          $year,
          $cfg,
          $tipoValor,
          $idEmpleado,
          false,
          true,
          $debugSqls,
          $requestedArea
        );
      }

      return $meta;
    }

    // Caso general: primero usar tabla anual consolidada.
    $meta = self::queryMetaByMonthWithLegacyFallback(
      $db,
      self::tablePresAnual(),
      $year,
      $cfg,
      $tipoValor,
      null,
      true,
      false,
      $debugSqls,
      $requestedArea
    );

    // Fallback no destructivo: si no hay resumen anual, calcular desde detalle.
    if (empty($meta)) {
      $applyArea = strcasecmp((string) ($cfg['area'] ?? ''), 'Consolidado empresa') !== 0;
      $meta = self::queryMetaByMonthWithLegacyFallback(
        $db,
        self::tablePresDetalle(),
        $year,
        $cfg,
        $tipoValor,
        null,
        $applyArea,
        false,
        $debugSqls,
        $requestedArea
      );
    }

    return $meta;
  }

  protected static function getTipoConfig($tipo)
  {
    $db = db();
    $status = 400;
    $error = '';
    $cfg = self::resolveTipoConfigSafe($db, $tipo, $error, $status);
    if (!is_array($cfg)) {
      json([
        "error"   => true,
        "message" => $error !== '' ? $error : "Tipo no configurado en Ejecucion.php",
        "tipo"    => $tipo,
      ], $status > 0 ? $status : 400);
    }
    return $cfg;
  }

  protected static function finalizeTipoConfig($db, $cfg, &$error = '')
  {
    $tablaOp = trim((string) ($cfg['tabla_op'] ?? ''));
    if ($tablaOp === '') {
      $error = "Tipo sin tabla_op configurada";
      return null;
    }

    $tablaCandidates = array_values(array_unique(array_filter(array_merge(
      [$tablaOp],
      self::normalizeStringList($cfg['tabla_op_alternas'] ?? [])
    ))));
    $tablaOpResolved = $tablaOp;
    foreach ($tablaCandidates as $candidate) {
      $candidate = trim((string) $candidate);
      if ($candidate === '') {
        continue;
      }
      if (self::tableExists($db, DB_PREFIX . $candidate)) {
        $tablaOpResolved = $candidate;
        break;
      }
    }

    $cfg['tabla_op'] = $tablaOpResolved;
    $cfg['tabla_op_full'] = DB_PREFIX . $tablaOpResolved;

    $idField = trim((string) ($cfg['id_field'] ?? ''));
    if ($idField === '') {
      $error = "Tipo sin id_field configurado";
      return null;
    }

    $idFieldCandidates = array_values(array_unique(array_filter(array_merge(
      [$idField],
      self::normalizeStringList($cfg['id_field_alternas'] ?? [])
    ))));
    foreach ($idFieldCandidates as $candidateField) {
      $candidateField = trim((string) $candidateField);
      if ($candidateField === '') {
        continue;
      }
      if (self::hasColumn($db, $cfg['tabla_op_full'], $candidateField)) {
        $cfg['id_field'] = $candidateField;
        break;
      }
    }

    $rawDateExpr = trim((string) ($cfg['date_expr'] ?? ''));
    if ($rawDateExpr === '') {
      $dateCol = trim((string) ($cfg['date_col'] ?? ''));
      $dateCandidates = array_values(array_unique(array_filter(array_merge(
        [$dateCol],
        self::normalizeStringList($cfg['date_col_alternas'] ?? [])
      ))));
      foreach ($dateCandidates as $candidateField) {
        $candidateField = trim((string) $candidateField);
        if ($candidateField === '') {
          continue;
        }
        if (self::hasColumn($db, $cfg['tabla_op_full'], $candidateField)) {
          $cfg['date_col'] = $candidateField;
          break;
        }
      }
    }

    return $cfg;
  }

  protected static function isVentasScopeForNumeroNegocios($db, $idEmpleado, $requestedArea = '')
  {
    $areaNorm = self::normalizeTipoKey(self::normalizeRequestedArea($requestedArea));
    if (in_array($areaNorm, ['venta', 'ventas'], true)) {
      return true;
    }
    if (in_array($areaNorm, ['arrendamiento', 'arrendamientos', 'arriendo', 'arriendos'], true)) {
      return false;
    }

    if (!self::hasValue($idEmpleado)) {
      return false;
    }

    $funcRow = self::resolveFuncionarioByAnyId($db, (string) $idEmpleado);
    if (!is_array($funcRow)) {
      return false;
    }

    $cargoId = trim((string) ($funcRow['id_cargo'] ?? ''));
    if ($cargoId === '10') {
      return true;
    }
    if ($cargoId === '9') {
      return false;
    }

    foreach (['nombre_cargo', 'cargo'] as $field) {
      $valueNorm = self::normalizeTipoKey($funcRow[$field] ?? '');
      if (
        $valueNorm !== '' &&
        strpos($valueNorm, 'venta') !== false &&
        strpos($valueNorm, 'arriendo') === false
      ) {
        return true;
      }
    }

    return false;
  }

  protected static function applyScopedTipoConfig($db, $cfg, $tipo, $idEmpleado = null, $requestedArea = '', $tipoValor = '')
  {
    $tipoBase = self::canonicalTipoName($tipo);
    if ($tipoBase === '') {
      $tipoBase = (string) ($cfg['tipo'] ?? ($cfg['tipo_presupuesto'] ?? ''));
    }
    $tipoNorm = self::normalizeTipoKey($tipoBase);
    if ($tipoNorm !== 'numero de negocios') {
      return $cfg;
    }

    if (!self::isVentasScopeForNumeroNegocios($db, $idEmpleado, $requestedArea)) {
      return $cfg;
    }

    $cfg['area'] = 'Ventas';
    $cfg['areas_presupuesto'] = ['Ventas', 'Venta'];
    $cfg['tipo_presupuesto'] = 'Numero de negocios';
    $cfg['tipo_presupuesto_aliases'] = [];
    $cfg['tipo_presupuesto_aliases_cantidad'] = [
      'Numero de negocios colocados',
      'Numero de negocios (ventas)',
    ];
    $cfg['tipo_presupuesto_valor'] = 'Valores de negocios';
    $cfg['tipo_presupuesto_aliases_valor'] = [
      'Numero de negocios',
      'Valor de negocios',
      'Valore de negocios',
    ];
    $cfg['tabla_op'] = 'jet_cct_inmuebles_vendido';
    $cfg['tabla_op_alternas'] = [
      'jet_cct_inmuebles_vendidos',
      'jet_cct_inmuebles',
    ];
    $cfg['date_col'] = 'fecha_venta';
    $cfg['date_col_alternas'] = [
      'fecha_vendido',
      'fecha_vendida',
      'fecha_cierre',
      'fecha_negocio',
      'fecha_escritura',
      'fecha_promesa',
      'fecha',
      'fecha_actualizacion_venta',
      'cct_modified',
      'fecha_actualizacion',
      'fecha_publicacion',
      'cct_created',
    ];
    $cfg['id_field'] = 'id_funcionario';
    $cfg['id_field_alternas'] = [
      'id_funcionario',
      'id_empleado',
      'id_asesor',
      'cct_author_id',
    ];
    $cfg['id_filter_fields'] = [
      'id_funcionario',
      'id_empleado',
      'id_asesor',
    ];
    $cfg['force_canonical_id_filter'] = true;
    $cfg['categoria_field'] = 'tipo_negocio';
    $cfg['sucursal_field'] = null;
    $cfg['valor_field'] = 'precio_venta';
    $cfg['valor_field_alternas'] = [
      'valor_venta',
      'precio',
      'valor',
    ];
    unset($cfg['valor_sum_fields']);

    $fixed = is_array($cfg['fixed_filters'] ?? null) ? $cfg['fixed_filters'] : [];
    $fixed['tipo_negocio'] = [
      'Venta',
      'Ventas',
      'Arriendo/Venta',
      'Arriendo - Venta',
      'Arriendo y Venta',
    ];
    $fixed['estado'] = ['Vendido', 'Vendida'];
    $cfg['fixed_filters'] = $fixed;
    $cfg['meta_field_valor_candidates'] = ['amount', 'cantidad'];
    $cfg['_scoped_source'] = 'ventas_inmuebles_vendidos';

    $error = '';
    $resolved = self::finalizeTipoConfig($db, $cfg, $error);
    return is_array($resolved) ? $resolved : $cfg;
  }

  protected static function resolveTipoConfigSafe($db, $tipo, &$error = '', &$status = 400)
  {
    $error = '';
    $status = 400;
    $map = self::resolvedTiposMap($db);
    $tipoRaw = trim((string) $tipo);
    $resolvedTipo = null;

    if ($tipoRaw !== '' && isset($map[$tipoRaw])) {
      $resolvedTipo = $tipoRaw;
    }

    if ($resolvedTipo === null && $tipoRaw !== '') {
      $canonicalTipo = self::canonicalTipoName($tipoRaw);
      if ($canonicalTipo !== '' && isset($map[$canonicalTipo])) {
        $resolvedTipo = $canonicalTipo;
      }
    }

    if ($resolvedTipo === null && $tipoRaw !== '') {
      $lookupKey = self::normalizeTipoKey($tipoRaw);
      foreach ($map as $candidateTipo => $candidateCfg) {
        $candidateKeys = [self::normalizeTipoKey($candidateTipo)];

        if (self::hasValue($candidateCfg['tipo_presupuesto'] ?? null)) {
          $candidateKeys[] = self::normalizeTipoKey((string) $candidateCfg['tipo_presupuesto']);
        }

        $aliases = self::normalizeStringList($candidateCfg['tipo_presupuesto_aliases'] ?? []);
        foreach ($aliases as $alias) {
          $candidateKeys[] = self::normalizeTipoKey($alias);
        }

        $candidateKeys = array_values(array_unique(array_filter($candidateKeys)));
        if (in_array($lookupKey, $candidateKeys, true)) {
          $resolvedTipo = $candidateTipo;
          break;
        }
      }
    }

    if ($resolvedTipo === null) {
      $error = "Tipo no configurado en Ejecucion.php";
      return null;
    }

    $cfg = $map[$resolvedTipo];

    if (array_key_exists('enabled', $cfg) && !self::parseBool($cfg['enabled'], true)) {
      $error = "Tipo deshabilitado en configuraciÃ³n global";
      return null;
    }

    return self::finalizeTipoConfig($db, $cfg, $error);
  }

  protected static function normalizeTipoValor($value)
  {
    $value = strtolower(trim((string) $value));
    if ($value === 'valor') {
      return 'valor';
    }
    if ($value === 'cantidad') {
      return 'cantidad';
    }
    return '';
  }

  protected static function resolveTipoValorForConfig($cfg, $tipoValor)
  {
    $resolved = self::normalizeTipoValor($tipoValor);
    $fixed = self::normalizeTipoValor($cfg['tipo_valor_fijo'] ?? '');
    if ($fixed !== '') {
      return $fixed;
    }
    return $resolved;
  }

  protected static function debugSqlEnabled()
  {
    $raw = strtolower(trim((string) param('debug_sql', '')));
    return in_array($raw, ['1', 'true', 'si', 'yes', 'on'], true);
  }

  protected static function withDebugPayload(array $payload, array $debug)
  {
    if (!self::debugSqlEnabled()) {
      return $payload;
    }
    $payload['_debug'] = $debug;
    return $payload;
  }

  protected static function buildValorExpr($field, $alias = 'p')
  {
    // Permite un solo campo o una lista para sumar (ej. canon + administraciÃƒÂ³n)
    $buildSingle = function ($f) use ($alias) {
      $col = $alias ? "{$alias}.`{$f}`" : "`{$f}`";
      return "CAST(REPLACE(REPLACE(COALESCE({$col}, '0'), '.', ''), ',', '.') AS DECIMAL(18,2))";
    };

    if (is_array($field)) {
      $parts = [];
      foreach ($field as $f) {
        if (!$f) continue;
        $parts[] = $buildSingle($f);
      }
      if (empty($parts)) {
        return '0';
      }
      return '(' . implode(' + ', $parts) . ')';
    }

    return $buildSingle($field);
  }

  protected static function hasValorSource($value)
  {
    if (is_array($value)) {
      foreach ($value as $item) {
        if (self::hasValue($item)) {
          return true;
        }
      }
      return false;
    }
    return self::hasValue($value);
  }

  protected static function getValorSourceForTipo($cfg, $tipo = '')
  {
    $db = db();
    $table = (string) ($cfg['tabla_op_full'] ?? '');

    $valorSumFields = self::normalizeStringList($cfg['valor_sum_fields'] ?? []);
    if (!empty($valorSumFields)) {
      $valorSrc = self::filterValorSourceForTable($db, $table, $valorSumFields);
      if (self::hasValorSource($valorSrc)) {
        return $valorSrc;
      }
    }

    $valorFieldCandidates = [];
    if (self::hasValue($cfg['valor_field'] ?? null)) {
      $valorFieldCandidates[] = trim((string) $cfg['valor_field']);
    }
    $valorFieldCandidates = array_merge(
      $valorFieldCandidates,
      self::normalizeStringList($cfg['valor_field_alternas'] ?? [])
    );
    if (!empty($valorFieldCandidates)) {
      $valorSrc = self::filterValorSourceForTable($db, $table, $valorFieldCandidates);
      if (is_array($valorSrc) && count($valorSrc) > 0) {
        return $valorSrc[0];
      }
      if (self::hasValorSource($valorSrc)) {
        return $valorSrc;
      }
    }

    $tipoBase = (string) ($tipo !== '' ? $tipo : ($cfg['tipo'] ?? ($cfg['tipo_presupuesto'] ?? '')));
    $tipoNorm = self::normalizeTipoKey($tipoBase);
    $fallbackSrc = null;
    if ($tipoNorm === 'numero de negocios') {
      $fallbackSrc = ['valor_canon', 'valor_administracion'];
    } elseif ($tipoNorm === 'estudios a la aseguradora') {
      $fallbackSrc = 'valor';
    } elseif ($tipoNorm === 'desocupaciones del mes en valores') {
      $fallbackSrc = ['valor_canon', 'valor_administracion'];
    }

    if (self::hasValorSource($fallbackSrc)) {
      return self::filterValorSourceForTable($db, $table, $fallbackSrc);
    }

    return null;
  }

  protected static function buildNumeroNegociosMetricSelectSql($db, $cfg, $alias = 'p')
  {
    $table = (string) ($cfg['tabla_op_full'] ?? '');
    $tasaExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      $alias,
      ['tasa_administracion'],
      'NULL'
    );
    $derechosExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      $alias,
      ['derechos_inmobiliarios'],
      'NULL'
    );
    $mesesExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      $alias,
      ['meses_contrato'],
      'NULL'
    );

    return ",
                AVG({$tasaExpr}) AS tasa_administracion_prom,
                SUM({$derechosExpr}) AS derechos_inmobiliarios_sum,
                AVG({$mesesExpr}) AS meses_contrato_prom";
  }

  protected static function buildNumeroNegociosDetalleSql(
    $db,
    $cfg,
    $dateExpr,
    $year,
    $idEmpleadoSqlReal = '',
    $requestedAreaSqlReal = '',
    $categoriaSql = '',
    $tipoCaptacionSql = '',
    $fixedSql = '',
    $extraWhereSql = ''
  ) {
    $table = (string) ($cfg['tabla_op_full'] ?? '');
    $idField = (string) ($cfg['id_field'] ?? '');
    $rowIdExpr = self::hasColumn($db, $table, '_ID') ? 'p._ID' : 'NULL';
    $idEmpleadoExpr = ($idField !== '' && self::hasColumn($db, $table, $idField))
      ? "p.`{$idField}`"
      : 'NULL';

    $arrendatarioExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['arrendatario', 'cliente', 'comprador', 'propietario', 'nombre', 'nombre_cliente']
    );
    $contratoExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['contrato', 'id_contrato', 'id_contrato_mandato_arrendamiento', 'contrato_arrendamiento']
    );
    $inmuebleSimiExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['inmueble', 'id_inmueble', 'codigo_inmueble', 'codigo', 'inmueble_simi', 'codigo_simi', 'id_simi']
    );
    $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['tipo_inmueble', 'tipo']
    );
    $destinacionExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      [
        'destinacion',
        'destinacion_publicacion',
        'destinacion_inmueble',
        'destinacion_del_inmueble',
      ]
    );
    $estratoExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['estrato', 'estrato_inmueble']
    );
    $barrioExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['barrio', 'barrio_inmueble']
    );
    $direccionExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
    );
    $medioExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['medio', 'procedencia', 'canal', 'origen']
    );
    $sucursalExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['sucursal', 'nombre_sucursal']
    );
    $estadoExpr = self::buildPreferredTextColumnExpr(
      $db,
      $table,
      'p',
      ['estado', 'estado_contrato', 'cct_status', 'status']
    );
    $canonExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      'p',
      ['valor_canon', 'precio_venta', 'valor_venta', 'precio', 'valor'],
      'NULL'
    );
    $admExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      'p',
      ['valor_administracion', 'precio_administracion', 'administracion'],
      'NULL'
    );
    $tasaExpr = self::buildFirstExistingValorExpr($db, $table, 'p', ['tasa_administracion'], 'NULL');
    $derechosExpr = self::buildFirstExistingValorExpr($db, $table, 'p', ['derechos_inmobiliarios'], 'NULL');
    $mesesExpr = self::buildFirstExistingValorExpr($db, $table, 'p', ['meses_contrato'], 'NULL');
    $precioVentaExpr = self::buildFirstExistingValorExpr(
      $db,
      $table,
      'p',
      ['precio_venta', 'valor_venta', 'precio', 'valor'],
      'NULL'
    );
    $totalValorExpr = self::buildSafeValorExpr(
      $db,
      $table,
      self::getValorSourceForTipo($cfg, 'Numero de negocios'),
      'p',
      'NULL'
    );

    return "
            SELECT
                MONTH({$dateExpr}) AS month,
                {$rowIdExpr} AS _ID,
                {$idEmpleadoExpr} AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_entrega,
                {$sucursalExpr} AS sucursal,
                {$contratoExpr} AS contrato,
                {$inmuebleSimiExpr} AS inmueble_simi,
                {$inmuebleSimiExpr} AS inmueble,
                {$arrendatarioExpr} AS arrendatario,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$destinacionExpr} AS destinacion,
                {$estratoExpr} AS estrato,
                {$barrioExpr} AS barrio,
                {$direccionExpr} AS direccion_inmueble,
                {$medioExpr} AS medio,
                {$estadoExpr} AS estado,
                {$canonExpr} AS valor_canon,
                {$admExpr} AS valor_administracion,
                {$precioVentaExpr} AS precio_venta,
                {$tasaExpr} AS tasa_administracion,
                {$derechosExpr} AS derechos_inmobiliarios,
                {$mesesExpr} AS meses_contrato,
                {$totalValorExpr} AS total_valor
            FROM {$table} p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', $idEmpleadoExpr) . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, {$dateExpr} ASC
        ";
  }

  // ============================================================
  // ================== EJECUCIÃƒâ€œN ANUAL =========================
  // ============================================================
  public static function anualTipo()
  {
    $db   = db();
    $year = (int) param("year");
    $tipo = param("tipo") ?: 'Precaptaciones';
    $tipoValor = param("tipo_valor", "");
    $idEmpleado = param("id_empleado");
    $requestedArea = self::normalizeRequestedArea(param("area", ""));

    if (!$year) {
      json(["error" => true, "message" => "Falta el aÃƒÂ±o"], 400);
    }

    $cfg = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $cfg = self::applyScopedTipoConfig($db, $cfg, $tipo, $idEmpleado, $requestedArea, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);

    // META ANUAL (fuente compatible: anual o detalle segÃƒÂºn el caso)
    $metaSqlDebug = [];
    $metaByMonth = self::fetchMetaByMonth($db, $year, $cfg, $tipoValor, $idEmpleado, $metaSqlDebug, $requestedArea);
    $meta = array_sum($metaByMonth);

    // EJECUTADO ANUAL
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }
    $idEmpleadoSqlReal = self::buildEmpleadoFilterSql($db, $cfg, $idEmpleado);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $requestedAreaSqlReal = self::buildOperacionAreaFilterSql($db, $cfg, $requestedArea);
    $sqlReal = "
            SELECT {$ejecutadoExpr} AS ejecutado
            FROM " . $cfg['tabla_op_full'] . " p
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
        ";

    $rReal = $db->query($sqlReal);
    if (!$rReal) {
      json(["error" => true, "detail" => $db->error], 500);
    }

    $ejecutado = (float) ($rReal->fetch_assoc()['ejecutado'] ?? 0);

    $cumplimiento = ($meta > 0)
      ? round(($ejecutado / $meta) * 100, 2)
      : 0;

    $payload = [
      "success"      => true,
      "year"         => $year,
      "tipo"         => $tipo,
      "meta"         => $meta,
      "ejecutado"    => $ejecutado,
      "cumplimiento" => $cumplimiento,
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
        'id_empleado' => $idEmpleado,
        'area' => $requestedArea,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'id_field' => $cfg['id_field'] ?? '',
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'meta_by_month' => $metaSqlDebug,
        'ejecutado_anual' => $sqlReal,
      ],
      'meta_by_month' => $metaByMonth,
    ]);

    json($payload);
  }

  // compatibilidad con /ejecucion/anual (por defecto Precaptaciones)
  public static function anualGeneral()
  {
    if (!isset($_GET['tipo'])) {
      $_GET['tipo'] = 'Precaptaciones';
    }
    self::anualTipo();
  }

  // ============================================================
  // ================== EJECUCIÃƒâ€œN MENSUAL =======================
  // ============================================================
  /** La clave común de cada venta o contrato, la misma de reportes/negocios/cerrados. */
  public static function identificarNegocios(array &$porMes, string $tabla): void
  {
    $tipo = strpos($tabla, 'jet_cct_inmuebles_vendidos') !== false ? 'venta' : (strpos($tabla, 'jet_cct_contratos_arrendamiento') !== false ? 'contrato' : null);
    foreach ($porMes as &$filas) {
      foreach ($filas as &$r) $r['id_negocio'] = $tipo !== null && (int) ($r['_ID'] ?? 0) > 0 ? $tipo . ':' . (int) $r['_ID'] : null;
      unset($r);
    }
    unset($filas);
  }

  /**
   * Identifica cada captación del detalle: ref seudónima del inmueble (la de reportes/oferta/cobertura), id_captacion (el de
   * reportes/captaciones/eventos) y sus fechas con zona. fecha_evento es la publicación en la hora de la base (UTC en el
   * hosting) y se conserva como estaba.
   */
  public static function identificarCaptaciones(array &$porMes): void
  {
    foreach ($porMes as &$filas) {
      foreach ($filas as &$r) {
        if (!array_key_exists('_codigo', $r)) continue;
        $iso = fn($v) => ($t = CaptacionesEventos::fecha($v)) !== null ? DemandaArriendo::iso($t) : null;
        $r['ref'] = trim((string) $r['_codigo']) !== '' ? OfertaCobertura::ref(trim((string) $r['_codigo'])) : null;
        $r['id_captacion'] = 'cap:i' . $r['_ID'];
        $r['fecha_publicacion'] = $iso($r['_publicacion']);
        $r['fecha_captacion'] = $iso($r['_captacion']);
        unset($r['_codigo'], $r['_publicacion'], $r['_captacion']);
      }
      unset($r);
    }
    unset($filas);
  }

  public static function mensualTipoData($year, $tipo = 'Precaptaciones', $tipoValor = '', $idEmpleado = null, $includeDetalle = true, $includeDebug = false, $requestedArea = '')
  {
    $db   = db();
    $year = (int) $year;
    $tipo = ($tipo !== null && $tipo !== '') ? (string) $tipo : 'Precaptaciones';
    $idEmpleado = ($idEmpleado === null) ? null : (string) $idEmpleado;
    $requestedArea = self::normalizeRequestedArea($requestedArea);

    if (!$year) {
      return [
        "success" => false,
        "status" => 400,
        "message" => "Falta el aÃ±o",
      ];
    }

    $status = 400;
    $error = '';
    $cfg = self::resolveTipoConfigSafe($db, $tipo, $error, $status);
    if (!is_array($cfg)) {
      return [
        "success" => false,
        "status" => $status > 0 ? $status : 400,
        "message" => $error !== '' ? $error : "Tipo no configurado en Ejecucion.php",
        "tipo" => $tipo,
      ];
    }
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $cfg = self::applyScopedTipoConfig($db, $cfg, $tipo, $idEmpleado, $requestedArea, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);

    // META POR MES (fuente compatible: anual o detalle segÃºn el caso)
    $metaSqlDebug = [];
    $meta = self::fetchMetaByMonth($db, $year, $cfg, $tipoValor, $idEmpleado, $metaSqlDebug, $requestedArea);

    // EJECUTADO POR MES
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }
    $idEmpleadoSqlReal = self::buildEmpleadoFilterSql($db, $cfg, $idEmpleado);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $requestedAreaSqlReal = self::buildOperacionAreaFilterSql($db, $cfg, $requestedArea);
    $sqlReal = "
            SELECT 
                MONTH({$dateExpr}) AS month,
                {$ejecutadoExpr} AS ejecutado" . (
      strcasecmp($tipo, 'Numero de negocios') === 0
      ? self::buildNumeroNegociosMetricSelectSql($db, $cfg)
      : ""
    ) . "
            FROM " . $cfg['tabla_op_full'] . " p
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            GROUP BY month
            ORDER BY month ASC
        ";

    $resReal = $db->query($sqlReal);
    if (!$resReal) {
      return [
        "success" => false,
        "status" => 500,
        "message" => "Error consultando ejecutado mensual",
        "detail" => $db->error,
      ];
    }

    $real = [];
    $detallesByMonth = [];
    while ($row = $resReal->fetch_assoc()) {
      $real[(int) $row['month']] = (float) $row['ejecutado'];
    }

    // Detalle por tipo
    $detalleSql = null;
    $tipoNorm = self::normalizeTipoKey(self::canonicalTipoName($tipo));
    if ($tipoNorm === '') {
      $tipoNorm = self::normalizeTipoKey($tipo);
    }
    $appendDetalleRows = function ($sql) use ($db, &$detallesByMonth) {
      if (!$sql) return;
      $detRes = $db->query($sql);
      if ($detRes) {
        while ($det = $detRes->fetch_assoc()) {
          $m = (int) ($det['month'] ?? 0);
          if ($m < 1 || $m > 12) continue;
          if (!isset($detallesByMonth[$m])) $detallesByMonth[$m] = [];
          $detallesByMonth[$m][] = $det;
        }
      }
    };

    if ($includeDetalle && $tipoNorm === 'numero de negocios') {
      $detalleSql = self::buildNumeroNegociosDetalleSql(
        $db,
        $cfg,
        $dateExpr,
        $year,
        $idEmpleadoSqlReal,
        $requestedAreaSqlReal,
        $categoriaSql,
        $tipoCaptacionSql,
        $fixedSql,
        $extraWhereSql
      );
      $appendDetalleRows($detalleSql);
      self::identificarNegocios($detallesByMonth, (string) ($cfg['tabla_op_full'] ?? ''));
    } elseif ($includeDetalle && $tipoNorm === 'estudios a la aseguradora') {
      $idField = $cfg['id_field'];
      $numSolicitudExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['num_solicitud', 'numero_solicitud']
      );
      $clienteExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['cliente', 'arrendatario', 'solicitante']
      );
      $aseguradoraExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['aseguradora']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado']
      );
      $estadoContratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado_contrato']
      );
      $valorExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'valor')
        ? self::buildValorExpr('valor')
        : "NULL";
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_ref,
                {$numSolicitudExpr} AS num_solicitud,
                {$clienteExpr} AS cliente,
                {$aseguradoraExpr} AS aseguradora,
                {$estadoExpr} AS estado,
                {$estadoContratoExpr} AS estado_contrato,
                {$valorExpr} AS valor
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'revisiones de servicios publicos' ||
        $tipoNorm === 'revisiones de servicios publicos antes de la entrega' ||
        $tipoNorm === 'revisiones de servicios publicos activos'
      )
    ) {
      $idField = $cfg['id_field'];
      $contratosTable = '';
      foreach ([DB_PREFIX . 'jet_cct_contratos', DB_PREFIX . 'jet_cct_contratos_arrendamiento'] as $candidateContratosTable) {
        if (self::tableExists($db, $candidateContratosTable)) {
          $contratosTable = $candidateContratosTable;
          break;
        }
      }
      $hasContratosTable = $contratosTable !== '';

      $contratoRefExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_contrato', 'contrato']
      );
      $inmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['inmueble', 'id_inmueble']
      );
      $direccionRevExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble']
      );
      $arrendatarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['arrendatario', 'cliente']
      );
      $propietarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['propietario']
      );
      $resultadoLuzExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['resultado_tiempo_luz']
      );
      $resultadoAguaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['resultado_tiempo_agua']
      );
      $resultadoGasExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['resultado_tiempo_gas']
      );

      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion', 'destinacion_publicacion', 'destinacion_inmueble']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio', 'barrio_inmueble']
      );
      $estratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estrato', 'estrato_inmueble']
      );
      $sucursalExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['sucursal']
      );
      $estadoContratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado', 'estado_contrato', 'estado_del_contrato']
      );
      $idEstadoContratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_estado_contrato', 'id_estado']
      );
      $fechaEntregaContratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['fecha_entrega']
      );
      $direccionExpr = $direccionRevExpr;
      $joinContrato = '';

      if ($hasContratosTable) {
        $contratoCampoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['contrato']
        );
        $tipoInmuebleContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['tipo_inmueble']
        );
        $destinacionContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['destinacion_inmueble', 'destinacion']
        );
        $barrioContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['barrio']
        );
        $estratoContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['estrato']
        );
        $sucursalContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['sucursal']
        );
        $direccionContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
        );
        $estadoContratoContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['estado', 'estado_contrato']
        );
        $idEstadoContratoContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['id_estado_contrato', 'id_estado']
        );
        $fechaEntregaContratoContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['fecha_entrega']
        );

        $tipoInmuebleExpr = "COALESCE(NULLIF({$tipoInmuebleContratoExpr}, ''), NULLIF({$tipoInmuebleExpr}, ''), '')";
        $destinacionExpr = "COALESCE(NULLIF({$destinacionContratoExpr}, ''), NULLIF({$destinacionExpr}, ''), '')";
        $barrioExpr = "COALESCE(NULLIF({$barrioContratoExpr}, ''), NULLIF({$barrioExpr}, ''), '')";
        $estratoExpr = "COALESCE(NULLIF({$estratoContratoExpr}, ''), NULLIF({$estratoExpr}, ''), '')";
        $sucursalExpr = "COALESCE(NULLIF({$sucursalContratoExpr}, ''), NULLIF({$sucursalExpr}, ''), '')";
        $direccionExpr = "COALESCE(NULLIF({$direccionContratoExpr}, ''), NULLIF({$direccionExpr}, ''), '')";
        $estadoContratoExpr = "COALESCE(NULLIF({$estadoContratoContratoExpr}, ''), NULLIF({$estadoContratoExpr}, ''), '')";
        $idEstadoContratoExpr = "COALESCE(NULLIF({$idEstadoContratoContratoExpr}, ''), NULLIF({$idEstadoContratoExpr}, ''), '')";
        $fechaEntregaContratoExpr = "COALESCE(NULLIF({$fechaEntregaContratoContratoExpr}, ''), NULLIF({$fechaEntregaContratoExpr}, ''), '')";

        $joinContrato = "
            LEFT JOIN {$contratosTable} c
              ON " . self::buildInsensitiveFieldEqualsSql($contratoCampoExpr, $contratoRefExpr);
      }

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$contratoRefExpr} AS contrato,
                {$inmuebleExpr} AS inmueble,
                {$direccionExpr} AS direccion,
                {$arrendatarioExpr} AS arrendatario,
                {$propietarioExpr} AS propietario,
                {$sucursalExpr} AS sucursal,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$destinacionExpr} AS destinacion,
                {$barrioExpr} AS barrio,
                {$estratoExpr} AS estrato,
                {$estadoContratoExpr} AS estado_contrato,
                {$idEstadoContratoExpr} AS id_estado_contrato,
                {$fechaEntregaContratoExpr} AS fecha_entrega,
                {$resultadoLuzExpr} AS resultado_tiempo_luz,
                {$resultadoAguaExpr} AS resultado_tiempo_agua,
                {$resultadoGasExpr} AS resultado_tiempo_gas
            FROM " . $cfg['tabla_op_full'] . " p
            {$joinContrato}
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'revisiones preventivas' ||
        $tipoNorm === 'revision preventiva' ||
        $tipoNorm === 'revisiones preventiva'
      )
    ) {
      $idField = $cfg['id_field'];
      $idTicketExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_ticket', 'ticket_id']
      );
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble', 'inmueble_id']
      );
      $inmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['inmueble', 'direccion']
      );
      $contratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['contrato', 'id_contrato']
      );
      $arrendatarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['arrendatario', 'cliente']
      );
      $propietarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['propietario']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tip_inm', 'tipo_inmueble', 'tipo']
      );
      $tipoNegocioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_negocio', 'categoria']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion', 'destinacion_inmueble']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'inmueble']
      );
      $sucursalExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['sucursal']
      );
      $coordinadorExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['coordinador']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['cct_status', 'estado']
      );
      $encontroDanosExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['encontro_danos']
      );
      $tieneCotizacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tiene_cotizacion']
      );
      $seEnvioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['se_envio']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['recomendaciones', 'evaluacion_de_danos']
      );

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$idTicketExpr} AS id_ticket,
                {$idInmuebleExpr} AS id_inmueble,
                {$inmuebleExpr} AS inmueble,
                {$contratoExpr} AS contrato,
                {$arrendatarioExpr} AS arrendatario,
                {$propietarioExpr} AS propietario,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$tipoNegocioExpr} AS categoria,
                {$destinacionExpr} AS destinacion,
                {$direccionExpr} AS direccion_inmueble,
                {$sucursalExpr} AS sucursal,
                {$coordinadorExpr} AS coordinador,
                {$estadoExpr} AS estado,
                {$encontroDanosExpr} AS encontro_danos,
                {$tieneCotizacionExpr} AS tiene_cotizacion,
                {$seEnvioExpr} AS se_envio,
                {$observacionExpr} AS observacion
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'cotizaciones de mantenimiento' ||
        $tipoNorm === 'cotizacion de mantenimiento' ||
        $tipoNorm === 'cotizaciones mantenimiento'
      )
    ) {
      $idField = $cfg['id_field'];
      $idTicketExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_ticket', 'ticket_id']
      );
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble', 'inmueble_id']
      );
      $inmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['inmueble', 'direccion']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'inmueble']
      );
      $contratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['contrato', 'id_contrato']
      );
      $arrendatarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['arrendatario', 'cliente']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tip_inm', 'tipo']
      );
      $tipoMantenimientoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_mantenimiento', 'categoria_cotizacion']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion', 'destinacion_inmueble', 'destinacion_publicacion']
      );
      $sucursalExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['sucursal']
      );
      $coordinadorExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['coordinador']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado', 'cct_status']
      );
      $idActaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_acta_satisfaccion']
      );
      $seEnvioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['se_envio']
      );
      $tuvoSeguimientoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tuvo_seguimiento']
      );
      $duracionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['duracion']
      );
      $financiacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['financiacion']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['observaciones', 'observacion_respuesta']
      );
      $totalExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'total')
        ? self::buildValorExpr('total')
        : "NULL";
      $porcentajeAdmonExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'porcentaje_admon')
        ? self::buildValorExpr('porcentaje_admon')
        : "NULL";
      $totalAdmonExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'total_admon')
        ? self::buildValorExpr('total_admon')
        : "NULL";

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$idTicketExpr} AS id_ticket,
                {$idInmuebleExpr} AS id_inmueble,
                {$inmuebleExpr} AS inmueble,
                {$direccionExpr} AS direccion_inmueble,
                {$contratoExpr} AS contrato,
                {$arrendatarioExpr} AS arrendatario,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$tipoMantenimientoExpr} AS tipo_mantenimiento,
                {$destinacionExpr} AS destinacion,
                {$sucursalExpr} AS sucursal,
                {$coordinadorExpr} AS coordinador,
                {$estadoExpr} AS estado,
                {$idActaExpr} AS id_acta_satisfaccion,
                {$seEnvioExpr} AS se_envio,
                {$tuvoSeguimientoExpr} AS tuvo_seguimiento,
                {$duracionExpr} AS duracion,
                {$financiacionExpr} AS financiacion,
                {$observacionExpr} AS observacion,
                {$totalExpr} AS total,
                {$totalExpr} AS total_valor,
                {$porcentajeAdmonExpr} AS porcentaje_admon,
                {$totalAdmonExpr} AS total_admon
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'cartas de aumento' ||
        $tipoNorm === 'carta de aumento' ||
        $tipoNorm === 'cartas aumento'
      )
    ) {
      $idField = $cfg['id_field'];
      $contratosTable = '';
      foreach ([DB_PREFIX . 'jet_cct_contratos', DB_PREFIX . 'jet_cct_contratos_arrendamiento'] as $candidateContratosTable) {
        if (self::tableExists($db, $candidateContratosTable)) {
          $contratosTable = $candidateContratosTable;
          break;
        }
      }
      $hasContratosTable = $contratosTable !== '';
      $idContratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_contrato', 'contrato']
      );
      $contratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['contrato', 'id_contrato']
      );
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble', 'inmueble']
      );
      $inmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['inmueble', 'id_inmueble']
      );
      $arrendatarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['arrendatario']
      );
      $propietarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['propietario']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion', 'destinacion_inmueble', 'destinacion_publicacion']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio', 'barrio_inmueble']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $tipoCartaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_carta']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado', 'cct_status']
      );
      $sucursalExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['sucursal']
      );
      $contractualExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['contractual', 'representante_legal']
      );
      $cartaFirmadaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['carta_firmada', 'carta_pdf']
      );
      $canonExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'canon')
        ? self::buildValorExpr('canon')
        : "NULL";
      $incrementoExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'incremento')
        ? "CAST((
            CASE
              WHEN LOCATE(',', COALESCE(p.`incremento`, '')) > 0
                THEN REPLACE(
                  REPLACE(
                    REPLACE(
                      REPLACE(COALESCE(p.`incremento`, '0'), '%', ''),
                    ' ', ''),
                  '.', ''),
                ',', '.')
              ELSE REPLACE(
                REPLACE(COALESCE(p.`incremento`, '0'), '%', ''),
              ' ', '')
            END
          ) AS DECIMAL(18,4))"
        : "NULL";
      $administracionExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'administracion')
        ? self::buildValorExpr('administracion')
        : "NULL";
      // incremento se interpreta como porcentaje (%)
      // canon_anterior = canon_nuevo - (canon_nuevo * incremento%)
      // incremento_valor = canon_nuevo - canon_anterior
      $canonAnteriorExpr = (self::hasColumn($db, $cfg['tabla_op_full'], 'canon') && self::hasColumn($db, $cfg['tabla_op_full'], 'incremento'))
        ? "(COALESCE({$canonExpr}, 0) - (COALESCE({$canonExpr}, 0) * (COALESCE({$incrementoExpr}, 0) / 100)))"
        : "NULL";
      $incrementoValorExpr = (self::hasColumn($db, $cfg['tabla_op_full'], 'canon') && self::hasColumn($db, $cfg['tabla_op_full'], 'incremento'))
        ? "(COALESCE({$canonExpr}, 0) - ({$canonAnteriorExpr}))"
        : "NULL";
      $joinContrato = '';

      if ($hasContratosTable) {
        $destinacionContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['destinacion_inmueble', 'destinacion']
        );
        $barrioContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['barrio']
        );
        $tipoInmuebleContratoExpr = self::buildPreferredTextColumnExpr(
          $db,
          $contratosTable,
          'c',
          ['tipo_inmueble']
        );

        $destinacionExpr = "COALESCE(NULLIF({$destinacionContratoExpr}, ''), NULLIF({$destinacionExpr}, ''), '')";
        $barrioExpr = "COALESCE(NULLIF({$barrioContratoExpr}, ''), NULLIF({$barrioExpr}, ''), '')";
        $tipoInmuebleExpr = "COALESCE(NULLIF({$tipoInmuebleContratoExpr}, ''), NULLIF({$tipoInmuebleExpr}, ''), '')";

        $joinOn = '';
        if (self::hasColumn($db, $contratosTable, '_ID') && self::hasColumn($db, $cfg['tabla_op_full'], 'id_contrato')) {
          $joinOn = self::buildInsensitiveFieldEqualsSql('c.`_ID`', 'p.`id_contrato`');
        } elseif (self::hasColumn($db, $contratosTable, 'id_contrato') && self::hasColumn($db, $cfg['tabla_op_full'], 'id_contrato')) {
          $joinOn = self::buildInsensitiveFieldEqualsSql('c.`id_contrato`', 'p.`id_contrato`');
        } elseif (self::hasColumn($db, $contratosTable, 'contrato') && self::hasColumn($db, $cfg['tabla_op_full'], 'contrato')) {
          $joinOn = self::buildInsensitiveFieldEqualsSql('c.`contrato`', 'p.`contrato`');
        }

        if ($joinOn !== '') {
          $joinContrato = "
            LEFT JOIN {$contratosTable} c
              ON {$joinOn}
          ";
        }
      }

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$idContratoExpr} AS id_contrato,
                {$contratoExpr} AS contrato,
                {$idInmuebleExpr} AS id_inmueble,
                {$inmuebleExpr} AS inmueble,
                {$arrendatarioExpr} AS arrendatario,
                {$propietarioExpr} AS propietario,
                {$direccionExpr} AS direccion_inmueble,
                {$destinacionExpr} AS destinacion,
                {$barrioExpr} AS barrio,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$tipoCartaExpr} AS tipo_carta,
                {$estadoExpr} AS estado,
                {$sucursalExpr} AS sucursal,
                {$contractualExpr} AS contractual,
                {$cartaFirmadaExpr} AS carta_firmada,
                {$canonExpr} AS canon,
                {$incrementoExpr} AS incremento,
                {$canonAnteriorExpr} AS canon_anterior,
                {$administracionExpr} AS administracion,
                {$incrementoValorExpr} AS incremento_valor
            FROM " . $cfg['tabla_op_full'] . " p
            {$joinContrato}
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'tickets revision preventiva (creados)' ||
        $tipoNorm === 'tickets revision preventiva (pendientes)' ||
        $tipoNorm === 'tickets revision preventiva' ||
        $tipoNorm === 'tickets revisiones preventivas'
      )
    ) {
      $idField = $cfg['id_field'];
      $ticketIdExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_ticket', 'ticket_id']
      );
      $temaAyudaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tema_ayuda', 'tema', 'motivo']
      );
      $estadoTicketExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado_tickets', 'estado_ticket', 'estado', 'status', 'cct_status']
      );
      $estadoAdministrativoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado_administrativo']
      );
      $departamentoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['departamento']
      );
      $prioridadExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['prioridad']
      );
      $nombreExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['nombre', 'cliente']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['observacion']
      );

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$ticketIdExpr} AS id_ticket,
                {$temaAyudaExpr} AS tema_ayuda,
                {$estadoTicketExpr} AS estado_ticket,
                {$estadoTicketExpr} AS estado,
                {$estadoAdministrativoExpr} AS estado_administrativo,
                {$departamentoExpr} AS departamento,
                {$prioridadExpr} AS prioridad,
                {$nombreExpr} AS nombre,
                {$observacionExpr} AS observacion
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      strpos($tipoNorm, 'numero de miembros vinculados') === 0
    ) {
      $idField = $cfg['id_field'];
      $clienteExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['nombre', 'nombres', 'cliente', 'titular']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio_residencia', 'barrio']
      );
      $procedenciaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['procedencia', 'origen']
      );
      $logLlamadaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        [
          'log_llamada',
          'logs_llamada',
          'registro_llamada',
          'tipo_llamada',
          'medio',
          'canal',
          'procedencia',
          'origen',
        ]
      );
      $fondoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['pertenece_fondo']
      );
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$clienteExpr} AS cliente,
                {$barrioExpr} AS barrio,
                {$procedenciaExpr} AS procedencia,
                {$logLlamadaExpr} AS log_llamada,
                {$fondoExpr} AS pertenece_fondo
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'seguimientos de tickets realizados' ||
        $tipoNorm === 'seguimientos de tickets' ||
        $tipoNorm === 'seguimiento de tickets'
      )
    ) {
      $idField = $cfg['id_field'];
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.id_ticket,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                p.id_coordinador,
                COALESCE(fc.nombre, 'Sin nombre') AS coordinador,
                {$dateExpr} AS fecha_seguimiento,
                p.nombre,
                p.observacion,
                p.evidencia
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios fc
              ON " . self::buildInsensitiveFieldEqualsSql('fc.id_empleado', 'p.id_coordinador') . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        strpos($tipoNorm, 'numero de llamadas recibidas en ') === 0 ||
        strpos($tipoNorm, 'llamadas recibidas en ') === 0 ||
        $tipoNorm === 'numero de llamadas recibidas' ||
        $tipoNorm === 'llamadas recibidas' ||
        $tipoNorm === 'numero de llamadas'
      )
    ) {
      $idField = $cfg['id_field'];
      $motivoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['motivo', 'tema_ayuda', 'asunto']
      );
      $telefonoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['telefono', 'celular', 'numero_telefono', 'numero']
      );
      $tipoLlamadaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_llamada', 'tipo']
      );
      $medioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['medio', 'uso', 'canal', 'tipo_llamada', 'tipo']
      );
      $ticketIdExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_ticket', 'ticket_id']
      );
      $mereceTicketExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['merece_ticket']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['observacion', 'nota', 'comentario']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion', 'destinacion_publicacion']
      );
      $presupuestoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['presupuesto']
      );
      $usoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['uso']
      );
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$motivoExpr} AS tema_ayuda,
                {$medioExpr} AS medio,
                {$telefonoExpr} AS telefono,
                {$tipoLlamadaExpr} AS tipo_llamada,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$destinacionExpr} AS destinacion,
                {$usoExpr} AS uso,
                {$presupuestoExpr} AS presupuesto,
                {$ticketIdExpr} AS id_ticket,
                {$mereceTicketExpr} AS merece_ticket,
                {$observacionExpr} AS observacion
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      ($tipoNorm === 'actualizacion' || $tipoNorm === 'actualizaciones')
    ) {
      $idField = $cfg['id_field'];
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $categoriaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['categoria_publicacion', 'categoria', 'tipo_negocio']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['destinacion_publicacion', 'destinacion']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio']
      );
      $rutaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['ruta']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['observacion_actualizacion', 'observacion']
      );
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$idInmuebleExpr} AS id_inmueble,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$categoriaExpr} AS categoria,
                {$destinacionExpr} AS destinacion,
                {$barrioExpr} AS barrio,
                {$rutaExpr} AS ruta,
                {$direccionExpr} AS direccion_inmueble,
                {$estadoExpr} AS estado,
                {$observacionExpr} AS observacion
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        strpos($tipoNorm, 'tareas asignadas en ') === 0 ||
        $tipoNorm === 'tareas asignadas en colocacion'
      )
    ) {
      $idField = $cfg['id_field'];
      $ticketIdExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_ticket', 'ticket_id']
      );
      $temaAyudaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tema_ayuda', 'tema']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado_tickets', 'estado', 'status']
      );
      $medioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['medio']
      );
      $departamentoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['departamento']
      );
      $prioridadExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['prioridad']
      );
      $nombreExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['nombre', 'cliente']
      );
      $observacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['observacion']
      );
      $idCoordinadorExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_coordinador']
      );
      $hasIdCoordinador = self::hasColumn($db, $cfg['tabla_op_full'], 'id_coordinador');
      $joinCoordinador = $hasIdCoordinador
        ? "LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios fc
              ON " . self::buildInsensitiveFieldEqualsSql('fc.id_empleado', 'p.id_coordinador')
        : "";
      $coordinadorExpr = $hasIdCoordinador ? "COALESCE(fc.nombre, '')" : "''";

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$ticketIdExpr} AS id_ticket,
                {$temaAyudaExpr} AS tema_ayuda,
                {$estadoExpr} AS estado,
                {$medioExpr} AS medio,
                {$departamentoExpr} AS departamento,
                {$prioridadExpr} AS prioridad,
                {$nombreExpr} AS nombre,
                {$observacionExpr} AS observacion,
                {$idCoordinadorExpr} AS id_coordinador,
                {$coordinadorExpr} AS coordinador
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            {$joinCoordinador}
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif ($includeDetalle && $tipoNorm === 'precaptaciones') {
      $idField = $cfg['id_field'];
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $categoriaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['categoria', 'tipo_negocio']
      );
      $origenExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['origen']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio']
      );
      $rutaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['ruta']
      );
      $procedenciaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['procedencia']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        [
          'destinacion',
          'destinacion_publicacion',
          'destinacion_inmueble',
          'destinacion_del_inmueble',
          'destino',
          'destino_inmueble',
          'uso',
          'uso_inmueble',
        ]
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
      );
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$categoriaExpr} AS categoria,
                {$origenExpr} AS origen,
                {$barrioExpr} AS barrio,
                {$rutaExpr} AS ruta,
                {$procedenciaExpr} AS procedencia,
                {$destinacionExpr} AS destinacion,
                {$direccionExpr} AS direccion_inmueble
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif ($includeDetalle && $tipoNorm === 'captaciones') {
      $idField = $cfg['id_field'];
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $categoriaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_negocio', 'categoria']
      );
      $tipoCaptacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_captacion']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        [
          'destinacion',
          'destinacion_publicacion',
          'destinacion_inmueble',
          'destinacion_del_inmueble',
          'destino',
          'destino_inmueble',
          'uso',
          'uso_inmueble',
        ]
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio']
      );
      $rutaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['ruta']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado']
      );
      $codigoExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'codigo') ? 'TRIM(CAST(p.`codigo` AS CHAR))' : 'NULL';
      $captacionExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'fecha_captacion') ? 'p.`fecha_captacion`' : 'NULL';
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$codigoExpr} AS _codigo,
                p.`{$cfg['date_col']}` AS _publicacion,
                {$captacionExpr} AS _captacion,
                {$idInmuebleExpr} AS id_inmueble,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$categoriaExpr} AS categoria,
                {$tipoCaptacionExpr} AS tipo_captacion,
                {$destinacionExpr} AS destinacion,
                {$barrioExpr} AS barrio,
                {$rutaExpr} AS ruta,
                {$direccionExpr} AS direccion_inmueble,
                {$estadoExpr} AS estado
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
      self::identificarCaptaciones($detallesByMonth);
    } elseif (
      $includeDetalle &&
      ($tipoNorm === 'avisos nuevos' || $tipoNorm === 'avisos retoques')
    ) {
      $idField = $cfg['id_field'];
      $idInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['id_inmueble']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $categoriaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['categoria', 'tipo_negocio']
      );
      $tipoAvisoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_aviso']
      );
      $rutaExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['ruta']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
      );
      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$idInmuebleExpr} AS id_inmueble,
                {$tipoAvisoExpr} AS tipo_aviso,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$categoriaExpr} AS categoria,
                {$rutaExpr} AS ruta,
                {$barrioExpr} AS barrio,
                {$direccionExpr} AS direccion_inmueble
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    } elseif (
      $includeDetalle &&
      (
        $tipoNorm === 'desocupaciones del mes en valores' ||
        $tipoNorm === 'desocupaciones del mes en numeros'
      )
    ) {
      $idField = $cfg['id_field'];
      $arrendatarioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['arrendatario', 'cliente', 'arrendatario_nombre']
      );
      $contratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['contrato', 'id_contrato', 'id_contrato_mandato_arrendamiento', 'contrato_arrendamiento']
      );
      $inmuebleSimiExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['inmueble', 'id_inmueble', 'codigo_inmueble', 'codigo', 'inmueble_simi', 'codigo_simi', 'id_simi']
      );
      $barrioExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['barrio', 'barrio_inmueble']
      );
      $direccionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['direccion', 'direccion_inmueble', 'direccion_del_inmueble']
      );
      $estadoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estado']
      );
      $tipoInmuebleExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['tipo_inmueble', 'tipo']
      );
      $destinacionExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        [
          'destinacion',
          'destinacion_publicacion',
          'destinacion_inmueble',
          'destinacion_del_inmueble',
        ]
      );
      $estratoExpr = self::buildPreferredTextColumnExpr(
        $db,
        $cfg['tabla_op_full'],
        'p',
        ['estrato', 'estrato_inmueble']
      );
      $canonExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'valor_canon')
        ? self::buildValorExpr('valor_canon')
        : "NULL";
      $admExpr = self::hasColumn($db, $cfg['tabla_op_full'], 'valor_administracion')
        ? self::buildValorExpr('valor_administracion')
        : "NULL";
      $totalValorExpr = (self::hasColumn($db, $cfg['tabla_op_full'], 'valor_canon') || self::hasColumn($db, $cfg['tabla_op_full'], 'valor_administracion'))
        ? "(" . (self::hasColumn($db, $cfg['tabla_op_full'], 'valor_canon') ? self::buildValorExpr('valor_canon') : '0') . " + " . (self::hasColumn($db, $cfg['tabla_op_full'], 'valor_administracion') ? self::buildValorExpr('valor_administracion') : '0') . ")"
        : "NULL";

      $detalleSql = "
            SELECT
                MONTH({$dateExpr}) AS month,
                p._ID,
                p.`{$idField}` AS id_empleado,
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$dateExpr} AS fecha_evento,
                {$contratoExpr} AS contrato,
                {$inmuebleSimiExpr} AS inmueble_simi,
                {$inmuebleSimiExpr} AS inmueble,
                {$arrendatarioExpr} AS arrendatario,
                {$barrioExpr} AS barrio,
                {$direccionExpr} AS direccion_inmueble,
                {$estadoExpr} AS estado,
                {$tipoInmuebleExpr} AS tipo_inmueble,
                {$destinacionExpr} AS destinacion,
                {$estratoExpr} AS estrato,
                {$canonExpr} AS valor_canon,
                {$admExpr} AS valor_administracion,
                {$totalValorExpr} AS total_valor
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN " . DB_PREFIX . "jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE YEAR({$dateExpr}) = {$year}
            {$idEmpleadoSqlReal}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            ORDER BY month ASC, p." . $cfg['date_col'] . " ASC
        ";
      $appendDetalleRows($detalleSql);
    }

    $respuesta = [];
    $acumMeta  = 0;
    $acumReal  = 0;

    for ($m = 1; $m <= 12; $m++) {
      $mMeta = $meta[$m] ?? 0;
      $mReal = $real[$m] ?? 0;

      $cumplimiento = ($mMeta > 0)
        ? round(($mReal / $mMeta) * 100, 2)
        : null;

      $acumMeta += $mMeta;
      $acumReal += $mReal;

      $cumplimientoAcum = ($acumMeta > 0)
        ? round(($acumReal / $acumMeta) * 100, 2)
        : null;

      $respuesta[] = [
        "month"                  => $m,
        "meta"                   => $mMeta,
        "ejecutado"              => $mReal,
        "cumplimiento"           => $cumplimiento,
        "cumplimiento_acumulado" => $cumplimientoAcum,
        "detalle"                => $detallesByMonth[$m] ?? [],
      ];
    }

    $payload = [
      "success"            => true,
      "tipo"               => $tipo,
      "items"              => $respuesta,
      "meta_total"         => $acumMeta,
      "ejecutado_total"    => $acumReal,
      "cumplimiento_total" => ($acumMeta > 0)
        ? round(($acumReal / $acumMeta) * 100, 2)
        : null,
    ];

    if ($includeDebug) {
      $payload['_debug'] = [
        'request' => [
          'year' => $year,
          'tipo' => $tipo,
          'tipo_valor' => $tipoValor,
          'id_empleado' => $idEmpleado,
          'area' => $requestedArea,
        ],
        'config' => [
          'area' => $cfg['area'] ?? '',
          'tabla_op' => $cfg['tabla_op_full'] ?? '',
          'date_expr' => $dateExpr,
          'id_field' => $cfg['id_field'] ?? '',
          'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
        ],
        'sql' => [
          'meta_by_month' => $metaSqlDebug,
          'ejecutado_mensual' => $sqlReal,
          'detalle_num_negocios' => strcasecmp($tipo, 'Numero de negocios') === 0 ? $detalleSql : null,
          'detalle' => $detalleSql,
        ],
        'meta_by_month' => $meta,
      ];
    }

    return [
      "success" => true,
      "status" => 200,
      "payload" => $payload,
    ];
  }

  public static function mensualTipo()
  {
    $result = self::mensualTipoData(
      (int) param("year"),
      param("tipo") ?: 'Precaptaciones',
      param("tipo_valor", ""),
      param("id_empleado"),
      true,
      self::debugSqlEnabled(),
      param("area", ""),
    );

    if (!($result['success'] ?? false)) {
      $status = (int) ($result['status'] ?? 400);
      $payload = [
        "error" => true,
        "message" => (string) ($result['message'] ?? "Error ejecutando mensualTipo"),
      ];
      if (isset($result['detail'])) {
        $payload['detail'] = $result['detail'];
      }
      if (isset($result['tipo'])) {
        $payload['tipo'] = $result['tipo'];
      }
      json($payload, $status > 0 ? $status : 400);
    }

    json($result['payload'] ?? ["success" => true]);
  }

  // compatibilidad con /ejecucion/mensual (por defecto Precaptaciones)
  public static function mensual()
  {
    if (!isset($_GET['tipo'])) {
      $_GET['tipo'] = 'Precaptaciones';
    }
    self::mensualTipo();
  }

  // ============================================================
  // ============ COMPARATIVA POR FUNCIONARIO ===================
  // ============================================================
  public static function porFuncionario()
  {
    $db   = db();
    $year = (int) param("year");
    $tipo = param("tipo") ?: 'Precaptaciones';
    $tipoValor = param("tipo_valor", "");

    if (!$year) {
      json(["error" => true, "message" => "Falta el aÃƒÂ±o"], 400);
    }

    $cfg = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $requestedArea = self::normalizeRequestedArea(param("area", ""));
    $cfg = self::applyScopedTipoConfig($db, $cfg, $tipo, null, $requestedArea, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $requestedAreaSqlReal = self::buildOperacionAreaFilterSql($db, $cfg, $requestedArea);

    $idField = $cfg['id_field'];
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }

    // Oferta inmobiliaria en cantidad es un saldo: inmuebles publicos al cierre del mes de corte
    // (mes actual si es el ano en curso, diciembre si no), no lo publicado durante el ano.
    $tipoNormStock = self::normalizeTipoKey(self::canonicalTipoName($tipo));
    if ($tipoNormStock === '') $tipoNormStock = self::normalizeTipoKey($tipo);
    $esSaldo = $tipoNormStock === 'oferta inmobiliaria' && $tipoValor !== 'valor';
    $mesCorte = ($year === (int) date('Y')) ? (int) date('n') : 12;
    $periodoSql = $esSaldo
      ? "({$dateExpr}) IS NOT NULL AND ({$dateExpr}) <= FROM_UNIXTIME(" . mktime(23, 59, 59, $mesCorte + 1, 0, $year) . ")"
      : "YEAR({$dateExpr}) = {$year}";

    $sql = "
            SELECT 
                COALESCE(f.nombre, 'Sin nombre') AS funcionario,
                {$ejecutadoExpr} AS ejecutado
            FROM " . $cfg['tabla_op_full'] . " p
            LEFT JOIN wp_jet_cct_funcionarios f
              ON " . self::buildInsensitiveFieldEqualsSql('f.id_empleado', "p.`{$idField}`") . "
            WHERE {$periodoSql}
            {$requestedAreaSqlReal}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            GROUP BY funcionario
            ORDER BY ejecutado DESC
        ";

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error" => true,
        "detail" => $db->error,
        "query"  => $sql,
      ], 500);
    }

    $detallesByMonth = [];
    $detalleSql = null;
    $tipoNorm = self::normalizeTipoKey(self::canonicalTipoName($tipo));
    if ($tipoNorm === '') {
      $tipoNorm = self::normalizeTipoKey($tipo);
    }
    if ($tipoNorm === 'numero de negocios') {
      $detalleSql = self::buildNumeroNegociosDetalleSql(
        $db,
        $cfg,
        $dateExpr,
        $year,
        '',
        $requestedAreaSqlReal,
        $categoriaSql,
        $tipoCaptacionSql,
        $fixedSql,
        $extraWhereSql
      );
      $detRes = $db->query($detalleSql);
      if ($detRes) {
        while ($det = $detRes->fetch_assoc()) {
          $m = (int) $det['month'];
          if (!isset($detallesByMonth[$m])) $detallesByMonth[$m] = [];
          $detallesByMonth[$m][] = $det;
        }
      }
    }

    $items = fetch_all_assoc($res);
    if ($tipoNorm === 'numero de negocios') {
      $items = array_map(function ($row) use ($detallesByMonth) {
        $m = (int) ($row['month'] ?? 0);
        $row['detalle'] = $detallesByMonth[$m] ?? [];
        return $row;
      }, $items);
    }

    $payload = [
      "success" => true,
      "tipo"    => $tipo,
      "items"   => $items,
      "es_saldo" => $esSaldo,
      "mes_corte" => $esSaldo ? $mesCorte : null,
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
        'area' => $requestedArea,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'id_field' => $cfg['id_field'] ?? '',
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'ejecutado_por_funcionario' => $sql,
        'detalle_num_negocios' => $detalleSql,
      ],
    ]);

    json($payload);
  }

  // ============================================================
  // ============ EJECUCIÃƒâ€œN MENSUAL POR FUNCIONARIO =============
  // ============================================================
  public static function mensualPorFuncionario()
  {
    $db   = db();
    $year = (int) param("year");
    $tipo = param("tipo") ?: 'Precaptaciones';
    $idEmpleado = param("id_empleado");
    $tipoValor = param("tipo_valor", "");

    if (!$year) {
      json(["error" => true, "message" => "Falta el aÃƒÂ±o"], 400);
    }
    if ($idEmpleado === null || $idEmpleado === '') {
      json(["error" => true, "message" => "Falta id_empleado"], 400);
    }

    $cfg = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $cfg = self::applyScopedTipoConfig($db, $cfg, $tipo, $idEmpleado, '', $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $idEmpleadoSql = self::buildEmpleadoFilterSql($db, $cfg, $idEmpleado);
    if (trim($idEmpleadoSql) === '') {
      $idEmpleadoSql = ' AND 1=0';
    }
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }

    $sql = "
            SELECT 
                MONTH({$dateExpr}) AS month,
                {$ejecutadoExpr} AS ejecutado" . (
      strcasecmp($tipo, 'Numero de negocios') === 0
      ? self::buildNumeroNegociosMetricSelectSql($db, $cfg)
      : ""
    ) . "
            FROM " . $cfg['tabla_op_full'] . " p
            WHERE YEAR({$dateExpr}) = {$year}
              {$idEmpleadoSql}
              {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            GROUP BY month
            ORDER BY month ASC
        ";

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error" => true,
        "detail" => $db->error,
        "query"  => $sql,
      ], 500);
    }

    $payload = [
      "success" => true,
      "tipo"    => $tipo,
      "items"   => fetch_all_assoc($res),
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
        'id_empleado' => $idEmpleado,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'id_field' => $cfg['id_field'] ?? '',
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'ejecutado_mensual_funcionario' => $sql,
      ],
    ]);

    json($payload);
  }

  // ============================================================
  // ============ COMPARATIVA POR SUCURSAL ======================
  // ============================================================
  public static function porSucursal()
  {
    $db   = db();
    $year = (int) param("year");
    $tipo = param("tipo") ?: 'Precaptaciones';
    $tipoValor = param("tipo_valor", "");

    if (!$year) {
      json(["error" => true, "message" => "Falta el aÃƒÂ±o"], 400);
    }

    $cfg = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $sf  = $cfg['sucursal_field'] ?? null;
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }

    if (!$sf) {
      json([
        "error"   => true,
        "message" => "Este tipo no tiene sucursal_field configurado",
        "tipo"    => $tipo,
      ], 400);
    }

    $sql = "
            SELECT 
                COALESCE(p.`{$sf}`, 'Sin sucursal') AS sucursal,
                {$ejecutadoExpr} AS ejecutado
            FROM " . $cfg['tabla_op_full'] . " p
            WHERE YEAR({$dateExpr}) = {$year}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            GROUP BY sucursal
            ORDER BY ejecutado DESC
        ";

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error" => true,
        "detail" => $db->error,
        "query"  => $sql,
      ], 500);
    }

    $payload = [
      "success" => true,
      "tipo"    => $tipo,
      "items"   => fetch_all_assoc($res),
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'sucursal_field' => $sf,
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'ejecutado_por_sucursal' => $sql,
      ],
    ]);

    json($payload);
  }

  // ============================================================
  // ============ COMPARATIVA POR SEMANA ========================
  // ============================================================
  public static function porSemana()
  {
    $db   = db();
    $year = (int) param("year");
    $tipo = param("tipo") ?: 'Precaptaciones';
    $tipoValor = param("tipo_valor", "");

    if (!$year) {
      json(["error" => true, "message" => "Falta el aÃƒÂ±o"], 400);
    }

    $cfg = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);
    $categoriaSql = self::buildCategoriaFilterSql($db, $cfg);
    $tipoCaptacionSql = self::buildTipoCaptacionFilterSql($db, $cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $ejecutadoExpr = "COUNT(*)";
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = "SUM(" . self::buildValorExpr($valorSrc) . ")";
      }
    }

    $sql = "
            SELECT 
                WEEK({$dateExpr}, 1) AS semana,
                {$ejecutadoExpr} AS ejecutado
            FROM " . $cfg['tabla_op_full'] . " p
            WHERE YEAR({$dateExpr}) = {$year}
            {$categoriaSql}
            {$tipoCaptacionSql}
            {$fixedSql}
            {$extraWhereSql}
            GROUP BY semana
            ORDER BY semana ASC
        ";

    $res = $db->query($sql);
    if (!$res) {
      json([
        "error" => true,
        "detail" => $db->error,
        "query"  => $sql,
      ], 500);
    }

    $payload = [
      "success" => true,
      "tipo"    => $tipo,
      "items"   => fetch_all_assoc($res),
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'ejecutado_por_semana' => $sql,
      ],
    ]);

    json($payload);
  }

  // =============================================================
  // ========== SNAPSHOT HISTÃ“RICO A FIN DE MES ==================
  // =============================================================
  // Endpoint especÃ­fico para mÃ©tricas de STOCK (ej. Oferta Inmobiliaria):
  // cuenta todos los registros con date <= Ãºltimo dÃ­a de (mes, year).
  // No filtra por aÃ±o, devuelve el total acumulado desde siempre.
  public static function snapshotMes()
  {
    $db   = db();
    $year = (int) param('year');
    $mes  = (int) param('mes'); // 1-12
    $tipo = param('tipo') ?: 'Oferta Inmobiliaria';
    $tipoValor = param('tipo_valor', '');
    $idEmpleado = param('id_empleado');
    $requestedArea = self::normalizeRequestedArea(param("area", ""));

    if (!$year || !$mes) {
      json(['error' => true, 'message' => 'Falta year o mes (1-12)'], 400);
    }

    $cfg      = self::getTipoConfig($tipo);
    $tipoValor = self::resolveTipoValorForConfig($cfg, $tipoValor);
    $cfg = self::applyScopedTipoConfig($db, $cfg, $tipo, $idEmpleado, $requestedArea, $tipoValor);
    $dateExpr = self::buildDateExprSql($cfg);
    $fixedSql = self::buildFixedFiltersSql($db, $cfg);
    $extraWhereSql = self::buildExtraWhereSql($cfg);
    $requestedAreaSql = self::buildOperacionAreaFilterSql($db, $cfg, $requestedArea);

    // Ãšltimo momento unix del mes (dÃ­a 0 del mes siguiente = Ãºltimo dÃ­a del mes actual)
    $lastUnix = mktime(23, 59, 59, $mes + 1, 0, $year);

    $ejecutadoExpr = 'COUNT(*)';
    if ($tipoValor === 'valor') {
      $valorSrc = self::getValorSourceForTipo($cfg, $tipo);
      if (self::hasValorSource($valorSrc)) {
        $ejecutadoExpr = 'SUM(' . self::buildValorExpr($valorSrc) . ')';
      }
    }
    $idEmpleadoSql = self::buildEmpleadoFilterSql($db, $cfg, $idEmpleado);

    $sqlSnap = "
      SELECT {$ejecutadoExpr} AS ejecutado
      FROM " . $cfg['tabla_op_full'] . " p
      WHERE ({$dateExpr}) IS NOT NULL
        AND ({$dateExpr}) <= FROM_UNIXTIME({$lastUnix})
        {$idEmpleadoSql}
        {$requestedAreaSql}
        {$fixedSql}
        {$extraWhereSql}
    ";

    $res = $db->query($sqlSnap);
    if (!$res) {
      json(['error' => true, 'detail' => $db->error, 'query' => $sqlSnap], 500);
    }
    $ejecutado = (float) ($res->fetch_assoc()['ejecutado'] ?? 0);

    // Meta: suma presupuesto meses 1..mes (acumulada igual que el frente)
    $metaSqlDebug = [];
    $metaByMonth = self::fetchMetaByMonth($db, $year, $cfg, $tipoValor, $idEmpleado, $metaSqlDebug, $requestedArea);
    // Es un saldo (inventario al cierre del mes): se compara contra la meta de ESE mes.
    // Si ese mes no tiene meta, se usa la del ultimo mes anterior que si tenga.
    $meta = 0;
    for ($m = 1; $m <= $mes; $m++) {
      if ((float)($metaByMonth[$m] ?? 0) != 0.0) $meta = (float)$metaByMonth[$m];
    }

    $cumplimiento = ($meta > 0) ? round(($ejecutado / $meta) * 100, 2) : 0;

    $payload = [
      'success'      => true,
      'year'         => $year,
      'mes'          => $mes,
      'tipo'         => $tipo,
      'id_empleado'  => $idEmpleado,
      'area'         => $requestedArea,
      'meta'         => $meta,
      'ejecutado'    => $ejecutado,
      'cumplimiento' => $cumplimiento,
    ];

    $payload = self::withDebugPayload($payload, [
      'request' => [
        'year' => $year,
        'mes' => $mes,
        'tipo' => $tipo,
        'tipo_valor' => $tipoValor,
        'id_empleado' => $idEmpleado,
        'area' => $requestedArea,
      ],
      'config' => [
        'area' => $cfg['area'] ?? '',
        'tabla_op' => $cfg['tabla_op_full'] ?? '',
        'date_expr' => $dateExpr,
        'id_field' => $cfg['id_field'] ?? '',
        'extra_where' => self::sanitizeExtraWhere($cfg['extra_where_sql'] ?? ($cfg['query_where'] ?? '')),
      ],
      'sql' => [
        'snapshot' => $sqlSnap,
        'meta_by_month' => $metaSqlDebug,
      ],
      'meta_by_month' => $metaByMonth,
    ]);

    json($payload);
  }
}

