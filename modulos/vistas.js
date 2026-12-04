// Vistas (RA4 de 0491, criterio b): consultas guardadas como vistas de la base de datos (CREATE VIEW).
//
// Una vista se crea desde Consultas («Guardar como vista») y queda en la base de datos de la empresa: la pueden usar
// los informes a medida, los paneles, la consola SQL y cualquier programa que lea la base de datos. Aquí se ven sus
// datos, el SQL con el que se creó y se exportan.

import { api, urlApi } from "../nucleo/js/api.js";
import { h, icono, formato, cabeceraPagina, estadoVacio, aviso, confirmar } from "../nucleo/js/dom.js";
import { tablaResultado } from "../nucleo/js/resultados.js";

let abierta = null;

export async function vista({ puede }) {
  const vistas = await api("vistas");
  const borrar = puede("editar", "personalizar");
  if (!vistas.some((v) => v.clave === abierta)) abierta = vistas[0]?.clave ?? null;
  const zona = h("div", { "aria-live": "polite" });
  const lista = h("div", { class: "tarjeta vidrio" });

  const raiz = h("section", { class: "vista" },
    cabeceraPagina({ antetitulo: "Análisis", titulo: "Vistas",
      descripcion: "Consultas que se guardan dentro de la base de datos, como si fueran tablas de solo lectura. Las usan los informes, los paneles y otros programas.",
      acciones: [h("a", { class: "boton", href: "#/consultas" }, icono("consultas"), "Crear una desde Consultas")] }),
    h("div", { class: "rejilla rejilla--consultas" }, zona, lista));

  function pintarLista() {
    lista.replaceChildren(h("h2", {}, "Vistas de la empresa", h("small", {}, `${vistas.length}`)),
      vistas.length ? h("ul", { class: "lista" }, vistas.map((v) => h("li", { class: v.clave === abierta ? "elegida" : "" },
        h("div", { class: "principal" }, h("button", { class: "enlace-boton", type: "button", "aria-current": v.clave === abierta ? "true" : null,
          onclick: () => { abierta = v.clave; pintarLista(); cargar(); } }, v.titulo), h("small", {}, h("code", {}, v.clave))),
        borrar && h("button", { class: "boton-icono", type: "button", "aria-label": `Borrar la vista ${v.titulo}`, onclick: async () => {
          if (!(await confirmar({ titulo: `Borrar la vista «${v.titulo}»`, mensaje: "Se borra la vista de la base de datos (DROP VIEW). Los datos de las tablas no cambian; los informes y paneles que la usen dejarán de funcionar." }))) return;
          await api("personalizar", { metodo: "DELETE", parametros: { que: "vista" }, id: v.id });
          aviso("Vista borrada");
          raiz.replaceWith(await vista({ puede }));
        } }, icono("borrar")))))
      : h("p", { class: "nota" }, "Ve a Consultas, prepara una consulta y pulsa «Guardar como vista»."));
  }

  async function cargar() {
    if (!abierta) {
      zona.replaceChildren(h("div", { class: "tarjeta vidrio" }, estadoVacio("vistas", "Todavía no hay vistas", "Una vista es una consulta que se queda guardada en la base de datos. Créala desde Consultas.")));
      return;
    }
    try {
      const r = await api("vistas", { parametros: { vista: abierta } });
      zona.replaceChildren(h("div", { class: "tarjeta vidrio" },
        h("h2", {}, r.titulo, h("small", {}, `${formato.numero(r.filas.length)} filas · ${formato.numero(r.ms)} ms`)),
        r.descripcion && h("p", { class: "nota" }, r.descripcion),
        h("details", { class: "sql-generado" }, h("summary", {}, "Cómo está creada en la base de datos"), h("pre", { class: "codigo" }, r.sql)),
        h("div", { class: "pagina-acciones" }, ["xlsx", "csv", "json"].map((f) => h("a", { class: "boton", download: "", href: urlApi("vistas", { vista: r.clave, formato: f }) }, icono("descargar"), f === "xlsx" ? "Excel" : f.toUpperCase()))),
        h("div", { class: "tabla-contenedor" }, tablaResultado(r, { titulo: r.titulo }))));
    } catch (error) {
      zona.replaceChildren(h("div", { class: "tarjeta vidrio" }, estadoVacio("alerta", "No se puede abrir la vista", error.message)));
    }
  }

  pintarLista();
  await cargar();
  return raiz;
}
