<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import FormField from '@/components/ui/FormField.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import UbigeoSelect from '@/components/ui/UbigeoSelect.vue'
import { workshopService } from '@/services/workshop'
import { maintenanceService } from '@/services/maintenance'
import { printServiceOrder, printServiceDelivery, printMotoHistory } from '@/utils/serviceOrder'
import { customerService } from '@/services/masters'
import { unitService, modelService } from '@/services/motorcycles'
import { saleService } from '@/services/sales'
import { sparePartService } from '@/services/inventory'
import { lookupService } from '@/services/lookup'
import { companyService, mediaUrl } from '@/services/company'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import type { PageMeta } from '@/types/common'
import { DOCUMENT_TYPES, type CustomerItem } from '@/types/masters'
import type { UnitItem, ModelItem } from '@/types/motorcycles'
import type { SparePartItem } from '@/types/inventory'
import { ORDER_STATUSES, ORDER_STATUS_LABELS, type OrderStatus, type ServiceOrderItem, type ServiceOrderSummary } from '@/types/workshop'
import type { MaintenancePlanActivity, MaintenancePlanModel, MaintenancePlanServiceDetail } from '@/types/maintenance'

const auth = useAuthStore()
const toast = useToast()

const STATUS_COLORS: Record<string, string> = {
  RECIBIDA: 'bg-gray-200 text-gray-700',
  EN_REPARACION: 'bg-yellow-100 text-yellow-800',
  ENTREGADA: 'bg-green-100 text-green-800',
  ANULADA: 'bg-red-100 text-red-700',
}

const rows = ref<ServiceOrderSummary[]>([])
const meta = ref<PageMeta | null>(null)
const loading = ref(false)
const loadError = ref('')
const search = ref('')
const statusFilter = ref('')
let debounce: ReturnType<typeof setTimeout> | undefined

const customers = ref<CustomerItem[]>([])
const units = ref<UnitItem[]>([])
const models = ref<ModelItem[]>([])
/** Modelo elegido del catálogo para una moto externa (solo UI; jala modelo + marca). */
const externalModelId = ref<number | null>(null)
const spareParts = ref<SparePartItem[]>([])

const modalOpen = ref(false)
const saving = ref(false)
const formError = ref('')
const quickClient = ref(false)
const form = reactive({
  customerId: 0,
  quickCustomerName: '' as string,
  isWarranty: false,
  broughtBy: null as string | null,
  motorcycleUnitId: null as number | null,
  motorcycleDescription: null as string | null,
  plate: null as string | null,
  motoBrand: null as string | null,
  motoColor: null as string | null,
  motoSerial: null as string | null,
  contactPhone: null as string | null,
  contactEmail: null as string | null,
  mileage: null as number | null,
  entryDate: new Date().toISOString().slice(0, 10),
  entryTime: null as string | null,
  estimatedDate: null as string | null,
  estimatedHours: null as number | null,
  mechanicName: null as string | null,
  diagnosis: null as string | null,
  notes: null as string | null,
})

const detail = ref<ServiceOrderSummary | null>(null)
const detailError = ref('')
// Alta múltiple: varias filas de trabajo/repuesto a la vez ("más casillas").
interface DraftItem {
  itemType: 'PART' | 'PART_FREE' | 'LABOR'
  sparePartId: number | null
  description: string
  quantity: number
  unitPrice: number
}
function blankDraft(): DraftItem {
  return { itemType: 'LABOR', sparePartId: spareParts.value[0]?.id ?? null, description: '', quantity: 1, unitPrice: 0 }
}
/** Al elegir un repuesto (o cambiar a tipo Repuesto), jala su precio de venta (editable). */
function onDraftPartChange(d: DraftItem): void {
  if (d.itemType !== 'PART') return
  const p = spareParts.value.find((x) => x.id === d.sparePartId)
  if (p) d.unitPrice = Number(p.salePrice ?? 0)
}
const draftItems = ref<DraftItem[]>([blankDraft()])

// --- Plan de mantenimiento por kilometraje ---
const planModels = ref<MaintenancePlanModel[]>([])
const planForm = reactive({ planId: null as number | null, km: null as number | null })
const planPreview = ref<MaintenancePlanServiceDetail | null>(null)
const planWarnings = ref<string[]>([])
const planLoading = ref(false)
const planApplied = ref(false)
// Selección de repuestos del kit a cargar (por código). Los no disponibles no se pueden marcar.
const planPartSel = reactive<Record<string, boolean>>({})
// Precios editables antes de cargar el plan: mano de obra y precio por repuesto (por código).
const planLaborPrice = ref(0)
const planPartPrice = reactive<Record<string, number>>({})

/** Un repuesto está disponible si está en inventario y tiene stock suficiente. */
function partAvailable(p: { inInventory: boolean; stock: number | null; quantity: number }): boolean {
  return p.inInventory && (p.stock ?? 0) >= p.quantity
}

const selectedPlanModel = computed(() => planModels.value.find((m) => m.id === planForm.planId) ?? null)

// Ítems separados: mantenimiento programado (del plan) vs adicionales (manuales).
const planItems = computed<ServiceOrderItem[]>(() => detail.value?.items?.filter((i) => i.fromPlan) ?? [])
const extraItems = computed<ServiceOrderItem[]>(() => detail.value?.items?.filter((i) => !i.fromPlan) ?? [])
function sumItems(list: ServiceOrderItem[]): number {
  return list.reduce((a, i) => a + Number(i.lineTotal), 0)
}

/** Etiqueta y color de cada acción de la leyenda (I/R/A/E/L). */
const ACTION_LABEL: Record<string, string> = {
  I: 'Inspeccionar', R: 'Reemplazar', A: 'Ajustar', E: 'Engrasar / Lubricar', L: 'Limpiar',
}
const ACTION_COLOR: Record<string, string> = {
  I: 'bg-blue-100 text-blue-700', R: 'bg-red-100 text-red-700', A: 'bg-amber-100 text-amber-700',
  E: 'bg-emerald-100 text-emerald-700', L: 'bg-purple-100 text-purple-700',
}

/** Kilometraje libre (no coincide con un intervalo del plan) → mantenimiento preventivo. */
const isPreventivoKm = computed(
  () => planPreview.value !== null && planPreview.value.parts.length === 0 && !planPreview.value.labor,
)

/** Actividades de la rutina agrupadas por sistema (para la checklist). */
const planActivityGroups = computed(() => {
  const groups: { system: string; items: MaintenancePlanActivity[] }[] = []
  for (const a of planPreview.value?.activities ?? []) {
    let g = groups.find((x) => x.system === a.system)
    if (!g) {
      g = { system: a.system, items: [] }
      groups.push(g)
    }
    g.items.push(a)
  }
  return groups
})

function onPlanModelChange(): void {
  planPreview.value = null
  planApplied.value = false
  planForm.km = selectedPlanModel.value?.kmIntervals[0] ?? null
}

async function loadPlanPreview(): Promise<void> {
  planPreview.value = null
  planApplied.value = false
  const planId = planForm.planId
  const km = planForm.km
  if (!planId || !km) return
  planLoading.value = true
  try {
    const svc = await maintenanceService.service(planId, km)
    planPreview.value = svc
    // Marca por defecto los repuestos disponibles; los que faltan quedan sin marcar.
    Object.keys(planPartSel).forEach((k) => delete planPartSel[k])
    for (const p of svc.parts) planPartSel[p.code] = partAvailable(p)
    // Precios por defecto (editables): mano de obra del plan y precio de venta de cada repuesto.
    planLaborPrice.value = svc.labor?.free ? 0 : Number(svc.labor?.cost ?? 0)
    Object.keys(planPartPrice).forEach((k) => delete planPartPrice[k])
    for (const p of svc.parts) planPartPrice[p.code] = Number(p.salePrice ?? 0)
  } catch {
    detailError.value = 'No se pudo cargar el plan.'
  } finally {
    planLoading.value = false
  }
}

async function applyPlan(): Promise<void> {
  const orderId = detail.value?.id
  const planId = planForm.planId
  const km = planForm.km
  if (!orderId || !planId || !km) return
  detailError.value = ''
  planWarnings.value = []
  planLoading.value = true
  try {
    // Solo se cargan los repuestos disponibles que el mecánico dejó marcados.
    const chosen = (planPreview.value?.parts ?? [])
      .filter((p) => partAvailable(p) && planPartSel[p.code] && p.sparePartId != null)
    const selectedIds = chosen.map((p) => p.sparePartId as number)
    // Precios editados: mano de obra y precio por repuesto (por id de repuesto).
    const partPrices: Record<number, number> = {}
    for (const p of chosen) partPrices[p.sparePartId as number] = Number(planPartPrice[p.code] ?? p.salePrice ?? 0)
    const res = await workshopService.applyPlan(orderId, planId, km, selectedIds, planLaborPrice.value, partPrices)
    planWarnings.value = res.planWarnings ?? []
    detail.value = res
    planApplied.value = true // se mantiene la checklist visible como guía
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo cargar el plan a la orden.'
  } finally {
    planLoading.value = false
  }
}

async function load(page = 1): Promise<void> {
  loading.value = true
  loadError.value = ''
  try {
    const result = await workshopService.list(page, 10, search.value, statusFilter.value)
    rows.value = result.data
    meta.value = result.meta
  } catch (e: any) {
    // No dejar la tabla en "Sin órdenes" en silencio cuando la petición falla
    // (timeout/servidor): mostrar el error y permitir reintentar.
    loadError.value =
      e.response?.data?.detail ??
      (e.response
        ? `No se pudieron cargar las órdenes (error ${e.response.status}). Reintenta.`
        : 'No se pudieron cargar las órdenes (el servidor tardó o no respondió). Reintenta.')
  } finally {
    loading.value = false
  }
}

function onSearch(): void {
  clearTimeout(debounce)
  debounce = setTimeout(() => load(1), 300)
}

function openCreate(): void {
  quickClient.value = false
  Object.assign(form, {
    customerId: 0, // sin preseleccionar: obliga a elegir el cliente (evita guardar con el equivocado)
    quickCustomerName: '',
    isWarranty: false,
    broughtBy: null,
    motorcycleUnitId: null,
    motorcycleDescription: null,
    plate: null,
    motoBrand: null,
    motoColor: null,
    motoSerial: null,
    contactPhone: null,
    contactEmail: null,
    mileage: null,
    entryDate: new Date().toISOString().slice(0, 10),
    entryTime: new Date().toTimeString().slice(0, 5),
    estimatedDate: null,
    estimatedHours: null,
    mechanicName: null,
    diagnosis: null,
    notes: null,
  })
  externalModelId.value = null
  formError.value = ''
  modalOpen.value = true
  void onReceptionCustomerChange() // autocompleta la moto del cliente preseleccionado
}

/** Prellena teléfono/email desde la ficha del cliente (editable). */
function prefillContact(): void {
  const c = customers.value.find((x) => x.id === form.customerId)
  form.contactPhone = c?.phone || c?.mobile || null
  form.contactEmail = c?.email || null
}

/** Aviso bajo el selector de cliente: cuántas motos compró y cuál se autoseleccionó. */
const receptionHint = ref('')
/** true mientras se consulta/abre la historia clínica (evita doble clic). */
const historyLoading = ref(false)

/** Prellena marca/color/serie desde la unidad seleccionada (editable). */
function prefillMoto(): void {
  const u = units.value.find((x) => x.id === form.motorcycleUnitId)
  if (u) {
    form.motoBrand = 'YAMAHA'
    form.motoColor = u.color
    form.motoSerial = u.vin
  } else {
    form.motoBrand = null
    form.motoColor = null
    form.motoSerial = null
  }
}

/** Moto externa: al elegir un modelo del catálogo, jala el modelo y la marca (el resto se llena a mano). */
function onExternalModelChange(): void {
  const m = models.value.find((x) => x.id === externalModelId.value)
  if (m) {
    form.motorcycleDescription = `${m.model} ${m.modelYear}`
    form.motoBrand = m.brandName
  }
}

/** Consulta vehicular por placa (Factiliza): autocompleta marca, modelo, color y serie. */
const placaLoading = ref(false)
async function lookupPlaca(): Promise<void> {
  const placa = (form.plate ?? '').trim()
  if (!placa) {
    toast.error('Escribe la placa primero.')
    return
  }
  placaLoading.value = true
  try {
    const v = await lookupService.placa(placa)
    if (v.marca) form.motoBrand = v.marca
    if (v.color) form.motoColor = v.color
    if (v.serie || v.vin) form.motoSerial = v.serie || v.vin
    // Solo para moto externa: arma la descripción con marca + modelo.
    if (form.motorcycleUnitId === null && (v.marca || v.modelo)) {
      form.motorcycleDescription = `${v.marca} ${v.modelo}`.trim()
    }
    toast.success(`Vehículo encontrado: ${v.marca} ${v.modelo}`.trim())
  } catch (e: any) {
    toast.error(e.response?.data?.message ?? 'No se encontró el vehículo con esa placa.')
  } finally {
    placaLoading.value = false
  }
}

/** Al elegir el cliente: autoselecciona la moto que compró y prellena datos (editable). */
async function onReceptionCustomerChange(): Promise<void> {
  prefillContact()
  receptionHint.value = ''
  form.motorcycleUnitId = null
  if (!form.customerId) {
    prefillMoto()
    return
  }
  try {
    const ids = await saleService.customerUnits(form.customerId)
    const owned = ids.filter((id) => units.value.some((u) => u.id === id))
    form.motorcycleUnitId = owned[0] ?? null
    if (owned.length === 1) {
      receptionHint.value = 'Se encontró la moto que compró este cliente y se autocompletó abajo.'
    } else if (owned.length > 1) {
      receptionHint.value = `Este cliente compró ${owned.length} motos. Se seleccionó la más reciente; puedes cambiarla abajo.`
    } else {
      receptionHint.value = 'Este cliente no tiene motos compradas registradas. Ingresa la moto como externa.'
    }
  } catch {
    /* no bloquear la recepción si falla la consulta */
  }
  prefillMoto()
}

// --- Nuevo cliente en línea (mismo patrón ágil que Ventas: sin salir de la recepción) ---
const customerModalOpen = ref(false)
const newCustSaving = ref(false)
const newCustLookingUp = ref(false)
const newCustError = ref('')
const newCustEmpty = {
  documentType: 'DNI' as (typeof DOCUMENT_TYPES)[number],
  documentNumber: '',
  name: '',
  tradeName: null as string | null,
  address: null as string | null,
  district: null as string | null,
  province: null as string | null,
  department: null as string | null,
  phone: null as string | null,
  mobile: null as string | null,
  email: null as string | null,
  isActive: true,
}
const newCust = reactive({ ...newCustEmpty })

function openNewCustomer(): void {
  Object.assign(newCust, newCustEmpty)
  newCustError.value = ''
  customerModalOpen.value = true
}

/** Autocompleta nombre/dirección consultando el DNI o RUC en línea. */
async function lookupNewCustomer(): Promise<void> {
  const doc = newCust.documentNumber.trim()
  if (newCust.documentType !== 'DNI' && newCust.documentType !== 'RUC') {
    toast.info('La consulta automática solo aplica a DNI y RUC.')
    return
  }
  newCustLookingUp.value = true
  try {
    if (newCust.documentType === 'DNI') {
      newCust.name = (await lookupService.dni(doc)).nombreCompleto
    } else {
      const c = await lookupService.ruc(doc)
      newCust.name = c.razonSocial
      newCust.tradeName = c.nombreComercial ?? newCust.tradeName
      newCust.address = c.direccion ?? newCust.address
      newCust.district = c.distrito ?? newCust.district
      newCust.province = c.provincia ?? newCust.province
      newCust.department = c.departamento ?? newCust.department
    }
    toast.success('Datos cargados.')
  } catch (e: any) {
    toast.error(e.response?.data?.message ?? 'No se pudo consultar el documento.')
  } finally {
    newCustLookingUp.value = false
  }
}

/** Crea el cliente y lo deja seleccionado en la recepción (con su autorelleno de moto). */
async function saveNewCustomer(): Promise<void> {
  newCustSaving.value = true
  newCustError.value = ''
  try {
    const created = await customerService.create({
      documentType: newCust.documentType,
      documentNumber: newCust.documentNumber.trim(),
      name: newCust.name.trim(),
      tradeName: newCust.tradeName,
      address: newCust.address,
      district: newCust.district,
      province: newCust.province,
      department: newCust.department,
      phone: newCust.phone,
      mobile: newCust.mobile,
      email: newCust.email,
      priceListId: null,
      customerTypeId: null,
      isActive: true,
    })
    customers.value.unshift(created)
    form.customerId = created.id
    customerModalOpen.value = false
    await onReceptionCustomerChange()
    toast.success('Cliente creado y seleccionado.')
  } catch (e: any) {
    newCustError.value = e.response?.data?.detail ?? e.response?.data?.message ?? 'No se pudo crear el cliente.'
  } finally {
    newCustSaving.value = false
  }
}

/** Abre la historia clínica (PDF) desde una ORDEN (sirve para motos registradas y externas). */
async function openOrderHistory(orderId: number | null | undefined): Promise<void> {
  if (!orderId || historyLoading.value) return
  historyLoading.value = true
  const w = window.open('', '_blank')
  if (w) w.document.write('<p style="font-family:Arial;padding:20px">Generando historia clínica…</p>')
  try {
    printMotoHistory(await workshopService.orderHistory(orderId), w)
  } catch {
    w?.close()
  } finally {
    historyLoading.value = false
  }
}

/** Abre la historia clínica (PDF) de una unidad. Reutilizada en recepción y en el detalle. */
async function openHistory(unitId: number | null | undefined): Promise<void> {
  if (!unitId || historyLoading.value) return
  historyLoading.value = true
  // Se abre la ventana YA (dentro del clic) para que el navegador no la bloquee
  // al terminar la consulta; luego se rellena con el documento.
  const w = window.open('', '_blank')
  if (w) w.document.write('<p style="font-family:Arial;padding:20px">Generando historia clínica…</p>')
  try {
    printMotoHistory(await workshopService.motoHistory(unitId), w)
  } catch {
    w?.close()
  } finally {
    historyLoading.value = false
  }
}

async function save(): Promise<void> {
  // Validación del cliente según el modo (rápido = solo nombre; normal = seleccionado).
  if (quickClient.value) {
    if (!form.quickCustomerName.trim()) {
      formError.value = 'Escribe el nombre del cliente.'
      return
    }
  } else if (!form.customerId) {
    formError.value = 'Selecciona un cliente o usa "Cliente rápido".'
    return
  }
  saving.value = true
  formError.value = ''
  try {
    const payload = quickClient.value
      ? { ...form, customerId: 0, quickCustomerName: form.quickCustomerName.trim() }
      : { ...form, quickCustomerName: '' }
    const created = await workshopService.create(payload)
    modalOpen.value = false
    detail.value = created
    await load()
  } catch (e: any) {
    formError.value = e.response?.data?.detail ?? e.response?.data?.message ?? 'No se pudo crear la orden.'
  } finally {
    saving.value = false
  }
}

async function openDetail(row: ServiceOrderSummary): Promise<void> {
  detail.value = await workshopService.get(row.id)
  detailError.value = ''
  draftItems.value = [blankDraft()]
  planWarnings.value = []
  planPreview.value = null
  planApplied.value = false
  Object.keys(planPartSel).forEach((k) => delete planPartSel[k])

  // Si la orden YA tiene un plan cargado, se reconstruye la rutina/checklist para
  // que el mecánico vea qué se debe hacer (queda como guía, ya aplicada).
  const d = detail.value
  const appliedPlanId = d.planModel ? (planModels.value.find((m) => m.model === d.planModel)?.id ?? null) : null
  if (appliedPlanId && d.planKm) {
    planForm.planId = appliedPlanId
    planForm.km = d.planKm
    await loadPlanPreview()
    planApplied.value = true // ya aplicado: checklist visible como guía, sin volver a cargar
  } else {
    planForm.planId = null
    planForm.km = null
  }
}

function addDraftRow(): void {
  draftItems.value.push(blankDraft())
}
function removeDraftRow(i: number): void {
  draftItems.value.splice(i, 1)
  if (!draftItems.value.length) draftItems.value.push(blankDraft())
}

/** Agrega TODAS las filas completadas a la orden (una llamada por fila). */
async function submitDrafts(): Promise<void> {
  if (!detail.value) return
  detailError.value = ''
  const orderId = detail.value.id
  const rows = draftItems.value.filter((d) => (d.itemType === 'PART' ? d.sparePartId != null : d.description.trim() !== ''))
  if (!rows.length) {
    detailError.value = 'Completa al menos una fila (descripción o repuesto).'
    return
  }
  try {
    for (const d of rows) {
      detail.value = await workshopService.addItem(orderId, {
        itemType: d.itemType,
        sparePartId: d.sparePartId,
        description: d.description,
        quantity: d.quantity,
        unitPrice: d.unitPrice,
      })
    }
    draftItems.value = [blankDraft()]
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo agregar alguna línea.'
  }
}

async function doRemoveItem(itemId: number): Promise<void> {
  if (!detail.value) return
  try {
    detail.value = await workshopService.removeItem(detail.value.id, itemId)
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo retirar la línea.'
  }
}

/** Edita cantidad o precio de una línea ya cargada (P.Unit / Cant. editables). */
async function doUpdateItem(item: ServiceOrderItem, patch: { quantity?: number; unitPrice?: number }): Promise<void> {
  if (!detail.value) return
  const qty = patch.quantity ?? item.quantity
  const price = patch.unitPrice ?? Number(item.unitPrice)
  // No dispara la llamada si no cambió nada.
  if (qty === item.quantity && price === Number(item.unitPrice)) return
  detailError.value = ''
  try {
    detail.value = await workshopService.updateItem(detail.value.id, item.id, { quantity: qty, unitPrice: price })
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo actualizar la línea.'
  }
}

/** Avanza la orden a la siguiente etapa con un clic (Recibida → En trabajo). */
async function advanceTo(status: OrderStatus): Promise<void> {
  if (!detail.value) return
  detailError.value = ''
  try {
    detail.value = await workshopService.changeStatus(detail.value.id, status)
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo cambiar el estado.'
  }
}

/** Zona tributaria para facturar el servicio. Amazonía (exonerado) por defecto (Tingo María). */
const invoiceZone = ref<'AMAZONIA' | 'LOCAL'>('AMAZONIA')
const invoicing = ref(false)

/** Facturar y entregar en un solo paso (Etapa 3): emite el comprobante y marca entregada. */
async function doInvoiceAndDeliver(): Promise<void> {
  if (!detail.value) return
  if (!window.confirm('Se emitirá el comprobante y la orden quedará ENTREGADA. ¿Continuar?')) return
  detailError.value = ''
  invoicing.value = true
  try {
    detail.value = await workshopService.invoice(detail.value.id, invoiceZone.value, true)
    await load(meta.value?.page ?? 1)
    toast.success('Orden facturada y entregada.')
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo facturar y entregar la orden.'
  } finally {
    invoicing.value = false
  }
}

/** Entregar por garantía (Etapa 3 sin cobro): marca entregada, sin venta ni comprobante. */
async function doDeliverWarranty(): Promise<void> {
  if (!detail.value) return
  if (!window.confirm('La orden quedará ENTREGADA por garantía, sin cobro ni comprobante. ¿Continuar?')) return
  detailError.value = ''
  invoicing.value = true
  try {
    detail.value = await workshopService.deliverWarranty(detail.value.id)
    await load(meta.value?.page ?? 1)
    toast.success('Orden entregada por garantía (sin cobro).')
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo entregar la orden por garantía.'
  } finally {
    invoicing.value = false
  }
}

/** Convierte una orden existente a garantía (o la revierte a normal). */
async function doSetWarranty(value: boolean): Promise<void> {
  if (!detail.value) return
  const msg = value
    ? 'Marcar esta orden como GARANTÍA (sin cobro, no se facturará). ¿Continuar?'
    : 'Quitar la garantía: la orden volverá a facturarse normalmente. ¿Continuar?'
  if (!window.confirm(msg)) return
  detailError.value = ''
  try {
    detail.value = await workshopService.setWarranty(detail.value.id, value)
    await load(meta.value?.page ?? 1)
    toast.success(value ? 'Orden marcada como garantía.' : 'Garantía quitada.')
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo cambiar el tipo de la orden.'
  }
}

async function doCancel(): Promise<void> {
  if (!detail.value) return
  const reason = window.prompt('Motivo de anulación (opcional):') ?? ''
  if (!window.confirm('¿Anular esta orden? Se devolverá el stock de los repuestos usados.')) return
  detailError.value = ''
  try {
    detail.value = await workshopService.cancel(detail.value.id, reason)
    await load(meta.value?.page ?? 1)
  } catch (e: any) {
    detailError.value = e.response?.data?.detail ?? 'No se pudo anular la orden.'
  }
}

/** La orden se puede editar si no está entregada ni anulada. */
const orderEditable = computed(() => detail.value != null && !detail.value.deliveredAt && detail.value.status !== 'ANULADA')

/** Logo de la empresa (URL absoluta) para los documentos imprimibles. */
const companyLogo = ref('')

function doPrint(): void {
  if (detail.value) printServiceOrder(detail.value, companyLogo.value)
}

function doDelivery(): void {
  if (detail.value) printServiceDelivery(detail.value, companyLogo.value)
}

onMounted(async () => {
  // Los datos del formulario se cargan PRIMERO e independientes: si la lista de
  // órdenes falla, el formulario de recepción igual tiene clientes/motos/repuestos.
  try {
    customers.value = (await customerService.list({ page: 1, perPage: 100, search: '', sort: 'name', direction: 'asc' })).data.filter((c) => c.isActive)
  } catch { /* no bloquear el formulario */ }
  try {
    units.value = (await unitService.list({ page: 1, perPage: 100, search: '', sort: 'internalCode', direction: 'asc' })).data.filter((u) => u.status !== 'BAJA')
  } catch { units.value = [] }
  try {
    models.value = (await modelService.list({ page: 1, perPage: 200, search: '', sort: 'model', direction: 'asc' })).data.filter((m) => m.isActive)
  } catch { models.value = [] }
  try {
    // Cargar TODOS los repuestos activos (no solo 100): el selector filtra en pantalla,
    // así que si solo se cargan 100, los repuestos fuera de esos 100 nunca aparecen al buscar.
    spareParts.value = (await sparePartService.list({ page: 1, perPage: 5000, search: '', sort: 'description', direction: 'asc' })).data.filter((p) => p.isActive)
  } catch { spareParts.value = [] }
  try {
    planModels.value = await maintenanceService.models()
  } catch { planModels.value = [] }
  try {
    // Logo para los documentos (Orden, Acta). URL absoluta; si no hay logo subido,
    // usa el logo por defecto de la tienda (igual que la historia clínica).
    const info = await companyService.publicInfo()
    const abs = (p: string): string => (p.startsWith('http') ? p : window.location.origin + (p.startsWith('/') ? p : '/' + p))
    const path = mediaUrl(info.logoFullPath)
    companyLogo.value = path ? abs(path) : abs('/brand/logo-full.png')
  } catch { companyLogo.value = window.location.origin + '/brand/logo-full.png' }
  load().catch(() => undefined)
})
</script>

<template>
  <DefaultLayout>
    <div class="mb-4 flex flex-wrap gap-2">
      <button
        v-for="f in ['', ...ORDER_STATUSES]"
        :key="f"
        class="rounded-lg px-3 py-1.5 text-sm font-medium transition"
        :class="statusFilter === f ? 'bg-primary-600 text-white' : 'border border-gray-300 bg-white text-gray-700'"
        @click="statusFilter = f; load(1)"
      >
        {{ f === '' ? 'Todas' : ORDER_STATUS_LABELS[f] }}
      </button>
    </div>

    <div class="card p-0">
      <div class="flex items-center justify-between gap-4 border-b border-gray-200 p-4">
        <input v-model="search" type="search" class="form-input max-w-xs" placeholder="Buscar por orden, cliente o placa…" @input="onSearch" />
        <button v-if="auth.can('workshop.orders.create')" class="btn-primary" @click="openCreate">
          Recepcionar motocicleta
        </button>
      </div>
      <table class="w-full text-left text-sm">
        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
          <tr>
            <th class="px-4 py-3">Orden</th>
            <th class="px-4 py-3">Cliente</th>
            <th class="px-4 py-3">Motocicleta</th>
            <th class="px-4 py-3">Mecánico</th>
            <th class="px-4 py-3 text-right">Total</th>
            <th class="px-4 py-3">Estado</th>
            <th class="px-4 py-3 text-right">Acciones</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="loading"><td colspan="7" class="px-4 py-8 text-center text-gray-400">Cargando…</td></tr>
          <tr v-else-if="loadError">
            <td colspan="7" class="px-4 py-8 text-center">
              <p class="text-red-600">{{ loadError }}</p>
              <button class="btn-secondary mt-2" @click="load(meta?.page ?? 1)">Reintentar</button>
            </td>
          </tr>
          <tr v-else-if="rows.length === 0"><td colspan="7" class="px-4 py-8 text-center text-gray-400">Sin órdenes.</td></tr>
          <tr v-for="o in rows" v-else :key="o.id" class="border-t border-gray-100 hover:bg-gray-50">
            <td class="px-4 py-3 font-medium">{{ o.orderNumber }}</td>
            <td class="px-4 py-3">{{ o.customerName }}</td>
            <td class="px-4 py-3 text-gray-600">{{ o.motorcycleLabel }} <span v-if="o.plate" class="text-xs text-gray-400">({{ o.plate }})</span></td>
            <td class="px-4 py-3 text-gray-500">{{ o.mechanicName ?? '—' }}</td>
            <td class="px-4 py-3 text-right">S/ {{ o.total }}</td>
            <td class="px-4 py-3">
              <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium" :class="STATUS_COLORS[o.status]">
                {{ ORDER_STATUS_LABELS[o.status] ?? o.status }}
              </span>
            </td>
            <td class="px-4 py-3 text-right"><button class="btn-secondary" @click="openDetail(o)">Ver</button></td>
          </tr>
        </tbody>
      </table>
      <div v-if="meta && meta.totalPages > 1" class="flex justify-end gap-2 border-t border-gray-200 p-3">
        <button class="btn-secondary" :disabled="meta.page <= 1" @click="load(meta.page - 1)">Anterior</button>
        <button class="btn-secondary" :disabled="meta.page >= meta.totalPages" @click="load(meta.page + 1)">Siguiente</button>
      </div>
    </div>

    <!-- Recepción -->
    <BaseModal :open="modalOpen" title="Recepción de motocicleta" size="xl" @close="modalOpen = false">
      <form class="space-y-4" @submit.prevent="save">
        <!-- Esencial: lo mínimo para registrar rápido cuando hay cola. -->
        <FormField label="Cliente (titular)" required>
          <!-- Cliente rápido: solo nombre, sin DNI, para recibir motos con rapidez cuando hay cola. -->
          <div v-if="quickClient" class="flex gap-2">
            <input
              v-model="form.quickCustomerName"
              class="form-input flex-1"
              maxlength="200"
              placeholder="Nombre del cliente (ej. Marco Antonio Aguinaga)"
            />
          </div>
          <div v-else class="flex gap-2">
            <div class="flex-1">
              <SearchableSelect
                v-model="form.customerId"
                :options="customers"
                :option-label="(c) => `${c.name} (${c.documentNumber})`"
                placeholder="Escribe nombre, DNI o RUC…"
                @change="onReceptionCustomerChange"
              />
            </div>
            <button type="button" class="btn-secondary whitespace-nowrap" title="Registrar un cliente nuevo" @click="openNewCustomer">+ Nuevo cliente</button>
          </div>
          <label class="mt-1 flex items-center gap-1 text-xs text-gray-600">
            <input type="checkbox" v-model="quickClient" />
            Cliente rápido: escribir solo el nombre (sin DNI)
          </label>
          <p v-if="receptionHint && !quickClient" class="mt-1 text-xs" :class="form.motorcycleUnitId ? 'text-emerald-700' : 'text-gray-500'">{{ receptionHint }}</p>
        </FormField>
        <!-- Garantía: la orden queda como registro de mantenimiento, sin cobro ni venta. -->
        <label class="flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
          <input type="checkbox" v-model="form.isWarranty" />
          <span><b>Atención por garantía</b> — no se cobra ni genera venta; queda registrada y sale en el reporte de garantías.</span>
        </label>
        <FormField label="Unidad vendida por la empresa (expediente digital)">
          <div class="flex gap-2">
            <select v-model.number="form.motorcycleUnitId" class="form-input flex-1" @change="prefillMoto">
              <option :value="null">— Motocicleta externa —</option>
              <option v-for="u in units" :key="u.id" :value="u.id">{{ u.internalCode }} — {{ u.modelName }} ({{ u.vin }})</option>
            </select>
            <button
              v-if="form.motorcycleUnitId"
              type="button"
              class="btn-secondary whitespace-nowrap"
              :disabled="historyLoading"
              title="Ver el historial de servicios de esta moto (PDF)"
              @click="openHistory(form.motorcycleUnitId)"
            >
              {{ historyLoading ? 'Abriendo…' : '📋 Historia clínica' }}
            </button>
          </div>
        </FormField>
        <FormField v-if="form.motorcycleUnitId === null" label="Modelo (elige del catálogo — jala el modelo y la marca)">
          <SearchableSelect
            v-model="externalModelId"
            :options="models"
            :option-label="(m) => `${m.model} · ${m.modelYear}`"
            placeholder="Escribe el modelo (ej. XTZ150, T115, FZ)…"
            @change="onExternalModelChange"
          />
        </FormField>
        <FormField v-if="form.motorcycleUnitId === null" label="Descripción de la motocicleta" required>
          <input v-model="form.motorcycleDescription" class="form-input" required maxlength="200" placeholder="Se llena al elegir el modelo; puedes ajustarla" />
        </FormField>
        <div class="grid grid-cols-3 gap-4">
          <FormField label="Placa">
            <div class="flex gap-1">
              <input v-model="form.plate" class="form-input uppercase" maxlength="10" placeholder="Ej. 1234-AB" @keyup.enter.prevent="lookupPlaca" />
              <button type="button" class="btn-secondary whitespace-nowrap" :disabled="placaLoading" title="Consultar datos del vehículo por placa" @click="lookupPlaca">
                {{ placaLoading ? '…' : 'Buscar' }}
              </button>
            </div>
          </FormField>
          <FormField label="Kilometraje">
            <input v-model.number="form.mileage" type="number" min="0" class="form-input" />
          </FormField>
          <FormField label="Motivo / diagnóstico">
            <input v-model="form.diagnosis" class="form-input" placeholder="Qué reporta o qué se hará" />
          </FormField>
        </div>

        <!-- Resto opcional, plegado para no alargar la recepción. -->
        <details class="rounded-lg border border-gray-200 p-3">
          <summary class="cursor-pointer select-none text-sm font-medium text-gray-600">Más detalles (opcional)</summary>
          <div class="mt-3 space-y-4">
            <FormField label="Ingresa / a nombre de">
              <input v-model="form.broughtBy" class="form-input" maxlength="150" placeholder="Quién trae la moto, si es distinto" />
            </FormField>
            <div class="grid grid-cols-3 gap-4">
              <FormField label="Marca">
                <input v-model="form.motoBrand" class="form-input" maxlength="60" placeholder="Yamaha" />
              </FormField>
              <FormField label="Color">
                <input v-model="form.motoColor" class="form-input" maxlength="60" />
              </FormField>
              <FormField label="N° de serie">
                <input v-model="form.motoSerial" class="form-input" maxlength="60" />
              </FormField>
            </div>
            <div class="grid grid-cols-4 gap-4">
              <FormField label="Fecha de ingreso">
                <input v-model="form.entryDate" type="date" class="form-input" />
              </FormField>
              <FormField label="Hora de ingreso">
                <input v-model="form.entryTime" type="time" class="form-input" />
              </FormField>
              <FormField label="Tiempo estimado (h)">
                <input v-model.number="form.estimatedHours" type="number" min="0" step="0.5" class="form-input" placeholder="Ej. 3" />
              </FormField>
              <FormField label="Mecánico asignado">
                <input v-model="form.mechanicName" class="form-input" maxlength="100" />
              </FormField>
            </div>
            <div class="grid grid-cols-2 gap-4">
              <FormField label="Teléfono de contacto">
                <input v-model="form.contactPhone" class="form-input" maxlength="30" />
              </FormField>
              <FormField label="Email de contacto">
                <input v-model="form.contactEmail" type="email" class="form-input" maxlength="120" />
              </FormField>
            </div>
            <FormField label="Observaciones">
              <input v-model="form.notes" class="form-input" />
            </FormField>
          </div>
        </details>
        <p v-if="formError" class="text-sm text-red-600">{{ formError }}</p>
        <div class="flex justify-end gap-3 pt-2">
          <button type="button" class="btn-secondary" @click="modalOpen = false">Cancelar</button>
          <button type="submit" class="btn-primary" :disabled="saving">{{ saving ? 'Guardando…' : 'Crear orden' }}</button>
        </div>
      </form>
    </BaseModal>

    <!-- Nuevo cliente (en línea, sin salir de la recepción) -->
    <BaseModal :open="customerModalOpen" title="Nuevo cliente" @close="customerModalOpen = false">
      <form class="space-y-4" @submit.prevent="saveNewCustomer">
        <div class="grid grid-cols-2 gap-4">
          <FormField label="Tipo de Documento" required>
            <select v-model="newCust.documentType" class="form-input" required>
              <option v-for="t in DOCUMENT_TYPES" :key="t" :value="t">{{ t }}</option>
            </select>
          </FormField>
          <FormField label="Número de Documento" required>
            <div class="flex gap-2">
              <input v-model="newCust.documentNumber" class="form-input" required maxlength="20" />
              <button
                type="button"
                class="btn-secondary whitespace-nowrap"
                :disabled="newCustLookingUp || !newCust.documentNumber"
                :title="`Consultar ${newCust.documentType} en línea`"
                @click="lookupNewCustomer"
              >
                {{ newCustLookingUp ? '…' : 'Buscar' }}
              </button>
            </div>
          </FormField>
        </div>
        <FormField :label="newCust.documentType === 'RUC' ? 'Razón Social' : 'Nombres y Apellidos'" required>
          <input v-model="newCust.name" class="form-input" required maxlength="200" />
        </FormField>
        <FormField label="Nombre Comercial">
          <input v-model="newCust.tradeName" class="form-input" maxlength="150" />
        </FormField>
        <FormField label="Dirección">
          <input v-model="newCust.address" class="form-input" maxlength="200" />
        </FormField>
        <UbigeoSelect
          v-model:department="newCust.department"
          v-model:province="newCust.province"
          v-model:district="newCust.district"
        />
        <div class="grid grid-cols-2 gap-4">
          <FormField label="Teléfono">
            <input v-model="newCust.phone" class="form-input" maxlength="20" />
          </FormField>
          <FormField label="Correo">
            <input v-model="newCust.email" type="email" class="form-input" maxlength="150" />
          </FormField>
        </div>
        <p v-if="newCustError" class="text-sm text-red-600">{{ newCustError }}</p>
        <p class="text-xs text-gray-500">Se guardará en tu lista de clientes y quedará seleccionado en la recepción.</p>
        <div class="flex justify-end gap-3 pt-2">
          <button type="button" class="btn-secondary" @click="customerModalOpen = false">Cancelar</button>
          <button type="submit" class="btn-primary" :disabled="newCustSaving">
            {{ newCustSaving ? 'Guardando…' : 'Crear y seleccionar' }}
          </button>
        </div>
      </form>
    </BaseModal>

    <!-- Detalle -->
    <BaseModal :open="detail !== null" :title="`${detail?.orderNumber} — ${detail?.customerName}`" size="xl" @close="detail = null">
      <div v-if="detail" class="space-y-4 text-sm">
        <div v-if="detail.isWarranty" class="flex items-center justify-between gap-2 rounded-lg border border-amber-300 bg-amber-100 px-3 py-2 text-sm font-semibold text-amber-800">
          <span>🛡 ORDEN POR GARANTÍA — sin cobro. Registra el mantenimiento y descuenta repuestos, pero no genera venta.</span>
          <button
            v-if="detail.status !== 'ENTREGADA' && detail.status !== 'ANULADA' && !detail.invoiceSaleId"
            class="whitespace-nowrap text-xs font-normal text-amber-700 underline hover:text-amber-900"
            @click="doSetWarranty(false)"
          >Quitar garantía</button>
        </div>
        <div
          v-else-if="detail.status !== 'ENTREGADA' && detail.status !== 'ANULADA' && !detail.invoiceSaleId && auth.can('workshop.orders.edit')"
          class="flex items-center justify-between gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-600"
        >
          <span>¿Esta moto viene por garantía? Márcala para que no se cobre y quede solo como registro.</span>
          <button class="btn-secondary whitespace-nowrap !py-1 !text-xs" @click="doSetWarranty(true)">🛡 Marcar como garantía</button>
        </div>
        <div class="grid grid-cols-2 gap-2 text-gray-600">
          <p>Cliente (titular): <strong class="text-gray-900">{{ detail.customerName }}</strong> <span v-if="detail.customerDocument" class="text-xs text-gray-400">({{ detail.customerDocument }})</span></p>
          <p v-if="detail.broughtBy">Ingresa / a nombre de: <strong class="text-gray-900">{{ detail.broughtBy }}</strong></p>
          <p v-if="detail.planModel" class="col-span-2 rounded bg-primary-50 px-2 py-1">
            Plan de mantenimiento: <strong class="text-primary-700">{{ detail.planModel }} — {{ detail.planKm?.toLocaleString('es-PE') }} km</strong>
          </p>
          <p>Motocicleta: <strong class="text-gray-900">{{ detail.motorcycleLabel }}</strong></p>
          <p>Placa: <strong class="text-gray-900">{{ detail.plate ?? '—' }}</strong></p>
          <p>Kilometraje: <strong class="text-gray-900">{{ detail.mileage ?? '—' }}</strong></p>
          <p>Ingreso: <strong class="text-gray-900">{{ detail.entryDate }}<span v-if="detail.entryTime"> · {{ detail.entryTime }}</span></strong></p>
          <p>Tiempo estimado: <strong class="text-gray-900">{{ detail.estimatedHours ? Number(detail.estimatedHours) + ' h' : (detail.estimatedDate ?? '—') }}</strong></p>
          <p>Mecánico: <strong class="text-gray-900">{{ detail.mechanicName ?? '—' }}</strong></p>
          <p class="col-span-2">Diagnóstico: <strong class="text-gray-900">{{ detail.diagnosis ?? '—' }}</strong></p>
          <p v-if="detail.notes" class="col-span-2">Observaciones: <strong class="text-gray-900">{{ detail.notes }}</strong></p>
        </div>

        <!-- Documentos: historia clínica siempre; actas según la etapa. -->
        <div class="flex flex-wrap justify-end gap-2">
          <button class="btn-secondary" :disabled="historyLoading" @click="openOrderHistory(detail.id)">
            {{ historyLoading ? 'Abriendo…' : '📋 Historia clínica' }}
          </button>
          <button v-if="detail.status !== 'RECIBIDA'" class="btn-secondary" @click="doPrint">🖨 Orden / Acta</button>
          <button v-if="detail.status === 'ENTREGADA'" class="btn-secondary" @click="doDelivery">🖨 Acta de Entrega</button>
        </div>

        <!-- Avance del flujo en 3 etapas, con un clic. -->
        <div v-if="auth.can('workshop.orders.edit') && orderEditable" class="rounded-lg bg-gray-50 p-3">
          <p class="mb-2 text-xs font-semibold uppercase text-gray-500">Avanzar la orden</p>

          <div v-if="detail.status === 'RECIBIDA'" class="flex flex-wrap items-center gap-2">
            <button class="btn-primary" @click="advanceTo('EN_REPARACION')">▶ Pasar a trabajo</button>
            <span class="text-xs text-gray-500">Carga los trabajos/repuestos e imprime las actas en esta etapa.</span>
          </div>

          <!-- Ya facturada (p. ej. orden antigua): solo falta marcar entregada. -->
          <div v-else-if="detail.status === 'EN_REPARACION' && detail.invoiceSaleId" class="flex flex-wrap items-center gap-2">
            <button class="btn-primary" @click="advanceTo('ENTREGADA')">✓ Marcar entregada</button>
            <span class="text-xs text-gray-500">Esta orden ya fue facturada (venta #{{ detail.invoiceSaleId }}).</span>
          </div>

          <!-- Garantía: se entrega sin cobro ni comprobante. -->
          <div v-else-if="detail.status === 'EN_REPARACION' && detail.isWarranty" class="flex flex-wrap items-center gap-2">
            <button class="btn-primary" :disabled="invoicing" @click="doDeliverWarranty">
              {{ invoicing ? 'Procesando…' : '✓ Entregar por garantía (sin cobro)' }}
            </button>
            <span class="text-xs text-amber-700">Orden por garantía: no genera venta ni comprobante.</span>
          </div>

          <div v-else-if="detail.status === 'EN_REPARACION'" class="flex flex-wrap items-center gap-2">
            <label class="text-xs text-gray-600">Zona:</label>
            <select v-model="invoiceZone" class="form-input !w-auto !py-1 !text-sm">
              <option value="AMAZONIA">Amazonía (exonerado de IGV)</option>
              <option value="LOCAL">Local (con IGV)</option>
            </select>
            <button class="btn-primary" :disabled="invoicing" @click="doInvoiceAndDeliver">
              {{ invoicing ? 'Procesando…' : '✓ Facturar y entregar' }}
            </button>
          </div>
        </div>

        <!-- Plan de mantenimiento por kilometraje -->
        <div v-if="auth.can('workshop.orders.edit') && orderEditable" class="rounded-lg border border-gray-200 bg-gray-50 p-3">
          <p class="mb-2 text-xs font-semibold uppercase text-gray-500">Cargar plan de mantenimiento</p>
          <div class="grid grid-cols-12 items-end gap-2">
            <div class="col-span-5">
              <label class="form-label text-xs">Modelo</label>
              <select v-model.number="planForm.planId" class="form-input" @change="onPlanModelChange">
                <option :value="null">— Selecciona —</option>
                <option v-for="m in planModels" :key="m.id" :value="m.id">{{ m.model }}</option>
              </select>
            </div>
            <div class="col-span-4">
              <label class="form-label text-xs">Kilometraje</label>
              <input
                v-model.number="planForm.km"
                type="number"
                min="0"
                step="500"
                list="km-suggestions"
                class="form-input"
                :disabled="!selectedPlanModel"
                placeholder="km (elige o escribe)"
                @change="loadPlanPreview"
              />
              <datalist id="km-suggestions">
                <option v-for="k in selectedPlanModel?.kmIntervals ?? []" :key="k" :value="k" />
              </datalist>
            </div>
            <div class="col-span-3">
              <button class="btn-secondary w-full" :disabled="!planForm.planId || !planForm.km || planLoading" @click="loadPlanPreview">
                Ver plan
              </button>
            </div>
          </div>

          <!-- Kilometraje libre: mantenimiento preventivo (sin kit programado) -->
          <div v-if="planPreview && isPreventivoKm" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
            <strong>Mantenimiento preventivo</strong> — el kilometraje {{ planPreview.km.toLocaleString('es-PE') }} no corresponde a un servicio programado.
            No hay kit ni mano de obra predefinidos; agrega los repuestos y la mano de obra manualmente abajo en “Agregar trabajo o repuesto”.
          </div>

          <!-- Vista previa del servicio (programado) -->
          <div v-if="planPreview && !isPreventivoKm" class="mt-3 space-y-2">
            <div class="flex flex-wrap items-center gap-2 text-sm text-gray-700">
              <span>Mano de obra: S/</span>
              <input
                v-model.number="planLaborPrice"
                type="number"
                step="0.01"
                min="0"
                :disabled="planApplied"
                class="form-input !w-28 !py-1 !text-sm"
              />
              <span v-if="planPreview.labor?.free && Number(planLaborPrice) === 0" class="text-xs font-medium text-emerald-600">Gratuito (incluido)</span>
              <span v-if="planPreview.labor?.hours != null" class="text-xs text-gray-400">· {{ planPreview.labor.hours }} h</span>
              <span class="text-xs text-gray-400">· {{ planPreview.activities.length }} actividades de revisión</span>
            </div>

            <!-- Checklist de la rutina: qué se hace en cada punto según la leyenda -->
            <div v-if="planActivityGroups.length" class="rounded-lg border border-gray-200 bg-white p-3">
              <div class="mb-2 flex items-center justify-between">
                <p class="text-xs font-semibold uppercase text-gray-500">Rutina del servicio ({{ planPreview.km.toLocaleString('es-PE') }} km)</p>
                <div class="flex flex-wrap gap-1">
                  <span v-for="(lab, k) in ACTION_LABEL" :key="k" class="inline-flex items-center gap-1 text-[10px] text-gray-500">
                    <span class="inline-flex h-4 w-4 items-center justify-center rounded font-bold" :class="ACTION_COLOR[k]">{{ k }}</span>{{ lab }}
                  </span>
                </div>
              </div>
              <div v-for="g in planActivityGroups" :key="g.system" class="border-t border-gray-100 py-1.5 first:border-t-0">
                <p class="text-xs font-semibold text-gray-600">{{ g.system }}</p>
                <ul class="mt-0.5 space-y-0.5">
                  <li v-for="(a, idx) in g.items" :key="idx" class="flex items-start gap-2 text-xs text-gray-700">
                    <span class="mt-0.5 inline-flex h-4 w-4 shrink-0 items-center justify-center rounded font-bold" :class="ACTION_COLOR[a.action] ?? 'bg-gray-100 text-gray-600'" :title="ACTION_LABEL[a.action] ?? a.action">{{ a.action }}</span>
                    <span>{{ a.activity }}</span>
                  </li>
                </ul>
              </div>
            </div>

            <table class="w-full text-left text-xs">
              <thead class="uppercase text-gray-500">
                <tr>
                  <th class="w-6 py-1"></th>
                  <th class="py-1">Repuesto</th>
                  <th class="py-1 text-right">Cant.</th>
                  <th class="py-1 text-right">P.Unit</th>
                  <th class="py-1 text-right">Stock</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in planPreview.parts" :key="p.code" class="border-t border-gray-100" :class="partAvailable(p) ? '' : 'text-red-600'">
                  <td class="py-1">
                    <input v-model="planPartSel[p.code]" type="checkbox" :disabled="!partAvailable(p) || planApplied" />
                  </td>
                  <td class="py-1">
                    <span class="mr-1 inline-flex h-4 w-4 items-center justify-center rounded font-bold" :class="ACTION_COLOR[p.action ?? 'R']" :title="ACTION_LABEL[p.action ?? 'R']">{{ p.action ?? 'R' }}</span>
                    {{ p.description }} <span :class="partAvailable(p) ? 'text-gray-400' : 'text-red-400'">({{ p.code }})</span>
                  </td>
                  <td class="py-1 text-right">{{ p.quantity }}</td>
                  <td class="py-1 text-right">
                    <input
                      v-if="p.inInventory"
                      v-model.number="planPartPrice[p.code]"
                      type="number"
                      step="0.01"
                      min="0"
                      :disabled="planApplied"
                      class="form-input !w-24 !py-0.5 !text-right !text-xs"
                    />
                    <span v-else>—</span>
                  </td>
                  <td class="py-1 text-right font-medium">
                    {{ !p.inInventory ? 'sin ficha' : (p.stock ?? 0) < p.quantity ? `stock ${p.stock}` : p.stock }}
                  </td>
                </tr>
              </tbody>
            </table>
            <p class="text-[11px] text-gray-400">
              <span class="inline-flex h-3.5 w-3.5 items-center justify-center rounded bg-red-100 text-[9px] font-bold text-red-700">R</span>
              Reemplazar / Cambiar. En rojo: sin stock o no cargados en inventario (no se cargan). Puedes destildar los que no uses, y agregar o retirar repuestos en la orden después de cargar.
            </p>
            <div class="flex justify-end">
              <span v-if="planApplied" class="inline-flex items-center gap-1 rounded-full bg-green-100 px-3 py-1 text-xs font-medium text-green-800">
                ✓ Cargado a la orden
              </span>
              <button v-else class="btn-primary" :disabled="planLoading" @click="applyPlan">Cargar a la orden</button>
            </div>
          </div>

          <!-- Avisos tras cargar el plan -->
          <div v-if="planWarnings.length" class="mt-2 rounded border border-orange-200 bg-orange-50 p-2 text-xs text-orange-700">
            <p class="font-semibold">Repuestos no cargados automáticamente (agrégalos manualmente):</p>
            <ul class="ml-4 list-disc">
              <li v-for="(w, i) in planWarnings" :key="i">{{ w }}</li>
            </ul>
          </div>
        </div>

        <!-- Items agrupados: mantenimiento programado vs adicionales -->
        <p v-if="!detail.items?.length" class="py-3 text-center text-sm text-gray-400">Sin trabajos registrados.</p>

        <div v-if="planItems.length" class="mb-3">
          <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-primary-700">Mantenimiento programado</p>
          <table class="w-full text-left">
            <thead class="text-xs uppercase text-gray-500">
              <tr><th class="py-1">Tipo</th><th class="py-1">Descripción</th><th class="py-1 text-right">Cant.</th><th class="py-1 text-right">P.Unit</th><th class="py-1 text-right">Total</th><th /></tr>
            </thead>
            <tbody>
              <tr v-for="i in planItems" :key="i.id" class="border-t border-gray-100">
                <td class="py-1 text-xs">{{ i.itemType === 'LABOR' ? 'MANO DE OBRA' : 'REPUESTO' }}</td>
                <td class="py-1">{{ i.description }}</td>
                <td class="py-1 text-right">
                  <input
                    v-if="auth.can('workshop.orders.edit') && orderEditable"
                    type="number"
                    min="1"
                    class="form-input !w-16 !py-0.5 !text-right !text-xs"
                    :value="i.quantity"
                    @change="doUpdateItem(i, { quantity: Number(($event.target as HTMLInputElement).value) })"
                  />
                  <span v-else>{{ i.quantity }}</span>
                </td>
                <td class="py-1 text-right">
                  <input
                    v-if="auth.can('workshop.orders.edit') && orderEditable"
                    type="number"
                    min="0"
                    step="0.01"
                    class="form-input !w-20 !py-0.5 !text-right !text-xs"
                    :value="i.unitPrice"
                    @change="doUpdateItem(i, { unitPrice: Number(($event.target as HTMLInputElement).value) })"
                  />
                  <span v-else>{{ i.unitPrice }}</span>
                </td>
                <td class="py-1 text-right">{{ i.lineTotal }}</td>
                <td class="py-1 text-right">
                  <button v-if="auth.can('workshop.orders.edit') && orderEditable" class="text-xs text-red-600 hover:underline" @click="doRemoveItem(i.id)">Retirar</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p class="text-right text-xs text-gray-500">Subtotal programado: <strong class="text-gray-700">S/ {{ sumItems(planItems).toFixed(2) }}</strong></p>
        </div>

        <div v-if="extraItems.length" class="mb-3">
          <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-amber-700">Adicionales (repuestos y/o trabajos)</p>
          <table class="w-full text-left">
            <thead class="text-xs uppercase text-gray-500">
              <tr><th class="py-1">Tipo</th><th class="py-1">Descripción</th><th class="py-1 text-right">Cant.</th><th class="py-1 text-right">P.Unit</th><th class="py-1 text-right">Total</th><th /></tr>
            </thead>
            <tbody>
              <tr v-for="i in extraItems" :key="i.id" class="border-t border-gray-100">
                <td class="py-1 text-xs">{{ i.itemType === 'LABOR' ? 'MANO DE OBRA' : 'REPUESTO' }}</td>
                <td class="py-1">{{ i.description }}</td>
                <td class="py-1 text-right">
                  <input
                    v-if="auth.can('workshop.orders.edit') && orderEditable"
                    type="number"
                    min="1"
                    class="form-input !w-16 !py-0.5 !text-right !text-xs"
                    :value="i.quantity"
                    @change="doUpdateItem(i, { quantity: Number(($event.target as HTMLInputElement).value) })"
                  />
                  <span v-else>{{ i.quantity }}</span>
                </td>
                <td class="py-1 text-right">
                  <input
                    v-if="auth.can('workshop.orders.edit') && orderEditable"
                    type="number"
                    min="0"
                    step="0.01"
                    class="form-input !w-20 !py-0.5 !text-right !text-xs"
                    :value="i.unitPrice"
                    @change="doUpdateItem(i, { unitPrice: Number(($event.target as HTMLInputElement).value) })"
                  />
                  <span v-else>{{ i.unitPrice }}</span>
                </td>
                <td class="py-1 text-right">{{ i.lineTotal }}</td>
                <td class="py-1 text-right">
                  <button v-if="auth.can('workshop.orders.edit') && orderEditable" class="text-xs text-red-600 hover:underline" @click="doRemoveItem(i.id)">Retirar</button>
                </td>
              </tr>
            </tbody>
          </table>
          <p class="text-right text-xs text-gray-500">Subtotal adicionales: <strong class="text-gray-700">S/ {{ sumItems(extraItems).toFixed(2) }}</strong></p>
        </div>

        <p class="border-t border-gray-200 pt-2 text-right text-base">Total de la orden: <strong>S/ {{ detail.total }}</strong></p>

        <!-- Agregar item -->
        <div v-if="auth.can('workshop.orders.edit') && orderEditable" class="rounded-lg border border-gray-200 p-3">
          <p class="mb-2 text-xs font-semibold uppercase text-gray-500">Agregar trabajo o repuesto</p>
          <div v-for="(d, i) in draftItems" :key="i" class="mb-2 grid grid-cols-12 items-end gap-2">
            <div class="col-span-2">
              <label v-if="i === 0" class="form-label text-xs">Tipo</label>
              <select v-model="d.itemType" class="form-input" @change="onDraftPartChange(d)">
                <option value="LABOR">Mano de obra</option>
                <option value="PART">Repuesto (inventario)</option>
                <option value="PART_FREE">Repuesto (texto libre)</option>
              </select>
            </div>
            <div class="col-span-5">
              <label v-if="i === 0" class="form-label text-xs">{{ d.itemType === 'PART' ? 'Repuesto (descuenta stock)' : d.itemType === 'PART_FREE' ? 'Repuesto (texto libre, no descuenta stock)' : 'Descripción' }}</label>
              <SearchableSelect
                v-if="d.itemType === 'PART'"
                v-model="d.sparePartId"
                :options="spareParts"
                :option-label="(p) => `${p.internalCode} · ${p.partCode} — ${p.description} (stock ${p.stock})`"
                :option-search="(p) => `${p.categoryName ?? ''} ${p.brandName ?? ''}`"
                placeholder="Escribe código, nombre o categoría (ej. KIT DE ARRASTRE)…"
                @change="onDraftPartChange(d)"
              />
              <input v-else v-model="d.description" class="form-input" :placeholder="d.itemType === 'PART_FREE' ? 'Repuesto no registrado (ej. Filtro de aceite genérico)' : 'Cambio de aceite y filtro'" />
            </div>
            <div class="col-span-2">
              <label v-if="i === 0" class="form-label text-xs">Cant.</label>
              <input v-model.number="d.quantity" type="number" min="1" class="form-input" />
            </div>
            <div class="col-span-2">
              <label v-if="i === 0" class="form-label text-xs">P. Unit.</label>
              <input v-model.number="d.unitPrice" type="number" step="0.01" min="0" class="form-input" />
            </div>
            <div class="col-span-1">
              <button class="btn-secondary !px-2 !text-red-600" title="Quitar fila" @click="removeDraftRow(i)">✕</button>
            </div>
          </div>
          <div class="mt-1 flex items-center justify-between">
            <button class="text-xs font-medium text-primary-600 hover:underline" @click="addDraftRow">+ agregar otra fila</button>
            <button class="btn-primary" @click="submitDrafts">Agregar a la orden</button>
          </div>
        </div>

        <p v-if="detailError" class="text-sm text-red-600">{{ detailError }}</p>

        <div class="flex items-center justify-between gap-2 border-t border-gray-200 pt-3">
          <button
            v-if="auth.can('workshop.orders.edit') && orderEditable && !detail.invoiceSaleId"
            class="text-sm font-medium text-red-600 hover:underline"
            @click="doCancel"
          >
            Anular orden
          </button>
          <span v-else />
          <div class="flex items-center gap-2">
            <span v-if="detail.status === 'ANULADA'" class="rounded-full bg-red-100 px-3 py-1 text-xs font-medium text-red-700">
              Orden anulada
            </span>
            <span v-if="detail.invoiceSaleId" class="rounded-full bg-green-100 px-3 py-1 text-xs text-green-800">
              Facturada (venta #{{ detail.invoiceSaleId }})
            </span>
          </div>
        </div>
      </div>
    </BaseModal>
  </DefaultLayout>
</template>
