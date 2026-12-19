<?php
namespace App\Jobs;
use App\Models\GameJoinRequest;
use App\Services\WhatsappService;
use App\Notifications\HostedEvents\GameInvitationNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\{DB,Notification};
class DeliverGameInvitation implements ShouldQueue, ShouldBeUnique {
    use Dispatchable, InteractsWithQueue, Queueable;
    public int $tries=1;
    public int $uniqueFor=600;
    public function __construct(public int $requestId) {}
    public function uniqueId(): string { return (string)$this->requestId; }
    public function handle(): void {
        foreach (['email','whatsapp'] as $channel) {
            $r=DB::transaction(function() use($channel) {
                $r=GameJoinRequest::lockForUpdate()->find($this->requestId);
                if (!$r || !$r->host_added || $r->joiner_customer_id || $r->invitation_claimed_at || !$r->invitation_token || $r->status!=='accepted' || !$r->game?->isPublished() || $r->game->status==='cancelled' || $r->game->moderation_status==='removed'
                    || !$r->game->game_date || app(\App\Services\EventJoinPaymentService::class)->startsAt($r->game)->isPast()) return null;
                $states=$r->invitation_delivery ?? [];
                if (($states[$channel]??'')!=='pending') return null;
                $states[$channel]=(config('preview.enabled') || config('preview.workspace'))?'preview':'sending';
                $r->forceFill(['invitation_delivery'=>$states])->save();
                return $r;
            });
            if (!$r || (config('preview.enabled') || config('preview.workspace'))) continue;
            $url=rtrim(config('app.frontend_url'),'/').'/games/'.$r->game->uuid.'?invite='.urlencode($r->invitation_token);
            $status='sent';
            try {
                if ($channel==='email') Notification::route('mail',$r->joiner_email)->notify(new GameInvitationNotification($r->game->host_name ?: 'Your host',$r->game->title,$url,$r->invitation_token,(string)$r->game->sport));
                else {
                    $template=config('services.whatsapp.game_invitation_template');
                    if (!$template) throw new \RuntimeException('Configure an approved WhatsApp game invitation template.');
                    $result=app(WhatsappService::class)->send(['action'=>'send_template','to'=>$r->joiner_whatsapp,
                        'template'=>['name'=>$template,'language'=>config('services.whatsapp.game_invitation_language','en_US')],
                        'variables'=>[$r->joiner_name,$r->game->host_name ?: 'Your host',$r->game->title.' ('.$r->game->sport.') — code '.$r->invitation_token,$url],
                        'bodyText'=>'Hi {{1}}, {{2}} invited you to {{3}}. Your place is confirmed. No payment is required. Complete your profile and view the game: {{4}}. Keep this invitation link private.']);
                    if (!($result['ok']??false)) throw new \RuntimeException('Game invitation delivery could not be confirmed.');
                }
            } catch (\Throwable $e) { $status='needs_review'; report($e); }
            DB::transaction(function() use($channel,$status) {
                $r=GameJoinRequest::lockForUpdate()->find($this->requestId);
                $states=$r->invitation_delivery??[]; $states[$channel]=$status;
                $r->forceFill(['invitation_delivery'=>$states])->save();
            });
        }
    }
}
