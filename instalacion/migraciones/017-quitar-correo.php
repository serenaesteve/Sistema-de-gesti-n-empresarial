<?php
// v5.4 · Se quita el correo de la v5.3: la tabla y las columnas que añadió su migración 016.
return [
  'version' => '5.4',
  'descripcion' => 'Quitar la verificación de email y la recuperación de contraseña',
  'aplicar' => function (PDO $pdo, array $esquema) {
    $pdo->exec('DROP TABLE IF EXISTS tokens_correo');
    foreach (['email_verificado', 'sesiones_desde'] as $columna) {
      if (in_array($columna, columnas($pdo, 'usuarios'), true)) $pdo->exec("ALTER TABLE usuarios DROP COLUMN $columna");
    }
    $pdo->exec("DELETE FROM migraciones WHERE id = '016-correo'");
  },
];
