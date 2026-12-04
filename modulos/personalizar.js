// Personalizar (RA4 de 0491, criterios a, b y d): la empresa adapta el ERP sin programar.
//
// A la izquierda, las tablas (las del ERP y las propias); a la derecha, tres apartados de la tabla elegida:
//   · Campos: añadir, cambiar o borrar campos propios (cada uno es una columna nueva en la base de datos).
//   · Formulario y listado: orden, secciones, nombres, ayudas, obligatorios, ocultos, valores por defecto y columnas.
//   · Proceso: los pasos de un campo de estado, qué datos exige cada paso y qué hace el ERP solo al llegar.
// Todo se guarda en la base de datos de la empresa y se puede exportar como paquete para otra instalación.

import { api } from "../nucleo/js/api.js";
import {
  h, icono, formato, insignia, cabeceraPagina, estadoVacio, aviso, confirmar, campoForm, ventanaFormulario, esquemaCambiado, descargar,
} from "../nucleo/js/dom.js";

const APARTADOS = [["campos", "Campos"], ["formulario", "Formulario y listado"], ["proceso", "Proceso"]];
const NOMBRES_COLOR = { gris: "Gris", verde: "Verde", ambar: "Ámbar", azul: "Azul", rojo: "Rojo", rosa: "Rosa" };
const NOMBRES_ICONO = {
  encargo: "Encargo", horno: "Horno", pincel: "Pincel", caja: "Caja", calendario: "Calendario", etiqueta: "Etiqueta",
  herramienta: "Herramienta", camion: "Camión", formularios: "Formulario", productos: "Producto", clientes: "Personas", alerta: "Aviso",
};
// Se recuerda la tabla y el apartado al volver a la pantalla
const estado = { recurso: null, apartado: "campos" };

export async function vista({ puede, consulta }) {
  const datos = await api("personalizar");
  const editar = puede("editar", "personalizar");
  if (consulta?.get("tabla")) estado.recurso = consulta.get("tabla");
  if (!datos.recursos.some((r) => r.id === estado.recurso)) estado.recurso = datos.recursos[0]?.id ?? null;

  const lista = h("nav", { class: "tarjeta vidrio personalizar-tablas", "aria-label": "Tablas" });
  const detalle = h("div", { class: "personalizar-detalle" });
  const raiz = h("section", { class: "vista" },
    cabeceraPagina({
      antetitulo: "Administración",
      titulo: "Personalizar",
      descripcion: "Adapta el ERP a tu empresa: campos y tablas propias, formularios, listados y procesos. Nada de esto toca el código.",
      acciones: [
        h("button", { class: "boton", type: "button", onclick: exportar }, icono("descargar"), "Exportar paquete"),
        editar && h("button", { class: "boton", type: "button", onclick: importar }, icono("subir"), "Importar paquete"),
        editar && h("button", { class: "boton boton--principal", type: "button", onclick: nuevaTabla }, icono("crear"), "Nueva tabla"),
      ],
    }),
    h("div", { class: "rejilla personalizar" }, lista, detalle),
    historial(datos.cambios));

  async function recargar(cambioEsquema = true) {
    if (cambioEsquema) esquemaCambiado();
    raiz.replaceWith(await vista({ puede, consulta: null }));
  }

  // ---------- Lista de tablas ----------

  function pintarLista() {
    const grupo = (titulo, recursos) => recursos.length > 0 && [
      h("h2", { class: "etiqueta" }, titulo),
      h("ul", {}, recursos.map((r) => {
        const propios = r.campos.filter((c) => c.personalizado).length;
        return h("li", {}, h("button", {
          type: "button", class: "tabla-opcion", "aria-current": r.id === estado.recurso ? "true" : null,
          onclick: () => { estado.recurso = r.id; pintarLista(); pintarDetalle(); detalle.querySelector("h2")?.focus(); },
        }, icono(r.icono), h("span", {}, r.titulo),
          propios > 0 && h("span", { class: "contador-mini", title: `${propios} campos propios` }, `+${propios}`),
          datos.flujos[r.id] && h("span", { class: "contador-mini", title: "Tiene un proceso" }, icono("avanzar"))));
      })),
    ];
    lista.replaceChildren(...[
      grupo("Del ERP", datos.recursos.filter((r) => !r.personalizada)),
      grupo("Propias de la empresa", datos.recursos.filter((r) => r.personalizada)),
    ].flat().filter(Boolean));
  }

  // ---------- Detalle de una tabla ----------

  function pintarDetalle() {
    const r = datos.recursos.find((x) => x.id === estado.recurso);
    if (!r) {
      detalle.replaceChildren(h("div", { class: "tarjeta vidrio" }, estadoVacio("personalizar", "No hay tablas que adaptar", "Tu rol no puede ver ninguna.")));
      return;
    }
    const apartados = h("div", { class: "segmentado", role: "group", "aria-label": "Qué adaptar" },
      APARTADOS.map(([id, texto]) => h("button", { type: "button", "aria-pressed": String(estado.apartado === id),
        onclick: () => { estado.apartado = id; pintarDetalle(); } }, texto)));
    const contenido = { campos: apartadoCampos, formulario: apartadoFormulario, proceso: apartadoProceso }[estado.apartado](r);
    detalle.replaceChildren(h("div", { class: "tarjeta vidrio" },
      h("div", { class: "personalizar-cabecera" },
        h("div", {},
          h("h2", { tabindex: "-1" }, r.titulo, h("small", {}, `${formato.numero(r.filas)} ${r.filas === 1 ? "registro" : "registros"} · ${r.personalizada ? "tabla propia" : "tabla del ERP"} · ${r.id}`)),
          h("a", { class: "enlace-ficha", href: `#/${r.id}` }, `Ir a ${r.titulo}`, icono("avanzar"))),
        h("div", { class: "pagina-acciones" }, apartados,
          r.personalizada && editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Cambiar el nombre y el icono de ${r.titulo}`, title: "Nombre, icono y menú", onclick: () => editarTabla(r) }, icono("editar")),
          r.personalizada && editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Borrar la tabla ${r.titulo}`, title: "Borrar la tabla", onclick: () => borrarTabla(r) }, icono("borrar")))),
      contenido));
  }

  // ---------- Campos ----------

  function apartadoCampos(r) {
    const filas = r.campos.map((c) => h("tr", {},
      h("th", { scope: "row" }, c.etiqueta, c.etiqueta_original && c.etiqueta_original !== c.etiqueta && h("small", { class: "nota" }, ` (${c.etiqueta_original})`)),
      h("td", {}, h("code", {}, c.clave)),
      h("td", {}, datos.tipos[c.tipo] ?? c.tipo, c.opciones && h("small", { class: "nota" }, `: ${c.opciones.join(", ")}`)),
      h("td", {}, c.obligatorio ? "Sí" : c.auto ? h("span", { class: "nota" }, "Automático") : "No"),
      h("td", {}, c.personalizado ? insignia("Propio", "rosa") : insignia("ERP", "gris")),
      h("td", { class: "acciones" }, c.personalizado && editar && h("div", { class: "acciones-fila" },
        h("button", { class: "boton-icono", type: "button", "aria-label": `Cambiar el campo ${c.etiqueta}`, title: "Cambiar", onclick: () => dialogoCampo(r, c) }, icono("editar")),
        h("button", { class: "boton-icono", type: "button", "aria-label": `Borrar el campo ${c.etiqueta}`, title: "Borrar", onclick: () => borrarCampo(r, c) }, icono("borrar"))))));
    return h("div", {},
      h("p", { class: "nota" }, r.personalizada
        ? "Los campos de esta tabla son todos tuyos: puedes cambiarlos o borrarlos."
        : "Los campos del ERP no se pueden borrar (otras partes del programa los usan), pero puedes añadir los tuyos. En «Formulario y listado» puedes cambiarles el nombre, ocultarlos o hacerlos obligatorios."),
      h("div", { class: "tabla-contenedor" }, h("table", { class: "tabla-resultado" },
        h("caption", { class: "oculto" }, `Campos de ${r.titulo}`),
        h("thead", {}, h("tr", {}, ["Campo", "Columna", "Tipo", "Obligatorio", "Origen"].map((t) => h("th", { scope: "col" }, t)), h("th", {}, h("span", { class: "oculto" }, "Acciones")))),
        h("tbody", {}, filas))),
      editar && h("div", { class: "acciones-formulario" },
        h("button", { class: "boton boton--principal", type: "button", onclick: () => dialogoCampo(r) }, icono("crear"), "Añadir campo")));
  }

  async function dialogoCampo(r, campo = null) {
    const def = campo ? (await api("personalizar", { parametros: { que: "exportar" } })).personalizaciones
      .find((p) => p.tipo === "campo" && p.recurso === r.id && p.clave === campo.clave)?.definicion ?? {} : {};
    const nombre = h("input", { name: "etiqueta", maxlength: "60", required: true, value: def.etiqueta ?? "", autocomplete: "off" });
    const tipo = h("select", { name: "tipo", disabled: !!campo }, Object.entries(datos.tipos).map(([v, t]) => h("option", { value: v, selected: v === (def.tipo ?? "texto") }, t)));
    const opciones = h("textarea", { name: "opciones", rows: "4", placeholder: "Una opción por línea" }, (def.opciones ?? []).join("\n"));
    const tabla = h("select", { name: "tabla", disabled: !!campo }, datos.relacionables.filter((x) => x.id !== r.id || !campo).map((x) => h("option", { value: x.id, selected: x.id === def.tabla }, x.titulo)));
    const minimo = h("input", { name: "minimo", type: "number", step: "1", value: def.minimo ?? "" });
    const defecto = h("input", { name: "defecto", value: def.defecto === true ? "sí" : def.defecto ?? "", maxlength: "255", autocomplete: "off" });
    const ayuda = h("input", { name: "ayuda", maxlength: "160", value: def.ayuda ?? "", autocomplete: "off" });
    const obligatorio = h("input", { type: "checkbox", name: "obligatorio", checked: !!def.obligatorio });
    const enLista = h("input", { type: "checkbox", name: "lista", checked: !!def.lista });
    const clave = h("p", { class: "nota campo--ancho", "aria-live": "polite" });

    const bloques = {
      opcion: campoForm({ etiqueta: "Opciones", control: opciones, ayuda: "Una por línea, en el orden en que quieres verlas. Cada una tendrá su color.", ancho: true }),
      relacion: campoForm({ etiqueta: "Enlaza con", control: tabla, ayuda: "Al rellenarlo se elige un registro de esa tabla de una lista." }),
      entero: campoForm({ etiqueta: "Mínimo", control: minimo, ayuda: "Opcional. Por ejemplo, 1 para una cantidad." }),
    };
    const actualizar = () => {
      for (const [t, bloque] of Object.entries(bloques)) bloque.hidden = tipo.value !== t;
      defecto.placeholder = { fecha: "hoy, o aaaa-mm-dd", casilla: "sí o no", opcion: "Una de las opciones" }[tipo.value] ?? "";
      const slug = nombre.value.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^a-z0-9]+/g, "_").replace(/^_|_$/g, "").slice(0, 36);
      clave.textContent = campo ? `Columna en la base de datos: ${campo.clave}` : slug
        ? `Se guardará en la columna ${r.personalizada ? "" : "x_"}${slug}${tipo.value === "relacion" ? "_id" : ""} de la tabla ${r.id}.` : "";
    };
    nombre.addEventListener("input", actualizar);
    tipo.addEventListener("change", actualizar);
    actualizar();

    await ventanaFormulario({
      titulo: campo ? `Cambiar el campo «${campo.etiqueta}»` : `Nuevo campo en ${r.titulo}`,
      descripcion: campo ? "El tipo no se puede cambiar: los datos guardados dejarían de valer." : null,
      boton: campo ? "Guardar cambios" : "Añadir campo",
      cuerpo: [
        campoForm({ etiqueta: "Nombre del campo", control: nombre, obligatorio: true, ayuda: "Como lo verá quien use el ERP: «Colección», «Plazo de fabricación»…" }),
        campoForm({ etiqueta: "Tipo de dato", control: tipo, ayuda: "Elige el más concreto: así el ERP comprueba lo que se escribe." }),
        clave,
        ...Object.values(bloques),
        campoForm({ etiqueta: "Valor por defecto", control: defecto, ayuda: "Opcional. Lo tendrán los registros nuevos (y los que ya existen)." }),
        campoForm({ etiqueta: "Texto de ayuda", control: ayuda, ayuda: "Opcional. Sale debajo del nombre, como este." }),
        h("div", { class: "campo campo--ancho" },
          h("label", { class: "check" }, obligatorio, h("span", {}, "Obligatorio: no se puede guardar sin él")),
          !r.personalizada && h("label", { class: "check" }, enLista, h("span", {}, "Mostrar como columna en el listado"))),
      ],
      enviar: async (f) => {
        const cuerpo = {
          recurso: r.id, etiqueta: nombre.value, tipo: tipo.value, tabla: tabla.value, minimo: minimo.value, defecto: defecto.value,
          ayuda: ayuda.value, obligatorio: obligatorio.checked, lista: enLista.checked,
          opciones: opciones.value.split("\n").map((o) => o.trim()).filter(Boolean),
        };
        const guardado = campo
          ? await api("personalizar", { metodo: "PUT", parametros: { que: "campo" }, id: campo.personalizacion_id, cuerpo })
          : await api("personalizar", { metodo: "POST", parametros: { que: "campo" }, cuerpo });
        aviso(campo ? `Campo «${nombre.value}» guardado` : `Campo «${nombre.value}» añadido a ${r.titulo}`);
        return guardado;
      },
    }) && recargar();
  }

  async function borrarCampo(r, c) {
    const ok = await confirmar({
      titulo: `Borrar el campo «${c.etiqueta}»`,
      mensaje: `Se borrará la columna ${c.clave} y lo que tenga guardado en ${formato.numero(r.filas)} ${r.filas === 1 ? "registro" : "registros"} de ${r.titulo}. No se puede deshacer, salvo restaurando una copia de seguridad.`,
      boton: "Borrar el campo y sus datos",
    });
    if (!ok) return;
    try {
      const resultado = await api("personalizar", { metodo: "DELETE", parametros: { que: "campo" }, id: c.personalizacion_id });
      aviso(`Campo «${c.etiqueta}» borrado`);
      resultado.avisos?.forEach((a) => aviso(a, "error"));
      recargar();
    } catch (error) {
      aviso(error.message, "error");
    }
  }

  // ---------- Formulario y listado ----------

  function apartadoFormulario(r) {
    const diseno = structuredClone(datos.formularios[r.id] ?? {});
    const base = r.campos.filter((c) => !c.auto);
    const orden = [...(diseno.orden ?? []).filter((c) => base.some((x) => x.clave === c)), ...base.map((c) => c.clave).filter((c) => !(diseno.orden ?? []).includes(c))];
    const secciones = (diseno.secciones ?? []).map((s) => ({ ...s }));
    const columnas = new Set(diseno.columnas?.length ? diseno.columnas : (r.lista ?? r.campos.map((c) => c.clave)));
    const seccionDe = (clave) => secciones.findIndex((s) => s.campos.includes(clave));
    const tbody = h("tbody");
    const zonaSecciones = h("div", { class: "secciones-editor" });
    const general = h("p", { class: "error", role: "alert" });

    function pintar() {
      tbody.replaceChildren(...orden.map((clave, i) => {
        const c = base.find((x) => x.clave === clave);
        const etiqueta = h("input", { "aria-label": `Nombre de ${c.etiqueta}`, value: diseno.etiquetas?.[clave] ?? "", placeholder: c.etiqueta_original ?? c.etiqueta, maxlength: "60", disabled: !editar,
          oninput: (e) => { (diseno.etiquetas ??= {})[clave] = e.target.value; } });
        const ayuda = h("input", { "aria-label": `Ayuda de ${c.etiqueta}`, value: diseno.ayudas?.[clave] ?? "", maxlength: "160", disabled: !editar, placeholder: "—",
          oninput: (e) => { (diseno.ayudas ??= {})[clave] = e.target.value; } });
        const defecto = h("input", { "aria-label": `Valor por defecto de ${c.etiqueta}`, value: diseno.defectos?.[clave] ?? "", maxlength: "60", disabled: !editar || c.tipo === "relacion", placeholder: "—",
          oninput: (e) => { (diseno.defectos ??= {})[clave] = e.target.value; } });
        const casilla = (lista, texto, { bloqueada = false, marcada } = {}) => h("input", {
          type: "checkbox", "aria-label": `${texto}: ${c.etiqueta}`, checked: marcada ?? (diseno[lista] ?? []).includes(clave), disabled: !editar || bloqueada,
          onchange: (e) => { diseno[lista] = e.target.checked ? [...new Set([...(diseno[lista] ?? []), clave])] : (diseno[lista] ?? []).filter((x) => x !== clave); },
        });
        const enColumnas = h("input", { type: "checkbox", "aria-label": `Columna del listado: ${c.etiqueta}`, checked: columnas.has(clave), disabled: !editar,
          onchange: (e) => { e.target.checked ? columnas.add(clave) : columnas.delete(clave); } });
        const seccion = h("select", { "aria-label": `Sección de ${c.etiqueta}`, disabled: !editar || !secciones.length, onchange: (e) => {
          secciones.forEach((s) => { s.campos = s.campos.filter((x) => x !== clave); });
          if (e.target.value !== "") secciones[Number(e.target.value)].campos.push(clave);
        } }, h("option", { value: "" }, "—"), secciones.map((s, j) => h("option", { value: j, selected: seccionDe(clave) === j }, s.titulo || `Sección ${j + 1}`)));
        const mover = (paso) => {
          const j = i + paso;
          if (j < 0 || j >= orden.length) return;
          [orden[i], orden[j]] = [orden[j], orden[i]];
          pintar();
          tbody.rows[j]?.querySelector(paso < 0 ? ".subir" : ".bajar")?.focus();
        };
        return h("tr", {},
          h("td", { class: "mover" },
            h("button", { class: "boton-icono subir", type: "button", "aria-label": `Subir ${c.etiqueta}`, disabled: !editar || i === 0, onclick: () => mover(-1) }, icono("arriba")),
            h("button", { class: "boton-icono bajar", type: "button", "aria-label": `Bajar ${c.etiqueta}`, disabled: !editar || i === orden.length - 1, onclick: () => mover(1) }, icono("abajo"))),
          h("th", { scope: "row" }, c.etiqueta_original ?? c.etiqueta, h("small", { class: "nota" }, ` · ${datos.tipos[c.tipo] ?? c.tipo}`)),
          h("td", {}, etiqueta), h("td", {}, ayuda), h("td", {}, defecto),
          h("td", { class: "centro" }, casilla("obligatorios", "Obligatorio", { bloqueada: c.obligatorio, marcada: c.obligatorio || undefined })),
          h("td", { class: "centro" }, casilla("ocultos", "Oculto en el formulario")),
          h("td", { class: "centro" }, enColumnas),
          h("td", {}, seccion));
      }));
      zonaSecciones.replaceChildren(...[
        h("p", { class: "nota" }, secciones.length ? "Secciones del formulario (cada campo se asigna en la última columna):" : "Sin secciones: todos los campos van seguidos."),
        ...secciones.map((s, j) => h("div", { class: "seccion-fila" },
          h("input", { "aria-label": `Título de la sección ${j + 1}`, value: s.titulo, maxlength: "50", disabled: !editar, placeholder: "Datos de contacto, Producción…",
            oninput: (e) => { s.titulo = e.target.value; }, onchange: pintar }),
          editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Quitar la sección ${s.titulo || j + 1}`, onclick: () => { secciones.splice(j, 1); pintar(); } }, icono("quitar")))),
        editar && secciones.length < 8 && h("button", { class: "boton boton--pequeno", type: "button", onclick: () => { secciones.push({ titulo: "", campos: [] }); pintar(); zonaSecciones.querySelector(".seccion-fila:last-of-type input")?.focus(); } }, icono("crear"), "Añadir sección"),
      ].filter(Boolean));
    }
    pintar();

    async function guardar() {
      general.textContent = "";
      const cuerpo = { ...diseno, orden, secciones, columnas: [...orden.filter((c) => columnas.has(c)), ...(r.tiene_lineas && columnas.has("lineas") ? ["lineas"] : [])] };
      if (r.tiene_lineas && (r.lista ?? []).includes("lineas") && !cuerpo.columnas.includes("lineas")) cuerpo.columnas.splice(1, 0, "lineas");
      try {
        await api("personalizar", { metodo: "PUT", parametros: { que: "formulario", tabla: r.id }, cuerpo });
        aviso(`Formulario y listado de ${r.titulo} guardados`);
        recargar();
      } catch (error) {
        general.textContent = Object.values(error.errores ?? {}).join(" ") || error.message;
        general.tabIndex = -1;
        general.focus();
      }
    }
    async function restaurar() {
      if (!(await confirmar({ titulo: "Volver al diseño original", mensaje: `El formulario y el listado de ${r.titulo} volverán a ser los del ERP. Los campos y los datos no cambian.`, boton: "Volver al original", peligro: false }))) return;
      await api("personalizar", { metodo: "DELETE", parametros: { que: "formulario", tabla: r.id } });
      aviso("Diseño original recuperado");
      recargar();
    }

    return h("div", {},
      h("p", { class: "nota" }, "Ordena los campos con las flechas, cámbiales el nombre, añade una ayuda y decide qué se ve en el formulario y qué columnas tiene el listado. Los cambios se aplican también en serena | iu."),
      h("div", { class: "tabla-contenedor" }, h("table", { class: "tabla-resultado tabla-diseno" },
        h("caption", { class: "oculto" }, `Diseño del formulario de ${r.titulo}`),
        h("thead", {}, h("tr", {}, ["Orden", "Campo", "Nombre visible", "Ayuda", "Por defecto", "Obligatorio", "Oculto", "En el listado", "Sección"].map((t) => h("th", { scope: "col" }, t)))),
        tbody)),
      zonaSecciones,
      general,
      editar && h("div", { class: "acciones-formulario" },
        datos.formularios[r.id] && h("button", { class: "boton", type: "button", onclick: restaurar }, icono("rectificar"), "Volver al original"),
        h("button", { class: "boton boton--principal", type: "button", onclick: guardar }, icono("guardar"), "Guardar diseño")));
  }

  // ---------- Proceso ----------

  function apartadoProceso(r) {
    const deEstado = r.campos.filter((c) => c.tipo === "opcion");
    if (!deEstado.length) {
      return estadoVacio("avanzar", "Esta tabla no tiene ningún campo de estado",
        "Un proceso necesita un campo de tipo «Lista de opciones» con los pasos (por ejemplo: presupuesto, aprobado, entregado). Añádelo en «Campos».");
    }
    const actual = datos.flujos[r.id];
    const flujo = structuredClone(actual ?? { campo: deEstado[0].clave, transiciones: {}, requisitos: {}, acciones: {} });
    flujo.requisitos = Array.isArray(flujo.requisitos) ? {} : flujo.requisitos ?? {};
    flujo.acciones = Array.isArray(flujo.acciones) ? {} : flujo.acciones ?? {};
    const zona = h("div", {});
    const general = h("p", { class: "error", role: "alert" });
    const camposDe = (filtro) => r.campos.filter(filtro);

    function pintar() {
      const def = r.campos.find((c) => c.clave === flujo.campo);
      const estados = def.opciones;
      flujo.inicial = estados.includes(flujo.inicial) ? flujo.inicial : estados[0];
      const opcionesCampo = (lista, valor, vacio) => [vacio && h("option", { value: "" }, vacio), ...lista.map((c) => h("option", { value: c.clave, selected: c.clave === valor }, c.etiqueta))];

      // Matriz de pasos: de cada estado (fila) a cada otro (columna)
      const matriz = h("table", { class: "tabla-resultado matriz-flujo" },
        h("caption", {}, "Pasos permitidos: marca a qué estados se puede pasar desde cada uno"),
        h("thead", {}, h("tr", {}, h("th", { scope: "col" }, "Desde ↓ · A →"), estados.map((e) => h("th", { scope: "col" }, formato.capital(e))))),
        h("tbody", {}, estados.map((desde) => h("tr", {},
          h("th", { scope: "row" }, formato.capital(desde)),
          estados.map((a) => h("td", { class: "centro" }, desde === a ? h("span", { "aria-hidden": "true" }, "·") : h("input", {
            type: "checkbox", "aria-label": `De «${desde}» a «${a}»`, disabled: !editar, checked: (flujo.transiciones[desde] ?? []).includes(a),
            onchange: (e) => {
              const lista = new Set(flujo.transiciones[desde] ?? []);
              e.target.checked ? lista.add(a) : lista.delete(a);
              flujo.transiciones[desde] = [...lista];
              mapa.replaceWith(mapa = mapaFlujo());
            },
          })))))));

      // Qué exige y qué hace cada paso
      const porPaso = estados.map((e) => {
        const accion = flujo.acciones[e] ?? { tipo: "" };
        const requisitos = new Set(flujo.requisitos[e] ?? []);
        const tipoAccion = h("select", { "aria-label": `Acción al llegar a ${e}`, disabled: !editar, onchange: (ev) => { flujo.acciones[e] = { tipo: ev.target.value }; pintar(); } },
          h("option", { value: "" }, "Nada"), Object.entries(datos.acciones).map(([v, t]) => h("option", { value: v, selected: v === accion.tipo }, t)));
        const selector = (clave, etiqueta, filtro) => h("label", { class: "campo-en-linea" }, etiqueta,
          h("select", { disabled: !editar, onchange: (ev) => { flujo.acciones[e][clave] = ev.target.value; } }, opcionesCampo(camposDe(filtro), accion[clave], { guardar_en: "No guardarlo", precio: "El del catálogo" }[clave] ?? "Elige…")));
        const relacionCon = (tabla) => (c) => c.tipo === "relacion" && c.tabla === tabla;
        return h("details", { class: "paso-flujo", open: requisitos.size > 0 || !!accion.tipo },
          h("summary", {}, insignia(e), requisitos.size ? ` · exige ${requisitos.size} ${requisitos.size === 1 ? "dato" : "datos"}` : "", accion.tipo ? ` · ${datos.acciones[accion.tipo].toLowerCase()}` : ""),
          h("fieldset", {}, h("legend", {}, `Para pasar a «${e}» hace falta rellenar:`),
            h("div", { class: "rejilla-casillas" }, camposDe((c) => c.clave !== flujo.campo && !c.auto).map((c) => h("label", { class: "check" },
              h("input", { type: "checkbox", disabled: !editar, checked: requisitos.has(c.clave), onchange: (ev) => {
                ev.target.checked ? requisitos.add(c.clave) : requisitos.delete(c.clave);
                flujo.requisitos[e] = [...requisitos];
              } }), h("span", {}, c.etiqueta))))),
          h("div", { class: "accion-paso" },
            h("label", { class: "campo-en-linea" }, "Al llegar, el ERP hace:", tipoAccion),
            accion.tipo === "poner_fecha" && selector("campo", "Campo de fecha", (c) => c.tipo === "fecha"),
            accion.tipo === "sumar_stock" && [
              selector("producto", "Producto", relacionCon("productos")), selector("cantidad", "Unidades que entran", (c) => c.tipo === "entero"),
            ],
            accion.tipo === "crear_pedido" && [
              selector("cliente", "Cliente", relacionCon("clientes")), selector("producto", "Producto", relacionCon("productos")),
              selector("cantidad", "Cantidad", (c) => c.tipo === "entero"), selector("precio", "Precio pactado", (c) => c.tipo === "moneda"),
              selector("guardar_en", "Guardar el pedido en", relacionCon("pedidos")),
            ],
            accion.tipo === "avisar" && h("label", { class: "campo-en-linea" }, "Mensaje",
              h("input", { value: accion.mensaje ?? "", maxlength: "120", disabled: !editar, oninput: (ev) => { flujo.acciones[e].mensaje = ev.target.value; } }))),
          h("span", { class: "error", "data-error": `acciones.${e}` }));
      });

      let mapa = mapaFlujo();
      zona.replaceChildren(
        h("div", { class: "formulario" },
          h("div", { class: "campo" }, h("label", { for: "flujo-campo" }, "Campo de estado"),
            h("select", { id: "flujo-campo", disabled: !editar, onchange: (e) => { flujo.campo = e.target.value; flujo.transiciones = {}; flujo.requisitos = {}; flujo.acciones = {}; pintar(); } }, opcionesCampo(deEstado, flujo.campo))),
          h("div", { class: "campo" }, h("label", { for: "flujo-nombre" }, "Nombre del proceso"),
            h("input", { id: "flujo-nombre", value: flujo.nombre ?? "", maxlength: "60", disabled: !editar, placeholder: `Proceso de ${r.titulo}`, oninput: (e) => { flujo.nombre = e.target.value; } })),
          h("div", { class: "campo" }, h("label", { for: "flujo-inicial" }, "Paso inicial"),
            h("select", { id: "flujo-inicial", disabled: !editar, onchange: (e) => { flujo.inicial = e.target.value; mapa.replaceWith(mapa = mapaFlujo()); } }, estados.map((e) => h("option", { value: e, selected: e === flujo.inicial }, e))),
            h("small", { class: "ayuda" }, "Todo registro nuevo empieza aquí."))),
        mapa,
        h("div", { class: "tabla-contenedor" }, matriz),
        h("span", { class: "error", "data-error": "transiciones" }),
        h("h3", {}, "Qué exige y qué hace cada paso"),
        porPaso);
    }

    // Resumen legible: «presupuesto → aprobado o cancelado»
    function mapaFlujo() {
      const def = r.campos.find((c) => c.clave === flujo.campo);
      return h("ol", { class: "mapa-flujo", "aria-label": "Resumen del proceso" }, def.opciones.map((e) => {
        const destinos = flujo.transiciones[e] ?? [];
        return h("li", {}, insignia(e), e === flujo.inicial && h("small", { class: "nota" }, " (inicio)"), " → ",
          destinos.length ? destinos.join(" o ") : h("span", { class: "nota" }, "fin"));
      }));
    }

    pintar();
    return h("div", {},
      h("p", { class: "nota" }, "Un proceso ordena los pasos de un registro (por ejemplo, un encargo: presupuesto → aprobado → en el horno → entregado). El ERP no deja saltarse pasos, pide los datos que faltan y puede hacer cosas solo al llegar a un paso."),
      zona, general,
      editar && h("div", { class: "acciones-formulario" },
        actual && h("button", { class: "boton", type: "button", onclick: async () => {
          if (!(await confirmar({ titulo: "Quitar el proceso", mensaje: `${r.titulo} se podrá cambiar a cualquier estado otra vez. Los datos no cambian.`, boton: "Quitar el proceso" }))) return;
          await api("personalizar", { metodo: "DELETE", parametros: { que: "flujo", tabla: r.id } });
          aviso("Proceso quitado");
          recargar();
        } }, "Quitar el proceso"),
        h("button", { class: "boton boton--principal", type: "button", onclick: async () => {
          general.textContent = "";
          zona.querySelectorAll("[data-error]").forEach((x) => (x.textContent = ""));
          try {
            await api("personalizar", { metodo: "PUT", parametros: { que: "flujo", tabla: r.id }, cuerpo: flujo });
            aviso("Proceso guardado");
            recargar();
          } catch (error) {
            for (const [clave, mensaje] of Object.entries(error.errores ?? {})) {
              const hueco = zona.querySelector(`[data-error="${CSS.escape(clave)}"]`);
              if (hueco) hueco.textContent = mensaje; else general.textContent += `${mensaje} `;
            }
            if (!Object.keys(error.errores ?? {}).length) general.textContent = error.message;
            (zona.querySelector("[data-error]:not(:empty)") ?? general).scrollIntoView({ block: "center" });
          }
        } }, icono("guardar"), "Guardar proceso")));
  }

  // ---------- Tablas propias ----------

  async function nuevaTabla() {
    const titulo = h("input", { name: "titulo", maxlength: "40", required: true, placeholder: "Encargos", autocomplete: "off" });
    const singular = h("input", { name: "singular", maxlength: "40", required: true, placeholder: "encargo", autocomplete: "off" });
    const femenino = h("input", { type: "checkbox", name: "femenino" });
    const grupo = h("select", { name: "grupo" }, datos.grupos.map((g) => h("option", { value: g, selected: g === "Mi empresa" }, g)));
    const iconos = selectorIcono("encargo");
    const filasCampos = h("ol", { class: "campos-nueva-tabla" });
    const anadirCampo = (inicial = {}) => {
      const tipo = h("select", { "aria-label": "Tipo", onchange: () => extra() }, Object.entries(datos.tipos).map(([v, t]) => h("option", { value: v, selected: v === (inicial.tipo ?? "texto") }, t)));
      const etiqueta = h("input", { "aria-label": "Nombre del campo", maxlength: "60", value: inicial.etiqueta ?? "", placeholder: "Nombre del campo" });
      const obligatorio = h("input", { type: "checkbox", checked: !!inicial.obligatorio });
      const detalle = h("span", { class: "detalle-campo" });
      const extra = () => detalle.replaceChildren(...(tipo.value === "opcion"
        ? [h("input", { "aria-label": "Opciones, separadas por comas", placeholder: "Opciones, separadas por comas", class: "opciones" })]
        : tipo.value === "relacion" ? [h("select", { "aria-label": "Enlaza con", class: "tabla" }, datos.relacionables.map((x) => h("option", { value: x.id }, x.titulo)))] : []));
      extra();
      const n = filasCampos.children.length;
      const fila = h("li", {}, etiqueta, tipo, detalle, h("label", { class: "check" }, obligatorio, h("span", {}, "Obligatorio")),
        h("button", { class: "boton-icono", type: "button", "aria-label": "Quitar este campo", onclick: () => fila.remove() }, icono("quitar")),
        h("span", { class: "error", "data-error": `campos.${n}` }));
      fila.leer = () => ({ etiqueta: etiqueta.value, tipo: tipo.value, obligatorio: obligatorio.checked,
        opciones: (detalle.querySelector(".opciones")?.value ?? "").split(",").map((o) => o.trim()).filter(Boolean), tabla: detalle.querySelector(".tabla")?.value });
      filasCampos.append(fila);
      etiqueta.focus();
    };

    anadirCampo({ tipo: "texto", obligatorio: true });
    const creada = await ventanaFormulario({
      titulo: "Nueva tabla", ancha: true, boton: "Crear la tabla",
      descripcion: "Para lo que tu empresa necesita guardar y el ERP no trae: encargos, hornadas, visitas, reparaciones… Tendrá su menú, su listado, su formulario y su importación.",
      cuerpo: [
        campoForm({ etiqueta: "Nombre (en plural)", control: titulo, obligatorio: true }),
        campoForm({ etiqueta: "Un registro se llama", control: singular, obligatorio: true, ayuda: "En singular y en minúscula: «Nuevo encargo»." }),
        h("div", { class: "campo" }, h("label", { class: "check" }, femenino, h("span", {}, "Es femenino («Nueva hornada»)"))),
        campoForm({ etiqueta: "En el menú, dentro de", control: grupo }),
        h("fieldset", { class: "campo campo--ancho" }, h("legend", {}, "Icono"), iconos),
        h("fieldset", { class: "campo campo--ancho" }, h("legend", {}, "Campos"),
          h("p", { class: "nota" }, "El primero será el que identifica cada registro. Luego podrás añadir más."),
          filasCampos, h("span", { class: "error", "data-error": "campos" }),
          h("button", { class: "boton boton--pequeno", type: "button", onclick: () => anadirCampo() }, icono("crear"), "Añadir otro campo")),
      ],
      enviar: async () => api("personalizar", { metodo: "POST", parametros: { que: "tabla" }, cuerpo: {
        titulo: titulo.value, singular: singular.value, femenino: femenino.checked, grupo: grupo.value, icono: iconos.valor(),
        campos: [...filasCampos.children].map((f) => f.leer()),
      } }),
    });
    if (creada) {
      aviso(`Tabla «${titulo.value}» creada`);
      estado.recurso = creada.clave;
      estado.apartado = "campos";
      recargar();
    }
  }

  async function editarTabla(r) {
    const def = (await api("personalizar", { parametros: { que: "exportar" } })).personalizaciones.find((p) => p.tipo === "tabla" && p.clave === r.id)?.definicion ?? {};
    const titulo = h("input", { name: "titulo", maxlength: "40", value: def.titulo ?? r.titulo });
    const singular = h("input", { name: "singular", maxlength: "40", value: def.singular ?? r.singular });
    const femenino = h("input", { type: "checkbox", checked: !!def.femenino });
    const grupo = h("select", { name: "grupo" }, datos.grupos.map((g) => h("option", { value: g, selected: g === (def.grupo ?? r.grupo) }, g)));
    const descripcion = h("input", { name: "descripcion", maxlength: "200", value: def.descripcion ?? "" });
    const principal = h("select", { name: "principal" }, r.campos.filter((c) => ["texto", "email", "tel", "nif"].includes(c.tipo)).map((c) => h("option", { value: c.clave, selected: c.clave === def.principal }, c.etiqueta)));
    const iconos = selectorIcono(def.icono ?? r.icono);
    const ok = await ventanaFormulario({
      titulo: `Cambiar la tabla ${r.titulo}`,
      cuerpo: [
        campoForm({ etiqueta: "Nombre (en plural)", control: titulo }), campoForm({ etiqueta: "Un registro se llama", control: singular }),
        h("div", { class: "campo" }, h("label", { class: "check" }, femenino, h("span", {}, "Es femenino"))),
        campoForm({ etiqueta: "En el menú, dentro de", control: grupo }),
        campoForm({ etiqueta: "Campo que identifica cada registro", control: principal, ayuda: "Es el que sale en los enlaces y en los desplegables." }),
        campoForm({ etiqueta: "Descripción", control: descripcion, ancho: true, ayuda: "Sale encima del formulario al crear un registro." }),
        h("fieldset", { class: "campo campo--ancho" }, h("legend", {}, "Icono"), iconos),
      ],
      enviar: () => api("personalizar", { metodo: "PUT", parametros: { que: "tabla" }, id: r.personalizacion_id, cuerpo: {
        titulo: titulo.value, singular: singular.value, femenino: femenino.checked, grupo: grupo.value, descripcion: descripcion.value, principal: principal.value, icono: iconos.valor(),
      } }),
    });
    if (ok) { aviso("Tabla guardada"); recargar(); }
  }

  async function borrarTabla(r) {
    const confirmacion = h("input", { name: "confirmacion", autocomplete: "off" });
    const ok = await ventanaFormulario({
      titulo: `Borrar la tabla ${r.titulo}`, boton: "Borrar la tabla y sus datos", peligro: true,
      descripcion: `Se borrarán la tabla y sus ${formato.numero(r.filas)} registros. No se puede deshacer, salvo restaurando una copia de seguridad.`,
      cuerpo: [campoForm({ etiqueta: `Escribe «${r.titulo}» para confirmar`, control: confirmacion, ancho: true })],
      enviar: () => api("personalizar", { metodo: "DELETE", parametros: { que: "tabla" }, id: r.personalizacion_id, cuerpo: { confirmacion: confirmacion.value } }),
    });
    if (ok) { aviso(`Tabla ${r.titulo} borrada`); estado.recurso = null; recargar(); }
  }

  // ---------- Paquete ----------

  async function exportar() {
    const paquete = await api("personalizar", { parametros: { que: "exportar" } });
    descargar(`personalizacion-${new Date().toISOString().slice(0, 10)}.json`, JSON.stringify(paquete, null, 2), "application/json");
    aviso(`Paquete exportado: ${paquete.personalizaciones.length} adaptaciones`);
  }

  function importar() {
    const archivo = h("input", { type: "file", accept: ".json,application/json" });
    archivo.addEventListener("change", async () => {
      const texto = await archivo.files[0]?.text();
      if (!texto) return;
      let paquete;
      try { paquete = JSON.parse(texto); } catch { aviso("El archivo no es JSON", "error"); return; }
      const n = paquete.personalizaciones?.length ?? 0;
      if (!(await confirmar({ titulo: "Importar paquete", mensaje: `Se aplicarán ${n} adaptaciones de «${paquete.empresa ?? "otra instalación"}». Lo que ya exista no se toca.`, boton: "Importar", peligro: false }))) return;
      try {
        const r = await api("personalizar", { metodo: "POST", parametros: { que: "importar" }, cuerpo: paquete });
        aviso(`Paquete importado: ${r.aplicados.length} cambios`);
        recargar();
      } catch (error) {
        aviso(Object.values(error.errores ?? {})[0] ?? error.message, "error");
      }
    });
    archivo.click();
  }

  pintarLista();
  pintarDetalle();
  return raiz;
}

// Icono de una tabla propia: botones de opción con su nombre (el icono solo no basta para saber qué es)
function selectorIcono(inicial) {
  let valor = inicial;
  const grupo = h("div", { class: "selector-iconos", role: "radiogroup", "aria-label": "Icono" });
  const pintar = () => grupo.replaceChildren(...Object.entries(NOMBRES_ICONO).map(([id, nombre]) => h("label", { class: "opcion-icono", title: nombre },
    h("input", { type: "radio", name: "icono", value: id, checked: id === valor, onchange: () => { valor = id; } }),
    icono(id), h("span", {}, nombre))));
  pintar();
  grupo.valor = () => valor;
  return grupo;
}

function historial(cambios) {
  return h("details", { class: "tarjeta vidrio historial-cambios" },
    h("summary", {}, h("h2", {}, "Historial de cambios", h("small", {}, `${cambios.length} últimos`))),
    cambios.length
      ? h("ul", { class: "lista" }, cambios.map((c) => h("li", {}, h("div", { class: "principal" }, h("span", {}, c.detalle), h("small", {}, `${c.usuario} · ${formato.fechaHora(c.fecha)}`)))))
      : h("p", { class: "nota" }, "Todavía no has adaptado nada."));
}
