<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_booking_credits', function (Blueprint $t) {
            $t->string('native_currency', 3)->nullable();
            $t->bigInteger('native_amount_minor')->nullable();
        });
        Schema::table('customer_booking_credit_uses', function (Blueprint $t) {
            $t->bigInteger('native_amount_minor')->nullable();
            $t->bigInteger('tender_aud_minor')->nullable();
        });
        // Preserve every historical AUD posting. Translate only the outstanding
        // customer entitlement at its original lot ratio, never today's rate.
        DB::table('customer_booking_credits')->orderBy('id')->each(function ($lot) {
            DB::transaction(function () use ($lot) {
                $lot = DB::table('customer_booking_credits')->where('id', $lot->id)->lockForUpdate()->first();
                $meta = json_decode($lot->metadata ?: '{}', true);
                $currency = strtoupper($meta['original_currency'] ?? $lot->currency);
                $native = (int)($meta['original_minor'] ?? $lot->amount_minor);
                if (!preg_match('/^[A-Z]{3}$/D', $currency) || $native < 0) throw new RuntimeException('Invalid credit currency evidence: '.$lot->id);
                $uses = DB::table('customer_booking_credit_uses')->where('credit_id', $lot->id)->orderBy('id')->lockForUpdate()->get();
                $active = 0;
                foreach ($uses as $use) {
                    $held = in_array($use->state, ['reserved','spent','refund_pending'], true);
                    $before = $held ? $active : 0;
                    if ($held) $active += $use->amount_minor;
                    $part = $lot->amount_minor > 0
                        ? intdiv(($before + $use->amount_minor) * $native, $lot->amount_minor) - intdiv($before * $native, $lot->amount_minor) : 0;
                    DB::table('customer_booking_credit_uses')->where('id', $use->id)->update([
                        'native_amount_minor'=>$part, 'tender_aud_minor'=>$use->settlement_minor ?? $use->amount_minor,
                    ]);
                }
                if ($active > $lot->amount_minor) throw new RuntimeException('Credit uses exceed backing: '.$lot->id);
                $meta['native_migration'] = ['version'=>1,'at'=>now()->toIso8601String(),'backing_aud_minor'=>(int)$lot->amount_minor,
                    'active_backing_aud_minor'=>$active,'native_currency'=>$currency,'native_amount_minor'=>$native];
                DB::table('customer_booking_credits')->where('id', $lot->id)->update([
                    'native_currency'=>$currency,'native_amount_minor'=>$native,'metadata'=>json_encode($meta),
                ]);
            });
        });
        DB::table('customer_credit_quotes')->whereNull('reserved_at')->update(['expires_at'=>now()]);
    }
    public function down(): void
    {
        // Currency promises cannot safely be undone by dropping their evidence.
        throw new RuntimeException('Native credit rollback requires a reconciled financial migration.');
    }
};
