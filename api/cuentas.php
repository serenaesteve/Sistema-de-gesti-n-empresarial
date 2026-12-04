<?php
// Cada cuenta creada desde el acceso (rol «equipo») trabaja en su propia base de datos SQLite, en datos/cuentas/.
// Se aísla así, y no filtrando por usuario en cada consulta, para que un filtro olvidado no pueda enseñar datos
// ajenos: desde esa conexión no existen. El ERP principal (usuarios, administración) está en otra base de datos.

const PAGINAS_POR_CUENTA = 12800;   // 50 MB con páginas de 4 KB: una cuenta no puede llenar el disco

function carpetaCuentas(): string {
  return dirname(rutaInstalacion()) . '/cuentas';
}

// Con la fecha de instalación y de alta en el nombre: si se reinstala y se repite un id, no hereda los datos de nadie.
function rutaCuenta(PDO $general, array $config, int $id): string {
  $consulta = $general->prepare('SELECT creado FROM usuarios WHERE id = ?');
  $consulta->execute([$id]);
  return carpetaCuentas() . '/' . hash('sha256', $id . '|' . $consulta->fetchColumn() . '|' . ($config['instalacion']['fecha'] ?? '')) . '.sqlite';
}

// Abre la base de datos de la cuenta y la prepara si hace falta. Devuelve la conexión y la configuración que apunta a ella,
// para que cualquier otra conexión de esta petición (consultas de solo lectura…) tampoco pueda llegar al ERP principal.
function conectarCuenta(PDO $general, array $config, array $esquema, array $usuario): array {
  $carpeta = carpetaCuentas();
  if (!is_dir($carpeta) && !mkdir($carpeta, 0750, true) && !is_dir($carpeta)) throw new RuntimeException('No se pudo crear la carpeta datos/cuentas/.');
  $ruta = rutaCuenta($general, $config, $usuario['id']);
  $config = ['motor' => 'sqlite', 'sqlite' => $ruta] + $config;

  // Al entrar por primera vez llegan varias peticiones a la vez: solo una prepara la base de datos
  $cerrojo = fopen("$ruta.lock", 'c');
  flock($cerrojo, LOCK_EX);
  try {
    $pdo = abrirSqlite($ruta);
    $pdo->exec('PRAGMA max_page_count = ' . PAGINAS_POR_CUENTA);
    if (!columnas($pdo, 'ajustes')) {
      $pdo->beginTransaction();
      crearTablas($pdo, $esquema);
      guardarAjuste($pdo, 'empresa', ['nombre' => $usuario['nombre'], 'nif' => '', 'direccion' => '', 'email' => $usuario['email']]);
      $pdo->commit();
    }
    aplicarMigraciones($pdo, $config, $esquema, false);
  } finally {
    flock($cerrojo, LOCK_UN);
    fclose($cerrojo);
  }
  return [$pdo, $config];
}

// Lo que se abre al entrar en una cuenta: su base de datos, sus ajustes y lo que ha adaptado esa empresa.
// Deja preparados los globales que usa la API; la carpeta de extracciones y la dirección pública de los
// formularios también son de la cuenta. Devuelve [$pdo, $config, $ajustes, $esquemaBase, $esquema].
function entrarEnCuenta(PDO $general, array $config, array $esquemaBase, array $ajustesGenerales, array $catalogo, array $usuario): array {
  [$pdo, $config] = conectarCuenta($general, $config, $esquemaBase, $usuario);
  $ajustes = ['modulos' => $ajustesGenerales['modulos']] + leerAjustes($pdo, $config, $catalogo);
  $config = aplicarAjustes($config, $esquemaBase, $ajustes);
  $esquema = personalizarEsquema($pdo, $esquemaBase);   // lo adaptado por esta empresa, no lo del ERP principal
  $prefijo = prefijoCuenta($config['sqlite']);
  $GLOBALS['modulos_activos'] = $ajustes['modulos'];
  $GLOBALS['iva_general'] = (int)$config['empresa']['iva'];
  $GLOBALS['config_erp'] = $config;
  $GLOBALS['marca_empresa'] = $ajustes['marca'];
  $GLOBALS['carpeta_extracciones'] = carpetaCuentas() . "/extracciones/$prefijo";
  $GLOBALS['prefijo_formularios'] = "$prefijo-";
  return [$pdo, $config, $ajustes, $esquemaBase, $esquema];
}

// Las 12 primeras cifras del nombre del archivo: identifican la cuenta en las direcciones públicas sin dar su id ni su email
function prefijoCuenta(string $ruta): string {
  return substr(basename($ruta, '.sqlite'), 0, 12);
}

// La cuenta dueña de un prefijo, para los formularios públicos (que llegan sin sesión), o null
function cuentaDePrefijo(PDO $general, array $config, string $prefijo): ?array {
  foreach ($general->query("SELECT id, nombre, email, rol FROM usuarios WHERE rol = 'equipo'")->fetchAll() as $fila) {
    $ruta = rutaCuenta($general, $config, (int)$fila['id']);
    if (prefijoCuenta($ruta) === $prefijo && is_file($ruta)) return ['id' => (int)$fila['id']] + $fila + ['permisos' => null];
  }
  return null;
}

// Todo lo que es de una cuenta en el disco. Se calcula antes de borrar al usuario, porque la ruta sale de su fecha de alta.
function archivosCuenta(PDO $general, array $config, int $id): array {
  $ruta = rutaCuenta($general, $config, $id);
  return ['archivos' => [$ruta, "$ruta.lock", "$ruta-journal"], 'carpeta' => carpetaCuentas() . '/extracciones/' . prefijoCuenta($ruta)];
}

function borrarArchivos(array $cuenta): void {
  foreach ($cuenta['archivos'] as $archivo) if (is_file($archivo)) unlink($archivo);
  if (is_dir($cuenta['carpeta'])) {
    array_map('unlink', glob($cuenta['carpeta'] . '/*') ?: []);
    rmdir($cuenta['carpeta']);
  }
}

function borrarCuenta(PDO $general, array $config, int $id): void {
  borrarArchivos(archivosCuenta($general, $config, $id));
}
