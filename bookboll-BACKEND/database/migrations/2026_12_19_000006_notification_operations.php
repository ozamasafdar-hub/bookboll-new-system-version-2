<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notification_controls',function (Blueprint $t) {
            $t->string('category',24)->primary();
            $t->boolean('paused')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('updated_at')->nullable();
        });
        foreach (['bookings','memberships','events','payouts','refunds','team'] as $category) {
            DB::table('notification_controls')->insert(['category'=>$category]);
        }
        Schema::table('notification_deliveries',function(Blueprint $t) {
            $t->unsignedSmallInteger('recoveries')->default(0);
            $t->index(['business_id','id'],'notice_business_history');
            $t->index(['recipient_id','id'],'notice_recipient_history');
        });
    }

    public function down(): void
    {
        Schema::table('notification_deliveries',function(Blueprint $t) {
            $t->dropIndex('notice_business_history');
            $t->dropIndex('notice_recipient_history');
            $t->dropColumn('recoveries');
        });
        Schema::dropIfExists('notification_controls');
    }
};
