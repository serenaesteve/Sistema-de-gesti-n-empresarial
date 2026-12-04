// Integraciones (RA4 de 0491, criterios g y j): el ERP conectado con otros sistemas.
//
// · SBD: el ERP copia sus datos a una base de SBD (el motor de bases de datos propio) y allí ejecuta los
//   procedimientos almacenados de la empresa, escritos en el lenguaje de SBD. Se pueden adaptar desde aquí.
// · Aplicaciones conectadas: otras aplicaciones que trabajan con esta cuenta (serena | iu), y cerrarlas.

import { api } from "../nucleo/js/api.js";
import { h, icono, formato, insignia, cabeceraPagina, estadoVacio, aviso, confirmar, campoForm, ventanaFormulario } from "../nucleo/js/dom.js";
import { tablaResultado } from "../nucleo/js/resultados.js";

const PLANTILLA = `crear procedimiento nombre(desde, hasta) {
  buscar pedidos donde fecha entre :desde y :hasta mostrar id, fecha, estado
}`;

export async function vista() {
  const datos = await api("integraciones");
  const { sbd } = datos;
  const resultado = h("div", { "aria-live": "polite" });

  const raiz = h("section", { class: "vista" },
    cabeceraPagina({ antetitulo: "Datos", titulo: "Integraciones",
      descripcion: "Cómo se conecta el ERP con otros sistemas: SBD, donde viven los procedimientos almacenados, y las aplicaciones que usan tu cuenta." }),
    tarjetaSbd(), sbd.configurada && sbd.conectada && tarjetaProcedimientos(), resultado, sbd.configurada && sbd.conectada && tarjetaConsola(), tarjetaAplicaciones());

  async function recargar() { raiz.replaceWith(await vista()); }

  // ---------- SBD ----------

  function tarjetaSbd() {
    if (!sbd.configurada) {
      return h("div", { class: "tarjeta vidrio" }, h("h2", {}, "SBD"),
        estadoVacio("integraciones", "Esta empresa no tiene una base de SBD conectada",
          "SBD es el motor de bases de datos propio de serena | blush. Para conectarlo, administración del servidor da de alta la base y su clave (despliegue/integrar-sbd.sh)."));
    }
    const ultima = sbd.sincronizaciones?.[0];
    return h("div", { class: "tarjeta vidrio" },
      h("div", { class: "personalizar-cabecera" },
        h("h2", {}, "SBD", h("small", {}, `${sbd.url} · base «${sbd.base}»`)),
        h("div", { class: "pagina-acciones" },
          sbd.conectada ? insignia(`Conectada · SBD ${sbd.salud?.version ?? ""}`, "verde") : insignia("Sin conexión", "rojo"),
          datos.editar && sbd.conectada && h("button", { class: "boton boton--principal", type: "button", onclick: sincronizar }, icono("sincronizar"), "Sincronizar ahora"))),
      !sbd.conectada && h("p", { class: "error" }, sbd.error),
      h("p", { class: "nota" }, "El ERP trabaja con su propia base de datos. Al sincronizar, copia en SBD las tablas de la empresa (también las propias y los campos personalizados): o se copia todo, o SBD se queda como estaba. Cada noche se sincroniza solo."),
      ultima && h("p", {}, ultima.estado === "ok" ? icono("ok") : icono("alerta"),
        ` Última sincronización: ${formato.fechaHora(ultima.creado)} · ${ultima.estado === "ok" ? `${formato.numero(Object.values(ultima.filas ?? {}).reduce((a, b) => a + b, 0))} filas en ${formato.numero(ultima.ms)} ms` : ultima.mensaje} · ${ultima.origen === "cron" ? "automática" : ultima.usuario}`),
      sbd.conectada && h("details", {}, h("summary", {}, `Tablas en SBD (${sbd.tablas.length})`),
        h("div", { class: "tabla-contenedor" }, tablaResultado({
          columnas: [{ clave: "nombre", etiqueta: "Tabla", tipo: "texto" }, { clave: "origen", etiqueta: "Viene de", tipo: "texto" }, { clave: "filas", etiqueta: "Filas", tipo: "entero" }],
          filas: sbd.tablas.map((t) => ({ ...t, origen: sbd.tablas_erp[t.nombre] != null ? "El ERP (sincronizada)" : t.tipo === "vista" ? "Vista de SBD" : "Los procedimientos" })),
        }, { titulo: "Tablas en SBD" }))),
      sbd.sincronizaciones?.length > 1 && h("details", {}, h("summary", {}, "Sincronizaciones anteriores"),
        h("ul", { class: "lista" }, sbd.sincronizaciones.map((s) => h("li", {}, h("div", { class: "principal" },
          h("span", {}, s.estado === "ok" ? `${formato.numero(Object.values(s.filas ?? {}).reduce((a, b) => a + b, 0))} filas · ${formato.numero(s.ms)} ms` : `Error: ${s.mensaje}`),
          h("small", {}, `${formato.fechaHora(s.creado)} · ${s.origen === "cron" ? "automática" : s.usuario}${s.estado === "ok" && s.mensaje ? ` · ${s.mensaje}` : ""}`)),
          insignia(s.estado === "ok" ? "Bien" : "Error", s.estado === "ok" ? "verde" : "rojo"))))));
  }

  async function sincronizar(evento) {
    const boton = evento.currentTarget;
    boton.disabled = true;
    boton.lastChild.textContent = "Sincronizando…";
    try {
      const r = await api("integraciones", { metodo: "POST", parametros: { accion: "sincronizar" } });
      aviso(`Sincronizado: ${formato.numero(r.total)} filas de ${Object.keys(r.filas).length} tablas en ${formato.numero(r.ms)} ms`);
      recargar();
    } catch (error) {
      aviso(error.message, "error");
      boton.disabled = false;
      boton.lastChild.textContent = "Sincronizar ahora";
    }
  }

  // ---------- Procedimientos ----------

  function tarjetaProcedimientos() {
    const lista = sbd.procedimientos;
    return h("div", { class: "tarjeta vidrio" },
      h("div", { class: "personalizar-cabecera" },
        h("h2", {}, "Procedimientos almacenados", h("small", {}, `${lista.length} en SBD`)),
        datos.editar && h("div", { class: "pagina-acciones" },
          h("button", { class: "boton", type: "button", onclick: instalar, title: "Crea o pone al día los procedimientos que trae el ERP" }, icono("instalar"), "Instalar los del ERP"),
          h("button", { class: "boton boton--principal", type: "button", onclick: () => adaptar(null) }, icono("crear"), "Nuevo procedimiento"))),
      h("p", { class: "nota" }, "Código guardado en el servidor de SBD, en su lenguaje (no SQL). Se ejecuta allí, con los datos sincronizados, y devuelve el resultado. Cada cambio queda guardado como una versión nueva."),
      lista.length ? h("ul", { class: "lista lista-procedimientos" }, lista.map((p) => h("li", {},
        h("div", { class: "principal" }, h("strong", {}, h("code", {}, `${p.nombre}(${p.parametros.join(", ")})`)),
          h("small", {}, p.versiones ? `${p.versiones} ${p.versiones === 1 ? "versión guardada" : "versiones guardadas"}` : "Sin versiones en el ERP")),
        h("button", { class: "boton boton--pequeno", type: "button", onclick: () => ejecutar(p) }, icono("ejecutar"), "Ejecutar"),
        h("button", { class: "boton boton--pequeno", type: "button", onclick: () => verCodigo(p) }, icono("codigo"), "Código"),
        p.versiones > 0 && h("button", { class: "boton-icono", type: "button", "aria-label": `Versiones de ${p.nombre}`, title: "Versiones", onclick: () => versiones(p) }, icono("historial")),
        datos.editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Adaptar ${p.nombre}`, title: "Adaptar", onclick: () => adaptar(p) }, icono("editar")),
        datos.editar && h("button", { class: "boton-icono", type: "button", "aria-label": `Borrar ${p.nombre}`, title: "Borrar", onclick: () => borrar(p) }, icono("borrar")))))
      : estadoVacio("codigo", "No hay procedimientos", datos.editar ? "Instala los que trae el ERP o escribe el tuyo." : ""));
  }

  async function instalar() {
    try {
      const r = await api("integraciones", { metodo: "POST", parametros: { accion: "instalar" } });
      aviso(r.instalados.length ? `Instalado: ${r.instalados.join(", ")}` : "Ya estaban al día");
      recargar();
    } catch (error) {
      aviso(error.message, "error");
    }
  }

  async function ejecutar(p) {
    const ejecutarCon = async (valores) => {
      const r = await api("integraciones", { metodo: "POST", parametros: { accion: "ejecutar" }, cuerpo: { nombre: p.nombre, valores } });
      resultado.replaceChildren(h("div", { class: "tarjeta vidrio" },
        h("h2", {}, `Resultado de ${p.nombre}`, h("small", {}, `${formato.numero(r.filas.length)} filas · ${formato.numero(r.ms)} ms en SBD`)),
        valores.length > 0 && h("p", { class: "nota" }, p.parametros.map((n, i) => `${n} = ${valores[i]}`).join(" · ")),
        h("div", { class: "tabla-contenedor" }, tablaResultado(r, { titulo: `Resultado de ${p.nombre}`, vacio: "El procedimiento no ha devuelto filas." }))));
      resultado.querySelector("h2").tabIndex = -1;
      resultado.querySelector("h2").focus();
    };
    if (!p.parametros.length) {
      try { await ejecutarCon([]); } catch (error) { aviso(error.message, "error"); }
      return;
    }
    const hoy = new Date();
    const iso = (d) => d.toLocaleDateString("sv-SE");
    const sugerido = (n) => n.includes("desde") ? iso(new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1))
      : n.includes("hasta") ? iso(new Date(hoy.getFullYear(), hoy.getMonth(), 0))
      : n === "periodo" ? iso(new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1)).slice(0, 7) : n.includes("dias") ? "30" : "";
    const controles = p.parametros.map((n, i) => h("input", { name: `valores.${i}`, value: sugerido(n), type: /desde|hasta|fecha/.test(n) ? "date" : "text", autocomplete: "off" }));
    await ventanaFormulario({
      titulo: `Ejecutar ${p.nombre}`, boton: "Ejecutar en SBD",
      cuerpo: p.parametros.map((n, i) => campoForm({ etiqueta: n, control: controles[i], error: `valores.${i}` })),
      enviar: () => ejecutarCon(controles.map((c) => c.value)),
    });
  }

  function verCodigo(p) {
    const dialogo = h("dialog", { class: "modal modal--ancha", "aria-labelledby": "codigo-titulo" },
      h("h2", { id: "codigo-titulo" }, p.nombre),
      h("pre", { class: "codigo codigo-sbd" }, p.codigo),
      h("form", { method: "dialog", class: "modal-pie" }, h("button", { class: "boton boton--principal" }, "Cerrar")));
    dialogo.addEventListener("close", () => dialogo.remove());
    document.body.append(dialogo);
    dialogo.showModal();
  }

  async function versiones(p) {
    const lista = await api("integraciones", { parametros: { versiones: p.nombre } });
    const dialogo = h("dialog", { class: "modal modal--ancha", "aria-labelledby": "versiones-titulo" },
      h("h2", { id: "versiones-titulo" }, `Versiones de ${p.nombre}`),
      h("ol", { class: "versiones", reversed: true }, lista.map((v, i) => h("li", {},
        h("details", { open: i === 0 }, h("summary", {}, h("strong", {}, v.motivo || "Sin motivo"), h("small", { class: "nota" }, ` · ${v.usuario} · ${formato.fechaHora(v.creado)}${i === 0 ? " · la actual" : ""}`)),
          h("pre", { class: "codigo codigo-sbd" }, v.codigo),
          i > 0 && datos.editar && h("button", { class: "boton boton--pequeno", type: "button", onclick: () => { dialogo.close(); adaptar(p, v.codigo, `Vuelta a la versión del ${formato.fechaHora(v.creado)}`); } }, icono("rectificar"), "Volver a esta versión"))))),
      h("form", { method: "dialog", class: "modal-pie" }, h("button", { class: "boton boton--principal" }, "Cerrar")));
    dialogo.addEventListener("close", () => dialogo.remove());
    document.body.append(dialogo);
    dialogo.showModal();
  }

  async function adaptar(p, codigoInicial = null, motivoInicial = "") {
    const codigo = h("textarea", { name: "codigo", class: "codigo codigo-sbd", rows: "14", spellcheck: "false" }, codigoInicial ?? p?.codigo ?? PLANTILLA);
    const motivo = h("input", { name: "motivo", maxlength: "200", value: motivoInicial, placeholder: "Por ejemplo: tener en cuenta el plazo de fabricación", autocomplete: "off" });
    const ok = await ventanaFormulario({
      titulo: p ? `Adaptar ${p.nombre}` : "Nuevo procedimiento", ancha: true, boton: p ? "Guardar la versión nueva" : "Crear en SBD",
      descripcion: "Lenguaje de SBD. Antes de cambiar nada, SBD lo prueba con otro nombre: si tiene un error, el procedimiento que había sigue igual y verás el error con su línea.",
      cuerpo: [
        campoForm({ etiqueta: "Código", control: codigo, ancho: true, ayuda: "Dentro solo puede buscar, insertar, actualizar o borrar filas y ejecutar otros procedimientos. Los parámetros se escriben con dos puntos: :desde." }),
        campoForm({ etiqueta: "Qué cambia y por qué", control: motivo, ancho: true, obligatorio: true }),
      ],
      enviar: () => api("integraciones", { metodo: "POST", parametros: { accion: "adaptar" }, cuerpo: { codigo: codigo.value, motivo: motivo.value } }),
    });
    if (ok) { aviso(ok.nuevo ? `Procedimiento ${ok.nombre} creado en SBD` : `${ok.nombre}: versión nueva guardada`); recargar(); }
  }

  async function borrar(p) {
    if (!(await confirmar({ titulo: `Borrar ${p.nombre}`, mensaje: "Se borra de SBD. Sus versiones siguen guardadas en el ERP y se puede volver a crear." }))) return;
    try {
      await api("integraciones", { metodo: "DELETE", parametros: { accion: "procedimiento", nombre: p.nombre } });
      aviso(`${p.nombre} borrado de SBD`);
      recargar();
    } catch (error) {
      aviso(error.message, "error");
    }
  }

  // ---------- Consola de SBD (solo lectura) ----------

  function tarjetaConsola() {
    const orden = h("textarea", { id: "consola-sbd", class: "codigo codigo-sbd", rows: "4", spellcheck: "false" }, "buscar pedidos agrupar estado mostrar estado, contar() como pedidos");
    const salida = h("div", { "aria-live": "polite" });
    const error = h("p", { class: "error", role: "alert" });
    return h("div", { class: "tarjeta vidrio" },
      h("h2", {}, "Consultar SBD", h("small", {}, "solo lectura")),
      h("form", { class: "formulario formulario--una", onsubmit: async (e) => {
        e.preventDefault();
        error.textContent = "";
        try {
          const r = await api("integraciones", { metodo: "POST", parametros: { accion: "consultar" }, cuerpo: { orden: orden.value } });
          salida.replaceChildren(h("p", { class: "nota" }, `${formato.numero(r.total)} filas · ${formato.numero(r.ms)} ms`),
            h("div", { class: "tabla-contenedor" }, tablaResultado({ columnas: r.columnas.map((c) => ({ clave: c, etiqueta: c, tipo: "texto" })), filas: r.filas.map((f) => Object.fromEntries(r.columnas.map((c, i) => [c, f[i]]))) }, { titulo: "Resultado de SBD" })));
        } catch (fallo) {
          error.textContent = Object.values(fallo.errores ?? {})[0] ?? fallo.message;
        }
      } },
        campoForm({ etiqueta: "Orden en el lenguaje de SBD", control: orden, ayuda: "buscar, calcular, describir o tablas. Para cambiar datos, usa el ERP." }),
        error,
        h("div", { class: "acciones-formulario" }, h("button", { class: "boton boton--principal", type: "submit" }, icono("ejecutar"), "Consultar"))),
      salida);
  }

  // ---------- Aplicaciones conectadas ----------

  function tarjetaAplicaciones() {
    return h("div", { class: "tarjeta vidrio" },
      h("h2", {}, "Aplicaciones conectadas a tu cuenta", h("small", {}, `${datos.aplicaciones.length}`)),
      h("p", { class: "nota" }, "serena | iu es otra interfaz para estos mismos datos (iu.serenaesteve.com). Entra con tu email y tu contraseña del ERP y recibe un permiso que caduca a las 12 horas. Si no reconoces una conexión, ciérrala."),
      datos.aplicaciones.length ? h("ul", { class: "lista" }, datos.aplicaciones.map((t) => h("li", {},
        h("div", { class: "principal" }, h("strong", {}, t.aplicacion, t.actual && insignia("Esta", "verde")),
          h("small", {}, `${t.origen ?? "origen desconocido"} · desde ${formato.fechaHora(t.creado)} · último uso ${formato.haceCuanto(t.ultimo_uso)} · caduca ${formato.fechaHora(t.expira)}`)),
        h("button", { class: "boton boton--pequeno", type: "button", onclick: async () => {
          await api("tokens", { metodo: "DELETE", id: t.id });
          aviso(`Conexión de ${t.aplicacion} cerrada`);
          recargar();
        } }, "Cerrar la conexión"))))
        : h("p", {}, "Ninguna aplicación tiene ahora acceso a tu cuenta."),
      h("details", {}, h("summary", {}, "Para programadores: la API"),
        h("p", { class: "nota" }, `Dirección: ${datos.api.url}. Webs que pueden usarla desde el navegador (CORS): ${datos.api.origenes.join(", ")}.`),
        h("pre", { class: "codigo" }, `POST ${datos.api.url}?recurso=token\n{"email": "…", "clave": "…", "aplicacion": "serena-iu"}\n→ {"token": "blush_t_…", "horas": 12}\n\nGET ${datos.api.url}?recurso=clientes\nAuthorization: Bearer blush_t_…`)));
  }

  return raiz;
}
