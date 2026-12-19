<?php
// config.example.php: copia este archivo como config.php y pon los datos reales.
// config.php NO se sube a git (está en .gitignore).
// Configuración de conexión a la base de datos de WordPress.
// Ajusta estas constantes según tu hosting.

define('DB_HOST', 'CAMBIAR');
define('DB_NAME', 'CAMBIAR');
define('DB_USER', 'CAMBIAR');
define('DB_PASS', 'CAMBIAR');

define('FINANZAS_DB_HOST', 'CAMBIAR');
define('FINANZAS_DB_USER', 'CAMBIAR');
define('FINANZAS_DB_PASS', 'CAMBIAR');
define('FINANZAS_DB_NAME', 'CAMBIAR');
define('FINANZAS_DB_PORT', 3306);



// Conexiones de compensación/cartera y legacy (antes estaban escritas en el código).
define('FINANZAS_MD_DB_HOST', 'CAMBIAR');
define('FINANZAS_MD_DB_USER', 'CAMBIAR');
define('FINANZAS_MD_DB_PASS', 'CAMBIAR');
define('FINANZAS_MD_DB_NAME', 'CAMBIAR');
define('CARTERA_DB_HOST', 'CAMBIAR');
define('CARTERA_DB_USER', 'CAMBIAR');
define('CARTERA_DB_PASS', 'CAMBIAR');
define('CARTERA_DB_NAME', 'CAMBIAR');
define('CARTERA_IPV4_DB_HOST', 'CAMBIAR');
define('CARTERA_IPV4_DB_USER', 'CAMBIAR');
define('CARTERA_IPV4_DB_PASS', 'CAMBIAR');
define('CARTERA_IPV4_DB_NAME', 'CAMBIAR');
define('LEGACY_DB_USER', 'CAMBIAR');
define('LEGACY_DB_PASS', 'CAMBIAR');
define('LEGACY_DB_NAME', 'CAMBIAR');

// Token único de la API (ApiClaves.php), mínimo 32 caracteres: php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
// El MISMO valor va en cartera (db.md: reportes_token = ...) y en los dos paneles (.env: REPORTES_API_TOKEN=...).
// Sirve en los dos sentidos: los demás lo envían a reportes y reportes lo envía a cartera.
define('REPORTES_API_TOKEN', '');
// abierta | registrar (por defecto: no exige, anota quién llama) | exigir_escritura | exigir. Ver ApiClaves.php.
// exigir* necesita REPORTES_ENLACE_SECRET (sesión del navegador); sin él se aplica registrar.
define('REPORTES_API_MODO', 'registrar');

// API de cartera (CarteraApi.php): Compensación y reportes/financiero la usan antes que la base de datos de cartera.
// Usa REPORTES_API_TOKEN; CARTERA_API_CLAVE solo si se quiere una clave distinta (en cartera: reportes_clave).
// Sin token = no se usa la API y se sigue leyendo la base de datos de cartera.
// define('CARTERA_API_CLAVE', '');
// define('CARTERA_API_URL', 'https://finanzas.skcinmobiliaria.com/public/api/reportes/index.php');

// Acceso por cargos (AccesoReportes.php). Clave secreta compartida con los paneles comercial e inmobiliario
// (en ellos va como REPORTES_ENLACE_SECRET en su .env). Mínimo 32 caracteres. Vacía = acceso apagado (todo visible).
define('REPORTES_ENLACE_SECRET', '');
// id_empleado que siempre administran la visibilidad (además de los cargos marcados como administradores).
define('REPORTES_ACCESO_ADMINS', '');

// Demanda de arriendo (DemandaArriendo.php: reportes/tickets/conversion/detalle, /eventos, /tiempos). Todo opcional.
// Enlace a la tarea en el panel comercial ({id} = _ID de la tarea), el mismo de StaffTaskLink::openUrl del panel.
// Pide la sesión del panel. Sin él, enlace_historial sale null.
// define('REPORTES_URL_TAREA_COMERCIAL', 'https://sucasainmobiliaria.com.co/dashboard-comercial/public/index.php?tab=abiertos&ticket_id={id}&abrir_tarea={id}');
// Clave del seudónimo del contacto (16+ caracteres). Sin ella se deriva de la base; si cambia, cambian todos los seudónimos.
// define('REPORTES_SEUDONIMO_CLAVE', '');
// Plazo en días hábiles por tramo, en JSON (sin él solo primer_intento tiene límite, el de Vencimientos de Arriendo).
// define('REPORTES_LIMITES_TRAMOS', '{"primera_respuesta": 2, "cotizacion": 3}');
// IA autorizadas a registrar intervenciones de recuperación (POST reportes/tickets/intervenciones/registrar), separadas por coma.
// Sin esta constante, solo un supervisor (id_empleado) puede registrarlas.
// define('REPORTES_AGENTES_IA', 'asistente-comercial');

// Prefijo de las tablas de WordPress (ej: wp_)
define('DB_PREFIX', 'wp_');

/**
 * Retorna una instancia singleton de mysqli.
 */
function db()
{
  static $conn = null;

  if ($conn === null) {
    $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
      header('Content-Type: application/json; charset=utf-8');
      http_response_code(500);
      echo json_encode([
        "error"   => true,
        "message" => "Error de conexión a la base de datos",
        "detail"  => $conn->connect_error,
      ], JSON_UNESCAPED_UNICODE);
      exit;
    }
    $conn->set_charset("utf8mb4");
  }

  return $conn;
}
