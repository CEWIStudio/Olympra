import { computed, createApp, h, onMounted, onUnmounted, ref, shallowRef, watchPostEffect } from 'vue';

const labels = {
  up: 'Online', down: 'Offline', pending: 'Controle loopt',
  maintenance: 'Onderhoud', paused: 'Gepauzeerd', unknown: 'Onbekend',
} as const;
type State = keyof typeof labels;
type Monitor = {
  id: string | number;
  name: string;
  state: State;
  serverId: string | null;
  ping: number | null;
  uptime24h: number | null;
  checkedAt: string | null;
  interval: number;
  history: { at: string; status: number; ping: number | null }[];
};
type Snapshot = {
  configured: boolean;
  healthy: boolean;
  error?: string;
  generatedAt: string;
  observedAt: string | null;
  monitors: Monitor[];
};
type Options = {
  load: () => Promise<Snapshot>;
  canConfigure: boolean;
  renderChart: (element: HTMLElement, monitor: Monitor, hours: number, generatedAt: string) => void;
};

const stateOrder: State[] = ['down', 'unknown', 'pending', 'maintenance', 'paused', 'up'];

export function mountStatus(container: HTMLElement, options: Options) {
  const app = createApp({
    setup() {
      const snapshot = shallowRef<Snapshot>();
      const busy = ref(false);
      const failed = ref(false);
      const query = ref('');
      const filter = ref<State | ''>('');
      const selectedId = ref<Monitor['id']>();
      const hours = ref(1);
      const chart = ref<HTMLElement>();
      let timer: ReturnType<typeof setTimeout>;
      let active = true;

      const monitors = computed(() => [...(snapshot.value?.monitors ?? [])].sort((a, b) =>
        stateOrder.indexOf(a.state) - stateOrder.indexOf(b.state) || a.name.localeCompare(b.name, 'nl')));
      const visible = computed(() => monitors.value.filter(monitor =>
        (!filter.value || monitor.state === filter.value) && monitor.name.toLowerCase().includes(query.value.trim().toLowerCase())));
      const selected = computed(() => visible.value.find(monitor => monitor.id === selectedId.value) ?? visible.value[0]);
      const counts = computed(() => {
        const totals = { up: 0, down: 0, pending: 0, maintenance: 0, paused: 0, unknown: 0 };
        for (const monitor of monitors.value) totals[monitor.state]++;
        return totals;
      });

      async function refresh() {
        if (busy.value) return;
        clearTimeout(timer);
        busy.value = true;
        try {
          snapshot.value = await options.load();
          failed.value = false;
        } catch (error) {
          if (!(error instanceof DOMException && error.name === 'AbortError')) failed.value = true;
        } finally {
          busy.value = false;
          if (active && container.isConnected) timer = setTimeout(refresh, 30000);
        }
      }

      onMounted(refresh);
      onUnmounted(() => { active = false; clearTimeout(timer); });
      watchPostEffect(() => {
        if (chart.value && selected.value && snapshot.value) {
          options.renderChart(chart.value, selected.value, hours.value, snapshot.value.generatedAt);
        }
      });

      return () => [
        h('div', { class: 'status-toolbar' }, [
          h('p', { class: 'muted', role: 'status' }, busy.value && !snapshot.value ? 'Metingen ophalen…'
            : failed.value ? 'Verversen mislukt. Getoonde metingen kunnen verouderd zijn.'
            : snapshot.value?.observedAt ? 'Laatste uitlezing · ' + new Date(snapshot.value.observedAt).toLocaleString('nl-NL')
            : 'Nog geen metingen ontvangen.'),
          h('button', { type: 'button', disabled: busy.value, onClick: refresh }, 'Vernieuwen'),
        ]),
        snapshot.value && !snapshot.value.configured ? h('section', { class: 'panel' }, [
          h('h2', 'Monitoring is nog niet gekoppeld'),
          options.canConfigure ? h('a', { class: 'button primary', href: '#settings/monitoring' }, 'Uptime Kuma instellen') : null,
        ]) : null,
        snapshot.value?.configured ? [
          !snapshot.value.healthy ? h('p', { class: 'monitoring-warning' },
            snapshot.value.error || 'Kuma heeft geen actuele metingen.') : null,
          h('div', { class: 'status-metrics', role: 'group', 'aria-label': 'Filter op status' }, stateOrder.map(state =>
            h('button', {
              type: 'button', class: ['monitoring-count', state], 'aria-pressed': filter.value === state,
              onClick: () => { filter.value = filter.value === state ? '' : state; },
            }, [h('strong', counts.value[state]), h('span', labels[state])]))),
          h('div', { class: 'status-layout' }, [
            h('section', { class: 'panel status-services' }, [
              h('h2', 'Servers en diensten'),
              h('label', { for: 'status-search' }, 'Zoek een monitor'),
              h('input', { id: 'status-search', type: 'search', value: query.value,
                onInput: (event: Event) => { query.value = (event.target as HTMLInputElement).value; } }),
              h('div', { class: 'status-filter-summary' }, [
                h('p', { class: 'muted', role: 'status' }, visible.value.length + ' van ' + monitors.value.length
                  + ' monitors' + (filter.value ? ' · ' + labels[filter.value] : '')),
                h('button', { type: 'button', class: 'text-link', onClick: () => {
                  query.value = '';
                  filter.value = '';
                  container.querySelector<HTMLInputElement>('#status-search')?.focus();
                } }, 'Filters wissen'),
              ]),
              visible.value.length ? h('ul', visible.value.map(monitor => h('li', { key: monitor.id },
                h('button', {
                  type: 'button', 'aria-pressed': selected.value?.id === monitor.id,
                  onClick: () => { selectedId.value = monitor.id; },
                }, [h('strong', monitor.name), h('span', { class: ['monitor-state', monitor.state] }, labels[monitor.state])]))))
                : h('p', { class: 'muted' }, monitors.value.length
                  ? 'Geen monitors gevonden met deze filters.' : 'Er zijn nog geen monitors aan jou toegewezen.'),
            ]),
            h('section', { class: 'panel status-history' }, selected.value ? [
              h('div', { class: 'section-heading' }, [
                h('h2', 'Meetgeschiedenis'),
                h('div', { class: 'status-period', role: 'group', 'aria-label': 'Grafiekperiode' }, [1, 6, 24].map(period =>
                  h('button', { type: 'button', 'aria-pressed': hours.value === period,
                    onClick: () => { hours.value = period; } }, period + ' uur'))),
              ]),
              h('div', { class: 'kuma-chart-panel', ref: chart }),
              h('p', { class: 'muted' }, 'Responstijd per vijf minuten. Gaten in de grafiek zijn ontbrekende metingen.'),
              selected.value.serverId ? h('a', { class: 'text-link', href: '#server/' + encodeURIComponent(selected.value.serverId) }, 'Server openen →') : null,
            ] : [h('h2', 'Meetgeschiedenis'), h('p', { class: 'muted' }, 'De grafiek verschijnt zodra er een monitor in de lijst staat.')]),
          ]),
        ] : null,
      ];
    },
  });
  app.mount(container);
  return () => app.unmount();
}
