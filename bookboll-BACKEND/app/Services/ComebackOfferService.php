<?php
namespace App\Services;

use App\Models\{Booking,Promocode,User};
use App\Support\{BookingProvenance,ListingComebackOffer,PromotionAllocation};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One opted-in offer after a customer's first completed visit to a listing. */
class ComebackOfferService
{
    public static function marketplace(Booking $b): bool
    {
        $context = $b->creation_context ?: BookingProvenance::legacy($b);
        return ($context['channel'] ?? '') === 'marketplace' && $b->origin !== 'customer_game'
            && $b->payment_method !== 'payment_skipped' && !$b->program_id;
    }

    public static function eligibleChannel(Booking $b): bool
    {
        $context = $b->creation_context ?: BookingProvenance::legacy($b);
        return in_array($context['channel'] ?? '', ['marketplace', 'provider_site', 'site'], true)
            && $b->origin !== 'customer_game' && $b->payment_method !== 'payment_skipped' && !$b->program_id;
    }

    public static function window(Booking $b): array
    {
        $zone = $b->venue?->timezone_override ?: config('app.timezone');
        $start = Carbon::parse(substr((string) $b->date, 0, 10).' '.$b->start_time, $zone);
        $end = Carbon::parse(substr((string) $b->date, 0, 10).' '.$b->end_time, $zone);
        if ($end->lte($start)) $end->addDay();
        return [$start->utc(), $end->utc()];
    }

    public function consider(Booking $booking): ?int
    {
        if (!$booking->user_id || !$booking->venue || !$booking->listing || !self::eligibleChannel($booking)
            || !ListingComebackOffer::active($booking->listing)) return null;
        // Serialize issuance for this customer. The unique pair is the final race guard.
        return DB::transaction(function () use ($booking) {
            $user = User::whereKey($booking->user_id)->lockForUpdate()->first();
            if (!$user || DB::table('booking_comeback_offers')->where('user_id',$user->id)->where('listing_id',$booking->listing_id)->exists()) return null;
            $sessions = Booking::with(['venue','creator.roles','creationHistory'])->where('user_id',$user->id)->where('venue_id',$booking->venue_id)
                ->where('listing_id', $booking->listing_id)
                ->whereIn('status',['confirmed','completed'])->where('date','<=', now()->addDay()->toDateString())->orderBy('date')->orderBy('start_time')->get()
                ->filter(fn ($b) => self::eligibleChannel($b))->values();
            if ($sessions->isEmpty()) return null;
            $first = $sessions->first(); [$start,$end] = self::window($first);
            // A legacy venue offer may already refer to this visit. Keep its
            // original terms, and do not issue a second code during migration.
            if (DB::table('booking_comeback_offers')->where('booking_id', $first->id)->exists()) return null;
            // Adjacent slots form one visit, so do not interrupt a multi-slot session.
            foreach ($sessions->skip(1) as $session) {
                [$nextStart,$nextEnd] = self::window($session);
                if ($nextStart->gt($end)) break;
                if ($nextEnd->gt($end)) $end = $nextEnd;
            }
            // No historical marketing blast on rollout or after an extended outage.
            if ($end->gt(now()->utc()) || $end->lt(now()->utc()->subDay())) return null;
            $listing = $booking->listing->fresh('venue');
            if (!ListingComebackOffer::active($listing)) return null;
            $settings = $listing->comeback_offer;
            if ($end->lt(Carbon::parse($settings['enabled_at']))) return null;
            $rate = (float) $settings['discount_pct'];
            $consent = $user->preferences?->notifications ?? [];
            $enabled = $rate > 0;
            $email = $enabled && ($consent['marketing_emails'] ?? false) && filter_var($user->email,FILTER_VALIDATE_EMAIL);
            $wa = $enabled && ($consent['marketing_whatsapp'] ?? false) && WhatsappService::normalizeNumber($user->phone);
            $now = now(); $expires = $end->copy()->addDays(7)->timezone(config('app.timezone'));
            $promo = null;
            if ($email || $wa) {
                $promo = Promocode::create([
                    'code'=>'COMEBACK'.Str::upper(Str::random(10)), 'discount_type'=>'percentage','discount_value'=>$rate,
                    'recipient'=>$settings['funding']['operator'] === 'bookboll' ? 'bookboll' : 'provider',
                    'owner_user_id'=>$settings['funding']['owner_user_id'],
                    'creator_role'=>'listing_offer','applicable_to'=>'facility','audience'=>'all',
                    'currency'=>$settings['currency'], 'max_discount_amount'=>$settings['max_discount'],
                    'channels'=>['marketplace','site'],
                    'funding_snapshot'=>['version'=>PromotionAllocation::VERSION, 'owner'=>$settings['funding'], 'accepted_by'=>$settings['accepted_by'], 'accepted_at'=>$settings['accepted_at']],
                    'status'=>'active','usage_limit'=>1,'per_user_limit'=>1,'used_count'=>0,'used_by_users'=>[],
                    'is_reminder_promocode'=>true,'payment_methods'=>'all','comeback_booking_id'=>$first->id,
                    'valid_from'=>$now->toDateString(),'expires_at'=>$expires->toDateString(),'starts_at'=>$now,'ends_at'=>$expires,
                    'location_ids'=>[$booking->venue_id], 'listing_ids'=>[$listing->id], 'description'=>"Book {$listing->name} again. {$rate}% off, subject to the saved maximum. One use within 7 days on Bookboll or the business website.",
                ]);
                $promo->users()->attach($user->id,['usage_count'=>0]);
                $promo->venues()->attach($booking->venue_id);
                $promo->listings()->attach($listing->id);
            }
            $id = DB::table('booking_comeback_offers')->insertGetId([
                'user_id'=>$user->id,'venue_id'=>$booking->venue_id,'listing_id'=>$listing->id,'booking_id'=>$first->id,'promocode_id'=>$promo?->id,
                'session_ended_at'=>$end->copy()->timezone(config('app.timezone')), 'status'=>$promo?'pending':'skipped',
                'email_status'=>$email?'pending':'skipped','whatsapp_status'=>$wa?'pending':'skipped','created_at'=>$now,'updated_at'=>$now,
            ]);
            return $id;
        });
    }
}
