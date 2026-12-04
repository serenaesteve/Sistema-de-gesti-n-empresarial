<?php
// Guarda una copia del ERP principal, en el mismo formato JSON que se restaura desde Sistema, y de la base de
// datos de cada cuenta. Hay una por día de la semana: cada una sustituye a la de hace siete días.
//
//   30 3 * * * php /var/www/erp/scripts/copia-diaria.php > /dev/null 2>&1
//
// Opciones: --sqlite=ruta --instalacion=ruta (pruebas automáticas)

$opciones = getopt('', ['sqlite:', 'instalacion:']);
if (isset($opciones['sqlite'])) putenv('ERP_SQLITE=' . $opciones['sqlite']);
if (isset($opciones['instalacion'])) putenv('ERP_INSTALACION=' . $opciones['instalacion']);
require __DIR__ . '/comun.php';

try {
  [$pdo, $config] = arrancar($config, $esquema);
  $ruta = carpetaCopias() . '/diaria-' . date('N') . '.json';
  $texto = json_encode(datosCopia($pdo, $config, $esquema), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  // Primero a un archivo aparte y sin permisos para otros usuarios: incluye las huellas de las contraseñas
  $temporal = "$ruta.tmp";
  if (file_put_contents($temporal, $texto) === false || !chmod($temporal, 0640) || !rename($temporal, $ruta)) throw new RuntimeException("No se pudo escribir $ruta");

  // Las cuentas, en una carpeta por día; las que ya no existen desaparecen de la copia
  $carpeta = carpetaCopias() . '/cuentas-' . date('N');
  if (!is_dir($carpeta) && !mkdir($carpeta, 0750)) throw new RuntimeException("No se pudo crear $carpeta");
  array_map('unlink', glob("$carpeta/*.sqlite"));
  $cuentas = glob(carpetaCuentas() . '/*.sqlite');
  foreach ($cuentas as $cuenta) abrirSqlite($cuenta)->prepare('VACUUM INTO ?')->execute(["$carpeta/" . basename($cuenta)]);

  echo '✓ Copia guardada en ' . basename($ruta) . ' (' . round(strlen($texto) / 1024) . ' KB) y ' . count($cuentas) . " cuentas\n";
} catch (Throwable $e) {
  fwrite(STDERR, "✗ {$e->getMessage()}\n");
  exit(1);
}
