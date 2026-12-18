<?php

declare(strict_types=1);

namespace App\Module\Reporting\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reportes dinámicos con filtros de fecha (§16).
 * Devuelven columnas + filas tabulares; el frontend exporta a CSV (Excel).
 * XLSX/PDF nativos: pendiente con la infraestructura de exportación.
 */
final class ReportService
{
    public const TYPES = [
        'sales', 'purchases', 'cash', 'kardex', 'workshop', 'garantias',
        'tallerrepuestos', 'tallerrepuestosext', 'tallermanoobra', 'documents',
        'customers', 'suppliers', 'motorcycles', 'inventory', 'stock', 'stockmotos', 'reposicion', 'utilities', 'audit', 'tarjetas',
        'repuestosyamaha', 'repuestosvendidos', 'motosyamaha', 'stockventasmotos',
        'comprasrepuestos', 'comprasmotos',
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly \App\Shared\Settings\Service\SettingsService $settings,
    ) {
    }

    public function generate(string $type, string $from, string $to): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new NotFoundHttpException('Tipo de reporte no disponible.');
        }

        $params = ['from' => $from, 'to' => $to];

        return match ($type) {
            // Solo ventas "comprobadas": COMPLETADA + comprobante ACEPTADO por SUNAT
            // (mismo criterio que el dashboard). Excluye cotizaciones, reservas,
            // anuladas y ventas aún sin comprobante aceptado.
            'sales' => [
                'title' => 'Reporte de Ventas (con comprobante aceptado)',
                'columns' => $this->cols(['Número', 'Fecha', 'Cliente', 'Teléfono', 'Comprobante', 'Productos', 'Vendedor', 'Subtotal', 'IGV', 'Total', 'Pagado', 'Saldo']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT s.sale_number, s.sale_date, c.name,
                            COALESCE(NULLIF(c.phone, ''), c.mobile),
                            (SELECT CONCAT(ed.series, '-', ed.correlative) FROM electronic_documents ed WHERE ed.sale_id = s.id AND ed.status = 'ACEPTADO' ORDER BY ed.id DESC LIMIT 1),
                            {$this->saleProductsSql('s.id')}, s.seller, s.subtotal, s.igv, s.total, s.paid_amount, (s.total - s.paid_amount)
                     FROM sales s JOIN customers c ON c.id = s.customer_id
                     WHERE s.status = 'COMPLETADA'
                       AND EXISTS (SELECT 1 FROM electronic_documents d WHERE d.sale_id = s.id AND d.status = 'ACEPTADO')
                       AND s.sale_date BETWEEN :from AND :to
                     ORDER BY s.sale_date, s.id", $params,
                ),
            ],
            // Reporte de venta de repuestos (por línea). Solo ventas comprobadas
            // (COMPLETADA + comprobante ACEPTADO). Operaciones exoneradas: el precio
            // NO lleva IGV, por eso la columna no lo menciona. Un solo descuento (monto).
            // Venta de repuestos en el FORMATO YAMAHA (Información Retail Requerida).
            // CL/RUC = RUC del dealer; solo ventas comprobadas en el rango de fechas.
            'repuestosyamaha' => [
                'title' => 'Venta de Repuestos (Formato Yamaha)',
                'columns' => $this->cols(['Nro', 'Bloque', 'CL/RUC', 'Local', 'Código', 'Descripción', 'Cantidad Vendida', '% Descto', 'Descuento', 'Precio Venta (con IGV)', 'Monto total', 'Origen', 'Fecha Ope']),
                'rows' => $this->db->fetchAllNumeric(
                    // Une las ventas de repuestos de MOSTRADOR (sale_items) con las de
                    // TALLER (service_order_items de órdenes facturadas). Los repuestos
                    // del taller se guardan en la orden como líneas SERVICIO en la venta,
                    // pero de forma estructurada (con su repuesto) en service_order_items,
                    // de donde se toman aquí para que también aparezcan en el reporte.
                    "SELECT ROW_NUMBER() OVER (ORDER BY t.sale_date, t.sid, t.lid), 'Venta',
                            :ruc, :local,
                            t.part_code, t.descr, t.qty,
                            t.disc_pct, t.disc,
                            t.unit_price, t.line_total,
                            t.origen, t.sale_date
                     FROM (
                        SELECT s.sale_date AS sale_date, s.id AS sid, si.id AS lid,
                               sp.part_code AS part_code, si.description AS descr, si.quantity AS qty,
                               COALESCE(si.discount_percent, 0)::numeric AS disc_pct, COALESCE(si.discount, 0)::numeric AS disc,
                               si.unit_price AS unit_price, si.line_total AS line_total,
                               CASE WHEN EXISTS (SELECT 1 FROM service_orders so WHERE so.invoice_sale_id = s.id) THEN 'Taller' ELSE 'Mostrador' END AS origen
                        FROM sale_items si
                        JOIN sales s ON s.id = si.sale_id
                        JOIN spare_parts sp ON sp.id = si.spare_part_id
                        WHERE si.item_type = 'SPARE_PART' AND s.status = 'COMPLETADA'
                          AND EXISTS (SELECT 1 FROM electronic_documents d WHERE d.sale_id = s.id AND d.status = 'ACEPTADO')
                          AND s.sale_date BETWEEN :from AND :to

                        UNION ALL

                        SELECT s.sale_date AS sale_date, s.id AS sid, soi.id AS lid,
                               sp.part_code AS part_code, soi.description AS descr, soi.quantity AS qty,
                               0::numeric AS disc_pct, 0::numeric AS disc,
                               soi.unit_price AS unit_price, soi.line_total AS line_total,
                               'Taller' AS origen
                        FROM service_order_items soi
                        JOIN service_orders so ON so.id = soi.service_order_id
                        JOIN sales s ON s.id = so.invoice_sale_id
                        JOIN spare_parts sp ON sp.id = soi.spare_part_id
                        WHERE soi.item_type = 'PART' AND s.status = 'COMPLETADA'
                          AND EXISTS (SELECT 1 FROM electronic_documents d WHERE d.sale_id = s.id AND d.status = 'ACEPTADO')
                          AND s.sale_date BETWEEN :from AND :to
                     ) t
                     ORDER BY t.sale_date, t.sid, t.lid",
                    array_merge($params, [
                        'ruc' => $this->settings->get('company.ruc') ?? '',
                        'local' => $this->settings->get('company.trade_name') ?: ($this->settings->get('company.name') ?? 'PRINCIPAL'),
                    ]),
                ),
            ],
            // Resumen interno: cada repuesto con su cantidad TOTAL vendida en el
            // periodo (consolidado, no línea por línea). Incluye mostrador y taller
            // facturado (excluye garantías, que no son venta). Ordenado por más vendido.
            'repuestosvendidos' => [
                'title' => 'Resumen de Repuestos Vendidos (consolidado)',
                'columns' => $this->cols(['Código', 'Descripción', 'Cantidad total vendida', 'Monto total (S/)']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT t.part_code, t.descr, SUM(t.qty) AS total_qty, SUM(t.monto) AS total_monto
                     FROM (
                        SELECT sp.part_code AS part_code, sp.description AS descr, si.quantity AS qty, si.line_total AS monto
                        FROM sale_items si
                        JOIN sales s ON s.id = si.sale_id
                        JOIN spare_parts sp ON sp.id = si.spare_part_id
                        WHERE si.item_type = 'SPARE_PART' AND s.status = 'COMPLETADA'
                          AND s.sale_date BETWEEN :from AND :to

                        UNION ALL

                        SELECT sp.part_code, sp.description, soi.quantity, soi.line_total
                        FROM service_order_items soi
                        JOIN service_orders so ON so.id = soi.service_order_id
                        JOIN sales s ON s.id = so.invoice_sale_id
                        JOIN spare_parts sp ON sp.id = soi.spare_part_id
                        WHERE soi.item_type = 'PART' AND s.status = 'COMPLETADA' AND so.is_warranty = false
                          AND s.sale_date BETWEEN :from AND :to
                     ) t
                     GROUP BY t.part_code, t.descr
                     ORDER BY total_qty DESC, t.descr ASC",
                    $params,
                ),
            ],
            // Ventas internas de motos (base Yamaha retail) + cliente y teléfono.
            'motosyamaha' => [
                'title' => 'Ventas Internas Motos',
                'columns' => $this->cols(['DEALER', 'CLIENTE', 'TELÉFONO', 'VIN', 'FECHA DE VENTA RETAIL', 'N° DE COMPROBANTE DE PAGO', 'TIPO DE PAGO', 'ENTIDAD FINANCIERA', 'TCEA', 'BONO YMDP', 'BONO DEALER', 'CAMPAÑA', 'MODELO', 'COLOR', 'FECHA DE COMPRA', 'MONEDA', 'MONTO DE VENTA', 'OBSERVACIÓN']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT :dealer, c.name, COALESCE(NULLIF(c.phone, ''), c.mobile),
                            u.vin, s.sale_date,
                            (SELECT CONCAT(ed.series, '-', ed.correlative) FROM electronic_documents ed WHERE ed.sale_id = s.id ORDER BY ed.id DESC LIMIT 1),
                            COALESCE(s.retail_payment_type, ''), COALESCE(s.retail_financial_entity, ''),
                            COALESCE(s.retail_tcea::text, ''), COALESCE(s.retail_bonus_ymdp::text, ''),
                            COALESCE(s.retail_bonus_dealer::text, ''), COALESCE(s.retail_campaign, ''),
                            TRIM(CONCAT('MOTOCICLETA ', m.model, ' ', COALESCE(m.version, ''))),
                            u.color, COALESCE(u.purchase_date, u.entry_date),
                            COALESCE(s.currency, 'PEN'), si.line_total, COALESCE(s.notes, '')
                     FROM sale_items si
                     JOIN sales s ON s.id = si.sale_id
                     JOIN customers c ON c.id = s.customer_id
                     JOIN motorcycle_units u ON u.id = si.motorcycle_unit_id
                     JOIN motorcycle_models m ON m.id = u.model_id
                     WHERE si.item_type = 'MOTORCYCLE_UNIT' AND s.status = 'COMPLETADA'
                       AND s.sale_date BETWEEN :from AND :to
                     ORDER BY s.sale_date, s.id",
                    array_merge($params, ['dealer' => $this->settings->get('company.name') ?? '']),
                ),
            ],
            // Reporte único que Yamaha pide: stock y ventas de motos en una sola hoja.
            'stockventasmotos' => [
                'title' => 'Stock y Ventas de Motos (Formato Yamaha)',
                'columns' => $this->cols(['DEALER', 'VIN', 'MODELO', 'COLOR', 'ESTADO', 'CLIENTE', 'FECHA DE COMPRA', 'FECHA DE VENTA RETAIL', 'N° DE COMPROBANTE DE PAGO', 'TIPO DE PAGO', 'ENTIDAD FINANCIERA', 'TCEA', 'BONO YMDP', 'BONO DEALER', 'CAMPAÑA', 'MONEDA', 'MONTO DE VENTA']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT :dealer, u.vin,
                            TRIM(CONCAT('MOTOCICLETA ', m.model, ' ', COALESCE(m.version, ''))),
                            u.color, u.status, COALESCE(v.customer_name, ''),
                            COALESCE(u.purchase_date, u.entry_date),
                            v.sale_date, v.comprobante,
                            COALESCE(v.retail_payment_type, ''), COALESCE(v.retail_financial_entity, ''),
                            COALESCE(v.retail_tcea::text, ''), COALESCE(v.retail_bonus_ymdp::text, ''),
                            COALESCE(v.retail_bonus_dealer::text, ''), COALESCE(v.retail_campaign, ''),
                            COALESCE(v.currency, ''), v.monto
                     FROM motorcycle_units u
                     JOIN motorcycle_models m ON m.id = u.model_id
                     LEFT JOIN LATERAL (
                        SELECT s.sale_date, s.retail_payment_type, s.retail_financial_entity, s.retail_tcea,
                               s.retail_bonus_ymdp, s.retail_bonus_dealer, s.retail_campaign, s.currency,
                               si.line_total AS monto, cu.name AS customer_name,
                               (SELECT CONCAT(ed.series, '-', ed.correlative) FROM electronic_documents ed WHERE ed.sale_id = s.id ORDER BY ed.id DESC LIMIT 1) AS comprobante
                        FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN customers cu ON cu.id = s.customer_id
                        WHERE si.motorcycle_unit_id = u.id AND si.item_type = 'MOTORCYCLE_UNIT' AND s.status = 'COMPLETADA'
                          AND s.sale_date BETWEEN :from AND :to
                        ORDER BY s.sale_date DESC, s.id DESC LIMIT 1
                     ) v ON true
                     -- Solo stock libre (DISPONIBLE) + motos vendidas dentro del rango.
                     -- Se excluyen reservadas, en taller, garantía y vendidas fuera del rango.
                     WHERE u.deleted_at IS NULL AND (u.status = 'DISPONIBLE' OR v.sale_date IS NOT NULL)
                     ORDER BY u.status, m.model, u.internal_code",
                    array_merge($params, ['dealer' => $this->settings->get('company.name') ?? '']),
                ),
            ],
            'purchases' => [
                'title' => 'Reporte de Compras',
                'columns' => $this->cols(['Número', 'Fecha', 'Proveedor', 'Documento', 'Estado', 'Subtotal', 'IGV', 'Total']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT p.purchase_number, p.purchase_date, sp.business_name,
                            CONCAT(p.document_type, ' ', COALESCE(p.series, ''), '-', COALESCE(p.document_number, '')),
                            p.status, p.subtotal, p.igv, p.total
                     FROM purchases p JOIN suppliers sp ON sp.id = p.supplier_id
                     WHERE p.purchase_date BETWEEN :from AND :to
                     ORDER BY p.purchase_date, p.id", $params,
                ),
            ],
            // Detalle de compras de REPUESTOS (una fila por repuesto comprado).
            'comprasrepuestos' => [
                'title' => 'Compras de Repuestos (detalle)',
                'columns' => $this->cols(['N° Compra', 'Fecha', 'Proveedor', 'Cód. Interno', 'Cód. Parte', 'Descripción', 'Cantidad', 'Costo Unit. (S/)', 'Total (S/)', 'Estado']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT p.purchase_number, p.purchase_date, sp.business_name,
                            spart.internal_code, spart.part_code, pi.description, pi.quantity, pi.unit_price, pi.line_total, p.status
                     FROM purchase_items pi
                     JOIN purchases p ON p.id = pi.purchase_id
                     JOIN suppliers sp ON sp.id = p.supplier_id
                     JOIN spare_parts spart ON spart.id = pi.spare_part_id
                     WHERE pi.item_type = 'SPARE_PART'
                       AND p.purchase_date BETWEEN :from AND :to
                     ORDER BY p.purchase_date, p.id", $params,
                ),
            ],
            // Detalle de compras de MOTOS (una fila por unidad comprada).
            'comprasmotos' => [
                'title' => 'Compras de Motos (detalle)',
                'columns' => $this->cols(['N° Compra', 'Fecha', 'Proveedor', 'Cód. Interno', 'Modelo', 'VIN', 'Color', 'Cantidad', 'Costo Unit.', 'Total', 'Moneda', 'Estado']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT p.purchase_number, p.purchase_date, sp.business_name,
                            u.internal_code, TRIM(CONCAT(m.model, ' ', COALESCE(m.version, ''))), u.vin, u.color,
                            pi.quantity, pi.unit_price, pi.line_total, COALESCE(p.currency, 'PEN'), p.status
                     FROM purchase_items pi
                     JOIN purchases p ON p.id = pi.purchase_id
                     JOIN suppliers sp ON sp.id = p.supplier_id
                     JOIN motorcycle_units u ON u.id = pi.motorcycle_unit_id
                     JOIN motorcycle_models m ON m.id = u.model_id
                     WHERE pi.item_type = 'MOTORCYCLE_UNIT'
                       AND p.purchase_date BETWEEN :from AND :to
                     ORDER BY p.purchase_date, p.id", $params,
                ),
            ],
            'cash' => [
                'title' => 'Reporte de Caja',
                'columns' => $this->cols(['Fecha/Hora', 'Sesión', 'Tipo', 'Concepto', 'Referencia', 'Monto', 'Usuario']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT m.created_at, s.session_number, m.movement_type, m.concept, m.reference, m.amount, m.username
                     FROM cash_movements m JOIN cash_sessions s ON s.id = m.session_id
                     WHERE m.created_at::date BETWEEN :from AND :to
                     ORDER BY m.created_at", $params,
                ),
            ],
            'kardex' => [
                'title' => 'Reporte de Kardex',
                'columns' => $this->cols(['Fecha/Hora', 'Repuesto', 'Tipo', 'Cantidad', 'Saldo', 'Referencia', 'Usuario']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT k.created_at, sp.description, k.movement_type, k.quantity, k.balance_after, k.reference, k.username
                     FROM kardex_movements k JOIN spare_parts sp ON sp.id = k.spare_part_id
                     WHERE k.created_at::date BETWEEN :from AND :to
                     ORDER BY k.created_at", $params,
                ),
            ],
            'workshop' => [
                'title' => 'Reporte de Taller',
                'columns' => $this->cols(['Orden', 'Tipo', 'Ingreso', 'Cliente', 'Motocicleta', 'Mecánico', 'Estado', 'Entregada', 'Total']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT o.order_number,
                            CASE WHEN o.is_warranty THEN 'Garantía' ELSE 'Normal' END,
                            o.entry_date, c.name,
                            COALESCE(o.motorcycle_description, NULLIF(TRIM(CONCAT(mb.name, ' ', mm.model, ' ', mm.model_year)), ''), ''),
                            o.mechanic_name, o.status, o.delivered_at,
                            COALESCE((SELECT SUM(i.line_total) FROM service_order_items i WHERE i.service_order_id = o.id), 0)
                     FROM service_orders o JOIN customers c ON c.id = o.customer_id
                     LEFT JOIN motorcycle_units mu ON mu.id = o.motorcycle_unit_id
                     LEFT JOIN motorcycle_models mm ON mm.id = mu.model_id
                     LEFT JOIN catalog_items mb ON mb.id = mm.brand_id
                     WHERE o.entry_date BETWEEN :from AND :to
                     ORDER BY o.entry_date, o.id", $params,
                ),
            ],
            // Órdenes de taller atendidas por GARANTÍA (sin cobro). El valor es
            // referencial (repuestos + mano de obra) para dimensionar el costo de las
            // garantías; NO es una venta.
            'garantias' => [
                'title' => 'Mantenimientos por Garantía (Taller)',
                'columns' => $this->cols(['Orden', 'Ingreso', 'Cliente', 'Motocicleta', 'Placa', 'Mecánico', 'Diagnóstico', 'Estado', 'Entregada', 'Valor referencial (sin cobro)']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT o.order_number, o.entry_date, c.name,
                            COALESCE(o.motorcycle_description, NULLIF(TRIM(CONCAT(mb.name, ' ', mm.model, ' ', mm.model_year)), ''), ''),
                            COALESCE(o.plate, ''), COALESCE(o.mechanic_name, ''), COALESCE(o.diagnosis, ''),
                            o.status, o.delivered_at,
                            COALESCE((SELECT SUM(i.line_total) FROM service_order_items i WHERE i.service_order_id = o.id), 0)
                     FROM service_orders o JOIN customers c ON c.id = o.customer_id
                     LEFT JOIN motorcycle_units mu ON mu.id = o.motorcycle_unit_id
                     LEFT JOIN motorcycle_models mm ON mm.id = mu.model_id
                     LEFT JOIN catalog_items mb ON mb.id = mm.brand_id
                     WHERE o.is_warranty = true AND o.status <> 'ANULADA'
                       AND o.entry_date BETWEEN :from AND :to
                     ORDER BY o.entry_date, o.id", $params,
                ),
            ],
            // Repuestos DE INVENTARIO usados en taller (líneas PART, ligadas a un repuesto).
            'tallerrepuestos' => [
                'title' => 'Taller — Repuestos de Inventario Usados',
                'columns' => $this->cols(['Orden', 'Fecha', 'Entrega', 'Cliente', 'Motocicleta', 'Código', 'Descripción', 'Cantidad', 'P. Unit.', 'Total', 'Estado orden']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT o.order_number, o.entry_date, o.delivered_at, c.name,
                            COALESCE(o.motorcycle_description, NULLIF(TRIM(CONCAT(mb.name, ' ', mm.model, ' ', mm.model_year)), ''), ''),
                            sp.part_code, soi.description, soi.quantity, soi.unit_price, soi.line_total,
                            o.status
                     FROM service_order_items soi
                     JOIN service_orders o ON o.id = soi.service_order_id
                     JOIN customers c ON c.id = o.customer_id
                     JOIN spare_parts sp ON sp.id = soi.spare_part_id
                     LEFT JOIN motorcycle_units mu ON mu.id = o.motorcycle_unit_id
                     LEFT JOIN motorcycle_models mm ON mm.id = mu.model_id
                     LEFT JOIN catalog_items mb ON mb.id = mm.brand_id
                     WHERE soi.item_type = 'PART' AND o.status <> 'ANULADA'
                       AND o.entry_date BETWEEN :from AND :to
                     ORDER BY o.entry_date, o.order_number", $params,
                ),
            ],
            // Repuestos EXTERNOS usados en taller (líneas PART_FREE, texto libre, fuera de inventario).
            'tallerrepuestosext' => [
                'title' => 'Taller — Repuestos Externos Usados',
                'columns' => $this->cols(['Orden', 'Fecha', 'Entrega', 'Cliente', 'Motocicleta', 'Descripción', 'Cantidad', 'P. Unit.', 'Total', 'Estado orden']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT o.order_number, o.entry_date, o.delivered_at, c.name,
                            COALESCE(o.motorcycle_description, NULLIF(TRIM(CONCAT(mb.name, ' ', mm.model, ' ', mm.model_year)), ''), ''),
                            soi.description, soi.quantity, soi.unit_price, soi.line_total, o.status
                     FROM service_order_items soi
                     JOIN service_orders o ON o.id = soi.service_order_id
                     JOIN customers c ON c.id = o.customer_id
                     LEFT JOIN motorcycle_units mu ON mu.id = o.motorcycle_unit_id
                     LEFT JOIN motorcycle_models mm ON mm.id = mu.model_id
                     LEFT JOIN catalog_items mb ON mb.id = mm.brand_id
                     WHERE soi.item_type = 'PART_FREE' AND o.status <> 'ANULADA'
                       AND o.entry_date BETWEEN :from AND :to
                     ORDER BY o.entry_date, o.order_number", $params,
                ),
            ],
            // Mano de obra del taller (líneas LABOR). Horas = estimadas de la orden (opción A).
            'tallermanoobra' => [
                'title' => 'Taller — Mano de Obra',
                'columns' => $this->cols(['Orden', 'Fecha', 'Entrega', 'Cliente', 'Motocicleta', 'Trabajo', 'Horas (est.)', 'Cantidad', 'P. Unit.', 'Total', 'Mecánico', 'Estado orden']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT o.order_number, o.entry_date, o.delivered_at, c.name,
                            COALESCE(o.motorcycle_description, NULLIF(TRIM(CONCAT(mb.name, ' ', mm.model, ' ', mm.model_year)), ''), ''),
                            soi.description, COALESCE(o.estimated_hours::text, ''), soi.quantity, soi.unit_price, soi.line_total,
                            COALESCE(o.mechanic_name, ''), o.status
                     FROM service_order_items soi
                     JOIN service_orders o ON o.id = soi.service_order_id
                     JOIN customers c ON c.id = o.customer_id
                     LEFT JOIN motorcycle_units mu ON mu.id = o.motorcycle_unit_id
                     LEFT JOIN motorcycle_models mm ON mm.id = mu.model_id
                     LEFT JOIN catalog_items mb ON mb.id = mm.brand_id
                     WHERE soi.item_type = 'LABOR' AND o.status <> 'ANULADA'
                       AND o.entry_date BETWEEN :from AND :to
                     ORDER BY o.entry_date, o.order_number", $params,
                ),
            ],
            // Control del trámite de tarjeta de propiedad/placa (S/ 200, se cobra aparte
            // del comprobante). Lista las ventas de moto con su estado (pagado/pendiente).
            'tarjetas' => [
                'title' => 'Tarjetas de Propiedad (trámite por moto)',
                'columns' => $this->cols(['Venta', 'Fecha', 'Cliente', 'Motocicleta', 'Monto (S/)', 'Estado', 'Fecha de pago']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT s.sale_number, s.sale_date, c.name,
                            (SELECT CONCAT(mm.model, ' · VIN ', mu.vin)
                             FROM sale_items si
                             JOIN motorcycle_units mu ON mu.id = si.motorcycle_unit_id
                             JOIN motorcycle_models mm ON mm.id = mu.model_id
                             WHERE si.sale_id = s.id AND si.item_type = 'MOTORCYCLE_UNIT' LIMIT 1),
                            200,
                            CASE WHEN s.tarjeta_paid THEN 'Pagado' ELSE 'Pendiente' END,
                            s.tarjeta_paid_at
                     FROM sales s JOIN customers c ON c.id = s.customer_id
                     WHERE s.status = 'COMPLETADA' AND s.tarjeta_applies = true
                       AND s.sale_date BETWEEN :from AND :to
                     ORDER BY s.tarjeta_paid, s.sale_date, s.id", $params,
                ),
            ],
            'documents' => [
                'title' => 'Reporte de Comprobantes SUNAT',
                'columns' => $this->cols(['Comprobante', 'Tipo', 'Emisión', 'Cliente', 'Documento', 'Productos', 'Total', 'Estado SUNAT']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT CONCAT(d.series, '-', LPAD(d.correlative::text, 8, '0')),
                            CASE d.doc_type WHEN '01' THEN 'FACTURA' WHEN '03' THEN 'BOLETA' ELSE d.doc_type END,
                            d.issue_date, d.customer_name, CONCAT(d.customer_doc_type, ' ', d.customer_doc_number),
                            {$this->saleProductsSql('d.sale_id')},
                            d.total, d.status
                     FROM electronic_documents d
                     WHERE d.issue_date BETWEEN :from AND :to
                     ORDER BY d.issue_date, d.id", $params,
                ),
            ],
            'customers' => [
                'title' => 'Reporte de Clientes',
                'columns' => $this->cols(['Documento', 'Nombre/Razón Social', 'Celular', 'Correo', 'Registrado', 'Compras (S/)', 'Nº Ventas']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT CONCAT(c.document_type, ' ', c.document_number), c.name, COALESCE(NULLIF(c.phone, ''), c.mobile), c.email, c.created_at::date,
                            COALESCE((SELECT SUM(s.total) FROM sales s WHERE s.customer_id = c.id AND s.status = 'COMPLETADA'), 0),
                            (SELECT COUNT(*) FROM sales s WHERE s.customer_id = c.id AND s.status = 'COMPLETADA')
                     FROM customers c WHERE c.deleted_at IS NULL AND c.created_at::date BETWEEN :from AND :to
                     ORDER BY c.name", $params,
                ),
            ],
            'suppliers' => [
                'title' => 'Reporte de Proveedores',
                'columns' => $this->cols(['RUC', 'Razón Social', 'Contacto', 'Teléfono', 'Compras (S/)', 'Nº Compras']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT sp.ruc, sp.business_name, sp.contact_person, sp.phone,
                            COALESCE((SELECT SUM(p.total) FROM purchases p WHERE p.supplier_id = sp.id AND p.status = 'REGISTRADA' AND p.purchase_date BETWEEN :from AND :to), 0),
                            (SELECT COUNT(*) FROM purchases p WHERE p.supplier_id = sp.id AND p.status = 'REGISTRADA' AND p.purchase_date BETWEEN :from AND :to)
                     FROM suppliers sp WHERE sp.deleted_at IS NULL
                     ORDER BY sp.business_name", $params,
                ),
            ],
            'motorcycles' => [
                'title' => 'Reporte de Motocicletas (unidades)',
                'columns' => $this->cols(['Código', 'VIN', 'Modelo', 'Color', 'Ingreso', 'P. Compra', 'P. Venta', 'Estado']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT u.internal_code, u.vin, CONCAT(b.name, ' ', m.model, ' ', m.model_year), u.color,
                            u.entry_date, u.purchase_price, u.sale_price, u.status
                     FROM motorcycle_units u
                     JOIN motorcycle_models m ON m.id = u.model_id
                     JOIN catalog_items b ON b.id = m.brand_id
                     WHERE u.deleted_at IS NULL AND u.entry_date BETWEEN :from AND :to
                     ORDER BY u.entry_date, u.internal_code", $params,
                ),
            ],
            // Inventario valorizado TOTAL (repuestos + motocicletas en stock). Se separan
            // dos lados claramente:
            //  - COSTO (lo que se compró): "Costo Unit.", "Moneda" y "Costo Total" quedan
            //    en la moneda de compra (US$ si la moto se subió en dólares, S/ si en soles).
            //  - VENTA (a cuánto se vende): "Precio Venta (S/)" y "Valor Venta Total (S/)"
            //    van en SOLES, tal cual el precio de venta asignado, SIN conversión.
            // Los repuestos tienen su costo en soles; las motos pueden tener el costo en US$.
            'inventory' => [
                'title' => 'Inventario Valorizado (Repuestos y Motos, a la fecha)',
                'columns' => $this->cols(['Tipo', 'Código', 'Descripción', 'Categoría', 'Stock', 'Costo Unit.', 'Moneda', 'Costo Total', 'Costo Total S/ (TC 3.50)', 'Precio Venta (S/)', 'Valor Venta Total (S/)']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT t.tipo, t.code, t.descr, t.categoria, t.stock, t.costo, t.moneda, t.costo_total, t.costo_soles, t.precio_venta, t.valor_venta_total
                     FROM (
                        SELECT 'Repuesto' AS tipo, sp.internal_code AS code, sp.description AS descr,
                               COALESCE(c.name, '') AS categoria, sp.stock AS stock,
                               COALESCE(sp.purchase_price, 0) AS costo, 'PEN' AS moneda,
                               ROUND(sp.stock * COALESCE(sp.purchase_price, 0), 2) AS costo_total,
                               ROUND(sp.stock * COALESCE(sp.purchase_price, 0), 2) AS costo_soles,
                               COALESCE(sp.sale_price, 0) AS precio_venta,
                               ROUND(sp.stock * COALESCE(sp.sale_price, 0), 2) AS valor_venta_total,
                               1 AS orden, sp.description AS sub
                        FROM spare_parts sp LEFT JOIN catalog_items c ON c.id = sp.category_id
                        WHERE sp.deleted_at IS NULL

                        UNION ALL

                        SELECT 'Motocicleta' AS tipo, u.internal_code AS code,
                               TRIM(CONCAT(m.model, ' ', COALESCE(m.version, ''), ' · ', u.color, ' · VIN ', u.vin)) AS descr,
                               'MOTOCICLETA' AS categoria, 1 AS stock,
                               COALESCE(u.purchase_price, 0) AS costo, u.price_currency AS moneda,
                               ROUND(COALESCE(u.purchase_price, 0) * 1, 2) AS costo_total,
                               ROUND(COALESCE(u.purchase_price, 0) * CASE WHEN u.price_currency = 'USD' THEN 3.50 ELSE 1 END, 2) AS costo_soles,
                               COALESCE(u.sale_price, 0) AS precio_venta,
                               ROUND(COALESCE(u.sale_price, 0) * 1, 2) AS valor_venta_total,
                               2 AS orden, m.model AS sub
                        FROM motorcycle_units u JOIN motorcycle_models m ON m.id = u.model_id
                        WHERE u.deleted_at IS NULL AND u.status NOT IN ('VENDIDA', 'BAJA')
                     ) t
                     ORDER BY t.orden, t.sub",
                ),
            ],
            // Stock de repuestos en el FORMATO YAMAHA (Información Retail Requerida).
            // Foto del stock actual valuado de DOS formas: al costo (precio de compra) y
            // a precio de venta, cada uno con su total (stock × precio).
            'stock' => [
                'title' => 'Stock de Repuestos (Formato Yamaha)',
                'columns' => $this->cols(['Nro', 'Bloque', 'CL/RUC', 'Local', 'Código', 'Descripción', 'Cantidad en Stock', 'Precio de Compra', 'Total Compra (S/)', 'Precio de Venta', 'Total Venta (S/)']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT ROW_NUMBER() OVER (ORDER BY sp.description), 'Stock', :ruc, :local,
                            sp.part_code, sp.description, sp.stock,
                            COALESCE(sp.purchase_price, 0),
                            ROUND(sp.stock * COALESCE(sp.purchase_price, 0), 2),
                            COALESCE(sp.sale_price, 0),
                            ROUND(sp.stock * COALESCE(sp.sale_price, 0), 2)
                     FROM spare_parts sp
                     WHERE sp.deleted_at IS NULL AND sp.is_active = true
                     ORDER BY sp.description",
                    [
                        'ruc' => $this->settings->get('company.ruc') ?? '',
                        'local' => $this->settings->get('company.trade_name') ?: ($this->settings->get('company.name') ?? 'PRINCIPAL'),
                    ],
                ),
            ],
            'stockmotos' => [
                'title' => 'Stock de Motos (unidades disponibles)',
                'columns' => $this->cols(['Código', 'Modelo', 'Color', 'Año', 'VIN']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT u.internal_code, CONCAT(b.name, ' ', m.model, ' ', m.model_year), u.color,
                            COALESCE(u.manufacture_year, m.model_year), u.vin
                     FROM motorcycle_units u
                     JOIN motorcycle_models m ON m.id = u.model_id
                     JOIN catalog_items b ON b.id = m.brand_id
                     WHERE u.deleted_at IS NULL AND u.status = 'DISPONIBLE'
                     ORDER BY b.name, m.model, u.internal_code",
                ),
            ],
            // Lista para pedidos: repuestos por reponer (stock bajo o sin stock).
            'reposicion' => [
                'title' => 'Repuestos por reponer (para pedido)',
                'columns' => $this->cols(['Código', 'Cód. Parte', 'Descripción', 'Marca', 'Categoría', 'Stock', 'Mínimo', 'Máximo', 'Sugerido a pedir', 'Costo Unit.', 'Últ. compra', 'Ubicación']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT sp.internal_code, sp.part_code, sp.description, b.name, c.name,
                            sp.stock, sp.min_stock, sp.max_stock,
                            GREATEST(COALESCE(sp.max_stock, sp.min_stock), sp.min_stock, 3) - sp.stock,
                            sp.purchase_price, sp.last_purchase_at::date, sp.location
                     FROM spare_parts sp
                     LEFT JOIN catalog_items b ON b.id = sp.brand_id
                     LEFT JOIN catalog_items c ON c.id = sp.category_id
                     WHERE sp.deleted_at IS NULL AND sp.is_active = true AND sp.stock <= 3
                     ORDER BY sp.stock ASC, sp.description",
                ),
            ],
            'utilities' => [
                'title' => 'Reporte de Utilidades (aprox. sobre costo actual)',
                'columns' => $this->cols(['Venta', 'Fecha', 'Cliente', 'Productos', 'Subtotal', 'Costo estimado', 'Utilidad', 'Margen %']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT s.sale_number, s.sale_date, c.name, {$this->saleProductsSql('s.id')}, s.subtotal,
                            ROUND(cost.total_cost, 2),
                            ROUND(s.subtotal - cost.total_cost, 2),
                            CASE WHEN s.subtotal > 0 THEN ROUND((s.subtotal - cost.total_cost) / s.subtotal * 100, 1) ELSE 0 END
                     FROM sales s
                     JOIN customers c ON c.id = s.customer_id
                     JOIN LATERAL (
                        SELECT COALESCE(SUM(
                            CASE i.item_type
                                WHEN 'SPARE_PART' THEN COALESCE(sp.purchase_price, 0) * i.quantity
                                WHEN 'MOTORCYCLE_UNIT' THEN COALESCE(mu.purchase_price, 0)
                                ELSE 0
                            END), 0) AS total_cost
                        FROM sale_items i
                        LEFT JOIN spare_parts sp ON sp.id = i.spare_part_id
                        LEFT JOIN motorcycle_units mu ON mu.id = i.motorcycle_unit_id
                        WHERE i.sale_id = s.id
                     ) cost ON true
                     WHERE s.status = 'COMPLETADA' AND s.sale_date BETWEEN :from AND :to
                     ORDER BY s.sale_date, s.id", $params,
                ),
            ],
            'audit' => [
                'title' => 'Reporte de Auditoría',
                'columns' => $this->cols(['Fecha/Hora', 'Usuario', 'IP', 'Módulo', 'Acción', 'Entidad', 'Registro']),
                'rows' => $this->db->fetchAllNumeric(
                    "SELECT a.created_at, a.username, a.ip_address, a.module, a.action,
                            REVERSE(SPLIT_PART(REVERSE(a.entity_class), '\\', 1)), a.entity_id
                     FROM audit_logs a
                     WHERE a.created_at::date BETWEEN :from AND :to
                     ORDER BY a.created_at DESC LIMIT 2000", $params,
                ),
            ],
        };
    }

    /**
     * Exporta Stock y Ventas de Motos usando la PLANTILLA oficial Yamaha
     * (formato_stock_ventas.xlsx).
     *
     * NO usa PhpSpreadsheet: el round-trip rompe la Tabla de Excel (Tabla1) y sus
     * filtros y Excel muestra "se recuperó/reparó" perdiendo formatos. En su lugar
     * se edita el .xlsx como ZIP y solo se tocan 2 piezas:
     *   - xl/worksheets/sheet1.xml : se conservan las filas 1 (título) y 3
     *     (encabezados) y se reemplazan las filas de datos por las nuestras
     *     (VISIBLES, con fechas reales y estilos de la plantilla).
     *   - xl/tables/table1.xml     : se limpia el filtro de fecha que traía la
     *     plantilla (que dejaba casi todo oculto) y se ajusta el rango a los datos.
     * El resto del archivo (estilos, temas, validaciones/desplegables, impresión)
     * queda intacto byte a byte, así que no hay corrupción.
     */
    public function stockVentasXlsx(string $from = '1900-01-01', string $to = '2999-12-31'): string
    {
        $dealer = $this->settings->get('company.name') ?: 'INTEGRA GLOBAL MOTORS S.A.C.';

        // El stock se lista completo; las ventas se filtran por el rango (una unidad
        // vendida fuera del rango aparece como stock, sin datos de venta).
        $rows = $this->db->fetchAllNumeric(
            "SELECT u.vin, v.sale_date, v.comprobante,
                    COALESCE(v.retail_payment_type, ''), COALESCE(v.retail_financial_entity, ''),
                    v.retail_tcea, v.retail_bonus_ymdp, v.retail_bonus_dealer, COALESCE(v.retail_campaign, ''),
                    TRIM(CONCAT(m.model, ' ', COALESCE(m.version, ''))), u.color, COALESCE(u.purchase_date, u.entry_date)
             FROM motorcycle_units u
             JOIN motorcycle_models m ON m.id = u.model_id
             LEFT JOIN LATERAL (
                SELECT s.sale_date, s.retail_payment_type, s.retail_financial_entity, s.retail_tcea,
                       s.retail_bonus_ymdp, s.retail_bonus_dealer, s.retail_campaign,
                       (SELECT CONCAT(ed.series, '-', ed.correlative) FROM electronic_documents ed WHERE ed.sale_id = s.id ORDER BY ed.id DESC LIMIT 1) AS comprobante
                FROM sale_items si JOIN sales s ON s.id = si.sale_id
                WHERE si.motorcycle_unit_id = u.id AND si.item_type = 'MOTORCYCLE_UNIT' AND s.status = 'COMPLETADA'
                  AND s.sale_date BETWEEN :from AND :to
                ORDER BY s.sale_date DESC, s.id DESC LIMIT 1
             ) v ON true
             -- Solo stock libre (DISPONIBLE) + motos vendidas dentro del rango.
             WHERE u.deleted_at IS NULL AND (u.status = 'DISPONIBLE' OR v.sale_date IS NOT NULL)
             ORDER BY u.status, m.model, u.internal_code",
            ['from' => $from, 'to' => $to],
        );

        // Estilos (s=) reutilizados de la propia plantilla, por columna C..O.
        // C=9(dealer) D=10(centro) E=5(fecha) F..H=10 I=17(0.00) J..N=10 O=5(fecha).
        $st = [
            'C' => 9, 'D' => 10, 'E' => 5, 'F' => 10, 'G' => 10, 'H' => 10,
            'I' => 17, 'J' => 10, 'K' => 10, 'L' => 10, 'M' => 10, 'N' => 10, 'O' => 5,
        ];
        $dateCols = ['E' => true, 'O' => true];
        $numCols = ['I' => true, 'J' => true, 'K' => true];
        // Columna del arreglo $row (0..11) para cada letra D..O. C es el dealer.
        $src = ['D' => 0, 'E' => 1, 'F' => 2, 'G' => 3, 'H' => 4, 'I' => 5, 'J' => 6, 'K' => 7, 'L' => 8, 'M' => 9, 'N' => 10, 'O' => 11];

        $esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $epoch = new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC'));
        $serial = static function ($v) use ($epoch): ?int {
            if ($v === null || $v === '') {
                return null;
            }
            try {
                $d = new \DateTimeImmutable(substr((string) $v, 0, 10), new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                return null;
            }

            return (int) $epoch->diff($d)->format('%a');
        };

        // Construye una celda XML respetando tipo (texto en línea / número / fecha-serial).
        $cell = function (string $col, int $r, $val) use ($st, $dateCols, $numCols, $esc, $serial): string {
            $ref = $col.$r;
            $s = $st[$col];
            if ($val === null || $val === '') {
                return sprintf('<c r="%s" s="%d"/>', $ref, $s);
            }
            if (isset($dateCols[$col])) {
                $ser = $serial($val);

                return $ser === null
                    ? sprintf('<c r="%s" s="%d"/>', $ref, $s)
                    : sprintf('<c r="%s" s="%d"><v>%d</v></c>', $ref, $s, $ser);
            }
            if (isset($numCols[$col])) {
                return sprintf('<c r="%s" s="%d"><v>%s</v></c>', $ref, $s, (float) $val);
            }

            return sprintf('<c r="%s" s="%d" t="inlineStr"><is><t xml:space="preserve">%s</t></is></c>', $ref, $s, $esc($val));
        };

        // Filas de datos (visibles, empezando en la 4).
        $rowsXml = '';
        $r = 4;
        foreach ($rows as $row) {
            $cells = $cell('C', $r, $dealer);
            foreach ($src as $col => $idx) {
                $cells .= $cell($col, $r, $row[$idx] ?? null);
            }
            $rowsXml .= sprintf('<row r="%d" spans="3:15" x14ac:dyDescent="0.35">%s</row>', $r, $cells);
            ++$r;
        }
        $last = max(4, $r - 1);

        // --- Copia de trabajo del template y edición vía ZIP ---
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ymh');
        copy(__DIR__.'/../Resources/formato_stock_ventas.xlsx', $tmp);

        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new \RuntimeException('No se pudo abrir la plantilla Yamaha.');
        }

        // sheet1.xml: título C1, reemplazo de filas de datos y dimensión.
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet = (string) preg_replace(
            '/<c r="C1"[^>]*>.*?<\/c>/s',
            sprintf('<c r="C1" s="6" t="inlineStr"><is><t xml:space="preserve">%s</t></is></c>', $esc($dealer)),
            $sheet,
            1,
        );
        // Conserva todo hasta el cierre de la fila 3 (encabezados) y reemplaza el resto de la sheetData.
        $sheet = (string) preg_replace(
            '/(<row r="3".*?<\/row>).*?(<\/sheetData>)/s',
            '$1'.strtr($rowsXml, ['\\' => '\\\\', '$' => '\\$']).'$2',
            $sheet,
            1,
        );
        $sheet = (string) preg_replace('/<dimension ref="[^"]*"\/>/', sprintf('<dimension ref="A1:O%d"/>', $last), $sheet, 1);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);

        // table1.xml: ajusta rango y elimina el filtro de fecha preaplicado.
        $table = (string) $zip->getFromName('xl/tables/table1.xml');
        $table = str_replace('ref="C3:O503"', sprintf('ref="C3:O%d"', $last), $table);
        $table = (string) preg_replace(
            '/<autoFilter ref="C3:O'.$last.'"[^>]*>.*?<\/autoFilter>/s',
            sprintf('<autoFilter ref="C3:O%d"/>', $last),
            $table,
            1,
        );
        $zip->addFromString('xl/tables/table1.xml', $table);

        $zip->close();
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bin;
    }

    /** Venta de Repuestos en el formato Yamaha, como .xlsx limpio (una hoja). */
    public function repuestosYamahaXlsx(string $from, string $to): string
    {
        $rep = $this->generate('repuestosyamaha', $from, $to);

        return $this->tabularXlsx('VENTA DE REPUESTOS', $rep['columns'], $rep['rows'], [12], [6, 7, 8, 9, 10]);
    }

    /** Stock de Repuestos en el formato Yamaha, como .xlsx limpio (foto actual). */
    public function stockRepuestosXlsx(): string
    {
        $rep = $this->generate('stock', '1900-01-01', '2999-12-31');

        return $this->tabularXlsx('STOCK DE REPUESTOS', $rep['columns'], $rep['rows'], [], [6, 7, 8, 9, 10]);
    }

    /**
     * Export .xlsx REAL (OpenXML) de cualquier reporte genérico. Reemplaza el viejo
     * export del frontend que mandaba un HTML con extensión .xls (Excel pedía
     * confirmación y en móviles/otros equipos no se abría).
     *
     * Las columnas de fecha y de número se detectan por el nombre del encabezado,
     * para que los códigos (DNI, RUC, part_code, Nº de orden) se queden como texto
     * y Excel no los convierta a notación científica ni les quite ceros.
     */
    public function reportXlsx(string $type, string $from, string $to): string
    {
        $rep = $this->generate($type, $from, $to);
        $columns = $rep['columns'];

        $dateCols = [];
        $numCols = [];
        foreach ($columns as $i => $col) {
            $l = function_exists('mb_strtolower') ? mb_strtolower((string) $col['label']) : strtolower((string) $col['label']);
            if (preg_match('/fecha|emisi|ingreso|entrega|vencim/u', $l) === 1) {
                $dateCols[] = $i;
            } elseif (preg_match('/total|precio|p\. ?unit|unit|cantidad|monto|importe|subtotal|igv|valor|stock|saldo|costo|descuento|horas/u', $l) === 1) {
                $numCols[] = $i;
            }
        }

        $title = (string) ($rep['title'] ?? 'Reporte');

        return $this->tabularXlsx($title, $columns, $rep['rows'], $dateCols, $numCols);
    }

    /**
     * Construye un .xlsx limpio de una hoja con encabezado resaltado y formatos de
     * número/fecha por columna (índices 0-based). Se usa para los formatos Yamaha
     * de repuestos; las columnas de texto (RUC, códigos) se escriben como texto
     * para que Excel no las convierta a notación científica.
     *
     * @param list<array{label: string}> $columns
     * @param list<array<int, mixed>>    $rows
     * @param list<int>                  $dateCols
     * @param list<int>                  $numCols
     */
    private function tabularXlsx(string $sheetTitle, array $columns, array $rows, array $dateCols = [], array $numCols = []): string
    {
        $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $ws = $ss->getActiveSheet();
        $ws->setTitle(substr($sheetTitle, 0, 31));

        $headers = array_map(static fn (array $c): string => $c['label'], $columns);
        $ws->fromArray($headers, null, 'A1');

        $dateSet = array_fill_keys($dateCols, true);
        $numSet = array_fill_keys($numCols, true);
        $colLetter = static fn (int $i): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i);

        $r = 2;
        foreach ($rows as $row) {
            $c = 0;
            foreach ($row as $val) {
                $ref = $colLetter($c + 1).$r;
                if (isset($dateSet[$c]) && is_string($val) && preg_match('/^\d{4}-\d{2}-\d{2}/', $val) === 1) {
                    $ws->setCellValue($ref, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTime(substr($val, 0, 10))));
                    $ws->getStyle($ref)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                } elseif (isset($numSet[$c]) && is_numeric($val)) {
                    $ws->setCellValue($ref, (float) $val);
                    $ws->getStyle($ref)->getNumberFormat()->setFormatCode('#,##0.00');
                } else {
                    $ws->setCellValueExplicit($ref, (string) ($val ?? ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
                ++$c;
            }
            ++$r;
        }

        $n = max(1, count($headers));
        $lastCol = $colLetter($n);
        $ws->getStyle('A1:'.$lastCol.'1')->getFont()->setBold(true);
        $ws->getStyle('A1:'.$lastCol.'1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('E8EEF5');
        for ($i = 1; $i <= $n; ++$i) {
            $ws->getColumnDimension($colLetter($i))->setAutoSize(true);
        }
        $ws->freezePane('A2');

        $tmp = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss))->save($tmp);
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);
        $ss->disconnectWorksheets();

        return $bin;
    }

    /** @param list<string> $labels */
    private function cols(array $labels): array
    {
        return array_map(static fn (string $label) => ['label' => $label], $labels);
    }

    /**
     * Subconsulta que lista los productos/motos vendidos en una venta, concatenados.
     * Ej.: "2x ESPEJO COMPLETO | 1x Yamaha XTZ150 (VIN MH3...)". Para motos toma la
     * primera línea de la descripción (el modelo) y agrega el VIN.
     *
     * @param string $saleIdExpr expresión SQL con el id de la venta (ej. 's.id', 'd.sale_id')
     */
    private function saleProductsSql(string $saleIdExpr): string
    {
        return "COALESCE((SELECT STRING_AGG(
                    CASE WHEN i.item_type = 'MOTORCYCLE_UNIT'
                         THEN CONCAT(i.quantity, 'x ', SPLIT_PART(i.description, CHR(10), 1), ' (VIN ', COALESCE(mu.vin, ''), ')')
                         ELSE CONCAT(i.quantity, 'x ', SPLIT_PART(i.description, CHR(10), 1)) END, ' | ' ORDER BY i.id)
                 FROM sale_items i
                 LEFT JOIN motorcycle_units mu ON mu.id = i.motorcycle_unit_id
                 WHERE i.sale_id = {$saleIdExpr}), '')";
    }
}
