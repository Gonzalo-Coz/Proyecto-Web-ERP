<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import FormField from '@/components/ui/FormField.vue'
import { invoicingService } from '@/services/invoicing'
import { saleService } from '@/services/sales'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { openComprobantePdf, printComprobante } from '@/utils/comprobante'
import type { PageMeta } from '@/types/common'
import type { InvoiceDocument } from '@/types/invoicing'
import type { SaleSummary } from '@/types/sales'

const auth = useAuthStore()

const rows = ref<InvoiceDocument[]>([])
const meta = ref<PageMeta | null>(null)
const loading = ref(false)
const search = ref('')
const statusFilter = ref('')
let debounce: ReturnType<typeof setTimeout> | undefined

const STATUS_COLORS: Record<string, string> = {
  PENDIENTE: 'bg-yellow-100 text-yellow-800',
  ACEPTADO: 'bg-green-100 text-green-800',
  RECHAZADO: 'bg-red-100 text-red-800',
}

const issueModal = ref(false)
const issuableSales = ref<SaleSummary[]>([])
const issueForm = reactive({ saleId: 0, docType: '03' as '01' | '03' })

/**
 * Ventas que se pueden emitir según el tipo de comprobante:
 * - Factura (01): solo ventas con cliente RUC.
 * - Boleta (03): el resto (DNI, Público General, CE, etc.), no-RUC.
 */
const filteredSales = computed(() =>
  issuableSales.value.filter((s) =>
    issueForm.docType === '01' ? s.customerDocument.startsWith('RUC') : !s.customerDocument.startsWith('RUC'),
  ),
)

function onDocTypeChange(): void {
  issueForm.saleId = filteredSales.value[0]?.id ?? 0
}
const issueError = ref('')
const issuing = ref(false)
// Búsqueda de la venta a facturar: consulta al servidor por nombre de cliente,
// número de venta o documento, sobre TODAS las ventas completadas (no solo las
// últimas), para poder emitir comprobantes de ventas antiguas o de cotizaciones
// que se aprobaron días después.
const issueSearch = ref('')
const issueLoading = ref(false)
let issueDebounce: ReturnType<typeof setTimeout> | undefined

const detail = ref<InvoiceDocument | null>(null)
const toast = useToast()

async function downloadXml(id: number): Promise<void> {
  try {
    await invoicingService.downloadXml(id)
  } catch {
    toast.error('No se pudo descargar el XML.')
  }
}

async function load(page = 1): Promise<void> {
  loading.value = true
  try {
    const result = await invoicingService.list(page, 10, search.value, statusFilter.value)
    rows.value = result.data
    meta.value = result.meta
  } finally {
    loading.value = false
  }
}

function onSearch(): void {
  clearTimeout(debounce)
  debounce = setTimeout(() => load(1), 300)
}

/** Trae las ventas completadas que se pueden facturar (con búsqueda en el servidor). */
async function loadIssuableSales(): Promise<void> {
  issueLoading.value = true
  try {
    const sales = await saleService.list({
      page: 1,
      perPage: 100,
      search: issueSearch.value.trim(),
      sort: 'saleDate',
      direction: 'desc',
      status: 'COMPLETADA',
    })
    issuableSales.value = sales.data
    // Mantiene la selección si sigue estando; si no, toma la primera de la lista filtrada.
    if (!filteredSales.value.some((s) => s.id === issueForm.saleId)) {
      issueForm.saleId = filteredSales.value[0]?.id ?? 0
    }
  } finally {
    issueLoading.value = false
  }
}

function onIssueSearch(): void {
  clearTimeout(issueDebounce)
  issueDebounce = setTimeout(() => void loadIssuableSales(), 300)
}

async function openIssue(): Promise<void> {
  issueSearch.value = ''
  issueForm.docType = '03'
  issueForm.saleId = 0
  issueError.value = ''
  issueModal.value = true
  await loadIssuableSales()
}

async function doIssue(): Promise<void> {
  issuing.value = true
  issueError.value = ''
  try {
    const doc = await invoicingService.issue(issueForm.saleId, issueForm.docType)
    issueModal.value = false
    detail.value = doc
    await load()
  } catch (e: any) {
    issueError.value = e.response?.data?.detail ?? e.response?.data?.message ?? 'No se pudo emitir.'
  } finally {
    issuing.value = false
  }
}

async function openDetail(row: InvoiceDocument): Promise<void> {
  detail.value = await invoicingService.get(row.id)
}

async function doResend(): Promise<void> {
  if (!detail.value) return
  detail.value = await invoicingService.resend(detail.value.id)
  await load()
}

async function doAnnul(): Promise<void> {
  if (!detail.value) return
  const reason = window.prompt(
    'Anular este comprobante en el sistema.\n\nEscribe el motivo (debiste darlo de baja antes en NubeFact):',
    'Anulado en NubeFact — error de emisión',
  )
  if (reason === null) return
  try {
    detail.value = await invoicingService.annul(detail.value.id, reason)
    await load()
    toast.success('Comprobante anulado. Ahora puedes anular la venta para devolver el stock.')
  } catch (e: any) {
    toast.error(e.response?.data?.detail ?? e.response?.data?.message ?? 'No se pudo anular el comprobante.')
  }
}

async function doConsult(): Promise<void> {
  if (!detail.value) return
  try {
    detail.value = await invoicingService.consult(detail.value.id)
    await load()
    toast.success(`Estado sincronizado: ${detail.value.status}.`)
  } catch (e: any) {
    toast.error(e.response?.data?.detail ?? e.response?.data?.message ?? 'No se pudo consultar en NubeFact.')
  }
}

onMounted(() => {
  // Desde el dashboard: ?status=RECHAZADO
  const qs = useRoute().query.status
  if (typeof qs === 'string' && qs !== '') statusFilter.value = qs
  return load()
})
</script>

<template>
  <DefaultLayout>
    <div class="card p-0">
      <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 p-4">
        <div class="flex flex-wrap items-center gap-2">
          <input v-model="search" type="search" class="form-input max-w-xs" placeholder="Buscar por número, cliente, venta, placa/serie, VIN o código…" @input="onSearch" />
          <select v-model="statusFilter" class="form-input w-48" @change="load(1)">
            <option value="">Todos los estados</option>
            <option value="PENDIENTE">Pendientes</option>
            <option value="ACEPTADO">Aceptados por SUNAT</option>
            <option value="RECHAZADO">Rechazados</option>
          </select>
        </div>
        <button v-if="auth.can('invoicing.documents.create')" class="btn-primary" @click="openIssue">
          Emitir comprobante
        </button>
      </div>
      <table class="w-full text-left text-sm">
        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
          <tr>
            <th class="px-4 py-3">Comprobante</th>
            <th class="px-4 py-3">Fecha</th>
            <th class="px-4 py-3">Cliente</th>
            <th class="px-4 py-3">Venta</th>
            <th class="px-4 py-3 text-right">Total</th>
            <th class="px-4 py-3">Estado SUNAT</th>
            <th class="px-4 py-3 text-right">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading"><td colspan="7" class="px-4 py-8 text-center text-gray-400">Cargando…</td></tr>
          <tr v-else-if="rows.length === 0"><td colspan="7" class="px-4 py-8 text-center text-gray-400">Sin comprobantes.</td></tr>
          <tr v-for="d in rows" v-else :key="d.id" class="border-t border-gray-100 hover:bg-gray-50">
            <td class="px-4 py-3 font-medium">{{ d.docTypeName }} {{ d.fullNumber }}</td>
            <td class="px-4 py-3">{{ d.issueDate }}</td>
            <td class="px-4 py-3">{{ d.customerName }}</td>
            <td class="px-4 py-3 text-gray-500">{{ d.saleNumber }}</td>
            <td class="px-4 py-3 text-right">{{ d.currency === 'USD' ? 'US$' : 'S/' }} {{ d.total }}</td>
            <td class="px-4 py-3">
              <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium" :class="STATUS_COLORS[d.status]">{{ d.status }}</span>
            </td>
            <td class="px-4 py-3 text-right"><button class="btn-secondary" @click="openDetail(d)">Ver</button></td>
          </tr>
        </tbody>
      </table>
      <div v-if="meta && meta.totalPages > 1" class="flex justify-end gap-2 border-t border-gray-200 p-3">
        <button class="btn-secondary" :disabled="meta.page <= 1" @click="load(meta.page - 1)">Anterior</button>
        <button class="btn-secondary" :disabled="meta.page >= meta.totalPages" @click="load(meta.page + 1)">Siguiente</button>
      </div>
    </div>

    <!-- Emitir -->
    <BaseModal :open="issueModal" title="Emitir comprobante electrónico" @close="issueModal = false">
      <div class="space-y-4">
        <FormField label="Tipo de comprobante" required>
          <select v-model="issueForm.docType" class="form-input" @change="onDocTypeChange">
            <option value="03">Boleta Electrónica</option>
            <option value="01">Factura Electrónica (requiere RUC)</option>
          </select>
        </FormField>
        <FormField label="Buscar venta (cliente, número o documento)">
          <input
            v-model="issueSearch"
            type="search"
            class="form-input"
            placeholder="Escribe el nombre del cliente, número de venta o DNI/RUC…"
            @input="onIssueSearch"
          />
          <p class="mt-1 text-xs text-gray-500">
            Busca en todas las ventas completadas, incluidas las antiguas o cotizaciones aprobadas después.
          </p>
        </FormField>
        <FormField label="Venta completada" required>
          <select v-model.number="issueForm.saleId" class="form-input" size="8">
            <option v-for="s in filteredSales" :key="s.id" :value="s.id">
              {{ s.saleNumber }} — {{ s.customerName }} · {{ s.saleDate }} ({{ s.currency === 'USD' ? 'US$' : 'S/' }} {{ s.total }})
            </option>
          </select>
          <p v-if="issueLoading" class="mt-1 text-xs text-gray-400">Cargando ventas…</p>
          <p v-else-if="filteredSales.length === 0" class="mt-1 text-xs text-amber-600">
            {{ issueSearch.trim() !== ''
              ? 'Ninguna venta coincide con la búsqueda para este tipo de comprobante.'
              : issueForm.docType === '01'
                ? 'No hay ventas con cliente RUC para emitir factura.'
                : 'No hay ventas para boleta (todas son de clientes con RUC).' }}
          </p>
          <p v-else class="mt-1 text-xs text-gray-500">{{ filteredSales.length }} venta(s) disponible(s).</p>
        </FormField>
        <p class="text-xs text-gray-500">
          El comprobante se enviará a <strong>NubeFact</strong> (según el ambiente configurado). Obtendrá su estado real
          y, si SUNAT lo acepta, los enlaces oficiales de PDF / XML / CDR.
        </p>
        <p v-if="issueError" class="text-sm text-red-600">{{ issueError }}</p>
        <div class="flex justify-end gap-3">
          <button class="btn-secondary" @click="issueModal = false">Cancelar</button>
          <button class="btn-primary" :disabled="issuing || filteredSales.length === 0" @click="doIssue">
            {{ issuing ? 'Emitiendo…' : 'Emitir' }}
          </button>
        </div>
      </div>
    </BaseModal>

    <!-- Detalle -->
    <BaseModal :open="detail !== null" :title="`${detail?.docTypeName} ${detail?.fullNumber}`" @close="detail = null">
      <div v-if="detail" class="space-y-3 text-sm">
        <div class="grid grid-cols-2 gap-2 text-gray-600">
          <p>Cliente: <strong class="text-gray-900">{{ detail.customerName }}</strong></p>
          <p>Documento: <strong class="text-gray-900">{{ detail.customerDocument }}</strong></p>
          <p>Fecha de emisión: <strong class="text-gray-900">{{ detail.issueDate }}</strong></p>
          <p>Venta origen: <strong class="text-gray-900">{{ detail.saleNumber }}</strong></p>
        </div>
        <p class="text-right">
          Subtotal: {{ detail.currency === 'USD' ? 'US$' : 'S/' }} {{ detail.subtotal }} · IGV: {{ detail.currency === 'USD' ? 'US$' : 'S/' }} {{ detail.igv }} · <strong>Total: {{ detail.currency === 'USD' ? 'US$' : 'S/' }} {{ detail.total }}</strong>
        </p>
        <div class="rounded-lg bg-gray-50 p-3 text-xs">
          <p><span class="font-semibold">Estado SUNAT:</span> {{ detail.status }}</p>
          <p v-if="detail.hash" class="break-all"><span class="font-semibold">Hash:</span> {{ detail.hash }}</p>
          <p v-if="detail.qrData" class="break-all"><span class="font-semibold">QR:</span> {{ detail.qrData }}</p>
          <p v-if="detail.cdr" class="break-all"><span class="font-semibold">CDR:</span> {{ detail.cdr }}</p>
          <p v-if="detail.errorMessage" class="text-red-600"><span class="font-semibold">Error:</span> {{ detail.errorMessage }}</p>
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-gray-200 pt-3">
          <button class="btn-primary" @click="printComprobante(detail, 'ticket')" title="Imprime el ticket nítido en la impresora térmica (80mm)">Ticket</button>
          <button class="btn-secondary" @click="openComprobantePdf(detail, 'a4')" title="Abre el comprobante A4 en PDF; desde el visor imprimes o descargas">PDF</button>
          <!-- PDF original de NubeFact (formato de su panel): disponible apenas lo registra. -->
          <a
            v-if="detail.pdfUrl"
            class="btn-secondary"
            :href="detail.pdfUrl"
            target="_blank"
            rel="noopener"
            title="PDF original de NubeFact"
          >
            PDF NubeFact
          </a>
          <!-- XML: disponible apenas NubeFact registra el comprobante (no espera la aceptación de SUNAT). -->
          <a
            v-if="detail.xmlUrl"
            class="btn-secondary"
            :href="detail.xmlUrl"
            target="_blank"
            rel="noopener"
            title="XML del comprobante (disponible apenas NubeFact lo registra)"
          >
            XML
          </a>
          <button
            v-else
            class="btn-secondary cursor-not-allowed opacity-50"
            disabled
            title="El XML aparece cuando NubeFact registra el comprobante. Usa Consultar/Reenviar si sigue vacío."
          >
            XML
          </button>
          <a
            v-if="detail.status === 'ACEPTADO' && detail.cdrUrl"
            class="btn-secondary"
            :href="detail.cdrUrl"
            target="_blank"
            rel="noopener"
            title="Constancia de recepción de SUNAT"
          >
            CDR
          </a>
          <button
            v-if="auth.can('invoicing.documents.create') && detail.status !== 'ANULADO'"
            class="btn-secondary !text-red-600"
            title="Marca el comprobante como anulado en el sistema (tras darlo de baja en NubeFact)"
            @click="doAnnul"
          >
            Anular
          </button>
          <button
            v-if="auth.can('invoicing.documents.create') && detail.status !== 'ACEPTADO'"
            class="btn-secondary"
            title="Trae el estado real y los enlaces desde NubeFact"
            @click="doConsult"
          >
            Consultar en NubeFact
          </button>
          <button
            v-if="auth.can('invoicing.documents.create') && detail.status !== 'ACEPTADO'"
            class="btn-primary"
            @click="doResend"
          >
            Reenviar a SUNAT
          </button>
        </div>
      </div>
    </BaseModal>
  </DefaultLayout>
</template>
