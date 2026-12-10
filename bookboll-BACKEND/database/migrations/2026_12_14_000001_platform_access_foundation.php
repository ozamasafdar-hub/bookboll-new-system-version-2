<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void {
        Schema::table('users',function(Blueprint $t){
            $t->boolean('platform_scope_all')->default(false);
            $t->json('assigned_city_ids')->nullable();
            $t->json('assigned_business_ids')->nullable();
        });
        Schema::create('platform_access_migrations',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('user_id')->index();$t->json('before');$t->json('after');$t->timestamp('created_at');
        });
        \Spatie\Permission\Models\Role::findOrCreate('admin','web');
        // Preserve existing explicit assignments. The former unrestricted Admin
        // becomes an explicitly global Admin, with its new reduced powers.
        \App\Models\User::role(['admin','country_admin','platform_staff'])->eachById(function($u){
            $before=['roles'=>$u->getRoleNames()->all(),'countries'=>$u->assigned_country_ids,'venues'=>$u->assigned_location_ids,'permissions'=>$u->custom_permissions,'role_permissions'=>$u->getAllPermissions()->pluck('name')->all()];
            $countries=array_values((array)$u->assigned_country_ids);
            if (!$countries && $u->hasAnyRole(['country_admin','platform_staff']) && $u->country_id && !$u->assigned_location_ids) $countries=[(int)$u->country_id];
            $global=$u->hasRole('admin') && !$countries && !$u->assigned_location_ids;
            $u->forceFill(['platform_scope_all'=>$global,'assigned_country_ids'=>$countries])->save();
            if ($u->hasRole('country_admin')) {$u->removeRole('country_admin');$u->assignRole('admin');}
            DB::table('platform_access_migrations')->insert(['user_id'=>$u->id,'before'=>json_encode($before),
                'after'=>json_encode(['roles'=>$u->getRoleNames()->all(),'global'=>$global,'countries'=>$countries,'venues'=>$u->assigned_location_ids,'permissions'=>$u->custom_permissions,'effective_permissions'=>$u->fresh()->capabilities()]),'created_at'=>now()]);
        });
        foreach (\App\Support\Capabilities::roleMap() as $name=>$caps) {
            if (!in_array($name,\App\Support\Capabilities::platformRoles(),true)) continue;
            $role=\Spatie\Permission\Models\Role::findOrCreate($name,'web');
            $role->syncPermissions(array_map(fn($c)=>\Spatie\Permission\Models\Permission::findOrCreate($c,'web'),$caps));
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
    public function down(): void { /* Access reductions are not silently rolled back. */ }
};
