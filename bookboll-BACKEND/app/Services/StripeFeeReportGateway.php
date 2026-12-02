<?php
namespace App\Services;

use App\Support\WorkspaceStripeSandbox;
use Illuminate\Support\Facades\Http;
use Stripe\StripeClient;

/** Generates reports only. No charges, refunds, transfers, or public file links. */
class StripeFeeReportGateway
{
    public const TYPE = 'all_fees.incurred_at.itemized.2';
    private function secret(): string
    {
        abort_if(config('preview.enabled') && !WorkspaceStripeSandbox::enabled(), 409, 'Stripe fee reports are currently unavailable. Please try again later.');
        $secret = trim((string) config('services.stripe.secret'));
        abort_unless($secret, 409, 'Stripe reporting is not configured.');
        return $secret;
    }
    private function client(): StripeClient { return new StripeClient($this->secret()); }
    private function checked(array $data): array
    {
        abort_if(config('preview.workspace') && ($data['livemode'] ?? false), 409, 'Live Stripe reports are not available in this workspace.');
        return $data;
    }
    public function type(): array { return $this->checked($this->client()->reporting->reportTypes->retrieve(self::TYPE)->toArray()); }
    public function start(int $start, int $end, string $currency, string $key): array
    {
        return $this->checked($this->client()->reporting->reportRuns->create([
            'report_type'=>self::TYPE, 'parameters'=>['interval_start'=>$start, 'interval_end'=>$end, 'timezone'=>'UTC',
                'currency'=>strtolower($currency), 'columns'=>['incurred_by','incurred_by_type','fee_description','amount','tax','currency','balance_transaction_id','fee_transaction_id','incurred_at']]],
            ['idempotency_key'=>$key])->toArray());
    }
    public function report(string $id): array { return $this->checked($this->client()->reporting->reportRuns->retrieve($id)->toArray()); }
    public function contents(array $file): string
    {
        abort_unless(preg_match('/^file_[A-Za-z0-9]+$/D', $file['id'] ?? '') && ($file['type'] ?? '')==='csv'
            && ($file['size'] ?? PHP_INT_MAX)<=20*1024*1024, 409, 'Stripe did not return a supported fee report.');
        // Fixed Stripe origin; never follow a report-provided URL or create a public file link.
        return Http::withBasicAuth($this->secret(), '')->withoutRedirecting()->timeout(30)
            ->withOptions(['on_headers'=>function ($response) {
                if ((int)$response->getHeaderLine('Content-Length') > 20*1024*1024) throw new \RuntimeException('Stripe fee report is too large.');
            }])->get('https://files.stripe.com/v1/files/'.$file['id'].'/contents')->throw()->body();
    }
}
