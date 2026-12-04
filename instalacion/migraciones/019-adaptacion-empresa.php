<?php
// v6.0 · RA4: adaptación a cada empresa (campos, tablas, formularios, procesos y vistas), paneles de control,
// informes a medida, acceso de otras aplicaciones con token (serena | iu) e integración con SBD.
return [
  'version' => '6.0',
  'descripcion' => 'Personalización, paneles, informes a medida, tokens e integración con SBD',
  'aplicar' => function (PDO $pdo, array $esquema) {
    crearTablas($pdo, $esquema, ['personalizaciones', 'paneles', 'informes_medida', 'tokens', 'sincronizaciones', 'procedimientos_versiones']);
    crearIndice($pdo, 'idx_tokens_usuario', 'tokens', 'usuario_id');
    crearIndice($pdo, 'idx_personalizaciones_tipo', 'personalizaciones', 'tipo, recurso');
  },
];
