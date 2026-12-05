<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up(): void {
        Schema::table('stripe_wallet_payouts',fn(Blueprint $t)=>$t->unsignedTinyInteger('items_version')->default(1));
        // Only already-verified deposits. Preserve every original amount and event key.
        foreach(DB::table('bookboll_wise_deposits')->orderBy('id')->cursor() as $d) {
            $items=DB::table('bookboll_treasury_entries as e')->join('payments as p','p.id','=','e.payment_id')
                ->where('e.wise_deposit_id',$d->id)->where('e.type','wise_deposit_share')->get(['e.metadata','p.charge_id'])
                ->map(fn($r)=>['id'=>json_decode($r->metadata,true)['stripe_transaction']??null,'source'=>$r->charge_id]);
            \App\Services\StripeWalletAvailability::recordBankProof($d->stripe_payout,$d->received_at,$items);
        }
    }
    public function down(): void {
        Schema::table('stripe_wallet_payouts',fn(Blueprint $t)=>$t->dropColumn('items_version'));
        // Keep verified status evidence and original financial history.
    }
};
