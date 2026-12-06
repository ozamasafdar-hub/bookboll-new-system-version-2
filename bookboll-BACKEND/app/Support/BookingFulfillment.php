<?php
namespace App\Support;
use App\Models\{Booking,FinancialContract};
class BookingFulfillment
{
    public static function allowed($actor,Booking $booking): bool {
        if(!$actor||AccessScope::isPlatform($actor))return false;
        $allowed=AccessScope::allowedVenueIds($actor);
        if($allowed!==null&&!in_array((int)$booking->venue_id,array_map('intval',$allowed),true))return false;
        if(($pins=AccessScope::pinnedListingIds($actor))&&!in_array((int)$booking->listing_id,array_map('intval',$pins),true))return false;
        $contract=FinancialContract::where('subject_type','booking')->where('subject_id',$booking->id)->first();
        $assignment=$contract?->assignments()->where('effective_at','<=',now())->latest('version')->first();
        $from=$assignment?->terms['service_from']??$assignment?->effective_at?->toDateString();
        if(!$from||substr((string)$booking->date,0,10)<$from)return false;
        return $assignment&&$assignment->operator==='provider'&&(int)$assignment->business_id===(int)(AccessScope::businessId($actor)??-1);
    }
    public static function summary(Booking $b): array {
        return ['id'=>(string)$b->id,'booking_id'=>$b->booking_id,'customer_id'=>$b->user_id?(string)$b->user_id:null,'customer_name'=>$b->user?->name,
            'listing_id'=>(string)$b->listing_id,'location_id'=>(string)$b->venue_id,'booking_date'=>is_string($b->date)?$b->date:$b->date?->toDateString(),
            'start_time'=>substr((string)$b->start_time,0,5),'end_time'=>substr((string)$b->end_time,0,5),'players'=>(int)($b->players??1),
            'booking_status'=>$b->status,'origin'=>$b->origin,'fulfillment_only'=>true,'history_readonly'=>true,'calendar_color'=>$b->listing?->calendar_color];
    }
    public static function detail(Booking $b): array {
        return ['booking'=>self::summary($b),'customer'=>$b->user?->only(['name','phone','email']),
            'customer_contact'=>['name'=>$b->user?->name,'phone'=>$b->user?->phone,'email'=>$b->user?->email],
            'listing'=>$b->listing?->only(['id','name']),'location'=>$b->venue?->only(['id','name']),'payments'=>[],'audit_logs'=>[],'wallets'=>[],'existing_promo'=>null,'online_payment_ready'=>false];
    }
}
