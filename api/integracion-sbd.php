<?php
// Integración con SBD (RA4 de 0491, criterios g y j; Acceso a Datos): el ERP envía sus datos a una base de SBD,
// el motor de bases de datos propio de la autora, y allí viven los procedimientos almacenados de la empresa.
//
//   ERP (SQLite, día a día) ──sincronizar──▶ SBD, base «empresa» (copia para analizar) ──▶ procedimientos almacenados
//
// · Sincronizar: el ERP crea en SBD las tablas que le faltan (y las columnas nuevas de lo personalizado) y copia
//   los datos dentro de una transacción de SBD: o se copia todo, o no cambia nada.
// · Procedimientos: código en el lenguaje de SBD (no SQL) guardado en el servidor de SBD. Los del ERP están en
//   integraciones/sbd/procedimientos.sbd; la empresa puede adaptarlos o crear los suyos desde «Integraciones», y
//   cada versión queda guardada en la tabla procedimientos_versiones.
// · Qué base usa cada empresa lo dice datos/integraciones.json (lo escribe despliegue/integrar-sbd.sh, con la
//   clave de API de SBD). Nunca lo decide quien usa el ERP: así ninguna cuenta puede apuntar el servidor a otra web.

require_once __DIR__ . '/terceros/SBD.php';

const TABLAS_SBD_PROPIAS = ['cierres'];   // tablas que crean los procedimientos, no el ERP
const MAX_FILAS_LOTE = 150;
const TIEMPO_SBD = 30;

function archivoIntegraciones(): string {
  return ($GLOBALS['config_erp']['integraciones'] ?? null) ?: dirname(rutaInstalacion()) . '/integraciones.json';
}

// Configuración de SBD de la empresa que hace la petición (la del ERP principal o la de su cuenta)
function configSbd(?string $cuenta = null): ?array {
  $cuenta ??= $GLOBALS['cuenta_integracion'] ?? 'principal';
  $ruta = archivoIntegraciones();
  if (!is_readable($ruta)) return null;
  $todo = json_decode((string)file_get_contents($ruta), true);
  $c = $todo['sbd'][$cuenta] ?? null;
  return is_array($c) && !empty($c['url']) && !empty($c['clave']) && !empty($c['base']) ? $c : null;
}

function integracionSbdConfigurada(): bool {
  return configSbd() !== null;
}

function clienteSbd(): SBD {
  $c = configSbd() ?? fallar('Esta empresa no tiene una base de SBD conectada. La conecta administración del servidor.', 409);
  return new SBD($c['url'], $c['clave'], $c['base'], TIEMPO_SBD);
}

// Los errores de SBD llegan en español y explican la línea y la columna: se enseñan tal cual
function conSbd(callable $hacer): mixed {
  try {
    return $hacer(clienteSbd());
  } catch (SBDException $e) {
    $mensaje = $e->tipo === 'conexion' ? 'No se puede conectar con SBD. Puede que el servidor de SBD esté parado.' : 'SBD dice: ' . $e->getMessage();
    fallar($mensaje, $e->tipo === 'conexion' ? 503 : 422, ['sbd' => $e->getMessage()]);
  }
}

// ---------- Estructura: del esquema del ERP al lenguaje de SBD ----------

function tipoSbd(string $tipo): string {
  return match ($tipo) {
    'moneda' => 'dinero', 'entero', 'relacion' => 'entero', 'fecha' => 'fecha', 'casilla' => 'logico',
    default => 'texto',
  };
}

// Tablas que se copian a SBD y sus columnas [columna => tipo de SBD]. Ni usuarios, ni claves, ni nada interno.
function tablasParaSbd(array $esquema): array {
  $resultado = [];
  foreach (tablas($esquema) as $tabla => $info) {
    $esDatos = isset($esquema[$tabla]) && $tabla !== 'usuarios';
    $esLineas = $info['padre'] !== null;
    if (!$esDatos && !$esLineas) continue;
    $columnas = ['id' => 'entero'];
    if ($esLineas) $columnas[$info['padre'][0]] = 'entero';
    foreach ($info['campos'] as $campo => $def) {
      if (in_array($def['tipo'], ['clave', 'permisos'], true)) continue;
      $columnas[$campo] = tipoSbd($def['tipo']);
    }
    $columnas['creado'] = 'texto';
    $resultado[$tabla] = $columnas;
  }
  return $resultado;
}

// Crea en SBD lo que falte y quita las columnas que el ERP ya no tiene (un campo propio borrado). Devuelve los cambios.
function prepararEstructuraSbd(SBD $db, array $esquema): array {
  $existentes = array_column(array_map(fn($f) => ['nombre' => $f[0], 'tipo' => $f[1]], $db->ejecutar('tablas')->filas), 'tipo', 'nombre');
  $cambios = [];
  foreach (tablasParaSbd($esquema) as $tabla => $columnas) {
    if (!isset($existentes[$tabla])) {
      $definicion = implode("\n", array_map(fn($c, $t) => "  $c $t" . ($c === 'id' ? ' clave' : ''), array_keys($columnas), $columnas));
      $db->ejecutar("crear tabla $tabla {\n$definicion\n}");
      $cambios[] = "tabla $tabla creada";
      continue;
    }
    $actuales = array_column(array_map(fn($f) => ['c' => $f[0], 't' => $f[1]], $db->ejecutar("describir $tabla")->filas), 't', 'c');
    foreach ($columnas as $c => $t) {
      if (!isset($actuales[$c])) { $db->ejecutar("añadir a $tabla $c $t"); $cambios[] = "columna $tabla.$c añadida"; }
    }
    foreach (array_diff(array_keys($actuales), array_keys($columnas)) as $c) {
      $db->ejecutar("quitar de $tabla $c");
      $cambios[] = "columna $tabla.$c quitada";
    }
  }
  return $cambios;
}

// ---------- Sincronizar ----------

function valorParaSbd(mixed $valor, string $tipo): mixed {
  if ($valor === null) return null;
  return match ($tipo) {
    'dinero' => number_format((float)$valor, 2, '.', ''),
    'entero' => (int)$valor,
    'logico' => (bool)(int)$valor,
    default => (string)$valor,
  };
}

function sincronizarSbd(PDO $pdo, array $esquema, string $origen = 'manual'): array {
  $inicio = hrtime(true);
  $usuario = usuarioActual()['nombre'] ?? 'sistema';
  $tablas = tablasParaSbd($esquema);
  $cuentas = [];
  try {
    $db = clienteSbd();
    $estructura = prepararEstructuraSbd($db, $esquema);
    // Todo dentro de una transacción de SBD: si algo falla a medias, SBD deshace y se queda como estaba
    $db->transaccion(function (SBD $t) use ($pdo, $tablas, &$cuentas) {
      foreach (array_reverse(array_keys($tablas)) as $tabla) $t->ejecutar("vaciar $tabla");
      foreach ($tablas as $tabla => $columnas) {
        $lista = implode(', ', array_keys($columnas));
        $huecos = '(' . implode(', ', array_fill(0, count($columnas), '?')) . ')';
        $cuentas[$tabla] = 0;
        $consulta = $pdo->query("SELECT $lista FROM $tabla ORDER BY id");
        $lote = [];
        $enviar = function () use ($t, $tabla, $lista, $huecos, &$lote) {
          if (!$lote) return;
          $t->ejecutar("insertar en $tabla ($lista) " . implode(' ', array_fill(0, count($lote), $huecos)), array_merge(...$lote));
          $lote = [];
        };
        while ($fila = $consulta->fetch(PDO::FETCH_ASSOC)) {
          $lote[] = array_values(array_map(fn($c) => valorParaSbd($fila[$c] ?? null, $columnas[$c]), array_combine(array_keys($columnas), array_keys($columnas))));
          $cuentas[$tabla]++;
          if (count($lote) >= MAX_FILAS_LOTE) $enviar();
        }
        $enviar();
      }
    });
  } catch (SBDException $e) {
    $ms = (int)round((hrtime(true) - $inicio) / 1e6);
    $mensaje = $e->tipo === 'conexion' ? 'No se puede conectar con SBD' : $e->getMessage();
    $pdo->prepare('INSERT INTO sincronizaciones (estado, origen, filas, ms, mensaje, usuario) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(['error', $origen, json_encode($cuentas), $ms, mb_substr($mensaje, 0, 255), $usuario]);
    registrar($pdo, 'sincronizar', 'integraciones', null, "Sincronización con SBD fallida: $mensaje");
    fallar("No se ha podido sincronizar con SBD: $mensaje. Los datos de SBD siguen como estaban.", $e->tipo === 'conexion' ? 503 : 422);
  }
  $ms = (int)round((hrtime(true) - $inicio) / 1e6);
  $total = array_sum($cuentas);
  $pdo->prepare('INSERT INTO sincronizaciones (estado, origen, filas, ms, mensaje, usuario) VALUES (?, ?, ?, ?, ?, ?)')
      ->execute(['ok', $origen, json_encode($cuentas), $ms, $estructura ? mb_substr(implode('; ', $estructura), 0, 255) : null, $usuario]);
  registrar($pdo, 'sincronizar', 'integraciones', null, "Sincronización con SBD: $total filas de " . count($cuentas) . " tablas en $ms ms");
  return ['filas' => $cuentas, 'total' => $total, 'ms' => $ms, 'estructura' => $estructura];
}

// ---------- Procedimientos almacenados ----------

// «procedimientos» de SBD: [{nombre, parametros: [...], definicion}]
function procedimientosSbd(SBD $db): array {
  return array_map(fn($f) => ['nombre' => $f[0], 'parametros' => $f[1] === '' || $f[1] === null ? [] : array_map('trim', explode(',', $f[1])), 'definicion' => $f[2]],
    $db->ejecutar('procedimientos')->filas);
}

// Para listas y paneles: si SBD no responde, lista vacía (no rompe la pantalla)
function procedimientosSbdSeguro(): array {
  try {
    return procedimientosSbd(clienteSbd());
  } catch (Throwable) {
    return [];
  }
}

// Código completo de un procedimiento, tal y como se escribe en SBD
function codigoProcedimiento(array $p): string {
  $cuerpo = implode("\n", array_map(fn($l) => '  ' . ltrim($l), explode("\n", trim($p['definicion']))));
  return "crear procedimiento {$p['nombre']}(" . implode(', ', $p['parametros']) . ") {\n$cuerpo\n}";
}

// Separa un archivo .sbd en sus «crear procedimiento …» y el resto de órdenes (tablas que necesitan)
function leerArchivoSbd(string $texto): array {
  $sinComentarios = preg_replace('/^\s*--.*$/m', '', $texto);
  preg_match_all('/crear\s+procedimiento\s+([a-z_][a-z0-9_]*)\s*\(([^)]*)\)\s*\{(.*?)\n\}/su', $sinComentarios, $m, PREG_SET_ORDER);
  $procedimientos = array_map(fn($x) => ['nombre' => $x[1], 'codigo' => trim($x[0])], $m);
  $resto = trim(preg_replace('/crear\s+procedimiento\s+[a-z_][a-z0-9_]*\s*\([^)]*\)\s*\{.*?\n\}/su', '', $sinComentarios));
  return [$procedimientos, $resto];
}

function guardarVersionProcedimiento(PDO $pdo, string $nombre, string $codigo, string $motivo): void {
  $pdo->prepare('INSERT INTO procedimientos_versiones (nombre, codigo, motivo, usuario) VALUES (?, ?, ?, ?)')
      ->execute([$nombre, $codigo, mb_substr($motivo, 0, 255), usuarioActual()['nombre'] ?? 'sistema']);
}

// Crea o sustituye un procedimiento. Primero lo prueba con otro nombre: si SBD no lo acepta, el que había no se toca.
function adaptarProcedimiento(PDO $pdo, string $codigo, string $motivo): array {
  $codigo = trim(str_replace("\r\n", "\n", $codigo));
  if (mb_strlen($codigo) > 8000) fallar('El procedimiento es demasiado largo (máximo 8000 caracteres)', 422, ['codigo' => 'Máximo 8000 caracteres']);
  if (!preg_match('/^crear\s+procedimiento\s+([a-z_][a-z0-9_]*)\s*\(/u', $codigo, $m)) {
    fallar('Revisa el código', 422, ['codigo' => 'Tiene que empezar por «crear procedimiento nombre(parámetros) {»']);
  }
  $nombre = $m[1];
  if (str_ends_with($nombre, '__prueba')) fallar('Revisa el código', 422, ['codigo' => 'Ese nombre está reservado']);
  if (preg_match('/\b(empezar|confirmar|deshacer|crear\s+(tabla|base|usuario|clave)|borrar\s+(tabla|base)|importar)\b/u', preg_replace('/^[^{]*\{/su', '', $codigo, 1))) {
    fallar('Revisa el código', 422, ['codigo' => 'Un procedimiento solo puede buscar, insertar, actualizar, borrar filas y ejecutar otros procedimientos']);
  }
  if (trim($motivo) === '') fallar('Revisa el código', 422, ['motivo' => 'Explica en una frase qué cambias y por qué']);

  return conSbd(function (SBD $db) use ($pdo, $codigo, $nombre, $motivo) {
    $existe = in_array($nombre, array_column(procedimientosSbd($db), 'nombre'), true);
    $prueba = preg_replace('/^(crear\s+procedimiento\s+)' . $nombre . '/u', '${1}' . $nombre . '__prueba', $codigo, 1);
    try { $db->ejecutar("borrar procedimiento {$nombre}__prueba"); } catch (SBDException) {}
    try {
      $db->ejecutar($prueba);
    } catch (SBDException $e) {
      fallar('SBD no acepta el procedimiento: ' . str_replace("{$nombre}__prueba", $nombre, $e->getMessage()), 422, ['codigo' => str_replace("{$nombre}__prueba", $nombre, $e->getMessage())]);
    }
    $db->ejecutar("borrar procedimiento {$nombre}__prueba");
    if ($existe) $db->ejecutar("borrar procedimiento $nombre");
    $db->ejecutar($codigo);
    guardarVersionProcedimiento($pdo, $nombre, $codigo, $motivo);
    registrar($pdo, $existe ? 'editar' : 'crear', 'integraciones', null, "Procedimiento «{$nombre}» " . ($existe ? 'adaptado' : 'creado') . " en SBD: $motivo");
    return ['nombre' => $nombre, 'nuevo' => !$existe];
  });
}

// Instala (o pone al día) un archivo .sbd: las tablas que falten y todos sus procedimientos
function instalarArchivoSbd(PDO $pdo, string $ruta, string $motivo): array {
  [$procedimientos, $resto] = leerArchivoSbd((string)file_get_contents($ruta));
  $hechos = conSbd(function (SBD $db) use ($resto) {
    $tablas = array_column(array_map(fn($f) => ['n' => $f[0]], $db->ejecutar('tablas')->filas), 'n');
    $hechos = [];
    // Las órdenes sueltas son «crear tabla X { … }»: solo se lanzan si la tabla no existe
    preg_match_all('/crear\s+tabla\s+([a-z_][a-z0-9_]*)\s*\{.*?\n\}/su', $resto, $m, PREG_SET_ORDER);
    foreach ($m as $t) if (!in_array($t[1], $tablas, true)) { $db->ejecutar($t[0]); $hechos[] = "tabla {$t[1]}"; }
    return $hechos;
  });
  $actuales = array_column(conSbd(fn($db) => procedimientosSbd($db)), null, 'nombre');
  $conVersion = $pdo->query('SELECT DISTINCT nombre FROM procedimientos_versiones')->fetchAll(PDO::FETCH_COLUMN);
  foreach ($procedimientos as $p) {
    $igual = isset($actuales[$p['nombre']]) && preg_replace('/\s+/', ' ', codigoProcedimiento($actuales[$p['nombre']])) === preg_replace('/\s+/', ' ', $p['codigo']);
    // Si ya está igual en SBD, no se toca; si el ERP no tenía ninguna versión suya (base de SBD reutilizada), se anota
    if ($igual && in_array($p['nombre'], $conVersion, true)) continue;
    if ($igual) {
      guardarVersionProcedimiento($pdo, $p['nombre'], $p['codigo'], $motivo);
      $hechos[] = "procedimiento {$p['nombre']} (ya estaba en SBD)";
      continue;
    }
    adaptarProcedimiento($pdo, $p['codigo'], $motivo);
    $hechos[] = "procedimiento {$p['nombre']}";
  }
  return ['instalados' => $hechos];
}

function ejecutarProcedimientoSbd(PDO $pdo, string $nombre, array $valores, bool $anotar = true): array {
  return conSbd(function (SBD $db) use ($pdo, $nombre, $valores, $anotar) {
    $p = array_values(array_filter(procedimientosSbd($db), fn($x) => $x['nombre'] === $nombre))[0] ?? fallar("No existe el procedimiento «{$nombre}» en SBD", 404);
    $valores = array_values(array_slice($valores, 0, count($p['parametros'])));
    $errores = [];
    foreach ($p['parametros'] as $i => $param) {
      $v = $valores[$i] ?? null;
      if ($v === null || (is_string($v) && trim($v) === '')) $errores["valores.$i"] = "Escribe «{$param}»";
      elseif (is_string($v)) $valores[$i] = is_numeric($v) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v + 0 : trim($v);
    }
    if ($errores) fallar('Faltan datos para ejecutar el procedimiento', 422, $errores);
    $inicio = hrtime(true);
    $r = $db->ejecutar("ejecutar $nombre(" . implode(', ', array_fill(0, count($valores), '?')) . ')', $valores);
    $ms = round((hrtime(true) - $inicio) / 1e6, 1);
    if ($anotar) registrar($pdo, 'ejecutar', 'integraciones', null, "Procedimiento «{$nombre}» ejecutado en SBD (" . count($r->filas) . " filas, $ms ms)");
    $tipos = array_map(fn($t) => match ($t) { 'dinero' => 'moneda', 'entero' => 'entero', 'decimal' => 'decimal', 'fecha' => 'fecha', default => 'texto' }, $r->tipos ?: []);
    $columnas = array_map(fn($c, $i) => ['clave' => $c, 'etiqueta' => ucfirst(str_replace('_', ' ', $c)), 'tipo' => $tipos[$i] ?? 'texto'], $r->columnas ?? [], array_keys($r->columnas ?? []));
    $filas = array_map(fn($f) => array_combine(array_column($columnas, 'clave'), array_map(fn($v, $c) => $c['tipo'] === 'moneda' ? (float)$v : $v, $f, $columnas)), $r->filas);
    return ['columnas' => $columnas, 'filas' => $filas, 'ms' => $ms, 'afectadas' => $r->filasAfectadas, 'procedimiento' => $nombre];
  });
}

// Consulta de solo lectura en el lenguaje de SBD (buscar, calcular, describir, tablas…)
function consultarSbd(PDO $pdo, string $orden): array {
  $orden = trim($orden);
  if (!preg_match('/^(buscar|calcular|describir|tablas|procedimientos|explicar\s+buscar|con)\b/u', $orden) || preg_match('/[;]/', $orden)) {
    fallar('Revisa la consulta', 422, ['orden' => 'Aquí solo se puede consultar: empieza por «buscar», «calcular», «describir» o «tablas», y una sola orden']);
  }
  if (preg_match('/\b(insertar|actualizar|borrar|vaciar|crear|quitar|añadir|renombrar|ejecutar|importar)\b/u', preg_replace('/"[^"]*"|\'[^\']*\'/u', '', $orden))) {
    fallar('Revisa la consulta', 422, ['orden' => 'Esta consola solo lee: para cambiar datos, usa el ERP']);
  }
  return conSbd(function (SBD $db) use ($pdo, $orden) {
    $inicio = hrtime(true);
    $r = $db->ejecutar($orden);
    return ['columnas' => $r->columnas ?? [], 'filas' => array_slice($r->filas, 0, 500), 'total' => count($r->filas), 'ms' => round((hrtime(true) - $inicio) / 1e6, 1)];
  });
}

// ---------- Estado para la pantalla «Integraciones» ----------

function estadoIntegraciones(PDO $pdo, array $esquema, array $usuario): array {
  $config = configSbd();
  $sbd = ['configurada' => $config !== null];
  if ($config) {
    $sbd += ['url' => preg_replace('#^(https?://[^/]+).*$#', '$1', $config['url']), 'base' => $config['base']];
    try {
      $db = clienteSbd();
      $sbd['salud'] = $db->salud();
      $sbd['tablas'] = array_map(fn($f) => ['nombre' => $f[0], 'tipo' => $f[1], 'filas' => $f[2]], $db->ejecutar('tablas')->filas);
      $versiones = $pdo->query('SELECT nombre, COUNT(*) AS n, MAX(creado) AS ultima FROM procedimientos_versiones GROUP BY nombre')->fetchAll(PDO::FETCH_UNIQUE);
      $sbd['procedimientos'] = array_map(fn($p) => $p + ['codigo' => codigoProcedimiento($p), 'versiones' => (int)($versiones[$p['nombre']]['n'] ?? 0)], procedimientosSbd($db));
      $sbd['conectada'] = true;
    } catch (SBDException $e) {
      $sbd['conectada'] = false;
      $sbd['error'] = $e->tipo === 'conexion' ? 'No se puede conectar con SBD' : $e->getMessage();
    }
    $sbd['sincronizaciones'] = array_map(fn($f) => array_merge($f, ['id' => (int)$f['id'], 'ms' => (int)$f['ms'], 'filas' => json_decode((string)$f['filas'], true)]),
      $pdo->query('SELECT * FROM sincronizaciones ORDER BY id DESC LIMIT 10')->fetchAll());
    $sbd['tablas_erp'] = array_map(fn($c) => count($c), tablasParaSbd($esquema));
  }
  return [
    'sbd' => $sbd,
    'editar' => puede($esquema, $usuario, 'editar', 'integraciones'),
    'aplicaciones' => listarTokens($GLOBALS['pdo_general'] ?? $pdo, $usuario),
    'api' => ['url' => (isset($_SERVER['HTTP_HOST']) ? 'https://' . $_SERVER['HTTP_HOST'] : '') . '/api/api.php', 'origenes' => $GLOBALS['config_erp']['origenes'] ?? []],
  ];
}

function rutaIntegraciones(PDO $pdo, array $config, array $esquema, array $usuario, string $metodo): never {
  if ($metodo === 'GET') {
    if (isset($_GET['versiones'])) {
      $c = $pdo->prepare('SELECT id, nombre, codigo, motivo, usuario, creado FROM procedimientos_versiones WHERE nombre = ? ORDER BY id DESC');
      $c->execute([(string)$_GET['versiones']]);
      responder($c->fetchAll());
    }
    responder(estadoIntegraciones($pdo, $esquema, $usuario));
  }
  $accion = (string)($_GET['accion'] ?? '');
  // Ejecutar y consultar solo leen (o escriben en SBD lo que el procedimiento diga): basta con poder ver
  if ($metodo === 'POST' && $accion === 'ejecutar') {
    $cuerpo = leerCuerpo();
    responder(ejecutarProcedimientoSbd($pdo, (string)($cuerpo['nombre'] ?? ''), (array)($cuerpo['valores'] ?? [])));
  }
  if ($metodo === 'POST' && $accion === 'consultar') responder(consultarSbd($pdo, (string)(leerCuerpo()['orden'] ?? '')));

  exigirPermiso($esquema, $usuario, 'editar', 'integraciones');
  if ($metodo === 'POST' && $accion === 'sincronizar') responder(sincronizarSbd($pdo, $esquema));
  if ($metodo === 'POST' && $accion === 'instalar') {
    responder(instalarArchivoSbd($pdo, __DIR__ . '/../integraciones/sbd/procedimientos.sbd', 'Procedimientos del ERP v' . VERSION_APP));
  }
  if ($metodo === 'POST' && $accion === 'adaptar') {
    $cuerpo = leerCuerpo();
    responder(adaptarProcedimiento($pdo, (string)($cuerpo['codigo'] ?? ''), (string)($cuerpo['motivo'] ?? '')));
  }
  if ($metodo === 'DELETE' && $accion === 'procedimiento') {
    $nombre = (string)($_GET['nombre'] ?? '');
    conSbd(function (SBD $db) use ($pdo, $nombre) {
      if (!in_array($nombre, array_column(procedimientosSbd($db), 'nombre'), true)) fallar('Ese procedimiento ya no existe', 404);
      $db->ejecutar("borrar procedimiento $nombre");
    });
    registrar($pdo, 'borrar', 'integraciones', null, "Procedimiento «{$nombre}» borrado de SBD (sus versiones siguen en el ERP)");
    responder(['nombre' => $nombre]);
  }
  fallar('Acción desconocida', 400);
}
