<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('market_settings')) return;
        $row=DB::table('market_settings')->where('scope','global')->where('scope_id',0)->first();
        if ($row) {
            $values=json_decode($row->values,true) ?: [];
            $values['event']=10;
            DB::table('market_settings')->where('id',$row->id)->update(['values'=>json_encode($values),'updated_at'=>now()]);
        }
        // With no global row, MarketSettings::DEFAULTS already supplies 10%.
        // Country/city overrides and existing event snapshots are preserved.
    }
    public function down(): void { /* Never overwrite later commercial settings. */ }
};
