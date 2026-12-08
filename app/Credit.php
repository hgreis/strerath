<?php

namespace App;

use App\Services\EInvoiceService;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PDF;
use App\Mission;

class Credit extends Model
{
    protected $table = 'credits';
    protected $fillable = [
		'date', 'driver', 'priceNet', 'priceGross', 'credit_paid', 'company', 'number',
	];

	public function credit ()	{
		return $this->hasMany('App\Mission', 'credit', 'number');
	}

	public function getNumber()	{
		return Credit::where('company', $this->company)->max('number')+1;
	}

    /** Touren dieser Gutschrift (nach Lieferdatum). */
    public function creditMissions()
    {
        return Mission::where('credit', $this->number)->orderBy('zielDatum')->get();
    }

    /**
     * Steuerfall der Gutschrift (Feld "taxes"): 19 => 19 % USt,
     * 300 => Reverse Charge, 305 => steuerfrei.
     */
    public function taxInfo(): array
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
        return ['category' => 'S', 'rate' => 19.0, 'reason' => null, 'code' => null];
    }

    /** Summen einmal in Cent berechnen: für PDF, XML und Datenbank identisch. */
    public function calculateTotals($missions, float $rate): array
    {
        $lines    = [];
        $netCents = 0;
        foreach ($missions as $mission) {
            $cents     = (int) round($mission->preisFahrer * 100);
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
     * E-Gutschrift erzeugen:
     *  - "<Firma> GS-<Nr>.pdf" => ZUGFeRD (PDF/A-3 + eingebettetes XML)
     *  - "<Firma> GS-<Nr>.xml" => XRechnung (reines XML)
     */
    public function saveEInvoice(): array
    {
        [$company, $driver, $tax, $totals, $base] = $this->prepareCredit();

        $pdfPath = $base . '.pdf';
        $xmlPath = $base . '.xml';
        $tmpBase = tempnam(sys_get_temp_dir(), 'credit');
        $tmpPdf  = $tmpBase . '.pdf';

        try {
            $this->renderPdf($tmpPdf, $company, $driver, $totals, $tax);

            $service = new EInvoiceService();
            $service->saveCreditXRechnung($this, $company, $driver, $totals, $tax, $xmlPath);
            $service->saveCreditZugferdPdf($this, $company, $driver, $totals, $tax, $tmpPdf, $pdfPath);
        } finally {
            @unlink($tmpPdf);
            @unlink($tmpBase);
        }

        return ['pdf' => $pdfPath, 'xml' => $xmlPath];
    }

    /** Rückfall ohne E-Rechnung: nur die sichtbare PDF (wie früher). */
	public function savePDF(): string
    {
        [$company, $driver, $tax, $totals, $base] = $this->prepareCredit();

        $this->renderPdf($base . '.pdf', $company, $driver, $totals, $tax);
        @unlink($base . '.xml'); // keine veraltete XRechnung liegen lassen

        return $base . '.pdf';
    }

    /**
     * Für die Controller: E-Gutschrift erzeugen; fehlen Pflichtangaben, wenigstens die PDF.
     * Gibt null zurück, wenn die E-Gutschrift erzeugt wurde, sonst einen Hinweistext.
     */
    public function saveEInvoiceOrPdf(): ?string
    {
        try {
            $this->saveEInvoice();
            return null;
        } catch (InvalidArgumentException $e) {
            $this->savePDF();
            $driver = Driver::find($this->driver);
            return 'GS-' . $this->number . ' (' . ($driver->contractor ?? $driver->name ?? '?') . '): nur PDF, keine E-Rechnung. '
                . $e->getMessage();
        }
    }

    /** Daten laden, Summen berechnen und an der Gutschrift speichern. */
    protected function prepareCredit(): array
    {
        $company = Company::findOrFail($this->company);
        $driver  = Driver::findOrFail($this->driver);

        $tax    = $this->taxInfo();
        $totals = $this->calculateTotals($this->creditMissions(), $tax['rate']);

        $this->priceNet   = $totals['net'];
        $this->priceGross = $totals['gross'];
        $this->save();

        $base = public_path('Gutschriften/' . $company->nameCompany . ' GS-' . $this->number);

        return [$company, $driver, $tax, $totals, $base];
    }

    /**
     * Sichtbare PDF. Wird als PDF/A-3 erzeugt, damit das XML eingebettet werden kann.
     */
	public function renderPdf(string $targetPath, $company, $driver, array $totals, array $tax): void
    {
        $html2 ='
                <p style="text-align: center; font-size:6; font-weight:normal">
                    Inhaber: '.$company->nameOwner.' / '.$company->venue.'<br>
                    Steuernummer: '.$company->taxNumber.' /
                    Umsatzsteuer-ID: '.$company->turnoverTax.'<br>
                    Bank: '.$company->bank.' /
                    IBAN: '.$company->iban.' /
                    BIC: '.$company->bic.'
                </p>';
        $htmlNote = $tax['reason'] ? '
                    <p>
                        <hr><h3>HINWEIS</h3><br><br>
                        '.$tax['reason'].'
                        <hr>
                    </p>
        ' : '';

        // PDF/A-3 nur für dieses Dokument einschalten (siehe Bill::renderPdf)
        $previousPdfa = config('tcpdf.pdfa', false);
        config(['tcpdf.pdfa' => 3]);
        PDF::reset();

        try {
        PDF::SetTitle('Gutschrift');
        PDF::SetMargins(20,30,20,20);

        if ($company->id == 2)   {
            PDF::SetHeaderCallback(function($pdf) {
                $pdf->SetY(15);
                $pdf->SetFont('helvetica', 'b', 20);
                $pdf->SetTextColor(200,10,10);
                $pdf->Cell(0, 10,'Sabine Heinrichs Transporte' , 0, false, 'C', 0, '', 0, false, 'T', 'M');
            });
        } else {
            PDF::SetHeaderCallback(function($pdf) {
                $pdf->SetY(15);
                $pdf->SetFont('helvetica', 'b', 20);
                $pdf->SetTextColor(200,10,10);
                $pdf->Cell(0, 10,'STRERATH Transporte' , 0, false, 'C', 0, '', 0, false, 'T', 'M');
            });
        }

        PDF::setFooterCallback(function($pdf) {
                $pdf->SetY(-15);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->Cell(0, 10, 'Seite '.$pdf->getAliasNumPage().'/'.$pdf->getAliasNbPages(), 0, false, 'C', 0, '', 0, false, 'T', 'M');
        });
        PDF::AddPage();

        //adressfield
        PDF::Ln(20);
        PDF::SetFont('helvetica','',8);
        PDF::SetTextColor(200,10,10);
        PDF::Cell(0, 0, $company->nameCompany.' - '.$company->street.' - '.$company->city, 0, 1, '', 0, '', 0);
        PDF::SetFont('times','',12);
        PDF::SetTextColor(0,0,0);
        PDF::Cell(0,0,$driver->contractor,0,1);
        PDF::Cell(0,0,$driver->street,0,1);
        PDF::Cell(0,0,$driver->city,0,1);
        PDF::Cell(0,0,$driver->land,0,1);
        PDF::Cell(0,0,$driver->steuernr,0,1);

        // Logo
        $image_file = public_path('images/fs logo.jpg');
        if (is_file($image_file)) {
            PDF::Image($image_file, 140, 50, 50, '', 'JPG', '', 'R', false, 300, '', false, false, 0, false, false, false);
        }

        // head with credit-number
        PDF::Ln(20);
        PDF::Cell(0,0,'Mönchengladbach, den '.date("d.m.Y", strtotime($this->date)) ,0,1,'R');
        PDF::Ln(10);
        PDF::SetFont('helvetica','B',15);
        PDF::Cell(0,0,'Gutschrift-Nr.: GS-'.$this->number,0,1);

        // table with missions
        PDF::Ln(10);
        PDF::SetFont('helvetica','B',10);
        PDF::SetFillColor(226,14,14);
        PDF::Cell(15,0,'Tour',1,0,'C',1,'C');
        PDF::Cell(20,0,'Lieferung',1,0,'C',1,'C');
        PDF::Cell(115,0,'Tourenbeschreibung',1,0,'',1,'C');
        PDF::Cell(20,0,'Preis',1,1,'C',1,'C');
        PDF::SetFont('helvetica','',9);
        PDF::Ln(2);
        foreach ($totals['lines'] as $line) {
            $mission = $line['mission'];
            PDF::Cell(15,0,$mission->id,0,0,'C');
            PDF::Cell(20,0,date("d.m.Y", strtotime($mission->zielDatum)),0,0,'C');
            PDF::Cell(115,0,$mission->startOrt.' nach '.$mission->zielOrt,0,0,'L');
            PDF::Cell(18,0,number_format($line['net'], 2, ",", "").' €',0,1,'R');
            PDF::Ln(2);
        };
        PDF::writeHTML('<hr>');

        // summary
        PDF::Cell(50,0,'',0,0);
        PDF::Cell(100,0,'Summe (netto)',0,0,'R');
        PDF::Cell(18,0,number_format($totals['net'], 2, ',', '').' €',0,1,'R');
        PDF::Cell(50,0,'',0,0);
        PDF::Cell(100,0, $tax['category'] === 'S' ? number_format($tax['rate'], 0).'% Mehrwertsteuer' : 'Mehrwertsteuerbefreit',0,0,'R');
        PDF::Cell(18,0,number_format($totals['tax'], 2, ',', '').' €',0,1,'R');
        PDF::SetFont('helvetica','b',10);
        PDF::Cell(50,0,'',0,0);
        PDF::Cell(100,0,'Gutschriftsbetrag (brutto)',0,0,'R');
        PDF::Cell(18,0,number_format($totals['gross'], 2, ',', '').' €',0,1,'R');

        if ($htmlNote !== '') {
            PDF::writeHTML($htmlNote, true, false, true, false, '');
        }

        //duration information
        PDF::writeHTML('
        	<br><br><br>
        	<p style="text-align: center">
        		Der Gutschriftsbetrag wird innerhalb der nächsten 45 Tage überwiesen
        	</p>
        ');

        // payment advice
        PDF::SetY(-32);
        PDF::writeHTML($html2, true, false, true, false, '');

		PDF::Output($targetPath, 'F');
        } finally {
            config(['tcpdf.pdfa' => $previousPdfa]);
            PDF::reset();
        }
	}
}
