<?php
namespace App\Jobs;

use App\Models\GameJoinRequest;
use App\Services\WhatsappService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class DeliverWaitlistWhatsapp implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;
    public int $tries=1;
    public int $uniqueFor=600;
    public function __construct(public int $requestId) {}
    public function uniqueId(): string { return (string)$this->requestId; }
    public function handle(): void {
        $request=DB::transaction(function () {
            $r=GameJoinRequest::lockForUpdate()->find($this->requestId);
            if (!$r || $r->status!=='payment_pending' || !$r->seat_reserved_until?->isFuture()
                || empty($r->payment_snapshot['waitlist_offer']) || !$r->joiner_whatsapp
                || !$r->game?->isPublished() || $r->payment_status!=='awaiting_payment' || $r->game->status==='cancelled' || $r->game?->moderation_status==='removed'
                    || !$r->game->game_date || app(\App\Services\EventJoinPaymentService::class)->startsAt($r->game)->isPast()) return null;
            $states=$r->invitation_delivery??[];
            if (isset($states['whatsapp'])) return null;
            $states['whatsapp']=(config('preview.enabled') || config('preview.workspace'))?'preview':'sending';
            $r->update(['invitation_delivery'=>$states]);
            return $r;
        });
        if (!$request || (config('preview.enabled') || config('preview.workspace'))) return;
        $state='sent';
        try {
            $template=config('services.whatsapp.game_waitlist_template');
            if (!$template) throw new \RuntimeException('An approved WhatsApp spot-available template is required.');
            $url=rtrim(config('app.frontend_url'),'/').'/games/'.$request->game->uuid;
            $result=app(WhatsappService::class)->send(['action'=>'send_template','to'=>$request->joiner_whatsapp,
                'template'=>['name'=>$template,'language'=>config('services.whatsapp.game_invitation_language','en_US')],
                'variables'=>[$request->joiner_name,$request->game->title,$url],
                'bodyText'=>'Hi {{1}}, a place is available in {{2}}. Open {{3}} to pay and confirm within 30 minutes of the offer. No payment has been taken yet.']);
            if (!($result['ok']??false)) throw new \RuntimeException('WhatsApp delivery could not be confirmed.');
        } catch (\Throwable $e) { $state='needs_review'; report($e); }
        DB::transaction(function () use ($state) {
            $r=GameJoinRequest::lockForUpdate()->find($this->requestId);
            if ($r) $r->update(['invitation_delivery'=>array_merge($r->invitation_delivery??[],['whatsapp'=>$state])]);
        });
    }
}
