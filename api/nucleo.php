<?php
// Respuestas y errores comunes a la API y al instalador por terminal.

// Los errores previstos se lanzan como excepción: así una transacción abierta se deshace
// antes de responder (ver crud()).
final class ErrorApi extends Exception {
  public function __construct(string $mensaje, int $codigo, public readonly array $errores = []) {
    parent::__construct($mensaje, $codigo);
  }
}

function responder(mixed $datos, int $codigo = 200): never {
  http_response_code($codigo);
  echo json_encode(['ok' => true, 'datos' => $datos], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function fallar(string $mensaje, int $codigo, array $errores = []): never {
  throw new ErrorApi($mensaje, $codigo, $errores);
}

// Fecha de hoy (aaaa-mm-dd). Los scripts que cargan historial (empresa/lluerna/cargar.php) la cambian para que lo que
// el ERP fecha solo (valores por defecto, procesos) lleve la fecha de cada operación y no la del día de la carga.
function hoy(): string {
  return $GLOBALS['fecha_simulada'] ?? date('Y-m-d');
}
