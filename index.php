<?php
// index.php - Router principal de la API de reportes gerenciales
ini_set('display_startup_errors', 1);
ini_set('display_errors', 1);
error_reporting(E_ALL);
// El hosting corre en UTC: sin esto, desde las 7 p. m. de Colombia date() ya da el día siguiente
// (cortes «mismo día del año anterior», mes en curso, caché por periodo).
date_default_timezone_set('America/Bogota');
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Others-Apps-Key, X-Reportes-Shared-Key, X-Reportes-Token");
header("Access-Control-Max-Age: 86400");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(200);
  exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/Areas.php';
require_once __DIR__ . '/Tipos.php';
require_once __DIR__ . '/Presupuestos.php';
require_once __DIR__ . '/GestionInmobiliaria.php';
require_once __DIR__ . '/PresupuestosAnuales.php';
require_once __DIR__ . '/Ejecucion.php';
require_once __DIR__ . '/Llamadas.php';
require_once __DIR__ . '/Funcionarios.php';
require_once __DIR__ . '/AccesoReportes.php';
require_once __DIR__ . '/ReporteCaptaciones.php';
require_once __DIR__ . '/ReportePrecaptaciones.php';
require_once __DIR__ . '/PrecaptacionesConversion.php';
require_once __DIR__ . '/PrecaptacionesProceso.php';
require_once __DIR__ . '/CaptacionesIndicadores.php';
require_once __DIR__ . '/ColocacionesIndicadores.php';
require_once __DIR__ . '/CatalogoPresupuestos.php';
require_once __DIR__ . '/ReporteActualizaciones.php';
require_once __DIR__ . '/ReporteOferta.php';
require_once __DIR__ . '/ReporteAvisos.php';
require_once __DIR__ . '/ReporteTickets.php';
require_once __DIR__ . '/ReporteSeguimientoTickets.php';
require_once __DIR__ . '/ReporteLogLlamadas.php';
require_once __DIR__ . '/ReporteEstudiosAseguradoras.php';
require_once __DIR__ . '/ReporteContratos.php';
require_once __DIR__ . '/ReporteContratosMovimientos.php';
require_once __DIR__ . '/ReporteCotizaciones.php';
require_once __DIR__ . '/ReporteMantenimiento.php';
require_once __DIR__ . '/ReporteCasos.php';
require_once __DIR__ . '/ReporteReparacion.php';
require_once __DIR__ . '/ReporteRetencion.php';
require_once __DIR__ . '/ReporteCobro.php';
require_once __DIR__ . '/ReporteCitas.php';
require_once __DIR__ . '/DemandaArriendo.php';
require_once __DIR__ . '/IntervencionesRecuperacion.php';
require_once __DIR__ . '/OfertaCobertura.php';
require_once __DIR__ . '/PromocionInmueble.php';
require_once __DIR__ . '/ReportePortales.php';
require_once __DIR__ . '/CaptacionesEventos.php';
require_once __DIR__ . '/CaptacionCalidad.php';
require_once __DIR__ . '/DescartesLlamadas.php';
require_once __DIR__ . '/HistoriaVentas.php';
require_once __DIR__ . '/MotivosCatalogo.php';
require_once __DIR__ . '/CalidadAtencion.php';
require_once __DIR__ . '/MotivosCierre.php';
require_once __DIR__ . '/ControlCierres.php';
require_once __DIR__ . '/NegociosCerrados.php';
require_once __DIR__ . '/MercadeoOportunidades.php';
require_once __DIR__ . '/CampanasMercadeo.php';
require_once __DIR__ . '/MediosOrigen.php';
require_once __DIR__ . '/RedReferidos.php';
require_once __DIR__ . '/RedSegmentos.php';
require_once __DIR__ . '/AvisosFachada.php';
require_once __DIR__ . '/ReporteCompetencias.php';
require_once __DIR__ . '/ReporteActualizacionesTickets.php';
require_once __DIR__ . '/ReporteClubPPH.php';
require_once __DIR__ . '/ReporteFondoClubPPH.php';
require_once __DIR__ . '/ReporteServiciosPublicos.php';
require_once __DIR__ . '/ReporteSemanal.php';
require_once __DIR__ . '/Barrios.php';
require_once __DIR__ . '/PlazosActualizacion.php';
require_once __DIR__ . '/ReportePendientesActualizacion.php';
require_once __DIR__ . '/HistorialAPI.php';
require_once __DIR__ . '/CompensacionSKC.php';
require_once __DIR__ . '/AuxServiciosLiquidacion.php';
require_once __DIR__ . '/MacroContexto.php';
require_once __DIR__ . '/ReporteFinanciero.php';
require_once __DIR__ . '/RespuestaCache.php';
require_once __DIR__ . '/CarteraApi.php';
require_once __DIR__ . '/MetasAprobadas.php';
require_once __DIR__ . '/ApiCatalogo.php';
require_once __DIR__ . '/ApiClaves.php';



$route  = isset($_GET['route']) ? trim($_GET['route'], "/") : '';
$method = $_SERVER['REQUEST_METHOD'];

// Permitir también acceso directo tipo index.php?route=presupuestos/list
if ($route === '' && isset($_GET['r'])) {
  $route = trim($_GET['r'], "/");
}

// Tokens de la API (ApiClaves.php): identifica quién llama y, según REPORTES_API_MODO, exige token o sesión.
ApiClaves::verificar($route, $method);

switch ($route) {
  // =======================
  // DOCUMENTACION DE LA API (ApiCatalogo.php)
  // Se genera de este archivo: al agregar o cambiar una ruta, la documentación cambia sola.
  // =======================
  case 'api/version':
    if ($method !== 'GET') method_not_allowed('GET');
    ApiCatalogo::responderVersion();
    break;

  case 'api/catalogo':
    if ($method !== 'GET') method_not_allowed('GET');
    ApiCatalogo::responderCatalogo();
    break;

  case 'api/docs':
    if ($method !== 'GET') method_not_allowed('GET');
    ApiCatalogo::responderDocs();
    break;

  case 'reportes/financiero':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteFinanciero::resumen();
    break;

  // =======================
  // AREAS
  // =======================
  case 'areas/list':
    if ($method !== 'GET') method_not_allowed('GET');
    Areas::listar();
    break;

  case 'areas/create':
    if ($method !== 'POST') method_not_allowed('POST');
    Areas::crear();
    break;

  case 'areas/update':
    if ($method !== 'POST') method_not_allowed('POST');
    Areas::actualizar();
    break;

  case 'areas/delete':
    if ($method !== 'POST') method_not_allowed('POST');
    Areas::eliminar();
    break;

  // =======================
  // CONTEXTO MACROECONOMICO
  // =======================
  case 'macro/schema/status':
    if ($method !== 'GET') method_not_allowed('GET');
    MacroContexto::schemaStatus();
    break;

  case 'macro/schema/setup':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::schemaSetup();
    break;

  case 'macro/indicadores/list':
    if ($method !== 'GET') method_not_allowed('GET');
    MacroContexto::listarIndicadores();
    break;

  case 'macro/indicadores/seed':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::seed();
    break;

  case 'macro/indicadores/update':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::actualizarIndicador();
    break;

  case 'macro/valores/list':
    if ($method !== 'GET') method_not_allowed('GET');
    MacroContexto::listarValores();
    break;

  case 'macro/valores/upsert':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::upsertValor();
    break;

  case 'macro/sync/indicator':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::syncIndicator();
    break;

  case 'macro/sync/all':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::syncAll();
    break;

  case 'macro/migrate/from-cartera':
    if ($method !== 'POST') method_not_allowed('POST');
    MacroContexto::migrateFromCartera();
    break;

  // =======================
  // TIPOS
  // =======================
  case 'tipos/list':
    if ($method !== 'GET') method_not_allowed('GET');
    Tipos::listar();
    break;
  case 'tipos/area':
    if ($method !== 'GET') method_not_allowed('GET');
    Tipos::listarPorArea();
    break;
  case 'tipos/create':
    if ($method !== 'POST') method_not_allowed('POST');
    Tipos::crear();
    break;

  case 'tipos/update':
    if ($method !== 'POST') method_not_allowed('POST');
    Tipos::actualizar();
    break;

  case 'tipos/delete':
    if ($method !== 'POST') method_not_allowed('POST');
    Tipos::eliminar();
    break;

  // =======================
  // PRESUPUESTOS
  // =======================
  case 'presupuestos/id':
    if ($method !== 'GET') method_not_allowed('GET');
    Presupuestos::getById();
    break;
  case 'presupuestos/list':
    if ($method !== 'GET') method_not_allowed('GET');
    Presupuestos::listar();
    break;
  case 'presupuestos/resumen-general':
    if ($method !== 'GET') method_not_allowed('GET');
    Presupuestos::resumenGeneral();
    break;
  case 'presupuestos/create':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::crear();
    break;
  case 'presupuestos/update':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::actualizar();
    break;

  case 'presupuestos/update-month':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::updateMonth();
    break;
  case 'presupuestos/update-multiple-months':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::updateMultipleMonths();
    break;
  case 'presupuestos/vincular':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::vincular();
    break;
  case 'presupuestos/delete':
    if ($method !== 'POST') method_not_allowed('POST');
    Presupuestos::eliminar();
    break;

  // Metas aprobadas por gerencia, con versiones (MetasAprobadas.php).
  case 'presupuestos/metas-aprobadas':
    if ($method !== 'GET') method_not_allowed('GET');
    MetasAprobadas::listar();
    break;
  case 'presupuestos/metas-aprobadas/aprobar':
    if ($method !== 'POST') method_not_allowed('POST');
    MetasAprobadas::aprobar();
    break;

  // =======================
  // PRESUPUESTOS – RESUMEN ANUAL
  // =======================
  case 'presupuestos/resumen':
    if ($method !== 'GET') method_not_allowed('GET');
    PresupuestosAnuales::listarResumen();
    break;

  case 'presupuestos/resumen/manual-create':
    if ($method !== 'POST') method_not_allowed('POST');
    PresupuestosAnuales::crearManual();
    break;

  case 'presupuestos/catalogo':
    if ($method !== 'GET') method_not_allowed('GET');
    CatalogoPresupuestos::listar();
    break;

  case 'presupuestos/catalogo/area-guardar':
    if ($method !== 'POST') method_not_allowed('POST');
    CatalogoPresupuestos::guardarArea();
    break;

  case 'presupuestos/catalogo/area-eliminar':
    if ($method !== 'POST') method_not_allowed('POST');
    CatalogoPresupuestos::eliminarArea();
    break;

  case 'presupuestos/catalogo/tipo-guardar':
    if ($method !== 'POST') method_not_allowed('POST');
    CatalogoPresupuestos::guardarTipo();
    break;

  case 'presupuestos/catalogo/tipo-eliminar':
    if ($method !== 'POST') method_not_allowed('POST');
    CatalogoPresupuestos::eliminarTipo();
    break;

  case 'presupuestos/resumen/manual-delete':
    if ($method !== 'POST') method_not_allowed('POST');
    PresupuestosAnuales::eliminarManual();
    break;

  case 'presupuestos/resumen/sync':
    if ($method !== 'POST') method_not_allowed('POST');
    PresupuestosAnuales::syncDesdeDetalle();
    break;

  // =======================
  // GESTIÓN INMOBILIARIA
  // =======================
  case 'gestion-inmobiliaria/list':
    if ($method !== 'GET') method_not_allowed('GET');
    GestionInmobiliaria::listar();
    break;

  case 'gestion-inmobiliaria/variables':
    if ($method !== 'GET') method_not_allowed('GET');
    GestionInmobiliaria::listarVariables();
    break;
  case 'gestion-inmobiliaria/tipos':
    if ($method !== 'GET') method_not_allowed('GET');
    GestionInmobiliaria::listarTipos();
    break;
  case 'gestion-inmobiliaria/years':
    if ($method !== 'GET') method_not_allowed('GET');
    GestionInmobiliaria::listarYears();
    break;
  case 'gestion-inmobiliaria/valores':
    if ($method !== 'GET') method_not_allowed('GET');
    GestionInmobiliaria::listarValores();
    break;
  case 'gestion-inmobiliaria/create':
    if ($method !== 'POST') method_not_allowed('POST');
    GestionInmobiliaria::crear();
    break;

  case 'gestion-inmobiliaria/update':
    if ($method !== 'POST') method_not_allowed('POST');
    GestionInmobiliaria::actualizar();
    break;

  case 'gestion-inmobiliaria/delete':
    if ($method !== 'POST') method_not_allowed('POST');
    GestionInmobiliaria::eliminar();
    break;

  //Pruebas
  case 'ejecucion/anual':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::anualGeneral();
    break;

  case 'ejecucion/mensual':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::mensual();
    break;

  case 'ejecucion/funcionarios':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::porFuncionario();
    break;
  case 'ejecucion/funcionario-mensual':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::mensualPorFuncionario();
    break;

  case 'ejecucion/sucursales':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::porSucursal();
    break;

  case 'ejecucion/semanas':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::porSemana();
    break;

  case 'ejecucion/tipos-catalogo':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::catalogoTipos();
    break;

  case 'ejecucion/tipos-config':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::configTipos();
    break;

  case 'ejecucion/visibilidad-tipos':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::visibilidadTipos();
    break;

  case 'ejecucion/visibilidad-tipos/save':
    if ($method !== 'POST') method_not_allowed('POST');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::saveConfigTipos();
    break;

  case 'ejecucion/tipos-config/save':
    if ($method !== 'POST') method_not_allowed('POST');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::saveConfigTipos();
    break;

  case 'ejecucion/snapshot-mes':
    if ($method !== 'GET') method_not_allowed('GET');
    require_once __DIR__ . '/Ejecucion.php';
    Ejecucion::snapshotMes();
    break;

  // =======================
  //      LLAMADAS
  // =======================
  case 'llamadas/estadisticas':
    if ($method !== 'GET') method_not_allowed('GET');
    // Trae series hasta hoy aunque el periodo esté cerrado: siempre 15 min.
    RespuestaCache::servir($route, false);
    Llamadas::estadisticas();
    break;

  // =======================
  // REPORTES PRE/CAPTACIONES
  // =======================
  case 'reportes/precaptaciones/proceso':
    if ($method !== 'GET') method_not_allowed('GET');
    PrecaptacionesProceso::estadisticas();
    break;
  case 'reportes/precaptaciones/conversion':
    if ($method !== 'GET') method_not_allowed('GET');
    PrecaptacionesConversion::estadisticas();
    break;
  case 'reportes/precaptaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePrecaptaciones::estadisticas();
    break;
  case 'reportes/colocaciones/indicadores':
    if ($method !== 'GET') method_not_allowed('GET');
    ColocacionesIndicadores::estadisticas();
    break;
  case 'reportes/captaciones/indicadores':
    if ($method !== 'GET') method_not_allowed('GET');
    CaptacionesIndicadores::estadisticas();
    break;
  case 'reportes/captaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCaptaciones::estadisticas();
    break;
  case 'reportes/actualizaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteActualizaciones::estadisticas();
    break;
  case 'reportes/despublicaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    $_GET['tipo'] = 'despublicaciones';
    ReporteActualizaciones::estadisticas();
    break;
  case 'reportes/oferta':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteOferta::estadisticas();
    break;
  case 'reportes/oferta/cobertura':
    if ($method !== 'GET') method_not_allowed('GET');
    OfertaCobertura::cobertura();
    break;
  case 'reportes/oferta/promocion':
    if ($method !== 'GET') method_not_allowed('GET');
    PromocionInmueble::promocion();
    break;
  case 'reportes/demanda/caracterizacion':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::caracterizacion();
    break;
  case 'reportes/demanda/territorio':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::territorio();
    break;
  case 'reportes/demanda/oferta':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::ofertaYSeguimiento();
    break;
  case 'reportes/mercadeo/medios':
    if ($method !== 'GET') method_not_allowed('GET');
    MediosOrigen::medios();
    break;
  case 'reportes/mercadeo/origenes':
    if ($method !== 'GET') method_not_allowed('GET');
    MediosOrigen::origenes();
    break;
  case 'reportes/mercadeo/campanas':
    if ($method !== 'GET') method_not_allowed('GET');
    CampanasMercadeo::reporte();
    break;
  case 'reportes/mercadeo/red-referidos/resumen':
    if ($method !== 'GET') method_not_allowed('GET');
    RedReferidos::reporte();
    break;
  case 'reportes/mercadeo/red-referidos/segmentos/catalogo':
    if ($method !== 'GET') method_not_allowed('GET');
    RedSegmentos::catalogo();
    break;
  case 'reportes/mercadeo/red-referidos/segmentos/consulta':
    if ($method !== 'GET') method_not_allowed('GET');
    RedSegmentos::consulta();
    break;
  case 'reportes/mercadeo/oportunidades':
    if ($method !== 'GET') method_not_allowed('GET');
    MercadeoOportunidades::oportunidades();
    break;
  case 'reportes/tickets/calidad':
    if ($method !== 'GET') method_not_allowed('GET');
    CalidadAtencion::calidadTareas();
    break;
  case 'reportes/tickets/motivos':
    if ($method !== 'GET') method_not_allowed('GET');
    MotivosCierre::reporte();
    break;
  case 'reportes/negocios/cerrados':
    if ($method !== 'GET') method_not_allowed('GET');
    NegociosCerrados::reporte();
    break;
  case 'reportes/negocios/recaudos':
    if ($method !== 'GET') method_not_allowed('GET');
    RecuperacionMercadeo::listar();
    break;
  case 'reportes/negocios/recaudos/registrar':
    if ($method !== 'POST') method_not_allowed('POST');
    RecuperacionMercadeo::registrar();
    break;
  case 'reportes/tickets/control-cierres':
    if ($method !== 'GET') method_not_allowed('GET');
    ControlCierres::reporte();
    break;
  case 'reportes/encuestas':
    if ($method !== 'GET') method_not_allowed('GET');
    CalidadAtencion::encuestas();
    break;
  case 'reportes/captaciones/eventos':
    if ($method !== 'GET') method_not_allowed('GET');
    CaptacionesEventos::eventos();
    break;
  case 'reportes/ventas/historia':
    if ($method !== 'GET') method_not_allowed('GET');
    HistoriaVentas::reporte();
    break;
  case 'reportes/captaciones/calidad':
    if ($method !== 'GET') method_not_allowed('GET');
    CaptacionCalidad::reporte();
    break;
  case 'reportes/portales/conciliacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::conciliacion();
    break;
  case 'reportes/portales/anuncios':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::anuncios();
    break;
  case 'reportes/portales/lectura':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::lectura();
    break;
  case 'reportes/portales/cupos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::cupos();
    break;
  case 'reportes/llamadas/descartes':
    if ($method !== 'GET') method_not_allowed('GET');
    DescartesLlamadas::reporte();
    break;
  case 'reportes/portales/visitas':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::visitas();
    break;
  case 'reportes/portales/origen':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::origen();
    break;
  case 'reportes/portales/resultados':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePortales::resultados();
    break;
  case 'reportes/avisos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteAvisos::estadisticas();
    break;
  case 'reportes/tickets':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteTickets::estadisticas();
    break;
  case 'reportes/tickets/cerrar':
    if ($method !== 'POST') method_not_allowed('POST');
    ReporteTickets::cerrarTicket();
    break;
  case 'reportes/tickets/conversion':
    if ($method !== 'GET') method_not_allowed('GET');
    RespuestaCache::servir($route);
    ReporteTickets::conversion();
    break;
  // Recorrido de cada búsqueda de arriendo (DemandaArriendo.php): siempre pide token o sesión y no usa caché
  // (la respuesta depende de quién consulta).
  case 'reportes/tickets/conversion/detalle':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::detalle();
    break;
  case 'reportes/tickets/conversion/eventos':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::eventos();
    break;
  case 'reportes/tickets/conversion/tiempos':
    if ($method !== 'GET') method_not_allowed('GET');
    DemandaArriendo::tiempos();
    break;
  case 'reportes/tickets/intervenciones':
    if ($method !== 'GET') method_not_allowed('GET');
    IntervencionesRecuperacion::listar();
    break;
  case 'reportes/tickets/intervenciones/registrar':
    if ($method !== 'POST') method_not_allowed('POST');
    IntervencionesRecuperacion::registrar();
    break;
  case 'reportes/seguimiento-tickets':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSeguimientoTickets::estadisticas();
    break;
  case 'reportes/log-llamadas':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteLogLlamadas::estadisticas();
    break;
  case 'reportes/estudios-aseguradoras':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteEstudiosAseguradoras::estadisticas();
    break;
  case 'reportes/contratos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteContratos::estadisticas();
    break;
  case 'reportes/contratos/ocupaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteContratosMovimientos::ocupaciones();
    break;
  case 'reportes/contratos/desocupaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteContratosMovimientos::desocupaciones();
    break;
  case 'reportes/contratos/consolidacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteContratosMovimientos::consolidacion();
    break;
  case 'reportes/contratos/consolidacion/actualizar-pendientes':
    if ($method !== 'POST') method_not_allowed('POST');
    ReporteContratosMovimientos::actualizarPendientesConsolidacion();
    break;
  case 'reportes/cotizaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCotizaciones::estadisticas();
    break;
  case 'reportes/mantenimiento':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteMantenimiento::estadisticas();
    break;

  case 'reportes/mantenimiento/gastos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteMantenimiento::gastos();
    break;
  case 'reportes/casos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCasos::estadisticas();
    break;
  case 'reportes/reparacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteReparacion::estadisticas();
    break;
  case 'reportes/retencion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteRetencion::estadisticas();
    break;
  case 'reportes/cobro':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCobro::estadisticas();
    break;
  case 'reportes/citas':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCitas::estadisticas();
    break;
  case 'reportes/competencias':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteCompetencias::estadisticas();
    break;
  case 'reportes/tickets/actualizaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteActualizacionesTickets::estadisticas();
    break;
  case 'reportes/club-pph':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteClubPPH::estadisticas();
    break;
  case 'reportes/fondo-club-pph':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteFondoClubPPH::estadisticas();
    break;
  case 'reportes/servicios-publicos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteServiciosPublicos::estadisticas();
    break;
  case 'reportes/avisos-en-fachada':
  case 'reportes/avisos-en-fachada/filtros':
    if ($method !== 'GET') method_not_allowed('GET');
    // Extract the sub-route
    $_GET['action'] = 'estadisticas'; // default
    if (strpos($route, '/filtros') !== false) $_GET['action'] = 'filtros';
    include __DIR__ . '/ReporteAvisosEnFachada.php';
    break;

  case 'reportes/avisos-en-fachada/listar':
    if ($method !== 'GET') method_not_allowed('GET');
    // Con detalle=1: identificadores, fechas, ruta maestra y ejecutada, qué falta y paginación (AvisosFachada).
    if ((string) param('detalle', '0') === '1') {
      AvisosFachada::listar();
      break;
    }
    $_GET['action'] = 'listar';
    include __DIR__ . '/ReporteAvisosEnFachada.php';
    break;

  case 'reportes/avisos-en-fachada/rendimiento':
    if ($method !== 'GET') method_not_allowed('GET');
    AvisosFachada::rendimiento();
    break;

  case 'reportes/pendientes-actualizacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePendientesActualizacion::estadisticas();
    break;
  case 'reportes/pendientes-actualizacion/listar':
    if ($method !== 'GET') method_not_allowed('GET');
    ReportePendientesActualizacion::listar();
    break;

  // =======================
  // REPORTE SEMANAL
  // =======================
  case 'reporte-semanal/tickets-por-funcionario':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::ticketsPorFuncionario();
    break;
  case 'reporte-semanal/precaptaciones-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::precaptacionesArriendo();
    break;
  case 'reporte-semanal/precaptaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::precaptacionesArriendo();
    break;
  case 'reporte-semanal/actualizaciones-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::actualizacionesArriendo();
    break;
  case 'reporte-semanal/actualizaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::actualizacionesArriendo();
    break;
  case 'reporte-semanal/retoques-avisos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::retoquesAvisos();
    break;
  case 'reporte-semanal/retoques-detalle':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::retoquesDetalle();
    break;
  case 'reporte-semanal/avisos-nuevos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::avisosNuevos();
    break;
  case 'reporte-semanal/avisos-nuevos-detalle':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::avisosNuevosDetalle();
    break;
  case 'reporte-semanal/captaciones-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::captacionesArriendo();
    break;
  case 'reporte-semanal/captaciones':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::captacionesArriendo();
    break;
  case 'reporte-semanal/captaciones-detalle':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::captacionesDetalle();
    break;
  case 'reporte-semanal/llamadas-totales-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::llamadasTotalesArriendo();
    break;
  case 'reporte-semanal/llamadas-totales':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::llamadasTotalesArriendo();
    break;
  case 'reporte-semanal/llamadas-captacion-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::llamadasCaptacionArriendo();
    break;
  case 'reporte-semanal/llamadas-captacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::llamadasCaptacionArriendo();
    break;
  case 'reporte-semanal/tickets-captacion-arriendo':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::ticketsCaptacionArriendo();
    break;
  case 'reporte-semanal/tickets-captacion':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::ticketsCaptacionArriendo();
    break;
  case 'reporte-semanal/auditoria-avisos-nuevos':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::auditoritaAvisosNuevos();
    break;
  case 'reporte-semanal/seguimiento-tickets':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::seguimientoTickets();
    break;
  case 'reporte-semanal/corregir-seguimiento-empleado':
    if ($method !== 'POST') method_not_allowed('POST');
    ReporteSemanal::corregirSeguimientoEmpleado();
    break;
  case 'reporte-semanal/cotizaciones-inmuebles':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::cotizacionesInmuebles();
    break;
  case 'reporte-semanal/club-pph':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::clubPPH();
    break;
  case 'reporte-semanal/contratos-arrendamiento':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::contratosArrendamiento();
    break;
  case 'reporte-semanal/estudios-aseguradoras':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::estudiosAseguradoras();
    break;
  case 'reporte-semanal/debug':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::debug();
    break;
  case 'reporte-semanal/diagnostico':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteSemanal::diagnostico();
    break;

  // =======================
  // FUNCIONARIOS
  // =======================
  case 'funcionarios/list':
    if ($method !== 'GET') method_not_allowed('GET');
    Funcionarios::listarActivos();
    break;
  case 'funcionarios/reporte-config':
    if ($method !== 'GET') method_not_allowed('GET');
    Funcionarios::reporteConfig();
    break;
  case 'funcionarios/reporte-config/save':
    if ($method !== 'POST') method_not_allowed('POST');
    Funcionarios::guardarReporteConfig();
    break;
  case 'funcionarios/cargos':
    if ($method !== 'GET') method_not_allowed('GET');
    Funcionarios::listarCargos();
    break;
  case 'acceso/enlace':
    if ($method !== 'POST') method_not_allowed('POST');
    AccesoReportes::enlace();
    break;
  case 'acceso/estado':
    if ($method !== 'GET') method_not_allowed('GET');
    AccesoReportes::estado();
    break;
  case 'acceso/config':
    if ($method !== 'GET') method_not_allowed('GET');
    AccesoReportes::config();
    break;
  case 'acceso/config/save':
    if ($method !== 'POST') method_not_allowed('POST');
    AccesoReportes::guardar();
    break;
  case 'funcionarios/others-apps/login':
    if ($method !== 'POST') method_not_allowed('POST');
    Funcionarios::loginOthersApps();
    break;
  case 'funcionarios/globales':
    if ($method !== 'GET') method_not_allowed('GET');
    Funcionarios::listarGlobales();
    break;
  case 'funcionarios/globales/save':
    if ($method !== 'POST') method_not_allowed('POST');
    Funcionarios::guardarGlobal();
    break;
  case 'funcionarios/globales/delete':
    if ($method !== 'POST') method_not_allowed('POST');
    Funcionarios::eliminarGlobal();
    break;
  // =======================
  // HISTORIAL
  // =======================
  case 'historial':
    if ($method !== 'GET') method_not_allowed('GET');
    $historialApi = new HistorialAPI();
    $historialTipo = isset($_GET['tipo']) ? $_GET['tipo'] : 'avisos';
    switch ($historialTipo) {
      case 'avisos':
        $historialApi->avisos();
        break;
      case 'actualizaciones':
        $historialApi->actualizaciones();
        break;
      case 'tickets':
        $historialApi->tickets();
        break;
      case 'pendientes_revisiones':
        $historialApi->pendientesRevisiones();
        break;
      default:
        json(['success' => false, 'message' => 'Tipo inválido. Use: avisos, actualizaciones, tickets, pendientes_revisiones'], 400);
    }
    break;

  case 'historial/live':
    if ($method !== 'GET') method_not_allowed('GET');
    $historialApi = new HistorialAPI();
    $historialApi->live();
    break;

  // =======================
  // COMPENSACION SKC
  // =======================
  case 'compensacion/calcular':
    if ($method !== 'POST') method_not_allowed('POST');
    CompensacionSKC::calcular();
    break;

  case 'compensacion/datos-consultor':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::datosFuncionario();
    break;

  case 'compensacion/variables':
    if ($method === 'GET') {
      CompensacionSKC::getVariables();
    } elseif ($method === 'POST') {
      CompensacionSKC::saveVariables();
    } else {
      method_not_allowed('GET, POST');
    }
    break;

  case 'compensacion/resultado':
    if ($method !== 'POST') method_not_allowed('POST');
    CompensacionSKC::saveResultado();
    break;

  case 'compensacion/historial':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::getHistorial();
    break;

  case 'compensacion/informe-anual':
  case 'compensacion/resumen':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::getInformeAnual();
    break;

  case 'compensacion/resultado-pdf':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::serveResultadoPdf();
    break;

  case 'compensacion/base-real':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::baseRealConsultor();
    break;

  case 'compensacion/servicios-arrendatario-indicadores':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::serviciosArrendatarioIndicadores();
    break;

  case 'compensacion/parametros':
    if ($method === 'GET') {
      CompensacionSKC::getParametros();
    } elseif ($method === 'POST') {
      CompensacionSKC::saveParametros();
    } else {
      method_not_allowed('GET, POST');
    }
    break;

  case 'compensacion/revisiones-stats':
    if ($method !== 'GET') method_not_allowed('GET');
    CompensacionSKC::getRevisionesStats();
    break;

  case 'compensacion/administracion-mantenimiento':
    if ($method !== 'GET') method_not_allowed('GET');
    ReporteMantenimiento::administracionGanada();
    break;

  case 'compensacion/aux-servicios-configuracion':
    if ($method !== 'GET') method_not_allowed('GET');
    AuxServiciosLiquidacion::getConfiguracion();
    break;

  case 'compensacion/aux-servicios-escalas':
    if ($method !== 'GET') method_not_allowed('GET');
    AuxServiciosLiquidacion::getEscalas();
    break;

  case 'compensacion/aux-servicios-liquidacion':
    if ($method === 'GET') {
      AuxServiciosLiquidacion::liquidar();
    } elseif ($method === 'POST') {
      AuxServiciosLiquidacion::saveLiquidacion();
    } else {
      method_not_allowed('GET, POST');
    }
    break;

  case 'compensacion/aux-servicios-historial':
    if ($method !== 'GET') method_not_allowed('GET');
    AuxServiciosLiquidacion::getHistorial();
    break;

  case 'compensacion/aux-servicios-pdf':
    if ($method !== 'GET') method_not_allowed('GET');
    AuxServiciosLiquidacion::servePdf();
    break;

  case 'compensacion/regenerar-snapshot-tickets':
    if ($method !== 'POST' && $method !== 'GET') method_not_allowed('GET, POST');
    CompensacionSKC::regenerarSnapshotTickets();
    break;

  case 'compensacion/regenerar-snapshot-operativo':
    if ($method !== 'POST' && $method !== 'GET') method_not_allowed('GET, POST');
    CompensacionSKC::regenerarSnapshotOperativo();
    break;

  case 'compensacion/regenerar-snapshot-avisos':
    if ($method !== 'POST' && $method !== 'GET') method_not_allowed('GET, POST');
    CompensacionSKC::regenerarSnapshotAvisos();
    break;

  case 'compensacion/regenerar-snapshot-actualizaciones':
    if ($method !== 'POST' && $method !== 'GET') method_not_allowed('GET, POST');
    CompensacionSKC::regenerarSnapshotActualizaciones();
    break;

  case 'compensacion/regenerar-snapshot-revisiones':
    if ($method !== 'POST' && $method !== 'GET') method_not_allowed('GET, POST');
    CompensacionSKC::regenerarSnapshotRevisiones();
    break;

  case 'barrios/poligonos':
    if ($method !== 'GET') method_not_allowed('GET');
    BarriosMapa::reporte();
    break;
  case 'barrios/listar':
    if ($method !== 'GET') method_not_allowed('GET');
    Barrios::listar();
    break;

  default:
    json([
      "error"   => true,
      "message" => "Ruta no encontrada",
      "route"   => $route,
    ], 404);
}
