<?php

declare(strict_types=1);

namespace App\Module\Purchasing\Service;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Lee una factura electrónica (UBL 2.1 / SUNAT) de un proveedor de motos y
 * devuelve una estructura normalizada: cabecera, proveedor y líneas clasificadas
 * en motocicletas (con VIN, motor, chasis, modelo, color, año) o repuestos.
 *
 * Soporta DOS formatos de proveedor para los datos de la moto:
 *  1) Yamaha: cada dato va como AdditionalItemProperty (Nombre/Valor) en la línea.
 *  2) Otros proveedores (p. ej. ATH-MOTO): todo va dentro del TEXTO de la
 *     descripción, con el patrón "MARCA: ... MODELO: ... COLOR: ... VIN: ...
 *     MOTOR: ...". Se usa como respaldo solo cuando faltan los campos del punto 1.
 *
 * El costo unitario neto se toma del valor de venta de la línea
 * (LineExtensionAmount / cantidad), que ya descuenta las rebajas del proveedor.
 */
final class YamahaInvoiceParser
{
    private const NS = [
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
    ];

    /** @return array<string, mixed> */
    public function parse(string $xml): array
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml);
        libxml_use_internal_errors($prev);
        if ($ok === false || $doc->documentElement === null) {
            throw new UnprocessableEntityHttpException('El archivo no es un XML válido.');
        }
        if ($doc->documentElement->localName !== 'Invoice') {
            throw new UnprocessableEntityHttpException('El XML no es una factura electrónica (UBL Invoice).');
        }

        $xp = new \DOMXPath($doc);
        foreach (self::NS as $prefix => $uri) {
            $xp->registerNamespace($prefix, $uri);
        }

        $id = $this->str($xp, '/*/cbc:ID');
        [$series, $number] = array_pad(explode('-', $id, 2), 2, '');

        $supplierBase = '/*/cac:AccountingSupplierParty/cac:Party';
        $customerBase = '/*/cac:AccountingCustomerParty/cac:Party';

        $data = [
            'document' => [
                'fullNumber' => $id,
                'series' => $series,
                'number' => $number,
                'issueDate' => $this->str($xp, '/*/cbc:IssueDate'),
                'typeCode' => $this->str($xp, '/*/cbc:InvoiceTypeCode'),
                'currency' => $this->str($xp, '/*/cbc:DocumentCurrencyCode') ?: 'PEN',
            ],
            'supplier' => [
                'ruc' => $this->str($xp, $supplierBase.'/cac:PartyIdentification/cbc:ID'),
                'name' => $this->str($xp, $supplierBase.'/cac:PartyLegalEntity/cbc:RegistrationName'),
            ],
            'customer' => [
                'ruc' => $this->str($xp, $customerBase.'/cac:PartyIdentification/cbc:ID'),
                'name' => $this->str($xp, $customerBase.'/cac:PartyLegalEntity/cbc:RegistrationName'),
            ],
            // Totales OFICIALES del documento: se leen tal cual del XML (sin recalcular).
            'totals' => [
                'subtotal' => $this->str($xp, '/*/cac:LegalMonetaryTotal/cbc:LineExtensionAmount'), // base sin IGV
                'igv' => $this->str($xp, '/*/cac:TaxTotal/cbc:TaxAmount'),                            // IGV total
                'total' => $this->str($xp, '/*/cac:LegalMonetaryTotal/cbc:PayableAmount'),            // total con IGV
            ],
            'lines' => [],
        ];

        foreach ($xp->query('/*/cac:InvoiceLine') as $line) {
            $data['lines'][] = $this->parseLine($xp, $line);
        }

        if ($data['lines'] === []) {
            throw new UnprocessableEntityHttpException('La factura no tiene líneas de detalle.');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function parseLine(\DOMXPath $xp, \DOMNode $line): array
    {
        $qty = (float) ($this->str($xp, 'cbc:InvoicedQuantity', $line) ?: '1');
        $qty = $qty > 0 ? $qty : 1.0;
        $lineExt = (float) ($this->str($xp, 'cbc:LineExtensionAmount', $line) ?: '0');
        $priceGross = (float) ($this->str($xp, 'cac:Price/cbc:PriceAmount', $line) ?: '0');

        // Propiedades adicionales (aquí Yamaha coloca VIN, motor, modelo, color…).
        $props = [];
        foreach ($xp->query('cac:Item/cac:AdditionalItemProperty', $line) as $p) {
            $name = $this->str($xp, 'cbc:Name', $p);
            $value = $this->str($xp, 'cbc:Value', $p);
            if ($name !== '') {
                $props[mb_strtolower($name)] = $value;
            }
        }

        $description = $this->str($xp, 'cac:Item/cbc:Description', $line);

        // Respaldo: si el proveedor NO mandó los datos como AdditionalItemProperty
        // (p. ej. ATH-MOTO), se extraen del texto de la descripción. Solo se confía
        // en ellos cuando hay un VIN válido, para no confundir un repuesto cuya
        // descripción mencione "MOTOR:" con una motocicleta. Nunca sobrescribe lo
        // que ya vino en los campos estructurados (Yamaha sigue igual).
        $descProps = $this->propsFromDescription($description);
        if (($descProps['vin'] ?? '') !== '') {
            foreach ($descProps as $k => $v) {
                if (!isset($props[$k]) || trim((string) $props[$k]) === '') {
                    $props[$k] = $v;
                }
            }
        }

        $vin = $this->prop($props, ['vin']);
        $isMoto = $vin !== '' || $this->prop($props, ['motor']) !== '';

        // Valor neto (base sin IGV, con descuento) → informativo.
        $netUnit = $qty > 0 ? round($lineExt / $qty, 2) : $lineExt;
        // PRECIO VTA. UNITARIO tal cual la factura: AlternativeConditionPrice (catálogo 16,
        // código 01) YA es el precio POR UNIDAD con IGV. Se usa sin modificar (NO se divide
        // entre la cantidad ni se le recalcula el IGV) → es el COSTO al que se compra.
        $pricingRef = (float) ($this->str($xp, 'cac:PricingReference/cac:AlternativeConditionPrice/cbc:PriceAmount', $line) ?: '0');
        $facturaUnit = $pricingRef > 0 ? round($pricingRef, 2) : $netUnit;

        $out = [
            'kind' => $isMoto ? 'MOTORCYCLE' : 'SPARE_PART',
            'code' => $this->str($xp, 'cac:Item/cac:SellersItemIdentification/cbc:ID', $line),
            'description' => $description,
            'quantity' => $qty,
            'unitPriceGross' => $priceGross,
            'netUnit' => $netUnit,           // neto (sin IGV) para la compra
            'facturaUnit' => $facturaUnit,   // PRECIO VTA. UNITARIO (con IGV) = costo mostrado
            'lineExtension' => $lineExt,
        ];

        if ($isMoto) {
            $out['moto'] = [
                'brand' => $this->prop($props, ['marca']) ?: 'YAMAHA',
                'model' => $this->prop($props, ['modelo']),
                'color' => $this->prop($props, ['color']),
                'engine' => $this->prop($props, ['motor']),
                'vin' => $vin,
                'chassis' => $this->prop($props, ['serie/chasis', 'serie', 'chasis']) ?: $vin,
                'year' => $this->prop($props, ['año modelo', 'anio modelo', 'ano modelo', 'año', 'anio', 'ano']),
                // DUA tomado del texto de la descripción (proveedores tipo ATH-MOTO).
                // Es respaldo: si la factura trae el PDF de Yamaha, ese DUA tiene prioridad.
                'dua' => $this->prop($props, ['dua']),
            ];
        }

        return $out;
    }

    /**
     * Extrae los datos de la moto desde el texto libre de la descripción cuando el
     * proveedor no los manda como campos estructurados. Reconoce el patrón
     * "ETIQUETA: valor", donde el valor abarca hasta la siguiente etiqueta conocida
     * (así el valor puede tener espacios y paréntesis, p. ej. "DUAL 250 (EFI and ABS)").
     *
     * Las claves devueltas coinciden con las que usa prop() (marca, modelo, color,
     * vin, motor, serie/chasis, año modelo…), de modo que el resto del flujo no cambia.
     *
     * @return array<string, string>
     */
    private function propsFromDescription(string $desc): array
    {
        $desc = trim($desc);
        if ($desc === '') {
            return [];
        }

        // Etiquetas reconocidas. Las variantes más largas van primero para que la
        // alternancia no corte de más (SERIE/CHASIS antes que SERIE; AÑO MODELO antes que AÑO).
        $labels = 'MARCA|MODELO|COLOR|VIN|MOTOR|SERIE\/CHASIS|CHASIS|SERIE|DUA|A[ÑN]O\s+MODELO|A[ÑN]O';

        $parts = preg_split(
            '/\b('.$labels.')\s*:\s*/iu',
            $desc,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY,
        );
        if ($parts === false) {
            return [];
        }

        $out = [];
        $count = count($parts);
        for ($i = 0; $i < $count - 1; ++$i) {
            $label = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $parts[$i])));
            if (!in_array($label, ['marca', 'modelo', 'color', 'vin', 'motor', 'serie/chasis', 'chasis', 'serie', 'dua', 'año modelo', 'ano modelo', 'año', 'ano'], true)) {
                continue;
            }
            if (isset($out[$label])) {
                continue;
            }
            // Limpia espacios y separadores "|" (el formato Yamaha separa los campos
            // con " | ", que si no se quita deja valores como "2027 |" que no parsean).
            $value = trim((string) $parts[$i + 1], " \t\r\n|");
            if ($label === 'vin') {
                // El VIN no lleva espacios internos; se normaliza en mayúsculas.
                $value = strtoupper((string) preg_replace('/\s+/', '', $value));
                // Debe parecer un VIN real para considerarlo válido.
                if (preg_match('/^[A-Z0-9]{11,17}$/', $value) !== 1) {
                    continue;
                }
            }
            if ($value !== '') {
                $out[$label] = $value;
            }
        }

        // El VIN puede venir etiquetado como "Serie" o "Serie/Chasis" (formato Yamaha).
        // Si no hubo un "VIN:" explícito pero la serie/chasis parece un VIN, se usa como VIN
        // (así la descripción se reconoce como moto y se jalan año, color, etc.).
        if (($out['vin'] ?? '') === '') {
            foreach (['serie/chasis', 'serie', 'chasis'] as $k) {
                $cand = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $out[$k] ?? ''));
                if (preg_match('/^[A-Z0-9]{11,17}$/', $cand) === 1) {
                    $out['vin'] = $cand;
                    break;
                }
            }
        }

        return $out;
    }

    /** @param array<string,string> $props */
    private function prop(array $props, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($props[$k]) && trim($props[$k]) !== '') {
                return trim($props[$k]);
            }
        }

        return '';
    }

    private function str(\DOMXPath $xp, string $path, ?\DOMNode $ctx = null): string
    {
        $node = $ctx !== null ? $xp->query($path, $ctx)->item(0) : $xp->query($path)->item(0);

        return $node !== null ? trim((string) $node->textContent) : '';
    }
}
