<?php

declare(strict_types=1);

namespace App\Module\Workshop\Service;

use App\Module\Customer\Entity\Customer;
use App\Module\Customer\Repository\CustomerRepository;
use App\Module\Inventory\Repository\SparePartRepository;
use App\Module\Inventory\Service\StockService;
use App\Module\Maintenance\Service\MaintenancePlanService;
use App\Module\Motorcycle\Repository\MotorcycleUnitRepository;
use App\Module\Sales\Dto\SalePayload;
use App\Module\Sales\Service\SaleService;
use App\Module\Workshop\Entity\ServiceOrder;
use App\Module\Workshop\Entity\ServiceOrderItem;
use App\Module\Workshop\Repository\ServiceOrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Taller (§14): los repuestos usados descuentan inventario al agregarse
 * (Kardex TALLER) y se devuelven si se retiran de la orden. La facturación
 * genera una venta de servicio (módulo Ventas) por el total de la orden.
 */
final class WorkshopService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ServiceOrderRepository $orderRepository,
        private readonly CustomerRepository $customerRepository,
        private readonly MotorcycleUnitRepository $unitRepository,
        private readonly SparePartRepository $sparePartRepository,
        private readonly StockService $stockService,
        private readonly SaleService $saleService,
        private readonly MaintenancePlanService $maintenancePlans,
        private readonly \App\Shared\Settings\Service\SettingsService $settings,
    ) {
    }

    /**
     * Historia clínica de una moto registrada: todos sus ingresos a taller
     * (sin precios), con el detalle de repuestos usados por ingreso.
     *
     * @return array<string, mixed>
     */
    public function motoHistory(int $unitId): array
    {
        $unit = $this->unitRepository->find($unitId)
            ?? throw new NotFoundHttpException('Unidad de moto no encontrada.');

        /** @var ServiceOrder[] $orders */
        $orders = $this->orderRepository->createQueryBuilder('o')
            ->where('o.motorcycleUnit = :u')->setParameter('u', $unit)
            ->andWhere("o.status <> 'ANULADA'")
            ->orderBy('o.entryDate', 'ASC')->addOrderBy('o.id', 'ASC')
            ->getQuery()->getResult();

        $ingresos = [];
        $lastKm = null;
        $nextKm = null;
        $lastCustomer = null;
        foreach ($orders as $o) {
            $lastCustomer = $o;
            if ($o->getMileage() !== null) {
                $lastKm = $o->getMileage();
            }
            $hasPlan = $o->getPlanModel() !== null;
            $hasExtra = false;
            $parts = [];
            $labor = [];
            foreach ($o->getItems() as $it) {
                if (!$it->isFromPlan()) {
                    $hasExtra = true;
                }
                if ($it->getItemType() === 'PART') {
                    $parts[] = [
                        'code' => $it->getSparePart()?->getPartCode() ?? '',
                        'description' => $it->getDescription(),
                        'quantity' => $it->getQuantity(),
                    ];
                } else {
                    $labor[] = $it->getDescription();
                }
            }
            $tipo = $hasPlan ? ('Programado'.($hasExtra ? ' + adicional' : '')) : 'Preventivo / correctivo';
            $work = trim((string) $o->getDiagnosis());
            if ($work === '') {
                $work = $hasPlan
                    ? sprintf('Mantenimiento programado %s - %s km', $o->getPlanModel(), number_format((int) $o->getPlanKm(), 0, '.', ','))
                    : implode('; ', $labor);
            }
            if ($hasPlan && $o->getPlanModel() !== null && $o->getPlanKm() !== null) {
                $nextKm = $this->maintenancePlans->nextKmAfter($o->getPlanModel(), $o->getPlanKm());
            }
            $ingresos[] = [
                'orderNumber' => $o->getOrderNumber(),
                'date' => $o->getEntryDate()->format('d/m/Y'),
                'km' => $o->getMileage(),
                'tipo' => $tipo,
                'work' => $work,
                'parts' => $parts,
            ];
        }

        return [
            'company' => [
                'tradeName' => $this->settings->get('company.trade_name') ?: 'Yamaha Global Motors',
                'name' => $this->settings->get('company.name') ?: 'Integra Global Motors S.A.C.',
                'ruc' => $this->settings->get('company.ruc') ?: '20615585271',
                'address' => $this->settings->get('company.address') ?? '',
                'logo' => $this->settings->get('company.logo_full_path') ?: '/brand/logo-full.png',
            ],
            'customer' => $lastCustomer !== null ? [
                'name' => $lastCustomer->getCustomer()->getName(),
                'document' => $lastCustomer->getCustomer()->getDocumentNumber(),
                'phone' => $lastCustomer->getContactPhone() ?? ($lastCustomer->getCustomer()->getPhone() ?: $lastCustomer->getCustomer()->getMobile()),
                'email' => $lastCustomer->getContactEmail() ?? $lastCustomer->getCustomer()->getEmail(),
                'address' => $lastCustomer->getCustomer()->getAddress(),
            ] : null,
            'moto' => [
                'brand' => $unit->getModel()->getBrand()->getName(),
                'model' => $unit->getModel()->getModel(),
                'color' => $unit->getColor(),
                'vin' => $unit->getVin(),
                'year' => $unit->getManufactureYear() ?? $unit->getModel()->getModelYear(),
                'plate' => $lastCustomer?->getPlate(),
            ],
            'summary' => [
                'totalIngresos' => count($ingresos),
                'lastKm' => $lastKm,
                'nextMaintenanceKm' => $nextKm,
            ],
            'ingresos' => $ingresos,
        ];
    }

    /**
     * Historia clínica a partir de una ORDEN (para verla desde el detalle de la
     * orden, en recepción o entrega). Si la orden está ligada a una unidad
     * registrada, usa el historial por unidad; si es una moto externa, agrupa las
     * órdenes por placa o por serie para reconstruir su historial igualmente.
     */
    public function motoHistoryForOrder(int $orderId): array
    {
        $order = $this->find($orderId);
        $unit = $order->getMotorcycleUnit();
        if ($unit !== null) {
            return $this->motoHistory((int) $unit->getId());
        }

        // Moto externa: agrupa por placa; si no hay, por serie; si no, solo esta orden.
        $qb = $this->orderRepository->createQueryBuilder('o')
            ->andWhere("o.status <> 'ANULADA'")
            ->orderBy('o.entryDate', 'ASC')->addOrderBy('o.id', 'ASC');
        $plate = trim((string) ($order->getPlate() ?? ''));
        $serial = trim((string) ($order->getMotoSerial() ?? ''));
        if ($plate !== '') {
            $qb->andWhere('LOWER(o.plate) = LOWER(:v)')->setParameter('v', $plate);
        } elseif ($serial !== '') {
            $qb->andWhere('LOWER(o.motoSerial) = LOWER(:v)')->setParameter('v', $serial);
        } else {
            $qb->andWhere('o.id = :id')->setParameter('id', $orderId);
        }
        /** @var ServiceOrder[] $orders */
        $orders = $qb->getQuery()->getResult();

        $ingresos = [];
        $lastKm = null;
        $nextKm = null;
        $lastCustomer = null;
        foreach ($orders as $o) {
            $lastCustomer = $o;
            if ($o->getMileage() !== null) {
                $lastKm = $o->getMileage();
            }
            $hasPlan = $o->getPlanModel() !== null;
            $hasExtra = false;
            $parts = [];
            $labor = [];
            foreach ($o->getItems() as $it) {
                if (!$it->isFromPlan()) {
                    $hasExtra = true;
                }
                if ($it->getItemType() === 'PART') {
                    $parts[] = ['code' => $it->getSparePart()?->getPartCode() ?? '', 'description' => $it->getDescription(), 'quantity' => $it->getQuantity()];
                } else {
                    $labor[] = $it->getDescription();
                }
            }
            $tipo = $hasPlan ? ('Programado'.($hasExtra ? ' + adicional' : '')) : 'Preventivo / correctivo';
            $work = trim((string) $o->getDiagnosis());
            if ($work === '') {
                $work = $hasPlan
                    ? sprintf('Mantenimiento programado %s - %s km', $o->getPlanModel(), number_format((int) $o->getPlanKm(), 0, '.', ','))
                    : implode('; ', $labor);
            }
            if ($hasPlan && $o->getPlanModel() !== null && $o->getPlanKm() !== null) {
                $nextKm = $this->maintenancePlans->nextKmAfter($o->getPlanModel(), $o->getPlanKm());
            }
            $ingresos[] = ['orderNumber' => $o->getOrderNumber(), 'date' => $o->getEntryDate()->format('d/m/Y'), 'km' => $o->getMileage(), 'tipo' => $tipo, 'work' => $work, 'parts' => $parts];
        }

        $c = ($lastCustomer ?? $order)->getCustomer();

        return [
            'company' => [
                'tradeName' => $this->settings->get('company.trade_name') ?: 'Yamaha Global Motors',
                'name' => $this->settings->get('company.name') ?: 'Integra Global Motors S.A.C.',
                'ruc' => $this->settings->get('company.ruc') ?: '20615585271',
                'address' => $this->settings->get('company.address') ?? '',
                'logo' => $this->settings->get('company.logo_full_path') ?: '/brand/logo-full.png',
            ],
            'customer' => [
                'name' => $c->getName(),
                'document' => $c->getDocumentNumber(),
                'phone' => $order->getContactPhone() ?? ($c->getPhone() ?: $c->getMobile()),
                'email' => $order->getContactEmail() ?? $c->getEmail(),
                'address' => $c->getAddress(),
            ],
            'moto' => [
                'brand' => $order->getMotoBrand() ?? '',
                'model' => (string) ($order->getMotorcycleDescription() ?? ''),
                'color' => $order->getMotoColor() ?? '',
                'vin' => $order->getMotoSerial() ?? '',
                'year' => null,
                'plate' => $order->getPlate(),
            ],
            'summary' => [
                'totalIngresos' => count($ingresos),
                'lastKm' => $lastKm,
                'nextMaintenanceKm' => $nextKm,
            ],
            'ingresos' => $ingresos,
        ];
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function list(int $page, int $perPage, string $search, string $status): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $qb = $this->orderRepository->createQueryBuilder('o')
            ->join('o.customer', 'c')->addSelect('c')
            ->orderBy('o.entryDate', 'DESC')->addOrderBy('o.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage);

        if ($search !== '') {
            $qb->andWhere('LOWER(o.orderNumber) LIKE :s OR LOWER(c.name) LIKE :s OR LOWER(o.plate) LIKE :s OR LOWER(o.motorcycleDescription) LIKE :s')
                ->setParameter('s', '%'.mb_strtolower($search).'%');
        }
        if ($status !== '' && in_array($status, ServiceOrder::STATUSES, true)) {
            $qb->andWhere('o.status = :st')->setParameter('st', $status);
        }

        $paginator = new Paginator($qb->getQuery());
        $total = count($paginator);

        return [
            'data' => array_map(fn (ServiceOrder $o) => $this->toArray($o, false), iterator_to_array($paginator, false)),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $total, 'totalPages' => (int) ceil($total / $perPage)],
        ];
    }

    public function get(int $id): array
    {
        return $this->toArray($this->find($id), true);
    }

    /** @param array<string, mixed> $data */
    /**
     * Crea un cliente rápido de taller con SOLO el nombre, sin DNI real. Se le asigna
     * un documento ÚNICO de 8 dígitos que empieza en 9 (rango que no colisiona con DNI
     * reales, que no llegan a 9xxxxxxx). Al ser un DNI de 8 dígitos distinto por cliente,
     * NubeFact lo trata como un cliente propio y NO agrupa las boletas bajo un mismo
     * nombre (a diferencia del "público general" 00000000, que sí se agrupa). Si luego
     * se tiene el DNI real, se edita el cliente y se reemplaza.
     */
    private function createQuickCustomer(string $name): Customer
    {
        do {
            $doc = (string) random_int(90000000, 99999999); // DNI de 8 dígitos, único, prefijo 9
        } while ($this->customerRepository->findOneBy(['documentType' => 'DNI', 'documentNumber' => $doc]) !== null);

        $customer = new Customer('DNI', $doc, mb_substr($name, 0, 200));
        $this->entityManager->persist($customer);
        $this->entityManager->flush();

        return $customer;
    }

    public function create(array $data): array
    {
        $customerId = (int) ($data['customerId'] ?? 0);
        if ($customerId > 0) {
            $customer = $this->customerRepository->find($customerId)
                ?? throw new UnprocessableEntityHttpException('Cliente no encontrado.');
        } else {
            // Cliente rápido: solo nombre, sin DNI (recepción ágil del taller).
            $quickName = trim((string) ($data['quickCustomerName'] ?? ''));
            if ($quickName === '') {
                throw new UnprocessableEntityHttpException('Selecciona un cliente o escribe su nombre.');
            }
            $customer = $this->createQuickCustomer($quickName);
        }

        $unitId = isset($data['motorcycleUnitId']) && $data['motorcycleUnitId'] !== null ? (int) $data['motorcycleUnitId'] : null;
        $description = trim((string) ($data['motorcycleDescription'] ?? ''));

        // Enganche automático: si no se eligió unidad pero la serie/VIN capturada
        // coincide con una moto registrada, se liga sola (así la historia clínica
        // queda disponible aunque la recepción se haya hecho como "externa").
        if ($unitId === null) {
            $serial = trim((string) ($data['motoSerial'] ?? ''));
            if ($serial !== '') {
                $match = $this->unitRepository->findOneBy(['vin' => $serial]);
                if ($match !== null) {
                    $unitId = (int) $match->getId();
                }
            }
        }

        if ($unitId === null && $description === '') {
            throw new UnprocessableEntityHttpException('Indica la unidad vendida por la empresa o la descripción de la motocicleta externa.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($data, $customer, $unitId, $description): array {
            $order = new ServiceOrder($customer, new \DateTimeImmutable((string) ($data['entryDate'] ?? 'today')));
            $order->assignNumber($this->orderRepository->nextSequence());

            if ($unitId !== null) {
                $unit = $this->unitRepository->find($unitId)
                    ?? throw new UnprocessableEntityHttpException('Unidad no encontrada.');
                $order->setMotorcycleUnit($unit);
                // El taller es INDEPENDIENTE del inventario: NO cambia el estado de
                // la moto en stock. La orden lleva su propio flujo (Recibida → En
                // trabajo → Entregada) sin reflejarse en Stock/Ventas de Motos.
            }

            $order->setMotorcycleDescription($description !== '' ? $description : null);
            $order->setPlate(isset($data['plate']) ? (string) $data['plate'] : null);
            $order->setBroughtBy(isset($data['broughtBy']) ? (string) $data['broughtBy'] : null);
            $order->setMileage(isset($data['mileage']) && $data['mileage'] !== null ? (int) $data['mileage'] : null);
            $order->setEntryTime(isset($data['entryTime']) ? (string) $data['entryTime'] : null);
            $order->setEstimatedHours(isset($data['estimatedHours']) && $data['estimatedHours'] !== null && $data['estimatedHours'] !== '' ? (float) $data['estimatedHours'] : null);
            $order->setEstimatedDate(isset($data['estimatedDate']) && $data['estimatedDate'] ? new \DateTimeImmutable((string) $data['estimatedDate']) : null);
            $order->setMechanicName(isset($data['mechanicName']) ? (string) $data['mechanicName'] : null);
            $order->setDiagnosis(isset($data['diagnosis']) ? (string) $data['diagnosis'] : null);
            $order->setNotes(isset($data['notes']) ? (string) $data['notes'] : null);
            $order->setWarranty((bool) ($data['isWarranty'] ?? false));
            $order->setReceptionData(
                isset($data['motoBrand']) ? (string) $data['motoBrand'] : null,
                isset($data['motoColor']) ? (string) $data['motoColor'] : null,
                isset($data['motoSerial']) ? (string) $data['motoSerial'] : null,
                isset($data['contactPhone']) ? (string) $data['contactPhone'] : null,
                isset($data['contactEmail']) ? (string) $data['contactEmail'] : null,
            );

            $this->entityManager->persist($order);
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    /** Agrega repuesto (descuenta stock, Kardex TALLER) o mano de obra. */
    public function addItem(int $orderId, array $data): array
    {
        $order = $this->find($orderId);
        $this->assertEditable($order);

        $itemType = (string) ($data['itemType'] ?? '');
        $quantity = (int) ($data['quantity'] ?? 0);
        $unitPrice = (float) ($data['unitPrice'] ?? 0);

        if (!in_array($itemType, ServiceOrderItem::TYPES, true) || $quantity < 1 || $unitPrice < 0) {
            throw new UnprocessableEntityHttpException('Tipo, cantidad o precio inválidos.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($order, $data, $itemType, $quantity, $unitPrice): array {
            if ($itemType === 'PART') {
                $part = $this->sparePartRepository->find((int) ($data['sparePartId'] ?? 0))
                    ?? throw new UnprocessableEntityHttpException('Repuesto no encontrado.');

                // §14: todo repuesto utilizado descuenta automáticamente el inventario
                $this->stockService->registerMovement(
                    $part,
                    'TALLER',
                    -$quantity,
                    null,
                    sprintf('TALLER %s', $order->getOrderNumber()),
                    null,
                );

                $item = new ServiceOrderItem($order, 'PART', $part->getDescription(), $quantity, $unitPrice);
                $item->setSparePart($part);
            } else {
                // LABOR (mano de obra) o PART_FREE (repuesto por texto libre, fuera de
                // inventario): ambos van por texto manual y NO tocan el stock.
                $description = trim((string) ($data['description'] ?? ''));
                if ($description === '') {
                    throw new UnprocessableEntityHttpException('La descripción es obligatoria.');
                }
                $item = new ServiceOrderItem($order, $itemType, $description, $quantity, $unitPrice);
            }

            $order->addItem($item);
            $this->entityManager->persist($item);
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    /**
     * Carga un plan de mantenimiento (modelo + kilometraje) en la orden:
     * agrega la mano de obra del plan y el kit de repuestos que estén cargados
     * en inventario con stock suficiente. Los que falten (sin ficha o sin stock)
     * se devuelven en "planWarnings" para que el mecánico decida.
     *
     * @param array<string, mixed> $data
     */
    public function applyMaintenancePlan(int $orderId, array $data): array
    {
        $order = $this->find($orderId);
        $this->assertEditable($order);

        $planId = (int) ($data['planId'] ?? 0);
        $km = (int) ($data['km'] ?? 0);
        if ($planId < 1 || $km < 1) {
            throw new UnprocessableEntityHttpException('Selecciona el modelo y el kilometraje del plan.');
        }

        $plan = $this->maintenancePlans->getService($planId, $km);

        // Selección opcional de repuestos a cargar (IDs de repuesto elegidos por
        // el mecánico). Si no se envía, se cargan todos los disponibles del kit.
        $selected = null;
        if (isset($data['sparePartIds']) && is_array($data['sparePartIds'])) {
            $selected = array_map('intval', $data['sparePartIds']);
        }

        // Precios editados por el usuario al cargar el plan (opcionales).
        $laborOverride = isset($data['laborPrice']) && $data['laborPrice'] !== null && $data['laborPrice'] !== ''
            ? round((float) $data['laborPrice'], 2) : null;
        $partPrices = [];
        if (isset($data['partPrices']) && is_array($data['partPrices'])) {
            foreach ($data['partPrices'] as $spId => $price) {
                if ($price !== null && $price !== '') {
                    $partPrices[(int) $spId] = round((float) $price, 2);
                }
            }
        }

        return $this->entityManager->wrapInTransaction(function () use ($order, $plan, $selected, $laborOverride, $partPrices): array {
            $warnings = [];

            // Deja registrado el plan aplicado para que quede visible al revisar la orden.
            $order->setPlan((string) $plan['model'], (int) $plan['km']);

            // 1) Mano de obra (una línea LABOR). El precio editado manda; si no llega,
            //    se usa el del plan (o 0 si es gratuito / el modelo no trae tarifa).
            $laborFree = !empty($plan['labor']['free']); // primeros 3 servicios: gratuitos
            $laborPrice = $laborOverride
                ?? ($laborFree ? 0.0 : round((float) ($plan['labor']['cost'] ?? 0), 2));
            $laborItem = new ServiceOrderItem(
                $order,
                'LABOR',
                sprintf(
                    'Mantenimiento %s - %s km (mano de obra%s)',
                    $plan['model'],
                    number_format((int) $plan['km'], 0, '.', ','),
                    ($laborFree && $laborPrice <= 0.0) ? ', gratuito' : '',
                ),
                1,
                $laborPrice,
            );
            $laborItem->setFromPlan(true);
            $order->addItem($laborItem);
            $this->entityManager->persist($laborItem);

            // 2) Kit de repuestos: solo los que existen en inventario con stock.
            foreach ($plan['parts'] as $p) {
                $qty = max(1, (int) round((float) ($p['quantity'] ?? 1)));
                if (empty($p['inInventory']) || $p['sparePartId'] === null) {
                    $warnings[] = sprintf('%s %s: no está en inventario (agrégalo manualmente).', $p['code'], $p['description']);
                    continue;
                }
                // Si el mecánico eligió una selección, se omiten los no marcados.
                if ($selected !== null && !in_array((int) $p['sparePartId'], $selected, true)) {
                    continue;
                }
                $part = $this->sparePartRepository->find((int) $p['sparePartId']);
                if ($part === null) {
                    $warnings[] = sprintf('%s: repuesto no encontrado.', $p['code']);
                    continue;
                }
                if ($part->getStock() < $qty) {
                    $warnings[] = sprintf('%s %s: sin stock suficiente (disponible %d).', $part->getInternalCode(), $part->getDescription(), $part->getStock());
                    continue;
                }

                $this->stockService->registerMovement(
                    $part,
                    'TALLER',
                    -$qty,
                    null,
                    sprintf('TALLER %s', $order->getOrderNumber()),
                    null,
                );

                // Precio editado del repuesto si el usuario lo cambió; si no, su precio de venta.
                $unitPrice = $partPrices[(int) $p['sparePartId']] ?? (float) ($part->getSalePrice() ?? 0);
                $item = new ServiceOrderItem($order, 'PART', $part->getDescription(), $qty, $unitPrice);
                $item->setSparePart($part);
                $item->setFromPlan(true);
                $order->addItem($item);
                $this->entityManager->persist($item);
            }

            $this->entityManager->flush();

            $result = $this->toArray($order, true);
            $result['planWarnings'] = $warnings;

            return $result;
        });
    }

    /** Retira una línea; si era repuesto, devuelve el stock. */
    public function removeItem(int $orderId, int $itemId): array
    {
        $order = $this->find($orderId);
        $this->assertEditable($order);

        $item = null;
        foreach ($order->getItems() as $candidate) {
            if ($candidate->getId() === $itemId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            throw new NotFoundHttpException('Línea no encontrada en la orden.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($order, $item): array {
            if ($item->getItemType() === 'PART' && $item->getSparePart() !== null) {
                $this->stockService->registerMovement(
                    $item->getSparePart(),
                    'DEVOLUCION',
                    $item->getQuantity(),
                    null,
                    sprintf('TALLER %s (retiro)', $order->getOrderNumber()),
                    null,
                );
            }
            $order->removeItem($item);
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    /** Edita cantidad/precio de una línea ya cargada; ajusta stock si cambia la cantidad de un repuesto. */
    public function updateItem(int $orderId, int $itemId, array $data): array
    {
        $order = $this->find($orderId);
        $this->assertEditable($order);

        $item = null;
        foreach ($order->getItems() as $candidate) {
            if ($candidate->getId() === $itemId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            throw new NotFoundHttpException('Línea no encontrada en la orden.');
        }

        $newQty = isset($data['quantity']) ? max(1, (int) $data['quantity']) : $item->getQuantity();
        $newPrice = isset($data['unitPrice']) ? max(0.0, (float) $data['unitPrice']) : (float) $item->getUnitPrice();

        return $this->entityManager->wrapInTransaction(function () use ($order, $item, $newQty, $newPrice): array {
            // Si es repuesto y cambia la cantidad, ajusta el inventario por la diferencia.
            if ($item->getItemType() === 'PART' && $item->getSparePart() !== null) {
                $delta = $newQty - $item->getQuantity();
                $part = $item->getSparePart();
                if ($delta > 0) {
                    if ($part->getStock() < $delta) {
                        throw new ConflictHttpException(sprintf('Stock insuficiente de %s — %s (disponible %d).', $part->getInternalCode(), $part->getDescription(), $part->getStock()));
                    }
                    $this->stockService->registerMovement($part, 'TALLER', -$delta, null, sprintf('TALLER %s (ajuste)', $order->getOrderNumber()), null);
                } elseif ($delta < 0) {
                    $this->stockService->registerMovement($part, 'DEVOLUCION', -$delta, null, sprintf('TALLER %s (ajuste)', $order->getOrderNumber()), null);
                }
            }
            $item->updateAmounts($newQty, $newPrice);
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    public function changeStatus(int $orderId, string $status): array
    {
        $order = $this->find($orderId);
        if (!in_array($status, ServiceOrder::STATUSES, true) || $status === 'ANULADA') {
            throw new UnprocessableEntityHttpException('Estado inválido. Para anular usa la opción de anular la orden.');
        }
        $this->assertEditable($order);

        if ($status === 'ENTREGADA') {
            $order->markDelivered();
        } else {
            $order->setStatus($status);
        }

        $this->entityManager->flush();

        return $this->toArray($order, true);
    }

    /**
     * Marca o desmarca una orden existente como de GARANTÍA (sin cobro). Útil cuando
     * la orden se recibió como normal y luego se determina que es por garantía. Solo
     * se permite mientras la orden no esté facturada, entregada ni anulada.
     */
    public function setWarranty(int $orderId, bool $isWarranty): array
    {
        $order = $this->find($orderId);
        if ($order->getInvoiceSaleId() !== null) {
            throw new ConflictHttpException('La orden ya fue facturada: no se puede cambiar a garantía.');
        }
        if (in_array($order->getStatus(), ['ENTREGADA', 'ANULADA'], true)) {
            throw new ConflictHttpException('La orden ya está entregada o anulada: no se puede cambiar su tipo.');
        }

        $order->setWarranty($isWarranty);
        $this->entityManager->flush();

        return $this->toArray($order, true);
    }

    /**
     * Entrega una orden por GARANTÍA: la marca como entregada SIN generar venta ni
     * cobro. Los repuestos ya descontaron stock (Kardex TALLER) al cargarse, por lo
     * que el inventario queda correcto; la orden queda como registro del mantenimiento
     * por garantía y aparece en el reporte de garantías.
     */
    public function deliverWarranty(int $orderId): array
    {
        $order = $this->find($orderId);
        if (!$order->isWarranty()) {
            throw new ConflictHttpException('Esta orden no es de garantía. Usa "Facturar y entregar".');
        }
        if ($order->getStatus() === 'ANULADA') {
            throw new ConflictHttpException('La orden está anulada.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($order): array {
            if (!$order->isDelivered()) {
                $order->markDelivered();
            }
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    /**
     * Factura la orden: genera una venta de servicio COMPLETADA (§12/§14).
     *
     * @param string $taxZone 'AMAZONIA' (exonerado de IGV, por defecto — Tingo María)
     *                        o 'LOCAL' (gravado, IGV incluido en el precio).
     */
    public function invoice(int $orderId, string $taxZone = 'AMAZONIA', bool $markDelivered = false): array
    {
        $order = $this->find($orderId);
        if ($order->isWarranty()) {
            throw new ConflictHttpException('Es una orden por garantía: no se factura. Usa "Entregar por garantía".');
        }
        if ($order->getInvoiceSaleId() !== null) {
            throw new ConflictHttpException('La orden ya fue facturada.');
        }
        if ($order->getItems()->isEmpty()) {
            throw new ConflictHttpException('La orden no tiene trabajos ni repuestos que facturar.');
        }

        // El comprobante de taller DETALLA cada ítem (mano de obra y repuestos) en
        // su propia línea, para que se especifique directo en la factura/boleta.
        // Todos van como líneas de SERVICIO: los repuestos ya salieron del inventario
        // vía Kardex TALLER, así que no deben descontar stock otra vez.
        $lines = [];
        foreach ($order->getItems() as $it) {
            $prefix = in_array($it->getItemType(), ['PART', 'PART_FREE'], true) ? 'Repuesto: ' : 'Mano de obra: ';
            // Incluye el código del repuesto en la línea para que el comprobante
            // quede mapeado como una venta de mostrador (código + descripción).
            $code = ($it->getItemType() === 'PART' && $it->getSparePart() !== null)
                ? $it->getSparePart()->getInternalCode().' · '
                : '';
            $lines[] = [
                'itemType' => 'SERVICE',
                'description' => $prefix.$code.$it->getDescription(),
                'quantity' => $it->getQuantity(),
                'unitPrice' => round((float) $it->getUnitPrice(), 2),
                'discount' => 0,
            ];
        }
        if ($lines === []) {
            $lines[] = ['itemType' => 'SERVICE', 'description' => sprintf('Servicio de taller %s', $order->getOrderNumber()), 'quantity' => 1, 'unitPrice' => round($order->getTotal(), 2), 'discount' => 0];
        }

        // Zona tributaria: Amazonía (Tingo María) = exonerado de IGV por defecto;
        // Local = gravado con IGV incluido en el precio.
        $exempt = $taxZone !== 'LOCAL';

        $sale = $this->saleService->create(new SalePayload(
            customerId: $order->getCustomer()->getId(),
            saleDate: (new \DateTimeImmutable('today'))->format('Y-m-d'),
            items: $lines,
            complete: true,
            igvIncluded: !$exempt,
            igvExempt: $exempt,
            notes: sprintf('Generada desde la orden de servicio %s', $order->getOrderNumber()),
        ));

        $order->setInvoiceSaleId((int) $sale['id']);
        // Marca la venta como categoría TALLER (no mostrador).
        $saleEntity = $this->entityManager->find(\App\Module\Sales\Entity\Sale::class, (int) $sale['id']);
        $saleEntity?->setChannel('TALLER');

        // Facturar y entregar en un solo paso: marca la orden entregada.
        // (El taller no toca el estado de inventario de la moto.)
        if ($markDelivered && !$order->isDelivered()) {
            $order->markDelivered();
        }

        $this->entityManager->flush();

        return $this->toArray($order, true);
    }

    /** Anula la orden: devuelve el stock de repuestos y libera la moto. */
    public function cancel(int $orderId, string $reason): array
    {
        $order = $this->find($orderId);
        if ($order->getInvoiceSaleId() !== null) {
            throw new ConflictHttpException('La orden ya fue facturada. Anula primero el comprobante/venta.');
        }
        if ($order->getStatus() === 'ANULADA') {
            throw new ConflictHttpException('La orden ya está anulada.');
        }
        if ($order->isDelivered()) {
            throw new ConflictHttpException('Una orden entregada no puede anularse.');
        }

        return $this->entityManager->wrapInTransaction(function () use ($order, $reason): array {
            // Devuelve al inventario los repuestos que se habían descontado.
            foreach ($order->getItems() as $item) {
                if ($item->getItemType() === 'PART' && $item->getSparePart() !== null) {
                    $this->stockService->registerMovement(
                        $item->getSparePart(),
                        'DEVOLUCION',
                        $item->getQuantity(),
                        null,
                        sprintf('TALLER %s (anulación)', $order->getOrderNumber()),
                        null,
                    );
                }
            }
            // El taller no toca el estado de inventario de la moto.
            $order->setStatus('ANULADA');
            if (trim($reason) !== '') {
                $order->setNotes(trim(($order->getNotes() ?? '')."\n[Anulada: ".trim($reason).']'));
            }
            $this->entityManager->flush();

            return $this->toArray($order, true);
        });
    }

    private function assertEditable(ServiceOrder $order): void
    {
        if ($order->isDelivered()) {
            throw new ConflictHttpException('Una orden entregada no puede modificarse.');
        }
        if ($order->getStatus() === 'ANULADA') {
            throw new ConflictHttpException('Una orden anulada no puede modificarse.');
        }
    }

    private function find(int $id): ServiceOrder
    {
        return $this->orderRepository->find($id)
            ?? throw new NotFoundHttpException('Orden de servicio no encontrada.');
    }

    public function toArray(ServiceOrder $o, bool $withItems): array
    {
        $data = [
            'id' => $o->getId(),
            'orderNumber' => $o->getOrderNumber(),
            'customerId' => $o->getCustomer()->getId(),
            'customerName' => $o->getCustomer()->getName(),
            'customerDocument' => $o->getCustomer()->getDocumentNumber(),
            'broughtBy' => $o->getBroughtBy(),
            // Datos para la Orden de Servicio: lo capturado en recepción manda;
            // si está vacío, se usa el dato de la unidad registrada / cliente.
            'contactPhone' => $o->getContactPhone() ?? ($o->getCustomer()->getPhone() ?: $o->getCustomer()->getMobile()),
            'contactEmail' => $o->getContactEmail() ?? $o->getCustomer()->getEmail(),
            'motoBrand' => $o->getMotoBrand() ?? $o->getMotorcycleUnit()?->getModel()->getBrand()->getName(),
            'motoModel' => $o->getMotorcycleUnit()?->getModel()->getModel(),
            'motoColor' => $o->getMotoColor() ?? $o->getMotorcycleUnit()?->getColor(),
            'motoSerial' => $o->getMotoSerial() ?? $o->getMotorcycleUnit()?->getVin(),
            'planModel' => $o->getPlanModel(),
            'planKm' => $o->getPlanKm(),
            // Próximo mantenimiento sugerido (siguiente km del plan tras el realizado).
            'nextMaintenanceKm' => ($o->getPlanModel() !== null && $o->getPlanKm() !== null)
                ? $this->maintenancePlans->nextKmAfter($o->getPlanModel(), $o->getPlanKm())
                : null,
            'motorcycleUnitId' => $o->getMotorcycleUnit()?->getId(),
            'motorcycleLabel' => $o->getMotorcycleUnit() !== null
                ? sprintf('%s — VIN %s', $o->getMotorcycleUnit()->getModel()->getFullName(), $o->getMotorcycleUnit()->getVin())
                : $o->getMotorcycleDescription(),
            'plate' => $o->getPlate(),
            'mileage' => $o->getMileage(),
            'entryDate' => $o->getEntryDate()->format('Y-m-d'),
            'entryTime' => $o->getEntryTime(),
            'estimatedDate' => $o->getEstimatedDate()?->format('Y-m-d'),
            'estimatedHours' => $o->getEstimatedHours(),
            'deliveredAt' => $o->getDeliveredAt()?->format(\DateTimeInterface::ATOM),
            'mechanicName' => $o->getMechanicName(),
            'diagnosis' => $o->getDiagnosis(),
            'notes' => $o->getNotes(),
            'status' => $o->getStatus(),
            'invoiceSaleId' => $o->getInvoiceSaleId(),
            'isWarranty' => $o->isWarranty(),
            'total' => number_format($o->getTotal(), 2, '.', ''),
        ];

        if ($withItems) {
            $data['items'] = array_map(static fn (ServiceOrderItem $i) => [
                'id' => $i->getId(),
                'itemType' => $i->getItemType(),
                'sparePartId' => $i->getSparePart()?->getId(),
                'partCode' => $i->getSparePart()?->getPartCode(),
                'description' => $i->getDescription(),
                'quantity' => $i->getQuantity(),
                'unitPrice' => $i->getUnitPrice(),
                'lineTotal' => $i->getLineTotal(),
                'fromPlan' => $i->isFromPlan(),
            ], $o->getItems()->toArray());
        }

        return $data;
    }
}
