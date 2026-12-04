## La empresa: Lluerna Ceràmica S.L.

Para este RA he puesto el ERP a trabajar para una empresa: **Lluerna Ceràmica**, un taller de cerámica artesana de Manises (València) con seis personas. Tornea a mano vajilla de gres en cuatro colecciones (Albufera, Horta, Salnitre y Mediterrània, de reflejo metálico) y la vende a restaurantes, hoteles, tiendas de decoración y distribuidores, y a particulares por su tienda online. También hace **encargos a medida**: platos con el logotipo de un restaurante o con un esmalte exclusivo.

> La empresa y sus datos son **inventados**, aunque están hechos para que se comporten como los de una empresa real: 42 clientes, 36 productos, 4 proveedores y catorce meses de actividad (unos 420 pedidos, 400 facturas, 250 lotes de producción y 40 encargos). Los NIF, CIF e IBAN tienen bien sus dígitos de control y los correos son del dominio reservado `.example`, así que no pertenecen a nadie.

Trabaja en el ERP publicado (erp.serenaesteve.com), en **su propia cuenta de empresa**: solo se ve entrando con ella. Todo lo de este RA está en `empresa/lluerna/`:

| Archivo | Qué es |
|---|---|
| `datos/*.csv` | Sus hojas de Excel de antes del ERP: clientes, proveedores y catálogo (las genera `generar.py`) |
| `personalizacion.json` | Su adaptación del ERP: campos, tablas, formularios, procesos y vistas |
| `procedimientos.sbd` | Sus procedimientos almacenados, en el lenguaje de SBD |
| `analisis.php` | Sus consultas, informes a medida y paneles de control |
| `cargar.php` | Lo carga todo en una cuenta y simula los catorce meses de actividad con las mismas reglas del ERP |

![Panel de dirección de Lluerna](docs/capturas/ra4-panel-direccion.png)

---

## a) Qué se puede adaptar del ERP

Antes de tocar nada, estudié qué necesitaba Lluerna que el ERP no traía, y de qué forma se podía adaptar **sin cambiar el código para un solo cliente**:

| Lo que necesita Lluerna | Cómo se adapta | Dónde |
|---|---|---|
| Saber de qué colección es cada pieza, su coste, su esmalte y cuánto tarda en fabricarse | **Campos propios** en Productos | Administración → Personalizar |
| Distinguir restaurantes, hoteles, tiendas… y sus condiciones de pago | Campos propios en Clientes | Personalizar |
| Llevar los encargos a medida y los lotes que pasan por el torno y el horno | **Tablas propias**: Encargos y Lotes de producción | Personalizar → Nueva tabla |
| Que un encargo no se salte pasos y que lo fabricado sume stock | **Procesos** con pasos, datos obligatorios por paso y acciones automáticas | Personalizar → Proceso |
| Formularios con sus nombres («Nombre comercial», «Razón social») y ordenados por secciones | **Diseño de formularios y listados** | Personalizar → Formulario y listado |
| Consultas que preguntan un dato cada vez | Filtros «Preguntar» en las consultas guardadas | Análisis → Consultas |
| Su tarifa de precios, la hoja del taller, el libro de facturas para la gestoría | **Informes a medida**, con su logotipo y su color | Análisis → Informes a medida |
| Ver de un vistazo cómo va el negocio y el taller | **Paneles de control** que diseña la propia empresa | Análisis → Paneles de control |
| Cálculos que se repiten (cierre de mes, qué tornear, mermas de cada horno) | **Procedimientos almacenados** en SBD | Datos → Integraciones |
| Trabajar también desde otra interfaz | **Integración** con serena \| iu (Desarrollo de interfaces) | Datos → Integraciones |

**Lo que no se puede adaptar, y por qué:**

- Los campos que trae el ERP no se pueden borrar ni cambiar de tipo: otras partes del programa los usan (el stock, la facturación). Sí se les puede cambiar el nombre, ocultarlos o hacerlos obligatorios.
- Las tablas de **Usuarios** y **Facturas** no se personalizan: la primera es de seguridad y la segunda tiene reglas legales (una factura emitida no se cambia).
- Un campo propio no puede cambiar de tipo, porque los datos guardados dejarían de valer. Hay que crear otro.
- Hay límites: 40 campos y 12 tablas propias por empresa, para que nadie pueda llenar el servidor.

**Cómo funciona por dentro.** El ERP siempre se ha construido a partir de un esquema (`api/esquema.php`): de ahí salen las tablas, los formularios, la validación y los listados. Lo que adapta cada empresa se guarda en una tabla de su base de datos (`personalizaciones`) y se mezcla con el esquema en cada petición (`api/personalizacion.php`). Por eso un campo nuevo aparece solo en el formulario, en el listado, en el importador, en las consultas, en las copias de seguridad y también en serena | iu.

Todo lo adaptado se puede **exportar como un paquete** (un JSON) e importar en otra instalación. Así se cargó la de Lluerna: `empresa/lluerna/personalizacion.json`.

---

## b) Campos, tablas y vistas

**Campos.** Cada campo propio es una columna nueva de la base de datos (`ALTER TABLE … ADD COLUMN`). En las tablas del ERP su nombre empieza por `x_` (`x_coleccion`), para que una versión nueva del ERP nunca choque con ellos. Hay trece tipos: texto, número, importe, fecha, lista de opciones con colores, sí o no, email, teléfono, NIF, código postal, IBAN y enlace a otra tabla. El ERP comprueba cada uno igual que los suyos.

Lluerna tiene 11 campos propios. En Productos: colección, esmalte, coste de fabricación, plazo de fabricación, peso y «apto para lavavajillas». En Clientes: canal, condiciones de pago y persona de contacto. En Pedidos: canal de venta y entrega prevista.

![Campos de Productos](docs/capturas/ra4-personalizar-campos.png)

![Añadir un campo](docs/capturas/ra4-personalizar-nuevo-campo.png)

**Tablas.** Una tabla propia tiene su menú, su listado, su formulario, su importación y su exportación, igual que Clientes o Pedidos. Lluerna tiene dos:

- **Encargos** (`x_encargos`): título, cliente, pieza de base, unidades, precio pactado, qué lleva de especial, fase, fechas y el pedido que genera.
- **Lotes de producción** (`x_lotes_de_produccion`): código, pieza, piezas torneadas, fase, horno, temperatura, piezas buenas, mermas y el encargo al que pertenece.

![Nueva tabla](docs/capturas/ra4-personalizar-nueva-tabla.png)

![Encargos](docs/capturas/ra4-encargos.png)

**Borrar un campo** borra su columna y sus datos, pide confirmación con el número de registros afectados y lo quita también de los formularios. Si un proceso lo usa, no deja borrarlo.

**Vistas.** Desde Consultas, una consulta se puede guardar **como vista de la base de datos** (`CREATE VIEW`). Queda dentro de la base de datos, como una tabla de solo lectura que pueden usar los informes, los paneles, la consola SQL u otro programa. Lluerna tiene tres: encargos en curso, mermas por horno y clientes por canal. Si se borra un campo que una vista usaba, el ERP borra esa vista y avisa.

![Vistas](docs/capturas/ra4-vistas.png)

---

## c) Consultas

Las consultas guardadas del RA3 ahora pueden **preguntar un dato cada vez que se ejecutan**: en el filtro se marca «Preguntar» y se escribe la pregunta. Al ejecutarla, el ERP abre una ventana con esas preguntas; las consultas que preguntan se marcan en la lista.

Lluerna tiene cinco:

| Consulta | Qué pregunta |
|---|---|
| Clientes de un canal | El canal (restaurante, hotel…) |
| Pedidos de un cliente desde una fecha | El cliente y la fecha |
| Lotes de una pieza | La pieza |
| Ventas de cada mes por canal de venta | Nada: es una tabla cruzada meses × canal |
| Piezas con poco stock | Nada |

Los valores siempre viajan como parámetros (`?`), nunca pegados al SQL.

![Consulta que pregunta](docs/capturas/ra4-consulta-pregunta.png)

---

## d) Formularios de entrada y procesos

**Formularios.** Para cada tabla se puede decidir el orden de los campos, agruparlos en secciones con título, cambiarles el nombre, añadir una ayuda debajo, hacerlos obligatorios u ocultarlos, ponerles un valor por defecto y elegir las columnas del listado. Por ejemplo, en Clientes de Lluerna «Nombre» pasa a ser «Nombre comercial» y «Empresa», «Razón social», con las secciones Datos fiscales y Contacto.

El ERP no deja hacer algo sin sentido: ocultar un campo obligatorio sin valor por defecto (nadie podría rellenarlo).

![Diseño del formulario](docs/capturas/ra4-personalizar-formulario.png)

![Formulario de cliente con secciones](docs/capturas/ra4-cliente-formulario-secciones.png)

**Procesos.** Un proceso ordena los pasos de un campo de estado. Para cada paso se decide:

- a qué otros pasos se puede ir (una tabla de casillas: «de presupuesto a aprobado»…);
- qué datos tienen que estar rellenos para llegar a él;
- qué hace el ERP solo al llegar: poner la fecha de hoy, **sumar unidades al stock**, **crear un pedido de venta** o avisar en Incidencias.

El ERP comprueba los pasos en el servidor: da igual que el cambio venga de la pantalla, de serena \| iu o de la API.

Los tres procesos de Lluerna:

| Proceso | Pasos | Lo que hace solo |
|---|---|---|
| Pedido de venta | pendiente → enviado → entregado (o cancelado) | — |
| Encargo a medida | presupuesto → aprobado → en producción → listo → entregado (o cancelado) | Para aprobarlo hacen falta la pieza, las unidades, el precio y la fecha. Al entregarlo crea el pedido **con el precio pactado** |
| Lote de producción | torneado → secado → bizcocho → esmaltado → cocción → en almacén (o descartado) | Para cocer hace falta el horno y la temperatura. Al llegar al almacén, **las piezas buenas suman stock** |

Este último resolvió un problema real: en el ERP el stock solo subía al recibir una compra, y Lluerna **fabrica** sus piezas.

![Proceso de un encargo](docs/capturas/ra4-personalizar-proceso.png)

En el listado, cada registro tiene un botón **«Avanzar»** con los pasos siguientes. Si faltan datos, se abre el formulario con el paso ya elegido y los campos que faltan marcados. Arriba del formulario se ven los pasos, con el actual resaltado.

![Avanzar un encargo](docs/capturas/ra4-encargos-avanzar.png)

![Formulario de encargo](docs/capturas/ra4-encargo-formulario.png)

---

## e) Informes personalizados

**Informes a medida.** La empresa diseña sus propios informes en tres pasos:

1. **Los datos:** una tabla, una consulta guardada o una vista; el periodo, que se pregunta al abrirlo; y filtros, fijos o preguntados.
2. **El contenido:** qué columnas y con qué nombre, en qué orden, cuáles se suman, agrupación con subtotales, solo los subtotales (un resumen) y un gráfico.
3. **El aspecto:** título y subtítulo, logotipo y color de la empresa, texto de cabecera, pie, líneas numeradas, hueco para la firma y orientación vertical u horizontal.

Antes de guardarlo se ve una vista previa. Se abre en una página para imprimir o **guardar en PDF**, o se descarga en Excel o CSV.

Los cinco informes de Lluerna:

- **Tarifa de precios**, por colección.
- **Ventas por cliente**, con subtotales y gráfico.
- **Hoja de producción del taller**, por fase y con firma.
- **Libro de facturas emitidas** para la gestoría, en horizontal.
- **Mermas por horno**.

![Informes a medida](docs/capturas/ra4-informes-medida.png)

![Editor de un informe](docs/capturas/ra4-informe-editor.png)

![Ventas por cliente, para imprimir](docs/capturas/ra4-informe-ventas-cliente.png)

**La factura con la identidad de la empresa.** En Ajustes hay una sección nueva, «Identidad de la empresa»: logotipo (PNG, JPG o WebP de hasta 150 KB), color, IBAN, condiciones de pago y pie de factura. La factura y los informes la usan.

![Factura de Lluerna](docs/capturas/ra4-factura-lluerna.png)

---

## f) Paneles de control

Cada empresa compone sus paneles con **piezas**. Una pieza tiene:

- **una fuente de datos:** una cifra del negocio comparada con el periodo anterior, cuántos registros cumplen algo, el reparto por un estado, un informe del ERP, una consulta guardada, una vista, un procedimiento almacenado de SBD o los últimos registros de una tabla;
- **una forma de verla:** cifra, columnas, barras, anillo, tabla o lista;
- **un ancho:** de un cuarto a la página entera.

Se editan en la misma pantalla: añadir, cambiar, mover, ensanchar y quitar, también con el teclado. Antes de añadir una pieza se ve con los datos reales. Cada pieza se calcula por separado: si una falla (por ejemplo, porque se ha borrado su vista), las demás se ven y esa explica el porqué.

Lluerna tiene tres paneles:

| Panel | Para qué |
|---|---|
| **Dirección** | Ventas del mes, ticket medio, facturado del año, pedidos sin facturar, ventas de 12 meses, ventas por canal, mejores clientes, clientes a los que llamar y margen por colección |
| **Taller** | Lotes en el taller, encargos en producción, piezas con poco stock, encargos por fase, qué tornear y mermas por horno |
| **Comercial** | Pedidos del mes, clientes nuevos y potenciales, clientes por canal, últimos pedidos y ventas por mes y canal |

![Panel del taller](docs/capturas/ra4-panel-taller.png)

![Editar un panel](docs/capturas/ra4-panel-editar.png)

---

## g) Procedimientos almacenados de servidor

SQLite, la base de datos del ERP, no tiene procedimientos almacenados. Por eso el ERP se conecta con **SBD**, el motor de bases de datos que hice en Acceso a Datos. Allí los procedimientos se guardan en el servidor y se escriben en su lenguaje, en español, no en SQL:

```
crear procedimiento mermas_por_horno(desde, hasta) {
  buscar x_lotes_de_produccion como lo {
    donde lo.fase = "en almacén" y lo.fecha_fin entre :desde y :hasta
    agrupar lo.horno
    mostrar lo.horno como horno, contar() como lotes, sumar(lo.piezas) como piezas,
            sumar(lo.mermas) como perdidas, redondear(sumar(lo.mermas) * 100.0 / sumar(lo.piezas), 1) como porcentaje
  }
}
```

**Los del ERP** (`integraciones/sbd/procedimientos.sbd`):

- `cerrar_mes`: guarda el resumen de las facturas de un mes en la tabla `cierres`.
- `ventas_por_cliente`.
- `reposicion`: qué reponer para cubrir N días al ritmo de los últimos 90.
- `clientes_dormidos`: los que llevan N días sin comprar.

**Los de Lluerna** (`empresa/lluerna/procedimientos.sbd`):

- `ventas_por_coleccion`: con el margen, que sale del coste de fabricación.
- `ventas_por_canal`.
- `mermas_por_horno`.
- `encargos_pendientes`.

**La adaptación de `reposicion`.** El procedimiento del ERP solo miraba el stock, y en el taller pedía tornear piezas que ya estaban en el horno. La versión de Lluerna suma el **plazo de fabricación** de cada pieza a los días, resta lo que **ya hay en el taller** (lotes sin terminar), deja fuera los complementos (se compran, no se fabrican) y dice **cuántas piezas tornear**.

**Adaptarlos desde el ERP.** En Integraciones se ve el código de cada procedimiento y se puede cambiar o crear uno nuevo. Antes de cambiar nada, SBD lo prueba con otro nombre. Si tiene un error, el procedimiento que había sigue igual y se ve el error con su línea y su columna. Cada cambio guarda una **versión** con quién, cuándo y por qué, y se puede volver a una anterior.

![Procedimientos en Integraciones](docs/capturas/ra4-integraciones.png)

![Adaptar un procedimiento](docs/capturas/ra4-procedimiento-adaptar.png)

![Versiones de reposicion](docs/capturas/ra4-procedimiento-versiones.png)

![Qué tornear](docs/capturas/ra4-procedimiento-resultado.png)

---

## h) Pruebas

Las pruebas automáticas del ERP (`bash tests/ejecutar.sh`) pasan de 105 a **132**, más las de los scripts:

| Grupo | Pruebas | Qué cubren |
|---|---|---|
| Instalación y configuración | 39 | Las del RA2, puestas al día: una base de datos de la v4.0 se actualiza hasta la 6.0 sin perder datos |
| API | 66 | Las de los RA1 a RA3, que siguen pasando |
| **Adaptación a la empresa (nuevas)** | 27 | Campos, tablas, formularios, procesos con sus tres acciones, vistas, paquetes, consultas que preguntan, informes, paneles, tokens y CORS, y la integración con SBD |
| Scripts | 6 | Sincronización nocturna con SBD y la carga entera de Lluerna en una cuenta nueva |
| En el navegador | 33 | Las de los RA anteriores con Playwright (`PYTHON=… bash tests/ejecutar.sh`): siguen pasando con las pantallas nuevas |

Las pruebas de SBD arrancan un SBD temporal y comprueban, entre otras cosas, que un procedimiento con un error no estropea el que había, y que una empresa sin SBD no llega a la base de otra.

Además, lo probé a mano con la cuenta de Lluerna, en el navegador y desde serena | iu.

---

## i) Operaciones e incidencias

**Lo que he hecho, en orden:**

1. Estudié lo que necesitaba la empresa y lo que se podía adaptar (criterio a).
2. Añadí al ERP la personalización: campos, tablas, formularios, procesos y vistas. Es la versión 6.0, con la migración `019`.
3. Hice las consultas que preguntan, los informes a medida, la identidad de la empresa y los paneles.
4. Conecté el ERP con SBD: sincronización, procedimientos almacenados con versiones y consola de solo lectura.
5. Conecté serena | iu con tokens y CORS.
6. Preparé la empresa: sus hojas de Excel, su adaptación, sus procedimientos y el script que la carga.
7. Escribí las pruebas, actualicé el ERP publicado y cargué a Lluerna en su cuenta.

Todo queda anotado en el **Registro** del ERP. Los cambios de la personalización, además, en el historial de Personalizar.

**Incidencias que tuve (y cómo las resolví):**

- **El stock solo subía con las compras**, y Lluerna fabrica. Añadí a los procesos la acción «sumar al stock»: sirve a cualquier empresa que produzca, no solo a esta.
- **El pedido de un encargo salía al precio del catálogo**, no al pactado. La acción «crear pedido» acepta ahora un campo de precio.
- **Diez clientes no se importaban**: sus correos tenían tildes (`lucía@…`). El importador los rechazó, como debe. Corregí la hoja.
- **El CIF y el IBAN que inventé para Lluerna no eran válidos**: el ERP los rechazó en Ajustes. Calculé bien los dígitos de control.
- **El script de carga perdía lo que se programaba para el mismo día** (en PHP, `foreach` recorre una copia del array). Salían 59 facturas en lugar de 400. Lo cambié por un bucle que va sacando la agenda.
- **Al entregar un encargo sin stock, el cambio de fase se quedaba guardado sin su pedido.** Ahora ese paso va en un punto de guardado (`SAVEPOINT`) y, si falla, se deshace solo él.
- **El gráfico «Ventas por canal» dibujaba el número de clientes** y no el importe. Las piezas de los paneles prefieren ahora la columna de dinero.
- **«NaN filas» en las sincronizaciones**: en PHP, `$a + $b` conserva las claves de la izquierda y el JSON se quedaba sin leer. Usé `array_merge`.
- **serena | iu no podía usar la sesión del ERP**: está en otro dominio y la cookie es `SameSite=Strict`. Lo resolví con tokens y CORS (criterio j).
- **Las pruebas fallaban de forma rara**: mi SBD de pruebas usaba el mismo puerto que una prueba del instalador (8791). Además, al acabar quedaba un SBD vivo, porque se mataba la *subshell* y no el proceso. Cambié el puerto y uso `exec`.
- **Al volver a cargar Lluerna, los procedimientos que ya estaban en SBD salían «sin versiones».** Ahora se anotan aunque ya estuvieran.

Lluerna tiene además sus propias incidencias en el ERP: CIF mal en la hoja antigua, un encargo que se saltó la aprobación, mermas del 20 % por un termopar estropeado, la reposición que no contaba el taller y cajas de regalo agotadas. Cada una tiene su causa y su solución.

![Incidencias de Lluerna](docs/capturas/ra4-incidencias.png)

---

## j) Integración con otros sistemas

El ERP se integra con **dos sistemas**:

```
 serena | iu (Desarrollo de interfaces)          ERP serena | blush               SBD (Acceso a Datos)
 otra interfaz para los mismos datos  ──token──▶  la empresa y su adaptación  ──API──▶  base «empresa»: copia de los
 iu.serenaesteve.com                  ◀─ JSON ──  erp.serenaesteve.com        ◀───────  datos y procedimientos almacenados
```

**SBD.** El ERP copia en SBD las tablas de la empresa, también las propias y los campos personalizados:

- crea las tablas que faltan y añade o quita columnas cuando cambia la personalización;
- copia los datos **dentro de una transacción** de SBD: o se copia todo o nada cambia;
- se sincroniza a mano («Sincronizar ahora») y cada noche (`scripts/sincronizar-sbd.php`, en cron);
- la clave de SBD está en el servidor (`datos/integraciones.json`), nunca en la pantalla, para que nadie pueda apuntar el ERP a otra dirección. La base de cada empresa la da de alta `despliegue/integrar-sbd.sh`, con un usuario que solo puede tocar esa base.

**serena \| iu.** Es otra aplicación de gestión, la de Desarrollo de interfaces, que ahora trabaja con los datos del ERP:

- se entra con el email y la contraseña del ERP y recibe un **token** de 12 horas;
- trabaja con los mismos permisos y, en una cuenta de empresa, con su base de datos;
- monta su interfaz con el esquema del ERP, así que **ve las tablas, los campos, las secciones y los procesos de Lluerna sin programar nada en ella**;
- solo las webs de la lista (CORS) pueden llamar a la API desde el navegador, y sin cookies;
- en el ERP, «Aplicaciones conectadas» enseña cada conexión y permite cerrarla.

Las dos integraciones tienen sus pruebas automáticas (criterio h).

---

## Cómo probarlo

```bash
bash tests/ejecutar.sh                                     # todas las pruebas (las de SBD, si está en ../sbd)
python3 empresa/lluerna/generar.py                         # vuelve a generar las hojas de Excel
php empresa/lluerna/cargar.php --cuenta=EMAIL [--vaciar]   # carga Lluerna en una cuenta de empresa
sudo bash despliegue/integrar-sbd.sh EMAIL empresa         # conecta esa cuenta con una base del SBD de producción
```
