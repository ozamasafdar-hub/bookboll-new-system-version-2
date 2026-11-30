<?php
namespace App\Console\Commands;

use App\Models\{Business, BusinessMembership, User};
use App\Services\BusinessWalletLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Hash, Storage};
use Spatie\Permission\Models\Role;

class SeedProviderWiseQa extends Command
{
    protected $signature = 'preview:seed-provider-wise-qa';
    protected $description = 'Create two isolated, labelled provider Wise sandbox payout requests with dummy bank details';

    public function handle(BusinessWalletLedger $ledger): int
    {
        if (!config('preview.enabled') || !config('preview.workspace') || config('database.connections.mysql.database') !== 'bookboll_preview'
            || strlen((string)config('preview.admin_password')) < 20) { $this->error('Only the isolated preview database is allowed.'); return 1; }
        $marker = 'qa/provider-wise-20261130.json';
        if (Storage::disk('local')->exists($marker)) { $this->info('Provider Wise QA already exists; no records changed.'); return 0; }
        $rows = DB::transaction(function () use ($ledger) {
            $rows = []; Role::findOrCreate('provider_admin','web');
            foreach (['a'=>10000,'b'=>6000] as $key=>$amount) {
                $email = 'qa-wise-provider-'.$key.'-20261130@example.com';
                abort_if(User::where('email',$email)->exists(),409,'QA identity already exists; refusing to overwrite it.');
                $owner = User::create(['name'=>'QA Wise Provider '.strtoupper($key), 'email'=>$email, 'status'=>'active',
                    'password'=>Hash::make(hash_hmac('sha256',$email,config('preview.admin_password'))), 'marketing_email'=>false,'marketing_sms'=>false,'marketing_whatsapp'=>false]);
                $owner->assignRole('provider_admin');
                $bank = ['country'=>'AU','bank_name'=>'Sandbox test bank','holder'=>'QA Wise Provider '.strtoupper($key),
                    'routing'=>'062000','account'=>$key==='a'?'12345678':'23456789'];
                $b = Business::create(['name'=>'QA Wise Provider '.strtoupper($key).' — SANDBOX 30 Nov', 'username'=>'qa-wise-provider-'.$key.'-20261130',
                    'owner_id'=>$owner->id,'status'=>'active','plan'=>'free']);
                $b->forceFill(['wallet_bank_profile'=>['bank'=>$bank,'auto_payout'=>true,'updated_by'=>$owner->id,'updated_at'=>now()->toIso8601String()]])->save();
                BusinessMembership::create(['business_id'=>$b->id,'user_id'=>$owner->id,'role'=>'owner','scope'=>'all','status'=>'active']);
                $w = $ledger->wallet($b->id,'AUD');
                $w->update(['bank_details'=>$bank,'bank_country'=>'AU','bank_last4'=>substr($bank['account'],-4),'auto_payout'=>true]);
                $ledger->entry($w,'qa-wise-opening:'.$b->id,'opening',$amount,now()->startOfMonth()->subDays(10),['description'=>'QA sandbox opening funds — not customer payments or revenue']);
                $ledger->entry($w,'qa-wise-held:'.$b->id,'opening',3400,now()->addDays(14),['description'=>'QA held funds — not customer payments or revenue']);
                $p = $ledger->requestMonthEnd($w);
                if (!$p || $p->amount_minor !== $amount) throw new \RuntimeException('QA payout amount does not match.');
                $p->update(['sandbox_only'=>true]);
                $rows[] = ['business_id'=>$b->id,'wallet_id'=>$w->id,'payout_id'=>$p->id,'amount_minor'=>$amount,'email'=>$email];
            }
            return $rows;
        });
        Storage::disk('local')->put($marker,json_encode($rows,JSON_PRETTY_PRINT));
        $this->info(json_encode($rows)); return 0;
    }
}
