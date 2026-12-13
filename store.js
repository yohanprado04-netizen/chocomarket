/* ChocoMarket · store.js — capa entre db.js (servidor) y app.js (pantallas).
 *
 * Al arrancar pide TODO al servidor en una sola petición (app.boot) y lo traduce a la misma forma
 * que ya usaba app.js (los arreglos U, L, C, R, RP, AV, ADS, RC, RQ, CUST, AL...). app.js los lee a
 * través de ST.get(clave): si la clave "pertenece al servidor", Store responde en lugar de localStorage.
 * Así la app no se reescribe: cada fase siguiente cambia las ESCRITURAS de a poco.
 *
 * Ids que ve app.js:
 *   · personas, chats, avisos, publicidad, reportes: TEXTO ("5"), porque las pantallas los meten entre
 *     comillas en los onclick y los comparan con ===. Al servidor se envían igual: PHP los convierte a número.
 *   · anuncios: NÚMERO (las pantallas hacen open_(12) sin comillas).
 *
 * localStorage queda solo para preferencias visuales (cm_dark, cm_theme, cm_inst, cm_opens, cm_nfq).
 * Las notificaciones las crea el servidor (Fase 8): app.js solo las lee con DB.notifications. */
(function (g) {
  'use strict';

  /* Claves que ya vienen del servidor. Lo que app.js escriba en ellas NO va a localStorage. */
  const OWNED = new Set(['cm_users', 'cm_listings', 'cm_favs', 'cm_chats', 'cm_rates', 'cm_reports', 'cm_avisos',
    'cm_ads', 'cm_rvc', 'cm_rq', 'cm_cats', 'cm_actlog', 'cm_stats', 'cm_sess']);

  const Store = { ready: false, data: {}, mun: null, barrios: null, skew: 0, raw: null, google: '', vapid: '' };
  g.Store = Store;

  Store.owns = k => Store.ready && OWNED.has(k);
  Store.get = k => Store.data[k];
  Store.meId = () => Store.data.cm_sess || null;

  const sid = v => (v === null || v === undefined || v === '') ? v : String(v);
  const arr = v => Array.isArray(v) ? v : [];

  /* ------------------------------------------------------------------ traducción servidor -> app.js */
  function mapUser(u) {
    const o = Object.assign({}, u, { id: sid(u.id) });
    if (!o.vf) delete o.vf;                 // app.js espera "sin verificación" = undefined
    if (!o.vfWhy) delete o.vfWhy;
    if (u.listings !== undefined) o.nl = u.listings;   // total real de anuncios (solo lo entrega el servidor al administrador)
    delete o.avPath; delete o.listings;
    return o;
  }

  function mapListing(l) {
    const o = Object.assign({}, l, { uid: sid(l.uid) });
    delete o.seller; delete o.rating; delete o.phPaths;
    return o;
  }

  function mapChat(c, me) {
    const meId = sid(me.id);
    const m = arr(c.m).map(x => { const o = { id: x.id, u: sid(x.u), t: x.t || '', ts: x.ts }; if (x.img) o.img = x.img; return o; });
    // app.js cuenta como no leído todo mensaje ajeno con índice >= seen[yo]
    let seen = m.length;
    if (c.unread > 0) { let k = c.unread, i = m.length; while (i > 0 && k > 0) { i--; if (m[i].u !== meId) k--; } seen = i; }
    return { id: sid(c.id), lid: c.lid || null, a: meId, an: me.name, b: sid(c.other.id), bn: c.other.name || 'Usuario', m, seen: { [meId]: seen } };
  }

  function mapAd(a) {
    const ph = arr(a.ph);
    return { id: sid(a.id), t: a.t, m: a.m || '', d: a.d || '', addr: a.addr || '', c: a.c || '', f: a.f, ph, img: ph[0] || '', on: !!a.on, v: a.v || 0, exp: a.exp || 0 };
  }

  function mapCats(cats) {
    const o = [];
    arr(cats).forEach(c => {
      const [id, n, ic, f] = c, flags = f || {};
      if (!flags.base) o.push({ id, n, ic, on: !!flags.active });
      else if (!flags.active) o.push({ id, n, ic, on: false, base: true });   // categoría base oculta por un administrador
    });
    return o;
  }

  /** Usuario del servidor -> forma de app.js (la usa app.js para refrescar S.me). */
  Store.user = mapUser;
  Store.listing = mapListing;
  /** Calificación del servidor -> forma de app.js (anónima: solo las mías llevan mi id en "from"). */
  Store.rating = (r, meId, to) => ({ id: 'r' + r.id, to: sid(r.to === undefined ? to : r.to), from: r.mine ? meId : 'anon', n: r.n, t: r.t || '', ts: r.ts });

  /** Convierte la respuesta de app.boot en los datos que app.js lee. Función pura (se prueba sin navegador). */
  Store.map = function (raw) {
    const me = raw.me ? mapUser(raw.me) : null;
    const meId = me ? me.id : null;
    const d = {};

    const users = new Map();
    arr(raw.users).forEach(u => users.set(sid(u.id), mapUser(u)));
    if (me) users.set(meId, Object.assign({}, users.get(meId) || {}, me));
    if (me && raw.blocks) {
      me.blk = arr(raw.blocks.iBlocked).map(sid);
      users.get(meId).blk = me.blk;
      arr(raw.blocks.blockedMe).forEach(id => { const u = users.get(sid(id)); if (u) u.blk = [meId]; });
    }
    const adm = raw.admin || null;
    if (adm) arr(adm.vf).forEach(v => {          // solicitudes de verificación pendientes (fotos con permiso de admin)
      const u = users.get(sid(v.user && v.user.id));
      if (u) { u.vf = 'pend'; u.vfDoc = v.vfDoc; u.vfSelfie = v.vfSelfie; u.vfTs = v.vfTs; u.vfReq = v.id; }
    });

    d.cm_users = [...users.values()];
    d.cm_listings = arr(raw.listings).map(mapListing);
    d.cm_favs = arr(raw.favs);
    d.cm_chats = me ? arr(raw.chats).map(c => mapChat(c, me)) : [];
    // calificaciones anónimas: solo las mías llevan mi id en "from"; el resto no se sabe de quién son
    d.cm_rates = arr(raw.ratings).map(r => Store.rating(r, meId));
    d.cm_avisos = arr(raw.notices).map(a => ({ id: sid(a.id), t: a.t, m: a.m, ts: a.ts, exp: a.exp || 0 }));
    d.cm_ads = arr(raw.ads).map(mapAd);
    d.cm_cats = mapCats(raw.cats);
    d.cm_sess = meId;

    // administración
    d.cm_reports = adm ? arr(adm.reports).map(r => ({
      id: sid(r.id), type: r.type, target: r.type === 'ad' ? (r.target_listing_id ? +r.target_listing_id : null) : sid(r.target_user_id),
      owner: sid(r.owner_id) || '', by: sid(r.reporter_id) || '', reason: r.reason, detail: r.detail, ts: r.ts, s: r.status === 'done' ? 'done' : 'open'
    })) : [];
    d.cm_actlog = adm ? arr(adm.activity).map(a => ({ id: 'a' + a.id, ts: a.ts, by: sid(a.by), bn: a.bn || '', k: a.k, t: a.t })) : [];
    d.cm_stats = adm && adm.metrics ? adm.metrics : {};

    // reseñas de la app: el usuario recibe las que no ha visto; el administrador ve campañas y respuestas anónimas
    const rc = [], rq = [];
    if (adm) {
      arr(adm.reviews).forEach(c => {
        const cid = sid(c.id), done = arr(c.answers);
        rc.push({ id: cid, t: c.t, sec: c.sec, dts: c.dts, on: !!c.on });
        done.forEach((a, i) => rq.push({ id: 'q' + cid + '-' + i, to: 'anon', cid, dts: a.dts, s: 'done', n: a.n, t: a.t || '' }));
        for (let i = done.length; i < (c.shown || 0); i++) rq.push({ id: 'q' + cid + '-s' + i, to: 'anon', cid, dts: c.dts, s: 'skip' });
      });
    } else {
      arr(raw.reviews).forEach(c => rc.push({ id: sid(c.id), t: c.t, sec: c.sec, dts: c.dts, on: true }));
    }
    d.cm_rvc = rc; d.cm_rq = rq;
    return d;
  };

  /* ------------------------------------------------------------------ arranque */
  /** Pide todo al servidor. Lanza el error de DB.call (sin conexión, servidor caído...) si algo falla. */
  Store.boot = async function () {
    if (!g.DB || !DB.call) throw new Error('No se cargó db.js');
    const raw = await DB.call('app.boot');
    Store.raw = raw;
    Store.skew = (raw.now || Date.now()) - Date.now();
    Store.data = Store.map(raw);
    Store.mun = arr(raw.mun);
    Store.barrios = arr(raw.barrios);
    Store.google = raw.google || '';      // ID de cliente de Google (público); '' = botón de Google oculto
    Store.vapid = raw.vapid || '';        // llave pública del push (la crea generar_vapid.php); '' = push apagado
    Store.ready = true;
    Store.purge();
    return Store.data;
  };

  /** Borra del navegador lo que antes guardaba el prototipo: cuentas con contraseña en claro, sesión y verificaciones de demostración. */
  Store.purge = function () {
    try { ['cm_users', 'cm_sess', 'cm_vfs', 'cm_vfdemo', 'cm_nf'].forEach(k => localStorage.removeItem(k)); } catch (e) { /* sin acceso a localStorage */ }
  };

  /** Mensaje claro según el tipo de fallo. */
  Store.explain = function (e) {
    if (e && e.code === 'network') return { t: 'Sin conexión', m: 'No pudimos conectar con ChocoMarket. Revisa tu internet e inténtalo de nuevo.' };
    if (e && e.status >= 500) return { t: 'El servidor no está disponible', m: 'Estamos teniendo un problema. Inténtalo de nuevo en unos minutos.' };
    return { t: 'No pudimos cargar ChocoMarket', m: (e && e.message) || 'Inténtalo de nuevo.' };
  };

  function bootScreen(html) {
    let b = document.getElementById('boot');
    if (!b) { b = document.createElement('div'); b.id = 'boot'; document.body.appendChild(b); }
    b.innerHTML = html;
    return b;
  }
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

  /** index.html llama a Store.start(): carga datos y SOLO entonces carga app.js.
   *  Si el servidor no responde, muestra un aviso con "Reintentar" (nunca una pantalla vacía). */
  Store.start = async function () {
    bootScreen('<div class="bt-in"><span class="bt-mk">C</span><p>Cargando ChocoMarket…</p></div>');
    try {
      await Store.boot();
    } catch (e) {
      const x = Store.explain(e);
      const b = bootScreen('<div class="bt-in"><span class="bt-mk">C</span><h1>' + esc(x.t) + '</h1><p>' + esc(x.m) + '</p><button type="button" id="bt-retry">Reintentar</button></div>');
      b.querySelector('#bt-retry').onclick = Store.start;
      console.warn('[ChocoMarket] no se pudo cargar:', e);
      return false;
    }
    let loaded = true;
    await new Promise((ok, no) => {
      const s = document.createElement('script');
      s.src = 'app.js?v=5'; s.onload = ok; s.onerror = () => no(new Error('No se pudo cargar app.js'));
      document.body.appendChild(s);
    }).catch(e => {
      loaded = false;
      const b = bootScreen('<div class="bt-in"><span class="bt-mk">C</span><h1>No pudimos abrir la app</h1><p>Revisa tu conexión e inténtalo de nuevo.</p><button type="button" id="bt-retry">Reintentar</button></div>');
      b.querySelector('#bt-retry').onclick = () => location.reload();
      console.warn('[ChocoMarket]', e);
    });
    if (!loaded) return false;
    const b = document.getElementById('boot'); if (b) b.remove();
    return true;
  };

  if (typeof module !== 'undefined' && module.exports) module.exports = Store;   // pruebas en Node
})(typeof window !== 'undefined' ? window : globalThis);