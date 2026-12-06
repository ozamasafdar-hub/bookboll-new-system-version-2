<?php
namespace App\Services;
use Illuminate\Http\Request;
/** Legacy historical reclassification is retired; old records remain auditable. */
class VenueTransferService
{
    public function options(Request $request,int $venueId){return app(VenueReassignmentService::class)->options($request,$venueId);}
    public function preview(Request $request,int $venueId){return sendError('Use the reviewed operating-business transfer. Legacy receipt reclassification is retired.',[],410);}
    public function transfer(Request $request,int $venueId){return sendError('Legacy receipt reclassification is retired. Historical money requires a separately reviewed financial handover.',[],410);}
}
