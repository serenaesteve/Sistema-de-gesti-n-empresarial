<?php
// Inicio de sesión, usuario actual y permisos por rol.
//
// Roles:
//   admin      puede hacerlo todo
//   comercial  lo que indique su campo «permisos» (por módulo) o, si está vacío,
//              'permisos' => ['comercial' => [...]] de cada módulo del esquema
//   api        otro programa que entra con una clave (X-API-Key): solo los recursos de la clave,
//              lectura y, si la clave lo permite, alta y edición; nunca borrar ni administración
//   equipo     cuenta creada desde la pantalla de acceso: trabaja en su propia base de datos (api/cuentas.php),
//              con todo menos VISTAS_SOLO_ADMIN, Usuarios y la consola SQL
//   pendiente  cuenta sin acceso: no puede iniciar sesión hasta que un administrador le cambie el rol
//
// Vistas especiales: el panel, el registro, los informes, el análisis y las consultas (sin consola SQL)
// los ven todos, cada uno solo con los datos que puede ver; el resto, solo admin.
// Además, un recurso solo está disponible si su módulo está activo (ver api/instalacion.php).

const VISTAS_COMERCIAL = ['panel', 'registro', 'informes', 'analisis', 'consultas', 'paneles', 'vistas', 'disenos', 'integraciones'];
const VISTAS = ['panel', 'registro', 'sistema', 'ajustes', 'modulos', 'api',
  'informes', 'analisis', 'consultas', 'rendimiento', 'intercambio', 'formularios', 'tareas',
  'personalizar', 'paneles', 'vistas', 'disenos', 'integraciones'];   // v6.0 (RA4)

// Lo que afecta a todo el servidor o no está preparado para varias bases de datos: las tareas las lanza el cron
// y los formularios públicos llegan sin sesión, los dos sobre el ERP principal
const VISTAS_SOLO_ADMIN = ['sistema', 'modulos', 'api', 'rendimiento'];

const ALTAS_POR_HORA = 20;  // intentos de crear cuenta desde un mismo origen (una clase entera comparte IP)
const MAX_USUARIOS = 500;   // la tabla de usuarios no puede crecer sin límite con altas públicas
const MINUTOS_INTENTOS = 15;           // ventana de los límites de contraseña
const INTENTOS_POR_CUENTA = 10;        // fallos seguidos con un email desde un mismo origen
const INTENTOS_POR_ORIGEN = 50;        // fallos desde un mismo origen, con cualquier email

$GLOBALS['usuario_actual'] = null;

function iniciarSesion(): void {
  session_name('blush_sesion');
  session_set_cookie_params([
    'httponly' => true,       // JavaScript no puede leer la cookie
    'samesite' => 'Strict',   // no se envía desde otras webs (protección CSRF)
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
  ]);
  session_start();
}

function usuarioActual(): ?array {
  return $GLOBALS['usuario_actual'];
}

// Carga el usuario de la sesión desde la base de datos en cada petición:
// si lo borran o le cambian el rol, el cambio se aplica al momento.
function cargarUsuario(PDO $pdo): ?array {
  if (empty($_SESSION['usuario_id'])) return null;
  // SELECT *: antes de actualizar a la v4.1 la columna «permisos» aún no existe
  $consulta = $pdo->prepare('SELECT * FROM usuarios WHERE id = ?');
  $consulta->execute([$_SESSION['usuario_id']]);
  $fila = $consulta->fetch() ?: null;
  // Tras recuperar la contraseña por correo, las sesiones abiertas antes dejan de valer
  $vigente = $fila && (int)($fila['sesiones_desde'] ?? 0) <= (int)($_SESSION['entrada'] ?? 0);
  $usuario = $vigente && $fila['rol'] !== 'pendiente' ? [
    'id' => (int)$fila['id'], 'nombre' => $fila['nombre'], 'email' => $fila['email'], 'rol' => $fila['rol'],
    'permisos' => isset($fila['permisos']) ? json_decode((string)$fila['permisos'], true) : null,
  ] : null;
  if (!$usuario) unset($_SESSION['usuario_id']);
  return $GLOBALS['usuario_actual'] = $usuario;
}

function exigirSesion(PDO $pdo): array {
  return cargarUsuario($pdo) ?? fallar('Tu sesión ha caducado. Vuelve a iniciar sesión.', 401);
}

function moduloActivo(string $recurso): bool {
  $modulo = $GLOBALS['recurso_modulo'][$recurso] ?? null;
  return $modulo === null || in_array($modulo, $GLOBALS['modulos_activos'] ?? [], true);
}

function puede(array $esquema, array $usuario, string $accion, string $recurso): bool {
  if (!moduloActivo($recurso)) return false;
  if ($usuario['rol'] === 'admin') return isset($esquema[$recurso]) || in_array($recurso, VISTAS, true);
  if ($usuario['rol'] === 'equipo') return isset($esquema[$recurso]) ? $recurso !== 'usuarios' : in_array($recurso, array_diff(VISTAS, VISTAS_SOLO_ADMIN), true);
  if ($usuario['rol'] === 'api') {
    return isset($esquema[$recurso]) && in_array($recurso, $usuario['recursos'], true)
      && ($accion === 'ver' || ($usuario['escritura'] && in_array($accion, ['crear', 'editar'], true)));
  }
  if (isset($esquema[$recurso])) {
    // Permisos propios del usuario, por módulo (los recursos del núcleo son solo de administración)
    if (is_array($usuario['permisos'] ?? null)) {
      $modulo = $GLOBALS['recurso_modulo'][$recurso] ?? null;
      return $modulo !== 'nucleo' && in_array($accion, $usuario['permisos'][$modulo] ?? [], true);
    }
    return in_array($accion, $esquema[$recurso]['permisos'][$usuario['rol']] ?? [], true);
  }
  return $accion === 'ver' && in_array($recurso, VISTAS_COMERCIAL, true);
}

function exigirPermiso(array $esquema, array $usuario, string $accion, string $recurso): void {
  if (!moduloActivo($recurso)) {
    $modulo = $GLOBALS['catalogo'][$GLOBALS['recurso_modulo'][$recurso]]['nombre'] ?? $recurso;
    fallar("El módulo $modulo no está activo. Actívalo en Administración → Módulos.", 403);
  }
  if (!puede($esquema, $usuario, $accion, $recurso)) {
    fallar('Tu rol (' . $usuario['rol'] . ') no tiene permiso para esta acción.', 403);
  }
}

// Mapa recurso => acciones permitidas, para que el frontend oculte lo que no se puede hacer.
function permisosDe(array $esquema, array $usuario): array {
  $permisos = [];
  foreach (array_merge(array_keys($esquema), VISTAS) as $recurso) {
    $permisos[$recurso] = array_values(array_filter(['ver', 'crear', 'editar', 'borrar'],
      fn($accion) => puede($esquema, $usuario, $accion, $recurso)));
  }
  return $permisos;
}

// Rechaza con 429 si desde este origen ya se ha fallado demasiado. No bloquea por email solo: cualquiera podría
// dejar fuera a otra persona fallando con su dirección. Se guardan huellas, no la IP ni el email.
function frenarIntentos(PDO $pdo, string $email): array {
  $nada = fn() => null;
  if (!columnas($pdo, 'intentos_entrada')) return ['fallo' => $nada, 'acierto' => $nada];   // antes de actualizar a la v5.5

  $ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . __DIR__);
  $huella = hash('sha256', $ip . '|' . strtolower($email));
  $desde = gmdate('Y-m-d H:i:s', time() - MINUTOS_INTENTOS * 60);
  $pdo->prepare('DELETE FROM intentos_entrada WHERE creado < ?')->execute([$desde]);
  $contar = function (string $columna, string $valor) use ($pdo): int {
    $consulta = $pdo->prepare("SELECT COUNT(*) FROM intentos_entrada WHERE $columna = ?");
    $consulta->execute([$valor]);
    return (int)$consulta->fetchColumn();
  };
  if ($contar('huella', $huella) >= INTENTOS_POR_CUENTA || $contar('origen', $ip) >= INTENTOS_POR_ORIGEN) {
    fallar('Demasiados intentos fallidos. Espera ' . MINUTOS_INTENTOS . ' minutos y vuelve a probar.', 429);
  }
  return [
    'fallo'   => fn() => $pdo->prepare('INSERT INTO intentos_entrada (origen, huella) VALUES (?, ?)')->execute([$ip, $huella]),
    'acierto' => fn() => $pdo->prepare('DELETE FROM intentos_entrada WHERE huella = ?')->execute([$huella]),
  ];
}

// Email y contraseña correctos, con los mismos límites de intentos para la sesión y para los tokens
function comprobarCredenciales(PDO $pdo, array $cuerpo): array {
  $email = trim((string)($cuerpo['email'] ?? ''));
  $clave = (string)($cuerpo['clave'] ?? '');

  $intentos = frenarIntentos($pdo, $email);
  $usuario = usuarioPorEmail($pdo, $email);

  if (!$usuario || !password_verify($clave, $usuario['clave'])) {
    $intentos['fallo']();
    usleep(600000); // frena los intentos por fuerza bruta
    fallar('Email o contraseña incorrectos', 401, ['clave' => 'Email o contraseña incorrectos']);
  }
  if ($usuario['rol'] === 'pendiente') fallar('Esta cuenta no tiene acceso. Habla con administración.', 403);
  $intentos['acierto']();
  return $usuario;
}

function entrar(PDO $pdo, array $cuerpo): array {
  $usuario = comprobarCredenciales($pdo, $cuerpo);
  session_regenerate_id(true); // evita la fijación de sesión
  $_SESSION['usuario_id'] = (int)$usuario['id'];
  $_SESSION['entrada'] = time();
  cargarUsuario($pdo);
  registrar($pdo, 'entrar', 'sesion', (int)$usuario['id'], "Inicio de sesión de {$usuario['nombre']}");
  return usuarioActual();
}

function usuarioPorEmail(PDO $pdo, string $email): ?array {
  $consulta = $pdo->prepare('SELECT * FROM usuarios WHERE LOWER(email) = ?');
  $consulta->execute([strtolower($email)]);
  return $consulta->fetch() ?: null;
}

// Alta desde la pantalla de acceso: la cuenta entra al momento con el rol «equipo». De la entrada solo se toman
// nombre, email y contraseña; otro rol, o quitarle el acceso, lo decide un administrador en Usuarios.
function crearCuenta(PDO $pdo, array $config, array $esquema, array $entrada): array {
  // Campo trampa: invisible para las personas; si viene relleno, es un robot. Se responde «ok» sin guardar.
  if (trim((string)($entrada['web'] ?? '')) !== '') return ['creada' => false];

  // Huella del origen (no se guarda la IP), como en los formularios públicos
  $origen = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($config['instalacion']['fecha'] ?? 'blush'));
  $recientes = $pdo->prepare('SELECT COUNT(*) FROM altas_cuenta WHERE origen = ? AND creado >= ?');
  $recientes->execute([$origen, gmdate('Y-m-d H:i:s', time() - 3600)]);   // «creado» se guarda en UTC
  if ((int)$recientes->fetchColumn() >= ALTAS_POR_HORA) fallar('Demasiados intentos seguidos. Inténtalo dentro de un rato.', 429);

  $total = (int)$pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
  if ($total >= MAX_USUARIOS) fallar('Ahora mismo no se admiten más cuentas. Inténtalo más adelante.', 429);

  $texto = fn(string $campo) => is_string($entrada[$campo] ?? null) ? $entrada[$campo] : '';
  $campos = array_intersect_key($esquema['usuarios']['campos'], array_flip(['nombre', 'email']));
  [$limpio, $errores] = validarCampos($pdo, $campos, ['nombre' => $texto('nombre'), 'email' => strtolower($texto('email'))], false);
  if (mb_strlen($limpio['nombre'] ?? '') > 80) $errores['nombre'] = 'Máximo 80 caracteres';
  if (strlen($limpio['email'] ?? '') > 190) $errores['email'] = 'Máximo 190 caracteres';
  $clave = $texto('clave');
  // entrar() compara la contraseña tal cual: con espacios a los lados nunca coincidiría con una recortada
  if (mb_strlen($clave) < 8) $errores['clave'] = 'Mínimo 8 caracteres';
  elseif (mb_strlen($clave) > 200) $errores['clave'] = 'Máximo 200 caracteres';
  elseif ($clave !== trim($clave)) $errores['clave'] = 'No puede empezar ni terminar con espacios';
  if ($errores) fallar('Revisa los campos marcados', 422, $errores);

  // Cuenta también si el email ya existe: así no se puede probar una lista de direcciones
  $pdo->prepare('DELETE FROM altas_cuenta WHERE creado < ?')->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
  $pdo->prepare('INSERT INTO altas_cuenta (origen) VALUES (?)')->execute([$origen]);
  if (usuarioPorEmail($pdo, $limpio['email'])) fallar('Revisa los campos marcados', 422, ['email' => 'Ya hay una cuenta con este email']);

  $pdo->beginTransaction();
  try {
    $pdo->prepare('INSERT INTO usuarios (nombre, email, clave, rol) VALUES (?, ?, ?, ?)')
        ->execute([$limpio['nombre'], $limpio['email'], password_hash($clave, PASSWORD_DEFAULT), 'equipo']);
    $GLOBALS['usuario_actual'] = ['id' => 0, 'nombre' => 'Alta desde el acceso', 'rol' => 'formulario'];
    registrar($pdo, 'crear', 'usuarios', (int)$pdo->lastInsertId(), "Cuenta de «{$limpio['nombre']}» creada desde el acceso");
    $pdo->commit();
  } catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
  }

  iniciarSesion();
  entrar($pdo, ['email' => $limpio['email'], 'clave' => $clave]);
  return ['creada' => true];
}

function salir(): void {
  $_SESSION = [];
  session_destroy();
  setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
}

// ---------- Tokens: otras aplicaciones que trabajan con la cuenta de una persona (v6.0) ----------
//
// serena | iu (iu.serenaesteve.com) es otra web: no puede usar la cookie de sesión del ERP. Entra con el email y la
// contraseña de la persona y recibe un token que envía en cada petición (Authorization: Bearer …). El token:
//   · trabaja con los mismos permisos que la persona y, si es una cuenta de empresa, con su propia base de datos;
//   · caduca a las HORAS_TOKEN horas y se puede cerrar desde «Integraciones» (Aplicaciones conectadas);
//   · se guarda solo su huella SHA-256, como las claves de API.
// Al no usar cookies, una web ajena no puede aprovechar una sesión abierta (no hace falta la cabecera X-Blush).

const HORAS_TOKEN = 12;
const TOKENS_POR_USUARIO = 10;
const APLICACIONES_TOKEN = ['serena-iu' => 'serena | iu', 'pruebas' => 'Pruebas automáticas'];

function tokenDeLaPeticion(): ?string {
  $cabecera = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
  if ($cabecera === null && function_exists('getallheaders')) {
    foreach (getallheaders() as $nombre => $valor) if (strcasecmp($nombre, 'Authorization') === 0) $cabecera = $valor;
  }
  return $cabecera && preg_match('/^Bearer\s+(blush_t_[a-f0-9]{48})$/', trim($cabecera), $m) ? $m[1] : null;
}

function crearToken(PDO $pdo, array $cuerpo): array {
  $aplicacion = (string)($cuerpo['aplicacion'] ?? '');
  if (!isset(APLICACIONES_TOKEN[$aplicacion])) fallar('Aplicación desconocida', 400);
  $usuario = comprobarCredenciales($pdo, $cuerpo);

  $ahora = gmdate('Y-m-d H:i:s');
  $pdo->prepare('DELETE FROM tokens WHERE expira < ?')->execute([$ahora]);
  // Como mucho TOKENS_POR_USUARIO abiertos: al pasar, se cierra el más antiguo
  $abiertos = $pdo->prepare('SELECT id FROM tokens WHERE usuario_id = ? ORDER BY id DESC');
  $abiertos->execute([$usuario['id']]);
  foreach (array_slice($abiertos->fetchAll(PDO::FETCH_COLUMN), TOKENS_POR_USUARIO - 1) as $viejo) $pdo->prepare('DELETE FROM tokens WHERE id = ?')->execute([$viejo]);

  $token = 'blush_t_' . bin2hex(random_bytes(24));
  $expira = gmdate('Y-m-d H:i:s', time() + HORAS_TOKEN * 3600);
  $origen = parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST) ?: null;
  $pdo->prepare('INSERT INTO tokens (usuario_id, hash, aplicacion, origen, expira, ultimo_uso) VALUES (?, ?, ?, ?, ?, ?)')
      ->execute([$usuario['id'], hash('sha256', $token), $aplicacion, $origen, $expira, $ahora]);
  $GLOBALS['usuario_actual'] = ['id' => (int)$usuario['id'], 'nombre' => $usuario['nombre'], 'rol' => $usuario['rol']];
  registrar($pdo, 'entrar', 'sesion', (int)$usuario['id'], "{$usuario['nombre']} ha conectado " . APLICACIONES_TOKEN[$aplicacion] . ($origen ? " desde $origen" : ''));
  return ['token' => $token, 'expira' => $expira . 'Z', 'horas' => HORAS_TOKEN];
}

// Usuario dueño del token (o 401). Carga el usuario igual que una sesión: un cambio de rol se aplica al momento.
function usuarioToken(PDO $pdo, string $token): array {
  $consulta = $pdo->prepare('SELECT id, usuario_id, expira, ultimo_uso FROM tokens WHERE hash = ?');
  $consulta->execute([hash('sha256', $token)]);
  $fila = $consulta->fetch();
  $ahora = gmdate('Y-m-d H:i:s');
  if (!$fila || $fila['expira'] < $ahora) fallar('Tu sesión ha caducado. Vuelve a iniciar sesión.', 401);
  // Recuperar la contraseña borra los tokens, así que un token que existe siempre es posterior
  $_SESSION = ['usuario_id' => (int)$fila['usuario_id'], 'entrada' => PHP_INT_MAX];
  $usuario = cargarUsuario($pdo) ?? fallar('Tu sesión ha caducado. Vuelve a iniciar sesión.', 401);
  // Se anota el uso como mucho una vez por minuto, para no escribir en cada petición
  if (strtotime($ahora) - strtotime((string)$fila['ultimo_uso']) > 60) $pdo->prepare('UPDATE tokens SET ultimo_uso = ? WHERE id = ?')->execute([$ahora, $fila['id']]);
  $GLOBALS['token_id'] = (int)$fila['id'];
  return $usuario;
}

function listarTokens(PDO $pdo, array $usuario): array {
  $consulta = $pdo->prepare('SELECT id, aplicacion, origen, expira, ultimo_uso, creado FROM tokens WHERE usuario_id = ? AND expira >= ? ORDER BY id DESC');
  $consulta->execute([$usuario['id'], gmdate('Y-m-d H:i:s')]);
  return array_map(fn($f) => ['id' => (int)$f['id'], 'aplicacion' => APLICACIONES_TOKEN[$f['aplicacion']] ?? $f['aplicacion'], 'origen' => $f['origen'],
    'expira' => $f['expira'], 'ultimo_uso' => $f['ultimo_uso'], 'creado' => $f['creado'], 'actual' => (int)$f['id'] === ($GLOBALS['token_id'] ?? null)], $consulta->fetchAll());
}

function cerrarToken(PDO $pdo, array $usuario, int $id): void {
  $borrar = $pdo->prepare('DELETE FROM tokens WHERE id = ? AND usuario_id = ?');
  $borrar->execute([$id, $usuario['id']]);
  if (!$borrar->rowCount()) fallar('Esa conexión ya no existe.', 404);
  registrar($pdo, 'salir', 'sesion', $usuario['id'], "Conexión de aplicación cerrada por {$usuario['nombre']}");
}
