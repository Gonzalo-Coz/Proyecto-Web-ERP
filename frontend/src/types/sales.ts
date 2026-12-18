export const SALE_STATUSES = ['COTIZACION', 'RESERVA', 'COMPLETADA', 'ANULADA'] as const
export type SaleStatus = (typeof SALE_STATUSES)[number]

export interface SaleLine {
  itemType: 'SPARE_PART' | 'MOTORCYCLE_UNIT' | 'SERVICE'
  sparePartId: number | null
  motorcycleUnitId: number | null
  description: string | null
  quantity: number
  unitPrice: number
  /** Descuento por línea en porcentaje (admite decimales). */
  discountPercent: number
  /** UI: tipo de descuento elegido — porcentaje o monto fijo. */
  discountMode?: 'PERCENT' | 'AMOUNT'
  /** UI: monto fijo de descuento cuando discountMode === 'AMOUNT' (en la moneda de la línea). */
  discountAmount?: number
  /** UI: si el precio unitario está en US$ (se convierte a soles con el T.C.). */
  _usd?: boolean
}

export interface SaleItemDetail extends SaleLine {
  id: number
  lineTotal: string
  /** Código interno del repuesto o de la unidad de moto. */
  code?: string
  /** Código del producto (código Yamaha / del proveedor) del repuesto. */
  partCode?: string
}

export interface SalePaymentItem {
  id: number
  amount: string
  paymentMethodName: string
  reference: string | null
  username: string
  createdAt: string
}

export interface SaleSummary {
  id: number
  saleNumber: string
  saleDate: string
  customerId: number
  customerName: string
  customerDocument: string
  seller: string
  status: SaleStatus
  subtotal: string
  igv: string
  total: string
  globalDiscount: string
  totalDiscount: string
  discountAuthorizedBy: string | null
  discountAuthorizedAt: string | null
  paidAmount: string
  balance: string
  paymentStatus: 'PENDIENTE' | 'PARCIAL' | 'PAGADO'
  reservationExpiresAt: string | null
  completedAt: string | null
  /** Trámite de tarjeta de propiedad/placa (S/ 200, aparte del comprobante). */
  tarjetaApplies?: boolean
  tarjetaPaid?: boolean
  tarjetaPaidAt?: string | null
  tarjetaFee?: number
  notes: string | null
  igvIncluded?: boolean
  igvExempt?: boolean
  currency?: 'PEN' | 'USD'
  channel?: 'MOSTRADOR' | 'TALLER'
  retail?: RetailData
  items?: SaleItemDetail[]
  payments?: SalePaymentItem[]
}

export interface RetailData {
  paymentType?: string | null
  financialEntity?: string | null
  tcea?: number | string | null
  bonusYmdp?: number | string | null
  bonusDealer?: number | string | null
  campaign?: string | null
}

export interface SalePayload {
  customerId: number
  saleDate: string
  items: SaleLine[]
  complete: boolean
  notes: string | null
  igvIncluded?: boolean
  igvExempt?: boolean
  currency?: 'PEN' | 'USD'
  retail?: RetailData
}
