<?php

declare(strict_types=1);

namespace App\Module\Purchasing\Service;

use App\Module\Catalog\Service\CatalogService;
use App\Module\Inventory\Dto\SparePartPayload;
use App\Module\Inventory\Repository\SparePartRepository;
use App\Module\Inventory\Service\SparePartService;
use App\Module\Motorcycle\Dto\UnitPayload;
use App\Module\Motorcycle\Entity\MotorcycleModel;
use App\Module\Motorcycle\Repository\MotorcycleModelRepository;
use App\Module\Motorcycle\Repository\MotorcycleUnitRepository;
use App\Module\Motorcycle\Service\UnitService;
use App\Module\Purchasing\Dto\PurchasePayload;
use App\Module\Supplier\Entity\Supplier;
use App\Module\Supplier\Repository\SupplierRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Importación de facturas electrónicas de Yamaha (UBL 2.1):
 *  - preview(): lee el XML y devuelve una vista previa editable (NO escribe).
 *  - confirm(): crea repuestos/unidades faltantes y registra la Compra.
 */
final class InvoiceImportService
{
    public function __construct(
        private readonly YamahaInvoiceParser $parser,
        private readonly ExchangeRateClient $exchangeRate,
        private readonly PdfDuaExtractor $duaExtractor,
        private readonly EntityManagerInterface $entityManager,
        private readonly SupplierRepository $supplierRepository,
        private readonly SparePartRepository $sparePartRepository,
        private readonly SparePartService $sparePartService,
        private readonly MotorcycleUnitRepository $unitRepository,
        private readonly MotorcycleModelRepository $modelRepository,
        private readonly UnitService $unitService,
        private readonly CatalogService $catalogService,
        private readonly PurchaseService $purchaseService,
    ) {
    }

    /** @return array<string, mixed> */
    public function preview(string $xml, ?string $pdf = null): array
    {
        $data = $this->parser->parse($xml);
        $doc = $data['document'];
        $currency = $doc['currency'];

        // DUA por VIN desde el PDF (si se adjuntó); el XML no lo incluye.
        $duaByVin = ($pdf !== null && $pdf !== '') ? $this->duaExtractor->extractByVin($pdf) : [];

        // Tipo de cambio solo referencial (para mostrar el margen aproximado en el modal);
        // NO se usa para convertir: el costo y el precio se guardan tal cual.
        $rate = $currency === 'USD' ? $this->exchangeRate->saleRate($doc['issueDate']) : 1.0;

        $supplier = $this->supplierRepository->findOneByRuc($data['supplier']['ruc']);

        $spareParts = [];
        $motorcycles = [];
        foreach ($data['lines'] as $line) {
            // COSTO = PRECIO VTA. UNITARIO tal cual la factura (con IGV), en su moneda, SIN convertir.
            $cost = round((float) $line['facturaUnit'], 2);
            if ($line['kind'] === 'MOTORCYCLE') {
                $m = $line['moto'];
                $existing = $m['vin'] !== '' ? $this->unitRepository->findOneBy(['vin' => $m['vin']]) : null;
                $dua = $duaByVin[strtoupper($m['vin'])] ?? null;
                // Respaldo del DUA desde el texto del XML cuando el PDF no lo trae
                // (proveedores que no usan el formato Yamaha). Se limpian los espacios.
                $descDua = trim((string) ($m['dua'] ?? ''));
                $duaNumber = $dua['dua'] ?? ($descDua !== '' ? (string) preg_replace('/\s+/', '', $descDua) : null);
                $duaItem = $dua['item'] ?? null;
                $motorcycles[] = [
                    'code' => $line['code'],
                    'description' => $line['description'],
                    'brand' => $m['brand'],
                    'model' => $m['model'],
                    'color' => $m['color'],
                    'engine' => $m['engine'],
                    'vin' => $m['vin'],
                    'chassis' => $m['chassis'],
                    'year' => $m['year'],
                    'netUnit' => (float) $line['netUnit'],
                    'costPen' => $cost,
                    'salePrice' => null,
                    'duaNumber' => $duaNumber,
                    'duaItem' => $duaItem,
                    'alreadyExists' => $existing !== null,
                ];
            } else {
                $part = $line['code'] !== '' ? $this->sparePartRepository->findOneByPartCode($line['code']) : null;
                $spareParts[] = [
                    'code' => $line['code'],
                    'description' => $line['description'],
                    'quantity' => (int) round((float) $line['quantity']),
                    'netUnit' => (float) $line['netUnit'],
                    'costPen' => $cost,
                    'salePrice' => null,
                    'existingId' => $part?->getId(),
                    'existingStock' => $part?->getStock(),
                ];
            }
        }

        return [
            'document' => $doc,
            'supplier' => [
                'ruc' => $data['supplier']['ruc'],
                'name' => $data['supplier']['name'],
                'existingId' => $supplier?->getId(),
            ],
            'exchangeRate' => $rate,          // null si no se pudo obtener (USD)
            'exchangeRateAuto' => $rate !== null,
            'totals' => $data['totals'] ?? ['subtotal' => '', 'igv' => '', 'total' => ''],
            'spareParts' => $spareParts,
            'motorcycles' => $motorcycles,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public function confirm(array $payload): array
    {
        // Transaccional: si algo falla, no quedan repuestos/unidades a medias.
        return $this->entityManager->wrapInTransaction(fn (): array => $this->doConfirm($payload));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function doConfirm(array $payload): array
    {
        $sup = $payload['supplier'] ?? [];
        $doc = $payload['document'] ?? [];
        $ruc = (string) ($sup['ruc'] ?? '');
        if ($ruc === '') {
            throw new UnprocessableEntityHttpException('Falta el RUC del proveedor.');
        }

        $supplier = $this->supplierRepository->findOneByRuc($ruc);
        if ($supplier === null) {
            $supplier = new Supplier($ruc, (string) ($sup['name'] ?? 'PROVEEDOR'));
            $this->entityManager->persist($supplier);
            $this->entityManager->flush();
        }

        $items = [];

        foreach (($payload['spareParts'] ?? []) as $sp) {
            $code = trim((string) ($sp['code'] ?? ''));
            $qty = max(1, (int) ($sp['quantity'] ?? 1));
            $cost = round((float) ($sp['costPen'] ?? 0), 2);          // costo tal cual factura (con IGV)
            $net = round((float) ($sp['netUnit'] ?? $cost), 2);       // neto (sin IGV) para la compra
            if ($code === '') {
                continue;
            }
            $sale = isset($sp['salePrice']) && $sp['salePrice'] !== null && $sp['salePrice'] !== ''
                ? round((float) $sp['salePrice'], 2) : null;
            $part = $this->sparePartRepository->findOneByPartCode($code);
            if ($part === null) {
                $created = $this->sparePartService->create(new SparePartPayload(
                    partCode: substr($code, 0, 40),
                    description: (string) ($sp['description'] ?? $code),
                    purchasePrice: $cost,
                    salePrice: $sale,
                ));
                $partId = (int) $created['id'];
            } else {
                $partId = (int) $part->getId();
            }
            $items[] = ['itemType' => 'SPARE_PART', 'sparePartId' => $partId, 'quantity' => $qty, 'unitPrice' => $cost, 'discount' => 0];
        }

        // Sin conversión ni tipo de cambio: el costo se guarda tal cual la factura y el
        // precio de venta tal cual se escribe, en la moneda elegida en el panel (S/ o US$).
        foreach (($payload['motorcycles'] ?? []) as $mt) {
            $vin = trim((string) ($mt['vin'] ?? ''));
            $cost = round((float) ($mt['costPen'] ?? 0), 2);        // costo tal cual factura (US$ en motos)
            $net = round((float) ($mt['netUnit'] ?? $cost), 2);     // neto para la compra
            if ($vin === '') {
                throw new UnprocessableEntityHttpException('Una motocicleta no tiene VIN; corrígelo antes de confirmar.');
            }
            $model = $this->resolveModel((string) ($mt['brand'] ?? 'YAMAHA'), (string) ($mt['model'] ?? ''), (string) ($mt['year'] ?? ''));

            // La unidad guarda su costo tal cual la factura y su precio de venta tal cual
            // se escribió, SIN convertir. La moneda de la unidad es la elegida en el panel.
            $saleCur = strtoupper((string) ($mt['saleCurrency'] ?? 'PEN')) === 'USD' ? 'USD' : 'PEN';
            $sale = isset($mt['salePrice']) && $mt['salePrice'] !== null && $mt['salePrice'] !== ''
                ? round((float) $mt['salePrice'], 2) : null;
            $created = $this->unitService->create(new UnitPayload(
                vin: $vin,
                modelId: (int) $model->getId(),
                color: (string) ($mt['color'] ?? '') ?: 'N/D',
                engineNumber: $this->nullify((string) ($mt['engine'] ?? '')),
                chassisNumber: $this->nullify((string) ($mt['chassis'] ?? '')),
                manufactureYear: ctype_digit((string) ($mt['year'] ?? '')) ? (int) $mt['year'] : null,
                purchaseDate: $this->nullify((string) ($doc['issueDate'] ?? '')),
                supplierId: (int) $supplier->getId(),
                purchasePrice: $cost,
                salePrice: $sale,
                priceCurrency: $saleCur,
                duaNumber: $this->nullify((string) ($mt['duaNumber'] ?? '')),
                duaItem: $this->nullify((string) ($mt['duaItem'] ?? '')),
            ));
            $items[] = ['itemType' => 'MOTORCYCLE_UNIT', 'motorcycleUnitId' => (int) $created['id'], 'quantity' => 1, 'unitPrice' => $cost, 'discount' => 0];
        }

        if ($items === []) {
            throw new UnprocessableEntityHttpException('No hay líneas para importar.');
        }

        $totals = (array) ($payload['totals'] ?? []);
        $ov = static fn (string $k): ?float => isset($totals[$k]) && $totals[$k] !== '' ? (float) $totals[$k] : null;

        return $this->purchaseService->create(new PurchasePayload(
            supplierId: (int) $supplier->getId(),
            currency: (string) ($doc['currency'] ?? 'PEN'),
            purchaseDate: (string) ($doc['issueDate'] ?? date('Y-m-d')),
            documentType: 'FACTURA',
            items: $items,
            subtotalOverride: $ov('subtotal'),
            igvOverride: $ov('igv'),
            totalOverride: $ov('total'),
            series: $this->nullify((string) ($doc['series'] ?? '')),
            documentNumber: $this->nullify((string) ($doc['number'] ?? '')),
            notes: 'Importado del XML '.((string) ($doc['fullNumber'] ?? '')),
        ));
    }

    private function resolveModel(string $brand, string $model, string $year): MotorcycleModel
    {
        // Normaliza espacios para no crear modelos "duplicados" por espaciado.
        $model = trim((string) preg_replace('/\s+/', ' ', $model));
        $model = $model !== '' ? $model : 'MODELO';
        $yearInt = ctype_digit($year) ? (int) $year : (int) date('Y');

        // Marca normalizada a Tipo Título (ej. "yamaha"/"YAMAHA" → "Yamaha").
        $brandName = trim($brand) !== '' ? trim($brand) : 'YAMAHA';
        $brandName = mb_convert_case(mb_strtolower($brandName), MB_CASE_TITLE);
        $brandItem = $this->catalogService->findOrCreateByName('brands', $brandName);

        // Reutiliza un modelo existente por MARCA + NOMBRE + AÑO. El año es parte de la
        // identidad del modelo: un mismo modelo de distinto año es un registro distinto.
        // (Antes se buscaba solo por nombre, así que una moto 2027 tomaba el año de un
        // modelo 2026 ya existente.)
        $existing = $this->modelRepository->createQueryBuilder('m')
            ->where('m.brand = :brand')
            ->andWhere('LOWER(m.model) = LOWER(:name)')
            ->andWhere('m.modelYear = :year')
            ->setParameter('brand', $brandItem)
            ->setParameter('name', $model)
            ->setParameter('year', $yearInt)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if ($existing !== null) {
            return $existing;
        }
        $m = new MotorcycleModel($brandItem, $model, $yearInt);
        $this->entityManager->persist($m);
        $this->entityManager->flush();

        return $m;
    }

    private function nullify(string $s): ?string
    {
        $s = trim($s);

        return $s === '' ? null : $s;
    }
}
