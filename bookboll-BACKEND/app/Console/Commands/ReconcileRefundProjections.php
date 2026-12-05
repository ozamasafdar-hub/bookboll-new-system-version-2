<?php
namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\MembershipReceiptReconciliation;
use App\Support\BookingPaymentSync;
use Illuminate\Console\Command;

/** Rebuild customer-facing balances from recorded payment facts; no processor requests. */
class ReconcileRefundProjections extends Command
{
    protected $signature='payments:reconcile-refund-projections {--apply}';
    protected $description='Repair member receipts and booking financial flags from existing refund evidence';
    public function handle(): int
    {
        $members=$bookings=0;$seen=[];
        $query=Payment::where('method','online')->whereIn('type',['full','remaining','deposit','commission'])
            ->where(fn($q)=>$q->where('source_type','membership')->orWhere('financial_context->processing_fee_policy',\App\Services\StripeProcessingFees::POLICY))
            ->where(fn($q)=>$q->where('status','refunded')->orWhereNotNull('processor_adjustment')->orWhereNotNull('payment_refund_id'));
        foreach($query->with('booking')->lazyById(200) as $p) {
            if($p->source_type==='membership') {
                if($this->option('apply')) app(MembershipReceiptReconciliation::class)->sync($p);
                $members++;
            }
            if($p->booking && !isset($seen[$p->booking_id])) {
                $b=$p->booking;$paid=BookingPaymentSync::collected($b);
                $full=$paid>=(float)$b->total_price && (float)$b->total_price>0;
                $status=$b->status==='cancelled'?'cancelled':($full?'fully_paid':($paid>0?'deposit_paid':'pending'));
                if($b->payment_status!=='payment_skipped' && ($b->payment_status!==$status || (bool)$b->full_payment_received!==$full)) {
                    if($this->option('apply')) app(BookingPaymentSync::class)->reversal($b);
                    $bookings++;
                }
                $seen[$p->booking_id]=true;
            }
        }
        $this->info(json_encode(['refund_projections'=>$this->option('apply')?'applied':'dry_run','member_receipts'=>$members,'booking_flags'=>$bookings]));
        return self::SUCCESS;
    }
}
