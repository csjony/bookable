// Bookable web app: plain JavaScript over the JSON API, no build step.
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => [...root.querySelectorAll(sel)];
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const TOKEN = 'bookable.token';
const ZONE = 'Europe/Berlin';
const state = { me: null, config: null, date: null, floor: 2, find: { people: 4, amenities: [] }, rooms: { size: 0, need: [] } };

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
    headers: { authorization: `Bearer ${localStorage.getItem(TOKEN) || ''}`, accept: 'application/json', ...(body ? { 'content-type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  if (res.status === 204) return null;
  const data = await res.json().catch(() => null);
  if (res.status === 401) signOut();
  if (!res.ok) throw new ApiError(res.status, data);
  return data;
}

/** Every reason the server gave, as plain sentences. */
function reasons(e) {
  if (!(e instanceof ApiError)) return [String(e.message || e)];
  return [...(e.body?.violations || []).map((v) => v.message), ...Object.entries(e.body?.fields || {}).map(([k, v]) => `${k.replace('_', ' ')}: ${v}`)];
}

// ---- time: everything is shown in the office's own time zone ----
const fmt = (opts, d = new Date()) => new Intl.DateTimeFormat('en-GB', { timeZone: ZONE, ...opts }).format(d);
const todayStr = () => new Intl.DateTimeFormat('en-CA', { timeZone: ZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const nowHM = () => fmt({ hour: '2-digit', minute: '2-digit', hour12: false });
const addDays = (day, n) => {
  const d = new Date(`${day}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
};
const weekday = (day) => new Date(`${day}T12:00:00Z`).getUTCDay(); // 0 Sunday
/** Why the office is closed that day, or an empty string. */
const closedOn = (day) => (weekday(day) === 0 || weekday(day) === 6 ? 'at weekends' : state.me?.holidays?.[day] ? `on ${prettyDay(day, { day: 'numeric', month: 'long' })}: ${state.me.holidays[day]}` : '');
const workday = (day, dir = 1) => {
  let d = day;
  while (closedOn(d)) d = addDays(d, dir);
  return d;
};
const offsetOf = (day) => {
  const name = new Intl.DateTimeFormat('en-US', { timeZone: ZONE, timeZoneName: 'longOffset' }).formatToParts(new Date(`${day}T12:00:00Z`)).find((p) => p.type === 'timeZoneName').value;
  return name === 'GMT' ? '+00:00' : name.replace('GMT', '');
};
const iso = (day, hm) => `${day}T${hm}:00${offsetOf(day)}`;
const hm = (s) => s.slice(11, 16);
const dayOf = (s) => s.slice(0, 10);
const mins = (t) => Number(t.slice(0, 2)) * 60 + Number(t.slice(3, 5));
const toHM = (m) => `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
const roundUp15 = (t) => toHM(Math.ceil(mins(t) / 15) * 15);
const prettyDay = (day, opts = { weekday: 'long', day: 'numeric', month: 'long' }) => new Date(`${day}T12:00:00Z`).toLocaleDateString('en-GB', { ...opts, timeZone: 'UTC' });
const relDay = (day) => (day === todayStr() ? 'Today' : day === addDays(todayStr(), 1) ? 'Tomorrow' : prettyDay(day, { weekday: 'short', day: 'numeric', month: 'short' }));
const length = (a, b) => {
  const m = mins(hm(b)) - mins(hm(a));
  return m >= 60 ? `${Math.floor(m / 60)}h${m % 60 ? ` ${m % 60}m` : ''}` : `${m} min`;
};
const msUntil = (s) => new Date(s).getTime() - Date.now();
const inWords = (ms) => {
  const m = Math.round(Math.abs(ms) / 60000);
  if (m < 1) return 'now';
  if (m < 60) return `${m} min`;
  const h = Math.floor(m / 60);
  return `${h}h${m % 60 ? ` ${m % 60}m` : ''}`;
};
const initials = (name) => name.split(/\s+/).map((p) => p[0]).slice(0, 2).join('').toUpperCase();
const teamClass = (team) => `t-${(team || '').split(' ')[0]}`;
const AMENITY = { screen: 'Screen', video: 'Video', whiteboard: 'Whiteboard', phone: 'Phone' };
const amenities = (list) => `<span class="amen">${list.map((a) => `<span>${esc(AMENITY[a] || a)}</span>`).join('')}</span>`;
const pct = (x) => `${Math.round(x * 100)}%`;

function toast(text) {
  const t = $('#toast');
  t.textContent = text;
  t.hidden = false;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => (t.hidden = true), 3500);
}

// ---- modal ----
function openModal(html, bind) {
  const m = $('#modal');
  $('.modal-card', m).innerHTML = html;
  m.hidden = false;
  bind?.($('.modal-card', m));
  $('.modal-card [autofocus]', m)?.focus();
}
function closeModal() {
  $('#modal').hidden = true;
}
$('#modal').addEventListener('click', (e) => {
  if (e.target.id === 'modal') closeModal();
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') closeModal();
});

// ---- sign-in ----
async function loadConfig() {
  for (let i = 0; i < 5 && !state.config; i++) {
    state.config = await fetch('/config.json').then((r) => (r.ok ? r.json() : null)).catch(() => null);
    if (!state.config) await new Promise((r) => setTimeout(r, 1500));
  }
  state.config ??= { demo: [] };
}

function showSignIn() {
  $('#boot')?.remove();
  $('#app').hidden = true;
  $('#signin').hidden = false;
  const demo = state.config.demo || [];
  $('#demo-banner').hidden = !demo.length;
  $('#demo-people').hidden = !demo.length;
  $('#demo-buttons').innerHTML = demo
    .map((p, i) => `<button type="button" class="person" data-i="${i}"><span class="avatar">${esc(initials(p.name))}</span><span><b>${esc(p.name)}</b><small>${esc(p.about)}</small></span></button>`)
    .join('');
  $$('#demo-buttons .person').forEach((b) => b.addEventListener('click', () => signIn(demo[b.dataset.i].token)));
}

async function signIn(token) {
  localStorage.setItem(TOKEN, token);
  try {
    state.me = await api('/api/me');
  } catch {
    localStorage.removeItem(TOKEN);
    $('#signin-error').textContent = 'That token was not accepted.';
    return;
  }
  startApp();
}

function signOut() {
  localStorage.removeItem(TOKEN);
  state.me = null;
  location.hash = '';
  showSignIn();
}

$('#signin-form').addEventListener('submit', (e) => {
  e.preventDefault();
  const t = $('#token').value.trim();
  if (t) signIn(t);
});
$('#signout').addEventListener('click', signOut);

function startApp() {
  $('#boot')?.remove();
  $('#signin').hidden = true;
  $('#app').hidden = false;
  $('#demo-banner').hidden = !(state.config.demo || []).length;
  $('#me-name').textContent = state.me.name;
  $('#me-team').textContent = state.me.admin ? `${state.me.team || ''} · admin` : state.me.team || '';
  $('#me-avatar').textContent = initials(state.me.name);
  $('#me-avatar').className = `avatar ${teamClass(state.me.team)}`;
  $('#nav-insights').hidden = !state.me.admin;
  state.date = workday(todayStr());
  if (!location.hash || location.hash === '#/') location.hash = '#/today';
  else route();
  refreshCount();
}

async function refreshCount() {
  const mine = await api('/api/bookings/mine').catch(() => []);
  const c = $('#mine-count');
  c.textContent = mine.length;
  c.hidden = !mine.length;
  return mine;
}

// ---- router ----
const VIEWS = { today: viewToday, rooms: viewRooms, desks: viewDesks, find: viewFind, mine: viewMine, insights: viewInsights };
async function route() {
  if (!state.me) return;
  const name = (location.hash.slice(2) || 'today').split('?')[0];
  const view = VIEWS[name] ? name : 'today';
  $$('#nav a').forEach((a) => a.classList.toggle('on', a.dataset.view === view));
  const v = $('#view');
  try {
    await VIEWS[view](v);
  } catch (e) {
    v.innerHTML = `<div class="panel"><h2>Something went wrong</h2><p class="muted">${esc(e.message)}</p><button type="button" onclick="location.reload()">Try again</button></div>`;
  }
}
window.addEventListener('hashchange', route);

function dayNav(onChange) {
  return {
    html: `<div class="seg"><button type="button" data-d="-1" aria-label="Previous day">‹</button><button type="button" data-d="0">${esc(relDay(state.date))}</button><button type="button" data-d="1" aria-label="Next day">›</button></div><input type="date" class="pick-date" value="${state.date}" aria-label="Day">`,
    bind(root) {
      $$('[data-d]', root).forEach((b) =>
        b.addEventListener('click', () => {
          const d = Number(b.dataset.d);
          state.date = d === 0 ? workday(todayStr()) : workday(addDays(state.date, d), d);
          onChange();
        }),
      );
      $('.pick-date', root)?.addEventListener('change', (e) => {
        if (e.target.value) {
          state.date = e.target.value;
          onChange();
        }
      });
    },
  };
}

const people = (n) => `${n} ${n === 1 ? 'person' : 'people'}`;
const seats = (n) => `${n} ${n === 1 ? 'seat' : 'seats'}`;

// ---- Today ----
async function viewToday(v) {
  const today = todayStr();
  const [mine, desks] = await Promise.all([refreshCount(), api(`/api/desks?date=${workday(today)}`)]);
  const greeting = Number(nowHM().slice(0, 2)) < 12 ? 'Good morning' : Number(nowHM().slice(0, 2)) < 18 ? 'Good afternoon' : 'Good evening';
  const rooms = mine.filter((b) => b.kind === 'room');
  const next = rooms.find((b) => new Date(b.ends_at) > new Date());
  const deskToday = mine.find((b) => b.kind === 'desk' && dayOf(b.starts_at) === today);
  const inToday = desks.desks.filter((d) => d.booking);
  const byTeam = {};
  inToday.forEach((d) => (byTeam[d.booking.team || 'Other'] ??= []).push(d));
  const free = desks.desks.length - inToday.length;
  const myTeam = (byTeam[state.me.team] || []).filter((d) => !d.booking.mine);

  v.innerHTML = `
    <div class="head"><div><h1>${greeting}, ${esc(state.me.name.split(' ')[0])}</h1><p>${esc(prettyDay(today))} at Northwind Berlin · ${esc(nowHM())} office time</p></div><span class="spacer"></span><a class="btn" href="#/find">Find a room</a></div>
    ${next ? nextCard(next) : `<div class="card next"><div><h2>No meetings coming up</h2><div class="countdown">Book a room from the timeline or let Bookable find one.</div></div><a class="btn" href="#/rooms">Open the room timeline</a></div>`}
    <div class="kpis">
      <div class="card kpi"><div class="label">Your desk today</div><div class="value">${deskToday ? esc(deskToday.space.name) : '–'}</div><div class="sub">${deskToday ? `Floor ${deskToday.floor} · ${hm(deskToday.starts_at)}–${hm(deskToday.ends_at)}` : `<a href="#/desks">Pick a desk</a> · ${free} free`}</div></div>
      <div class="card kpi"><div class="label">In the office ${!closedOn(today) ? 'today' : 'on ' + prettyDay(workday(today), { weekday: 'long' })}</div><div class="value">${inToday.length}</div><div class="sub">of 22 people · ${free} desks free</div></div>
      <div class="card kpi"><div class="label">Your ${esc(state.me.team || 'team')} colleagues in</div><div class="value">${myTeam.length}</div><div class="sub">${myTeam.slice(0, 3).map((d) => esc(d.booking.name.split(' ')[0])).join(', ') || 'Nobody yet'}</div></div>
      <div class="card kpi"><div class="label">Your bookings ahead</div><div class="value">${mine.length}</div><div class="sub">${rooms.length} rooms · ${mine.length - rooms.length} desks</div></div>
    </div>
    <div class="grid2">
      <div class="panel"><h2>Coming up</h2><div class="list">${mine.slice(0, 7).map(bookingRow).join('') || '<div class="empty">Nothing booked yet.</div>'}</div></div>
      <div class="stack">
        <div class="panel"><h2>Need a room now?</h2><p class="muted small" style="margin:0 0 10px">Free from now until the time you pick, the smallest room that fits first.</p>
          <div class="quick">${[[2, 30], [4, 30], [4, 60], [8, 60]].map(([p, m]) => `<button type="button" data-p="${p}" data-m="${m}">${p} people · ${m} min</button>`).join('')}</div>
          <div id="quick-out" style="margin-top:12px"></div></div>
        <div class="panel"><h2>Who's in</h2>${Object.entries(byTeam).map(([team, list]) => `<div class="team-block"><h3><span>${esc(team)}</span><span>${list.length}</span></h3><div class="faces">${list.map((d) => `<span class="avatar ${teamClass(team)}" title="${esc(d.booking.name)} · ${esc(d.name)}">${esc(initials(d.booking.name))}</span>`).join('')}</div></div>`).join('') || '<div class="empty">Nobody has booked a desk.</div>'}</div>
      </div>
    </div>`;
  bindBookingRows(v);
  $$('.quick button', v).forEach((b) => b.addEventListener('click', () => quickFind(Number(b.dataset.p), Number(b.dataset.m))));
}

function nextCard(b) {
  const started = msUntil(b.starts_at) <= 0;
  const canCheckIn = b.check_in && msUntil(b.check_in.opens_at) <= 0;
  const status = b.checked_in_at
    ? `<span class="badge ok">Checked in</span>`
    : b.check_in
      ? canCheckIn
        ? `<span class="badge warn">Check in by ${hm(b.check_in.releases_at)} or the room is released</span>`
        : `<span class="badge">Check-in opens at ${hm(b.check_in.opens_at)}</span>`
      : '';
  return `<div class="card next"><div>
      <div class="muted small">${started ? 'Happening now' : `Next up · ${dayOf(b.starts_at) === todayStr() ? `starts in ${inWords(msUntil(b.starts_at))}` : relDay(dayOf(b.starts_at))}`}</div>
      <h2>${esc(b.title)}</h2>
      <div class="countdown">${esc(b.space.name)} · Floor ${b.floor} · ${hm(b.starts_at)}–${hm(b.ends_at)} · ${people(b.attendees)} ${status}</div>
    </div>
    <div class="row">${canCheckIn && !b.checked_in_at ? `<button type="button" class="primary" data-checkin="${b.id}">Check in</button>` : ''}<button type="button" data-open="${b.id}">Details</button></div></div>`;
}

function bookingRow(b) {
  let badge = '';
  if (b.checked_in_at) badge = '<span class="badge ok">Checked in</span>';
  else if (b.check_in && msUntil(b.check_in.opens_at) <= 0) badge = `<span class="badge warn">Check in by ${hm(b.check_in.releases_at)}</span>`;
  if (b.series_id) badge += ' <span class="badge brand">Weekly</span>';
  return `<div class="item"><div class="when">${esc(relDay(dayOf(b.starts_at)))}<div class="meta">${hm(b.starts_at)}–${hm(b.ends_at)}</div></div>
    <div><b>${esc(b.kind === 'desk' ? `Desk ${b.space.name}` : b.title)}</b> ${badge}<div class="meta">${esc(b.kind === 'desk' ? b.location : `${b.space.name} · Floor ${b.floor} · ${people(b.attendees)}`)}</div></div>
    <div class="row">${b.check_in && !b.checked_in_at && msUntil(b.check_in.opens_at) <= 0 ? `<button type="button" class="primary sm" data-checkin="${b.id}">Check in</button>` : ''}<button type="button" class="sm" data-open="${b.id}">Manage</button></div></div>`;
}

function bindBookingRows(root) {
  $$('[data-checkin]', root).forEach((b) =>
    b.addEventListener('click', async () => {
      try {
        await api(`/api/bookings/${b.dataset.checkin}/check-in`, { method: 'POST' });
        toast('Checked in. The room is yours.');
      } catch (e) {
        toast(e.message);
      }
      route();
    }),
  );
  $$('[data-open]', root).forEach((b) => b.addEventListener('click', () => manageBooking(Number(b.dataset.open))));
}

async function quickFind(people, length) {
  const out = $('#quick-out');
  const now = nowHM();
  const day = todayStr();
  let from = roundUp15(now);
  if (closedOn(day) || mins(from) < 7 * 60 || mins(from) + length > 20 * 60) {
    out.innerHTML = '<div class="note">The office is closed now. Use Find a room to plan ahead.</div>';
    return;
  }
  const to = toHM(mins(from) + length);
  const r = await api(`/api/find?date=${day}&from=${from}&to=${to}&people=${people}`);
  if (!r.rooms.length) {
    out.innerHTML = `<div class="note bad">Nothing is free from ${from} to ${to}.${r.later[0] ? ` ${esc(r.later[0].space.name)} is free from ${hm(r.later[0].starts_at)}.` : ''}</div>`;
    return;
  }
  const best = r.rooms[0];
  out.innerHTML = `<div class="note"><b>${esc(best.name)}</b> (Floor ${best.floor}, ${seats(best.capacity)}) is free from ${from} to ${to}. <button type="button" class="primary sm" id="quick-book">Book it</button></div>`;
  $('#quick-book').addEventListener('click', () => bookDialog({ space: best, date: day, start: from, end: to, people }));
}

// ---- Rooms: the whole day across every room ----
const DAY_START = 7 * 60;
const DAY_END = 20 * 60;
// One line per room on the grid: is it free right now, and until when (today), or how much of the day is free.
function roomStatus(r, isToday, now) {
  const spans = r.bookings.map((b) => [mins(hm(b.starts_at)), mins(hm(b.ends_at))]).sort((a, b) => a[0] - b[0]);
  if (!isToday) {
    const busy = spans.reduce((a, [x, y]) => a + (y - x), 0);
    const free = Math.max(0, DAY_END - DAY_START - busy) / 60;
    return { free: free > 0, text: `${free % 1 ? free.toFixed(1) : free} h free` };
  }
  const t = mins(now);
  if (t < DAY_START || t >= DAY_END) return { free: false, text: 'Outside office hours' };
  const cur = spans.find(([x, y]) => x <= t && t < y);
  if (cur) {
    let end = cur[1];
    for (const [x, y] of spans) if (x <= end && y > end) end = y;
    return { free: false, text: end >= DAY_END ? 'Busy for the rest of the day' : `Busy, free from ${toHM(end)}` };
  }
  const next = spans.find(([x]) => x > t);
  return { free: true, text: next ? `Free until ${toHM(next[0])}` : 'Free for the rest of the day' };
}

// The first free hour from now (or from the start of the day) in a room, for the keyboard-friendly Book button.
function firstFree(r, isToday, now) {
  const spans = r.bookings.map((b) => [mins(hm(b.starts_at)), mins(hm(b.ends_at))]).sort((a, b) => a[0] - b[0]);
  let t = isToday ? Math.max(DAY_START, Math.ceil(mins(now) / 15) * 15) : 9 * 60;
  for (let guard = 0; guard < 60 && t + 30 <= DAY_END; guard++) {
    const clash = spans.find(([x, y]) => x < t + 60 && y > t);
    if (!clash) return [t, Math.min(DAY_END, t + 60)];
    t = clash[1];
  }
  return null;
}

async function viewRooms(v) {
  const data = await api(`/api/rooms/day?date=${state.date}`);
  const f = state.rooms;
  const shown = data.rooms.filter((r) => r.capacity >= f.size && f.need.every((a) => r.amenities.includes(a)));
  const hours = (DAY_END - DAY_START) / 60;
  const at = (t) => ((mins(t) - DAY_START) / (DAY_END - DAY_START)) * 100;
  const isToday = state.date === todayStr();
  const now = nowHM();
  const nav = dayNav(() => viewRooms(v));
  const closed = closedOn(state.date);
  v.innerHTML = `
    <div class="head"><div><h1>Rooms</h1><p>${esc(prettyDay(state.date))} · drag across a free stretch to book it · times in Berlin</p></div><span class="spacer"></span>${nav.html}</div>
    <div class="room-filters" role="group" aria-label="Filter rooms">
      <span class="seg" role="group" aria-label="Seats">${[[0, 'Any size'], [4, '4+ seats'], [8, '8+ seats']].map(([n, l]) => `<button type="button" data-size="${n}" class="${f.size === n ? 'on' : ''}" aria-pressed="${f.size === n}">${l}</button>`).join('')}</span>
      ${Object.entries(AMENITY).filter(([k]) => k !== 'phone').map(([k, l]) => `<button type="button" class="chip-t ${f.need.includes(k) ? 'on' : ''}" data-need="${k}" aria-pressed="${f.need.includes(k)}">${l}</button>`).join('')}
      <span class="muted small">${shown.length} of ${data.rooms.length} rooms</span>
    </div>
    <div class="legend"><span><i class="mine"></i>Yours</span><span><i class="pending"></i>Yours, waiting for check-in</span><span><i></i>Booked by someone else</span><span><i style="background:#e11d48;border-color:#e11d48;width:3px"></i>Now</span></div>
    <div class="card tl" role="region" aria-label="The day, room by room" tabindex="0"><div class="tl-inner">
      <div class="tl-row head-row"><div class="tl-room"></div><div class="tl-hours">${Array.from({ length: hours + 1 }, (_, i) => `<span style="left:${(i / hours) * 100}%">${String(7 + i).padStart(2, '0')}:00</span>`).join('')}</div></div>
      ${shown.length ? '' : '<div class="tl-row"><div class="tl-room"></div><div class="empty">No room has all of that. Try fewer filters.</div></div>'}
      ${shown
        .map((r) => {
          const st = roomStatus(r, isToday, now);
          return `<div class="tl-row"><div class="tl-room"><b>${esc(r.name)}</b><small>Floor ${r.floor} · ${seats(r.capacity)}</small>${amenities(r.amenities)}
          <span class="rstat ${st.free ? 'free' : ''}">${esc(st.text)}</span>${closed ? '' : `<button type="button" class="sm book-room" data-book="${r.id}">Book</button>`}</div>
        <div class="tl-track" data-room="${r.id}" style="--hours:${hours}">
          ${r.bookings
            .map((b) => {
              const past = isToday && hm(b.ends_at) <= now;
              const cls = b.mine ? `mine${!b.checked_in && b.mine ? ' pending' : ''}` : '';
              const label = b.mine || b.title ? `<b>${esc(b.title)}</b><small>${hm(b.starts_at)}–${hm(b.ends_at)}${b.owner && !b.mine ? ` · ${esc(b.owner)}` : ''}</small>` : `<b>Busy</b><small>${hm(b.starts_at)}–${hm(b.ends_at)}</small>`;
              const short = mins(hm(b.ends_at)) - mins(hm(b.starts_at)) < 45;
              return `<div class="blk ${cls}${past ? ' past' : ''}${short ? ' short' : ''}" ${b.mine ? `data-open="${b.id}" tabindex="0" role="button"` : ''} style="left:${at(hm(b.starts_at))}%;width:${at(hm(b.ends_at)) - at(hm(b.starts_at))}%" title="${b.mine || b.title ? esc(b.title) + ' · ' : 'Busy · '}${hm(b.starts_at)}–${hm(b.ends_at)}">${label}</div>`;
            })
            .join('')}
          ${isToday && mins(now) > DAY_START && mins(now) < DAY_END ? `<div class="nowline" style="left:${at(now)}%"></div>` : ''}
        </div></div>`;
        })
        .join('')}
    </div></div>
    ${closed ? `<div class="note">The office is closed ${esc(closed)}.</div>` : ''}`;
  nav.bind(v);
  $$('[data-open]', v).forEach((b) => {
    b.addEventListener('click', (e) => (e.stopPropagation(), manageBooking(Number(b.dataset.open))));
    b.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); manageBooking(Number(b.dataset.open)); } });
  });
  // Start the grid at the current hour when it doesn't fit the screen, so "now" is in view.
  const tl = $('.tl', v), line = $('.nowline', v);
  if (tl && line && tl.scrollWidth > tl.clientWidth) tl.scrollLeft = Math.max(0, line.getBoundingClientRect().left - tl.getBoundingClientRect().left - 320);
  $$('[data-size]', v).forEach((b) => b.addEventListener('click', () => { f.size = Number(b.dataset.size); viewRooms(v); }));
  $$('[data-need]', v).forEach((b) => b.addEventListener('click', () => { const k = b.dataset.need; f.need = f.need.includes(k) ? f.need.filter((x) => x !== k) : [...f.need, k]; viewRooms(v); }));
  $$('[data-book]', v).forEach((b) => b.addEventListener('click', () => {
    const room = data.rooms.find((r) => r.id === Number(b.dataset.book));
    const slot = firstFree(room, isToday, now);
    if (!slot) return toast(`${room.name} has no free hour left that day.`);
    bookDialog({ space: room, date: state.date, start: toHM(slot[0]), end: toHM(slot[1]), people: Math.min(room.capacity, 2) });
  }));

  // Drag (or click) on a track to choose a time; snaps to the quarter hour.
  $$('.tl-track', v).forEach((track) => {
    const room = data.rooms.find((r) => r.id === Number(track.dataset.room));
    const toTime = (x) => {
      const rect = track.getBoundingClientRect();
      const m = DAY_START + Math.round((((x - rect.left) / rect.width) * (DAY_END - DAY_START)) / 15) * 15;
      return Math.max(DAY_START, Math.min(DAY_END, m));
    };
    track.addEventListener('pointerdown', (e) => {
      if (e.target.closest('.blk') || closed) return;
      const startM = toTime(e.clientX);
      const sel = document.createElement('div');
      sel.className = 'blk select';
      track.append(sel);
      let endM = startM;
      const draw = () => {
        const a = Math.min(startM, endM);
        const b = Math.max(startM, endM);
        sel.style.left = `${at(toHM(a))}%`;
        sel.style.width = `${at(toHM(b)) - at(toHM(a))}%`;
        sel.textContent = b > a ? `${toHM(a)}–${toHM(b)}` : '';
      };
      const move = (ev) => {
        endM = toTime(ev.clientX);
        draw();
      };
      const up = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
        sel.remove();
        let a = Math.min(startM, endM);
        let b = Math.max(startM, endM);
        if (b - a < 15) {
          // A plain click: an hour from the quarter hour clicked.
          a = Math.min(a, DAY_END - 60);
          b = a + 60;
        }
        bookDialog({ space: room, date: state.date, start: toHM(a), end: toHM(b), people: Math.min(room.capacity, 2) });
      };
      window.addEventListener('pointermove', move);
      window.addEventListener('pointerup', up);
      draw();
    });
  });
}

// ---- Desks: the floor plans ----
async function viewDesks(v) {
  const data = await api(`/api/desks?date=${state.date}`);
  if (!data.floors.includes(state.floor)) state.floor = data.floors[0];
  const rooms = (await api(`/api/rooms/day?date=${state.date}`)).rooms;
  const desks = data.desks.filter((d) => d.floor === state.floor);
  const taken = data.desks.filter((d) => d.booking);
  const mineDesk = data.desks.find((d) => d.booking?.mine);
  const nav = dayNav(() => viewDesks(v));
  const byTeam = {};
  taken.forEach((d) => (byTeam[d.booking.team || 'Other'] ??= []).push(d));
  const areas = {};
  desks.forEach((d) => {
    const a = (areas[d.area] ??= { x1: 1e9, y1: 1e9, x2: 0, y2: 0 });
    a.x1 = Math.min(a.x1, d.map.x);
    a.y1 = Math.min(a.y1, d.map.y);
    a.x2 = Math.max(a.x2, d.map.x + 90);
    a.y2 = Math.max(a.y2, d.map.y + 70);
  });
  const roomW = (r) => (r.capacity >= 10 ? 250 : r.capacity >= 6 ? 200 : r.capacity >= 3 ? 180 : 110);
  v.innerHTML = `
    <div class="head"><div><h1>Desks</h1><p>${esc(prettyDay(state.date))} · ${taken.length} of ${data.desks.length} desks booked${mineDesk ? ` · you're at <b>${esc(mineDesk.name)}</b>` : ''}</p></div><span class="spacer"></span>
      <div class="seg">${data.floors.map((f) => `<button type="button" data-floor="${f}" class="${f === state.floor ? 'on' : ''}">Floor ${f}</button>`).join('')}</div>${nav.html}</div>
    <div class="map-wrap">
      <div class="card floor"><svg viewBox="0 0 1000 560" role="group" aria-label="Floor ${state.floor} plan">
        <rect class="wall" x="10" y="10" width="980" height="540" rx="14"/>
        ${Object.entries(areas).map(([name, a]) => `<rect class="zone" x="${a.x1 - 20}" y="${a.y1 - 44}" width="${a.x2 - a.x1 + 40}" height="${a.y2 - a.y1 + 64}" rx="12"/><text class="zone-label" x="${a.x1 - 6}" y="${a.y1 - 18}">${esc(name)}</text>`).join('')}
        ${rooms
          .filter((r) => r.floor === state.floor)
          .map((r) => `<g class="room"><rect x="${r.map.x}" y="${r.map.y}" width="${roomW(r)}" height="140" rx="10"/><text x="${r.map.x + 14}" y="${r.map.y + 30}">${esc(r.name)}</text><text x="${r.map.x + 14}" y="${r.map.y + 52}" style="font-size:12.5px;font-weight:500">${seats(r.capacity)}</text></g>`)
          .join('')}
        ${state.floor === 2 ? '<rect class="kitchen" x="800" y="30" width="170" height="140" rx="10"/><text class="label" x="818" y="62">Kitchen</text>' : '<rect class="kitchen" x="800" y="30" width="170" height="140" rx="10"/><text class="label" x="818" y="62">Lounge</text>'}
        ${desks
          .map((d) => {
            const b = d.booking;
            const cls = b ? (b.mine ? 'mine' : 'taken') : 'free';
            return `<g class="desk ${cls}" data-desk="${d.id}" tabindex="0" role="button" aria-label="Desk ${esc(d.name)}${b ? `, ${esc(b.name)}` : ', free'}">
              <rect x="${d.map.x}" y="${d.map.y}" width="90" height="70"/>
              <text x="${d.map.x + 12}" y="${d.map.y + 26}">${esc(d.name)}</text>
              <text class="who" x="${d.map.x + 12}" y="${d.map.y + 50}">${b ? esc(b.mine ? 'You' : b.name.split(' ')[0]) : 'Free'}</text></g>`;
          })
          .join('')}
      </svg></div>
      <div class="panel"><h2>Who's in</h2>
        ${Object.entries(byTeam).map(([team, list]) => `<div class="team-block"><h3><span>${esc(team)}</span><span>${list.length}</span></h3><div class="faces">${list.map((d) => `<span class="avatar ${teamClass(team)}" title="${esc(d.booking.name)} · ${esc(d.name)}, floor ${d.floor}">${esc(initials(d.booking.name))}</span>`).join('')}</div></div>`).join('') || '<div class="empty">Nobody has booked a desk for this day yet.</div>'}
        <p class="muted small" style="margin-top:14px">Green desks are free: click one to book it for the day. Desks show who sits there so you can sit near your team.</p>
      </div>
    </div>`;
  nav.bind(v);
  $$('[data-floor]', v).forEach((b) => b.addEventListener('click', () => ((state.floor = Number(b.dataset.floor)), viewDesks(v))));
  const tip = document.createElement('div');
  tip.className = 'tooltip';
  tip.hidden = true;
  v.append(tip);
  $$('.desk', v).forEach((g) => {
    const d = data.desks.find((x) => x.id === Number(g.dataset.desk));
    g.addEventListener('mousemove', (e) => {
      tip.hidden = false;
      tip.style.left = `${e.clientX + 14}px`;
      tip.style.top = `${e.clientY + 12}px`;
      tip.textContent = d.booking ? `${d.booking.name} · ${d.booking.team || ''} · ${hm(d.booking.starts_at)}–${hm(d.booking.ends_at)}` : `Desk ${d.name} · ${d.area} · free`;
    });
    g.addEventListener('mouseleave', () => (tip.hidden = true));
    const act = () => {
      if (d.booking?.mine) manageBooking(d.booking.id);
      else if (!d.booking) bookDialog({ space: d, date: state.date, start: '09:00', end: '17:00', people: 1 });
    };
    g.addEventListener('click', act);
    g.addEventListener('keydown', (e) => e.key === 'Enter' && act());
  });
}

// ---- Find a room ----
async function viewFind(v) {
  const f = state.find;
  f.date ??= workday(todayStr());
  if (!f.from) {
    const base = f.date === todayStr() ? Math.max(mins(roundUp15(nowHM())), 8 * 60) : 10 * 60;
    f.from = toHM(Math.min(base, 18 * 60));
    f.to = toHM(mins(f.from) + 60);
  }
  const times = Array.from({ length: (20 - 7) * 4 + 1 }, (_, i) => toHM(7 * 60 + i * 15));
  v.innerHTML = `
    <div class="head"><div><h1>Find a room</h1><p>Rooms free for the whole time that fit everyone and have what you need, smallest first so big rooms stay free for big meetings.</p></div></div>
    <div class="panel"><form id="find-form" class="row" style="align-items:flex-end;gap:12px">
      <label>Day <input type="date" name="date" value="${f.date}"></label>
      <label>From <select name="from">${times.map((t) => `<option ${t === f.from ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
      <label>To <select name="to">${times.map((t) => `<option ${t === f.to ? 'selected' : ''}>${t}</option>`).join('')}</select></label>
      <label>People <input type="number" name="people" min="1" max="12" value="${f.people}" style="width:80px"></label>
      <div><div style="font-size:13px;font-weight:600;margin-bottom:4px">Needs</div><div class="chips">${Object.entries(AMENITY).map(([k, label]) => `<button type="button" class="chip ${f.amenities.includes(k) ? 'on' : ''}" data-amenity="${k}">${label}</button>`).join('')}</div></div>
      <button type="submit" class="primary">Search</button>
    </form></div>
    <div id="find-out"></div>`;
  const form = $('#find-form', v);
  $$('[data-amenity]', v).forEach((b) =>
    b.addEventListener('click', () => {
      const k = b.dataset.amenity;
      f.amenities = f.amenities.includes(k) ? f.amenities.filter((x) => x !== k) : [...f.amenities, k];
      b.classList.toggle('on');
      run();
    }),
  );
  form.addEventListener('submit', (e) => (e.preventDefault(), run()));
  form.addEventListener('change', run);
  async function run() {
    const fd = new FormData(form);
    Object.assign(f, { date: fd.get('date'), from: fd.get('from'), to: fd.get('to'), people: Number(fd.get('people')) || 1 });
    const out = $('#find-out', v);
    if (mins(f.to) <= mins(f.from)) {
      out.innerHTML = '<div class="note bad">The end has to be after the start.</div>';
      return;
    }
    const r = await api(`/api/find?date=${f.date}&from=${f.from}&to=${f.to}&people=${f.people}&amenities=${f.amenities.join(',')}`);
    const need = f.amenities.length ? ` with ${f.amenities.map((a) => AMENITY[a].toLowerCase()).join(' and ')}` : '';
    if (!r.rooms.length) {
      out.innerHTML = `<div class="panel"><h2>Nothing is free from ${f.from} to ${f.to} for ${f.people}${need}</h2>${
        r.later.length
          ? `<p class="muted">The nearest times that day:</p><div class="results">${r.later.map((l) => `<div class="card result"><div class="top"><h2>${esc(l.space.name)}</h2><span class="badge brand">${hm(l.starts_at)}–${hm(l.ends_at)}</span></div><div class="muted small">Floor ${l.space.floor} · ${seats(l.space.capacity)}</div>${amenities(l.space.amenities)}<button type="button" class="primary" data-later="${l.space.id}" data-s="${hm(l.starts_at)}" data-e="${hm(l.ends_at)}">Book ${hm(l.starts_at)}</button></div>`).join('')}</div>`
          : '<p class="muted">No room fits for that long later in the day either. Try fewer people or another day.</p>'
      }</div>`;
      $$('[data-later]', out).forEach((b) => b.addEventListener('click', () => bookDialog({ space: r.later.find((l) => l.space.id === Number(b.dataset.later)).space, date: f.date, start: b.dataset.s, end: b.dataset.e, people: f.people })));
      return;
    }
    out.innerHTML = `<p class="muted" style="margin:0 0 8px">${r.rooms.length} ${r.rooms.length === 1 ? 'room is' : 'rooms are'} free ${esc(relDay(f.date).toLowerCase())} from ${f.from} to ${f.to} for ${f.people}${need}.</p>
      <div class="results">${r.rooms
        .map(
          (room, i) => `<div class="card result ${i === 0 ? 'best' : ''}"><div class="top"><h2>${esc(room.name)}</h2>${i === 0 ? '<span class="badge ok">Best fit</span>' : ''}</div>
        <div class="muted small">Floor ${room.floor} · ${seats(room.capacity)} · ${room.spare_seats ? `${room.spare_seats} spare` : 'exactly right'}</div>${amenities(room.amenities)}
        <button type="button" class="${i === 0 ? 'primary' : ''}" data-book="${room.id}">Book ${f.from}–${f.to}</button></div>`,
        )
        .join('')}</div>`;
    $$('[data-book]', out).forEach((b) => b.addEventListener('click', () => bookDialog({ space: r.rooms.find((x) => x.id === Number(b.dataset.book)), date: f.date, start: f.from, end: f.to, people: f.people })));
  }
  run();
}

// ---- My bookings ----
async function viewMine(v) {
  const mine = await refreshCount();
  const days = {};
  mine.forEach((b) => (days[dayOf(b.starts_at)] ??= []).push(b));
  const series = new Set(mine.filter((b) => b.series_id).map((b) => b.series_id));
  v.innerHTML = `
    <div class="head"><div><h1>My bookings</h1><p>${mine.length} upcoming · ${series.size} weekly ${series.size === 1 ? 'series' : 'series'} · rooms need a check-in within 15 minutes of the start, or they go back to everyone</p></div><span class="spacer"></span><a class="btn" href="#/find">Book a room</a></div>
    ${Object.entries(days).map(([day, list]) => `<div class="panel"><h2>${esc(relDay(day))}${day !== todayStr() && day !== addDays(todayStr(), 1) ? '' : ` <span class="muted" style="font-weight:400;font-size:13px">${esc(prettyDay(day, { day: 'numeric', month: 'long' }))}</span>`}</h2><div class="list">${list.map(bookingRow).join('')}</div></div>`).join('') || '<div class="panel empty">Nothing booked. <a href="#/find">Find a room</a> or <a href="#/desks">pick a desk</a>.</div>'}`;
  bindBookingRows(v);
}

// ---- Insights (admins) ----
async function viewInsights(v) {
  if (!state.me.admin) return viewToday(v);
  const r = await api('/api/insights?weeks=4');
  const t = r.totals;
  const DAYS = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'];
  const maxHeat = Math.max(...r.heatmap.map((h) => h.busy), 0.01);
  // Six steps, light to dark; the text on each step is chosen to stay readable (WCAG AA).
  const STEPS = ['#eef2fd', '#d6e0fb', '#aec2f5', '#3b62d6', '#2a4fc4', '#1b3d9e'];
  const step = (x) => Math.min(5, Math.floor((x / maxHeat) * 6));
  const shade = (x) => STEPS[step(x)];
  const oversized = r.rooms.filter((x) => x.oversized);
  const peak = r.heatmap.reduce((a, b) => (b.busy > a.busy ? b : a), r.heatmap[0]);
  v.innerHTML = `
    <div class="head"><div><h1>How the office is used</h1><p>The last four weeks (${esc(prettyDay(r.from, { day: 'numeric', month: 'short' }))} to ${esc(prettyDay(r.to, { day: 'numeric', month: 'short' }))}), ${r.working_days} working days, from bookings and check-ins</p></div></div>
    <div class="kpis">
      <div class="card kpi"><div class="label">Meeting rooms in use</div><div class="value">${pct(t.room_utilisation)}</div><div class="sub">of opening hours, 07:00 to 20:00</div></div>
      <div class="card kpi"><div class="label">Desks taken</div><div class="value">${pct(t.desk_occupancy)}</div><div class="sub">average working day</div></div>
      <div class="card kpi"><div class="label">No-shows</div><div class="value" style="color:${t.no_show_rate > 0.1 ? 'var(--bad)' : 'inherit'}">${pct(t.no_show_rate)}</div><div class="sub">of ${t.room_meetings + Math.round(t.room_meetings * t.no_show_rate / (1 - t.no_show_rate || 1))} room bookings, released after 15 min</div></div>
      <div class="card kpi"><div class="label">Room hours given back</div><div class="value">${Math.round(t.hours_given_back)}h</div><div class="sub">by releasing no-shows</div></div>
    </div>
    ${oversized.length ? `<div class="tip">${oversized.map((x) => `<b>${esc(x.space.name)}</b> has ${x.space.capacity} seats but its meetings average ${x.average_people} people. Moving recurring small meetings to a smaller room would free it for the big ones.`).join(' ')}</div>` : ''}
    <div class="grid2">
      <div class="panel"><h2>When rooms are busy</h2><p class="muted small" style="margin:-4px 0 10px">Share of all meeting rooms in use, by weekday and hour. Busiest: ${DAYS[peak.weekday]} at ${String(peak.hour).padStart(2, '0')}:00 (${pct(peak.busy)}).</p>
        <div class="heat"><div class="h"></div>${Array.from({ length: 11 }, (_, i) => `<div class="h">${String(8 + i).padStart(2, '0')}</div>`).join('')}
        ${[1, 2, 3, 4, 5].map((d) => `<div class="h">${DAYS[d]}</div>${r.heatmap.filter((h) => h.weekday === d).map((h) => `<div style="background:${shade(h.busy)};color:${step(h.busy) >= 3 ? '#fff' : '#14286b'}" title="${DAYS[d]} ${h.hour}:00 · ${pct(h.busy)}">${Math.round(h.busy * 100)}</div>`).join('')}`).join('')}</div></div>
      <div class="panel"><h2>Desks by weekday</h2><div class="bars">${r.desks.map((d) => `<div class="bar-row"><span>${DAYS[d.weekday]}</span><div class="bar ${d.occupancy > 0.8 ? 'warn' : ''}"><span style="width:${pct(d.occupancy)}"></span></div><b>${pct(d.occupancy)}</b></div>`).join('')}</div>
        <p class="muted small" style="margin-top:12px">${r.desks.reduce((a, b) => (b.occupancy > a.occupancy ? b : a)).occupancy > 0.8 ? `${DAYS[r.desks.reduce((a, b) => (b.occupancy > a.occupancy ? b : a)).weekday]} is nearly full; ` : ''}${DAYS[r.desks.reduce((a, b) => (b.occupancy < a.occupancy ? b : a)).weekday]} is the quietest day.</p></div>
    </div>
    <div class="panel"><h2>Rooms</h2><table><thead><tr><th>Room</th><th>In use</th><th>Meetings</th><th>Average size</th><th>No-shows</th></tr></thead><tbody>
      ${r.rooms.map((x) => `<tr><td><b>${esc(x.space.name)}</b><div class="muted small">Floor ${x.space.floor} · ${seats(x.space.capacity)}</div></td><td style="width:30%"><div class="row" style="flex-wrap:nowrap"><div class="bar" style="flex:1"><span style="width:${pct(Math.min(1, x.utilisation))}"></span></div><b>${pct(x.utilisation)}</b></div></td><td>${x.meetings} · ${x.booked_hours}h</td><td>${x.average_people ?? '–'} of ${x.space.capacity} ${x.oversized ? '<span class="badge warn">Too big for its meetings</span>' : ''}</td><td>${x.no_shows ? `<span class="badge ${x.no_shows > 5 ? 'bad' : ''}">${x.no_shows}</span>` : '0'}</td></tr>`).join('')}
    </tbody></table></div>`;
}

// ---- Booking dialog ----
function timeOptions(selected, from = 7 * 60, to = 20 * 60) {
  const out = [];
  for (let m = from; m <= to; m += 15) out.push(`<option ${toHM(m) === selected ? 'selected' : ''}>${toHM(m)}</option>`);
  return out.join('');
}

function bookDialog({ space, date, start, end, people }) {
  const room = space.kind === 'room';
  openModal(
    `<h2 id="modal-title">Book ${room ? esc(space.name) : `desk ${esc(space.name)}`}</h2>
    <div class="muted small">${esc(space.location)} · ${room ? `${seats(space.capacity)} · ` : ''}${esc(prettyDay(date))}</div>
    <form class="stack" id="book-form">
      ${room ? `<label>What for <input name="title" maxlength="120" required placeholder="Team stand-up" autofocus></label>` : ''}
      <div class="fields">
        <label>From <select name="start">${timeOptions(start)}</select></label>
        <label>To <select name="end">${timeOptions(end)}</select></label>
        ${room ? `<label>People <input name="people" type="number" min="1" value="${people}"></label>` : '<span></span>'}
      </div>
      <label>Repeat <select name="weeks"><option value="1">Just this once</option>${[2, 4, 8, 12].map((w) => `<option value="${w}">Every ${prettyDay(date, { weekday: 'long' })} for ${w} weeks</option>`).join('')}</select></label>
      ${room ? '<p class="muted small" style="margin:0">Check in when you arrive: rooms nobody checks into within 15 minutes of the start are released for others.</p>' : ''}
      <div id="book-errors"></div>
      <footer><button type="button" data-close>Cancel</button><button type="submit" class="primary">Book</button></footer>
    </form>`,
    (card) => {
      $('[data-close]', card).addEventListener('click', closeModal);
      $('#book-form', card).addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        const weeks = Number(fd.get('weeks'));
        try {
          const r = await api('/api/bookings', {
            method: 'POST',
            body: { space_id: space.id, starts_at: iso(date, fd.get('start')), ends_at: iso(date, fd.get('end')), title: room ? fd.get('title') : 'Desk', attendees: room ? Number(fd.get('people')) : 1, weeks },
          });
          closeModal();
          if (weeks > 1) {
            toast(`Booked ${r.booked.length} of ${weeks} weeks.${r.skipped.length ? ` Skipped ${r.skipped.map((s) => prettyDay(s.date, { day: 'numeric', month: 'short' })).join(', ')}: ${r.skipped[0].reason}` : ''}`);
          } else toast(`Booked ${room ? space.name : `desk ${space.name}`}, ${relDay(date).toLowerCase()} ${fd.get('start')}–${fd.get('end')}.`);
          route();
          refreshCount();
        } catch (err) {
          const list = reasons(err);
          $('#book-errors', card).innerHTML = `<div class="note bad"><b>${esc(err.message)}</b>${list.length ? `<ul>${list.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : ''}</div>`;
        }
      });
    },
  );
}

async function manageBooking(id) {
  const mine = await api('/api/bookings/mine');
  const b = mine.find((x) => x.id === id);
  if (!b) return toast('That booking has ended or was released.');
  const day = dayOf(b.starts_at);
  const started = msUntil(b.starts_at) <= 0;
  const canCheckIn = b.check_in && !b.checked_in_at && msUntil(b.check_in.opens_at) <= 0;
  openModal(
    `<h2 id="modal-title">${esc(b.kind === 'desk' ? `Desk ${b.space.name}` : b.title)}</h2>
    <div class="muted small">${esc(b.space.name)} · ${esc(b.location)} · ${esc(prettyDay(day))} · ${hm(b.starts_at)}–${hm(b.ends_at)}${b.series_id ? ' · repeats weekly' : ''}</div>
    ${b.checked_in_at ? `<div class="note">Checked in at ${hm(b.checked_in_at)}.</div>` : b.check_in ? `<div class="note">${canCheckIn ? `Check in by <b>${hm(b.check_in.releases_at)}</b>, or the room goes back to everyone.` : `Check-in opens at ${hm(b.check_in.opens_at)} on ${esc(relDay(day).toLowerCase())}.`}</div>` : ''}
    ${started ? '' : `<form id="move-form" class="stack"><h3>Change the time</h3><div class="fields two"><label>From <select name="start">${timeOptions(hm(b.starts_at))}</select></label><label>To <select name="end">${timeOptions(hm(b.ends_at))}</select></label></div><div id="move-errors"></div><div class="row"><button type="submit">Save new time</button></div></form>`}
    <footer>${b.series_id ? '<button type="button" class="danger" data-series>Cancel every week</button>' : ''}<button type="button" class="danger" data-cancel>${started ? 'End and free it' : 'Cancel booking'}</button><span class="spacer"></span>${canCheckIn ? '<button type="button" class="primary" data-checkin>Check in</button>' : ''}<button type="button" data-close>Close</button></footer>`,
    (card) => {
      $('[data-close]', card).addEventListener('click', closeModal);
      $('[data-checkin]', card)?.addEventListener('click', async () => {
        try {
          await api(`/api/bookings/${id}/check-in`, { method: 'POST' });
          toast('Checked in. The room is yours.');
        } catch (e) {
          toast(e.message);
        }
        closeModal();
        route();
      });
      $('[data-cancel]', card).addEventListener('click', async () => {
        try {
          await api(`/api/bookings/${id}`, { method: 'DELETE' });
          toast('Cancelled. The slot is free for everyone again.');
        } catch (e) {
          toast(e.message);
        }
        closeModal();
        route();
        refreshCount();
      });
      $('[data-series]', card)?.addEventListener('click', async () => {
        try {
          const r = await api(`/api/bookings/series/${b.series_id}`, { method: 'DELETE' });
          toast(`Cancelled ${r.cancelled} upcoming ${r.cancelled === 1 ? 'week' : 'weeks'}.`);
        } catch (e) {
          toast(e.message);
        }
        closeModal();
        route();
        refreshCount();
      });
      $('#move-form', card)?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const fd = new FormData(e.target);
        try {
          await api(`/api/bookings/${id}`, { method: 'PATCH', body: { starts_at: iso(day, fd.get('start')), ends_at: iso(day, fd.get('end')) } });
          closeModal();
          toast(`Moved to ${fd.get('start')}–${fd.get('end')}.`);
          route();
        } catch (err) {
          const list = reasons(err);
          $('#move-errors', card).innerHTML = `<div class="note bad"><b>${esc(err.message)}</b>${list.length ? `<ul>${list.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : ''}</div>`;
        }
      });
    },
  );
}

// ---- start ----
await loadConfig();
if (localStorage.getItem(TOKEN)) {
  try {
    state.me = await api('/api/me');
    startApp();
  } catch {
    showSignIn();
  }
} else showSignIn();
