<?php
// Lo que cada persona hace con su propia cuenta (v6.1): descargar sus datos, borrar su cuenta y recuperar la
// contraseña por correo. Las dos primeras son los derechos de acceso, portabilidad y supresión (ver privacidad.html).

const MINUTOS_RECUPERAR = 60;       // lo que dura el enlace para cambiar la contraseña
const MINUTOS_ENTRE_CORREOS = 10;   // entre dos enlaces a la misma cuenta: nadie puede llenar un buzón ajeno
const ESPERA_CORREO = 2.0;          // segundos que tarda como mínimo «recuperar»: exista o no el email, tarda lo mismo

// Tablas internas que no son datos de la persona: no van en su descarga
const TABLAS_INTERNAS = ['usuarios', 'claves_api', 'tokens', 'tokens_correo', 'peticiones', 'metricas', 'consultas_lentas',
  'altas_cuenta', 'intentos_entrada', 'migraciones'];

// ---------- Descargar mis datos ----------

function exportarMisDatos(PDO $general, PDO $pdo, array $config, array $esquema, array $usuario, bool $cuentaPropia): never {
  $consulta = $general->prepare('SELECT nombre, email, rol, creado FROM usuarios WHERE id = ?');
  $consulta->execute([$usuario['id']]);
  $datos = [
    'cuenta' => $consulta->fetch(),
    'exportado' => date('c'),
    'aplicaciones_conectadas' => listarTokens($general, $usuario),
  ];
  // Una cuenta de empresa se lleva su ERP entero; el resto de cuentas trabajan en el ERP de la empresa, que no es suyo
  if ($cuentaPropia) $datos['erp'] = array_diff_key(datosCopia($pdo, $config, $esquema)['tablas'], array_flip(TABLAS_INTERNAS));

  registrar($general, 'exportar', 'usuarios', $usuario['id'], "{$usuario['nombre']} ha descargado sus datos");
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="mis-datos-blush-' . date('Y-m-d') . '.json"');
  echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
  exit;
}

// ---------- Borrar mi cuenta ----------

function borrarMiCuenta(PDO $general, array $config, array $usuario, array $entrada): array {
  if ($usuario['rol'] !== 'equipo') fallar('Esta cuenta la crea y la borra administración.', 403);
  if (($entrada['confirmacion'] ?? '') !== 'BORRAR') fallar('Revisa los campos marcados', 422, ['confirmacion' => 'Escribe BORRAR en mayúsculas']);

  $fila = usuarioPorEmail($general, (string)$usuario['email']);
  $intentos = frenarIntentos($general, (string)$usuario['email']);
  if (!$fila || !password_verify((string)($entrada['clave'] ?? ''), $fila['clave'])) {
    $intentos['fallo']();
    usleep(600000);
    fallar('Revisa los campos marcados', 422, ['clave' => 'La contraseña no es correcta']);
  }
  // Sus datos de SBD no viven en este servidor: borrarlos es cosa de administración
  if (function_exists('configSbd') && configSbd(strtolower((string)$usuario['email']))) {
    fallar('Esta cuenta está conectada a SBD. Pide a administración que la borre.', 409);
  }

  $archivos = archivosCuenta($general, $config, $usuario['id']);
  $general->beginTransaction();
  try {
    foreach (['tokens', 'tokens_correo'] as $tabla) $general->prepare("DELETE FROM $tabla WHERE usuario_id = ?")->execute([$usuario['id']]);
    $general->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$usuario['id']]);
    registrar($general, 'borrar', 'usuarios', $usuario['id'], "{$usuario['nombre']} ha borrado su cuenta y sus datos");
    $general->commit();
  } catch (Throwable $e) {
    $general->rollBack();
    throw $e;
  }
  borrarArchivos($archivos);
  return ['borrada' => true];
}

// ---------- Recuperar la contraseña por correo ----------

// Antes de responder a quien pide un correo: una cuenta que existe no tiene que tardar más que una que no
function igualarTiempo(float $inicio): void {
  usleep((int)(max(0, ESPERA_CORREO - (microtime(true) - $inicio)) * 1000000));
}

// Crea un enlace de un solo uso: en la base de datos queda su huella, no el enlace.
// Devuelve null si a este usuario ya se le mandó uno hace poco.
function enlaceCorreo(PDO $pdo, int $usuario, int $segundos): ?string {
  $reciente = $pdo->prepare('SELECT COUNT(*) FROM tokens_correo WHERE usuario_id = ? AND creado >= ?');
  $reciente->execute([$usuario, gmdate('Y-m-d H:i:s', time() - MINUTOS_ENTRE_CORREOS * 60)]);
  if ((int)$reciente->fetchColumn()) return null;

  $token = bin2hex(random_bytes(32));
  $pdo->prepare('DELETE FROM tokens_correo WHERE usuario_id = ?')->execute([$usuario]);
  $pdo->prepare('INSERT INTO tokens_correo (usuario_id, tipo, hash, caduca) VALUES (?, ?, ?, ?)')
      ->execute([$usuario, 'recuperar', hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $segundos)]);
  return $token;
}

// La respuesta y el tiempo son iguales exista o no el email: no se puede averiguar quién tiene cuenta.
function recuperarClave(PDO $pdo, array $config, array $entrada): array {
  $inicio = microtime(true);
  $correo = configCorreo() ?? fallar('La recuperación de contraseña no está disponible.', 503);
  $respuesta = ['enviado' => true];
  if (trim((string)($entrada['web'] ?? '')) !== '') return $respuesta;   // campo trampa: un robot

  // Mismo límite por origen que las altas: con un solo contador, cambiar de pantalla no da más intentos
  $origen = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($config['instalacion']['fecha'] ?? 'blush'));
  $recientes = $pdo->prepare('SELECT COUNT(*) FROM altas_cuenta WHERE origen = ? AND creado >= ?');
  $recientes->execute([$origen, gmdate('Y-m-d H:i:s', time() - 3600)]);
  if ((int)$recientes->fetchColumn() >= ALTAS_POR_HORA) fallar('Demasiados intentos seguidos. Inténtalo dentro de un rato.', 429);
  $email = is_string($entrada['email'] ?? null) ? trim($entrada['email']) : '';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fallar('Revisa los campos marcados', 422, ['email' => 'Email no válido']);
  $pdo->prepare('INSERT INTO altas_cuenta (origen) VALUES (?)')->execute([$origen]);

  $usuario = usuarioPorEmail($pdo, $email);
  if ($usuario && $usuario['rol'] !== 'pendiente' && ($token = enlaceCorreo($pdo, (int)$usuario['id'], MINUTOS_RECUPERAR * 60)) !== null) {
    enviarOAnotar($pdo, $correo, $usuario['email'], 'Recupera tu contraseña',
      "Hola, {$usuario['nombre']}:\n\nPara elegir una contraseña nueva, abre este enlace (caduca en " . MINUTOS_RECUPERAR . " minutos):\n\n{$correo['url']}#/restablecer?t=$token\n\n"
      . "Si no lo has pedido tú, ignora este mensaje: tu contraseña no cambia.\n");
  }
  igualarTiempo($inicio);
  return $respuesta;
}

function restablecerClave(PDO $pdo, array $entrada): array {
  $consulta = $pdo->prepare('SELECT u.* FROM tokens_correo t JOIN usuarios u ON u.id = t.usuario_id WHERE t.hash = ? AND t.caduca >= ?');
  $consulta->execute([hash('sha256', is_string($entrada['token'] ?? null) ? $entrada['token'] : ''), gmdate('Y-m-d H:i:s')]);
  $usuario = $consulta->fetch() ?: fallar('Este enlace no es válido o ya ha caducado.', 410);

  // Se valida antes de gastar el enlace: una contraseña corta no obliga a pedir otro
  $clave = is_string($entrada['clave'] ?? null) ? $entrada['clave'] : '';
  if (mb_strlen($clave) < 8) fallar('Revisa los campos marcados', 422, ['clave' => 'Mínimo 8 caracteres']);
  if (mb_strlen($clave) > 200) fallar('Revisa los campos marcados', 422, ['clave' => 'Máximo 200 caracteres']);
  if ($clave !== trim($clave)) fallar('Revisa los campos marcados', 422, ['clave' => 'No puede empezar ni terminar con espacios']);

  // Las sesiones y las aplicaciones conectadas dejan de valer: quizá no eran suyas
  $pdo->beginTransaction();
  try {
    $pdo->prepare('UPDATE usuarios SET clave = ?, sesiones_desde = ? WHERE id = ?')->execute([password_hash($clave, PASSWORD_DEFAULT), time(), $usuario['id']]);
    foreach (['tokens_correo', 'tokens'] as $tabla) $pdo->prepare("DELETE FROM $tabla WHERE usuario_id = ?")->execute([$usuario['id']]);
    $GLOBALS['usuario_actual'] = ['id' => 0, 'nombre' => 'Recuperación de contraseña', 'rol' => 'formulario'];
    registrar($pdo, 'editar', 'usuarios', (int)$usuario['id'], "Contraseña de «{$usuario['nombre']}» cambiada con un enlace por correo");
    $pdo->commit();
  } catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
  }
  if ($correo = configCorreo()) {
    enviarOAnotar($pdo, $correo, $usuario['email'], 'Tu contraseña ha cambiado',
      "Hola, {$usuario['nombre']}:\n\nLa contraseña de tu cuenta ha cambiado y se han cerrado las sesiones abiertas.\n\n"
      . "Si no has sido tú, recupérala cuanto antes en {$correo['url']}\n");
  }
  return ['cambiada' => true];
}
