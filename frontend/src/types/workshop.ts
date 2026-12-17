// Flujo simplificado en 3 etapas (+ anulada por botón aparte).
export const ORDER_STATUSES = ['RECIBIDA', 'EN_REPARACION', 'ENTREGADA'] as const
// 'ANULADA' es un estado válido pero NO se elige por el selector (se usa el botón de anular).
export type OrderStatus = (typeof ORDER_STATUSES)[number] | 'ANULADA'

/** Etiquetas legibles de cada etapa. */
export const ORDER_STATUS_LABELS: Record<string, string> = {
  RECIBIDA: 'Recibida',
  EN_REPARACION: 'En trabajo',
  ENTREGADA: 'Entregada',
  ANULADA: 'Anulada',
}

export interface ServiceOrderItem {
  id: number
  itemType: 'PART' | 'PART_FREE' | 'LABOR'
  sparePartId: number | null
  /** Código del repuesto (solo ítems PART de inventario); null en externos y mano de obra. */
  partCode: string | null
  description: string
  quantity: number
  unitPrice: string
  lineTotal: string
  /** true = proviene del plan de mantenimiento (principal); false = adicional. */
  fromPlan?: boolean
}

export interface ServiceOrderSummary {
  id: number
  orderNumber: string
  customerId: number
  customerName: string
  customerDocument?: string
  contactPhone?: string | null
  contactEmail?: string | null
  broughtBy?: string | null
  planModel?: string | null
  planKm?: number | null
  nextMaintenanceKm?: number | null
  motoBrand?: string | null
  motoModel?: string | null
  motoColor?: string | null
  motoSerial?: string | null
  motorcycleUnitId: number | null
  motorcycleLabel: string | null
  plate: string | null
  mileage: number | null
  entryDate: string
  entryTime?: string | null
  estimatedDate: string | null
  estimatedHours?: string | null
  deliveredAt: string | null
  mechanicName: string | null
  diagnosis: string | null
  notes: string | null
  status: OrderStatus
  invoiceSaleId: number | null
  isWarranty?: boolean
  total: string
  items?: ServiceOrderItem[]
  /** Avisos al cargar un plan de mantenimiento (repuestos sin stock/no cargados). */
  planWarnings?: string[]
}

export interface ServiceOrderPayload {
  customerId: number
  /** Cliente rápido: nombre libre cuando no se selecciona un cliente registrado. */
  quickCustomerName?: string | null
  /** Orden por garantía: no se cobra ni genera venta. */
  isWarranty?: boolean
  broughtBy: string | null
  motoBrand: string | null
  motoColor: string | null
  motoSerial: string | null
  contactPhone: string | null
  contactEmail: string | null
  motorcycleUnitId: number | null
  motorcycleDescription: string | null
  plate: string | null
  mileage: number | null
  entryDate: string
  entryTime: string | null
  estimatedDate: string | null
  estimatedHours: number | null
  mechanicName: string | null
  diagnosis: string | null
  notes: string | null
}
