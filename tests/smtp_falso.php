<?php
// Servidor SMTP falso para las pruebas: guarda cada mensaje en una carpeta, sin enviar nada a Internet.
// Si el cliente se autentica, exige usuario «erp» y contraseña «clave-correcta».
// Uso: php tests/smtp_falso.php 8769 carpeta

[, $puerto, $carpeta] = $argv;
$servidor = stream_socket_server("tcp://127.0.0.1:$puerto", $numero, $error) or exit("No se pudo abrir el puerto: $error\n");

while ($cliente = @stream_socket_accept($servidor, 3600)) {
  $escribir = fn(string $linea) => fwrite($cliente, "$linea\r\n");
  $escribir('220 falso ESMTP');
  $sobre = ['de' => '', 'para' => []];
  while (($linea = fgets($cliente)) !== false) {
    $orden = strtoupper(substr(trim($linea), 0, 4));
    if ($orden === 'EHLO') { $escribir('250-falso'); $escribir('250 AUTH PLAIN'); }
    elseif ($orden === 'AUTH') { $escribir(base64_decode(explode(' ', trim($linea))[2] ?? '') === "\0erp\0clave-correcta" ? '235 ok' : '535 credenciales'); }
    elseif ($orden === 'MAIL') { $sobre['de'] = trim(substr($linea, 10)); $escribir('250 ok'); }
    elseif ($orden === 'RCPT') { $sobre['para'][] = trim(substr($linea, 8), " <>\r\n"); $escribir('250 ok'); }
    elseif ($orden === 'DATA') {
      $escribir('354 adelante');
      $datos = '';
      while (($parte = fgets($cliente)) !== false && rtrim($parte, "\r\n") !== '.') $datos .= $parte;
      [$cabeceras, $cuerpo] = explode("\r\n\r\n", $datos, 2) + [1 => ''];
      file_put_contents(sprintf('%s/%s.json', $carpeta, str_pad((string)hrtime(true), 20, '0', STR_PAD_LEFT)), json_encode([
        'para' => $sobre['para'], 'cabeceras' => $cabeceras, 'texto' => base64_decode($cuerpo),
      ], JSON_UNESCAPED_UNICODE));
      $escribir('250 guardado');
    }
    elseif ($orden === 'QUIT') { $escribir('221 adios'); break; }
    else { $escribir('500 orden desconocida'); }
  }
  fclose($cliente);
}
