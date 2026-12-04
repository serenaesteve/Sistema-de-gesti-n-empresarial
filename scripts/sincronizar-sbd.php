<?php
// Sincroniza con SBD cada empresa que tenga una base conectada (datos/integraciones.json). Lo lanza cron cada noche;
// también se puede hacer a mano desde Integraciones → «Sincronizar ahora».
//
//   15 4 * * * www-data php /var/www/erp/scripts/sincronizar-sbd.php > /dev/null 2>&1
//
// Opciones: --sqlite=ruta --instalacion=ruta --integraciones=ruta (pruebas automáticas)

$opciones = getopt('', ['sqlite:', 'instalacion:', 'integraciones:']);
if (isset($opciones['sqlite'])) putenv('ERP_SQLITE=' . $opciones['sqlite']);
if (isset($opciones['instalacion'])) putenv('ERP_INSTALACION=' . $opciones['instalacion']);
if (isset($opciones['integraciones'])) putenv('ERP_INTEGRACIONES=' . $opciones['integraciones']);
require __DIR__ . '/comun.php';
$config['integraciones'] = getenv('ERP_INTEGRACIONES') ?: null;

$GLOBALS['config_erp'] = conInstalacion($config);
$ruta = archivoIntegraciones();
$cuentas = is_readable($ruta) ? array_keys(json_decode((string)file_get_contents($ruta), true)['sbd'] ?? []) : [];
if (!$cuentas) exit("Ninguna empresa tiene SBD conectado ($ruta)\n");

$fallos = 0;
foreach ($cuentas as $cuenta) {
  try {
    [$pdo, , $esquemaEmpresa] = abrirEmpresa($config, $esquema, $cuenta === 'principal' ? null : $cuenta);
    $GLOBALS['usuario_actual'] = ['id' => 0, 'nombre' => 'Tarea nocturna', 'rol' => 'admin'];
    $r = sincronizarSbd($pdo, $esquemaEmpresa, 'cron');
    echo "✓ $cuenta: {$r['total']} filas en {$r['ms']} ms\n";
  } catch (Throwable $e) {
    $fallos++;
    fwrite(STDERR, "✗ $cuenta: {$e->getMessage()}\n");
  }
}
exit($fallos ? 1 : 0);
