const root = document.querySelector('#app');
const nav = document.querySelector('#nav');
const base = '';
const roleLabels = {admin:'Super user',operator:'Beheerder',viewer:'Gebruiker'};
let me; let fieldCounter = 0;
let selectedServer;
let refreshTimer;
let monitoringTimer;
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
  provision: ['VM uitrollen', 'Infrastructuur', 'plus', true], templates: ['Templates', 'Infrastructuur', 'layers', true],
  applications: ['Applicaties', 'Applicaties', 'box'], deployments: ['Taken & deployments', 'Applicaties', 'activity'], 'active-tasks': ['Actieve taken', 'Applicaties', 'activity'], gitlab: ['Mijn GitLab', 'Applicaties', 'git'],
  'settings/inventory': ['Inventarisatie','Beheer','server',true],
  stacks: ['Stacks','Applicaties','layers'],
  'settings/routing': ['Domeinroutering','Beheer','layers',true],
  'settings/coolify': ['Coolify en stackprofielen','Beheer','layers',true],
  'settings/system': ['Systeem en paden','Beheer','settings',true],
  'settings/zabbix': ['Zabbix','Beheer','activity',true],
  'settings/ansible': ['Ansible','Beheer','activity',true], 'settings/monitoring': ['Uptime Kuma','Beheer','activity',true],
  'settings/general': ['Algemeen', 'Beheer', 'settings', true], 'settings/branding': ['Branding', 'Beheer', 'settings', true], 'settings/email': ['E-mail', 'Beheer', 'settings', true], 'settings/databases': ['Databases', 'Beheer', 'settings', true], settings: ['Instellingen', 'Beheer', 'settings', true], 'settings/proxmox': ['Proxmox', 'Koppelingen', 'server', true],
  'settings/authentik': ['Authentik', 'Koppelingen', 'shield', true], 'settings/gitlab': ['GitLab-server', 'Koppelingen', 'git', true],
  users: ['Gebruikers','Beheer','user',true], groups: ['Groepen','Beheer','shield',true], audit: ['Auditlog', 'Beheer', 'list', true], account: ['Mijn account', 'Account', 'user'],
};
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
  arrow: 'M5 12h14 M13 6l6 6-6 6', logout: 'M9 3H4v18h5 M11 12h10 M17 8l4 4-4 4',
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
  element.addEventListener('click', async () => { element.disabled = true; try {
    const routes = new Map([[servers, 'servers'], [gitlab, 'gitlab'], [provisionPage, 'provision'], [templatesPage, 'templates'], [settings, 'settings'], [audit, 'audit']]);
    if (routes.has(action)) await navigate(routes.get(action)); else await action();
  } catch (error) { if (error.name !== 'AbortError') notice(error.message); } finally { element.disabled = false; } });
  return element;
}
function notice(text) { clearTimeout(noticeTimer); const element = document.querySelector('#notice'); element.textContent = text; element.style.display = 'block'; noticeTimer=setTimeout(() => { element.style.display = 'none'; }, 7000); }
async function api(path, method = 'GET', data) {
  if(redirectingToLogin) throw new DOMException('Opnieuw aanmelden','AbortError');
  const token = renderToken;
  const multipart = data instanceof FormData;
  const response = await fetch(`${base}/api${path}`, { method, credentials: 'same-origin', headers: { 'Accept': 'application/json', ...(!multipart ? {'Content-Type':'application/json'} : {}), 'X-CSRF-Token': me?.csrf || '' }, body: multipart ? data : data === undefined ? undefined : JSON.stringify(data) });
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
  if (method === 'GET' && token !== renderToken) throw new DOMException('Pagina gewijzigd', 'AbortError');
  if (!response.ok) throw new Error(value?.error || value?.message || `Actie mislukt (HTTP ${response.status}).`);
  return value;
}
function field(form, label, value = '', type = 'text') { const element = node(type === 'textarea' ? 'textarea' : 'input'); element.id = 'olympra-field-' + (++fieldCounter); if(type !== 'textarea') element.type = type; element.value = value; element.autocomplete = type === 'password' ? 'off' : 'on'; const caption = node('label', label); caption.htmlFor = element.id; form.append(type === 'checkbox' ? append(node('div', undefined, 'field check'), element, caption) : append(node('div', undefined, 'field'), caption, element)); return element; }
function panel(title) { return append(node('section', undefined, 'panel'), node('h2', title)); }
function table(headers, rows) { const element = node('table'); const head = node('tr'); headers.forEach(x => head.append(node('th', x))); element.append(append(node('thead'), head)); const body = node('tbody'); rows.forEach(row => { const tr = node('tr'); row.forEach(x => { const cell = node('td'); if (x instanceof Node) cell.append(x); else cell.textContent = String(x ?? ''); tr.append(cell); }); body.append(tr); }); element.append(body); return append(node('div', undefined, 'scroll'), element); }
function clear(title, subtitle, page = activePage) {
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
  const activeNav=[...nav.querySelectorAll('a')].some(link=>link.dataset.page===page) ? page : page.startsWith('settings/') ? 'settings' : page;
  nav.querySelectorAll('a').forEach(link => { if (link.dataset.page === activeNav) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current'); });
  const heading = append(node('div', undefined, 'page-heading'), append(node('div'), node('div', info[1], 'eyebrow'), node('h1', title), subtitle ? node('p', subtitle) : null));
  root.replaceChildren(heading);
}
function lines(value) { return value.split(',').map(x => x.trim()).filter(Boolean); }
function routeLink(page, text, className = '') { const link = node('a', text ?? pageInfo[page]?.[0] ?? page, className); link.href = '#'+page; return link; }
function setMenu(open) {
  const mobile = matchMedia('(max-width: 850px)').matches;
  document.querySelector('#olympra-workspace').classList.toggle('menu-open', open && mobile);
  document.querySelector('#menu-toggle').setAttribute('aria-expanded', String(open && mobile));
  document.querySelector('#sidebar-shade').hidden = !(open && mobile);
  document.querySelector('#hub-sidebar').inert = mobile && !open;
  document.querySelector('.hub-main').inert = mobile && open;
}
async function navigate(page) { setMenu(false); if (location.hash.slice(1) === page) await renderRoute(); else location.hash = page; }
async function renderRoute() {
  if (!me) return;
  setMenu(false);
  const route = location.hash.slice(1) || 'dashboard';
  try {
    if (route.startsWith('proxmox/')) { await proxmoxGuestPage(route.slice(8)); return; }
    if (route.startsWith('users/')) { await userPage(route.slice(6)); return; }
    if (route.startsWith('stack/')) { await stackPage(route.slice(6)); return; }
    if (route.startsWith('server/')) { await serverPage(decodeURIComponent(route.slice(7))); return; }
    const info = pageInfo[route];
    if (!info || (info[3] && me.actor.role !== 'admin')) { await dashboard(); return; }
    const views = { dashboard, stacks: stacksPage, servers, provision: provisionPage, templates: templatesPage, applications: applicationsPage, deployments: deploymentsPage, 'active-tasks': activeTasksPage, gitlab, settings, users: usersPage, groups: groupsPage, audit, account: accountPage };
    if(route==='settings/routing')await routingSettingsPage(); else if(route==='settings/coolify')await coolifySettingsPage(); else if(route==='settings/system')await systemPathsPage(); else if(route==='settings/zabbix')await zabbixSettingsPage(); else if(route==='settings/inventory')await inventorySettingsPage(); else if (route === 'settings/ansible') await ansibleSettingsPage(); else if (route === 'settings/monitoring') await monitoringPage(); else if (route === 'settings/branding') await brandingPage(); else if (route.startsWith('settings/')) await settings(route.split('/')[1]); else await views[route]();
  } catch (error) { if (error.name !== 'AbortError') { clear('Pagina niet beschikbaar', error.message, route); root.append(button('Opnieuw proberen', renderRoute)); } }
}
async function session(render = true) {
  me = await api('/me');
  document.querySelector('.brand').textContent = me.name;
  nav.replaceChildren();
  if (!me.actor) { location.href = '/login'; return; }
  const groups = [['Werkruimte', ['dashboard']], ['Infrastructuur', ['servers', 'provision', 'templates']], ['Applicaties', ['stacks','applications', 'deployments', 'gitlab']], ['Beheer', ['users', 'groups', 'settings', 'audit']]];
  for (const [label, pages] of groups) {
    const allowed = pages.filter(page => !pageInfo[page][3] || me.actor.role === 'admin'); if (!allowed.length) continue;
    const section = append(node('div', undefined, 'nav-group'), node('p', label, 'nav-group-label'));
    for (const page of allowed) { const link = routeLink(page, '', 'nav-link'); link.replaceChildren(icon(pageInfo[page][2]), node('span', pageInfo[page][0])); link.dataset.page = page; if (activePage === page) link.setAttribute('aria-current', 'page'); section.append(link); }
    nav.append(section);
  }
  const initials = me.actor.name.split(' ').filter(Boolean).slice(0, 2).map(part => part[0]).join('').toUpperCase();
  const role = roleLabels[me.actor.role];
  const actions = document.querySelector('#topbar-actions'); actions.replaceChildren();
  if (me.actor.role === 'admin') actions.append(button('Nieuwe VM', provisionPage, 'primary quick-action'));
  const menu = node('details', undefined, 'account-menu');
  const summary = node('summary'); summary.setAttribute('aria-label', 'Accountmenu');
  summary.append(node('span', initials, 'avatar')); menu.append(summary);
  const content = node('div', undefined, 'account-dropdown');
  content.append(node('strong', me.actor.name), node('small', role), routeLink('account', 'Mijn account'));
  content.append(button('Uitloggen', async () => { await api('/logout', 'POST', {}); location.href='/login'; }, 'logout-link'));
  menu.append(content); actions.append(menu);
  content.addEventListener('click', event => { if(event.target.closest('a')) menu.open=false; });
  document.querySelector('#hub-footer-name').textContent=me.name+' · Infrastructure workspace';
  applyBranding(me.branding);
  if (render) await renderRoute();
}
function emptyState(title, text, symbol = 'server') { return append(node('div', undefined, 'empty-state'), icon(symbol), node('h3', title), node('p', text)); }
function statusTag(state) {
  const labels = { queued: 'Wachtend', running: 'Bezig', submitted: 'Wordt gedeployd', unconfirmed: 'Onbevestigd', succeeded: 'Gereed', failed: 'Mislukt', interrupted: 'Onderbroken', superseded: 'Overgeslagen', cancelled: 'Geannuleerd' };
  return node('span', labels[state] || state, ['failed', 'interrupted'].includes(state) ? 'tag neutral danger' : 'tag'+(state === 'succeeded' ? '' : ' neutral'));
}
function shortcut(title, text, symbol, page) {
  const link = routeLink(page, '', 'shortcut'); link.append(icon(symbol), append(node('span'), node('strong', title), node('small', text)), node('span', '↗', 'arrow')); return link;
}
async function dashboard() {
  clear('Overzicht', `Welkom terug, ${me.actor.name}. Hier begint jouw beheeromgeving.`, 'dashboard');
  const [data, git] = await Promise.all([api('/overview'), api('/gitlab')]);
  const release = [data.version && 'Portal '+data.version, data.build && 'Build '+data.build].filter(Boolean).join(' · ');
  if (release) root.querySelector('.page-heading').append(node('small', release, 'muted'));
  const hero = node('section', undefined, 'hero');
  const copy = append(node('div', undefined, 'hero-copy'), node('div', 'ONE PLACE TO OVERSEE IT ALL.', 'eyebrow'), node('h2', 'Jouw infrastructuur. Eén helder overzicht.'), node('p', 'Van de eerste VM tot je volgende deployment. Beheer je servers, toegang en applicaties vanuit één werkruimte.'), button('Mijn servers bekijken', servers, 'primary'));
  if (me.actor.role === 'admin') copy.append(button('VM uitrollen', provisionPage)); hero.append(copy); root.append(hero);
  const stats = node('div', undefined, 'stats-grid dashboard-stats');
  for (const [label, value, symbol, detail, page] of [
    ['Beheerde servers', data.counts.servers, 'server', 'Geregistreerd voor SSH-beheer'],
    ['Stacks', data.counts.stacks, 'layers', 'Beheerd via Coolify'],
    ['Actieve taken', data.counts.activeJobs, 'activity', 'Actieve taken bekijken →', 'active-tasks'],
  ]) {
    const card = page ? routeLink(page, '', 'stat-card active-tasks-tile') : node('div', undefined, 'stat-card');
    stats.append(append(card, node('span', label, 'stat-label'), node('strong', value, 'stat-value'), icon(symbol), node('small', detail)));
  }
  root.append(stats);
  const monitoring=panel('Beschikbaarheid');monitoring.classList.add('monitoring-panel');root.append(monitoring);loadKumaDashboard(monitoring);
  if (me.actor.role === 'admin') {
    const cluster = panel('Proxmox-omgeving');
    cluster.classList.add('workspace-cluster');
    hero.after(cluster);
    loadProxmoxInventory(cluster, true);
  }
  const columns = node('div', undefined, 'dashboard-columns'); const recent = panel('Mijn servers');
  recent.replaceChildren(append(node('div', undefined, 'section-heading'), node('h2', 'Mijn servers'), routeLink('servers', 'Alle servers →', 'text-link')));
  for (const server of data.servers.slice(0, 4)) {
    const row = node('div', undefined, 'server-row'); row.append(append(node('span', undefined, 'server-symbol'), icon('server')), append(node('div', undefined, 'server-info'), node('strong', server.name), node('small', server.host)), node('span', server.observedAt ? 'Geïnventariseerd' : 'Nog geen inventaris', server.observedAt ? 'tag' : 'tag neutral'), button('Openen', () => serverPage(server.id))); recent.append(row);
  }
  if (!data.servers.length) recent.append(emptyState('Nog geen servers', 'Voeg een server toe of laat een beheerder toegang aan je account geven.'));
  const quick = panel('Snel naar');
  if (me.actor.role === 'admin') quick.append(shortcut('Een VM uitrollen', 'Template, netwerk en SSH-gebruikers', 'plus', 'provision'));
  quick.append(shortcut('Mijn applicaties', 'Projecten en automatische deployments', 'box', 'applications'), shortcut('GitLab koppelen', 'Je eigen repositories, jouw account', 'git', 'gitlab'));
  if (me.actor.role === 'admin') quick.append(shortcut('Uptime Kuma', 'Centrale beschikbaarheidsbewaking op deze hub', 'activity', 'settings/monitoring'),shortcut('Ansible beheren','GitLab-playbooks en standaardpakketten','activity','settings/ansible'));
  if (me.actor.role === 'admin') quick.append(shortcut('Koppelingen instellen', 'Proxmox, Authentik en GitLab', 'settings', 'settings'));
  columns.append(recent, quick); root.append(columns);
  const lower = node('div', undefined, 'dashboard-columns'); const tasks = panel('Recente taken');
  tasks.replaceChildren(append(node('div', undefined, 'section-heading'), node('h2', 'Recente taken'), routeLink('deployments', 'Alle taken →', 'text-link')));
  const recentJobs=[...data.jobs,...(data.managementRuns || [])].sort((a,b)=>b.created.localeCompare(a.created));
  tasks.append(recentJobs.length ? table(['Server', 'Actie', 'Status'], recentJobs.slice(0, 5).map(job => [data.servers.find(server => server.id === job.serverId)?.name || 'Server', job.action.startsWith('ansible:') ? job.action : job.action === 'deploy' ? 'Deployment' : 'Inventarisatie', statusTag(job.state)])) : emptyState('Nog geen taken', 'Inventarisaties en deployments verschijnen hier.', 'activity'));
  const connections = panel('Mijn koppelingen');
  const entries = [{
    title: 'GitLab',
    state: git.connected ? 'Gekoppeld' : git.base ? 'Koppelen' : 'Niet beschikbaar',
    detail: git.connected ? 'Gekoppeld als ' + git.username : git.base ? 'Koppel je GitLab-account voor toegang tot je repositories.' : 'De beheerder moet eerst de GitLab-server instellen.',
    complete: git.connected,
  }];
  if (!me.actor.localLogin && !me.actor.sub.startsWith('local:')) {
    entries.push({
      title: 'Authentik-achtergrondtoegang',
      state: git.backgroundAccess ? 'Geautoriseerd' : 'Autoriseren',
      detail: 'Voor automatische deployments terwijl je bent uitgelogd.',
      complete: git.backgroundAccess,
    });
  }
  for (const entry of entries) {
    const link = routeLink('gitlab', '', 'connection-row');
    link.append(
      node('span', undefined, 'connection-dot' + (entry.complete ? ' configured' : '')),
      append(node('span', undefined, 'connection-name'), node('span', entry.title), node('small', entry.detail)),
      node('span', entry.state, entry.complete ? 'tag' : 'tag neutral'),
    );
    connections.append(link);
  }
  if (me.actor.role === 'admin') {
    connections.append(routeLink('settings', 'Centrale instellingen →', 'text-link'));
  }
  lower.append(tasks, connections); lower.style.marginTop = '22px'; root.append(lower);
  root.querySelector('.page-heading').classList.add('workspace-heading');hero.classList.add('workspace-strip');
  copy.querySelector('h2').textContent='Je infrastructuur in beeld';copy.querySelector('p').remove();
  const board=node('div',undefined,'workspace-board');root.append(board);
  monitoring.classList.add('workspace-monitoring');recent.classList.add('workspace-servers');tasks.classList.add('workspace-tasks');connections.classList.add('workspace-connections');
  const side=node('div',undefined,'workspace-side');side.append(recent,tasks,connections);board.append(stats,monitoring,side);
  const shortcuts=append(node('details',undefined,'workspace-shortcuts panel'),node('summary','Snelle acties'));shortcuts.append(quick);board.append(shortcuts);
  columns.remove();lower.remove();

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

async function servers() {
  clear(me.actor.role==='admin' ? 'Servers' : 'Mijn servers', 'Proxmox-resources en servers die voor SSH-beheer zijn geregistreerd.', 'servers');
  let cluster;
  if(me.actor.role==='admin') { cluster=panel('VM’s op Proxmox'); cluster.append(node('p','Proxmox-resources ophalen…','muted')); root.append(cluster); }
  root.append(node('h2','Beheerde servers'));
  const grid = node('div', undefined, 'managed-server-list');
  const data = await api('/overview');
  const rows = data.servers.filter(server => !searchQuery || `${server.name} ${server.host}`.toLowerCase().includes(searchQuery.toLowerCase()));
  const counts = new Map();
  if (searchQuery) root.append(node('p', `${rows.length} resultaat/resultaten voor “${searchQuery}”.`, 'muted'), button('Zoekfilter wissen', async () => { searchQuery = ''; document.querySelector('#global-search').value = ''; await servers(); }));
  for (const server of rows) {
    const card=node('div',undefined,'managed-server-row');
    const identity=append(node('div',undefined,'managed-server-identity'),append(node('span',undefined,'server-symbol'),icon('server')),append(node('div'),node('strong',server.name),node('small',`${server.host}:${server.port}`)));
    const count = node('span', server.containerCount == null ? 'Docker-telling onbekend' : `${server.containerCount} containers`);
    counts.set(server.id, count);
    card.append(identity,node('span',server.observedAt ? 'Inventaris beschikbaar' : 'Nog geen inventaris',server.observedAt ? 'tag' : 'tag neutral'),append(node('span',undefined,'managed-server-meta'),count,document.createTextNode(` · ${server.sshUser}`)),button('Server openen →',()=>serverPage(server.id),'primary'));grid.append(card);
  }
  if (!rows.length) grid.append(emptyState(searchQuery ? 'Geen servers gevonden' : 'Nog geen servers toegewezen', searchQuery ? 'Probeer een andere naam of een IP-adres.' : 'Een beheerder kan servers koppelen aan jouw account of groep.'));
  root.append(grid);
  if (counts.size) refreshDockerCounts(grid, latest => {
    const values = new Map(latest?.servers.map(server => [server.id, server.containerCount]));
    for (const [id, count] of counts) {
      const value = values.get(id);
      count.textContent = value == null ? 'Docker-telling onbekend' : `${value} containers`;
    }
  });
  if (me.actor.role === 'admin') root.append(append(node('details'), node('summary', '+ Server toevoegen'), serverForm()));
  if(cluster) loadProxmoxInventory(cluster);
}
async function loadProxmoxInventory(container, compact=false) {
  const title=compact ? 'Proxmox-omgeving' : 'VM’s op Proxmox';
  container.replaceChildren(node('h2',title),node('p','Proxmox-resources ophalen…','muted'));
  try {
    const data=await api('/proxmox/inventory'); if(!container.isConnected) return;
    const refresh = button('Vernieuwen', () => loadProxmoxInventory(container, compact));
    const header = append(node('div', undefined, 'section-heading'), node('h2', title));
    if (compact && data.configured) {
      header.append(append(node('div', undefined, 'proxmox-bar-actions'), routeLink('servers', 'Alle Proxmox-VM’s bekijken →', 'button'), refresh));
    } else {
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
    filters.append(status,target);container.append(filters);const listing=node('div');container.append(listing);
    const memory=value=>value==null ? '—' : (value/(1024**3)).toLocaleString('nl-NL',{maximumFractionDigits:1})+' GiB';
    function draw() {
      const rows=data.guests.filter(vm=>(!status.value || vm.status===status.value) && (!target.value || vm.node===target.value) && (!searchQuery || `${vm.name} ${vm.vmid} ${vm.node}`.toLowerCase().includes(searchQuery.toLowerCase())));
      listing.replaceChildren(rows.length ? table(['VMID','Naam','Type','Node','Status','vCPU','RAM in gebruik / toegewezen'],rows.map(vm=>[vm.vmid,button(vm.name,()=>vm.serverId?serverPage(vm.serverId):navigate('proxmox/'+vm.vmid)),vm.type==='lxc'?'LXC':'VM',vm.node,node('span',({running:'Draaiend',stopped:'Gestopt',paused:'Gepauzeerd',unknown:'Onbekend'})[vm.status] || vm.status,vm.status==='running'?'tag':'tag neutral'),vm.cpus ?? '—',memory(vm.memory)+' / '+memory(vm.maxMemory)])) : emptyState('Geen VM’s gevonden',data.guests.length ? 'Pas je zoekterm of filters aan.' : 'Het token ziet geen VM’s. Controleer de Proxmox-rechten.'));
    }
    status.addEventListener('change',draw);target.addEventListener('change',draw);draw();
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
  if (location.hash !== '#server/'+encodeURIComponent(id)) history.pushState(null, '', '#server/'+encodeURIComponent(id));
  clear('Server laden…', 'De inventaris en applicaties worden opgehaald.', 'servers');
  const data = await api(`/servers/${id}`);
  const inventoryTime=data.snapshot?.observedAt?new Date(data.snapshot.observedAt).toLocaleString('nl-NL',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}):'nog niet opgehaald';
  clear(data.server.name, `${data.server.host} · Inventaris ${inventoryTime}`, 'servers');
  const heading=root.querySelector('.page-heading');heading.classList.add('server-heading');
  let refreshInventory,inventoryButton;
  if (data.deploy){inventoryButton=button('Inventaris vernieuwen',()=>refreshInventory(true));inventoryButton.disabled=true;heading.append(inventoryButton);}
  const inventoryStatus=node('small',undefined,'server-inventory-status');heading.firstElementChild.append(inventoryStatus);
  const summary=node('p',data.snapshot?.observedAt ? `${data.snapshot.containers?.length || 0} applicatiecontainers · ${data.snapshot.packages?.length || 0} ${(data.snapshot.packages?.length===1) ? 'pakket' : 'pakketten'} · ${data.snapshot.services?.length || 0} ${(data.snapshot.services?.length===1) ? 'service' : 'services'}` : 'Inventaris nog niet beschikbaar; aantallen volgen na het ophalen.', 'muted'); summary.hidden=true;root.append(summary);
  const stacks = data.apps.filter(app => app.engine === 'coolify');
  const overview = serverOverview(id, data, tab => {
    selectTab(tab);
    document.getElementById('server-tab-'+tab)?.focus();
  });
  root.append(overview);
  const stackShortcut = data.server.isHub && !stacks.length
    ? routeLink('stacks', 'Stacks op deploymenthosts →', 'button')
    : button('Stacks op deze server ('+stacks.length+')', () => selectTab('coolify'));
  stackShortcut.dataset.stacksShortcut = '';
  const health = overview.querySelector('.server-health-card');
  if (data.server.databaseHost) {
    health.append(node('p', 'Databasehost' + (data.server.environment ? ' · ' + vmEnvironmentLabels[data.server.environment] : ''), 'tag'),
      node('p', 'pgAdmin is bereikbaar via een SSH-tunnel vanaf poort 5050 op deze VM.', 'muted'));
    if (data.server.environment === 'test' && /^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)[\d.]+$/.test(data.server.host)) {
      const pgadmin = node('a', 'pgAdmin openen via LAN ↗', 'button');
      pgadmin.href = `http://${data.server.host}:5050/`;
      pgadmin.target = '_blank';
      pgadmin.rel = 'noopener noreferrer';
      health.append(pgadmin);
    }
  } else {
    health.append(stackShortcut);
    if (data.server.environment) health.append(node('p', vmEnvironmentLabels[data.server.environment], 'tag'));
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
    const card = panel(app.slug); card.append(node('p', `GitLab-project ${app.project} · hostpoort ${app.port} → container ${app.containerPort}`));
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
  await serverCoolifyPanel(id, stacks, data.deploy, data.server.isHub);
  const tabs = node('div', undefined, 'server-tabs'); tabs.setAttribute('role', 'tablist'); tabs.setAttribute('aria-label', 'Serveronderdelen');
  const canOpenInfrastructure = !data.server.isHub && (data.deploy || (data.retiring && me.actor.role === 'admin'));
  if (data.retiring && canOpenInfrastructure && !data.deploy) retirementAction = await serverInfrastructurePanel(id);
  const groups = [
    ['Status', [['overview', 'Overzicht'], ['jobs', 'Taken']]],
    ['Workloads', [['coolify', 'Stacks'], ['containers', 'Containers'], ['apps', 'Applicaties']]],
    ['Systeem', [
      ['software', 'Software & services'],
      ...(canOpenInfrastructure ? [['infrastructure', 'VM-beheer']] : []),
      ...(renderHubZabbix || (data.deploy && !data.server.isHub) ? [['management', 'Ansible'], ['zabbix', 'Zabbix']] : []),
    ]],
    ['Toegang', [
      ...(data.deploy && me.actor.role === 'admin' ? [['access', 'Toegang & verbinding']] : []),
      ...(data.deploy && !data.server.isHub ? [['ssh', 'SSH & sudo']] : []),
    ]],
  ];
  const sections = groups.flatMap(([, items]) => items);
  function selectTab(key) {
    currentServerTab = key;
    tabs.querySelectorAll('[role=tab]').forEach(item => { const active = item.dataset.tab === key; item.setAttribute('aria-selected', String(active)); item.tabIndex = active ? 0 : -1; });
    root.querySelectorAll('.server-tab-panel').forEach(item => { item.hidden = item.dataset.panel !== key; item.setAttribute('role', 'tabpanel'); item.setAttribute('aria-labelledby', 'server-tab-'+item.dataset.panel); item.id = 'server-panel-'+item.dataset.panel; });
  }
  for (const [label, items] of groups) {
    if (!items.length) continue;
    const group = node('div', undefined, 'server-tab-group');
    group.setAttribute('role', 'presentation');
    const caption = node('span', label, 'server-tab-caption');
    caption.setAttribute('aria-hidden', 'true');
    const controls = node('div', undefined, 'server-tab-controls');
    for (const [key, title] of items) {
      const item = button(title, () => selectTab(key)); item.id = 'server-tab-'+key; item.dataset.tab = key; item.setAttribute('role', 'tab'); item.setAttribute('aria-controls', 'server-panel-'+key);
      item.addEventListener('keydown', event => {
        const index = sections.findIndex(row => row[0] === key);
        const next = event.key === 'ArrowRight' ? (index + 1) % sections.length : event.key === 'ArrowLeft' ? (index + sections.length - 1) % sections.length : event.key === 'Home' ? 0 : event.key === 'End' ? sections.length - 1 : null;
        if (next !== null) { event.preventDefault(); selectTab(sections[next][0]); tabs.querySelector('[data-tab="'+sections[next][0]+'"]').focus(); }
      });
      controls.append(item);
    }
    group.append(caption, controls);
    tabs.append(group);
  }
  root.insertBefore(append(node('div', undefined, 'server-navigation'), tabs, retirementAction), overview);
  selectTab(sections.some(([key]) => key === currentServerTab) ? currentServerTab : 'overview');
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
  if (data.server.isHub) {
    const system = snapshot?.systemDocker;
    section.append(dockerInventoryGroup('Systeem-Docker op de hub', system?.containers, system?.observedAt, system?.stale));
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
      if(manual && current.deploy){
        response=await api('/servers/'+id+'/refresh','POST',{automatic:false});if(!anchor.isConnected)return;
      }
      const latest=await api('/servers/'+id);if(!anchor.isConnected)return;current=latest;apply(latest);
      const active=latest.jobs.find(job=>job.value.action==='inventory' && ['queued','running'].includes(job.state));
      const last=latest.jobs.find(job=>job.value.action==='inventory');
      const failed=['failed','interrupted'].includes(last?.state) && (!latest.snapshot?.observedAt || Date.parse(last.created)>Date.parse(latest.snapshot.observedAt));
      status.classList.toggle('inventory-error',Boolean(failed));
      describe(active?'Inventarisatie '+(active.state==='queued'?'in wachtrij':'wordt uitgevoerd')+' · resultaatcontrole iedere 4 seconden.':failed?'Inventarisatie mislukt. De vorige gegevens blijven zichtbaar.'+((latest.inventory?.enabled ?? true)?' De achtergrondtaak probeert het later opnieuw.':' Achtergrondinventarisatie is uitgeschakeld.'):response?.state==='busy'?'Andere servertaak actief; inventarisatie wordt uitgesteld.':(latest.inventory?.enabled ?? true)?'Achtergrondinventarisatie iedere '+(latest.inventory?.intervalMinutes ?? 5)+' minuten · weergave bijgewerkt '+new Date().toLocaleTimeString('nl-NL')+'.':'Achtergrondinventarisatie uitgeschakeld · weergave wordt automatisch gecontroleerd.');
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
  ]);
  results.replaceChildren(rows.length ? table(['Tijd','Actie','Status'],rows) : node('p','Nog geen taken geregistreerd.','muted'));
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
  for(const [label,value,detail,tab,symbol] of [[data.server.isHub?'Docker-containers':'Applicatiecontainers',serverContainerCount(data),data.server.isHub?'Systeem-Docker op de hub':'Rootless Docker','containers','box'],['Applicaties',data.apps.length,'Gekoppelde GitLab-projecten','apps','layers'],['Softwarepakketten',snapshot?.observedAt?(snapshot.packages?.length || 0):'-','Volgens de laatste inventaris','software','list'],['Services met fouten',snapshot?.observedAt?failed.length:'-','Volgens de laatste inventaris','software','activity']]) {
    stats.append(append(button('',()=>openTab(tab),'stat-card server-dashboard-tile'),node('span',label,'stat-label'),node('strong',value,'stat-value'),icon(symbol),node('small',detail)));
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
  const recent=panel('Recente taken');recent.classList.add('server-recent-card');secondary.append(recent);
  recent.append(node('div',undefined,'server-dashboard-tasks'),button('Alle taken bekijken',()=>openTab('jobs'),'text-link'));
  renderRecentServerTasks(recent,data.jobs);
  if(data.deploy && !data.server.isHub){
    const ansible=panel('Recent Ansible-beheer');ansible.classList.add('server-ansible-card');secondary.append(ansible);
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

async function settings(section = '') {
  if (section === 'email') return emailSettingsPage();
  if (section === 'databases') return databaseHostSettingsPage();
  const titles = { general: 'Algemeen', proxmox: 'Proxmox', authentik: 'Authentik', gitlab: 'GitLab-server' };
  clear(titles[section] || 'Instellingen', 'Beheer de hub en de verbindingen met jouw omgeving.', section ? 'settings/'+section : 'settings');
  if (!section) {
    const grid = node('div', undefined, 'settings-grid');
    const groups = [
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
      ['Algemeen', [
        ['general', 'Naam van de hub'],
        ['branding', 'Logo, achtergrond en kleuren'],
        ['email', 'SMTP en welkomstmail'],
      ]],
    ];
    for (const [label, entries] of groups) {
      const group = panel(label);
      group.classList.add('settings-group');
      for (const [key, description] of entries) {
        const page = 'settings/'+key;
        const [title, , symbol] = pageInfo[page];
        group.append(shortcut(title, description, symbol, page));
      }
      grid.append(group);
    }
    root.append(grid); return;
  }
  const data = await api('/settings');
  root.append(routeLink('settings', '← Alle instellingen', 'text-link'));
  const form = panel(titles[section]); form.classList.add('settings-form'); root.append(form);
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
  if (section === 'proxmox') {
    input('url', 'Proxmox API-URL (HTTPS, meestal poort 8006)', data.proxmox?.url, 'url');
    input('tokenId', 'Proxmox token-ID (gebruiker@realm!token)', data.proxmox?.tokenId);
    input('tokenSecret', data.proxmox?.hasSecret ? 'Nieuw Proxmox-secret (leeg = behouden)' : 'Proxmox tokensecret', '', 'password');
    form.append(node('p', 'Sla de koppeling eerst op en test daarna de verbinding. Bij een andere API-URL moet je opnieuw een standaardtemplate kiezen.', 'muted'));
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
  form.append(button('Instellingen opslaan', async () => {
    const payload = { name:data.name, gitlabUrl:data.gitlabUrl, authMode:data.authMode, proxmox:{url:data.proxmox?.url || '',tokenId:data.proxmox?.tokenId || '',tokenSecret:''}, oidc:Object.fromEntries(['issuer','clientId','adminGroup','operatorGroup','viewerGroup'].map(key=>[key,data.oidc[key]])) };
    payload.oidc.clientSecret='';
    for (const [key,element] of Object.entries(fields)) {
      if (section==='proxmox') payload.proxmox[key]=element.value;
      else if (section==='authentik' && key!=='authMode') payload.oidc[key]=element.value;
      else payload[key]=element.value;
    }
    await api('/settings','POST',payload); await session(false); await settings(section); notice('Instellingen opgeslagen.');
  },'primary'));
  if (section==='proxmox') form.append(button('Opgeslagen Proxmox-koppeling testen',async()=> { const result=await api('/proxmox/test','POST',{}); notice('Proxmox verbonden: '+result.resources.length+' resources zichtbaar.'); }), routeLink('templates','Templates beheren →','button'));
  if (section==='proxmox') {
    const trust=panel('Proxmox-certificaat vertrouwen'); trust.classList.add('settings-form');
    trust.append(node('p',data.proxmox?.hasCa ? 'Een eigen Proxmox-CA is ingesteld. Certificaat- en hostnaamcontrole blijven actief.' : 'Gebruik bij een eigen Proxmox-CA het publieke bestand /etc/pve/pve-root-ca.pem van de Proxmox-server.','muted'));
    const certificate=field(trust,'Publiek CA-certificaat (PEM of CRT; maximaal 64 KB)','','file'); certificate.accept='.pem,.crt';
    trust.append(button('CA uploaden',async()=> { if(!certificate.files[0]) throw new Error('Kies eerst een publiek CA-certificaat.'); const payload=new FormData(); payload.set('certificate',certificate.files[0]); await api('/proxmox/ca','POST',payload); await settings('proxmox'); notice('Proxmox-CA opgeslagen. Je kunt de koppeling nu testen.'); },'primary'));
    if(data.proxmox?.hasCa) trust.append(button('Terug naar standaard certificaatvertrouwen',async()=>{await api('/proxmox/ca','DELETE');await settings('proxmox');notice('Eigen Proxmox-CA verwijderd.');}));
    root.append(trust);
  }
  if (section==='authentik') { const test=node('a','Test Authentik-login','button'); test.href='/auth/authentik/redirect?test=1'; form.append(test); }
}
async function applicationsPage() {
  clear('Applicaties','Jouw gekoppelde projecten en automatische deployments.','applications');
  const data=await api('/overview');
  const grid=node('div',undefined,'grid');
  for (const app of data.applications) {
    const card=panel(app.slug); card.append(node('p',data.servers.find(s=>s.id===app.serverId)?.name || 'Server'),node('p',`Project ${app.project} · poort ${app.port}`,'muted'),node('span',app.autoDeploy ? 'Automatisch · '+app.autoBranch : 'Handmatige deployment','tag neutral'),button('Applicatie beheren',()=>app.engine==='coolify'?navigate('stack/'+app.id):serverPage(app.serverId,'apps'))); grid.append(card);
  }
  root.append(data.applications.length ? grid : emptyState('Nog geen applicaties','Open een server om een GitLab-project toe te voegen.','box'), routeLink('gitlab','Mijn GitLab koppelen →','text-link'));
}
async function deploymentsPage() {
  clear('Taken & deployments','Deployments, inventarisaties en Ansible-beheer binnen jouw toegangsrechten.','deployments');
  const data=await api('/overview');const jobs=[...data.jobs,...(data.managementRuns || [])].sort((a,b)=>b.created.localeCompare(a.created)).slice(0,50);
  root.append(jobs.length ? table(['Tijd','Server','Actie','Status','Commit / resultaat'],jobs.map(job=>[new Date(job.created).toLocaleString('nl-NL'),button(data.servers.find(s=>s.id===job.serverId)?.name || 'Server',()=>serverPage(job.serverId,job.action.startsWith('ansible:')?'management':'jobs')),job.action,statusTag(job.state),job.error || job.commit || job.sha || '—'])) : emptyState('Nog geen taken','Inventarisaties, deployments en Ansible-taken verschijnen hier.','activity'));
}
async function activeTasksPage() {
  clear('Actieve taken', 'Taken in de wachtrij of in uitvoering.', 'active-tasks');
  const data = await api('/overview?active=1');
  const rows = [
    ...[...data.jobs, ...data.managementRuns].map(job => ({
      ...job,
      name: data.servers.find(server => server.id === job.serverId)?.name || 'Server',
      detail: job.commit || job.sha || '—',
    })),
    ...data.provisions.map(vm => ({...vm, name: vm.name+' · VMID '+vm.vmid, action: 'VM-uitrol', detail: vm.stage})),
  ].sort((a, b) => b.created.localeCompare(a.created));
  root.append(button('Vernieuwen', () => navigate('active-tasks')), routeLink('deployments', 'Alle taken →', 'text-link'));
  root.append(rows.length
    ? table(['Tijd', 'Server / VM', 'Actie', 'Status', 'Stap / commit'], rows.map(job => [
      new Date(job.created).toLocaleString('nl-NL'), job.name, job.action, statusTag(job.state), job.detail,
    ]))
    : emptyState('Geen actieve taken', 'Er staan geen zichtbare taken in de wachtrij of in uitvoering.', 'activity'));
}
async function accountPage() {
  clear('Mijn account','Jouw identiteit, rol en persoonlijke instellingen.','account');
  const info=panel(me.actor.name); info.append(node('p',`Rol: ${roleLabels[me.actor.role]}`),node('p','Groepen: '+(me.actor.groups.map(groupLabel).join(', ') || 'Geen')),routeLink('gitlab','Mijn GitLab beheren →','text-link')); root.append(info);
  await personalSshPanel();
  await myDatabasesPanel();
  if (me.actor.localLogin) {
    const form=panel(me.actor.sub==='local:breakglass' ? 'Noodwachtwoord wijzigen' : 'Lokaal wachtwoord wijzigen'); form.classList.add('settings-form'); const current=field(form,'Huidig wachtwoord','','password'); const next=field(form,'Nieuw wachtwoord (minimaal 16 tekens)','','password');
    form.append(button('Wachtwoord wijzigen en sessies beëindigen',async()=> { await api('/password','POST',{current:current.value,password:next.value}); location.href='/login'; },'primary')); root.append(form);
  }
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
      a…24767 tokens truncated…len');root.append(profiles);const rows=node('div');profiles.append(rows);const entries=[];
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
    routeLink('stack/'+stack.id, stack.slug, 'text-link'),
    node('span', stack.statusObservedAt && Date.now()-new Date(stack.statusObservedAt).getTime()>120000
      ? 'Status verouderd' : stackStatusLabel(stack.status), 'tag neutral'),
  ])) : node('p', 'Je hebt geen zichtbare stacks op deze server.', 'muted'));
  if (!canManageServer) return;

  const data = await api('/servers/'+id+'/coolify');
  const status=node('p','Koppeling: '+({unlinked:'Niet gekoppeld',queued:'In wachtrij',running:'Wordt ingericht',ready:'Gereed',unlinking:'Ontkoppeling loopt',failed:'Mislukt'}[data.state] || 'Onbekend'));section.append(status);
  if (data.canSetSelfService) {
    const enabled = field(section, 'Gebruikers met toegang tot deze VM mogen eigen stacks uitrollen', '', 'checkbox');
    enabled.checked = data.selfService;
    section.append(button('Stacktoegang opslaan', async () => {
      await api('/servers/'+id+'/coolify/self-service', 'PUT', {enabled: enabled.checked});
      notice('Stacktoegang opgeslagen.');
    }));
  }
  if(data.error)section.append(node('p',data.error,'monitoring-warning'));
  if(data.canUnlink && !stacks.length) {
    section.append(button('Lege VM ontkoppelen van Coolify', async () => {
      if (!confirm('Het lege Coolify-project, de serverregistratie en bijbehorende Coolify-sleutel opruimen? De VM blijft bestaan.')) return;
      await api('/servers/'+id+'/coolify', 'DELETE', {confirm: true});
      await serverPage(id, 'coolify');
      notice('Coolify-koppeling opgeruimd.');
    }));
  }
  if(data.canLink && !['ready','queued','running','unlinking'].includes(data.state)){
    const environment=selectInput(section,'Omgeving',[['test','Test'],['acceptatie','Acceptatie / semi-productie'],['productie','Productie']],data.environment);
    section.append(node('p','Koppelen richt een apart technisch account met sudo en een systeem-Dockeromgeving in. Remote root-login blijft uit; bestaande rootless applicaties blijven behouden.','muted'));
    section.append(button('VM bewust aan Coolify koppelen',async()=>{if(!confirm('Deze VM koppelen en het technische Coolify-account met volledige sudo-rechten inrichten?'))return;await api('/servers/'+id+'/coolify','POST',{confirm:true,environment:environment.value});await serverPage(id,'coolify');notice('Coolify-koppeling ingepland.');},'primary'));
  }
  if(['queued','running'].includes(data.state)){
    const poll=async()=>{if(!section.isConnected)return;try{const latest=await api('/servers/'+id+'/coolify');status.textContent='Koppeling: '+latest.state;if(['ready','failed'].includes(latest.state)){section.append(button('Resultaat bekijken',()=>serverPage(id,'coolify')));return;}}catch(error){if(error.name!=='AbortError')status.textContent='Status tijdelijk niet bereikbaar.';}setTimeout(poll,8000);};setTimeout(poll,8000);
  }
}
async function stacksPage() {
  clear('Stacks','Applicaties per omgeving, met eigen toegang en beheer.','stacks');
  const [data,options,catalog]=await Promise.all([api('/stacks'),api('/stack-options'),api('/stack-catalog')]);
  const list=panel('Mijn stacks');root.append(list);
    const filterBar=node('div',undefined,'grid');list.append(filterBar);const search=field(filterBar,'Zoek stack, host of image','');const environment=selectInput(filterBar,'Omgeving',[['','Alle omgevingen'],['test','Test'],['acceptatie','Acceptatie / semi-productie'],['productie','Productie']],'');const results=node('div');list.append(results);
  const draw=()=>{const rows=data.filter(stack=>(!environment.value || stack.environment===environment.value) && ([stack.name, stack.serverName, stack.owner, ...(stack.declaredImages || []).map(image => image.reference)].join(' ')).toLowerCase().includes(search.value.toLowerCase()));results.replaceChildren(rows.length?table(['Stack','Omgeving','Deploymenthost','Status','Eigenaar','Toegang',''],rows.map(stack=>[stack.name,stack.environment,stack.serverName,node('span',stack.statusObservedAt && Date.now()-new Date(stack.statusObservedAt).getTime()>120000?'Status verouderd':stackStatusLabel(stack.status),'tag neutral'),stack.owner,stack.canManage?'Beheren':'Bekijken',button('Openen',()=>navigate('stack/'+stack.id))])):node('p','Geen stacks binnen deze selectie.','muted'));};search.addEventListener('input',draw);environment.addEventListener('change',draw);draw();
  if (me.actor.role === 'admin') appendStackUpdatePanel(list, environment, data);
  if (!options.servers.length) {
    list.append(node('p', 'Een beheerder kan je toegang geven tot een deployment-VM. Daarna kun je hier een eigen stack aanmaken.', 'muted'));
    return;
  }
  const create=append(node('details'),node('summary','Nieuwe stack'));root.append(create);const form=panel('Stack aanmaken');create.append(form);const grid=node('div',undefined,'grid');form.append(grid);
  const name=field(grid,'Stacknaam','');const server=selectInput(grid,'Deploymenthost',options.servers.map(item=>[item.id,item.name+' · '+item.environment]),options.servers[0].id);
  const owner=selectInput(grid,'Eigenaar',options.owners.map(item=>[String(item.id),item.name]),String(me.actor.id));
  const profile=selectInput(grid,'Standaardprofiel',[['','Eigen GitLab-applicatie'],...options.profiles.map(item=>[item.id,item.name])],'');
  const project=selectInput(grid,'GitLab-project',[],'');const branch=field(grid,'Branch','main');const buildPack=selectInput(grid,'Buildmethode',[['dockerfile','Dockerfile'],['dockercompose','Docker Compose']],'dockerfile');
  const recipe=selectInput(grid,'Stackcatalogus',[['','Eigen configuratie'],...catalog.profiles.map(item=>[item.id,item.name])],'');
  const databaseMode=selectInput(grid,'Database',[['none','Geen database'],['stack','Database binnen de stack'],['central','Account op centrale database']],'none');
  const path=field(grid,'Bestand in repository','/Dockerfile');const port=field(grid,'Gereserveerde hostpoort',20080,'number');const container=field(grid,'Containerpoort',8080,'number');
  const domain=field(grid,'Domein (optioneel)','');domain.placeholder='app.'+(options.routing?.baseDomain || 'apps.jouwdomein.nl');domain.disabled=!options.routing?.enabled;const exposure=selectInput(grid,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],'internal');const publish=field(form,'Externe publicatie bevestigen','','checkbox');
  const budget=stackResourceFields(form,{memoryMiB:Math.min(1536,catalog.maximum.memoryMiB),cpus:Math.min(2,catalog.maximum.cpus),pids:Math.min(384,catalog.maximum.pids)});
  const instructions=node('p','Kies een profiel of gebruik je eigen GitLab-configuratie. Iedere container krijgt een eindige resourcegrens.','muted');form.append(instructions);
  const download=button('Compose-sjabloon downloaden',async()=>{const result=await api('/stack-catalog/'+recipe.value+'/compose?databaseMode='+databaseMode.value);const url=URL.createObjectURL(new Blob([result.compose+'\n'],{type:'text/yaml'}));const link=node('a');link.href=url;link.download=result.filename;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);});download.hidden=true;form.append(download);
  const updateRecipe=()=>{const selected=catalog.profiles.find(item=>item.id===recipe.value);download.hidden=!selected;profile.disabled=Boolean(selected);buildPack.disabled=Boolean(selected);path.disabled=Boolean(selected);databaseMode.disabled=!selected?.database;if(selected){profile.value='';project.disabled=false;branch.disabled=false;buildPack.value='dockercompose';path.value='/docker-compose.yml';container.value=selected.port;if(!selected.database)databaseMode.value='none';else if(databaseMode.value==='none'||(databaseMode.value==='central'&&(!catalog.central.enabled||catalog.central.engine!==selected.database)))databaseMode.value='stack';instructions.textContent=selected.description+' Download het sjabloon en commit dit als docker-compose.yml naast je eigen HTTP-Dockerfile in GitLab. Geheimen worden automatisch ingevuld; migraties en applicatieconfiguratie horen bij je eigen code.';}else{databaseMode.value='none';instructions.textContent='Eigen configuratie: stel in iedere Compose-service mem_limit, memswap_limit, cpus en pids_limit in. De som moet binnen het stackbudget blijven.';}};
  recipe.addEventListener('change',updateRecipe);databaseMode.addEventListener('change',()=>{if(databaseMode.value==='central'){const selected=catalog.profiles.find(item=>item.id===recipe.value);if(!catalog.central.enabled || selected?.database!==catalog.central.engine){databaseMode.value='stack';notice('Er is geen actieve centrale database met de juiste engine. Laat een Super user de koppeling instellen.');}}});
  form.append(button('Repositories ophalen',async()=>{const projects=await api('/stack-projects?ownerId='+owner.value);project.replaceChildren();projects.forEach(item=>{const option=node('option',item.name);option.value=String(item.id);project.append(option);});}));
  profile.addEventListener('change',()=>{const selected=options.profiles.find(item=>item.id===profile.value);for(const input of [project,branch,buildPack,path])input.disabled=Boolean(selected);if(selected){project.replaceChildren();const option=node('option','Standaardprofiel · project '+selected.project);option.value=String(selected.project);project.append(option);branch.value=selected.branch;buildPack.value=selected.buildPack;path.value=selected.path;}});
  buildPack.addEventListener('change',()=>{path.value=buildPack.value==='dockercompose'?'/docker-compose.yml':'/Dockerfile';});
  form.append(button('Stack aanmaken',async()=>{const result=await api('/stacks','POST',{serverId:server.value,ownerId:Number(owner.value),name:name.value,project:Number(project.value),branch:branch.value,buildPack:buildPack.value,path:path.value,profile:profile.value || null,domain:domain.value.trim()||null,exposure:exposure.value,publish:publish.checked,catalog:recipe.value || null,databaseMode:databaseMode.value,resources:budget(),port:Number(port.value),containerPort:Number(container.value)});await navigate('stack/'+result.id);},'primary'));
}
function appendStackUpdatePanel(list, environment, stacks) {
  const updates = append(node('details'), node('summary', 'Stackupdates'));
  const results = node('div');
  updates.append(
    node('p', 'Kies een omgeving en controleer of actieve stacks een andere commit op hun GitLab-branch hebben.', 'muted'),
    button('GitLab-commits controleren', async () => {
      const targetEnvironment = environment.value;
      if (!targetEnvironment) {
        results.replaceChildren(node('p', 'Kies eerst Test, Acceptatie of Productie.', 'muted'));
        return;
      }
      const candidates = stacks.filter(stack => stack.environment === targetEnvironment && stack.status?.startsWith('running'));
      results.replaceChildren(node('p', 'GitLab-commits voor '+targetEnvironment+' controleren…', 'muted'));
      const choices = [];
      const rows = [];
      for (const stack of candidates) {
        if (environment.value !== targetEnvironment) return;
        try {
          const update = await api('/stacks/'+stack.id+'/update-candidate');
          const selection = node('input');
          selection.type = 'checkbox';
          selection.setAttribute('aria-label', 'Update voor '+stack.name+' selecteren');
          const status = node('span', update.available ? 'Update beschikbaar' : 'Branch gelijk aan deployment');
          if (update.available) choices.push({stack, expectedCommit: update.candidate, selection, status});
          rows.push([stack.name, update.deployed, update.candidate, status, update.available ? selection : '']);
        } catch (error) {
          if (error.name === 'AbortError') return;
          rows.push([stack.name, '', '', error.message, '']);
        }
      }
      if (environment.value !== targetEnvironment) return;
      results.replaceChildren(rows.length ? table(['Stack', 'Gedeployed', 'GitLab-branch', 'Status', 'Selectie'], rows) : node('p', 'Geen actieve stacks in '+targetEnvironment+'.', 'muted'));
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

async function stackPage(id) {
  const data=await api('/stacks/'+id);clear(data.name,data.environment+' · '+data.serverName+' · '+data.owner,'stacks');root.append(data.canOpenServer ? button('← Stacks op '+data.serverName, () => serverPage(data.serverId, 'coolify'), 'text-link') : routeLink('stacks','← Alle stacks','text-link'));
  const grid=node('div',undefined,'grid');root.append(grid);const overview=panel('Stackoverzicht');grid.append(overview);const state=node('span',stackStatusLabel(data.status),'tag neutral');overview.append(state,node('p','GitLab-project '+data.project+' · '+data.branch,'muted'),node('p',data.buildPack==='dockercompose'?'Docker Compose-stack':'Dockerfile-applicatie','muted'));if(data.error)overview.append(node('p',data.error,'monitoring-warning'));
  const inventory = panel('Images uit de laatste geslaagde deployment');
  root.append(inventory);
  const inventoryBody = node('div');
  inventory.append(inventoryBody);
  function showRelease(release) {
    if (!release) {
      inventoryBody.replaceChildren(node('p', 'Er is nog geen image-inventaris voor deze deployment.', 'muted'));
      return;
    }
    inventoryBody.replaceChildren(
      node('p', 'Git-commit '+release.commit, 'muted'),
      release.observedImages?.length
        ? table(['Service', 'Image op de VM', 'Digest of lokaal image-ID'], release.observedImages.map(image => [image.service, image.reference, image.repoDigests.join(', ') || image.imageId]))
        : node('p', 'Geen images op de VM waargenomen bij deze deployment.', 'muted'),
    );
    if (release.observedImages?.length && release.observedAt) {
      inventoryBody.append(node('p','Gemeten op '+new Date(release.observedAt).toLocaleString('nl-NL'), 'muted'));
    }
    if (release.declaredImages.length) {
      inventoryBody.append(node('h3', 'Bronconfiguratie'),
        table(['Service', 'Image'], release.declaredImages.map(image => [image.service, image.reference || 'Gebouwd uit GitLab'])));
    }
  }
  showRelease(data.release);
  if(data.url){const link=node('a','Applicatie openen ↗','button');link.href=data.url;link.target='_blank';link.rel='noopener noreferrer';overview.append(link);}
  const jobs=panel('Recente deployments');jobs.classList.add('stack-jobs');grid.append(jobs);const jobList=node('div');jobs.append(jobList);const showJobs=rows=>jobList.replaceChildren(rows.length?table(data.canManage?['Tijd','Actie','Status','']:['Tijd','Actie','Status'],rows.map(job=>[new Date(job.created).toLocaleString('nl-NL',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}),({deploy:'Deployment','coolify:start':'Starten','coolify:stop':'Stoppen','coolify:restart':'Herstarten'})[job.action] || 'Beheeractie',statusTag(job.state),...(data.canManage?[button('Deploymentlog',async()=>{const details=await api('/stacks/'+id+'/jobs/'+job.id+'/logs');openStackLogs(data.name,details.logs);})]:[])])):node('p','Nog geen deployment gestart.','muted'));showJobs(data.jobs);
  if(data.maintenance)root.append(node('p','Deze stack wordt verhuisd. Beheeracties en automatische deployments zijn tijdelijk gepauzeerd.','monitoring-warning'));
  if(data.canManage && !data.maintenance){const controls=panel('Beheren');root.append(controls);const actions=node('div',undefined,'form-actions');controls.append(actions);
    for(const [action,label] of [['deploy','Deployen'],['start','Starten'],['restart','Herstarten'],['stop','Stoppen']])actions.append(button(label,async()=>{if(action==='stop'&&!confirm('Deze stack stoppen?'))return;await api('/stacks/'+id+'/actions','POST',{action});notice('Stacktaak ingepland.');},action==='deploy'?'primary':''));
    actions.append(button('Logs bekijken',async()=>{const result=await api('/stacks/'+id+'/logs');openStackLogs(data.name,result.logs);}));
    const automation=append(node('details'),node('summary','Automatisch deployen na een GitLab-push'));controls.append(automation);const autoBranch=field(automation,'GitLab-branch voor auto-deploy',data.autoBranch || data.branch);automation.append(button(data.autoDeploy?'Webhook vernieuwen':'Auto-deploy inschakelen',async()=>{await api('/apps/'+id+'/autodeploy','POST',{enabled:true,branch:autoBranch.value});notice('GitLab-webhook ingesteld.');}));if(data.autoDeploy)automation.append(button('Auto-deploy uitschakelen',async()=>{await api('/apps/'+id+'/autodeploy','POST',{enabled:false});notice('Auto-deploy uitgeschakeld.');}));
    const environment=append(node('details'),node('summary','Omgevingsvariabelen en secrets'));controls.append(environment);const values=field(environment,'Nieuwe waarden · KEY=VALUE per regel','','textarea');environment.append(node('p','Bestaande secretwaarden worden niet teruggelezen. Na opslaan moet je opnieuw deployen om wijzigingen toe te passen.','muted'),button('Waarden veilig opslaan',async()=>{const variables=values.value.split('\n').filter(line=>line.trim()).map(line=>{const split=line.indexOf('=');if(split<1)throw new Error('Gebruik KEY=VALUE per regel.');return {key:line.slice(0,split),value:line.slice(split+1)};});await api('/stacks/'+id+'/environment','PUT',{variables});values.value='';notice('Omgevingsvariabelen opgeslagen.');}));
  }
  if(data.canAssign){const access=append(node('details'),node('summary','Stackrechten instellen'));root.append(access);const options=await api('/stack-options');const fields=options.owners.map(user=>({id:user.id,input:selectInput(access,user.name,[['','Geen extra toegang'],['view','Bekijken'],['manage','Beheren']],data.access?.[String(user.id)] || '')}));const groupFields=(options.groups || []).map(name=>({name,input:selectInput(access,'Groep · '+groupLabel(name),[['','Geen extra toegang'],['view','Bekijken'],['manage','Beheren']],data.groupAccess?.[name] || '')}));access.append(node('p','De eigenaar en expliciete hostbeheerders houden toegang. Een extra stacktoewijzing geeft geen SSH of serverrechten.','muted'),button('Stackrechten opslaan',async()=>{await api('/stacks/'+id+'/access','PUT',{access:fields.filter(item=>item.input.value).map(item=>({userId:item.id,role:item.input.value})),groups:groupFields.filter(item=>item.input.value).map(item=>({name:item.name,role:item.input.value}))});notice('Stackrechten opgeslagen.');}));}
  await stackRoutingPanel(data);
  await stackResourcePanel(data);
  if(data.canAssign)await stackMovePanel(data);
  const poll=async()=>{if(!overview.isConnected)return;try{const latest=await api('/stacks/'+id);state.textContent=stackStatusLabel(latest.status);showJobs(latest.jobs);showRelease(latest.release);const routeState=root.querySelector('[data-routing-status]');if(routeState)routeState.textContent=routingStateLabel(latest.routing);}catch(error){if(error.name!=='AbortError')state.textContent='Status onbekend';}if(overview.isConnected)refreshTimer=setTimeout(poll,10000);};refreshTimer=setTimeout(poll,10000);
}
function openStackLogs(name,logs) {
  const dialog=node('dialog',undefined,'kuma-dialog');dialog.setAttribute('aria-label','Logs · '+name);
  const heading=node('div',undefined,'section-heading');heading.append(node('h2','Logs · '+name),button('Sluiten',()=>dialog.close()));dialog.append(heading);
  const output=node('pre',logs);output.style.whiteSpace='pre-wrap';output.style.overflowWrap='anywhere';dialog.append(output);root.append(dialog);
  dialog.addEventListener('close',()=>dialog.remove(),{once:true});dialog.showModal();
}
async function stackMovePanel(stack) {
  const section=append(node('details'),node('summary','Volledige stack verhuizen · Super user'));root.append(section);
  const card=panel('Gecontroleerd verhuizen');section.append(card);
  card.append(node('p','Deze cold-copy stopt de bronstack en kopieert de configuratie, secrets en eigen named volumes. Daarna deployt het doel dezelfde GitLab-commit. Na jouw controle schakelt Olympra de koppeling om. Brondata en archieven blijven behouden. Er is downtime.','muted'));
  card.append(node('p','Ondersteund: lokale named volumes tot samen 2 GiB. Bindmounts, anonieme volumes en data in de beschrijfbare containerlaag vragen een afzonderlijke migratie. Externe databases en DNS worden hiermee niet verhuisd.','muted'));
  const options=await api('/stack-options');const targets=options.servers.filter(server=>server.id!==stack.serverId);const result=node('div');card.append(result);
  const labels={planned:'Plan klaar',queued:'In wachtrij',preparing_target:'Doel voorbereiden',creating_target:'Doelstack aanmaken',configuring_target:'Secrets instellen',stopping_source:'Bron stoppen',copying_volumes:'Volumes kopiëren',starting_target:'Doel deployen',awaiting_verification:'Wacht op jouw controle',finalizing_route:'Routewissel wacht op afronding',completed:'Verhuizing afgerond',failed:'Verhuizing onderbroken',verifying_source:'Wacht op een gezonde bronstack',cancelled:'Bronstack hersteld'};
  async function finishMove(id) {
    try {
      await api('/stack-moves/'+id+'/finish','POST',{confirm:true,applicationChecked:true});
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
    result.append(table(['Overdracht','Gegevens'],[['GitLab-commit',move.sha.slice(0,12)],['Named volumes',move.volumes.map(volume=>volume.name+' · '+Math.ceil(volume.bytes/1048576)+' MiB').join(', ') || 'Geen'],['Omgevingsvariabelen',move.environmentKeys.join(', ') || 'Geen']]));
    if(move.state==='failed' && move.result?.error)result.append(node('p',move.result.error,'monitoring-warning'));
    if(move.state==='planned')result.append(button('Verhuizing uitvoeren',async()=>{if(!confirm('Bronstack stoppen en met downtime verhuizen naar '+move.target+'? Alleen data in de getoonde named volumes worden gekopieerd.'))return;await api('/stack-moves/'+id+'/execute','POST',{confirm:true,downtimeAccepted:true});await showMove(id);},'primary'));
    if(move.state==='awaiting_verification'){
      result.append(node('p','Doeldeployment: '+(({finished:'Geslaagd',failed:'Mislukt',queued:'In wachtrij',in_progress:'Bezig',unknown:'Onbekend'})[move.deploymentStatus] || 'Bezig'),'muted'),button('Doelstatus vernieuwen',()=>showMove(id)),button('Doeldeploymentlog',async()=>{const details=await api('/stack-moves/'+id+'/logs');openStackLogs(stack.name+' · doel',details.logs);}));
      const link=node('a','Doelapplicatie controleren ↗','button');link.href=move.targetUrl;link.target='_blank';link.rel='noopener noreferrer';result.append(link);
      result.append(button('Doel gecontroleerd · verhuizing afronden',async()=>{if(!confirm('Heb je de applicatie en data op de doelserver gecontroleerd? Olympra schakelt de stackkoppeling nu om. Eventuele DNS pas je apart aan.'))return;await finishMove(id);},'primary'));
    }
    if(move.state==='finalizing_route')result.append(node('p','De route kan al naar de doelstack wijzen. Olympra controleert het doel en bevestigt dezelfde routewissel opnieuw.'),button('Routewissel hervatten',()=>finishMove(id),'primary'));
    if(['failed','awaiting_verification','finalizing_route','recovering_source'].includes(move.state))result.append(button('Doel stoppen en oorspronkelijke bron hervatten',async()=>{if(!confirm('Doel stoppen en de oorspronkelijke brondata hervatten? Nieuwe wijzigingen op het doel worden niet teruggekopieerd. Doeldata blijven wel bewaard.'))return;await recoverMove(id);}));
    if(move.state==='verifying_source')result.append(button('Bronstatus opnieuw controleren',()=>recoverMove(id)));
    if(!['planned','completed','cancelled','failed','awaiting_verification','verifying_source','finalizing_route','recovering_source'].includes(move.state))setTimeout(()=>{if(card.isConnected)showMove(id).catch(error=>notice(error.message));},5000);
  }
  if(stack.move && !['completed','cancelled'].includes(stack.move.state))await showMove(stack.move.id);
  else if(targets.length){const target=selectInput(card,'Doelserver',targets.map(server=>[server.id,server.name+' · '+server.environment]),targets[0].id);card.append(button('Verhuisplan maken',async()=>{const move=await api('/stacks/'+stack.id+'/move-plan','POST',{targetId:target.value});await showMove(move.id);}));}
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
async function stackResourcePanel(data) {
  const section=panel('Resources en database');root.append(section);
  if(data.resources){section.append(node('p',data.resources.memoryMiB+' MiB RAM · '+data.resources.cpus+' CPU · '+data.resources.pids+' processen','tag neutral'));}
  else section.append(node('p','Bestaande stack zonder Olympra-resourcebudget. Stel een budget in en deploy opnieuw om grenzen toe te passen.','muted'));
  section.append(node('p','Het budget geldt voor de som van de containergrenzen, inclusief database en cache. Wijzigingen gaan via een nieuwe deployment. Dit is geen schijfquotum of limiet voor het buildproces.','muted'));
  if(data.canManage && !data.maintenance){const details=append(node('details'),node('summary','Resourcebudget wijzigen'));section.append(details);const values=stackResourceFields(details,data.resources || {memoryMiB:1536,cpus:2,pids:384});details.append(button('Budget opslaan',async()=>{await api('/stacks/'+data.id+'/resources','PUT',values());notice('Budget opgeslagen. Deploy de stack opnieuw om het toe te passen.');await stackPage(data.id);},'primary'));}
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
async function stackRoutingPanel(data) {
  const section=panel('Domeinroutering');root.append(section);
  const status=node('p',routingStateLabel(data.routing),'muted');status.dataset.routingStatus='true';section.append(status);
  if(data.routing){const route=data.routing;const link=node('a',route.domain+' ↗','button');link.href=route.url;link.target='_blank';link.rel='noopener noreferrer';section.append(link);
    if(data.canManage&&!data.maintenance){const fields=node('div',undefined,'grid');section.append(fields);const exposure=selectInput(fields,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],route.exposure);const publish=field(fields,'Externe publicatie bevestigen','','checkbox');section.append(button('Beschikbaarheid toepassen',async()=>{await api('/stacks/'+data.id+'/domain','PUT',{domain:route.domain,exposure:exposure.value,publish:publish.checked});await stackPage(data.id);notice('Beschikbaarheid opgeslagen. Controleer de bevestigde routestatus.');},'primary'),button('Route opnieuw toepassen',async()=>{await api('/stacks/'+data.id+'/domain/apply','POST',{});await stackPage(data.id);notice('Routebestand bevestigd. Controleer de applicatie afzonderlijk.');}));}}
  else if(data.canManage&&!data.maintenance){const fields=node('div',undefined,'grid');section.append(fields);const domain=field(fields,'Domein','');const exposure=selectInput(fields,'Beschikbaarheid',[['internal','Alleen intern'],['external','Extern via Cloudflare']],'internal');const publish=field(section,'Externe publicatie bevestigen','','checkbox');section.append(button('Domein vastleggen',async()=>{await api('/stacks/'+data.id+'/domain','PUT',{domain:domain.value,exposure:exposure.value,publish:publish.checked});await stackPage(data.id);notice('Domein vastgelegd. De volgende geslaagde deployment past de route toe.');},'primary'));}
  const help=append(node('details'),node('summary','Internetoegang en interne DNS'));section.append(help);
  help.append(node('p','Intern gebruikt een eigen Traefik-ingang buiten de tunnel; interne DNS of hosts moet naar het LAN-adres van Traefik wijzen. Houd ook de VM-poorten en interne proxy-ingang buiten WAN/NAT. Extern vraagt expliciete publicatie. Hubrollen beschermen het beheer, niet de website zelf: gebruik applicatie-authenticatie of apart ingerichte Cloudflare Access.','muted'));
  help.append(node('p','Routebestand bevestigd is geen bereikbaarheidstest. Bij een mislukte wijziging kan de oude route nog gelden. Verhuizen behoudt het domein en de beschikbaarheidskeuze.','muted'));
}
async function routingSettingsPage() {
  clear('Domeinroutering','Jullie centrale Traefik- en cloudflared-VM in Docker.','settings/routing');root.append(routeLink('settings','← Alle instellingen','text-link'));
  const data=await api('/routing/settings');
  const section=panel('Centrale Traefik-VM');root.append(section);section.append(node('span',data.enabled?'Actief':data.tested?'SSH getest · niet actief':'Nog niet actief','tag neutral'));
  const grid=node('div',undefined,'grid');section.append(grid);
  const host=field(grid,'IP-adres van de Traefik-VM',data.host);const port=field(grid,'SSH-poort',data.port,'number');
  const base=field(grid,'Domeinbasis voor stacks',data.baseDomain);base.placeholder='apps.jouwdomein.nl';
  const entrypoint=field(grid,'Externe Traefik-entrypoint',data.entryPoint);const internalEntry=field(grid,'Interne Traefik-entrypoint',data.internalEntryPoint);const internalPort=field(grid,'Interne webpoort voor gebruikers',data.internalPort,'number');const internalScheme=selectInput(grid,'Intern protocol',[['http','HTTP (privénetwerk)'],['https','HTTPS (TLS zelf in Traefik inrichten)']],data.internalScheme);const hostKey=field(section,'Publieke SSH-hostkey (ssh-ed25519 + sleutel)',data.hostKey);
  const enabled=field(section,'Domeinroutering inschakelen','','checkbox');enabled.checked=data.enabled;const allowExternal=field(section,'Externe publicatie van stacks toestaan','','checkbox');allowExternal.checked=data.allowExternal;
  section.append(node('p','Sla eerst uitgeschakeld op. Installeer daarna eenmalig de beperkte edge-helper op de Traefik-VM, mount de configuratiemap in jullie bestaande Traefik-container en test SSH. Het account krijgt geen sudo- of Dockerrechten. Uitschakelen van automatisering verwijdert bestaande routes niet; zet een stack op intern om publicatie te stoppen.','muted'));
  section.append(button('Routinginstellingen opslaan',async()=>{await api('/routing/settings','POST',{enabled:enabled.checked,host:host.value,port:Number(port.value),baseDomain:base.value.trim().toLowerCase(),entryPoint:entrypoint.value,internalEntryPoint:internalEntry.value,internalPort:Number(internalPort.value),internalScheme:internalScheme.value,allowExternal:allowExternal.checked,hostKey:hostKey.value.trim()});notice('Routinginstellingen opgeslagen.');await routingSettingsPage();},'primary'),button('Opgeslagen SSH-koppeling testen',async()=>{const result=await api('/routing/test','POST',{});notice(result.message);await routingSettingsPage();}));
  const key=panel('Beperkte routingsleutel');root.append(key);if(data.publicKey){const code=node('pre',data.publicKey);code.style.whiteSpace='pre-wrap';code.style.overflowWrap='anywhere';key.append(code);}else key.append(button('Routingsleutel aanmaken',async()=>{await api('/routing/key','POST',{});await routingSettingsPage();}));
  key.append(node('p','De private sleutel blijft op de hub. Gebruik de getoonde publieke sleutel bij ops/install-routing-edge.sh op jullie aparte VM. Zie de README voor het installatiecommando en de Docker-mount. Neem de hostkey over vanuit een vertrouwde VM-console.','muted'));
  const cf=panel('Cloudflare-wildcard eenmalig instellen');root.append(cf);cf.append(node('span',data.cloudflareReady?'Wildcardconfiguratie bevestigd':'Wildcard nog niet bevestigd','tag neutral'));
  const fields=node('div',undefined,'grid');cf.append(fields);const account=field(fields,'Cloudflare-account-ID',data.cloudflare?.accountId || '');const zone=field(fields,'DNS-zone-ID',data.cloudflare?.zoneId || '');const tunnel=field(fields,'Tunnel-ID',data.cloudflare?.tunnelId || '');const service=field(fields,'cloudflared → Traefik-service',data.cloudflare?.service || 'http://traefik:8088');
  const token=field(cf,'Tijdelijk Cloudflare API-token','','password');const confirmField=field(cf,'Wildcard publiceren en deze namespace exclusief voor Olympra gebruiken','','checkbox');
  cf.append(node('p','Voegt *.domeinbasis als eerste tunnelregel toe en maakt een proxied wildcard-CNAME. Bestaande andere tunneldomeinen blijven behouden; conflicten worden geweigerd. Gebruik een token voor dit account en deze zone met Tunnel Write, DNS Edit en Zone Read. Het token wordt niet opgeslagen. De Docker-servicenaam moet vanuit cloudflared bereikbaar zijn; behoud de oorspronkelijke Host-header.','muted'));
  cf.append(node('p','Dit maakt geen Cloudflare Access-policy. Zorg vóór publicatie voor passende applicatie-authenticatie of Access en een Cloudflare-edgecertificaat dat de gekozen subdomeinen dekt. Wijzig de tunnel tijdens deze eenmalige inrichting niet tegelijk in het dashboard.','monitoring-warning'));
  cf.append(button('Wildcard gecontroleerd inrichten',async()=>{try{await api('/routing/cloudflare','POST',{confirm:confirmField.checked,accountId:account.value,zoneId:zone.value,tunnelId:tunnel.value,service:service.value,token:token.value});notice('Cloudflare-wildcardconfiguratie bevestigd. Je kunt routering nu activeren.');await routingSettingsPage();}finally{token.value='';}},'primary'));
}
