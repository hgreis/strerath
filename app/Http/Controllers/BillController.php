<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Requests;
use App\Http\Controllers\Controller;
use App\Bill;
use App\Mission;
use App\Customer;
use App\Driver;
use App\Credit;
    
class BillController extends Controller
{
    public function payBill($id) {
        Bill::find($id)->update(['paid' => now()]);
        Mission::where('bill_id', $id)->update(['bill_paid' => now()]);
        $company = Bill::find($id)->company;
        return redirect('/invoicesPaid/'.$company);
    }

    public function printPDF($id) {
    	$bill = Bill::findOrFail($id);
    	// saveEInvoice() berechnet priceNet/priceGross selbst und speichert sie.
    	if ($warning = $bill->saveEInvoiceOrPdf()) {
    		// Pflichtangaben fehlen: PDF wurde trotzdem erzeugt
    		return $warning;
    	}
    	return 'Es wurde eine neue E-Rechnung erzeugt (ZUGFeRD-PDF und XRechnung-XML).';
    }

    public function createBill1() {
        // for first company
        $customers = Customer::whereHas('missions', function($query) {
            $query->whereNull('bill_id')
                ->whereNull('bill_paid')
                ->whereNotNull('preisKunde')
                ->where('company', 1);
        })->with(['missions' => function($query) {
            $query->whereNull('bill_id')
                ->whereNull('bill_paid')
                ->whereNotNull('preisKunde')
                ->where('company', 1);
        }])->orderBy('name')->get();

        return view('pages.bill', compact('customers'));
    }

public function createBill2() {
        // for second company
        $customers = Customer::whereHas('missions', function($query) {
            $query->whereNull('bill_id')
                ->whereNull('bill_paid')
                ->whereNotNull('preisKunde')
                ->where('company', 2);
        })->with(['missions' => function($query) {
            $query->whereNull('bill_id')
                ->whereNull('bill_paid')
                ->whereNotNull('preisKunde')
                ->where('company', 2);
        }])->orderBy('name')->get();

        return view('pages.bill', compact('customers'));
    }

}