<script setup lang="ts">
import { computed, onActivated, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
import ChartCanvas from '@/components/ui/ChartCanvas.vue'
import api from '@/services/api'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()

/** Navega al destino de una alerta (si lo tiene). */
function goToAlert(a: { link?: { name: string; query?: Record<string, string> } }): void {
  if (a.link?.name) router.push({ name: a.link.name, query: a.link.query ?? {} })
}
const data = ref<any>(null)
const loading = ref(true)
const forbidden = ref(false)

/**
 * Carga de indicadores.
 * - `silent = false`: primera carga, muestra el estado "Cargando…".
 * - `silent = true`: refresco en segundo plano (al volver a la vista con
 *   keep-alive); conserva los datos en pantalla y solo los reemplaza cuando
 *   llega la respuesta del SQL. Sin "minicorte" de carga.
 */
async function load(silent = false): Promise<void> {
  if (!auth.can('dashboard.main.view')) {
    forbidden.value = true
    loading.value = false
    return
  }
  if (!silent) loading.value = true
  try {
    data.value = (await api.get('/dashboard')).data
    forbidden.value = false
  } catch {
    if (!silent) forbidden.value = true
  } finally {
    loading.value = false
  }
}

onMounted(() => load())

// keep-alive mantiene la vista viva: al reactivarla refrescamos en silencio.
onActivated(() => {
  if (data.value) load(true)
})

function money(v: string | number | null | undefined): string {
  return `S/ ${Number(v ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

// ---- Gráfico 1: tendencia de ventas (6 meses) ----
const trend = computed<{ label: string; total: string }[]>(() => data.value?.sales?.trend ?? [])
const trendMax = computed(() => Math.max(...trend.value.map((t) => Number(t.total)), 1))
const barPct = (t: { total: string }): number => Math.round((Number(t.total) / trendMax.value) * 100)

// ---- Gráfico 2: cobranza ----
const billed = computed(() => Number(data.value?.sales?.totalBilled ?? 0))
const collected = computed(() => Number(data.value?.sales?.totalCollected ?? 0))
const collectedPct = computed(() => (billed.value > 0 ? Math.min(100, Math.round((collected.value / billed.value) * 100)) : 0))

// ---- Rankings como barras de progreso ----
function pctOf(value: number, list: { total?: number | string; sold?: number | string }[], key: 'total' | 'sold'): number {
  const max = Math.max(...list.map((x) => Number(x[key] ?? 0)), 1)
  return Math.round((value / max) * 100)
}

const kpis = computed(() => [
  { label: 'Ventas hoy', value: data.value?.sales?.today, accent: 'text-primary-800' },
  { label: 'Esta semana', value: data.value?.sales?.week, accent: 'text-primary-800' },
  { label: 'Este mes', value: data.value?.sales?.month, accent: 'text-primary-800' },
  { label: 'Este año', value: data.value?.sales?.year, accent: 'text-primary-800' },
])

/* ===== Análisis estadístico (ventas/rentabilidad + inventario) ===== */
const st = computed<any>(() => data.value?.statistics ?? null)
const PALETTE = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6']
const num = (v: unknown): number => Number(v ?? 0)
const pctTxt = (v: number | null | undefined): string => (v == null ? '—' : `${v > 0 ? '+' : ''}${v}%`)

const chartOpts = { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
const doughnutOpts = { plugins: { legend: { position: 'bottom' as const, labels: { boxWidth: 12, font: { size: 11 } } } } }

const salesTrendChart = computed(() => ({
  labels: trend.value.map((t) => t.label),
  datasets: [{ label: 'Ventas', data: trend.value.map((t) => num(t.total)), borderColor: '#4f46e5', backgroundColor: 'rgba(79,70,229,.12)', fill: true, tension: 0.3 }],
}))
const marginTrendChart = computed(() => {
  const m = st.value?.marginTrend ?? []
  return { labels: m.map((x: any) => x.label), datasets: [{ label: 'Margen %', data: m.map((x: any) => num(x.pct)), borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,.12)', fill: true, tension: 0.3 }] }
})
const topProductsChart = computed(() => {
  const p = st.value?.topProducts ?? []
  return { labels: p.map((x: any) => x.label), datasets: [{ label: 'Ingreso', data: p.map((x: any) => num(x.revenue)), backgroundColor: '#0ea5e9', borderRadius: 4 }] }
})
const channelChart = computed(() => {
  const c = st.value?.byChannel ?? []
  return { labels: c.map((x: any) => (x.label === 'TALLER' ? 'Taller' : 'Mostrador')), datasets: [{ data: c.map((x: any) => num(x.total)), backgroundColor: PALETTE }] }
})
const paymentChart = computed(() => {
  const p = st.value?.byPayment ?? []
  return { labels: p.map((x: any) => x.label), datasets: [{ data: p.map((x: any) => num(x.total)), backgroundColor: PALETTE }] }
})
const abcChart = computed(() => {
  const a = st.value?.abc ?? []
  const colors: Record<string, string> = { A: '#10b981', B: '#f59e0b', C: '#ef4444' }
  return { labels: a.map((x: any) => `Clase ${x.cls}`), datasets: [{ data: a.map((x: any) => num(x.revenue)), backgroundColor: a.map((x: any) => colors[x.cls] ?? '#888') }] }
})

/* ===== Dashboards por área: TALLER, REPUESTOS, MOTOS ===== */
const area = computed<any>(() => data.value?.areas ?? null)

// Switches del gráfico de ingresos del taller: tipo (general / mano de obra /
// repuestos inventario / repuestos externos) y periodo (1 / 3 / 6 meses).
const tallerMetric = ref<'total' | 'labor' | 'partsInv' | 'partsExt'>('total')
const tallerPeriod = ref<1 | 3 | 6>(6)
const TALLER_METRICS = [
  { key: 'total', label: 'General', color: '#f59e0b', fill: 'rgba(245,158,11,.12)' },
  { key: 'labor', label: 'Mano de obra', color: '#d97706', fill: 'rgba(217,119,6,.12)' },
  { key: 'partsInv', label: 'Rep. inventario', color: '#0ea5e9', fill: 'rgba(14,165,233,.12)' },
  { key: 'partsExt', label: 'Rep. externos', color: '#8b5cf6', fill: 'rgba(139,92,246,.12)' },
] as const
const tallerTrendChart = computed(() => {
  const all = (area.value?.taller?.trend ?? []) as any[]
  const t = all.slice(-tallerPeriod.value)
  const m = TALLER_METRICS.find((x) => x.key === tallerMetric.value) ?? TALLER_METRICS[0]
  return {
    labels: t.map((x: any) => x.label),
    datasets: [{ label: m.label, data: t.map((x: any) => num(x[tallerMetric.value])), borderColor: m.color, backgroundColor: m.fill, fill: true, tension: 0.3 }],
  }
})
const tallerStatusChart = computed(() => {
  const b = area.value?.taller?.byStatus ?? {}
  return { labels: ['Recibida', 'En trabajo', 'Entregada'], datasets: [{ data: [b.RECIBIDA || 0, b.EN_REPARACION || 0, b.ENTREGADA || 0], backgroundColor: ['#9ca3af', '#f59e0b', '#10b981'] }] }
})
const repMostradorTallerChart = computed(() => {
  const r = area.value?.repuestos
  return { labels: ['Mostrador', 'Consumo taller'], datasets: [{ data: [num(r?.mostradorMonth), num(r?.tallerMonth)], backgroundColor: ['#4f46e5', '#f59e0b'] }] }
})
const repTopChart = computed(() => {
  const p = area.value?.repuestos?.topProducts ?? []
  return { labels: p.map((x: any) => x.label), datasets: [{ label: 'Ingreso', data: p.map((x: any) => num(x.revenue)), backgroundColor: '#0ea5e9', borderRadius: 4 }] }
})
// Pestaña activa del dashboard (los datos se cargan una vez; cambiar de pestaña es
// instantáneo, solo alterna la vista — sin recargar ni "minicorte").
type DashTab = 'general' | 'decisiones' | 'taller' | 'repuestos' | 'motos'
const tab = ref<DashTab>('general')
const TABS: { key: DashTab; label: string }[] = [
  { key: 'general', label: 'General' },
  { key: 'decisiones', label: 'Decisiones' },
  { key: 'taller', label: 'Taller' },
  { key: 'repuestos', label: 'Repuestos Mostrador' },
  { key: 'motos', label: 'Motocicletas' },
]

// Gráfico de modelos vendidos con switches: métrica (cantidad/monto) y periodo (1/3/6 meses).
const motosMetric = ref<'count' | 'revenue'>('count')
const motosPeriod = ref<1 | 3 | 6>(6)
const motosModelChart = computed(() => {
  const rows = (area.value?.motos?.byModel ?? []) as any[]
  const prefix = motosMetric.value === 'count' ? 'cnt' : 'rev'
  const val = (r: any) => num(r[prefix + motosPeriod.value])
  const sorted = [...rows].sort((a, b) => val(b) - val(a)).filter((r) => val(r) > 0)
  return {
    labels: sorted.map((r) => r.label),
    datasets: [
      {
        label: motosMetric.value === 'count' ? 'Motos vendidas' : 'Monto (S/)',
        data: sorted.map((r) => val(r)),
        backgroundColor: '#10b981',
        borderRadius: 4,
      },
    ],
  }
})
</script>

<template>
  <DefaultLayout>
    <p v-if="loading" class="py-12 text-center text-slate-400">Cargando indicadores…</p>
    <p v-else-if="forbidden" class="py-12 text-center text-slate-400">
      Bienvenido a YIGM ERP. No tienes permisos para ver los indicadores gerenciales.
    </p>

    <div v-else-if="data" class="space-y-6">
      <!-- Alertas -->
      <div v-if="data.alerts.length" class="space-y-2">
        <div
          v-for="(a, i) in data.alerts"
          :key="i"
          class="flex items-center gap-2.5 rounded-lg border px-3.5 py-2.5 text-sm"
          :class="[
            a.level === 'danger' ? 'border-red-200 bg-red-50 text-red-700' : a.level === 'warning' ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-primary-200 bg-primary-50 text-primary-800',
            a.link ? 'cursor-pointer transition hover:brightness-95' : '',
          ]"
          :role="a.link ? 'button' : undefined"
          @click="goToAlert(a)"
        >
          <svg class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01M12 3a9 9 0 100 18 9 9 0 000-18z" />
          </svg>
          <span class="flex-1">{{ a.message }}</span>
          <svg v-if="a.link" class="h-4 w-4 shrink-0 opacity-60" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
          </svg>
        </div>
      </div>

      <!-- Barra de pestañas: cambiar de pestaña es instantáneo (los datos ya están cargados) -->
      <div class="flex flex-wrap gap-1 rounded-xl border border-slate-200 bg-slate-50 p-1">
        <button
          v-for="t in TABS"
          :key="t.key"
          class="rounded-lg px-3.5 py-1.5 text-sm font-semibold transition"
          :class="tab === t.key ? 'bg-white text-primary-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
          @click="tab = t.key"
        >
          {{ t.label }}
        </button>
      </div>

      <!-- ========== GENERAL: KPIs de ventas ========== -->
      <div v-show="tab === 'general'" class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div v-for="k in kpis" :key="k.label" class="card">
          <p class="text-xs font-medium uppercase tracking-wide text-slate-400">{{ k.label }}</p>
          <p class="mt-1.5 text-2xl font-bold tabular-nums" :class="k.accent">{{ money(k.value) }}</p>
        </div>
      </div>

      <!-- ========== DECISIONES ========== -->
      <div v-if="st" v-show="tab === 'decisiones'" class="space-y-4">
        <!-- Indicadores clave -->
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-3">
          <div class="card">
            <p class="text-xs font-medium uppercase text-slate-400">Crecimiento del mes</p>
            <p class="mt-1.5 text-2xl font-bold tabular-nums" :class="num(st.salesGrowth.pct) >= 0 ? 'text-emerald-600' : 'text-red-600'">{{ pctTxt(st.salesGrowth.pct) }}</p>
            <p class="text-xs text-slate-400">vs. mes anterior</p>
          </div>
        </div>

        <!-- Gráficos -->
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <div class="card">
            <h3 class="mb-3 text-sm font-bold text-slate-700">Ventas por canal (mes)</h3>
            <ChartCanvas type="doughnut" :data="channelChart" :options="doughnutOpts" :height="260" />
          </div>
        </div>
      </div>

      <!-- ========== TALLER ========== -->
      <div v-if="area" v-show="tab === 'taller'" class="space-y-4">
        <!-- Ingresos del mes desglosados en los 3 tipos + total -->
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Mano de obra (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-amber-600">{{ money(area.taller.laborMonth) }}</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Repuestos inventario (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-sky-600">{{ money(area.taller.partsInventoryMonth) }}</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Repuestos externos (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-violet-600">{{ money(area.taller.partsExternalMonth) }}</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Total ingresos (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-emerald-600">{{ money(area.taller.revenueMonth) }}</p></div>
        </div>
        <!-- Cuadro compacto: conteo de órdenes -->
        <div class="card flex flex-wrap items-center gap-x-8 gap-y-2 py-3 text-sm text-slate-600">
          <span>Órdenes del mes: <b class="tabular-nums text-primary-800">{{ area.taller.ordersMonth }}</b></span>
          <span>En trabajo: <b class="tabular-nums text-amber-600">{{ area.taller.byStatus.EN_REPARACION }}</b></span>
          <span>Recibidas en cola: <b class="tabular-nums text-slate-700">{{ area.taller.byStatus.RECIBIDA }}</b></span>
          <span>Entregadas (histórico): <b class="tabular-nums text-emerald-600">{{ area.taller.byStatus.ENTREGADA }}</b></span>
        </div>
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
          <div class="card lg:col-span-2">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
              <h3 class="text-sm font-bold text-slate-700">Ingresos del taller</h3>
              <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs">
                  <button v-for="m in TALLER_METRICS" :key="m.key" class="rounded-md px-3 py-1 font-medium transition" :class="tallerMetric === m.key ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="tallerMetric = m.key">{{ m.label }}</button>
                </div>
                <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs">
                  <button v-for="p in [1, 3, 6]" :key="p" class="rounded-md px-3 py-1 font-medium transition" :class="tallerPeriod === p ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="tallerPeriod = p as 1 | 3 | 6">{{ p }} {{ p === 1 ? 'mes' : 'meses' }}</button>
                </div>
              </div>
            </div>
            <ChartCanvas type="line" :data="tallerTrendChart" :options="chartOpts" :height="240" />
          </div>
          <div class="card"><h3 class="mb-3 text-sm font-bold text-slate-700">Órdenes por etapa</h3><ChartCanvas type="doughnut" :data="tallerStatusChart" :options="doughnutOpts" :height="240" /></div>
        </div>
      </div>

      <!-- ========== REPUESTOS MOSTRADOR ========== -->
      <div v-if="area" v-show="tab === 'repuestos'" class="space-y-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Repuestos Mostrador (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-primary-800">{{ money(area.repuestos.mostradorMonth) }}</p><p class="text-xs text-slate-400">venta de repuestos facturada (cliente final)</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Utilidad bruta (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-emerald-600">{{ money(area.repuestos.grossProfitMonth) }}</p><p class="text-xs text-slate-400">margen {{ area.repuestos.marginPct == null ? '—' : area.repuestos.marginPct + '%' }}</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Repuestos Valor Total</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-primary-800">{{ money(area.repuestos.inventoryValue) }}</p><p class="text-xs text-slate-400">stock × costo de todos los repuestos</p></div>
        </div>
        <div class="grid grid-cols-1 gap-4">
          <div class="card"><h3 class="mb-3 text-sm font-bold text-slate-700">Top repuestos por ingreso (90 días)</h3><ChartCanvas type="bar" :data="repTopChart" :options="chartOpts" :height="260" /></div>
        </div>
      </div>

      <!-- ========== MOTOCICLETAS ========== -->
      <div v-if="area" v-show="tab === 'motos'" class="space-y-4">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Disponibles</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-primary-800">{{ area.motos.available }}</p><p class="text-xs text-slate-400">{{ money(area.motos.stockValue) }} en stock</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Vendidas (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-emerald-600">{{ area.motos.soldMonth }}</p><p class="text-xs text-slate-400">{{ money(area.motos.revenueMonth) }} facturado</p></div>
          <div class="card"><p class="text-xs font-medium uppercase text-slate-400">Utilidad (mes)</p><p class="mt-1.5 text-2xl font-bold tabular-nums text-emerald-600">{{ money(area.motos.grossProfitMonth) }}</p><p class="text-xs text-slate-400">margen {{ area.motos.marginPct == null ? '—' : area.motos.marginPct + '%' }}</p></div>
        </div>
        <div class="grid grid-cols-1 gap-4">
          <div class="card">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
              <h3 class="text-sm font-bold text-slate-700">Modelos vendidos</h3>
              <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs">
                  <button class="rounded-md px-3 py-1 font-medium transition" :class="motosMetric === 'count' ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="motosMetric = 'count'">Cantidad</button>
                  <button class="rounded-md px-3 py-1 font-medium transition" :class="motosMetric === 'revenue' ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="motosMetric = 'revenue'">Monto</button>
                </div>
                <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs">
                  <button v-for="p in [1, 3, 6]" :key="p" class="rounded-md px-3 py-1 font-medium transition" :class="motosPeriod === p ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'" @click="motosPeriod = p as 1 | 3 | 6">{{ p }} {{ p === 1 ? 'mes' : 'meses' }}</button>
                </div>
              </div>
            </div>
            <ChartCanvas type="bar" :data="motosModelChart" :options="chartOpts" :height="280" />
          </div>
        </div>
      </div>

      <!-- ========== GENERAL: resto del tablero ========== -->
      <div v-show="tab === 'general'" class="space-y-6">
      <!-- ==== Los 2 gráficos ==== -->
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <!-- Gráfico 1: tendencia de ventas (barras) -->
        <div class="card lg:col-span-2">
          <div class="mb-4 flex items-baseline justify-between">
            <h3 class="text-sm font-bold text-slate-700">Ventas de los últimos 6 meses</h3>
            <span class="text-xs text-slate-400">Completadas</span>
          </div>
          <div class="flex h-44 items-end gap-3">
            <div v-for="(t, i) in trend" :key="i" class="group flex flex-1 flex-col items-center gap-2">
              <div class="relative flex w-full flex-1 items-end">
                <div
                  class="w-full rounded-t-md bg-gradient-to-t from-primary-700 to-primary-400 transition-all duration-500 group-hover:from-primary-800 group-hover:to-primary-500"
                  :style="{ height: `max(4px, ${barPct(t)}%)` }"
                >
                  <span class="pointer-events-none absolute -top-5 left-1/2 -translate-x-1/2 whitespace-nowrap text-[10px] font-semibold text-slate-500 opacity-0 transition group-hover:opacity-100">
                    {{ money(t.total) }}
                  </span>
                </div>
              </div>
              <span class="text-xs font-medium text-slate-400">{{ t.label }}</span>
            </div>
          </div>
        </div>

        <!-- Gráfico 2: cobranza (progreso) -->
        <div class="card flex flex-col">
          <h3 class="mb-4 text-sm font-bold text-slate-700">Cobranza acumulada</h3>
          <div class="flex flex-1 flex-col justify-center">
            <div class="mb-2 flex items-baseline justify-between">
              <span class="text-2xl font-bold tabular-nums text-emerald-600">{{ collectedPct }}%</span>
              <span class="text-xs text-slate-400">cobrado</span>
            </div>
            <div class="h-3 w-full overflow-hidden rounded-full bg-slate-100">
              <div class="h-full rounded-full bg-gradient-to-r from-emerald-500 to-emerald-400 transition-all duration-700" :style="{ width: `${collectedPct}%` }" />
            </div>
            <dl class="mt-5 space-y-2 text-sm">
              <div class="flex justify-between"><dt class="text-slate-500">Facturado</dt><dd class="font-semibold tabular-nums text-slate-700">{{ money(billed) }}</dd></div>
              <div class="flex justify-between"><dt class="text-slate-500">Cobrado</dt><dd class="font-semibold tabular-nums text-emerald-600">{{ money(collected) }}</dd></div>
              <div class="flex justify-between border-t border-slate-100 pt-2"><dt class="text-slate-500">Por cobrar</dt><dd class="font-semibold tabular-nums text-red-600">{{ money(data.sales.receivables) }}</dd></div>
            </dl>
          </div>
        </div>
      </div>

      <!-- Caja / Inventario / Taller -->
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Caja</h3>
          <div class="space-y-1.5 text-sm">
            <p class="flex justify-between"><span class="text-slate-500">Estado</span><strong :class="data.cash.isOpen ? 'text-emerald-600' : 'text-slate-400'">{{ data.cash.isOpen ? `Abierta (${data.cash.sessionNumber})` : 'Cerrada' }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Ingresos hoy</span><strong class="tabular-nums text-emerald-600">{{ money(data.cash.todayIncome) }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Egresos hoy</span><strong class="tabular-nums text-red-600">{{ money(data.cash.todayExpense) }}</strong></p>
            <p class="flex justify-between border-t border-slate-100 pt-1.5"><span class="text-slate-500">Neto del día</span><strong class="tabular-nums text-slate-800">{{ money(data.cash.todayNet) }}</strong></p>
          </div>
        </div>
        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Inventario</h3>
          <div class="space-y-1.5 text-sm">
            <p class="flex justify-between"><span class="text-slate-500">Motos disponibles</span><strong class="text-slate-800">{{ data.inventory.motorcyclesAvailable }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Repuestos activos</span><strong class="text-slate-800">{{ data.inventory.sparePartsActive }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Stock bajo</span><strong class="text-amber-600">{{ data.inventory.lowStock }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Sin stock</span><strong class="text-red-600">{{ data.inventory.outOfStock }}</strong></p>
          </div>
        </div>
        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Taller</h3>
          <div class="space-y-1.5 text-sm">
            <p class="flex justify-between"><span class="text-slate-500">Pendientes</span><strong class="text-slate-800">{{ data.workshop.pending }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">En proceso</span><strong class="text-slate-800">{{ data.workshop.inProgress }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Listas para entrega</span><strong class="text-emerald-600">{{ data.workshop.ready }}</strong></p>
            <p class="flex justify-between"><span class="text-slate-500">Retrasadas</span><strong class="text-red-600">{{ data.workshop.delayed }}</strong></p>
          </div>
        </div>
      </div>

      <!-- Rankings como barras de progreso -->
      <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Ventas por vendedor (mes)</h3>
          <p v-if="!data.sales.bySeller.length" class="text-sm text-slate-400">Sin ventas este mes.</p>
          <div v-for="s in data.sales.bySeller" :key="s.seller" class="mb-2.5">
            <div class="mb-1 flex justify-between text-sm">
              <span class="truncate text-slate-600">{{ s.seller }} <span class="text-xs text-slate-400">({{ s.count }})</span></span>
              <strong class="tabular-nums text-slate-700">{{ money(s.total) }}</strong>
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
              <div class="h-full rounded-full bg-primary-500" :style="{ width: `${pctOf(Number(s.total), data.sales.bySeller, 'total')}%` }" />
            </div>
          </div>
        </div>

        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Repuestos más vendidos</h3>
          <p v-if="!data.inventory.topSold.length" class="text-sm text-slate-400">Sin ventas registradas.</p>
          <div v-for="p in data.inventory.topSold" :key="p.description" class="mb-2.5">
            <div class="mb-1 flex justify-between text-sm">
              <span class="truncate text-slate-600">{{ p.description }}</span>
              <strong class="tabular-nums text-slate-700">{{ p.sold }}</strong>
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
              <div class="h-full rounded-full bg-accent/70" :style="{ width: `${pctOf(Number(p.sold), data.inventory.topSold, 'sold')}%` }" />
            </div>
          </div>
        </div>

        <div class="card">
          <h3 class="mb-3 text-sm font-bold text-slate-700">Mejores clientes</h3>
          <p v-if="!data.customers.topBuyers.length" class="text-sm text-slate-400">Sin datos.</p>
          <div v-for="c in data.customers.topBuyers" :key="c.name" class="mb-2.5">
            <div class="mb-1 flex justify-between text-sm">
              <span class="truncate text-slate-600">{{ c.name }}</span>
              <strong class="tabular-nums text-slate-700">{{ money(c.total) }}</strong>
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
              <div class="h-full rounded-full bg-primary-400" :style="{ width: `${pctOf(Number(c.total), data.customers.topBuyers, 'total')}%` }" />
            </div>
          </div>
          <p class="mt-2 border-t border-slate-100 pt-2 text-xs text-slate-500">
            {{ data.customers.total }} clientes activos · {{ data.customers.newThisMonth }} nuevos este mes ·
            Compras del mes: {{ money(data.purchases.month) }}
          </p>
        </div>
      </div>

      <!-- Actividad reciente -->
      <div class="card">
        <h3 class="mb-3 text-sm font-bold text-slate-700">Actividad reciente</h3>
        <p v-if="!data.recentActivity.length" class="text-sm text-slate-400">Sin actividad registrada.</p>
        <table v-else class="w-full text-left text-sm">
          <tbody class="divide-y divide-slate-100">
            <tr v-for="(a, i) in data.recentActivity" :key="i">
              <td class="py-1.5 text-xs text-slate-400">{{ new Date(a.created_at).toLocaleString('es-PE') }}</td>
              <td class="py-1.5 text-slate-700">{{ a.username ?? 'sistema' }}</td>
              <td class="py-1.5 text-xs uppercase text-slate-400">{{ a.module }}</td>
              <td class="py-1.5 text-slate-600">{{ a.action === 'create' ? 'Registró' : a.action === 'update' ? 'Modificó' : 'Eliminó' }} {{ a.entity_class.split('\\').pop() }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      </div>
      <!-- /GENERAL -->
    </div>
  </DefaultLayout>
</template>
