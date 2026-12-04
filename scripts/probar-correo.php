<?php
// Manda un correo de prueba con la configuración de datos/correo.json.
//
//   php scripts/probar-correo.php destino@ejemplo.es

require __DIR__ . '/comun.php';

$destino = $argv[1] ?? '';
$correo = configCorreo();
if (!$correo) {
  fwrite(STDERR, "✗ No hay configuración de correo en " . rutaCorreo() . "\n");
  exit(1);
}
try {
  enviarCorreo($correo, $destino, 'Correo de prueba del ERP', "Si lees esto, el ERP ya puede enviar correos.\n\n{$correo['url']}\n");
  echo "✓ Correo enviado a $destino desde {$correo['remitente']}\n";
} catch (Throwable $e) {
  fwrite(STDERR, "✗ {$e->getMessage()}\n");
  exit(1);
}
