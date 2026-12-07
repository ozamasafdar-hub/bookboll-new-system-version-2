<?php
namespace App\Services;
use App\Models\{HostedGame,GameJoinRequest,User,CommunityMember};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Host-added seats reserve capacity but never create payments or wallet credit. */
class GameParticipantInvitations {
    public function add(HostedGame $game, array $players): void {
        if (count($players) > (int)$game->max_players) throw new \RuntimeException('Total players cannot be fewer than confirmed players.');
        foreach ($players as $player) {
            $email = strtolower(trim($player['email'] ?? ''));
            $phone = trim($player['phone'] ?? '');
            GameJoinRequest::create([
                'game_id'=>$game->id, 'joiner_customer_id'=>null, 'joiner_name'=>trim($player['name']),
                'joiner_email'=>$email ?: null, 'joiner_phone'=>$phone, 'joiner_whatsapp'=>$phone,
                'host_added'=>true, 'status'=>'accepted', 'payment_status'=>'not_required',
                'payment_snapshot'=>['currency'=>$game->currency,'onlineDue'=>0,'arrivalDue'=>0,'platformFee'=>0,'hostCredit'=>0,'source'=>'host_added'],
                'invitation_token'=>($email || $phone) ? Str::random(64) : null,
                'invitation_delivery'=>['email'=>$email?'pending':'not_requested','whatsapp'=>$phone?'pending':'not_requested'],
            ]);
        }
    }
    public function dispatch(HostedGame $game): void {
        if (!$game->isPublished()) return;
        GameJoinRequest::where('game_id',$game->id)->get()->filter(fn($r)=>$r->host_added && $r->invitation_token)
            ->each(fn($r)=>\App\Jobs\DeliverGameInvitation::dispatch($r->id)->afterCommit());
    }
    public function claim(User $user, string $gameUuid, string $token) {
        return DB::transaction(function() use($user,$gameUuid,$token) {
            $game = HostedGame::where('uuid',$gameUuid)->lockForUpdate()->firstOrFail();
            abort_if($game->status === 'cancelled' || $game->moderation_status === 'removed' || $game->game_date->endOfDay()->isPast(),422,'This game invitation is no longer available.');
            $invite = GameJoinRequest::where('game_id',$game->id)->where('host_added',true)->lockForUpdate()->get()
                ->first(fn($r)=>$r->invitation_token && hash_equals($r->invitation_token,$token));
            abort_unless($invite && $invite->status === 'accepted',404,'This invitation is no longer available.');
            abort_if($invite->joiner_customer_id && $invite->joiner_customer_id !== $user->uuid,409,'This invitation has already been claimed.');
            if ($game->community_id) abort_unless(CommunityMember::where('community_id',$game->community_id)->where('customer_id',$user->uuid)->where('status','accepted')->exists(),403,'Join the community first, then return to this invitation.');
            abort_if(GameJoinRequest::where('game_id',$game->id)->where('joiner_customer_id',$user->uuid)->where('id','!=',$invite->id)->whereNotIn('status',['cancelled','rejected'])->exists(),409,'You already have a place or request for this game. Contact the host to reconcile the duplicate.');
            $invite->forceFill(['joiner_customer_id'=>$user->uuid,'invitation_claimed_at'=>$invite->invitation_claimed_at ?: now()])->save();
            return sendSuccess('Your free place is confirmed',['request'=>app(CustomerGameService::class)->mapRequest($invite)]);
        });
    }
}
