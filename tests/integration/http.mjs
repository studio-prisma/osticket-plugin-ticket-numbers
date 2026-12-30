// HTTP checks against a seeded devlab stack, after run.php.
//   node tests/integration/http.mjs <credentials.env> [base URL]
import fs from 'node:fs';
const env = Object.fromEntries(fs.readFileSync(process.argv[2], 'utf8').split(/\r?\n/).filter(l => /^\w+=/.test(l))
  .map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]));
const base = process.argv[3] || `http://127.0.0.1:${env.OST_HTTP_PORT}`;
let failures = 0;
const check = (name, ok, detail = '') => { console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok ? '' : `: ${detail}`)); if (!ok) failures++; };

function client() {
  const jar = new Map();
  return async (path, opt = {}) => {
    const headers = { cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; '), ...(opt.headers || {}) };
    let body = opt.body;
    if (body && !(typeof body === 'string')) { body = new URLSearchParams(body).toString(); headers['content-type'] = 'application/x-www-form-urlencoded'; }
    const r = await fetch(base + path, { method: opt.method || (body ? 'POST' : 'GET'), headers, body, redirect: 'manual' });
    for (const c of r.headers.getSetCookie()) { const [kv] = c.split(';'); const i = kv.indexOf('='); jar.set(kv.slice(0, i), kv.slice(i + 1)); }
    return { status: r.status, location: r.headers.get('location') || '', text: await r.text() };
  };
}
const token = html => (html.match(/name="csrf_token" content="([^"]+)"/) || html.match(/name="__CSRFToken__" value="([^"]+)"/) || [])[1];
const api = (path, opt = {}) => fetch(base + path, { ...opt, headers: { 'X-API-Key': env.OST_API_KEY, 'content-type': 'application/json' } })
  .then(async r => ({ status: r.status, text: await r.text() }));

// ---- agent
const scp = client();
let r = await scp('/scp/login.php');
r = await scp('/scp/login.php', { body: { __CSRFToken__: token(r.text), do: 'scplogin', userid: env.OST_ADMIN_USER, passwd: env.OST_ADMIN_PASS, ajax: '0' } });
r = await scp('/scp/tickets.php');
const csrf = token(r.text);
check('agent signed in', r.status === 200 && !!csrf, r.status + ' ' + r.location);

// ---- parallel creation over the API
const created = await Promise.all(Array.from({ length: 8 }, (_, i) => api('/api/tickets.json', { method: 'POST',
  body: JSON.stringify({ name: 'Alice', email: 'alice@acme.example', subject: `parallel ${i}`, message: 'x', autorespond: false, alert: false }) })));
const numbers = created.map(c => c.text.replace(/"/g, '').trim());
check('8 parallel tickets, 8 different counters', created.every(c => c.status === 201) && new Set(numbers.map(n => n.split('-').slice(1).join('-'))).size === 8
  && numbers.every(n => /^[A-Z]{2,6}-\d{2}-\d{4}$/.test(n)), JSON.stringify(created));
const old = numbers[0], core = old.replace(/^[A-Z]+-/, '');

// ---- transfer in the agent panel
r = await scp(`/scp/tickets.php?number=${old}`);
const id = (r.text.match(/tickets\.php\?id=(\d+)/) || [])[1];
check('open by number', !!id && r.text.includes(old));
const form = await scp(`/scp/ajax.php/tickets/${id}/transfer`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
const select = form.text.match(/<select[^>]*name="([^"]+)"[\s\S]*?<\/select>/);
const home = [...select[0].matchAll(/<option value="(\d+)"[^>]*>([^<]*)/g)].find(m => /Support/.test(m[2]))?.[1] || '1';
const target = [...select[0].matchAll(/<option value="(\d+)"[^>]*>([^<]*)/g)].find(m => /Sales/.test(m[2]));
r = await scp(`/scp/ajax.php/tickets/${id}/transfer`, { headers: { 'X-CSRFToken': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: { [select[1]]: target[1], __CSRFToken__: csrf } });
r = await scp(`/scp/tickets.php?id=${id}`);
const now = `IDEA-${core}`;
check('transfer in the panel renames the ticket', r.text.includes(now), r.text.match(/[A-Z]{2,6}-\d\d-\d{4}/)?.[0]);
check('internal note names both numbers', r.text.includes(`${old} → ${now}`) || r.text.includes(`${old} &rarr; ${now}`));

// ---- old number everywhere
r = await scp(`/scp/tickets.php?number=${old}`);
check('?number= with the old number', r.text.includes(now));
for (const q of [old, core, now]) {
  r = await scp(`/scp/ajax.php/tickets/lookup?q=${q}`);
  check(`typeahead ${q === core ? 'without prefix' : q === old ? 'old' : 'current'}`, r.text.includes(now), r.text.slice(0, 200));
  r = await scp(`/scp/tickets.php?a=search&query=${q}`);
  check(`search ${q === core ? 'without prefix' : q === old ? 'old' : 'current'}`, r.text.includes(now), 'not in result list');
}
r = await scp('/scp/tickets.php?a=search&query=parallel');
check('word search still works', r.status === 200);
r = await api(`/api/tickets/${old}.json`);
check('API with the old number', r.status === 200 && r.text.includes(now), r.status + ' ' + r.text.slice(0, 200));

// ---- tasks: create over the API, move in the panel, find by the old number
const mk = await Promise.all(Array.from({ length: 5 }, (_, i) => api(`/api/tickets/tasks.json`, { method: 'POST',
  body: JSON.stringify({ title: `task ${i}`, description: 'x', departmentId: Number(home) }) })));
const taskNo = mk.map(c => (c.text.match(/[A-Z]{2,6}-T\d{2}-\d{4,}/) || [])[0]);
check('5 parallel tasks, 5 different numbers', taskNo.every(Boolean) && new Set(taskNo.map(n => n.split('-').slice(1).join('-'))).size === 5,
  mk.map(c => c.status + ' ' + c.text.slice(0, 160)).join(' | '));
if (taskNo[0]) {
  r = await scp(`/scp/ajax.php/tasks/lookup?q=${taskNo[0]}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
  check('task suggestions, current number', r.text.includes(taskNo[0]), r.text.slice(0, 200));
  r = await scp(`/scp/tasks.php?a=search&query=${taskNo[0]}`);
  const taskId = (r.text.match(/tasks\.php\?id=(\d+)/) || [])[1];
  check('task search, current number', !!taskId && r.text.includes(taskNo[0]));
  const tf = await scp(`/scp/ajax.php/tasks/${taskId}/transfer`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
  const ts = tf.text.match(/<select[^>]*name="([^"]+)"[\s\S]*?<\/select>/);
  await scp(`/scp/ajax.php/tasks/${taskId}/transfer`, { headers: { 'X-CSRFToken': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: { [ts[1]]: target[1], __CSRFToken__: csrf } });
  const taskNow = taskNo[0].replace(/^[A-Z]+/, 'IDEA');
  for (const q of [taskNo[0], taskNo[0].toLowerCase(), taskNow]) {
    r = await scp(`/scp/tasks.php?a=search&query=${q}`);
    check(`task search after the transfer: ${q === taskNow ? 'current' : q === taskNo[0] ? 'old' : 'old, lower case'}`, r.text.includes(taskNow), 'not in the list');
    r = await scp(`/scp/ajax.php/tasks/lookup?q=${q}`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    check('task suggestions after the transfer', r.text.includes(taskNow), r.text.slice(0, 200));
  }
}
// tasks on a ticket follow it
const parent = numbers[1];
const sub = await Promise.all(Array.from({ length: 4 }, (_, i) => api('/api/tickets/tasks.json', { method: 'POST',
  body: JSON.stringify({ title: `sub ${i}`, description: 'x', departmentId: Number(home), ticketNumber: parent }) })));
const subNo = sub.map(c => (c.text.match(/[A-Z]{2,6}-\d{2}-\d{4,}-T\d{3,}/) || [])[0]).sort();
check('4 parallel tasks on a ticket: T001 to T004', subNo.join() === [1, 2, 3, 4].map(i => `${parent}-T00${i}`).join(), sub.map(c => c.text.slice(0, 160)).join(' | '));
r = await scp(`/scp/tickets.php?number=${parent}`);
const pid2 = (r.text.match(/tickets\.php\?id=(\d+)/) || [])[1];
// field names are made per form
r = await scp(`/scp/ajax.php/tickets/${pid2}/transfer`, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
const field2 = r.text.match(/<select[^>]*name="([^"]+)"/)[1];
r = await scp(`/scp/ajax.php/tickets/${pid2}/transfer`, { headers: { 'X-CSRFToken': csrf, 'X-Requested-With': 'XMLHttpRequest' }, body: { [field2]: target[1], __CSRFToken__: csrf } });
check('second transfer accepted', r.status === 201, r.status + ' field ' + field2 + ' / ' + select[1]);
const subNow = parent.replace(/^[A-Z]+/, 'IDEA') + '-T002', subOld = parent + '-T002';
for (const q of [subOld, subNow, subNow.replace(/^IDEA-/, '')]) {
  r = await scp(`/scp/tasks.php?a=search&query=${q}`);
  check(`task search after the ticket moved: ${q === subOld ? 'old' : q === subNow ? 'current' : 'short'}`, r.text.includes(subNow), 'not in the list');
  r = await api(`/api/tickets/tasks/${q}.json`);
  check('same over the API', r.status === 200 && r.text.includes(subNow), r.status + ' ' + r.text.slice(0, 160));
}
r = await scp(`/scp/tickets.php?id=${pid2}`);
check('ticket page after the move', r.status === 200 && r.text.includes(parent.replace(/^[A-Z]+/, 'IDEA')));

// a digits-only number that is not a current one goes through the same lookup
r = await scp('/scp/tickets.php?a=search&query=990001');
check('search: old digits-only number', /SRV-94-\d{4}/.test(r.text), 'run run.php first');

const lists = [];
for (const dir of [0, 1]) {
  r = await scp(`/scp/tasks.php?status=open&sort=number&dir=${dir}`);
  lists.push([...new Set(r.text.match(/[A-Z]{2,6}-T\d{2}-\d{4,}/g) || [])]);
}
const sorted = lists.map(l => l.length > 1 && (l.join() === [...l].sort().join() || l.join() === [...l].sort().reverse().join()));
check('task list sorted by number', r.status === 200 && sorted.every(Boolean), JSON.stringify(lists));

// ---- client: ticket access with address and number. Old and current number must behave the same.
const access = async (email, number) => {
  const web = client();
  let r = await web('/login.php');
  r = await web('/login.php', { body: { __CSRFToken__: token(r.text), lemail: email, lticket: number } });
  const denied = /Invalid email or ticket number|Access denied|maximum failed login attempts/.test(r.text);
  return denied ? 'denied' : /access link sent to your email/.test(r.text) ? 'granted' : `unclear ${r.status}`;
};
for (const [who, email, want] of [['owner', 'alice@acme.example', 'granted'], ['stranger', 'carol@globex.example', 'denied']]) {
  const got = [await access(email, now), await access(email, old)];
  check(`client access, ${who}: ${want} with current and old number`, got.every(g => g === want), got.join(', '));
}

// ---- settings page
r = await scp('/scp/plugins.php');
const pid = [...r.text.matchAll(/plugins\.php\?id=(\d+)[^>]*>([^<]*)/g)].find(m => /Ticket Numbers/.test(m[2]))?.[1];
r = await scp(`/scp/plugins.php?id=${pid}`);
const inst = (r.text.match(/plugins\.php\?id=\d+(?:&amp;|&)xid=(\d+)/) || [])[1];
r = await scp(`/scp/plugins.php?id=${pid}&xid=${inst}`);
check('settings page shows a field per department', /codes for departments/.test(r.text) && /codes for SLA plans/.test(r.text) && r.text.includes('value="SRV"') && r.text.includes('value="IDEA"'), `id ${pid} xid ${inst}`);
const save = async (change, choice = {}, byDefault = {}) => {
  const page = (await scp(`/scp/plugins.php?id=${pid}&xid=${inst}`)).text;
  const html = page.slice(page.indexOf('class="save"'));
  const body = new URLSearchParams();
  const un = v => v.replace(/&quot;/g, '"').replace(/&amp;/g, '&');
  for (const [tag] of html.slice(0, html.indexOf('</form>')).matchAll(/<input[^>]*>/g)) {
    const at = n => (tag.match(new RegExp(`\\b${n}="([^"]*)"`)) || [])[1];
    if (!at('name') || /submit|reset|button/.test(at('type') || '') || (/checkbox|radio/.test(at('type') || '') && !/checked/.test(tag))) continue;
    body.append(at('name'), change(byDefault.ticket_format && /^\{DEPT\}-\{Y+\}-\{N+\}$/.test(un(at('value') || '')) ? byDefault.ticket_format : un(at('value') || '')));
  }
  for (const [, name, inner] of html.matchAll(/<select[^>]*name="([^"]+)"[^>]*>([\s\S]*?)<\/select>/g))
    body.append(name, choice[[...inner.matchAll(/value="([^"]*)"/g)].map(m => m[1]).filter(Boolean).join()] || (inner.match(/value="([^"]*)"[^>]*selected/) || inner.match(/value="([^"]*)"/) || [])[1] || '');
  await scp(`/scp/plugins.php?id=${pid}&xid=${inst}`, { method: 'POST', body: body.toString(), headers: { 'content-type': 'application/x-www-form-urlencoded' } });
  return (await scp(`/scp/plugins.php?id=${pid}&xid=${inst}`)).text;
};
r = { text: await save(v => (v === 'SRV' ? 'sup' : v)) };
check('settings: new prefix saved in upper case', r.text.includes('value="SUP"') && !r.text.includes('value="SRV"'));
r = await api('/api/tickets.json', { method: 'POST', body: JSON.stringify({ name: 'Alice', email: 'alice@acme.example', subject: 'new prefix', message: 'x', autorespond: false, alert: false }) });
check('new prefix used for the next ticket', /SUP-/.test(r.text), r.text);
r = await api(`/api/tickets/${old}.json`);
check('numbers with the former prefix still resolve', r.status === 200 && r.text.includes(now), r.status);
r = { text: await save(v => (v === 'SUP' ? 'X-1' : v)) };
check('settings: invalid code is not stored', r.text.includes('value="SUP"'));
r = { text: await save(v => v, {}, { ticket_format: '{DEPT}-{NNNN}' }) };
check('settings: invalid format is not stored', r.text.includes('value="{DEPT}-{YY}-{NNNN}"'));
r = { text: await save(v => v, {}, { ticket_format: '{DEPT}-{YYYY}-{NNNNN}' }) };
check('settings: no room left for the task counter is refused', r.text.includes('value="{DEPT}-{YY}-{NNNN}"'));
await save(v => (v === 'SUP' ? 'SRV' : v), {}, { ticket_format: '{DEPT}-{YYYY}-{NNN}' });
const plain = async () => (await api('/api/tickets.json', { method: 'POST', body: JSON.stringify({ name: 'Alice', email: 'alice@acme.example', subject: 'format', message: 'x', autorespond: false, alert: false }) })).text;
let t = await plain();
check('settings: four-digit year, three counter digits', /SRV-20\d\d-\d{3}\b/.test(t), t);
await save(v => v, {}, { ticket_format: '{DEPT}-{YY}-{NNNN}' });
t = await plain();
check('settings: back to two and four', /SRV-\d\d-\d{4}\b/.test(t), t);

console.log(failures ? `${failures} failed` : 'all passed');
process.exit(failures ? 1 : 0);
