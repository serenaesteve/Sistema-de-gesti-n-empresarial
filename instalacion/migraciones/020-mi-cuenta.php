<?php
// v6.1 · Recuperar la contraseña por correo: enlaces de un solo uso y desde cuándo valen las sesiones.
return [
  'version' => '6.1',
  'descripcion' => 'Recuperar la contraseña por correo',
  'aplicar' => function (PDO $pdo, array $esquema) {
    anadirColumna($pdo, 'usuarios', 'sesiones_desde', 'INTEGER');
    crearTablas($pdo, $esquema, ['tokens_correo']);
    crearIndice($pdo, 'idx_tokens_correo_usuario', 'tokens_correo', 'usuario_id');
  },
];
