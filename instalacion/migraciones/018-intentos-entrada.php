<?php
// v5.5 · Límite de intentos de contraseña: con registro público, cualquiera puede probar contraseñas.
return [
  'version' => '5.5',
  'descripcion' => 'Límite de intentos de contraseña',
  'aplicar' => function (PDO $pdo, array $esquema) {
    crearTablas($pdo, $esquema, ['intentos_entrada']);
    crearIndice($pdo, 'idx_intentos_entrada_origen', 'intentos_entrada', 'origen, creado');
  },
];
