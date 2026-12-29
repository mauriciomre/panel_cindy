'use strict';
/* El panel en el celular (y como app instalada). La PC sigue con las vistas de app.js.
   Se carga antes que app.js y recién usa sus funciones (S, esc, api, load, render, toast...) al dibujar.

   Cómo funciona "atrás" (gesto o botón del teléfono):
   - Las herramientas se abren en la misma ventana: atrás vuelve al panel.
   - Buscar, Personalizar y cada hoja son "capas": al abrirse suman un paso al historial y atrás las cierra de a una. */
const Movil = (() => {
  const raiz = document.documentElement;
  const medida = matchMedia('(max-width: 820px), (pointer: coarse)'); // la misma que usa movil.css en index.html
  const oscuro = matchMedia('(prefers-color-scheme: dark)');
  const quieto = matchMedia('(prefers-reduced-motion: reduce)');
  const activo = () => medida.matches;
  // Copia sin conexión: en un teléfono, una tablet o la app instalada. No en una PC con la ventana angosta.
  const tactil = matchMedia('(pointer: coarse)');
  const esTelefono = () => activo() && (tactil.matches || instalada());
  const leer = k => { try { return JSON.parse(localStorage.getItem(k)); } catch (e) { return null; } };
  const anotar = (k, v) => { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* bloqueado: sigue sin recordar */ } };

  /* ---------- Capas y botón atrás ---------- */
  const capas = []; // de abajo hacia arriba: { clave, el, cerrar() }
  let volviendo = null; // mientras termina un history.go() pedido desde la pantalla
  let relevo = false;   // la próxima capa reemplaza a la de arriba y usa su mismo paso del historial
  const nivel = () => history.state?.capa || 0;

  function acomodar() {
    const tapas = capas.filter(c => c.el);
    raiz.classList.toggle('con-capa', tapas.length > 0);
    $app.inert = tapas.length > 0;
    tapas.forEach((c, i) => { c.el.inert = i < tapas.length - 1; });
  }
  function abrirCapa(capa) {
    capa.desde = document.activeElement;
    if (relevo && capas.length) capas.pop().cerrar();
    else if (!volviendo) history.pushState({ capa: capas.length + 1 }, '');
    relevo = false;
    capas.push(capa); acomodar();
  }
  function quitar(n) {
    const fuera = capas.splice(n).reverse();
    fuera.forEach(c => c.cerrar()); acomodar();
    fuera.at(-1)?.desde?.focus?.({ preventScroll: true });
    return fuera.length;
  }
  function retroceder(pasos) {
    const este = volviendo = new Promise(ok => { addEventListener('popstate', ok, { once: true }); setTimeout(ok, 500); }).then(() => {
      if (volviendo === este) volviendo = null;
      for (let i = nivel() + 1; i <= capas.length; i++) history.pushState({ capa: i }, ''); // las que se abrieron mientras tanto
    });
    history.go(-pasos);
  }
  // Cierra desde la pantalla (X, Listo, tocar afuera): deja n capas abiertas y descuenta los pasos del historial.
  function cerrarHasta(n) { const c = quitar(n); if (c) retroceder(c); return c > 0; }
  const cerrarUna = () => cerrarHasta(Math.max(0, capas.length - 1));
  // Cierra lo que haga falta para coincidir con el historial (cuando el que manda es el botón atrás).
  function sincronizar() {
    if (nivel() > capas.length) retroceder(nivel() - capas.length); // "adelante" o recarga: esa capa ya no existe
    else quitar(nivel());
    document.querySelectorAll('dialog[open]').forEach(d => d.close());
  }
  addEventListener('popstate', () => { if (!volviendo) sincronizar(); });

  const retirar = el => { el.inert = true; el.classList.add('sale'); setTimeout(() => el.remove(), quieto.matches ? 0 : 180); };

  // Hoja que sube desde abajo. Con clave, si ya estaba abierta se actualiza ahí mismo y se cierran las de encima.
  function hoja(html, onMount, clave = '') {
    const i = clave ? capas.findIndex(c => c.clave === clave) : -1;
    const o = i < 0 ? document.createElement('div') : capas[i].el;
    o.className = i < 0 ? 'overlay' : 'overlay quieta';
    o.innerHTML = `<div class="modal" role="dialog" aria-modal="true" tabindex="-1"><button type="button" class="m-ico m-cerrar" aria-label="Cerrar">${icon('x', 20)}</button>${html}</div>`;
    const caja = o.firstElementChild;
    caja.setAttribute('aria-label', caja.querySelector('h2')?.textContent || 'Opciones');
    caja.querySelector('.m-cerrar').onclick = cerrarUna;
    if (i < 0) {
      let abajo;
      o.addEventListener('pointerdown', e => { abajo = e.target; });
      o.addEventListener('click', e => { if (e.target === o && abajo === o) cerrarUna(); });
      document.body.append(o);
      abrirCapa({ clave, el: o, cerrar: () => retirar(o) });
    } else cerrarHasta(i + 1);
    caja.focus({ preventScroll: true });
    onMount?.(o);
    return o;
  }

  const opcion = (ic, texto, d, extra = '', clase = '') => `<button type="button" class="m-op ${clase}" ${d}>${icon(ic, 20)}<span class="m-txt"><b>${texto}</b>${extra ? `<small>${extra}</small>` : ''}</span></button>`;
  // Menú de acciones: [ícono, texto, qué hacer, { peligro, relevo }]. relevo = lo que abre ocupa el lugar del menú.
  function menu(titulo, items) {
    hoja(`<h2>${esc(titulo)}</h2><div class="m-menu">${items.map(([ic, t, , x], n) => opcion(ic, t, `data-n="${n}"`, '', x?.peligro ? 'peligro' : '')).join('')}</div>`, o => {
      o.querySelectorAll('[data-n]').forEach(b => { b.onclick = () => { const [, , hacer, x] = items[b.dataset.n]; if (x?.relevo) relevo = true; else cerrarUna(); hacer(); }; });
    });
  }

  /* ---------- Piezas ---------- */
  const sinTildes = t => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
  const visibles = () => S.apps.filter(a => !a.oculta);
  const claveRec = () => 'panel-recientes-' + S.user.id;
  const recientes = () => (leer(claveRec()) || []).map(id => visibles().find(a => a.id === id)).filter(Boolean);
  const abre = (a, clase, html) => `<a class="${clase}" href="${esc(a.url)}" data-abre="${a.id}">${html}</a>`;
  const insignia = (a, t) => `<span class="badge">${icon(a.icono, t)}</span>`;
  const seccion = (titulo, html, accion = '') => `<section class="m-sec"><div class="m-sec-h"><h2>${esc(titulo)}</h2>${accion}</div>${html}</section>`;
  const tarjeta = a => abre(a, 'm-tarjeta', `${insignia(a, 24)}<span class="m-txt"><b>${esc(a.nombre)}</b>${a.descripcion ? `<small>${esc(a.descripcion)}</small>` : ''}</span>${
    a.visibilidad === 'admin' && a.owner_id === null ? `<span class="m-marca">${icon('lock', 14)}<span class="m-oculto">Solo administradores</span></span>` : ''}`);
  const BARRA = [['panel', 'house', 'Panel'], ['buscar', 'search', 'Buscar'], ['editar', 'sliders', 'Personalizar'], ['cuenta', 'circle-user', 'Cuenta']];
  const barra = () => `<nav class="m-barra" aria-label="Panel">${BARRA.map(([v, ic, t]) => `<button type="button" data-ir="${v}" ${v === (S.edit ? 'editar' : 'panel') ? 'aria-current="page"' : ''}>${icon(ic, 22)}<span>${t}</span></button>`).join('')}</nav>`;

  /* ---------- Inicio ---------- */
  function vistaInicio() {
    const vis = visibles(), favs = vis.filter(a => a.favorita).sort(byFav);
    // Con pocas herramientas entran todas en la pantalla: Recientes solo suma cuando hay que buscar.
    const rec = vis.length > 6 ? recientes().filter(a => !a.favorita).slice(0, 6) : [];
    let c = '';
    if (favs.length) c += seccion('Favoritas', `<div class="m-favs">${favs.map(a => abre(a, 'm-fav', `${insignia(a, 26)}<span>${esc(a.nombre)}</span>`)).join('')}</div>`);
    if (rec.length) c += seccion('Recientes', `<div class="m-recs">${rec.map(a => abre(a, 'm-rec', `${insignia(a, 18)}<span>${esc(a.nombre)}</span>`)).join('')}</div>`);
    for (const g of groups()) if (g.items.length) c += seccion(g.nombre, `<div class="m-tarjetas">${g.items.map(tarjeta).join('')}</div>`);
    if (!c) c = `<p class="m-nada">${isAdmin() ? 'Todavía no hay herramientas. Tocá Personalizar para agregar la primera.' : 'Todavía no tenés herramientas habilitadas. Pedile a un administrador que te las active, o sumá tus propios enlaces en Personalizar.'}</p>`;
    return `<header class="m-cab"><span class="isotipo" aria-hidden="true">C</span><div><h1>Hola, ${esc(S.user.nombre.split(' ')[0])}</h1><p>Panel Cindy</p></div></header>
      <div id="m-red"></div><main>${c}</main><div id="m-instalar"></div>`;
  }

  /* ---------- Personalizar ---------- */
  const detalle = a => [a.owner_id !== null ? 'Mío' : a.visibilidad === 'admin' ? 'Solo admin' : a.visibilidad === 'salon' && S.user.rol !== 'salon' ? 'Salón' : '', a.descripcion].filter(Boolean).map(esc).join(' · ');
  const boton = (a, ic, texto, clase = '', lleno = false) => `<button type="button" class="m-ico ${clase}" data-a="${a}" aria-label="${esc(texto)}">${icon(ic, 20, lleno)}</button>`;
  const fila = (a, gid) => `<li class="m-fila" data-id="${a.id}" data-g="${gid}">${gid === 'hid' ? '' : `<span class="m-asa" aria-hidden="true">${icon('grip', 20)}</span>`}${insignia(a, 20)}
    <span class="m-txt"><b>${esc(a.nombre)}</b><small>${detalle(a)}</small></span>${
    gid === 'hid' ? boton('hide', 'eye', 'Volver a mostrar ' + a.nombre) : boton('fav', 'star', (a.favorita ? 'Quitar de favoritas ' : 'Marcar favorita ') + a.nombre, a.favorita ? 'on' : '', !!a.favorita)}${isAdmin() && a.owner_id === null ? boton('salon', 'store', textoSalon(a) + ': ' + a.nombre, a.visibilidad === 'salon' ? 'on' : '') : ''}${boton('mas', 'ellipsis-vertical', 'Más opciones de ' + a.nombre)}</li>`;
  const lista = (items, gid) => `<ul class="m-lista" data-g="${gid}">${items.map(a => fila(a, gid)).join('')}</ul>`;

  function vistaEditar() {
    const favs = visibles().filter(a => a.favorita).sort(byFav), ocultas = S.apps.filter(a => a.oculta).sort(byUser);
    let c = `<div class="m-agregar"><button type="button" class="btn" data-a="app-new">${icon('plus', 18)} ${isAdmin() ? 'Herramienta' : 'Agregar un enlace propio'}</button>${isAdmin() ? `<button type="button" class="btn" data-a="cat-new">${icon('plus', 18)} Categoría</button>` : ''}</div>`;
    if (favs.length) c += seccion('Favoritas', lista(favs, 'fav'));
    for (const g of groups()) {
      const admin = g.cat && isAdmin(); if (!g.items.length && !admin) continue;
      c += seccion(g.nombre, g.items.length ? lista(g.items, 'cat-' + g.id) : '<p class="m-nada chica">Sin herramientas</p>',
        admin ? `<button type="button" class="m-ico" data-a="cat-mas" data-id="${g.id}" aria-label="Opciones de la categoría ${esc(g.nombre)}">${icon('ellipsis-vertical', 20)}</button>` : '');
    }
    if (ocultas.length) c += seccion('Ocultas (solo vos no las ves)', lista(ocultas, 'hid'));
    return `<header class="m-cab"><div><h1>Personalizar</h1></div><button type="button" class="btn primary" data-ir="panel">Listo</button></header>
      <p class="m-nota">Las favoritas, el orden y las ocultas son solo tuyas.${isAdmin() ? ' Las herramientas y categorías que edites cambian para todo el equipo. Con el ícono de tienda elegís cuáles ve salón.' : ''}</p><main>${c}</main>`;
  }
  function editar() {
    abrirCapa({ clave: 'editar', cerrar: () => { S.edit = false; if (S.user) render(); } });
    S.edit = true; render(); scrollTo(0, 0);
  }
  function menuHerramienta(id, gid) {
    const a = appById(id), en = gid !== 'hid', x = [];
    if (en) x.push(['arrow-up', 'Subir', () => accion('up', { id, gid })], ['arrow-down', 'Bajar', () => accion('down', { id, gid })]);
    x.push([en ? 'eye-off' : 'eye', en ? 'Ocultar de mi panel' : 'Volver a mostrar', () => accion('hide', { id })]);
    if (canEdit(a)) x.push(['pencil', 'Editar', () => accion('app-edit', { id }), { relevo: true }], ['trash', 'Borrar', () => accion('app-del', { id }), { peligro: true }]);
    menu(a.nombre, x);
  }
  function menuCategoria(cat) {
    menu(S.cats.find(c => c.id == cat).nombre, [
      ['arrow-up', 'Subir', () => accion('cat-up', { cat })], ['arrow-down', 'Bajar', () => accion('cat-down', { cat })],
      ['pencil', 'Cambiar el nombre', () => accion('cat-edit', { cat }), { relevo: true }], ['trash', 'Borrar', () => accion('cat-del', { cat }), { peligro: true }]]);
  }

  // Ordenar arrastrando de la agarradera. Se mueven las vecinas: si se moviera la fila tocada, se cortaría el arrastre.
  let arrastre = null;
  const orden = l => [...l.children].map(f => +f.dataset.id);
  document.addEventListener('pointerdown', e => {
    const asa = e.target.closest?.('.m-asa'); if (!asa || e.button) return;
    const f = asa.closest('.m-fila'); asa.setPointerCapture(e.pointerId); f.classList.add('arrastra');
    arrastre = { dedo: e.pointerId, f, y: e.clientY, antes: orden(f.parentElement).join() };
  });
  document.addEventListener('pointermove', e => {
    if (arrastre?.dedo !== e.pointerId) return;
    const { f } = arrastre; let d = e.clientY - arrastre.y;
    const v = d > 0 ? f.nextElementSibling : f.previousElementSibling;
    if (!v) d = Math.max(-8, Math.min(8, d));
    else if (Math.abs(d) > v.offsetHeight / 2) {
      const paso = Math.sign(d) * v.offsetHeight;
      d > 0 ? f.before(v) : f.after(v);
      if (!quieto.matches) v.animate([{ transform: `translateY(${paso}px)` }, { transform: 'none' }], { duration: 160, easing: 'ease-out' });
      arrastre.y += paso; d -= paso;
    }
    f.style.transform = `translateY(${d}px)`;
  });
  for (const fin of ['pointerup', 'pointercancel']) document.addEventListener(fin, e => {
    if (arrastre?.dedo !== e.pointerId) return;
    const { f, antes } = arrastre, ids = orden(f.parentElement); arrastre = null;
    f.classList.remove('arrastra'); f.style.transform = '';
    if (fin === 'pointercancel') render();
    else if (ids.join() !== antes) act(() => api('reorder', { scope: f.dataset.g === 'fav' ? 'fav' : 'cat', ids }));
  });

  /* ---------- Buscar ---------- */
  function buscar() {
    const o = document.createElement('div'); o.className = 'm-buscar';
    o.setAttribute('role', 'dialog'); o.setAttribute('aria-modal', 'true'); o.setAttribute('aria-label', 'Buscar herramienta');
    o.innerHTML = `<div class="m-buscar-cab"><button type="button" class="m-ico" aria-label="Volver al panel">${icon('arrow-left', 22)}</button>
      <input class="in" type="search" placeholder="Buscar herramienta" aria-label="Buscar herramienta" autocomplete="off" autocapitalize="none" spellcheck="false" enterkeyhint="go"></div><div class="m-res" aria-live="polite"></div>`;
    const q = o.querySelector('input'), res = o.querySelector('.m-res');
    const categoria = a => S.cats.find(c => c.id === a.categoria_id)?.nombre || (a.owner_id !== null ? 'Mis enlaces' : 'Otras herramientas');
    const bloque = (t, items) => seccion(t, `<div class="m-lista">${items.map(a => abre(a, 'm-fila', `${insignia(a, 20)}<span class="m-txt"><b>${esc(a.nombre)}</b><small>${esc(categoria(a))}</small></span>`)).join('')}</div>`);
    const porNombre = (a, b) => a.nombre.localeCompare(b.nombre, 'es');
    const pintar = () => {
      const texto = q.value.trim(), t = sinTildes(texto), vis = visibles().sort(porNombre);
      if (!t) { const rec = recientes().slice(0, 4); res.innerHTML = (rec.length ? bloque('Recientes', rec) : '') + (vis.length ? bloque('Todas', vis) : ''); return; }
      const puesto = a => { const n = sinTildes(a.nombre); return n.startsWith(t) ? 0 : n.includes(t) ? 1 : sinTildes(a.descripcion).includes(t) ? 2 : 3; };
      const hay = vis.filter(a => puesto(a) < 3).sort((a, b) => puesto(a) - puesto(b));
      res.innerHTML = hay.length ? bloque('Resultados', hay) : `<p class="m-nada">No hay herramientas que coincidan con "${esc(texto)}".</p>`;
    };
    q.oninput = pintar;
    q.onkeydown = e => { if (e.key === 'Enter' && q.value.trim()) { e.preventDefault(); res.querySelector('a')?.click(); } };
    o.querySelector('button').onclick = cerrarUna;
    document.body.append(o); pintar();
    relevo = S.edit; // desde Personalizar, Buscar toma su lugar
    abrirCapa({ clave: 'buscar', el: o, cerrar: () => retirar(o) });
    q.focus();
  }

  /* ---------- Cuenta y tema ---------- */
  const temaElegido = () => { try { return localStorage.getItem('panel-tema') || ''; } catch (e) { return ''; } };
  function aplicarTema() {
    const t = temaElegido() || (oscuro.matches ? 'oscuro' : 'claro');
    raiz.dataset.tema = t; document.getElementById('tc-movil').content = t === 'oscuro' ? '#121211' : '#fbeadd';
  }
  oscuro.addEventListener('change', aplicarTema);

  function cuenta() {
    const u = S.user, iniciales = u.nombre.split(/\s+/).slice(0, 2).map(p => p[0]).join('').toUpperCase();
    hoja(`<div class="m-yo"><span class="m-avatar" aria-hidden="true">${esc(iniciales)}</span><div><h2>${esc(u.nombre)}</h2><p>${esc(u.usuario)} · ${ROL[u.rol] || esc(u.rol)}${u.via === 'clerk' ? ' · Cuenta Cindy' : ''}</p></div></div>
      <div class="m-menu">${isAdmin() ? opcion('users', 'Usuarios', 'data-c="usuarios"', 'Roles y accesos del equipo') : ''}${instalada() ? '' : opcion('download', 'Instalar en el celular', 'data-c="instalar"', 'Queda con su ícono, como una app')}${
        u.tiene_clave ? opcion('lock', 'Cambiar contraseña', 'data-c="clave"') : ''}${opcion('rotate-ccw', 'Restaurar mi panel', 'data-c="restaurar"', 'Borra tus favoritas, ocultas y orden')}</div>
      <div class="m-tema" role="radiogroup" aria-label="Tema">${[['', 'Automático'], ['claro', 'Claro'], ['oscuro', 'Oscuro']].map(([v, t]) => `<button type="button" role="radio" data-tema-op="${v}" aria-checked="${v === temaElegido()}">${t}</button>`).join('')}</div>
      <button type="button" class="btn danger m-ancho" data-c="salir">${icon('log-out', 18)} Salir</button>`, o => {
      const hacer = { usuarios: usersModal, instalar, clave: claveForm, restaurar, salir: () => salir().catch(e => toast(e.message)) };
      o.querySelectorAll('[data-c]').forEach(b => { b.onclick = () => hacer[b.dataset.c](); });
      o.querySelectorAll('[data-tema-op]').forEach(b => { b.onclick = () => {
        try { b.dataset.temaOp ? localStorage.setItem('panel-tema', b.dataset.temaOp) : localStorage.removeItem('panel-tema'); } catch (e) { /* bloqueado */ }
        aplicarTema(); o.querySelectorAll('[data-tema-op]').forEach(x => x.setAttribute('aria-checked', x === b));
      }; });
    }, 'cuenta');
  }
  const claveForm = () => hoja(`<h2>Cambiar contraseña</h2>${CLAVE_FORM}`, conectarClave);

  /* ---------- Instalar ---------- */
  let pedido = null; // el cartel de instalación de Chrome, guardado para mostrarlo cuando se toca el botón
  const instalada = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const esIOS = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  addEventListener('beforeinstallprompt', e => { if (!activo()) return; e.preventDefault(); pedido = e; if (leer('panel-instalar') > Date.now() + 30 * 864e5) anotar('panel-instalar', null); avisos(); }); // si Chrome vuelve a ofrecer, la desinstalaron
  addEventListener('appinstalled', () => { pedido = null; anotar('panel-instalar', Date.now() + 365 * 864e5); if (activo()) { avisos(); toast('Listo: el panel quedó instalado'); } });
  async function instalar() {
    if (pedido) { const p = pedido; pedido = null; p.prompt(); if ((await p.userChoice)?.outcome === 'accepted') anotar('panel-instalar', Date.now() + 365 * 864e5); return avisos(); }
    const pasos = esIOS()
      ? [[icon('share', 20), 'Tocá <b>Compartir</b>. Si no lo ves, está adentro del botón <b>···</b>, al lado de la dirección.'], [icon('square-plus', 20), 'Bajá y elegí <b>Agregar a inicio</b>.'], [icon('check', 20), 'Confirmá con <b>Agregar</b>.']]
      : [[icon('ellipsis-vertical', 20), 'Abrí el menú del navegador (los tres puntos).'], [icon('download', 20), 'Tocá <b>Instalar app</b> o <b>Agregar a la pantalla principal</b>.'], [icon('check', 20), 'Confirmá con <b>Instalar</b>.']];
    hoja(`<h2>Instalar el panel</h2><p class="m-nota">Queda con su ícono en el inicio y se abre a pantalla completa.</p><ol class="m-pasos">${pasos.map(([i, t]) => `<li><span class="badge">${i}</span><span>${t}</span></li>`).join('')}</ol>`);
  }

  // Avisos que aparecen sin redibujar la pantalla (así nada se corre justo cuando se va a tocar).
  function avisos() {
    const red = document.getElementById('m-red'), inst = document.getElementById('m-instalar'); if (!red || !inst) return;
    red.innerHTML = S.sinRed ? `<div class="m-red">${icon('wifi-off', 20)}<span>Sin conexión con el panel. Ves lo último guardado.</span><button type="button" class="btn sm" data-ir="recargar">Reintentar</button></div>` : '';
    // En todo celular: Chrome habilita su cartel recién después de un rato de uso (y otros navegadores nunca);
    // mientras tanto el botón muestra los pasos.
    const va = !instalada() && (pedido || tactil.matches || esIOS()) && Date.now() > (leer('panel-instalar') || 0);
    raiz.classList.toggle('con-instalar', !!va);
    if (!va) inst.innerHTML = '';
    else if (!inst.firstChild) inst.innerHTML = `<div class="m-instalar"><img src="iconos/icono-192.png" alt="" width="40" height="40"><span><b>Instalá el panel</b><small>Se abre como una app</small></span><button type="button" class="btn primary sm" data-ir="instalar">Instalar</button><button type="button" class="m-ico" data-ir="no-instalar" aria-label="Ahora no">${icon('x', 18)}</button></div>`;
  }

  /* ---------- Abrir herramientas y volver ---------- */
  let reloj, lanzada = false, ancla = null;
  function abriendo(a) { listo(); raiz.classList.add('m-abriendo'); a.classList.add('abre'); reloj = setTimeout(listo, 8000); }
  function listo() { clearTimeout(reloj); raiz.classList.remove('m-abriendo'); document.querySelectorAll('a.abre').forEach(x => x.classList.remove('abre')); }
  function ir(v) {
    if (v === 'panel') { if (!cerrarHasta(0)) scrollTo({ top: 0, behavior: quieto.matches ? 'auto' : 'smooth' }); }
    else if (v === 'buscar') buscar();
    else if (v === 'editar') { if (!S.edit) editar(); }
    else if (v === 'cuenta') cuenta();
    else if (v === 'instalar') instalar();
    else if (v === 'no-instalar') { anotar('panel-instalar', Date.now() + 14 * 864e5); avisos(); }
    else if (v === 'recargar') location.reload();
  }
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-ir]'); if (b) return ir(b.dataset.ir);
    const f = e.target.closest('li.m-fila'); if (f) ancla = { sel: `[data-g="${f.dataset.g}"] > [data-id="${f.dataset.id}"]`, y: f.getBoundingClientRect().top };
    const a = e.target.closest('a[data-abre]'); if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
    if (navigator.onLine === false) { e.preventDefault(); return toast('Sin conexión a internet'); }
    const id = +a.dataset.abre; anotar(claveRec(), [id, ...(leer(claveRec()) || []).filter(x => x !== id)].slice(0, 8));
    abriendo(a); lanzada = true;
    // Desde Buscar, la herramienta ocupa el paso de esa capa en el historial: atrás vuelve al panel y no al buscador.
    if (capas.length) { e.preventDefault(); location.replace(a.href); }
    // iPhone con la app instalada: la herramienta se abre encima y el panel sigue vivo abajo; se lo deja en el inicio.
    if (navigator.standalone && new URL(a.href).origin !== location.origin) setTimeout(volvio, 1200);
  });
  function volvio() {
    listo(); if (!activo() || !S.user) return;
    if (lanzada) { lanzada = false; cerrarHasta(0); render(); }
    if (Date.now() - S.hora > 6e4) load(true).catch(fallo);
  }
  addEventListener('pagehide', listo);
  addEventListener('pageshow', e => { if (e.persisted) { sincronizar(); volvio(); } });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) volvio(); });
  addEventListener('online', () => { if (activo() && S.user) load(true).catch(fallo); });
  medida.addEventListener('change', () => { if (S.loaded) { cerrarHasta(0); render(); } });

  /* ---------- Enganches con app.js ---------- */
  function dibujar() {
    $app.innerHTML = `<div class="m-app">${S.edit ? vistaEditar() : vistaInicio()}</div>${barra()}`;
    avisos();
    // En Personalizar, la fila tocada queda en el mismo lugar aunque arriba aparezca o desaparezca Favoritas.
    const f = ancla && $app.querySelector(ancla.sel); if (f) scrollBy(0, f.getBoundingClientRect().top - ancla.y);
    ancla = null;
  }
  // Al abrir se pinta enseguida lo último guardado y después se actualiza con el servidor.
  function arrancar() {
    if (!activo()) return false;
    aplicarTema(); sincronizar();
    if (esTelefono() && 'serviceWorker' in navigator) addEventListener('load', () => navigator.serviceWorker.register('sw.js').catch(() => {}));
    const d = leer('panel-estado'); if (!d?.user) return false;
    usar(d); render(); return true;
  }
  function alCargar(d) { S.hora = Date.now(); S.sinRed = false; if (activo()) { anotar('panel-estado', d.user ? d : null); avisos(); } }
  function sinUsuario() { if (activo()) { cerrarHasta(0); anotar('panel-estado', null); } }
  function fallo(e) {
    if (!activo()) return false;
    if (S.user) { S.sinRed = true; avisos(); return true; }
    $app.innerHTML = `<div class="center"><div class="card"><h1>No se pudo cargar</h1><p class="sub">${esc(e.message)}</p><button type="button" class="btn primary m-ancho" data-ir="recargar">Reintentar</button></div></div>`;
    return true;
  }
  const marca = () => `<div class="m-cab"><span class="isotipo" aria-hidden="true">C</span><div><b>Panel Cindy</b><p>Herramientas del equipo</p></div></div>`;

  return { activo, render: dibujar, arrancar, alCargar, sinUsuario, fallo, marca, hoja, cuenta, menuHerramienta, menuCategoria,
    cerrarHoja: () => activo() && capas.length > 0 && cerrarUna() };
})();
