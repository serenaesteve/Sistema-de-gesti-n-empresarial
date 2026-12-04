<?php
// v5.2 · Crear cuenta desde la pantalla de acceso: intentos por origen.
return [
  'version' => '5.2',
  'descripcion' => 'Crear cuenta desde la pantalla de acceso',
  'aplicar' => function (PDO $pdo, array $esquema) {
    crearTablas($pdo, $esquema, ['altas_cuenta']);
    crearIndice($pdo, 'idx_altas_cuenta_origen', 'altas_cuenta', 'origen, creado');
  },
];
