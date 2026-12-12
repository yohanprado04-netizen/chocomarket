/* ChocoMarket · db.js  (versión PHP)
 * Cliente de la API api.php. Expone window.DB.
 * Los datos llegan con la MISMA forma que usa app.js:
 *   anuncio  -> { id, t, c, p, loc, mun, d, o, uid, ph[], s, paused, sold, vw, ch, fv, ts, seller, rating }
 *   usuario  -> { id, name, uname, bio, av, mun, barrio, role, blocked, vf, vfWhy, showTel, tel, mail, ts }
 *   mensaje  -> { id, u, t, img, ts }
 * Sesión: cookie HttpOnly del servidor (el navegador nunca ve la contraseña ni un token).
 * Tiempo real: se simula con consultas cada pocos segundos (DB.chat.subscribe / DB.notifications.subscribe). */
(function (global) {
  'use strict';

  const API = 'api.php';
  const DB = { enabled: false, api: API };
  global.DB = DB;

  /* ------------------------------------------------------------------ red */
  function fail(msg, status, code) { const e = new Error(msg || 'Error de conexión'); e.status = status; e.code = code; return e; }

  async function call(action, data) {
    let res;
    try {
      res = await fetch(API + '?a=' + encodeURIComponent(action), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CM': '1' },
        body: JSON.stringify(data || {})
      });
    } catch (e) { throw fail('Sin conexión. Revisa tu internet', 0, 'network'); }
    let j = null;
    try { j = await res.json(); } catch (e) { /* respuesta que no es JSON */ }
    if (!j) throw fail('El servidor no respondió bien (' + res.status + ')', res.status);
    if (!j.ok) throw fail(j.error, res.status);
    return j.data;
  }
  DB.call = call;

  /** Convierte File/Blob a dataURL; los strings (dataURL o URL ya subida) pasan igual. */
  function toDataUrl(f) {
    if (typeof f === 'string') return Promise.resolve(f);
    return new Promise((ok, no) => { const r = new FileReader(); r.onload = () => ok(r.result); r.onerror = () => no(fail('No se pudo leer la imagen')); r.readAsDataURL(f); });
  }
  const photos = list => Promise.all((list || []).slice(0, 12).map(toDataUrl));   // tope de seguridad; el servidor limita por categoría (4, o 12 en Servicios)
  DB.files = { toDataUrl };

  /** Conexión: GET api.php?a=ping. Activa DB.enabled si el servidor responde. */
  DB.ping = async function () {
    const t0 = Date.now();
    try {
      const r = await fetch(API + '?a=ping', { credentials: 'same-origin' });
      const j = await r.json();
      if (!j.ok) return { ok: false, ms: Date.now() - t0, error: j.error };
      return { ok: true, ms: Date.now() - t0, categories: j.data.categories, municipalities: j.data.municipalities };
    } catch (e) { return { ok: false, ms: Date.now() - t0, error: 'No se pudo llegar a ' + API }; }
  };
  DB.ready = DB.ping().then(p => { DB.enabled = p.ok; if (!p.ok) console.warn('[ChocoMarket] API no disponible:', p.error); else console.info('[ChocoMarket] Conectado al servidor PHP (' + p.ms + ' ms)'); return p; });

  /* ------------------------------------------------------------------ autenticación */
  const authListeners = [];
  const emit = u => authListeners.forEach(f => { try { f(u ? 'SIGNED_IN' : 'SIGNED_OUT', u); } catch (e) { /* */ } });

  DB.auth = {
    /** Usuario actual (con correo y teléfono) o null. */
    user: () => call('auth.me'),
    async signUp(o) {
      const u = await call('auth.signUp', { email: o.email, password: o.password, name: o.name, uname: o.uname, tel: o.tel, mun: o.mun, terms: !!o.terms });
      emit(u); return { user: u, needsConfirmation: false };
    },
    async signIn(email, password) { const u = await call('auth.signIn', { email, password }); emit(u); return u; },
    /** credential = id_token que entrega Google Identity Services (requiere GOOGLE_CLIENT_ID en config.php). */
    async signInWithGoogle(credential) { const u = await call('auth.google', { credential }); emit(u); return u; },
    async signOut() { await call('auth.signOut'); emit(null); },
    /** cb(evento, usuario|null) cuando entra o sale. Devuelve una función para cancelar. */
    onChange(cb) { authListeners.push(cb); return () => { const i = authListeners.indexOf(cb); if (i >= 0) authListeners.splice(i, 1); }; },
    /** q = correo o usuario. Envía un código de 6 dígitos al correo. */
    sendRecoveryCode: q => call('auth.sendRecoveryCode', { q }),
    resetPasswordWithCode: (q, code, password) => call('auth.resetPassword', { q, code, password }),
    changePassword: (current, next) => call('auth.changePassword', { current, next }),
    changeEmail: (email, password) => call('auth.changeEmail', { email, password }),
    async deleteAccount(password) { await call('auth.deleteAccount', { password }); emit(null); }
  };

  /* ------------------------------------------------------------------ catálogos */
  DB.catalog = {
    categories: all => call('catalog.categories', { all: !!all }),            // [[id, nombre, ícono, {active, base}], ...]
    addCategory: (name, icon) => call('catalog.addCategory', { name, icon }),
    setCategoryActive: (id, active) => call('catalog.setCategoryActive', { id, active: !!active }),
    removeCategory: id => call('catalog.removeCategory', { id }),
    municipalities: () => call('catalog.municipalities'),                      // [[nombre, lat, lng], ...]
    barrios: () => call('catalog.barrios')
  };

  /* ------------------------------------------------------------------ perfiles */
  DB.profiles = {
    get: id => call('profiles.get', { id }),
    me: () => call('profiles.me'),
    /** patch con las llaves de app.js: name, uname, bio, mun, barrio, showTel, tel */
    update: patch => call('profiles.update', patch),
    usernameAvailable: uname => call('auth.usernameAvailable', { uname }),
    async setAvatar(file) { return call('profiles.setAvatar', { file: await toDataUrl(file) }); },
    removeAvatar: () => call('profiles.removeAvatar'),
    async completeOnboarding(o) { return call('profiles.completeOnboarding', { name: o.name, uname: o.uname, avatar: o.avatar ? await toDataUrl(o.avatar) : null }); },
    blockedIds: () => call('profiles.blockedIds'),
    block: id => call('profiles.block', { id }),
    unblock: id => call('profiles.unblock', { id })
  };

  /* ------------------------------------------------------------------ anuncios */
  DB.listings = {
    /** o = { q, cat, mun, min, max, barrio, foto, ord:'rec'|'menor'|'mayor', limit, offset } */
    search: o => call('listings.search', o || {}),
    get: id => call('listings.get', { id }),
    mine: () => call('listings.mine'),
    bySeller: id => call('listings.bySeller', { id }),
    /** o = { c, t, p, loc, d, mun, ph:[dataURL|File] } — las fotos viajan una sola vez y el servidor las limpia y reduce. */
    async create(o) { return call('listings.create', Object.assign({}, o, { ph: await photos(o.ph) })); },
    /** ph puede mezclar URLs ya subidas (se conservan) con fotos nuevas. */
    async update(id, o) { return call('listings.update', Object.assign({}, o, { id, ph: await photos(o.ph) })); },
    setPaused: (id, paused) => call('listings.setPaused', { id, paused: !!paused }),
    setSold: (id, sold) => call('listings.setSold', { id, sold: !!sold }),
    remove: id => call('listings.remove', { id }),
    bumpView: id => call('listings.bumpView', { id }).catch(() => {}),
    /* administración */
    pending: () => call('listings.pending'),
    counts: () => call('listings.counts'),
    decide: (id, status) => call('listings.decide', { id, status })      // 'ok' | 'rej'; avisa al dueño solo
  };

  DB.favorites = {
    ids: () => call('favorites.ids'),
    add: id => call('favorites.add', { id }),
    remove: id => call('favorites.remove', { id }),
    list: () => call('favorites.list')
  };

  /* ------------------------------------------------------------------ chat */
  const POLL_MS = 4000;
  /** Consulta periódica que se pausa con la pestaña oculta. Devuelve una función para cancelar. */
  function poller(fn, ms) {
    let stop = false, busy = false;
    const tick = async () => { if (stop || busy || document.hidden) return; busy = true; try { await fn(); } catch (e) { /* reintenta en el próximo ciclo */ } busy = false; };
    const t = setInterval(tick, ms || POLL_MS);
    const vis = () => { if (!document.hidden) tick(); };
    document.addEventListener('visibilitychange', vis);
    return () => { stop = true; clearInterval(t); document.removeEventListener('visibilitychange', vis); };
  }

  DB.chat = {
    /** Abre (o crea) el hilo con otra persona, opcionalmente sobre un anuncio. Devuelve el id del hilo. */
    open: (other, listing) => call('chat.open', { other, listing: listing || null }),
    /** Hilos con el otro usuario, último mensaje y no leídos. */
    list: () => call('chat.list'),
    messages: (id, o) => call('chat.messages', { id, limit: o && o.limit, beforeId: o && o.beforeId }),
    send: (id, text) => call('chat.send', { id, text }),
    async sendImage(id, file) { return call('chat.sendImage', { id, file: await toDataUrl(file) }); },
    markRead: id => call('chat.markRead', { id }),
    /** cb(mensaje) por cada mensaje nuevo (con conversation_id). Devuelve cancelar(). */
    subscribe(cb) {
      let last = null;
      return poller(async () => {
        const r = await call('chat.poll', last === null ? {} : { since: last });
        last = r.last;
        (r.items || []).forEach(cb);
      });
    }
  };

  /* ------------------------------------------------------------------ calificaciones */
  DB.ratings = {
    /** Anónimas: nunca traen quién las dio. mine = true si es la mía. */
    forUser: id => call('ratings.forUser', { id }),
    stats: id => call('ratings.stats', { id }),                            // { n, a }
    canRate: id => call('ratings.canRate', { id }),                        // solo quien le escribió por chat
    rate: (to, stars, comment) => call('ratings.rate', { to, stars, comment }),
    remove: id => call('ratings.remove', { id })
  };

  DB.reports = {
    /** type: 'ad' | 'user' | 'app'; target: id del anuncio o del usuario (omitir para 'app') */
    create: (type, target, reason, detail) => call('reports.create', { type, target, reason, detail }),
    list: () => call('reports.list'),
    setDone: (id, done) => call('reports.setDone', { id, done: !!done }),
    openCount: () => call('reports.openCount')
  };

  /* ------------------------------------------------------------------ avisos y publicidad */
  DB.content = {
    announcements: () => call('content.announcements'),
    announcementsAll: () => call('content.announcementsAll'),
    addAnnouncement: (t, m, days) => call('content.addAnnouncement', { t, m, days: days || 0 }),
    removeAnnouncement: id => call('content.removeAnnouncement', { id }),
    renew: (table, id, days) => call('content.renew', { table, id, days }),    // table: 'ad' | 'aviso'
    ads: all => call('content.ads', { all: !!all }),
    bumpAd: id => call('content.bumpAd', { id }).catch(() => {}),
    /** o = { t, m, d, addr, c, ph:[dataURL|File], days } */
    async addAd(o) { return call('content.addAd', Object.assign({}, o, { ph: await photos(o.ph) })); },
    setAdActive: (id, on) => call('content.setAdActive', { id, on: !!on }),
    removeAd: id => call('content.removeAd', { id })
  };

  /* ------------------------------------------------------------------ reseñas de la app */
  DB.reviews = {
    nextPending: () => call('reviews.nextPending'),                         // { id, t, sec, others } | null
    markShown: (id, status) => call('reviews.markShown', { id, status: status || 'skip' }),
    answer: (id, stars, comment) => call('reviews.answer', { id, stars, comment }),
    add: (question, seconds) => call('reviews.add', { question, seconds }),
    setActive: (id, on) => call('reviews.setActive', { id, on: !!on }),
    remove: id => call('reviews.remove', { id }),
    results: () => call('reviews.results')                                  // respuestas anónimas
  };

  /* ------------------------------------------------------------------ notificaciones */
  DB.notifications = {
    pending: () => call('notifications.pending'),
    markDelivered: ids => (ids && ids.length ? call('notifications.markDelivered', { ids }) : Promise.resolve(true)),
    /** cb(notificación) por cada nueva. Devuelve cancelar(). */
    subscribe(cb) {
      const seen = new Set();
      return poller(async () => {
        const list = await call('notifications.pending');
        const fresh = list.filter(n => !seen.has(n.id));
        fresh.forEach(n => seen.add(n.id));
        fresh.forEach(cb);
      }, 6000);
    },
    /** Guarda la suscripción push del navegador (PushSubscription.toJSON()). */
    savePush: sub => call('notifications.savePush', { sub }),
    /** Al cerrar sesión: este dispositivo deja de recibir avisos de la cuenta. */
    removePush: endpoint => call('notifications.removePush', { endpoint })
  };

  /* ------------------------------------------------------------------ verificación de vendedores */
  DB.verification = {
    /** El usuario envía cédula y selfie. Se guardan en una carpeta PRIVADA y se borran al revisar. */
    async request(doc, selfie) { return call('verification.request', { doc: await toDataUrl(doc), selfie: await toDataUrl(selfie) }); },
    pending: () => call('verification.pending'),                           // admin: [{ id, user, vfDoc, vfSelfie, vfTs }]
    review: (id, ok, reason) => call('verification.review', { id, ok: !!ok, reason: reason || '' }),
    setVerified: (id, ok) => call('verification.setVerified', { id, ok: !!ok }),
    pendingCount: () => call('verification.pendingCount')
  };

  /* ------------------------------------------------------------------ administración */
  DB.admin = {
    users: () => call('admin.users'),
    setBlocked: (id, blocked) => call('admin.setBlocked', { id, blocked: !!blocked }),
    /** Un admin nuevo primero se registra normal; luego se promueve aquí. */
    promote: id => call('admin.promote', { id }),
    /** Crea la cuenta ya como administrador (clave de 8 o más caracteres). Devuelve el usuario creado. */
    createAdmin: (name, email, password) => call('admin.createAdmin', { name, email, password }),
    /** Pone en cero los contadores de métricas. */
    resetMetrics: () => call('admin.resetMetrics'),
    activity: limit => call('admin.activity', { limit: limit || 50 }),
    metrics: () => call('admin.metrics')
  };

  /** Cuenta una métrica global (v, g, a, c, f, w, p, r, ao, co). Nunca lanza error. */
  DB.track = k => { call('track.hit', { k }).catch(() => {}); };
})(window);