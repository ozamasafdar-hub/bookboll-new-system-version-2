<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Schema};
use App\Models\User;
use App\Support\{Capabilities,PlatformScope,RoleGrantGuard};
class PlatformAccessAudit extends Command
{
 protected $signature='platform:access-audit {--plan : Preview the legacy account migration without changing access}';
 protected $description='Report platform account scope, permissions and recorded migration changes';
 public function handle(): int {
  if($this->option('plan')) {
   $rows=User::role(['super_admin','admin','country_admin','platform_staff'])->get()->map(function($u){
    $countries=PlatformScope::ids($u->assigned_country_ids);
    if(!$countries && $u->hasAnyRole(['country_admin','platform_staff']) && $u->country_id && !$u->assigned_location_ids)$countries=[(int)$u->country_id];
    $role=RoleGrantGuard::primaryTeamRole($u);$next=$role==='country_admin'?'admin':$role;
    return ['user_id'=>$u->id,'before_role'=>$role,'after_role'=>$next,'global'=>$role==='super_admin'||($role==='admin'&&!$countries&&!$u->assigned_location_ids),'countries'=>$countries,'venues'=>$u->assigned_location_ids??[],'role_defaults'=>Capabilities::roleMap()[$next]??[],'stored_overrides'=>$u->custom_permissions];
   });
  } else {
   $rows=Schema::hasTable('platform_access_migrations')?DB::table('platform_access_migrations')->orderBy('id')->get():collect();
  }
  $this->line(json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));return self::SUCCESS;
 }
}
