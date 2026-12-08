<?php

namespace App;

use App\Services\EInvoiceService;
use Illuminate\Database\Eloquent\Model;
use PDF;
use InvalidArgumentException;

class Bill extends Model
{
    protected $table = 'bills';
    protected $fillable = [
        'date', 'priceNet', 'priceGross', 'taxes', 'customer', 'company', 'path', 'number', 'paid',
    ];
    protected $dates = ['paid',];


    public function missions() {
        return $this->hasMany('App\Mission', 'bill_id', 'id');
    }

    public function company() {
        return $this->hasOne('App\Company');
    }

    public function number()    {
        $maxNumber = Bill::where('company', $this->company)->max('number');
        return $maxNumber+1;
    }

    /**
     * Steuerliche Behandlung der Rechnung.
     * $this->taxes: 300 = Steuerschuldnerschaft des Leistungsempfängers, 305 = steuerfrei, sonst = Kunden-Steuersatz.
     * Rückgabe enthält die EN-16931-Steuerkategorie (S, AE, E) und den Hinweistext.
     */
    public function taxInfo($customer, bool $strict = true): array
    {
        if ($this->taxes == 300) {
            return [
                'category' => 'AE',
                'rate'     => 0.0,
                'reason'   => 'Übergang der Steuerschuldnerschaft nach §3a UStg grenzüberschreitende Beförderung',
                'code'     => 'VATEX-EU-AE',
            ];
        }
        if ($this->taxes == 305) {
            return [
                'category' => 'E',
                'rate'     => 0.0,
                'reason'   => 'Steuerfrei nach § 4(3) lit. a (aa/bb) UStG grenzüberschreitende Beförderung',
                'code'     => null,
            ];
        }

        $rate = (float) $customer->taxes;
        if ($rate <= 0 && $strict) {
            throw new InvalidArgumentException('Steuersatz 0 ohne Befreiungsgrund (taxes 300/305) ist für eine E-Rechnung nicht zulässig.');
        }
        return ['category' => 'S', 'rate' => $rate, 'reason' => null, 'code' => null];
    }

    /**
     * Summen in Cent gerechnet (keine Float-Rundungsfehler), Steuer auf die Gesamtsumme.
     * PDF und XML verwenden dieselben Werte.
     */
    public function calculateTotals(float $rate): array
    {
        $lines    = [];
        $netCents = 0;
        foreach ($this->missions->sortBy('startDatum') as $mission) {
            $cents     = (int) round($mission->preisKunde * 100);
            $netCents += $cents;
            $lines[]   = ['mission' => $mission, 'net' => $cents / 100];
        }
        $taxCents = (int) round($netCents * $rate / 100);

        return [
            'lines' => $lines,
            'net'   => $netCents / 100,
            'tax'   => $taxCents / 100,
            'gross' => ($netCents + $taxCents) / 100,
        ];
    }

    /**
     * Erzeugt die E-Rechnung:
     *  - "<Firma> RE-<Nr>.pdf"  => ZUGFeRD (PDF/A-3 + eingebettetes XML)
     *  - "<Firma> RE-<Nr>.xml"  => XRechnung (reines XML, z.B. für Behörden)
     */
    public function saveEInvoice(): array
    {
        [$bill, $company, $customer, $tax, $totals, $base] = $this->prepareInvoice(true);

        $pdfPath = $base . '.pdf';
        $xmlPath = $base . '.xml';
        $tmpBase = tempnam(sys_get_temp_dir(), 'bill');
        $tmpPdf  = $tmpBase . '.pdf';

        try {
            $bill->renderPdf($tmpPdf, $company, $customer, $totals, $tax);

            $service = new EInvoiceService();
            $service->saveXRechnung($bill, $company, $customer, $totals, $tax, $xmlPath);
            $service->saveZugferdPdf($bill, $company, $customer, $totals, $tax, $tmpPdf, $pdfPath);
        } finally {
            @unlink($tmpPdf);
            @unlink($tmpBase);
        }

        return ['pdf' => $pdfPath, 'xml' => $xmlPath];
    }

    /**
     * Für die Controller: E-Rechnung erzeugen; fehlen Pflichtangaben, wenigstens die PDF.
     * Gibt null zurück, wenn die E-Rechnung erzeugt wurde, sonst einen Hinweistext.
     */
    public function saveEInvoiceOrPdf(): ?string
    {
        try {
            $this->saveEInvoice();
            return null;
        } catch (InvalidArgumentException $e) {
            $this->savePDF();
            return 'RE-' . $this->number . ' (' . $this->customer . '): nur PDF, keine E-Rechnung. '
                . $e->getMessage();
        }
    }

    /**
     * Rückfall ohne E-Rechnung: nur die sichtbare PDF (wie früher), z.B. wenn beim
     * Kunden Pflichtangaben für die E-Rechnung fehlen. Liefert den PDF-Pfad.
     */
    public function savePDF(): string
    {
        [$bill, $company, $customer, $tax, $totals, $base] = $this->prepareInvoice(false);

        $bill->renderPdf($base . '.pdf', $company, $customer, $totals, $tax);
        @unlink($base . '.xml'); // keine veraltete XRechnung neben der neuen PDF liegen lassen

        return $base . '.pdf';
    }

    /**
     * Gemeinsame Vorbereitung: Daten laden, Summen berechnen und an der Rechnung speichern.
     */
    protected function prepareInvoice(bool $strictTax): array
    {
        $bill     = Bill::with('missions')->findOrFail($this->id);
        $company  = Company::findOrFail($bill->company);
        $customer = Customer::where('name', $bill->customer)->firstOrFail();

        $tax    = $bill->taxInfo($customer, $strictTax);
        $totals = $bill->calculateTotals($tax['rate']);

        $bill->priceNet   = $totals['net'];
        $bill->priceGross = $totals['gross'];
        $bill->save();

        $base = public_path('Rechnungen/' . $company->nameCompany . ' RE-' . $bill->number);

        return [$bill, $company, $customer, $tax, $totals, $base];
    }

    /**
     * Sichtbare PDF-Darstellung (PDF/A-3, damit das XML eingebettet werden kann).
     */
    public function renderPdf(string $targetPath, $company, $customer, array $totals, array $tax): void
    {
        $bill = $this;

        $html2 ='
                <p style="text-align: center; font-size:6; font-weight:normal">
                    Zu zahlen ist der Rechnungsbetrag innerhalb von '.$customer->duration.' Tagen auf das Konto:<br>
                    Inhaber: '.$company->nameOwner.' / '.$company->venue.'<br>
                    Steuernummer: '.$company->taxNumber.' /  
                    Umsatzsteuer-ID: '.$company->turnoverTax.'<br>
                    Bank: '.$company->bank.' /
                    IBAN: '.$company->iban.' / 
                    BIC: '.$company->bic.'
                </p>
        ';
        // Hinweistext = derselbe Text wie im XML (BT-120), damit PDF und XML übereinstimmen
        $htmlNote = $tax['reason'] ? '
                    <p>
                        <hr><h3>HINWEIS</h3><br><br>
                        '.$tax['reason'].'
                        <hr>
                    </p>
        ' : '';

        // Die statischen PDF::-Aufrufe nutzen die Facade-Instanz von elibyy/tcpdf-laravel.
        // Deren PDF/A-Modus kommt aus config('tcpdf.pdfa'): nur für die Rechnung auf PDF/A-3
        // umschalten (TCPDF bettet dann Ersatz-Fonts ein) und danach zurücksetzen.
        $previousPdfa = config('tcpdf.pdfa', false);
        config(['tcpdf.pdfa' => 3]);
        PDF::reset();
        $pdf = PDF::class;

        try {
        $pdf::SetTitle('Rechnung');
        $pdf::SetMargins(20,30,20,20);

        if ($company->id == 2)   {
            $pdf::SetHeaderCallback(function($pdf) {
                $pdf->SetY(30);
                $pdf->SetFont('helvetica', 'b', 20);
                $pdf->SetTextColor(200,10,10);
                $pdf->Cell(0, 10,'Sabine Heinrichs Transporte' , 0, false, 'C', 0, '', 0, false, 'T', 'M');
            });
        } else {
            $pdf::SetHeaderCallback(function($pdf) {
                $pdf->SetY(15);
                $pdf->SetFont('helvetica', 'b', 20);
                $pdf->SetTextColor(200,10,10);
                $pdf->Cell(0, 10,'STRERATH Transporte' , 0, false, 'C', 0, '', 0, false, 'T', 'M');
            });
        }
        $pdf::setFooterCallback(function($pdf) {
                $pdf->SetY(-15);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->Cell(0, 10, 'Seite '.$pdf->getAliasNumPage().'/'.$pdf->getAliasNbPages(), 0, false, 'C', 0, '', 0, false, 'T', 'M');
        });
        $pdf::AddPage();

        //adressfield
        $pdf::Ln(20);
        $pdf::SetFont('helvetica','',8);
        $pdf::SetTextColor(200,10,10);
        $pdf::Cell(0, 0, $company->nameCompany.' - '.$company->street.' - '.$company->city, 0, 1, '', 0, '', 0);
        $pdf::SetFont('times','',12);
        $pdf::SetTextColor(0,0,0);
        $pdf::Cell(0,0,$customer->name,0,1);
        $pdf::Cell(0,0,$customer->street,0,1);
        $pdf::Cell(0,0,$customer->city,0,1);
        $pdf::Cell(0,0,$customer->country,0,1);
        $pdf::Cell(0,0,$customer->steuernr,0,1);

        // Logo
        $image_file = ($company->id == 2) ? 'images/sh logo.jpg' : 'images/fs logo.jpg';
        $pdf::Image($image_file, 140, 50, 50, '', 'JPG', '', 'R', false, 300, '', false, false, 0, false, false, false);

        // head with invoice-number
        $pdf::Ln(20);
        $pdf::Cell(0,0,'Mönchengladbach, den '.$bill->date ,0,1,'R');
        $pdf::Ln(10);
        $pdf::SetFont('helvetica','B',15);
        $pdf::Cell(0,0,'Rechnungs-Nr.: RE-'.$bill->number,0,1);

        // table with missions
        $pdf::Ln(10);
        $pdf::SetFont('helvetica','B',10);
        $pdf::SetFillColor(226,14,14);
        $pdf::Cell(25,0,'Tour-Nr.',1,0,'C',1,'C');
        $pdf::Cell(25,0,'Abholung',1,0,'C',1,'C');
        $pdf::Cell(100,0,'Tourenbeschreibung',1,0,'',1,'C');
        $pdf::Cell(20,0,'Preis',1,1,'C',1,'C');
        $pdf::SetFont('helvetica','',10);
        $pdf::Ln(2);
        foreach ($totals['lines'] as $line) {
            $mission = $line['mission'];
            if (isset($mission->kundeBemerkung)) {
                $pdf::Cell(50,0,'',0,0,'C');
                $pdf::Cell(100,0,$mission->kundeBemerkung,0,1,'L');
            }
            $pdf::Cell(25,0,$mission->id,0,0,'C');
            $pdf::Cell(25,0,date("d.m.Y", strtotime($mission->startDatum)),0,0,'C');
            $pdf::Cell(100,0,'Abholung: '.$mission->startOrt,0,0,'L');
            $pdf::Cell(22,0,number_format($line['net'], 2, ",", "").' €',0,1,'R');
            $pdf::Cell(50,0,'',0,0,'C');
            $pdf::Cell(100,0,'Auslieferung: '.$mission->zielOrt,0,1,'L');
            $pdf::Ln(5);
        };
        $pdf::writeHTML('<hr>');

        //summary with taxes
        $pdf::Cell(50,0,'',0,0);
        $pdf::Cell(100,0,'Summe (netto)',0,0,'R');
        $pdf::Cell(22,0,number_format($totals['net'], 2, ',', '').' €',0,1,'R');
        $pdf::Cell(50,0,'',0,0);
        $pdf::Cell(100,0,$tax['rate'].'% Mehrwertsteuer',0,0,'R');
        $pdf::Cell(22,0,number_format($totals['tax'], 2, ',', '').' €',0,1,'R');
        $pdf::SetFont('helvetica','b',10);
        $pdf::Cell(50,0,'',0,0);
        $pdf::Cell(100,0,'Rechnungsbetrag (brutto)',0,0,'R');
        $pdf::Cell(22,0,number_format($totals['gross'], 2, ',', '').' €',0,1,'R');

        if ($htmlNote !== '') {
            $pdf::writeHTML($htmlNote, true, false, true, false, '');
        }

        // payment advice
        $pdf::SetY(-32);
        $pdf::writeHTML($html2, true, false, true, false, '');

        $pdf::Output($targetPath, 'F');
        } finally {
            config(['tcpdf.pdfa' => $previousPdfa]);
            PDF::reset();
        }
    }
}