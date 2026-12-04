// Paneles de control (RA4 de 0491, criterio f): cada empresa compone los suyos con piezas.
//
// Arriba, los paneles (Dirección, Taller…); debajo, sus piezas en una rejilla de cuatro columnas. En modo edición
// cada pieza tiene su barra de herramientas (mover, ancho, cambiar, quitar), todo con teclado. Al añadir o cambiar
// una pieza se ve una vista previa con los datos reales antes de guardarla.

import { api } from "../nucleo/js/api.js";
import { h, icono, formato, insignia, cabeceraPagina, estadoVacio, aviso, confirmar, campoForm, ventanaFormulario } from "../nucleo/js/dom.js";
import { graficoColumnas, graficoBarras, graficoAnillo } from "../nucleo/js/graficos.js";
import { tablaResultado, valorCelda } from "../nucleo/js/resultados.js";

const FUENTES = {
  indicador: "Una cifra del negocio", recuento: "Cuántos registros cumplen algo", reparto: "Reparto por estado o tipo",
  informe: "Un informe del ERP", consulta: "Una consulta guardada", vista: "Una vista", procedimiento: "Un procedimiento de SBD", lista: "Los últimos registros",
};
// Formas de ver cada fuente (la primera es la recomendada)
const FORMAS = {
  indicador: ["cifra"], recuento: ["cifra"], reparto: ["anillo", "barras", "tabla"], informe: ["columnas", "barras", "tabla"],
  consulta: ["tabla", "barras", "columnas"], vista: ["tabla", "barras"], procedimiento: ["tabla", "barras", "columnas"], lista: ["lista"],
};
const ANCHOS = { 1: "Un cuarto", 2: "La mitad", 3: "Tres cuartos", 4: "Todo el ancho" };
let elegido = null;   // panel abierto (se recuerda al volver)

export async function vista({ consulta }) {
  const { paneles, catalogo, editar } = await api("paneles");
  if (consulta?.get("panel")) elegido = Number(consulta.get("panel"));
  if (!paneles.some((p) => p.id === elegido)) elegido = paneles[0]?.id ?? null;

  const selector = h("div", { class: "segmentado", role: "group", "aria-label": "Panel" });
  const zona = h("div", { "aria-live": "polite", "aria-busy": "false" });
  const acciones = h("div", { class: "pagina-acciones" });
  let edicion = null;   // copia del panel mientras se edita

  const raiz = h("section", { class: "vista" },
    cabeceraPagina({ antetitulo: "Análisis", titulo: "Paneles de control",
      descripcion: "Las cifras que tu empresa mira cada día, juntas y al momento. Cada panel lo diseña la empresa.", acciones: [selector, acciones] }),
    zona);

  function pintarSelector() {
    selector.hidden = paneles.length < 2;
    selector.replaceChildren(...paneles.map((p) => h("button", { type: "button", "aria-pressed": String(p.id === elegido),
      onclick: () => { if (edicion) return; elegido = p.id; pintarSelector(); cargar(); } }, p.nombre)));
    acciones.replaceChildren(...[
      !edicion && elegido && h("button", { class: "boton", type: "button", onclick: cargar, title: "Volver a calcular las cifras" }, icono("recargar"), "Actualizar"),
      editar && !edicion && elegido && h("button", { class: "boton", type: "button", onclick: empezarEdicion }, icono("editar"), "Editar panel"),
      editar && !edicion && h("button", { class: "boton boton--principal", type: "button", onclick: nuevoPanel }, icono("crear"), "Nuevo panel"),
    ].filter(Boolean));
  }

  async function cargar() {
    if (!elegido) {
      zona.replaceChildren(h("div", { class: "tarjeta vidrio" }, estadoVacio("paneles", "Todavía no hay paneles",
        editar ? "Crea el primero: elige las cifras, gráficos y listas que tu empresa necesita ver de un vistazo." : "Pide a administración que cree uno.",
        editar && h("button", { class: "boton boton--principal", type: "button", onclick: nuevoPanel }, icono("crear"), "Crear un panel"))));
      return;
    }
    zona.setAttribute("aria-busy", "true");
    try {
      const panel = await api("paneles", { id: elegido, parametros: { datos: 1 } });
      zona.replaceChildren(...[
        panel.descripcion && h("p", { class: "nota" }, panel.descripcion),
        h("div", { class: "rejilla-panel-control" }, panel.widgets.map((w) => pieza(w))),
        !panel.widgets.length && h("div", { class: "tarjeta vidrio" }, estadoVacio("paneles", "Este panel está vacío", "Edítalo para añadirle piezas.")),
        h("p", { class: "nota pie-panel" }, `Calculado el ${new Date(panel.generado).toLocaleString("es-ES", { dateStyle: "medium", timeStyle: "short" })} en ${formato.numero(panel.ms)} ms.`),
      ].filter(Boolean));
    } catch (error) {
      zona.replaceChildren(h("div", { class: "tarjeta vidrio" }, estadoVacio("alerta", "No se ha podido cargar el panel", error.message)));
    } finally {
      zona.setAttribute("aria-busy", "false");
    }
  }

  // ---------- Edición ----------

  async function empezarEdicion() {
    edicion = structuredClone(paneles.find((p) => p.id === elegido));
    pintarSelector();
    await pintarEdicion();
  }

  async function pintarEdicion() {
    const previas = await Promise.all(edicion.widgets.map((w) => api("paneles", { metodo: "POST", parametros: { accion: "previsualizar" }, cuerpo: w }).catch((e) => ({ ...w, error: e.message }))));
    const nombre = h("input", { id: "panel-nombre", value: edicion.nombre, maxlength: "60", oninput: (e) => { edicion.nombre = e.target.value; } });
    const descripcion = h("input", { id: "panel-descripcion", value: edicion.descripcion ?? "", maxlength: "160", oninput: (e) => { edicion.descripcion = e.target.value; } });
    zona.replaceChildren(...[
      h("div", { class: "tarjeta vidrio barra-edicion", role: "region", "aria-label": "Edición del panel" },
        h("div", { class: "formulario" }, campoForm({ etiqueta: "Nombre del panel", control: nombre }), campoForm({ etiqueta: "Descripción", control: descripcion })),
        h("div", { class: "acciones-formulario" },
          h("button", { class: "boton boton--peligro", type: "button", onclick: borrarPanel }, icono("borrar"), "Borrar el panel"),
          h("button", { class: "boton", type: "button", onclick: () => { edicion = null; pintarSelector(); cargar(); } }, "Cancelar"),
          h("button", { class: "boton", type: "button", disabled: edicion.widgets.length >= catalogo.maximo, onclick: () => dialogoPieza() }, icono("crear"), "Añadir pieza"),
          h("button", { class: "boton boton--principal", type: "button", onclick: guardarPanel }, icono("guardar"), "Guardar panel"))),
      h("div", { class: "rejilla-panel-control editando" }, previas.map((w, i) => pieza(w, herramientas(i)))),
      !edicion.widgets.length && h("div", { class: "tarjeta vidrio" }, estadoVacio("crear", "Añade la primera pieza", "Una cifra, un gráfico, una lista… lo que necesites ver.")),
    ].filter(Boolean));
  }

  // Barra de herramientas de una pieza (role="toolbar": se recorre con las flechas)
  function herramientas(i) {
    const w = edicion.widgets[i];
    const boton = (nombreIcono, texto, accion, desactivado = false) => h("button", { class: "boton-icono", type: "button", tabindex: "-1", "aria-label": `${texto}: ${w.titulo}`, title: texto, disabled: desactivado, onclick: accion }, icono(nombreIcono));
    const mover = (paso) => async () => {
      const j = i + paso;
      [edicion.widgets[i], edicion.widgets[j]] = [edicion.widgets[j], edicion.widgets[i]];
      await pintarEdicion();
      zona.querySelectorAll(".pieza")[j]?.querySelector(`[aria-label^="${paso < 0 ? "Mover antes" : "Mover después"}"]`)?.focus();
    };
    const anchura = (paso) => async () => { w.ancho = Math.max(1, Math.min(4, w.ancho + paso)); await pintarEdicion(); zona.querySelectorAll(".pieza")[i]?.querySelector(".herramientas-pieza button:not(:disabled)")?.focus(); };
    const barra = h("div", { class: "herramientas-pieza", role: "toolbar", "aria-label": `Pieza ${i + 1}: ${w.titulo}` },
      boton("anterior", "Mover antes", mover(-1), i === 0),
      boton("siguiente", "Mover después", mover(1), i === edicion.widgets.length - 1),
      boton("quitar", "Más estrecha", anchura(-1), w.ancho <= 1),
      boton("ancho", "Más ancha", anchura(1), w.ancho >= 4),
      boton("editar", "Cambiar", () => dialogoPieza(i)),
      boton("borrar", "Quitar", async () => { edicion.widgets.splice(i, 1); await pintarEdicion(); }));
    const botones = () => [...barra.querySelectorAll("button:not(:disabled)")];
    botones()[0]?.setAttribute("tabindex", "0");
    barra.addEventListener("keydown", (e) => {
      const lista = botones();
      const actual = lista.indexOf(document.activeElement);
      const destino = { ArrowRight: actual + 1, ArrowLeft: actual - 1, Home: 0, End: lista.length - 1 }[e.key];
      if (destino == null) return;
      e.preventDefault();
      lista.forEach((b) => b.setAttribute("tabindex", "-1"));
      const b = lista[(destino + lista.length) % lista.length];
      b.setAttribute("tabindex", "0");
      b.focus();
    });
    return barra;
  }

  async function dialogoPieza(indice = null) {
    const w = structuredClone(indice == null ? { fuente: "indicador", titulo: "", ancho: 1, presentacion: "cifra", parametros: {} } : edicion.widgets[indice]);
    w.parametros = Array.isArray(w.parametros) ? {} : w.parametros ?? {};
    const parametros = h("div", { class: "formulario parametros-pieza" });
    const previa = h("div", { class: "previa-pieza", "aria-live": "polite" }, h("p", { class: "nota" }, "Pulsa «Vista previa» para ver la pieza con tus datos."));
    const fuente = h("select", { name: "fuente" }, Object.entries(FUENTES).filter(([f]) => f !== "procedimiento" || catalogo.procedimientos.length).map(([v, t]) => h("option", { value: v, selected: v === w.fuente }, t)));
    const titulo = h("input", { name: "titulo", maxlength: "60", value: w.titulo, autocomplete: "off" });
    const forma = h("select", { name: "presentacion" });
    const ancho = h("select", { name: "ancho" }, Object.entries(ANCHOS).map(([v, t]) => h("option", { value: v, selected: Number(v) === w.ancho }, t)));

    const seleccion = (clave, etiqueta, opciones, { vacio, ayuda, al } = {}) => {
      const control = h("select", { onchange: (e) => { w.parametros[clave] = e.target.value; al?.(); } },
        vacio && h("option", { value: "" }, vacio), opciones.map(([v, t]) => h("option", { value: v, selected: String(v) === String(w.parametros[clave] ?? "") }, t)));
      if (!(clave in w.parametros) && !vacio && opciones[0]) w.parametros[clave] = opciones[0][0];
      return campoForm({ id: `pieza-${clave}`, etiqueta, control, ayuda, error: `parametros.${clave}` });
    };
    const periodo = (porDefecto) => { w.parametros.periodo ??= porDefecto; return seleccion("periodo", "Periodo", Object.entries(catalogo.periodos)); };
    const tablaElegida = () => catalogo.tablas.find((t) => t.id === w.parametros.recurso) ?? catalogo.tablas[0];

    function pintarParametros() {
      forma.replaceChildren(...FORMAS[fuente.value].map((f) => h("option", { value: f, selected: f === w.presentacion }, catalogo.presentaciones[f])));
      w.presentacion = forma.value;
      const p = w.parametros;
      const bloques = {
        indicador: () => {
          const ind = catalogo.indicadores.find((i) => i.id === p.indicador) ?? catalogo.indicadores[0];
          return [seleccion("indicador", "Cifra", catalogo.indicadores.map((i) => [i.id, i.titulo]), { al: pintarParametros }), ind?.periodo && periodo("mes")];
        },
        recuento: () => {
          const t = tablaElegida();
          const campo = t?.campos.find((c) => c.clave === p.campo);
          return [seleccion("recurso", "Tabla", catalogo.tablas.map((x) => [x.id, x.titulo]), { al: () => { p.campo = ""; p.valor = []; pintarParametros(); } }),
            seleccion("campo", "Solo los que tengan", (t?.campos ?? []).map((c) => [c.clave, c.etiqueta]), { vacio: "Todos los registros", al: () => { p.valor = []; pintarParametros(); } }),
            campo && h("fieldset", { class: "campo campo--ancho" }, h("legend", {}, `${campo.etiqueta} igual a…`),
              h("div", { class: "rejilla-casillas" }, campo.opciones.map((o) => h("label", { class: "check" },
                h("input", { type: "checkbox", checked: (p.valor ?? []).includes(o), onchange: (e) => { p.valor = e.target.checked ? [...(p.valor ?? []), o] : (p.valor ?? []).filter((x) => x !== o); } }),
                h("span", {}, o)))))];
        },
        reparto: () => {
          const conOpciones = catalogo.tablas.filter((t) => t.campos.length);
          if (!conOpciones.some((t) => t.id === p.recurso)) p.recurso = conOpciones[0]?.id;
          const t = conOpciones.find((x) => x.id === p.recurso);
          return [seleccion("recurso", "Tabla", conOpciones.map((x) => [x.id, x.titulo]), { al: () => { delete p.campo; pintarParametros(); } }),
            seleccion("campo", "Repartir por", (t?.campos ?? []).map((c) => [c.clave, c.etiqueta]))];
        },
        informe: () => [seleccion("informe", "Informe", catalogo.informes.map((i) => [i.id, i.titulo])), periodo("12m"),
          seleccion("agrupacion", "Agrupar por", [["mes", "Mes"], ["semana", "Semana"], ["trimestre", "Trimestre"], ["ano", "Año"], ["dia", "Día"]], { ayuda: "Solo en los informes por periodo." })],
        consulta: () => catalogo.consultas.length ? [seleccion("consulta", "Consulta guardada", catalogo.consultas.map((c) => [c.id, c.nombre]))]
          : [h("p", { class: "nota campo--ancho" }, "No hay consultas guardadas. Créalas en Análisis → Consultas.")],
        vista: () => catalogo.vistas.length ? [seleccion("vista", "Vista", catalogo.vistas.map((v) => [v.clave, v.titulo]))]
          : [h("p", { class: "nota campo--ancho" }, "No hay vistas. Créalas desde Consultas con «Guardar como vista».")],
        procedimiento: () => {
          const proc = catalogo.procedimientos.find((x) => x.nombre === p.procedimiento) ?? catalogo.procedimientos[0];
          p.valores = (p.valores ?? []).slice(0, proc?.parametros.length ?? 0);
          return [seleccion("procedimiento", "Procedimiento", catalogo.procedimientos.map((x) => [x.nombre, x.nombre]), { al: () => { p.valores = []; pintarParametros(); } }),
            ...(proc?.parametros ?? []).map((nombre, i) => campoForm({ id: `pieza-valor-${i}`, etiqueta: nombre, error: `parametros.valores.${i}`,
              ayuda: /desde|hasta|fecha/.test(nombre) ? "Fecha aaaa-mm-dd" : null,
              control: h("input", { value: p.valores[i] ?? "", oninput: (e) => { p.valores[i] = e.target.value; } }) }))];
        },
        lista: () => [seleccion("recurso", "Tabla", catalogo.tablas.map((x) => [x.id, x.titulo])),
          seleccion("limite", "Cuántos", [[5, "5"], [8, "8"], [10, "10"]])],
      };
      parametros.replaceChildren(...bloques[fuente.value]().flat().filter(Boolean));
    }
    fuente.addEventListener("change", () => { w.fuente = fuente.value; w.parametros = {}; w.presentacion = FORMAS[fuente.value][0]; pintarParametros(); });
    forma.addEventListener("change", () => { w.presentacion = forma.value; });
    pintarParametros();

    const leer = () => ({ ...w, fuente: fuente.value, titulo: titulo.value.trim() || fuente.selectedOptions[0].textContent, presentacion: forma.value, ancho: Number(ancho.value) });
    const verPrevia = async () => {
      previa.setAttribute("aria-busy", "true");
      try {
        previa.replaceChildren(pieza(await api("paneles", { metodo: "POST", parametros: { accion: "previsualizar" }, cuerpo: leer() })));
      } catch (error) {
        previa.replaceChildren(h("p", { class: "error" }, error.message));
      } finally {
        previa.removeAttribute("aria-busy");
      }
    };

    const ok = await ventanaFormulario({
      titulo: indice == null ? "Añadir pieza" : `Cambiar «${w.titulo}»`, ancha: true, boton: indice == null ? "Añadir al panel" : "Guardar la pieza",
      cuerpo: [
        campoForm({ etiqueta: "Qué quieres ver", control: fuente }),
        campoForm({ etiqueta: "Título", control: titulo, ayuda: "Corto y claro: «Ventas del mes», «Encargos en el horno»." }),
        parametros,
        campoForm({ etiqueta: "Cómo verlo", control: forma }),
        campoForm({ etiqueta: "Ancho", control: ancho }),
        h("div", { class: "campo campo--ancho" }, h("button", { class: "boton", type: "button", onclick: verPrevia }, icono("ver"), "Vista previa"), previa),
      ],
      enviar: async () => {
        const nueva = leer();
        const comprobada = await api("paneles", { metodo: "POST", parametros: { accion: "previsualizar" }, cuerpo: nueva });
        if (comprobada.error) throw Object.assign(new Error(`Esta pieza no se puede calcular: ${comprobada.error}`), { errores: {} });
        if (indice == null) edicion.widgets.push(nueva); else edicion.widgets[indice] = nueva;
        return true;
      },
    });
    if (ok) await pintarEdicion();
  }

  async function guardarPanel() {
    try {
      await api("paneles", { metodo: "PUT", id: edicion.id, cuerpo: edicion });
      Object.assign(paneles.find((p) => p.id === edicion.id), edicion);
      aviso("Panel guardado");
      edicion = null;
      pintarSelector();
      cargar();
    } catch (error) {
      aviso(Object.values(error.errores ?? {})[0] ?? error.message, "error");
    }
  }

  async function borrarPanel() {
    if (!(await confirmar({ titulo: `Borrar el panel «${edicion.nombre}»`, mensaje: "Se borra el panel y sus piezas. Los datos del ERP no cambian." }))) return;
    await api("paneles", { metodo: "DELETE", id: edicion.id });
    paneles.splice(paneles.findIndex((p) => p.id === edicion.id), 1);
    aviso("Panel borrado");
    edicion = null;
    elegido = paneles[0]?.id ?? null;
    pintarSelector();
    cargar();
  }

  async function nuevoPanel() {
    const nombre = h("input", { name: "nombre", maxlength: "60", placeholder: "Dirección, Taller, Ventas…", autocomplete: "off" });
    const creado = await ventanaFormulario({
      titulo: "Nuevo panel", boton: "Crear y empezar a diseñarlo",
      cuerpo: [campoForm({ etiqueta: "Nombre", control: nombre, ancho: true })],
      enviar: () => api("paneles", { metodo: "POST", cuerpo: { nombre: nombre.value, widgets: [] } }),
    });
    if (!creado) return;
    paneles.push({ ...creado, widgets: [] });
    elegido = creado.id;
    await empezarEdicion();
  }

  pintarSelector();
  await cargar();
  return raiz;
}

// ---------- Una pieza ----------

function pieza(w, barra = null) {
  const formatear = (tipo) => (v) => valorCelda(tipo === "decimal" ? "decimal" : tipo, v);
  let cuerpo;
  if (w.error) {
    cuerpo = h("p", { class: "pieza-error" }, icono("alerta"), w.error);
  } else {
    const d = w.datos;
    switch (w.presentacion) {
      case "cifra": {
        const sube = d.variacion != null && d.variacion >= 0;
        cuerpo = h("div", { class: "pieza-cifra" },
          h("p", { class: "valor" }, valorCelda(d.formato, d.valor)),
          d.variacion != null && h("p", { class: `variacion ${sube ? "sube" : "baja"}` },
            h("span", { "aria-hidden": "true" }, sube ? "▲ " : "▼ "), `${sube ? "+" : ""}${formato.numero(d.variacion)} %`,
            h("span", { class: "nota" }, ` frente a ${valorCelda(d.formato, d.anterior)} del periodo anterior`)),
          d.nota && h("p", { class: "nota" }, d.nota));
        break;
      }
      case "anillo":
        cuerpo = graficoAnillo(d.filas, { etiqueta: d.etiqueta, valor: d.valor, formatear: formatear(d.formato), titulo: w.titulo });
        break;
      case "columnas":
        cuerpo = d.valor ? graficoColumnas(d.filas, { etiqueta: d.etiqueta, valor: d.valor, formatear: formatear(d.formato), titulo: w.titulo, etiquetaCorta: corta }) : sinNumeros();
        break;
      case "barras":
        cuerpo = d.valor ? graficoBarras(d.filas, { etiqueta: d.etiqueta, valor: d.valor, formatear: formatear(d.formato), titulo: w.titulo, maximo: 8 }) : sinNumeros();
        break;
      case "lista":
        cuerpo = d.filas.length ? h("ul", { class: "lista lista-pieza" }, d.filas.map((f) => h("li", {},
          h("div", { class: "principal" }, h("a", { href: `${d.enlace}` }, f.titulo), f.detalle && h("small", {}, f.detalle)),
          f.estado && insignia(f.estado, f.color))))
          : h("p", { class: "nota" }, "Todavía no hay registros.");
        break;
      default: {
        const tabla = d.columnas ? { columnas: d.columnas, filas: d.filas } : { columnas: [{ clave: d.etiqueta, etiqueta: "", tipo: "texto" }, { clave: d.valor, etiqueta: "", tipo: d.formato }], filas: d.filas };
        cuerpo = h("div", { class: "tabla-contenedor" }, tablaResultado(tabla, { titulo: w.titulo }),
          d.total_filas > d.filas.length && h("p", { class: "nota" }, `Se ven ${d.filas.length} de ${d.total_filas} filas.`));
      }
    }
  }
  return h("article", { class: `tarjeta vidrio pieza ancho-${w.ancho}`, "aria-labelledby": `pieza-${w.id}` },
    h("header", {}, h("h2", { id: `pieza-${w.id}` }, w.titulo), w.datos?.enlace && !barra && h("a", { class: "nota", href: w.datos.enlace }, "Ver", h("span", { class: "oculto" }, ` ${w.titulo}`))),
    barra,
    cuerpo);
}

const sinNumeros = () => h("p", { class: "nota" }, "Esta fuente no tiene ninguna columna de números para dibujar. Elige «Tabla».");
// «2026-03» → «mar»
const corta = (v) => /^\d{4}-\d{2}$/.test(String(v)) ? new Date(`${v}-01T00:00:00`).toLocaleDateString("es-ES", { month: "short" }).replace(".", "") : String(v).slice(0, 10);
