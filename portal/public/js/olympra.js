const root = document.querySelector('#app');
const nav = document.querySelector('#nav');
const base = '';
const roleLabels = {admin:'Super user',operator:'Beheerder',viewer:'Gebruiker'};
let me; let fieldCounter = 0;
let selectedServer;
let refreshTimer;
let monitoringTimer;
let unmountStatus;
let userStatusTimer;
let serverInventoryTimer;
let noticeTimer;
let redirectingToLogin=false;
let previewUrls=[];
let activePage = 'dashboard';
let renderToken = 0;
let searchQuery = '';
let currentServerTab = 'overview';
const pageInfo = {
  dashboard: ['Overzicht', 'Werkruimte', 'grid'], servers: ['Servers', 'Infrastructuur', 'server'],
  status: ['Status', 'Werkruimte', 'activity'],
  provision: ['VM uitrollen', 'Infrastructuur', 'plus', true], templates: ['Templates', 'Infrastructuur', 'layers', true],
  applications: ['Applicaties', 'Applicaties', 'box'], deployments: ['Taken', 'Werkruimte', 'activity'], 'active-tasks': ['Actieve taken', 'Werkruimte', 'activity'], gitlab: ['Mijn GitLab', 'Account', 'git'],
  'settings/inventory': ['Inventarisatie','Beheer','server',true],
  stacks: ['Mijn stacks','Applicaties','layers'],
  'stacks/new': ['Nieuwe stack','Applicaties','plus',true],
  'stacks/repository': ['Nieuwe stack uit repository','Applicaties','git'],
  'stacks/updates': ['Stackupdates','Applicaties','activity',true],
  'servers/add': ['Bestaande VM toevoegen','Infrastructuur','plus',true],
  'settings/category/general': ['Algemeen','Beheer','settings',true],
  'settings/category/access': ['Toegang','Beheer','shield',true],
  'settings/category/infrastructure': ['Infrastructuur','Beheer','server',true],
  'settings/category/applications': ['Applicaties & publicatie','Beheer','box',true],
  'settings/category/monitoring': ['Monitoring','Beheer','activity',true],
  'settings/routing': ['Domeinroutering','Beheer','layers',true],
  'settings/coolify': ['Coolify en stackprofielen','Beheer','layers',true],
  'settings/system': ['Systeem en paden','Beheer','settings',true],
  'settings/zabbix': ['Zabbix','Beheer','activity',true],
  'settings/ansible': ['Ansible','Beheer','activity',true], 'settings/monitoring': ['Uptime Kuma','Beheer','activity',true],
  'settings/general': ['Algemeen', 'Beheer', 'settings', true], 'settings/branding': ['Branding', 'Beheer', 'settings', true], 'settings/email': ['E-mail', 'Beheer', 'settings', true], 'settings/databases': ['Databases', 'Beheer', 'settings', true], settings: ['Instellingen', 'Beheer', 'settings', true], 'settings/proxmox': ['Proxmox', 'Koppelingen', 'server', true],
  'settings/authentik': ['Authentik', 'Koppelingen', 'shield', true], 'settings/gitlab': ['GitLab-server', 'Koppelingen', 'git', true],
  users: ['Gebruikers','Beheer','user',true], groups: ['Groepen','Beheer','shield',true], audit: ['Auditlog', 'Beheer', 'list', true], account: ['Mijn account', 'Account', 'user'],
};
const submenuGroups = {
  deployments: ['Taken', [['active-tasks'], ['deployments', 'Alle taken']]],
  servers: ['Servers', [['servers','Alle servers'], ['provision','Nieuwe VM'], ['servers/add']]],
  stacks: ['Stacks', [['stacks'], ['stacks/new'], ['stacks/repository'], ['stacks/updates']]],
  settings: ['Instellingen', [['settings','Alle instellingen'], ...['general','access','infrastructure','applications','monitoring'].map(key => ['settings/category/'+key])]],
};
const settingsCategoryByPage = Object.fromEntries(Object.entries({
  general:['general','branding','email'], access:['authentik'],
  infrastructure:['proxmox','ansible','inventory','system'], applications:['gitlab','coolify','databases','routing'],
  monitoring:['zabbix','monitoring'],
}).flatMap(([category,pages]) => pages.map(page => ['settings/'+page,'settings/category/'+category])));
const iconPaths = {
  grid: 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
  server: 'M4 3h16v7H4z M4 14h16v7H4z M7 6.5h.01 M7 17.5h.01 M11 6.5h6 M11 17.5h6',
  plus: 'M12 4v16 M4 12h16', layers: 'm12 3 10 5-10 5L2 8z M2 12l10 5 10-5 M2 16l10 5 10-5',
  box: 'm12 3 9 5v9l-9 5-9-5V8z M3 8l9 5 9-5 M12 13v9 M7.5 5.5l9 5',
  activity: 'M3 12h4l3-8 4 16 3-8h4', git: 'M6 3v12 M6 9c8 0 12 0 12 6 M4 3h4v4H4z M4 17h4v4H4z M16 17h4v4h-4z',
  shield: 'm12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6z m-4 9 3 3 5-6',
  settings: 'M9 3h6l1 4 4 1v7l-4 1-1 5H9l-1-5-4-1V8l4-1z M9 12a3 3 0 1 0 6 0 3 3 0 0 0-6 0',
  list: 'M8 5h12 M8 12h12 M8 19h12 M3 5h.01 M3 12h.01 M3 19h.01',
  user: 'M8 7a4 4 0 1 0 8 0 4 4 0 0 0-8 0 M4 21v-2a8 8 0 0 1 16 0v2',
  back: 'M19 12H5 M11 6l-6 6 6 6', copy: 'M8 8h12v12H8z M4 16V4h12', external: 'M13 5h6v6 M19 5l-9 9 M10 5H5v14h14v-5', refresh: 'M20 10a8 8 0 1 0 0 5 M20 4v6h-6', file: 'M6 3h8l4 4v14H6z M14 3v5h4 M9 12h6 M9 16h6', play: 'M8 5l12 7-12 7z', stop: 'M6 6h12v12H6z', arrow: 'M5 12h14 M13 6l6 6-6 6', logout: 'M9 3H4v18h5 M11 12h10 M17 8l4 4-4 4',
};
function icon(name) {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  for (const [key, value] of Object.entries({ viewBox: '0 0 24 24', width: '18', height: '18', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.6', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' })) svg.setAttribute(key, value);
  const path = document.createElementNS('http://www.w3.org/2000/svg', 'path'); path.setAttribute('d', iconPaths[name] || iconPaths.grid); svg.append(path); return svg;
}
function node(tag, text, className) { const element = document.createElement(tag); if (text !== undefined) element.textContent = text; if (className) element.className = className; return element; }
function append(parent, ...children) { parent.append(...children.filter(Boolean)); return parent; }
function button(text, action, className = '') {
  const element = node('button', text, className);
  element.type = 'button';
  element.addEventListener('click', async () => { element.disabled = true; element.setAttribute('aria-busy','true'); try {
    const routes = new Map([[servers, 'servers'], [gitlab, 'gitlab'], [provisionPage, 'provision'], [templatesPage, 'templates'], [settings, 'settings'], [audit, 'audit']]);
    if (routes.has(action)) await navigate(routes.get(action)); else await action();
  } catch (error) { if (error.name !== 'AbortError') notice(error.message); } finally { element.disabled = false; element.removeAttribute('aria-busy'); } });
  return element;
}
function notice(text) { clearTimeout(noticeTimer); const element = document.querySelector('#notice'); element.setAttribute('role','status'); element.setAttribute('aria-live','polite'); element.textContent = text; element.style.display = 'block'; noticeTimer=setTimeout(() => { element.style.display = 'none'; }, 7000); }
async function api(path, method = 'GET', data, {keepOnNavigation = false, signal} = {}) {
  if(redirectingToLogin) throw new DOMException('Opnieuw aanmelden','AbortError');
  const token = renderToken;
  const multipart = data instanceof FormData;
  const response = await fetch(`${base}/api${path}`, { method, signal, credentials: 'same-origin', headers: { 'Accept': 'application/json', ...(!multipart ? {'Content-Type':'application/json'} : {}), 'X-CSRF-Token': me?.csrf || '' }, body: multipart ? data : data === undefined ? undefined : JSON.stringify(data) });
  if(response.status===401 || response.status===419) {
    if(!redirectingToLogin) {
      redirectingToLogin=true; me=null; renderToken++; clearTimeout(refreshTimer);
      location.replace('/login');
    }
    throw new DOMException('Sessie verlopen; opnieuw aanmelden','AbortError');
  }
  const value = await response.json().catch(error => {
    if (response.ok) throw error;
    return {};
  });
  if (method === 'GET' && !keepOnNavigation && token !== renderToken) throw new DOMException('Pagina gewijzigd', 'AbortError');
  if (!response.ok) throw Object.assign(new Error(value?.error || value?.message || `Actie mislukt (HTTP ${response.status}).`), {status:response.status});
  return value;
}
function field(form, label, value = '', type = 'text') { const element = node(type === 'textarea' ? 'textarea' : 'input'); element.id = 'olympra-field-' + (++fieldCounter); if(type !== 'textarea') element.type = type; element.value = value; element.autocomplete = type === 'password' ? 'off' : 'on'; const caption = node('label', label); caption.htmlFor = element.id; form.append(type === 'checkbox' ? append(node('div', undefined, 'field check'), element, caption) : append(node('div', undefined, 'field'), caption, element)); return element; }
function panel(title) { return append(node('section', undefined, 'panel'), node('h2', title)); }
function table(headers, rows) { const element = node('table'); const head = node('tr'); headers.forEach(x => {const th=node('th',x);th.scope='col';head.append(th)}); element.append(append(node('thead'), head)); const body = node('tbody'); rows.forEach(row => { const tr = node('tr'); row.forEach((x,index) => { const cell = node('td'); cell.dataset.label = headers[index]; if (x instanceof Node) cell.append(x); else cell.textContent = String(x ?? ''); tr.append(cell); }); body.append(tr); }); if (!rows.length) {const cell=node('td','Geen gegevens beschikbaar.','muted');cell.colSpan=headers.length;body.append(append(node('tr'),cell));} element.append(body); return append(node('div', undefined, 'scroll'), element); }
function clear(title, subtitle, page = activePage) {
  unmountStatus?.();
  unmountStatus = undefined;
  root.querySelectorAll('dialog[open]').forEach(dialog=>dialog.close());clearTimeout(refreshTimer); clearTimeout(monitoringTimer);clearTimeout(userStatusTimer);clearTimeout(serverInventoryTimer); previewUrls.forEach(url=>URL.revokeObjectURL(url)); previewUrls=[]; renderToken++; activePage = page;
  const info = pageInfo[page] || pageInfo.servers;
  document.title = `${title} · ${me?.name || 'Olympra'}`;
  const breadcrumbGroup = document.querySelector('#breadcrumb-group');
  if (page.startsWith('settings/')) {
    breadcrumbGroup.replaceChildren(routeLink('settings', 'Instellingen', 'breadcrumb-parent'));
  } else {
    breadcrumbGroup.textContent = info[1];
  }
  document.querySelector('#breadcrumb-page').textContent = title;
  updateNavigation(page);
  const heading = append(node('div', undefined, 'page-heading'), append(node('div'), node('div', info[1], 'eyebrow'), node('h1', title), subtitle ? node('p', subtitle) : null));
  if (settingsCategoryByPage[page]) {
    const category = settingsCategoryByPage[page];
    heading.append(routeLink(category, '← '+pageInfo[category][0], 'button settings-parent'));
  }
  root.replaceChildren(heading);
}
function lines(value) { return value.split(',').map(x => x.trim()).filter(Boolean); }
function routeLink(page, text, className = '') { const link = node('a', text ?? pageInfo[page]?.[0] ?? page, className); link.href = '#'+page; return link; }
function updateNavigation(page) {
  const active = settingsCategoryByPage[page] || page;
  for (const link of nav.querySelectorAll('a[data-page]')) {
    if (link.dataset.page === active) link.setAttribute('aria-current', active === page ? 'page' : 'location');
    else link.removeAttribute('aria-current');
  }
  for (const group of nav.querySelectorAll('.nav-submenu')) {
    const selected = Boolean(group.querySelector('[aria-current]'));
    group.classList.toggle('nav-submenu-active', selected);
    if (selected) group.open = true;
  }
}
function setMenu(open) {
  const mobile = matchMedia('(max-width: 850px)').matches;
  document.querySelector('#olympra-workspace').classList.toggle('menu-open', open && mobile);
  document.querySelector('#menu-toggle').setAttribute('aria-expanded', String(open && mobile));
  document.querySelector('#sidebar-shade').hidden = !(open && mobile);
  document.querySelector('#hub-sidebar').inert = mobile && !open;
  document.querySelector('.hub-main').inert = mobile && open;
}
async function navigate(page) { setMenu(false); if (location.hash.slice(1) === page) await renderRoute(); else location.hash = page; }
function canOpenPage(page) {
  const info = pageInfo[page];
  return Boolean(info && (!info[3] || me.actor.role === 'admin'));
}
async function renderRoute() {
  if (!me || me.enrolling) return;
  setMenu(false);
  const route = location.hash.slice(1) || 'dashboard';
  if (route === 'stacks/gitlab') { location.replace('#stacks/repository'); return; }
  try {
    if (route.startsWith('proxmox/')) { await proxmoxGuestPage(route.slice(8)); return; }
    if (route.startsWith('users/')) { await userPage(route.slice(6)); return; }
    if (route.startsWith('stack/')) { await stackPage(route.slice(6)); return; }
    if (route.startsWith('server/')) {
      const [id, tab] = route.slice(7).split('/');
      await serverPage(decodeURIComponent(id), tab === 'coolify' ? tab : null);
      return;
    }
    if (route.startsWith('account/')) { await accountPage(route.slice(8)); return; }
    const info = pageInfo[route];
    if (!canOpenPage(route)) { await dashboard(); return; }
    if (route.startsWith('settings/category/')) { await settings('', route.split('/')[2]); return; }
    if (route.startsWith('stacks/')) { await stacksPage(route); return; }
    if (route === 'servers/add') { await servers(true); return; }
    const views = { dashboard, status: statusPage, stacks: stacksPage, servers, provision: provisionPage, templates: templatesPage, applications: applicationsPage, deployments: deploymentsPage, 'active-tasks': activeTasksPage, gitlab, settings, users: usersPage, groups: groupsPage, audit, account: accountPage };
    if(route==='settings/routing')await routingSettingsPage(); else if(route==='settings/coolify')await coolifySettingsPage(); else if(route==='settings/system')await systemPathsPage(); else if(route==='settings/zabbix')await zabbixSettingsPage(); else if(route==='settings/inventory')await inventorySettingsPage(); else if (route === 'settings/ansible') await ansibleSettingsPage(); else if (route === 'settings/monitoring') await monitoringPage(); else if (route === 'settings/branding') await brandingPage(); else if (route.startsWith('settings/')) await settings(route.split('/')[1]); else await views[route]();
  } catch (error) { if (error.name !== 'AbortError') { clear('Pagina niet beschikbaar', error.message, route); root.append(button('Opnieuw proberen', renderRoute)); } }
}
async function session(render = true) {
  me = await api('/me');
  document.querySelector('.brand').textContent = me.name;
  nav.replaceChildren();
  if (!me.actor) { location.href = '/login'; return; }
  if (me.mandatoryMfa && me.actor.sub !== 'local:breakglass' && !me.actor.mfaEnabled) {
    me.enrolling=true;
    clear('Beveilig je account','Stel je authenticator in om Olympra te openen.','account');
    const card=panel('Tweestapsverificatie'), content=node('div',undefined,'account-mfa');
    card.classList.add('settings-form');
    renderAccountMfa(content,me.actor);
    card.append(content,button('Uitloggen',async()=>{await api('/logout','POST',{});location.href='/login';}));
    root.append(card);
    return;
  }
  const groups = [['Werkruimte', ['dashboard', 'status', 'deployments']], ['Infrastructuur', ['servers', 'templates']], ['Applicaties', ['stacks','applications']], ['Beheer', ['users', 'groups', 'settings', 'audit']]];
  for (const [label, pages] of groups) {
    const allowed = pages.filter(canOpenPage); if (!allowed.length) continue;
    const section = append(node('div', undefined, 'nav-group'), node('p', label, 'nav-group-label'));
    const linkFor = (page, label, nested = false) => {
      const link = routeLink(page, '', nested ? 'nav-link nav-child' : 'nav-link');
      if (!nested) link.append(icon(pageInfo[page][2]));
      link.append(node('span', label || pageInfo[page][0]));
      link.dataset.page = page;
      return link;
    };
    for (const page of allowed) {
      const menu = submenuGroups[page];
      if (!menu) { section.append(linkFor(page)); continue; }
      const [title, entries] = menu;
      const summary = append(node('summary', undefined, 'nav-link'), icon(pageInfo[page][2]), node('span', title));
      const children = entries.filter(([key]) => canOpenPage(key));
      if (children.length === 1) { section.append(linkFor(children[0][0], title)); continue; }
      section.append(append(node('details', undefined, 'nav-submenu'), summary,
        append(node('div', undefined, 'nav-children'), ...children.map(([key, label]) => linkFor(key, label, true)))));
    }
    nav.append(section);
  }
  updateNavigation(activePage);
  const initials = me.actor.name.split(' ').filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase();
  const role = roleLabels[me.actor.role];
  const actions = document.querySelector('#topbar-actions'); actions.replaceChildren();
  const menu = node('details', undefined, 'account-menu');
  const summary = node('summary'); summary.setAttribute('aria-label', 'Accountmenu');
  summary.append(node('span', initials, 'avatar')); menu.append(summary);
  const content = node('div', undefined, 'account-dropdown');
  content.append(node('strong', me.actor.name), node('small', role), routeLink('account', 'Mijn account'));
  content.append(button('Uitloggen', async () => { await api('/logout', 'POST', {}); location.href='/login'; }, 'logout-link'));
  menu.append(content); actions.append(menu);
  content.addEventListener('click', event => { if(event.target.closest('a')) menu.open=false; });
  document.querySelector('#hub-footer-name').textContent=me.name;
  applyBranding(me.branding);
  if (render) await renderRoute();
}
function emptyState(title, text, symbol = 'server') { return append(node('div', undefined, 'empty-state'), icon(symbol), node('h3', title), node('p', text)); }
function taskStatusLabel(state) {
  const labels = { queued: 'Wachtend', running: 'Bezig', submitted: 'Wordt gedeployd', unconfirmed: 'Onbevestigd', succeeded: 'Gereed', failed: 'Mislukt', interrupted: 'Onderbroken', superseded: 'Overgeslagen', cancelled: 'Geannuleerd' };
  return labels[state] || state || 'Onbekend';
}
function statusTag(state) {
  return node('span', taskStatusLabel(state), 'tag task-status '+(['failed','interrupted'].includes(state)?'task-failed':state==='succeeded'?'task-success':['queued','running','submitted','unconfirmed'].includes(state)?'task-progress':'neutral'));
}
function listFilter(parent,title,rows,matches,draw) {
  const toolbar=node('div',undefined,'list-toolbar'),search=field(toolbar,title,'','search'),count=node('span','','muted'),content=node('div');
  content.className='compact-records';
  search.placeholder='Zoeken…';count.setAttribute('aria-live','polite');toolbar.append(count);parent.append(toolbar,content);
  let current=rows;
  const refresh=()=>{const query=search.value.trim().toLocaleLowerCase('nl-NL');const filtered=current.filter(row=>!query||matches(row).toLocaleLowerCase('nl-NL').includes(query));count.textContent=filtered.length+' van '+current.length+' resultaten';content.replaceChildren(draw(filtered));};
  search.addEventListener('input',refresh);refresh();return {update:rows=>{current=rows;refresh();}};
}
function taskLabel(action){return ({deploy:'Deployment','registry-image':'Docker-image bijwerken',inventory:'Inventarisatie','coolify:start':'Starten','coolify:stop':'Stoppen','coolify:restart':'Herstarten','ansible:prepare':'Initialiseren','ansible:access':'SSH en sudo','ansible:software':'Softwareprofiel','ansible:update':'VM-updates'})[action]||action;}
function refreshWhileVisible(anchor,callback,delay=15000){
  async function refresh(){if(!anchor.isConnected)return;try{if(!document.hidden)await callback();}catch(error){if(anchor.isConnected&&error.name!=='AbortError')anchor.dataset.refreshError='true';}finally{if(anchor.isConnected)setTimeout(refresh,delay);}}
  setTimeout(refresh,delay);
}
function shortcut(title, text, symbol, page) {
  const link = routeLink(page, '', 'shortcut'); link.append(icon(symbol), append(node('span'), node('strong', title), node('small', text)), node('span', '↗', 'arrow')); return link;
}
async function dashboard() {
  clear('Overzicht', '', 'dashboard');
  window.scrollTo(0,0);
  const title = root.querySelector('.page-heading h1');
  const status = node('span','Status ophalen…','home-hero-status');
  const hero = append(node('section',undefined,'hero home-hero'),append(node('div',undefined,'hero-copy'),status,title,
    append(node('div',undefined,'form-actions'),routeLink('stacks','Stacks openen','button primary'),
      me.actor.role === 'admin' ? routeLink('provision','Nieuwe VM','button') : routeLink('servers','Servers openen','button'))));
  root.replaceChildren(hero);
  const metrics = node('div',undefined,'home-metrics');
  const values = new Map();
  for (const [page,label,symbol] of [['servers','Servers','server'],['stacks','Stacks','layers'],['active-tasks','Actieve taken','activity'],['status','Monitors online','shield']]) {
    const value = node('strong','—','stat-value');
    values.set(page,value);
    metrics.append(append(routeLink(page,'','stat-card'),icon(symbol),node('span',label,'stat-label'),value));
  }
  root.append(metrics);

  function overviewPanel(title, route, label) {
    const body = node('div',undefined,'home-list');
    const section = append(panel(title),body);
    const heading = section.querySelector('h2');
    section.prepend(append(node('div',undefined,'section-heading'),heading,routeLink(route,label,'text-link')));
    body.append(node('p','Ophalen…','muted'));
    return {section,body};
  }
  const health = overviewPanel('Beschikbaarheid','status','Status openen');
  const servers = overviewPanel('Servers','servers','Alle servers');
  const tasks = overviewPanel('Recente taken','deployments','Alle taken');
  const infra = append(node('div',undefined,'home-infra'),health.section,servers.section);
  root.append(append(node('div',undefined,'home-dashboard-layout'),infra,tasks.section));

  const taskBody = tasks.body;
  let monitoringHeadline = 'Status ophalen…';
  let failedJobs = 0;
  let monitoringTone = 'pending';
  function drawHeadline() {
    status.dataset.tone = failedJobs ? 'attention' : monitoringTone;
    status.textContent = [monitoringHeadline, failedJobs ? failedJobs+' '+(failedJobs===1?'recente taak mislukt':'recente taken mislukt') : ''].filter(Boolean).join(' · ');
  }
  async function loadOverview() {
    const data = await api('/overview?summary=1');
    if (!hero.isConnected) return;
    document.querySelector('#hub-footer-version').textContent = [data.version && 'Portal '+data.version,data.build && 'Build '+data.build].filter(Boolean).join(' · ');
    for (const [key,value] of [['servers',data.counts.servers],['stacks',data.counts.stacks],['active-tasks',data.counts.activeJobs]]) {
      values.get(key).textContent = value ?? '—';
    }
    const names = new Map(data.servers.map(server => [server.id,server.name]));
    const jobs = [...data.jobs,...(data.managementRuns || [])].sort((a,b) => b.created.localeCompare(a.created)).slice(0,5);
    failedJobs = jobs.filter(job => ['failed','interrupted','unconfirmed'].includes(job.state) && Date.now()-Date.parse(job.created)<86400000).length;
    drawHeadline();
    const priority = job => ['failed','interrupted','unconfirmed'].includes(job.state) && Date.now()-Date.parse(job.created)<86400000 ? 0 : 1;
    jobs.sort((a,b) => priority(a)-priority(b));
    taskBody.replaceChildren(...(jobs.length ? jobs.map(job => append(node('div',undefined,'home-list-row'),
      append(node('span',undefined,'home-row-icon'),icon('activity')),
      append(node('div'), node('strong',taskLabel(job.action)),node('small',[job.server || names.get(job.serverId),new Date(job.created).toLocaleTimeString('nl-NL',{hour:'2-digit',minute:'2-digit'})].filter(Boolean).join(' · '),'muted')),
      statusTag(job.state))) : [node('p','Nog geen taken.','muted')]));
    servers.body.replaceChildren(...(data.servers.length ? data.servers.slice(0,4).map(server => {
      const row = routeLink('server/'+encodeURIComponent(server.id),'','home-list-row');
      return append(row,append(node('span',undefined,'home-row-icon'),icon('server')),
        append(node('div'),node('strong',server.name),node('small',server.host,'muted')),icon('arrow'));
    }) : [node('p','Er zijn nog geen servers aan je account gekoppeld.','muted')]));
  }
  async function loadHealth() {
    let data;
    try {
      data = await api('/monitoring?summary=1');
    } catch (error) {
      if (error.name === 'AbortError' || !hero.isConnected) throw error;
      // The status page can still be available when the summary request fails.
      data = await api('/monitoring');
    }
    if (!hero.isConnected) return;
    const total = Object.values(data.counts).reduce((sum,value) => sum+value,0);
    const offline = data.counts.down || 0;
    const up = data.counts.up || 0;
    values.get('status').textContent = data.configured && data.healthy && total ? up+'/'+total : '—';
    monitoringTone = offline || (data.configured && !data.healthy) ? 'attention' : (data.healthy && total && up === total ? 'healthy' : 'pending');
    monitoringHeadline = !data.configured ? 'Monitoring niet gekoppeld' : !data.healthy ? 'Monitoring niet actueel'
      : offline ? offline+' '+(offline===1?'monitor offline':'monitors offline') : total ? up+' van '+total+' monitors online' : 'Geen monitors gekoppeld';
    drawHeadline();
    const rows = data.healthy ? Object.values(data.monitors ?? {}).filter(row => row.state === 'down' || !row.state).slice(0,4) : [];
    health.body.replaceChildren(...(rows.length ? rows.map(monitor => {
      const href = monitor.applicationId ? 'stack/'+encodeURIComponent(monitor.applicationId)
        : monitor.serverId ? 'server/'+encodeURIComponent(monitor.serverId) : 'status';
      return append(routeLink(href,'','home-list-row'),append(node('span',undefined,'home-row-icon'),icon('activity')),
        node('strong',monitor.name),node('span','Offline','monitor-state down'));
    }) : [node('p',monitoringHeadline,'muted')]));
  }
  const refreshOverview = async () => {
    try { await loadOverview(); }
    catch (error) {
      if (hero.isConnected && error.name !== 'AbortError') taskBody.replaceChildren(node('p','Overzicht kon niet worden opgehaald.','monitoring-warning'),button('Opnieuw proberen',refreshOverview));
    }
  };
  const refreshHealth = async () => {
    try { await loadHealth(); }
    catch (error) {
      if (!hero.isConnected || error.name === 'AbortError') return;
      values.get('status').textContent = '—';
      monitoringHeadline = 'Monitorstatus ophalen mislukt';
      monitoringTone = 'attention';
      drawHeadline();
      health.body.replaceChildren(node('p',monitoringHeadline,'monitoring-warning'),button('Opnieuw proberen',refreshHealth));
    }
  };
  void refreshOverview();
  void refreshHealth();
  refreshWhileVisible(hero, () => Promise.all([refreshOverview(),refreshHealth()]), 30000);
}

async function statusPage() {
  clear('Status', '', 'status');
  root.querySelector('.page-heading').classList.add('status-heading');
  const monitoring = node('div', undefined, 'status-dashboard');
  monitoring.append(node('p', 'Metingen ophalen…', 'muted'));
  root.append(monitoring);
  try {
    const { mountStatus } = await import(root.dataset.statusModule);
    if (!monitoring.isConnected) return;
    unmountStatus = mountStatus(monitoring, {
      load: () => api('/monitoring'),
      canConfigure: me.actor.role === 'admin',
      renderChart: renderKumaChart,
    });
  } catch {
    if (monitoring.isConnected) await loadKumaDashboard(monitoring);
  }
}

function refreshDockerCounts(anchor, render) {
  async function refresh() {
    if (!anchor.isConnected) return;
    if (!document.hidden) {
      try {
        const latest = await api('/overview/docker-counts');
        if (anchor.isConnected) render(latest);
      } catch (error) {
        if (error.name !== 'AbortError' && anchor.isConnected) render(null);
      }
    }
    if (anchor.isConnected) setTimeout(refresh, 30000);
  }
  setTimeout(refresh, 30000);
}

async function servers(addExisting = false) {
  if (addExisting) {
    clear('Bestaande VM toevoegen', '', 'servers/add');
    const cluster = panel('VM’s op Proxmox');
    root.append(cluster, append(node('details'), node('summary', 'Server handmatig toevoegen'), serverForm()));
    await loadProxmoxInventory(cluster);
    return;
  }
  clear(me.actor.role==='admin' ? 'Servers' : 'Mijn servers', '', 'servers');
  if (me.actor.role === 'admin') root.querySelector('.page-heading').append(routeLink('provision', 'Nieuwe VM', 'button primary'));
  const data=await api('/overview');
  const managed=panel('Beheerde servers');
  const grid=node('div',undefined,'managed-server-list');
  const counts=new Map(),monitorLabels=new Map();
  const stackCounts=new Map();
  for(const app of data.applications||[])if(app.engine==='coolify')stackCounts.set(app.serverId,(stackCounts.get(app.serverId)||0)+1);
  const toolbar=node('div',undefined,'list-toolbar');const search=field(toolbar,'Zoek op naam of IP-adres',searchQuery,'search');
  const serverCount=node('span','','muted');toolbar.append(serverCount);managed.append(toolbar,grid);
  const cards=new Map();
  for(const server of data.servers){
    const card=routeLink('server/'+encodeURIComponent(server.id),'','managed-server-row dashboard-server-link');
    const identity=append(node('div',undefined,'managed-server-identity'),append(node('span',undefined,'server-symbol'),icon('server')),append(node('div'),node('strong',server.name),node('small',server.host+':'+server.port)));
    const count=node('span',server.containerCount==null?'Docker-telling onbekend':server.containerCount+' containers');counts.set(server.id,count);
    const monitor=node('span','Monitoring onbekend','tag neutral');monitorLabels.set(server.id,monitor);
    const kind=server.isHub?'Hub':server.databaseHost?'Databasehost':'Server';
    const details=append(node('div',undefined,'server-card-status'),node('span',kind,'tag neutral'),monitor,node('span',server.observedAt?'Inventaris beschikbaar':'Nog geen inventaris',server.observedAt?'tag':'tag neutral'));
    card.append(identity,details,append(node('span',undefined,'managed-server-meta'),count,document.createTextNode(' · '+(stackCounts.get(server.id)||0)+' zichtbare stacks')));cards.set(server.id,card);
  }
  function draw(){const query=search.value.trim().toLowerCase();const rows=data.servers.filter(server=>[server.name,server.host].join(' ').toLowerCase().includes(query));grid.replaceChildren();serverCount.textContent=rows.length+' van '+data.servers.length+' beheerde servers';for(const [label,test] of [['Olympra-hub',server=>server.isHub],['Databasehosts',server=>!server.isHub&&server.databaseHost],['Overige beheerde servers',server=>!server.isHub&&!server.databaseHost]]){const group=rows.filter(test);if(group.length)grid.append(node('h3',label,'managed-server-group-title'),...group.map(server=>cards.get(server.id)));}if(!rows.length)grid.append(emptyState('Geen servers gevonden','Pas je zoekterm aan of laat een beheerder een server koppelen.'));}
  search.addEventListener('input',draw);draw();
  const metric=node('div',undefined,'workspace-metrics server-summary-metrics');
  for(const [label,value,symbol] of [['Beheerde servers',data.servers.length,'server'],['Zichtbare stacks',data.counts.stacks??[...stackCounts.values()].reduce((a,b)=>a+b,0),'layers'],['Inventaris beschikbaar',data.servers.filter(s=>s.observedAt).length,'activity']])metric.append(append(node('div',undefined,'stat-card'),icon(symbol),append(node('span'),node('strong',value,'stat-value'),node('span',label))));
  root.append(metric);
  if(me.actor.role==='admin'){
    const nav=node('div',undefined,'stack-view-navigation server-inventory-tabs'),cluster=panel("VM's op Proxmox");
    const views=[managed,cluster];let loaded=false;
    const buttons=['Beheerde servers','Proxmox-inventaris'].map((label,index)=>button(label,()=>show(index)));
    function show(index){views.forEach((view,i)=>{view.hidden=i!==index;buttons[i].setAttribute('aria-pressed',String(i===index));});if(index===1&&!loaded){loaded=true;loadProxmoxInventory(cluster);}}
    nav.setAttribute('role','group');nav.setAttribute('aria-label','Serveroverzicht');nav.append(...buttons);root.append(nav,managed,cluster);show(0);
  }else root.append(managed);
  if(counts.size)refreshDockerCounts(grid,latest=>{const values=new Map(latest?.servers.map(server=>[server.id,server.containerCount]));for(const [id,count] of counts){const value=values.get(id);count.textContent=value==null?'Docker-telling onbekend':value+' containers';}});
  async function refreshMonitoring(){try{const result=await api('/monitoring');if(!grid.isConnected)return;for(const [id,label] of monitorLabels){const rows=(result.monitors||[]).filter(m=>!m.applicationId&&m.serverId===id);const states=rows.map(m=>m.state);const state=['down','unknown','pending','maintenance','paused','up'].find(s=>states.includes(s));label.textContent=state?kumaStateLabels[state]:'Geen monitor';label.className=state==='up'?'tag':state==='down'?'tag task-status task-failed':'tag neutral';}}catch(error){if(error.name!=='AbortError')for(const label of monitorLabels.values()){label.textContent='Monitoring onbekend';label.className='tag neutral';}}}
  refreshMonitoring();refreshWhileVisible(grid,refreshMonitoring,30000);
}
async function loadProxmoxInventory(container, compact=false) {
  const title=compact ? 'Proxmox-omgeving' : 'VM’s op Proxmox';
  container.replaceChildren(node('h2',title),node('p','Proxmox-resources ophalen…','muted'));
  try {
    const data=await api('/proxmox/inventory'); if(!container.isConnected) return;
    const refresh = button('Vernieuwen', () => loadProxmoxInventory(container, compact));
    const header = append(node('div', undefined, 'section-heading'), node('h2', title));
    if (compact && data.configured) {
      header.append(routeLink('servers', 'VM’s op Proxmox', 'text-link'));
    } else if (!compact) {
      header.append(refresh);
    }
    container.replaceChildren(header);
    if(!data.configured) { container.append(node('p','Koppel Proxmox om bestaande VM’s en hun status te bekijken.'),routeLink('settings/proxmox','Proxmox instellen →','text-link')); return; }
    const summary = node('div', undefined, compact ? 'monitoring-counts' : 'proxmox-summary');
    for (const [value, label, tone] of [[data.nodes.length, 'Nodes', ''], [data.counts.vms, 'VM’s', ''],
      [data.counts.containers, 'LXC-containers', ''], [data.counts.running, 'Draaiend', 'up']]) {
      summary.append(append(node('div', undefined, compact ? ['monitoring-count', tone].filter(Boolean).join(' ') : undefined),
        node('strong', value), node(compact ? 'span' : 'small', label)));
    }
    const observedAt = new Date(data.observedAt);
    const timestamp = node('p', compact ? `Bijgewerkt om ${observedAt.toLocaleTimeString('nl-NL')}` : `Live opgehaald: ${observedAt.toLocaleString('nl-NL')}. Templates staan bij Templates.`, 'muted');
    if (compact) timestamp.title = observedAt.toLocaleString('nl-NL');
    container.append(summary, timestamp);
    if (compact) return;
    container.append(node('p','VM-status en resources komen rechtstreeks uit Proxmox. Docker, software en deployments vragen daarnaast een geregistreerde SSH-verbinding met de Olympra-targethelper.','muted'));
    const filters=node('div',undefined,'inventory-filters');
    const status=node('select'); status.setAttribute('aria-label','Proxmox-status');
    for(const [value,label] of [['','Alle statussen'],['running','Draaiend'],['stopped','Gestopt']]) { const option=node('option',label); option.value=value; status.append(option); }
    const target=node('select'); target.setAttribute('aria-label','Proxmox-nodefilter'); const all=node('option','Alle nodes'); all.value='';target.append(all);
    for(const name of [...new Set([...data.nodes.map(row=>row.name),...data.guests.map(row=>row.node)])].sort()) {const option=node('option',name);option.value=name;target.append(option);}
    const query=field(filters,'Zoek VM, ID of node',searchQuery,'search');filters.append(status,target);container.append(filters);const listing=node('div');container.append(listing);
    const memory=value=>value==null ? '—' : (value/(1024**3)).toLocaleString('nl-NL',{maximumFractionDigits:1})+' GiB';
    function draw() {
      const rows=data.guests.filter(vm=>(!status.value || vm.status===status.value) && (!target.value || vm.node===target.value) && (!query.value || `${vm.name} ${vm.vmid} ${vm.node}`.toLowerCase().includes(query.value.toLowerCase())));
      listing.replaceChildren(rows.length ? table(['VMID','Naam','Type','Node','Status','Olympra','vCPU','RAM in gebruik / toegewezen'],rows.map(vm=>[vm.vmid,button(vm.name,()=>vm.serverId?serverPage(vm.serverId):navigate('proxmox/'+vm.vmid)),vm.type==='lxc'?'LXC':'VM',vm.node,node('span',({running:'Draaiend',stopped:'Gestopt',paused:'Gepauzeerd',unknown:'Onbekend'})[vm.status] || vm.status,vm.status==='running'?'tag':'tag neutral'),node('span',vm.serverId?'Beheerd':'Niet gekoppeld',vm.serverId?'tag':'tag neutral'),vm.cpus ?? '—',memory(vm.memory)+' / '+memory(vm.maxMemory)])) : emptyState('Geen VM’s gevonden',data.guests.length ? 'Pas je zoekterm of filters aan.' : 'Het token ziet geen VM’s. Controleer de Proxmox-rechten.'));
    }
    status.addEventListener('change',draw);target.addEventListener('change',draw);query.addEventListener('input',draw);draw();
  } catch(error) {
    if(error.name==='AbortError' || !container.isConnected) return;
    container.replaceChildren(node('h2',title),node('p','Proxmox-overzicht niet beschikbaar: '+error.message),button('Opnieuw ophalen',()=>loadProxmoxInventory(container,compact)),routeLink('settings/proxmox','Koppeling controleren →','text-link'));
  }
}
function serverForm(existing) {
  const form = panel(existing ? 'Server en toegang bewerken' : 'Server toevoegen');
  const name = field(form, 'Naam', existing?.name);
  const host = field(form, 'SSH-hostnaam of IP', existing?.host);
  const port = field(form, 'SSH-poort', existing?.port || 22, 'number');
  const user = field(form, 'Deployaccount (rootless)', existing?.sshUser || 'olympra-apps');
  const groups = field(form, 'Toegestane Olympra-groepen, kommagescheiden', existing?.groups.join(', ') || '');
  const subjects = field(form, 'Toegestane account-ID’s, kommagescheiden', existing?.subjects.join(', ') || '');
  form.append(node('p', 'SSH-hostkey en targethelper moeten vooraf op de server zijn ingericht. De Super user wijst servers toe. Beheerders beheren hun toegewezen servers; Gebruikers kunnen deze alleen bekijken.', 'muted'));
  form.append(button('Opslaan', async () => {
    await api(existing ? `/servers/${existing.id}` : '/servers', existing ? 'PUT' : 'POST', { name: name.value, host: host.value, port: Number(port.value), sshUser: user.value, groups: lines(groups.value), subjects: lines(subjects.value) });
    notice('Server opgeslagen.'); await servers();
  }, 'primary'));
  return form;
}
async function serverPage(id, tab = null) {
  if (id !== selectedServer) currentServerTab = tab || 'overview'; else if (tab) currentServerTab = tab;
  selectedServer = id;
  const serverHash = '#server/'+encodeURIComponent(id);
  if (location.hash !== serverHash && location.hash !== serverHash+'/coolify') history.pushState(null, '', serverHash);
  clear('Server laden…', 'De inventaris en applicaties worden opgehaald.', 'servers');
  const data = await api(`/servers/${id}`);
  const inventoryTime=data.snapshot?.observedAt?new Date(data.snapshot.observedAt).toLocaleString('nl-NL',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}):'nog niet opgehaald';
  clear(data.server.name, `${data.server.host} · Inventaris ${inventoryTime}`, 'servers');
  const heading=root.querySelector('.page-heading');heading.classList.add('server-heading');
  let refreshInventory,inventoryButton;
  if (data.canInventory ?? data.deploy){inventoryButton=button('Inventaris vernieuwen',()=>refreshInventory(true));inventoryButton.disabled=true;}
  const inventoryStatus=node('small',undefined,'server-inventory-status');heading.firstElementChild.append(inventoryStatus);
  const summary=node('p',data.snapshot?.observedAt ? `${data.snapshot.containers?.length || 0} applicatiecontainers · ${data.snapshot.packages?.length || 0} ${(data.snapshot.packages?.length===1) ? 'pakket' : 'pakketten'} · ${data.snapshot.services?.length || 0} ${(data.snapshot.services?.length===1) ? 'service' : 'services'}` : 'Inventaris nog niet beschikbaar; aantallen volgen na het ophalen.', 'muted'); summary.hidden=true;root.append(summary);
  const stacks = data.apps.filter(app => app.engine === 'coolify');
  const overview = serverOverview(id, data, tab => {
    selectTab(tab);
    menu.focus();
  });
  root.append(overview);
  const stackShortcut = data.server.isHub && !stacks.length
    ? routeLink('stacks', 'Stacks op deploymenthosts →', 'button')
    : button('Stacks op deze server ('+stacks.length+')', () => selectTab('coolify'));
  stackShortcut.dataset.stacksShortcut = '';
  const health = overview.querySelector('.server-health-card');
  let databaseAdminLink;
  if (data.server.databaseHost) {
    const engine = data.server.databaseEngine ?? 'postgresql';
    const environment = data.server.environment;
    health.append(node('p', ['Databasehost', databaseEngineLabels[engine], vmEnvironmentLabels[environment]].filter(Boolean).join(' · '), 'tag'));
    const privateAddress = /^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)[\d.]+$/.test(data.server.host);
    if (engine === 'mariadb') {
      health.append(node('p', `MariaDB op ${privateAddress ? data.server.host : '127.0.0.1'}:3306 · database en gebruiker olympra.`, 'muted'));
      databaseAdminLink = node('a', 'Adminer openen ↗', 'button');
      databaseAdminLink.href = `http://${privateAddress ? data.server.host : '127.0.0.1'}:8080/`;
      if (!privateAddress) health.append(node('p', 'Open Adminer via een SSH-tunnel naar poort 8080 op deze VM.', 'muted'));
    } else if (['test', 'all'].includes(environment) && privateAddress) {
      databaseAdminLink = node('a', 'pgAdmin openen ↗', 'button');
      databaseAdminLink.href = `http://${data.server.host}:5050/`;
    } else {
      health.append(node('p', 'Open pgAdmin via een SSH-tunnel naar poort 5050 op deze VM.', 'muted'));
    }
  } else if (!data.existingVm) {
    health.append(stackShortcut);
    if (data.server.environment) health.append(node('p', vmEnvironmentLabels[data.server.environment], 'tag'));
  }
  if (databaseAdminLink) {
    databaseAdminLink.target = '_blank';
    databaseAdminLink.rel = 'noopener noreferrer';
  }
  const docker = panel('Docker-containers');
  docker.classList.add('server-tab-panel'); docker.dataset.panel = 'containers';
  renderServerDocker(docker, data);
  root.append(docker);
  const apps = panel('Mijn applicaties');
  apps.classList.add('server-tab-panel'); apps.dataset.panel = 'apps';
  if (data.server.isHub && !data.apps.some(app => app.engine !== 'coolify')) {
    apps.append(node('p', 'Bekijk de platformdiensten van deze hub onder Containers.', 'muted'),
      button('Hubcontainers bekijken', () => selectTab('containers'), 'text-link'));
  }
  for (const app of data.apps) {
    if (app.engine === 'coolify') continue;
    const card = panel(app.stackName || app.slug); card.append(node('p', `GitLab-project ${app.project} · hostpoort ${app.port} → container ${app.containerPort}`));
    if(app.ownerDeleted)card.append(node('p','De eigenaar is verwijderd. De applicatie blijft behouden; deployments via diens GitLab-koppeling zijn niet meer beschikbaar.','muted'));
    const revision = field(card, 'Commit SHA of branch', 'main');
    if (data.canDeployApps && app.canDeploy !== false) card.append(button('Deze versie deployen', async () => { const result = await api(`/apps/${app.id}/deploy`, 'POST', { revision: revision.value }); notice(`Deployment ingepland: ${result.sha}`); await serverPage(id); }, 'primary'));
    if (data.canDeployApps && app.canConfigureHook !== false) {
      const automation = append(node('details'), node('summary', app.autoDeploy ? `Auto-deploy actief: ${app.autoBranch}` : 'Automatisch deployen na een push'));
      const branch = field(automation, 'Branch voor automatische deployments', app.autoBranch || 'main');
      automation.append(node('p', 'Olympra registreert de webhook in jouw GitLab-project. Je persoonlijke token heeft hiervoor api-scope en Maintainer/Owner-rechten nodig. Voor Authentik-gebruikers is offline_access nodig.', 'muted'));
      automation.append(button(app.autoDeploy ? 'Branch opslaan / webhook vernieuwen' : 'Auto-deploy inschakelen', async () => {
        await api(`/apps/${app.id}/autodeploy`, 'POST', { enabled: true, branch: branch.value });
        notice('GitLab-webhook geregistreerd. Pushes naar deze branch starten voortaan een deployment.'); await serverPage(id);
      }));
      if (app.autoDeploy) automation.append(button('Auto-deploy uitschakelen', async () => { await api(`/apps/${app.id}/autodeploy`, 'POST', { enabled: false }); await serverPage(id); }));
      card.append(automation);
    }
    apps.append(card);
  }
  if (data.canDeployApps) {
    apps.append(button('Applicatie uit mijn GitLab koppelen', async () => {
      const projects = await api('/gitlab/projects');
      const form = panel('GitLab-project kiezen');
      const search = field(form, 'Zoek project (eerste 100 matches)', '');
      const select = node('select'); select.setAttribute('aria-label', 'Eigen repository');
      const options = rows => { select.replaceChildren(); rows.forEach(project => { const option = node('option', project.name); option.value = String(project.id); select.append(option); }); };
      options(projects); form.append(button('Zoeken', async () => options(await api(`/gitlab/projects?search=${encodeURIComponent(search.value)}`))));
      append(form, node('label', 'Eigen repository'), select);
      const slug = field(form, 'Applicatienaam (uniek op deze server)', 'demo');
      const port = field(form, 'Hostpoort (20000–40000)', 20080, 'number');
      const containerPort = field(form, 'Containerpoort uit je Dockerfile', 8080, 'number');
      form.append(node('p', 'De repository moet een Dockerfile in de root hebben. De testdeployment bouwt één container zonder hostmounts, extra capabilities of privileged mode.', 'muted'));
      form.append(button('Applicatie toevoegen', async () => { await api('/apps', 'POST', { serverId: id, project: Number(select.value), slug: slug.value, port: Number(port.value), containerPort: Number(containerPort.value) }); await serverPage(id); }, 'primary')); apps.append(form);
    }));
  }
  root.append(apps);
  const jobs = panel('Taken en deployments');
  jobs.classList.add('server-tab-panel'); jobs.dataset.panel = 'jobs';
  jobs.append(table(['Tijd', 'Actie', 'Status', 'Commit / melding'], data.jobs.map(x => [x.created, x.value.action, x.state, [x.value.sha, x.value.error].filter(Boolean).join(' · ')]))); root.append(jobs);
  const software = panel('Software en services');
  software.classList.add('server-tab-panel'); software.dataset.panel = 'software';
  const renderSoftware = serverSoftwareSearch(software);
  renderSoftware(data.snapshot);
  root.append(software);
  if (me.actor.role === 'admin') { const details = serverForm(data.server); details.classList.add('server-tab-panel'); details.dataset.panel = 'access'; root.append(details); }
  let retirementAction;
  if (data.deploy && !data.server.isHub) { root.querySelectorAll('.server-tab-panel').forEach(item=>item.hidden=true); await serverSshPanel(id); await serverManagementPanel(id); retirementAction = await serverInfrastructurePanel(id); }
  if (data.existingVm && data.canOpenSsh) await serverSshPanel(id);
  if (data.existingVm && data.canManageSoftware) await serverManagementPanel(id);
  const showStacks = !data.existingVm || data.canManageSoftware || stacks.length > 0;
  let renderHubZabbix;
  if (data.server.isHub && me.actor.role === 'admin') {
    const ansible = panel('Ansible vanaf de hub');
    ansible.classList.add('server-tab-panel');
    ansible.dataset.panel = 'management';
    ansible.append(node('p', 'Deze hub voert Ansible-taken uit voor beheerde VM’s. De hub zelf wordt onderhouden via het Olympra-installatiepakket.', 'muted'),
      routeLink('settings/ansible', 'Playbookbron en standaardpakketten beheren →', 'text-link'));
    const zabbix = panel('Zabbix op de hub');
    zabbix.classList.add('server-tab-panel');
    zabbix.dataset.panel = 'zabbix';
    const agentStatus = node('div');
    zabbix.append(agentStatus, routeLink('settings/zabbix', 'Centrale Zabbix-instellingen →', 'text-link'));
    renderHubZabbix = snapshot => {
      const agents = (snapshot?.services || []).filter(service => /^zabbix-agent2?\.service$/.test(service.unit));
      agentStatus.replaceChildren(agents.length
        ? table(['Lokale agentservice', 'Status'], agents.map(service => [service.unit, service.active]))
        : node('p', snapshot?.observedAt ? 'De laatste hubinventaris bevat geen lokale Zabbix-agentservice.' : 'De hubinventaris is nog niet beschikbaar.', 'muted'));
    };
    renderHubZabbix(data.snapshot);
    root.append(ansible, zabbix);
  }
  if (showStacks) await serverCoolifyPanel(id, stacks, data.canManageSoftware ?? data.deploy, data.server.isHub);
  if (data.existingVm && me.actor.role === 'admin') {
    const inventorySettings = panel('SSH-inventarisatie');
    inventorySettings.classList.add('server-tab-panel');
    inventorySettings.dataset.panel = 'existing-inventory';
    inventorySettings.append(existingInventorySettings(id, data));
    root.append(inventorySettings);
  }
  const canOpenInfrastructure = !data.server.isHub && (data.deploy || (data.retiring && me.actor.role === 'admin'));
  if (data.retiring && canOpenInfrastructure && !data.deploy) retirementAction = await serverInfrastructurePanel(id);
  const groups = [
    ['Status', [['overview', 'Overzicht'], ['jobs', 'Taken']]],
    ['Workloads', [...(showStacks ? [['coolify', 'Stacks']] : []), ['containers', 'Containers'], ['apps', 'Applicaties']]],
    ['Systeem', [
      ['software', 'Software & services'],
      ...(data.existingVm && me.actor.role === 'admin' ? [['existing-inventory', 'SSH-inventarisatie']] : []),
      ...(canOpenInfrastructure ? [['infrastructure', 'VM-beheer']] : []),
      ...(renderHubZabbix || ((data.canManageSoftware ?? data.deploy) && !data.server.isHub) ? [['management', 'Ansible'], ['zabbix', 'Zabbix']] : []),
    ]],
    ['Toegang', [
      ...((data.deploy || data.existingVm) && me.actor.role === 'admin' ? [['access', 'Toegang & verbinding']] : []),
      ...((data.canOpenSsh ?? data.deploy) && !data.server.isHub ? [['ssh', data.existingVm ? 'Persoonlijke SSH' : 'SSH & sudo']] : []),
    ]],
  ];
  const menu = node('select');
  menu.id = 'server-section';
  for (const [label, items] of groups) {
    if (!items.length) continue;
    const group = node('optgroup');
    group.label = label;
    for (const [key, title] of items) {
      const option = node('option', title);
      option.value = key;
      group.append(option);
    }
    menu.append(group);
  }
  const shortcuts = node('div', undefined, 'server-shortcuts');
  shortcuts.setAttribute('role','group');
  shortcuts.setAttribute('aria-label','Veelgebruikte onderdelen');
  const controls = new Map();
  for (const [key, title] of groups.flatMap(([,items]) => items)) {
    if (!['overview','jobs','coolify','containers'].includes(key)) continue;
    const control = button(title, () => selectTab(key));
    controls.set(key, control);
    shortcuts.append(control);
  }
  function selectTab(key) {
    for (const [name, control] of controls) control.setAttribute('aria-pressed', String(name === key));
    currentServerTab = key;
    menu.value = key;
    root.querySelectorAll('.server-tab-panel').forEach(item => {
      item.hidden = item.dataset.panel !== key;
    });
  }
  menu.addEventListener('change', () => selectTab(menu.value));
  const sectionLabel = node('label', 'Onderdeel', 'server-section-picker');
  sectionLabel.htmlFor = menu.id;
  sectionLabel.append(menu);

  const actions = node('details', undefined, 'server-actions');
  if (inventoryButton || (retirementAction && !data.retiring)) {
    const toggle = node('summary', 'Acties');
    const items = append(node('div', undefined, 'server-action-list'), inventoryButton, data.retiring ? null : retirementAction);
    actions.append(toggle, items);
    items.addEventListener('click', event => {
      if (event.target.closest('button')) {
        actions.open = false;
        if (document.activeElement === document.body) toggle.focus();
      }
    });
    actions.addEventListener('keydown', event => {
      if (event.key === 'Escape' && actions.open) {
        actions.open = false;
        toggle.focus();
      }
    });
  }
  const navigation = append(node('div', undefined, 'server-navigation'), shortcuts, sectionLabel, databaseAdminLink,
    data.retiring ? retirementAction : null, actions.childElementCount ? actions : null);
  root.insertBefore(navigation, overview);
  selectTab(groups.some(([, items]) => items.some(([key]) => key === currentServerTab)) ? currentServerTab : 'overview');

  let inventorySignature='',jobsSignature='';
  function applyInventory(latest){
    const signature=JSON.stringify(latest.snapshot);
    if(signature!==inventorySignature){
      inventorySignature=signature;const snapshot=latest.snapshot;
      heading.querySelector('p').textContent=latest.server.host+' · Inventaris '+(snapshot?.observedAt?new Date(snapshot.observedAt).toLocaleString('nl-NL',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}):'nog niet opgehaald');
      renderServerDocker(docker, latest);
      renderSoftware(snapshot);
      renderHubZabbix?.(snapshot);
      updateServerOverviewInventory(overview,latest);
    }
    const jobSignature=JSON.stringify(latest.jobs);
    if(jobSignature!==jobsSignature){jobsSignature=jobSignature;jobs.replaceChildren(node('h2','Taken en deployments'),table(['Tijd','Actie','Status','Commit / melding'],latest.jobs.map(job=>[job.created,job.value.action,job.state,[job.value.sha,job.value.error].filter(Boolean).join(' · ')])));renderRecentServerTasks(overview.querySelector('.server-recent-card'),latest.jobs);}
  }
  refreshInventory=startServerInventory(id,data,overview,inventoryStatus,applyInventory);if(inventoryButton)inventoryButton.disabled=false;

}

function serverSoftwareSearch(section) {
  const search = field(section, 'Zoek in pakketten en services', '', 'search');
  search.placeholder = 'Bijv. php';
  search.autocomplete = 'off';
  const status = node('p', '', 'muted');
  status.setAttribute('role', 'status');
  section.append(status);

  const groups = [
    {label: 'Pakketten', columns: ['Pakket', 'Versie'], rows: snapshot => snapshot?.packages ?? []},
    {label: 'Systeemservices', columns: ['Service', 'Status'], rows: snapshot => (snapshot?.services ?? []).map(service => [service.unit, service.active])},
  ].map(group => {
    const summary = node('summary');
    const results = node('div');
    const details = append(node('details'), summary, results);
    section.append(details);
    return {...group, summary, results, details};
  });

  let inventory;
  let expandedBeforeSearch = null;
  function draw() {
    const query = search.value.trim().toLowerCase();
    const terms = query.split(/\s+/);
    if (query && expandedBeforeSearch === null) expandedBeforeSearch = groups.map(group => group.details.open);
    let matches = 0;
    for (const [index, group] of groups.entries()) {
      const rows = group.rows(inventory);
      const filtered = query ? rows.filter(row => {
        const text = row.join(' ').toLowerCase();
        return terms.every(term => text.includes(term));
      }) : rows;
      matches += filtered.length;
      group.summary.textContent = group.label+' ('+(query ? filtered.length+' van ' : '')+rows.length+')';
      group.details.hidden = Boolean(query && !filtered.length);
      if (query) group.details.open = filtered.length > 0;
      else if (expandedBeforeSearch !== null) group.details.open = expandedBeforeSearch[index];
      group.results.replaceChildren(filtered.length ? table(group.columns, filtered)
        : node('p', inventory ? 'Geen gegevens beschikbaar.' : 'Nog geen inventaris beschikbaar.', 'muted'));
    }
    if (!query) expandedBeforeSearch = null;
    status.hidden = !query;
    status.textContent = !query ? '' : matches ? matches+(matches===1 ? ' resultaat' : ' resultaten') : 'Geen pakketten of services gevonden.';
  }
  search.addEventListener('input', draw);
  return snapshot => {
    inventory = snapshot;
    draw();
  };
}

function renderServerDocker(section, data) {
  const snapshot = data.snapshot;
  section.replaceChildren(node('h2', 'Docker-containers'));
  section.classList.add('docker-inventory');
  if (data.server.isHub || (data.existingVm && snapshot?.systemDocker)) {
    const system = snapshot?.systemDocker;
    section.append(dockerInventoryGroup(data.server.isHub ? 'Systeem-Docker op de hub' : 'Systeem-Docker', system?.containers, system?.observedAt, system?.stale));
  }
  section.append(dockerInventoryGroup('Rootless Docker', snapshot?.containers, snapshot?.observedAt, snapshot?.rootlessDockerStale));
}

function dockerInventoryGroup(title, rows, observedAt, stale) {
  const group = node('section', undefined, 'docker-inventory-group');
  const hasReading = Array.isArray(rows);
  const count = hasReading ? rows.length : null;
  const time = observedAt ? new Date(observedAt) : null;
  const timeLabel = time && Number.isFinite(time.getTime()) ? time.toLocaleString('nl-NL') : null;
  const meta = stale ? (timeLabel ? 'Verouderde meting · '+timeLabel : 'Verouderde meting')
    : hasReading && timeLabel ? 'Gemeten '+timeLabel : null;
  group.append(append(node('header', undefined, 'docker-inventory-head'),
    append(node('div', undefined, 'docker-inventory-title'), node('h3', title),
      count > 0 ? node('span', count+(count===1 ? ' container' : ' containers'), 'tag neutral') : null),
    meta ? node('span', meta, stale ? 'docker-inventory-stale' : 'muted') : null));
  if (!count) {
    group.append(node('p', hasReading ? 'Geen containers gevonden.' : 'Nog geen Docker-meting beschikbaar.', 'docker-inventory-empty muted'));
    return group;
  }
  const listing = table(['Naam', 'Image', 'Status', 'Poorten'], rows.map(row => {
    const status = row.Status || 'Onbekend';
    const badge = dockerContainerStatus(status, stale);
    const ports = (row.Ports || '').split(',').map(port => port.trim()).filter(Boolean);
    return [
      node('strong', row.Names || '–', 'docker-container-name'),
      node('code', row.Image || '–', 'docker-container-image'),
      append(node('div', undefined, 'docker-container-state'), badge, node('small', row.Status || '')),
      ports.length ? append(node('div', undefined, 'docker-container-ports'), ...ports.map(port => node('code', port))) : '–',
    ];
  }));
  listing.classList.add('docker-inventory-table');
  listing.setAttribute('role', 'region');
  listing.setAttribute('aria-label', title);
  listing.tabIndex = 0;
  group.append(listing);
  return group;
}

function dockerContainerStatus(status, stale) {
  let label = 'Onbekend';
  let tone = 'unknown';
  if (/\(unhealthy\)/i.test(status)) [label, tone] = ['Ongezond', 'down'];
  else if (/^restarting\b|\(health: starting\)/i.test(status)) [label, tone] = ['Start op', 'pending'];
  else if (/\(paused\)|^paused\b/i.test(status)) [label, tone] = ['Gepauzeerd', 'paused'];
  else if (/^up\b/i.test(status)) [label, tone] = ['Draait', 'up'];
  else if (/^exited\b|^dead\b/i.test(status)) [label, tone] = ['Gestopt', 'down'];
  else if (/^created\b/i.test(status)) [label, tone] = ['Aangemaakt', 'unknown'];
  return node('span', label, 'monitor-state '+(stale ? 'unknown' : tone));
}

function serverContainerCount(data) {
  return data.containerCount ?? '–';
}

function updateServerOverviewInventory(section,data) {
  const snapshot=data.snapshot;const failed=(snapshot?.services || []).filter(service=>service.active==='failed');
  const values=[serverContainerCount(data),data.apps.length,snapshot?.observedAt?(snapshot.packages?.length || 0):'-',snapshot?.observedAt?failed.length:'-'];
  section.querySelectorAll(':scope>.stats-grid .stat-value').forEach((value,index)=>value.textContent=values[index]);
  const health=section.querySelector('.server-health-card');const observed=snapshot?.observedAt?new Date(snapshot.observedAt):null;const old=!observed || Date.now()-observed.getTime()>3600000;
  const stackShortcut = health.querySelector('[data-stacks-shortcut]');
  health.replaceChildren(node('h2','Beheer & inventaris'),node('p',observed?'Laatste inventaris: '+observed.toLocaleString('nl-NL'):'Nog geen inventaris beschikbaar.',old?'monitoring-warning':'muted'));
  if(old)health.append(node('p','Deze inventaris is ouder dan een uur of ontbreekt. De automatische controle haalt nieuwe gegevens op.','muted'));
  appendKumaRegistration(health, data.server.kumaRegistration);
  if(failed.length)health.append(table(['Service met fout','Status'],failed.map(service=>[service.unit,service.active])));
  if (stackShortcut) health.append(stackShortcut);
  const docker = section.querySelector('.server-docker-card');
  if (docker) renderHubDockerSummary(docker, snapshot?.systemDocker);
}
function startServerInventory(id,initial,anchor,status,apply) {
  let current=initial,inFlight=false;
  function schedule(delay){clearTimeout(serverInventoryTimer);if(anchor.isConnected)serverInventoryTimer=setTimeout(()=>refresh(false),delay);}
  function describe(message){status.textContent=message;}
  async function refresh(manual=false){
    if(!anchor.isConnected || inFlight)return;
    if(document.hidden){schedule(10000);return;}
    inFlight=true;clearTimeout(serverInventoryTimer);
    try{
      let response=null;
      if(manual && (current.canInventory ?? current.deploy)){
        response=await api('/servers/'+id+'/refresh','POST',{automatic:false});if(!anchor.isConnected)return;
      }
      const latest=await api('/servers/'+id);if(!anchor.isConnected)return;current=latest;apply(latest);
      if (latest.existingVm && !latest.externalInventory) {
        describe('SSH-inventarisatie is uitgeschakeld.');
        return;
      }
      const active=latest.jobs.find(job=>job.value.action==='inventory' && ['queued','running'].includes(job.state));
      const last=latest.jobs.find(job=>job.value.action==='inventory');
      const failed=['failed','interrupted'].includes(last?.state) && (!latest.snapshot?.observedAt || Date.parse(last.created)>Date.parse(latest.snapshot.observedAt));
      status.classList.toggle('inventory-error',Boolean(failed));
      describe(active?'Inventarisatie '+(active.state==='queued'?'in wachtrij':'wordt uitgevoerd')+' · resultaatcontrole iedere 4 seconden.':failed?'Inventarisatie mislukt. '+(last?.value?.error?last.value.error+' ':'')+'De vorige gegevens blijven zichtbaar.'+((latest.inventory?.enabled ?? true)?' De achtergrondtaak probeert het later opnieuw.':' Achtergrondinventarisatie is uitgeschakeld.'):response?.state==='busy'?'Andere servertaak actief; inventarisatie wordt uitgesteld.':(latest.inventory?.enabled ?? true)?'Achtergrondinventarisatie iedere '+(latest.inventory?.intervalMinutes ?? 5)+' minuten · weergave bijgewerkt '+new Date().toLocaleTimeString('nl-NL')+'.':'Achtergrondinventarisatie uitgeschakeld · weergave wordt automatisch gecontroleerd.');
      schedule(active || latest.jobs.some(job=>['queued','running'].includes(job.state))?4000:15000);
    }catch(error){if(error.name!=='AbortError' && anchor.isConnected){status.classList.add('inventory-error');describe('Inventariscontrole niet bereikbaar. De vorige gegevens blijven zichtbaar; over 30 seconden volgt een nieuwe controle.');schedule(30000);}}
    finally{inFlight=false;}
  }
  describe((initial.inventory?.enabled ?? true)?'Achtergrondinventarisatie iedere '+(initial.inventory?.intervalMinutes ?? 5)+' minuten.':'Achtergrondinventarisatie uitgeschakeld.');schedule(0);return refresh;
}
function renderRecentServerTasks(panel, jobs) {
  const results = panel.querySelector('.server-dashboard-tasks');
  const actionLabels = {inventory:'Inventarisatie',deploy:'Deployment','coolify:start':'Stack starten','coolify:stop':'Stack stoppen','coolify:restart':'Stack herstarten'};
  const rows = jobs.slice(0, 3).map(job => [
    new Date(job.created).toLocaleTimeString('nl-NL', {hour:'2-digit',minute:'2-digit'}),
    actionLabels[job.value.action] || job.value.action,
    statusTag(job.state),
    job.value.error || '—',
  ]);
  results.replaceChildren(rows.length ? table(['Tijd','Actie','Status','Resultaat'],rows) : node('p','Nog geen taken geregistreerd.','muted'));
}

function renderHubDockerSummary(panel, docker) {
  const body = panel.querySelector('.server-dashboard-docker');
  body.replaceChildren();
  if (!docker || docker.stale) {
    body.append(node('p', docker ? 'De laatste Docker-meting is verouderd.' : 'Nog geen systeem-Docker-meting beschikbaar.', 'muted'));
    return;
  }
  const statuses = docker.containers.map(container => container.Status || '');
  const running = statuses.filter(status => /^up\b/i.test(status) && !/\(paused\)/i.test(status)).length;
  const unhealthy = statuses.filter(status => /\(unhealthy\)/i.test(status)).length;
  const stopped = statuses.filter(status => /^(exited|dead)\b/i.test(status)).length;
  const summary = node('dl', undefined, 'server-dashboard-docker-counts');
  for (const [label,value] of [['Draaiend',running],['Ongezond',unhealthy],['Gestopt',stopped]]) {
    summary.append(append(node('div'),node('dt',label),node('dd',value)));
  }
  body.append(summary);
}

function appendKumaRegistration(panel, state) {
  if (state === 'registered') return;
  const labels = {queued: 'Ingepland', running: 'Bezig', failed: 'Mislukt', not_configured: 'Niet ingesteld', needs_connection: 'Verbinding nodig'};
  panel.append(node('p', 'Kuma-registratie: ' + (labels[state] || 'Niet ingesteld')));
}

function serverOverview(id,data,openTab) {
  const section=node('section',undefined,'server-tab-panel server-overview');section.dataset.panel='overview';
  const stats=node('div',undefined,'stats-grid');section.append(stats);const snapshot=data.snapshot;
  const services=snapshot?.services || [];const failed=services.filter(service=>service.active==='failed');
  const metrics = [
    [data.server.isHub || data.existingVm ? 'Docker-containers' : 'Applicatiecontainers', serverContainerCount(data), 'containers'],
    ['Applicaties', data.apps.filter(app => app.engine !== 'coolify').length, 'apps'],
    ['Softwarepakketten', snapshot?.observedAt ? (snapshot.packages?.length || 0) : '—', 'software'],
    ['Services met fouten', snapshot?.observedAt ? failed.length : '—', 'software'],
  ];
  for (const [label, value, tab] of metrics) {
    stats.append(append(button('', () => openTab(tab), 'server-dashboard-tile'),
      node('strong', value, 'stat-value'), node('span', label, 'stat-label')));
  }
  const primary = node('div', undefined, 'server-dashboard-column');
  const secondary = node('div', undefined, 'server-dashboard-column');
  section.append(primary, secondary);
  const monitoring=panel('Beschikbaarheid');monitoring.classList.add('server-monitoring-card');monitoring.dataset.serverId=id;primary.append(monitoring);setTimeout(()=>loadKumaDashboard(monitoring),0);
  if (data.server.isHub) {
    const docker = panel('Systeem-Docker');
    docker.classList.add('server-docker-card');
    docker.append(node('div', undefined, 'server-dashboard-docker'), button('Containers bekijken', () => openTab('containers'), 'text-link'));
    primary.append(docker);
    renderHubDockerSummary(docker, snapshot?.systemDocker);
  } else {
    const resources=panel('VM-status & resources');resources.classList.add('server-resource-card');primary.append(resources);
    async function loadResources(){
    resources.replaceChildren(node('h2','VM-status & resources'));
    try{const vm=await api('/servers/'+id+'/resources');if(!section.isConnected)return;
      if(!vm.supported){resources.append(node('p','Deze server heeft geen gekoppelde Proxmox-resource.'));return;}
      const grid=node('div',undefined,'stats-grid');resources.append(grid);
      const gib=value=>value==null?'—':(value/(1024**3)).toLocaleString('nl-NL',{maximumFractionDigits:1})+' GiB';
      for(const [label,value,detail] of [['Status',({running:'Draaiend',stopped:'Gestopt',paused:'Gepauzeerd'})[vm.status] || 'Onbekend',vm.node+' · VMID '+vm.vmid],['CPU',vm.cpu==null?'—':(vm.cpu*100).toFixed(1)+'%',String(vm.cpus ?? '—')+' vCPU'],['RAM in gebruik',gib(vm.memory),'Van '+gib(vm.maxMemory)],['Laatst gecontroleerd',new Date(vm.observedAt).toLocaleTimeString('nl-NL'),'Live opgevraagd bij Proxmox']]) grid.append(append(node('div',undefined,'stat-card'),node('span',label,'stat-label'),node('strong',value,'stat-value'),node('small',detail)));
    }catch(error){if(error.name!=='AbortError')resources.append(node('p','Resources konden niet worden opgehaald: '+error.message,'muted'));}
    resources.append(button('Resources vernieuwen',loadResources));
    }
    setTimeout(loadResources,0);
  }
  const health=panel('Beheer & inventaris');health.classList.add('server-health-card');secondary.append(health);
  const observed=snapshot?.observedAt?new Date(snapshot.observedAt):null;const old=!observed || Date.now()-observed.getTime()>3600000;
  health.append(node('p',observed?'Laatste inventaris: '+observed.toLocaleString('nl-NL'):'Nog geen inventaris beschikbaar.',old?'monitoring-warning':'muted'));
  if(old)health.append(node('p','Deze inventaris is ouder dan een uur of ontbreekt. Vernieuw hem voor een actuele momentopname.','muted'));
  appendKumaRegistration(health, data.server.kumaRegistration);
  if(failed.length)health.append(table(['Service met fout','Status'],failed.map(service=>[service.unit,service.active])));
  const activity = append(node('details', undefined, 'panel server-activity'), node('summary', 'Recente activiteit'));
  secondary.append(activity);
  const recent = append(node('section', undefined, 'server-recent-card'), node('h2', 'Recente taken'));
  activity.append(recent);
  recent.append(node('div',undefined,'server-dashboard-tasks'),button('Alle taken bekijken',()=>openTab('jobs'),'text-link'));
  renderRecentServerTasks(recent,data.jobs);
  if(data.deploy && !data.server.isHub){
    const ansible = append(node('section', undefined, 'server-ansible-card'), node('h2', 'Recent Ansible-beheer'));
    activity.append(ansible);
    setTimeout(async()=>{try{const management=await api('/servers/'+id+'/management');if(!section.isConnected)return;ansible.append(node('p',management.ready?'Beheerverbinding ingericht':'Beheerverbinding nog niet ingericht'));const runs=management.runs || [];ansible.append(runs.length?table(['Actie','Status'],runs.slice(0,3).map(run=>[run.action,run.state])):node('p','Geen recente Ansible-taken.','muted'));ansible.append(button('Ansible openen',()=>serverPage(id,'management')));}catch(error){if(error.name!=='AbortError')ansible.append(node('p','Ansible-status niet beschikbaar.','muted'));}},0);
  }
  return section;
}
async function gitlab() {
  clear('Mijn GitLab', 'Je persoonlijke account en repositories, los van de centrale GitLab-serverinstelling.', 'gitlab');
  const data = await api('/gitlab');
  const form = panel(data.connected ? `Gekoppeld als ${data.username}` : 'Account koppelen');
  form.classList.add('settings-form');
  form.append(node('p', data.base || 'De beheerder moet eerst jullie GitLab-URL instellen.'));
  if (!me.actor.localLogin && !me.actor.sub.startsWith('local:')) {
    form.append(node('p', data.backgroundAccess ? 'Authentik-achtergrondtoegang is aanwezig.' : 'Autoriseer achtergrondtoegang om automatisch te kunnen deployen terwijl je bent uitgelogd.', 'muted'));
    const authorize = node('a', 'Authentik: achtergrondtoegang autoriseren', 'button'); authorize.href = '/auth/authentik/redirect?offline=1'; form.append(authorize);
  }
  const token = field(form, 'Persoonlijk token: read_api, of api voor automatische webhookregistratie', '', 'password');
  form.append(button('Koppeling opslaan / token vervangen', async () => { await api('/gitlab', 'POST', { token: token.value }); token.value = ''; notice('GitLab-account gekoppeld.'); await gitlab(); }, 'primary'));
  if (data.connected) form.append(button('Ontkoppelen', async () => { await api('/gitlab', 'DELETE'); await gitlab(); }));
  root.append(form);
}
function applyBranding(data) {
  if (!data) return;
  const style=document.documentElement.style;
  style.setProperty('--brand-primary',data.primaryColor); style.setProperty('--brand-accent',data.accentColor); style.setProperty('--brand-primary-text',data.primaryText);
  style.setProperty('--brand-background','url('+JSON.stringify(data.backgroundUrl)+')');
  document.querySelectorAll('link[rel="icon"]').forEach(link=>{link.href=data.faviconUrl;});
  const brand=document.querySelector('.hub-brand'); let image=brand.querySelector('.company-logo');
  const symbol=document.querySelector('#default-brand-symbol');
  if(data.logoUrl) symbol.setAttribute('hidden',''); else symbol.removeAttribute('hidden');
  if (data.logoUrl) { if(!image) { image=node('img',undefined,'company-logo'); image.alt='Bedrijfslogo'; brand.prepend(image); } image.src=data.logoUrl; }
  else image?.remove();
}
async function inventorySettingsPage(){
  clear('Inventarisatie','Automatische achtergrondinventarisatie van alle beheerde servers.','settings/inventory');
  const data=await api('/inventory/settings');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const form=panel('Achtergrondinventarisatie');form.classList.add('settings-form');root.append(form);
  form.append(node('p',data.collector?.observedAt?'Laatste schedulercontrole: '+new Date(data.collector.observedAt).toLocaleString('nl-NL')+' · '+data.collector.queued+' nieuwe taken ingepland.':'Nog geen schedulercontrole geregistreerd. De scheduler-container controleert dit iedere minuut.','muted'));
  const enabled=field(form,'Achtergrondinventarisatie inschakelen','','checkbox');enabled.checked=data.enabled;
  const interval=field(form,'Interval in minuten',data.intervalMinutes,'number');interval.min='1';interval.max='1440';interval.step='1';
  form.append(node('p','De scheduler op de hub controleert iedere minuut welke servers aan de beurt zijn. Verzameling werkt ook zonder geopende pagina of ingelogde gebruiker. Lopende inventarisaties en andere taken worden niet dubbel ingepland.','muted'));
  form.append(node('p','Olympra verzamelt containertellingen, softwarepakketten en systeemservices via de beheerverbinding. De hubteller gebruikt systeem-Docker en VM’s gebruiken hun rootless Docker-inventaris. Handmatig vernieuwen blijft beschikbaar.','muted'));
  form.append(button('Inventarisinstellingen opslaan',async()=>{const value=Number(interval.value);if(!Number.isInteger(value) || value<1 || value>1440)throw new Error('Kies een interval van 1 tot en met 1440 minuten.');await api('/inventory/settings','POST',{enabled:enabled.checked,intervalMinutes:value});await inventorySettingsPage();notice('Inventarisinstellingen opgeslagen. De scheduler gebruikt het nieuwe interval bij de volgende minuutcontrole.');},'primary'));
}
async function brandingPage() {
  clear('Branding','Geef de loginpagina en werkruimte de uitstraling van jouw bedrijf.','settings/branding');
  const data=await api('/branding');
  root.append(routeLink('settings','← Alle instellingen','text-link'));
  const columns=node('div',undefined,'branding-columns');
  const form=panel('Bedrijfsuitstraling'); form.classList.add('settings-form');
  const primary=field(form,'Primaire bedrijfskleur',data.primaryColor,'color');
  const accent=field(form,'Accentkleur',data.accentColor,'color');
  form.append(node('p','De primaire kleur wordt gebruikt voor knoppen; de accentkleur voor actieve menu-items en accenten. De hub behoudt zijn donkere basis; kies een lichte accentkleur voor leesbare links.','muted'));
  const logo=field(form,'Bedrijfslogo (PNG, JPEG of WebP; maximaal 1 MB)','','file'); logo.accept='image/png,image/jpeg,image/webp';
  form.append(node('p','Gebruik bij voorkeur een transparant PNG-logo. Het logo wordt ook het tabbladicoon; een compact beeldmerk werkt daarvoor het beste.','muted'));
  const background=field(form,'Achtergrond (PNG, JPEG of WebP; maximaal 4 MB)','','file'); background.accept=logo.accept;
  const removeLogo=field(form,'Standaard Olympra-logo gebruiken','','checkbox');
  const removeBackground=field(form,'Standaard achtergrond gebruiken','','checkbox');
  const preview=panel('Voorbeeld');
  const mock=node('div',undefined,'branding-preview'); mock.style.backgroundImage='linear-gradient(90deg,#07111bd9,#07111b55),url('+JSON.stringify(data.backgroundUrl)+')';
  const mark=node('img',undefined,'branding-preview-logo'); mark.alt='Voorbeeld bedrijfslogo'; mark.src=data.logoUrl || '/favicon.svg';
  const title=node('h2',me.name); const sample=node('span','Voorbeeldknop','branding-preview-button');
  mock.append(mark,title,node('p','One place to oversee it all.'),sample); preview.append(mock,node('p','Een voorbeeld van de combinatie. De gekozen achtergrond wordt gebruikt op de loginpagina en alle hubpagina’s.','muted'));
  function previewColors() { sample.style.background=primary.value; sample.style.color='#08121b'; title.style.color=accent.value; }
  primary.addEventListener('input',previewColors); accent.addEventListener('input',previewColors); previewColors();
  function imagePreview(input, callback, limit) { input.addEventListener('change',()=> { const file=input.files[0]; if(!file) return; if(file.size>limit) { input.value=''; notice('Deze afbeelding is te groot.'); return; } const url=URL.createObjectURL(file); previewUrls.push(url); callback(url); }); }
  imagePreview(logo,url=>{mark.src=url; removeLogo.checked=false;},1024*1024);
  imagePreview(background,url=>{mock.style.backgroundImage='linear-gradient(90deg,#07111bd9,#07111b55),url('+JSON.stringify(url)+')'; removeBackground.checked=false;},4*1024*1024);
  form.append(button('Branding opslaan',async()=> {
    const payload=new FormData(); payload.set('primaryColor',primary.value); payload.set('accentColor',accent.value); payload.set('removeLogo',removeLogo.checked?'1':'0'); payload.set('removeBackground',removeBackground.checked?'1':'0');
    if(logo.files[0]) payload.set('logo',logo.files[0]); if(background.files[0]) payload.set('background',background.files[0]);
    await api('/branding','POST',payload); await session(false); await brandingPage(); notice('Branding opgeslagen. De nieuwe uitstraling is actief.');
  },'primary'));
  form.append(button('Alle branding terugzetten naar Olympra',async()=> { await api('/branding','POST',{reset:true}); await session(false); await brandingPage(); notice('Standaard Olympra-uitstraling hersteld.'); }));
  columns.append(form,preview); root.append(columns);
}
async function emailSettingsPage() {
  clear('E-mail', 'Stel SMTP en de welkomstmail voor nieuwe accounts in.', 'settings/email');
  const data = await api('/welcome-mail');
  root.append(routeLink('settings', '← Alle instellingen', 'text-link'));
  const connection = panel('SMTP-verbinding');
  const template = panel('Welkomstmail');
  connection.classList.add('settings-form');
  template.classList.add('settings-form');
  const host = field(connection, 'SMTP-server', data.host);
  host.placeholder = 'smtp.example.nl';
  const port = field(connection, 'SMTP-poort', data.port, 'number');
  port.min = 1;
  port.max = 65535;
  const scheme = selectInput(connection, 'Versleuteling', [['smtp', 'STARTTLS verplicht'], ['smtps', 'TLS bij verbinding']], data.scheme);
  const username = field(connection, 'SMTP-gebruikersnaam (optioneel)', data.username);
  const password = field(connection, data.hasPassword ? 'Nieuw SMTP-wachtwoord (leeg = behouden bij dezelfde verbinding)' : 'SMTP-wachtwoord (optioneel)', '', 'password');
  const clearPassword = data.hasPassword ? field(connection, 'Opgeslagen SMTP-wachtwoord verwijderen', '', 'checkbox') : null;
  const fromAddress = field(connection, 'E-mailadres van de afzender', data.fromAddress, 'email');
  connection.append(node('p', 'De hubnaam verschijnt als afzender. Deze SMTP-verbinding wordt ook gebruikt voor lokale wachtwoordresets.', 'muted'));

  const enabled = field(template, 'Welkomstmail sturen naar nieuwe actieve accounts', '', 'checkbox');
  enabled.checked = data.enabled;
  const subject = field(template, 'Onderwerp', data.subject);
  const body = field(template, 'Bericht', data.body, 'textarea');
  subject.maxLength = 150;
  body.maxLength = 5000;
  body.rows = 7;
  template.append(node('p', 'Beschikbare velden: {hubnaam}, {naam} en {aanmeldlink}.', 'muted'));
  const actions = node('div', undefined, 'actions');
  actions.append(button('E-mailinstellingen opslaan', async () => {
    await api('/welcome-mail', 'POST', {
      host: host.value.trim(), port: Number(port.value), scheme: scheme.value, username: username.value.trim(),
      password: password.value || null, clearPassword: Boolean(clearPassword?.checked), fromAddress: fromAddress.value.trim(),
      enabled: enabled.checked, subject: subject.value, body: body.value,
    });
    await emailSettingsPage();
    notice('E-mailinstellingen opgeslagen.');
  }, 'primary'), button('Testmail sturen', async () => {
    await api('/welcome-mail/test', 'POST', {});
    notice('De SMTP-server heeft de testmail geaccepteerd.');
  }));
  root.append(append(node('div', undefined, 'settings-grid'), connection, template),
    node('p', 'De testmail gebruikt de opgeslagen instellingen en gaat naar ' + data.testRecipient + '.', 'muted'), actions);
}

async function databaseHostSettingsPage() {
  clear('Databases installeren', 'Kies een Test-databasehost, controleer de verbinding en geef gebruikers toegang.', 'settings/databases');
  const data = await api('/database-host');
  root.append(routeLink('settings', '← Alle instellingen', 'text-link'));
  const hostPanel = panel('Databasehost voor Test');
  const routePanel = panel('pgAdmin-verbinding');
  hostPanel.classList.add('settings-form');
  routePanel.classList.add('settings-form');
  const host = selectInput(hostPanel, 'Uitgerolde databasehost', [['', 'Kies een databasehost'],
    ...data.hosts.map(row => [row.id, row.name + ' · ' + row.host])], data.hostId || '');
  const hostStatus = node('p', '', 'muted');
  hostStatus.setAttribute('role', 'status');
  const test = button('Diensten op VM testen', async () => {
    hostStatus.textContent = 'PostgreSQL en pgAdmin controleren…';
    try {
      const result = await api('/database-host/test', 'POST', {});
      await databaseHostSettingsPage();
      notice(result.host);
    } catch (error) {
      hostStatus.textContent = error.message;
    }
  });
  test.disabled = !data.hosts.some(row => row.id === data.hostId);
  const url = field(routePanel, 'Interne HTTPS-URL (optioneel)', data.url, 'url');
  url.placeholder = 'https://pgadmin-test.intern.example.nl';
  const routeConfirmed = field(routePanel, 'Ik heb pgAdmin via dit adres geopend', '', 'checkbox');
  routeConfirmed.checked = data.routeConfirmed;
  const routeHint = node('p', '', 'muted');
  const open = node('a', 'pgAdmin openen ↗', 'button');
  open.target = '_blank';
  open.rel = 'noopener noreferrer';
  const updateRoute = () => {
    const selected = data.hosts.find(row => row.id === host.value);
    const custom = url.value.trim();
    const saved = selected?.id === data.hostId && custom === data.url;
    const address = custom ? (saved ? data.url : '') : selected?.lanUrl;
    open.hidden = !address;
    open.href = address || '#';
    routeConfirmed.disabled = !address;
    test.disabled = !saved;
    routeHint.textContent = custom
      ? 'Open de ingestelde HTTPS-URL vanaf je LAN of VPN.'
      : selected?.lanUrl
        ? 'pgAdmin is via het LAN bereikbaar op '+selected.lanUrl+'. HTTP versleutelt de verbinding niet.'
        : 'Kies een databasehost met een privé-IP of stel een interne HTTPS-URL in.';
  };
  url.addEventListener('input', () => { routeConfirmed.checked = false; updateRoute(); });
  host.addEventListener('change', () => { routeConfirmed.checked = false; updateRoute(); });
  routePanel.append(routeHint, open);
  updateRoute();
  const save = button('Instellingen opslaan', async () => {
    if (!host.value) throw new Error('Kies een uitgerolde databasehost.');
    await api('/database-host', 'POST', {hostId: host.value, url: url.value.trim() || null, routeConfirmed: routeConfirmed.checked, defaultQuota: Number(quota.value)});
    await databaseHostSettingsPage();
    notice('Database-instellingen opgeslagen.');
  }, 'primary');
  hostPanel.append(append(node('div', undefined, 'database-setup-actions'), test,
    routeLink('provision', 'Databasehost uitrollen →', 'text-link')), hostStatus);
  if (data.checked) hostStatus.textContent = 'VM en PostgreSQL-isolatie gecontroleerd.';
  const access = panel('Databasezelfservice');
  access.classList.add('settings-form');
  access.append(node('p', 'Actieve Olympra-gebruikers maken hun eigen databases aan onder Mijn account. Het eerste gebruik maakt ook hun persoonlijke pgAdmin-account aan.', 'muted'));
  const quota = field(access, 'Databases per gebruiker', data.defaultQuota, 'number');
  quota.min = 1; quota.max = 10;
  if (!data.checked || !data.routeConfirmed) access.append(node('p', !data.checked
    ? 'Sla de instellingen op en test de databasehost.'
    : 'Open pgAdmin, vink de bevestiging aan en sla op om zelfservice beschikbaar te maken.', 'muted'));
  access.append(save);
  root.append(append(node('div', undefined, 'settings-grid database-setup-grid'), hostPanel, routePanel), access);
}

async function settings(section = '', category = '') {
  if (section === 'email') return emailSettingsPage();
  if (section === 'databases') return databaseHostSettingsPage();
  const titles = { general: 'Algemeen', proxmox: 'Proxmox', authentik: 'Authentik', gitlab: 'GitLab-server' };
  const page = category ? 'settings/category/'+category : (section ? 'settings/'+section : 'settings');
  clear(titles[section] || pageInfo[page][0], section ? 'Beheer de hub en de verbindingen met jouw omgeving.' : '', page);
  if (!section) {
    const directory = node('div', undefined, 'panel settings-directory');
    const toolbar = node('div', undefined, 'settings-toolbar');
    root.querySelector('.page-heading').append(toolbar);
    const search = field(toolbar, 'Instellingen zoeken', '', 'search');
    const count = node('span', '', 'muted');
    count.setAttribute('role','status');
    toolbar.append(count);
    search.placeholder = 'Alle instellingen doorzoeken…';
    search.closest('.field').classList.add('settings-search');
    const empty = node('p', 'Geen instellingen gevonden.', 'muted');
    empty.hidden = true;
    const groups = [
      ['Algemeen', [
        ['general', 'Hubnaam en publieke URL'],
        ['branding', 'Logo, achtergrond en kleuren'],
        ['email', 'SMTP en welkomstmail'],
      ]],
      ['Toegang & identiteit', [
        ['authentik', 'Single sign-on en lokale noodlogin'],
      ]],
      ['Infrastructuur', [
        ['proxmox', 'API-koppeling en VM-templates'],
        ['ansible', 'Playbooks en standaardpakketten'],
        ['inventory', 'Automatische verzameling en interval'],
        ['system', 'Installatiemap, opslag en stackpaden'],
      ]],
      ['Applicaties & publicatie', [
        ['gitlab', 'Centrale GitLab-server'],
        ['coolify', 'Applicatiedeployments en stackprofielen'],
        ['databases', 'Databasehost voor Test en interne pgAdmin-route'],
        ['routing', 'Traefik en Cloudflare Tunnel'],
      ]],
      ['Monitoring', [
        ['zabbix', 'Centrale server, proxy en agents'],
        ['monitoring', 'Beschikbaarheid van de hub en VM’s'],
      ]],
    ];
    for (const [label, entries] of groups) {
      const categoryPage = settingsCategoryByPage['settings/'+entries[0][0]];
      const group = append(node('section', undefined, 'settings-directory-section'), node('h2', label));
      const rows = node('div');
      for (const [key, description] of entries) {
        const page = 'settings/'+key;
        const arrow = node('span', '›', 'settings-directory-arrow');
        arrow.setAttribute('aria-hidden', 'true');
        rows.append(append(routeLink(page, '', 'settings-directory-link'),
          append(node('span'), node('strong', pageInfo[page][0]), node('small', description)), arrow));
      }
      group.dataset.category = categoryPage;
      directory.append(append(group, rows));
    }
    function filterSettings() {
      const query = search.value.trim().toLowerCase();
      const terms = query.split(/\s+/);
      let total = 0;
      for (const group of directory.children) {
        const title = group.querySelector('h2').textContent;
        const outside = category && !query && group.dataset.category !== page;
        const links = [...group.querySelectorAll('a')];
        for (const link of links) {
          const text = [title, link.hash, ...Array.from(link.querySelectorAll('strong,small'), el => el.textContent)].join(' ').toLowerCase();
          link.hidden = outside || !terms.every(term => text.includes(term));
          if (!link.hidden) total++;
        }
        group.hidden = links.every(link => link.hidden);
      }
      count.textContent = total + (total === 1 ? ' resultaat' : ' resultaten');
      empty.hidden = total > 0;
      directory.hidden = !total;
    }
    search.addEventListener('input', filterSettings);
    search.addEventListener('keydown', event => {
      if (event.key !== 'Enter' || event.isComposing) return;
      const matches = directory.querySelectorAll('a:not([hidden])');
      if (matches.length === 1) matches[0].click();
    });
    filterSettings();
    root.append(directory, empty); return;
  }
  const data = await api('/settings');
  root.append(routeLink('settings', '← Alle instellingen', 'text-link'));
  const form = panel(section === 'proxmox' ? 'API-verbinding' : titles[section]);
  form.classList.add('settings-form');
  const proxmoxLayout = section === 'proxmox' ? node('div', undefined, 'proxmox-settings-layout') : null;
  root.append(proxmoxLayout ? append(proxmoxLayout, form) : form);
  const fields = {};
  function input(key, label, value, type='text') { return fields[key] = field(form, label, value || '', type); }
  if (section === 'general') {
    input('name', 'Naam van de hub', data.name).maxLength = 80;
    form.append(node('p', 'Deze naam verschijnt op het aanmeldscherm, in de werkruimte en in de browsertitel.', 'muted'),
      routeLink('settings/branding', 'Logo, achtergrond en kleuren aanpassen →', 'text-link'));
    if (data.canSetPublicUrl) {
      const publicUrl = input('publicUrl', 'Publieke URL (HTTPS)', data.publicUrl, 'url');
      publicUrl.placeholder = 'https://olympra.example.nl';
      form.append(node('p', 'Wordt gebruikt voor aanmeldredirects en links. Laat leeg om de installatie-URL te gebruiken.', 'muted'));
      if (data.activePublicUrl) {
        form.append(node('p', 'Actieve URL · ' + data.activePublicUrl + (data.publicUrl ? '' : ' (installatie-URL)'), 'muted'));
        const publicLogin = new URL('/login', data.activePublicUrl);
        const link = node('a', 'Aanmeldpagina openen ↗', 'button');
        link.href = publicLogin.href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        const status = node('p', '', 'muted');
        status.setAttribute('role', 'status');
        const test = button('Actieve URL testen', async () => {
          if (publicLogin.origin !== location.origin) {
            status.textContent = 'Open de instellingen via de actieve URL om de aanmeldroute te testen.';
            return;
          }
          status.textContent = 'Aanmeldroute controleren…';
          try {
            const page = await fetch(new URL('/workspace', publicLogin), {
              credentials: 'omit', mode: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(8000),
            });
            if (!page.redirected || !page.ok || new URL(page.url).pathname !== publicLogin.pathname) {
              throw new Error('De werkruimte stuurt bezoekers niet door naar de verwachte aanmeldpagina.');
            }
            const html = new DOMParser().parseFromString(await page.text(), 'text/html');
            const script = html.querySelector('script[data-update-uri][data-module-url][src]');
            if (!script || !html.querySelector('form[wire\\:submit="authenticate"]')) {
              throw new Error('De aanmeldpagina bevat geen volledig Livewire-formulier.');
            }
            for (const attribute of ['src', 'data-module-url', 'data-update-uri']) {
              const endpoint = new URL(script.getAttribute(attribute), page.url);
              if (endpoint.origin !== publicLogin.origin) {
                throw new Error('Het aanmeldformulier verwijst naar ' + endpoint.host + '.');
              }
            }
            const asset = await fetch(new URL(script.getAttribute('src'), page.url), {
              credentials: 'omit', mode: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(8000),
            });
            if (!asset.ok || !/javascript/i.test(asset.headers.get('Content-Type') || '')) {
              throw new Error('Het Livewire-script kon niet als JavaScript worden geladen.');
            }
            status.textContent = 'Aanmeldredirect, Livewire-script en verzendadres gebruiken de actieve URL.';
          } catch (error) {
            status.textContent = error instanceof TypeError || error.name === 'TimeoutError'
              ? 'De aanmeldroute is onbereikbaar of stuurt door naar een ander domein.'
              : error.message;
          }
        });
        form.append(append(node('div', undefined, 'actions'), link, test), status);
      }
      form.append(node('p', 'Werk bij een domeinwijziging ook eventuele Authentik-callbacks en bestaande GitLab-webhooks bij.', 'muted'));
    }
  }
  if (section === 'gitlab') {
    input('gitlabUrl', 'GitLab-URL (HTTPS)', data.gitlabUrl, 'url');
    form.append(node('p', 'Hier stel je alleen de GitLab-server in. Iedere gebruiker koppelt zijn eigen account en repositories via Mijn GitLab.', 'muted'), routeLink('gitlab', 'Mijn GitLab openen →', 'text-link'));
  }
  const networkDefaults = {};
  let networkPanel;
  if (section === 'proxmox') {
    input('url', 'Proxmox API-URL (HTTPS, meestal poort 8006)', data.proxmox?.url, 'url');
    input('tokenId', 'Proxmox token-ID (gebruiker@realm!token)', data.proxmox?.tokenId);
    input('tokenSecret', data.proxmox?.hasSecret ? 'Nieuw Proxmox-secret (leeg = behouden)' : 'Proxmox tokensecret', '', 'password');
    form.append(node('p', 'Sla wijzigingen op voordat je de verbinding test. Kies na een wijziging van de API-URL opnieuw je standaardtemplate.', 'muted'));
    networkPanel = panel('Netwerk per omgeving');
    networkPanel.classList.add('proxmox-network-panel');
    const environments = node('div', undefined, 'proxmox-network-grid');
    networkPanel.append(node('p', 'Deze waarden worden vooraf ingevuld bij nieuwe VM’s. Laat de VLAN-tag leeg voor verkeer zonder tag, of laat beide velden leeg als je geen standaard wilt.', 'muted'), environments);
    for (const [environment, title] of Object.entries(vmEnvironmentLabels)) {
      if (environment === 'all') continue;
      const saved = data.vmNetworkDefaults?.[environment];
      const row = append(node('fieldset'), node('legend', title));
      const bridge = field(row, 'Netwerkbridge', saved?.bridge ?? '');
      bridge.maxLength = 31;
      bridge.placeholder = 'Bijvoorbeeld vmbr0';
      const vlan = field(row, 'VLAN-tag', saved?.vlan ?? '', 'number');
      vlan.min = 1;
      vlan.max = 4094;
      vlan.placeholder = 'Zonder VLAN-tag';
      networkDefaults[environment] = {bridge, vlan};
      environments.append(row);
    }
  }
  if (section === 'authentik') {
    input('issuer', 'Authentik OIDC issuer (volledige provider-URL)', data.oidc.issuer, 'url');
    input('clientId', 'OIDC client ID', data.oidc.clientId);
    input('clientSecret', data.oidc.hasSecret ? 'Nieuw clientsecret (leeg = behouden)' : 'OIDC clientsecret', '', 'password');
    form.append(node('p','Gebruikers, rollen en groepen beheer je in Olympra. Authentik verzorgt uitsluitend de aanmelding.','muted'));
    const mode = node('select'); mode.id = 'auth-mode';
    for (const [value,title] of [['local','Lokale Olympra-accounts'], ['authentik','Authentik + lokale Olympra-accounts']]) { const option = node('option',title); option.value=value; mode.append(option); }
    mode.value=data.authMode; fields.authMode=mode;
    const label=node('label','Actieve authenticatie'); label.htmlFor=mode.id; form.append(append(node('div',undefined,'field'),label,mode));
    form.append(node('p', `Redirect URI: ${data.publicUrl || location.origin}/auth/authentik/callback. Gebruik een confidential OIDC-client met scopes openid/profile/email/offline_access.`, 'muted'));
    form.append(node('p', 'Sla eerst op met lokale authenticatie, test daarna je Authentik-login en schakel vervolgens Authentik in. De noodlogin blijft beschikbaar.', 'muted'));
  }
  const save = button('Instellingen opslaan', async () => {
    const payload = { name:data.name, gitlabUrl:data.gitlabUrl, authMode:data.authMode, proxmox:{url:data.proxmox?.url || '',tokenId:data.proxmox?.tokenId || '',tokenSecret:''}, oidc:Object.fromEntries(['issuer','clientId','adminGroup','operatorGroup','viewerGroup'].map(key=>[key,data.oidc[key]])) };
    payload.oidc.clientSecret='';
    if (section === 'proxmox') {
      payload.vmNetworkDefaults = Object.fromEntries(Object.entries(networkDefaults).map(([environment, {bridge, vlan}]) =>
        [environment, {bridge: bridge.value.trim() || null, vlan: vlan.value || null}]));
    }
    for (const [key,element] of Object.entries(fields)) {
      if (section==='proxmox') payload.proxmox[key]=element.value;
      else if (section==='authentik' && key!=='authMode') payload.oidc[key]=element.value;
      else payload[key]=element.value;
    }
    await api('/settings','POST',payload); await session(false); await settings(section); notice('Instellingen opgeslagen.');
  },'primary');
  if (!proxmoxLayout) form.append(save);
  if (section==='proxmox') {
    form.append(append(node('div', undefined, 'actions'), button('Verbinding testen',async()=> { const result=await api('/proxmox/test','POST',{}); notice('Proxmox verbonden: '+result.resources.length+' resources zichtbaar.'); }), routeLink('templates','Templates beheren','text-link')));
    const trust=panel('Certificaatvertrouwen');
    trust.append(node('p',data.proxmox?.hasCa ? 'Een eigen Proxmox-CA is ingesteld. Certificaat- en hostnaamcontrole blijven actief.' : 'Gebruik bij een eigen Proxmox-CA het publieke bestand /etc/pve/pve-root-ca.pem van de Proxmox-server.','muted'));
    const certificate=field(trust,'Publiek CA-certificaat (PEM of CRT; maximaal 64 KB)','','file'); certificate.accept='.pem,.crt';
    const actions = append(node('div', undefined, 'actions'), button('CA uploaden',async()=> { if(!certificate.files[0]) throw new Error('Kies eerst een publiek CA-certificaat.'); const payload=new FormData(); payload.set('certificate',certificate.files[0]); await api('/proxmox/ca','POST',payload); await settings('proxmox'); notice('Proxmox-CA opgeslagen. Je kunt de koppeling nu testen.'); }));
    if(data.proxmox?.hasCa) actions.append(button('Standaardvertrouwen herstellen',async()=>{await api('/proxmox/ca','DELETE');await settings('proxmox');notice('Eigen Proxmox-CA verwijderd.');}));
    trust.append(actions);
    proxmoxLayout.append(trust, networkPanel, append(node('div', undefined, 'proxmox-settings-footer'), save));
  }
  if (section==='authentik') { const test=node('a','Test Authentik-login','button'); test.href='/auth/authentik/redirect?test=1'; form.append(test); }
}
async function applicationsPage() {
  clear('Applicaties', '', 'applications');
  root.querySelector('.page-heading').append(routeLink('gitlab', 'Mijn GitLab', 'text-link'));
  const data = await api('/overview');
  if (!data.applications.length) {
    root.append(emptyState('Nog geen applicaties', 'Open Stacks om een applicatie uit te rollen.', 'box'),
      routeLink('stacks', 'Naar stacks', 'button'));
    return;
  }
  const serversById = new Map(data.servers.map(server => [server.id, server.name]));
  const list = node('div', undefined, 'managed-server-list');
  const search=field(root,'Zoek applicatie, repository of server','','search');root.append(list);
  const draw=()=>{list.replaceChildren();const query=search.value.trim().toLowerCase();for(const app of data.applications.filter(app=>[app.stackName,app.slug,app.repository,serversById.get(app.serverId)].join(' ').toLowerCase().includes(query))) {
    const source = app.repositoryProvider === 'github' ? 'GitHub · '+app.repository
      : app.project != null ? 'GitLab-project '+app.project : 'Coolify-stack';
    const details = [serversById.get(app.serverId) || 'Server', source];
    if (app.port != null) details.push('Hostpoort '+app.port);
    const identity = append(node('div', undefined, 'managed-server-identity'),
      append(node('span', undefined, 'server-symbol'), icon('box')),
      append(node('div'), node('strong', app.stackName || app.slug), node('small', details.join(' · '))));
    const automatic = app.autoDeploy
      ? node('span', app.autoBranch ? 'Automatisch · '+app.autoBranch : 'Automatische deployment', 'tag neutral')
      : null;
    const open = app.engine === 'coolify'
      ? routeLink('stack/'+app.id, 'Openen', 'button')
      : button('Openen', () => serverPage(app.serverId, 'apps'));
    open.setAttribute('aria-label', (app.stackName || app.slug)+' openen');
    list.append(append(node('article', undefined, 'managed-server-row'), identity, automatic, open));
  }
  if(!list.children.length)list.append(emptyState('Geen applicaties gevonden','Probeer een andere zoekterm.'));};search.addEventListener('input',draw);draw();
}
async function deploymentsPage() {
  clear('Taken','Deployments, inventarisaties en Ansible-beheer.','deployments');
  const section=panel('Taakgeschiedenis');root.append(section);const updated=node('p','Taken ophalen…','muted');section.append(updated);let names=new Map();
  const load=async()=>{const data=await api('/overview');names=new Map(data.servers.map(s=>[s.id,s.name]));return [...data.jobs,...(data.managementRuns||[])].sort((a,b)=>b.created.localeCompare(a.created)).slice(0,50);};
  const jobs=await load();
  const filter=listFilter(section,'Zoek server, actie of status',jobs,job=>[names.get(job.serverId),taskLabel(job.action),job.state,taskStatusLabel(job.state),job.commit,job.sha,job.error].join(' '),rows=>table(['Tijd','Server','Actie','Status','Commit / resultaat'],rows.map(job=>[new Date(job.created).toLocaleString('nl-NL'),button(names.get(job.serverId)||'Server',()=>serverPage(job.serverId,job.action.startsWith('ansible:')?'management':'jobs')),taskLabel(job.action),statusTag(job.state),job.error||job.commit||job.sha||'—'])));
  const stamp=()=>{updated.textContent='Bijgewerkt '+new Date().toLocaleTimeString('nl-NL');delete section.dataset.refreshError;};stamp();
  const refresh=async()=>{const rows=await load();if(section.isConnected){filter.update(rows);stamp();}};
  section.prepend(append(node('div', undefined, 'task-toolbar'),section.querySelector('h2'),updated,button('Vernieuwen',refresh)));refreshWhileVisible(section,refresh);
}
async function activeTasksPage() {
  clear('Actieve taken','Taken in de wachtrij of in uitvoering.','active-tasks');const section=panel('Actuele verwerking');root.append(section);
  const last=node('p','Taken ophalen…','muted'),content=node('div');section.append(last,content);
  const refresh=async()=>{const data=await api('/overview?active=1');if(!section.isConnected)return;
    const rows=[...[...data.jobs,...(data.managementRuns||[])].map(job=>({...job,name:data.servers.find(server=>server.id===job.serverId)?.name||'Server',detail:job.commit||job.sha||'—'})),...data.provisions.map(vm=>({...vm,name:vm.name+' · VMID '+vm.vmid,action:'VM-uitrol',detail:vm.stage}))].sort((a,b)=>b.created.localeCompare(a.created));
    last.textContent=rows.length+' actieve taken · bijgewerkt '+new Date().toLocaleTimeString('nl-NL');delete section.dataset.refreshError;
    content.replaceChildren(rows.length?table(['Tijd','Server / VM','Actie','Status','Stap / commit'],rows.map(job=>[new Date(job.created).toLocaleString('nl-NL'),job.name,taskLabel(job.action),statusTag(job.state),job.detail])):emptyState('Geen actieve taken','Er staan geen zichtbare taken in de wachtrij of in uitvoering.','activity'));
  };
  section.prepend(button('Vernieuwen',refresh),routeLink('deployments','Alle taken','text-link'));await refresh();refreshWhileVisible(section,refresh,5000);
}
async function accountPage(section = 'profile') {
  const sections = [
    ['profile', 'Profiel'], ['security', 'Beveiliging'], ['ssh', 'SSH-toegang'], ['databases', 'Mijn databases'],
  ];
  if (!sections.some(([key]) => key === section)) section = 'profile';
  clear('Mijn account', '', 'account');
  const actor = me.actor;
  const initials = actor.name.trim().split(/\s+/).slice(0, 2).map(part => part[0]).join('').toUpperCase();
  const profile = append(node('div', undefined, 'account-profile'),
    node('span', initials, 'avatar account-avatar'),
    append(node('div'), node('h2', actor.name), node('p', actor.email || '', 'muted')),
    node('span', roleLabels[actor.role], 'tag'));
  const navigation = node('nav', undefined, 'account-navigation');
  navigation.setAttribute('aria-label', 'Accountonderdelen');
  for (const [key, label] of sections) {
    const link = routeLink(key === 'profile' ? 'account' : 'account/'+key, label);
    if (key === section) link.setAttribute('aria-current', 'page');
    navigation.append(link);
  }
  root.append(append(node('section', undefined, 'panel account-header'), profile, navigation));
  if (section === 'ssh') return personalSshPanel();
  if (section === 'databases') return myDatabasesPanel();
  if (section === 'profile') {
    const info = panel('Profielgegevens');
    const groups = actor.groups.map(groupLabel).join(', ') || 'Geen groepen';
    info.append(table(['Eigenschap', 'Waarde'], [['Rol', roleLabels[actor.role]], ['Groepen', groups]]));
    const integrations = panel('Koppelingen');
    integrations.append(routeLink('gitlab', 'Mijn GitLab beheren →', 'button'));
    root.append(append(node('div', undefined, 'settings-grid'), info, integrations));
    return;
  }
  const form = panel(actor.sub === 'local:breakglass' ? 'Noodwachtwoord wijzigen' : 'Lokaal wachtwoord wijzigen');
  form.classList.add('settings-form');
  if (actor.localLogin) {
    const current = field(form, 'Huidig wachtwoord', '', 'password');
    current.autocomplete = 'current-password';
    const next = field(form, 'Nieuw wachtwoord (minimaal 16 tekens)', '', 'password');
    next.autocomplete = 'new-password';
    form.append(button('Wachtwoord wijzigen en sessies beëindigen', async () => {
      await api('/password', 'POST', {current: current.value, password: next.value});
      location.href = '/login';
    }, 'primary'));
  } else {
    form.append(node('p', 'Je account gebruikt externe aanmelding. Wijzig je wachtwoord bij je aanmeldprovider.', 'muted'));
  }
  root.append(form);
  const security = panel('Tweestapsverificatie (MFA)');
  security.classList.add('settings-form');
  const mfa = node('div', undefined, 'account-mfa');
  renderAccountMfa(mfa, actor);
  security.append(mfa);
  root.append(security);
}
function mfaStatus(user) {
  if(me?.mandatoryMfa && (user.protected || user.sub==='local:breakglass'))return node('span','Alleen beheer-pc','tag neutral');
  if (!user.localLogin) return node('span','Lokaal aanmelden uit','tag neutral');
  return node('span',user.mfaEnabled?'Ingeschakeld':'Uitgeschakeld',user.mfaEnabled?'tag':'tag neutral');
}
function renderAccountMfa(section, actor, recoveryCodes = []) {
  section.replaceChildren(mfaStatus(actor));
  if(me.mandatoryMfa && actor.sub==='local:breakglass')return;
  if (!me.mandatoryMfa && actor.authentikLinked) section.append(node('p','Voor aanmelden via Authentik beheer je MFA in Authentik.','muted'));
  if (!actor.localLogin) return;

  section.append(node('p','Beveilig je lokale Olympra-aanmelding met een verificatiecode uit een authenticator-app.','muted'));
  if (recoveryCodes.length) {
    const codes=node('ul',undefined,'mfa-recovery-codes');
    for (const code of recoveryCodes) codes.append(append(node('li'),node('code',code)));
    section.append(node('h3','Herstelcodes'),node('p','Bewaar deze codes op een veilige plek. Je ziet ze één keer en kunt elke code één keer gebruiken om aan te melden.'),codes,
      me.enrolling?button('Codes bewaard · Werkruimte openen',()=>location.reload(),'primary'):button('Herstelcodes verbergen',()=>renderAccountMfa(section,actor)));
    return;
  }

  if(me.mandatoryMfa && actor.mfaEnabled)return;
  const controls=node('div',undefined,'mfa-controls');
  section.append(controls);
  const start=button(actor.mfaEnabled?'MFA uitschakelen':'Authenticator instellen',async()=>{
    const setup=actor.mfaEnabled?null:await api('/me/mfa/setup','POST');
    if (!section.isConnected) return;
    controls.replaceChildren();
    if (setup) {
      controls.append(node('p','Scan de QR-code of voeg de sleutel handmatig toe als tijdgebaseerd account.'));
      const qr=node('img',undefined,'mfa-qr'); qr.src=setup.qrCode; qr.alt='QR-code voor je authenticator-app';
      const secret=field(controls,'Instelsleutel',setup.secret); secret.readOnly=true; secret.autocomplete='off';
      controls.prepend(qr);
    }
    const password=field(controls,'Huidig lokaal wachtwoord','','password');
    password.autocomplete='current-password';
    const code=field(controls,setup?'Verificatiecode':'Verificatiecode of ongebruikte herstelcode');
    code.autocomplete='one-time-code';
    if (setup) { code.inputMode='numeric'; code.maxLength=6; }
    controls.append(append(node('div',undefined,'form-actions'),
      button(setup?'MFA inschakelen':'Uitschakelen bevestigen',async()=>{
        const method=setup?'POST':'DELETE';
        const result=await api('/me/mfa',method,{password:password.value,code:code.value.trim()});
        actor.mfaEnabled=Boolean(setup);
        renderAccountMfa(section,actor,result.recoveryCodes);
        notice(setup?'Tweestapsverificatie ingeschakeld.':'Tweestapsverificatie uitgeschakeld.');
      },setup?'primary':'danger'),
      button('Annuleren',()=>renderAccountMfa(section,actor))));
    password.focus();
  },actor.mfaEnabled?'':'primary');
  controls.append(start);
}
async function myDatabasesPanel() {
  const data = await api('/my-databases');
  const section = panel('Mijn databases');
  section.classList.add('settings-form');
  function addCreateForm() {
    const label = field(section, 'Naam voor je database', '');
    label.maxLength = 80;
    section.append(button('Database aanmaken', async () => {
      await api('/my-databases', 'POST', {label: label.value.trim()});
      await navigate('account/databases');
      notice('Database aangemaakt.');
    }, 'primary'));
  }
  if (!data.enabled) {
    section.append(node('p', data.canCreate
      ? `Test · 0 van ${data.quota} databases. Na je eerste database vind je hier je aparte pgAdmin-inloggegevens.`
      : 'Databasezelfservice is nog niet beschikbaar. Vraag je beheerder om de inrichting te controleren.', 'muted'));
    if (data.canCreate) addCreateForm();
    root.append(section);
    return;
  }
  const quota=node('progress');quota.max=Math.max(1,data.quota);quota.value=data.databases.length;quota.setAttribute('aria-label','Databasequota');section.append(node('p', `Test · ${data.databases.length} van ${data.quota} databases`, 'muted'),quota);
  const credentials = append(node('details'), node('summary', 'pgAdmin-inloggegevens'));
  function secret(parent, label, value) {
    const input = field(parent, label, value, 'password');
    input.readOnly = true;
    input.autocomplete = 'off';
    input.closest('.field').append(button('Tonen / verbergen', () => {
      input.type = input.type === 'password' ? 'text' : 'password';
    }, 'text-link'));
  }
  field(credentials, 'pgAdmin-gebruikersnaam', data.pgadminUser).readOnly = true;
  if (data.pgadminPassword) secret(credentials, 'pgAdmin-wachtwoord', data.pgadminPassword);
  credentials.append(button('Nieuw pgAdmin-wachtwoord genereren', async () => {
    await api('/my-databases/pgadmin-password', 'POST', {});
    await navigate('account/databases');
    notice('Nieuw pgAdmin-wachtwoord ingesteld.');
  }));
  section.append(credentials);
  if (data.pgadminUrl) {
    const open = node('a', 'Open pgAdmin ↗', 'button');
    open.href = data.pgadminUrl;
    open.target = '_blank';
    open.rel = 'noopener noreferrer';
    section.append(open);
  }
  section.append(node('p', 'Voeg in pgAdmin een server toe met host olympra-postgres, poort 5432 en jouw databasenaam als onderhoudsdatabase.', 'muted'));
  for (const database of data.databases) {
    const item = append(node('details'), append(node('summary'),node('strong',database.label),node('span',database.ready?'Gereed':'Aanmaak niet afgerond',database.ready?'tag':'tag neutral')));
    if (database.ready) {
      field(item, 'Databasenaam', database.name).readOnly = true;
      field(item, 'PostgreSQL-gebruikersnaam', database.username).readOnly = true;
      secret(item, 'PostgreSQL-wachtwoord', database.password);
      field(item, 'Applicatiegebruikersnaam', database.appUsername).readOnly = true;
      secret(item, 'Applicatiewachtwoord', database.appPassword);
    } else if (data.canCreate) {
      item.append(button('Aanmaak hervatten', async () => {
        await api('/my-databases', 'POST', {label: database.label});
        await navigate('account/databases');
      }));
    }
    section.append(item);
  }
  if (data.canCreate && data.databases.length < data.quota) addCreateForm();
  root.append(section);
}
function canDeleteUser(user){return !user.protected && String(user.id)!==String(me.actor.id);}
async function deleteUser(user){
  if(!confirm('Gebruiker “'+user.name+'” verwijderen? Aanmelden wordt direct geblokkeerd en SSH/sudo-intrekking wordt ingepland via Ansible. VM’s, applicaties en historie blijven behouden; automatische deployments van deze gebruiker stoppen.'))return;
  const result=await api('/users/'+user.id,'DELETE',{confirm:true});await navigate('users');notice(result.message || 'Gebruiker verwijderd.');
}
async function usersPage() {
  clear('Gebruikers','Lokale accounts, groepen en persoonlijke SSH-toegang.','users');
  const users=await api('/users');
  root.append(button('Gebruiker toevoegen',()=>navigate('users/new'),'primary'));
  if(me.mandatoryMfa){
    const policy=await api('/emergency');
    const box=node('details',undefined,'panel settings-form');
    box.append(node('summary','Noodbeheer · '+policy.address),node('p','Alleen via https://'+policy.host+' vanaf het ingestelde LAN-adres. Een wijziging beëindigt toegang vanaf het vorige adres.'));
    if(me.actor.sub!=='local:breakglass'){
      const ip=field(box,'Vast IPv4-adres beheer-pc',policy.address);
      const otp=field(box,'Nieuwe authenticatorcode','','password');
      otp.inputMode='numeric';otp.autocomplete='one-time-code';otp.maxLength=6;
      box.append(button('Beheeradres wijzigen',async()=>{
        if(!confirm('Noodbeheer alleen toestaan vanaf '+ip.value.trim()+'?'))return;
        try{
          await api('/emergency','PUT',{address:ip.value.trim(),code:otp.value});
          await usersPage();notice('Beheeradres gewijzigd.');
        }finally{otp.value='';}
      }));
    }
    root.append(box);
  }
  const list=panel('Alle gebruikers');root.append(list);listFilter(list,'Zoek gebruiker, e-mailadres of rol',users,user=>[user.name,user.email,user.ssh?.username,roleLabels[user.role],...user.groups].join(' '),rows=>table(['Naam','E-mailadres','SSH-account','Rol','Servertoegang','Groepen','Aanmelden','MFA','Status','Beheer'],rows.map(user=>[
    button(user.name,()=>navigate('users/'+user.id)),user.email,user.ssh?.username || 'Nog niet ingesteld',roleLabels[user.role] || 'Onbekend',user.role==='admin'?'Alle servers':(user.serverIds?.length || 0)+' direct'+(user.groups.length?' + groepen':''),user.groups.map(groupLabel).join(', ') || '—',
    [user.localLogin?'Lokaal':'',user.authentikLinked?'Authentik':''].filter(Boolean).join(' + ') || 'Geen',
    mfaStatus(user),node('span',user.active?'Actief':'Uitgeschakeld',user.active?'tag':'tag neutral'),append(node('div',undefined,'form-actions'),button('Bewerken',()=>navigate('users/'+user.id)),...(canDeleteUser(user)?[button('Verwijderen',()=>deleteUser(user),'danger')]:[]))
  ])));
}
async function userPage(id) {
  if(me.actor.role!=='admin'){await dashboard();return;}
  if(id!=='new' && !/^[0-9]+$/.test(id)){await usersPage();return;}
  clear(id==='new'?'Gebruiker toevoegen':'Gebruiker laden…','Profiel, toegang en SSH-account.','users');
  const [user,groups,servers]=await Promise.all([id==='new'?Promise.resolve(null):api('/users/'+id),api('/groups'),api('/servers')]);
  clear(user?user.name:'Gebruiker toevoegen',user?'':'Stel de identiteit en toegang voor het nieuwe account in.','users');
  root.append(routeLink('users','← Alle gebruikers','text-link'));
  if (user) {
    const initials=user.name.trim().split(/\s+/).slice(0,2).map(part=>Array.from(part)[0]).join('').toLocaleUpperCase('nl');
    const avatar=node('div',initials,'user-profile-avatar'); avatar.setAttribute('aria-hidden','true');
    root.append(append(node('div',undefined,'panel user-profile-summary'),avatar,
      node('span',user.email,'muted'),
      append(node('div',undefined,'user-profile-tags'),node('span',roleLabels[user.role],'tag neutral'),
        node('span',user.active?'Actief':'Uitgeschakeld',user.active?'tag':'tag neutral'))));
  }
  if(user?.protected){root.append(append(panel('Noodbeheerder'),node('p','Dit beschermde account beheer je via Mijn account.'),routeLink('account/security','Accountbeveiliging openen →','button')));return;}
  const columns=node('div',undefined,'user-profile-grid');root.append(columns);
  const form=panel('Profiel & rollen');form.classList.add('settings-form');columns.append(form);
  const name=field(form,'Naam',user?.name || '');const email=field(form,'E-mailadres',user?.email || '','email');
  const role=selectInput(form,'Rol',[['viewer','Gebruiker — alleen bekijken'],['operator','Beheerder — toegewezen servers beheren'],['admin','Super user — alles beheren']],user?.role || 'viewer');
  const active=field(form,'Account actief','','checkbox');active.checked=user?.active ?? true;
  form.append(node('h3','Groepen'));const choices=[];
  for(const group of groups){const input=field(form,groupLabel(group.name),'','checkbox');input.checked=Boolean(user?.groups.includes(group.name));choices.push([group.name,input]);}
  if(!groups.length)form.append(node('p','Er zijn nog geen groepen.'),routeLink('groups','Groepen beheren →','text-link'));
  form.append(node('p','Super user: alle servers en centrale instellingen. Beheerder: beheer van toegewezen servers. Gebruiker: alleen bekijken van toegewezen servers. SSH en sudo volgen automatisch deze rol en servertoewijzing.','muted'));
  const security=panel('Aanmelden & beveiliging');security.classList.add('settings-form');columns.append(security);
  const local=field(security,'Lokaal aanmelden toestaan','','checkbox');local.checked=user?.localLogin ?? true;
  const password=field(security,user?'Nieuw lokaal wachtwoord (leeg = behouden)':'Lokaal wachtwoord (minimaal 16 tekens)','','password');password.autocomplete='new-password';
  if (user) {
    if (user.authentikLinked) {
      security.append(node('p','Authentik gekoppeld.','muted'),
        button('Authentik loskoppelen',async()=>{await api('/users/'+user.id+'/authentik','DELETE');await userPage(String(user.id));notice('Authentik losgekoppeld.');}));
    }
    const mfa=node('div',undefined,'account-mfa');
    security.append(node('h3','Tweestapsverificatie (MFA)'),mfa);
    if (String(user.id)===String(me.actor.id)) {
      Object.assign(me.actor,{localLogin:user.localLogin,mfaEnabled:user.mfaEnabled,authentikLinked:user.authentikLinked});
      renderAccountMfa(mfa,me.actor);
    } else {
      mfa.append(mfaStatus(user));
      if (user.localLogin) mfa.append(node('p','De gebruiker stelt MFA in via Mijn account.','muted'));
      if (user.authentikLinked) mfa.append(node('p','Voor aanmelden via Authentik beheert de gebruiker MFA in Authentik.','muted'));
    }
  }
  const access=panel('Toegang tot servers');access.classList.add('user-server-access');const serverChoices=[];
  const allAccess=node('p','Een Super user heeft toegang tot alle servers.','muted');access.append(allAccess);
  const assignment=node('div',undefined,'user-server-assignment');access.append(assignment);
  for(const server of servers){
    const row=node('div');const input=field(row,server.name,'','checkbox');input.checked=Boolean(user?.serverIds?.includes(server.id));
    const viaGroup=node('small','','muted');row.append(viaGroup);assignment.append(row);serverChoices.push({server,input,viaGroup});
  }
  if(!servers.length)assignment.append(node('p','Er zijn nog geen servers.','muted'));
  assignment.append(node('p','Vink servers aan voor rechtstreekse toegang. Groepslidmaatschap kan daarnaast toegang geven; die toegang vervalt pas als je het groepslidmaatschap of de servergroep verwijdert. Voor Super users en Beheerders worden SSH en sudo automatisch toegepast zodra een persoonlijke sleutel beschikbaar is.','muted'));
  function updateAccess(){const superUser=role.value==='admin';allAccess.hidden=!superUser;assignment.hidden=superUser;const selectedGroups=choices.filter(row=>row[1].checked).map(row=>row[0]);for(const choice of serverChoices)choice.viaGroup.textContent=choice.server.groups?.some(group=>selectedGroups.includes(group))?'Ook toegankelijk via een groep':'';}
  role.addEventListener('change',updateAccess);for(const [,input] of choices)input.addEventListener('change',updateAccess);updateAccess();
  columns.append(access);
  const ssh=panel('Persoonlijk SSH-account');ssh.classList.add('settings-form');columns.append(ssh);
  const username=field(ssh,'Linux-/SSH-gebruikersnaam',user?.ssh?.username || '');username.placeholder='bijvoorbeeld cwi';username.maxLength=31;username.pattern='[a-z_][a-z0-9_-]{0,30}';
  ssh.append(node('p','Gebruik een lowercase naam die niet als systeem- of templateaccount bestaat. Leeg betekent automatisch: eerste letter voornaam + twee letters van het laatste achternaamdeel, bijvoorbeeld cwi of tme. Eerder gebruikte namen blijven gereserveerd voor dezelfde persoon.','muted'));
  const generate=!user?field(ssh,'Persoonlijke SSH-sleutel genereren (eenmalige download via eigen login)','','checkbox'):null;if(generate)generate.checked=true;
  if(user?.ssh?.publicKey){
    ssh.append(node('p',user.ssh.fingerprint,'ssh-fingerprint'),node('p',user.ssh.downloadAvailable?'Private-keydownload staat klaar in het eigen account.':'Private key niet meer te downloaden. Alleen de publieke sleutel is bewaard.','muted'));
    const key=node('textarea');key.value=user.ssh.publicKey;key.readOnly=true;key.setAttribute('aria-label','Publieke SSH-sleutel');ssh.append(key);
    ssh.append(button('SSH-sleutel vervangen',async()=>{if(username.value!==(user.ssh?.username || ''))throw new Error('Sla eerst de SSH-gebruikersnaam op.');if(!confirm('Nieuwe sleutel maken? De oude sleutel wordt op VM’s ingetrokken zodra de Ansible-taak slaagt.'))return;await api('/users/'+user.id+'/ssh-key','POST',{replace:true});await userPage(String(user.id));notice('Nieuwe sleutel staat klaar. Controleer de Ansible-taakstatus.');}));
  } else if(user)ssh.append(node('p','Deze gebruiker heeft nog geen SSH-sleutel.'),button('SSH-sleutel genereren',async()=>{if(username.value!==(user.ssh?.username || ''))throw new Error('Sla eerst de SSH-gebruikersnaam op.');await api('/users/'+user.id+'/ssh-key','POST',{});await userPage(String(user.id));notice('Sleutel staat klaar via de eigen login.');}));
  ssh.append(node('p','Bij een naamswijziging maakt Ansible een nieuw Linux-account en blokkeert het oude account. Bestaande bestanden blijven in de oude home staan. Werk eerst de GitLab-playbooks bij naar de nieuwe versie.','muted'));
  ssh.append(node('p','Beheerders kunnen geen persoonlijke private key downloaden. Dat kan alleen via Mijn account van de gebruiker.','muted'));
  const actions=node('div',undefined,'form-actions user-profile-actions');root.append(actions);
  actions.append(button('Gebruiker opslaan',async()=>{
    if(user?.ssh?.username && username.value && username.value!==user.ssh.username && user.servers?.length && !confirm('SSH-naam wijzigen? Ansible maakt op gekoppelde VM’s het nieuwe account en trekt de oude toegang in. Tot die taken slagen kan de oude toegang nog bestaan.'))return;
    const result=await api('/users'+(user?'/'+user.id:''),user?'PUT':'POST',{sshUsername:username.value || null,generateSsh:Boolean(generate?.checked),name:name.value,email:email.value,role:role.value,active:active.checked,localLogin:local.checked,password:password.value || null,groups:choices.filter(row=>row[1].checked).map(row=>row[0]),serverIds:serverChoices.filter(row=>row.input.checked).map(row=>row.server.id)});
    await navigate('users/'+result.id);notice('Gebruiker opgeslagen. Controleer bij SSH-wijzigingen de Ansible-status op de VM’s.');
  },'primary'));
  if(user && canDeleteUser(user))actions.append(button('Gebruiker verwijderen',()=>deleteUser(user),'danger'));
  if(user)userSshAssignments(user);
}
function userSshAssignments(user) {
  const section=panel('SSH-toewijzingen');section.classList.add('user-ssh-assignments');root.append(section);
  const heading=section.querySelector('h2');const toolbar=node('div',undefined,'section-heading');heading.remove();toolbar.append(heading);
  const refresh=button('Status vernieuwen',()=>update());toolbar.append(refresh);section.append(toolbar);
  const body=node('div');body.setAttribute('aria-live','polite');section.append(body);
  const status=node('p',undefined,'muted');section.append(status);let previous='',current=user,inFlight=false;
  const pending=()=>current.servers?.some(server=>['queued','running'].includes(server.state));
  function schedule(delay=4000){clearTimeout(userStatusTimer);if(section.isConnected)userStatusTimer=setTimeout(()=>update(),delay);}
  function draw(){
    const signature=JSON.stringify([current.ssh?.username,current.servers]);
    if(signature!==previous){
      const focused=document.activeElement?.dataset.sshServer;
      body.replaceChildren(current.servers?.length?table(['Server','SSH-account','Sudo','Ansible-status'],current.servers.map(server=>{
        const link=button(server.name,()=>serverPage(server.id,'ssh'));link.dataset.sshServer=server.id;
        const labels={queued:'In wachtrij',running:'Wordt toegepast',applied:'Toegepast',failed:'Mislukt',superseded:'Vervangen'};
        return [link,current.ssh?.username || '—',server.sudo?'Ja':'Nee',node('span',labels[server.state] || 'Onbekend',server.state==='applied'?'tag':server.state==='failed'?'tag neutral danger':'tag neutral')];
      })):node('p','Nog geen VM’s toegewezen. Selecteer deze gebruiker bij VM-uitrol of op Server → SSH & sudo.'));
      if(focused)body.querySelectorAll('[data-ssh-server]').forEach(element=>{if(element.dataset.sshServer===focused)element.focus();});previous=signature;
    }
    status.textContent=(pending()?'Status wordt automatisch iedere 4 seconden gecontroleerd.':'Statuscontrole afgerond.')+' Laatste controle: '+new Date().toLocaleTimeString('nl-NL')+'.';
  }
  async function update(){
    if(!section.isConnected || inFlight)return;
    if(document.hidden){if(pending())schedule();return;}
    clearTimeout(userStatusTimer);inFlight=true;refresh.disabled=true;
    try{const latest=await api('/users/'+user.id);if(!section.isConnected)return;current=latest;draw();if(pending())schedule();}
    catch(error){if(error.name!=='AbortError' && section.isConnected){status.textContent='Status ophalen mislukt. De getoonde status is niet actueel; over 10 seconden volgt een nieuwe controle.';schedule(10000);}}
    finally{inFlight=false;refresh.disabled=false;}
  }
  draw();if(pending())schedule();
}
function groupLabel(name) {
  if (name === 'olympra-operators') return 'Operators';
  if (name === 'olympra-viewers') return 'Viewers';
  return name;
}

async function groupsPage() {
  clear('Groepen','Gebruik Olympra-groepen om gebruikers toegang tot servers te geven.','groups');
  const groups = await api('/groups');
  const add = button('Groep toevoegen', () => openGroupDialog(add), 'primary');
  add.setAttribute('aria-haspopup', 'dialog');
  root.querySelector('.page-heading').append(add);
  const list=panel('Alle groepen');root.append(list);listFilter(list,'Zoek groep',groups,group=>[group.name,group.description].join(' '),rows=>table(['Groep','Omschrijving','Beheer'],rows.map(group=>[groupLabel(group.name),group.description,button('Verwijderen',async()=>{if(!confirm('Groep '+groupLabel(group.name)+' verwijderen? Lidmaatschappen en verwijzingen in servertoegang worden verwijderd.')) return;await api('/groups/'+group.id,'DELETE');await groupsPage();notice('Groep en bijbehorende toegangsverwijzingen verwijderd.');})])));
}
function openGroupDialog(opener) {
  const dialog = node('dialog', undefined, 'kuma-dialog group-dialog');
  const title = node('h2', 'Groep toevoegen');
  title.id = 'group-dialog-title';
  dialog.setAttribute('aria-labelledby', title.id);
  const form = node('form');
  const name = field(form, 'Groepsnaam');
  const description = field(form, 'Omschrijving');
  name.required = true;
  name.maxLength = 100;
  name.autofocus = true;
  description.maxLength = 500;
  const errorMessage = node('p', undefined, 'monitoring-warning');
  errorMessage.setAttribute('role', 'alert');
  const save = node('button', 'Groep opslaan', 'primary');
  save.type = 'submit';
  const close = button('Sluiten', () => dialog.close());
  dialog.addEventListener('cancel', event => {
    if (save.disabled) event.preventDefault();
  });
  form.append(node('p', 'Groepsnamen blijven vast zodat serverrechten niet ongemerkt veranderen.', 'muted'), errorMessage, save);
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (save.disabled) return;
    save.disabled = true;
    close.disabled = true;
    errorMessage.textContent = '';
    try {
      await api('/groups', 'POST', {name: name.value, description: description.value});
      if (dialog.isConnected) {
        dialog.close();
        await groupsPage();
        root.querySelector('.page-heading button')?.focus();
        notice('Groep toegevoegd.');
      }
    } catch (error) {
      if (error.name !== 'AbortError') errorMessage.textContent = error.message;
    } finally {
      save.disabled = false;
      close.disabled = false;
    }
  });
  dialog.append(append(node('div', undefined, 'section-heading'), title, close), form);
  dialog.addEventListener('close', () => {
    dialog.remove();
    if (opener.isConnected) opener.focus();
  }, {once: true});
  root.append(dialog);
  dialog.showModal();
}
async function audit(){clear('Auditlog','Beheeracties en deploymentresultaten.','audit');const rows=await api('/audit'),section=panel('Gebeurtenissen');root.append(section);listFilter(section,'Zoek actor, actie of object',rows,x=>[x.at,x.actor,x.action,x.object].join(' '),filtered=>table(['Tijd','Actor','Actie','Object'],filtered.map(x=>[x.at,x.actor,x.action,x.object])));}

async function templatesPage() {
  clear('Proxmox-templates', 'Kies je standaardtemplate uit Proxmox. Templates maak en onderhoud je in Proxmox.', 'templates');
  const catalog = await api('/proxmox/catalog');
  const form = panel('Standaardtemplate'); root.append(form);
  if (catalog.defaultTemplateWarning) form.append(node('p', catalog.defaultTemplateWarning, 'muted'));
  const select = node('select'); select.id = 'olympra-field-' + (++fieldCounter);
  const caption = node('label', 'Standaardtemplate voor nieuwe VM’s'); caption.htmlFor = select.id;
  const none = node('option', 'Geen standaard — kies bij elke uitrol'); none.value = ''; select.append(none);
  catalog.templates.forEach(row => { const option = node('option', `${row.name || row.vmid} · VMID ${row.vmid} · ${row.node}`); option.value = String(row.vmid); select.append(option); });
  select.value = catalog.defaultTemplate ? String(catalog.defaultTemplate.vmid) : '';
  form.append(append(node('div', undefined, 'field'), caption, select));
  form.append(node('p', 'Gebruik een schoon Debian/Ubuntu amd64-template met cloud-init-drive, OpenSSH en geïnstalleerde QEMU Guest Agent. Olympra controleert de cloud-init-drive bij opslaan; de werking van de Guest Agent wordt tijdens de VM-uitrol gecontroleerd.', 'muted'));
  form.append(button('Standaardtemplate opslaan', async () => {
    await api('/proxmox/default-template', 'PUT', { vmid: select.value ? Number(select.value) : null });
    await templatesPage(); notice(select.value ? 'Standaardtemplate opgeslagen.' : 'Standaardtemplate gewist.');
  }, 'primary'));
  form.append(button('Templates opnieuw ophalen', templatesPage), button('VM uitrollen', provisionPage));
  if (!catalog.templates.length) form.append(node('p', 'Geen QEMU-templates zichtbaar. Maak een template op Proxmox of controleer de rechten van het API-token.'));
  root.append(append(panel('Beschikbare templates'), table(['Naam', 'VMID', 'Node'], catalog.templates.map(row => [row.name, row.vmid, row.node]))));
  root.append(node('p','Maak en onderhoud templates in Proxmox. Olympra gebruikt het gekozen template voor VM-uitrol.','muted'));
}

const vmEnvironmentLabels = {test: 'Test', acceptatie: 'Acceptatie', productie: 'Productie', all: 'Alle omgevingen'};
const databaseEngineLabels = {postgresql: 'PostgreSQL', mariadb: 'MariaDB'};

async function provisionPage() {
  clear('VM uitrollen op Proxmox', 'Kies een template, bepaal de resources en stel direct de SSH-gebruikers en toegang in.', 'provision');
  const form = panel('Nieuwe VM'); form.classList.add('vm-form', 'provision-form');
  const historySummary = node('summary', 'Uitroltaken');
  const historyBody = node('div', undefined, 'provision-history-body');
  const history = append(node('details', undefined, 'panel provision-history'), historySummary, historyBody);
  root.append(form, history);
  let historyRequest = 0;
  async function loadHistory() {
    if (!history.isConnected) return;
    const request = ++historyRequest;
    clearTimeout(refreshTimer);
    const jobs = (await api('/proxmox/provisions')).filter(row=>row.kind!=='template');
    if (!history.isConnected || request !== historyRequest) return;
    const active = jobs.filter(job => ['queued', 'running'].includes(job.state)).length;
    history.open = active > 0 || history.open;
    historySummary.textContent = active ? `Uitroltaken · ${active} actief` : `Uitroltaken · ${jobs.length}`;
    historyBody.replaceChildren(jobs.length
      ? table(['Tijd', 'VMID', 'Naam', 'Status / stap', 'Resultaat'], jobs.map(job => [
        new Date(job.created).toLocaleString('nl-NL'), job.vmid,
        job.serverId ? button(job.displayName || job.name, () => serverPage(job.serverId), 'text-link') : job.displayName || job.name,
        append(node('div'),statusTag(job.state),node('small',job.stage,'muted')), job.result?.error || job.result?.address || '',
      ]))
      : node('p', 'Er zijn nog geen uitroltaken.', 'muted'));
    if (active) refreshTimer = setTimeout(() => loadHistory().catch(error => notice(error.message)), 4000);
  }
  loadHistory().catch(error => {
    if (error.name !== 'AbortError') historyBody.replaceChildren(node('p', error.message, 'muted'));
  });
  const catalog = await api('/proxmox/catalog');
  if (catalog.defaultTemplateWarning) form.append(node('p', catalog.defaultTemplateWarning, 'muted'));
  if (!catalog.templates.length) { form.append(node('p', 'Er zijn geen QEMU-templates zichtbaar. Controleer je Proxmox-token en maak eerst een cloud-init-template met QEMU Guest Agent.')); return; }
  function selectField(title, rows, key, label) {
    const select = node('select'); select.id = 'olympra-field-' + (++fieldCounter);
    const caption = node('label', title); caption.htmlFor = select.id;
    rows.forEach(row => { const option = node('option', label(row)); option.value = String(row[key]); select.append(option); });
    form.append(append(node('div', undefined, 'field'), caption, select)); return select;
  }
  const template = selectField('Template', catalog.templates, 'vmid', row => `${row.name || row.vmid} · VMID ${row.vmid} · ${row.node}`);
  const placeholder = node('option', 'Kies een template'); placeholder.value = ''; template.prepend(placeholder);
  template.value = catalog.defaultTemplate ? String(catalog.defaultTemplate.vmid) : '';
  const target = selectField('Proxmox-node', catalog.nodes, 'node', row => row.node);
  if (catalog.defaultTemplate) target.value = catalog.defaultTemplate.node;
  template.addEventListener('change', () => { const selected = catalog.templates.find(x => String(x.vmid) === template.value); if (selected && target.value!==selected.node) { target.value = selected.node; target.dispatchEvent(new Event('change')); } });
  const displayName = field(form, 'Weergavenaam', '');
  displayName.placeholder = 'CEM - Test Omgeving';
  displayName.maxLength = 80;
  const name = field(form, 'Hostnaam / naam in Proxmox', '');
  name.placeholder = 'cem-test-omgeving';
  name.maxLength = 63;
  const hostnamePattern = /^[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
  let suggestedName = '';
  displayName.addEventListener('input', () => {
    const previousSuggestion = suggestedName;
    suggestedName = displayName.value.normalize('NFKD').replace(/\p{M}/gu, '').toLowerCase()
      .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    if (/^[0-9]/.test(suggestedName)) suggestedName = 'vm-' + suggestedName;
    suggestedName = suggestedName.slice(0, 63).replace(/-+$/, '');
    if (!name.value || name.value === previousSuggestion) name.value = suggestedName;
  });
  const vmid = field(form, 'Nieuw VMID', catalog.nextId, 'number');
  const profile = selectInput(form, 'VM-profiel', [['general', 'Gewone server'], ['database', 'Databasehost']], 'general');
  const environment = selectInput(form, 'Omgeving', [['', 'Geen omgeving'], ...Object.entries(vmEnvironmentLabels)], '');
  const databaseEngine = selectInput(form, 'Database-engine', Object.entries(databaseEngineLabels), 'postgresql');
  const databaseEngineField = append(node('div', undefined, 'vm-section-fields'), databaseEngine.closest('.field'));
  databaseEngineField.hidden = true;
  const storage = selectField('Doelopslag', [], 'storage', row=>row.storage);
  const cores = field(form, 'vCPU', 2, 'number');
  const memoryOptions = Array.from({length: 20}, (_, index) => ({mib: (index + 1) * 1024, label: `${index + 1} GB`}));
  const memory = selectField('RAM', memoryOptions, 'mib', option => option.label);
  memory.value = '2048';
  const disk = field(form, 'Systeemschijf in GiB (leeg = templategrootte; alleen vergroten)', 20, 'number');
  const bridge = selectField('Netwerkbridge', [], 'bridge', row=>row.bridge);
  const optionsStatus=node('p','Node-opties ophalen…','muted'); form.append(optionsStatus);
  const vlan = field(form, 'VLAN-tag', '', 'number');
  vlan.min = 1;
  vlan.max = 4094;
  vlan.placeholder = 'Zonder VLAN-tag';
  const ip = field(form, 'IPv4/prefix (leeg = DHCP)', '');
  const gateway = field(form, 'Gateway (alleen bij vast IPv4)', '');
  function formSection(title, inputs, expanded=true) {
    const section=node(expanded?'section':'details',undefined,'vm-section');
    section.append(node(expanded?'h3':'summary',title));const fields=node('div',undefined,'vm-section-fields');
    inputs.forEach(input=>fields.append(input.closest('.field')));section.append(fields);form.append(section);return section;
  }
  const basics = formSection('Basis',[template,target,vmid]);
  basics.append(
    append(node('div', undefined, 'vm-section-fields'), displayName.closest('.field'), name.closest('.field'), profile.closest('.field'), environment.closest('.field')),
    databaseEngineField,
    node('p', 'De weergavenaam verschijnt ook bij Notities in Proxmox. Je kunt de voorgestelde hostnaam aanpassen.', 'muted'),
  );
  const resourcesSection = formSection('Resources', [cores, memory, disk, storage]);
  const {defaults: databaseDefaults, minimum: databaseMinimum} = catalog.databaseResources;
  const workloadPresets = {
    low: {label: 'Laag', cores: databaseDefaults.cores, memory: databaseDefaults.memory, description: 'Enkele testers of applicaties die af en toe tegelijk queries uitvoeren.'},
    medium: {label: 'Gemiddeld', cores: 4, memory: 8192, description: 'Meerdere gebruikers of applicaties die regelmatig tegelijk queries uitvoeren.'},
    high: {label: 'Hoog', cores: 8, memory: 16384, description: 'Veel gelijktijdige queries, intensieve schrijfacties of zware rapportages.'},
  };
  const workload = selectInput(resourcesSection, 'Verwachte gelijktijdige belasting', [
    ['', 'Zelf bepalen'], ...Object.entries(workloadPresets).map(([id, preset]) => [id, preset.label]),
  ], '');
  const workloadField = workload.closest('.field');
  const workloadHint = node('p', '', 'muted');
  workloadHint.id = 'database-workload-hint';
  workloadHint.setAttribute('aria-live', 'polite');
  workload.setAttribute('aria-describedby', workloadHint.id);
  resourcesSection.insertBefore(workloadField, resourcesSection.children[1]);
  workloadField.after(workloadHint);
  const resourceHint = node('p', '', 'muted');
  const resourceEstimate = node('p', 'Richtwaarde voor licht testgebruik: 1–5 kleine databases met weinig gelijktijdige activiteit. Stem grotere omgevingen af op datavolume en belasting.', 'muted');
  resourceHint.textContent = `Databasehost vereist minimaal ${databaseMinimum.cores} vCPU, ${databaseMinimum.memory / 1024} GB RAM en ${databaseMinimum.diskGiB} GiB schijf.`;
  resourcesSection.append(resourceHint, resourceEstimate);
  let selectedWorkload = null;
  function updateWorkload() {
    const databaseHost = profile.value === 'database';
    const testEnvironment = environment.value === 'test';
    workload.value = selectedWorkload ?? (testEnvironment ? 'low' : '');
    const preset = workloadPresets[workload.value];
    workloadField.hidden = !databaseHost;
    workloadHint.hidden = !databaseHost || !preset;
    workloadHint.textContent = preset
      ? `${preset.description} Voorstel is ${preset.cores} vCPU en ${preset.memory / 1024} GB RAM. Je kunt beide waarden aanpassen.`
      : '';
    resourceHint.hidden = !databaseHost;
    resourceEstimate.hidden = !databaseHost || !testEnvironment || workload.value !== 'low';
  }
  workload.addEventListener('change', () => {
    selectedWorkload = workload.value;
    const preset = workloadPresets[selectedWorkload];
    if (preset) {
      cores.value = String(preset.cores);
      memory.value = String(preset.memory);
    }
    updateWorkload();
  });
  updateWorkload();
  const resourcePresets = { general: [cores.value, memory.value, disk.value],
    database: [databaseDefaults.cores, databaseDefaults.memory, databaseDefaults.diskGiB].map(String) };
  let previousProfile = profile.value;
  const networkSection = formSection('Netwerk', [bridge, vlan, ip, gateway]);
  networkSection.append(optionsStatus);
  const resourceFields = append(node('div', undefined, 'provision-columns'), resourcesSection, networkSection);
  const advanced = formSection('Geavanceerd', [], false);
  const pool = selectInput(advanced, 'Proxmox-resourcepool', [['', 'Geen resourcepool']], '');
  const poolOverride = field(advanced, 'Pool-ID (optioneel)', '');
  poolOverride.closest('.field').hidden = true;
  const poolStatus = node('p', '', 'muted');
  advanced.append(poolStatus);
  advanced.addEventListener('toggle', async () => {
    if (!advanced.open || poolStatus.textContent) return;
    poolStatus.textContent = 'Resourcepools ophalen…';
    try {
      const pools = await api('/proxmox/pools');
      for (const id of pools) {
        const option = node('option', id);
        option.value = id;
        pool.append(option);
      }
      if (!pools.length) {
        poolOverride.closest('.field').hidden = false;
        poolStatus.textContent = 'Het Proxmox-token ziet geen resourcepools. Je kunt de pool-ID handmatig invullen.';
      } else {
        poolStatus.textContent = 'Pools die zichtbaar zijn voor het Proxmox-token.';
      }
    } catch (error) {
      if (error.name === 'AbortError') return;
      poolStatus.textContent = 'Resourcepools konden niet worden opgehaald. Je kunt de pool-ID handmatig invullen.';
      pool.closest('.field').hidden = true;
      poolOverride.closest('.field').hidden = false;
    }
  });
  const accessSummary = node('summary', 'Toegang en gebruikers');
  const access = append(node('details', undefined, 'vm-section'), accessSummary);
  const databaseNotice = node('p', 'Dit profiel installeert PostgreSQL en pgAdmin. Persoonlijke databasezelfservice is beschikbaar voor Test.', 'muted');
  databaseNotice.hidden = true;
  databaseEngine.addEventListener('change', () => {
    databaseNotice.textContent = databaseEngine.value === 'mariadb'
      ? 'Dit profiel installeert MariaDB en Adminer en maakt de database en gebruiker olympra aan.'
      : 'Dit profiel installeert PostgreSQL en pgAdmin. Persoonlijke databasezelfservice is beschikbaar voor Test.';
  });
  access.append(node('p','Super users hebben automatisch toegang. Wijs groepen of personen toe voor toegang op deze VM. SSH en sudo volgen hun rol.','muted'));
  const groupFields = append(node('div'), node('h3', 'Groepen'));
  const userFields = append(node('div'), node('h3', 'Directe toegang'));
  access.append(append(node('div', undefined, 'provision-columns provision-access'), groupFields, userFields));
  const accessFields = append(node('div', undefined, 'provision-columns'), access, advanced);
  profile.addEventListener('change', () => {
    const databaseHost = profile.value === 'database';
    resourcePresets[previousProfile] = [cores.value, memory.value, disk.value];
    previousProfile = profile.value;
    [cores.value, memory.value, disk.value] = resourcePresets[profile.value];
    if (databaseHost && !environment.value) {
      environment.value = 'test';
      environment.dispatchEvent(new Event('change'));
    }
    databaseEngineField.hidden = !databaseHost;
    updateWorkload();
    access.hidden = databaseHost;
    databaseNotice.hidden = !databaseHost;
  });
  environment.addEventListener('change', updateWorkload);
  const applySoftware=field(form,'Standaardsoftware via Ansible toepassen','','checkbox');applySoftware.checked=true;
  const [groups, users] = await Promise.all([api('/groups'), api('/users')]);
  const groupChoices = groups.map(group => ({name: group.name, input: field(groupFields, groupLabel(group.name), '', 'checkbox')}));
  const assignedChoices = users.filter(user => user.active && user.role !== 'admin')
    .map(user => ({id: user.id, input: field(userFields, user.name + ' · ' + roleLabels[user.role], '', 'checkbox')}));
  if (!groupChoices.length) groupFields.append(node('p', 'Geen groepen beschikbaar.', 'muted'));
  if (!assignedChoices.length) userFields.append(node('p', 'Geen gebruikers met een toewijzing nodig.', 'muted'));
  access.addEventListener('change', () => {
    const selected = [...groupChoices, ...assignedChoices].filter(choice => choice.input.checked).length;
    accessSummary.textContent = selected ? `Toegang en gebruikers · ${selected} geselecteerd` : 'Toegang en gebruikers';
  });
  let optionsReady=false; let optionsVersion=0;
  function validateBasics() {
    if (!template.value || !target.value) throw new Error('Kies een template en een Proxmox-node.');
    if (!Number.isInteger(Number(vmid.value)) || Number(vmid.value) < 100 || Number(vmid.value) > 999999999) throw new Error('Vul een geldig VMID in.');
    if (!hostnamePattern.test(name.value.trim())) throw new Error('Gebruik een hostnaam van maximaal 63 tekens die begint met een kleine letter en eindigt op een letter of cijfer.');
    if (profile.value === 'database' && !environment.value) throw new Error('Kies een omgeving voor de databasehost.');
  }
  function validateResources() {
    if (!optionsReady || !storage.value || !bridge.value) throw new Error('Kies beschikbare doelopslag en een netwerkbridge.');
    if (!Number.isInteger(Number(cores.value)) || Number(cores.value) < 1 || Number(cores.value) > 32) throw new Error('Kies 1 tot en met 32 vCPU’s.');
    if (disk.value && (!Number.isInteger(Number(disk.value)) || Number(disk.value) < 8 || Number(disk.value) > 2048)) throw new Error('Kies een systeemschijf van 8 tot en met 2048 GiB.');
    if (profile.value === 'database') {
      const {minimum} = catalog.databaseResources;
      if (Number(cores.value) < minimum.cores || Number(memory.value) < minimum.memory || Number(disk.value) < minimum.diskGiB) {
        throw new Error(resourceHint.textContent);
      }
    }
    if (vlan.value && (!Number.isInteger(Number(vlan.value)) || Number(vlan.value) < 1 || Number(vlan.value) > 4094)) throw new Error('Kies een VLAN van 1 tot en met 4094.');
    if (Boolean(ip.value.trim()) !== Boolean(gateway.value.trim())) throw new Error('Vul zowel IPv4/prefix als gateway in, of laat beide leeg voor DHCP.');
    if (ip.value.trim()) {
      const address = /^(?:\d{1,3}\.){3}\d{1,3}$/;
      const [hostIp, prefix, extra] = ip.value.trim().split('/');
      const validIp = value => address.test(value) && value.split('.').every(part => Number(part) <= 255);
      if (!validIp(hostIp) || !validIp(gateway.value.trim()) || !/^\d{1,2}$/.test(prefix || '') || Number(prefix) < 1 || Number(prefix) > 32 || extra !== undefined) {
        throw new Error('Gebruik een geldig IPv4-adres met prefix en een geldige IPv4-gateway.');
      }
    }
  }
  const submit=button('VM aanmaken en inrichten', async () => {
    validateBasics();
    validateResources();
    const hostname = name.value.trim();
    const databaseHost = profile.value === 'database';
    const result = await api('/proxmox/provisions', 'POST', { name: hostname, displayName: displayName.value.trim() || null, profile: profile.value, environment: environment.value || null, vmid: Number(vmid.value), template: Number(template.value), node: target.value,
      ...(databaseHost ? {databaseEngine: databaseEngine.value} : {}),
      storage: storage.value, pool: poolOverride.value.trim() || pool.value || null, cores: Number(cores.value), memory: Number(memory.value), diskGiB: disk.value ? Number(disk.value) : null,
      bridge: bridge.value, vlan: vlan.value ? Number(vlan.value) : null, ipv4: ip.value.trim() || null, gateway: gateway.value.trim() || null,
      groups:databaseHost ? [] : groupChoices.filter(choice=>choice.input.checked).map(choice=>choice.name),subjects:[],applySoftware:applySoftware.checked,
      assignedUsers:databaseHost ? [] : assignedChoices.filter(row=>row.input.checked).map(row=>row.id),sshAccounts:[],sshUsers:[] });
    notice(`Uitrol voor VMID ${result.vmid} ingepland.`); await loadHistory();
  }, 'primary');
  let networkAdjusted = false;
  let chosenBridge = '';
  function applyNetworkDefault() {
    const saved = catalog.vmNetworkDefaults?.[environment.value];
    const available = [...bridge.options].some(option => option.value === saved?.bridge);
    bridge.selectedIndex = saved?.bridge ? -1 : 0;
    if (available) bridge.value = saved.bridge;
    vlan.value = available ? (saved.vlan ?? '') : '';
    if (saved?.bridge && !available && optionsReady) {
      optionsStatus.textContent = 'De standaardbridge ' + saved.bridge + ' is niet beschikbaar op deze node. Kies een bridge en controleer de VLAN-tag.';
    }
  }
  environment.addEventListener('change', () => {
    networkAdjusted = false;
    if (optionsReady) {
      optionsStatus.textContent = 'Beschikbare VM-opslag en actieve bridges op ' + target.value + '.';
      applyNetworkDefault();
    }
  });
  function rememberNetworkChoice() {
    networkAdjusted = true;
    chosenBridge = bridge.value;
  }
  bridge.addEventListener('change', rememberNetworkChoice);
  vlan.addEventListener('input', rememberNetworkChoice);
  async function loadNodeOptions() {
    const version=++optionsVersion; optionsReady=false; submit.disabled=true; storage.disabled=true;bridge.disabled=true;
    storage.replaceChildren();bridge.replaceChildren();optionsStatus.textContent='Opslag en netwerkbridges ophalen voor '+target.value+'…';
    try {
      const selectedNode=target.value;
      const options=await api('/proxmox/node-options?node='+encodeURIComponent(selectedNode));
      if(version!==optionsVersion || !form.isConnected) return;
      for(const row of options.storages) {const free=row.available==null ? '' : ' · '+(row.available/(1024**3)).toLocaleString('nl-NL',{maximumFractionDigits:1})+' GiB vrij';const option=node('option',row.storage+free);option.value=row.storage;storage.append(option);}
      for(const row of options.bridges) {const option=node('option',row.bridge+(row.vlanAware ? ' · VLAN-aware' : ''));option.value=row.bridge;bridge.append(option);}
      storage.disabled=!options.storages.length;bridge.disabled=!options.bridges.length;
      optionsReady=Boolean(options.storages.length && options.bridges.length);submit.disabled=!optionsReady;
      optionsStatus.textContent=optionsReady ? 'Beschikbare VM-opslag en actieve bridges op '+selectedNode+'.' : 'Geen geschikte VM-opslag of actieve bridge beschikbaar op deze node. Controleer Proxmox en tokenrechten.';
      if (networkAdjusted) bridge.value = chosenBridge;
      else applyNetworkDefault();
    } catch(error) {if(error.name!=='AbortError' && version===optionsVersion) optionsStatus.textContent='Node-opties ophalen mislukt: '+error.message;}
  }
  target.addEventListener('change',loadNodeOptions);
  const review = node('div');
  const steps = [
    {title: 'VM en omgeving', elements: [basics], validate: validateBasics},
    {title: 'Resources en netwerk', elements: [resourceFields, button('Opslag en bridges vernieuwen', loadNodeOptions)], validate: validateResources},
    {title: 'Toegang en software', elements: [accessFields, databaseNotice, applySoftware.closest('.field')]},
    {title: 'Controleren en uitrollen', elements: [review]},
  ];
  const indicator = node('ol', undefined, 'provision-progress');
  indicator.setAttribute('role', 'list');
  indicator.setAttribute('aria-label', 'Voortgang VM-uitrol');
  const stepHeading = node('h3');
  stepHeading.tabIndex = -1;
  const progressItems = steps.map((step, index) => {
    const number = node('span', index + 1, 'provision-step-number');
    number.setAttribute('aria-hidden', 'true');
    return append(node('li'), number, node('span', step.title, 'provision-step-label'));
  });
  indicator.append(...progressItems);
  const panels = steps.map(step => append(node('section', undefined, 'provision-step'), ...step.elements));
  let activeStep = 0;
  const back = button('Terug', () => showStep(activeStep - 1));
  const next = button('Volgende', () => {
    steps[activeStep].validate?.();
    showStep(activeStep + 1);
  }, 'primary');
  function showStep(index, focus = true) {
    activeStep = index;
    panels.forEach((panel, position) => { panel.hidden = position !== index; });
    progressItems.forEach((item, position) => {
      item.classList.toggle('is-complete', position < index);
      item.firstElementChild.textContent = position < index ? '✓' : String(position + 1);
      if (position === index) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    stepHeading.textContent = `Stap ${index + 1} van ${steps.length} · ${steps[index].title}`;
    back.hidden = index === 0;
    next.hidden = index === steps.length - 1;
    submit.hidden = index !== steps.length - 1;
    if (!submit.hidden) {
      const targetGroups = groupChoices.filter(choice => choice.input.checked).map(choice => groupLabel(choice.name));
      const targetUsers = assignedChoices.filter(choice => choice.input.checked).map(choice => choice.input.labels[0].textContent);
      const accessLabel = profile.value === 'database' ? 'Super users' : [...targetGroups, ...targetUsers].join(', ') || 'Super users';
      review.replaceChildren(table(['Onderdeel', 'Keuze'], [
        ['Naam', displayName.value.trim() || name.value.trim()], ['Hostnaam', name.value.trim()],
        ['Profiel en omgeving', profile.selectedOptions[0].textContent + ' · ' + environment.selectedOptions[0].textContent],
        ...(profile.value === 'database' ? [['Database-engine', databaseEngineLabels[databaseEngine.value]]] : []),
        ['Template', template.selectedOptions[0].textContent], ['Proxmox-node / VMID', target.value + ' / ' + vmid.value],
        ['Resources', cores.value + ' vCPU · ' + memory.selectedOptions[0].textContent + ' RAM · ' + (disk.value ? disk.value + ' GiB' : 'templategrootte')],
        ['Opslag / pool', storage.value + ' / ' + (poolOverride.value.trim() || pool.value || 'Geen resourcepool')],
        ['Netwerk', bridge.value + (vlan.value ? ' · VLAN ' + vlan.value : '') + ' · ' + (ip.value.trim() ? ip.value.trim() + ' via ' + gateway.value.trim() : 'DHCP')],
        ['Toegang', accessLabel], ['Standaardsoftware via Ansible', applySoftware.checked ? 'Ja' : 'Nee'],
      ]));
    }
    if (focus) stepHeading.focus();
  }
  form.append(indicator, stepHeading, ...panels, append(node('div', undefined, 'provision-actions'), back, next, submit));
  showStep(0, false);
  await loadNodeOptions();
}
document.querySelector('.skip-link').addEventListener('click',event=> { event.preventDefault(); root.focus(); });
window.addEventListener('hashchange',renderRoute);
document.querySelector('#menu-toggle').addEventListener('click',()=>setMenu(!document.querySelector('#olympra-workspace').classList.contains('menu-open')));
document.querySelector('#sidebar-shade').addEventListener('click',()=>setMenu(false));
document.addEventListener('click',event=> { const menu=document.querySelector('.account-menu'); if(menu && !menu.contains(event.target)) menu.open=false; });
document.addEventListener('keydown',event=> { if(event.key==='Escape') document.querySelector('.account-menu')?.removeAttribute('open'); });
document.addEventListener('keydown',event=> { if(event.key==='Escape') { setMenu(false); document.querySelector('#menu-toggle').focus(); } });
matchMedia('(max-width: 850px)').addEventListener('change',()=>setMenu(false));
document.querySelector('#server-search').addEventListener('submit',event=> { event.preventDefault(); searchQuery=document.querySelector('#global-search').value.trim(); navigate('servers'); });
setMenu(false);
session().catch(error => { if(error.name!=='AbortError') clear('Verbinding mislukt', error.message); });

async function personalSshPanel() {
  const key=await api('/me/ssh-key');
  const card=panel('Mijn SSH-sleutel');root.append(card);
  if(!key.publicKey){card.append(node('p','Er is nog geen persoonlijke SSH-sleutel. Vraag je beheerder om er een aan te maken.'));return;}
  const filename = 'olympra-'+key.username+'-ed25519';
  card.append(node('p','Linux-account: '+key.username),node('p',key.fingerprint,'muted'));
  if (key.servers?.length) {
    card.append(table(['VM','Verbinding na configuratie','Sudo','Toegangsstatus'],key.servers.map(server=>[server.name,'ssh '+key.username+'@'+server.host,server.sudo?'Ja':'Nee',({applied:'Toegepast',queued:'Ingepland',running:'Wordt toegepast',failed:'Mislukt'})[server.state] || 'Onbekend'])));
    const servers = key.servers.filter(server => /^[a-zA-Z0-9.:-]+$/.test(server.host));
    if (servers.length) {
      const help = append(node('details'), node('summary', 'SSH instellen in Windows (PowerShell)'));
      const selected = selectInput(help, 'VM voor het voorbeeld', servers.map((server, index) => [String(index), server.name]), '0');
      const configuration = node('code');
      const command = node('code');
      const hostKey = node('a', 'Geverifieerde hostsleutel downloaden', 'action');
      const steps = append(node('ol'),
        append(node('li', 'Sla de gedownloade privésleutel op als '), node('code', '%USERPROFILE%\\.ssh\\'+filename), '.'),
        append(node('li', 'Open het SSH-configuratiebestand met '), node('code', 'notepad "$env:USERPROFILE\\.ssh\\config"'),
          '. Zet dit blok bovenaan en sla op als config zonder .txt.', append(node('pre'), configuration)),
        append(node('li', 'Wacht tot de toegangsstatus Toegepast is. Voer dan in PowerShell uit: '), command));
      const updateExample = () => {
        const host = servers[Number(selected.value)].host;
        configuration.textContent = `Match originalhost ${host} user ${key.username}\n    IdentityFile ~/.ssh/${filename}\n    IdentitiesOnly yes`;
        command.textContent = `ssh ${key.username}@${host}`;
        hostKey.href = '/api/me/ssh-host-keys/'+encodeURIComponent(servers[Number(selected.value)].id);
      };
      selected.addEventListener('change', updateExample);
      updateExample();
      help.append(steps, hostKey);
      card.append(help);
    }
  }
  const publicKey=node('textarea');publicKey.value=key.publicKey;publicKey.readOnly=true;publicKey.setAttribute('aria-label','Publieke SSH-sleutel');card.append(publicKey);
  if(!key.downloadAvailable){card.append(node('p','De privésleutel is niet meer beschikbaar voor download. Heb je het bestand niet, vraag dan je beheerder om de sleutel te vervangen.'));return;}
  card.append(node('p','Download één keer vóór '+new Date(key.expiresAt).toLocaleString('nl-NL')+'. Een app-herstart wist de nog niet gedownloade sleutel ook. Bewaar het bestand veilig; het heeft geen wachtzin. Een onderbroken download kan niet opnieuw.','muted'));
  const password=field(card,'Bevestig je eigen lokale wachtwoord','','password');
  card.append(button('Private key één keer downloaden',async()=>{
    if(!confirm('De sleutel wordt na deze aanvraag direct verwijderd uit Olympra. Klaar om hem veilig op te slaan?'))return;
    const response=await fetch('/api/me/ssh-key/download',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':me.csrf},body:JSON.stringify({password:password.value})});password.value='';
    if(response.status===401 || response.status===419){location.replace('/login');return;}
    if(!response.ok){const error=await response.json();throw new Error(error.message || 'Download mislukt.');}
    const blob=await response.blob();const url=URL.createObjectURL(blob);const link=node('a');link.href=url;link.download=filename;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    await navigate('account/ssh');notice('Private key uitgegeven. Bewaar hem veilig.');
  },'primary'));
}
async function serverSshPanel(id) {
  const section=panel('SSH & sudo');section.classList.add('server-tab-panel');section.dataset.panel='ssh';section.hidden=true;root.append(section);
  let timer;
  function draw(data){
    section.replaceChildren(node('h2', data.existingVm ? 'Persoonlijke SSH' : 'SSH & sudo'), node('p', data.existingVm
      ? 'Super users en toegewezen Beheerders krijgen via hun persoonlijke sleutel SSH-toegang zonder sudo. Gebruikers kunnen een toegewezen server in Olympra bekijken.'
      : 'Automatisch via rol en servertoewijzing. Super user en toegewezen Beheerder: persoonlijke SSH-toegang met sudo. Gebruiker: alleen bekijken in de hub, geen SSH.', 'muted'));
    if(!data.supported){section.append(node('p','Automatisch SSH-beheer is beschikbaar voor succesvol via Olympra uitgerolde VM’s.'));return;}
    section.append(node('p','Ansible-status: '+(({queued:'Ingepland',running:'Wordt toegepast',applied:'Toegepast',failed:'Mislukt — controleer Ansible'})[data.state] || 'Nog niet toegepast'),'tag'));
    section.append(table(['Gebruiker','Rol','Linux-account','SSH','Sudo','Toelichting'],(data.users || []).map(user=>[user.name,roleLabels[user.role] || user.role,user.username || 'Nog geen account',user.ssh?'Ja':'Nee',user.sudo?'Ja':'Nee',user.reason])));
    if (data.canPrepare) {
      const state = data.prepareState?.state;
      if (state) section.append(node('p', ({queued:'SSH-beheer is ingepland.', running:'SSH-beheer wordt voorbereid.', failed:'SSH-beheer is nog niet ingericht.'})[state] || 'Controleer de laatste voorbereidingstaak.', 'muted'));
      if (data.prepareState?.result?.error) section.append(node('p', data.prepareState.result.error, 'monitoring-warning'));
      section.append(node('p', 'Vereist een werkende QEMU Guest Agent en een geverifieerde hostsleutel. Olympra gebruikt een apart technisch Ansible-account.', 'muted'));
      if (!['queued','running'].includes(state)) section.append(button('SSH-beheer inschakelen', async () => {
        if (!confirm('Persoonlijke SSH-toegang voor deze VM inschakelen? Olympra richt een technisch Ansible-account met sudo in. Persoonlijke accounts krijgen SSH zonder sudo.')) return;
        await api('/servers/'+id+'/management','POST',{action:'prepare',confirm:true});
        await refresh();
      }, 'primary'));
    } else if(!data.ready)section.append(node('p','Initialiseer eerst Ansible via het tabblad Ansible.','muted'));
    else section.append(button('Automatische SSH-rechten opnieuw toepassen',async()=>{await api('/servers/'+id+'/ssh-access','PUT',{});notice('Automatische SSH-rechtencontrole ingepland.');await refresh();},'primary'));
    if(me.actor.role==='admin')section.append(routeLink('users','Rollen en servertoewijzingen beheren →','text-link'));
    section.append(node('p','Gewenste rechten gelden op de VM zodra Ansible is geslaagd. Bij intrekken verdwijnen beheerde keys en sudo en worden accounts geblokkeerd. Bestaande bestanden blijven behouden; eerder verkregen root-processen of zelf aangebrachte toegang kunnen niet volledig worden teruggedraaid.','muted'));
    clearTimeout(timer);timer=setTimeout(()=>refresh().catch(error=>{if(section.isConnected)notice(error.message);}),['queued','running'].includes(data.state)?4000:30000);
  }
  async function refresh(){if(!section.isConnected)return;const data=await api('/servers/'+id+'/ssh-access');if(section.isConnected)draw(data);}
  await refresh();
}
function selectInput(parent,label,options,value) {
  const input=node('select');input.id='olympra-field-'+(++fieldCounter);const caption=node('label',label);caption.htmlFor=input.id;
  for(const [key,text] of options){const option=node('option',text);option.value=key;input.append(option);}input.value=value;parent.append(append(node('div',undefined,'field'),caption,input));return input;
}
function zabbixEditor(parent,profile,central=false) {
  const enabled=field(parent,'Zabbix-agent installeren en beheren','','checkbox');enabled.checked=Boolean(profile?.enabled);
  const server=field(parent,'Zabbix-server/proxy (passieve verbindingen)',profile?.server || '');
  const active=field(parent,'Zabbix-server/proxy voor actieve checks',profile?.activeServer || '');
  const hostname=central?null:field(parent,'Zabbix-hostnaam (leeg = VM-naam)',profile?.hostname || '');
  const identity=field(parent,'Zabbix PSK-identiteit',profile?.pskIdentity || 'olympra');
  const psk=field(parent,profile?.hasPsk?'Nieuwe Zabbix PSK (leeg = behouden)':'Zabbix PSK (optioneel; hexadecimaal)','','password');
  parent.append(node('p','Gebruik bij één PSK-identiteit steeds dezelfde sleutel. Kies bij een andere sleutel ook een andere identiteit.','muted'));
  parent.append(node('p',central?'Nieuwe VM’s gebruiken automatisch hun eigen VM-naam als Zabbix-hostnaam. Voeg de host met dezelfde naam en eventuele PSK ook toe aan jullie Zabbix-server.':'De distributieversie van zabbix-agent wordt geïnstalleerd. Voeg de host met dezelfde hostnaam en eventuele PSK ook toe aan jullie Zabbix-server.','muted'));
  return ()=>({enabled:enabled.checked,server:server.value || null,activeServer:active.value || null,hostname:hostname?.value || null,pskIdentity:identity.value || null,psk:psk.value || null});
}
function softwareEditor(parent,profile,zabbixParent=parent) {
  const packages=field(parent,'Standaardpakketten (kommagescheiden)',(profile.packages || []).join(', '));
  const zabbix=zabbixEditor(zabbixParent,profile.zabbix);
  return ()=>({packages:lines(packages.value),zabbix:zabbix()});
}
async function zabbixSettingsPage(){
  clear('Zabbix','Centrale agentinstellingen voor nieuwe VM’s.','settings/zabbix');
  const data=await api('/zabbix/settings');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const form=panel('Zabbix-server & agentdefaults');root.append(form);const fields=node('div',undefined,'zabbix-fields');form.append(fields);const values=zabbixEditor(fields,data,true);
  form.append(node('p','Met de agent ingeschakeld nemen nieuwe VM’s deze instellingen over wanneer het standaardsoftwareprofiel wordt toegepast (standaard aangevinkt bij uitrol). Bestaande VM-profielen blijven behouden; die pas je aan op Server → Zabbix.','muted'));
  form.append(button('Zabbix-instellingen opslaan',async()=>{await api('/zabbix/settings','POST',values());await zabbixSettingsPage();notice('Centrale Zabbix-instellingen opgeslagen voor nieuwe VM’s.');},'primary'));
  const config=data.registration || {enabled:false,url:'',hasToken:false,groupIds:[],templateIds:[],proxyId:null,verified:false};
  const registration=panel('Automatische hostregistratie');root.append(registration);
  registration.append(node('p','Standaard uit. Deze optie maakt na een geslaagde nieuwe VM-uitrol een Zabbix-host aan, alleen wanneer de agent is ingericht. Uitschakelen verwijdert geen bestaande hosts.','muted'));
  const automatic=field(registration,'Nieuwe VM’s automatisch als Zabbix-host aanmaken','','checkbox');automatic.checked=Boolean(config.enabled);automatic.disabled=!config.verified;
  registration.append(node('p',config.verified?'API-verbinding getest. Kies de hostgroep en template en schakel daarna registratie in.':'1. Sla de API-URL en het token op. 2. Test de opgeslagen verbinding. 3. Kies een hostgroep en template en schakel registratie in.',config.verified?'tag':'muted'));
  const connection=node('div',undefined,'zabbix-fields');registration.append(connection);
  const url=field(connection,'Zabbix API-URL (HTTPS)',config.url || '');url.placeholder='https://zabbix.example.nl/api_jsonrpc.php';
  const token=field(connection,config.hasToken?'Nieuw API-token (leeg = behouden)':'Zabbix API-token','','password');token.autocomplete='off';
  const clearToken=field(registration,'Opgeslagen API-token verwijderen','','checkbox');
  const catalog=config.catalog || {groups:[],templates:[],proxies:[]};
  function choices(rows,selected,label){const options=rows.map(row=>[row.id,row.name]);for(const [index,id] of selected.entries())if(!options.some(option=>option[0]===id))options.push([id,label+' '+(index+1)]);return options;}
  const selection=node('div',undefined,'zabbix-fields');registration.append(selection);
  const groupIds=config.groupIds || [],templateIds=config.templateIds || [];
  const groups=selectInput(selection,'Zabbix-hostgroepen',choices(catalog.groups,groupIds,'Opgeslagen hostgroep'),'');groups.multiple=true;groups.size=3;for(const option of groups.options)option.selected=groupIds.includes(option.value);
  const templates=selectInput(selection,'Zabbix-templates',choices(catalog.templates,templateIds,'Opgeslagen template'),'');templates.multiple=true;templates.size=3;for(const option of templates.options)option.selected=templateIds.includes(option.value);
  const proxyOptions=[['','Zabbix-server (rechtstreeks)'],...choices(catalog.proxies,config.proxyId?[config.proxyId]:[],'Opgeslagen proxy')];
  const proxy=selectInput(selection,'Monitoring via Zabbix-server of proxy',proxyOptions,config.proxyId || '');
  const lockChanges=()=>{automatic.checked=false;automatic.disabled=true;};url.addEventListener('input',lockChanges);token.addEventListener('input',lockChanges);clearToken.addEventListener('change',lockChanges);
  registration.append(node('p','Gebruik een apart API-token met alleen de benodigde leesrechten en host-aanmaakrechten binnen de gekozen hostgroepen. De verbindingstest maakt geen host aan; daadwerkelijke schrijfrechten worden pas bij registratie gecontroleerd.','muted'));
  registration.append(button('Registratie-instellingen opslaan',async()=>{await api('/zabbix/settings','POST',{registration:{enabled:automatic.checked,url:url.value,token:token.value || null,clearToken:clearToken.checked,groupIds:[...groups.selectedOptions].map(option=>option.value),templateIds:[...templates.selectedOptions].map(option=>option.value),proxyId:proxy.value || null}});await zabbixSettingsPage();notice('Zabbix-registratie-instellingen opgeslagen.');},'primary'),button('Opgeslagen Zabbix API-verbinding testen',async()=>{await api('/zabbix/test','POST',{});await zabbixSettingsPage();notice('Zabbix API bereikbaar. Hostgroepen en templates opgehaald; er is geen host aangemaakt.');}));
  const certificates=append(node('details',undefined,'panel'),node('summary','Eigen certificaatautoriteit voor Zabbix'));root.append(certificates);
  certificates.append(node('p',config.hasCa?'Publieke CA ingesteld. Certificaat- en hostnaamcontrole blijven actief.':'Standaard certificaatvertrouwen actief. Upload bij een eigen CA uitsluitend het publieke CA-certificaat.','muted'));
  const certificate=field(certificates,'Publieke Zabbix-CA (PEM of CRT; maximaal 64 KB)','','file');certificate.accept='.pem,.crt';
  certificates.append(button('Zabbix-CA uploaden',async()=>{if(!certificate.files[0])throw new Error('Selecteer eerst het publieke CA-certificaat.');const body=new FormData();body.append('certificate',certificate.files[0]);await api('/zabbix/ca','POST',body);await zabbixSettingsPage();notice('CA opgeslagen. Test de API opnieuw en schakel registratie daarna weer in.');}));
  if(config.hasCa)certificates.append(button('Standaard certificaatvertrouwen gebruiken',async()=>{await api('/zabbix/ca','DELETE');await zabbixSettingsPage();notice('Standaard certificaatvertrouwen hersteld; test de API opnieuw.');}));
  const history=panel('Zabbix-hostregistraties');root.append(history);const states={queued:'In wachtrij',running:'Wordt aangemaakt',registered:'Geregistreerd',failed:'Mislukt',cancelled:'Geannuleerd'};
  history.append(data.registrations?.length?table(['Server','Status','Melding','Actie'],data.registrations.map(row=>[row.name,states[row.state] || row.state,row.error || '—',['failed','cancelled'].includes(row.state)?button('Registratie opnieuw proberen',async()=>{await api('/zabbix/registrations/'+row.id+'/retry','POST',{});await zabbixSettingsPage();notice('Registratie ingepland. Eerst wordt gecontroleerd of de host al bestaat.');}):''])):node('p','Nog geen hostregistraties aangevraagd. Deze optie werkt voor nieuwe succesvolle uitrollen nadat je registratie inschakelt.','muted'));

}
async function serverInfrastructurePanel(id) {
  const section=panel('VM-beheer met OpenTofu');section.classList.add('server-tab-panel');section.dataset.panel='infrastructure';section.hidden=true;root.append(section);
  const data=await api('/servers/'+id+'/infrastructure');
  const retirementAction = data.canRetire ? vmRetirementAction(id, data.retiring) : null;
  if (data.retiring) {
    section.append(node('p', 'Er loopt een verwijderverzoek. Open Verwijdering afronden om de status te controleren.'));
    return retirementAction;
  }
  if(!data.managed){section.append(node('p','Deze VM is niet door OpenTofu aangemaakt. Ansible, SSH en monitoring blijven beschikbaar. Olympra neemt bestaande VM’s niet automatisch over.','muted'));return retirementAction;}
  section.append(node('p','OpenTofu '+data.version+' · '+data.desired.node+' · VMID '+data.desired.vmid,'muted'));
  const fields=node('div',undefined,'zabbix-fields');section.append(fields);
  const cores=field(fields,'vCPU',data.desired.cores,'number');cores.min=1;cores.max=32;
  const memory=field(fields,'RAM in MiB',data.desired.memory,'number');memory.min=1024;memory.max=131072;
  const disk=field(fields,'Systeemschijf in GiB',data.desired.diskGiB,'number');disk.min=data.desired.diskGiB;disk.max=2048;
  const started=field(fields,'VM ingeschakeld','','checkbox');started.checked=data.desired.started;
  section.append(node('p','Maak eerst een plan en controleer de wijzigingen. CPU/RAM kunnen een latere herstart vereisen; er volgt geen automatische herstart. Uitschakelen maakt de VM en haar applicaties onbereikbaar. Schijven worden alleen vergroot; partitie en bestandssysteem kunnen daarna nog uitbreiding nodig hebben.','muted'));
  const history=node('div',undefined,'infrastructure-history');
  const labels={planning:'Plan maken',ready:'Plan klaar',queued:'Toepassen ingepland',applying:'Bezig met toepassen',succeeded:'Toegepast',failed:'Mislukt',interrupted:'Onderbroken',superseded:'Vervangen'};
  const names={cores:'vCPU',memory:'RAM (MiB)',diskGiB:'Schijf (GiB)',started:'Ingeschakeld'};
  const value=v=>v===true?'Ja':v===false?'Nee':v==null?'—':String(v);
  let timer;
  function render(current){
    const busy=current.runs.some(run=>['planning','queued','applying'].includes(run.state));planButton.disabled=busy;
    history.replaceChildren(node('h3','Plannen & wijzigingen'));
    for(const [index,run] of current.runs.entries()){
      const title=labels[run.state] || run.state;const time=new Date(run.created).toLocaleString('nl-NL');
      const card=index===0?panel(title):append(node('details',undefined,'panel'),node('summary',time+' · '+title));
      if(index===0)card.append(node('small',time,'muted'));
      if(run.summary){card.append(run.summary.changes.length?table(['Onderdeel','Van','Naar'],run.summary.changes.map(change=>[names[change.field] || change.field,value(change.before),value(change.after)])):node('p','Geen wijzigingen nodig.','muted'));}
      if(run.error)card.append(node('p',run.error,'muted'));
      if(run.state==='ready'){
        const expired=new Date(run.expires)<=new Date();
        card.append(node('p',expired?'Dit plan is verlopen. Maak een nieuw plan.':'Dit plan is 15 minuten geldig.','muted'));
        if(!expired){const apply=button('Dit plan toepassen',async()=>{if(!confirm('De getoonde VM-wijzigingen toepassen? Een uitschakeling onderbreekt alle diensten op deze VM.'))return;await api('/servers/'+id+'/infrastructure/'+run.id+'/apply','POST',{confirm:true});notice('OpenTofu-wijzigingen ingepland.');await refresh();},'primary');card.append(apply);}
      }
      history.append(card);
    }
    if(!current.runs.length)history.append(node('p','Nog geen wijzigingen aangevraagd.','muted'));
    clearTimeout(timer);if(busy)timer=setTimeout(()=>refresh().catch(error=>{if(section.isConnected)notice(error.message);}),4000);
  }
  async function refresh(){if(!section.isConnected)return;const current=await api('/servers/'+id+'/infrastructure');if(section.isConnected)render(current);}
  const planButton=button('Wijzigingen plannen',async()=>{await api('/servers/'+id+'/infrastructure/plan','POST',{cores:Number(cores.value),memory:Number(memory.value),diskGiB:Number(disk.value),started:started.checked});notice('OpenTofu maakt een wijzigingsplan; er wordt nog niets toegepast.');await refresh();},'primary');
  section.append(planButton,button('Status vernieuwen',refresh),history);render(data);
  return retirementAction;
}

function vmRetirementAction(id, retiring) {
  const titleText = retiring ? 'Verwijdering afronden' : 'VM verwijderen';
  const opener = button(titleText, async () => {
    const dialog = node('dialog', undefined, 'kuma-dialog group-dialog vm-retirement-dialog');
    const title = node('h2', titleText);
    title.id = 'vm-retirement-title';
    dialog.setAttribute('aria-labelledby', title.id);
    const close = button('Sluiten', () => dialog.close());
    close.autofocus = true;
    dialog.addEventListener('cancel', event => { if (close.disabled) event.preventDefault(); });
    const preview = node('div');
    const status = node('p', 'VM en koppelingen controleren…', 'muted');
    status.setAttribute('role', 'status');
    dialog.append(append(node('div', undefined, 'section-heading'), title, close), status, preview);
    dialog.addEventListener('close', () => { dialog.remove(); if (opener.isConnected) opener.focus(); });
    root.append(dialog);
    dialog.showModal();
    const path = '/servers/'+id+'/retirement';
    let target;
    try {
      target = await api(path);
    } catch (error) {
      status.textContent = error.message;
      return;
    }
    if (!dialog.open) return;
    status.textContent = '';
    const missing = target.state === 'missing';
    preview.replaceChildren(node('p', target.name+' · '+target.node+' · VMID '+target.vmid));
    preview.append(node('p', missing ? 'Deze VM is niet zichtbaar in Proxmox. Controleer in Proxmox of het VMID daadwerkelijk verwijderd is.'
      : target.canDeleteGuest ? (target.state === 'stopped' ? 'De VM staat uit. Olympra zet zo nodig de verwijderbeveiliging uit. Proxmox verwijdert de VM en de bijbehorende schijven.' : 'Olympra schakelt de VM netjes uit voordat Proxmox de VM en de bijbehorende schijven verwijdert.')
        : 'Deze oudere VM heeft geen vastgelegde OpenTofu-identiteit. Verwijder haar eerst in Proxmox en controleer daarna opnieuw.'));
    if (target.coolify) preview.append(node('p', 'Olympra ontkoppelt de eigen Coolify-registratie als daar geen resources meer op staan.'));
    const registrations = [target.kuma && 'Kuma-monitor', target.zabbix && 'Zabbix-registratie',
      target.database && 'pgAdmin- en databasetoegang in Olympra'].filter(Boolean);
    if (registrations.length) preview.append(node('p', 'Olympra ruimt na de verwijdering op: '+registrations.join(', ')+'.'));
    for (const blocker of target.blockers) preview.append(node('p', blocker, 'monitoring-warning'));
    if (target.uncertain && !missing) preview.append(node('p', 'Controleer eerst het eerdere verwijderverzoek in Proxmox.', 'monitoring-warning'));
    if (target.blockers.length) return;
    if (!missing && !target.pending && !target.uncertain && (!target.canDeleteGuest || !['running', 'stopped'].includes(target.state))) return;
    if ((target.pending || target.uncertain) && !missing) {
      preview.append(button('VM-beheer hervatten', async () => {
        if (!confirm('Heb je in Proxmox bevestigd dat de VM behouden is en er geen verwijdertaak meer loopt?')) return;
        await api(path, 'POST', {mode: 'cancel', confirmation: String(target.vmid)});
        await serverPage(id, 'infrastructure');
        notice('VM-beheer is hervat.');
      }));
    }
    if (target.uncertain && !missing) return;
    const label = target.pending ? 'Verwijdering controleren en afronden' : missing ? 'Registratie opruimen' : 'VM en schijven verwijderen';
    const confirmation = field(preview, 'Typ DELETE om te bevestigen', '');
    confirmation.autocomplete = 'off';
    const remove = node('button', label, 'vm-delete-button');
    remove.type = 'button';
    remove.disabled = true;
    confirmation.addEventListener('input', () => { remove.disabled = confirmation.value !== 'DELETE'; });
    remove.addEventListener('click', async () => {
      if (confirmation.value !== 'DELETE') return;
      close.disabled = confirmation.disabled = remove.disabled = true;
      status.textContent = 'Verwijderverzoek verwerken…';
      let result;
      try {
        const payload = {mode: missing ? 'cleanup' : 'delete', confirmation: String(target.vmid)};
        result = await api(path, 'POST', payload);
        for (let attempt = 0; result.state === 'pending' && attempt < 10; attempt++) {
          status.textContent = result.phase === 'shutdown'
            ? 'Proxmox schakelt de VM netjes uit…'
            : 'Proxmox verwijdert de VM…';
          await new Promise(resolve => setTimeout(resolve, 8000));
          if (!dialog.open) return;
          result = await api(path, 'POST', payload);
        }
      } catch (error) {
        status.textContent = error.message;
        close.disabled = confirmation.disabled = remove.disabled = false;
        return;
      }
      dialog.close();
      if (result.state === 'pending') {
        await serverPage(id, 'infrastructure');
        notice(result.phase === 'shutdown'
          ? 'Proxmox schakelt de VM netjes uit. Open Verwijdering afronden om verder te gaan.'
          : 'Proxmox verwerkt de verwijdering. Open Verwijdering afronden om de taak te controleren.');
      } else {
        await navigate('servers');
        notice('VM-registratie opgeruimd.');
      }
    });
    preview.append(remove);
  }, 'vm-delete-button');
  opener.setAttribute('aria-haspopup', 'dialog');
  return opener;
}

async function ansibleSettingsPage() {
  clear('Ansible','Beheer de GitLab-playbooks en standaardpakketten voor nieuwe VM’s.','settings/ansible');
  const data=await api('/ansible/settings');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const columns=node('div',undefined,'ansible-settings-grid');root.append(columns);
  const form=panel('Playbooks uit GitLab');form.classList.add('settings-form');columns.append(form);
  const source=selectInput(form,'Playbookbron',[['gitlab','Eigen GitLab-project'],['bundled','Meegeleverde playbooks (testmodus)']],data.source);
  const project=field(form,'GitLab-project-ID',data.projectId || '','number');
  const ref=field(form,'GitLab-branch of tag',data.ref || 'main');
  const token=field(form,data.hasToken?'Nieuw GitLab-leestoken (leeg = behouden)':'GitLab-projecttoken (read_api en read_repository)','','password');
  const access=field(form,'Playbook voor SSH en sudo',data.accessPlaybook);
  const software=field(form,'Playbook voor standaardsoftware',data.softwarePlaybook);
  const update=field(form,'Playbook voor VM-updates',data.updatePlaybook);
  form.append(node('p','Gebruik de ingestelde GitLab-server en een vertrouwd project. Via de publicatieknop hieronder kun je de meegeleverde playbooks in de root van dat project plaatsen. Elke beheertaak legt de exacte commit vast. Wie deze playbooks mag aanpassen, kan beheeracties op de VM’s uitvoeren.','muted'));
  const defaults=panel('Standaardpakketten');defaults.classList.add('settings-form');columns.append(defaults);const packages=field(defaults,'Standaardpakketten (kommagescheiden)',data.defaults.packages.join(', '));const values=()=>({packages:lines(packages.value)});defaults.append(routeLink('settings/zabbix','Zabbix-server en agentdefaults beheren →','text-link'));
  const actions=panel('Instellingen toepassen');root.append(actions);
  actions.append(button('Ansible-instellingen opslaan',async()=>{await api('/ansible/settings','POST',{source:source.value,projectId:project.value?Number(project.value):null,ref:ref.value,token:token.value || null,accessPlaybook:access.value,softwarePlaybook:software.value,updatePlaybook:update.value,defaults:values()});await ansibleSettingsPage();notice('Ansible-instellingen opgeslagen.');},'primary'),button('Opgeslagen GitLab-branch testen',async()=>{const result=await api('/ansible/test','POST',{});notice('Bron bereikbaar: '+result.source.source+' · commit '+result.source.commit);}));
  ansiblePublicationPanel(data);
}
function ansiblePublicationPanel(settings) {
  const card=panel('Meegeleverde playbooks naar GitLab');card.classList.add('settings-form');root.append(card);
  card.append(node('p','Sla hierboven eerst Eigen GitLab-project, project-ID, branch en de standaard playbookpaden op. Gebruik een leeg project of een bestaande branch. Publiceren voegt alleen ontbrekende bestanden toe; afwijkende bestanden worden nooit overschreven.','muted'));
  if(settings.source!=='gitlab' || !settings.projectId){card.append(node('p','Stel eerst de GitLab-playbookbron in en sla deze op.','muted'));return;}
  card.append(node('p','Opgeslagen doel: project '+settings.projectId+' · branch '+settings.ref));
  const writeToken=field(card,'Tijdelijk GitLab-token (api-scope en schrijfrechten op deze branch)','','password');writeToken.autocomplete='off';
  card.append(node('p','Dit schrijftoken wordt niet opgeslagen. Het bestaande Ansible-leestoken blijft behouden. De publicatiecommit bevat [skip ci]; er worden hiermee geen VM-beheertaken gestart.','muted'));
  const result=node('div');
  writeToken.addEventListener('input',()=>result.replaceChildren());
  card.append(button('Meegeleverde playbooks controleren',async()=>{
    result.replaceChildren();const credential=writeToken.value;const preview=await api('/ansible/publish/preview','POST',{writeToken:credential});
    if(!card.isConnected || credential!==writeToken.value)return;
    const labels={new:'Toevoegen',same:'Al aanwezig',conflict:'Afwijkend · geblokkeerd'};
    result.append(node('h3',preview.project+' · '+preview.branch),node('p',preview.empty?'Leeg project: de eerste branch wordt aangemaakt.':'Bestaande branch: alleen nieuwe bestanden worden toegevoegd.','muted'),table(['Bestand','Actie'],preview.files.map(file=>[file.path,labels[file.state] || 'Onbekend'])));
    if(!preview.canPublish){result.append(node('p','Er bestaan afwijkende bestanden. Gebruik een leeg project of los de verschillen eerst in GitLab op. Er is niets gepubliceerd.','monitoring-warning'));return;}
    const count=preview.files.filter(file=>file.state==='new').length;
    if(!count){result.append(node('p','Alle meegeleverde bestanden zijn al aanwezig. Publiceren is niet nodig.','tag'));writeToken.value='';return;}
    result.append(button('Playbooks naar GitLab publiceren',async()=>{
      if(!confirm(count+' bestanden toevoegen aan '+preview.project+' op branch '+preview.branch+'? Bestaande bestanden blijven behouden.'))return;
      try {
        const published=await api('/ansible/publish','POST',{writeToken:writeToken.value,digest:preview.digest,confirm:true});
        result.replaceChildren(node('p',published.created+' bestanden gepubliceerd · commit '+published.commit,'tag'));
        notice('Playbooks gepubliceerd. De volgende Ansible-taak gebruikt de ingestelde GitLab-bron.');
      } finally {writeToken.value='';result.querySelectorAll('button').forEach(element=>element.remove());}
    },'primary'));
  }),result);
}
async function serverManagementPanel(id) {
  const data=await api('/servers/'+id+'/management');const section=panel('Ansible');section.classList.add('server-tab-panel');section.dataset.panel='management';section.hidden=true;root.append(section);
  if(!data.supported){section.append(node('p','Deze server is niet succesvol via Olympra uitgerold. Er wordt geen automatische beheerverbinding overgenomen.'));const unavailable=panel('Zabbix-agent');unavailable.classList.add('server-tab-panel');unavailable.dataset.panel='zabbix';unavailable.hidden=true;unavailable.append(node('p','Koppel deze VM eerst als beheerde server voordat je de Zabbix-agent kunt beheren.'));root.append(unavailable);return;}
  section.append(node('p',data.ready?'Ansible-beheerverbinding ingericht':'Ansible-beheerverbinding nog niet ingericht',data.ready?'tag':'tag neutral'));
  if(!data.ready)section.append(button('Ansible op deze VM initialiseren',async()=>{if(!confirm('Een apart technisch SSH-account met sudo op deze VM inrichten via de Guest Agent?'))return;await api('/servers/'+id+'/management','POST',{action:'prepare'});await serverPage(id,'management');notice('Ansible-initialisatie ingepland.');},'primary'));
  const zabbix=panel('Zabbix-agent');zabbix.classList.add('server-tab-panel');zabbix.dataset.panel='zabbix';zabbix.hidden=true;root.append(zabbix);
  zabbix.append(node('p','Agentconfiguratie voor deze VM. Installatie en wijzigingen worden via Ansible uitgevoerd.','muted'));
  const registration=data.zabbixRegistration;zabbix.append(node('p','Hostregistratie: '+(({queued:'In wachtrij',running:'Wordt aangemaakt',registered:'Geregistreerd in Zabbix',failed:'Mislukt',cancelled:'Geannuleerd'})[registration?.state] || 'Niet aangevraagd'),registration?.state==='failed'?'monitoring-warning':'muted'));if(registration?.error)zabbix.append(node('p',registration.error,'muted'));if(me.actor.role==='admin')zabbix.append(routeLink('settings/zabbix','Centrale Zabbix-instellingen en registraties →','text-link'));
  const zabbixFields=node('div',undefined,'zabbix-fields');zabbix.append(zabbixFields);
  const software=panel('Standaardpakketten');const values=softwareEditor(software,data.profile,zabbixFields);section.append(software);
  const apply=button('Softwareprofiel via Ansible toepassen',async()=>{await api('/servers/'+id+'/management','POST',{action:'software',component:'packages',packages:values().packages});await serverPage(id,'management');notice('Softwareprofiel ingepland.');},'primary');apply.disabled=!data.ready;software.append(apply);
  const applyZabbix=button('Zabbix via Ansible toepassen',async()=>{await api('/servers/'+id+'/management','POST',{action:'software',component:'zabbix',zabbix:values().zabbix});await serverPage(id,'zabbix');notice('Zabbix-configuratie ingepland via Ansible.');},'primary');applyZabbix.disabled=!data.ready;zabbix.append(applyZabbix);if(!data.ready)zabbix.append(node('p','Initialiseer eerst de beheerverbinding op het tabblad Ansible.','muted'));
  const updates=panel('VM bijwerken');section.append(updates);const reboot=field(updates,'Herstart toestaan wanneer updates dit vereisen','','checkbox');
  updates.append(node('p','Het updateplaybook krijgt jouw herstartkeuze mee. De meegeleverde versie herstart alleen als je dat toestaat. Pakketupdates kunnen services herstarten.','muted'));
  const start=button('VM-updates via Ansible uitvoeren',async()=>{if(!confirm(reboot.checked?'Pakketupdates uitvoeren en de VM zo nodig herstarten?':'Pakketupdates uitvoeren zonder automatische VM-herstart?'))return;await api('/servers/'+id+'/management','POST',{action:'update',reboot:reboot.checked});await serverPage(id,'management');notice('VM-updates ingepland.');},'primary');start.disabled=!data.ready;updates.append(start);
  section.append(button('Taakstatus vernieuwen',()=>serverPage(id,'management')));
  section.append(table(['Tijd','Actie','Status','Bron / commit','Resultaat'],data.runs.map(run=>[new Date(run.created).toLocaleString('nl-NL'),run.action==='software' && run.component?({packages:'Standaardpakketten',zabbix:'Zabbix-agent'})[run.component]:({prepare:'Initialiseren',access:'SSH & sudo',software:'Softwareprofiel',update:'VM-updates'})[run.action] || run.action,statusTag(run.state),run.source+' · '+run.commit,run.result?.error || (run.state==='succeeded'?`${run.result?.changed || 0} wijzigingen${run.result?.rebootRequired?' · herstart nodig':''}`:'—')])));
}
async function monitoringPage() {
  clear('Uptime Kuma','Beschikbaarheid van de hub en beheerde VM’s.','settings/monitoring');
  const [data,servers,groups]=await Promise.all([api('/monitoring/settings'),api('/servers'),api('/groups')]);
  const link=node('a','Uptime Kuma openen →','button');link.href=me.kumaUrl || ('https://'+location.hostname+':8445/');link.target='_blank';link.rel='noopener';const pageHeading=root.querySelector('.page-heading');pageHeading.classList.add('monitoring-heading');pageHeading.append(link);
  if(me.restrictedManagement)root.append(node('p','Kuma-beheer is alleen lokaal bereikbaar. Start op je werkplek: ssh -N -L 3301:127.0.0.1:3301 <beheerder>@<hub>. Open daarna Uptime Kuma via de knop. De dashboardkoppeling werkt intern zonder tunnel.','muted'));
  const columns=node('div',undefined,'ansible-settings-grid monitoring-setup-grid');root.append(columns);
  const config=panel('Dashboard & automatische registratie');columns.append(config);
  const enabled=field(config,'Kuma op het dashboard tonen','','checkbox');enabled.checked=data.enabled;
  const automatic=field(config,'Hub, VM\'s en bevestigde applicatieroutes automatisch monitoren','','checkbox');automatic.checked=data.autoRegister;
  config.append(node('p','Kuma draait op deze hub. De achtergrondcollector leest iedere minuut echte heartbeats en bewaart 24 uur historie. Alleen toegewezen monitors zijn zichtbaar voor gebruikers.','muted'));
  config.append(button('Monitoringinstellingen opslaan',async()=>{await api('/monitoring/settings','POST',{enabled:enabled.checked,autoRegister:automatic.checked});await monitoringPage();notice('Monitoringinstellingen opgeslagen.');},'primary'));
  const connectionDetails=append(node('details',undefined,'monitoring-connection panel'),node('summary',data.connected?'Kuma gekoppeld · verbinding beheren':'Kuma koppelen'));connectionDetails.open=!data.connected;columns.append(connectionDetails);const connect=node('div',undefined,'monitoring-connect-fields');connectionDetails.append(connect);
  connect.append(node('p',data.connected?'De verbinding is ingesteld. Vul deze gegevens alleen in wanneer je opnieuw wilt koppelen. Het opgeslagen token blijft behouden zolang je dit formulier niet verstuurt.':'Maak via Uptime Kuma openen je beheeraccount aan en koppel het hier. Olympra bewaart alleen het verkregen token versleuteld; geen wachtwoord of 2FA-code.','muted'));
  const username=field(connect,'Kuma-gebruikersnaam','');const password=field(connect,'Kuma-wachtwoord','','password');const token=field(connect,'Eenmalige Kuma-2FA-code (indien actief)','');
  connect.append(button(data.connected?'Kuma opnieuw koppelen':'Kuma koppelen',async()=>{try{await api('/monitoring/connect','POST',{username:username.value,password:password.value,token:token.value || null});await monitoringPage();notice('Kuma gekoppeld en eerste metingen opgehaald.');}finally{password.value='';token.value='';}},'primary'));
  const status=panel(data.connected?'Kuma gekoppeld':'Kuma nog niet gekoppeld');status.dataset.connected=String(data.connected);status.classList.add('monitoring-status');root.insertBefore(status,columns);status.append(node('p',data.dashboard.healthy?'Kuma is succesvol uitgelezen.':data.dashboard.error || 'Nog geen recente metingen. Koppel Kuma en controleer de scheduler.','muted'),button('Metingen nu ophalen',async()=>{await api('/monitoring/collect','POST',{});await monitoringPage();notice('Monitoring ververst.');}));
  const connectionSummary=node('div',undefined,'monitoring-connection-state');connectionSummary.append(node('span',data.connected?'Gekoppeld':'Niet gekoppeld',data.connected?'tag':'tag neutral'),node('span',!data.enabled?'Dashboard uitgeschakeld':data.dashboard.healthy?'Uitlezing geslaagd':'Uitlezing niet actueel',data.enabled&&data.dashboard.healthy?'tag':'tag neutral'),node('small',data.dashboard.observedAt?'Laatste controle: '+new Date(data.dashboard.observedAt).toLocaleString('nl-NL'):'Nog geen controle uitgevoerd.','muted'));status.append(connectionSummary);
  const permissions=panel('Monitors & toegangsrechten');permissions.classList.add('monitoring-permissions');root.append(permissions);
  permissions.append(node('p','Beheerders zien alle monitors. Andere gebruikers zien alleen monitors van hun toegankelijke servers of de hieronder gekozen groepen. Ongedeelde monitors blijven alleen voor beheerders zichtbaar.','muted'));
  for(const monitor of data.monitors){const assigned=servers.find(server=>server.id===monitor.serverId);if(monitor.applicationId){permissions.append(append(node('div',undefined,'monitor-editor managed-monitor'),routeLink('stack/'+monitor.applicationId,monitor.name,'text-link'),node('span','Automatisch · stacktoegang','tag')));continue;}const editor=append(node('details',undefined,'monitor-editor'),append(node('summary'),node('strong',monitor.name),node('span',assigned?.name || 'Geen server gekoppeld','muted'),node('span','Bewerken','text-link')));permissions.append(editor);const row=node('div',undefined,'monitor-assignment');editor.append(row);
    const server=selectInput(row,'Server voor '+monitor.name,[['','Geen server'],...servers.map(server=>[server.id,server.name])],monitor.serverId || '');
    const choices=groups.map(group=>{const input=field(row,groupLabel(group.name)+' · '+monitor.name,'','checkbox');input.checked=Boolean(monitor.groups?.includes(group.name));return[group.name,input];});
    row.append(button('Toewijzing opslaan',async()=>{await api('/monitoring/monitors/'+monitor.id,'PUT',{serverId:server.value || null,groups:choices.filter(item=>item[1].checked).map(item=>item[0])});notice('Monitorrechten opgeslagen.');}));
  }
  if(!data.monitors.length)permissions.append(node('p','Nog geen monitors uit Kuma ontvangen.'));
  const registration=panel('VM-monitorregistratie');registration.classList.add('monitoring-registration');root.append(registration);
  const states={queued:'Ingepland',running:'Bezig',registered:'Geregistreerd',failed:'Mislukt',needs_connection:'Kuma koppelen',not_configured:'Niet ingesteld'};
  registration.append(table(['Server','Registratie','Actie'],servers.filter(server=>server.isHub || !data.vmServerIds || data.vmServerIds.includes(server.id)).map(server=>[button(server.name,()=>serverPage(server.id)),states[server.kumaRegistration] || 'Nog niet geregistreerd',button(server.isHub ? 'Hubmonitor registreren / opnieuw proberen' : 'VM-monitor registreren / opnieuw proberen',async()=>{await api('/monitoring/servers/'+server.id+'/register','POST',{});await monitoringPage();notice('Registratie ingepland; de scheduler verwerkt dit automatisch.');})])));
}
const monitorCategories=[['vm',"VM's en hub"],['stack','Applicatiestacks'],['other','Overige diensten']];
function kumaCategory(monitor){return monitor.applicationId?'stack':monitor.serverId?'vm':'other';}
const kumaStateLabels={up:'Online',down:'Offline',pending:'Controle loopt',maintenance:'Onderhoud',paused:'Gepauzeerd',unknown:'Onbekend'};
async function loadKumaDashboard(container) {
  try {
    const data = await api('/monitoring');if(!container.isConnected)return;
    if(container.dataset.serverId){data.monitors=data.monitors.filter(m=>m.serverId===container.dataset.serverId);data.counts={};for(const monitor of data.monitors)data.counts[monitor.state]=(data.counts[monitor.state] || 0)+1;}
    container.replaceChildren(append(node('div',undefined,'section-heading'),node('h2','Beschikbaarheid'),
      activePage === 'dashboard' ? routeLink('status', 'Alle monitors', 'text-link') : null));
    if(!data.configured){container._kumaDialog?.close();container.append(node('p','Monitoring is nog niet gekoppeld. Er worden geen voorbeeldstatussen getoond.','muted'));if(me.actor.role==='admin')container.append(routeLink('settings/monitoring','Uptime Kuma instellen →','button'));return;}
    if(activePage==='dashboard'){
      const summaries=node('div',undefined,'dashboard-monitor-summary');
      for(const [category,label] of monitorCategories){
        const group=data.monitors.filter(m=>kumaCategory(m)===category);
        if(category==='other'&&!group.length)continue;
        const up=group.filter(m=>m.state==='up').length;
        const description=group.length?([['down','offline'],['pending','controle loopt'],['unknown','onbekend'],['maintenance','onderhoud'],['paused','gepauzeerd']].map(([state,label])=>{const count=group.filter(m=>m.state===state).length;return count?count+' '+label:'';}).filter(Boolean).join(' · ')||'Alle monitors online'):'Geen monitor gekoppeld';
        summaries.append(append(node('div',undefined,'dashboard-monitor-card'),node('span',label,'muted'),node('strong',up+' / '+group.length),node('small',description,'muted')));
      }
      container.append(summaries);
    }
    const counts=node('div',undefined,'monitoring-counts');
    for(const [state,label] of [['up','Online'],['down','Offline'],['maintenance','Onderhoud'],['unknown','Onbekend']])counts.append(append(node('div',undefined,'monitoring-count '+state),node('strong',data.counts[state] || 0),node('span',label)));
    container.append(counts,node('p',(data.healthy?'Kuma bijgewerkt: ':'Geen actuele uitlezing · laatste poging: ')+(data.observedAt?new Date(data.observedAt).toLocaleString('nl-NL'):'nog niet')+'. Verversing iedere minuut.','muted'));
    if(!data.healthy)container.append(node('p',data.error || 'Metingen zijn nog niet beschikbaar of verouderd. De laatste bekende status wordt niet als online gepresenteerd.','monitoring-warning'));
    if(!data.monitors.length){container._kumaDialog?.close();container.append(node('p',container.dataset.serverId?'Er zijn nog geen monitors aan deze server gekoppeld.':'Er zijn nog geen monitors aan jou toegewezen.'));if(me.actor.role==='admin')container.append(routeLink('settings/monitoring','Monitors koppelen →','text-link'));return;}
    const monitors=[...data.monitors].sort((a,b)=>({down:0,unknown:1,pending:2,maintenance:3,paused:4,up:5}[a.state]-{down:0,unknown:1,pending:2,maintenance:3,paused:4,up:5}[b.state]) || a.name.localeCompare(b.name));
    if(container._kumaDialog?.open){const current=monitors.find(monitor=>monitor.id===container._kumaDialog.monitorId);if(current)container._kumaDialog.update(current,data.generatedAt);else container._kumaDialog.close();}
    if (container.dataset.serverId && monitors.length === 1) {
      const monitor = monitors[0];
      const chart = node('div', undefined, 'kuma-chart-panel server-dashboard-chart');
      const details = button('Meetgeschiedenis bekijken', () => openKumaDialog(container, monitor, data.generatedAt, details), 'text-link');
      details.setAttribute('aria-haspopup', 'dialog');
      container.append(node('p', 'Responstijd · laatste uur', 'muted'), chart, details);
      renderKumaChart(chart, monitor, 1, data.generatedAt);
      return;
    }
    const list=node('div',undefined,'kuma-monitor-list');list.setAttribute('role','list');list.setAttribute('aria-label','Servers en diensten');container.append(list);
    const listHeading=append(node('div',undefined,'kuma-list-heading'),node('span','Server / dienst'),node('span','Status'),node('span','Responstijd'),node('span','Uptime · 24 uur'));if(!container.dataset.serverId && activePage !== 'dashboard')listHeading.append(node('span',''));list.append(listHeading);
    const groups = activePage==='dashboard' ? monitorCategories.map(([category,label])=>({label,rows:monitors.filter(m=>kumaCategory(m)===category).slice(0,4)})).filter(group=>group.rows.length) : [{label:null,rows:monitors}];
    for(const group of groups){
      if(group.label)list.append(node('div',group.label,'dashboard-monitor-group-title'));
      for(const monitor of group.rows){const row=node('div',undefined,'kuma-monitor-row');row.setAttribute('role','listitem');
      const open=button(monitor.name,()=>openKumaDialog(container,monitor,data.generatedAt,open));open.setAttribute('aria-haspopup','dialog');open.title='Grafiek bekijken';
      const monitorType = ({port: 'TCP-bereikbaarheid', http: 'HTTP-controle'})[monitor.type] || monitor.type;
      const checkedAt = monitor.checkedAt ? 'Laatste meting '+new Date(monitor.checkedAt).toLocaleTimeString('nl-NL') : '';
      const identity = append(node('div'), open, node('small', [monitorType, checkedAt].filter(Boolean).join(' · '), 'muted kuma-monitor-meta'));
      row.append(identity,node('span',kumaStateLabels[monitor.state],'monitor-state '+monitor.state),node('span',monitor.ping===null?'—':monitor.ping.toLocaleString('nl-NL')+' ms'),node('span',monitor.uptime24h===null?'—':(monitor.uptime24h*100).toFixed(2)+'%'));
      if (!container.dataset.serverId && activePage !== 'dashboard') {
        const action = node('span', undefined, 'kuma-monitor-action');
        if (monitor.applicationId) action.append(routeLink('stack/'+monitor.applicationId,'Stack openen','button')); else if (monitor.serverId) action.append(button('Server openen →', () => serverPage(monitor.serverId)));
        row.append(action);
      }
      row.addEventListener('click',event=>{if(!event.target.closest('button,a'))open.click();});list.append(row);
      }
    }
    container.append(node('p','Responstijden zijn gemiddelden per vijf minuten. Statusvakken tonen de ongunstigste gemeten status in dat tijdvak. Zonder meetpunten wordt geen historie verzonnen.','muted'));
  } catch(error){if(error.name!=='AbortError' && container.isConnected){container._kumaDialog?.close();container.replaceChildren(node('h2','Beschikbaarheid'),node('p','Monitoring kon niet worden geladen.','muted'),button('Opnieuw proberen',()=>loadKumaDashboard(container)));}}
  finally{if(container.isConnected){clearTimeout(monitoringTimer);if(['dashboard','status'].includes(activePage) || container.dataset.serverId)monitoringTimer=setTimeout(()=>loadKumaDashboard(container),30000);}}
}
function openKumaDialog(container,monitor,generatedAt,opener) {
  if(container._kumaDialog?.open)container._kumaDialog.close();
  const dialog=node('dialog',undefined,'kuma-dialog');dialog.monitorId=monitor.id;dialog.setAttribute('aria-labelledby','kuma-dialog-title');
  const heading=append(node('div',undefined,'section-heading'),node('h2','Beschikbaarheid'));heading.querySelector('h2').id='kuma-dialog-title';
  const close=button('Sluiten',()=>dialog.close());close.autofocus=true;heading.append(close);dialog.append(heading);
  const period=selectInput(dialog,'Grafiekperiode',[['1','Laatste uur'],['6','Laatste 6 uur'],['24','Laatste 24 uur']],container.dataset.period || '1');
  const chart=panel('Responstijd & beschikbaarheid');chart.classList.add('kuma-chart-panel');dialog.append(chart);
  dialog.append(node('p','Gemiddelde responstijd per vijf minuten. De statusbalk toont de ongunstigste gemeten status. Ontbrekende historie wordt niet aangevuld.','muted'));
  let current=monitor,currentTime=generatedAt;dialog.update=(value,time)=>{current=value;currentTime=time;renderKumaChart(chart,current,Number(period.value),currentTime);};
  period.addEventListener('change',()=>{container.dataset.period=period.value;dialog.update(current,currentTime);});dialog.update(current,currentTime);
  dialog.addEventListener('click',event=>{if(event.target===dialog){const rect=dialog.getBoundingClientRect();if(event.clientX<rect.left || event.clientX>rect.right || event.clientY<rect.top || event.clientY>rect.bottom)dialog.close();}});
  dialog.addEventListener('close',()=>{if(container._kumaDialog===dialog)container._kumaDialog=null;dialog.remove();if(opener.isConnected)opener.focus();});
  container._kumaDialog=dialog;root.append(dialog);dialog.showModal();
}
function renderKumaChart(container,monitor,hours,generatedAt) {
  container.replaceChildren(append(node('div',undefined,'section-heading'),node('h3',monitor.name),node('span',kumaStateLabels[monitor.state],'monitor-state '+monitor.state)));
  if (container.closest('.status-history')) {
    const heading = container.firstElementChild;
    heading.querySelector('h3').textContent = 'Meetgeschiedenis';
  }
  const details=node('div',undefined,'kuma-chart-details');details.append(node('strong',monitor.ping===null?'Geen actuele responstijd':monitor.ping.toLocaleString('nl-NL')+' ms'),node('span',monitor.uptime24h===null?'24u-uptime niet beschikbaar':(monitor.uptime24h*100).toFixed(2)+'% uptime · 24 uur'),node('span',monitor.checkedAt?'Laatste check '+new Date(monitor.checkedAt).toLocaleString('nl-NL'):'Nog geen heartbeat'));container.append(details);
  const end=Date.parse(generatedAt || new Date().toISOString());const start=end-hours*3600000;const points=monitor.history.filter(point=>Date.parse(point.at)>=start && Date.parse(point.at)<=end);
  if(!points.length){container.append(node('p','Nog geen metingen in deze periode.'));return;}
  const ns='http://www.w3.org/2000/svg';function svgNode(name,attributes={}){const element=document.createElementNS(ns,name);for(const [key,value] of Object.entries(attributes))element.setAttribute(key,String(value));return element;}
  const plotWidth = container.closest('.status-history') ? Math.max(340,Math.round(container.clientWidth)-28) : 900;
  const span = plotWidth - 75;
  const svg=svgNode('svg',{viewBox:'0 0 '+plotWidth+' 230',role:'img','aria-label':'Responstijd en beschikbaarheid van '+monitor.name});svg.classList.add('kuma-chart');const title=svgNode('title');title.textContent=monitor.name+' · '+hours+' uur';svg.append(title);
  const valid=points.filter(point=>point.status===1 && Number.isFinite(point.ping));
  const peak=Math.max(0,...valid.map(point=>point.ping));
  const max=Math.max(2,Math.ceil(peak/2)*2);
  const x=time=>55+(Date.parse(time)-start)/(end-start)*span;
  const y=ping=>155-ping/max*125;
  if(valid.length) {
    const average=valid.reduce((sum,point)=>sum+point.ping,0)/valid.length;
    container.append(node('p', 'Gemiddeld '+Math.round(average)+' ms · piek '+Math.round(peak)+' ms · '+valid.length+' meetpunten in deze periode', 'muted'));
  }
  for(const value of valid.length ? [0,max/2,max] : []){svg.append(svgNode('line',{x1:55,x2:55+span,y1:y(value),y2:y(value),class:'chart-grid'}));const label=svgNode('text',{x:48,y:y(value)+4,'text-anchor':'end'});label.textContent=value+' ms';svg.append(label);}
  let segment=[];let previous=null;function finish(){if(segment.length>1)svg.append(svgNode('polyline',{points:segment.join(' '),fill:'none',class:'chart-line'}));segment=[];}
  for(const point of points){const time=Date.parse(point.at);if(point.status!==1 || point.ping===null || (previous!==null && time-previous>Math.max(600000,monitor.interval*3000)))finish();if(point.status===1 && point.ping!==null){segment.push(x(point.at)+','+y(point.ping));const circle=svgNode('circle',{cx:x(point.at),cy:y(point.ping),r:2.5,class:'chart-point'});const tooltip=svgNode('title');tooltip.textContent=new Date(point.at).toLocaleString('nl-NL')+' · '+point.ping+' ms';circle.append(tooltip);svg.append(circle);}previous=time;
    const width=Math.max(2,Math.min(300000,end-time)/(end-start)*span);const bar=svgNode('rect',{x:x(point.at),y:177,width,height:13,class:'history-state status-'+point.status});const tooltip=svgNode('title');tooltip.textContent=new Date(point.at).toLocaleString('nl-NL')+' · '+({0:'Offline',1:'Online',2:'Controle loopt',3:'Onderhoud'})[point.status];bar.append(tooltip);svg.append(bar);
  }finish();
  for(const [time,anchor] of [[start,'start'],[(start+end)/2,'middle'],[end,'end']]){const label=svgNode('text',{x:55+(time-start)/(end-start)*span,y:218,'text-anchor':anchor});label.textContent=new Date(time).toLocaleTimeString('nl-NL',{hour:'2-digit',minute:'2-digit'});svg.append(label);}
  const legend=append(node('ul',undefined,'kuma-chart-legend'), ...[
    ['up','Online'],['down','Offline'],['pending','Controle loopt'],['maintenance','Onderhoud'],['unknown','Geen meting'],
  ].map(([tone,label])=>append(node('li'),node('span',label,'monitor-state '+tone))));
  legend.setAttribute('aria-label','Legenda beschikbaarheid');
  container.append(svg,legend);if(!valid.length)container.append(node('p','Geen geslaagde responstijdmetingen in deze periode.'));
}

function existingInventorySettings(id, data) {
  const settings = append(node('details'), node('summary', 'SSH-inventarisatie instellen'));
  const enabled = field(settings, 'SSH-inventarisatie inschakelen', '', 'checkbox');
  enabled.checked = data.externalInventory;
  const user = field(settings, 'Beperkt technisch SSH-account', data.server.sshUser || 'olympra-apps');
  const port = field(settings, 'SSH-poort', data.server.port || 22, 'number');
  settings.append(node('p', 'Richt op de VM eerst het technische account en de targethelper in. Verifieer de SSH-hostsleutel op de VM en registreer die op de Olympra-hub. Vernieuw de inventaris daarna via Acties.', 'muted'),
    button('Opslaan', async () => {
      await api('/servers/'+id+'/existing-inventory', 'PUT', {enabled:enabled.checked, sshUser:user.value.trim(), port:Number(port.value)});
      await serverPage(id);
    }));
  return settings;
}

async function proxmoxGuestPage(id) {
  if(me.actor.role!=='admin' || !/^[0-9]+$/.test(id)){await servers();return;}
  clear('Proxmox-VM laden…','Live VM-status en resources.','servers');
  const data=await api('/proxmox/inventory');const vm=data.guests.find(vm=>vm.vmid===Number(id));
  if(!vm){clear('VM niet gevonden','Deze VM is niet zichtbaar in de huidige Proxmox-koppeling.','servers');root.append(routeLink('servers','← Servers','button'));return;}
  if(vm.serverId){await serverPage(vm.serverId);return;}
  clear(vm.name,'Proxmox · '+vm.node+' · VMID '+vm.vmid,'servers');root.append(routeLink('servers','← Alle servers','text-link'));
  const panelData=panel('Proxmox-resources');root.append(panelData);const memory=value=>value==null?'Onbekend':(value/(1024**3)).toLocaleString('nl-NL',{maximumFractionDigits:2})+' GiB';
  panelData.append(table(['Eigenschap','Waarde'],[['Status',vm.status],['Type',vm.type],['Node',vm.node],['vCPU',vm.cpus ?? 'Onbekend'],['CPU-gebruik',vm.cpu==null?'Onbekend':(vm.cpu*100).toFixed(1)+'%'],['RAM in gebruik',memory(vm.memory)],['RAM toegewezen',memory(vm.maxMemory)],['Opgehaald',new Date(data.observedAt).toLocaleString('nl-NL')]]),button('Resources vernieuwen',()=>proxmoxGuestPage(id)));
  const recovery=panel('Nog niet als beheerde server gekoppeld');root.append(recovery);
  recovery.append(node('p','Voor Docker, software, SSH/sudo en Ansible moet de beheerinrichting geslaagd zijn.'));
  const jobs=await api('/proxmox/provisions');const job=jobs.find(row=>row.vmid===vm.vmid && row.kind!=='template');
  if(job){
    recovery.append(node('p',`Uitrol: ${job.state} · ${job.stage}`),node('p',job.result?.error || job.result?.message || ''));
    if(['failed','interrupted'].includes(job.state)) recovery.append(button('Beheerinrichting herstellen',async()=>{
      if(!confirm('Beheer op deze bestaande VM herstellen? Olympra configureert Docker, SSH/Ansible en de eerder gekozen software. CPU, RAM, schijven en netwerk blijven behouden.'))return;
      await api('/proxmox/provisions/'+job.id+'/recover','POST',{confirm:true});notice('Herstel ingepland. Volg de uitroltaak; vernieuw daarna deze pagina.');await proxmoxGuestPage(id);
    },'primary'));
    recovery.append(button('Taakstatus vernieuwen',()=>proxmoxGuestPage(id)));
  } else if (vm.type === 'qemu') {
    const registration = panel('Bestaande VM registreren');
    registration.append(node('p', 'Controleer het IPv4-adres op de VM en registreer haar om status, CPU en RAM te bekijken. Je kunt SSH-inventarisatie later inschakelen via het servermenu.', 'muted'));
    const name = field(registration, 'Naam in Olympra', vm.name);
    const host = field(registration, 'IPv4-adres van de VM', '');
    const inventory = field(registration, 'SSH-inventarisatie inschakelen', '', 'checkbox');
    const ssh = node('div');
    const user = field(ssh, 'Beperkt technisch SSH-account', 'olympra-apps');
    const port = field(ssh, 'SSH-poort', 22, 'number');
    ssh.append(node('p', 'De targethelper, technische sleutel en vertrouwde hostsleutel moeten al zijn ingericht.', 'muted'));
    ssh.hidden = true;
    inventory.addEventListener('change', () => { ssh.hidden = !inventory.checked; });
    registration.append(ssh, button('Registreren', async () => {
      const result = await api('/proxmox/guests/'+vm.vmid+'/register', 'POST', {
        name:name.value.trim(), host:host.value.trim(), node:vm.node, guestName:vm.name,
        sshUser:inventory.checked ? user.value.trim() : 'olympra-apps', port:inventory.checked ? Number(port.value) : 22,
        inventory:inventory.checked, confirm:true,
      });
      await navigate('server/'+result.id);
    }, 'primary'));
    recovery.replaceWith(registration);
  }

}

async function systemPathsPage() {
  clear('Systeem en paden','Centrale installatiepaden van deze Olympra-server.','settings/system');
  root.append(routeLink('settings','← Alle instellingen','text-link'));
  const data=await api('/system/paths');const card=panel('Installatiepaden');root.append(card);
  card.append(table(['Onderdeel','Hostpad'],[['Basisinstelling · OLYMPRA_ROOT',data.root],['Applicatie',data.application],['Olympra-opslag',data.storage],['Coolify-opslag',data.coolifyStorage],['Technische SSH-sleutels',data.ssh],['Stackopslag',data.stacks]]));
  card.append(node('p',data.migrationRequired?'Deze installatie gebruikt nog de bestaande applicatiemap. De ingestelde doelmap is nog niet door een datamigratie geactiveerd.':'Het basispad is bij installatie vastgelegd.','muted'));
  card.append(node('p','Een ander basispad kies je bij een schone installatie met OLYMPRA_ROOT. Verplaatsen van een bestaande installatie vereist controle van data, Docker-mounts en rechten; alleen deze tekstinstelling wijzigen verplaatst geen bestanden.','muted'));
  const vm=await api('/system/vm-paths');const targets=panel('Mappen op nieuwe doel-VM’s');root.append(targets);
  const vmRoot=field(targets,'Applicatiebasis op doel-VM’s',vm.root);vmRoot.placeholder='/srv/dse';
  const preview=node('p','','muted');const update=()=>{preview.textContent=vmRoot.value+'/apps · '+vmRoot.value+'/stacks · '+vmRoot.value+'/storage';};vmRoot.addEventListener('input',update);update();targets.append(preview);
  targets.append(node('p','Alleen nieuwe VM-aanvragen gebruiken deze instelling. De hubmap en bestaande of al ingeplande VM’s blijven behouden. Rootless applicatiereleases gebruiken apps; stacks en storage zijn afgeschermde reservemappen. Coolify behoudt /data/coolify en Docker zijn eigen volumeopslag. SSH-sleutels blijven in de account-homemappen.','muted'));
  targets.append(button('Doel-VM-mappen opslaan',async()=>{const saved=await api('/system/vm-paths','PUT',{root:vmRoot.value});vmRoot.value=saved.root;update();notice('Mapstandaard opgeslagen voor nieuwe VM’s.');},'primary'));

}
async function coolifySettingsPage() {
  clear('Coolify en stackprofielen','Lokale applicatiemotor, met bediening en rechten in Olympra.','settings/coolify');
  const data=await api('/coolify/settings');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const service=panel('Applicatiemotor');root.append(service);
  service.append(node('span',data.configured?'Coolify geïnstalleerd · '+data.version:'Nog niet geïnstalleerd','tag neutral'));
  const enabled=field(service,'Coolify-koppeling ingeschakeld','','checkbox');enabled.checked=data.enabled;
  service.append(node('p','Coolify draait intern op dezelfde hubserver. Alleen een Super user kan een VM koppelen. Stackrechten geven geen SSH- of sudo-rechten.','muted'));
  const profiles=panel('Standaardstackprofielen');root.append(profiles);const rows=node('div');profiles.append(rows);const entries=[];
  function addProfile(value={}) {
    const card=panel(value.name || 'Nieuw profiel');const fields=node('div',undefined,'grid');card.append(fields);rows.append(card);
    const row={card,id:field(fields,'Profielcode',value.id || ''),name:field(fields,'Weergavenaam',value.name || ''),project:field(fields,'GitLab-project-ID',value.project || '','number'),branch:field(fields,'Branch of tag',value.branch || 'main'),buildPack:selectInput(fields,'Buildmethode',[['dockerfile','Dockerfile'],['dockercompose','Docker Compose']],value.buildPack || 'dockercompose'),path:field(fields,'Bestand in repository',value.path || '/docker-compose.yml')};entries.push(row);
    card.append(button('Profiel verwijderen',()=>{entries.splice(entries.indexOf(row),1);card.remove();}));
  }
  (data.profiles || []).forEach(addProfile);profiles.append(button('Standaardprofiel toevoegen',()=>addProfile()));
  profiles.append(node('p','Een profiel verwijst naar een vertrouwd GitLab-project. De eigenaar moet daar leesrechten hebben en bij de eerste deployment een deploykey kunnen registreren. Bestanden worden per te deployen commit gecontroleerd.','muted'));
  await stackPlatformSettings();
  service.append(button('Instellingen opslaan',async()=>{await api('/coolify/settings','POST',{enabled:enabled.checked,profiles:entries.map(row=>({id:row.id.value,name:row.name.value,project:Number(row.project.value),branch:row.branch.value,buildPack:row.buildPack.value,path:row.path.value}))});notice('Coolify-instellingen opgeslagen.');},'primary'),button('Verbinding testen',async()=>{const result=await api('/coolify/test','POST',{});notice('Coolify bereikbaar · '+result.version);}));
}
async function serverCoolifyPanel(id, stacks, canManageServer, isHub) {
  const section = panel(isHub && !stacks.length ? 'Stacks op deploymenthosts' : 'Stacks op deze server');
  section.classList.add('server-tab-panel');
  section.dataset.panel = 'coolify';
  section.hidden = true;
  root.append(section);
  if (isHub && !stacks.length) {
    section.append(node('p', 'De Olympra-hub beheert deployments. De applicatiestacks draaien op hun eigen deploymenthosts.', 'muted'),
      routeLink('stacks', 'Alle beschikbare stacks bekijken →', 'button'));
    return;
  }
  section.append(stacks.length ? table(['Stack', 'Status'], stacks.map(stack => [
    routeLink('stack/'+stack.id, stack.stackName || stack.slug, 'text-link'),
    node('span', stack.statusObservedAt && Date.now()-new Date(stack.statusObservedAt).getTime()>120000
      ? 'Status verouderd' : stackStatusLabel(stack.status), 'tag neutral'),
  ])) : node('p', 'Je hebt geen zichtbare stacks op deze server.', 'muted'));
  if (!canManageServer) return;

  const data = await api('/servers/'+id+'/coolify');
  const status=node('p','Koppeling: '+({unlinked:'Niet gekoppeld',queued:'In wachtrij',running:'Wordt ingericht',ready:'Gereed',unlinking:'Ontkoppeling loopt',failed:'Mislukt'}[data.state] || 'Onbekend'));section.append(status);
  if (data.state === 'ready' && me.actor.role === 'admin' && !isHub) {
    const options = await api('/stack-options');
    const server = options.servers.find(item => item.id === id);
    if (server) section.append(directStackForm([server], {fixedHost:true}));
  }
  const management = append(node('details', undefined, 'stack-settings'), node('summary', 'Coolify-instellingen'));
  if (data.canSetSelfService) {
    const enabled = field(management, 'Gebruikers met toegang tot deze VM mogen eigen stacks uitrollen', '', 'checkbox');
    enabled.checked = data.selfService;
    management.append(button('Stacktoegang opslaan', async () => {
      await api('/servers/'+id+'/coolify/self-service', 'PUT', {enabled: enabled.checked});
      notice('Stacktoegang opgeslagen.');
    }));
  }
  if(data.error)section.append(node('p',data.error,'monitoring-warning'));
  if(data.canUnlink && !stacks.length) {
    management.append(button('Lege VM ontkoppelen van Coolify', async () => {
      if (!confirm('Het lege Coolify-project, de serverregistratie en bijbehorende Coolify-sleutel opruimen? De VM blijft bestaan.')) return;
      await api('/servers/'+id+'/coolify', 'DELETE', {confirm: true});
      await serverPage(id, 'coolify');
      notice('Coolify-koppeling opgeruimd.');
    }));
  }
  if (data.canSetSelfService || (data.canUnlink && !stacks.length)) section.append(management);
  if(data.canLink && !['ready','queued','running','unlinking'].includes(data.state)){
    const environment=selectInput(section,'Omgeving',[['test','Test'],['acceptatie','Acceptatie / semi-productie'],['productie','Productie']],data.environment);
    section.append(node('p','Koppelen richt een apart technisch account met sudo en een systeem-Dockeromgeving in. Remote root-login blijft uit; bestaande rootless applicaties blijven behouden.','muted'));
    section.append(button('VM bewust aan Coolify koppelen',async()=>{if(!confirm('Deze VM koppelen en het technische Coolify-account met volledige sudo-rechten inrichten?'))return;await api('/servers/'+id+'/coolify','POST',{confirm:true,environment:environment.value});await serverPage(id,'coolify');notice('Coolify-koppeling ingepland.');},'primary'));
  }
  if(['queued','running'].includes(data.state)){
    const poll=async()=>{if(!section.isConnected)return;try{const latest=await api('/servers/'+id+'/coolify');status.textContent='Koppeling: '+latest.state;if(['ready','failed'].includes(latest.state)){section.append(button('Resultaat bekijken',()=>serverPage(id,'coolify')));return;}}catch(error){if(error.name!=='AbortError')status.textContent='Status tijdelijk niet bereikbaar.';}setTimeout(poll,8000);};setTimeout(poll,8000);
  }
}
function normalizeStackName(input) {
  input.addEventListener('input', () => {
    const start = input.selectionStart;
    const end = input.selectionEnd;
    const normalized = input.value.toLowerCase();
    if (normalized === input.value) return;
    input.value = normalized;
    input.setSelectionRange(start, end);
  });
}

function directStackForm(servers, {fixedHost = false} = {}) {
  const details = append(node('details', undefined, 'direct-stack-form'), node('summary', 'Nieuwe stack'));
  const basics = node('div', undefined, 'direct-stack-grid');
  const name = field(basics, 'Stacknaam', '');
  normalizeStackName(name);
  const server = fixedHost ? null : selectInput(basics, 'Deploymenthost', servers.map(item => [item.id, item.name]), servers[0].id);
  const source = selectInput(basics, 'Bron', [['image', 'Docker-image'], ['compose', 'Docker Compose']], 'image');
  const image = field(basics, 'Image met tag of digest', '');
  image.placeholder = 'traefik:<versie>';
  const imageFields = append(node('details', undefined, 'direct-stack-options'), node('summary', 'Poorten, volumes en variabelen'));
  function rows(label, addLabel, specs, limit) {
    const group = append(node('div', undefined, 'direct-stack-entry-group'), node('h3', label));
    const entries = [];
    const add = button(addLabel, () => {
      const row = node('div', undefined, 'direct-stack-entry-row');
      const inputs = specs.map(([key, caption, type, example]) => {
        const input = field(row, caption, '', type);
        if (example) input.placeholder = example;
        return [key, input];
      });
      const entry = {row, inputs};
      entries.push(entry);
      row.append(button('Verwijderen', () => {
        entries.splice(entries.indexOf(entry), 1);
        row.remove();
        add.hidden = false;
        add.focus();
        update();
      }, 'text-link'));
      group.insertBefore(row, add);
      add.hidden = entries.length >= limit;
      inputs[0][1].focus();
      update();
    });
    group.append(add);
    imageFields.append(group);
    return () => entries.map(({inputs}) => Object.fromEntries(inputs.map(([key, input]) =>
      [key, input.type === 'checkbox' ? input.checked : input.value])));
  }
  const ports = rows('TCP-poorten', 'Poort toevoegen', [['host','Hostpoort','number','80'], ['container','Containerpoort','number','80']], 8);
  const mounts = rows('Volumes', 'Volume toevoegen', [['name','Volumenaam','text','data'], ['path','Containerpad','text','/data'], ['readOnly','Alleen lezen','checkbox']], 16);
  const variables = rows('Omgevingsvariabelen', 'Variabele toevoegen', [['name','Naam','text','TZ'], ['value','Waarde','text','Europe/Amsterdam']], 40);
  const advanced = append(node('details', undefined, 'direct-stack-options'), node('summary', 'Geavanceerde YAML'));
  const yaml = node('div', undefined, 'direct-stack-grid');
  advanced.append(yaml);
  imageFields.append(advanced);
  const options = field(yaml, 'Containerinstellingen (YAML)', '', 'textarea');
  options.placeholder = 'ports:\n  - "80:80"\n  - "443:443"\nrestart: unless-stopped';
  const volumes = field(yaml, 'Benoemde volumes (YAML)', '', 'textarea');
  volumes.placeholder = 'data: {}';
  const composeFields = node('div', undefined, 'direct-stack-compose');
  const compose = field(composeFields, 'Compose-configuratie', '', 'textarea');
  const publication = node('div', undefined, 'grid');
  const automaticContainer = field(publication, 'Containerpoort voor webapp (optioneel)', '', 'number');
  automaticContainer.min = '1';
  automaticContainer.max = '65535';
  automaticContainer.placeholder = 'Bijvoorbeeld 80';
  const automaticService = field(publication, 'Compose-service (bij meerdere services)', '');
  const domainOptions = append(node('details', undefined, 'direct-stack-options'), node('summary', 'Webadres koppelen'));
  const domainFields = node('div', undefined, 'grid');
  const webDomain = field(domainFields, 'Domein (optioneel)', '');
  webDomain.maxLength = 253;
  const webExposure = selectInput(domainFields, 'Beschikbaarheid', [['internal', 'Alleen intern'], ['external', 'Extern via Cloudflare']], 'internal');
  const confirmPublication = field(domainOptions, 'Ik bevestig externe publicatie en heb de app-toegang gecontroleerd', '', 'checkbox');
  function updateDirectExposure() {
    const target = server ? servers.find(item => item.id === server.value) : servers[0];
    webExposure.options[1].disabled = Boolean(target?.internalTest);
    if (target?.internalTest) {
      domainOptions.open = true;
      webExposure.value = 'internal';
      confirmPublication.checked = false;
      confirmPublication.closest('.field').hidden = true;
    }
    domainOptions.querySelector('summary').textContent = target?.internalTest ? 'Interne HTTPS-naam verplicht in Test' : 'Webadres koppelen';
  }
  server?.addEventListener('change', updateDirectExposure);
  updateDirectExposure();
  domainOptions.prepend(domainOptions.querySelector('summary'), domainFields);
  domainOptions.append(node('p', 'Gebruik één HTTP-hostpoort. Voor externe publicatie verzorgt de applicatie haar eigen inlog.', 'muted'));
  compose.placeholder = 'services:\n  proxy:\n    image: traefik:<versie>\n    ports:\n      - "80:80"';
  const secretsSection = append(node('details', undefined, 'direct-stack-options'), node('summary', 'Compose-geheimen'));
  const secretRows = node('div', undefined, 'direct-stack-entry-group');
  const addSecret = button('Geheim toevoegen', () => {
    const row = node('div', undefined, 'direct-stack-entry-row');
    const key = field(row, 'Variabelenaam', '');
    const value = field(row, 'Waarde', '', 'password');
    value.autocomplete = 'new-password';
    row.append(button('Verwijderen', () => {
      row.remove();
      update();
    }));
    secretRows.append(row);
    key.focus();
    update();
  });
  secretsSection.append(node('p', 'Gebruik ${NAAM:?} onder environment in Compose en vul de waarde hier in.'), secretRows, addSecret);
  composeFields.append(secretsSection);
  const dockerDiscovery = node('input');
  dockerDiscovery.type = 'checkbox';
  composeFields.append(append(node('label', undefined, 'inline-check'), dockerDiscovery,
    node('span', 'Traefik Docker-detectie via afgeschermde socketproxy')));
  composeFields.append(node('p', 'Gebruik hiervoor een aparte VM. Traefik kan containergegevens op deze VM lezen.'));
  const limits = append(node('details', undefined, 'direct-stack-options'), node('summary', 'Resourcegrenzen'));
  const budget = stackResourceFields(limits, {memoryMiB:1536, cpus:2, pids:384});
  const deployment = node('p', '', 'muted stack-destination');
  const network = append(node('section', undefined, 'stack-network'), node('h3','Netwerk en webadres'), publication,
    node('p', 'Bij een ingevulde containerpoort kiest Olympra automatisch een vrije hostpoort vanaf 20000. Laat leeg voor een stack zonder automatische koppeling.', 'muted'), domainOptions);
  details.append(node('h3',fixedHost ? 'Bron' : 'Bron en deploymenthost'), basics, composeFields, imageFields, network, limits);
  const review = node('div', undefined, 'direct-stack-review');
  let editRevision = 0;
  const reviewButton = button('Stack controleren', async () => {
    const revision = editRevision;
    const payload = {name:name.value.trim(), serverId:server?.value ?? servers[0].id, source:source.value, resources:budget(),
      ...(source.value === 'image' ? {image:image.value.trim(), options:options.value, volumes:volumes.value,
        imageConfig:{ports:ports(), mounts:mounts(), variables:variables()}} : {compose:compose.value,
        dockerDiscovery:dockerDiscovery.checked, composeSecrets:[...secretRows.children].map(row => {
          const [key, value] = row.querySelectorAll('input');
          return {key:key.value.trim(), value:value.value};
        })})};
    if (!automaticContainer.disabled && automaticContainer.value) {
      payload.automaticPort = {container:Number(automaticContainer.value),
        ...(source.value === 'compose' && automaticService.value.trim() ? {service:automaticService.value.trim()} : {})};
    }
    if (webDomain.value.trim()) {
      Object.assign(payload, {domain: webDomain.value.trim(), exposure: webExposure.value, publish: confirmPublication.checked});
    }
    const plan = await api('/stacks/direct-preview', 'POST', payload);
    if (revision !== editRevision || !details.isConnected) return;
    review.replaceChildren(node('h3', plan.name+' op '+plan.server),
      table(['Service', 'Image'], plan.images.map(item => [item.service, item.reference])),
      node('p', (payload.automaticPort ? 'Voorlopige hostpoort · ' : '')+
        (Object.entries(plan.ports).map(([host, guest]) => host+' → '+guest).join(' · ') || 'Geen hostpoorten')),
      node('p', plan.volumes.length ? 'Volumes: '+plan.volumes.join(', ') : 'Geen permanente volumes'),
      ...(plan.domain ? [node('p', plan.domain + (plan.exposure === 'external' ? ' · Extern' : ' · Intern'))] : []),
      button('Stack aanmaken en uitrollen', async () => {
        const result = await api('/stacks', 'POST', payload);
        await navigate('stack/'+result.id);
      }, 'primary'));
  }, 'primary');
  const update = () => {
    editRevision++;
    const host = server ? servers.find(item => item.id === server.value) : servers[0];
    deployment.textContent = [name.value.trim() || 'Nieuwe stack', source.selectedOptions[0].textContent,
      host?.name, webDomain.value.trim() ? webExposure.selectedOptions[0].textContent : 'Geen webadres'].join(' · ');
    imageFields.hidden = source.value !== 'image';
    image.closest('.field').hidden = source.value !== 'image';
    composeFields.hidden = source.value !== 'compose';
    automaticService.closest('.field').hidden = source.value !== 'compose';
    automaticContainer.disabled = source.value === 'compose' && dockerDiscovery.checked;
    automaticService.disabled = automaticContainer.disabled;
    confirmPublication.closest('.field').hidden = webExposure.value !== 'external';
    if (webExposure.value !== 'external') confirmPublication.checked = false;
    review.replaceChildren();
  };
  details.addEventListener('input', update);
  details.addEventListener('change', update);
  details.append(append(node('div', undefined, 'form-actions stack-review-actions'), reviewButton, deployment), review);
  update();
  return details;
}

function canCheckStackUpdate(stack) {
  return stack.canCheckRepositoryUpdate && stack.canManage && !stack.promotedProduction && !stack.maintenance && !stack.deleting;
}

const stackUpdateChecks = new Map();
const stackUpdateMaxAge = 60000;

function canCheckStackImages(stack) {
  return stack.canManage && !stack.maintenance && !stack.deleting && stackImages(stack).length > 0;
}

function stackImages(stack) {
  const declared = stack.source === 'image' || stack.source === 'compose'
    ? stack.images : (stack.release?.declaredImages ?? stack.declaredImages);
  return (declared ?? []).filter(image => image.reference);
}

function getStackUpdate(id, {force = false, deployed = null, images = null} = {}) {
  const key = images ? id+'/images/'+JSON.stringify(images) : id;
  const cached = stackUpdateChecks.get(key);
  if (cached?.pending) return cached.pending;
  if (!force && cached && Date.now() - cached.checkedAt < stackUpdateMaxAge
      && (!deployed || cached.update.deployed === deployed)) return Promise.resolve(cached.update);

  const entry = {};
  const endpoint = images ? '/image-updates' : '/update-candidate';
  entry.pending = api('/stacks/'+id+endpoint, 'GET', undefined, {keepOnNavigation: true})
    .then(update => {
      if (stackUpdateChecks.get(key) === entry) {
        stackUpdateChecks.set(key, {update, checkedAt: Date.now()});
      }
      return update;
    }).catch(error => {
      if (stackUpdateChecks.get(key) === entry) stackUpdateChecks.delete(key);
      throw error;
    });
  stackUpdateChecks.set(key, entry);
  return entry.pending;
}

function addStackImageUpdates(target, stack, preview = null) {
  if (!canCheckStackImages(stack)) return;
  const section = panel('Docker-image-updates');
  const result = node('div');
  result.setAttribute('aria-live', 'polite');
  const labels = {current:'Actueel', digest:'Tag verwijst naar een andere digest', version:'Nieuwere versie beschikbaar',
    'no-newer':'Geen nieuwere tag gevonden in de gecontroleerde resultaten',
    built:'Bijwerken via Git', unsupported:'Registry wordt niet ondersteund', unknown:'Controle niet bevestigd'};
  const canDeploy = ['image','compose'].includes(stack.source) && stack.stage === 'ready' && me.actor.role === 'admin';
  const busy = stack.jobs?.some(job => ['queued','running','submitted'].includes(job.state));
  async function check(force = false) {
    if (preview) preview.hidden = true;
    result.replaceChildren(node('p','Images controleren…','muted'));
    try {
      const {images} = await getStackUpdate(stack.id, {images: stackImages(stack), force});
      if (!section.isConnected) return;
      if (preview) {
        const changes = stackUpdateDetails(images);
        preview.hidden = !changes.length;
        preview.replaceChildren(node('strong', 'Beschikbare updates'),
          ...changes.map(({source, change}) => append(node('div', undefined, 'stack-update-detail'),
            node('span', source, 'muted'), node('span', change))));
      }
      result.replaceChildren(append(node('div',undefined,'stack-dashboard-updates'), ...images.map(image => {
        const tag = image.candidate || (image.state === 'digest' ? image.currentTag : null);
        const deploy = tag && !busy ? button('Update naar '+tag, async () => {
          if (!confirm('Service '+image.service+' bijwerken naar '+tag+' op '+(vmEnvironmentLabels[stack.environment] || stack.environment)+'? De stack wordt herstart.')) return;
          await api('/stacks/'+stack.id+'/image-updates', 'POST',
            {service:image.service, reference:image.reference, candidate:tag, confirm:true});
          stackUpdateChecks.delete(stack.id+'/images/'+JSON.stringify(stackImages(stack)));
          await stackPage(stack.id);
          notice('Image-update ingepland.');
        },'primary') : null;
        const detail = append(node('details',undefined,'stack-image-digest'), node('summary','Compose-image'), node('code',image.reference));
        return append(node('article',undefined,'stack-dashboard-update'),
          append(node('div',undefined,'stack-dashboard-update-title'),node('strong',image.service),
            image.currentTag ? node('span',image.currentTag,'tag neutral') : null, detail),
          node('span',[labels[image.state], image.candidate].filter(Boolean).join(' · '),
            ['version','digest'].includes(image.state) ? 'tag' : 'muted'),
          deploy || (tag && busy ? node('span','Stacktaak loopt','muted') : null));
      })));
    } catch (error) {
      if (section.isConnected && error.name !== 'AbortError') result.replaceChildren(node('p',error.message,'monitoring-warning'));
    }
  }
  section.append(result,button('Images opnieuw controleren', () => check(true), 'stack-secondary-action'));
  target.append(section);
  void check();
}

function stackUpdateDetails(images) {
  const details = [];
  const servicesByChange = new Map();
  for (const image of images) {
    if (!['version','digest'].includes(image.state)) continue;
    // For unpinned images the registry check returns the current tag in the reference.
    const tag = image.currentTag || image.reference.split('@')[0].match(/:([^/:]+)$/)?.[1];
    const change = image.state === 'digest'
      ? [tag, 'Nieuwe digest'].filter(Boolean).join(' · ')
      : (tag || 'onbekend') + ' → ' + image.candidate;
    if (!servicesByChange.has(change)) servicesByChange.set(change, new Set());
    servicesByChange.get(change).add(image.service);
  }
  for (const [change, services] of servicesByChange) {
    details.push({source: [...services].join(', '), change});
  }
  return details;
}

async function stacksPage(page = 'stacks') {
  clear(pageInfo[page][0], '', page);
  if (page === 'stacks' || page === 'stacks/updates') {
    const data = await api('/stacks');
    const list = panel(page === 'stacks/updates' ? 'Repositorycommits controleren' : 'Stackoverzicht');
    root.append(list);
    if (page === 'stacks/updates') {
      const environment = selectInput(list, 'Omgeving', [['','Kies een omgeving'],['test','Test'],['acceptatie','Acceptatie / semi-productie'],['productie','Productie']], '');
      appendStackUpdatePanel(list, environment, data);
      return;
    }
    list.classList.add('stack-inventory');
    const toolbar = node('div', undefined, 'stack-inventory-toolbar');
    const search = field(toolbar, 'Zoeken', '', 'search');
    toolbar.querySelector('label').classList.add('sr-only');
    search.placeholder = 'Zoek op stack, host, eigenaar of image';
    const countLabel = node('p', '', 'muted stack-inventory-count');
    countLabel.setAttribute('role', 'status');
    const candidates = data.filter(stack => canCheckStackUpdate(stack) || canCheckStackImages(stack));
    const updateStates = new Map();
    const updateCells = new Map();
    let checking = false;
    const updateLabel = id => {
      const state = updateStates.get(id);
      if (!state) return node('span', '—', 'muted');
      return node('span', state.label, 'monitor-state ' + state.tone);
    };
    const setUpdate = (id, label, tone) => {
      updateStates.set(id, {label, tone});
      if (updatesOnly) draw();
      else updateCells.get(id)?.replaceChildren(updateLabel(id));
    };
    const checkUpdates = async (force = false) => {
      if (checking) return;
      checking = true;
      refresh.disabled = true;
      refresh.setAttribute('aria-busy', 'true');
      try {
        for (const stack of candidates) setUpdate(stack.id, 'In wachtrij', 'unknown');
        const queue = candidates.values();
        async function readUpdate(load) {
          try { return {value: await load()}; }
          catch (error) { return {error}; }
        }
        async function checkNext() {
          for (const stack of queue) {
            if (!list.isConnected) return;
            setUpdate(stack.id, 'Controleren…', 'pending');
            try {
              const git = canCheckStackUpdate(stack) ? await readUpdate(() => getStackUpdate(stack.id, {force})) : {};
              if (!list.isConnected) return;
              const registry = canCheckStackImages(stack)
                ? await readUpdate(() => getStackUpdate(stack.id, {images: stackImages(stack), force})) : {};
              if (!list.isConnected) return;
              const images = registry.value?.images ?? [];
              const imageStates = images.map(image => image.state);
              const imageUpdate = imageStates.some(state => state === 'version' || state === 'digest');
              const gitUpdate = git.value?.available && !git.value.validationError;
              if (gitUpdate || imageUpdate) {
                setUpdate(stack.id, 'Beschikbaar', 'maintenance');
              } else if (git.value?.validationError) {
                setUpdate(stack.id, 'Git geblokkeerd', 'pending');
              } else if (git.error || registry.error || imageStates.some(state => ['unsupported','unknown'].includes(state))) {
                setUpdate(stack.id, 'Controle onvolledig', 'unknown');
              } else if (imageStates.includes('no-newer')) setUpdate(stack.id, 'Geen nieuwere tag', 'unknown');
              else if (git.value?.available === false || imageStates.includes('current')) setUpdate(stack.id, 'Actueel', 'unknown');
              else setUpdate(stack.id, 'Controle onvolledig', 'unknown');
            } catch (error) {
              if (error.name === 'AbortError') return;
              setUpdate(stack.id, 'Controle mislukt', 'unknown');
            }
          }
        }
        await Promise.all(Array.from({length:Math.min(3,candidates.length)},checkNext));
      } finally {
        checking = false;
        refresh.disabled = false;
        refresh.removeAttribute('aria-busy');
        if (updatesOnly && list.isConnected) draw();
      }
    };
    const refresh = button('Updates controleren', () => checkUpdates(true));
    toolbar.prepend(append(node('div', undefined, 'stack-inventory-title'), list.querySelector('h2'), countLabel));
    let updatesOnly = false;
    const available = button('Alleen updates', () => {
      updatesOnly = !updatesOnly;
      available.setAttribute('aria-pressed', String(updatesOnly));
      draw();
    });
    available.setAttribute('aria-pressed','false');
    if (candidates.length) toolbar.append(available, refresh);
    const results = node('div');
    list.append(toolbar, results);

    const metrics = node('div', undefined, 'stats-grid stack-inventory-filters');
    metrics.setAttribute('role', 'group');
    metrics.setAttribute('aria-label', 'Filter op omgeving');
    root.insertBefore(metrics, list);
    let environment = 'all';
    const filters = new Map();
    for (const value of ['all', 'test', 'acceptatie', 'productie']) {
      const count = value === 'all' ? data.length : data.filter(stack => stack.environment === value).length;
      const filter = button('', () => {
        environment = value;
        draw();
      }, 'stat-card');
      filter.append(node('span', vmEnvironmentLabels[value], 'stat-label'), node('strong', count, 'stat-value'));
      filters.set(value, filter);
      metrics.append(filter);
    }
    const draw = () => {
      updateCells.clear();
      for (const [value, filter] of filters) filter.setAttribute('aria-pressed', String(environment === value));
      const query = search.value.trim().toLowerCase();
      const rows = data.filter(stack => (environment === 'all' || stack.environment === environment)
        && (!updatesOnly || updateStates.get(stack.id)?.tone === 'maintenance')
        && [stack.name, stack.slug, stack.repository, stack.routing?.domain, stack.serverName, stack.owner, ...(stack.declaredImages || []).map(image => image.reference)]
          .join(' ').toLowerCase().includes(query));
      countLabel.textContent = rows.length === 1 ? '1 stack' : rows.length + ' stacks';
      if (!rows.length) {
        results.replaceChildren(emptyState(data.length ? 'Geen stacks gevonden' : 'Nog geen stacks',
          updatesOnly && checking ? 'Updates controleren…' : data.length ? 'Pas de zoekterm, omgeving of het updatefilter aan.' : 'Hier verschijnen de stacks waartoe je toegang hebt.', 'layers'));
        return;
      }

      const inventory = table(['Stack', 'Update', 'Omgeving', 'Deploymenthost', 'Status', 'Eigenaar', 'Toegang', 'Actie'], rows.map(stack => {
        const stale = stack.statusObservedAt && Date.now() - new Date(stack.statusObservedAt).getTime() > 120000;
        const status = stale ? 'Status verouderd' : stackStatusLabel(stack.status);
        const tone = status === 'Online' ? 'up' : status === 'Gestopt' || status === 'Online · controle mislukt' ? 'down' : 'unknown';
        const route = 'stack/' + stack.id;
        const open = routeLink(route, 'Openen', 'button stack-inventory-action');
        open.setAttribute('aria-label', 'Open stack ' + stack.name);
        const updateCell = append(node('div'), updateLabel(stack.id));
        updateCells.set(stack.id, updateCell);
        return [
          stack.slug && stack.slug !== stack.name
            ? append(node('div'), routeLink(route, stack.name, 'stack-inventory-name'), node('div', stack.routing?.domain || stack.slug, 'muted'))
            : routeLink(route, stack.name, 'stack-inventory-name'),
          updateCell,
          vmEnvironmentLabels[stack.environment] || stack.environment,
          stack.serverName,
          node('span', status, 'monitor-state ' + tone),
          stack.owner,
          stack.canManage ? 'Beheren' : 'Bekijken',
          open,
        ];
      }));
      inventory.classList.add('compact-records');
      inventory.tabIndex = 0;
      inventory.setAttribute('role', 'region');
      inventory.setAttribute('aria-label', 'Stacklijst');
      results.replaceChildren(inventory);
    };
    search.addEventListener('input', draw);
    draw();
    if (candidates.length) requestAnimationFrame(() => setTimeout(() => {
      if (list.isConnected) void checkUpdates();
    },0));
    return;
  }
  const routes = node('nav', undefined, 'stack-page-tabs stack-source-links');
  routes.setAttribute('aria-label', 'Nieuwe stack aanmaken');
  for (const [route, label] of [['stacks/new','Docker-image of Compose'],['stacks/repository','Git-repository']]) {
    if (!canOpenPage(route)) continue;
    const link = routeLink(route, label, 'button stack-tab');
    if (page === route) link.setAttribute('aria-current','page');
    routes.append(link);
  }
  if (routes.childElementCount > 1) root.append(routes);
  const options = await api('/stack-options');
  if (!options.servers.length) {
    const setup = options.deploymentSetup;
    if (!setup) {
      root.append(emptyState('Geen deployment-VM beschikbaar', 'Vraag een beheerder om toegang tot een deployment-VM waarop gebruikers eigen stacks mogen uitrollen.'));
    } else if (!setup.coolifyEnabled) {
      const state = emptyState('Coolify is uitgeschakeld', 'Schakel Coolify in om een deployment-VM te kunnen koppelen.');
      state.append(routeLink('settings/coolify', 'Coolify-instellingen', 'button primary'));
      root.append(state);
    } else if (!setup.servers.length) {
      const state = emptyState('Geen geschikte deployment-VM', 'Richt eerst een beheerde VM in met Ansible. Daarna kun je de VM aan Coolify koppelen.');
      state.append(routeLink('servers', 'VM’s bekijken', 'button primary'));
      root.append(state);
    } else {
      const setupPanel = panel('Deployment-VM instellen');
      const states = {unlinked: 'Niet gekoppeld', queued: 'In wachtrij', running: 'Wordt ingericht', failed: 'Mislukt', unlinking: 'Ontkoppeling loopt', ready: 'Gereed'};
      setupPanel.append(node('p', 'Koppel een deployment-VM aan Coolify. Geef gebruikers daarna toegang tot die VM en schakel daar ‘eigen stacks uitrollen’ in.', 'muted'));
      setupPanel.append(table(['VM', 'Coolify', ''], setup.servers.map(server => [
        server.name, states[server.state] || 'Onbekend',
        routeLink('server/'+encodeURIComponent(server.id)+'/coolify', 'Coolify openen', 'button'),
      ])));
      root.append(setupPanel);
    }
    return;
  }
  if (page === 'stacks/new') {
    const form = directStackForm(options.servers);
    form.open = true;
    form.classList.add('standalone-stack');
    form.querySelector('summary').hidden = true;
    root.append(form);
    return;
  }
  const catalog = await api('/stack-catalog');
  const form = panel('Stack aanmaken');
  const preview = panel('Jouw uitrol');
  const previewBody = node('div');
  previewBody.setAttribute('aria-live', 'polite');
  preview.append(previewBody);
  root.append(append(node('div', undefined, 'repository-stack-layout'), form, preview));
  const grid = node('div', undefined, 'grid');
  form.append(grid);
  const stepLabels = ['Repository', 'Buildbestand', 'Database en uitrol', 'Controleren'];
  const progress = node('ol', undefined, 'repository-wizard-progress');
  const stepItems = stepLabels.map(label => node('li', label));
  progress.append(...stepItems);
  const steps = stepLabels.map(label => {
    const heading = node('h3', label);
    heading.tabIndex = -1;
    return append(node('section'), heading, node('div', undefined, 'grid'));
  });
  const name=field(grid,'Stacknaam','');
  normalizeStackName(name);
  const repositoryUrl = field(grid, 'Repository-URL', '');
  repositoryUrl.placeholder = 'https://github.com/organisatie/repository.git';
  const repositoryToken = field(grid, 'GitHub-token voor deze repository', '', 'password');
  repositoryToken.autocomplete = 'new-password';
  const server=selectInput(grid,'Deploymenthost',options.servers.map(item=>[item.id,item.name+' · '+item.environment]),options.servers[0].id);
  const owner=selectInput(grid,'Eigenaar',options.owners.map(item=>[String(item.id),item.name]),String(me.actor.id));
  const profile=selectInput(grid,'Standaardprofiel',[['','Eigen repository'],...options.profiles.map(item=>[item.id,item.name])],'');
  const project=selectInput(grid,'GitLab-project',[],'');const branch=field(grid,'Branch','main');const buildPack=selectInput(grid,'Buildmethode',[['dockerfile','Dockerfile'],['dockercompose','Docker Compose']],'dockerfile');
  const recipe=selectInput(grid,'Stackcatalogus',[['','Eigen configuratie'],...catalog.profiles.map(item=>[item.id,item.name])],'');
  const databaseMode=selectInput(grid,'Database',[['none','Geen database'],['stack','Database binnen de stack'],['central','Account op centrale database']],'none');
  const path=field(grid,'Bestand in repository','/Dockerfile');const container=field(grid,'Containerpoort',8080,'number');
  const domain=field(grid,'Stack-URL (optioneel)','');const exposure=selectInput(grid,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],'internal');const publish=field(form,'Externe publicatie bevestigen','','checkbox');
  const selection = node('dl', undefined, 'stack-selection');
  preview.insertBefore(selection, previewBody);
  function showSelection() {
    selection.replaceChildren(...[
      ['Stack', name.value.trim()],
      ['Host', server.selectedOptions[0]?.textContent],
      ['Bestand', path.value.trim()],
      ['URL', domain.value.trim()],
    ].flatMap(([label, value]) => [node('dt', label), node('dd', value || '—')]));
  }
  form.addEventListener('input', showSelection);
  form.addEventListener('change', showSelection);
  const profileFields = node('fieldset');
  profileFields.hidden = true;
  const dashboard = field(grid, 'Alleen AgentOS-dashboard op Test met een nieuw datavolume', '', 'checkbox');
  dashboard.closest('.field').hidden = true;
  let canDeployDashboard = false;
  const updateDashboard = () => {
    const target = options.servers.find(item => item.id === server.value);
    const allowed = canDeployDashboard && target?.environment === 'test' && me.actor.role === 'admin';
    dashboard.closest('.field').hidden = !allowed;
    if (!allowed) dashboard.checked = false;
    container.disabled = dashboard.checked;
    profileFields.hidden = dashboard.checked || !profileFields.querySelector('input');
  };
  server.addEventListener('change', updateDashboard);
  dashboard.addEventListener('change', updateDashboard);
  const updateComposeProfiles = (profiles, selected) => {
    profileFields.replaceChildren(node('legend', 'Compose-profielen'));
    for (const profile of profiles) {
      const input = field(profileFields, profile.name+' · '+profile.services.join(', '), '', 'checkbox');
      input.value = profile.name;
      input.checked = selected.includes(profile.name);
    }
    updateDashboard();
  };
  const routingHint = node('p', undefined, 'muted');
  const firewallHint = node('p', undefined, 'muted');
  routingHint.id = domain.id+'-help';
  domain.setAttribute('aria-describedby', routingHint.id);
  const routingSettingsLink = routeLink('settings/routing', 'Domeinroutering openen', 'text-link');
  routingSettingsLink.target = '_blank';
  routingSettingsLink.rel = 'noopener';
  const updateRouting = () => {
    const selected = options.servers.find(item => item.id === server.value);
    const routing = options.routingByEnvironment?.[selected?.environment] || options.routing;
    domain.placeholder = 'app.'+(routing?.baseDomain || 'apps.jouwdomein.nl');
    const routingEnabled = Boolean(routing?.enabled);
    exposure.options[1].disabled = !routingEnabled || !routing?.allowExternal;
    if (exposure.options[1].disabled) { exposure.value = 'internal'; publish.checked = false; }
    else if (routing.externalOnly) { exposure.value = 'external'; }
    routingHint.textContent = routing?.internalTest
      ? 'Test vereist een interne HTTPS-naam. Bij een bevestigde verhuizing naar Productie wordt dezelfde naam extern bereikbaar.'
      : !routingEnabled
      ? 'Je kunt de URL alvast invullen. Stel domeinroutering in voor '+(vmEnvironmentLabels[selected?.environment] || 'deze omgeving')+' voordat je de stack aanmaakt.'
      : 'Vul een hostnaam of HTTPS-URL in onder '+routing.baseDomain+'. Olympra geeft het resulterende adres door als OLYMPRA_APP_URL.';
    routingSettingsLink.hidden = routingEnabled || me.actor.role !== 'admin';
    firewallHint.hidden = !routingEnabled;
    firewallHint.textContent = firewallRuleText({source:routing?.traefikHost,destination:selected?.host})+' De gekozen hostpoort staat na het aanmaken op de stackpagina.';
  };
  server.addEventListener('change', updateRouting);
  updateRouting();
  const resourceFields = node('div');
  const budget=stackResourceFields(resourceFields,{memoryMiB:Math.min(1536,catalog.maximum.memoryMiB),cpus:Math.min(2,catalog.maximum.cpus),pids:Math.min(384,catalog.maximum.pids)});
  const instructions=node('p','De resourcegrenzen gelden voor alle containers in deze stack samen.','muted');
  const download=button('Compose-sjabloon downloaden',async()=>{const result=await api('/stack-catalog/'+recipe.value+'/compose?databaseMode='+databaseMode.value);const url=URL.createObjectURL(new Blob([result.compose+'\n'],{type:'text/yaml'}));const link=node('a');link.href=url;link.download=result.filename;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);});download.hidden=true;form.append(download);
  const updateRecipe=()=>{const selected=catalog.profiles.find(item=>item.id===recipe.value);download.hidden=!selected;profile.disabled=Boolean(selected);buildPack.disabled=Boolean(selected);path.disabled=Boolean(selected);databaseMode.disabled=!selected?.database;if(selected){profile.value='';project.disabled=false;branch.disabled=false;buildPack.value='dockercompose';path.value='/docker-compose.yml';container.value=selected.port;if(!selected.database)databaseMode.value='none';else if(databaseMode.value==='none'||(databaseMode.value==='central'&&(!catalog.central.enabled||catalog.central.engine!==selected.database)))databaseMode.value='stack';instructions.textContent=selected.description+' Download het sjabloon en commit dit als docker-compose.yml naast je eigen HTTP-Dockerfile in GitLab. Geheimen worden automatisch ingevuld; migraties en applicatieconfiguratie horen bij je eigen code.';}else{databaseMode.value='none';instructions.textContent='Eigen configuratie: stel in iedere Compose-service mem_limit, memswap_limit, cpus en pids_limit in. De som moet binnen het stackbudget blijven.';}};
  const centralOption = [...databaseMode.options].find(option => option.value === 'central');
  const updateDatabase = () => {
    const selected = catalog.profiles.find(item => item.id === recipe.value);
    centralOption.disabled = !catalog.central.enabled || !selected?.database || selected.database !== catalog.central.engine;
    if (centralOption.disabled && databaseMode.value === 'central') databaseMode.value = selected?.database ? 'stack' : 'none';
  };
  recipe.addEventListener('change', () => { updateRecipe(); refreshRepositoryFields(); updateDatabase(); });
  updateDatabase();
  const loadProjects = button('GitLab-projecten ophalen',async()=>{const projects=await api('/stack-projects?ownerId='+owner.value);project.replaceChildren();projects.forEach(item=>{const option=node('option',item.name);option.value=String(item.id);project.append(option);});});
  form.append(loadProjects);
  const refreshRepositoryFields = () => {
    const hasUrl = Boolean(repositoryUrl.value.trim());
    repositoryToken.closest('.field').hidden = !/^https:\/\/github\.com\//i.test(repositoryUrl.value.trim());
    project.closest('.field').hidden = hasUrl;
    loadProjects.hidden = hasUrl;
    profile.disabled = hasUrl || Boolean(recipe.value);
  };
  repositoryUrl.addEventListener('input', refreshRepositoryFields);
  profile.addEventListener('change', () => { repositoryUrl.disabled = Boolean(profile.value); });
  refreshRepositoryFields();
  profile.addEventListener('change',()=>{const selected=options.profiles.find(item=>item.id===profile.value);for(const input of [project,branch,buildPack,path])input.disabled=Boolean(selected);if(selected){project.replaceChildren();const option=node('option','Standaardprofiel · project '+selected.project);option.value=String(selected.project);project.append(option);branch.value=selected.branch;buildPack.value=selected.buildPack;path.value=selected.path;}});
  buildPack.addEventListener('change',()=>{path.value=buildPack.value==='dockercompose'?'/docker-compose.yml':'/Dockerfile';});
  const repositoryPayload = () => {
    const url = repositoryUrl.value.trim();
    const source = url ? {repositoryUrl:url, ...(!repositoryToken.closest('.field').hidden ? {repositoryToken:repositoryToken.value} : {})}
      : (project.value ? {project:Number(project.value)} : {});
    const enteredDomain = domain.value.trim();
    const hostname = enteredDomain.match(/^https:\/\/([a-z0-9.-]+)\/?$/i)?.[1] ?? enteredDomain;
    const composeProfiles = dashboard.checked ? [] : [...profileFields.querySelectorAll('input:checked')].map(input => input.value);
    return {...source,serverId:server.value,ownerId:Number(owner.value),name:name.value,branch:branch.value,buildPack:buildPack.value,path:path.value,profile:profile.value || null,domain:hostname||null,exposure:exposure.value,publish:publish.checked,catalog:recipe.value || null,databaseMode:databaseMode.value,resources:budget(),containerPort:Number(container.value),composeProfiles,agentosDashboard:dashboard.checked};
  };
  let previewRevision = 0;
  let previewCommit;
  let previewValidationError;
  let previewSource;
  let currentStep = 0;
  let editedContainerPort = false;
  container.addEventListener('input', () => { editedContainerPort = true; });
  const resetPreview = () => {
    previewRevision++;
    previewCommit = undefined;
    previewValidationError = undefined;
    previewBody.replaceChildren(node('p', currentStep === 0
      ? 'Kies een repository en branch om de buildbestanden op te halen.'
      : 'Lees het gekozen bestand uit om de voorvertoning te actualiseren.', 'muted'));
  };
  form.addEventListener('input', resetPreview);
  form.addEventListener('change', resetPreview);
  resetPreview();
  const readPreview = async () => {
    if (!path.value.trim()) {
      previewBody.replaceChildren(node('p', 'Kies een gevonden buildbestand of voer het pad in de repository in.', 'monitoring-warning'));
      path.focus();
      return false;
    }
    const revision = previewRevision;
    const payload = repositoryPayload();
    const source = JSON.stringify([payload.repositoryUrl, payload.project, payload.ownerId, payload.branch, payload.profile, payload.buildPack, payload.path]);
    if (source !== previewSource) {
      payload.composeProfiles = [];
      payload.agentosDashboard = false;
      dashboard.checked = false;
    }
    previewCommit = undefined;
    previewBody.replaceChildren(node('p', 'Bestand ophalen…', 'muted'));
    try {
      const plan = await api('/stacks/repository-preview', 'POST', payload);
      if (revision !== previewRevision || !preview.isConnected) return false;
      previewCommit = plan.commit;
      previewValidationError = plan.validationError;
      previewSource = source;
      canDeployDashboard = Boolean(plan.agentosDashboard);
      updateComposeProfiles(plan.composeProfiles || [], payload.composeProfiles);
      previewBody.replaceChildren(node('p', plan.path+' · '+plan.commit.slice(0, 12), 'muted'));
      if (plan.validationError) {
        previewBody.append(node('p', plan.validationError, 'warning'));
      }
      if (payload.agentosDashboard) {
        container.value = String(plan.containerPort);
        previewBody.append(node('p', 'Testuitrol van het dashboard met een nieuw datavolume op /data. De overige Compose-services starten niet.', 'muted'));
      }
      const repoName = repositoryUrl.value.trim().replace(/\/+$/, '').split('/').pop().replace(/\.git$/i, '');
      if (!name.value.trim()) {
        const suggestedName = [plan.composeName, repoName]
          .filter(value => value)
          .map(value => value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^[^a-z]+/, '').slice(0, 40).replace(/-+$/, ''))
          .find(Boolean);
        if (suggestedName) name.value = suggestedName;
      }
      if (plan.buildPack === 'dockercompose' && !payload.agentosDashboard) {
        const ports = plan.containerPorts || [];
        if (ports.length === 1 && !editedContainerPort && !recipe.value && !profile.value) {
          container.value = String(ports[0]);
        }
        previewBody.append(table(['Service','Image of build','Configuratie'], plan.services.map(service => [
          service.name, [service.image, service.build ? 'Build uit repository' : null].filter(Boolean).join(' · ') || 'Wordt ingevuld bij uitrol',
          [service.portMappings ? service.portMappings+' poortkoppeling(en)' : null, service.mounts ? service.mounts+' mount(s)' : null,
            service.envFile ? 'Omgevingsbestand nodig' : null, service.optional ? (service.active ? 'Profiel ingeschakeld' : 'Optioneel profiel uitgeschakeld') : null,
            service.databaseEngine === 'pgsql' ? 'PostgreSQL' : service.databaseEngine === 'mysql' ? 'MySQL / MariaDB' : null].filter(Boolean).join(' · ') || '—',
        ])));
        if (plan.includesOtherFiles) previewBody.append(node('p', 'Dit bestand verwijst naar andere Compose-bestanden. Alleen de gekozen bron staat in dit overzicht.', 'muted'));
        for (const database of plan.databases || []) {
          const engine = database.engine === 'pgsql' ? 'PostgreSQL' : 'MySQL / MariaDB';
          const consumers = database.consumers.map(item => item.service+' via '+item.variables.join(', '));
          previewBody.append(node('p', engine+' · '+database.service+(consumers.length ? ' → '+consumers.join(' · ') : ' · Geen directe verbinding gevonden'), 'muted'));
          if (database.centralPlan?.possible) {
            const changes = Object.entries(database.centralPlan.consumers).map(([service, keys]) => service+' via '+keys.join(', '));
            previewBody.append(node('p', 'Centrale PostgreSQL-voorvertoning: '+database.service+' vervalt, '+changes.join(' · ')+' krijgt de centrale verbinding. Dit plan wordt nog niet uitgerold.', 'muted'));
          } else if (database.centralPlan?.reason) {
            previewBody.append(node('p', database.centralPlan.reason, 'muted'));
          }
        }
        if (ports.length > 1) previewBody.append(node('p', 'Kies de containerpoort van je webapp. Compose bevat '+ports.join(', ')+'.', 'muted'));
      } else if (plan.baseImages) {
        previewBody.append(node('p', 'Basisimages '+(plan.baseImages.join(', ') || 'worden bepaald bij de build'), 'muted'));
      }
      const database = ({none:'Compose bepaalt welke databases draaien', stack:'Database binnen de stack', central:'Centrale database'})[plan.databaseMode];
      previewBody.append(node('h3','Instellingen voor uitrol'),
        node('p','Containerpoort '+container.value+' · hostpoort wordt automatisch gekozen'),
        node('p', plan.resources.memoryMiB+' MiB RAM · '+plan.resources.cpus+' vCPU · '+plan.resources.pids+' processen'),
        node('p', database),
        node('p','Het overzicht toont de bron en je Olympra-instellingen. De uitrol controleert of het bestand aan de gekozen instellingen voldoet.', 'muted'));
      return true;
    } catch (error) {
      if (revision === previewRevision && preview.isConnected) previewBody.replaceChildren(node('p', error.message, 'monitoring-warning'));
      return false;
    }
  };
  const createStack = async () => {
    if (!previewCommit && !await readPreview()) return;
    if (previewValidationError) {
      notice('Los de Compose-afwijzing in de voorvertoning op voordat je de stack aanmaakt.');
      return;
    }
    const result=await api('/stacks','POST',{...repositoryPayload(), ...(previewCommit ? {previewCommit} : {})});
    repositoryToken.value = '';
    await navigate('stack/'+result.id);
  };
  const detected = selectInput(steps[1], 'Gevonden buildbestanden', [['', 'Pad handmatig invullen']], '');
  detected.addEventListener('change', () => {
    const option = detected.selectedOptions[0];
    if (option.value) {
      buildPack.value = option.dataset.buildPack;
      path.value = option.value;
      showSelection();
    }
  });
  let discoveredSource;
  const findFiles = async () => {
    const revision = previewRevision;
    const payload = repositoryPayload();
    const source = JSON.stringify([payload.repositoryUrl, payload.project, payload.ownerId, payload.branch, payload.profile]);
    previewBody.replaceChildren(node('p', 'Repositorybestanden ophalen…', 'muted'));
    try {
      const {files, recommendedPath} = await api('/stacks/repository-files', 'POST', {...payload, path: '/Dockerfile', domain: null, exposure: 'internal', publish: false, composeProfiles: [], agentosDashboard: false});
      if (!form.isConnected || revision !== previewRevision) return false;
      detected.replaceChildren(append(node('option', 'Pad handmatig invullen')));
      detected.options[0].value = '';
      for (const file of files) {
        const option = node('option', file.path+(file.validationError ? ' · afgewezen' : ''));
        option.value = file.path;
        option.dataset.buildPack = file.buildPack;
        detected.append(option);
      }
      if (!profile.value && !recipe.value && (source !== discoveredSource || !path.value)) {
        const selected = files.find(file => file.path === recommendedPath);
        detected.value = selected?.path || '';
        if (selected) buildPack.value = selected.buildPack;
        path.value = selected?.path || '';
      } else {
        detected.value = files.some(file => file.path === path.value) ? path.value : '';
      }
      discoveredSource = source;
      detected.disabled = Boolean(profile.value || recipe.value);
      previewBody.replaceChildren(node('p', files.length ? 'Olympra heeft de bestanden op geschiktheid voor deze deploymentomgeving gecontroleerd.'
        : 'Geen buildbestand in de hoofdmap gevonden. Vul zelf het pad in.', 'muted'));
      if (files.length) {
        if (!recommendedPath) previewBody.append(node('p', 'Kies een gevonden buildbestand in de keuzelijst om het uit te lezen.', 'muted'));
        previewBody.append(table(['Buildbestand', 'Beoordeling'], files.map(file => [
          file.path, file.validationError || (file.path === recommendedPath ? 'Voorgesteld' : 'Geschikt'),
        ])));
      }
      return true;
    } catch (error) {
      if (form.isConnected && revision === previewRevision) previewBody.replaceChildren(node('p', error.message, 'monitoring-warning'));
      return false;
    }
  };
  const moveFields = (step, fields) => steps[step].querySelector('.grid').append(...fields.map(field => field.closest('.field')));
  moveFields(0, [repositoryUrl, repositoryToken, owner, profile, project, branch]);
  moveFields(1, [buildPack, path]);
  moveFields(2, [name, server, recipe, databaseMode, container, domain, exposure, publish, dashboard]);
  domain.closest('.field').append(routingHint, firewallHint, routingSettingsLink);
  steps[0].append(loadProjects);
  steps[2].append(profileFields, node('p', 'Voor een centrale database kies je een passend catalogusprofiel en een geteste centrale koppeling. Bij eigen Compose-configuratie bepaalt het bestand welke databases starten.', 'muted'),
    resourceFields, instructions, download);
  steps[3].append(node('p', 'Controleer rechts welke services en uitrolinstellingen je hebt gekozen.', 'muted'));
  const navigation = node('div', undefined, 'form-actions repository-navigation');
  const back = button('Vorige', () => showStep(currentStep - 1));
  const next = button('Volgende', async () => {
    if (currentStep === 3) { await createStack(); return; }
    if (currentStep === 0) {
      if (!await findFiles()) return;
      showStep(1);
      if (detected.value && !detected.disabled && await readPreview()) showStep(2);
      return;
    }
    if (await readPreview()) showStep(currentStep + 1);
  }, 'primary');
  navigation.append(back, next);
  form.append(progress, ...steps, navigation);
  grid.remove();
  function showStep(index, focus = true) {
    showSelection();
    currentStep = index;
    steps.forEach((step, position) => { step.hidden = position !== index; });
    stepItems.forEach((item, position) => {
      if (position === index) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    back.hidden = index === 0;
    next.textContent = ['Bestanden zoeken', 'Bestand uitlezen', 'Controleren', 'Stack aanmaken'][index];
    if (focus) steps[index].querySelector('h3').focus();
  }
  showStep(0, false);
}
function appendStackUpdatePanel(list, environment, stacks) {
  const updates = node('div');
  const results = node('div');
  updates.append(
    node('p', 'Kies een omgeving en controleer de repositorybranches op nieuwe commits.', 'muted'),
    button('Repositorycommits controleren', async () => {
      const targetEnvironment = environment.value;
      if (!targetEnvironment) {
        results.replaceChildren(node('p', 'Kies eerst Test, Acceptatie of Productie.', 'muted'));
        return;
      }
      const candidates = stacks.filter(stack => stack.environment === targetEnvironment && canCheckStackUpdate(stack));
      results.replaceChildren(node('p', 'Repositorycommits voor '+targetEnvironment+' controleren…', 'muted'));
      const choices = [];
      const rows = [];
      for (const stack of candidates) {
        if (environment.value !== targetEnvironment) return;
        try {
          const update = await getStackUpdate(stack.id, {force: true});
          if (!list.isConnected || environment.value !== targetEnvironment) return;
          const selection = node('input');
          selection.type = 'checkbox';
          selection.setAttribute('aria-label', 'Update voor '+stack.name+' selecteren');
          const eligible = update.available && !update.validationError;
          const status = node('span', update.validationError || (update.available ? 'Update beschikbaar' : 'Branch gelijk aan deployment'));
          const compose = update.compose
            ? update.compose.path + (update.compose.changed ? ' · Gewijzigd' : ' · Ongewijzigd')
            : '';
          if (eligible) choices.push({stack, expectedCommit: update.candidate, selection, status});
          rows.push([stack.name, update.deployed, update.candidate, compose, status, eligible ? selection : '']);
        } catch (error) {
          if (error.name === 'AbortError') return;
          rows.push([stack.name, '', '', '', error.message, '']);
        }
      }
      if (environment.value !== targetEnvironment) return;
      results.replaceChildren(rows.length ? table(['Stack', 'Uitgerolde commit', 'Branchcommit', 'Compose', 'Status', 'Selectie'], rows) : node('p', 'Geen repositorystacks beschikbaar voor updatecontrole in '+targetEnvironment+'.', 'muted'));
      if (!choices.length) return;
      const selectAll = field(results, 'Alle beschikbare updates selecteren', '', 'checkbox');
      selectAll.addEventListener('change', () => {
        for (const choice of choices) {
          if (!choice.selection.disabled) choice.selection.checked = selectAll.checked;
        }
      });
      for (const choice of choices) {
        choice.selection.addEventListener('change', () => {
          selectAll.checked = choices.every(item => item.selection.checked || item.selection.disabled);
        });
      }
      results.append(button('Geselecteerde updates inplannen', async () => {
        const selected = choices.filter(choice => choice.selection.checked && !choice.selection.disabled);
        if (!selected.length || !confirm(selected.length+' stackupdate(s) inplannen voor '+targetEnvironment+'?')) return;
        for (const {stack, expectedCommit, selection, status} of selected) {
          try {
            await api('/stacks/'+stack.id+'/actions', 'POST', {action: 'deploy', expectedCommit, environment: targetEnvironment});
            selection.checked = false;
            selection.disabled = true;
            status.textContent = 'Deployment ingepland';
          } catch (error) {
            if (error.name === 'AbortError') return;
            status.textContent = error.message;
          }
        }
        selectAll.disabled = choices.every(choice => choice.selection.disabled);
      }, 'primary'));
    }),
    results,
  );
  environment.addEventListener('change', () => results.replaceChildren());
  list.append(updates);
}

function stackServiceNames(stack) {
  const direct = ['compose','image'].includes(stack.source);
  const images = direct ? stack.images : stack.release?.observedImages || stack.release?.declaredImages;
  const names = [...new Set((images || []).map(image=>image.service).filter(Boolean))];
  if (!direct && !names.length) names.push('app');
  return names;
}

// Check only while sensitive content is open. Never send content across tabs.
function watchStackAccess(dialog, id) {
  const events = new AbortController();
  const channel = typeof BroadcastChannel === 'function'
    ? new BroadcastChannel('olympra-access-'+me.actor.id+'-'+id) : null;
  let timer, request;
  function mask() {
    dialog.inert = true;
    dialog.style.visibility = 'hidden';
  }
  function stop() {
    clearTimeout(timer);
    events.abort();
    channel?.close();
  }
  function dismiss(reason, broadcast = false) {
    if (!dialog.open || !dialog.isConnected) return;
    if (broadcast) channel?.postMessage('revoked');
    dialog.close();
    stop();
    clear('Stack opnieuw laden…', '', 'stacks');
    notice(reason);
    if (!redirectingToLogin) void renderRoute();
  }
  const revoked = 'Beheerrecht vervallen. Het venster is gesloten.';
  const unavailable = 'Beheerrecht niet te controleren. Het venster is gesloten.';
  if (channel) channel.onmessage = event => {
    if (event.data === 'revoked') dismiss(revoked);
  };
  async function check() {
    if (!dialog.open || !dialog.isConnected || events.signal.aborted) return;
    clearTimeout(timer);
    request?.abort();
    const current = request = new AbortController();
    try {
      const result = await api('/stacks/'+id+'/management-check','GET',undefined,
        {signal:AbortSignal.any([current.signal, events.signal, AbortSignal.timeout(3000)])});
      if (current.signal.aborted || events.signal.aborted || !dialog.open) return;
      if (result?.allowed !== true) return dismiss(revoked, true);
      if (!document.hidden && dialog.inert) {
        dialog.style.removeProperty('visibility');
        dialog.inert = false;
        (dialog.querySelector('.xterm-helper-textarea') || dialog).focus({preventScroll:true});
      }
    } catch (error) {
      if (current.signal.aborted || events.signal.aborted) return;
      const denied = [401,403,404,409].includes(error.status);
      return dismiss(denied ? revoked : unavailable, denied);
    }
    timer = setTimeout(check, 400);
  }
  const options = {signal:events.signal};
  dialog.addEventListener('close', stop, {once:true});
  window.addEventListener('pagehide', () => dialog.close(), options);
  window.addEventListener('offline', () => dismiss(unavailable), options);
  document.addEventListener('visibilitychange', () => {
    // Mask synchronously. An answer from before the tab switch cannot unlock it.
    mask();
    void check();
  }, options);
  if (document.hidden) mask();
  void check();
}

function openStackCode(stack) {
  const dialog = node('dialog',undefined,'kuma-dialog stack-log-dialog stack-code');
  dialog.setAttribute('aria-label','Code van '+stack.name);
  const heading = node('div',undefined,'section-heading stack-log-heading');
  heading.append(node('h2',stack.name+' · Code'),button('Sluiten',()=>dialog.close()));
  const bar = node('div',undefined,'code-bar');
  const names = stackServiceNames(stack);
  const preferred = names.find(n=>/^(api|app|web|entry)$/i.test(n)) || names[0];
  const choice = selectInput(bar,'Container',names.map(n=>[n,n]),preferred);
  const filter = field(bar,'Filter in deze map','','search');
  filter.placeholder = 'Bestand of map';
  const tree = node('nav',undefined,'code-list');
  tree.setAttribute('aria-label','Bestanden');
  const preview = node('div',undefined,'code-preview');
  const layout = append(node('div',undefined,'code-layout'),tree,preview);
  const location = node('strong','/','code-path');
  const status = node('span','','muted');
  status.setAttribute('role','status');
  const footer = append(node('div',undefined,'code-footer'),location,status);
  let folder = '', file = '', entries = [], view, timer, generation = 0;
  const parent = button('↑ Omhoog',()=>load(folder.split('/').slice(0,-1).join('/')));
  const refresh = button('Vernieuwen',()=>load(file || folder,!!file));
  bar.append(refresh);
  function clearPreview(message) {
    view?.dispose();
    view = null;
    preview.replaceChildren(node('p',message,'muted'));
  }
  function renderFiles() {
    tree.replaceChildren();
    if (folder) tree.append(parent);
    const matches = entries.filter(row=>row.name.toLowerCase().includes(filter.value.toLowerCase()));
    for (const row of matches) {
      const path = [folder,row.name].filter(Boolean).join('/');
      const dir = row.type === 'dir';
      const item = button((dir?'▸ ':'')+row.name,()=>load(path,!dir));
      item.title = row.name;
      item.setAttribute('aria-label',(dir?'Map ':'Bestand ')+row.name);
      if (file === path) item.setAttribute('aria-current','true');
      tree.append(item);
    }
    if (!matches.length) tree.append(node('p',entries.length?'Geen resultaten.':'Geen leesbare codebestanden.','muted'));
  }
  async function load(path, isFile=false, background=false) {
    clearTimeout(timer);
    const version = ++generation;
    if (!isFile) {
      folder = path;
      filter.value = '';
      entries = [];
      tree.replaceChildren();
      if (folder) tree.append(parent);
    }
    file = isFile ? path : '';
    location.textContent = '/'+path;
    if (!background) {
      clearPreview('Laden…');
      status.textContent = 'Container lezen…';
    }
    try {
      if (!choice.value) throw new Error('Geen container beschikbaar.');
      const data = await api('/stacks/'+stack.id+'/code','POST',{service:choice.value,path});
      if (generation !== version || !dialog.open) return;
      if (!isFile && Array.isArray(data.entries)) {
        entries = data.entries;
        renderFiles();
        tree.scrollTop = 0;
        clearPreview('Kies een bestand om de gedeployde code te lezen.');
        status.textContent = 'Alleen lezen · '+entries.length+(entries.length === 1?' item':' items');
        return;
      }
      if (!isFile || typeof data.content !== 'string') throw new Error('De inhoud is gewijzigd. Open de map opnieuw.');
      if (view) view.refresh(data.content);
      else {
        const {showCode} = await import('./code.js');
        if (generation !== version || !dialog.open) return;
        preview.replaceChildren();
        view = showCode(preview,path,data.content);
        for (const item of tree.querySelectorAll('button')) {
          if (item.title === path.split('/').pop()) item.setAttribute('aria-current','true');
          else item.removeAttribute('aria-current');
        }
      }
      status.textContent = 'Alleen lezen · elke 15 s · '+new Date().toLocaleTimeString('nl-NL');
      timer = setTimeout(()=>load(path,true,true),15000);
    } catch (error) {
      if (generation !== version || !dialog.open) return;
      entries = [];
      tree.replaceChildren();
      if (folder) tree.append(parent);
      file = '';
      clearPreview(error.status === 404 ? 'Deze stack is niet meer beschikbaar.' : error.message);
      status.textContent = 'Code niet beschikbaar';
    }
  }
  choice.onchange = ()=>load('');
  filter.oninput = renderFiles;
  const styles = node('link');
  styles.rel='stylesheet';
  styles.href='/js/code.css';
  dialog.append(styles,heading,bar,footer,layout);
  root.append(dialog);
  const observer = new MutationObserver(()=>{if (!dialog.isConnected) dialog.close();});
  observer.observe(root,{childList:true});
  dialog.addEventListener('close',()=>{
    generation++;
    observer.disconnect();
    clearTimeout(timer);
    view?.dispose();
    dialog.remove();
  },{once:true});
  dialog.showModal();
  watchStackAccess(dialog, stack.id);
  load('');
}

function openStackTerminal(stack) {
  const url = '/stacks/'+stack.id;
  const dialog = node('dialog',undefined,'kuma-dialog stack-log-dialog stack-terminal');
  dialog.setAttribute('aria-label','Terminal van '+stack.name);
  const environment = vmEnvironmentLabels[stack.environment] || stack.environment;
  const heading = node('div', undefined, 'section-heading stack-log-heading');
  heading.append(node('h2',stack.name+' · '+environment),button('Sluiten',()=>dialog.close()));
  const screen = node('div',undefined,'stack-terminal-screen');
  const output = node('pre');
  output.setAttribute('role','log');
  output.tabIndex = 0;
  screen.append(output);
  const info = node('p','Beheer-CLI · Opdrachten gelden alleen voor deze stack.','muted');
  info.setAttribute('role','status');
  const form = node('form',undefined,'stack-terminal-form');
  const input = field(form,stack.name+' ›','');
  input.autocomplete = 'off';
  input.spellcheck = false;
  input.maxLength = 150;
  const run = button('Uitvoeren',()=>form.requestSubmit(),'primary');
  form.append(run);
  const direct = ['compose','image'].includes(stack.source);
  const names = stackServiceNames(stack);
  const shellBar = node('div',undefined,'stack-terminal-form');
  const choice = selectInput(shellBar,'Container',names.map(name=>[name,name]),names[0]);
  const actions = ['start','stop','restart',...(!stack.promotedProduction ? ['deploy'] : [])];
  const help = ['status   services   jobs   '+(direct?'logs <service>':'logs'),
    actions.join('   ')+'   clear   exit', 'Gebruik shell <service> voor een interactieve /bin/sh.'].join('\n');
  const write = text => {
    output.textContent = (output.textContent+text+'\n').slice(-100000);
    output.scrollTop = output.scrollHeight;
  };
  let session, dispose, busy = false;
  function disconnect(message) {
    const active = session;
    session = null;
    dispose?.();
    dispose = null;
    if (active) api(active,'POST',{close:true}).catch(()=>{});
    screen.replaceChildren(output);
    form.hidden = shellBar.hidden = false;
    info.textContent = 'Beheer-CLI · Opdrachten gelden alleen voor deze stack.';
    if (message) write(message);
    input.focus();
  }
  async function connect(service) {
    if (!names.includes(service)) return write('Kies een service: '+names.join(', '));
    if (!confirm('Shell openen in '+stack.name+' / '+service+' ('+environment+')? Je kunt applicatiegeheimen lezen en bestanden wijzigen. Na 5 minuten inactiviteit of maximaal 15 minuten sluit de verbinding.')) return;
    const {attachTerminal} = await import('./terminal.js');
    if (!dialog.open || !dialog.isConnected) return;
    const result = await api(url+'/terminal','POST',{service});
    session = url+'/terminal/'+result.session;
    if (!dialog.open || !dialog.isConnected) return disconnect();
    form.hidden = shellBar.hidden = true;
    info.textContent = 'Containershell · '+service+' · UID 65534 · Typ exit om terug te keren.';
    const host = node('div',undefined,'stack-terminal-pty');
    screen.replaceChildren(host);
    try {
      dispose = attachTerminal(host, payload=>api(session,'POST',payload), disconnect);
    } catch (error) {
      disconnect('Terminal kon niet worden geopend.');
    }
  }
  const open = button('Shell openen',()=>execute('shell '+choice.value));
  shellBar.append(open);
  async function execute(line) {
    if (busy || session || !line) return;
    const [cmd,arg,extra] = line.split(/\s+/);
    if (extra || (arg && !['logs','shell'].includes(cmd))) return write(help);
    busy = run.disabled = input.disabled = open.disabled = true;
    try {
      if (cmd === 'exit') return dialog.close();
      if (cmd === 'clear') { output.textContent=''; return; }
      if (cmd === 'help') return write(help);
      if (cmd === 'services') return write(names.join('\n') || 'Geen services.');
      if (cmd === 'shell') return await connect(arg || choice.value);
      if (cmd === 'logs') {
        if (direct && !names.includes(arg)) return write('Gebruik logs <service>. Kies uit '+names.join(', '));
        if (!direct && arg) return write('Gebruik logs voor het applicatielog.');
        return write((await api(url+'/logs'+(direct?'?service='+encodeURIComponent(arg):''))).logs || 'Nog geen logs.');
      }
      if (cmd === 'status' || cmd === 'jobs') {
        const latest = await api(url);
        return write(cmd === 'status' ? stackStatusLabel(latest.status) :
          latest.jobs.map(job=>[job.created,job.action,job.state].join('  ')).join('\n') || 'Geen taken.');
      }
      if (!actions.includes(cmd)) return write('Onbekende opdracht. Typ help.');
      if (!confirm(cmd+' uitvoeren op '+stack.name+' ('+environment+')?')) return;
      await api(url+'/actions','POST',{action:cmd});
      write(cmd+' ingepland. Typ jobs om de voortgang te bekijken.');
    } catch (error) {
      if ([401,403,404].includes(error.status)) dialog.close();
      else write(error.message);
    } finally {
      busy = run.disabled = input.disabled = open.disabled = false;
      if (!session) input.focus();
    }
  }
  form.addEventListener('submit',event=>{
    event.preventDefault();
    const line = input.value.trim();
    input.value = '';
    void execute(line);
  });
  const styles = node('link');
  styles.rel='stylesheet';
  styles.href='/js/terminal.css';
  dialog.append(styles,heading,info,screen,form,shellBar);
  root.append(dialog);
  const observer = new MutationObserver(()=>{ if (!dialog.isConnected) dialog.close(); });
  observer.observe(root,{childList:true});
  dialog.addEventListener('close',()=>{observer.disconnect();disconnect();dialog.remove();},{once:true});
  dialog.showModal();
  watchStackAccess(dialog, stack.id);
  write(help);
  input.focus();
}

function stackDashboardHeader(stack, actions) {
  if (stack.canManage && !stack.maintenance && !stack.deleting) {
    actions.append(button('Code',()=>openStackCode(stack)),button('Terminal',()=>openStackTerminal(stack)));
  }
  const status = node('span',undefined,'stack-dashboard-status');
  function showStatus(value) {
    const label = stackStatusLabel(value);
    status.textContent = label;
    status.dataset.online = String(label === 'Online');
  }
  showStatus(stack.status);
  const metrics = node('dl',undefined,'stack-dashboard-metrics');
  const environment = vmEnvironmentLabels[stack.environment] || stack.environment;
  for (const [label, value] of [['Omgeving',environment],['Deploymenthost',stack.serverName],['Eigenaar',stack.owner],
    [stack.branch && !['image','compose'].includes(stack.source) ? 'Git-branch' : 'Services',
      stack.branch && !['image','compose'].includes(stack.source) ? stack.branch : String(stack.images?.length ?? 0)]]) {
    metrics.append(append(node('div'), node('dt',label), node('dd',value || '—')));
  }
  let link;
  if (typeof stack.url === 'string' && /^https?:\/\//i.test(stack.url)) {
    link = node('a','App openen','button');
    link.href = stack.url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.append(icon('external'));
    actions.prepend(link);
  }
  const header = append(node('section',undefined,'panel stack-dashboard-header'),
    append(node('div',undefined,'stack-detail-bar'), status, actions), metrics);
  header.dataset.stackId = stack.id;
  if (stack.error) header.append(node('p',stack.error,'monitoring-warning'));
  root.append(header);
  return showStatus;
}

function stackTaskList(jobs) {
  if (!jobs.length) return node('p', 'Er zijn nog geen taken.', 'muted');
  return append(node('div', undefined, 'stack-task-list stack-dashboard-tasks'), ...jobs.map(job => {
    const label = ({deploy:'Uitrollen','coolify:stop':'Stoppen','coolify:restart':'Herstarten','promote-image':'Test-image naar Productie','git-test-image':'Git-update op Test','registry-image':'Docker-image bijwerken'})[job.action] || job.action;
    return append(node('div', undefined, 'stack-task'),
      append(node('div', undefined, 'stack-task-heading'), node('strong', label), statusTag(job.state)),
      job.created ? node('small', new Date(job.created).toLocaleString('nl-NL'), 'muted') : null,
      job.error || job.message ? node('small', job.error || job.message, 'muted') : null);
  }));
}

async function stackAccessPanel(stack, parent, standalone = false) {
  if (!stack.canAssign || stack.maintenance || stack.deleting) return;
  const options = await api('/stack-options');
  const access = append(node('details', undefined, standalone ? 'panel' : ''),
    node('summary', 'Stackrechten instellen'),
    node('p', 'Eigenaar: '+stack.owner+'. De eigenaar en Super users behouden beheer. Serverrechten geven geen toegang tot deze stack.', 'muted'),
    node('p', 'Bekijken toont de stack en status. Beheren geeft ook toegang tot acties en logs. Het hoogste persoonlijke of groepsrecht geldt.', 'muted'));
  const choices = [['','Geen extra toegang'],['view','Bekijken'],['manage','Beheren']];
  const grid = node('div', undefined, 'grid');
  const users = options.owners.filter(user => user.id !== stack.ownerId && !user.superUser)
    .map(user => ({id:user.id, input:selectInput(grid,user.name,choices,stack.access?.[user.id] || '')}));
  const groups = options.groups.map(name => ({name, input:selectInput(grid,'Groep · '+groupLabel(name),choices,stack.groupAccess?.[name] || '')}));
  access.append(grid);
  if (!users.length && !groups.length) {
    access.append(node('p','Er zijn geen andere actieve gebruikers of groepen om toegang te geven.','muted'));
  } else {
    access.append(button('Stackrechten opslaan', async () => {
      await api('/stacks/'+stack.id+'/access','PUT',{
        access:users.filter(item=>item.input.value).map(item=>({userId:item.id,role:item.input.value})),
        groups:groups.filter(item=>item.input.value).map(item=>({name:item.name,role:item.input.value})),
      });
      notice('Stackrechten opgeslagen.');
    }));
  }
  parent.append(access);
}

function stackNavigation(views, icons, onSelect) {
  const navigation = node('div', undefined, 'stack-view-navigation stack-page-tabs');
  navigation.setAttribute('role', 'group');
  navigation.setAttribute('aria-label', 'Stackweergave');
  const viewButtons = views.map(({label}, index) => {const control=button(label,()=>showView(index),'stack-tab');control.prepend(icon(icons[index]));return control;});
  function showView(selected) {
    onSelect(selected);
    views.forEach(({content}, index) => {
      content.hidden = index !== selected;
      viewButtons[index].setAttribute('aria-pressed', String(index === selected));
    });
  }
  navigation.append(...viewButtons);
  return {navigation, viewButtons, showView};
}

// Retry only a failed read, never a deployment, shell or other user action.
function retryStackRead(id) {
  const token = renderToken;
  const events = new AbortController();
  const retry = () => {
    events.abort();
    clearTimeout(timer);
    if (token === renderToken && location.hash === '#stack/'+id && !redirectingToLogin) void renderRoute();
  };
  const timer = setTimeout(retry, 4000);
  window.addEventListener('online', retry, {once:true, signal:events.signal});
  root.append(button('Opnieuw proberen', retry));
}

function openWahaQr(id, service) {
  const line = service === 'waha-prive' ? 'WhatsApp privé' : 'WhatsApp Business';
  const dialog = node('dialog', undefined, 'kuma-dialog group-dialog waha-qr');
  const message = node('p', 'Verbinding met WAHA controleren…');
  message.setAttribute('role', 'status');
  const image = node('img');
  image.alt = 'QR-code voor ' + line;
  image.hidden = true;
  const title = line + ' koppelen';
  dialog.setAttribute('aria-label', title);
  dialog.append(node('h2', title), message, image, button('Sluiten', () => dialog.close()));
  root.append(dialog);
  dialog.showModal();
  const controller = new AbortController();
  let timer;
  function hideCode() {
    image.hidden = true;
    image.removeAttribute('src');
  }
  function close() {
    clearTimeout(timer);
    controller.abort();
    hideCode();
    dialog.remove();
  }
  dialog.addEventListener('close', close, {once:true});
  window.addEventListener('pagehide', close, {signal:controller.signal});
  window.addEventListener('hashchange', close, {signal:controller.signal});
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) dialog.close();
  }, {signal:controller.signal});
  const expires = Date.now() + 300000;
  async function refresh() {
    if (!dialog.isConnected || !dialog.open) return close();
    if (Date.now() >= expires) return dialog.close();
    try {
      const result = await api('/stacks/'+id+'/waha-qr', 'POST', {service}, {signal:controller.signal});
      if (!dialog.isConnected || !dialog.open) return close();
      if (result.status === 'SCAN_QR_CODE' && result.png) {
        message.textContent = 'Kies op je telefoon Gekoppelde apparaten → Een apparaat koppelen. Scan de code en deel hem met niemand.';
        image.src = 'data:image/png;base64,' + result.png;
        image.hidden = false;
      } else {
        hideCode();
        if (result.status === 'WORKING') {
          message.textContent = line + ' is gekoppeld.';
          return;
        }
        if (result.status !== 'STARTING') {
          message.textContent = 'De sessie is gestopt. Controleer WAHA en open dit venster opnieuw.';
          return;
        }
        message.textContent = line + ' start op…';
      }
      timer = setTimeout(refresh, 10000);
    } catch {
      hideCode();
      message.textContent = 'Geen QR-code ontvangen. Controleer de stack en open dit venster opnieuw.';
    }
  }
  void refresh();
}

async function stackPage(id, selectedView = 0) {
  const requestedView = selectedView;
  const previous = root.querySelector('.stack-dashboard-header')?.dataset.stackId;
  const token = renderToken;
  let data;
  try {
    data = await api('/stacks/'+id, 'GET', undefined, {signal:AbortSignal.timeout(6000)});
  } catch (error) {
    if (token !== renderToken || location.hash !== '#stack/'+id) return;
    if (error.name !== 'TimeoutError' && !(error instanceof TypeError) && ![502,503,504].includes(error.status)) throw error;
    clear('Verbinding onderbroken', 'Olympra probeert de stack automatisch opnieuw te laden.', 'stacks');
    retryStackRead(id);
    return;
  }
  clear(data.name,'','stacks');
  const pollStack = async () => {
    try {
      const latest = await api('/stacks/'+id);
      if (latest.canManage === data.canManage && latest.canAssign === data.canAssign) return latest;
      return void await stackPage(id, selectedView);
    } catch (error) {
      if (error.status !== 404) throw error;
      return void await navigate('stacks');
    }
  };
  if (previous !== String(id)) window.scrollTo(0,0);
  const back=data.canOpenServer?button('Stacks op '+data.serverName,()=>serverPage(data.serverId,'coolify'),'stack-back-link'):routeLink('stacks','Alle stacks','stack-back-link');
  back.prepend(icon('back'));root.append(append(node('div',undefined,'stack-page-back'),back));
  if (data.source === 'image' || data.source === 'compose') {
    const isRunning = (data.status || '').startsWith('running') && !data.status.includes('unhealthy');
    const actions = node('div', undefined, 'form-actions');
    const showStatus = stackDashboardHeader(data, actions);
    if (data.canManage && !data.maintenance && !data.deleting) {
      for (const [action, label] of [['deploy','Uitrollen'], ['start','Starten'], ['stop','Stoppen'], ['restart','Herstarten']]) {
        if (action !== 'deploy' && data.stage !== 'ready') continue;
        actions.append(button(label, async () => {
          if (action === 'stop' && !confirm('Deze stack stoppen?')) return;
          await api('/stacks/'+id+'/actions', 'POST', {action});
          await stackPage(id, selectedView);
        }, action === 'deploy' && data.stage !== 'ready' ? 'primary' : ''));
      }
    }
    actions.append(button('Status vernieuwen', () => stackPage(id, selectedView)));
    const services = panel(data.source === 'image' ? 'Docker-image' : 'Compose-services');
    function showServices(stack) {
      const body = node('div',undefined,'stack-dashboard-services');
      for (const {service, reference} of stack.images) {
        const digest = reference.match(/^(.+@sha256:)([a-f0-9]{64})$/i);
        const heading = node('div', undefined, 'stack-service-heading');
        heading.append(node('strong',service));
        if (stack.canManage && stack.stage === 'ready' && !stack.maintenance && !stack.deleting) {
          const logs = button('Logs', async () => {
            const load = async () => (await api('/stacks/'+id+'/logs?service='+encodeURIComponent(service))).logs;
            openStackLogs(id, data.name+' · '+service, await load(), load);
          }, 'stack-log-button');
          logs.setAttribute('aria-label','Logs van '+service);
          if (stack.canAssign && ['waha-zakelijk', 'waha-prive'].includes(service) && reference.startsWith('devlikeapro/waha@sha256:')) {
            const dashboard = node('a', 'WAHA-dashboard openen', 'button primary');
            dashboard.href = 'https://' + service + '.winkel-ispelen.nl/dashboard/';
            dashboard.target = '_blank';
            dashboard.rel = 'noopener noreferrer';
            dashboard.setAttribute('aria-label', 'WAHA-dashboard openen voor ' + service);
            heading.append(dashboard, button('QR-code openen', () => openWahaQr(id, service)));
          }
          heading.append(append(logs, icon('file')));
        }
        body.append(append(node('div'), heading, digest
        ? append(node('details', undefined, 'stack-image-digest'), node('summary', digest[1]+digest[2].slice(0, 12)+'…'), node('code', reference))
        : node('code', reference)));
      }
      const ports = Object.entries(stack.ports).map(([host,guest]) => host+' → '+guest);
      services.replaceChildren(services.querySelector('h2'), body, node('p',ports.join(' · ') || 'Geen hostpoorten','muted'));
    }
    showServices(data);
    const jobs = panel('Recente taken');
    const imageUpdates = node('div',undefined,'stack-view');
    const settings = node('div',undefined,'stack-view');
    let visibleJobs = data.jobs;
    let allJobs = false;
    const jobToggle = button('Alle taken tonen', () => {
      allJobs = !allJobs;
      showJobs();
    });
    const taskBody = node('div');
    function showJobs() {
      taskBody.replaceChildren(stackTaskList(allJobs ? visibleJobs : visibleJobs.slice(0,5)));
      jobToggle.textContent = allJobs ? 'Alleen recente taken tonen' : 'Alle taken tonen';
      jobToggle.setAttribute('aria-expanded',String(allJobs));
      jobToggle.hidden = visibleJobs.length <= 5;
    }
    jobs.append(taskBody,jobToggle);
    showJobs();
    const overview = append(node('div', undefined, 'stack-detail-columns stack-dashboard-grid'), services, jobs);
    const views = [{label:'Overzicht', content:overview}, {label:'Updates', content:imageUpdates}, {label:'Instellingen', content:settings}];
    const {navigation, viewButtons, showView} = stackNavigation(views, ['grid','layers','settings'], index => selectedView = index);
    viewButtons[1].hidden = !canCheckStackImages(data);
    viewButtons[2].hidden = true;
    showView(requestedView === 1 && !viewButtons[1].hidden ? 1 : 0);
    root.append(navigation, overview, imageUpdates, settings);
    const preview = node('div', undefined, 'stack-update');
    preview.hidden = true;
    overview.prepend(preview);
    addStackImageUpdates(imageUpdates, data, preview);
    if (data.canBuildImage && data.images.length && !data.maintenance) {
      const linked = data.images.some(image => data.imageRepositories?.[image.service]?.url);
      const build = append(node('details', undefined, 'panel'),
        node('summary', linked ? 'Eigen image bouwen uit gekoppelde Git-bron' : 'Optioneel · Eigen image bouwen vanuit Git'),
        node('p','Deze stack gebruikt Docker-images. Voor een gewone image-update is geen Git-koppeling nodig. Gebruik deze optie alleen om zelf een image te bouwen op Test.','muted'));
      const inputs = node('div', undefined, 'grid');
      const service = selectInput(inputs, 'Service', data.images.map(image => [image.service, image.service]), data.images[0].service);
      const repositoryUrl = field(inputs, 'Repository-URL', '', 'url');
      const repositoryToken = field(inputs, 'GitHub-token (optioneel voor een privébron)', '', 'password');
      repositoryToken.autocomplete = 'new-password';
      const branch = field(inputs, 'Branch', 'main');
      const context = field(inputs, 'Buildmap', '.');
      const review = node('div');
      let revision = 0;
      const reset = () => {
        revision++;
        review.replaceChildren();
      };
      const loadRepository = () => {
        const saved = data.imageRepositories?.[service.value];
        repositoryUrl.value = saved?.url ?? '';
        repositoryToken.placeholder = saved?.url ? 'Leeg laten voor de bestaande koppeling' : 'Niet nodig voor een openbare bron';
        repositoryToken.value = '';
        branch.value = saved?.branch ?? 'main';
        context.value = saved?.context ?? '.';
        reset();
      };
      service.addEventListener('change', loadRepository);
      inputs.addEventListener('input', reset);
      loadRepository();
      build.append(inputs, button('Git-commit controleren', async () => {
        reset();
        const requestRevision = revision;
        const values = {service:service.value, repositoryUrl:repositoryUrl.value.trim(), repositoryToken:repositoryToken.value || null,
          branch:branch.value.trim(), context:context.value.trim()};
        const path = '/stacks/'+id+'/git-image-release';
        const plan = await api(path, 'POST', values);
        if (revision !== requestRevision || !build.isConnected) return;
        review.replaceChildren(node('p', 'Commit '+plan.revision.slice(0, 12)+' · '+plan.dockerfile),
          button('Bouwen en uitrollen op Test', async () => {
            await api(path, 'POST', {...values, expectedCommit:plan.revision});
            await stackPage(id);
          }, 'primary'));
      }), review);
      settings.append(build);
    }
    if (data.canPromoteImage && isRunning && !data.maintenance) {
      const release = panel('Getest image naar Productie');
      const service = selectInput(release, 'Service', data.images.map(image => [image.service, image.service]), data.images[0]?.service);
      const preview = node('div');
      service.addEventListener('change', () => preview.replaceChildren());
      release.append(button('Draaiend Test-image controleren', async () => {
        const chosenService = service.value;
        const plan = await api('/stacks/'+id+'/image-release?service='+encodeURIComponent(chosenService));
        if (service.value !== chosenService || !release.isConnected) return;
        preview.replaceChildren(node('p', 'Commit '+plan.revision.slice(0, 12)), node('code', plan.imageId));
        if (!plan.targets.length) {
          preview.append(node('p', 'Geen bijbehorende Productie-stack beschikbaar.', 'muted'));
          return;
        }
        const target = selectInput(preview, 'Productie-stack', plan.targets.map(item => [item.id, item.name]), plan.targets[0].id);
        const confirmTest = field(preview, 'Ik heb deze release op Test gecontroleerd', '', 'checkbox');
        preview.append(button('Getest image uitrollen', async () => {
          if (!confirmTest.checked) throw new Error('Bevestig dat je de Test-release hebt gecontroleerd.');
          const result = await api('/stacks/'+id+'/image-release', 'POST', {
            target:target.value, service:chosenService, confirm:true, revision:plan.revision, imageId:plan.imageId,
          });
          await navigate('stack/'+result.id);
        }, 'primary'));
      }), preview);
      settings.append(release);
    }
    if (data.canRouteDirect) {
      await stackRoutingPanel({...data, canManage:data.canManage && data.canAssign}, true, settings);
    }
    await stackAccessPanel(data, settings, true);
    viewButtons[2].hidden = !settings.childElementCount;
    if (requestedView === 2 && !viewButtons[2].hidden) showView(2);
    navigation.hidden = viewButtons.slice(1).every(control => control.hidden);
    let last = data;
    const poll = async () => {
      if (!jobs.isConnected) return;
      try {
        const latest = await pollStack();
        if (!latest || !jobs.isConnected) return;
        showStatus(latest.status);
        if (JSON.stringify(latest.jobs) !== JSON.stringify(last.jobs)) {
          visibleJobs = latest.jobs;
          showJobs();
        }
        if (JSON.stringify(latest.images) !== JSON.stringify(last.images)) showServices(latest);
        const busy = stack => stack.jobs.some(job => ['queued','running','submitted'].includes(job.state));
        if (busy(latest) !== busy(last) || JSON.stringify(latest.images) !== JSON.stringify(last.images)) {
          stackUpdateChecks.delete(id+'/images/'+JSON.stringify(stackImages(latest)));
          imageUpdates.replaceChildren();
          addStackImageUpdates(imageUpdates, latest);
        }
        last = latest;
      } catch (error) {
        if (error.name !== 'AbortError') showStatus('unknown');
      }
      if (jobs.isConnected) refreshTimer = setTimeout(poll,10000);
    };
    refreshTimer = setTimeout(poll,10000);
    return;
  }
  const dashboardStatus = stackDashboardHeader(data,append(node('div',undefined,'form-actions'),button('Status vernieuwen',()=>stackPage(id,selectedView))));
  const views = ['Overzicht', 'Deployments', 'Instellingen', 'Beheer'].map(label => ({
    label, content: node('section', undefined, 'stack-view'),
  }));
  const [summary, deployments, settings, management] = views.map(view => view.content);
  settings.classList.add('stack-settings-view');
  const layout = node('div', undefined, 'stack-detail-columns stack-polished-actions');
  const main = node('div');
  const side = node('aside', undefined, 'stack-view');
  const {navigation, viewButtons, showView} = stackNavigation(views, ['grid','layers','settings','shield'], index => selectedView = index);
  showView(0);
  main.append(navigation, ...views.map(view => view.content));
  root.append(append(layout, main, side));
  const overview = panel('Containerstatus');
  side.append(overview);
  overview.append(node('p', [vmEnvironmentLabels[data.environment] || data.environment, data.serverName].filter(Boolean).join(' · ')));
  const routeSummary = node('p', routingStateLabel(data.routing), 'muted');
  routeSummary.dataset.routingStatus = '';
  overview.append(routeSummary);
  const state=node('span',stackStatusLabel(data.status)==='Online'?'Draait':stackStatusLabel(data.status),stackStatusLabel(data.status)==='Online'?'tag':'tag neutral');overview.append(state,node('p',(data.repositoryProvider === 'github' ? 'GitHub · '+data.repository : 'GitLab-project '+data.project)+' · '+data.branch,'muted'),node('p',data.buildPack==='dockercompose'?'Docker Compose-stack':'Dockerfile-applicatie','muted'));if(data.error)overview.append(node('p',data.error,'monitoring-warning'));
  const releaseSummary = panel('Laatste deployment'); summary.prepend(releaseSummary); const releaseHeadline = node('div',undefined,'stack-release-headline'); releaseSummary.append(releaseHeadline);
  const monitoring = panel('HTTP-bereikbaarheid'); side.append(monitoring);
  const monitorInfo = node('div');
  const monitorPath = node('p',undefined,'muted');
  const showPath = path => { monitorPath.textContent = 'Uptime Kuma · GET '+(path || '/')+' · zonder redirects'; };
  showPath(data.monitorPath);
  monitoring.append(monitorPath, monitorInfo);
  if (data.canManage && !data.maintenance && !data.deleting) {
    const edit = append(node('details'),node('summary','Controlepad wijzigen'));
    const path = field(edit,'Pad op het stackdomein',data.monitorPath || '/');
    path.maxLength = 200;
    path.placeholder = '/healthz';
    const feedback = node('p','','muted');
    feedback.setAttribute('role','status');
    edit.append(node('small','Gebruik / voor de startpagina. Vul geen domein, parameters of sleutels in.','muted'),
      button('Pad opslaan',async()=>{
        const value = path.value.trim();
        if (!/^\/(?:[A-Za-z0-9_~-][A-Za-z0-9._~-]*(?:\/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*\/?)?$/.test(value)) {
          feedback.textContent = 'Gebruik een pad zoals /healthz of /healthz/readiness.';
          path.focus();
          return;
        }
        const result = await api('/stacks/'+id+'/monitor-path','PUT',{path:value});
        path.value = result.monitorPath;
        showPath(result.monitorPath);
        feedback.textContent = 'Opgeslagen. Kuma verwerkt dit bij de volgende synchronisatie.';
      }),feedback);
    monitoring.append(edit);
  }
  function showMonitoring(m) {
    const labels = {not_configured:'Niet geconfigureerd',pending:'Wacht op registratie of meting',up:'Bereikbaar',down:'Niet bereikbaar',paused:'Gepauzeerd',maintenance:'Onderhoud',unknown:'Onbekend'};
    monitorInfo.replaceChildren(node('span',labels[m?.state] || 'Onbekend',m?.state === 'up' ? 'tag' : m?.state === 'down' ? 'tag task-status task-failed' : m?.state === 'pending' ? 'tag task-status task-progress' : 'tag neutral'));
    if (m?.state === 'down') monitorInfo.append(node('p','De HTTP-controle slaagt niet. Dit kan ook bij een draaiende container gebeuren.','muted'));
    if (m?.ping != null) monitorInfo.append(node('p','Responstijd: '+m.ping+' ms','muted'));
    if (m?.uptime24h != null) monitorInfo.append(node('p','Uptime (24 uur): '+(m.uptime24h*100).toFixed(2)+'%','muted'));
  }
  showMonitoring(data.monitoring);
  const inventory = panel('Technische image-informatie');
  deployments.append(inventory); inventory.classList.add('stack-image-details');
  const inventoryBody = node('div');
  inventory.append(inventoryBody);
  function shortCopy(value, length = 18) {
    const full = String(value || '—'); const label = full.length > length ? full.slice(0,length)+'…' : full;
    const control = button(label, async () => { await navigator.clipboard.writeText(full); notice('Gekopieerd.'); }, 'stack-copy-button'); control.prepend(icon('copy')); control.title = full; control.setAttribute('aria-label', 'Kopieer volledige waarde'); return control;
  }
  function showRelease(release) {
    if (release && !release.commit) {
      releaseHeadline.replaceChildren(node('p','Actieve versie niet bevestigd. Controleer het lokale profiel en de containers.', 'monitoring-warning'));
      inventoryBody.replaceChildren();
      return;
    }
    releaseHeadline.replaceChildren(release ? append(node('div'), node('span','Geslaagde deployment','tag'), node('p','Actieve commit','muted'), shortCopy(release.commit,12)) : node('p','Nog geen geslaagde deployment.','muted'));
    if (!release) {
      inventoryBody.replaceChildren(node('p', 'Er is nog geen image-inventaris voor deze deployment.', 'muted'));
      return;
    }
    inventoryBody.replaceChildren(
      append(node('p'), node('span','Git-commit: ','muted'), shortCopy(release.commit,12)),
      release.observedImages?.length
        ? table(['Service', 'Image op de VM', 'Digest of lokaal image-ID'], release.observedImages.map(image => [shortCopy(image.service,24), shortCopy(image.reference,24), shortCopy(image.repoDigests.join(', ') || image.imageId,24)]))
        : node('p', 'Geen images op de VM waargenomen bij deze deployment.', 'muted'),
    );
    if (release.observedImages?.length && release.observedAt) {
      inventoryBody.append(node('p','Gemeten op '+new Date(release.observedAt).toLocaleString('nl-NL'), 'muted'));
    }
    if (release.declaredImages.length) {
      inventoryBody.append(node('h3', 'Bronconfiguratie'),
        table(['Service', 'Image'], release.declaredImages.map(image => [image.service, image.reference || (data.repositoryProvider === 'github' ? 'Gebouwd uit GitHub' : 'Gebouwd uit GitLab')])));
    }
  }
  showRelease(data.release);
  if(data.url){const link=node('a','Applicatie openen','button primary stack-action-main');link.append(icon('external'));link.href=data.url;link.target='_blank';link.rel='noopener noreferrer';overview.append(link);}
  const jobs=panel('Recente deployments');jobs.classList.add('stack-jobs');summary.append(jobs); const progress = node('p', '', 'monitoring-warning'); jobs.append(progress); const jobList=node('div');jobs.append(jobList,button('Alle deployments',()=>showView(1)));let stackBusy = false;
  const deploymentHistory=panel('Deploymenthistorie');deployments.prepend(deploymentHistory);
  const deploymentRows=node('div');deploymentHistory.append(deploymentRows);
  function jobTable(rows) {
    return rows.length?table(data.canManage?['Tijd','Actie','Status','']:['Tijd','Actie','Status'],rows.map(job=>[new Date(job.created).toLocaleString('nl-NL',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}),({deploy:'Deployment','coolify:start':'Starten','coolify:stop':'Stoppen','coolify:restart':'Herstarten'})[job.action] || 'Beheeractie',append(node('div'),statusTag(job.state),...([job.error,job.routingError].filter(Boolean).map(error=>node('p',error,'monitoring-warning')))),...(data.canManage?[append(button('Logs',async()=>{const load=()=>api('/stacks/'+id+'/jobs/'+job.id+'/logs');openStackLogs(id, data.name,await load(),load);},'stack-log-button'),icon('file'))]:[])])):node('p','Nog geen deployment gestart.','muted');
  }
  const showJobs=rows=>{
    stackBusy = rows.some(job=>['queued','running','submitted'].includes(job.state));
    progress.hidden = !stackBusy;
    progress.textContent = stackBusy ? 'Deployment wordt verwerkt. De status wordt automatisch vernieuwd.' : '';
    jobList.replaceChildren(jobTable(rows.slice(0,5)));
    deploymentRows.replaceChildren(jobTable(rows));
  };
  showJobs(data.jobs);
  if(data.maintenance)side.append(node('p','Deze stack wordt verhuisd. Beheeracties en automatische deployments zijn tijdelijk gepauzeerd.','monitoring-warning'));
  if(data.canManage && !data.maintenance && !data.deleting){const controls=panel('Beheren');management.append(controls);const actions=node('div',undefined,'form-actions');controls.append(actions);
    for(const [action,label] of [['deploy','Deployen'],['start','Starten'],['restart','Herstarten'],['stop','Stoppen']].filter(([action]) => action !== 'deploy' || !data.promotedProduction))actions.append(button(label,async()=>{if(action==='stop'&&!confirm('Deze stack stoppen?'))return;await api('/stacks/'+id+'/actions','POST',{action});notice('Stacktaak ingepland.');},action==='deploy'?'primary':''));
    actions.append(button('Logs bekijken',async()=>{
      const load = async () => (await api('/stacks/'+id+'/logs')).logs;
      openStackLogs(id, data.name,await load(),load);
    }));
    if (data.buildPack === 'dockerfile') {
      const naming = append(node('details'), node('summary', 'Containernaam'));
      const prefix = field(naming, 'Containerprefix', data.containerPrefix ?? '');
      prefix.placeholder = 'agentos';
      prefix.maxLength = 30;
      prefix.autocomplete = 'off';
      naming.append(node('p', 'Bij de volgende deployment combineert Olympra dit prefix met de Git-tag of korte commit-hash. Coolify stopt de oude container voordat de nieuwe start. Leeg opslaan herstelt de standaardnaam.', 'muted'),
        button('Containerprefix opslaan', async () => {
          const result = await api('/stacks/'+id+'/container-prefix', 'PUT', {containerPrefix: prefix.value.trim() || null});
          prefix.value = result.containerPrefix ?? '';
          notice('Containerprefix opgeslagen voor de volgende deployment.');
        }));
      controls.append(naming);
    }
    if (data.repositoryProvider === 'github' && !data.promotedProduction && data.canManage && !data.maintenance) {
      const auto = append(node('details'), node('summary', 'Automatisch deployen via GitHub' + (data.autoDeploy ? ' · actief' : '')));
      auto.append(node('p', 'Een ondertekende push naar '+data.branch+' start een deployment van de nieuwste commit op '+data.environment+'.', 'muted'));
      auto.append(button(data.autoDeploy ? 'Webhook vernieuwen' : 'Webhook instellen', async () => {
        if (!confirm('Automatisch deployen vanaf '+data.branch+' op '+data.environment+'? Een eerdere webhooksleutel vervalt.')) return;
        const result = await api('/apps/'+id+'/autodeploy','POST',{enabled:true,branch:data.branch});
        auto.replaceChildren(node('summary','GitHub-webhook instellen'), node('p','Gebruik in GitHub onder Settings → Webhooks het type application/json, SSL-verificatie en alleen push-events. Kopieer de sleutel nu.'));
        field(auto,'Payload URL',result.url).readOnly = true;
        const secret = field(auto,'Secret',result.secret,'password');
        secret.readOnly = true;
        auto.append(button('Sleutel kopiëren',async()=>{await navigator.clipboard.writeText(secret.value);notice('Sleutel gekopieerd.');}),button('Sluiten',()=>stackPage(id)));
      }));
      if (data.autoDeploy) auto.append(button('Automatisch deployen uitschakelen',async()=>{
        await api('/apps/'+id+'/autodeploy','POST',{enabled:false});
        await stackPage(id);
        notice('Automatisch deployen uitgeschakeld. Verwijder ook de webhook in GitHub.');
      }));
      settings.append(auto);
    }
    if (data.autoDeploy && data.repositoryProvider !== 'github' && !data.promotedProduction) {
      controls.append(button('Oude GitLab-webhook ontkoppelen',async()=>{await api('/apps/'+id+'/autodeploy','POST',{enabled:false});await stackPage(id);}));
    }
    const environment=append(node('details'),node('summary','Omgevingsvariabelen en secrets'));settings.append(environment);const values=field(environment,'Nieuwe waarden · KEY=VALUE per regel','','textarea');environment.append(node('p','Bestaande secretwaarden worden niet teruggelezen. Na opslaan moet je opnieuw deployen om wijzigingen toe te passen.','muted'),button('Waarden veilig opslaan',async()=>{const variables=values.value.split('\n').filter(line=>line.trim()).map(line=>{const split=line.indexOf('=');if(split<1)throw new Error('Gebruik KEY=VALUE per regel.');return {key:line.slice(0,split),value:line.slice(split+1)};});await api('/stacks/'+id+'/environment','PUT',{variables});values.value='';notice('Omgevingsvariabelen opgeslagen.');}));
  }
  let refreshStackUpdate = null;
  addStackImageUpdates(summary, data);
  let deployedCommit = data.release?.commit;
  if (data.canManage && !data.maintenance && !data.deleting && data.release && data.branch && !data.promotedProduction) {
    const updates = panel('Repository-update');
    const result = node('div');
    result.setAttribute('role', 'status');
    summary.insertBefore(updates, jobs);
    async function checkUpdate(force = false) {
      if (!updates.isConnected) return;
      if (stackBusy) {
        result.replaceChildren(node('p','Deployment wordt verwerkt…','monitoring-warning'));
        return;
      }
      result.replaceChildren(node('p','Controleren…','muted'));
      try {
        const update = await getStackUpdate(id, {force, deployed: deployedCommit});
        if (!updates.isConnected) return;
        if (stackBusy) return;
        result.replaceChildren(node('p', update.validationError ? 'Update geblokkeerd · '+update.candidate.slice(0,12) : update.available ? 'Update beschikbaar · '+update.candidate.slice(0,12) : 'De gedeployde commit is actueel.'));
        if (update.localProfile) result.append(node('p', 'Lokaal Compose-profiel · versie gecontroleerd op de server', 'muted'));
        if (update.buildRequired) result.append(node('p', 'Olympra bouwt en controleert de images voordat de nieuwe versie start.', 'muted'));
        if (update.deployed) result.append(node('p', 'Actief: '+update.deployed.slice(0,12), 'muted'));
        if (update.candidate) result.append(node('p', 'Repository ('+data.branch+'): '+update.candidate.slice(0,12), 'muted'));
        if (update.containerStatus && !update.containerStatus.startsWith('running')) result.append(node('p', 'Containerstatus: '+stackStatusLabel(update.containerStatus)+'. Een repository-update kan de applicatie herstellen.', 'monitoring-warning'));
        if (update.validationError) result.append(node('p', update.validationError, 'monitoring-warning'));
        if (update.available && !update.validationError) {
          result.append(button('Update uitvoeren', async () => {
            await api('/stacks/'+id+'/actions','POST',{action:'deploy',expectedCommit:update.candidate,environment:data.environment});
            stackUpdateChecks.delete(id);
            notice('Repository-update ingepland.');
            await stackPage(id);
          }, 'primary'));
        }
      } catch (error) {
        if (error.name !== 'AbortError' && updates.isConnected) result.replaceChildren(node('p',error.message,'muted'));
      }
    }
    const updateCheck = button('Opnieuw controleren',()=>checkUpdate(true),'stack-secondary-action'); updateCheck.prepend(icon('refresh')); updates.append(result,updateCheck);
    refreshStackUpdate = checkUpdate;
    checkUpdate();
    const refreshUpdates = async () => {
      if (!updates.isConnected) return;
      await checkUpdate();
      if (updates.isConnected) setTimeout(refreshUpdates,60000);
    };
    setTimeout(refreshUpdates,60000);
  }
  if (data.canAssign && !data.maintenance) {
    const removal = panel('Stack verwijderen');
    removal.append(node('p','Olympra trekt de Traefik-route in en verwijdert de Coolify-stack. Docker-volumes, back-ups en Cloudflare-regels blijven beschikbaar.','muted'));
    const deletionStatus = node('p', data.deleting ? 'Verwijdering wordt verwerkt.' : '', 'muted');
    deletionStatus.setAttribute('role', 'status');
    let deleting = data.deleting;
    const removeStack = button(deleting ? 'Verwijdering afronden' : 'Stack verwijderen', async () => {
      if (!deleting && !confirm('Stack '+data.name+' verwijderen? De applicatie en Traefik-route verdwijnen. Volumes en back-ups blijven bewaard.')) return;
      try {
        for (let attempt = 0; attempt < 6 && removal.isConnected; attempt++) {
          if (attempt > 0) await new Promise(resolve => setTimeout(resolve, 2000));
          if (!removal.isConnected) return;
          const result = await api('/stacks/'+id, 'DELETE', {confirm:true});
          if (!removal.isConnected) return;
          if (result.state === 'deleted') {
            navigate('stacks');
            notice('Stack verwijderd.');
            return;
          }
          deleting = true;
          removeStack.textContent = 'Verwijdering afronden';
          deletionStatus.textContent = 'Verwijdering wordt verwerkt. Olympra controleert de deploymenthost.';
        }
        deletionStatus.textContent = 'Verwijdering wordt nog verwerkt. Gebruik Verwijdering afronden om opnieuw te controleren.';
      } catch (error) {
        if (error.name !== 'AbortError' && removal.isConnected) {
          await stackPage(id, 3);
          notice(error.message);
        }
      }
    }, 'danger');
    removal.append(removeStack, deletionStatus);
    management.append(removal);
  }
  await stackAccessPanel(data, settings);
  const networkSettings=node('div',undefined,'stack-settings-section');
  await stackRoutingPanel(data,false,networkSettings);
  await stackResourcePanel(data,networkSettings);
  settings.prepend(networkSettings);
  const advanced=Array.from(settings.children).filter(child=>child!==networkSettings);
  if(advanced.length){const accessPanel=panel('Configuratie & toegang');accessPanel.classList.add('stack-advanced-settings');accessPanel.append(...advanced);settings.append(accessPanel);}
  if(data.canAssign && !data.deleting && data.branch)await stackMovePanel(data, management);
  views.forEach(({content}, index) => {
    if (!content.childElementCount) viewButtons[index].hidden = true;
  });
  showView(viewButtons[requestedView]&&!viewButtons[requestedView].hidden?requestedView:0);
  const poll=async()=>{if(!overview.isConnected)return;try{const latest=await pollStack();if(!latest)return;dashboardStatus(latest.status);state.textContent=stackStatusLabel(latest.status)==='Online'?'Draait':stackStatusLabel(latest.status);state.className=state.textContent==='Draait'?'tag':'tag neutral';const wasBusy=stackBusy;const changedCommit=deployedCommit!==latest.release?.commit;deployedCommit=latest.release?.commit;showJobs(latest.jobs);if(wasBusy!==stackBusy || changedCommit) { void refreshStackUpdate?.(true); }showRelease(latest.release);showMonitoring(latest.monitoring);for(const routeState of layout.querySelectorAll('[data-routing-status]'))routeState.textContent=routingStateLabel(latest.routing);}catch(error){if(error.name!=='AbortError')dashboardStatus('unknown');}if(overview.isConnected)refreshTimer=setTimeout(poll,10000);};refreshTimer=setTimeout(poll,10000);
}
function openStackLogs(id, name, initial, load = null) {
  const structured = typeof initial === 'object' && initial !== null;
  const dialog = node('dialog',undefined,'kuma-dialog stack-log-dialog');
  dialog.setAttribute('aria-label','Logs · '+name);
  const heading = node('div',undefined,'section-heading stack-log-heading');
  const title = node('h2',(structured?'Deploymentlog':'Logs')+' · '+name);
  const actions = node('div',undefined,'form-actions');
  const summary = node('div',undefined,'stack-log-summary');
  const feedback = node('p','','muted'); feedback.setAttribute('role','status');
  const output = node('div',undefined,'stack-log-output');
  let current = initial, timer = null, refreshing = false, copyText = '';
  const active = () => structured && ['queued','running','submitted'].includes(current.state);
  const render = () => {
    summary.replaceChildren(); output.replaceChildren();
    if (structured && current.state) summary.append(statusTag(current.state));
    if (structured && current.commit) summary.append(node('span','Commit '+current.commit.slice(0,12),'muted'));
    if (structured && current.created) summary.append(node('span',new Date(current.created).toLocaleString('nl-NL'),'muted'));
    if (structured && Array.isArray(current.entries)) {
      copyText = current.entries.map(entry=>[entry.timestamp,entry.level.toUpperCase(),entry.message].filter(Boolean).join(' ')).join('\n');
      if (!current.entries.length) output.append(node('p','Nog geen leesbare deploymentregels beschikbaar.','muted'));
      for (const entry of current.entries) {
        const level = ['error','warning'].includes(entry.level)?entry.level:'info';
        const item = node('div',undefined,'stack-log-entry stack-log-'+level);
        const meta = node('div',undefined,'stack-log-meta');
        const time = entry.timestamp ? new Date(entry.timestamp) : null;
        meta.append(node('span',time && !Number.isNaN(time.getTime())?time.toLocaleTimeString('nl-NL'):'—'),node('span',({error:'Fout',warning:'Waarschuwing',info:'Info'})[level],'stack-log-level'));
        item.append(meta,node('pre',entry.message)); output.append(item);
      }
    } else {
      copyText = structured ? current.logs || '' : String(current || '');
      output.append(node('pre',copyText || 'Nog geen log beschikbaar.'));
    }
    feedback.textContent = !structured ? 'Laatste 100 regels · Controleer op gevoelige gegevens voordat je logs deelt.' : active() ? 'Deployment wordt verwerkt. Log vernieuwt automatisch.' : 'Interne opdrachten worden niet getoond.';
  };
  const refresh = async () => {
    if (!load || refreshing || !dialog.open || !dialog.isConnected) return;
    refreshing = true; clearTimeout(timer);
    try { const next = await load(); if (dialog.open && dialog.isConnected) { current = next; render(); } }
    catch (error) { if (dialog.open && error.name !== 'AbortError') feedback.textContent = 'Log vernieuwen mislukt: '+error.message; }
    finally { refreshing = false; if (dialog.open && dialog.isConnected && active()) timer = setTimeout(refresh,5000); }
  };
  if (load) actions.append(button('Vernieuwen',refresh));
  actions.append(button('Kopiëren',async()=>{await navigator.clipboard.writeText(copyText);feedback.textContent='Log gekopieerd.';}),button('Sluiten',()=>dialog.close()));
  heading.append(title,actions); dialog.append(heading,summary,feedback,output); root.append(dialog);
  dialog.addEventListener('close',()=>{clearTimeout(timer);dialog.remove();},{once:true});
  render(); dialog.showModal(); watchStackAccess(dialog, id); if (active() && load) timer = setTimeout(refresh,5000);
}
async function stackMovePanel(stack, parent = root) {
  const section=append(node('details'),node('summary','Verhuizen of uitrollen naar Productie'));parent.append(section);
  const card=panel('Gecontroleerd verhuizen');section.append(card);
  card.append(node('p','De verhuizing stopt de bronstack en kopieert de configuratie, secrets en eigen named volumes. Daarna deployt het doel dezelfde repositorycommit. Na jouw controle schakelt Olympra de stackkoppeling en Traefik-route om. Brondata en archieven blijven behouden. Er is downtime.','muted'));
  card.append(node('p','Ondersteund: lokale named volumes tot samen 2 GiB. Bindmounts, anonieme volumes en data in de beschrijfbare containerlaag vragen een afzonderlijke migratie. Externe databases en DNS worden hiermee niet verhuisd.','muted'));
  const options=await api('/stack-options');const targets=options.servers.filter(server=>server.id!==stack.serverId);const result=node('div');card.append(result);
  const productionTargets = targets.filter(server => server.environment === 'productie');
  if (stack.productionRelease && stack.release?.commit && productionTargets.length) {
    const promotion = panel('Uitrollen naar Productie');
    const target = selectInput(promotion, 'Productie-VM', productionTargets.map(server => [server.id, server.name]), productionTargets[0].id);
    const domain = field(promotion, 'Productiedomein (optioneel)', '');
    const routing = options.routingByEnvironment?.productie || options.routing;
    domain.disabled = !routing?.enabled;
    domain.placeholder = routing?.baseDomain ? 'app.'+routing.baseDomain : '';
    const exposure = selectInput(promotion, 'Bereikbaarheid', [['internal','Alleen intern'],['external','Extern via Cloudflare']], 'internal');
    exposure.disabled = domain.disabled;
    exposure.options[1].disabled = domain.disabled || !routing?.allowExternal;
    const publish = field(promotion, 'Externe publicatie bevestigen', '', 'checkbox');
    publish.closest('.field').hidden = true;
    exposure.addEventListener('change', () => {
      publish.closest('.field').hidden = exposure.value !== 'external';
      if (exposure.value !== 'external') publish.checked = false;
    });
    promotion.append(node('p', 'Test blijft draaien. Productie krijgt bij de eerste uitrol een lege database en een eigen account op dezelfde PostgreSQL-server. Bij een update blijven die behouden.', 'muted'),
      node('p', 'Bevestigde Test-commit '+stack.release.commit.slice(0,12)),
      button('Commit uitrollen naar Productie', async () => {
        if (!confirm('Heb je de getoonde commit op Test gecontroleerd en wil je die naar Productie uitrollen?')) return;
        const result = await api('/stacks/'+stack.id+'/production-release','POST',{targetId:target.value,confirm:true,commit:stack.release.commit,
          domain:domain.value.trim() || null, exposure:exposure.value, publish:publish.checked});
        await navigate('stack/'+result.id);
      }, 'primary'));
    section.insertBefore(promotion, card);
  }
  const labels={planned:'Plan klaar',queued:'In wachtrij',preparing_target:'Doel voorbereiden',creating_target:'Doelstack aanmaken',configuring_target:'Secrets instellen',stopping_source:'Bron stoppen',copying_volumes:'Volumes kopiëren',starting_target:'Doel deployen',awaiting_verification:'Wacht op jouw controle',finalizing_route:'Routewissel wacht op afronding',completed:'Verhuizing afgerond',failed:'Verhuizing onderbroken',verifying_source:'Wacht op een gezonde bronstack',cancelled:'Bronstack hersteld'};
  async function finishMove(id, move) {
    const publish = move.routeExposure === 'external';
    if (publish && !confirm('https://'+move.routeDomain+' wordt publiek bereikbaar. Heb je de toegang tot de productieapp gecontroleerd en wil je publiceren?')) return;
    try {
      await api('/stack-moves/'+id+'/finish','POST',{confirm:true,applicationChecked:true,publish});
    } catch(error) {
      await showMove(id);
      throw error;
    }
    await stackPage(stack.id);
  }
  async function recoverMove(id) {
    const move=await api('/stack-moves/'+id+'/recover','POST',{confirm:true,discardTargetChanges:true});
    if(move.state==='cancelled'){
      notice('Bronstack is gezond en het herstel is afgerond.');
      await stackPage(stack.id);
      return;
    }
    await showMove(id);
  }
  async function showMove(id) {
    const move=await api('/stack-moves/'+id);if(!card.isConnected)return;
    result.replaceChildren(node('h3',move.source+' → '+move.target),node('p',labels[move.state] || 'Onbekende status','tag neutral'));
    result.append(table(['Overdracht','Gegevens'],[['Repositorycommit',move.sha.slice(0,12)],['Named volumes',move.volumes.map(volume=>volume.name+' · '+Math.ceil(volume.bytes/1048576)+' MiB').join(', ') || 'Geen'],['Omgevingsvariabelen',move.environmentKeys.join(', ') || 'Geen']]));
    if (move.routeDomain) result.append(node('p','https://'+move.routeDomain+(move.routeExposure === 'external' ? ' wordt bij afronding extern bereikbaar.' : ' blijft intern bereikbaar.'),'monitoring-warning'));
    if (move.firewall) result.append(node('p',firewallRuleText(move.firewall),'monitoring-warning'));
    if(move.state==='failed' && move.result?.error)result.append(node('p',move.result.error,'monitoring-warning'));
    if(move.state==='planned')result.append(button('Verhuizing uitvoeren',async()=>{if(!confirm('Bronstack stoppen en met downtime verhuizen naar '+move.target+'? Alleen data in de getoonde named volumes worden gekopieerd.'))return;await api('/stack-moves/'+id+'/execute','POST',{confirm:true,downtimeAccepted:true});await showMove(id);},'primary'));
    if(move.state==='awaiting_verification'){
      result.append(node('p','Doeldeployment: '+(({finished:'Geslaagd',failed:'Mislukt',queued:'In wachtrij',in_progress:'Bezig',unknown:'Onbekend'})[move.deploymentStatus] || 'Bezig'),'muted'),button('Doelstatus vernieuwen',()=>showMove(id)),button('Doeldeploymentlog',async()=>{const details=await api('/stack-moves/'+id+'/logs');openStackLogs(stack.id, stack.name+' · doel',details.logs);}));
      const link=node('a','Doelapplicatie controleren ↗','button');link.href=move.targetUrl;link.target='_blank';link.rel='noopener noreferrer';result.append(link);
      result.append(button('Doel gecontroleerd · verhuizing afronden',async()=>{if(!confirm('Heb je de applicatie en data op de doelserver gecontroleerd? Olympra schakelt de stackkoppeling nu om. Eventuele DNS pas je apart aan.'))return;await finishMove(id, move);},'primary'));
    }
    if(move.state==='finalizing_route')result.append(node('p','De route kan al naar de doelstack wijzen. Olympra controleert het doel en bevestigt dezelfde routewissel opnieuw.'),button('Routewissel hervatten',()=>finishMove(id, move),'primary'));
    if(['failed','awaiting_verification','finalizing_route','recovering_source'].includes(move.state))result.append(button('Doel stoppen en oorspronkelijke bron hervatten',async()=>{if(!confirm('Doel stoppen en de oorspronkelijke brondata hervatten? Nieuwe wijzigingen op het doel worden niet teruggekopieerd. Doeldata blijven wel bewaard.'))return;await recoverMove(id);}));
    if(move.state==='verifying_source')result.append(button('Bronstatus opnieuw controleren',()=>recoverMove(id)));
    if(!['planned','completed','cancelled','failed','awaiting_verification','verifying_source','finalizing_route','recovering_source'].includes(move.state))setTimeout(()=>{if(card.isConnected)showMove(id).catch(error=>notice(error.message));},5000);
  }
  if(stack.move && !['completed','cancelled'].includes(stack.move.state))await showMove(stack.move.id);
  else if(targets.length){
    const target=selectInput(card,'Doelserver',targets.map(server=>[server.id,server.name+' · '+server.environment]),targets[0].id);
    if (stack.routing) {
      const firewall=node('p',undefined,'monitoring-warning');
      const updateRule=()=>{
        const destination=targets.find(server=>server.id===target.value);
        const edge=options.routingByEnvironment?.[destination?.environment];
        firewall.textContent=firewallRuleText({source:edge?.traefikHost,destination:destination?.host,port:stack.routing.firewall?.port});
      };
      target.addEventListener('change',updateRule);updateRule();card.append(firewall);
    }
    card.append(button('Verhuisplan maken',async()=>{const move=await api('/stacks/'+stack.id+'/move-plan','POST',{targetId:target.value});await showMove(move.id);}));
  }
  else card.append(node('p','Koppel eerst een andere deploymenthost aan Coolify.','muted'));
}
function stackStatusLabel(status) {
  if(status==='not-deployed')return 'Nog niet gedeployd';
  if(typeof status==='string' && status.startsWith('running'))return status.includes('unhealthy')?'Online · controle mislukt':'Online';
  if(typeof status==='string' && /exited|stopped/.test(status))return 'Gestopt';
  return ({unknown:'Onbekend',starting:'Wordt gestart',restarting:'Wordt herstart'})[status] || 'Onbekend';
}
function stackResourceFields(parent,values) {
  const grid=node('div',undefined,'grid');parent.append(grid);
  const memory=field(grid,'Totaal RAM-budget (MiB)',values.memoryMiB,'number');memory.min=128;
  const cpus=field(grid,'Totaal CPU-budget',values.cpus,'number');cpus.min=0.1;cpus.step=0.1;
  const pids=field(grid,'Totaal procesbudget (PID)',values.pids,'number');pids.min=32;
  return ()=>({memoryMiB:Number(memory.value),cpus:Number(cpus.value),pids:Number(pids.value)});
}
async function stackResourcePanel(data, parent = root) {
  const section=panel('Resources en database');parent.append(section);
  if(data.resources){const budget=node('div',undefined,'stack-budget-grid');for(const [label,value] of [['Geheugen',data.resources.memoryMiB+' MiB'],['CPU',data.resources.cpus+' vCPU'],['Processen',data.resources.pids]])budget.append(append(node('div',undefined,'stack-budget-item'),node('small',label,'muted'),node('strong',value)));section.append(budget);}
  else section.append(node('p','Bestaande stack zonder Olympra-resourcebudget. Stel een budget in en deploy opnieuw om grenzen toe te passen.','muted'));
  section.append(node('p','Het budget geldt voor de som van de containergrenzen, inclusief database en cache. Wijzigingen gaan via een nieuwe deployment. Dit is geen schijfquotum of limiet voor het buildproces.','muted'));
  if(data.canManage && !data.maintenance){const details=append(node('details'),node('summary','Resourcebudget wijzigen'));section.append(details);const values=stackResourceFields(details,data.resources || {memoryMiB:1536,cpus:2,pids:384});details.append(button('Budget opslaan',async()=>{await api('/stacks/'+data.id+'/resources','PUT',values());notice('Budget opgeslagen. Deploy de stack opnieuw om het toe te passen.');await stackPage(data.id,2);},'primary'));}
  if(data.database){const db=data.database;section.append(table(['Database','Verbinding'],[['Locatie',db.mode==='central'?'Centrale database':'Binnen de eigen stack'],['Engine',db.engine],['Host / poort',db.host+':'+db.port],['Database',db.database],['Account',db.username],['Aanmaak',({pending:'Bij de eerste deployment',creating:'Wordt aangemaakt',ready:'Aangemaakt',failed:'Niet bevestigd · controle door databasebeheerder nodig',stack:'Bij deployment binnen de stack'})[db.state] || db.state]]),node('p','Het wachtwoord wordt versleuteld bewaard en alleen als runtime-secret doorgegeven. Herdeployen en verhuizen behouden dezelfde credentials. Een database binnen de stack krijgt geen publieke poort.','muted'));}
}
async function stackPlatformSettings() {
  const [catalog,database]=await Promise.all([api('/stack-catalog'),api('/central-database/settings')]);
  const resource=panel('Maximale resources per stack');root.append(resource);const values=stackResourceFields(resource,catalog.maximum);
  resource.append(node('p','Nieuwe budgetten mogen deze bovengrens niet overschrijden. Bestaande containers wijzigen pas bij een nieuwe deployment; bouwprocessen en schijfgebruik vallen hier buiten.','muted'),button('Resourcebeleid opslaan',async()=>{await api('/stack-resources/settings','PUT',values());notice('Bovengrenzen opgeslagen.');},'primary'));
  const section=panel('Centrale databasekoppeling');root.append(section);section.append(node('span',database.enabled?'Actief':database.tested?'Getest · uitgeschakeld':'Niet actief / nog niet getest','tag neutral'));
  const grid=node('div',undefined,'grid');section.append(grid);
  const engine=selectInput(grid,'Database-engine',[['mysql','MySQL / MariaDB'],['pgsql','PostgreSQL']],database.engine);
  const host=field(grid,'Databasehost',database.host);const port=field(grid,'Poort',database.port,'number');
  const username=field(grid,'Beheeraccount',database.username);const password=field(grid,database.hasPassword?'Nieuw wachtwoord (leeg = behouden)':'Beheerwachtwoord','','password');
  const admin=field(grid,'Beheerdatabase (PostgreSQL)',database.adminDatabase);const enabled=field(section,'Automatisch databases en accounts aanmaken toegestaan','','checkbox');enabled.checked=database.enabled;
  engine.addEventListener('change',()=>{port.value=engine.value==='mysql'?3306:5432;});
  section.append(node('p','Sla eerst uitgeschakeld op, test de TLS-verbinding en schakel daarna in. Het centrale beheeraccount wordt nooit aan stacks doorgegeven. Zorg dat de database-CA in de hub en applicatie-images vertrouwd wordt. Een geslaagde verbindingstest controleert geen aanmaakrechten.','muted'));
  section.append(button('Databasekoppeling opslaan',async()=>{await api('/central-database/settings','POST',{enabled:enabled.checked,engine:engine.value,host:host.value,port:Number(port.value),username:username.value,password:password.value,adminDatabase:admin.value});password.value='';notice('Databasekoppeling opgeslagen.');await coolifySettingsPage();},'primary'),button('Opgeslagen TLS-verbinding testen',async()=>{const result=await api('/central-database/test','POST',{});notice(result.message);await coolifySettingsPage();}));
}

function routingStateLabel(route) {
  if(!route)return 'Geen domein gekoppeld';
  const state=({pending:'Nog niet toegepast',applying:'Route wordt geschreven',configured:'Routebestand bevestigd',failed:'Route niet bevestigd · controleer de centrale koppeling'})[route.state] || 'Onbekend';
  return (route.exposure==='external'?'Extern via Cloudflare':'Alleen intern')+' · '+state+(route.appliedExposure==='external'&&route.exposure==='internal'&&route.state!=='configured'?' · LET OP: de laatst bevestigde route is nog extern':'');
}
function firewallRuleText(rule = {}) {
  const source = rule.source ? 'Traefik '+rule.source : 'Traefik';
  const target = rule.destination || 'de gekozen deployment-VM';
  const port = rule.port ? ' op bestemmingspoort '+rule.port : ' op de toegewezen hostpoort';
  return 'Lokale firewall: sta TCP toe van '+source+' naar '+target+port+'. Laat de bronpoort vrij en sta retourverkeer toe.';
}
async function stackRoutingPanel(data, direct = false, parent = root) {
  const section=panel('Domeinroutering');parent.append(section);
  const status=node('p',routingStateLabel(data.routing),'muted');status.dataset.routingStatus='true';section.append(status);
  if (data.routing) section.append(append(node('details',undefined,'stack-firewall-details'),node('summary','Firewallvoorwaarden'),node('p',firewallRuleText(data.routing.firewall),'muted')));
  if (direct && data.canManage && !data.routing) {
    section.append(node('p','Olympra past het domein toe zodra Coolify bevestigt dat de stack draait.','muted'));
  }
  if(data.routing){const route=data.routing;if(route.url){const link=node('a',route.domain+' ↗','button');link.href=route.url;link.target='_blank';link.rel='noopener noreferrer';section.append(link);}
    if(data.canManage&&!data.maintenance){const options=append(node('details',undefined,'stack-route-edit'),node('summary','Routering wijzigen'));options.open=route.state!=='configured';section.append(options);const fields=node('div',undefined,'grid');options.append(fields);const exposure=selectInput(fields,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],route.exposure);const publish=field(fields,'Externe publicatie bevestigen','','checkbox');if(data.internalTest){exposure.options[1].disabled=true;publish.closest('.field').hidden=true;}options.append(button('Beschikbaarheid toepassen',async()=>{await api('/stacks/'+data.id+'/domain','PUT',{domain:route.domain,exposure:exposure.value,publish:publish.checked});await stackPage(data.id,direct?0:2);notice('Beschikbaarheid opgeslagen. Controleer de bevestigde routestatus.');},'primary'),button(route.state==='configured'?'Route opnieuw toepassen':'Route toepassen',async()=>{await api('/stacks/'+data.id+'/domain/apply','POST',{});await stackPage(data.id,direct?0:2);notice('Routebestand bevestigd. Controleer de applicatie afzonderlijk.');}));}}
  else if(data.canManage&&!data.maintenance){const fields=node('div',undefined,'grid');section.append(fields);const domain=field(fields,'Domein','');const exposure=selectInput(fields,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],'internal');const publish=field(section,'Externe publicatie bevestigen','','checkbox');if(data.internalTest){exposure.options[1].disabled=true;publish.closest('.field').hidden=true;}section.append(button('Domein vastleggen',async()=>{await api('/stacks/'+data.id+'/domain','PUT',{domain:domain.value,exposure:exposure.value,publish:publish.checked});await stackPage(data.id,direct?0:2);notice(direct?'Domein vastgelegd. Olympra past de route toe zodra Coolify de draaiende stack bevestigt.':'Domein vastgelegd. De volgende geslaagde deployment past de route toe.');},'primary'));}
  const help=append(node('details'),node('summary','Internetoegang en interne DNS'));section.append(help);
  help.append(node('p','Intern gebruikt een eigen Traefik-ingang buiten de tunnel; interne DNS of hosts moet naar het LAN-adres van Traefik wijzen. Houd ook de VM-poorten en interne proxy-ingang buiten WAN/NAT. Extern vraagt expliciete publicatie. De website regelt haar eigen aanmelding. Olympra-rechten gelden voor stackbeheer.','muted'));
  help.append(node('p','Routebestand bevestigd is geen bereikbaarheidstest. Bij een mislukte wijziging kan de oude route nog gelden. Verhuizen behoudt het domein en de beschikbaarheidskeuze.','muted'));
}
async function routingSettingsPage(edge = 'default') {
  clear('Domeinroutering','','settings/routing');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const data=await api('/routing/settings?edge='+encodeURIComponent(edge));
  const labels = id => id === 'default' ? 'Standaard' : id;
  const choices = data.edges.map(id => [id, labels(id)]);
  const assignments = panel('Traefik per omgeving');
  const assignmentFields = node('div', undefined, 'grid');
  const environments = [['test','Test'], ['acceptatie','Acceptatie'], ['productie','Productie']];
  const assignmentInputs = environments.map(([key,label]) => [key, selectInput(assignmentFields,label,choices,data.assignments[key])]);
  assignments.append(assignmentFields, button('Toewijzingen opslaan', async () => {
    await api('/routing/assignments', 'PUT', Object.fromEntries(assignmentInputs.map(([key,input]) => [key,input.value])));
    notice('Traefik-toewijzingen opgeslagen.');
  }, 'primary'));
  root.append(assignments);
  const section=panel('Traefik-koppeling');root.append(section);
  const edgeFields = node('div', undefined, 'grid');
  const selected = selectInput(edgeFields, 'Koppeling bewerken', data.edges.includes(edge) ? choices : [...choices,[edge,labels(edge)]], edge);
  selected.addEventListener('change', () => routingSettingsPage(selected.value).catch(error => { if(error.name !== 'AbortError') notice(error.message); }));
  const name = field(edgeFields, 'Naam nieuwe koppeling', '');
  section.append(edgeFields, button('Nieuwe koppeling', async () => {
    const id = name.value.trim().toLowerCase();
    if (!/^[a-z][a-z0-9-]{0,39}$/.test(id) || data.edges.includes(id)) throw new Error('Kies een unieke naam met letters, cijfers en streepjes.');
    await routingSettingsPage(id);
  }), node('span',data.enabled?'Actief':data.tested?'SSH getest · niet actief':'Nog niet actief','tag neutral'));
  const grid=node('div',undefined,'grid');section.append(grid);
  const inventory = data.inventory ?? [];
  const installTargets = inventory.filter(server => server.canInstallEdge);
  const setup = panel('Traefik via Proxmox koppelen');
  section.before(setup);
  if (installTargets.length) {
    const setupFields = append(setup, node('div', undefined, 'grid'));
    const target = selectInput(setupFields, 'Geregistreerde Proxmox-VM', [['', 'Kies de Traefik-VM'], ...installTargets.map(server => [server.id, server.name+' · '+server.host])], data.proxmoxServerId || '');
    const hub = field(setupFields, 'LAN-adres van de Olympra-hub', '');
    const originPort = selectInput(setupFields, 'Traefik-poort voor de tunnel', [['80','80'],['8088','8088']], String(data.externalPort || 80));
    const baseDomain = field(setupFields, 'Domeinbasis', data.baseDomain);
    const createDirectory = field(setup, 'Bewaakte map aanmaken als Traefik nog geen file provider heeft', '', 'checkbox');
    setup.append(node('p', 'Voor een nieuwe map maakt Olympra een Compose-override en herstart het alleen Traefik. Verkeer via Traefik kan kort onderbroken zijn.', 'muted'));
    if (data.composeOverride) {
      setup.append(node('p', data.composeOverrideAutoLoad
        ? 'Compose-override: '+data.composeOverride+'. Neem dit bestand ook mee als je Compose met expliciete -f-opties start.'
        : 'Neem bij volgende Compose-updates ook deze override mee als laatste -f-bestand: '+data.composeOverride, 'muted'));
    }
    const confirm = field(setup, 'Beperkte routehelper op deze VM installeren', '', 'checkbox');
    setup.append(node('p', data.proxmoxServerId ? 'Installeer opnieuw op dezelfde VM om nieuwe Coolify-servers toe te voegen. Bestaande routes en Cloudflare-instellingen blijven actief.' : 'Olympra haalt de hostkey op via Proxmox en zoekt de gekozen poort in de draaiende Traefik-container. Na de SSH-test kun je hieronder de Cloudflare-route bevestigen en routering inschakelen.', 'muted'),
      button('Installeren en testen', async () => {
        await api('/routing/install', 'POST', {edge, serverId: target.value, hub: hub.value.trim(), traefikPort: Number(originPort.value), baseDomain: baseDomain.value.trim().toLowerCase(), createDirectory: createDirectory.checked, confirm: confirm.checked});
        notice('Traefik-helper geïnstalleerd en SSH gecontroleerd.');
        await routingSettingsPage(edge);
      }, 'primary'));
  } else {
    setup.append(node('p', 'Registreer eerst de bestaande Traefik-VM via Proxmox.', 'muted'), routeLink('servers/add', 'Bestaande VM toevoegen', 'button'));
  }
  const registered = inventory.find(server => server.host === data.host && Number(server.port) === Number(data.port));
  const edgeServer = selectInput(grid, 'Geregistreerde Traefik-server', [['', 'Adres handmatig invoeren'], ...inventory.map(server => [server.id, server.name+' · '+server.host])], registered?.id || '');
  const host=field(grid,'IP-adres van de Traefik-VM',data.host);const port=field(grid,'SSH-poort',data.port,'number');
  const base=field(grid,'Domeinbasis voor stacks',data.baseDomain);base.placeholder='apps.jouwdomein.nl';
  const entrypoint=field(grid,'Externe Traefik-entrypoint',data.entryPoint);const internalEntry=field(grid,'Interne Traefik-entrypoint',data.internalEntryPoint);const internalPort=field(grid,'Interne webpoort voor gebruikers',data.internalPort,'number');const internalScheme=selectInput(grid,'Intern protocol',[['http','HTTP (privénetwerk)'],['https','HTTPS (TLS zelf in Traefik inrichten)']],data.internalScheme);const hostKey=field(section,'Publieke SSH-hostkey (ssh-ed25519 + sleutel)',data.hostKey);
  edgeServer.addEventListener('change', () => {
    const selected = inventory.find(server => server.id === edgeServer.value);
    if (!selected) return;
    if (host.value !== selected.host || Number(port.value) !== Number(selected.port)) hostKey.value = '';
    host.value = selected.host;
    port.value = String(selected.port);
  });
  const enabled=field(section,'Domeinroutering inschakelen','','checkbox');enabled.checked=data.enabled;const allowExternal=field(section,'Externe publicatie van stacks toestaan','','checkbox');allowExternal.checked=data.allowExternal;
  const promote = field(section,'Test alleen intern via HTTPS en bij verhuizing naar Productie extern publiceren','','checkbox');
  promote.checked=Boolean(data.publishOnProductionMove);
  section.append(node('p', data.externalOnly ? 'Deze koppeling publiceert via Cloudflare. Zet de stack op intern om de externe Traefik-route in te trekken.' :
    'Sla een handmatige koppeling eerst uitgeschakeld op en test SSH voordat je routering inschakelt. Zet een stack op intern om externe publicatie te stoppen.', 'muted'));
  section.append(button('Routinginstellingen opslaan',async()=>{await api('/routing/settings','POST',{edge,enabled:enabled.checked,host:host.value,port:Number(port.value),baseDomain:base.value.trim().toLowerCase(),entryPoint:entrypoint.value,internalEntryPoint:internalEntry.value,internalPort:Number(internalPort.value),internalScheme:internalScheme.value,allowExternal:allowExternal.checked,publishOnProductionMove:promote.checked,hostKey:hostKey.value.trim()});notice('Routinginstellingen opgeslagen.');await routingSettingsPage(edge);},'primary'),button('Opgeslagen SSH-koppeling testen',async()=>{const result=await api('/routing/test','POST',{edge});notice(result.message);await routingSettingsPage(edge);}));
  const key=panel('Beperkte routingsleutel');root.append(key);if(data.publicKey){const code=node('pre',data.publicKey);code.style.whiteSpace='pre-wrap';code.style.overflowWrap='anywhere';key.append(code);}else key.append(button('Routingsleutel aanmaken',async()=>{await api('/routing/key','POST',{});await routingSettingsPage(edge);}));
  key.append(node('p','De private sleutel blijft op de hub. Gebruik de getoonde publieke sleutel bij ops/install-routing-edge.sh op jullie aparte VM. Zie de README voor het installatiecommando en de Docker-mount. Neem de hostkey over vanuit een vertrouwde VM-console.','muted'));
  const cf=panel('Cloudflare-tunnelroute');root.append(cf);cf.append(node('span',data.cloudflareReady?(data.cloudflare?.hostname || data.cloudflare?.wildcard || 'Cloudflare-route')+' bevestigd':'Cloudflare-route nog niet bevestigd','tag neutral'));
  const fields=node('div',undefined,'grid');cf.append(fields);const account=field(fields,'Cloudflare-account-ID',data.cloudflare?.accountId || '');const zone=field(fields,'DNS-zone-ID',data.cloudflare?.zoneId || '');const tunnel=field(fields,'Tunnel-ID',data.cloudflare?.tunnelId || '');const service=field(fields,'cloudflared → Traefik-service',data.cloudflare?.service || 'http://traefik:'+(data.externalPort || 8088));
  const hostname=field(fields,'Bestaande hostname (optioneel)',data.cloudflare?.hostname || '');
  const token=field(cf,'Tijdelijk Cloudflare API-token','','password');const confirmField=field(cf,'Tunnelcontrole of wildcardpublicatie bevestigen','','checkbox');
  const existingOnly=field(cf,'Bestaande hostnaam gebruiken zonder Cloudflare-token','','checkbox');
  existingOnly.checked=Boolean(data.cloudflare?.operatorConfirmed);
  const updateCloudflareMode=()=>{ for(const input of [account,zone,tunnel,token]) input.closest('.field').hidden=existingOnly.checked; };
  existingOnly.addEventListener('change',updateCloudflareMode);updateCloudflareMode();
  cf.append(node('p','Zonder token bevestig je zelf dat de opgegeven hostnaam via de bestaande tunnelregel naar deze Traefik-service wijst. Olympra koppelt alleen die hostnaam.','muted'));
  cf.append(node('p','Vul een bestaande hostname in om de tunnelregel en het DNS-record alleen te controleren. Voor een bestaande tunnel naar Traefik is bijvoorbeeld http://traefik:80 mogelijk. Laat de hostname leeg om een wildcard via de aparte ingang op poort 8088 in te richten.','muted'));
  cf.append(node('p','Dit maakt geen Cloudflare Access-policy. Zorg vóór publicatie voor passende applicatie-authenticatie of Access en een Cloudflare-edgecertificaat dat de gekozen subdomeinen dekt. Wijzig de tunnel tijdens deze eenmalige inrichting niet tegelijk in het dashboard.','monitoring-warning'));
  cf.append(button('Cloudflare-route bevestigen',async()=>{try{await api('/routing/cloudflare','POST',{edge,confirm:confirmField.checked,existingOnly:existingOnly.checked,...(!existingOnly.checked?{accountId:account.value,zoneId:zone.value,tunnelId:tunnel.value,token:token.value}:{}),service:service.value,hostname:hostname.value.trim().toLowerCase()||null});notice('Cloudflare-route opgeslagen. Je kunt routering nu activeren.');await routingSettingsPage(edge);}finally{token.value='';}},'primary'));
}
