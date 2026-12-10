<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Support\{AccessScope,Capabilities};
return new class extends Migration {
 public function up(): void {
  $legacy=['facility_admin','provider_supervisor','staff','senior_employee','junior_employee','provider_viewer','guard'];
  User::whereHas('roles',fn($q)=>$q->whereIn('name',$legacy))->whereNull('owner_user_id')->whereDoesntHave('ownedBusiness')->whereDoesntHave('businessMemberships')
   ->whereDoesntHave('roles',fn($q)=>$q->whereIn('name',Capabilities::platformRoles()))->eachById(function($u)use($legacy){
    $roles=$u->getRoleNames()->all();$pins=AccessScope::pinnedVenueIds($u);
    $role=array_intersect($roles,['facility_admin','provider_supervisor','staff','senior_employee','junior_employee'])?'platform_staff':'platform_viewer';
    $before=['roles'=>$roles,'countries'=>$u->assigned_country_ids,'venues'=>$pins,'permissions'=>$u->custom_permissions];
    foreach(array_intersect($roles,$legacy) as $old)$u->removeRole($old);
    $u->assignRole($role);$u->forceFill(['platform_scope_all'=>false,'assigned_location_ids'=>$pins])->save();
    DB::table('platform_access_migrations')->insert(['user_id'=>$u->id,'before'=>json_encode($before),'after'=>json_encode(['roles'=>$u->getRoleNames()->all(),'global'=>false,'countries'=>$u->assigned_country_ids,'venues'=>$pins,'effective_permissions'=>$u->fresh()->capabilities()]),'created_at'=>now()]);
   });
  // Remove retired or forbidden override keys, so editing existing accounts does
  // not silently reintroduce them or fail on controls the editor cannot show.
  User::role(Capabilities::platformRoles())->eachById(function($u){
   $role=\App\Support\RoleGrantGuard::primaryTeamRole($u);$ceiling=Capabilities::ceiling($role);$old=$u->custom_permissions;
   if(!$old)return;
   $next=['grant'=>array_values(array_intersect($old['grant']??[],$ceiling)),'revoke'=>array_values(array_intersect($old['revoke']??[],$ceiling))];
   if($next===$old)return;
   $u->forceFill(['custom_permissions'=>$next])->save();
   DB::table('platform_access_migrations')->insert(['user_id'=>$u->id,'before'=>json_encode(['permissions'=>$old]),'after'=>json_encode(['permissions'=>$next,'effective_permissions'=>$u->fresh()->capabilities()]),'created_at'=>now()]);
  });
 }
 public function down(): void { /* Preserve audited access reductions. */ }
};
