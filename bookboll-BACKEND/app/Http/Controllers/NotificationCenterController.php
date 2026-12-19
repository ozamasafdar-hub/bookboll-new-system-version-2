<?php

namespace App\Http\Controllers;

use App\Models\{Business, User};
use App\Notifications\AdminAlert;
use App\Services\{PlatformActions,DeliveryOperations};
use App\Models\Setting;
use App\Services\{NotificationAudience,NotificationTeam as Team,NotificationOutbox,NotificationTemplateService};
use App\Support\{AccessScope, BusinessSupport, Capabilities as C, ProviderNotifications};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Mail};
use Illuminate\Validation\Rule;

class NotificationCenterController extends Controller
{
    private function data(User $u): array
    {
        abort_unless($u->status === User::ACTIVE,403);
        $platform = AccessScope::isPlatform($u);
        $biz = $platform ? null : AccessScope::business($u);
        abort_unless($platform || ($biz && Team::belongs($u,$biz)),403);
        $support = (bool)BusinessSupport::session();
        $manage = $platform ? AccessScope::isGlobal($u) && $u->hasAnyCapability([C::PLATFORM_ADMIN,C::MANAGE_PLATFORM_WEBSITE])
            : Team::manages($u,C::MANAGE_WEBSITE);
        $team = $biz && Team::manages($u,C::MANAGE_TEAM);
        $prefs = $u->notification_preferences ?? [];
        $personal = [];
        $types=PlatformActions::types($u);
        $staffRoutes=$manage && DeliveryOperations::operator($u) ? PlatformActions::routes() : null;
        $emails=[];
        if ($platform) {
            [$personal,$emails]=PlatformActions::preferences($u);
        } else {
            foreach (ProviderNotifications::EVENTS as $key=>$row) {
                $cap = match ($row['kind']) {
                    'payment'=>C::VIEW_PAYMENTS,'member'=>C::VIEW_SUBSCRIPTIONS,default=>C::VIEW_BOOKINGS,
                };
                if ($u->hasCapability($cap)) $personal[$key]=$row['label'];
            }
        }
        $effective = app(NotificationAudience::class)->settings($biz);

        $channels = [];
        foreach (Team::EVENTS as $event=>$key) {
            $channels[$event]=app(NotificationAudience::class)->enabled($effective,$event,'provider','email');
            if ($biz && $channels[$event] && Team::selected($u,$biz,$event)
                && $u->hasCapability($event==='payment_receipt'?C::VIEW_PAYMENTS:C::VIEW_BOOKINGS)) {
                $emails['email_'.$event]=NotificationOutbox::EVENTS[$event];
            }
        }
        $finance = [];
        if ($biz && \App\Services\PayoutNotifications::provider($u)) {
            $finance['payout_ready']='Ready for payout';
            if ($biz->owner_id!=$u->id) $finance['payout_updates']='Payout status and bank updates';
            if ($u->email_verified_at && $u->hasCapability(C::EXPORT_PAYMENTS)) $finance['payout_pdf']='Attach a PDF summary to payout emails';
        }
        $values = ['daily_digest'=>(bool)($prefs['daily_digest']??false)];
        foreach ($personal+$emails as $k=>$label) $values[$k]=$platform
            ? (str_starts_with($k,'email_') ? (bool)($prefs[$k]??false) : PlatformActions::wants($u,substr($k,9)))
            : (bool)($prefs[$k] ?? true);
        foreach ($finance as $k=>$label) $values[$k]=(bool)($prefs[$k] ?? false);
        $people = [];
        if ($team) foreach (Team::members($biz) as $person) {
            $people[] = [
                'id'=>$person->id,'name'=>$person->name,'role'=>Team::role($person,$biz),
                'eligible'=>array_values(array_filter(array_keys(Team::EVENTS),fn($event)=>Team::eligible($person,$event))),
                'email'=>array_values(array_filter(array_keys(Team::EVENTS),fn($event)=>Team::email($person,$event))),
                'venues'=>AccessScope::pinnedVenueIds($person),'listings'=>AccessScope::pinnedListingIds($person),
                'programs'=>AccessScope::pinnedProgramIds($person),
            ];
        }
        $history = $support ? [] : \App\Services\DeliveryOperations::scope($u)->latest('id')->limit(30)->get(['event','channel','state','updated_at','due_at']);
        $preview = config('preview.enabled') || config('preview.workspace');
        return [
            'platform'=>$platform,'operations'=>\App\Services\DeliveryOperations::operator($u),'manage'=>$manage,'team'=>$team,'readOnly'=>$support,
            'actionTypes'=>$types,'staffRoutes'=>$staffRoutes,
            'personal'=>$personal,'emails'=>$emails,'finance'=>$finance,'preferences'=>$values,'people'=>$people,
            'routes'=>$team ? ($biz->notification_routes ?? []) : [],'channels'=>$channels,
            'history'=>$support ? [] : $history,'preview'=>(bool)$preview,
            'canTest'=>!$support && ($preview || ($u->email_verified_at && filter_var($u->email,FILTER_VALIDATE_EMAIL))),
            'version'=>hash('sha256',json_encode([$values,$staffRoutes,$biz?->id,$team?$biz->notification_routes:null,$people,$channels])),
        ];
    }

    public function actions(Request $r)
    {
        abort_unless(PlatformActions::types($r->user()),403);
        return sendSuccess('Needs attention',PlatformActions::queue($r->user()));
    }

    public function show(Request $r)
    {
        return sendSuccess('Notification settings',$this->data($r->user()));
    }

    public function update(Request $r)
    {
        abort_if(BusinessSupport::session(),403);
        $r->validate(['staffRoutes'=>'sometimes|array:signup,venue,listing,program','staffRoutes.*'=>'boolean',
            'preferences'=>'sometimes|array','preferences.*'=>'boolean','routes'=>'sometimes|array',
            'routes.*'=>'array:people,roles','routes.*.people'=>'sometimes|array','routes.*.roles'=>'sometimes|array',
            'routes.*.people.*'=>'integer','routes.*.roles.*'=>'string','version'=>'required|string']);
        return DB::transaction(function () use ($r) {
            $u = User::lockForUpdate()->findOrFail($r->user()->id);
            if ($r->has('routes')) {
                abort_if(AccessScope::isPlatform($u) || !Team::manages($u,C::MANAGE_TEAM),403);
                $biz = Business::lockForUpdate()->findOrFail(AccessScope::businessId($u));
            }
            if ($r->has('staffRoutes')) {
                abort_unless(DeliveryOperations::operator($u),403);
                Setting::where('key',PlatformActions::SETTING)->lockForUpdate()->first();
            }
            $data = $this->data($u);
            abort_unless(hash_equals($data['version'],$r->version),409,'Settings changed. Refresh before saving.');
            if ($r->has('routes')) {
                abort_unless($data['team'],403);
                $rules = $biz->notification_routes ?? [];
                foreach ($r->input('routes') as $event=>$rule) {
                    abort_unless(array_key_exists($event,Team::EVENTS),422);
                    $ids = array_values(array_unique(array_map('intval',$rule['people'] ?? [])));
                    $roles = array_values(array_unique($rule['roles'] ?? []));
                    abort_if(array_diff($ids,array_column($data['people'],'id')) ||
                        array_diff($roles,array_column($data['people'],'role')),422,'Select active members of this business.');
                    $rules[$event]=['roles'=>$roles,'people'=>$ids];
                }
                $biz->forceFill(['notification_routes'=>$rules])->save();
            }
            if ($r->has('staffRoutes')) {
                abort_unless($data['staffRoutes']!==null,403);
                Setting::updateOrCreate(['key'=>PlatformActions::SETTING],['type'=>'json',
                    'value'=>json_encode(array_replace($data['staffRoutes'],array_map('boolval',$r->input('staffRoutes'))))]);
            }
            $prefs=$u->notification_preferences ?? [];
            foreach ($r->input('preferences',[]) as $key=>$value) {
                abort_unless(array_key_exists($key,$data['preferences']),422);
                $prefs[$key]=(bool)$value;
            }
            if ($r->has('preferences')) $u->forceFill(['notification_preferences'=>$prefs])->save();
            return sendSuccess('Preferences saved',$this->data($u));
        });
    }

    public function sample(Request $r)
    {
        $u=$r->user();
        $data=$this->data($u);
        abort_unless($data['canTest'] && $data['manage'],403);
        $r->validate(['event'=>['required',Rule::in(array_keys(Team::EVENTS))],'to'=>'prohibited']);
        $name=NotificationOutbox::EVENTS[$r->event];
        if ($data['preview']) return sendSuccess('Preview only. No email was sent.',['preview'=>true]);
        $sent=Mail::raw("Sample only\n".$name."\nCourt 1 · Saturday, 10 am\nThis is a test. No booking or payment was made.",
            fn($mail)=>$mail->to($u->email)->subject('Bookboll test · '.$name));
        abort_unless($sent,502,'Email acceptance could not be verified.');
        return sendSuccess('Test email accepted for your verified address.');
    }

    public function read(Request $r,string $id)
    {
        abort_if(BusinessSupport::session(),403);
        $r->user()->notifications()->where('type',AdminAlert::class)->findOrFail($id)->markAsRead();
        return sendSuccess('Marked read');
    }
}
