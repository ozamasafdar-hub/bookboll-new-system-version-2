<?php
namespace App\Services;
use App\Models\{HostedGame,GameJoinRequest,User,CommunityMember};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Host-added seats reserve capacity but never create payments or wallet credit. */
class GameParticipantInvitations {
    /** Invite an existing free seat; sending an invitation must never add capacity. */
    public function invite(User $host, string $uuid, string $requestUuid, array $contact) {
        \Illuminate\Support\Facades\Validator::make($contact,['email'=>'nullable|required_without:phone|email|max:191',
            'phone'=>'nullable|required_without:email|string|regex:/^\+[1-9][0-9]{6,14}$/'])->validate();
        return DB::transaction(function () use ($host,$uuid,$requestUuid,$contact) {
            $game=HostedGame::where('uuid',$uuid)->lockForUpdate()->firstOrFail();
            abort_unless($game->host_customer_id===$host->uuid,403,'Only the host can invite players.');
            abort_if($game->status==='cancelled' || $game->moderation_status==='removed' || $game->game_date->endOfDay()->isPast(),422,'This game is no longer open.');
            $guest=GameJoinRequest::where('game_id',$game->id)->where('uuid',$requestUuid)->lockForUpdate()->firstOrFail();
            abort_unless($guest->host_added && $guest->status==='accepted' && !$guest->joiner_customer_id,422,'Only an unclaimed host-added place can be invited.');
            abort_if($guest->invitation_token,409,'This place already has an invitation. Use its existing link, or remove the place before inviting someone else.');
            $email=strtolower(trim($contact['email']??'')); $phone=trim($contact['phone']??'');
            abort_if(GameJoinRequest::where('game_id',$game->id)->where('id','!=',$guest->id)->whereNotIn('status',['cancelled','rejected'])->where(function($q)use($email,$phone){if($email)$q->where('joiner_email',$email);if($phone)$q->orWhere('joiner_phone',$phone);})->exists(),409,'This player already has a place or request.');
            $guest->forceFill(['joiner_email'=>$email?:null,'joiner_phone'=>$phone,'joiner_whatsapp'=>$phone,
                'invitation_token'=>strtoupper(Str::random(16)),
                'invitation_delivery'=>['email'=>$email?'pending':'not_requested','whatsapp'=>$phone?'pending':'not_requested']])->save();
            \App\Jobs\DeliverGameInvitation::dispatch($guest->id)->afterCommit();
            return sendSuccess('Invitation queued',['request'=>app(CustomerGameService::class)->mapRequest($guest)]);
        });
    }
    public function addToPublished(User $host, string $uuid, array $player, string $key) {
        return DB::transaction(function() use($host,$uuid,$player,$key) {
            $game=HostedGame::where('uuid',$uuid)->lockForUpdate()->firstOrFail();
            abort_unless($game->host_customer_id===$host->uuid,403,'Only the host can add players.');
            $existing=GameJoinRequest::where('game_id',$game->id)->where('payment_snapshot->host_add_key',$key)->first();
            if ($existing) return sendSuccess('Player already added',['request'=>app(CustomerGameService::class)->mapRequest($existing)]);
            $zone=$game->location_id ? \App\Models\Venue::find($game->location_id)?->timezone_override : null;
            $end=\Illuminate\Support\Carbon::parse($game->game_date->format('Y-m-d').' '.$game->end_time,$zone ?: config('app.timezone'));
            if ($game->end_time <= $game->start_time) $end->addDay();
            abort_if($game->status==='cancelled' || $game->moderation_status==='removed' || $end->isPast(),422,'This game is no longer open for new players.');
            abort_if(app(EventJoinPaymentService::class)->occupied($game)>=(int)$game->max_players,409,'All places are confirmed or reserved. Increase total players before adding someone.');
            $email=strtolower(trim($player['email']??'')); $phone=trim($player['phone']??'');
            if($email || $phone) abort_if(GameJoinRequest::where('game_id',$game->id)->whereNotIn('status',['cancelled','rejected'])->where(function($q)use($email,$phone){if($email)$q->where('joiner_email',$email);if($phone)$q->orWhere('joiner_phone',$phone);})->exists(),409,'This player already has a place or request.');
            $this->add($game,[$player]);
            $guest=GameJoinRequest::where('game_id',$game->id)->latest('id')->firstOrFail();
            $guest->update(['payment_snapshot'=>array_merge($guest->payment_snapshot,['host_add_key'=>$key])]);
            if ($guest->invitation_token) \App\Jobs\DeliverGameInvitation::dispatch($guest->id)->afterCommit();
            return sendSuccess('Player added — no payment required',['request'=>app(CustomerGameService::class)->mapRequest($guest)]);
        });
    }
    public function add(HostedGame $game, array $players): void {
        if (count($players) > (int)$game->max_players) throw new \RuntimeException('Total players cannot be fewer than confirmed players.');
        \Illuminate\Support\Facades\Validator::make(['players'=>$players], [
            'players.*.name'=>'nullable|string|max:120',
            'players.*.email'=>'nullable|email|max:191|distinct:ignore_case',
            'players.*.phone'=>'nullable|string|regex:/^\+[1-9][0-9]{6,14}$/|distinct',
        ])->validate();
        foreach ($players as $player) {
            $email = strtolower(trim($player['email'] ?? ''));
            $phone = trim($player['phone'] ?? '');
            GameJoinRequest::create([
                'game_id'=>$game->id, 'joiner_customer_id'=>null, 'joiner_name'=>trim($player['name'] ?? '') ?: 'Host-added participant '.(GameJoinRequest::where('game_id',$game->id)->where('host_added',true)->count()+1),
                'joiner_email'=>$email ?: null, 'joiner_phone'=>$phone, 'joiner_whatsapp'=>$phone,
                'host_added'=>true, 'status'=>'accepted', 'payment_status'=>'not_required',
                'payment_snapshot'=>['currency'=>$game->currency,'onlineDue'=>0,'arrivalDue'=>0,'platformFee'=>0,'hostCredit'=>0,'source'=>'host_added'],
                'invitation_token'=>($email || $phone) ? strtoupper(Str::random(16)) : null,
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
            $invite->forceFill(['joiner_customer_id'=>$user->uuid,'joiner_name'=>($invite->joiner_name === 'Invited player' || str_starts_with($invite->joiner_name,'Host-added participant ')) ? $user->name : $invite->joiner_name,'invitation_claimed_at'=>$invite->invitation_claimed_at ?: now()])->save();
            return sendSuccess('Your free place is confirmed',['request'=>app(CustomerGameService::class)->mapRequest($invite)]);
        });
    }
}
