<?php

namespace App\Services;

use App\Bill;
use App\Company;
use App\Credit;
use App\Customer;
use App\Driver;
use DateTime;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use horstoeko\zugferd\ZugferdProfiles;
use InvalidArgumentException;

/**
 * Erzeugt E-Rechnungen nach EN 16931:
 *  - XRechnung (reines XML, für Behörden)
 *  - ZUGFeRD (PDF/A-3 mit eingebettetem XML, für Geschäftskunden)
 *
 * Voraussetzung: composer require horstoeko/zugferd
 * Methodensignaturen bitte gegen die installierte Version prüfen.
 */
class EInvoiceService
{
    /** Reines XML (XRechnung) schreiben. */
    public function saveXRechnung(Bill $bill, Company $company, Customer $customer, array $totals, array $tax, string $xmlPath): void
    {
        $doc = $this->buildDocument($bill, $company, $customer, $totals, $tax, ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $doc->writeFile($xmlPath);
    }

    /** XML (Profil EN16931) in ein PDF/A-3 einbetten (ZUGFeRD). */
    public function saveZugferdPdf(Bill $bill, Company $company, Customer $customer, array $totals, array $tax, string $sourcePdf, string $targetPdf): void
    {
        $doc = $this->buildDocument($bill, $company, $customer, $totals, $tax, ZugferdProfiles::PROFILE_EN16931);

        $pdfBuilder = ZugferdDocumentPdfBuilder::fromPdfFile($doc, $sourcePdf);
        $pdfBuilder->generateDocument();
        $pdfBuilder->saveDocument($targetPdf);
    }

    protected function buildDocument(Bill $bill, Company $company, Customer $customer, array $totals, array $tax, string $profile): ZugferdDocumentBuilder
    {
        $date = new DateTime($bill->date);

        // --- Pflichtangaben prüfen, damit Fehler verständlich sind ---------------
        $this->need($company->nameCompany, 'Company.nameCompany');
        $this->need($company->street, 'Company.street');
        $this->need($company->phone, 'Company.phone (XRechnung: Pflicht-Kontakt des Verkäufers)');
        $this->need($company->email, 'Company.email (XRechnung: Pflicht-Kontakt des Verkäufers)');
        $this->need($company->iban, 'Company.iban');
        $this->need($customer->name, 'Customer.name');
        $this->need($customer->street, 'Customer.street');
        $this->need($customer->email, 'Customer.email (elektronische Adresse des Käufers)');

        [$sellerZip, $sellerCity]               = $this->splitCity($company->city, 'Company.city');
        [$buyerZip, $buyerCity, $buyerPrefix]   = $this->splitCity($customer->city, 'Customer.city');
        $buyerCountry = $this->countryCode($customer->country, $buyerPrefix, $buyerZip);

        $doc = ZugferdDocumentBuilder::CreateNew($profile);

        // --- Kopf ---------------------------------------------------------------
        $doc->setDocumentInformation('RE-' . $bill->number, '380', $date, 'EUR');

        // Leitweg-ID bei Behörden, sonst irgendeine Referenz (BT-10 ist in der XRechnung Pflicht)
        $doc->setDocumentBuyerReference($customer->leitweg_id ?: 'RE-' . $bill->number);

        // Leistungszeitpunkt: letzte Abholung der enthaltenen Touren
        $lastPickup = $bill->missions->max('startDatum');
        if ($lastPickup) {
            $doc->setDocumentSupplyChainEvent(new DateTime($lastPickup));
        }

        // --- Verkäufer ----------------------------------------------------------
        $doc->setDocumentSeller($company->nameCompany);
        $doc->setDocumentSellerAddress($company->street, '', '', $sellerZip, $sellerCity, 'DE');
        if ($company->turnoverTax) {
            $doc->addDocumentSellerTaxRegistration('VA', $company->turnoverTax); // USt-ID
        }
        if ($company->taxNumber) {
            $doc->addDocumentSellerTaxRegistration('FC', $company->taxNumber);   // Steuernummer
        }
        $doc->setDocumentSellerContact($company->nameOwner, null, $company->phone, null, $company->email);
        $doc->setDocumentSellerCommunication('EM', $company->email);

        // --- Käufer -------------------------------------------------------------
        $doc->setDocumentBuyer($customer->name);
        $doc->setDocumentBuyerAddress($customer->street, '', '', $buyerZip, $buyerCity, $buyerCountry);
        $doc->setDocumentBuyerCommunication('EM', $customer->email);
        if ($customer->steuernr) {
            // beginnt mit Ländercode => USt-ID, sonst Steuernummer
            $scheme = preg_match('/^[A-Z]{2}/i', $customer->steuernr) ? 'VA' : 'FC';
            $doc->addDocumentBuyerTaxRegistration($scheme, $customer->steuernr);
        }

        // --- Positionen (eine pro Tour) -----------------------------------------
        $pos = 0;
        foreach ($totals['lines'] as $line) {
            $m = $line['mission'];
            $pos++;

            $description = 'Abholung: ' . $m->startOrt . ' / Auslieferung: ' . $m->zielOrt
                . ' (Abholdatum ' . date('d.m.Y', strtotime($m->startDatum)) . ')';
            if (!empty($m->kundeBemerkung)) {
                $description .= ' – ' . $m->kundeBemerkung;
            }

            $doc->addNewPosition((string) $pos)
                ->setDocumentPositionProductDetails('Tour-Nr. ' . $m->id, $description)
                ->setDocumentPositionNetPrice($line['net'])
                ->setDocumentPositionQuantity(1.0, 'C62') // C62 = Einheit/Stück
                ->addDocumentPositionTax($tax['category'], 'VAT', $tax['rate'])
                ->setDocumentPositionLineSummation($line['net']);
        }

        // --- Steuer & Summen ----------------------------------------------------
        $doc->addDocumentTax(
            $tax['category'], 'VAT',
            $totals['net'], $totals['tax'], $tax['rate'],
            $tax['reason'], $tax['code']
        );
        $doc->setDocumentSummation(
            $totals['gross'],   // Brutto
            $totals['gross'],   // zu zahlen
            $totals['net'],     // Summe Positionen
            0.0, 0.0,           // Zuschläge, Nachlässe
            $totals['net'],     // Steuerbasis
            $totals['tax'],     // Steuerbetrag
            null,
            0.0                 // bereits gezahlt
        );

        // --- Zahlung ------------------------------------------------------------
        // 58 = SEPA-Überweisung
        $doc->addDocumentPaymentMean('58', null, null, null, null, null, preg_replace('/\s+/', '', strtoupper($company->iban)), $company->nameOwner, null, preg_replace('/\s+/', '', strtoupper((string) $company->bic)) ?: null);

        $days = (int) $customer->duration;
        $due  = (clone $date)->modify('+' . $days . ' days');
        $doc->addDocumentPaymentTerm('Zahlbar innerhalb von ' . $days . ' Tagen ohne Abzug', $due);

        return $doc;
    }

    // ------------------------------------------------------------------------
    // Gutschriften (Selbstfakturierung, Typ 389): Verkäufer = Unternehmer/Fahrer,
    // Käufer = eigene Firma. Die Gutschrift gilt umsatzsteuerlich als Rechnung des Fahrers.
    // ------------------------------------------------------------------------

    public function saveCreditXRechnung(Credit $credit, Company $company, Driver $driver, array $totals, array $tax, string $xmlPath): void
    {
        $doc = $this->buildCreditDocument($credit, $company, $driver, $totals, $tax, ZugferdProfiles::PROFILE_XRECHNUNG_3);
        $doc->writeFile($xmlPath);
    }

    public function saveCreditZugferdPdf(Credit $credit, Company $company, Driver $driver, array $totals, array $tax, string $sourcePdf, string $targetPdf): void
    {
        $doc = $this->buildCreditDocument($credit, $company, $driver, $totals, $tax, ZugferdProfiles::PROFILE_EN16931);

        $pdfBuilder = ZugferdDocumentPdfBuilder::fromPdfFile($doc, $sourcePdf);
        $pdfBuilder->generateDocument();
        $pdfBuilder->saveDocument($targetPdf);
    }

    protected function buildCreditDocument(Credit $credit, Company $company, Driver $driver, array $totals, array $tax, string $profile): ZugferdDocumentBuilder
    {
        $date   = new DateTime($credit->date);
        $number = 'GS-' . $credit->number;

        // --- Pflichtangaben prüfen ----------------------------------------------
        $this->need($driver->contractor, 'Fahrer.Unternehmer (Name des Leistenden)');
        $this->need($driver->street, 'Fahrer.Strasse');
        $this->need($driver->phone, 'Fahrer.Telefon (XRechnung: Pflicht-Kontakt des Verkäufers)');
        $this->need($driver->email, 'Fahrer.Emailadresse (XRechnung: Pflicht-Kontakt des Verkäufers)');
        $this->need($driver->steuernr, 'Fahrer.Steuer-Nummer / USt-ID');
        $this->need($driver->iban, 'Fahrer.IBAN (Konto für die Überweisung)');
        $this->need($company->nameCompany, 'Company.nameCompany');
        $this->need($company->street, 'Company.street');
        $this->need($company->email, 'Company.email');

        $driverTaxId = $this->cleanTaxId($driver->steuernr);
        $driverVatId = $this->isVatId($driverTaxId);
        if ($tax['category'] === 'AE') {
            // Reverse Charge: USt-IDs beider Seiten sind Pflicht (BR-AE-02)
            if (!$driverVatId) {
                throw new InvalidArgumentException('E-Rechnung: Reverse Charge braucht die USt-ID des Fahrers (Steuer-Nummer / USt-ID), nicht die Steuernummer');
            }
            $this->need($company->turnoverTax, 'Company.turnoverTax (USt-ID, Pflicht bei Reverse Charge)');
        }

        [$sellerZip, $sellerCity, $sellerPrefix] = $this->splitCity($driver->city, 'Fahrer.Stadt');
        [$buyerZip, $buyerCity]                  = $this->splitCity($company->city, 'Company.city');
        $sellerCountry = $this->countryCode($driver->land, $sellerPrefix, $sellerZip);

        $doc = ZugferdDocumentBuilder::CreateNew($profile);

        // --- Kopf: 389 = Gutschrift (Selbstfakturierung) -------------------------
        $doc->setDocumentInformation($number, '389', $date, 'EUR');
        $doc->setDocumentBuyerReference($number);
        $doc->addDocumentNote('Gutschrift im Gutschriftsverfahren (§ 14 Abs. 2 Satz 2 UStG), ausgestellt von ' . $company->nameCompany . '.');

        $lastDelivery = collect($totals['lines'])->max(fn ($l) => $l['mission']->zielDatum);
        if ($lastDelivery) {
            $doc->setDocumentSupplyChainEvent(new DateTime($lastDelivery));
        }

        // --- Verkäufer = Unternehmer/Fahrer -------------------------------------
        // BT-29: Lieferantennummer beim Aussteller (Pflicht, wenn der Fahrer keine USt-ID hat, BR-CO-26)
        $doc->setDocumentSeller($driver->contractor, 'FAHRER-' . $driver->id);
        $doc->setDocumentSellerAddress($driver->street, '', '', $sellerZip, $sellerCity, $sellerCountry);
        $doc->addDocumentSellerTaxRegistration($driverVatId ? 'VA' : 'FC', $driverTaxId);
        $doc->setDocumentSellerContact($driver->name, null, $driver->phone, null, $driver->email);
        $doc->setDocumentSellerCommunication('EM', $driver->email);

        // --- Käufer = eigene Firma ----------------------------------------------
        $doc->setDocumentBuyer($company->nameCompany);
        $doc->setDocumentBuyerAddress($company->street, '', '', $buyerZip, $buyerCity, 'DE');
        if ($company->turnoverTax) {
            $doc->addDocumentBuyerTaxRegistration('VA', $company->turnoverTax);
        }
        $doc->setDocumentBuyerCommunication('EM', $company->email);

        // --- Positionen (eine pro Tour) -----------------------------------------
        $pos = 0;
        foreach ($totals['lines'] as $line) {
            $m = $line['mission'];
            $pos++;
            $doc->addNewPosition((string) $pos)
                ->setDocumentPositionProductDetails(
                    'Tour-Nr. ' . $m->id,
                    'Transport ' . $m->startOrt . ' nach ' . $m->zielOrt . ' (Lieferung ' . date('d.m.Y', strtotime($m->zielDatum)) . ')'
                )
                ->setDocumentPositionNetPrice($line['net'])
                ->setDocumentPositionQuantity(1.0, 'C62')
                ->addDocumentPositionTax($tax['category'], 'VAT', $tax['rate'])
                ->setDocumentPositionLineSummation($line['net']);
        }

        $this->addTaxAndTotals($doc, $totals, $tax);

        // --- Zahlung: Überweisung an den Fahrer ---------------------------------
        $doc->addDocumentPaymentMean(
            '58', null, null, null, null, null,
            preg_replace('/\s+/', '', strtoupper($driver->iban)),
            $driver->contractor, null,
            preg_replace('/\s+/', '', strtoupper((string) $driver->bic)) ?: null
        );
        $due = (clone $date)->modify('+45 days');
        $doc->addDocumentPaymentTerm('Der Gutschriftsbetrag wird innerhalb von 45 Tagen überwiesen', $due);

        return $doc;
    }

    /** Steuerzeile und Summen; identisch für Rechnungen und Gutschriften. */
    protected function addTaxAndTotals(ZugferdDocumentBuilder $doc, array $totals, array $tax): void
    {
        $doc->addDocumentTax(
            $tax['category'], 'VAT',
            $totals['net'], $totals['tax'], $tax['rate'],
            $tax['reason'], $tax['code']
        );
        $doc->setDocumentSummation(
            $totals['gross'], $totals['gross'], $totals['net'],
            0.0, 0.0,
            $totals['net'], $totals['tax'],
            null, 0.0
        );
    }

    /** "Ust-ID-Nr.: ESY7146034V" => "ESY7146034V", "St-Nr.: 102/5470/0194" => "102/5470/0194" */
    protected function cleanTaxId(?string $value): string
    {
        $value = trim((string) $value);
        if (str_contains($value, ':')) {
            $value = substr($value, strrpos($value, ':') + 1);
        }
        $value = trim($value);
        // USt-IDs ohne Leerzeichen, Steuernummern so lassen wie gedruckt
        return $this->isVatId($value) ? strtoupper(preg_replace('/\s+/', '', $value)) : $value;
    }

    /** "DE123456789" / "NL...B01" => USt-ID; "121/5385/6029" => Steuernummer */
    protected function isVatId(?string $value): bool
    {
        return (bool) preg_match('/^[A-Z]{2}[0-9A-Z+*.]{2,12}$/', strtoupper(preg_replace('/\s+/', '', (string) $value)));
    }

    // ------------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------------

    protected function need($value, string $label): void
    {
        if ($value === null || trim((string) $value) === '') {
            throw new InvalidArgumentException("E-Rechnung: Pflichtfeld fehlt: $label");
        }
    }

    /**
     * "41061 Mönchengladbach"  => ['41061', 'Mönchengladbach', null]
     * "NL-4801 LK BREDA"       => ['4801 LK', 'BREDA', 'NL']
     * Besser wären eigene Spalten PLZ/Ort/Land.
     */
    protected function splitCity(?string $value, string $label): array
    {
        $value  = trim((string) $value);
        $prefix = null;
        if (preg_match('/^([A-Z]{1,3})(?:-\s*|\s+(?=\d))(.*)$/u', $value, $m)) {
            [$prefix, $value] = [$m[1], $m[2]];
        }
        if (preg_match('/^(\d{5})\s+(.+)$/u', $value, $m)                    // DE, ES, FR ...
            || preg_match('/^(\d{4}\s?[A-Z]{2})\s+(.+)$/u', $value, $m)         // NL "4801 LK"
            || preg_match('/^([A-Z]\d{2}\s?[A-Z0-9]{4})\s+(.+)$/u', $value, $m) // IRL "D12 T2NF"
            || preg_match('/^([A-Z]{1,2}\d[A-Z\d]?\s?\d[A-Z]{2})\s+(.+)$/u', $value, $m) // GB "M22 5WB"
            || preg_match('/^(\d[\w]{2,4}(?:\s\w{1,2})?)\s+(\D.*)$/u', $value, $m)) {
            return [$m[1], $m[2], $prefix];
        }
        throw new InvalidArgumentException("E-Rechnung: PLZ/Ort in $label nicht erkennbar: '$value'");
    }

    /**
     * Land des Käufers als ISO-Code. Reihenfolge:
     * gepflegtes Land => Länderpräfix der PLZ ("NL-...") => deutsche 5-stellige PLZ => DE.
     * Das Feld "country" enthält teils Fremdes (Orte, Ansprechpartner); das wird ignoriert.
     */
    protected function countryCode(?string $country, ?string $zipPrefix = null, ?string $zip = null): string
    {
        $names = [
            'deutschland' => 'DE', 'germany' => 'DE',
            'niederlande' => 'NL', 'netherlands' => 'NL', 'holland' => 'NL',
            'belgien' => 'BE', 'frankreich' => 'FR', 'france' => 'FR', 'luxemburg' => 'LU',
            'österreich' => 'AT', 'oesterreich' => 'AT', 'schweiz' => 'CH', 'switzerland' => 'CH',
            'polen' => 'PL', 'tschechien' => 'CZ', 'italien' => 'IT', 'spanien' => 'ES', 'spain' => 'ES',
            'dänemark' => 'DK', 'daenemark' => 'DK', 'denmark' => 'DK',
            'great britain' => 'GB', 'great britian' => 'GB', 'england' => 'GB', 'montenegro' => 'ME',
        ];
        // Kfz-Kennzeichen-Präfixe, wie sie in alten Adressen vor der PLZ stehen
        $prefixes = [
            'D' => 'DE', 'NL' => 'NL', 'B' => 'BE', 'F' => 'FR', 'L' => 'LU', 'A' => 'AT', 'CH' => 'CH',
            'PL' => 'PL', 'CZ' => 'CZ', 'I' => 'IT', 'E' => 'ES', 'DK' => 'DK', 'GB' => 'GB',
            'IRL' => 'IE', 'BG' => 'BG', 'SLO' => 'SI', 'H' => 'HU', 'S' => 'SE', 'N' => 'NO',
            'P' => 'PT', 'SK' => 'SK', 'RO' => 'RO', 'HR' => 'HR', 'MNE' => 'ME',
        ];

        $country = trim((string) $country);
        if (preg_match('/^[A-Za-z]{2}$/', $country)) {
            return strtoupper($country);
        }
        if (isset($names[mb_strtolower($country)])) {
            return $names[mb_strtolower($country)];
        }
        if ($zipPrefix !== null) {
            if (preg_match('/^[A-Z]{2}$/', $zipPrefix) && !isset($prefixes[$zipPrefix])) {
                return $zipPrefix; // z.B. "ES-", "BG-" ist bereits ISO
            }
            if (isset($prefixes[$zipPrefix])) {
                return $prefixes[$zipPrefix];
            }
            throw new InvalidArgumentException("E-Rechnung: Länderpräfix '$zipPrefix' der PLZ unbekannt");
        }
        if ($zip !== null && preg_match('/^\d{5}$/', $zip)) {
            return 'DE'; // 5-stellige PLZ ohne Präfix => Inland
        }
        throw new InvalidArgumentException("E-Rechnung: Land des Kunden nicht bestimmbar (Land '$country', PLZ '$zip')");
    }
}