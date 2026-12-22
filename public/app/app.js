// Bookable web app: plain JavaScript over the JSON API, no build step.
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const TOKEN = 'bookable.token';
const LABEL = 'bookable.label';
const state = { kind: '', capacity: 1, spaces: [], space: null, date: '', me: localStorage.getItem(LABEL) || '' };

class ApiError extends Error {
  constructor(status, body) {
    super(body?.title || `Request failed (${status})`);
    this.status = status;
    this.body = body;
  }
}

async function api(path, { method = 'GET', body } = {}) {
  const res = await fetch(path, {
    method,
    headers: { authorization: `Bearer ${localStorage.getItem(TOKEN) || ''}`, ...(body ? { 'content-type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new ApiError(res.status, data);
  return data;
}

/** Every reason the server gave: rule violations or field errors. */
function reasons(e) {
  if (!(e instanceof ApiError)) return [String(e.message || e)];
  const rules = (e.body?.violations || []).map((v) => v.message);
  const fields = Object.entries(e.body?.fields || {}).map(([k, v]) => `${k}: ${v}`);
  return [e.message, ...rules, ...fields];
}

// ---- time helpers (everything in the space's own time zone) ----
const dayIn = (zone, d = new Date()) => new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
const shift = (day, n) => {
  const d = new Date(`${day}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
};
const offsetOf = (zone, day) => {
  const name = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'longOffset' }).formatToParts(new Date(`${day}T12:00:00Z`)).find((p) => p.type === 'timeZoneName').value;
  return name === 'GMT' ? '+00:00' : name.replace('GMT', '');
};
const hm = (iso) => iso.slice(11, 16);
const minutes = (t) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3, 5));
const fromMinutes = (m) => `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
const prettyDay = (day) => new Date(`${day}T12:00:00Z`).toLocaleDateString([], { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });

// ---- sign-in ----
async function showSignIn() {
  $('app').hidden = true;
  $('signin').hidden = false;
  const config = await fetch('/config.json').then((r) => r.json()).catch(() => ({ demo: [] }));
  $('demo-banner').hidden = !config.demo.length;
  $('or').hidden = !config.demo.length;
  $('demo-buttons').innerHTML = config.demo
    .map((d, i) => `<button type="button" class="${i === 0 ? 'primary' : ''}" data-i="${i}">Sign in as ${esc(d.label)}</button>`)
    .join('');
  $('demo-buttons').querySelectorAll('button').forEach((b) =>
    b.addEventListener('click', () => signIn(config.demo[b.dataset.i].token, config.demo[b.dataset.i].label)),
  );
}

async function signIn(token, label) {
  localStorage.setItem(TOKEN, token.trim());
  try {
    await api('/api/bookings/mine');
    localStorage.setItem(LABEL, label);
    state.me = label;
    start();
  } catch {
    localStorage.removeItem(TOKEN);
    $('signin-error').textContent = 'That API token was not accepted.';
  }
}

$('signin-form').addEventListener('submit', (e) => {
  e.preventDefault();
  signIn($('token').value, 'API token');
});
$('signout').addEventListener('click', () => {
  localStorage.removeItem(TOKEN);
  localStorage.removeItem(LABEL);
  showSignIn();
});

// ---- spaces ----
async function loadSpaces() {
  const q = new URLSearchParams({ capacity: String(state.capacity) });
  if (state.kind) q.set('kind', state.kind);
  state.spaces = await api(`/api/spaces?${q}`);
  if (!state.space || !state.spaces.some((s) => s.id === state.space.id)) state.space = state.spaces[0] || null;
  renderSpaces();
  if (state.space) {
    state.date ||= dayIn(state.space.time_zone);
    await loadDay();
  }
}

function renderSpaces() {
  $('spaces').innerHTML =
    state.spaces
      .map(
        (s) => `<li><button type="button" data-id="${s.id}" class="${state.space?.id === s.id ? 'on' : ''}">
          <strong>${esc(s.name)}</strong><span class="tag">${s.kind === 'room' ? `Room for ${s.capacity}` : 'Desk'} · ${esc(s.location)}</span></button></li>`,
      )
      .join('') || '<li class="muted">No space fits that many people.</li>';
  $('spaces').querySelectorAll('button').forEach((b) =>
    b.addEventListener('click', () => {
      state.space = state.spaces.find((s) => s.id === Number(b.dataset.id));
      renderSpaces();
      loadDay();
    }),
  );
}

document.querySelectorAll('.seg button').forEach((b) =>
  b.addEventListener('click', () => {
    document.querySelectorAll('.seg button').forEach((x) => x.classList.toggle('on', x === b));
    state.kind = b.dataset.kind;
    loadSpaces().catch(showError);
  }),
);
$('capacity').addEventListener('change', () => {
  state.capacity = Math.max(1, Number($('capacity').value) || 1);
  loadSpaces().catch(showError);
});

// ---- the day ----
const PX_PER_MIN = 40 / 60;
let freeWindows = [];

async function loadDay() {
  const s = state.space;
  $('error').hidden = true;
  $('space-name').textContent = s.name;
  $('space-meta').textContent = `${s.kind === 'room' ? `Room for ${s.capacity}` : 'Desk'} · ${s.location} · open ${s.opens_at} to ${s.closes_at} (${s.time_zone.replace('_', ' ')} time)`;
  $('date').value = state.date;
  $('day-title').textContent = prettyDay(state.date) + (state.date === dayIn(s.time_zone) ? ' (today)' : '');
  const [avail, bookings] = await Promise.all([
    api(`/api/spaces/${s.id}/availability?date=${state.date}`),
    api(`/api/spaces/${s.id}/bookings?date=${state.date}`),
  ]);
  freeWindows = avail.free;
  renderTimeline(bookings);
}

function renderTimeline(bookings) {
  const s = state.space;
  const open = minutes(s.opens_at);
  const close = minutes(s.closes_at);
  const top = (t) => (minutes(t) - open) * PX_PER_MIN;
  const tl = $('timeline');
  tl.style.height = `${(close - open) * PX_PER_MIN + 10}px`;
  let html = '';
  for (let m = open; m <= close; m += 60) html += `<div class="hour" style="top:${(m - open) * PX_PER_MIN}px">${fromMinutes(m)}</div>`;
  freeWindows.forEach((w, i) => {
    const h = top(hm(w.ends_at)) - top(hm(w.starts_at));
    html += `<div class="slot free" data-i="${i}" style="top:${top(hm(w.starts_at))}px;height:${h - 2}px" role="button" tabindex="0">Free ${hm(w.starts_at)} to ${hm(w.ends_at)}${h > 40 ? '<br>Click to book' : ''}</div>`;
  });
  bookings.forEach((b) => {
    const mine = Boolean(b.owner);
    const h = top(hm(b.ends_at)) - top(hm(b.starts_at));
    html += `<div class="slot busy ${mine ? 'mine' : ''}" style="top:${top(hm(b.starts_at))}px;height:${h - 2}px">
      <b>${hm(b.starts_at)} to ${hm(b.ends_at)} ${mine ? `· ${esc(b.title)}` : '· Booked'}</b>${mine && h > 40 ? `<span>${esc(b.owner)}, ${b.attendees} ${b.attendees === 1 ? 'person' : 'people'}</span>` : ''}</div>`;
  });
  if (!freeWindows.length && !bookings.length) html += '<div class="slot busy" style="top:10px;height:40px">Closed or fully in the past</div>';
  tl.innerHTML = html;
  tl.querySelectorAll('.slot.free').forEach((el) => {
    const open = () => openBooking(freeWindows[Number(el.dataset.i)]);
    el.addEventListener('click', open);
    el.addEventListener('keydown', (e) => e.key === 'Enter' && open());
  });
}

$('prev').addEventListener('click', () => { state.date = shift(state.date, -1); loadDay().catch(showError); });
$('next').addEventListener('click', () => { state.date = shift(state.date, 1); loadDay().catch(showError); });
$('today').addEventListener('click', () => { state.date = dayIn(state.space.time_zone); loadDay().catch(showError); });
$('date').addEventListener('change', () => { state.date = $('date').value; loadDay().catch(showError); });

function showError(e) {
  $('error').textContent = reasons(e).join(' ');
  $('error').hidden = false;
}

// ---- booking ----
function openBooking(win) {
  const from = minutes(hm(win.starts_at));
  const to = minutes(hm(win.ends_at));
  const opts = (lo, hi, sel) => {
    let o = '';
    for (let m = lo; m <= hi; m += 15) o += `<option value="${fromMinutes(m)}" ${m === sel ? 'selected' : ''}>${fromMinutes(m)}</option>`;
    return o;
  };
  $('book-title').textContent = `Book ${state.space.name}, ${prettyDay(state.date)}`;
  $('b-start').innerHTML = opts(from, to - 15, from);
  $('b-end').innerHTML = opts(from + 15, to, Math.min(to, from + 60));
  $('b-people').max = String(state.space.capacity);
  $('b-errors').innerHTML = '';
  $('book-dialog').showModal();
  $('b-title').focus();
}

$('b-cancel').addEventListener('click', () => $('book-dialog').close());
$('book-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const off = offsetOf(state.space.time_zone, state.date);
  try {
    await api('/api/bookings', {
      method: 'POST',
      body: {
        spaceId: state.space.id,
        startsAt: `${state.date}T${$('b-start').value}:00${off}`,
        endsAt: `${state.date}T${$('b-end').value}:00${off}`,
        title: $('b-title').value,
        attendees: Number($('b-people').value) || 1,
      },
    });
    $('book-dialog').close();
    $('b-title').value = '';
    await Promise.all([loadDay(), loadMine()]);
  } catch (err) {
    $('b-errors').innerHTML = reasons(err).map((r) => `<li>${esc(r)}</li>`).join('');
  }
});

// ---- my bookings ----
async function loadMine() {
  const mine = await api('/api/bookings/mine');
  $('mine').innerHTML =
    mine
      .map((b) => `<li><span><strong>${esc(b.space.name)}</strong> · ${esc(b.title)}<br><span class="muted">${b.starts_at.slice(5, 10).replace('-', '/')} ${hm(b.starts_at)} to ${hm(b.ends_at)}</span></span>
        <button type="button" data-id="${b.id}">Cancel</button></li>`)
      .join('') || '<li class="muted">Nothing booked yet.</li>';
  $('mine').querySelectorAll('button').forEach((btn) =>
    btn.addEventListener('click', async () => {
      try {
        await api(`/api/bookings/${btn.dataset.id}`, { method: 'DELETE' });
        await Promise.all([loadMine(), state.space ? loadDay() : null]);
      } catch (err) {
        showError(err);
      }
    }),
  );
}

// ---- admin: add a space ----
$('add-space').addEventListener('click', () => {
  $('s-errors').innerHTML = '';
  $('space-dialog').showModal();
});
$('s-cancel').addEventListener('click', () => $('space-dialog').close());
$('space-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    const s = await api('/api/spaces', {
      method: 'POST',
      body: {
        name: $('s-name').value, kind: $('s-kind').value, capacity: Number($('s-cap').value), location: $('s-where').value,
        timeZone: $('s-zone').value, opensAt: $('s-open').value, closesAt: $('s-close').value, openDays: [1, 2, 3, 4, 5, 6, 7],
      },
    });
    $('space-dialog').close();
    state.space = s;
    await loadSpaces();
  } catch (err) {
    $('s-errors').innerHTML = (err.status === 403 ? ['Only admins can add spaces. Sign in as the office manager.'] : reasons(err)).map((r) => `<li>${esc(r)}</li>`).join('');
  }
});

// ---- start ----
async function start() {
  $('signin').hidden = true;
  $('app').hidden = false;
  $('who').textContent = state.me;
  const config = await fetch('/config.json').then((r) => r.json()).catch(() => ({ demo: [] }));
  $('demo-banner').hidden = !config.demo.length;
  try {
    await Promise.all([loadSpaces(), loadMine()]);
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) return showSignIn();
    showError(e);
  }
}

if (localStorage.getItem(TOKEN)) start();
else showSignIn();
