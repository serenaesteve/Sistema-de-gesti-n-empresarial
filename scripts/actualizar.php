<?php
// Aplica las migraciones pendientes desde la terminal, igual que el botón «Actualizar» de administración:
// copia de seguridad en datos/copias/ y todas las migraciones en una transacción (SQLite).
//
//   sudo -u www-data php /var/www/erp/scripts/actualizar.php
//
// Opciones: --sqlite=ruta --instalacion=ruta (pruebas automáticas)

$opciones = getopt('', ['sqlite:', 'instalacion:']);
if (isset($opciones['sqlite'])) putenv('ERP_SQLITE=' . $opciones['sqlite']);
if (isset($opciones['instalacion'])) putenv('ERP_INSTALACION=' . $opciones['instalacion']);
require __DIR__ . '/comun.php';

try {
  $config = conInstalacion($config);
  if ($config['instalacion'] === null) throw new RuntimeException('El ERP no está instalado.');
  $pdo = conectar($config, $esquema);
  asegurarTablaMigraciones($pdo);
  $pendientes = migracionesPendientes($pdo);
  if (!$pendientes) exit("✓ No hay migraciones pendientes (v" . ($config['instalacion']['version'] ?? '?') . ")\n");
  $GLOBALS['usuario_actual'] = ['id' => 0, 'nombre' => 'Actualización por terminal', 'rol' => 'admin'];
  $resultado = actualizar($pdo, $config, $esquema);
  echo "✓ {$resultado['desde']} → {$resultado['hasta']}: " . implode(', ', $resultado['aplicadas']) . "\n  Copia: datos/copias/{$resultado['copia']}\n";
} catch (Throwable $e) {
  fwrite(STDERR, "✗ {$e->getMessage()}\n");
  exit(1);
}
