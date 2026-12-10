<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{Booking,ClassProgram,HostedGame,ProviderMember};
use App\Support\{AccessScope,EventAccessScope,MembershipListingPolicy,MembershipFinancialAccess};
use Illuminate\Http\Request;

/** Only aggregates: no hidden customer rows, receipt IDs or export payloads. */
class DataRoomAnalyticsController extends Controller
{
    public function __invoke(Request $r) {
        $d=$r->validate(['from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d|after_or_equal:from']);
        $actor=$r->user();$venues=AccessScope::allowedVenueIds($actor);
        $bookings=Booking::query()->when($venues!==null,fn($q)=>$q->whereIn('venue_id',$venues))
            ->when(AccessScope::pinnedListingIds($actor),fn($q,$ids)=>$q->whereIn('listing_id',$ids));
        $members=MembershipFinancialAccess::readQuery($actor);
        $events=EventAccessScope::apply(HostedGame::withUnpublished(),$actor);
        $payments=app(\App\Services\PaymentReportService::class)->authorizedQuery($actor)->where('status','paid')->whereIn('method',['online','account_credit','cash','card','cheque','wire_transfer']);
        foreach([$bookings,$members,$events,$payments] as $q){if(!empty($d['from']))$q->whereDate('created_at','>=',$d['from']);if(!empty($d['to']))$q->whereDate('created_at','<=',$d['to']);}
        return sendSuccess('Scoped analytics',['period_basis'=>'Record creation date','bookings'=>$bookings->count(),'memberships'=>$members->count(),'events'=>$events->count(),
            'booking_statuses'=>(clone $bookings)->selectRaw('status, COUNT(*) as count')->groupBy('status')->get(),
            'payment_records_by_currency'=>$payments->selectRaw('currency, COUNT(*) as count')->groupBy('currency')->get()]);
    }
}
