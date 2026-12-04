<?php
// Arranque común de los scripts de terminal (tareas.php, monitor.php, carga.php):
// carga la configuración y la API, conecta con la base de datos y lee los módulos activos.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("Este script solo se ejecuta desde la terminal.\n");

$raiz = dirname(__DIR__) . '/api';
$config  = require "$raiz/config.php";
$esquema = require "$raiz/esquema.php";
date_default_timezone_set($config['zona_horaria']);
foreach (['nucleo', 'auth', 'cuentas', 'correo', 'mi-cuenta', 'bd', 'instalacion', 'migraciones', 'copia', 'negocio', 'crud', 'panel',
          'informes', 'consultas', 'formularios', 'tareas', 'rendimiento', 'analisis', 'intercambio', 'claves',
          'personalizacion', 'paneles', 'disenos', 'integracion-sbd'] as $archivo) require_once "$raiz/$archivo.php";

function arrancar(array $config, array $esquema): array {
  $config = conInstalacion($config);
  if ($config['instalacion'] === null) throw new RuntimeException('El ERP no está instalado.');
  $pdo = conectar($config, $esquema);
  asegurarTablaMigraciones($pdo);
  if ($pendientes = migracionesPendientes($pdo)) {
    throw new RuntimeException(count($pendientes) . ' migraciones pendientes: actualiza el ERP desde el navegador antes de usar este script.');
  }
  $catalogo = catalogoModulos();
  $GLOBALS['catalogo'] = $catalogo;
  $GLOBALS['recurso_modulo'] = mapaRecursos($catalogo);
  $ajustes = leerAjustes($pdo, $config, $catalogo);
  $config = aplicarAjustes($config, $esquema, $ajustes);
  $GLOBALS['modulos_activos'] = $ajustes['modulos'];
  $GLOBALS['iva_general'] = (int)$config['empresa']['iva'];
  $GLOBALS['config_erp'] = $config;
  return [$pdo, $config];
}

// v6.0: abre la empresa con la que trabajará el script: el ERP principal o la cuenta de una empresa (por su email).
// Devuelve [$pdo, $config, $esquema personalizado, $esquema base, $usuario] y deja preparados los globales que usa la API.
function abrirEmpresa(array $config, array $esquema, ?string $cuenta): array {
  [$pdo, $config] = arrancar($config, $esquema);
  $catalogo = $GLOBALS['catalogo'];
  $ajustes = leerAjustes($pdo, $config, $catalogo);
  $config = aplicarAjustes($config, $esquema, $ajustes);
  $usuario = ['id' => 0, 'nombre' => 'Script de terminal', 'email' => null, 'rol' => 'admin', 'permisos' => null];
  $GLOBALS['cuenta_integracion'] = 'principal';
  unset($GLOBALS['carpeta_extracciones'], $GLOBALS['prefijo_formularios']);   // por si el script abre varias empresas seguidas
  if ($cuenta !== null) {
    $fila = usuarioPorEmail($pdo, $cuenta) ?? throw new RuntimeException("No hay ninguna cuenta con el email $cuenta");
    if ($fila['rol'] !== 'equipo') throw new RuntimeException("$cuenta no es una cuenta de empresa (rol equipo), es {$fila['rol']}");
    $usuario = ['id' => (int)$fila['id'], 'nombre' => $fila['nombre'], 'email' => $fila['email'], 'rol' => 'equipo', 'permisos' => null];
    $GLOBALS['pdo_general'] = $pdo;
    [$pdo, $config, $ajustes, $esquema] = entrarEnCuenta($pdo, $config, $esquema, $ajustes, $catalogo, $usuario);
    $GLOBALS['cuenta_integracion'] = strtolower($cuenta);
  }
  $GLOBALS['usuario_actual'] = $usuario;
  $GLOBALS['iva_general'] = (int)$config['empresa']['iva'];
  $GLOBALS['config_erp'] = $config;
  $GLOBALS['marca_empresa'] = $ajustes['marca'];
  $GLOBALS['pdo_general'] ??= $pdo;
  return [$pdo, $config, personalizarEsquema($pdo, $esquema), $esquema, $usuario];
}
