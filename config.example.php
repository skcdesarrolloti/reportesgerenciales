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

// Tokens de esta API (ApiClaves.php). Uno por sistema que llama de servidor a servidor, mínimo 32 caracteres
// (php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"). Cada sistema pone el suyo en su configuración:
// cartera en db.md (reportes_token = ...), los paneles en su .env (REPORTES_API_TOKEN=...).
define('REPORTES_API_TOKENS', 'cartera=CAMBIAR,panel comercial=CAMBIAR,panel inmobiliario=CAMBIAR');
// abierta | registrar (por defecto: no exige, anota quién llama) | exigir_escritura | exigir. Ver ApiClaves.php.
define('REPORTES_API_MODO', 'registrar');

// API de cartera (CarteraApi.php): Compensación y reportes/financiero la usan antes que la base de datos de cartera.
// La misma clave va en cartera, en su db.md, como «reportes_clave = ...». Mínimo 24 caracteres.
// Vacía = no se usa la API y se sigue leyendo la base de datos de cartera.
define('CARTERA_API_CLAVE', '');
// define('CARTERA_API_URL', 'https://finanzas.skcinmobiliaria.com/public/api/reportes/index.php');

// Acceso por cargos (AccesoReportes.php). Clave secreta compartida con los paneles comercial e inmobiliario
// (en ellos va como REPORTES_ENLACE_SECRET en su .env). Mínimo 32 caracteres. Vacía = acceso apagado (todo visible).
define('REPORTES_ENLACE_SECRET', '');
// id_empleado que siempre administran la visibilidad (además de los cargos marcados como administradores).
define('REPORTES_ACCESO_ADMINS', '');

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
