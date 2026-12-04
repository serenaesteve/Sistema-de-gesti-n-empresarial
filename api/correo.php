<?php
// Correo saliente por SMTP, sin librerías.
//
// La configuración está en datos/correo.json, junto a instalacion.json: fuera de git y bloqueada en Apache.
//   {"host": "smtp.ionos.es", "puerto": 587, "usuario": "…", "clave": "…", "remitente": "…", "url": "https://…/"}
//   cifrado: "starttls" (por defecto), "ssl" (puerto 465) o "ninguno" (solo para las pruebas automáticas)
// Sin ese archivo el ERP funciona sin correo: no hay recuperación de contraseña ni verificación de email.
// «url» es la dirección de los enlaces de los correos: no se saca de la petición, porque la cabecera Host
// la decide quien pide y un enlace de recuperación podría acabar apuntando a otra web.

function rutaCorreo(): string {
  return dirname(rutaInstalacion()) . '/correo.json';
}

function configCorreo(): ?array {
  $ruta = rutaCorreo();
  if (!is_readable($ruta)) return null;
  $correo = json_decode((string)file_get_contents($ruta), true);
  return is_array($correo) && !empty($correo['host']) && !empty($correo['remitente']) && !empty($correo['url']) ? $correo : null;
}

// Envía un correo de texto. Lanza una excepción si el servidor no lo acepta (nunca con la contraseña en el mensaje).
function enviarCorreo(array $correo, string $para, string $asunto, string $texto): void {
  $remitente = (string)$correo['remitente'];
  if (!filter_var($para, FILTER_VALIDATE_EMAIL) || !filter_var($remitente, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Dirección de correo no válida');

  $host = (string)$correo['host'];
  $cifrado = $correo['cifrado'] ?? 'starttls';
  $contexto = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);
  $direccion = ($cifrado === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . (int)($correo['puerto'] ?? 587);
  $smtp = @stream_socket_client($direccion, $numero, $error, 10, STREAM_CLIENT_CONNECT, $contexto);
  if (!$smtp) throw new RuntimeException("No se pudo conectar con $host: $error");
  stream_set_timeout($smtp, 15);

  // Lee una respuesta (puede ocupar varias líneas: «250-…» hasta «250 …») y comprueba su código
  $leer = function (string $paso, array $esperados) use ($smtp): string {
    $respuesta = '';
    do {
      $linea = fgets($smtp, 1024);
      if ($linea === false) throw new RuntimeException("El servidor de correo cerró la conexión en $paso");
      $respuesta .= $linea;
    } while (($linea[3] ?? ' ') === '-');
    if (!in_array((int)substr($linea, 0, 3), $esperados, true)) throw new RuntimeException("Correo rechazado en $paso: " . trim($linea));
    return $respuesta;
  };
  $pedir = function (string $orden, string $paso, array $esperados) use ($smtp, $leer): string {
    fwrite($smtp, "$orden\r\n");
    return $leer($paso, $esperados);
  };

  try {
    $nombreLocal = (string)(parse_url((string)$correo['url'], PHP_URL_HOST) ?: 'localhost');
    $leer('la conexión', [220]);
    $capacidades = $pedir("EHLO $nombreLocal", 'EHLO', [250]);
    if ($cifrado === 'starttls') {
      // Sin cifrado no se manda nada: la contraseña y los enlaces no pueden viajar en claro
      if (!str_contains(strtoupper($capacidades), 'STARTTLS')) throw new RuntimeException('El servidor de correo no ofrece cifrado (STARTTLS)');
      $pedir('STARTTLS', 'STARTTLS', [220]);
      if (!@stream_socket_enable_crypto($smtp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('No se pudo cifrar la conexión: certificado no válido');
      $pedir("EHLO $nombreLocal", 'EHLO', [250]);
    }
    if (!empty($correo['usuario'])) {
      $pedir('AUTH PLAIN ' . base64_encode("\0{$correo['usuario']}\0{$correo['clave']}"), 'la autenticación', [235]);
    }
    $pedir("MAIL FROM:<$remitente>", 'MAIL FROM', [250]);
    $pedir("RCPT TO:<$para>", 'RCPT TO', [250, 251]);
    $pedir('DATA', 'DATA', [354]);

    $encabezado = fn(string $valor) => '=?UTF-8?B?' . base64_encode($valor) . '?=';
    $mensaje = [
      'Date: ' . date('r'),
      'From: ' . $encabezado((string)($correo['nombre'] ?? 'serena | blush')) . " <$remitente>",
      "To: <$para>",
      'Subject: ' . $encabezado($asunto),
      'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($remitente, '@'), 1) . '>',
      'MIME-Version: 1.0',
      'Content-Type: text/plain; charset=UTF-8',
      'Content-Transfer-Encoding: base64',
      '',
      chunk_split(base64_encode($texto), 76, "\r\n"),
    ];
    $pedir(implode("\r\n", $mensaje) . "\r\n.", 'el envío', [250]);
    fwrite($smtp, "QUIT\r\n");
  } finally {
    fclose($smtp);
  }
}

// Envía y, si falla, lo deja como incidencia: quien lo pide no debe saber nada, pero administración sí.
function enviarOAnotar(PDO $pdo, array $correo, string $para, string $asunto, string $texto): void {
  try {
    enviarCorreo($correo, $para, $asunto, $texto);
  } catch (Throwable $e) {
    error_log('Correo no enviado: ' . $e->getMessage());
    try {
      $titulo = 'Falla el envío de correos';
      $abierta = $pdo->prepare("SELECT COUNT(*) FROM incidencias WHERE titulo = ? AND estado <> 'resuelta'");
      $abierta->execute([$titulo]);
      if ((int)$abierta->fetchColumn()) return;
      $pdo->prepare('INSERT INTO incidencias (titulo, fecha, tipo, gravedad, estado, descripcion) VALUES (?, ?, ?, ?, ?, ?)')
          ->execute([$titulo, date('Y-m-d'), 'sistema', 'alta', 'abierta', mb_substr($e->getMessage(), 0, 500)]);
    } catch (Throwable) {
      // El error ya está en el registro de PHP
    }
  }
}
